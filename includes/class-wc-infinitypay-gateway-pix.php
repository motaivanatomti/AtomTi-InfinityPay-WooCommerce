<?php
/**
 * Gateway InfinitePay — Pix.
 *
 * @package WooAtomtiInfinitePay
 */

defined( 'ABSPATH' ) || exit;

class WC_Gateway_InfinitePay_Pix extends WC_Gateway_InfinitePay {

	protected string $capture_method = 'pix';

	public function __construct() {
		$this->id                 = 'infinitepay_pix';
		$this->method_title       = __( 'InfinitePay — Pix', 'woo-atomti-infinitypay' );
		$this->method_description = __( 'Aceite pagamentos por Pix com taxa zero usando o Checkout Integrado da InfinitePay. O cliente é redirecionado para uma tela hospedada, gera o QR Code do Pix e volta para sua loja.', 'woo-atomti-infinitypay' );
		$this->has_fields         = false;
		$this->supports           = [ 'products' ];
		$this->icon               = apply_filters( 'woo_atomti_infinitepay_pix_icon', WOO_ATOMTI_INFINITEPAY_URL . 'assets/images/pix.svg' );

		$this->init_form_fields();
		$this->init_settings();

		$this->enabled     = $this->get_option( 'enabled' );
		$this->title       = $this->get_option( 'title', $this->get_default_title() );
		$this->description = $this->get_option( 'description', $this->get_default_description() );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [ $this, 'process_admin_options' ] );
	}

	protected function get_default_title(): string {
		return __( 'Pix (InfinitePay)', 'woo-atomti-infinitypay' );
	}

	protected function get_default_description(): string {
		return __( 'Pague na hora com Pix. Após clicar em finalizar, você será direcionado para gerar o QR Code.', 'woo-atomti-infinitypay' );
	}

	protected function get_enable_label(): string {
		return __( 'Habilitar Pix (InfinitePay)', 'woo-atomti-infinitypay' );
	}
}
