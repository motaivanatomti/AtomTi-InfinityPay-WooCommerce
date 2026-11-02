<?php
/**
 * Classe base do gateway InfinitePay.
 * Contém toda a lógica compartilhada entre Pix e Cartão de Crédito, já que
 * ambos usam o mesmo Checkout Integrado hospedado.
 *
 * @package WooAtomtiInfinitePay
 */

defined( 'ABSPATH' ) || exit;

abstract class WC_Gateway_InfinitePay extends WC_Payment_Gateway {

	/** Sufixo do meta usado para guardar dados da InfinitePay no pedido. */
	public const META_INVOICE_SLUG    = '_infinitepay_invoice_slug';
	public const META_TRANSACTION_NSU = '_infinitepay_transaction_nsu';
	public const META_CAPTURE_METHOD  = '_infinitepay_capture_method';
	public const META_ORDER_NSU       = '_infinitepay_order_nsu';
	public const META_CHECKOUT_URL    = '_infinitepay_checkout_url';
	public const META_RECEIPT_URL     = '_infinitepay_receipt_url';
	public const META_PAID_AMOUNT     = '_infinitepay_paid_amount';
	/** Slug esperado extraído da URL do checkout, usado para validar webhooks. */
	public const META_EXPECTED_SLUG   = '_infinitepay_expected_slug';

	/**
	 * A InfinitePay recusa POST /links com total <= R$ 1,00
	 * ("Total price must be greater than 1").
	 */
	public const MIN_CHECKOUT_CENTS = 101;

	/** Método aceito por este gateway: 'pix' ou 'credit_card'. */
	protected string $capture_method = 'pix';

	/**
	 * Retorna o slug interno WooCommerce do gateway.
	 */
	public function get_capture_method(): string {
		return $this->capture_method;
	}

	/**
	 * Handle configurada globalmente (InfiniteTag). Guardada em uma única opção
	 * compartilhada para os dois gateways não duplicarem cadastro.
	 */
	public function get_handle(): string {
		return self::normalize_handle( (string) get_option( 'woo_atomti_infinitepay_handle', '' ) );
	}

