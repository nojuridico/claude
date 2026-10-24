# Templates de e-mail — confirmação, confirmado e conta bloqueada

Complemento de `2026-08-24-verificacao-email-e-bloqueio-login-design.md`.

## Regras de autoria

1. O `corpo` é injetado dentro de `<div style="padding: 30px;">` de
   `resources/views/emails/template-dinamico.blade.php`. **Não incluir header, footer, `<html>`
   ou `<body>`** — o wrapper já cuida disso. Começar direto no `<h2>`.
2. As strings de `TEMPLATES_PADRAO` são PHP com aspas simples. **O HTML não pode conter aspas
   simples literais** (por isso a fonte monoespaçada é `Courier,monospace`, sem aspas).
3. Substituição é `str_replace` cru, sem escaping, renderizado com `{!! !!}`. Qualquer valor
   vindo do usuário precisa passar por `htmlspecialchars()` no Mailable antes de virar variável.
4. Botões e blocos coloridos usam o par à prova de falha
   `background-color` + `background-image`, nunca só `linear-gradient`.

## Paleta

| Uso | Cor |
|---|---|
| Marca / títulos / CTA | `#0A05A1` |
| Fim do gradiente | `#453efe` |
| Texto corpo | `#4b5563` |
| Texto secundário | `#6b7280` |
| Caixa neutra | `#f3f4f6`, borda `#e5e7eb` |
| Aviso (semântico) | fundo `#fff7ed`, borda `#f97316`, texto `#9a3412` |
| Rodapé | texto `#9ca3af` |

---

## 1. `confirmacao_email`

**Assunto:** `Confirme seu e-mail — {{NOME_EMPRESA}}`

**Variáveis:** `{{NOME_USUARIO}}`, `{{EMAIL}}`, `{{URL_CONFIRMACAO}}`, `{{CODIGO}}`,
`{{HORAS_EXPIRACAO}}`, `{{NOME_SISTEMA}}`, `{{NOME_EMPRESA}}`, `{{ANO}}`

**Corpo:**

```html
<h2 style="color:#0A05A1; margin:0 0 18px; font-size:20px;">Confirme seu e-mail para ativar a conta</h2>
<p style="color:#4b5563; font-size:15px; line-height:1.6; margin:0 0 16px;">
    Olá, <strong>{{NOME_USUARIO}}</strong>! Recebemos um cadastro no {{NOME_SISTEMA}} com o endereço
    <strong style="color:#0A05A1;">{{EMAIL}}</strong>. Para liberar todos os recursos da sua conta,
    confirme que este endereço é seu.
</p>

<div style="text-align:center; margin:26px 0;">
    <a href="{{URL_CONFIRMACAO}}" style="display:inline-block; background-color:#0A05A1; background-image:linear-gradient(135deg,#0A05A1 0%,#453efe 100%); color:#ffffff; text-decoration:none; padding:14px 38px; border-radius:8px; font-weight:600; font-size:15px;">Confirmar meu e-mail</a>
</div>

<table role="presentation" style="width:100%; border-collapse:collapse; margin:26px 0 18px;">
    <tr>
        <td style="border-bottom:1px solid #e5e7eb; width:44%; font-size:0; line-height:0;">&nbsp;</td>
        <td style="padding:0 12px; color:#9ca3af; font-size:11px; letter-spacing:.14em; white-space:nowrap;">OU USE O CÓDIGO</td>
        <td style="border-bottom:1px solid #e5e7eb; width:44%; font-size:0; line-height:0;">&nbsp;</td>
    </tr>
</table>

<p style="color:#4b5563; font-size:14px; line-height:1.6; margin:0 0 14px; text-align:center;">
    Prefere confirmar direto no sistema? Digite este código:
</p>

<div style="background-color:#f3f4f6; border:1px solid #e5e7eb; border-radius:10px; padding:22px 20px; margin:0 0 22px; text-align:center;">
    <span style="font-family:Courier,monospace; font-size:32px; font-weight:700; color:#0A05A1; letter-spacing:10px; text-indent:10px; line-height:1;">{{CODIGO}}</span>
</div>

<p style="color:#6b7280; font-size:13px; line-height:1.6; margin:0 0 8px;">
    O link e o código expiram em <strong>{{HORAS_EXPIRACAO}} horas</strong>.
</p>
<p style="color:#6b7280; font-size:13px; line-height:1.6; margin:0;">
    Se não foi você quem criou esta conta, ignore este e-mail — nada é ativado sem a confirmação.
</p>
```

