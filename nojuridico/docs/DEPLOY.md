# Deploy em produção

Servidor `76.13.175.17`. Frontend e API no mesmo host: `https://nojuridico.com.br`
e `https://nojuridico.com.br/api` (**não** existe subdomínio `api.`).

- Frontend: `/var/www/nojuridico/frontend` (nginx serve `dist/`)
- Backend: `/var/www/nojuridico/backend` (Laravel 12, PHP-FPM 8.2)
- Staging: `/var/www/nojuridico-staging/`
- Repositório de produção: `git@github.com:danilo-mag/nojuridico.git`, branch `main`

---

## ⛔ Nunca rodar `php artisan config:cache`

Esta aplicação **não pode** rodar com a configuração cacheada.

Quando a config está cacheada, o Laravel **deixa de carregar o `.env`**, e toda chamada
`env()` fora de `config/*.php` passa a retornar `null`, caindo no valor padrão escrito no
código. O `.env` continua no disco, intacto — ele só não é mais lido. Por isso o sintoma
não aponta para a causa.

**O que quebra hoje, concretamente:**

`app/Http/Controllers/Empresa/OnlyOfficeController.php`, linhas 115–116:

```php
$jwtDisabled = env('ONLYOFFICE_JWT_ENABLED', true) === false
    || strtolower((string) env('ONLYOFFICE_JWT_ENABLED', 'true')) === 'false';
```

Produção tem `ONLYOFFICE_JWT_ENABLED=false` no `.env`. Com config cacheada:

| | `env('ONLYOFFICE_JWT_ENABLED')` | `$jwtDisabled` | Resultado |
|---|---|---|---|
| Sem cache | `false` (lido do `.env`) | `true` | Não assina o token — correto |
| Com cache | `null` → padrão `'true'` | `false` | **Passa a assinar** |

O restante do arquivo lê a mesma flag via `config('services.onlyoffice.jwt_enabled')`
(linha 277), que **continua** valendo `false` porque `config/services.php` é avaliado no
momento em que o cache é gerado. Ou seja, o arquivo fica internamente inconsistente: uma
parte assina, outra acha que não deveria.

Sintoma para o usuário final, em **toda** visualização e pré-visualização de documento:

> O token de segurança do documento não foi formado corretamente.
> Entre em contato com o administrador do Document Server.

**Correção imediata:**

```bash
cd /var/www/nojuridico/backend
php artisan config:clear
systemctl reload php8.2-fpm
```

Confirmar que voltou ao normal:

```bash
php artisan tinker --execute="var_dump(env('ONLYOFFICE_JWT_ENABLED'));"   # precisa imprimir false, não NULL
ls bootstrap/cache/config.php                                             # não pode existir
```

### As outras chamadas `env()` fora de config

São 17 chamadas em 5 arquivos. Apenas a de cima quebra hoje — vale saber por quê, para o
dia em que o `.env` mudar:

| Chave | Onde | Situação |
|---|---|---|
| `ONLYOFFICE_JWT_ENABLED` | `OnlyOfficeController` 115, 116 | **Quebra.** Está no `.env` com valor diferente do padrão. |
| `ONLYOFFICE_SERVER_URL`, `ONLYOFFICE_JWT_SECRET`, `ONLYOFFICE_BACKEND_URL` | `OnlyOfficeController`, `DocumentoController`, `PdfConverterService` | Seguras: sempre usadas como `config(..., env(...))`, e `config/services.php` cobre as três. |
| `APP_FRONTEND_URL` | `GoogleAuthController` 110, 121 | Ramo morto. `config('app.frontend_url')` lê `FRONTEND_URL` (definida no `.env`) e vence antes do `?:`. |
| `ILOVEPDF_PUBLIC_KEY`, `ILOVEPDF_SECRET_KEY` | `ILovePdfService` 24, 25 | `env()` puro, sem cobertura em `config/`. Hoje é inofensivo porque **não estão no `.env` de produção**. Se algum dia forem adicionadas, passam a quebrar com cache. |

