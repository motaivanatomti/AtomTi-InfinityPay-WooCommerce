<?php
/**
 * Recebe notificações (webhook) da InfinitePay e reconcilia o pedido.
 *
 * A documentação oficial dispara este webhook somente quando o pagamento
 * já foi aprovado. payment_check é usado como confirmação extra; se atrasar,
 * o pedido mesmo assim é marcado como pago quando order_nsu e valor batem.
 *
 * @package WooAtomtiInfinitePay
 */

defined( 'ABSPATH' ) || exit;

class WC_InfinitePay_Webhook {

	private const WC_API_SLUG          = 'infinitepay_webhook';
	private const MAX_BODY_BYTES       = 32 * 1024;   // 32 KB é mais que suficiente.
	private const MAX_LOG_BYTES        = 2048;
	private const RATE_LIMIT_MAX       = 180;         // 180 requisições
	private const RATE_LIMIT_WINDOW    = 60;          // por 60 segundos por IP

	private const PING_TRANSIENT = 'woo_atomti_infinitepay_webhook_ping';

	public static function init(): void {
		add_action( 'woocommerce_api_' . self::WC_API_SLUG, [ __CLASS__, 'handle' ] );
		add_action( 'rest_api_init', [ __CLASS__, 'register_rest_route' ] );
		add_filter( 'rest_pre_dispatch', [ __CLASS__, 'rest_pre_dispatch' ], 10, 3 );
	}