**Rodapé:** `© {{ANO}} {{NOME_EMPRESA}}. Este é um e-mail automático — por favor, não responda.`

---

## 2. `email_confirmado`

**Assunto:** `E-mail confirmado — {{NOME_EMPRESA}}`

**Variáveis:** `{{NOME_USUARIO}}`, `{{EMAIL}}`, `{{URL_SISTEMA}}`, `{{NOME_EMPRESA}}`, `{{ANO}}`

**Corpo:**

```html
<h2 style="color:#0A05A1; margin:0 0 18px; font-size:20px;">E-mail confirmado com sucesso</h2>
<p style="color:#4b5563; font-size:15px; line-height:1.6; margin:0 0 16px;">
    Pronto, <strong>{{NOME_USUARIO}}</strong>. O endereço <strong style="color:#0A05A1;">{{EMAIL}}</strong>
    foi confirmado e sua conta está com todos os recursos liberados.
</p>

<div style="background-color:#f3f4f6; border-left:4px solid #0A05A1; border-radius:0 8px 8px 0; padding:18px; margin:20px 0;">
    <p style="color:#4b5563; font-size:14px; line-height:1.6; margin:0;">
        Agora você pode convidar usuários para a sua equipe, enviar documentos para assinatura
        e disparar AR digital.
    </p>
</div>

<div style="text-align:center; margin:26px 0 6px;">
    <a href="{{URL_SISTEMA}}" style="display:inline-block; background-color:#0A05A1; background-image:linear-gradient(135deg,#0A05A1 0%,#453efe 100%); color:#ffffff; text-decoration:none; padding:14px 38px; border-radius:8px; font-weight:600; font-size:15px;">Acessar o sistema</a>
</div>
```

**Rodapé:** `© {{ANO}} {{NOME_EMPRESA}}. Este é um e-mail automático — por favor, não responda.`

---

## 3. `conta_bloqueada`

**Assunto:** `Acesso bloqueado temporariamente — {{NOME_EMPRESA}}`

**Variáveis:** `{{NOME_USUARIO}}`, `{{EMAIL}}`, `{{IP}}`, `{{DATA_HORA}}`,
`{{MINUTOS_BLOQUEIO}}`, `{{TENTATIVAS}}`, `{{URL_RECUPERAR_SENHA}}`, `{{NOME_EMPRESA}}`, `{{ANO}}`

**Corpo:**