**Correção definitiva** (ainda não feita): trocar os `env()` puros por `config()`.
`config/services.php` já expõe `onlyoffice.jwt_secret` e `onlyoffice.jwt_enabled`, então a
linha 115 vira uma leitura de `config('services.onlyoffice.jwt_enabled')`, igual à linha
277. Feito isso, `config:cache` passa a ser seguro e a proibição acima pode cair.

`route:cache` e `view:cache` não têm esse problema — a restrição é só de config.

---

## Procedimento de deploy

Há mais de uma pessoa trabalhando no repositório. **Nunca sincronize arquivos por `rsync`
ou `scp` por cima de `/var/www/nojuridico`** — isso apaga silenciosamente o que a outra
pessoa commitou e suja a árvore do git. Deploy é sempre por git.

### 1. Antes de tudo: backup

```bash
ssh root@76.13.175.17
TS=$(date +%Y%m%d-%H%M%S); mkdir -p /root/backups/pre-deploy
mysqldump -u root nojuridico | gzip > /root/backups/pre-deploy/db-$TS.sql.gz
cd /var/www/nojuridico && git rev-parse HEAD > /root/backups/pre-deploy/commit-$TS.txt
```

O commit anotado é o ponto de retorno: `git reset --hard <commit>` desfaz o código.
O dump desfaz o banco. **Migrations não são reversíveis na prática** — a de
grandfathering de `email_verified_at`, por exemplo, tem `down()` vazio de propósito,
porque não há como distinguir quem ela marcou de quem confirmou o e-mail de verdade.

### 2. Garantir que é fast-forward

```bash
cd /var/www/nojuridico
git status --short                              # precisa estar vazio
git fetch origin
git merge-base --is-ancestor origin/main HEAD && echo ok   # ou o inverso, conforme o sentido
```

Se **não** for fast-forward, pare: alguém subiu algo. Faça o merge localmente, resolva os
conflitos e teste antes de voltar aqui.

### 3. Aplicar

```bash
git merge --ff-only origin/main     # ou refs/remotes/deploy/head, se veio de bundle
cd backend
php artisan migrate --force
php artisan config:clear && php artisan route:clear && php artisan view:clear
cd ../frontend && npm run build
systemctl reload php8.2-fpm
```

Rode `npm install` apenas se `package.json` tiver mudado — ele remove o `package-lock.json`
não rastreado que existe no servidor.

### 4. Verificar

```bash
# rotas (a API é no mesmo domínio, sem subdomínio "api.")
for u in / /login /api/planos /api/configuracoes-saas; do
  echo -n "$u -> "; curl -s -o /dev/null -w '%{http_code}\n' "https://nojuridico.com.br$u"
done

# rate limit do login: ~10 respostas 422 e depois 429
for i in $(seq 1 13); do
  curl -s -o /dev/null -w '%{http_code} ' -X POST https://nojuridico.com.br/api/login \
    -H 'Content-Type: application/json' -d "{\"email\":\"x$i@invalid.test\",\"password\":\"x\"}"
done; echo
```

E, no navegador, **abrir a pré-visualização de um documento**. É o caminho mais frágil do
sistema e o que menos aparece em smoke test de rota — os endpoints continuam devolvendo
200 enquanto o editor mostra erro de token.

---

## Backup automático

`/root/scripts/daily-backup.sh`, no cron às 03:00 (`0 3 * * *`), com log em
`/var/log/nojuridico-backup.log`.

- Banco: `mysqldump` comprimido em `/root/backups/daily/db-<ts>.sql.gz`
- Documentos: `storage/app/public` em `documentos-<ts>.tar.gz`
- Retenção: `RETENTION_DAYS=7`
- Consumo: ~430 MB/dia, ~3 GB para os 7 dias

Conferir integridade de vez em quando (arquivo truncado passa despercebido até a hora do
desespero):

