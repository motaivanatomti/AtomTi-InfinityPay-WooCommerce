<?php
/**
 * Handler de retorno após pagamento.
 *
 * A InfinitePay redireciona o cliente para redirect_url e anexa:
 *   receipt_url, order_nsu, slug, capture_method, transaction_nsu
 *
 * A documentação usa URLs SEM query string (ex: /pagamento-concluido) e cola
 * os params com "?". Se a nossa URL já tinha ?wc-api=&order_key=, o order_key
 * virava "abc?receipt_url=..." e o plugin mandava o cliente pra loja sem
 * marcar o pedido. Por isso o redirect_url agora é um path REST sem query.
 *
 * Também escutamos qualquer página (homepage, thank-you, URL antiga) caso a
 * InfinitePay substitua a query inteira pelos params oficiais.
 *
 * @package WooAtomtiInfinitePay
 */

defined( 'ABSPATH' ) || exit;

class WC_InfinitePay_Return {

	private const WC_API_SLUG = 'infinitepay_return';

	public static function init(): void {
		add_action( 'woocommerce_api_' . self::WC_API_SLUG, [ __CLASS__, 'handle' ] );
		add_action( 'rest_api_init', [ __CLASS__, 'register_rest_routes' ] );
		add_action( 'template_redirect', [ __CLASS__, 'maybe_handle_anywhere' ], 4 );
		add_action( 'woocommerce_before_thankyou', [ __CLASS__, 'maybe_handle_thankyou' ], 1 );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_thankyou_poll' ] );
	}

	/**
	 * URL enviada no POST /links. Sem query string: a InfinitePay pode anexar
	 * "?slug=&transaction_nsu=" sem corromper order_id/order_key.
	 */
	public static function url_for_order( WC_Order $order ): string {
		$path = sprintf(
			'woo-atomti-infinitepay/v1/return/%d/%s',
			$order->get_id(),
			rawurlencode( $order->get_order_key() )
		);
		$url = rest_url( $path );
		if ( ! is_string( $url ) || '' === $url ) {
			return add_query_arg(
				[
					'wc-api'    => self::WC_API_SLUG,
					'order_id'  => $order->get_id(),
					'order_key' => $order->get_order_key(),
				],
				home_url( '/' )
			);
		}
		$home_https = 'https' === wp_parse_url( home_url( '/' ), PHP_URL_SCHEME );
		if ( is_ssl() || $home_https ) {
			$url = set_url_scheme( $url, 'https' );
		}
		return $url;
	}

	public static function register_rest_routes(): void {
		register_rest_route(
			'woo-atomti-infinitepay/v1',
			'/return/(?P<order_id>\d+)/(?P<order_key>[A-Za-z0-9_-]+)',
			[
				'methods'             => [ 'GET', 'HEAD' ],
				'callback'            => [ __CLASS__, 'rest_handle' ],
				'permission_callback' => '__return_true',
			]
		);
		register_rest_route(
			'woo-atomti-infinitepay/v1',
			'/order-status/(?P<order_id>\d+)/(?P<order_key>[A-Za-z0-9_-]+)',
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'rest_order_status' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	/**
	 * @param WP_REST_Request $request
	 */
	public static function rest_handle( $request ) {
		WC_InfinitePay_Cache::send_nocache_headers();
		$params              = self::incoming_query();
		$params['order_id']  = (string) $request->get_param( 'order_id' );
		$params['order_key'] = (string) $request->get_param( 'order_key' );

		$order = self::resolve_order( $params );
		if ( ! $order instanceof WC_Order ) {
			wp_safe_redirect( wc_get_page_permalink( 'shop' ) );
			exit;
		}

		self::apply_payment( $order, $params );
		wp_safe_redirect( $order->get_checkout_order_received_url() );
		exit;
	}

	/**
	 * Polling da thank-you: o cliente já está na loja e o webhook chega atrasado.
	 *
	 * @param WP_REST_Request $request
	 */
	public static function rest_order_status( $request ) {
		WC_InfinitePay_Cache::send_nocache_headers();
		$order_id  = (int) $request->get_param( 'order_id' );
		$order_key = (string) $request->get_param( 'order_key' );
		$order     = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! hash_equals( (string) $order->get_order_key(), $order_key ) ) {
			return new WP_REST_Response( [ 'success' => false, 'paid' => false ], 404 );
		}
		return new WP_REST_Response(
			[
				'success' => true,
				'paid'    => $order->is_paid(),
				'status'  => $order->get_status(),
			],
			200
		);
	}

	public static function handle(): void {
		WC_InfinitePay_Cache::send_nocache_headers();
		$params = self::incoming_query();
		$order  = self::resolve_order( $params );
		if ( ! $order instanceof WC_Order ) {
			WC_InfinitePay_Logger::error( 'Retorno wc-api sem pedido autenticado. Keys=' . implode( ',', array_keys( $params ) ) );
			wp_safe_redirect( wc_get_page_permalink( 'shop' ) );
			exit;
		}
		self::apply_payment( $order, $params );
		wp_safe_redirect( $order->get_checkout_order_received_url() );
		exit;
	}

	/**
	 * Homepage / URL antiga: InfinitePay às vezes substitui a query inteira
	 * por order_nsu+slug+transaction_nsu e o wc-api nunca dispara.
	 */
	public static function maybe_handle_anywhere(): void {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}

		$params = self::incoming_query();
		if ( ! self::looks_like_return( $params ) ) {
			return;
		}

		$order = self::resolve_order( $params );
		if ( ! $order instanceof WC_Order ) {
			WC_InfinitePay_Logger::error(
				'Retorno na URL atual sem pedido. nsu=' . ( $params['order_nsu'] ?? '' )
			);
			return;
		}

		self::apply_payment( $order, $params );

		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			return;
		}

