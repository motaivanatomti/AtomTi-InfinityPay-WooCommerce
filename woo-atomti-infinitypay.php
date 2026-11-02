<?php
/**
 * Plugin Name: Atomti InfinitePay para WooCommerce
 * Plugin URI:  https://atomti.com/
 * Description: Integração da InfinitePay (Checkout Integrado) com WooCommerce. Aceita pagamentos por Pix (taxa zero) e Cartão de Crédito (até 12x) via checkout hospedado da InfinitePay.
 * Version:     1.0.5
 * Author:      Atomti
 * Author URI:  https://atomti.com/
 * Text Domain: woo-atomti-infinitypay
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * WC requires at least: 7.5
 * WC tested up to: 11.0
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package WooAtomtiInfinitePay
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WOO_ATOMTI_INFINITEPAY_VERSION' ) ) {
	define( 'WOO_ATOMTI_INFINITEPAY_VERSION', '1.0.5' );
}
if ( ! defined( 'WOO_ATOMTI_INFINITEPAY_FILE' ) ) {
	define( 'WOO_ATOMTI_INFINITEPAY_FILE', __FILE__ );
}
if ( ! defined( 'WOO_ATOMTI_INFINITEPAY_PATH' ) ) {
	define( 'WOO_ATOMTI_INFINITEPAY_PATH', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'WOO_ATOMTI_INFINITEPAY_URL' ) ) {
	define( 'WOO_ATOMTI_INFINITEPAY_URL', plugin_dir_url( __FILE__ ) );
}

/**
 * php://input só pode ser lido uma vez. Capturamos cedo no webhook para o
 * body não chegar vazio se outro plugin já tiver consumido o stream.
 */
if ( ! isset( $GLOBALS['woo_atomti_infinitepay_raw_body'] ) ) {
	$uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
	$qs  = (string) ( $_SERVER['QUERY_STRING'] ?? '' );
	$hay = $uri . '?' . $qs;
	if ( false !== stripos( $hay, 'infinitepay_webhook' )
		|| false !== stripos( $uri, 'woo-atomti-infinitepay/v1/webhook' ) ) {
		$GLOBALS['woo_atomti_infinitepay_raw_body'] = (string) file_get_contents( 'php://input' );
	}
}

/**
 * Declara compatibilidade com HPOS (High-Performance Order Storage) e Blocks.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WOO_ATOMTI_INFINITEPAY_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', WOO_ATOMTI_INFINITEPAY_FILE, true );
		}
	}
);

/**
 * Ativação: agenda o cron do reconciler.
 */
register_activation_hook(
	WOO_ATOMTI_INFINITEPAY_FILE,
	static function () {
		require_once WOO_ATOMTI_INFINITEPAY_PATH . 'includes/class-wc-infinitypay-reconciler.php';
		WC_InfinitePay_Reconciler::maybe_schedule();
	}
);

/**
 * Desativação: remove o cron do reconciler.
 */
register_deactivation_hook(
	WOO_ATOMTI_INFINITEPAY_FILE,
	static function () {
		require_once WOO_ATOMTI_INFINITEPAY_PATH . 'includes/class-wc-infinitypay-reconciler.php';
		WC_InfinitePay_Reconciler::unschedule();
	}
);

/**
 * Verifica se o WooCommerce está ativo antes de carregar o plugin.
 */
add_action(
	'plugins_loaded',
	static function () {
		load_plugin_textdomain( 'woo-atomti-infinitypay', false, dirname( plugin_basename( WOO_ATOMTI_INFINITEPAY_FILE ) ) . '/languages' );

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-error"><p>';
					echo esc_html__( 'Atomti InfinitePay requer o WooCommerce ativo.', 'woo-atomti-infinitypay' );
					echo '</p></div>';
				}
			);
			return;
		}

		require_once WOO_ATOMTI_INFINITEPAY_PATH . 'includes/class-wc-infinitypay-logger.php';
		require_once WOO_ATOMTI_INFINITEPAY_PATH . 'includes/class-wc-infinitypay-cache.php';
		require_once WOO_ATOMTI_INFINITEPAY_PATH . 'includes/class-wc-infinitypay-api.php';
		require_once WOO_ATOMTI_INFINITEPAY_PATH . 'includes/class-wc-infinitypay-gateway.php';
		require_once WOO_ATOMTI_INFINITEPAY_PATH . 'includes/class-wc-infinitypay-gateway-pix.php';
		require_once WOO_ATOMTI_INFINITEPAY_PATH . 'includes/class-wc-infinitypay-gateway-credit.php';
		require_once WOO_ATOMTI_INFINITEPAY_PATH . 'includes/class-wc-infinitypay-webhook.php';
		require_once WOO_ATOMTI_INFINITEPAY_PATH . 'includes/class-wc-infinitypay-return.php';
		require_once WOO_ATOMTI_INFINITEPAY_PATH . 'includes/class-wc-infinitypay-reconciler.php';
		require_once WOO_ATOMTI_INFINITEPAY_PATH . 'includes/class-wc-infinitypay-admin.php';
		require_once WOO_ATOMTI_INFINITEPAY_PATH . 'includes/class-wc-infinitypay-diagnostics.php';

		add_filter(
			'woocommerce_payment_gateways',
			static function ( array $gateways ): array {
				$gateways[] = 'WC_Gateway_InfinitePay_Pix';
				$gateways[] = 'WC_Gateway_InfinitePay_Credit';
				return $gateways;
			}
		);

		add_filter(
			'plugin_action_links_' . plugin_basename( WOO_ATOMTI_INFINITEPAY_FILE ),
			static function ( array $links ): array {
				$settings_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=infinitepay_pix' );
				array_unshift( $links, '<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Configurações', 'woo-atomti-infinitypay' ) . '</a>' );
				return $links;
			}
		);

		WC_InfinitePay_Cache::init();
		WC_InfinitePay_Webhook::init();
		WC_InfinitePay_Return::init();
		WC_InfinitePay_Reconciler::init();
		WC_InfinitePay_Admin::init();
		WC_InfinitePay_Diagnostics::init();

		add_action(
			'wp_enqueue_scripts',
			static function () {
				if ( function_exists( 'is_checkout' ) && ( is_checkout() || is_wc_endpoint_url( 'order-pay' ) ) ) {
					wp_enqueue_style(
						'woo-atomti-infinitepay-checkout',
						WOO_ATOMTI_INFINITEPAY_URL . 'assets/css/checkout.css',
						[],
						WOO_ATOMTI_INFINITEPAY_VERSION
					);
				}
			}
		);
	},
	11
);

/**
 * Registra os métodos de pagamento no novo checkout em blocos.
 */
add_action(
	'woocommerce_blocks_loaded',
	static function () {
		if ( ! class_exists( 'Automattic\\WooCommerce\\Blocks\\Payments\\Integrations\\AbstractPaymentMethodType' ) ) {
			return;
		}

		require_once WOO_ATOMTI_INFINITEPAY_PATH . 'includes/blocks/class-wc-infinitypay-blocks-pix.php';
		require_once WOO_ATOMTI_INFINITEPAY_PATH . 'includes/blocks/class-wc-infinitypay-blocks-credit.php';

		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ) {
				$registry->register( new WC_InfinitePay_Blocks_Pix() );
				$registry->register( new WC_InfinitePay_Blocks_Credit() );
			}
		);
	}
);