	public static function register_rest_route(): void {
		register_rest_route(
			'woo-atomti-infinitepay/v1',
			'/webhook',
			[
				'methods'             => [ 'GET', 'POST' ],
				'callback'            => [ __CLASS__, 'rest_handle' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	/**
	 * URL enviada no POST /links.
	 *
	 * Path /wc-api/infinitepay_webhook (sem query). A InfinitePay/alguns
	 * clientes HTTP descartam a query string e POSTam só no path — com
	 * ?wc-api= o POST caía na homepage (HTTP 200 HTML) e o pedido nunca
	 * era marcado como pago.
	 */
	public static function get_url(): string {
		if ( (string) get_option( 'permalink_structure' ) !== '' ) {
			return self::pretty_url();
		}
		return self::legacy_url();
	}

	public static function pretty_url(): string {
		$base = home_url( '/wc-api/' . self::WC_API_SLUG );
		$home_https = 'https' === wp_parse_url( $base, PHP_URL_SCHEME );
		if ( is_ssl() || $home_https ) {
			$base = set_url_scheme( $base, 'https' );
		}
		return untrailingslashit( $base );
	}

	public static function rest_url_path(): string {
		$url = rest_url( 'woo-atomti-infinitepay/v1/webhook' );
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}
		$home_https = 'https' === wp_parse_url( home_url( '/' ), PHP_URL_SCHEME );
		if ( is_ssl() || $home_https ) {
			$url = set_url_scheme( $url, 'https' );
		}
		return $url;
	}

	public static function legacy_url(): string {
		$base = trailingslashit( home_url( '/' ) );
		$home_https = 'https' === wp_parse_url( $base, PHP_URL_SCHEME );
		if ( is_ssl() || $home_https ) {
			$base = set_url_scheme( $base, 'https' );
		}
		return add_query_arg( 'wc-api', self::WC_API_SLUG, $base );
	}

	public static function rest_handle( $request ) {
		WC_InfinitePay_Cache::send_nocache_headers();
		if ( $request instanceof WP_REST_Request && 'GET' === $request->get_method() ) {
			return new WP_REST_Response( self::health_payload(), 200 );
		}
		$raw = '';
		$params = [];
		if ( $request instanceof WP_REST_Request ) {
			$raw    = (string) $request->get_body();
			$params = $request->get_json_params();
			if ( ! is_array( $params ) || empty( $params ) ) {
				$params = $request->get_params();
			}
		}
		$result = self::process( $raw, is_array( $params ) ? $params : null );
		$ok     = $result['status'] >= 200 && $result['status'] < 300;
		return new WP_REST_Response(
			[
				'success' => $ok,
				'message' => $ok ? null : $result['message'],
			],
			$result['status']
		);
	}

	/**
	 * Intercepta POST no REST antes do parser JSON do WP. Corpo vazio/não-JSON
	 * gerava rest_invalid_json e a InfinitePay parava de reenviar.
	 *
	 * @param mixed            $result
	 * @param WP_REST_Server   $server
	 * @param WP_REST_Request  $request
	 * @return mixed
	 */
	public static function rest_pre_dispatch( $result, $server, $request ) {
		if ( null !== $result ) {
			return $result;
		}
		if ( ! $request instanceof WP_REST_Request ) {
			return $result;
		}
		if ( '/woo-atomti-infinitepay/v1/webhook' !== $request->get_route() ) {
			return $result;
		}
		if ( 'POST' !== strtoupper( (string) $request->get_method() ) ) {
			return $result;
		}

		WC_InfinitePay_Cache::send_nocache_headers();
		$raw = (string) $request->get_body();
		if ( '' === $raw && isset( $GLOBALS['woo_atomti_infinitepay_raw_body'] ) ) {
			$raw = (string) $GLOBALS['woo_atomti_infinitepay_raw_body'];
		}
		$processed = self::process( $raw, null );
		$ok        = $processed['status'] >= 200 && $processed['status'] < 300;
		return new WP_REST_Response(
			[
				'success' => $ok,
				'message' => $ok ? null : $processed['message'],
			],
			$processed['status']
		);
	}

	/**
	 * Endpoint HTTP público (wc-api). A doc pede resposta < 1s: 200 = ok, 400 = retry.
	 */
	public static function handle(): void {
		WC_InfinitePay_Cache::send_nocache_headers();
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) );
		if ( 'GET' === $method || 'HEAD' === $method ) {
			status_header( 200 );
			header( 'Content-Type: application/json; charset=utf-8' );
			echo wp_json_encode( self::health_payload() );
			exit;
		}
		$raw    = self::read_body();
		$result = self::process( $raw, null );
		self::respond( $result['status'], $result['message'] );
	}

	/**
	 * @return array{success:bool,active:bool,plugin:string,version:string}
	 */
	public static function health_payload(): array {
		return [
			'success' => true,
			'active'  => true,
			'plugin'  => 'woo-atomti-infinitypay',
			'version' => defined( 'WOO_ATOMTI_INFINITEPAY_VERSION' ) ? WOO_ATOMTI_INFINITEPAY_VERSION : '',
		];
	}

	public static function host_is_private(): bool {
		$host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		if ( '' === $host ) {
			return true;
		}
		if ( in_array( $host, [ 'localhost', '127.0.0.1', '::1' ], true ) ) {
			return true;
		}
		if ( preg_match( '/\.(local|test|localhost)$/', $host ) ) {
			return true;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
			return false === filter_var( $host, FILTER_VALIDATE_IP, $flags );
		}
		return false;
	}

	/**
	 * Site público + endpoint respondendo {active:true}. Sem isso a InfinitePay
	 * não consegue avisar o pagamento.
	 *
	 * @return array{ok:bool,message:string,url:string}
	 */
	public static function ping(): array {
		$url = self::get_url();
		if ( self::host_is_private() ) {
			return [
				'ok'      => false,
				'url'     => $url,
				'message' => __( 'Este WordPress está em localhost. A InfinitePay não alcança o webhook daqui. Suba o plugin para o site público (ex: keypc.com.br).', 'woo-atomti-infinitypay' ),
			];
		}

		$cached = get_transient( self::PING_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['ok'] ) ) {
			return $cached;
		}

		$try_urls = array_values(
			array_unique(
				array_filter(
					[
						$url,
						self::pretty_url(),
						self::legacy_url(),
						self::rest_url_path(),
					]
				)
			)
		);

		$last = [
			'ok'      => false,
			'url'     => $url,
			'message' => __( 'Webhook inacessível.', 'woo-atomti-infinitypay' ),
		];

		foreach ( $try_urls as $try ) {
			$response = wp_remote_get(
				$try,
				[
					'timeout'   => 8,
					'sslverify' => true,
					'headers'   => [
						'Accept'        => 'application/json',
						'Cache-Control' => 'no-cache',
					],
				]
			);
			if ( is_wp_error( $response ) ) {
				$last = [
					'ok'      => false,
					'url'     => $try,
					'message' => sprintf(
						__( 'Webhook %1$s inacessível: %2$s', 'woo-atomti-infinitypay' ),
						$try,
						$response->get_error_message()
					),
				];
				continue;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$ok   = 200 === $code
				&& is_array( $body )
				&& ! empty( $body['success'] )
				&& ! empty( $body['active'] );
			if ( $ok ) {
				$result = [
					'ok'      => true,
					'url'     => $try,
					'message' => sprintf(
						__( 'Webhook ativo: %s', 'woo-atomti-infinitypay' ),
						$try
					),
				];
				set_transient( self::PING_TRANSIENT, $result, 10 * MINUTE_IN_SECONDS );
				return $result;
			}
			$last = [
				'ok'      => false,
				'url'     => $try,
				'message' => sprintf(
					__( 'Webhook %1$s respondeu HTTP %2$d (%3$s). Sem isso a InfinitePay não marca o pedido como pago. Confira permalink, LiteSpeed, All In One WP Security e se a versão 1.0.3+ está no site público.', 'woo-atomti-infinitypay' ),
					$try,
					$code,
					is_array( $body ) ? (string) wp_json_encode( $body ) : substr( (string) wp_remote_retrieve_body( $response ), 0, 180 )
				),
			];
		}

		set_transient( self::PING_TRANSIENT, $last, 2 * MINUTE_IN_SECONDS );
		return $last;
	}

	public static function is_ready(): bool {
		if ( self::host_is_private() ) {
			return true;
		}
		$ping = self::ping();
		return ! empty( $ping['ok'] );
	}

	public static function clear_ping_cache(): void {
		delete_transient( self::PING_TRANSIENT );
	}

	/**
	 * @return array{status:int,message:string}
	 */
	private static function process( string $raw, ?array $preparsed ): array {
		if ( ! self::check_rate_limit() ) {
			// A doc só prevê 200 ou 400. 429 faria a InfinitePay parar de reenviar.
			return [ 'status' => 400, 'message' => 'too many requests' ];
		}

		if ( ! self::is_ip_allowed() ) {
			WC_InfinitePay_Logger::error( 'Webhook: IP não autorizado ' . self::get_client_ip() );
			return [ 'status' => 403, 'message' => 'forbidden' ];
		}

		$payload = is_array( $preparsed ) && ! empty( $preparsed ) ? $preparsed : null;
		if ( null === $payload ) {
			if ( '' === $raw && ! empty( $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$payload = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			} else {
				$decoded = json_decode( $raw, true );
				$payload = is_array( $decoded ) ? $decoded : null;
			}
		}

		if ( ! is_array( $payload ) || empty( $payload ) ) {
			return [ 'status' => 400, 'message' => 'empty body' ];
		}

		$payload = self::unwrap_payload( $payload );

		WC_InfinitePay_Logger::info( 'Webhook recebido: ' . self::truncate_for_log( $raw !== '' ? $raw : (string) wp_json_encode( $payload ) ) );

		$order_nsu       = WC_Gateway_InfinitePay::sanitize_order_nsu( self::payload_string( $payload, [ 'order_nsu', 'orderNsu', 'orderNSU' ] ) );
		$transaction_nsu = WC_Gateway_InfinitePay::sanitize_transaction_nsu( self::payload_string( $payload, [ 'transaction_nsu', 'transactionNsu', 'transactionNSU', 'nsu' ] ) );
		$invoice_slug    = WC_Gateway_InfinitePay::sanitize_slug( self::payload_string( $payload, [ 'invoice_slug', 'slug', 'invoiceSlug' ] ) );
		if ( WC_Gateway_InfinitePay::is_lenc_token( $invoice_slug ) || WC_Gateway_InfinitePay::slug_is_handle( $invoice_slug ) ) {
			$invoice_slug = '';
		}
		$paid_amount     = (int) self::payload_number( $payload, [ 'paid_amount', 'paidAmount' ] );
		$amount          = (int) self::payload_number( $payload, [ 'amount' ] );
		$installments    = (int) self::payload_number( $payload, [ 'installments' ] );
		$installments    = $installments > 0 ? $installments : 1;
		$capture_method_raw = self::payload_string( $payload, [ 'capture_method', 'captureMethod' ] );
		$capture_method  = in_array( $capture_method_raw, [ 'pix', 'credit_card' ], true ) ? $capture_method_raw : '';
		$receipt_url     = self::sanitize_https_url( self::payload_string( $payload, [ 'receipt_url', 'receiptUrl' ] ) );

		if ( '' === $order_nsu || ( '' === $transaction_nsu && '' === $invoice_slug ) ) {
			WC_InfinitePay_Logger::error( 'Webhook: order_nsu/transaction_nsu/slug ausentes ou formato inválido. Keys=' . implode( ',', array_keys( $payload ) ) );
			return [ 'status' => 400, 'message' => 'invalid fields' ];
		}

		$order = self::find_order_by_nsu( $order_nsu );
		if ( ! $order instanceof WC_Order ) {
			WC_InfinitePay_Logger::error( 'Webhook: pedido não encontrado para order_nsu=' . $order_nsu );
			return [ 'status' => 400, 'message' => 'order not found' ];
		}

		$method = (string) $order->get_payment_method();
		if ( ! in_array( $method, [ 'infinitepay_pix', 'infinitepay_credit' ], true ) ) {
			WC_InfinitePay_Logger::error(
				sprintf( 'Webhook: pedido #%d não pertence a gateway InfinitePay (%s).', $order->get_id(), $method )
			);
			return [ 'status' => 400, 'message' => 'wrong gateway' ];
		}

		if ( '' === $invoice_slug ) {
			$resolved = WC_Gateway_InfinitePay::resolve_order_slug( $order );
			if ( WC_Gateway_InfinitePay::is_invoice_slug( $resolved ) ) {
				$invoice_slug = $resolved;
			}
		}

		$expected_slug = (string) $order->get_meta( WC_Gateway_InfinitePay::META_EXPECTED_SLUG );
		if ( '' !== $expected_slug && '' !== $invoice_slug && ! hash_equals( $expected_slug, $invoice_slug ) ) {
			// Não bloqueia: o order_nsu já amarra o pedido. expected_slug às vezes sai
			// errado (URL de checkout = handle). payment_check / valor confirmam.
			WC_InfinitePay_Logger::error(
				sprintf( 'Webhook: slug divergente pedido #%d — esperado=%s recebido=%s (seguindo mesmo assim)', $order->get_id(), $expected_slug, $invoice_slug )
			);
		}

		if ( $order->is_paid() ) {
			$order->update_meta_data( WC_Gateway_InfinitePay::META_TRANSACTION_NSU, $transaction_nsu );
			if ( WC_Gateway_InfinitePay::is_invoice_slug( $invoice_slug ) ) {
				$order->update_meta_data( WC_Gateway_InfinitePay::META_INVOICE_SLUG, $invoice_slug );
			}
			if ( '' !== $receipt_url ) {
				$order->update_meta_data( WC_Gateway_InfinitePay::META_RECEIPT_URL, $receipt_url );
			}
			$order->save();
			return [ 'status' => 200, 'message' => 'ok' ];
		}

		$tx = [
			'transaction_nsu' => $transaction_nsu,
			'invoice_slug'    => $invoice_slug,
			'capture_method'  => $capture_method,
			'receipt_url'     => $receipt_url,
			'installments'    => $installments,
			'paid_amount'     => $paid_amount,
			'amount'          => $amount,
		];

		// Grava IDs oficiais na hora (slug + transaction_nsu). O cron/admin usam depois.
		WC_InfinitePay_Reconciler::enqueue_for_retry( $order, $tx );

		$expected_cents = WC_Gateway_InfinitePay::to_cents( (float) $order->get_total() );
		$webhook_amount = max( $amount, $paid_amount );

		// Doc oficial (checkout-documentacao): o webhook SÓ dispara quando o
		// pagamento já foi aprovado. Não espera payment_check (a doc pede
		// resposta < 1s). Confirma pelo order_nsu + valor.
		if ( $webhook_amount > 0 && $expected_cents > 0 && $webhook_amount < $expected_cents ) {
			$order->update_status(
				'on-hold',
				sprintf(
					__( 'InfinitePay: valor divergente. Esperado R$ %1$s / recebido R$ %2$s. Verifique manualmente.', 'woo-atomti-infinitypay' ),
					number_format( $expected_cents / 100, 2, ',', '.' ),
					number_format( $webhook_amount / 100, 2, ',', '.' )
				)
			);
			return [ 'status' => 200, 'message' => 'ok' ];
		}

		self::complete_order(
			$order,
			[
				'transaction_nsu' => $transaction_nsu,
				'invoice_slug'    => $invoice_slug,
				'capture_method'  => $capture_method,
				'installments'    => $installments,
				'paid_amount'     => $paid_amount > 0 ? $paid_amount : $webhook_amount,
				'receipt_url'     => $receipt_url,
			]
		);

		return [ 'status' => 200, 'message' => 'ok' ];
	}

	/**
	 * Lê string em camelCase/snake_case, inclusive dentro de data{}.
	 */
	private static function payload_string( array $payload, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $payload[ $key ] ) && is_scalar( $payload[ $key ] ) ) {
				return trim( (string) $payload[ $key ] );
			}
		}
		if ( isset( $payload['data'] ) && is_array( $payload['data'] ) ) {
			return self::payload_string( $payload['data'], $keys );
		}
		return '';
	}

	/**
	 * InfinitePay às vezes envolve o JSON em data/payload/body.
	 */
	private static function unwrap_payload( array $payload ): array {
		foreach ( [ 'data', 'payload', 'body', 'result', 'webhook' ] as $wrap ) {
			if ( isset( $payload[ $wrap ] ) && is_array( $payload[ $wrap ] ) ) {
				$payload = array_merge( $payload[ $wrap ], $payload );
			}
		}
		return $payload;
	}

	private static function payload_number( array $payload, array $keys ): int {
		foreach ( $keys as $key ) {
			if ( isset( $payload[ $key ] ) && is_numeric( $payload[ $key ] ) ) {
				return (int) $payload[ $key ];
			}
		}
		if ( isset( $payload['data'] ) && is_array( $payload['data'] ) ) {
			return self::payload_number( $payload['data'], $keys );
		}
		return 0;
	}

	/**
	 * Lê o body limitado a MAX_BODY_BYTES para evitar consumo excessivo de memória.
	 */
	private static function read_body(): string {
		$raw = '';
		if ( isset( $GLOBALS['woo_atomti_infinitepay_raw_body'] ) && is_string( $GLOBALS['woo_atomti_infinitepay_raw_body'] ) ) {
			$raw = $GLOBALS['woo_atomti_infinitepay_raw_body'];
		}
		if ( '' === $raw ) {
			$from_input = file_get_contents( 'php://input', false, null, 0, self::MAX_BODY_BYTES + 1 );
			$raw        = is_string( $from_input ) ? $from_input : '';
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

			if ( ! $already_paid && $order->has_status( [ 'cancelled', 'failed' ] ) ) {
				$order->update_status(
					'pending',
					__( 'InfinitePay: pagamento confirmado. Pedido reaberto após cancelamento automático do WooCommerce.', 'woo-atomti-infinitypay' )
				);
			}

			if ( ! empty( $tx['transaction_nsu'] ) ) {
				$order->update_meta_data( WC_Gateway_InfinitePay::META_TRANSACTION_NSU, $tx['transaction_nsu'] );
			}
			if ( ! empty( $tx['invoice_slug'] ) && WC_Gateway_InfinitePay::is_invoice_slug( (string) $tx['invoice_slug'] ) ) {
				$order->update_meta_data( WC_Gateway_InfinitePay::META_INVOICE_SLUG, $tx['invoice_slug'] );
			}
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

				$order->payment_complete( ! empty( $tx['transaction_nsu'] ) ? $tx['transaction_nsu'] : '' );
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

		// Fallback: wc-{id}-{hash hex}. Exige o hash para não casar "wc-1-test".
		if ( preg_match( '/^wc-(\d+)-([a-f0-9]{8,})$/i', $order_nsu, $m ) ) {
			$order = wc_get_order( (int) $m[1] );
			if ( $order instanceof WC_Order ) {
				$stored = (string) $order->get_meta( WC_Gateway_InfinitePay::META_ORDER_NSU );
				if ( hash_equals( $stored, $order_nsu ) ) {
					return $order;
				}
			}
		}

		return null;
	}

	private static function respond( int $status, string $message ): void {
		$ok = $status >= 200 && $status < 300;
		status_header( $status );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		echo wp_json_encode(
			[
				'success' => $ok,
				'message' => $ok ? null : $message,
			]
		);
		exit;
	}
}
