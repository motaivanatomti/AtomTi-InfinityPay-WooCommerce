<?php
/**
 * UI administrativa: metabox no pedido para verificação manual, aviso quando
 * o handle não está configurado e link do comprovante.
 *
 * @package WooAtomtiInfinitePay
 */

defined( 'ABSPATH' ) || exit;

class WC_InfinitePay_Admin {

	private const NONCE_ACTION = 'woo_atomti_infinitepay_verify';

	public static function init(): void {
		add_action( 'admin_notices', [ __CLASS__, 'render_setup_notice' ] );
		add_action( 'add_meta_boxes', [ __CLASS__, 'register_metabox' ] );
		add_action( 'admin_post_woo_atomti_infinitepay_verify', [ __CLASS__, 'handle_manual_verification' ] );
	}

	/**
	 * Aviso no admin caso o handle ainda não tenha sido configurado.
	 */
	public static function render_setup_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$handle = WC_Gateway_InfinitePay::normalize_handle( (string) get_option( 'woo_atomti_infinitepay_handle', '' ) );
		if ( '' !== $handle ) {
			return;
		}

		// Só mostra se um dos dois gateways estiver habilitado.
		$pix_settings    = get_option( 'woocommerce_infinitepay_pix_settings', [] );
		$credit_settings = get_option( 'woocommerce_infinitepay_credit_settings', [] );
		$pix_on          = is_array( $pix_settings ) && ( $pix_settings['enabled'] ?? 'no' ) === 'yes';
		$credit_on       = is_array( $credit_settings ) && ( $credit_settings['enabled'] ?? 'no' ) === 'yes';
		if ( ! $pix_on && ! $credit_on ) {
			return;
		}

