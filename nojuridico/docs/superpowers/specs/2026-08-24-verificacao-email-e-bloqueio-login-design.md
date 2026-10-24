# Verificação de e-mail (double opt-in) e bloqueio de login — Design

Data: 2026-08-24
Status: aprovado pelo usuário, pronto para implementação

## Problema

Duas lacunas de segurança no NoJurídico:

1. **Nenhuma verificação de e-mail.** O autocadastro público (`POST /api/cadastro`) aceita
   qualquer endereço sintaticamente válido, cria a conta e emite token de sessão na hora.
   Não há prova de posse do endereço nem checagem de que o domínio existe. A coluna
   `users.email_verified_at` existe desde o scaffold do Laravel, tem cast no model, e nunca
   foi escrita por nenhum controller. `MustVerifyEmail` está importado e comentado em
   `app/Models/User.php:5`.

2. **Nenhum limite de tentativas de login.** `routes/api.php` não aplica `throttle` a
   nenhuma rota. Não existe nenhum `RateLimiter::for(...)` no projeto. `/login`, `/cadastro`
   e `/forgot-password` aceitam tentativas ilimitadas de qualquer IP.

## Decisões tomadas com o usuário

| Questão | Decisão |
|---|---|
| Usuário não verificado | Libera login e checkout; trava apenas ações críticas + banner |
| Validade do endereço | Local e sem custo: sintaxe RFC + MX/DNS + blocklist de descartáveis + sugestão de typo |
| Bloqueio de login | Progressivo: 5 falhas → 15 min, 10 falhas → 1 h |
| Escopo da verificação | Apenas autocadastro público (`/cadastro`) |
| Formato do e-mail | Botão CTA **e** código de 6 dígitos (posse comprovável em outro dispositivo) |
| Templates existentes | Migrar os 4 do laranja antigo para o azul `#0A05A1` |

## Restrições do ambiente (verificadas, não presumidas)

- Laravel 12, PHP 8.2, Sanctum 4.
- `QUEUE_CONNECTION=database` mas **nenhum worker rodando** e nenhum Mailable implementa
  `ShouldQueue` (`UsuarioCriadoMail` importa a interface sem implementar). **Todo envio é
  síncrono. Não introduzir `ShouldQueue`** — o e-mail ficaria parado na tabela `jobs`.
- `CACHE_STORE=database` com tabela `cache` migrada → `RateLimiter` funciona.
- SMTP vem do banco (`configuracoes_saas`), aplicado por `MailConfigService::configurar()`,
  que retorna `false` se `mail_host`/`mail_from_address` estiverem vazios. **Todo novo envio
  deve passar por esse serviço e degradar em silêncio (log) se ele retornar `false`.**
- Frontend roteia por prefixo de path em `frontend/index.tsx` (não usa react-router no nível
  público). A ordem dos `if` importa.

## Parte 1 — Double opt-in

### Dados

Reusa `users.email_verified_at`. Nova tabela `email_verificacoes`:

| Coluna | Tipo | Nota |
|---|---|---|
| `id` | bigint PK | |
| `user_id` | FK users, cascadeOnDelete, indexed | |
| `token` | string(64), indexed | SHA-256 hex do token do link. Nunca guardar o valor cru. |
| `codigo` | string | Hash bcrypt do código de 6 dígitos. |
| `expira_em` | timestamp | 24 h após a criação. |
| `tentativas` | unsignedTinyInteger default 0 | Erros de código. 5 invalidam a linha. |
| `timestamps` | | |

Uma linha ativa por usuário: gerar novo apaga as anteriores do mesmo `user_id`.

O token do link vai cru na URL (`Str::random(64)`); o banco guarda só o SHA-256, e a busca é
por `hash('sha256', $tokenRecebido)`. O código de 6 dígitos usa bcrypt + `Hash::check`, já que
a consulta é por `user_id` (o usuário está logado ao digitar o código).

### Migration de grandfathering (obrigatória)

```php
DB::table('users')
    ->whereNull('email_verified_at')
    ->update(['email_verified_at' => DB::raw('created_at')]);
```

Sem isso, toda a base de produção passa a ver banner e travas simultaneamente. `down()` é
no-op — não há como distinguir com segurança quem foi marcado pela migration.

### Serviços

**`app/Services/EmailValidatorService.php`**

```php
public static function validar(string $email): array
// => ['valido' => bool, 'motivo' => ?string, 'sugestao' => ?string]
```

