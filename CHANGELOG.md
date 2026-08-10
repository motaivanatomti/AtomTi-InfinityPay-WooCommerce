# Changelog

Todos os pontos notáveis deste plugin serão documentados aqui.
Formato baseado em [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/) e versionamento [SemVer](https://semver.org/lang/pt-BR/).

## [Unreleased]

## [1.0.0] - 2026-08-10

### Adicionado
- Gateway **InfinitePay – Pix** (taxa 0, aprovação instantânea).
- Gateway **InfinitePay – Cartão de Crédito** (até 12x).
- Handler de **webhook** em `wc-api/infinitepay_webhook` com:
  - Rate limit (60 req/min por IP, atômico via object cache + fallback transient).
  - IP allowlist opcional via filter.
  - Limite de 32 KB no corpo.
  - Sanitização estrita de identificadores (regex).
  - Anti-forgery: `invoice_slug` recebido comparado com o gravado (hash_equals).
  - Idempotência: rejeita `transaction_nsu` já processado.
  - Confirmação sempre validada via `POST /payment_check`.
  - Lock atômico (`INSERT IGNORE`) em `complete_order` contra race entre webhook e return.
- Handler de **return** em `wc-api/infinitepay_return` com verificação `payment_check` e redirect à thank-you page.
- **Reconciliador** (retry de `payment_check`) — Actions Scheduler preferido, wp-cron como fallback. Lock atômico contra dupla execução.
- **Metabox** no pedido com detalhes da transação + verificação manual.
- **Notice** no admin quando a InfiniteTag não está configurada.
- **Cache-busting**: no-cache headers + hooks para LiteSpeed, WP Rocket, W3TC.
- Compatibilidade com **HPOS** (custom_order_tables) declarada.
- Compatibilidade com **checkout em blocos** (cart_checkout_blocks) declarada.
- **Uninstall opt-in**: por padrão, nada é apagado ao desinstalar.
- Prefixo `#<order_id> — ` em toda descrição de item para rastreio no app InfinitePay.
- Normalização automática de handle (lowercase + trim + strip `$`) em todos os pontos de leitura.
- Split de rua/número via regex no `build_address` (WooCommerce grava tudo junto em `address_1`).
- Descarte de complemento lixo (apenas símbolos sem alfanumérico).
- Fallback `S/N` quando não é possível extrair número da rua.
- Botão **"Testar integração agora"** nas configurações do gateway:
  - 13 checagens (PHP, WP, WC, moeda, HPOS, scheduler, object cache, handle, gateways, conectividade API, estado real da conta InfinitePay, credencial, webhook reachable).
  - Detecta "Checkout Integrado desativado no app" baixando a página pública.
  - Detecta handle com case errado.
- Log detalhado de erros da API (extrai `errors[]`, `validation[]`, `details` do corpo).
- Mensagem de erro enriquecida quando `POST /links` retorna 422 genérico ("Unable to create checkout link"): sugere ativar o Checkout Integrado no app.

### Segurança
- Sanitização estrita de `order_nsu`, `transaction_nsu`, `invoice_slug`.
- `hash_equals` em comparações de tokens.
- `esc_url_raw` + validação de esquema em URLs recebidas (rejeita `javascript:`, `data:`, etc.).
- Redação de dados sensíveis (email/telefone) em logs.
- Rate limit atômico no webhook.
- Nonce + capability check no endpoint AJAX de diagnóstico.

### Compatibilidade
- PHP 7.4+
- WordPress 6.0+
- WooCommerce 7.5 – 11.x
- HPOS (opcional, se ativo no WC)
- Checkout em blocos (opcional)
