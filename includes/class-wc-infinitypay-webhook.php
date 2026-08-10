<?php
/**
 * Recebe notificações (webhook) da InfinitePay e reconcilia o pedido.
 *
 * Como a InfinitePay não fornece assinatura no webhook, este handler
 * NUNCA confia apenas no corpo do POST recebido. Após parsear o payload,
 * consultamos POST /payment_check para confirmar o pagamento real. Só então
 * o pedido é marcado como pago.
 *
 * @package WooAtomtiInfinitePay
 */

defined( 'ABSPATH' ) || exit;

class WC_InfinitePay_Webhook {

	private const WC_API_SLUG          = 'infinitepay_webhook';
	private const MAX_BODY_BYTES       = 32 * 1024;   // 32 KB é mais que suficiente.
	private const MAX_LOG_BYTES        = 2048;
	private const RATE_LIMIT_MAX       = 60;          // 60 requisições
	private const RATE_LIMIT_WINDOW    = 60;          // por 60 segundos por IP

	public static function init(): void {
		add_action( 'woocommerce_api_' . self::WC_API_SLUG, [ __CLASS__, 'handle' ] );
	}

	public static function get_url(): string {
		return WC()->api_request_url( self::WC_API_SLUG );
	}

	/**
	 * Endpoint HTTP público. Deve responder rapidamente (<1s).
	 *
	 * Ordem: rate limit → tamanho → JSON válido → allowlist IP → formato dos IDs →
	 * pedido → slug esperado → idempotência → payment_check → amount → complete.
	 */
	public static function handle(): void {
		// 0) Impede que qualquer camada cacheie a resposta do endpoint.
		WC_InfinitePay_Cache::send_nocache_headers();

		// 1) Rate limit por IP.
		if ( ! self::check_rate_limit() ) {
			self::respond( 429, 'too many requests' );
			return;
		}

		// 2) Allowlist opcional de IPs (via filter).
		if ( ! self::is_ip_allowed() ) {
			WC_InfinitePay_Logger::error( 'Webhook: IP não autorizado ' . self::get_client_ip() );
			self::respond( 403, 'forbidden' );
			return;
		}

		// 3) Corpo do request.
		$raw = self::read_body();
		if ( '' === $raw ) {
			self::respond( 400, 'empty body' );
			return;
		}

		WC_InfinitePay_Logger::info( 'Webhook recebido: ' . self::truncate_for_log( $raw ) );

		$payload = json_decode( $raw, true );
		if ( ! is_array( $payload ) ) {
			self::respond( 400, 'invalid json' );
			return;
		}

		// 4) Sanitização com validação estrita de formato.
		$order_nsu       = WC_Gateway_InfinitePay::sanitize_order_nsu( isset( $payload['order_nsu'] ) ? (string) $payload['order_nsu'] : '' );
		$transaction_nsu = WC_Gateway_InfinitePay::sanitize_transaction_nsu( isset( $payload['transaction_nsu'] ) ? (string) $payload['transaction_nsu'] : '' );
		$invoice_slug    = WC_Gateway_InfinitePay::sanitize_slug( isset( $payload['invoice_slug'] ) ? (string) $payload['invoice_slug'] : '' );
		$paid_amount     = isset( $payload['paid_amount'] ) ? (int) $payload['paid_amount'] : 0;
		$amount          = isset( $payload['amount'] ) ? (int) $payload['amount'] : 0;
		$installments    = isset( $payload['installments'] ) ? (int) $payload['installments'] : 1;
		$capture_method_raw = isset( $payload['capture_method'] ) ? (string) $payload['capture_method'] : '';
		$capture_method  = in_array( $capture_method_raw, [ 'pix', 'credit_card' ], true ) ? $capture_method_raw : '';
		$receipt_url_raw = isset( $payload['receipt_url'] ) ? (string) $payload['receipt_url'] : '';
		$receipt_url     = self::sanitize_https_url( $receipt_url_raw );

		if ( '' === $order_nsu || '' === $transaction_nsu || '' === $invoice_slug ) {
			WC_InfinitePay_Logger::error( 'Webhook: campos ausentes ou formato inválido.' );
			self::respond( 400, 'invalid fields' );
			return;
		}

		// 5) Pedido.
		$order = self::find_order_by_nsu( $order_nsu );
		if ( ! $order instanceof WC_Order ) {
			WC_InfinitePay_Logger::error( 'Webhook: pedido não encontrado para order_nsu=' . $order_nsu );
			self::respond( 400, 'order not found' );
			return;
		}

		// 5.1) O pedido tem que ter sido criado por um gateway InfinitePay
		// (evita que outros pedidos com meta acidentalmente batida sejam alvo).
		$method = (string) $order->get_payment_method();
		if ( ! in_array( $method, [ 'infinitepay_pix', 'infinitepay_credit' ], true ) ) {
			WC_InfinitePay_Logger::error(
				sprintf( 'Webhook: pedido #%d não pertence a gateway InfinitePay (%s).', $order->get_id(), $method )
			);
			self::respond( 400, 'wrong gateway' );
			return;
		}

		// 6) Valida o slug contra o que gravamos quando criamos o link.
		$expected_slug = (string) $order->get_meta( WC_Gateway_InfinitePay::META_EXPECTED_SLUG );
		if ( '' !== $expected_slug && ! hash_equals( $expected_slug, $invoice_slug ) ) {
			WC_InfinitePay_Logger::error(
				sprintf( 'Webhook: slug divergente pedido #%d — esperado=%s recebido=%s', $order->get_id(), $expected_slug, $invoice_slug )
			);
			self::respond( 400, 'slug mismatch' );
			return;
		}

		// 7) Idempotência.
		$stored_nsu = (string) $order->get_meta( WC_Gateway_InfinitePay::META_TRANSACTION_NSU );
		if ( '' !== $stored_nsu && hash_equals( $stored_nsu, $transaction_nsu ) && $order->is_paid() ) {
			WC_InfinitePay_Logger::info( sprintf( 'Webhook duplicado ignorado para pedido #%d.', $order->get_id() ) );
			self::respond( 200, 'ok' );
			return;
		}

		$handle = WC_Gateway_InfinitePay::normalize_handle( (string) get_option( 'woo_atomti_infinitepay_handle', '' ) );
		if ( '' === $handle ) {
			WC_InfinitePay_Logger::error( 'Webhook: handle não configurado.' );
			self::respond( 400, 'gateway not configured' );
			return;
		}

		// 8) FONTE DE VERDADE: consultar payment_check antes de confirmar.
		$check = WC_InfinitePay_API::check_payment( $handle, $order_nsu, $transaction_nsu, $invoice_slug );

		if ( ! $check['success'] ) {
			WC_InfinitePay_Logger::error(
				sprintf( 'Webhook: payment_check falhou para pedido #%d: %s', $order->get_id(), $check['error'] )
			);

			WC_InfinitePay_Reconciler::enqueue_for_retry(
				$order,
				[
					'transaction_nsu' => $transaction_nsu,
					'invoice_slug'    => $invoice_slug,
					'capture_method'  => $capture_method,
					'receipt_url'     => $receipt_url,
					'installments'    => $installments,
					'paid_amount'     => $paid_amount,
					'amount'          => $amount,
				]
			);

			self::respond( 400, 'payment_check failed' );
			return;
		}

		$verified_paid    = ! empty( $check['data']['paid'] );
		$verified_success = ! empty( $check['data']['success'] );
		$verified_amount  = isset( $check['data']['amount'] ) ? (int) $check['data']['amount'] : $amount;
		$verified_paid_amt = isset( $check['data']['paid_amount'] ) ? (int) $check['data']['paid_amount'] : $paid_amount;

		if ( ! $verified_success || ! $verified_paid ) {
			$order->add_order_note( __( 'InfinitePay: webhook recebido, mas payment_check indica não pago.', 'woo-atomti-infinitypay' ) );
			$order->save();
			self::respond( 200, 'ok' );
			return;
		}

		// 9) Valida amount.
		$expected_cents = WC_Gateway_InfinitePay::to_cents( (float) $order->get_total() );
		if ( $verified_amount < $expected_cents ) {
			WC_InfinitePay_Logger::error(
				sprintf(
					'Webhook: valor divergente pedido #%d — esperado %d, recebido %d',
					$order->get_id(),
					$expected_cents,
					$verified_amount
				)
			);
			$order->update_status(
				'on-hold',
				sprintf(
					/* translators: 1: valor esperado, 2: valor recebido */
					__( 'InfinitePay: valor divergente. Esperado R$ %1$s / recebido R$ %2$s. Verifique manualmente.', 'woo-atomti-infinitypay' ),
					number_format( $expected_cents / 100, 2, ',', '.' ),
					number_format( $verified_amount / 100, 2, ',', '.' )
				)
			);
			self::respond( 200, 'ok' );
			return;
		}

		// 10) Sucesso.
		self::complete_order(
			$order,
			[
				'transaction_nsu' => $transaction_nsu,
				'invoice_slug'    => $invoice_slug,
				'capture_method'  => $capture_method ?: (string) ( $check['data']['capture_method'] ?? '' ),
				'installments'    => $installments ?: (int) ( $check['data']['installments'] ?? 1 ),
				'paid_amount'     => $verified_paid_amt,
				'receipt_url'     => $receipt_url,
			]
		);

		self::respond( 200, 'ok' );
	}