```bash
gzip -t /root/backups/daily/db-*.sql.gz && echo dump ok
zcat /root/backups/daily/db-*.sql.gz | grep -c 'CREATE TABLE'
```

**Limitação:** os backups ficam no mesmo servidor. Protegem contra erro humano e deploy
ruim, **não** contra perda do servidor ou falha de disco. Não há cópia off-site.

---

## OCR local (PP-OCRv6)

Desde a fatia que trocou o OCR de documento escaneado (`documentos:extrair-textos`) de
"manda o PDF para o modelo" para "roda no próprio servidor": custo zero por página e o
documento do cliente nunca sai da máquina. Motor escolhido em
`config('documentos.ocr.motor')` (env `OCR_MOTOR`, padrão `local`).

**Onde fica:** venv isolado em `/opt/nojuridico-ocr/venv` -- NUNCA o Python do sistema
nem o de outro projeto (as versões fixadas abaixo colidiriam com outras dependências).

**Duas filas, dois agendamentos (`routes/console.php`):** `documentos:extrair-textos
--fila=nativa` (html/docx/PDF com texto nativo, sempre rápida) e `documentos:extrair-textos
--fila=ocr` (só PDF escaneado, no máximo `--limite-ocr` por execução, padrão 1 -- cada
processo de OCR local usa ~1,5 GB de RAM medidos em produção, e o servidor de 7,8 GB roda
produção e staging juntos). As duas rodam a cada minuto com `withoutOverlapping()` próprio
cada uma -- um OCR longo nunca segura a extração nativa de um upload novo (ver o
comentário em `routes/console.php` para a prova, via `Event::mutexName()`, de que
`--fila=nativa` e `--fila=ocr` geram mutexes diferentes).

**Timeout proporcional às páginas** (`config('documentos.ocr.timeout_minimo_segundos')` +
`timeout_segundos_por_pagina`, não mais um teto fixo): no hardware medido (2 vCPUs, sem
GPU, modelo `small`/150 dpi/2 threads = ~5 s/página), um PDF de 111 páginas (o maior do
backlog de produção) leva ~10-18 min de OCR -- um teto fixo de 600s (o valor antigo)
quebrava esse documento em TODA tentativa. Ver os comentários em `config/documentos.php`
para a conta exata e a folga de ~4x aplicada.

### Instalação do zero (sem `python3-venv`)

Este servidor não tem o pacote `python3-venv` do sistema (e não vale a pena instalá-lo só
para isto). Em vez disso, usa-se o `uv` standalone, que traz o próprio Python:

```bash
# 1. uv standalone (não depende de nada do sistema, um binário só)
curl -LsSf https://astral.sh/uv/install.sh | sh
source "$HOME/.local/bin/env"

# 2. venv isolado, fora de /var/www (sobrevive a um `git clean`/redeploy)
uv venv /opt/nojuridico-ocr/venv --python 3.11
source /opt/nojuridico-ocr/venv/bin/activate

# 3. dependências, nas versões FIXADAS (backend/scripts/ocr/requirements.txt) --
#    de PROPOSITO nao inclui opencv, ver o passo 4 abaixo.
uv pip install -r /var/www/nojuridico/backend/scripts/ocr/requirements.txt

# 4. opencv, em DOIS COMANDOS SEPARADOS, NESTA ORDEM EXATA -- ver "Armadilha
#    do opencv" abaixo para o motivo. NAO usar o pacote do sistema (apt)
#    para nenhuma das duas variantes: e a mesma maquina que serve producao.
uv pip install opencv-contrib-python==4.10.0.84
uv pip install --reinstall opencv-contrib-python-headless==4.10.0.84
```

### Versões fixadas (validadas nesta combinação -- não soltar sem revalidar)