Ordem: `filter_var(..., FILTER_VALIDATE_EMAIL)` → `checkdnsrr($dominio, 'MX')` (fallback
`checkdnsrr($dominio, 'A')`) → blocklist de descartáveis → sugestão de typo.

- Blocklist mínima: `mailinator.com`, `tempmail.com`, `10minutemail.com`, `guerrillamail.com`,
  `yopmail.com`, `throwawaymail.com`, `temp-mail.org`, `sharklasers.com`, `getnada.com`,
  `trashmail.com`, `fakeinbox.com`, `maildrop.cc`, `dispostable.com`, `mytemp.email`.
- Sugestão de typo: `levenshtein()` ≤ 2 contra `gmail.com`, `hotmail.com`, `outlook.com`,
  `yahoo.com.br`, `yahoo.com`, `icloud.com`, `bol.com.br`, `uol.com.br`, `terra.com.br`,
  `live.com`, `globo.com`. Retorna `sugestao` sem bloquear — o front oferece a correção.
- `checkdnsrr` deve ter guarda de exceção: se a resolução DNS falhar por rede, tratar como
  válido (não travar cadastro por indisponibilidade de DNS).

**`app/Services/EmailVerificacaoService.php`**

- `gerar(User $user): array` — apaga linhas antigas, cria nova, devolve `['token' => cru, 'codigo' => cru]`.
- `enviar(User $user): bool` — `gerar()` + `MailConfigService::configurar()` + envia
  `ConfirmacaoEmailMail`. Retorna `false` e loga se SMTP não configurado.
- `confirmarPorToken(string $token): ?User` — busca por SHA-256, valida `expira_em`, marca
  `email_verified_at = now()`, apaga a linha, envia `EmailConfirmadoMail`.
- `confirmarPorCodigo(User $user, string $codigo): bool` — `Hash::check`; incrementa
  `tentativas` no erro; ao chegar a 5 apaga a linha e exige reenvio.

### Endpoints

Todos em `routes/api.php`.

| Rota | Middleware | Corpo | Retorno |
|---|---|---|---|
| `POST /email/verificacao/enviar` | `auth:sanctum`, `throttle:verificacao-email` | — | 200 `{message}` |
| `POST /email/verificacao/confirmar-codigo` | `auth:sanctum`, `throttle:verificacao-email` | `{codigo}` | 200 `{message, email_verificado:true}` / 422 |
| `GET /email/verificacao/confirmar/{token}` | público, `throttle:verificacao-email` | — | 200 `{message}` / 422 |

A rota de token é **pública de propósito**: o clique pode vir de outro dispositivo, sem sessão.

**O link do e-mail aponta para o FRONTEND, nunca direto para a API.**
`{{URL_CONFIRMACAO}}` = `config('app.frontend_url', config('app.url')) . '/verificar-email?token=' . $token`
(padrão já usado em `ObrigacaoCadastradaMail:45` e `ParteController:752`).

Isso não é cosmético: scanners de segurança de e-mail corporativo (Proofpoint, Defender)
fazem GET automático em todo link recebido. Apontando para a API, a conta seria confirmada
sozinha, sem o usuário clicar. Apontando para o frontend, o scanner recebe HTML+JS e não
executa o `fetch` — a confirmação só ocorre com um navegador real. Por isso o `GET` que muda
estado é aceitável aqui.

`AuthController::login` e `AuthController::me` passam a incluir `email_verificado` (bool) no
payload de `user`.

### Middleware de ações críticas

`app/Http/Middleware/EmailVerificadoMiddleware.php`, alias `email.verificado` em
`bootstrap/app.php`. Rejeita com 403 e `{message, codigo:'email_nao_verificado'}` quando
`auth()->user()->email_verified_at === null`.

Rotas protegidas (todas de envio para terceiros ou consumo de assento):

- `POST empresa/usuarios` (convite de usuário) — declarar rota explícita **antes** do
  `apiResource('usuarios', ...)` da linha 246, pois a primeira rota registrada vence.
- `POST empresa/documentos/{id}/enviar-ar` (GreenSign, linha 416)
- `POST empresa/documentos/{id}/enviar-assinatura` (ClickSign, linha 430)
- `POST empresa/documentos/enviar-assinatura-lote` (linha 429)
- `POST empresa/documentos/enviar-assinatura-multi` (linha 425)
- `POST empresa/partes/gerar-link` (linha 257)
- `POST empresa/partes/{id}/gerar-link` (linha 258)

**Não** travar: login, checkout, dashboard, geração de documento interna.

### Fluxo de cadastro alterado