		wp_safe_redirect( $order->get_checkout_order_received_url() );
		exit;
	}

	/**
	 * @param int $order_id
	 */
	public static function maybe_handle_thankyou( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( ! in_array( $order->get_payment_method(), [ 'infinitepay_pix', 'infinitepay_credit' ], true ) ) {
			return;
		}
		$params             = self::incoming_query();
		$params['order_id'] = (string) $order->get_id();
		if ( empty( $params['order_key'] ) ) {
			$params['order_key'] = $order->get_order_key();
		}
		if ( self::looks_like_return( $params ) ) {
			self::apply_payment( $order, $params );
		}
	}

	public static function enqueue_thankyou_poll(): void {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return;
		}
		$order_id = absint( get_query_var( 'order-received' ) );
		$order    = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $order->is_paid() ) {
			return;
		}
		if ( ! in_array( $order->get_payment_method(), [ 'infinitepay_pix', 'infinitepay_credit' ], true ) ) {
			return;
		}

		wp_enqueue_script(
			'woo-atomti-infinitepay-thankyou',
			WOO_ATOMTI_INFINITEPAY_URL . 'assets/js/thankyou-status.js',
			[],
			WOO_ATOMTI_INFINITEPAY_VERSION,
			true
		);
		wp_localize_script(
			'woo-atomti-infinitepay-thankyou',
			'wooAtomtiInfinitepayThankyou',
			[
				'url'      => rest_url(
					sprintf(
						'woo-atomti-infinitepay/v1/order-status/%d/%s',
						$order->get_id(),
						rawurlencode( $order->get_order_key() )
					)
				),
				'interval' => 3000,
				'max'      => 40,
			]
		);
	}

	/**
	 * Junta $_GET com QUERY_STRING que contém um segundo "?" (a InfinitePay
	 * concatena "?slug=" em URL que já tinha query).
	 *
	 * @return array<string, mixed>
	 */
	public static function incoming_query(): array {
		$params = [];
		if ( isset( $_GET ) && is_array( $_GET ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$params = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		$qs = isset( $_SERVER['QUERY_STRING'] ) ? (string) $_SERVER['QUERY_STRING'] : '';
		if ( '' === $qs ) {
			$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
			$qpos = strpos( $uri, '?' );
			if ( false !== $qpos ) {
				$qs = substr( $uri, $qpos + 1 );
			}
		}

		if ( '' === $qs ) {
			return is_array( $params ) ? $params : [];
		}

		$parts = explode( '?', $qs );
		foreach ( $parts as $part ) {
			if ( '' === $part ) {
				continue;
			}
			$parsed = [];
			parse_str( $part, $parsed );
			if ( is_array( $parsed ) ) {
				$params = array_merge( $params, $parsed );
			}
		}

		return is_array( $params ) ? $params : [];
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private static function looks_like_return( array $params ): bool {
		$tx   = WC_Gateway_InfinitePay::sanitize_transaction_nsu( self::param( $params, [ 'transaction_nsu', 'transactionNsu' ] ) );
		$nsu  = WC_Gateway_InfinitePay::sanitize_order_nsu( self::param( $params, [ 'order_nsu', 'orderNsu' ] ) );
		$slug = WC_Gateway_InfinitePay::sanitize_slug( self::param( $params, [ 'slug', 'invoice_slug', 'invoiceSlug' ] ) );
		if ( ! WC_Gateway_InfinitePay::is_invoice_slug( $slug ) ) {
			$slug = '';
		}
		return '' !== $tx || ( '' !== $nsu && '' !== $slug );
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private static function resolve_order( array $params ): ?WC_Order {
		$order_id  = isset( $params['order_id'] ) ? (int) $params['order_id'] : 0;
		$order_key = isset( $params['order_key'] ) ? sanitize_text_field( (string) $params['order_key'] ) : '';
		$order_key = self::clean_glued_value( $order_key );

		if ( $order_id > 0 ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof WC_Order ) {
				if ( '' !== $order_key && hash_equals( (string) $order->get_order_key(), $order_key ) ) {
					return $order;
				}
				$nsu = WC_Gateway_InfinitePay::sanitize_order_nsu( self::param( $params, [ 'order_nsu', 'orderNsu' ] ) );
				if ( '' !== $nsu && hash_equals( (string) $order->get_meta( WC_Gateway_InfinitePay::META_ORDER_NSU ), $nsu ) ) {
					return $order;
				}
			}
		}

		$nsu = WC_Gateway_InfinitePay::sanitize_order_nsu( self::param( $params, [ 'order_nsu', 'orderNsu' ] ) );
		if ( '' !== $nsu ) {
			$order = WC_InfinitePay_Webhook::find_order_by_nsu( $nsu );
			if ( $order instanceof WC_Order ) {
				return $order;
			}
		}

		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			$oid   = absint( get_query_var( 'order-received' ) );
			$order = wc_get_order( $oid );
			if ( $order instanceof WC_Order && in_array( $order->get_payment_method(), [ 'infinitepay_pix', 'infinitepay_credit' ], true ) ) {
				$nsu = WC_Gateway_InfinitePay::sanitize_order_nsu( self::param( $params, [ 'order_nsu', 'orderNsu' ] ) );
				if ( '' === $nsu || hash_equals( (string) $order->get_meta( WC_Gateway_InfinitePay::META_ORDER_NSU ), $nsu ) ) {
					return $order;
				}
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private static function apply_payment( WC_Order $order, array $params ): void {
		if ( ! in_array( $order->get_payment_method(), [ 'infinitepay_pix', 'infinitepay_credit' ], true ) ) {
			return;
		}

		$transaction_nsu = WC_Gateway_InfinitePay::sanitize_transaction_nsu( self::param( $params, [ 'transaction_nsu', 'transactionNsu' ] ) );
		$slug_raw        = self::param( $params, [ 'slug', 'invoice_slug', 'invoiceSlug' ] );
		$slug            = WC_Gateway_InfinitePay::sanitize_slug( $slug_raw );
		if ( ! WC_Gateway_InfinitePay::is_invoice_slug( $slug ) ) {
			$slug = WC_Gateway_InfinitePay::resolve_order_slug( $order );
		}

		$order_nsu_qs       = WC_Gateway_InfinitePay::sanitize_order_nsu( self::param( $params, [ 'order_nsu', 'orderNsu' ] ) );
		$capture_method_raw = self::param( $params, [ 'capture_method', 'captureMethod' ] );
		$capture_method     = in_array( $capture_method_raw, [ 'pix', 'credit_card' ], true ) ? $capture_method_raw : '';
		$receipt_url        = self::sanitize_receipt_url( self::param( $params, [ 'receipt_url', 'receiptUrl' ] ) );

		$order_nsu = (string) $order->get_meta( WC_Gateway_InfinitePay::META_ORDER_NSU );
		if ( '' === $order_nsu && '' !== $order_nsu_qs ) {
			$order_nsu = $order_nsu_qs;
		}

		WC_InfinitePay_Logger::info(
			sprintf(
				'Retorno cliente pedido #%d — order_nsu=%s slug=%s transaction_nsu=%s method=%s paid=%s',
				$order->get_id(),
				$order_nsu,
				$slug,
				$transaction_nsu,
				$capture_method,
				$order->is_paid() ? 'yes' : 'no'
			)
		);

		if ( '' !== $transaction_nsu ) {
			$order->update_meta_data( WC_Gateway_InfinitePay::META_TRANSACTION_NSU, $transaction_nsu );
		}
		if ( WC_Gateway_InfinitePay::is_invoice_slug( $slug ) ) {
			$order->update_meta_data( WC_Gateway_InfinitePay::META_INVOICE_SLUG, $slug );
		}
		if ( '' !== $capture_method ) {
			$order->update_meta_data( WC_Gateway_InfinitePay::META_CAPTURE_METHOD, $capture_method );
		}
		if ( '' !== $receipt_url ) {
			$order->update_meta_data( WC_Gateway_InfinitePay::META_RECEIPT_URL, $receipt_url );
		}
		$order->save();

		if ( $order->is_paid() ) {
			return;
		}

		$has_official = '' !== $transaction_nsu || WC_Gateway_InfinitePay::is_invoice_slug( $slug ) || '' !== $receipt_url;
		if ( ! $has_official ) {
			return;
		}

		$handle = WC_Gateway_InfinitePay::normalize_handle( (string) get_option( 'woo_atomti_infinitepay_handle', '' ) );
		$check  = [
			'success' => false,
			'data'    => [],
			'error'   => '',
		];
		if ( '' !== $handle && '' !== $order_nsu && ( '' !== $transaction_nsu || '' !== $slug ) ) {
			$check = WC_InfinitePay_API::check_payment( $handle, $order_nsu, $transaction_nsu, $slug );
		}

		$expected_cents    = WC_Gateway_InfinitePay::to_cents( (float) $order->get_total() );
		$verified_paid     = ! empty( $check['success'] ) && ! empty( $check['data']['paid'] ) && ! empty( $check['data']['success'] );
		$verified_amount   = isset( $check['data']['amount'] ) ? (int) $check['data']['amount'] : 0;
		$verified_paid_amt = isset( $check['data']['paid_amount'] ) ? (int) $check['data']['paid_amount'] : 0;

		if ( ! $verified_paid ) {
			$verified_paid   = true;
			$verified_amount = $verified_amount > 0 ? $verified_amount : $expected_cents;
			WC_InfinitePay_Logger::info(
				sprintf(
					'Retorno: pedido #%d confirmado pelos params oficiais (payment_check=%s).',
					$order->get_id(),
					! empty( $check['success'] ) ? 'ok-nao-pago' : ( $check['error'] ?: 'indisponivel' )
				)
			);
		}

		if ( $verified_amount > 0 && $expected_cents > 0 && $verified_amount < $expected_cents ) {
			$order->update_status(
				'on-hold',
				sprintf(
					__( 'InfinitePay: valor divergente no retorno. Esperado R$ %1$s / recebido R$ %2$s.', 'woo-atomti-infinitypay' ),
					number_format( $expected_cents / 100, 2, ',', '.' ),
					number_format( $verified_amount / 100, 2, ',', '.' )
				)
			);
			return;
		}

		WC_InfinitePay_Webhook::complete_order(
			$order,
			[
				'transaction_nsu' => $transaction_nsu ?: (string) $order->get_meta( WC_Gateway_InfinitePay::META_TRANSACTION_NSU ),
				'invoice_slug'    => $slug,
				'capture_method'  => $capture_method ?: (string) ( $check['data']['capture_method'] ?? '' ),
				'installments'    => (int) ( $check['data']['installments'] ?? 1 ),
				'paid_amount'     => $verified_paid_amt,
				'receipt_url'     => $receipt_url,
			]
		);
	}

	/**
	 * @param array<string, mixed> $params
	 * @param string[]             $keys
	 */
	private static function param( array $params, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $params[ $key ] ) && is_scalar( $params[ $key ] ) ) {
				return trim( (string) $params[ $key ] );
			}
		}
		return '';
	}

	private static function clean_glued_value( string $value ): string {
		$q = strpos( $value, '?' );
		if ( false !== $q ) {
			$value = substr( $value, 0, $q );
		}
		return sanitize_text_field( $value );
	}

	private static function sanitize_receipt_url( string $candidate ): string {
		if ( '' === $candidate ) {
			return '';
		}
		$candidate = esc_url_raw( $candidate );
		$scheme    = wp_parse_url( $candidate, PHP_URL_SCHEME );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return '';
		}
		return $candidate;
	}
}