| Pacote | Versão |
|---|---|
| `paddleocr` | `3.7.0` |
| `onnxruntime` | `1.30.0` |
| `paddlex[ocr-core]` | `3.7.2` |
| `pypdfium2` | (livre -- sem conflito conhecido) |
| `opencv-contrib-python` | `4.10.0.84` (instalado, depois sobrescrito -- ver abaixo) |
| `opencv-contrib-python-headless` | `4.10.0.84` (reinstalado por cima, é quem fica valendo) |

**Armadilha do opencv (a parte delicada da instalação):** o verificador que confirma o venv
apto para OCR (`python -c "from paddlex.utils import deps; deps.is_extra_available('ocr-core')"`)
confere o METADADO de pacote instalado -- se existe algo CHAMADO `opencv-contrib-python` no
venv --, não qual arquivo está de fato no disco. Só que os ARQUIVOS dessa versão (a
variante COM interface gráfica) exigem `libGL.so.1`, que não existe neste servidor (sem
X11, sem GPU) -- importar `cv2` quebraria com

```
ImportError: libGL.so.1: cannot open shared object file: No such file or directory
```

A correção tem que ser em DOIS PASSOS, NESTA ORDEM:

```bash
# 1. satisfaz o verificador do paddlex (registra o pacote "opencv-contrib-python")
uv pip install opencv-contrib-python==4.10.0.84

# 2. reinstala por cima, NA MESMA versão, a variante SEM interface gráfica --
#    sobrescreve so os ARQUIVOS (site-packages/cv2/), sem remover o registro
#    do passo 1
uv pip install --reinstall opencv-contrib-python-headless==4.10.0.84
```

Depois dos dois passos, o venv tem os DOIS registros de pacote (o passo 1 nunca é
desinstalado) e os ARQUIVOS de `cv2` são os da variante headless (o passo 2 escreveu por
cima) -- satisfaz o verificador do paddlex (que só olha o nome) E o hardware do servidor
(que não tem `libGL.so.1`). Fazer só o passo 2 faz o verificador do paddlex falhar (não há
registro de `opencv-contrib-python`); fazer só o passo 1 faz `cv2` quebrar por falta de
`libGL.so.1`. Não usar a versão mais nova da família headless (hoje já na 5.0, uma major
inteira adiante da que o `paddleocr==3.7.0`/`paddlex==3.7.2` importam, e potencialmente
incompatível) -- é por isso que a versão é fixada igual nos dois pacotes.

Conferir depois de instalar:

```bash
python -c "import cv2; print(cv2.getBuildInformation())"   # deve mostrar "GUI: NONE"
python -c "from paddlex.utils import deps; print(deps.is_extra_available('ocr-core'))"  # deve imprimir True
```

### Pesos do modelo (download na primeira execução)

O PP-OCRv6 baixa os pesos do Hugging Face na PRIMEIRA vez que roda, para o diretório de
cache do usuário que executa o comando agendado -- em produção, **root** (o cron do
`schedule:run` roda como root), então o cache fica em `/root/.cache/` (ou
`/root/.paddlex`/equivalente, conforme a versão da lib). Isso significa:

- A primeira execução de `documentos:extrair-textos` que encontrar um PDF escaneado é mais
  lenta (download + gravação em disco), não só a inferência.
- Rodar o script manualmente como outro usuário (para testar) baixa os pesos DE NOVO para o
  cache desse outro usuário -- não é bug, é o comportamento esperado da lib.
- Conferir espaço em disco antes de instalar (os pesos somados ficam da ordem de poucas
  centenas de MB).

### Voltar para o OCR por IA (plano B), sem deploy

Se o OCR local falhar em produção (venv corrompido, disco sem espaço, pesos que não
baixam) e for preciso continuar operando enquanto se investiga:

```bash
# no .env do servidor
OCR_MOTOR=ia

php artisan config:clear   # esta app nunca roda com config cacheada, ver seção acima
```

Isso muda `TextoDocumentoService` de volta para o caminho que mandava o PDF ao modelo
(Luna) via `IaExecutor`/ação `ocr_documento` (0 crédito para o cliente) -- o caminho que
existia antes desta fatia e que continua funcionando, sem precisar reverter código nem
esperar um deploy. Reverter para `local` depois é o mesmo passo, ao contrário.