`AuthController::cadastroEmpresa`: validar com `EmailValidatorService` antes de criar. Se
inválido, 422 com `errors.email` e, havendo `sugestao`, incluir `sugestao_email` no corpo.
Criar o usuário com `email_verified_at = null` e chamar `EmailVerificacaoService::enviar()`
dentro de try/catch — **falha de envio não pode derrubar o cadastro**.

Fluxos que entram já verificados (`email_verified_at = now()`):
- `GoogleAuthController::callback` (Google já validou o endereço)
- `Admin\UserController::store`
- `Empresa\UserEmpresaController::store`

### Frontend

- `frontend/src/VerificarEmailPage.tsx` (nova): lê `?token=`, chama a rota pública, mostra
  sucesso/erro; oferece também campo de 6 dígitos (chamando a rota autenticada) e botão de
  reenvio. Usar tokens do design system (`.ds`, `bg-card`, `text-foreground`, `text-primary`).
- `frontend/index.tsx`: adicionar `if (path.startsWith('/verificar-email')) return <VerificarEmailPage />;`
  antes do fallback da landing.
- `frontend/src/Empresa/components/EmailVerificacaoBanner.tsx` (novo): banner dispensável por
  sessão, com botão que abre modal de código e botão de reenvio. Montar no shell da empresa.
- `frontend/src/CadastroPage.tsx`: exibir erro de e-mail inválido e, havendo `sugestao_email`,
  botão "Usar <sugestão>" que preenche o campo.

## Parte 2 — Rate limit e bloqueio de conta

### Dados

Colunas novas em `users`:

| Coluna | Tipo |
|---|---|
| `tentativas_login_falhas` | unsignedInteger default 0 |
| `bloqueado_ate` | timestamp nullable |
| `ultima_tentativa_falha` | timestamp nullable |

Casts em `User`: `bloqueado_ate` e `ultima_tentativa_falha` → `datetime`. **Não** adicionar ao
`$fillable` (só escrita interna pelo serviço).

### `app/Services/LoginThrottleService.php`

- `minutosRestantes(User $user): ?int` — `null` se não bloqueado; senão minutos até
  `bloqueado_ate` (mínimo 1).
- `registrarFalha(User $user, Request $request): void`
  - Se `ultima_tentativa_falha` for anterior a 24 h, zera o contador antes de incrementar
    (evita acúmulo permanente).
  - Incrementa; grava `ultima_tentativa_falha = now()`.
  - `>= 10` → `bloqueado_ate = now()->addHour()`; senão `>= 5` → `addMinutes(15)`.
  - Ao cruzar um limiar: `ActivityLog::registrar()` e envio de `ContaBloqueadaMail`
    (dentro de try/catch, via `MailConfigService`).
  - Re-trava a cada 5 falhas adicionais além de 10, mantendo 1 h.
- `limpar(User $user): void` — zera contador, `bloqueado_ate = null`. Chamado no login bem-sucedido.

### `AuthController::login` alterado

Ordem: achar usuário por e-mail → se existe e `minutosRestantes()` não é `null`, devolver 429
com mensagem de tempo restante → validar credenciais → falha chama `registrarFalha()` →
sucesso chama `limpar()`.

**Enumeração de contas:** revelar o bloqueio expõe que o e-mail existe. Aceito
conscientemente — é o comportamento de GitHub/Google e o throttle por IP limita varredura em
massa. A mensagem não diz se a senha estava certa.

### Rate limit por IP

Registrar em `AppServiceProvider::boot()`:

```php
RateLimiter::for('login', fn (Request $r) =>
    [Limit::perMinute(10)->by($r->ip()), Limit::perMinute(5)->by($r->input('email').'|'.$r->ip())]);
RateLimiter::for('cadastro', fn (Request $r) => Limit::perMinute(5)->by($r->ip()));
RateLimiter::for('recuperacao-senha', fn (Request $r) => Limit::perMinute(3)->by($r->ip()));
RateLimiter::for('verificacao-email', fn (Request $r) =>
    Limit::perMinutes(10, 5)->by($r->user()?->id ?: $r->ip()));
```

Aplicar `throttle:login` em `POST /login`, `throttle:cadastro` em `POST /cadastro`,
`throttle:recuperacao-senha` em `POST /forgot-password`.

### Desbloqueio pelo admin

`POST /admin/usuarios/{id}/desbloquear` (grupo `auth:sanctum` + `admin`) → chama
`LoginThrottleService::limpar()`, registra em `ActivityLog`, devolve 200.

## Parte 3 — Templates de e-mail

### Padrão da casa

