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
					/* translators: 1: <br>, 2: link para o app InfinitePay */
					__( 'Seu nome de usuário no app InfinitePay, sem o $ no início. Este campo é compartilhado entre os gateways Pix e Cartão. %1$sVeja abaixo como encontrar sua InfiniteTag: %2$s', 'woo-atomti-infinitypay' ),
					'<br>',
					'<a href="https://ajuda.infinitepay.io/pt-BR/articles/10766888-como-usar-o-checkout-integrado-da-infinitepay" target="_blank" rel="noopener noreferrer">' . esc_html__( 'central de ajuda oficial', 'woo-atomti-infinitypay' ) . ' &rarr;</a>'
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
	 * Renderiza a tela de configuração com um card de ajuda acima dos campos,
	 * mostrando exatamente onde o admin pega a InfiniteTag.
	 */
	public function admin_options() {
		$configured    = '' !== $this->get_handle();
		$status_txt    = $configured
			? __( 'InfiniteTag configurada.', 'woo-atomti-infinitypay' )
			: __( 'InfiniteTag ainda não configurada.', 'woo-atomti-infinitypay' );
		$status_cls    = $configured ? 'wcip-ok' : 'wcip-warn';
		$diag_action   = WC_InfinitePay_Diagnostics::ajax_action();
		$diag_nonce    = WC_InfinitePay_Diagnostics::ajax_nonce();
		?>
		<h2><?php echo esc_html( $this->method_title ); ?></h2>
		<p><?php echo esc_html( $this->method_description ); ?></p>

		<div class="wcip-help-card">
			<style>
				.wcip-help-card{border:1px solid #dcdcde;background:#fff;border-radius:6px;padding:16px 20px;margin:16px 0 24px;max-width:820px;font-size:13px;line-height:1.55}
				.wcip-help-card h3{margin-top:0;font-size:15px}
				.wcip-help-card ol{margin:8px 0 8px 22px;padding:0}
				.wcip-help-card ol li{margin:6px 0}
				.wcip-help-card code{background:#f0f0f1;padding:2px 5px;border-radius:3px}
				.wcip-help-card .wcip-status{display:inline-block;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:600;margin-left:8px;vertical-align:middle}
				.wcip-status.wcip-ok{background:#d1e7dd;color:#0f5132}
				.wcip-status.wcip-warn{background:#fff3cd;color:#664d03}
				.wcip-help-card .wcip-note{background:#f6f7f7;padding:10px 12px;border-left:3px solid #2271b1;margin-top:12px;border-radius:0 4px 4px 0}
				.wcip-help-card a.wcip-btn{display:inline-block;background:#2271b1;color:#fff;padding:6px 12px;border-radius:4px;text-decoration:none;font-weight:600;margin-top:8px}
				.wcip-help-card a.wcip-btn:hover{background:#135e96;color:#fff}
			</style>

			<h3>
				<?php esc_html_e( 'Como pegar sua InfiniteTag (handle)', 'woo-atomti-infinitypay' ); ?>
				<span class="wcip-status <?php echo esc_attr( $status_cls ); ?>"><?php echo esc_html( $status_txt ); ?></span>
			</h3>

			<p><?php esc_html_e( 'A integração do Checkout Integrado da InfinitePay não usa API key nem client secret — o único dado necessário é a sua InfiniteTag (@handle), que é o seu nome de usuário no app InfinitePay.', 'woo-atomti-infinitypay' ); ?></p>

			<ol>
				<li>
					<?php
					printf(
						/* translators: 1: link Play Store, 2: link App Store */
						esc_html__( 'Instale o app InfinitePay no seu celular (%1$s / %2$s) e crie a conta como CNPJ ou CPF.', 'woo-atomti-infinitypay' ),
						'<a href="https://play.google.com/store/apps/details?id=io.cloudwalk.infinitepaydash" target="_blank" rel="noopener noreferrer">Android</a>',
						'<a href="https://apps.apple.com/br/app/infinitepay-tap-conta-cart%C3%A3o/id1506929912" target="_blank" rel="noopener noreferrer">iOS</a>'
					);
					?>
				</li>
				<li><?php esc_html_e( 'Abra o app e toque no menu (canto superior esquerdo). Seu nome de usuário aparece logo abaixo do seu nome, começando com $ — por exemplo, $minhaloja.', 'woo-atomti-infinitypay' ); ?></li>
				<li><?php esc_html_e( 'Ative o Checkout Integrado: vá em Configurações → Checkout, aceite os termos e habilite a opção.', 'woo-atomti-infinitypay' ); ?></li>
				<li>
					<?php
					printf(
						/* translators: %s: código HTML com nome do campo */
						esc_html__( 'Copie a InfiniteTag sem o cifrão e cole no campo %s abaixo.', 'woo-atomti-infinitypay' ),
						'<code>' . esc_html__( 'InfiniteTag (handle)', 'woo-atomti-infinitypay' ) . '</code>'
					);
					?>
				</li>
				<li><?php esc_html_e( 'Salve. Pronto: os dois métodos (Pix e Cartão) já ficam prontos para gerar checkouts.', 'woo-atomti-infinitypay' ); ?></li>
			</ol>

			<div class="wcip-note">
				<strong><?php esc_html_e( 'Onde ficam meus recebimentos?', 'woo-atomti-infinitypay' ); ?></strong><br>
				<?php esc_html_e( 'Todos os pagamentos processados por este plugin caem direto na sua conta InfinitePay (visível no app). Pix cai na hora e taxa zero; cartão pode ser recebido na hora ou em 1 dia útil, dependendo do plano contratado dentro do app.', 'woo-atomti-infinitypay' ); ?>
			</div>

			<div class="wcip-note">
				<strong><?php esc_html_e( 'Webhook e retorno (não precisa configurar nada no painel da InfinitePay):', 'woo-atomti-infinitypay' ); ?></strong><br>
				<?php esc_html_e( 'O plugin envia webhook_url e redirect_url junto de cada checkout criado — a InfinitePay já reconhece automaticamente. Os endpoints usados são:', 'woo-atomti-infinitypay' ); ?>
				<br>
				<code><?php echo esc_html( WC_InfinitePay_Webhook::get_url() ); ?></code><br>
				<code><?php echo esc_html( home_url( '/?wc-api=infinitepay_return' ) ); ?></code>
			</div>

			<p>
				<a class="wcip-btn" href="https://www.infinitepay.io/checkout-documentacao" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Abrir documentação oficial', 'woo-atomti-infinitypay' ); ?> &rarr;
				</a>
				<a class="wcip-btn" style="background:#50575e" href="https://ajuda.infinitepay.io/pt-BR/articles/10766888-como-usar-o-checkout-integrado-da-infinitepay" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Central de ajuda InfinitePay', 'woo-atomti-infinitypay' ); ?> &rarr;
				</a>
			</p>
		</div>

		<div class="wcip-diag-card">
			<style>
				.wcip-diag-card{border:1px solid #dcdcde;background:#fff;border-radius:6px;padding:16px 20px;margin:0 0 24px;max-width:820px;font-size:13px;line-height:1.55}
				.wcip-diag-card h3{margin-top:0;font-size:15px}
				.wcip-diag-card p.desc{color:#50575e;margin:4px 0 12px}
				.wcip-diag-btn{background:#2271b1;color:#fff;border:0;padding:8px 16px;border-radius:4px;font-weight:600;cursor:pointer}
				.wcip-diag-btn:hover{background:#135e96}
				.wcip-diag-btn[disabled]{opacity:.6;cursor:wait}
				.wcip-diag-results{margin-top:14px}
				.wcip-diag-results ul{list-style:none;margin:0;padding:0}
				.wcip-diag-results li{border:1px solid #dcdcde;border-radius:4px;padding:10px 12px;margin:6px 0;display:flex;gap:12px;align-items:flex-start}
				.wcip-diag-results li .badge{display:inline-flex;align-items:center;justify-content:center;flex:0 0 22px;height:22px;border-radius:50%;font-weight:700;color:#fff;font-size:13px;line-height:1}
				.wcip-diag-results li.ok    .badge{background:#0f5132}
				.wcip-diag-results li.warn  .badge{background:#b58105}
				.wcip-diag-results li.fail  .badge{background:#a30000}
				.wcip-diag-results li.info  .badge{background:#2271b1}
				.wcip-diag-results li .name{font-weight:600;margin-right:8px}
				.wcip-diag-results li .msg{color:#3c434a;word-break:break-word}
				.wcip-diag-summary{margin-top:10px;font-weight:600}
				.wcip-diag-summary.ok{color:#0f5132}
				.wcip-diag-summary.warn{color:#664d03}
				.wcip-diag-summary.fail{color:#a30000}
				.wcip-diag-spinner{display:inline-block;width:14px;height:14px;border:2px solid #c3c4c7;border-top-color:#2271b1;border-radius:50%;animation:wcipspin .8s linear infinite;vertical-align:middle;margin-left:8px}
				@keyframes wcipspin{to{transform:rotate(360deg)}}
			</style>

			<h3><?php esc_html_e( 'Testar integração', 'woo-atomti-infinitypay' ); ?></h3>
			<p class="desc">
				<?php esc_html_e( 'Roda uma checagem completa: versões, HPOS, agendador, cache, credencial (POST /links) e endpoint de webhook. Salve as configurações antes de testar. Um link de teste de R$ 0,10 será criado na sua conta InfinitePay (não gera cobrança — ninguém acessa).', 'woo-atomti-infinitypay' ); ?>
			</p>

			<button type="button" class="wcip-diag-btn" id="wcip-diag-run">
				<?php esc_html_e( 'Testar integração agora', 'woo-atomti-infinitypay' ); ?>
			</button>

			<div class="wcip-diag-results" id="wcip-diag-results" aria-live="polite"></div>

			<script>
			(function(){
				var btn    = document.getElementById('wcip-diag-run');
				var out    = document.getElementById('wcip-diag-results');
				var action = <?php echo wp_json_encode( $diag_action ); ?>;
				var nonce  = <?php echo wp_json_encode( $diag_nonce ); ?>;
				var url    = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
				var LBL    = {
					running: <?php echo wp_json_encode( __( 'Executando testes…', 'woo-atomti-infinitypay' ) ); ?>,
					err:     <?php echo wp_json_encode( __( 'Não foi possível executar o teste.', 'woo-atomti-infinitypay' ) ); ?>,
					ok:      <?php echo wp_json_encode( __( 'Tudo pronto — integração funcionando.', 'woo-atomti-infinitypay' ) ); ?>,
					warn:    <?php echo wp_json_encode( __( 'Integração funcional, mas com alertas.', 'woo-atomti-infinitypay' ) ); ?>,
					fail:    <?php echo wp_json_encode( __( 'Existem falhas que impedem o funcionamento.', 'woo-atomti-infinitypay' ) ); ?>
				};

				function iconOf(status){
					return status === 'ok'   ? '✓'
					     : status === 'warn' ? '!'
					     : status === 'fail' ? '×'
					     :                     'i';
				}

				function el(tag, cls, text){
					var e = document.createElement(tag);
					if (cls)  { e.className = cls; }
					if (text != null) { e.textContent = String(text); }
					return e;
				}

				function render(tests){
					out.textContent = '';
					if (!Array.isArray(tests) || !tests.length) {
						out.appendChild(el('p', null, LBL.err));
						return;
					}
					var counts = { ok:0, warn:0, fail:0, info:0 };
					var ul = document.createElement('ul');
					tests.forEach(function(t){
						var s = t.status || 'info';
						counts[s] = (counts[s]||0) + 1;
						var li   = el('li', s);
						var bdg  = el('span', 'badge', iconOf(s));
						var body = el('span');
						body.appendChild(el('span', 'name', (t.name || '') + ':'));
						body.appendChild(document.createTextNode(' '));
						body.appendChild(el('span', 'msg', t.message || ''));
						li.appendChild(bdg);
						li.appendChild(body);
						ul.appendChild(li);
					});
					out.appendChild(ul);

					var sumCls, sumTxt;
					if (counts.fail > 0)      { sumCls = 'fail'; sumTxt = LBL.fail; }
					else if (counts.warn > 0) { sumCls = 'warn'; sumTxt = LBL.warn; }
					else                      { sumCls = 'ok';   sumTxt = LBL.ok;   }
					out.appendChild(el('p', 'wcip-diag-summary ' + sumCls, sumTxt));
				}

				btn.addEventListener('click', function(){
					btn.disabled = true;
					out.textContent = '';
					var p = el('p', null, LBL.running);
					p.appendChild(el('span', 'wcip-diag-spinner'));
					out.appendChild(p);

					var fd = new FormData();
					fd.append('action', action);
					fd.append('nonce', nonce);

					fetch(url, { method:'POST', body:fd, credentials:'same-origin' })
						.then(function(r){ return r.json(); })
						.then(function(res){
							btn.disabled = false;
							if (res && res.success && res.data && res.data.tests) {
								render(res.data.tests);
							} else {
								var msg = (res && res.data && res.data.message) ? res.data.message : LBL.err;
								out.textContent = '';
								var pErr = el('p', null, msg);
								pErr.style.color = '#a30000';
								out.appendChild(pErr);
							}
						})
						.catch(function(){
							btn.disabled = false;
							out.textContent = '';
							var pErr = el('p', null, LBL.err);
							pErr.style.color = '#a30000';
							out.appendChild(pErr);
						});
				});
			})();
			</script>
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

		$payload = $this->build_payload( $order );

		$response = WC_InfinitePay_API::create_link( $payload );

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

			$notice = sprintf(
				/* translators: %s: mensagem técnica */
				__( 'Erro na InfinitePay: %s', 'woo-atomti-infinitypay' ),
				esc_html( $error )
			);
			if ( $is_generic_422 && current_user_can( 'manage_woocommerce' ) ) {
				$notice .= ' ' . __( '(Provável causa: Checkout Integrado desativado no app InfinitePay. Ative em Configurações → Checkout dentro do app.)', 'woo-atomti-infinitypay' );
			}

			wc_add_notice( $notice, 'error' );

			return [ 'result' => 'failure' ];
		}

		$checkout_url  = esc_url_raw( (string) $response['data']['url'] );
		$expected_slug = self::extract_slug_from_response( $response['data'], $checkout_url );

		$order->update_meta_data( self::META_ORDER_NSU, $payload['order_nsu'] );
		$order->update_meta_data( self::META_CHECKOUT_URL, $checkout_url );
		$order->update_meta_data( self::META_CAPTURE_METHOD, $this->capture_method );
		if ( '' !== $expected_slug ) {
			$order->update_meta_data( self::META_EXPECTED_SLUG, $expected_slug );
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
			if ( 0 === $fee_cents ) {
				continue;
			}
			$items[] = [
				'quantity'    => 1,
				'price'       => $fee_cents,
				'description' => self::sanitize_description( $prefix . (string) $fee->get_name() ),
			];
		}

		// Fallback: pedido sem itens processáveis — envia total como item único.
		if ( empty( $items ) ) {
			$items[] = [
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
			];
		}

		// Sanity check: soma dos itens tem que bater exatamente com o total do pedido.
		// Se sobrar centavo (arredondamento na divisão por qty), joga num item de ajuste.
		$sum         = array_sum( array_map( static fn( $i ) => (int) $i['price'] * (int) $i['quantity'], $items ) );
		$order_total = self::to_cents( (float) $order->get_total() );
		if ( $sum !== $order_total ) {
			$diff = $order_total - $sum;
			if ( 0 !== $diff ) {
				$items[] = [
					'quantity'    => 1,
					'price'       => $diff,
					'description' => self::sanitize_description( $prefix . __( 'Ajuste de arredondamento', 'woo-atomti-infinitypay' ) ),
				];
			}
		}

		// Guarda de payload gigante: consolidamos em 1 item para não estourar limites da API.
		$max_items = (int) apply_filters( 'woo_atomti_infinitepay_max_items', 100 );
		if ( count( $items ) > $max_items ) {
			$items = [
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
		}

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
		return add_query_arg(
			[
				'wc-api'    => 'infinitepay_return',
				'order_id'  => $order->get_id(),
				'order_key' => $order->get_order_key(),
			],
			home_url( '/' )
		);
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
		$value = (string) $raw;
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
	 * Tenta extrair o slug da fatura da resposta ao POST /links. Aceita tanto
	 * um campo `invoice_slug` explícito quanto o último segmento não vazio da URL.
	 */
	public static function extract_slug_from_response( array $data, string $checkout_url ): string {
		if ( isset( $data['invoice_slug'] ) && is_string( $data['invoice_slug'] ) ) {
			$candidate = self::sanitize_slug( $data['invoice_slug'] );
			if ( '' !== $candidate ) {
				return $candidate;
			}
		}
		if ( isset( $data['slug'] ) && is_string( $data['slug'] ) ) {
			$candidate = self::sanitize_slug( $data['slug'] );
			if ( '' !== $candidate ) {
				return $candidate;
			}
		}

		$path = wp_parse_url( $checkout_url, PHP_URL_PATH );
		if ( is_string( $path ) && '' !== $path ) {
			$parts = array_values( array_filter( explode( '/', $path ), 'strlen' ) );
			if ( ! empty( $parts ) ) {
				$last   = (string) end( $parts );
				$handle = self::normalize_handle( (string) get_option( 'woo_atomti_infinitepay_handle', '' ) );
				// URL pública da conta é /{handle} — isso NÃO é o slug da fatura.
				if ( '' !== $handle && 0 === strcasecmp( $last, $handle ) ) {
					return '';
				}
				return self::sanitize_slug( $last );
			}
		}

		return '';
	}

	/**
	 * Slug da fatura já gravado no pedido, ou extraído da URL do checkout.
	 */
	public static function resolve_order_slug( WC_Order $order ): string {
		$slug = self::sanitize_slug( (string) $order->get_meta( self::META_INVOICE_SLUG ) );
		if ( '' !== $slug ) {
			return $slug;
		}
		$slug = self::sanitize_slug( (string) $order->get_meta( self::META_EXPECTED_SLUG ) );
		if ( '' !== $slug ) {
			return $slug;
		}
		$checkout = (string) $order->get_meta( self::META_CHECKOUT_URL );
		if ( '' !== $checkout ) {
			return self::extract_slug_from_response( [], $checkout );
		}
		return '';
	}

	public static function sanitize_slug( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $value ) ) {
			return '';
		}
		return $value;
	}

	public static function sanitize_order_nsu( string $value ): string {
		$value = trim( $value );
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
		$value = trim( $value, " \t{}" );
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