```html
<h2 style="color:#0A05A1; margin:0 0 18px; font-size:20px;">Bloqueamos temporariamente o acesso à sua conta</h2>
<p style="color:#4b5563; font-size:15px; line-height:1.6; margin:0 0 16px;">
    Olá, <strong>{{NOME_USUARIO}}</strong>. Registramos <strong>{{TENTATIVAS}}</strong> tentativas
    de login sem sucesso na conta <strong style="color:#0A05A1;">{{EMAIL}}</strong>. Por segurança,
    o acesso fica bloqueado por <strong>{{MINUTOS_BLOQUEIO}} minutos</strong>.
</p>

<div style="background-color:#f3f4f6; border-radius:8px; padding:18px; margin:20px 0;">
    <table role="presentation" style="width:100%; border-collapse:collapse;">
        <tr>
            <td style="padding:6px 0; color:#6b7280; font-size:13px; width:130px;">Data e hora</td>
            <td style="padding:6px 0; color:#374151; font-size:13px;"><strong>{{DATA_HORA}}</strong></td>
        </tr>
        <tr>
            <td style="padding:6px 0; color:#6b7280; font-size:13px;">Endereço IP</td>
            <td style="padding:6px 0; color:#374151; font-size:13px;"><strong>{{IP}}</strong></td>
        </tr>
        <tr>
            <td style="padding:6px 0; color:#6b7280; font-size:13px;">Tentativas</td>
            <td style="padding:6px 0; color:#374151; font-size:13px;"><strong>{{TENTATIVAS}}</strong></td>
        </tr>
    </table>
</div>

<div style="background-color:#fff7ed; border-left:4px solid #f97316; border-radius:0 8px 8px 0; padding:15px; margin:20px 0;">
    <p style="color:#9a3412; font-size:14px; line-height:1.6; margin:0;">
        <strong>Foi você?</strong> Aguarde o prazo acima e tente novamente. Se esqueceu a senha,
        use a recuperação abaixo.
    </p>
</div>

<p style="color:#4b5563; font-size:14px; line-height:1.6; margin:0 0 6px;">
    <strong>Não foi você?</strong> Alguém pode estar tentando adivinhar sua senha. Recomendamos
    trocá-la assim que o bloqueio terminar.
</p>

<div style="text-align:center; margin:26px 0 6px;">
    <a href="{{URL_RECUPERAR_SENHA}}" style="display:inline-block; background-color:#0A05A1; background-image:linear-gradient(135deg,#0A05A1 0%,#453efe 100%); color:#ffffff; text-decoration:none; padding:14px 38px; border-radius:8px; font-weight:600; font-size:15px;">Recuperar minha senha</a>
</div>
```

**Rodapé:** `© {{ANO}} {{NOME_EMPRESA}}. Você recebeu este alerta porque houve tentativas de acesso à sua conta.`

---

## Entradas em `EmailTemplate::VARIAVEIS`

```php
self::TIPO_CONFIRMACAO_EMAIL => [
    '{{NOME_USUARIO}}' => 'Nome do usuário',
    '{{EMAIL}}' => 'E-mail a confirmar',
    '{{URL_CONFIRMACAO}}' => 'Link de confirmação',
    '{{CODIGO}}' => 'Código de 6 dígitos',
    '{{HORAS_EXPIRACAO}}' => 'Horas até expirar',
    '{{NOME_SISTEMA}}' => 'Nome do sistema',
    '{{NOME_EMPRESA}}' => 'Nome da empresa',
],
self::TIPO_EMAIL_CONFIRMADO => [
    '{{NOME_USUARIO}}' => 'Nome do usuário',
    '{{EMAIL}}' => 'E-mail confirmado',
    '{{URL_SISTEMA}}' => 'URL do sistema',
    '{{NOME_EMPRESA}}' => 'Nome da empresa',
],
self::TIPO_CONTA_BLOQUEADA => [
    '{{NOME_USUARIO}}' => 'Nome do usuário',
    '{{EMAIL}}' => 'E-mail da conta',
    '{{IP}}' => 'IP da tentativa',
    '{{DATA_HORA}}' => 'Data e hora do bloqueio',
    '{{MINUTOS_BLOQUEIO}}' => 'Duração do bloqueio em minutos',
    '{{TENTATIVAS}}' => 'Número de tentativas falhas',
    '{{URL_RECUPERAR_SENHA}}' => 'Link de recuperação de senha',
    '{{NOME_EMPRESA}}' => 'Nome da empresa',
],
```

## Entradas em `getTiposDisponiveis()`

```php
self::TIPO_CONFIRMACAO_EMAIL => 'Confirmação de e-mail (cadastro)',
self::TIPO_EMAIL_CONFIRMADO => 'E-mail confirmado',
self::TIPO_CONTA_BLOQUEADA => 'Conta bloqueada por tentativas de login',
```

## Header corrigido em `template-dinamico.blade.php`

Substituir a linha do header por:

```html
<div style="background-color: #0A05A1; background-image: linear-gradient(135deg, #0A05A1 0%, #453efe 100%); color: white; padding: 30px; text-align: center;">
```