	/**
	 * Normaliza handle: remove "$", espaços, e converte para minúsculas.
	 *
	 * A API do Checkout Integrado é *case-sensitive* no handle. O app InfinitePay
	 * sempre exibe a InfiniteTag em minúsculas (ex: `$minhaloja`), mas um admin
	 * distraído pode digitar com maiúscula no setting e a API devolve 422 genérico
	 * ("Unable to create checkout link") sem indicar isso. Convertemos para
	 * minúscula em toda leitura para eliminar essa classe de erro na origem.
	 */
	public static function normalize_handle( string $raw ): string {
		$handle = trim( $raw );
		$handle = ltrim( $handle, '$' );
		$handle = trim( $handle );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $handle, 'UTF-8' ) : strtolower( $handle );
	}

	/**
	 * True se a instalação está usando HPOS (custom orders table) como fonte
	 * de verdade. WooCommerce 10+ com nova instalação já é HPOS por padrão.
	 */
	public static function is_hpos_enabled(): bool {
		if ( class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class )
			&& is_callable( [ \Automattic\WooCommerce\Utilities\OrderUtil::class, 'custom_orders_table_usage_is_enabled' ] ) ) {
			return (bool) \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		}
		return false;
	}

	/**
	 * Retorna a URL da lista de pedidos correta para a instalação atual
	 * (HPOS = admin.php?page=wc-orders, legacy = edit.php?post_type=shop_order).
	 */
	public static function orders_list_url(): string {
		return self::is_hpos_enabled()
			? admin_url( 'admin.php?page=wc-orders' )
			: admin_url( 'edit.php?post_type=shop_order' );
	}

	/**
	 * Retorna a URL de edição de um pedido específico, adaptada ao modo HPOS/legacy.
	 */
	public static function order_edit_url( int $order_id ): string {
		if ( self::is_hpos_enabled() ) {
			return admin_url( 'admin.php?page=wc-orders&action=edit&id=' . $order_id );
		}
		return admin_url( 'post.php?post=' . $order_id . '&action=edit' );
	}

	/**
	 * Campos comuns exibidos em ambos os gateways (com o handle sendo salvo em opção compartilhada).
	 */
	public function init_form_fields() {
		$this->form_fields = [
			'enabled'      => [
				'title'   => __( 'Habilitar/Desabilitar', 'woo-atomti-infinitypay' ),
				'type'    => 'checkbox',
				'label'   => $this->get_enable_label(),
				'default' => 'no',
			],
			'title'        => [
				'title'       => __( 'Título', 'woo-atomti-infinitypay' ),
				'type'        => 'text',
				'description' => __( 'Texto exibido para o cliente na finalização de compra.', 'woo-atomti-infinitypay' ),
				'default'     => $this->get_default_title(),
				'desc_tip'    => true,
			],
			'description'  => [
				'title'       => __( 'Descrição', 'woo-atomti-infinitypay' ),
				'type'        => 'textarea',
				'description' => __( 'Instrução exibida abaixo do título no checkout.', 'woo-atomti-infinitypay' ),
				'default'     => $this->get_default_description(),
			],
			'handle'       => [
				'title'       => __( 'InfiniteTag (handle)', 'woo-atomti-infinitypay' ),
				'type'        => 'text',
				'description' => sprintf(
					/* translators: %s: link that opens the InfiniteTag help modal */
					__( 'Nome de usuário do app, sem o $. Vale para Pix e Cartão. %s', 'woo-atomti-infinitypay' ),
					'<a href="#wcip-modal-help" class="wcip-handle-help" data-wcip-open="wcip-modal-help">' . esc_html__( 'Como pegar?', 'woo-atomti-infinitypay' ) . '</a>'
				),
				'default'     => $this->get_handle(),
				'placeholder' => 'ex.: minhaloja',
				'desc_tip'    => false,
			],
			'send_customer' => [
				'title'   => __( 'Enviar dados do cliente', 'woo-atomti-infinitypay' ),
				'type'    => 'checkbox',
				'label'   => __( 'Preencher nome, e-mail e telefone no checkout da InfinitePay a partir do pedido.', 'woo-atomti-infinitypay' ),
				'default' => 'yes',
			],
			'send_address' => [
				'title'   => __( 'Enviar endereço de entrega', 'woo-atomti-infinitypay' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enviar CEP/rua/número/bairro do pedido para a InfinitePay quando disponível.', 'woo-atomti-infinitypay' ),
				'default' => 'yes',
			],
			'debug'        => [
				'title'   => __( 'Modo debug', 'woo-atomti-infinitypay' ),
				'type'    => 'checkbox',
				'label'   => __( 'Registra requisições, respostas e webhooks em WooCommerce → Status → Logs.', 'woo-atomti-infinitypay' ),
				'default' => get_option( 'woo_atomti_infinitepay_debug', 'no' ),
			],
			'delete_on_uninstall' => [
				'title'       => __( 'Ao desinstalar', 'woo-atomti-infinitypay' ),
				'type'        => 'checkbox',
				'label'       => __( 'Remover todos os dados (opções, locks, transients) ao desinstalar o plugin.', 'woo-atomti-infinitypay' ),
				'description' => __( 'Desligado por padrão: se você desativar/desinstalar o plugin, as configurações permanecem preservadas caso reinstale depois. Marque somente se quiser realmente apagar tudo ao remover o plugin. Metadados dos pedidos (transaction_nsu, comprovante etc.) nunca são apagados — permanecem no histórico do pedido.', 'woo-atomti-infinitypay' ),
				'default'     => get_option( 'woo_atomti_infinitepay_delete_on_uninstall', 'no' ),
			],
		];
	}

	/**
	 * Tela de configuração: barra compacta + popups (InfiniteTag e teste).
	 */
	public function admin_options() {
		$configured = '' !== $this->get_handle();
		$handle     = $this->get_handle();
		$status_txt = $configured
			? sprintf(
				/* translators: %s: InfiniteTag without $ */
				__( 'Tag: $%s', 'woo-atomti-infinitypay' ),
				$handle
			)
			: __( 'InfiniteTag pendente', 'woo-atomti-infinitypay' );
		$android = 'https://play.google.com/store/apps/details?id=io.cloudwalk.infinitepaydash';
		$ios     = 'https://apps.apple.com/br/app/infinitepay-tap-conta-cart%C3%A3o/id1506929912';
		?>
		<div class="wcip-toolbar">
			<div class="wcip-toolbar__top">
				<div>
					<h2>
						<?php echo esc_html( $this->method_title ); ?>
						<?php
						if ( function_exists( 'wc_back_link' ) ) {
							wc_back_link( __( 'Return to payments', 'woocommerce' ), admin_url( 'admin.php?page=wc-settings&tab=checkout' ) );
						}
						?>
					</h2>
					<p class="wcip-toolbar__lead"><?php echo esc_html( $this->method_description ); ?></p>
				</div>
				<span class="wcip-pill <?php echo $configured ? 'is-ok' : 'is-warn'; ?>"><?php echo esc_html( $status_txt ); ?></span>
			</div>
			<div class="wcip-toolbar__actions">
				<button type="button" class="wcip-btn wcip-btn--ghost" data-wcip-open="wcip-modal-help">
					<?php esc_html_e( 'Como pegar a InfiniteTag', 'woo-atomti-infinitypay' ); ?>
				</button>
				<button type="button" class="wcip-btn wcip-btn--primary" data-wcip-open="wcip-modal-diag">
					<?php esc_html_e( 'Testar integração', 'woo-atomti-infinitypay' ); ?>
				</button>
			</div>
		</div>

		<div class="wcip-modal" id="wcip-modal-help" aria-hidden="true">
			<div class="wcip-modal__backdrop" data-wcip-close></div>
			<div class="wcip-modal__panel" role="dialog" aria-modal="true" aria-labelledby="wcip-help-title">
				<div class="wcip-modal__head">
					<div>
						<h3 id="wcip-help-title"><?php esc_html_e( 'Como pegar sua InfiniteTag', 'woo-atomti-infinitypay' ); ?></h3>
						<p><?php esc_html_e( 'Não usa API key. É só o seu nome de usuário no app InfinitePay.', 'woo-atomti-infinitypay' ); ?></p>
					</div>
					<button type="button" class="wcip-modal__close" data-wcip-close aria-label="<?php esc_attr_e( 'Fechar', 'woo-atomti-infinitypay' ); ?>">&times;</button>
				</div>
				<div class="wcip-modal__body">
					<ol class="wcip-steps">
						<li>
							<span class="wcip-steps__n">1</span>
							<div class="wcip-steps__t">
								<?php esc_html_e( 'Instale o app InfinitePay e crie a conta (CNPJ ou CPF).', 'woo-atomti-infinitypay' ); ?>
								<div class="wcip-modal__foot">
									<a class="wcip-link" href="<?php echo esc_url( $android ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Android', 'woo-atomti-infinitypay' ); ?></a>
									<span aria-hidden="true"> · </span>
									<a class="wcip-link" href="<?php echo esc_url( $ios ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'iOS', 'woo-atomti-infinitypay' ); ?></a>
								</div>
							</div>
						</li>
						<li>
							<span class="wcip-steps__n">2</span>
							<div class="wcip-steps__t">
								<?php esc_html_e( 'No app, abra o menu (canto superior esquerdo). A tag aparece abaixo do seu nome, com $ na frente.', 'woo-atomti-infinitypay' ); ?>
								<span class="wcip-tag-sample">$minhaloja</span>
							</div>
						</li>
						<li>
							<span class="wcip-steps__n">3</span>
							<div class="wcip-steps__t"><?php esc_html_e( 'Ative o Checkout Integrado: Configurações → Checkout, aceite os termos e ligue a opção.', 'woo-atomti-infinitypay' ); ?></div>
						</li>
						<li>
							<span class="wcip-steps__n">4</span>
							<div class="wcip-steps__t"><?php esc_html_e( 'Cole aqui sem o cifrão. Salve. Pix e Cartão usam a mesma tag.', 'woo-atomti-infinitypay' ); ?></div>
						</li>
					</ol>
					<div class="wcip-note">
						<strong><?php esc_html_e( 'Onde cai o dinheiro?', 'woo-atomti-infinitypay' ); ?></strong>
						<?php esc_html_e( 'Na sua conta InfinitePay, dentro do app. Pix na hora, taxa zero. Cartão na hora ou em 1 dia útil, conforme o plano.', 'woo-atomti-infinitypay' ); ?>
					</div>
					<div class="wcip-modal__foot">
						<a class="wcip-link" href="https://ajuda.infinitepay.io/pt-BR/articles/10766888-como-usar-o-checkout-integrado-da-infinitepay" target="_blank" rel="noopener noreferrer">
							<?php esc_html_e( 'Central de ajuda InfinitePay', 'woo-atomti-infinitypay' ); ?> →
						</a>
					</div>
				</div>
			</div>
		</div>

		<div class="wcip-modal" id="wcip-modal-diag" aria-hidden="true">
			<div class="wcip-modal__backdrop" data-wcip-close></div>
			<div class="wcip-modal__panel" role="dialog" aria-modal="true" aria-labelledby="wcip-diag-title">
				<div class="wcip-modal__head">
					<div>
						<h3 id="wcip-diag-title"><?php esc_html_e( 'Testar integração', 'woo-atomti-infinitypay' ); ?></h3>
						<p><?php esc_html_e( 'Salve as configurações antes. Cria um link de R$ 2,00 na InfinitePay — ninguém acessa, não gera cobrança.', 'woo-atomti-infinitypay' ); ?></p>
					</div>
					<button type="button" class="wcip-modal__close" data-wcip-close aria-label="<?php esc_attr_e( 'Fechar', 'woo-atomti-infinitypay' ); ?>">&times;</button>
				</div>
				<div class="wcip-modal__body">
					<button type="button" class="wcip-btn wcip-btn--primary" id="wcip-diag-run">
						<?php esc_html_e( 'Rodar testes', 'woo-atomti-infinitypay' ); ?>
					</button>
					<div class="wcip-diag-results" id="wcip-diag-results" aria-live="polite"></div>
					<div class="wcip-note">
						<strong><?php esc_html_e( 'Endpoints (o plugin já envia sozinho)', 'woo-atomti-infinitypay' ); ?></strong>
						<code><?php echo esc_html( WC_InfinitePay_Webhook::get_url() ); ?></code><br>
						<code><?php echo esc_html( rest_url( 'woo-atomti-infinitepay/v1/return/{pedido}/{chave}' ) ); ?></code>
					</div>
				</div>
			</div>
		</div>

		<table class="form-table">
			<?php $this->generate_settings_html(); ?>
		</table>
		<?php
	}

	/**
	 * Persiste o handle e a opção de debug em nomes compartilhados, para
	 * qualquer gateway InfinitePay ler o mesmo valor.
	 */
	public function process_admin_options() {
		$result = parent::process_admin_options();

		if ( isset( $_POST[ $this->get_field_key( 'handle' ) ] ) ) {
			$handle = sanitize_text_field( wp_unslash( (string) $_POST[ $this->get_field_key( 'handle' ) ] ) );
			$handle = self::normalize_handle( $handle );
			update_option( 'woo_atomti_infinitepay_handle', $handle );
		}

		if ( isset( $_POST[ $this->get_field_key( 'debug' ) ] ) ) {
			update_option( 'woo_atomti_infinitepay_debug', 'yes' );
		} else {
			update_option( 'woo_atomti_infinitepay_debug', 'no' );
		}

		if ( isset( $_POST[ $this->get_field_key( 'delete_on_uninstall' ) ] ) ) {
			update_option( 'woo_atomti_infinitepay_delete_on_uninstall', 'yes' );
		} else {
			update_option( 'woo_atomti_infinitepay_delete_on_uninstall', 'no' );
		}

		return $result;
	}

	/**
	 * Verifica se o gateway pode ser oferecido ao cliente.
	 */
	public function is_available() {
		if ( 'yes' !== $this->enabled ) {
			return false;
		}
		if ( $this->get_handle() === '' ) {
			return false;
		}
		if ( function_exists( 'get_woocommerce_currency' ) && 'BRL' !== get_woocommerce_currency() ) {
			return false;
		}
		if ( ! WC_InfinitePay_Webhook::is_ready() ) {
			return false;
		}
		if ( function_exists( 'WC' ) && WC()->cart ) {
			$cart_cents = self::to_cents( (float) WC()->cart->get_total( 'edit' ) );
			if ( $cart_cents > 0 && $cart_cents < self::MIN_CHECKOUT_CENTS ) {
				return false;
			}
		}
		return parent::is_available();
	}

	/**
	 * Cria o link no InfinitePay e retorna o redirecionamento para o WooCommerce.
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			wc_add_notice( __( 'Pedido não encontrado.', 'woo-atomti-infinitypay' ), 'error' );
			return [ 'result' => 'failure' ];
		}

		$handle = $this->get_handle();
		if ( '' === $handle ) {
			wc_add_notice( __( 'InfinitePay não configurada corretamente. Fale com o lojista.', 'woo-atomti-infinitypay' ), 'error' );
			return [ 'result' => 'failure' ];
		}

		if ( self::to_cents( (float) $order->get_total() ) < self::MIN_CHECKOUT_CENTS ) {
			wc_add_notice(
				__( 'A InfinitePay só aceita pagamentos acima de R$ 1,00.', 'woo-atomti-infinitypay' ),
				'error'
			);
			return [ 'result' => 'failure' ];
		}

		if ( ! WC_InfinitePay_Webhook::host_is_private() ) {
			WC_InfinitePay_Webhook::clear_ping_cache();
			$ping = WC_InfinitePay_Webhook::ping();
			if ( empty( $ping['ok'] ) ) {
				wc_add_notice(
					__( 'Pagamento InfinitePay indisponível: o webhook não está ativo neste site. Sem webhook a InfinitePay recebe o Pix e o pedido não é marcado como pago.', 'woo-atomti-infinitypay' ),
					'error'
				);
				$order->add_order_note( $ping['message'] ?? '' );
				return [ 'result' => 'failure' ];
			}
		}

		$payload = $this->build_payload( $order );

		$response = WC_InfinitePay_API::create_link( $payload );

		if ( ( ! $response['success'] || empty( $response['data']['url'] ) ) && self::response_rejects_items( $response ) ) {
			$order_number = (string) $order->get_order_number();
			$payload['items'] = [
				[
					'quantity'    => 1,
					'price'       => self::to_cents( (float) $order->get_total() ),
					'description' => self::sanitize_description(
						sprintf(
							/* translators: 1: número do pedido, 2: nome da loja */
							__( 'Pedido #%1$s — %2$s', 'woo-atomti-infinitypay' ),
							$order_number,
							(string) get_bloginfo( 'name' )
						)
					),
				],
			];
			WC_InfinitePay_Logger::info(
				sprintf( 'Pedido #%d: POST /links recusou items; tentando item único.', $order->get_id() )
			);
			$response = WC_InfinitePay_API::create_link( $payload );
		}

		if ( ! $response['success'] || empty( $response['data']['url'] ) ) {
			$error = $response['error'] !== '' ? $response['error'] : __( 'Não foi possível gerar o link de pagamento.', 'woo-atomti-infinitypay' );

			// Erro 422 com "Unable to create checkout link" e sem outro detalhe = quase sempre
			// significa que o Checkout Integrado está desativado no app InfinitePay.
			// A mensagem genérica não deixa isso claro; enriquecemos aqui.
			$is_generic_422 = 422 === (int) ( $response['status'] ?? 0 )
				&& false !== stripos( (string) ( $response['data']['message'] ?? '' ), 'Unable to create checkout link' );

			WC_InfinitePay_Logger::error(
				sprintf( 'Falha ao criar link para pedido #%d: %s', $order->get_id(), $error )
			);

			$order->add_order_note(
				sprintf(
					/* translators: %s: mensagem de erro */
					__( 'InfinitePay: falha ao gerar link de pagamento — %s', 'woo-atomti-infinitypay' ),
					$error
				)
			);

			if ( $is_generic_422 ) {
				$order->add_order_note(
					__( 'InfinitePay: o erro 422 "Unable to create checkout link" geralmente significa que o Checkout Integrado está desativado no app. Abra o app InfinitePay → menu → Configurações → Checkout → ative a opção. Use também o botão "Testar integração" nas configurações do gateway.', 'woo-atomti-infinitypay' )
				);
			}

			$notice = self::customer_error_notice( $error, $is_generic_422 );
			if ( $is_generic_422 && current_user_can( 'manage_woocommerce' ) ) {
				$notice .= ' ' . __( '(Provável causa: Checkout Integrado desativado no app InfinitePay. Ative em Configurações → Checkout dentro do app.)', 'woo-atomti-infinitypay' );
			}

			wc_add_notice( $notice, 'error' );

			return [ 'result' => 'failure' ];
		}

		$raw_checkout  = (string) ( $response['data']['url'] ?? '' );
		$invoice_slug  = self::extract_slug_from_response( $response['data'], $raw_checkout );
		$checkout_url  = self::sanitize_checkout_url( $raw_checkout );

		$order->update_meta_data( self::META_ORDER_NSU, $payload['order_nsu'] );
		$order->update_meta_data( self::META_CHECKOUT_URL, $checkout_url );
		$order->update_meta_data( self::META_CAPTURE_METHOD, $this->capture_method );
		if ( self::is_invoice_slug( $invoice_slug ) ) {
			$order->update_meta_data( self::META_EXPECTED_SLUG, $invoice_slug );
			$order->update_meta_data( self::META_INVOICE_SLUG, $invoice_slug );
		}
		$order->update_status(
			'pending',
			sprintf(
				/* translators: 1: método (Pix/Cartão), 2: URL do checkout */
				__( 'InfinitePay: cliente redirecionado para o checkout (%1$s). URL: %2$s', 'woo-atomti-infinitypay' ),
				$this->get_method_label(),
				$checkout_url
			)
		);
		$order->save();

		WC_InfinitePay_Logger::info(
			sprintf( 'Link gerado para pedido #%d (order_nsu=%s): %s', $order->get_id(), $payload['order_nsu'], $checkout_url )
		);

		return [
			'result'   => 'success',
			'redirect' => $checkout_url,
		];
	}

	/**
	 * Monta o payload para POST /links a partir do pedido.
	 */
	protected function build_payload( WC_Order $order ): array {
		$order_nsu    = $this->build_order_nsu( $order );
		$order_number = (string) $order->get_order_number();

		// Prefixo aplicado em toda descrição para o admin identificar rapidamente
		// no app InfinitePay a qual pedido do WooCommerce a venda pertence.
		$prefix = self::desc_prefix( $order_number );

		$items = [];
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$qty = max( 1, (int) $item->get_quantity() );

			// Total da linha inclui impostos por item. Já em centavos (int)
			// para evitar float weirdness ao dividir por qty.
			$total_cents = self::to_cents( (float) $order->get_line_total( $item, true, false ) );
			if ( $total_cents <= 0 ) {
				continue;
			}

			// Preço unitário arredondado pra baixo; a diferença de arredondamento
			// (ex: total 999 / qty 3 → 333 * 3 = 999) é ajustada no sanity check final.
			$unit_cents = intdiv( $total_cents, $qty );
			if ( $unit_cents <= 0 ) {
				continue;
			}

			$items[] = [
				'quantity'    => $qty,
				'price'       => $unit_cents,
				'description' => self::sanitize_description( $prefix . (string) $item->get_name() ),
			];
		}

		$shipping_cents = self::to_cents( (float) $order->get_shipping_total() + (float) $order->get_shipping_tax() );
		if ( $shipping_cents > 0 ) {
			$items[] = [
				'quantity'    => 1,
				'price'       => $shipping_cents,
				'description' => self::sanitize_description( $prefix . __( 'Frete', 'woo-atomti-infinitypay' ) ),
			];
		}

		foreach ( $order->get_fees() as $fee ) {
			if ( ! $fee instanceof WC_Order_Item_Fee ) {
				continue;
			}
			$fee_cents = self::to_cents( (float) $fee->get_total() + (float) $fee->get_total_tax() );
			if ( $fee_cents <= 0 ) {
				continue;
			}
			$items[] = [
				'quantity'    => 1,
				'price'       => $fee_cents,
				'description' => self::sanitize_description( $prefix . (string) $fee->get_name() ),
			];
		}

		$order_total = self::to_cents( (float) $order->get_total() );
		$fallback    = self::sanitize_description(
			sprintf(
				/* translators: 1: número do pedido, 2: nome da loja */
				__( 'Pedido #%1$s — %2$s', 'woo-atomti-infinitypay' ),
				$order_number,
				(string) get_bloginfo( 'name' )
			)
		);
		$items = self::finalize_items( $items, $order_total, $fallback );

		$payload = [
			'handle'       => $this->get_handle(),
			'order_nsu'    => $order_nsu,
			'items'        => $items,
			'redirect_url' => $this->build_return_url( $order ),
			'webhook_url'  => WC_InfinitePay_Webhook::get_url(),
		];

		if ( 'yes' === $this->get_option( 'send_customer', 'yes' ) ) {
			$customer = $this->build_customer( $order );
			if ( ! empty( $customer ) ) {
				$payload['customer'] = $customer;
			}
		}

		if ( 'yes' === $this->get_option( 'send_address', 'yes' ) ) {
			$address = $this->build_address( $order );
			if ( ! empty( $address ) ) {
				$payload['address'] = $address;
			}
		}

		/**
		 * Permite modificar o payload antes do envio.
		 *
		 * @param array           $payload  Payload atual.
		 * @param WC_Order        $order    Pedido.
		 * @param WC_Gateway_InfinitePay $gateway  Instância do gateway.
		 */
		return (array) apply_filters( 'woo_atomti_infinitepay_link_payload', $payload, $order, $this );
	}

	/**
	 * A InfinitePay rejeita preço <= 0. Cupom, taxa negativa ou "ajuste" negativo
	 * virava items inválidos e a API respondia 422 (errors.items = array aninhado).
	 * Se a soma não bate com o total, manda 1 item com o valor do pedido.
	 *
	 * @param array<int, array{quantity:int,price:int,description:string}> $items
	 * @return array<int, array{quantity:int,price:int,description:string}>
	 */
	protected static function finalize_items( array $items, int $order_total, string $fallback_desc ): array {
		$clean = [];
		foreach ( $items as $item ) {
			$qty   = max( 1, (int) ( $item['quantity'] ?? 1 ) );
			$price = (int) ( $item['price'] ?? 0 );
			$desc  = isset( $item['description'] ) ? self::sanitize_description( (string) $item['description'] ) : 'Item';
			if ( $price <= 0 ) {
				continue;
			}
			$clean[] = [
				'quantity'    => $qty,
				'price'       => $price,
				'description' => $desc,
			];
		}

		$sum = 0;
		foreach ( $clean as $item ) {
			$sum += (int) $item['price'] * (int) $item['quantity'];
		}

		$max_items = (int) apply_filters( 'woo_atomti_infinitepay_max_items', 100 );
		if ( empty( $clean ) || $sum !== $order_total || count( $clean ) > $max_items ) {
			return [
				[
					'quantity'    => 1,
					'price'       => max( 0, $order_total ),
					'description' => $fallback_desc !== '' ? $fallback_desc : 'Item',
				],
			];
		}

		return $clean;
	}

	/**
	 * @param array{success?:bool,error?:string,data?:array,status?:int} $response
	 */
	protected static function response_rejects_items( array $response ): bool {
		$hay = strtolower( (string) ( $response['error'] ?? '' ) . wp_json_encode( $response['data'] ?? [] ) );
		return false !== strpos( $hay, 'invalid checkout link params' )
			|| false !== strpos( $hay, 'total price' )
			|| false !== strpos( $hay, '"items"' );
	}

	protected static function customer_error_notice( string $error, bool $checkout_disabled ): string {
		if ( $checkout_disabled ) {
			return __( 'Pagamento InfinitePay indisponível no momento. Tente outro método ou fale com a loja.', 'woo-atomti-infinitypay' );
		}
		if ( false !== stripos( $error, 'greater than 1' ) || false !== stripos( $error, 'acima de R$ 1' ) ) {
			return __( 'A InfinitePay só aceita pagamentos acima de R$ 1,00.', 'woo-atomti-infinitypay' );
		}
		if ( false !== stripos( $error, 'items' ) || false !== stripos( $error, 'Invalid checkout link params' ) ) {
			return __( 'Não foi possível iniciar o pagamento InfinitePay. Tente de novo ou escolha outro método.', 'woo-atomti-infinitypay' );
		}
		return sprintf(
			/* translators: %s: mensagem técnica */
			__( 'Erro na InfinitePay: %s', 'woo-atomti-infinitypay' ),
			$error
		);
	}

	/**
	 * order_nsu único e idempotente: baseia-se no ID do pedido + chave do pedido para
	 * evitar colisão em recompra (o mesmo pedido não regenera NSU).
	 */
	protected function build_order_nsu( WC_Order $order ): string {
		$existing = (string) $order->get_meta( self::META_ORDER_NSU );
		if ( '' !== $existing ) {
			return $existing;
		}

		$key = (string) $order->get_order_key();
		$nsu = sprintf( 'wc-%d-%s', $order->get_id(), substr( md5( $key . wp_salt() ), 0, 10 ) );

		$order->update_meta_data( self::META_ORDER_NSU, $nsu );
		return $nsu;
	}

	protected function build_customer( WC_Order $order ): array {
		$name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$email = sanitize_email( $order->get_billing_email() );
		$phone = preg_replace( '/[^0-9]/', '', (string) $order->get_billing_phone() );

		// InfinitePay valida objeto customer inteiro; enviar meio pela metade dá 422.
		if ( '' === $name || '' === $email ) {
			return [];
		}

		$customer = [
			'name'  => $this->truncate( $name, 120 ),
			'email' => $email,
		];

		if ( '' !== $phone ) {
			if ( strlen( $phone ) >= 10 && strpos( $phone, '55' ) !== 0 ) {
				$phone = '55' . $phone;
			}
			$customer['phone_number'] = '+' . $phone;
		}
		return $customer;
	}

	protected function build_address( WC_Order $order ): array {
		$cep = preg_replace( '/[^0-9]/', '', (string) ( $order->get_shipping_postcode() ?: $order->get_billing_postcode() ) );

		$street_raw   = trim( (string) ( $order->get_shipping_address_1() ?: $order->get_billing_address_1() ) );
		$complement   = trim( (string) ( $order->get_shipping_address_2() ?: $order->get_billing_address_2() ) );
		$neighborhood = trim( (string) ( $order->get_meta( '_shipping_neighborhood' ) ?: $order->get_meta( '_billing_neighborhood' ) ) );

		[ $street, $number, $extra ] = self::split_street_number( $street_raw );

		// Se o WooCommerce jogou "apto 2" junto na rua, aproveita como complemento.
		if ( '' === $complement && '' !== $extra ) {
			$complement = $extra;
		}

		// Complemento só com símbolos ("--", "//", "…") é lixo e a InfinitePay rejeita.
		if ( '' !== $complement && ! preg_match( '/[A-Za-z0-9\p{L}]/u', $complement ) ) {
			$complement = '';
		}

		// Requisitos mínimos: CEP + rua + bairro. Sem isso, InfinitePay devolve 422 —
		// melhor omitir o address inteiro (é opcional no /links).
		if ( '' === $cep || '' === $street || '' === $neighborhood ) {
			return [];
		}

		// Se não achamos número na rua, informa "S/N" — padrão dos Correios/receitas.
		if ( '' === $number ) {
			$number = 'S/N';
		}

		$address = [
			'cep'          => $cep,
			'street'       => $this->truncate( $street, 120 ),
			'number'       => $this->truncate( $number, 20 ),
			'neighborhood' => $this->truncate( $neighborhood, 80 ),
		];
		if ( '' !== $complement ) {
			$address['complement'] = $this->truncate( $complement, 80 );
		}
		return $address;
	}

	/**
	 * Extrai [rua, numero, extra] de uma string como o WooCommerce grava em
	 * address_1. Suporta os padrões brasileiros mais comuns:
	 *
	 *   "Rua das Flores, 123"           → ['Rua das Flores', '123', '']
	 *   "Av. Paulista 1000 apto 2"      → ['Av. Paulista', '1000', 'apto 2']
	 *   "R. dos Ipês, 45-A - fundos"    → ['R. dos Ipês', '45-A', 'fundos']
	 *   "Rua sem número"               → ['Rua sem número', '', '']
	 *
	 * @return array{0:string,1:string,2:string}
	 */
	protected static function split_street_number( string $raw ): array {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return [ '', '', '' ];
		}

		if ( preg_match( '/^(.+?)[\s,]+(\d+[A-Za-z]?(?:-[A-Za-z0-9]+)?)\b\s*[-,]?\s*(.*)$/u', $raw, $m ) ) {
			return [
				trim( (string) $m[1], " ,.-\t" ),
				trim( (string) $m[2] ),
				trim( (string) $m[3], " ,.-\t" ),
			];
		}
		return [ $raw, '', '' ];
	}

	/**
	 * URL para onde a InfinitePay redireciona o cliente após pagamento.
	 */
	protected function build_return_url( WC_Order $order ): string {
		return WC_InfinitePay_Return::url_for_order( $order );
	}

	/**
	 * Converte um valor em reais (float) para centavos (int).
	 *
	 * Cuidado com float: 8.90 * 100 em PHP dá 889.9999... em máquinas x86 antes do
	 * round. Multiplicamos por 100 e arredondamos ao inteiro mais próximo (half-up),
	 * então R$ 8,90 SEMPRE vira 890 e R$ 89,00 SEMPRE vira 8900. Negativos são
	 * preservados (usado por diff/refund).
	 */
	public static function to_cents( float $amount ): int {
		// number_format normaliza a representação e evita quirks de locale.
		$normalized = (float) number_format( $amount, 4, '.', '' );
		return (int) round( $normalized * 100, 0, PHP_ROUND_HALF_UP );
	}

	/**
	 * Prefixo aplicado a toda descrição de item enviada à InfinitePay,
	 * para o vendedor identificar rapidamente no app o pedido de origem.
	 * Exemplo: "#1234 — Nome do Produto…"
	 */
	protected static function desc_prefix( string $order_number ): string {
		$order_number = trim( $order_number );
		if ( '' === $order_number ) {
			return '';
		}
		return '#' . $order_number . ' — ';
	}

	/**
	 * Sanitiza descrição de item antes de enviar para a API:
	 *  - Remove caracteres de controle (\r, \n, \t e afins).
	 *  - Colapsa espaços múltiplos.
	 *  - Trunca em 120 chars (limite prático seguro).
	 *  - Se ficar vazia, devolve um fallback previsível.
	 */
	public static function sanitize_description( string $raw ): string {
		$value = wp_strip_all_tags( (string) $raw );
		$value = html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
		$value = preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value ) ?? $value;
		$value = preg_replace( '/\s+/u', ' ', $value ) ?? $value;
		$value = trim( $value );
		if ( '' === $value ) {
			$value = 'Item';
		}
		return self::_truncate( $value, 120 );
	}

	/**
	 * Truncate compartilhado (versão estática de $this->truncate() para uso em métodos estáticos).
	 */
	protected static function _truncate( string $value, int $max ): string {
		if ( function_exists( 'mb_strlen' ) ? mb_strlen( $value ) > $max : strlen( $value ) > $max ) {
			return function_exists( 'mb_substr' )
				? rtrim( mb_substr( $value, 0, $max - 1 ) ) . '…'
				: rtrim( substr( $value, 0, $max - 1 ) ) . '…';
		}
		return $value;
	}

	/**
	 * Extrai o slug curto da fatura (ex: abc123), se a API mandar.
	 *
	 * O `lenc` da URL do checkout NÃO é o slug. É um token criptografado só
	 * para abrir a página de pagamento. Mandar o lenc no payment_check faz a
	 * API responder {success:false} mesmo com o Pix já pago.
	 */
	public static function extract_slug_from_response( array $data, string $checkout_url ): string {
		unset( $checkout_url );
		foreach ( [ 'invoice_slug', 'slug' ] as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				$candidate = self::sanitize_slug( $data[ $key ] );
				if ( self::is_invoice_slug( $candidate ) ) {
					return $candidate;
				}
			}
		}
		return '';
	}

	/**
	 * Token `lenc=` da URL do checkout (abre a página; não consulta pagamento).
	 */
	public static function extract_lenc_from_url( string $url ): string {
		if ( '' === $url ) {
			return '';
		}
		if ( preg_match( '/(?:^|[?&])lenc=([^&]+)/i', $url, $m ) ) {
			$candidate = self::sanitize_slug( str_replace( '+', '%2B', (string) $m[1] ) );
			if ( '' !== $candidate && ! self::slug_is_handle( $candidate ) ) {
				return $candidate;
			}
		}
		return '';
	}

	public static function resolve_checkout_lenc( WC_Order $order ): string {
		return self::extract_lenc_from_url( (string) $order->get_meta( self::META_CHECKOUT_URL ) );
	}

	/**
	 * Guarda a URL do checkout sem o esc_url_raw do WP, que pode alterar o lenc.
	 * Só aceita hosts oficiais da InfinitePay.
	 */
	public static function sanitize_checkout_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$ok     = [ 'checkout.infinitepay.io', 'checkout.infinitepay.com.br' ];
		if ( 'https' === $scheme && in_array( $host, $ok, true ) ) {
			return $url;
		}
		return esc_url_raw( $url );
	}

	public static function slug_is_handle( string $slug ): bool {
		$handle = self::normalize_handle( (string) get_option( 'woo_atomti_infinitepay_handle', '' ) );
		return '' !== $handle && '' !== $slug && 0 === strcasecmp( $slug, $handle );
	}

	/**
	 * Token longo da URL (`…v1.hash`). Não serve como slug do payment_check.
	 */
	public static function is_lenc_token( string $value ): bool {
		$value = trim( $value );
		if ( '' === $value ) {
			return false;
		}
		if ( strlen( $value ) > 80 && preg_match( '/\.v\d+\.[A-Za-z0-9]{8,64}$/', $value ) ) {
			return true;
		}
		return strlen( $value ) > 128;
	}

	/**
	 * Slug curto da fatura (ex: abc123), o que o payment_check realmente aceita.
	 */
	public static function is_invoice_slug( string $value ): bool {
		$value = trim( $value );
		if ( '' === $value || self::slug_is_handle( $value ) || self::is_lenc_token( $value ) ) {
			return false;
		}
		return (bool) preg_match( '/^[A-Za-z0-9._~+=-]{1,128}$/', $value );
	}

	/**
	 * Slug curto gravado no pedido (webhook/retorno). Ignora handle e lenc.
	 */
	public static function resolve_order_slug( WC_Order $order ): string {
		foreach ( [ self::META_INVOICE_SLUG, self::META_EXPECTED_SLUG ] as $key ) {
			$slug = self::sanitize_slug( (string) $order->get_meta( $key ) );
			if ( self::is_invoice_slug( $slug ) ) {
				return $slug;
			}
		}
		return '';
	}

	public static function sanitize_slug( string $value ): string {
		$value = rawurldecode( trim( $value ) );
		if ( '' === $value ) {
			return '';
		}
		if ( ! preg_match( '/^[A-Za-z0-9._~+=-]{1,8192}$/', $value ) ) {
			return '';
		}
		return $value;
	}

	public static function sanitize_order_nsu( string $value ): string {
		$value = rawurldecode( trim( $value ) );
		if ( '' === $value ) {
			return '';
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $value ) ) {
			return '';
		}
		return $value;
	}

	/**
	 * Aceita UUID canônico (com hífens) e strings compactas. InfinitePay documenta UUID.
	 */
	public static function sanitize_transaction_nsu( string $value ): string {
		$value = rawurldecode( trim( $value, " \t{}" ) );
		if ( '' === $value ) {
			return '';
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $value ) ) {
			return '';
		}
		return $value;
	}

	protected function truncate( string $value, int $max ): string {
		return self::_truncate( $value, $max );
	}

	/**
	 * Retorna label legível do método (usado em notas do pedido).
	 */
	protected function get_method_label(): string {
		return 'pix' === $this->capture_method
			? __( 'Pix', 'woo-atomti-infinitypay' )
			: __( 'Cartão de Crédito', 'woo-atomti-infinitypay' );
	}

	abstract protected function get_default_title(): string;
	abstract protected function get_default_description(): string;
	abstract protected function get_enable_label(): string;
}
