# Changelog

Todos os pontos notáveis deste plugin serão documentados aqui.
Formato baseado em [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/) e versionamento [SemVer](https://semver.org/lang/pt-BR/).

## [Unreleased]

## [1.0.5] - 2026-10-15

### Corrigido
- Checkout: `Invalid checkout link params — items: Array`. Cupom/taxa negativa ia como preço ≤ 0 na InfinitePay. Agora só sobe item com preço positivo; se o total não bater, manda um item único com o valor do pedido.
- Mensagem de erro no checkout deixa de mostrar `items: Array` (era o PHP convertendo o JSON aninhado da API).

## [1.0.4] - 2026-08-25

### Corrigido
- Teste de integração: a InfinitePay passou a recusar POST /links com total ≤ R$ 1,00. O link de teste agora é R$ 2,00 (nunca acessado, não cobra).
- O check da página `checkout.infinitepay.io/{tag}` acusava "conta não encontrada" em tags válidas (`knife-negocios`). Sem o token `lenc` essa URL mostra erro; a tag aparece no título. A prova real continua sendo o POST /links.
- Pedidos de R$ 1,00 ou menos não oferecem InfinitePay no checkout.

## [1.0.3] - 2026-08-24

### Corrigido
- Retorno do cliente: a InfinitePay cola `?slug=&transaction_nsu=` na `redirect_url`. A URL antiga (`?wc-api=&order_id=&order_key=`) fazia o `order_key` virar `abc?receipt_url=...`, o plugin recusava o retorno e mandava o cliente pra loja com o pedido ainda Pendente.
- `redirect_url` passou a ser um path REST sem query (`/wp-json/woo-atomti-infinitepay/v1/return/{id}/{key}`).
- Qualquer página que receba os params oficiais (homepage, thank-you, URL antiga) confirma o pedido e leva à página de obrigado.
- `webhook_url` passou a ser `/wc-api/infinitepay_webhook` (path, sem query). POST em `?wc-api=` era descartado por clientes que mandam só o path — a homepage respondia 200 e a InfinitePay parava, sem marcar o pedido.
- Thank-you pendente recarrega sozinha quando o webhook confirma o pagamento.
- Body do webhook é lido no carregamento do plugin (php://input só funciona uma vez).

## [1.0.2] - 2026-08-13

### Corrigido
- Webhook no ar (keypc.com.br) respondia HTTP 400 `pending confirmation` e a InfinitePay parava de reenviar. Agora o POST oficial confirma o pedido e devolve `{success:true}` em 200.
- URL do webhook passou a ser `?wc-api=infinitepay_webhook` (mais compatível). GET no endpoint responde `{active:true}` para o teste de saúde.
- Sem webhook ativo no site público, o checkout InfinitePay não é oferecido (Pix caía e o Woo não marcava).

## [1.0.1] - 2026-08-13

### Corrigido
- O `lenc=` da URL do checkout **não é** o slug da fatura. É um token só para abrir o pagamento. Mandá-lo no `payment_check` faz a API responder `{success:false}` mesmo com o Pix pago.
- O slug curto (ex: `abc123`) e o `transaction_nsu` só chegam no webhook ou no botão Continuar. Pedidos antigos sem esses IDs não dá para reconsultar; o status no WooCommerce continua valendo.
- Pedidos **Cancelados** pelo WooCommerce (estoque) após o Pix já ter caído: a verificação reabre e marca como Processando.
- Cron de reconciliação também olha pedidos cancelados/falhos das últimas 48h.
- Botão **Verificar agora** visível em pedidos concluídos (só mostra a resposta, não altera o pedido).
- Webhook confirma o pedido pelo payload oficial (`invoice_slug`, `transaction_nsu`, valor) e responde `{success:true}` em HTTP 200, sem esperar `payment_check` (a doc pede resposta em menos de 1s).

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
