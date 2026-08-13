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
		add_action( 'wp_ajax_woo_atomti_infinitepay_verify', [ __CLASS__, 'ajax_manual_verification' ] );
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
		$screens = [ 'shop_order' ];

		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$hpos_screen = wc_get_page_screen_id( 'shop-order' );
			if ( is_string( $hpos_screen ) && '' !== $hpos_screen ) {
				$screens[] = $hpos_screen;
			}
		}

		foreach ( array_filter( array_unique( $screens ) ) as $screen ) {
			add_meta_box(
				'woo_atomti_infinitepay_metabox',
				__( 'InfinitePay', 'woo-atomti-infinitypay' ),
				[ __CLASS__, 'render_metabox' ],
				$screen,
				'side',
				'high'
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
		$invoice_slug     = WC_Gateway_InfinitePay::resolve_order_slug( $order );
		$capture_method   = (string) $order->get_meta( WC_Gateway_InfinitePay::META_CAPTURE_METHOD );
		$receipt_url      = (string) $order->get_meta( WC_Gateway_InfinitePay::META_RECEIPT_URL );
		$checkout_url     = (string) $order->get_meta( WC_Gateway_InfinitePay::META_CHECKOUT_URL );
		$paid_amount      = (int) $order->get_meta( WC_Gateway_InfinitePay::META_PAID_AMOUNT );
		$pending_retry    = (string) $order->get_meta( WC_InfinitePay_Reconciler::META_PENDING );
		$retry_count      = (int) $order->get_meta( WC_InfinitePay_Reconciler::META_RETRY_COUNT );

		echo '<div class="woo-atomti-infinitepay-metabox">';

		$status_name = function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $order->get_status() ) : $order->get_status();
		echo '<p><strong>' . esc_html__( 'Status WooCommerce:', 'woo-atomti-infinitypay' ) . '</strong> ' . esc_html( (string) $status_name ) . '<br>';
		if ( $order->is_paid() ) {
			echo '<span style="color:#0f5132">' . esc_html__( 'Pagamento confirmado neste pedido.', 'woo-atomti-infinitypay' ) . '</span>';
		} else {
			echo '<span style="color:#664d03">' . esc_html__( 'Ainda não pago. Pendente = aguardando InfinitePay. Processando = já pago (aguardando entrega).', 'woo-atomti-infinitypay' ) . '</span>';
		}
		echo '</p>';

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
			echo '<p class="description">' . esc_html__( 'Consulta a InfinitePay (POST /payment_check) e, se estiver pago, marca o pedido. Não use o botão Atualizar do pedido — este box envia via AJAX para não conflitar com o formulário do post.php.', 'woo-atomti-infinitypay' ) . '</p>';

			$nonce = wp_create_nonce( self::NONCE_ACTION );
			echo '<p><label>' . esc_html__( 'Transaction NSU (opcional se o slug já estiver preenchido)', 'woo-atomti-infinitypay' ) . '<br>';
			echo '<input type="text" id="wcip-transaction-nsu" class="widefat" value="' . esc_attr( $transaction_nsu ) . '" autocomplete="off" /></label></p>';

			echo '<p><label>' . esc_html__( 'Slug da fatura', 'woo-atomti-infinitypay' ) . '<br>';
			echo '<input type="text" id="wcip-invoice-slug" class="widefat" value="' . esc_attr( $invoice_slug ) . '" autocomplete="off" /></label></p>';

			echo '<p><button type="button" class="button button-primary" id="wcip-verify-btn" data-order-id="' . esc_attr( (string) $order->get_id() ) . '" data-nonce="' . esc_attr( $nonce ) . '">' .
				esc_html__( 'Verificar agora', 'woo-atomti-infinitypay' ) . '</button></p>';
			echo '<p id="wcip-verify-result" class="description" aria-live="polite"></p>';

			$ajax_url = admin_url( 'admin-ajax.php' );
			?>
			<script>
			(function(){
				var btn = document.getElementById('wcip-verify-btn');
				if (!btn) { return; }
				var out = document.getElementById('wcip-verify-result');
				btn.addEventListener('click', function(e){
					e.preventDefault();
					e.stopPropagation();
					btn.disabled = true;
					out.style.color = '';
					out.textContent = <?php echo wp_json_encode( __( 'Consultando InfinitePay…', 'woo-atomti-infinitypay' ) ); ?>;
					var fd = new FormData();
					fd.append('action', 'woo_atomti_infinitepay_verify');
					fd.append('nonce', btn.getAttribute('data-nonce') || '');
					fd.append('order_id', btn.getAttribute('data-order-id') || '');
					fd.append('transaction_nsu', (document.getElementById('wcip-transaction-nsu') || {}).value || '');
					fd.append('invoice_slug', (document.getElementById('wcip-invoice-slug') || {}).value || '');
					fetch(<?php echo wp_json_encode( $ajax_url ); ?>, { method: 'POST', body: fd, credentials: 'same-origin' })
						.then(function(r){ return r.json(); })
						.then(function(res){
							var ok = !!(res && res.success);
							var data = (res && res.data) ? res.data : {};
							var msg = data.message || <?php echo wp_json_encode( __( 'Não foi possível verificar.', 'woo-atomti-infinitypay' ) ); ?>;
							out.style.color = ok && data.status === 'confirmed' ? '#0f5132' : (ok ? '#664d03' : '#a30000');
							out.textContent = msg;
							if (ok && data.status === 'confirmed') {
								window.setTimeout(function(){ window.location.reload(); }, 800);
							} else {
								btn.disabled = false;
							}
						})
						.catch(function(){
							btn.disabled = false;
							out.style.color = '#a30000';
							out.textContent = <?php echo wp_json_encode( __( 'Falha de rede ao verificar.', 'woo-atomti-infinitypay' ) ); ?>;
						});
				});
			})();
			</script>
			<?php
		}

		echo '</div>';
	}

	public static function ajax_manual_verification(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permissão negada.', 'woo-atomti-infinitypay' ), 'status' => 'error' ], 403 );
		}
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		$result = self::run_manual_verification();
		if ( 'confirmed' === $result['status'] ) {
			wp_send_json_success( $result );
		}
		if ( 'pending' === $result['status'] ) {
			wp_send_json_success( $result );
		}
		wp_send_json_error( $result );
	}

	public static function handle_manual_verification(): void {
		WC_InfinitePay_Cache::send_nocache_headers();

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permissão negada.', 'woo-atomti-infinitypay' ), 403 );
		}
		check_admin_referer( self::NONCE_ACTION );

		$result = self::run_manual_verification();
		$order_id = isset( $_POST['order_id'] ) ? (int) $_POST['order_id'] : 0;

		$notice_type = 'confirmed' === $result['status'] ? 'success' : ( 'pending' === $result['status'] ? 'warning' : 'error' );
		$redirect    = WC_Gateway_InfinitePay::order_edit_url( $order_id );
		$redirect    = add_query_arg(
			[
				'woo_atomti_infinitepay_notice' => rawurlencode( $result['message'] ),
				'woo_atomti_infinitepay_type'   => $notice_type,
			],
			$redirect
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Slug gravado na criação do link, ou extraído da URL do checkout.
	 */
	public static function resolve_slug( WC_Order $order ): string {
		return WC_Gateway_InfinitePay::resolve_order_slug( $order );
	}

	/**
	 * @return array{status:string,message:string}
	 */
	private static function run_manual_verification(): array {
		$order_id        = isset( $_POST['order_id'] ) ? (int) $_POST['order_id'] : 0;
		$transaction_nsu = WC_Gateway_InfinitePay::sanitize_transaction_nsu( isset( $_POST['transaction_nsu'] ) ? (string) wp_unslash( $_POST['transaction_nsu'] ) : '' );
		$invoice_slug    = WC_Gateway_InfinitePay::sanitize_slug( isset( $_POST['invoice_slug'] ) ? (string) wp_unslash( $_POST['invoice_slug'] ) : '' );

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return [ 'status' => 'error', 'message' => __( 'Pedido inválido.', 'woo-atomti-infinitypay' ) ];
		}
		if ( ! in_array( $order->get_payment_method(), [ 'infinitepay_pix', 'infinitepay_credit' ], true ) ) {
			return [ 'status' => 'error', 'message' => __( 'Pedido não é da InfinitePay.', 'woo-atomti-infinitypay' ) ];
		}

		if ( '' === $invoice_slug ) {
			$invoice_slug = WC_Gateway_InfinitePay::resolve_order_slug( $order );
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
		} else {
			$order->add_order_note(
				sprintf(
					/* translators: %s: mensagem */
					__( 'InfinitePay (verificação manual): %s', 'woo-atomti-infinitypay' ),
					$result['message']
				)
			);
			$order->save();
		}

		return $result;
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
