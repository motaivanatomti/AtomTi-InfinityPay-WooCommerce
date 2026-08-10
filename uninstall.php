<?php
/**
 * Rotina de desinstalação.
 *
 * Por padrão, NÃO apagamos nada — se o admin desinstalar o plugin por engano
 * ou for reinstalar depois, as configurações e histórico permanecem intactos.
 *
 * A limpeza só acontece se, antes de desinstalar, o admin tiver marcado a
 * opção "Remover todos os dados ao desinstalar" nas configurações de qualquer
 * um dos gateways InfinitePay.
 *
 * Independente da opção, metadados dos pedidos (transaction_nsu, invoice_slug,
 * receipt_url etc.) NUNCA são apagados — fazem parte do histórico da venda.
 *
 * @package WooAtomtiInfinitePay
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$should_delete = 'yes' === get_option( 'woo_atomti_infinitepay_delete_on_uninstall', 'no' );

// Cron/ações sempre são desagendados (evita evento fantasma apontando pra código inexistente).
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'woo_atomti_infinitepay_reconcile', [], 'woo-atomti-infinitepay' );
}
$timestamp = wp_next_scheduled( 'woo_atomti_infinitepay_reconcile' );
while ( $timestamp ) {
	wp_unschedule_event( $timestamp, 'woo_atomti_infinitepay_reconcile' );
	$timestamp = wp_next_scheduled( 'woo_atomti_infinitepay_reconcile' );
}

if ( ! $should_delete ) {
	// Modo padrão: preserva tudo. Sai sem tocar em options ou metas.
	return;
}

// Modo destrutivo: admin marcou explicitamente a opção nas configurações.
delete_option( 'woo_atomti_infinitepay_handle' );
delete_option( 'woo_atomti_infinitepay_debug' );
delete_option( 'woo_atomti_infinitepay_delete_on_uninstall' );
delete_option( 'woocommerce_infinitepay_pix_settings' );
delete_option( 'woocommerce_infinitepay_credit_settings' );

// Locks e rate-limit transients residuais.
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'wc_ipay_lock_%'" );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_rl_%'" );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_timeout_rl_%'" );

// Observação: metadados dos pedidos (_infinitepay_*) NÃO são apagados —
// fazem parte do histórico da venda e podem ser necessários para auditoria,
// reembolso ou suporte ao cliente. Se o admin realmente quiser removê-los,
// deve fazer isso manualmente via WP-CLI ou SQL, com pleno conhecimento.