Os Mailables seguem sempre a mesma forma: constructor → `processarTemplate()` privado que
chama `EmailTemplate::obterTemplate($tipo)->substituirVariaveis([...])` → `envelope()` devolve
`$this->assuntoProcessado` → `content()` devolve a view `emails.template-dinamico` com
`['assunto','corpo','rodape','nomeEmpresa']`.

Os três novos tipos entram como constantes em `app/Models/EmailTemplate.php`, com entradas em
`getTiposDisponiveis()`, `VARIAVEIS` e `TEMPLATES_PADRAO` — assim ficam automaticamente
editáveis em `/admin/email-templates` sem trabalho de frontend.

- `TIPO_CONFIRMACAO_EMAIL = 'confirmacao_email'`
- `TIPO_EMAIL_CONFIRMADO = 'email_confirmado'`
- `TIPO_CONTA_BLOQUEADA = 'conta_bloqueada'`

Mailables correspondentes: `ConfirmacaoEmailMail`, `EmailConfirmadoMail`, `ContaBloqueadaMail`.

### Correção de segurança visual aplicada a todos os templates

Os templates atuais pintam o header só com `background: linear-gradient(...)`. Em cliente que
não suporta gradiente (Outlook desktop), o fundo cai para transparente e o texto branco fica
**invisível sobre branco**. Todo header novo e migrado usa o padrão à prova de falha:

```
background-color: #0A05A1; background-image: linear-gradient(135deg, #0A05A1 0%, #453efe 100%);
```

### Migração dos 4 templates existentes

Em `TEMPLATES_PADRAO` e em `resources/views/emails/usuario-criado.blade.php`:

- `linear-gradient(135deg, #1e3a8a, #f97316)` e `linear-gradient(135deg, #1e3a8a 0%, #f97316 100%)`
  → o padrão à prova de falha acima.
- `#1e3a8a` (títulos, bordas de destaque) → `#0A05A1`.
- **Preservar** `#fff7ed` / `#f97316` / `#9a3412` da caixa de aviso e `#dc2626` de alerta:
  são cores semânticas de aviso/perigo, não cor de marca.
- `resources/views/emails/template-dinamico.blade.php`: mesmo tratamento no header.

Linhas já persistidas na tabela `email_templates` em produção continuam com o laranja — a
migração altera os *padrões*. Registrar isso no relatório final para o usuário decidir se quer
restaurar padrão pela tela do admin.

### HTML dos novos templates

Autorados no azul `#0A05A1`, fonte `'Segoe UI', Tahoma, Geneva, Verdana, sans-serif`, card
600 px, radius 12 px, corpo `#4b5563`. Conteúdo completo em
`docs/superpowers/specs/2026-08-24-templates-email.md`.

## Testes

Backend (Pest/PHPUnit, `backend/tests/Feature/`):

- Cadastro com domínio sem MX → 422.
- Cadastro com domínio descartável → 422.
- Cadastro com `gmial.com` → 422 com `sugestao_email`.
- Cadastro válido → 201, `email_verified_at` nulo, linha em `email_verificacoes`.
- Confirmação por token válido → `email_verified_at` preenchido.
- Token expirado → 422, sem verificar.
- Código correto → verifica. Código errado 5× → linha apagada, exige reenvio.
- Rota protegida com usuário não verificado → 403 `email_nao_verificado`.
- Mesma rota com usuário verificado → passa.
- Google callback → cria usuário já verificado.
- 5 logins inválidos → 6º devolve 429 com minutos restantes.
- 10 falhas → bloqueio de 1 h.
- Login correto após bloqueio expirado → zera contador.
- `ultima_tentativa_falha` com mais de 24 h → contador reinicia.
- Admin desbloquear → limpa `bloqueado_ate`.

Verificação manual em staging antes de produção, conforme o procedimento já usado na sessão
(rsync → build → teste → só então produção).

## Fora de escopo

- Verificação para usuários criados por admin/empresa (decisão explícita do usuário).
- API externa paga de validação de e-mail.
- **Bug pré-existente encontrado, não corrigido aqui:** `Empresa\EmailTemplateController`
  consulta e grava uma coluna `empresa_id` que não existe na tabela `email_templates` (a
  migration `2026_01_29_203600_create_email_templates_table.php` não a cria e o model não a
  tem em `$fillable`). Templates por empresa estão quebrados hoje, e mesmo se gravassem, todo
  envio usa `EmailTemplate::obterTemplate($tipo)` global, sem filtro de empresa. Reportar ao
  usuário como item separado.
