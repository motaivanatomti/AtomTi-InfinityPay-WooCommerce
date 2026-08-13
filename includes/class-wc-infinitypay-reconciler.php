<?php
/**
 * Reconciliador de pagamentos InfinitePay.
 *
 * Cobre 2 casos que o webhook sozinho não resolve:
 *
 *  1) Retry: um webhook chegou, mas na hora de verificar via payment_check a API
 *     retornou 5xx/timeout. Salvamos o payload em meta e o cron reprocessa.
 *
 *  2) Verificação manual: casos raros em que o webhook nunca chegou (loja em
 *     localhost, firewall etc.). O admin obtém transaction_nsu/slug (pelo painel
 *     da InfinitePay ou suporte) e dispara uma verificação pontual via metabox.
 *
 * @package WooAtomtiInfinitePay
 */

defined( 'ABSPATH' ) || exit;

class WC_InfinitePay_Reconciler {

	public const CRON_HOOK        = 'woo_atomti_infinitepay_reconcile';
	public const CRON_INTERVAL    = 'woo_atomti_infinitepay_5min';
	public const AS_GROUP         = 'woo-atomti-infinitepay';
	public const META_PENDING     = '_infinitepay_pending_verification';
	public const META_RETRY_COUNT = '_infinitepay_retry_count';
	public const MAX_RETRIES      = 24; // 24 tentativas * 5 min = 2h de janela.

	public static function init(): void {
		add_filter( 'cron_schedules', [ __CLASS__, 'add_schedule' ] );
		add_action( self::CRON_HOOK, [ __CLASS__, 'run' ] );
		self::maybe_schedule();
	}

	/**
	 * True se o Actions Scheduler (bundle com WC 3.5+) está disponível.
	 * É preferido sobre wp-cron: sobrevive melhor a sites de baixo tráfego,
	 * tem retries nativos e UI de inspeção em Ferramentas → Ações Agendadas.
	 */
	public static function has_action_scheduler(): bool {
		return function_exists( 'as_next_scheduled_action' )
			&& function_exists( 'as_schedule_recurring_action' )
			&& function_exists( 'as_unschedule_all_actions' );
	}

	public static function add_schedule( $schedules ) {
		if ( ! is_array( $schedules ) ) {
			$schedules = [];
		}
		if ( ! isset( $schedules[ self::CRON_INTERVAL ] ) ) {
			$schedules[ self::CRON_INTERVAL ] = [
				'interval' => 5 * MINUTE_IN_SECONDS,
				'display'  => __( 'A cada 5 minutos (Atomti InfinitePay)', 'woo-atomti-infinitypay' ),
			];
		}
		return $schedules;
	}

