<?php
/**
 * Gateway InfinitePay — Cartão de Crédito.
 *
 * @package WooAtomtiInfinitePay
 */

defined( 'ABSPATH' ) || exit;

class WC_Gateway_InfinitePay_Credit extends WC_Gateway_InfinitePay {

	protected string $capture_method = 'credit_card';

	public function __construct() {
		$this->id                 = 'infinitepay_credit';
		$this->method_title       = __( 'InfinitePay — Cartão de Crédito', 'woo-atomti-infinitypay' );
		$this->method_description = __( 'Aceite pagamentos em cartão de crédito em até 12x usando o Checkout Integrado da InfinitePay. O cliente digita os dados do cartão em uma tela hospedada segura da InfinitePay — nenhum dado de cartão passa pelo seu servidor.', 'woo-atomti-infinitypay' );
		$this->has_fields         = false;
		$this->supports           = [ 'products' ];
		$this->icon               = apply_filters( 'woo_atomti_infinitepay_credit_icon', WOO_ATOMTI_INFINITEPAY_URL . 'assets/images/credit.svg' );

		$this->init_form_fields();
		$this->init_settings();

		$this->enabled     = $this->get_option( 'enabled' );
		$this->title       = $this->get_option( 'title', $this->get_default_title() );
		$this->description = $this->get_option( 'description', $this->get_default_description() );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [ $this, 'process_admin_options' ] );
	}

	protected function get_default_title(): string {
		return __( 'Cartão de Crédito (InfinitePay)', 'woo-atomti-infinitypay' );
	}

	protected function get_default_description(): string {
		return __( 'Parcele em até 12x no cartão. Você será direcionado para o ambiente seguro da InfinitePay para inserir os dados do cartão.', 'woo-atomti-infinitypay' );
	}

	protected function get_enable_label(): string {
		return __( 'Habilitar Cartão (InfinitePay)', 'woo-atomti-infinitypay' );
	}
}