	/**
	 * Lê o body limitado a MAX_BODY_BYTES para evitar consumo excessivo de memória.
	 */
	private static function read_body(): string {
		$raw = file_get_contents( 'php://input', false, null, 0, self::MAX_BODY_BYTES + 1 );
		if ( ! is_string( $raw ) ) {
			return '';
		}
		if ( strlen( $raw ) > self::MAX_BODY_BYTES ) {
			WC_InfinitePay_Logger::error( 'Webhook: body excede tamanho máximo permitido.' );
			return '';
		}
		return $raw;
	}

	private static function truncate_for_log( string $value ): string {
		if ( strlen( $value ) <= self::MAX_LOG_BYTES ) {
			return $value;
		}
		return substr( $value, 0, self::MAX_LOG_BYTES ) . '…[truncated]';
	}

	private static function sanitize_https_url( string $url ): string {
		if ( '' === $url ) {
			return '';
		}
		$url = esc_url_raw( $url );
		if ( '' === $url ) {
			return '';
		}
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		if ( 'https' !== $scheme && 'http' !== $scheme ) {
			return '';
		}
		return $url;
	}

	private static function get_client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
		if ( '' === $ip ) {
			return '0.0.0.0';
		}
		return preg_replace( '/[^0-9a-fA-F:\.]/', '', $ip ) ?: '0.0.0.0';
	}

	/**
	 * Rate limit atômico. Em ambientes com object cache externo (Redis/Memcached)
	 * usa wp_cache_add + wp_cache_incr; sem object cache, cai para transient.
	 */
	private static function check_rate_limit(): bool {
		$ip    = self::get_client_ip();
		$count = WC_InfinitePay_Cache::atomic_hit( 'webhook_ip_' . $ip, self::RATE_LIMIT_WINDOW );
		$max   = (int) apply_filters( 'woo_atomti_infinitepay_webhook_rate_limit', self::RATE_LIMIT_MAX, $ip );

		if ( $count > $max ) {
			WC_InfinitePay_Logger::error( sprintf( 'Webhook: rate limit atingido para IP %s (%d hits)', $ip, $count ) );
			return false;
		}
		return true;
	}

	/**
	 * Allowlist opcional. Vazio = qualquer IP passa (padrão, já que a
	 * InfinitePay não publica seus IPs de saída).
	 *
	 * @return bool
	 */
	private static function is_ip_allowed(): bool {
		$allowed = apply_filters( 'woo_atomti_infinitepay_webhook_ip_allowlist', [] );
		if ( ! is_array( $allowed ) || empty( $allowed ) ) {
			return true;
		}
		$ip = self::get_client_ip();
		foreach ( $allowed as $entry ) {
			$entry = trim( (string) $entry );
			if ( '' !== $entry && hash_equals( $entry, $ip ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Confirma o pedido no WooCommerce (payment_complete + metadados + nota).
	 *
	 * Usa lock via option para eliminar race condition entre webhook e retorno
	 * do cliente chegando ao mesmo tempo. O lock expira em 30s.
	 *
	 * @param WC_Order $order
	 * @param array    $tx
	 */
	public static function complete_order( WC_Order $order, array $tx ): void {
		$lock_name = 'order_' . $order->get_id();

		// Lock atômico via INSERT IGNORE — protege contra webhook + return chegando juntos.
		if ( ! WC_InfinitePay_Cache::try_lock( $lock_name, 30 ) ) {
			WC_InfinitePay_Logger::info(
				sprintf( 'Pedido #%d ignorado: outro processo está finalizando.', $order->get_id() )
			);
			return;
		}

		try {
			// Recarrega o pedido para pegar o estado mais recente e evitar
			// sobrescrever meta que outro processo acabou de gravar.
			$fresh = wc_get_order( $order->get_id() );
			if ( ! $fresh instanceof WC_Order ) {
				return;
			}
			$order = $fresh;

			// Se outro processo já pagou o pedido, apenas garante que as metas
			// estejam gravadas mas não duplica a nota nem chama payment_complete.
			$already_paid = $order->is_paid();

			$order->update_meta_data( WC_Gateway_InfinitePay::META_TRANSACTION_NSU, $tx['transaction_nsu'] );
			$order->update_meta_data( WC_Gateway_InfinitePay::META_INVOICE_SLUG, $tx['invoice_slug'] );
			if ( ! empty( $tx['capture_method'] ) ) {
				$order->update_meta_data( WC_Gateway_InfinitePay::META_CAPTURE_METHOD, $tx['capture_method'] );
			}
			if ( ! empty( $tx['receipt_url'] ) ) {
				$order->update_meta_data( WC_Gateway_InfinitePay::META_RECEIPT_URL, $tx['receipt_url'] );
			}
			if ( isset( $tx['paid_amount'] ) ) {
				$order->update_meta_data( WC_Gateway_InfinitePay::META_PAID_AMOUNT, (int) $tx['paid_amount'] );
			}

			// Limpa marcação de retry pendente, se houver.
			$order->delete_meta_data( WC_InfinitePay_Reconciler::META_PENDING );
			$order->delete_meta_data( WC_InfinitePay_Reconciler::META_RETRY_COUNT );

			if ( ! $already_paid ) {
				$method_label = 'pix' === ( $tx['capture_method'] ?? '' )
					? __( 'Pix', 'woo-atomti-infinitypay' )
					: __( 'Cartão de Crédito', 'woo-atomti-infinitypay' );

				$installments = max( 1, (int) ( $tx['installments'] ?? 1 ) );
				$parcel       = $installments > 1
					? sprintf( __( ' em %dx', 'woo-atomti-infinitypay' ), $installments )
					: '';

				$note = sprintf(
					/* translators: 1: método, 2: parcelas, 3: transaction_nsu, 4: link do comprovante */
					__( 'InfinitePay: pagamento confirmado via %1$s%2$s. Transação %3$s. Comprovante: %4$s', 'woo-atomti-infinitypay' ),
					$method_label,
					$parcel,
					$tx['transaction_nsu'],
					$tx['receipt_url'] ?: __( '(não informado)', 'woo-atomti-infinitypay' )
				);

				$order->payment_complete( $tx['transaction_nsu'] );
				$order->add_order_note( $note );
			}

			$order->save();

			WC_InfinitePay_Logger::info(
				sprintf(
					'Pedido #%d %s — transaction_nsu=%s método=%s',
					$order->get_id(),
					$already_paid ? 'já pago, metas atualizadas' : 'confirmado',
					$tx['transaction_nsu'],
					$tx['capture_method'] ?? ''
				)
			);
		} finally {
			WC_InfinitePay_Cache::release_lock( $lock_name );
		}
	}

	/**
	 * Busca pedido pelo order_nsu que gravamos como meta. Usa meta_query para ser
	 * compatível com HPOS.
	 */
	public static function find_order_by_nsu( string $order_nsu ): ?WC_Order {
		$orders = wc_get_orders(
			[
				'limit'      => 1,
				'return'     => 'objects',
				'meta_query' => [
					[
						'key'     => WC_Gateway_InfinitePay::META_ORDER_NSU,
						'value'   => $order_nsu,
						'compare' => '=',
					],
				],
			]
		);

		if ( is_array( $orders ) && ! empty( $orders ) && $orders[0] instanceof WC_Order ) {
			return $orders[0];
		}

		// Fallback pelo pattern "wc-<id>-<hash>" caso a meta_query falhe.
		if ( preg_match( '/^wc-(\d+)-/', $order_nsu, $m ) ) {
			$order = wc_get_order( (int) $m[1] );
			if ( $order instanceof WC_Order ) {
				$stored = (string) $order->get_meta( WC_Gateway_InfinitePay::META_ORDER_NSU );
				if ( $stored === $order_nsu ) {
					return $order;
				}
			}
		}

		return null;
	}

	private static function respond( int $status, string $message ): void {
		status_header( $status );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		echo wp_json_encode( [ 'status' => $status, 'message' => $message ] );
		exit;
	}
}