---

## Armadilhas conhecidas

**Templates de e-mail salvos no banco vencem os do código.** `EmailTemplate::obterTemplate()`
usa a linha de `email_templates` quando existe, e só cai em `TEMPLATES_PADRAO` quando não
há nenhuma. Alterar os padrões em código **não muda** o que o cliente recebe se já houver
linha salva. Para aplicar, use "restaurar padrão" em `/admin/email-templates`.

**Templates por empresa estão quebrados.** `Empresa\EmailTemplateController` consulta e
grava uma coluna `empresa_id` que não existe na tabela — a migration não a cria e o model
não a tem em `$fillable`. E, mesmo que gravasse, todo envio usa `obterTemplate($tipo)`
global, sem filtro de empresa.

**Sem worker de fila.** `QUEUE_CONNECTION=database`, mas não há `queue:work` rodando.
Nenhum Mailable implementa `ShouldQueue` e **nenhum deve implementar** — o e-mail ficaria
parado na tabela `jobs` para sempre.

**SMTP vem do banco, não do `.env`.** `MailConfigService::configurar()` lê
`configuracoes_saas` e devolve `false` se `mail_host` ou `mail_from_address` estiverem
vazios. Nesse caso os envios são pulados em silêncio (só log). O único fluxo que avisa o
usuário é o de recuperação de senha, que devolve 500.

**Habilidade nova precisa de módulo de plano correspondente.**
`PermissaoService::planoPermiteHabilidade()` deduz o módulo do **prefixo** do nome da
habilidade (`arquivos.cadastrar` → `arquivos`) e nega quando esse módulo não está no plano
da empresa. Se o prefixo não for um módulo vendável de `Plano::MODULOS_DISPONIVEIS`, a
habilidade fica **negada para todo não-owner, em silêncio** — sem erro e sem log. Ao criar
um prefixo novo, acrescente-o a um destes três:

- `PermissaoService::MODULOS_BASICOS` — faz parte do produto base, não é vendido à parte;
- `PermissaoService::MAPA_MODULO_PLANO` — o prefixo difere do módulo vendido
  (`obrigacoes` → `contratos`, `ai_config` → `ia`);
- `Plano::MODULOS_DISPONIVEIS` — é um módulo vendável de verdade, e aí **algum plano
  precisa listá-lo**, senão ninguém tem a habilidade.

`CatalogoDeModulosTest` falha o build quando um módulo do catálogo não se encaixa em
nenhum dos três. Foi assim que `notificacoes.receber` deixou o sino vazio para todas as
empresas por tempo indeterminado.

**Migration que exige habilidade nova precisa de backfill.** Passar a exigir uma habilidade
que ninguém tem tira o acesso de todo mundo de uma vez. Conceda a habilidade nova a quem já
fazia a ação — ver
`2026_08_28_150000_criar_modelos_usar_e_grupo_gerador` (backfill de `modelos.usar` a partir
de `arquivos.cadastrar`) e `2026_08_27_100002_conceder_riscos_a_quem_ja_ve_documentos`.

**`notificacoes:enviar-digest-diario` não tem dry-run.** Rodar à mão para "só conferir"
envia e-mail de verdade para os usuários reais.

**Testes rodam em MySQL, não SQLite.** Ver `docs/superpowers/TESTING.md`.

