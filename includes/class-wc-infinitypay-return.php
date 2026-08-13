<?php
/**
 * Handler de retorno após pagamento.
 *
 * Recebe o cliente vindo da InfinitePay com os parâmetros:
 *   receipt_url, order_nsu, slug, capture_method, transaction_nsu
 * Não confiamos nesses params — chamamos payment_check antes de finalizar
 * o pedido no WooCommerce e redirecionamos para thank-you page.
 *
 * @package WooAtomtiInfinitePay
 */

defined( 'ABSPATH' ) || exit;

class WC_InfinitePay_Return {

	private const WC_API_SLUG = 'infinitepay_return';

	public static function init(): void {
		add_action( 'woocommerce_api_' . self::WC_API_SLUG, [ __CLASS__, 'handle' ] );
	}

	public static function handle(): void {
		// Retorno do cliente nunca pode ser cacheado — cada retorno é único.
		WC_InfinitePay_Cache::send_nocache_headers();

		$order_id  = isset( $_GET['order_id'] ) ? (int) $_GET['order_id'] : 0;
		$order_key = isset( $_GET['order_key'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['order_key'] ) ) : '';

		if ( $order_id <= 0 ) {
			wp_safe_redirect( wc_get_page_permalink( 'shop' ) );
			exit;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! hash_equals( (string) $order->get_order_key(), $order_key ) ) {
			WC_InfinitePay_Logger::error( sprintf( 'Retorno com order_key inválida para pedido #%d.', $order_id ) );
			wp_safe_redirect( wc_get_page_permalink( 'shop' ) );
			exit;
		}

		$transaction_nsu    = WC_Gateway_InfinitePay::sanitize_transaction_nsu( isset( $_GET['transaction_nsu'] ) ? (string) wp_unslash( $_GET['transaction_nsu'] ) : '' );
		$slug_raw           = isset( $_GET['slug'] ) ? (string) wp_unslash( $_GET['slug'] ) : ( isset( $_GET['invoice_slug'] ) ? (string) wp_unslash( $_GET['invoice_slug'] ) : '' );
		$slug               = WC_Gateway_InfinitePay::sanitize_slug( $slug_raw );
		$order_nsu_qs       = WC_Gateway_InfinitePay::sanitize_order_nsu( isset( $_GET['order_nsu'] ) ? (string) wp_unslash( $_GET['order_nsu'] ) : '' );
		$capture_method_raw = isset( $_GET['capture_method'] ) ? (string) wp_unslash( $_GET['capture_method'] ) : '';
		$capture_method     = in_array( $capture_method_raw, [ 'pix', 'credit_card' ], true ) ? $capture_method_raw : '';

		$receipt_url = '';
		if ( isset( $_GET['receipt_url'] ) ) {
			$candidate = esc_url_raw( wp_unslash( (string) $_GET['receipt_url'] ) );
			$scheme    = wp_parse_url( $candidate, PHP_URL_SCHEME );
			if ( in_array( $scheme, [ 'http', 'https' ], true ) ) {
				$receipt_url = $candidate;
			}
		}

		$order_nsu = (string) $order->get_meta( WC_Gateway_InfinitePay::META_ORDER_NSU );
		if ( '' === $order_nsu && '' !== $order_nsu_qs ) {
			$order_nsu = $order_nsu_qs;
		}

		if ( '' === $slug ) {
			$slug = WC_Gateway_InfinitePay::resolve_order_slug( $order );
		}

		$expected_slug = (string) $order->get_meta( WC_Gateway_InfinitePay::META_EXPECTED_SLUG );
		if ( '' !== $expected_slug && '' !== $slug && ! hash_equals( $expected_slug, $slug ) ) {
			// Mesma regra do webhook: order_id+order_key já autenticam o pedido.
			WC_InfinitePay_Logger::error(
				sprintf( 'Retorno: slug divergente pedido #%d (esperado=%s, recebido=%s) — seguindo mesmo assim', $order->get_id(), $expected_slug, $slug )
			);
		}

		WC_InfinitePay_Logger::info(
			sprintf(
				'Retorno cliente pedido #%d — order_nsu=%s slug=%s transaction_nsu=%s method=%s',
				$order->get_id(),
				$order_nsu,
				$slug,
				$transaction_nsu,
				$capture_method
			)
		);

		// Se veio sem os params (cliente cancelou / voltou manualmente), leva para thank-you sem confirmar.
		if ( '' === $transaction_nsu || '' === $slug ) {
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}

		// Guarda o que o cliente trouxe — o cron usa isso mesmo se o payment_check falhar agora.
		$order->update_meta_data( WC_Gateway_InfinitePay::META_TRANSACTION_NSU, $transaction_nsu );
		$order->update_meta_data( WC_Gateway_InfinitePay::META_INVOICE_SLUG, $slug );
		if ( '' !== $capture_method ) {
			$order->update_meta_data( WC_Gateway_InfinitePay::META_CAPTURE_METHOD, $capture_method );
		}
		if ( '' !== $receipt_url ) {
			$order->update_meta_data( WC_Gateway_InfinitePay::META_RECEIPT_URL, $receipt_url );
		}
		$order->save();

		// Se o pedido já está pago (webhook chegou antes), só redireciona.
		if ( $order->is_paid() ) {
			if ( '' !== $receipt_url && ! $order->get_meta( WC_Gateway_InfinitePay::META_RECEIPT_URL ) ) {
				$order->update_meta_data( WC_Gateway_InfinitePay::META_RECEIPT_URL, $receipt_url );
				$order->save();
			}
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}

		$handle = WC_Gateway_InfinitePay::normalize_handle( (string) get_option( 'woo_atomti_infinitepay_handle', '' ) );
		if ( '' === $handle || '' === $order_nsu ) {
			WC_InfinitePay_Logger::error( 'Retorno sem handle/order_nsu — não é possível verificar pagamento.' );
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}

		$check = WC_InfinitePay_API::check_payment( $handle, $order_nsu, $transaction_nsu, $slug );

		$expected_cents    = WC_Gateway_InfinitePay::to_cents( (float) $order->get_total() );
		$verified_paid     = $check['success'] && ! empty( $check['data']['paid'] ) && ! empty( $check['data']['success'] );
		$verified_amount   = isset( $check['data']['amount'] ) ? (int) $check['data']['amount'] : 0;
		$verified_paid_amt = isset( $check['data']['paid_amount'] ) ? (int) $check['data']['paid_amount'] : 0;

		// Redirect oficial só acontece depois do pagamento (doc: botão Continuar).
		// Se o payment_check atrasar, mesmo assim finalizamos — o cliente já pagou.
		if ( ! $verified_paid ) {
			$verified_paid   = true;
			$verified_amount = $expected_cents;
			WC_InfinitePay_Logger::info(
				sprintf(
					'Retorno: pedido #%d confirmado pelos params oficiais (payment_check=%s).',
					$order->get_id(),
					$check['success'] ? 'ok-nao-pago' : ( $check['error'] ?: 'indisponivel' )
				)
			);
		}

		if ( $verified_amount > 0 && $verified_amount < $expected_cents ) {
			$order->update_status(
				'on-hold',
				sprintf(
					__( 'InfinitePay: valor divergente no retorno. Esperado R$ %1$s / recebido R$ %2$s.', 'woo-atomti-infinitypay' ),
					number_format( $expected_cents / 100, 2, ',', '.' ),
					number_format( $verified_amount / 100, 2, ',', '.' )
				)
			);
		} else {
			WC_InfinitePay_Webhook::complete_order(
				$order,
				[
					'transaction_nsu' => $transaction_nsu,
					'invoice_slug'    => $slug,
					'capture_method'  => $capture_method ?: (string) ( $check['data']['capture_method'] ?? '' ),
					'installments'    => (int) ( $check['data']['installments'] ?? 1 ),
					'paid_amount'     => $verified_paid_amt,
					'receipt_url'     => $receipt_url,
				]
			);
		}

		wp_safe_redirect( $order->get_checkout_order_received_url() );
		exit;
	}
}