		$url  = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=infinitepay_pix' );
		$help = 'https://ajuda.infinitepay.io/pt-BR/articles/10766888-como-usar-o-checkout-integrado-da-infinitepay';
		echo '<div class="notice notice-warning"><p><strong>Atomti InfinitePay:</strong> ';
		printf(
			/* translators: 1: link configurar, 2: link ajuda */
			esc_html__( 'os gateways estão ativos mas a InfiniteTag (handle) ainda não foi informada. %1$s ou veja %2$s.', 'woo-atomti-infinitypay' ),
			'<a href="' . esc_url( $url ) . '"><strong>' . esc_html__( 'Configurar agora', 'woo-atomti-infinitypay' ) . '</strong></a>',
			'<a href="' . esc_url( $help ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'como encontrar sua InfiniteTag no app', 'woo-atomti-infinitypay' ) . '</a>'
		);
		echo '</p></div>';
	}

	/**
	 * Registra o metabox tanto no post-editor legado quanto na tela HPOS.
	 * Em WooCommerce 10+ com HPOS obrigatório, só a tela HPOS existe — mas
	 * ainda registramos ambas para funcionar em instalações com legacy compat.
	 */
	public static function register_metabox(): void {
		$screens = [];

		// Tela HPOS (WC 8+): a partir da 8.x o WC expõe wc_get_page_screen_id().
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$hpos_screen = wc_get_page_screen_id( 'shop-order' );
			if ( is_string( $hpos_screen ) && '' !== $hpos_screen ) {
				$screens[] = $hpos_screen;
			}
		}

		// Legacy post-editor: registrar apenas se a instalação ainda não é HPOS-only.
		if ( ! WC_Gateway_InfinitePay::is_hpos_enabled()
			|| ! function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = 'shop_order';
		}

		foreach ( array_filter( array_unique( $screens ) ) as $screen ) {
			add_meta_box(
				'woo_atomti_infinitepay_metabox',
				__( 'InfinitePay', 'woo-atomti-infinitypay' ),
				[ __CLASS__, 'render_metabox' ],
				$screen,
				'side',
				'default'
			);
		}
	}

	public static function render_metabox( $post_or_order ): void {
		$order = ( $post_or_order instanceof WP_Post ) ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$method = $order->get_payment_method();
		if ( ! in_array( $method, [ 'infinitepay_pix', 'infinitepay_credit' ], true ) ) {
			echo '<p>' . esc_html__( 'Pedido pago por outro método.', 'woo-atomti-infinitypay' ) . '</p>';
			return;
		}

		$order_nsu        = (string) $order->get_meta( WC_Gateway_InfinitePay::META_ORDER_NSU );
		$transaction_nsu  = (string) $order->get_meta( WC_Gateway_InfinitePay::META_TRANSACTION_NSU );
		$invoice_slug     = (string) $order->get_meta( WC_Gateway_InfinitePay::META_INVOICE_SLUG );
		$capture_method   = (string) $order->get_meta( WC_Gateway_InfinitePay::META_CAPTURE_METHOD );
		$receipt_url      = (string) $order->get_meta( WC_Gateway_InfinitePay::META_RECEIPT_URL );
		$checkout_url     = (string) $order->get_meta( WC_Gateway_InfinitePay::META_CHECKOUT_URL );
		$paid_amount      = (int) $order->get_meta( WC_Gateway_InfinitePay::META_PAID_AMOUNT );
		$pending_retry    = (string) $order->get_meta( WC_InfinitePay_Reconciler::META_PENDING );
		$retry_count      = (int) $order->get_meta( WC_InfinitePay_Reconciler::META_RETRY_COUNT );

		echo '<div class="woo-atomti-infinitepay-metabox">';

		echo '<p><strong>' . esc_html__( 'Order NSU:', 'woo-atomti-infinitypay' ) . '</strong><br>';
		echo $order_nsu !== '' ? '<code>' . esc_html( $order_nsu ) . '</code>' : '—';
		echo '</p>';

		if ( '' !== $transaction_nsu ) {
			echo '<p><strong>' . esc_html__( 'Transaction NSU:', 'woo-atomti-infinitypay' ) . '</strong><br>';
			echo '<code>' . esc_html( $transaction_nsu ) . '</code></p>';
		}
		if ( '' !== $invoice_slug ) {
			echo '<p><strong>' . esc_html__( 'Slug da fatura:', 'woo-atomti-infinitypay' ) . '</strong><br>';
			echo '<code>' . esc_html( $invoice_slug ) . '</code></p>';
		}
		if ( '' !== $capture_method ) {
			$label = 'pix' === $capture_method
				? __( 'Pix', 'woo-atomti-infinitypay' )
				: __( 'Cartão de Crédito', 'woo-atomti-infinitypay' );
			echo '<p><strong>' . esc_html__( 'Método:', 'woo-atomti-infinitypay' ) . '</strong> ' . esc_html( $label ) . '</p>';
		}
		if ( $paid_amount > 0 ) {
			echo '<p><strong>' . esc_html__( 'Valor pago:', 'woo-atomti-infinitypay' ) . '</strong> R$ '
				. esc_html( number_format( $paid_amount / 100, 2, ',', '.' ) ) . '</p>';
		}
		if ( '' !== $receipt_url ) {
			echo '<p><a href="' . esc_url( $receipt_url ) . '" target="_blank" rel="noopener noreferrer">' .
				esc_html__( 'Ver comprovante', 'woo-atomti-infinitypay' ) . ' &rarr;</a></p>';
		}
		if ( '' !== $checkout_url && ! $order->is_paid() ) {
			echo '<p><a href="' . esc_url( $checkout_url ) . '" target="_blank" rel="noopener noreferrer">' .
				esc_html__( 'Abrir checkout hospedado', 'woo-atomti-infinitypay' ) . ' &rarr;</a></p>';
		}
		if ( '' !== $pending_retry ) {
			echo '<p class="description">';
			printf(
				/* translators: %d: tentativas */
				esc_html__( 'Aguardando reconciliação automática (tentativas: %d).', 'woo-atomti-infinitypay' ),
				(int) $retry_count
			);
			echo '</p>';
		}

		if ( ! $order->is_paid() ) {
			echo '<hr>';
			echo '<p><strong>' . esc_html__( 'Verificar pagamento agora', 'woo-atomti-infinitypay' ) . '</strong></p>';
			echo '<p class="description">' . esc_html__( 'Informe transaction_nsu e slug (obtidos no dashboard da InfinitePay) se o webhook não chegou. Se já estiverem preenchidos acima, basta clicar em Verificar.', 'woo-atomti-infinitypay' ) . '</p>';

			$action_url = admin_url( 'admin-post.php' );
			echo '<form method="post" action="' . esc_url( $action_url ) . '">';
			wp_nonce_field( self::NONCE_ACTION );
			echo '<input type="hidden" name="action" value="woo_atomti_infinitepay_verify" />';
			echo '<input type="hidden" name="order_id" value="' . esc_attr( (string) $order->get_id() ) . '" />';

			echo '<p><label>' . esc_html__( 'Transaction NSU', 'woo-atomti-infinitypay' ) . '<br>';
			echo '<input type="text" name="transaction_nsu" class="widefat" value="' . esc_attr( $transaction_nsu ) . '" /></label></p>';

			echo '<p><label>' . esc_html__( 'Slug', 'woo-atomti-infinitypay' ) . '<br>';
			echo '<input type="text" name="invoice_slug" class="widefat" value="' . esc_attr( $invoice_slug ) . '" /></label></p>';

			echo '<p><button type="submit" class="button button-primary">' .
				esc_html__( 'Verificar agora', 'woo-atomti-infinitypay' ) . '</button></p>';
			echo '</form>';
		}

		echo '</div>';
	}

	public static function handle_manual_verification(): void {
		WC_InfinitePay_Cache::send_nocache_headers();

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permissão negada.', 'woo-atomti-infinitypay' ), 403 );
		}
		check_admin_referer( self::NONCE_ACTION );

		$order_id        = isset( $_POST['order_id'] ) ? (int) $_POST['order_id'] : 0;
		$transaction_nsu = WC_Gateway_InfinitePay::sanitize_transaction_nsu( isset( $_POST['transaction_nsu'] ) ? (string) wp_unslash( $_POST['transaction_nsu'] ) : '' );
		$invoice_slug    = WC_Gateway_InfinitePay::sanitize_slug( isset( $_POST['invoice_slug'] ) ? (string) wp_unslash( $_POST['invoice_slug'] ) : '' );

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			wp_die( esc_html__( 'Pedido inválido.', 'woo-atomti-infinitypay' ), 400 );
		}

		if ( ! in_array( $order->get_payment_method(), [ 'infinitepay_pix', 'infinitepay_credit' ], true ) ) {
			wp_die( esc_html__( 'Pedido não é da InfinitePay.', 'woo-atomti-infinitypay' ), 400 );
		}

		if ( '' === $transaction_nsu || '' === $invoice_slug ) {
			wp_safe_redirect(
				add_query_arg(
					[
						'woo_atomti_infinitepay_notice' => rawurlencode( __( 'Informe transaction_nsu e slug com formato válido.', 'woo-atomti-infinitypay' ) ),
						'woo_atomti_infinitepay_type'   => 'error',
					],
					wp_get_referer() ?: admin_url()
				)
			);
			exit;
		}

		$result = WC_InfinitePay_Reconciler::verify_order(
			$order,
			$transaction_nsu,
			$invoice_slug,
			(string) $order->get_meta( WC_Gateway_InfinitePay::META_CAPTURE_METHOD ),
			(string) $order->get_meta( WC_Gateway_InfinitePay::META_RECEIPT_URL ),
			[ 'source' => 'admin-manual' ]
		);

		if ( 'confirmed' === $result['status'] ) {
			WC_InfinitePay_Reconciler::clear_retry( $order );
			$notice_type = 'success';
		} elseif ( 'refused' === $result['status'] ) {
			WC_InfinitePay_Reconciler::clear_retry( $order );
			$notice_type = 'warning';
			$order->add_order_note(
				sprintf(
					/* translators: %s: mensagem */
					__( 'InfinitePay (verificação manual): %s', 'woo-atomti-infinitypay' ),
					$result['message']
				)
			);
		} else {
			$notice_type = 'error';
			$order->add_order_note(
				sprintf(
					/* translators: %s: mensagem */
					__( 'InfinitePay (verificação manual): %s', 'woo-atomti-infinitypay' ),
					$result['message']
				)
			);
		}

		$redirect = wp_get_referer();
		if ( ! $redirect ) {
			$redirect = WC_Gateway_InfinitePay::order_edit_url( $order->get_id() );
		}
		$redirect = add_query_arg(
			[
				'woo_atomti_infinitepay_notice' => rawurlencode( $result['message'] ),
				'woo_atomti_infinitepay_type'   => $notice_type,
			],
			$redirect
		);

		wp_safe_redirect( $redirect );
		exit;
	}
}

// Notice pós-redirect.
add_action(
	'admin_notices',
	static function () {
		if ( empty( $_GET['woo_atomti_infinitepay_notice'] ) ) {
			return;
		}
		$type    = isset( $_GET['woo_atomti_infinitepay_type'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['woo_atomti_infinitepay_type'] ) ) : 'info';
		$message = sanitize_text_field( wp_unslash( (string) $_GET['woo_atomti_infinitepay_notice'] ) );
		$class   = in_array( $type, [ 'success', 'error', 'warning', 'info' ], true ) ? $type : 'info';
		echo '<div class="notice notice-' . esc_attr( $class ) . ' is-dismissible"><p><strong>InfinitePay:</strong> ' . esc_html( $message ) . '</p></div>';
	}
);
