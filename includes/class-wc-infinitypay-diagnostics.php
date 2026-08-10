<?php
/**
 * Diagnóstico executado pelo botão "Testar integração" no admin.
 *
 * Ordem dos testes:
 *   1. Requisitos: PHP, WordPress e WooCommerce (versões mínimas).
 *   2. HPOS: se está ativo (WC 10+ padrão).
 *   3. Cron: Actions Scheduler ou wp-cron agendado.
 *   4. Object cache: Redis/Memcached disponível?
 *   5. Configuração: InfiniteTag preenchida e gateways habilitados.
 *   6. Conectividade: DNS/TLS até api.checkout.infinitepay.io.
 *   7. Credencial: POST /links com payload mínimo válido — cria um link real
 *      (não cobra ninguém — ele fica flutuando; se o admin quiser, pode acessar).
 *   8. Webhook: nossa URL responde no ambiente atual (self-check com POST vazio).
 *
 * @package WooAtomtiInfinitePay
 */

defined( 'ABSPATH' ) || exit;

class WC_InfinitePay_Diagnostics {

	private const AJAX_ACTION = 'woo_atomti_infinitepay_diagnostics';
	private const NONCE       = 'woo_atomti_infinitepay_diag';

	public static function init(): void {
		add_action( 'wp_ajax_' . self::AJAX_ACTION, [ __CLASS__, 'ajax_handle' ] );
	}

	public static function ajax_action(): string {
		return self::AJAX_ACTION;
	}

	public static function ajax_nonce(): string {
		return wp_create_nonce( self::NONCE );
	}

	public static function ajax_handle(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permissão negada.', 'woo-atomti-infinitypay' ) ], 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );

		wp_send_json_success( [ 'tests' => self::run_all() ] );
	}

	/**
	 * Executa toda a bateria de testes.
	 *
	 * @return array<int, array{name:string,status:string,message:string,detail:string}>
	 *   status: 'ok' | 'warn' | 'fail' | 'info'
	 */
	public static function run_all(): array {
		return [
			self::check_php(),
			self::check_wordpress(),
			self::check_woocommerce(),
			self::check_currency(),
			self::check_hpos(),
			self::check_scheduler(),
			self::check_object_cache(),
			self::check_handle(),
			self::check_gateways_enabled(),
			self::check_api_reachability(),
			self::check_checkout_enabled(),
			self::check_api_credential(),
			self::check_webhook_reachable(),
		];
	}

	// -----------------------------------------------------------------
	//  Testes individuais
	// -----------------------------------------------------------------

	private static function check_php(): array {
		$min = '7.4';
		$cur = PHP_VERSION;
		if ( version_compare( $cur, $min, '>=' ) ) {
			return self::ok(
				__( 'Versão do PHP', 'woo-atomti-infinitypay' ),
				sprintf( __( 'PHP %s (mínimo %s)', 'woo-atomti-infinitypay' ), $cur, $min )
			);
		}
		return self::fail(
			__( 'Versão do PHP', 'woo-atomti-infinitypay' ),
			sprintf( __( 'PHP %s — atualize para %s ou superior.', 'woo-atomti-infinitypay' ), $cur, $min )
		);
	}

	private static function check_wordpress(): array {
		global $wp_version;
		$min = '6.0';
		if ( isset( $wp_version ) && version_compare( $wp_version, $min, '>=' ) ) {
			return self::ok(
				__( 'Versão do WordPress', 'woo-atomti-infinitypay' ),
				sprintf( __( 'WordPress %s (mínimo %s)', 'woo-atomti-infinitypay' ), $wp_version, $min )
			);
		}
		return self::warn(
			__( 'Versão do WordPress', 'woo-atomti-infinitypay' ),
			sprintf( __( 'WordPress %s — recomendamos %s ou superior.', 'woo-atomti-infinitypay' ), $wp_version ?? '?', $min )
		);
	}

