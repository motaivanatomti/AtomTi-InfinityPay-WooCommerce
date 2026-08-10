<?php
/**
 * Integração do gateway Cartão com o WooCommerce Blocks.
 *
 * @package WooAtomtiInfinitePay
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

class WC_InfinitePay_Blocks_Credit extends AbstractPaymentMethodType {

	protected $name = 'infinitepay_credit';

	public function initialize() {
		$this->settings = get_option( 'woocommerce_infinitepay_credit_settings', [] );
	}

	public function is_active() {
		$gateways = WC()->payment_gateways()->payment_gateways();
		if ( isset( $gateways[ $this->name ] ) ) {
			return $gateways[ $this->name ]->is_available();
		}
		return ! empty( $this->settings['enabled'] ) && 'yes' === $this->settings['enabled'];
	}

	public function get_payment_method_script_handles() {
		$handle = 'wc-infinitepay-credit-blocks';

		wp_register_script(
			$handle,
			WOO_ATOMTI_INFINITEPAY_URL . 'assets/js/blocks-credit.js',
			[ 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n' ],
			WOO_ATOMTI_INFINITEPAY_VERSION,
			true
		);
		wp_set_script_translations( $handle, 'woo-atomti-infinitypay' );

		return [ $handle ];
	}

	public function get_payment_method_data() {
		return [
			'title'       => $this->settings['title'] ?? __( 'Cartão de Crédito (InfinitePay)', 'woo-atomti-infinitypay' ),
			'description' => $this->settings['description'] ?? __( 'Parcele em até 12x no cartão. Você será direcionado para o ambiente seguro da InfinitePay.', 'woo-atomti-infinitypay' ),
			'icon'        => WOO_ATOMTI_INFINITEPAY_URL . 'assets/images/credit.svg',
			'supports'    => [ 'products' ],
		];
	}
}
