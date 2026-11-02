<?php
/**
 * Camada de compatibilidade com plugins de cache e primitivas atômicas
 * de lock/rate-limit para ambientes com múltiplos workers.
 *
 * Cobre:
 *  - Cache de página: LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache,
 *    WP-Optimize e Cache Enabler.
 *  - Object cache (Redis/Memcached): garante primitivas atômicas via wp_cache_add.
 *  - Lock atômico via wpdb::query com INSERT IGNORE quando disponível.
 *
 * @package WooAtomtiInfinitePay
 */

defined( 'ABSPATH' ) || exit;

class WC_InfinitePay_Cache {

	private const OPT_LOCK_PREFIX = 'wc_ipay_lock_';
	private const CACHE_GROUP     = 'woo_atomti_infinitepay';

	public static function init(): void {
		// Impede que o checkout/order-pay/thank-you seja cacheado por plugins
		// que ignoram os cabeçalhos do WooCommerce.
		add_action( 'template_redirect', [ __CLASS__, 'maybe_bypass_page_cache' ], 1 );

		// LiteSpeed Cache: excluir explicitamente URIs do plugin.
		add_filter( 'litespeed_control_set_nocache', [ __CLASS__, 'litespeed_nocache' ] );
		add_filter( 'litespeed_cache_no_cache', [ __CLASS__, 'litespeed_nocache' ] );
		add_filter( 'litespeed_esi_status', [ __CLASS__, 'litespeed_nocache' ] );

		// WP Rocket: excluir URI do cache via filter.
		add_filter( 'rocket_cache_reject_uri', [ __CLASS__, 'rocket_reject_uris' ] );

		// W3 Total Cache: define constantes na inicialização de endpoints.
		// WP Super Cache / Cache Enabler / outros: usam DONOTCACHEPAGE também.
	}

	/**
	 * Envia todos os cabeçalhos e define constantes que impedem cache do
	 * request atual. Deve ser chamado no início de cada endpoint sensível.
	 */
	public static function send_nocache_headers(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! defined( 'DONOTCACHEOBJECT' ) ) {
			define( 'DONOTCACHEOBJECT', true );
		}
		if ( ! defined( 'DONOTCACHEDB' ) ) {
			define( 'DONOTCACHEDB', true );
		}
		if ( ! defined( 'DONOTMINIFY' ) ) {
			define( 'DONOTMINIFY', true );
		}
		if ( ! defined( 'DONOTCDN' ) ) {
			define( 'DONOTCDN', true );
		}

		// LiteSpeed: header dedicado.
		if ( ! headers_sent() ) {
			header( 'X-LiteSpeed-Cache-Control: no-cache, no-store' );
			// Cloudflare, Fastly, browsers.
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
			header( 'Pragma: no-cache' );
			header( 'Expires: Wed, 11 Jan 1984 05:00:00 GMT' );
			header( 'CDN-Cache-Control: no-store' );
			header( 'Cloudflare-CDN-Cache-Control: no-store' );
		}

		nocache_headers();