	private static function check_woocommerce(): array {
		if ( ! defined( 'WC_VERSION' ) ) {
			return self::fail(
				__( 'WooCommerce', 'woo-atomti-infinitypay' ),
				__( 'WooCommerce não está ativo.', 'woo-atomti-infinitypay' )
			);
		}
		$min = '7.5';
		if ( version_compare( WC_VERSION, $min, '>=' ) ) {
			return self::ok(
				__( 'WooCommerce', 'woo-atomti-infinitypay' ),
				sprintf( __( 'WooCommerce %s (mínimo %s)', 'woo-atomti-infinitypay' ), WC_VERSION, $min )
			);
		}
		return self::fail(
			__( 'WooCommerce', 'woo-atomti-infinitypay' ),
			sprintf( __( 'WooCommerce %s — atualize para %s ou superior.', 'woo-atomti-infinitypay' ), WC_VERSION, $min )
		);
	}

	private static function check_currency(): array {
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
		if ( 'BRL' === $currency ) {
			return self::ok(
				__( 'Moeda da loja', 'woo-atomti-infinitypay' ),
				__( 'BRL (Real brasileiro)', 'woo-atomti-infinitypay' )
			);
		}
		return self::fail(
			__( 'Moeda da loja', 'woo-atomti-infinitypay' ),
			sprintf( __( '%s — a InfinitePay só processa BRL. Altere em WooCommerce → Configurações → Geral.', 'woo-atomti-infinitypay' ), $currency ?: '(vazia)' )
		);
	}

	private static function check_hpos(): array {
		if ( WC_Gateway_InfinitePay::is_hpos_enabled() ) {
			return self::ok(
				__( 'HPOS (High-Performance Order Storage)', 'woo-atomti-infinitypay' ),
				__( 'HPOS ativo — plugin declarado compatível.', 'woo-atomti-infinitypay' )
			);
		}
		return self::info(
			__( 'HPOS (High-Performance Order Storage)', 'woo-atomti-infinitypay' ),
			__( 'HPOS desativado. Ainda funciona no modo legacy; se estiver em WC 10+ recomenda-se ativar em Configurações → Recursos.', 'woo-atomti-infinitypay' )
		);
	}

	private static function check_scheduler(): array {
		if ( WC_InfinitePay_Reconciler::has_action_scheduler() ) {
			$next = as_next_scheduled_action( WC_InfinitePay_Reconciler::CRON_HOOK, [], WC_InfinitePay_Reconciler::AS_GROUP );
			if ( $next ) {
				$when = human_time_diff( time(), (int) $next );
				return self::ok(
					__( 'Reconciliador (Actions Scheduler)', 'woo-atomti-infinitypay' ),
					sprintf(
						/* translators: %s: tempo relativo */
						__( 'Actions Scheduler ativo; próxima execução em %s.', 'woo-atomti-infinitypay' ),
						$when
					)
				);
			}
			return self::warn(
				__( 'Reconciliador (Actions Scheduler)', 'woo-atomti-infinitypay' ),
				__( 'Actions Scheduler disponível, mas o job não está agendado. Desative e reative o plugin.', 'woo-atomti-infinitypay' )
			);
		}

		$next = wp_next_scheduled( WC_InfinitePay_Reconciler::CRON_HOOK );
		if ( $next ) {
			$when = human_time_diff( time(), (int) $next );
			return self::ok(
				__( 'Reconciliador (wp-cron)', 'woo-atomti-infinitypay' ),
				sprintf(
					/* translators: %s: tempo relativo */
					__( 'wp-cron agendado; próxima execução em %s. Considere apontar wp-cron para o cron do SO.', 'woo-atomti-infinitypay' ),
					$when
				)
			);
		}
		return self::fail(
			__( 'Reconciliador', 'woo-atomti-infinitypay' ),
			__( 'Nenhum agendamento ativo. Desative e reative o plugin para reagendar.', 'woo-atomti-infinitypay' )
		);
	}

