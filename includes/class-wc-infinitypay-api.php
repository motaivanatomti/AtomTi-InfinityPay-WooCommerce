<?php
/**
 * Cliente HTTP do Checkout Integrado da InfinitePay.
 *
 * Endpoints públicos (Checkout Integrado):
 *  - POST https://api.checkout.infinitepay.io/links
 *  - POST https://api.checkout.infinitepay.io/payment_check
 *
 * @package WooAtomtiInfinitePay
 */

defined( 'ABSPATH' ) || exit;

class WC_InfinitePay_API {

	public const BASE_URL         = 'https://api.checkout.infinitepay.io';
	public const ENDPOINT_LINKS   = '/links';
	public const ENDPOINT_CHECK   = '/payment_check';
	public const HTTP_TIMEOUT     = 20;

	/**
	 * Cria um link de checkout hospedado.
	 *
	 * @param array $payload Payload já montado (handle, items, redirect_url, webhook_url etc.).
	 * @return array {
	 *     @type bool   $success
	 *     @type array  $data     Corpo decodificado da resposta.
	 *     @type string $error    Mensagem de erro humanizada, quando aplicável.
	 *     @type int    $status   Código HTTP.
	 * }
	 */
	public static function create_link( array $payload ): array {
		return self::request( self::ENDPOINT_LINKS, $payload );
	}

	/**
	 * Consulta o status real de uma transação. Esta é a única fonte de verdade
	 * sobre pagamento — nem redirect_url nem webhook devem ser confiados isoladamente.
	 *
	 * @param string $handle
	 * @param string $order_nsu
	 * @param string $transaction_nsu
	 * @param string $slug
	 */
	public static function check_payment( string $handle, string $order_nsu, string $transaction_nsu, string $slug ): array {
		if ( WC_Gateway_InfinitePay::is_lenc_token( $slug ) || WC_Gateway_InfinitePay::slug_is_handle( $slug ) ) {
			$slug = '';
		}
		if ( 0 === strncmp( $transaction_nsu, 'wc-', 3 ) ) {
			$transaction_nsu = '';
		}

		if ( '' !== $slug ) {
			$result = self::request_payment_check( $handle, $order_nsu, $transaction_nsu, $slug );
			if ( self::response_says_paid( $result ) ) {
				return $result;
			}
			if ( '' !== $transaction_nsu ) {
				return $result;
			}
		}

		return self::request_payment_check( $handle, $order_nsu, $transaction_nsu, $slug );
	}

	private static function request_payment_check( string $handle, string $order_nsu, string $transaction_nsu, string $slug ): array {
		$body = [
			'handle'    => $handle,
			'order_nsu' => $order_nsu,
		];
		if ( '' !== $slug ) {
			$body['slug']         = $slug;
			$body['invoice_slug'] = $slug;
		}
		if ( '' !== $transaction_nsu ) {
			$body['transaction_nsu'] = $transaction_nsu;
		}
		return self::request( self::ENDPOINT_CHECK, $body );
	}

	private static function response_says_paid( array $result ): bool {
		return ! empty( $result['success'] )
			&& ! empty( $result['data']['paid'] )
			&& ! empty( $result['data']['success'] );
	}

