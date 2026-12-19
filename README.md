# AI10x Compras

Lista de compras inteligente para a família: lista pelo app e pelo WhatsApp, leitura do cupom fiscal (QR Code da NFC-e),
histórico de preços, encartes dos mercados perto de casa lidos com IA, alertas de promoção, comparador de etiquetas e painel de gastos.

**Stack:** PHP 8.1+ e PostgreSQL (roda direto no aaPanel, sem dependências externas), PWA em JavaScript puro, app Android com Capacitor.

## Funções

| Área | O que faz |
|---|---|
| Lista | Texto livre ("acabou o arroz e 2 leites"), voz, sugestões pelo consumo, melhor preço de cada item, onde comprar, dicas da IA |
| WhatsApp | Grupo da família ou conversa direta: anota itens, responde *lista*, *ofertas*, *onde comprar*, registra cupom pelo link ou foto |
| Cupom fiscal | QR Code → página da Sefaz → produtos, preços, mercado (CNPJ). Foto do cupom como alternativa (IA) |
| Catálogo | Um produto único por código de barras/nome; nota, encarte e etiqueta apontam para ele. Fotos pelo Open Food Facts/Cosmos |
| Encartes | Mercados no raio da casa (Google Places), descoberta do link no site, leitura diária com IA (imagem ou PDF), envio manual |
| Marcas | Aprende as marcas preferidas; similares só aparecem se a casa aceita trocar |
| Na loja | Etiqueta → carrinho com total; comparação por kg/L/un; alerta se outro mercado perto tem mais barato |
| Gastos | Por mês, categoria, dia da semana, % saudável, preços que mais subiram, economia vs. média |
| Alertas | Push (PWA) e WhatsApp quando sai oferta de produto que a casa compra ou que está na lista |

## Instalação no aaPanel

1. **DNS (Cloudflare):** registro `A` `compras` → IP do servidor.
2. **Site:** aaPanel › Website › Add site `compras.ai10x.com.br`, PHP 8.1+ e diretório raiz `/www/wwwroot/compras.ai10x.com.br/public`.
   Em *Site directory*, desmarque "anti-XSS (open_basedir)" ou inclua a pasta do projeto.
3. **Regras de URL (URL rewrite):**
   ```nginx
   location / { try_files $uri $uri/ /index.php?$query_string; }
   location ~ /\.(env|git) { deny all; }
   ```
4. **SSL:** Let's Encrypt no aaPanel (ou Cloudflare proxy com SSL "Full").
5. **Banco:** aaPanel › Databases › PgSQL › criar banco e usuário `ai10x_compras`; depois:
   `psql -h 127.0.0.1 -U ai10x_compras -d ai10x_compras -f database/schema.sql`
6. **PHP:** extensões `pdo_pgsql`, `curl`, `mbstring`, `dom`, `openssl` (aaPanel › App Store › PHP › Install extensions).
7. **Configuração:** copie `.env.example` para `.env` e preencha. Gere as chaves do push com `php cron/run.php vapid`.
8. **Rotinas (aaPanel › Cron › Shell script):**
   - Todo dia 6h: `php /www/wwwroot/compras.ai10x.com.br/cron/run.php encartes`
   - A cada 2h: `php /www/wwwroot/compras.ai10x.com.br/cron/run.php alertas`
9. **WhatsApp (Evolution API):** webhook `https://compras.ai10x.com.br/api/webhook/evolution?token=SEU_WEBHOOK_TOKEN`, evento `MESSAGES_UPSERT`.
   No grupo da família, adicione o número do sistema e mande `vincular CODIGO` (código em Mais › Família).

## Chaves necessárias

As chaves podem ficar no `.env` ou ser coladas pelo app, em **Mais › Administração › Configurações do sistema** (só o primeiro usuário cadastrado, o administrador, vê essa tela). O que estiver no app vale mais que o `.env`. Há um botão para testar a chave da OpenAI.


- **OpenAI** (`OPENAI_API_KEY`): encartes, foto de cupom, etiquetas, mensagens do WhatsApp, dicas.
- **Google Maps Platform** (`GOOGLE_MAPS_API_KEY`): ativar *Places API (New)* e *Geocoding API*. A busca de mercados é feita sob demanda e guardada no banco, então o uso fica dentro da cota gratuita mensal.
- **Cosmos** (opcional): nomes e fotos melhores para produtos brasileiros.

## Encartes pelos grupos de WhatsApp dos mercados

Coloque o número do sistema nos grupos de ofertas dos mercados (ou peça para o mercado salvar o número na lista de transmissão). Quando chega o primeiro encarte, o grupo aparece em **Mais › Administração › Grupos de encarte**; escolha de qual mercado ele é. Daí em diante, toda imagem, PDF ou mensagem com preços vira oferta no app. O sistema nunca responde nesses grupos.

## App Android

O workflow `.github/workflows/android.yml` gera o APK a cada mudança em `mobile/` e publica na release **latest** do GitHub.
O app abre `https://compras.ai10x.com.br`, então toda atualização do site já vale no app sem gerar APK novo.
Coloque o link do APK em `APK_URL` no `.env` para aparecer em Mais.

Notificações push funcionam no app instalado pelo Chrome (PWA). No APK, os alertas chegam pelo WhatsApp;
push nativo no APK exige um projeto Firebase (próxima etapa).

## Estrutura

```
public/         raiz do site: index.php (API + app), app.html, assets/, sw.js, manifest
src/            Auth, Catalog, Receipts, Flyers, Stores, Lists, Insights, WhatsApp, Push, WebPush, Tools, OpenAI
database/       schema.sql
cron/run.php    rotinas: encartes, alertas, vapid
mobile/         projeto Capacitor (Android)
```

## Próximas fases

- Fase 2 (público): preços colaborativos entre usuários, ranking de mercados por região.
- Monetização: anúncios de mercados, painel de inteligência de preços para varejistas.
- Expansão: compras de empresas (papelaria, limpeza, escritório).