	private static function check_object_cache(): array {
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			return self::ok(
				__( 'Object cache externo', 'woo-atomti-infinitypay' ),
				__( 'Redis/Memcached ativo — locks e rate-limit realmente atômicos.', 'woo-atomti-infinitypay' )
			);
		}
		return self::info(
			__( 'Object cache externo', 'woo-atomti-infinitypay' ),
			__( 'Sem object cache externo. Locks usam INSERT IGNORE (ainda atômico via UNIQUE KEY); rate-limit usa transient. Aceitável para escalas pequenas/médias.', 'woo-atomti-infinitypay' )
		);
	}

	private static function check_handle(): array {
		$handle = WC_Gateway_InfinitePay::normalize_handle( (string) get_option( 'woo_atomti_infinitepay_handle', '' ) );
		if ( '' === $handle ) {
			return self::fail(
				__( 'InfiniteTag (handle)', 'woo-atomti-infinitypay' ),
				__( 'Ainda não configurada. Informe o campo acima e salve antes de testar.', 'woo-atomti-infinitypay' )
			);
		}
		if ( ! preg_match( '/^[A-Za-z0-9_.-]{2,32}$/', $handle ) ) {
			return self::warn(
				__( 'InfiniteTag (handle)', 'woo-atomti-infinitypay' ),
				sprintf(
					/* translators: %s: handle */
					__( '"%s" tem caracteres incomuns. A InfinitePay geralmente aceita letras, números, "_", "-" e ".".', 'woo-atomti-infinitypay' ),
					$handle
				)
			);
		}
		return self::ok(
			__( 'InfiniteTag (handle)', 'woo-atomti-infinitypay' ),
			sprintf( '$%s', $handle )
		);
	}

	private static function check_gateways_enabled(): array {
		$pix    = get_option( 'woocommerce_infinitepay_pix_settings', [] );
		$credit = get_option( 'woocommerce_infinitepay_credit_settings', [] );
		$pix_on = is_array( $pix ) && 'yes' === ( $pix['enabled'] ?? 'no' );
		$cc_on  = is_array( $credit ) && 'yes' === ( $credit['enabled'] ?? 'no' );

		if ( ! $pix_on && ! $cc_on ) {
			return self::warn(
				__( 'Gateways InfinitePay', 'woo-atomti-infinitypay' ),
				__( 'Nem Pix nem Cartão estão habilitados na finalização.', 'woo-atomti-infinitypay' )
			);
		}
		$parts = [];
		if ( $pix_on ) {
			$parts[] = 'Pix';
		}
		if ( $cc_on ) {
			$parts[] = __( 'Cartão', 'woo-atomti-infinitypay' );
		}
		return self::ok(
			__( 'Gateways InfinitePay', 'woo-atomti-infinitypay' ),
			sprintf(
				/* translators: %s: métodos habilitados */
				__( 'Habilitados: %s', 'woo-atomti-infinitypay' ),
				implode( ' + ', $parts )
			)
		);
	}

	private static function check_api_reachability(): array {
		$response = wp_remote_get(
			WC_InfinitePay_API::BASE_URL,
			[ 'timeout' => 8, 'redirection' => 0 ]
		);
		if ( is_wp_error( $response ) ) {
			return self::fail(
				__( 'Conectividade com a API', 'woo-atomti-infinitypay' ),
				sprintf(
					/* translators: %s: mensagem de erro */
					__( 'Falha ao conectar em api.checkout.infinitepay.io: %s', 'woo-atomti-infinitypay' ),
					$response->get_error_message()
				)
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		return self::ok(
			__( 'Conectividade com a API', 'woo-atomti-infinitypay' ),
			sprintf(
				/* translators: %d: HTTP status */
				__( 'api.checkout.infinitepay.io respondeu HTTP %d (DNS + TLS OK).', 'woo-atomti-infinitypay' ),
				$status
			)
		);
	}

	/**
	 * Baixa a página pública do handle (https://checkout.infinitepay.io/<handle>)
	 * e classifica o estado real da conta. É o único jeito confiável de detectar
	 * "Checkout Integrado desativado no app" — a API `/links` devolve 422 genérico
	 * ("Unable to create checkout link") sem indicar isso.
	 *
	 * Estados observados:
	 *   • "Página não encontrada"       → handle não existe (erro de digitação/case)
	 *   • "Algo deu errado"             → handle existe, mas Checkout Integrado desativado
	 *   • qualquer outro HTML com form → OK
	 */
	private static function check_checkout_enabled(): array {
		$handle = WC_Gateway_InfinitePay::normalize_handle( (string) get_option( 'woo_atomti_infinitepay_handle', '' ) );
		if ( '' === $handle ) {
			return self::info(
				__( 'Checkout Integrado da conta', 'woo-atomti-infinitypay' ),
				__( 'Pulado — sem InfiniteTag configurada.', 'woo-atomti-infinitypay' )
			);
		}

		$url      = 'https://checkout.infinitepay.io/' . rawurlencode( $handle );
		$response = wp_remote_get(
			$url,
			[ 'timeout' => 8, 'redirection' => 2, 'headers' => [ 'Accept' => 'text/html' ] ]
		);

		if ( is_wp_error( $response ) ) {
			return self::warn(
				__( 'Checkout Integrado da conta', 'woo-atomti-infinitypay' ),
				sprintf(
					/* translators: %s: erro */
					__( 'Não foi possível verificar o estado da conta: %s', 'woo-atomti-infinitypay' ),
					$response->get_error_message()
				)
			);
		}

		$body = (string) wp_remote_retrieve_body( $response );

		if ( false !== stripos( $body, 'Página não encontrada' ) ) {
			return self::fail(
				__( 'Checkout Integrado da conta', 'woo-atomti-infinitypay' ),
				sprintf(
					/* translators: 1: handle, 2: URL */
					__( 'A InfinitePay não encontrou a conta "%1$s". Verifique se a InfiniteTag está correta (deve estar como aparece no app InfinitePay, sem o "$"). Testado em: %2$s', 'woo-atomti-infinitypay' ),
					$handle,
					$url
				)
			);
		}

		if ( false !== stripos( $body, 'Algo deu errado' ) ) {
			return self::fail(
				__( 'Checkout Integrado da conta', 'woo-atomti-infinitypay' ),
				sprintf(
					/* translators: %s: handle */
					__( 'Conta "%s" encontrada, MAS o Checkout Integrado ainda NÃO está ativado. Entre no app InfinitePay → menu → Configurações → Checkout → aceite os termos e ative. Enquanto isso não for feito, TODOS os pagamentos vão falhar com HTTP 422.', 'woo-atomti-infinitypay' ),
					$handle
				)
			);
		}

		return self::ok(
			__( 'Checkout Integrado da conta', 'woo-atomti-infinitypay' ),
			sprintf(
				/* translators: %s: URL */
				__( 'Conta ativa e Checkout Integrado habilitado. Página pública: %s', 'woo-atomti-infinitypay' ),
				$url
			)
		);
	}

	private static function check_api_credential(): array {
		$handle = WC_Gateway_InfinitePay::normalize_handle( (string) get_option( 'woo_atomti_infinitepay_handle', '' ) );
		if ( '' === $handle ) {
			return self::info(
				__( 'Credencial (POST /links)', 'woo-atomti-infinitypay' ),
				__( 'Pulado — sem InfiniteTag configurada.', 'woo-atomti-infinitypay' )
			);
		}

		$payload = [
			'handle'    => $handle,
			'order_nsu' => 'wc-diag-' . wp_generate_password( 8, false, false ),
			'items'     => [
				[
					'quantity'    => 1,
					'price'       => 10, // R$ 0,10.
					'description' => __( 'Teste de integração Atomti (não cobrar)', 'woo-atomti-infinitypay' ),
				],
			],
		];

		$response = WC_InfinitePay_API::create_link( $payload );

		if ( ! $response['success'] ) {
			return self::fail(
				__( 'Credencial (POST /links)', 'woo-atomti-infinitypay' ),
				sprintf(
					/* translators: %s: mensagem de erro */
					__( 'Não foi possível criar link de teste: %s', 'woo-atomti-infinitypay' ),
					$response['error']
				)
			);
		}

		$url  = isset( $response['data']['url'] ) ? (string) $response['data']['url'] : '';
		$slug = isset( $response['data']['invoice_slug'] ) ? (string) $response['data']['invoice_slug'] : '';

		return self::ok(
			__( 'Credencial (POST /links)', 'woo-atomti-infinitypay' ),
			sprintf(
				/* translators: 1: URL do link teste, 2: slug */
				__( 'Link de teste criado com sucesso. URL: %1$s (slug: %2$s). Como o link nunca será acessado, não gera cobrança.', 'woo-atomti-infinitypay' ),
				$url ?: '(não retornou url)',
				$slug ?: '(não retornou slug)'
			)
		);
	}

	private static function check_webhook_reachable(): array {
		$url = WC_InfinitePay_Webhook::get_url();
		if ( '' === $url ) {
			return self::fail(
				__( 'Endpoint de webhook', 'woo-atomti-infinitypay' ),
				__( 'Não foi possível obter a URL do webhook.', 'woo-atomti-infinitypay' )
			);
		}

		// POST vazio deve retornar 400 "empty body" — indica que o handler está ativo.
		$response = wp_remote_post(
			$url,
			[
				'timeout'   => 8,
				'body'      => '',
				'sslverify' => true,
				'headers'   => [ 'Content-Type' => 'application/json' ],
			]
		);

		if ( is_wp_error( $response ) ) {
			return self::warn(
				__( 'Endpoint de webhook', 'woo-atomti-infinitypay' ),
				sprintf(
					/* translators: 1: URL, 2: mensagem de erro */
					__( 'Não foi possível chamar %1$s a partir deste servidor: %2$s. Se a InfinitePay conseguir alcançá-lo externamente, ainda funciona.', 'woo-atomti-infinitypay' ),
					$url,
					$response->get_error_message()
				)
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $status, [ 400, 429 ], true ) ) {
			// 400 = "empty body" esperado; 429 = rate limit se testou várias vezes.
			return self::ok(
				__( 'Endpoint de webhook', 'woo-atomti-infinitypay' ),
				sprintf(
					/* translators: 1: URL, 2: HTTP status */
					__( '%1$s respondeu HTTP %2$d — handler ativo e recebendo POSTs.', 'woo-atomti-infinitypay' ),
					$url,
					$status
				)
			);
		}

		return self::warn(
			__( 'Endpoint de webhook', 'woo-atomti-infinitypay' ),
			sprintf(
				/* translators: 1: URL, 2: HTTP status */
				__( '%1$s respondeu HTTP %2$d. Esperado 400 (empty body). Verifique se algum plugin de segurança está bloqueando o endpoint.', 'woo-atomti-infinitypay' ),
				$url,
				$status
			)
		);
	}

	// -----------------------------------------------------------------
	//  Factories
	// -----------------------------------------------------------------

	private static function ok( string $name, string $message ): array {
		return [ 'name' => $name, 'status' => 'ok', 'message' => $message ];
	}
	private static function warn( string $name, string $message ): array {
		return [ 'name' => $name, 'status' => 'warn', 'message' => $message ];
	}
	private static function fail( string $name, string $message ): array {
		return [ 'name' => $name, 'status' => 'fail', 'message' => $message ];
	}
	private static function info( string $name, string $message ): array {
		return [ 'name' => $name, 'status' => 'info', 'message' => $message ];
	}
}