	/**
	 * Executa a requisição HTTP e normaliza o retorno.
	 */
	private static function request( string $endpoint, array $body ): array {
		$url = self::BASE_URL . $endpoint;

		$args = [
			'timeout' => self::HTTP_TIMEOUT,
			'headers' => [
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
				'User-Agent'   => 'Atomti-InfinitePay-WooCommerce/' . WOO_ATOMTI_INFINITEPAY_VERSION . '; ' . home_url(),
			],
			'body'    => wp_json_encode( $body ),
		];

		WC_InfinitePay_Logger::debug(
			sprintf( 'POST %s | payload=%s', $url, WC_InfinitePay_Logger::format( self::redact( $body ) ) )
		);

		$response = wp_remote_post( $url, $args );

		if ( is_wp_error( $response ) ) {
			$msg = $response->get_error_message();
			WC_InfinitePay_Logger::error( sprintf( 'HTTP erro em %s: %s', $endpoint, $msg ) );
			return [
				'success' => false,
				'data'    => [],
				'error'   => $msg,
				'status'  => 0,
			];
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = (string) wp_remote_retrieve_body( $response );
		$data   = json_decode( $raw, true );

		if ( ! is_array( $data ) ) {
			WC_InfinitePay_Logger::error( sprintf( 'Resposta inválida (%d) em %s: %s', $status, $endpoint, $raw ) );
			return [
				'success' => false,
				'data'    => [],
				'error'   => __( 'Resposta inválida da InfinitePay.', 'woo-atomti-infinitypay' ),
				'status'  => $status,
			];
		}

		WC_InfinitePay_Logger::debug( sprintf( 'HTTP %d %s | resp=%s', $status, $endpoint, WC_InfinitePay_Logger::format( $data ) ) );

		if ( $status >= 200 && $status < 300 ) {
			return [
				'success' => true,
				'data'    => $data,
				'error'   => '',
				'status'  => $status,
			];
		}

		$message = '';
		if ( isset( $data['message'] ) && is_string( $data['message'] ) ) {
			$message = $data['message'];
		} elseif ( isset( $data['error'] ) && is_string( $data['error'] ) ) {
			$message = $data['error'];
		}

		// Se a API devolveu detalhes (errors[], validation, campo específico), anexa
		// à mensagem para o admin ver *qual* campo falhou, não só "Unable to...".
		$detail = self::extract_error_detail( $data );
		if ( '' !== $detail ) {
			$message = '' !== $message ? ( $message . ' — ' . $detail ) : $detail;
		}

		if ( false !== stripos( $message, 'Total price must be greater than 1' ) ) {
			$message = __( 'A InfinitePay só aceita pedidos acima de R$ 1,00.', 'woo-atomti-infinitypay' );
		}

		// Loga o corpo cru quando é 4xx/5xx — respeitando o redact aplicado no debug acima.
		WC_InfinitePay_Logger::error(
			sprintf( 'HTTP %d %s falhou. Corpo=%s', $status, $endpoint, WC_InfinitePay_Logger::format( $data ) )
		);

		return [
			'success' => false,
			'data'    => $data,
			'error'   => $message !== '' ? $message : sprintf(
				/* translators: %d: HTTP status code */
				__( 'A InfinitePay retornou HTTP %d.', 'woo-atomti-infinitypay' ),
				$status
			),
			'status'  => $status,
		];
	}

	/**
	 * Extrai detalhes acionáveis do corpo de erro. Cobre variações comuns:
	 * `errors: {campo: [msgs]}`, `errors: {items:[{price:[...]}]}`, `validation`, `details`.
	 */
	private static function extract_error_detail( array $data ): string {
		$parts = [];
		if ( isset( $data['errors'] ) && is_array( $data['errors'] ) ) {
			self::flatten_errors( $data['errors'], $parts );
		}
		if ( isset( $data['validation'] ) && is_array( $data['validation'] ) ) {
			self::flatten_errors( $data['validation'], $parts );
		}
		if ( isset( $data['details'] ) && is_string( $data['details'] ) ) {
			$parts[] = $data['details'];
		}
		$parts = array_values( array_unique( array_filter( array_map( 'trim', $parts ) ) ) );
		return implode( ' | ', array_slice( $parts, 0, 8 ) );
	}

	/**
	 * @param mixed    $node
	 * @param string[] $parts
	 */
	private static function flatten_errors( $node, array &$parts, string $prefix = '' ): void {
		if ( is_string( $node ) || is_numeric( $node ) ) {
			$text = trim( (string) $node );
			if ( '' === $text || 0 === strcasecmp( $text, 'Array' ) ) {
				return;
			}
			$parts[] = '' !== $prefix ? $prefix . ': ' . $text : $text;
			return;
		}
		if ( ! is_array( $node ) ) {
			return;
		}
		foreach ( $node as $key => $val ) {
			$label = $prefix;
			if ( is_string( $key ) && ! ctype_digit( $key ) ) {
				$label = '' !== $prefix ? $prefix . '.' . $key : $key;
			}
			self::flatten_errors( $val, $parts, $label );
		}
	}

	/**
	 * Remove/tronca campos sensíveis antes de gravar em log.
	 */
	private static function redact( array $payload ): array {
		if ( isset( $payload['customer']['phone_number'] ) ) {
			$payload['customer']['phone_number'] = self::mask( (string) $payload['customer']['phone_number'] );
		}
		if ( isset( $payload['customer']['email'] ) ) {
			$payload['customer']['email'] = self::mask_email( (string) $payload['customer']['email'] );
		}
		return $payload;
	}

	private static function mask( string $value ): string {
		$len = strlen( $value );
		if ( $len <= 4 ) {
			return str_repeat( '*', $len );
		}
		return substr( $value, 0, 2 ) . str_repeat( '*', $len - 4 ) . substr( $value, -2 );
	}

	private static function mask_email( string $email ): string {
		$parts = explode( '@', $email );
		if ( count( $parts ) !== 2 ) {
			return self::mask( $email );
		}
		return self::mask( $parts[0] ) . '@' . $parts[1];
	}
}
