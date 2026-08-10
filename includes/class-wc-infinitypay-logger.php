<?php
/**
 * Wrapper leve em cima do WC_Logger para uso interno do plugin.
 *
 * @package WooAtomtiInfinitePay
 */

defined( 'ABSPATH' ) || exit;

class WC_InfinitePay_Logger {

	private const SOURCE = 'atomti-infinitepay';

	/**
	 * Grava uma linha de log com nível configurável.
	 *
	 * @param string $message Mensagem já formatada.
	 * @param string $level   Nível: emergency, alert, critical, error, warning, notice, info, debug.
	 */
	public static function log( string $message, string $level = 'info' ): void {
		if ( ! self::is_enabled() && ! in_array( $level, [ 'error', 'critical', 'alert', 'emergency' ], true ) ) {
			return;
		}

		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		$logger = wc_get_logger();
		$logger->log( $level, $message, [ 'source' => self::SOURCE ] );
	}

	public static function info( string $message ): void {
		self::log( $message, 'info' );
	}

	public static function error( string $message ): void {
		self::log( $message, 'error' );
	}

	public static function debug( string $message ): void {
		self::log( $message, 'debug' );
	}

	/**
	 * Serializa contexto para o log sem vazar dados sensíveis.
	 *
	 * @param mixed $data Dados arbitrários (array/objeto/escalar).
	 */
	public static function format( $data ): string {
		return wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	private static function is_enabled(): bool {
		$enabled = get_option( 'woo_atomti_infinitepay_debug', 'no' );
		return 'yes' === $enabled;
	}
}
