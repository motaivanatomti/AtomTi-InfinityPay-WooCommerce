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
				'status'         => [ 'pending', 'on-hold', 'cancelled', 'failed' ],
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
				'status'         => [ 'pending', 'on-hold', 'cancelled', 'failed' ],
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
					$from_pending = isset( $data['invoice_slug'] ) ? (string) $data['invoice_slug'] : ( isset( $data['slug'] ) ? (string) $data['slug'] : '' );
					if ( WC_Gateway_InfinitePay::is_invoice_slug( $from_pending ) ) {
						$invoice_slug = $from_pending;
					}
				}
				if ( '' === $capture_method && ! empty( $data['capture_method'] ) ) {
					$capture_method = (string) $data['capture_method'];
				}
				if ( '' === $receipt_url && ! empty( $data['receipt_url'] ) ) {
					$receipt_url = (string) $data['receipt_url'];
				}
			}
		}

		if ( ! WC_Gateway_InfinitePay::is_invoice_slug( $invoice_slug ) && '' === $transaction_nsu ) {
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
		if ( ! WC_Gateway_InfinitePay::is_invoice_slug( $invoice_slug ) ) {
			$invoice_slug = WC_Gateway_InfinitePay::resolve_order_slug( $order );
		}

		$order_nsu = (string) $order->get_meta( WC_Gateway_InfinitePay::META_ORDER_NSU );

		$pending_raw = (string) $order->get_meta( self::META_PENDING );
		$pending     = json_decode( $pending_raw, true );
		if ( is_array( $pending ) ) {
			if ( ! WC_Gateway_InfinitePay::is_invoice_slug( $invoice_slug ) ) {
				$from_pending = WC_Gateway_InfinitePay::sanitize_slug(
					(string) ( $pending['invoice_slug'] ?? $pending['slug'] ?? '' )
				);
				if ( WC_Gateway_InfinitePay::is_invoice_slug( $from_pending ) ) {
					$invoice_slug = $from_pending;
				}
			}
			if ( '' === $transaction_nsu && ! empty( $pending['transaction_nsu'] ) ) {
				$transaction_nsu = WC_Gateway_InfinitePay::sanitize_transaction_nsu( (string) $pending['transaction_nsu'] );
			}
		}

		if ( 0 === strncmp( $transaction_nsu, 'wc-', 3 ) ) {
			$transaction_nsu = '';
		}

		if ( '' === $order_nsu ) {
			return [
				'status'  => 'error',
				'message' => __( 'Pedido sem Order NSU. Não é possível consultar a InfinitePay.', 'woo-atomti-infinitypay' ),
			];
		}

		if ( ! WC_Gateway_InfinitePay::is_invoice_slug( $invoice_slug ) && '' === $transaction_nsu ) {
			return [
				'status'  => 'error',
				'message' => __( 'Ainda não há slug curto da fatura nem transaction_nsu neste pedido. Eles chegam no webhook ou quando o cliente clica Continuar. O lenc da URL do checkout não serve para o payment_check. Cole os dois campos abaixo se tiver no app InfinitePay.', 'woo-atomti-infinitypay' ),
			];
		}

		if ( WC_Gateway_InfinitePay::is_invoice_slug( $invoice_slug ) ) {
			$stored = (string) $order->get_meta( WC_Gateway_InfinitePay::META_INVOICE_SLUG );
			if ( '' === $stored || WC_Gateway_InfinitePay::is_lenc_token( $stored ) ) {
				$order->update_meta_data( WC_Gateway_InfinitePay::META_INVOICE_SLUG, $invoice_slug );
				$order->save();
			}
		}

		$check = WC_InfinitePay_API::check_payment( $handle, $order_nsu, $transaction_nsu, $invoice_slug );

		$expected_cents = WC_Gateway_InfinitePay::to_cents( (float) $order->get_total() );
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

	/**
	 * Consulta payment_check sem alterar o pedido (pedidos já pagos/concluídos).
	 *
	 * @return array{status:string,message:string,reload:bool,paid:bool}
	 */
	public static function inspect_payment( WC_Order $order, string $transaction_nsu = '', string $invoice_slug = '' ): array {
		$handle = WC_Gateway_InfinitePay::normalize_handle( (string) get_option( 'woo_atomti_infinitepay_handle', '' ) );
		if ( '' === $handle ) {
			return [
				'status'  => 'error',
				'message' => __( 'InfiniteTag não configurada.', 'woo-atomti-infinitypay' ),
				'reload'  => false,
				'paid'    => false,
			];
		}

		$transaction_nsu = WC_Gateway_InfinitePay::sanitize_transaction_nsu( $transaction_nsu );
		$invoice_slug    = WC_Gateway_InfinitePay::sanitize_slug( $invoice_slug );
		$order_nsu       = (string) $order->get_meta( WC_Gateway_InfinitePay::META_ORDER_NSU );
		$woo_paid        = $order->is_paid();

		if ( ! WC_Gateway_InfinitePay::is_invoice_slug( $invoice_slug ) ) {
			$invoice_slug = WC_Gateway_InfinitePay::resolve_order_slug( $order );
		}
		if ( '' === $transaction_nsu ) {
			$transaction_nsu = WC_Gateway_InfinitePay::sanitize_transaction_nsu(
				(string) $order->get_meta( WC_Gateway_InfinitePay::META_TRANSACTION_NSU )
			);
		}
		if ( 0 === strncmp( $transaction_nsu, 'wc-', 3 ) ) {
			$transaction_nsu = '';
		}

		$has_refs = WC_Gateway_InfinitePay::is_invoice_slug( $invoice_slug ) && '' !== $transaction_nsu;

		if ( '' === $order_nsu ) {
			return [
				'status'  => 'error',
				'message' => __( 'Pedido sem Order NSU.', 'woo-atomti-infinitypay' ),
				'reload'  => false,
				'paid'    => $woo_paid,
			];
		}

		if ( ! $has_refs ) {
			if ( $woo_paid ) {
				return [
					'status'  => 'inspected',
					'message' => self::missing_refs_message( true ),
					'reload'  => false,
					'paid'    => true,
				];
			}
			$check = WC_InfinitePay_API::check_payment( $handle, $order_nsu, $transaction_nsu, $invoice_slug );
			if ( self::check_says_paid( $check ) ) {
				return [
					'status'  => 'inspected',
					'message' => self::format_check_message( $check ),
					'reload'  => false,
					'paid'    => true,
				];
			}
			return [
				'status'  => 'error',
				'message' => self::missing_refs_message( false ),
				'reload'  => false,
				'paid'    => false,
			];
		}

		$check = WC_InfinitePay_API::check_payment( $handle, $order_nsu, $transaction_nsu, $invoice_slug );
		$api_paid = self::check_says_paid( $check );

		if ( $woo_paid && ! $api_paid ) {
			return [
				'status'  => 'inspected',
				'message' => __( 'O WooCommerce já confirma este pedido como pago.', 'woo-atomti-infinitypay' )
					. "\n" . self::format_check_message( $check ),
				'reload'  => false,
				'paid'    => true,
			];
		}

		return [
			'status'  => 'inspected',
			'message' => self::format_check_message( $check ),
			'reload'  => false,
			'paid'    => $api_paid || $woo_paid,
		];
	}

	private static function check_says_paid( array $check ): bool {
		return ! empty( $check['success'] )
			&& ! empty( $check['data']['paid'] )
			&& ! empty( $check['data']['success'] );
	}

	private static function missing_refs_message( bool $woo_paid ): string {
		$core = __( 'O payment_check da InfinitePay precisa do slug curto da fatura (ex: abc123) e do transaction_nsu. Eles só chegam no webhook ou quando o cliente clica Continuar no checkout. O lenc da URL é só o token para abrir o pagamento — mandar o lenc faz a API responder success=false mesmo com o Pix pago.', 'woo-atomti-infinitypay' );
		if ( $woo_paid ) {
			return __( 'O WooCommerce já confirma este pedido como pago.', 'woo-atomti-infinitypay' )
				. "\n" . $core
				. "\n" . __( 'Pedidos antigos sem esses IDs não dá para reconsultar. Se tiver no app InfinitePay, cole slug e transaction_nsu abaixo e clique de novo.', 'woo-atomti-infinitypay' );
		}
		return $core . ' ' . __( 'Cole os dois campos abaixo ou aguarde o webhook.', 'woo-atomti-infinitypay' );
	}

	/**
	 * Texto da resposta do payment_check para o admin (sem alterar o pedido).
	 */
	public static function format_check_message( array $check ): string {
		if ( empty( $check['success'] ) ) {
			$http = isset( $check['status'] ) ? (int) $check['status'] : 0;
			$err  = (string) ( $check['error'] ?? '' );
			$bits = [];
			if ( $http > 0 ) {
				$bits[] = 'HTTP ' . $http;
			}
			if ( '' !== $err ) {
				$bits[] = $err;
			}
			if ( ! empty( $check['data'] ) && is_array( $check['data'] ) ) {
				$bits[] = WC_InfinitePay_Logger::format( self::summarize_check_data( $check['data'] ) );
			}
			return implode( "\n", $bits ) ?: __( 'A InfinitePay não respondeu.', 'woo-atomti-infinitypay' );
		}

		$data   = is_array( $check['data'] ?? null ) ? $check['data'] : [];
		$paid   = ! empty( $data['paid'] );
		$ok     = ! empty( $data['success'] );
		$amount = isset( $data['paid_amount'] ) ? (int) $data['paid_amount'] : ( isset( $data['amount'] ) ? (int) $data['amount'] : 0 );
		$lines  = [];

		if ( $paid && $ok ) {
			$lines[] = __( 'InfinitePay confirma: pago.', 'woo-atomti-infinitypay' );
		} elseif ( $paid ) {
			$lines[] = __( 'InfinitePay: paid=true (success ainda falso).', 'woo-atomti-infinitypay' );
		} else {
			$lines[] = __( 'InfinitePay não localizou esta fatura (success=false). Isso não desfaz um pedido já pago no WooCommerce.', 'woo-atomti-infinitypay' );
		}

		$lines[] = 'paid=' . ( $paid ? 'true' : 'false' ) . ' · success=' . ( $ok ? 'true' : 'false' );
		if ( $amount > 0 ) {
			$lines[] = 'valor=R$ ' . number_format( $amount / 100, 2, ',', '.' );
		}
		if ( ! empty( $data['capture_method'] ) ) {
			$lines[] = 'método=' . (string) $data['capture_method'];
		}
		if ( ! empty( $data['transaction_nsu'] ) ) {
			$lines[] = 'transaction_nsu=' . (string) $data['transaction_nsu'];
		}
		$lines[] = WC_InfinitePay_Logger::format( self::summarize_check_data( $data ) );

		return implode( "\n", $lines );
	}

	/**
	 * Remove tokens enormes (lenc) do dump exibido no metabox.
	 */
	private static function summarize_check_data( array $data ): array {
		$out = [];
		foreach ( $data as $key => $value ) {
			if ( in_array( (string) $key, [ 'slug', 'invoice_slug', 'lenc' ], true ) ) {
				continue;
			}
			if ( is_string( $value ) && strlen( $value ) > 180 ) {
				$out[ $key ] = substr( $value, 0, 48 ) . '…';
				continue;
			}
			$out[ $key ] = $value;
		}
		return $out;
	}
}