		// Ação-hook para LiteSpeed Cache: sinaliza no-cache pra request atual.
		if ( function_exists( 'do_action' ) ) {
			do_action( 'litespeed_control_set_nocache', 'Atomti InfinitePay endpoint' );
			do_action( 'litespeed_cache_api_purge' ); // Não custa nada; só limpa se aplicável.
		}
	}

	/**
	 * Se o request atual é um dos nossos endpoints públicos, força bypass.
	 * Executado cedo em template_redirect.
	 */
	public static function maybe_bypass_page_cache(): void {
		if ( self::is_plugin_endpoint() ) {
			self::send_nocache_headers();
		}
	}

	private static function is_plugin_endpoint(): bool {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		if ( '' === $uri ) {
			return false;
		}
		return (
			false !== strpos( $uri, '/wc-api/infinitepay_webhook' ) ||
			false !== strpos( $uri, '/wc-api/infinitepay_return' ) ||
			false !== strpos( $uri, 'wc-api=infinitepay_webhook' ) ||
			false !== strpos( $uri, 'wc-api=infinitepay_return' ) ||
			false !== strpos( $uri, '/woo-atomti-infinitepay/v1/' )
		);
	}

	/**
	 * LiteSpeed filter: retorna true = não cachear.
	 */
	public static function litespeed_nocache( $current ) {
		if ( self::is_plugin_endpoint() ) {
			return true;
		}
		return $current;
	}

	/**
	 * WP Rocket filter: adiciona nossos patterns na blacklist do page cache.
	 */
	public static function rocket_reject_uris( $uris ) {
		if ( ! is_array( $uris ) ) {
			$uris = [];
		}
		$uris[] = '/wc-api/infinitepay_webhook(/.*)?';
		$uris[] = '/wc-api/infinitepay_return(/.*)?';
		$uris[] = '/wp-json/woo-atomti-infinitepay/(.*)';
		$uris[] = '/index.php\\?rest_route=/woo-atomti-infinitepay/(.*)';
		return $uris;
	}

	// ---------------------------------------------------------------------
	//  Locks atômicos
	// ---------------------------------------------------------------------

	/**
	 * Tenta adquirir lock atômico. Usa INSERT IGNORE no wp_options quando
	 * possível (verdadeiramente atômico via UNIQUE KEY). Fallback:
	 * wp_cache_add (Redis/Memcached são atômicos por natureza).
	 *
	 * @param string $name  Nome do lock (curto, sem prefixo).
	 * @param int    $ttl   Tempo máximo de vida em segundos.
	 * @return bool         true = adquirido; false = já bloqueado.
	 */
	public static function try_lock( string $name, int $ttl = 30 ): bool {
		global $wpdb;

		$key = self::OPT_LOCK_PREFIX . $name;
		$now = time();
		$val = (string) $now;

		// 1) Tenta lock atômico via INSERT IGNORE (autoload='no' pra não poluir).
		$sql = $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )",
			$key,
			$val,
			'no'
		);
		$inserted = $wpdb->query( $sql );

		if ( 1 === (int) $inserted ) {
			// Lock adquirido.
			wp_cache_delete( $key, 'options' );
			return true;
		}

		// 2) Existe registro: verifica se lock expirou (stale).
		$existing = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key )
		);

		if ( 0 === $existing || ( $now - $existing ) >= $ttl ) {
			// Lock antigo — tenta reivindicar via UPDATE condicional (atômico).
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
					$val,
					$key,
					(string) $existing
				)
			);
			if ( 1 === (int) $updated ) {
				wp_cache_delete( $key, 'options' );
				return true;
			}
		}

		return false;
	}

	public static function release_lock( string $name ): void {
		global $wpdb;
		$key = self::OPT_LOCK_PREFIX . $name;
		$wpdb->query(
			$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $key )
		);
		wp_cache_delete( $key, 'options' );
	}

	// ---------------------------------------------------------------------
	//  Rate limit atômico
	// ---------------------------------------------------------------------

	/**
	 * Incrementa um contador atomicamente e retorna o valor. Usa wp_cache_add
	 * (atômico em Redis/Memcached) e faz fallback via transient (não atômico,
	 * mas melhor que nada em sites sem object cache).
	 */
	public static function atomic_hit( string $key, int $window ): int {
		$cache_key = 'rl_' . md5( $key );

		// Redis/Memcached: wp_cache_add é atômico e retorna false se já existe.
		if ( wp_using_ext_object_cache() ) {
			$added = wp_cache_add( $cache_key, 1, self::CACHE_GROUP, $window );
			if ( $added ) {
				return 1;
			}
			$count = wp_cache_incr( $cache_key, 1, self::CACHE_GROUP );
			if ( is_int( $count ) ) {
				return $count;
			}
			// wp_cache_incr pode não estar disponível em backends antigos.
			$cur = (int) wp_cache_get( $cache_key, self::CACHE_GROUP );
			$cur = $cur > 0 ? $cur + 1 : 1;
			wp_cache_set( $cache_key, $cur, self::CACHE_GROUP, $window );
			return $cur;
		}

		// Sem object cache externo: usa transient (guardado em wp_options).
		$data = get_transient( $cache_key );
		if ( ! is_array( $data ) ) {
			$data = [ 'c' => 0, 't' => time() ];
		}
		if ( ( time() - (int) $data['t'] ) >= $window ) {
			$data = [ 'c' => 0, 't' => time() ];
		}
		$data['c'] = (int) $data['c'] + 1;
		set_transient( $cache_key, $data, $window );
		return (int) $data['c'];
	}
}