	public static function maybe_schedule(): void {
		if ( self::has_action_scheduler() ) {
			// Preferido em WC 10+: Actions Scheduler.
			if ( false === as_next_scheduled_action( self::CRON_HOOK, [], self::AS_GROUP ) ) {
				as_schedule_recurring_action( time() + 60, 5 * MINUTE_IN_SECONDS, self::CRON_HOOK, [], self::AS_GROUP );
			}
			// Se por acaso já havia um evento wp-cron antigo, limpa pra evitar duplicidade.
			$legacy = wp_next_scheduled( self::CRON_HOOK );
			while ( $legacy ) {
				wp_unschedule_event( $legacy, self::CRON_HOOK );
				$legacy = wp_next_scheduled( self::CRON_HOOK );
			}
			return;
		}

		// Fallback: wp-cron.
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, self::CRON_INTERVAL, self::CRON_HOOK );
		}
	}

	public static function unschedule(): void {
		if ( self::has_action_scheduler() ) {
			as_unschedule_all_actions( self::CRON_HOOK, [], self::AS_GROUP );
		}
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		while ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
			$timestamp = wp_next_scheduled( self::CRON_HOOK );
		}
	}

	/**
	 * Marca um pedido para reprocessamento posterior. Chamado pelo webhook quando
	 * o payment_check falha temporariamente.
	 */
	public static function enqueue_for_retry( WC_Order $order, array $payload ): void {
		$order->update_meta_data( self::META_PENDING, wp_json_encode( $payload ) );
		$count = (int) $order->get_meta( self::META_RETRY_COUNT );
		$order->update_meta_data( self::META_RETRY_COUNT, $count + 1 );
		$order->save();

		WC_InfinitePay_Logger::info(
			sprintf( 'Pedido #%d marcado para retry (tentativa %d).', $order->get_id(), $count + 1 )
		);
	}

	/**
	 * Remove marcação de retry após sucesso.
	 */
	public static function clear_retry( WC_Order $order ): void {
		$order->delete_meta_data( self::META_PENDING );
		$order->delete_meta_data( self::META_RETRY_COUNT );
		$order->save();
	}

	/**
	 * Execução do cron. Protegida por lock global — em sites com múltiplos
	 * workers WP-Cron rodando simultaneamente, apenas um processa por ciclo.
	 */
	public static function run(): void {
		// Lock global do cron (5 min).
		if ( ! WC_InfinitePay_Cache::try_lock( 'reconciler_cron', 5 * MINUTE_IN_SECONDS ) ) {
			WC_InfinitePay_Logger::debug( 'Reconciler: outra execução em andamento, pulando.' );
			return;
		}

		try {
			$handle = WC_Gateway_InfinitePay::normalize_handle( (string) get_option( 'woo_atomti_infinitepay_handle', '' ) );
			if ( '' === $handle ) {
				return;
			}

			$orders = self::find_orders_to_reconcile();
			if ( empty( $orders ) ) {
				return;
			}

			WC_InfinitePay_Logger::info( sprintf( 'Reconciler: %d pedido(s) para reprocessar.', count( $orders ) ) );

			foreach ( $orders as $order ) {
				if ( ! $order instanceof WC_Order ) {
					continue;
				}
				if ( $order->is_paid() ) {
					self::clear_retry( $order );
					continue;
				}
				self::process_order( $order, $handle );
			}
		} finally {
			WC_InfinitePay_Cache::release_lock( 'reconciler_cron' );
		}
	}

	/**
	 * Pedidos InfinitePay pendentes: fila de retry (webhook/return) + pedidos
	 * recentes que ainda não foram pagos (últimas 48h).
	 *
	 * @return WC_Order[]
	 */
	private static function find_orders_to_reconcile(): array {
		$by_id = [];

		$queued = wc_get_orders(
			[
				'status'         => [ 'pending', 'on-hold' ],
				'payment_method' => [ 'infinitepay_pix', 'infinitepay_credit' ],
				'limit'          => 30,
				'return'         => 'objects',
				'meta_query'     => [
					[
						'key'     => self::META_PENDING,
						'compare' => 'EXISTS',
					],
				],
			]
		);
		if ( is_array( $queued ) ) {
			foreach ( $queued as $order ) {
				if ( $order instanceof WC_Order ) {
					$by_id[ $order->get_id() ] = $order;
				}
			}
		}

		$recent = wc_get_orders(
			[
				'status'         => [ 'pending', 'on-hold' ],
				'payment_method' => [ 'infinitepay_pix', 'infinitepay_credit' ],
				'limit'          => 30,
				'return'         => 'objects',
				'date_created'   => '>' . ( time() - 2 * DAY_IN_SECONDS ),
			]
		);
		if ( is_array( $recent ) ) {
			foreach ( $recent as $order ) {
				if ( $order instanceof WC_Order ) {
					$by_id[ $order->get_id() ] = $order;
				}
			}
		}

		return array_values( $by_id );
	}

	/**
	 * Reprocessa um pedido individual: relê o payload guardado e refaz o payment_check.
	 */
	private static function process_order( WC_Order $order, string $handle ): void {
		$retry = (int) $order->get_meta( self::META_RETRY_COUNT );
		if ( $retry >= self::MAX_RETRIES ) {
			return;
		}

		$transaction_nsu = (string) $order->get_meta( WC_Gateway_InfinitePay::META_TRANSACTION_NSU );
		$invoice_slug    = WC_Gateway_InfinitePay::resolve_order_slug( $order );
		$capture_method  = (string) $order->get_meta( WC_Gateway_InfinitePay::META_CAPTURE_METHOD );
		$receipt_url     = (string) $order->get_meta( WC_Gateway_InfinitePay::META_RECEIPT_URL );

		$raw = (string) $order->get_meta( self::META_PENDING );
		if ( '' !== $raw ) {
			$data = json_decode( $raw, true );
			if ( is_array( $data ) ) {
				if ( empty( $transaction_nsu ) && ! empty( $data['transaction_nsu'] ) ) {
					$transaction_nsu = (string) $data['transaction_nsu'];
				}
				if ( '' === $invoice_slug ) {
					$invoice_slug = isset( $data['invoice_slug'] ) ? (string) $data['invoice_slug'] : ( isset( $data['slug'] ) ? (string) $data['slug'] : '' );
				}
				if ( '' === $capture_method && ! empty( $data['capture_method'] ) ) {
					$capture_method = (string) $data['capture_method'];
				}
				if ( '' === $receipt_url && ! empty( $data['receipt_url'] ) ) {
					$receipt_url = (string) $data['receipt_url'];
				}
			}
		}

		if ( '' === $invoice_slug ) {
			return;
		}

		$result = self::verify_order(
			$order,
			$transaction_nsu,
			$invoice_slug,
			$capture_method,
			$receipt_url,
			[
				'handle' => $handle,
				'source' => 'cron',
			]
		);

		if ( 'confirmed' === $result['status'] ) {
			self::clear_retry( $order );
			return;
		}

		$retry++;
		$order->update_meta_data( self::META_RETRY_COUNT, $retry );
		$order->save();

		if ( $retry >= self::MAX_RETRIES ) {
			$order->add_order_note(
				sprintf(
					/* translators: %d: número de tentativas */
					__( 'InfinitePay: reconciler desistiu após %d tentativas. Use o botão Verificar agora na aba InfinitePay do pedido.', 'woo-atomti-infinitypay' ),
					$retry
				)
			);
			$order->save();
		}
	}

	/**
	 * Método central usado pelo cron, pelo botão manual e (opcionalmente) pelo
	 * webhook/return handler para verificar um pedido via payment_check.
	 *
	 * @param WC_Order $order
	 * @param string   $transaction_nsu
	 * @param string   $invoice_slug
	 * @param string   $capture_method
	 * @param string   $receipt_url
	 * @param array    $context   ['handle' => string, 'source' => string]
	 *
	 * @return array { status: 'confirmed'|'pending'|'refused'|'error', message: string }
	 */
	public static function verify_order(
		WC_Order $order,
		string $transaction_nsu,
		string $invoice_slug,
		string $capture_method = '',
		string $receipt_url = '',
		array $context = []
	): array {
		$handle = $context['handle'] ?? WC_Gateway_InfinitePay::normalize_handle( (string) get_option( 'woo_atomti_infinitepay_handle', '' ) );
		if ( '' === $handle ) {
			return [ 'status' => 'error', 'message' => __( 'InfiniteTag não configurada.', 'woo-atomti-infinitypay' ) ];
		}

		if ( $order->is_paid() ) {
			return [ 'status' => 'confirmed', 'message' => __( 'Pedido já pago.', 'woo-atomti-infinitypay' ) ];
		}

		if ( ! in_array( $order->get_payment_method(), [ 'infinitepay_pix', 'infinitepay_credit' ], true ) ) {
			return [ 'status' => 'error', 'message' => __( 'Pedido não é da InfinitePay.', 'woo-atomti-infinitypay' ) ];
		}

		// Sanitização estrita de formato — defesa em profundidade.
		$transaction_nsu = WC_Gateway_InfinitePay::sanitize_transaction_nsu( $transaction_nsu );
		$invoice_slug    = WC_Gateway_InfinitePay::sanitize_slug( $invoice_slug );

		$order_nsu = (string) $order->get_meta( WC_Gateway_InfinitePay::META_ORDER_NSU );
		if ( '' === $invoice_slug ) {
			$invoice_slug = WC_Gateway_InfinitePay::resolve_order_slug( $order );
		}
		if ( '' === $order_nsu || '' === $invoice_slug ) {
			return [ 'status' => 'error', 'message' => __( 'Falta order_nsu ou slug da fatura neste pedido. Gere o checkout de novo ou cole o slug da URL da InfinitePay.', 'woo-atomti-infinitypay' ) ];
		}

		// payment_check exige transaction_nsu na doc; se o webhook não chegou,
		// tentamos com o próprio order_nsu — a API rejeita se ainda não houver transação.
		if ( '' === $transaction_nsu ) {
			$transaction_nsu = WC_Gateway_InfinitePay::sanitize_transaction_nsu( $order_nsu );
		}

		$expected_slug = (string) $order->get_meta( WC_Gateway_InfinitePay::META_EXPECTED_SLUG );
		if ( '' !== $expected_slug && '' !== $invoice_slug && ! hash_equals( $expected_slug, $invoice_slug ) ) {
			WC_InfinitePay_Logger::error(
				sprintf( 'verify_order: slug divergente pedido #%d — esperado=%s recebido=%s (seguindo)', $order->get_id(), $expected_slug, $invoice_slug )
			);
		}

		$check = WC_InfinitePay_API::check_payment( $handle, $order_nsu, $transaction_nsu, $invoice_slug );

		$expected_cents = WC_Gateway_InfinitePay::to_cents( (float) $order->get_total() );
		$pending_raw    = (string) $order->get_meta( self::META_PENDING );
		$pending        = json_decode( $pending_raw, true );
		$pending_amount = 0;
		if ( is_array( $pending ) ) {
			$pending_amount = max( (int) ( $pending['amount'] ?? 0 ), (int) ( $pending['paid_amount'] ?? 0 ) );
			if ( '' === $receipt_url && ! empty( $pending['receipt_url'] ) ) {
				$receipt_url = (string) $pending['receipt_url'];
			}
			if ( '' === $capture_method && ! empty( $pending['capture_method'] ) ) {
				$capture_method = (string) $pending['capture_method'];
			}
		}

		$verified_paid   = $check['success'] && ! empty( $check['data']['paid'] ) && ! empty( $check['data']['success'] );
		$verified_amount = isset( $check['data']['amount'] ) ? (int) $check['data']['amount'] : 0;

		if ( ! $verified_paid && $pending_amount >= $expected_cents && $expected_cents > 0 ) {
			$verified_paid   = true;
			$verified_amount = $pending_amount;
			WC_InfinitePay_Logger::info(
				sprintf( 'Pedido #%d confirmado pelo webhook gravado (payment_check não confirmou).', $order->get_id() )
			);
		}

		if ( ! $verified_paid ) {
			if ( ! $check['success'] ) {
				return [ 'status' => 'error', 'message' => $check['error'] ];
			}
			return [
				'status'  => 'pending',
				'message' => __( 'A InfinitePay ainda não confirma este pagamento. O cron tenta de novo a cada 5 minutos.', 'woo-atomti-infinitypay' ),
			];
		}

		if ( $verified_amount > 0 && $verified_amount < $expected_cents ) {
			$order->update_status(
				'on-hold',
				sprintf(
					/* translators: 1: valor esperado, 2: valor recebido */
					__( 'InfinitePay: valor divergente. Esperado R$ %1$s / recebido R$ %2$s.', 'woo-atomti-infinitypay' ),
					number_format( $expected_cents / 100, 2, ',', '.' ),
					number_format( $verified_amount / 100, 2, ',', '.' )
				)
			);
			return [ 'status' => 'refused', 'message' => __( 'Valor divergente do pedido.', 'woo-atomti-infinitypay' ) ];
		}

		WC_InfinitePay_Webhook::complete_order(
			$order,
			[
				'transaction_nsu' => $transaction_nsu,
				'invoice_slug'    => $invoice_slug,
				'capture_method'  => $capture_method ?: (string) ( $check['data']['capture_method'] ?? '' ),
				'installments'    => (int) ( $check['data']['installments'] ?? 1 ),
				'paid_amount'     => (int) ( $check['data']['paid_amount'] ?? 0 ) ?: $pending_amount,
				'receipt_url'     => $receipt_url,
			]
		);

		$source = $context['source'] ?? 'reconciler';
		WC_InfinitePay_Logger::info(
			sprintf( 'Pedido #%d confirmado via %s.', $order->get_id(), $source )
		);

		return [ 'status' => 'confirmed', 'message' => __( 'Pagamento confirmado.', 'woo-atomti-infinitypay' ) ];
	}
}