**IA nativa com créditos: definir `creditos_ia_mensais` dos planos antes do deploy.** A
migration `2026_08_29_120002_consolidar_config_ia_da_plataforma` desativa (`ativo=false`,
chave preservada) todas as `ai_configs` de empresa na mesma leva em que `IaExecutor` passa a
exigir cota do plano (`2026_08_29_120001_add_creditos_ia_to_planos`, coluna nullable, sem
backfill). Se nenhum plano tiver `creditos_ia_mensais` definido quando essa migration rodar
em produção, **toda chamada de IA de toda empresa passa a responder 402 `plano_sem_ia`** —
inclusive as empresas que hoje têm chave própria funcionando. Antes de subir esta feature em
produção: definir `creditos_ia_mensais` em cada plano que deve ter IA (via
`/admin/planos` → editar plano → módulo "Inteligência Artificial", ou `UPDATE planos SET
creditos_ia_mensais = ... WHERE id = ...`). Não há seeder nem backfill automático — a cota é
decisão de produto, não um valor que o código possa inventar.

**Webhook de compra de crédito de IA é um endpoint novo, separado do antigo.**
`/api/webhooks/stripe/ia` credita o pacote comprado; o webhook antigo
(`CheckoutController::handlePaymentIntent`) devolve `no_reference` para esse `payment_intent`
e não credita nada. Se o endpoint novo não for cadastrado no painel do Stripe antes do
deploy, o cliente paga o pacote e não recebe crédito — sem erro visível para ele nem para o
admin.

**Desde 20/09, a venda do pacote avulso está desativada por padrão** por causa da
armadilha acima: em vez de cadastrar o webhook às pressas, `PacoteCreditoController::comprar`
recusa a compra (503 `venda_de_pacote_desativada`) **antes** de tocar no Stripe, e
`GET ia/pacotes` informa `venda_ativa: false` pro front esconder o CTA de comprar. O checkout
de plano/assinatura (`/api/checkout`, `CheckoutController`) não é afetado — fluxo
independente. Para reativar a venda: cadastrar `/api/webhooks/stripe/ia` no painel do Stripe
e **só depois** definir `IA_PACOTES_VENDA_ATIVA=true` no `.env` do servidor
(`config/ia.php` → `venda_pacote_ativa`) — sem precisar de novo deploy.

**`VariavelAssinatura` (PHP) e `variaveisAssinatura.ts` (front) precisam continuar
idênticos.** Os dois reconhecem/normalizam a mesma coisa — variáveis de âncora de
assinatura/rúbrica (`{{ASSINATURA_PARTE_N}}` etc.) — mas são duas implementações
independentes, e não há teste automático que rode os dois lados juntos em toda execução:
`VariavelAssinaturaTest` (PHPUnit) só cobre o lado PHP. Ao alterar
`backend/app/Support/VariavelAssinatura.php` **ou**
`frontend/src/lib/variaveisAssinatura.ts`, rode manualmente
`cd frontend && npm run verificar:paridade-assinatura` (importa o `.ts` de verdade via Node
22+/24, sem build, e compara com o fixture compartilhado
`backend/tests/fixtures/variaveis_assinatura_paridade.json`) antes de dar como pronto — foi
assim que a divergência de NBSP (U+00A0) passou pela suíte PHP inteira verde na Tarefa 1
"Ajustes Finais".

## Histórico de entregas

- [2026-08-28 — pastas sigilosas e exclusão de conta (LGPD)](entregas/2026-08-28-pastas-sigilosas-e-exclusao-de-conta.md) · `d781403`
  ([versão para ler no navegador](entregas/2026-08-28-pastas-sigilosas-e-exclusao-de-conta.html))

Para gerar o PDF de uma entrega a partir do `.html`, sem cabeçalho e rodapé do navegador:

```bash
"/Applications/Google Chrome.app/Contents/MacOS/Google Chrome" \
  --headless --disable-gpu --no-pdf-header-footer \
  --print-to-pdf="$HOME/Documents/nojuridico/Entrega-2026-08-28.pdf" \
  "file://$PWD/docs/entregas/2026-08-28-pastas-sigilosas-e-exclusao-de-conta.html"
```

O `.html` tem uma folha `@media print` que troca a paleta por tinta em papel branco e
evita quebra de página dentro de tabela, painel e bloco de números. `Ctrl+P` no navegador
dá o mesmo resultado.
