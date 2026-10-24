# Verificação de e-mail e bloqueio de login — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Adicionar double opt-in de e-mail com validação de endereço no autocadastro, e rate limit + bloqueio progressivo de conta após tentativas de login inválidas.

**Architecture:** Backend Laravel 12 com três serviços novos e sem estado compartilhado (`EmailValidatorService` puro, `EmailVerificacaoService` sobre a tabela `email_verificacoes`, `LoginThrottleService` sobre colunas novas em `users`), expostos por um controller de verificação e por alterações pontuais no `AuthController`. As travas de ação usam um middleware (`email.verificado`) aplicado só às rotas que disparam e-mail para terceiros. Frontend recebe uma página pública nova e um banner no shell da empresa.

**Tech Stack:** Laravel 12, PHP 8.2+ (local 8.5.8), Sanctum 4, PHPUnit 11.5 com SQLite em memória, React 18 + Vite 6, Tailwind v4.

**Spec:** `docs/superpowers/specs/2026-08-24-verificacao-email-e-bloqueio-login-design.md`
**Templates:** `docs/superpowers/specs/2026-08-24-templates-email.md`

## Global Constraints

- **Nunca usar `ShouldQueue`.** `QUEUE_CONNECTION=database` mas não há worker rodando; e-mail enfileirado nunca sairia. Todo envio é síncrono.
- **Todo envio passa por `MailConfigService::configurar()`** e degrada em silêncio (`Log::warning` + `return false`) quando ele retorna `false`. Falha de e-mail nunca pode derrubar cadastro ou login.
- **`EmailTemplate::TEMPLATES_PADRAO` são strings PHP entre aspas simples** — o HTML não pode conter aspas simples literais.
- **Cores:** marca `#0A05A1`, fim de gradiente `#453efe`. Todo gradiente vem sempre acompanhado de `background-color` sólido antes (senão o Outlook renderiza texto branco sobre branco).
- **Preservar** `#fff7ed` / `#f97316` / `#9a3412` / `#dc2626` onde forem cores semânticas de aviso/perigo — não são cor de marca.
- **Links de e-mail apontam para o frontend:** `config('app.frontend_url', config('app.url'))`. Nunca para a API.
- **Testes:** `cd backend && ./vendor/bin/phpunit`. Já verificado verde (2/2) neste worktree. `.env` local já criado com `APP_KEY`.
- **Os testes rodam em MySQL, não SQLite** (container Docker na porta 3307 — ver `docs/superpowers/TESTING.md`, já configurado em `phpunit.xml`). O SQLite não executa o histórico de migrations do projeto: quatro migrations usam `ALTER TABLE ... MODIFY COLUMN ENUM(...)` e uma dropa coluna ainda indexada. Se o container não estiver de pé, TODO teste com `RefreshDatabase` falha na conexão — suba-o antes de começar, não tente "consertar" as migrations.
- **Frontend:** usar tokens do design system (`.ds`, `bg-card`, `text-foreground`, `text-primary`, `border-border`). Nada de `bg-white`/`text-gray-*`.
- **Não commitar `.env`** (já está no `.gitignore`).

---

### Task 1: Schema — tabela de verificação e colunas de bloqueio

**Files:**
- Create: `backend/database/migrations/2026_08_24_100001_create_email_verificacoes_table.php`
- Create: `backend/database/migrations/2026_08_24_100002_add_login_security_to_users_table.php`
- Create: `backend/database/migrations/2026_08_24_100003_grandfather_email_verified_at.php`
- Create: `backend/app/Models/EmailVerificacao.php`
- Modify: `backend/app/Models/User.php`
- Test: `backend/tests/Feature/Seguranca/SchemaSegurancaTest.php`

**Interfaces:**
- Produces: tabela `email_verificacoes` (`user_id`, `token`, `codigo`, `expira_em`, `tentativas`); colunas `users.tentativas_login_falhas`, `users.bloqueado_ate`, `users.ultima_tentativa_falha`; model `App\Models\EmailVerificacao`.

- [ ] **Step 1: Escrever o teste que falha**

`backend/tests/Feature/Seguranca/SchemaSegurancaTest.php`:

```php
<?php

namespace Tests\Feature\Seguranca;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchemaSegurancaTest extends TestCase
{
    use RefreshDatabase;

    public function test_tabela_email_verificacoes_tem_as_colunas_esperadas(): void
    {
        $this->assertTrue(Schema::hasTable('email_verificacoes'));
        $this->assertTrue(Schema::hasColumns('email_verificacoes', [
            'id', 'user_id', 'token', 'codigo', 'expira_em', 'tentativas',
        ]));
    }

    public function test_users_tem_colunas_de_bloqueio_de_login(): void
    {
        $this->assertTrue(Schema::hasColumns('users', [
            'tentativas_login_falhas', 'bloqueado_ate', 'ultima_tentativa_falha',
        ]));
    }
}
```

- [ ] **Step 2: Rodar o teste para confirmar que falha**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/SchemaSegurancaTest.php`
Expected: FAIL — `Failed asserting that false is true` (tabela não existe).

- [ ] **Step 3: Criar as migrations**

`2026_08_24_100001_create_email_verificacoes_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_verificacoes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token', 64)->index();
            $table->string('codigo');
            $table->timestamp('expira_em');
            $table->unsignedTinyInteger('tentativas')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_verificacoes');
    }
};
```

`2026_08_24_100002_add_login_security_to_users_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('tentativas_login_falhas')->default(0)->after('ativo');
            $table->timestamp('bloqueado_ate')->nullable()->after('tentativas_login_falhas');
            $table->timestamp('ultima_tentativa_falha')->nullable()->after('bloqueado_ate');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['tentativas_login_falhas', 'bloqueado_ate', 'ultima_tentativa_falha']);
        });
    }
};
```

`2026_08_24_100003_grandfather_email_verified_at.php` — **crítica**: sem ela toda a base de produção vira "não verificada" de uma vez.

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Todo usuario que ja existia antes da verificacao de e-mail existir
        // e considerado verificado. Sem isso, a base inteira passaria a ver
        // banner e travas de acao simultaneamente no primeiro deploy.
        DB::table('users')
            ->whereNull('email_verified_at')
            ->update(['email_verified_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        // Irreversivel de proposito: nao ha como distinguir quem foi marcado
        // por esta migration de quem confirmou o e-mail de verdade.
    }
};
```

- [ ] **Step 4: Criar o model `EmailVerificacao`**

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmailVerificacao extends Model
{
    protected $table = 'email_verificacoes';

    protected $fillable = ['user_id', 'token', 'codigo', 'expira_em', 'tentativas'];

    protected $casts = [
        'expira_em' => 'datetime',
        'tentativas' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function expirou(): bool
    {
        return $this->expira_em->isPast();
    }
}
```

- [ ] **Step 5: Adicionar casts em `User`**

Em `backend/app/Models/User.php`, dentro do array retornado por `casts()`, adicionar (NÃO adicionar ao `$fillable` — são escritas internas do serviço):

```php
'bloqueado_ate' => 'datetime',
'ultima_tentativa_falha' => 'datetime',
```

- [ ] **Step 6: Rodar os testes**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/SchemaSegurancaTest.php`
Expected: PASS (2 testes).

- [ ] **Step 7: Commit**

```bash
git add backend/database/migrations backend/app/Models/EmailVerificacao.php backend/app/Models/User.php backend/tests/Feature/Seguranca/
git commit -m "feat: schema for email verification and login lockout"
```

---

### Task 2: `EmailValidatorService`

**Files:**
- Create: `backend/app/Services/EmailValidatorService.php`
- Test: `backend/tests/Feature/Seguranca/EmailValidatorServiceTest.php`

**Interfaces:**
- Produces: `EmailValidatorService::validar(string $email): array` devolvendo `['valido' => bool, 'motivo' => ?string, 'sugestao' => ?string]`. `EmailValidatorService::$resolvedorDns` é uma `?\Closure` para stub em teste.

**Nota de design:** typo NÃO bloqueia sozinho. Domínios reais podem ficar a distância 1 de um domínio comum (`email.com` vs `gmail.com`), então bloquear por semelhança rejeitaria endereços legítimos. A regra é: sem MX → bloqueia (e sugere, se houver semelhança); com MX → aceita, devolvendo `sugestao` como dica não-bloqueante para o frontend confirmar.

- [ ] **Step 1: Escrever o teste que falha**

```php
<?php

namespace Tests\Feature\Seguranca;

use App\Services\EmailValidatorService;
use Tests\TestCase;

class EmailValidatorServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        EmailValidatorService::$resolvedorDns = null;
        parent::tearDown();
    }

    private function comDnsRespondendo(bool $existe): void
    {
        EmailValidatorService::$resolvedorDns = fn (string $dominio) => $existe;
    }

    public function test_rejeita_sintaxe_invalida(): void
    {
        $r = EmailValidatorService::validar('nao-e-email');
        $this->assertFalse($r['valido']);
        $this->assertNotNull($r['motivo']);
    }

    public function test_rejeita_dominio_descartavel(): void
    {
        $this->comDnsRespondendo(true);
        $r = EmailValidatorService::validar('teste@mailinator.com');
        $this->assertFalse($r['valido']);
        $this->assertStringContainsString('tempor', strtolower($r['motivo']));
    }

    public function test_rejeita_dominio_sem_registro_dns(): void
    {
        $this->comDnsRespondendo(false);
        $r = EmailValidatorService::validar('alguem@dominio-que-nao-existe-xyz.com');
        $this->assertFalse($r['valido']);
    }

    public function test_sugere_correcao_quando_dominio_nao_existe_e_parece_typo(): void
    {
        $this->comDnsRespondendo(false);
        $r = EmailValidatorService::validar('alguem@gmial.com');
        $this->assertFalse($r['valido']);
        $this->assertSame('alguem@gmail.com', $r['sugestao']);
    }

    public function test_aceita_dominio_real_mesmo_parecido_com_um_comum(): void
    {
        // "email.com" fica a distancia 1 de "gmail.com" e e um dominio real.
        // Nao pode ser rejeitado so por semelhanca.
        $this->comDnsRespondendo(true);
        $r = EmailValidatorService::validar('alguem@email.com');
        $this->assertTrue($r['valido']);
    }

    public function test_aceita_endereco_valido(): void
    {
        $this->comDnsRespondendo(true);
        $r = EmailValidatorService::validar('pessoa@gmail.com');
        $this->assertTrue($r['valido']);
        $this->assertNull($r['motivo']);
    }

    public function test_aceita_quando_dns_indisponivel(): void
    {
        // Indisponibilidade de DNS nao pode barrar cadastro.
        EmailValidatorService::$resolvedorDns = function () {
            throw new \RuntimeException('dns fora do ar');
        };
        $r = EmailValidatorService::validar('pessoa@gmail.com');
        $this->assertTrue($r['valido']);
    }
}
```

- [ ] **Step 2: Rodar para confirmar que falha**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/EmailValidatorServiceTest.php`
Expected: FAIL — `Class "App\Services\EmailValidatorService" not found`.

- [ ] **Step 3: Implementar o serviço**

```php
<?php

namespace App\Services;

/**
 * Validacao de endereco de e-mail feita localmente, sem servico externo:
 * sintaxe RFC, dominio descartavel, existencia real do dominio (MX/A) e
 * sugestao de correcao de digitacao.
 */
class EmailValidatorService
{
    /**
     * Permite stub em teste. Recebe o dominio e devolve se ele resolve.
     * Em producao fica null e o servico usa checkdnsrr().
     */
    public static ?\Closure $resolvedorDns = null;

    private const DESCARTAVEIS = [
        'mailinator.com', 'tempmail.com', '10minutemail.com', 'guerrillamail.com',
        'yopmail.com', 'throwawaymail.com', 'temp-mail.org', 'sharklasers.com',
        'getnada.com', 'trashmail.com', 'fakeinbox.com', 'maildrop.cc',
        'dispostable.com', 'mytemp.email',
    ];

    private const COMUNS = [
        'gmail.com', 'hotmail.com', 'outlook.com', 'yahoo.com.br', 'yahoo.com',
        'icloud.com', 'bol.com.br', 'uol.com.br', 'terra.com.br', 'live.com',
        'globo.com',
    ];

    /**
     * @return array{valido: bool, motivo: ?string, sugestao: ?string}
     */
    public static function validar(string $email): array
    {
        $email = trim($email);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return self::resultado(false, 'Endereço de e-mail inválido.');
        }

        $posArroba = strrchr($email, '@');
        if ($posArroba === false) {
            return self::resultado(false, 'Endereço de e-mail inválido.');
        }
        $dominio = strtolower(substr($posArroba, 1));

        if (in_array($dominio, self::DESCARTAVEIS, true)) {
            return self::resultado(false, 'Não aceitamos e-mails temporários. Use um endereço permanente.');
        }

        $sugestao = self::sugerir($email, $dominio);

        if (!self::dominioResolve($dominio)) {
            $motivo = $sugestao !== null
                ? 'Não encontramos o domínio deste e-mail. Verifique se não houve erro de digitação.'
                : 'O domínio deste e-mail não existe ou não recebe mensagens.';

            return self::resultado(false, $motivo, $sugestao);
        }

        // Dominio existe de verdade: aceita. A sugestao (se houver) volta
        // como dica nao-bloqueante para o frontend oferecer a correcao.
        return self::resultado(true, null, $sugestao);
    }

    private static function sugerir(string $email, string $dominio): ?string
    {
        if (in_array($dominio, self::COMUNS, true)) {
            return null;
        }

        foreach (self::COMUNS as $comum) {
            if (levenshtein($dominio, $comum) <= 2) {
                $local = substr($email, 0, strrpos($email, '@'));

                return $local . '@' . $comum;
            }
        }

        return null;
    }

    private static function dominioResolve(string $dominio): bool
    {
        try {
            if (self::$resolvedorDns !== null) {
                return (bool) (self::$resolvedorDns)($dominio);
            }

            if (!function_exists('checkdnsrr')) {
                return true;
            }

            return checkdnsrr($dominio, 'MX') || checkdnsrr($dominio, 'A');
        } catch (\Throwable) {
            // DNS fora do ar nao pode impedir alguem de se cadastrar.
            return true;
        }
    }

    /**
     * @return array{valido: bool, motivo: ?string, sugestao: ?string}
     */
    private static function resultado(bool $valido, ?string $motivo = null, ?string $sugestao = null): array
    {
        return ['valido' => $valido, 'motivo' => $motivo, 'sugestao' => $sugestao];
    }
}
```

- [ ] **Step 4: Rodar os testes**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/EmailValidatorServiceTest.php`
Expected: PASS (7 testes).

- [ ] **Step 5: Commit**

```bash
git add backend/app/Services/EmailValidatorService.php backend/tests/Feature/Seguranca/EmailValidatorServiceTest.php
git commit -m "feat: local email address validation (syntax, MX, disposable, typo)"
```

---

### Task 3: Templates de e-mail — 3 novos e migração dos 4 antigos para o azul

**Files:**
- Modify: `backend/app/Models/EmailTemplate.php`
- Modify: `backend/resources/views/emails/template-dinamico.blade.php`
- Modify: `backend/resources/views/emails/usuario-criado.blade.php`
- Test: `backend/tests/Feature/Seguranca/EmailTemplatesTest.php`

**Interfaces:**
- Produces: `EmailTemplate::TIPO_CONFIRMACAO_EMAIL`, `::TIPO_EMAIL_CONFIRMADO`, `::TIPO_CONTA_BLOQUEADA` e suas entradas em `TEMPLATES_PADRAO`, `VARIAVEIS`, `getTiposDisponiveis()`.

- [ ] **Step 1: Escrever o teste que falha**

```php
<?php

namespace Tests\Feature\Seguranca;

use App\Models\EmailTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmailTemplatesTest extends TestCase
{
    use RefreshDatabase;

    public static function tiposNovos(): array
    {
        return [
            [EmailTemplate::TIPO_CONFIRMACAO_EMAIL],
            [EmailTemplate::TIPO_EMAIL_CONFIRMADO],
            [EmailTemplate::TIPO_CONTA_BLOQUEADA],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('tiposNovos')]
    public function test_tipo_novo_tem_padrao_e_aparece_na_listagem(string $tipo): void
    {
        $this->assertArrayHasKey($tipo, EmailTemplate::TEMPLATES_PADRAO);
        $this->assertArrayHasKey($tipo, EmailTemplate::getTiposDisponiveis());
        $this->assertArrayHasKey($tipo, EmailTemplate::VARIAVEIS);

        $template = EmailTemplate::obterTemplate($tipo);
        $this->assertNotEmpty($template->assunto);
        $this->assertNotEmpty($template->corpo);
    }

    public function test_nenhum_template_usa_a_cor_de_marca_antiga(): void
    {
        foreach (EmailTemplate::TEMPLATES_PADRAO as $tipo => $t) {
            $texto = $t['corpo'] . $t['assunto'] . ($t['rodape'] ?? '');
            $this->assertStringNotContainsString('#1e3a8a', $texto, "Template {$tipo} ainda usa o azul-marinho antigo");
        }
    }

    public function test_todo_gradiente_tem_cor_solida_de_fallback(): void
    {
        // Outlook desktop ignora linear-gradient. Sem background-color antes,
        // o fundo fica transparente e o texto branco some.
        foreach (EmailTemplate::TEMPLATES_PADRAO as $tipo => $t) {
            if (!str_contains($t['corpo'], 'linear-gradient')) {
                continue;
            }
            $this->assertStringContainsString(
                'background-color:#0A05A1',
                $t['corpo'],
                "Template {$tipo} usa gradiente sem cor sólida de fallback"
            );
        }
    }

    public function test_templates_nao_contem_aspas_simples(): void
    {
        // TEMPLATES_PADRAO sao strings PHP entre aspas simples.
        foreach (EmailTemplate::TEMPLATES_PADRAO as $tipo => $t) {
            $this->assertStringNotContainsString("'", $t['corpo'], "Template {$tipo} tem aspa simples no HTML");
        }
    }

    public function test_confirmacao_tem_botao_e_codigo(): void
    {
        $corpo = EmailTemplate::TEMPLATES_PADRAO[EmailTemplate::TIPO_CONFIRMACAO_EMAIL]['corpo'];
        $this->assertStringContainsString('{{URL_CONFIRMACAO}}', $corpo);
        $this->assertStringContainsString('{{CODIGO}}', $corpo);
    }
}
```

- [ ] **Step 2: Rodar para confirmar que falha**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/EmailTemplatesTest.php`
Expected: FAIL — constante `TIPO_CONFIRMACAO_EMAIL` não existe.

- [ ] **Step 3: Adicionar as constantes e entradas em `EmailTemplate`**

Adicionar junto às constantes existentes:

```php
const TIPO_CONFIRMACAO_EMAIL = 'confirmacao_email';
const TIPO_EMAIL_CONFIRMADO = 'email_confirmado';
const TIPO_CONTA_BLOQUEADA = 'conta_bloqueada';
```

Em `getTiposDisponiveis()`, adicionar:

```php
self::TIPO_CONFIRMACAO_EMAIL => 'Confirmação de e-mail (cadastro)',
self::TIPO_EMAIL_CONFIRMADO => 'E-mail confirmado',
self::TIPO_CONTA_BLOQUEADA => 'Conta bloqueada por tentativas de login',
```

Em `VARIAVEIS` e `TEMPLATES_PADRAO`, copiar **exatamente** os blocos de
`docs/superpowers/specs/2026-08-24-templates-email.md` (seções 1–3 e "Entradas em ...").
O HTML de cada `corpo` está lá completo — não reescrever, copiar literalmente.

- [ ] **Step 4: Migrar os 4 templates antigos para o azul**

Nos `TEMPLATES_PADRAO` já existentes (`usuario_criado`, `recuperacao_senha`, `parte_cadastrada`, `obrigacao_cadastrada`):

- Trocar `background: linear-gradient(135deg, #1e3a8a, #f97316)` e a variante `#1e3a8a 0%, #f97316 100%` por
  `background-color:#0A05A1; background-image:linear-gradient(135deg,#0A05A1 0%,#453efe 100%)`.
- Trocar `color: #1e3a8a` e `border-left: 4px solid #1e3a8a` por `#0A05A1`.
- **Não tocar** em `#dc2626` (alerta do template de recuperação de senha).

- [ ] **Step 5: Corrigir o header das views blade**

Em `resources/views/emails/template-dinamico.blade.php` e `resources/views/emails/usuario-criado.blade.php`, trocar o `<div>` do header por:

```html
<div style="background-color: #0A05A1; background-image: linear-gradient(135deg, #0A05A1 0%, #453efe 100%); color: white; padding: 30px; text-align: center;">
```

Em `usuario-criado.blade.php`, aplicar o mesmo par ao botão CTA e trocar `#1e3a8a` por `#0A05A1` nos textos/bordas. **Preservar** a caixa de aviso `#fff7ed`/`#f97316`/`#9a3412`.

- [ ] **Step 6: Rodar os testes**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/EmailTemplatesTest.php`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add backend/app/Models/EmailTemplate.php backend/resources/views/emails/ backend/tests/Feature/Seguranca/EmailTemplatesTest.php
git commit -m "feat: add verification/lockout email templates, migrate existing to brand blue"
```

---

### Task 4: Mailables

**Files:**
- Create: `backend/app/Mail/ConfirmacaoEmailMail.php`
- Create: `backend/app/Mail/EmailConfirmadoMail.php`
- Create: `backend/app/Mail/ContaBloqueadaMail.php`
- Test: `backend/tests/Feature/Seguranca/MailablesTest.php`

**Interfaces:**
- Produces:
  - `new ConfirmacaoEmailMail(string $nomeUsuario, string $email, string $urlConfirmacao, string $codigo, int $horasExpiracao, string $nomeSistema, ?string $nomeEmpresa = null)`
  - `new EmailConfirmadoMail(string $nomeUsuario, string $email, string $urlSistema, ?string $nomeEmpresa = null)`
  - `new ContaBloqueadaMail(string $nomeUsuario, string $email, string $ip, string $dataHora, int $minutosBloqueio, int $tentativas, string $urlRecuperarSenha, ?string $nomeEmpresa = null)`

**Regra de escaping:** escapar com `htmlspecialchars(..., ENT_QUOTES)` só valores controlados pelo usuário que aparecem no **corpo** (`nomeUsuario`, `email`, `ip`). **Não** escapar `nomeEmpresa` — ela aparece no assunto, onde entidades HTML apareceriam literalmente para o destinatário.

- [ ] **Step 1: Escrever o teste que falha**

```php
<?php

namespace Tests\Feature\Seguranca;

use App\Mail\ConfirmacaoEmailMail;
use App\Mail\ContaBloqueadaMail;
use App\Mail\EmailConfirmadoMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MailablesTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmacao_renderiza_link_e_codigo(): void
    {
        $mail = new ConfirmacaoEmailMail(
            'Ana', 'ana@exemplo.com', 'https://app.test/verificar-email?token=abc',
            '123456', 24, 'NoJurídico', 'Escritório Teste'
        );

        $html = $mail->render();

        $this->assertStringContainsString('https://app.test/verificar-email?token=abc', $html);
        $this->assertStringContainsString('123456', $html);
        $this->assertStringContainsString('Ana', $html);
    }

    public function test_confirmacao_escapa_nome_do_usuario(): void
    {
        $mail = new ConfirmacaoEmailMail(
            '<script>x</script>', 'a@b.com', 'https://app.test/v', '000000', 24, 'NoJurídico'
        );

        $this->assertStringNotContainsString('<script>x</script>', $mail->render());
    }

    public function test_email_confirmado_renderiza(): void
    {
        $mail = new EmailConfirmadoMail('Ana', 'ana@exemplo.com', 'https://app.test');
        $this->assertStringContainsString('https://app.test', $mail->render());
    }

    public function test_conta_bloqueada_mostra_ip_e_prazo(): void
    {
        $mail = new ContaBloqueadaMail(
            'Ana', 'ana@exemplo.com', '203.0.113.9', '24/08/2026 21:30',
            15, 5, 'https://app.test/login'
        );

        $html = $mail->render();

        $this->assertStringContainsString('203.0.113.9', $html);
        $this->assertStringContainsString('15', $html);
    }
}
```

- [ ] **Step 2: Rodar para confirmar que falha**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/MailablesTest.php`
Expected: FAIL — classe não encontrada.

- [ ] **Step 3: Implementar `ConfirmacaoEmailMail`**

```php
<?php

namespace App\Mail;

use App\Models\EmailTemplate;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ConfirmacaoEmailMail extends Mailable
{
    use Queueable, SerializesModels;

    private string $assuntoProcessado;
    private string $corpoProcessado;
    private string $rodapeProcessado;

    public function __construct(
        public string $nomeUsuario,
        public string $email,
        public string $urlConfirmacao,
        public string $codigo,
        public int $horasExpiracao,
        public string $nomeSistema,
        public ?string $nomeEmpresa = null,
    ) {
        $this->nomeEmpresa = $nomeEmpresa ?: 'NoJurídico';
        $this->processarTemplate();
    }

    private function processarTemplate(): void
    {
        $processado = EmailTemplate::obterTemplate(EmailTemplate::TIPO_CONFIRMACAO_EMAIL)
            ->substituirVariaveis([
                '{{NOME_USUARIO}}' => htmlspecialchars($this->nomeUsuario, ENT_QUOTES),
                '{{EMAIL}}' => htmlspecialchars($this->email, ENT_QUOTES),
                '{{URL_CONFIRMACAO}}' => $this->urlConfirmacao,
                '{{CODIGO}}' => $this->codigo,
                '{{HORAS_EXPIRACAO}}' => (string) $this->horasExpiracao,
                '{{NOME_SISTEMA}}' => $this->nomeSistema,
                '{{NOME_EMPRESA}}' => $this->nomeEmpresa,
            ]);

        $this->assuntoProcessado = $processado['assunto'];
        $this->corpoProcessado = $processado['corpo'];
        $this->rodapeProcessado = $processado['rodape'];
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->assuntoProcessado);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.template-dinamico', with: [
            'assunto' => $this->assuntoProcessado,
            'corpo' => $this->corpoProcessado,
            'rodape' => $this->rodapeProcessado,
            'nomeEmpresa' => $this->nomeEmpresa,
        ]);
    }
}
```

- [ ] **Step 4: Implementar `EmailConfirmadoMail`**

Mesma estrutura, com `EmailTemplate::TIPO_EMAIL_CONFIRMADO` e as variáveis:

```php
'{{NOME_USUARIO}}' => htmlspecialchars($this->nomeUsuario, ENT_QUOTES),
'{{EMAIL}}' => htmlspecialchars($this->email, ENT_QUOTES),
'{{URL_SISTEMA}}' => $this->urlSistema,
'{{NOME_EMPRESA}}' => $this->nomeEmpresa,
```

Assinatura: `__construct(public string $nomeUsuario, public string $email, public string $urlSistema, public ?string $nomeEmpresa = null)`.

- [ ] **Step 5: Implementar `ContaBloqueadaMail`**

Mesma estrutura, com `EmailTemplate::TIPO_CONTA_BLOQUEADA` e as variáveis:

```php
'{{NOME_USUARIO}}' => htmlspecialchars($this->nomeUsuario, ENT_QUOTES),
'{{EMAIL}}' => htmlspecialchars($this->email, ENT_QUOTES),
'{{IP}}' => htmlspecialchars($this->ip, ENT_QUOTES),
'{{DATA_HORA}}' => $this->dataHora,
'{{MINUTOS_BLOQUEIO}}' => (string) $this->minutosBloqueio,
'{{TENTATIVAS}}' => (string) $this->tentativas,
'{{URL_RECUPERAR_SENHA}}' => $this->urlRecuperarSenha,
'{{NOME_EMPRESA}}' => $this->nomeEmpresa,
```

Assinatura: `__construct(public string $nomeUsuario, public string $email, public string $ip, public string $dataHora, public int $minutosBloqueio, public int $tentativas, public string $urlRecuperarSenha, public ?string $nomeEmpresa = null)`.

- [ ] **Step 6: Rodar os testes**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/MailablesTest.php`
Expected: PASS (4 testes).

- [ ] **Step 7: Commit**

```bash
git add backend/app/Mail backend/tests/Feature/Seguranca/MailablesTest.php
git commit -m "feat: mailables for email verification and account lockout"
```

---

### Task 5: `EmailVerificacaoService`

**Files:**
- Create: `backend/app/Services/EmailVerificacaoService.php`
- Test: `backend/tests/Feature/Seguranca/EmailVerificacaoServiceTest.php`

**Interfaces:**
- Consumes: `EmailVerificacao` (Task 1), `ConfirmacaoEmailMail` / `EmailConfirmadoMail` (Task 4).
- Produces:
  - `EmailVerificacaoService::HORAS_EXPIRACAO` (int, 24)
  - `EmailVerificacaoService::MAX_TENTATIVAS_CODIGO` (int, 5)
  - `gerar(User $user): array{token: string, codigo: string}`
  - `enviar(User $user): bool`
  - `confirmarPorToken(string $token): ?User`
  - `confirmarPorCodigo(User $user, string $codigo): bool`

- [ ] **Step 1: Escrever o teste que falha**

```php
<?php

namespace Tests\Feature\Seguranca;

use App\Models\EmailVerificacao;
use App\Models\User;
use App\Services\EmailVerificacaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmailVerificacaoServiceTest extends TestCase
{
    use RefreshDatabase;

    private function usuarioNaoVerificado(): User
    {
        return User::factory()->create(['email_verified_at' => null]);
    }

    public function test_gerar_cria_uma_unica_linha_com_token_e_codigo(): void
    {
        $user = $this->usuarioNaoVerificado();

        $primeiro = EmailVerificacaoService::gerar($user);
        $segundo = EmailVerificacaoService::gerar($user);

        $this->assertSame(1, EmailVerificacao::where('user_id', $user->id)->count());
        $this->assertNotSame($primeiro['token'], $segundo['token']);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $segundo['codigo']);
    }

    public function test_token_e_guardado_hasheado(): void
    {
        $user = $this->usuarioNaoVerificado();
        $dados = EmailVerificacaoService::gerar($user);

        $linha = EmailVerificacao::where('user_id', $user->id)->firstOrFail();

        $this->assertNotSame($dados['token'], $linha->token);
        $this->assertSame(hash('sha256', $dados['token']), $linha->token);
    }

    public function test_confirmar_por_token_marca_email_verificado(): void
    {
        $user = $this->usuarioNaoVerificado();
        $dados = EmailVerificacaoService::gerar($user);

        $confirmado = EmailVerificacaoService::confirmarPorToken($dados['token']);

        $this->assertNotNull($confirmado);
        $this->assertNotNull($confirmado->fresh()->email_verified_at);
        $this->assertSame(0, EmailVerificacao::where('user_id', $user->id)->count());
    }

    public function test_token_expirado_nao_confirma(): void
    {
        $user = $this->usuarioNaoVerificado();
        $dados = EmailVerificacaoService::gerar($user);

        EmailVerificacao::where('user_id', $user->id)->update(['expira_em' => now()->subMinute()]);

        $this->assertNull(EmailVerificacaoService::confirmarPorToken($dados['token']));
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_token_invalido_nao_confirma(): void
    {
        $this->assertNull(EmailVerificacaoService::confirmarPorToken('token-que-nao-existe'));
    }

    public function test_codigo_correto_confirma(): void
    {
        $user = $this->usuarioNaoVerificado();
        $dados = EmailVerificacaoService::gerar($user);

        $this->assertTrue(EmailVerificacaoService::confirmarPorCodigo($user, $dados['codigo']));
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_codigo_errado_incrementa_tentativas_e_invalida_no_limite(): void
    {
        $user = $this->usuarioNaoVerificado();
        EmailVerificacaoService::gerar($user);

        for ($i = 0; $i < EmailVerificacaoService::MAX_TENTATIVAS_CODIGO; $i++) {
            $this->assertFalse(EmailVerificacaoService::confirmarPorCodigo($user, '000000'));
        }

        $this->assertSame(0, EmailVerificacao::where('user_id', $user->id)->count());
        $this->assertNull($user->fresh()->email_verified_at);
    }
}
```

Nota: o código gerado deve evitar `000000` para o teste acima nunca colidir por acaso — gerar no intervalo `100000`–`999999`.

- [ ] **Step 2: Rodar para confirmar que falha**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/EmailVerificacaoServiceTest.php`
Expected: FAIL — classe não encontrada.

- [ ] **Step 3: Implementar o serviço**

```php
<?php

namespace App\Services;

use App\Mail\ConfirmacaoEmailMail;
use App\Mail\EmailConfirmadoMail;
use App\Models\ConfiguracaoSaas;
use App\Models\EmailVerificacao;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class EmailVerificacaoService
{
    public const HORAS_EXPIRACAO = 24;
    public const MAX_TENTATIVAS_CODIGO = 5;

    /**
     * @return array{token: string, codigo: string}
     */
    public static function gerar(User $user): array
    {
        EmailVerificacao::where('user_id', $user->id)->delete();

        $token = Str::random(64);
        $codigo = (string) random_int(100000, 999999);

        EmailVerificacao::create([
            'user_id' => $user->id,
            // Guarda so o hash: quem ler o banco nao consegue confirmar contas.
            'token' => hash('sha256', $token),
            'codigo' => Hash::make($codigo),
            'expira_em' => now()->addHours(self::HORAS_EXPIRACAO),
            'tentativas' => 0,
        ]);

        return ['token' => $token, 'codigo' => $codigo];
    }

    public static function enviar(User $user): bool
    {
        $dados = self::gerar($user);

        if (!MailConfigService::configurar()) {
            Log::warning('Verificacao de e-mail nao enviada: SMTP nao configurado.', ['user_id' => $user->id]);

            return false;
        }

        $config = ConfiguracaoSaas::getConfig();
        $nomeSistema = $config?->nome_sistema ?? 'NoJurídico';

        try {
            Mail::to($user->email)->send(new ConfirmacaoEmailMail(
                $user->name,
                $user->email,
                self::urlConfirmacao($dados['token']),
                $dados['codigo'],
                self::HORAS_EXPIRACAO,
                $nomeSistema,
                $nomeSistema,
            ));

            return true;
        } catch (\Throwable $e) {
            Log::error('Falha ao enviar verificacao de e-mail: ' . $e->getMessage(), ['user_id' => $user->id]);

            return false;
        }
    }

    public static function confirmarPorToken(string $token): ?User
    {
        $linha = EmailVerificacao::where('token', hash('sha256', $token))->first();

        if (!$linha || $linha->expirou()) {
            return null;
        }

        $user = $linha->user;
        if (!$user) {
            return null;
        }

        self::marcarVerificado($user);
        $linha->delete();

        return $user;
    }

    public static function confirmarPorCodigo(User $user, string $codigo): bool
    {
        $linha = EmailVerificacao::where('user_id', $user->id)->first();

        if (!$linha || $linha->expirou()) {
            return false;
        }

        if (!Hash::check($codigo, $linha->codigo)) {
            $linha->increment('tentativas');

            if ($linha->fresh()->tentativas >= self::MAX_TENTATIVAS_CODIGO) {
                // Queima o codigo: forca reenvio em vez de deixar continuar
                // tentando ate acertar 6 digitos.
                $linha->delete();
            }

            return false;
        }

        self::marcarVerificado($user);
        $linha->delete();

        return true;
    }

    private static function marcarVerificado(User $user): void
    {
        $user->forceFill(['email_verified_at' => now()])->save();

        try {
            if (MailConfigService::configurar()) {
                $config = ConfiguracaoSaas::getConfig();
                Mail::to($user->email)->send(new EmailConfirmadoMail(
                    $user->name,
                    $user->email,
                    self::urlFrontend(),
                    $config?->nome_sistema ?? 'NoJurídico',
                ));
            }
        } catch (\Throwable $e) {
            // Confirmacao ja aconteceu; falhar o aviso nao pode desfazer isso.
            Log::warning('Falha ao enviar aviso de e-mail confirmado: ' . $e->getMessage());
        }
    }

    public static function urlConfirmacao(string $token): string
    {
        return self::urlFrontend() . '/verificar-email?token=' . urlencode($token);
    }

    private static function urlFrontend(): string
    {
        return rtrim(config('app.frontend_url', config('app.url')), '/');
    }
}
```

- [ ] **Step 4: Rodar os testes**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/EmailVerificacaoServiceTest.php`
Expected: PASS (7 testes).

- [ ] **Step 5: Commit**

```bash
git add backend/app/Services/EmailVerificacaoService.php backend/tests/Feature/Seguranca/EmailVerificacaoServiceTest.php
git commit -m "feat: email verification service with hashed token and 6-digit code"
```

---

### Task 6: `LoginThrottleService`

**Files:**
- Create: `backend/app/Services/LoginThrottleService.php`
- Test: `backend/tests/Feature/Seguranca/LoginThrottleServiceTest.php`

**Interfaces:**
- Consumes: colunas de Task 1, `ContaBloqueadaMail` (Task 4).
- Produces:
  - `LoginThrottleService::LIMITE_CURTO` (5), `::LIMITE_LONGO` (10), `::MINUTOS_CURTO` (15), `::MINUTOS_LONGO` (60)
  - `minutosRestantes(User $user): ?int`
  - `registrarFalha(User $user, Request $request): void`
  - `limpar(User $user): void`

- [ ] **Step 1: Escrever o teste que falha**

```php
<?php

namespace Tests\Feature\Seguranca;

use App\Models\User;
use App\Services\LoginThrottleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class LoginThrottleServiceTest extends TestCase
{
    use RefreshDatabase;

    private function req(): Request
    {
        return Request::create('/api/login', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.7']);
    }

    private function falhar(User $user, int $vezes): void
    {
        for ($i = 0; $i < $vezes; $i++) {
            LoginThrottleService::registrarFalha($user, $this->req());
        }
    }

    public function test_nao_bloqueia_antes_do_limite(): void
    {
        $user = User::factory()->create();
        $this->falhar($user, LoginThrottleService::LIMITE_CURTO - 1);

        $this->assertNull(LoginThrottleService::minutosRestantes($user->fresh()));
    }

    public function test_bloqueia_por_15_minutos_no_quinto_erro(): void
    {
        $user = User::factory()->create();
        $this->falhar($user, LoginThrottleService::LIMITE_CURTO);

        $restante = LoginThrottleService::minutosRestantes($user->fresh());

        $this->assertNotNull($restante);
        $this->assertLessThanOrEqual(LoginThrottleService::MINUTOS_CURTO, $restante);
        $this->assertGreaterThan(0, $restante);
    }

    public function test_escala_para_uma_hora_no_decimo_erro(): void
    {
        $user = User::factory()->create();
        $this->falhar($user, LoginThrottleService::LIMITE_LONGO);

        $restante = LoginThrottleService::minutosRestantes($user->fresh());

        $this->assertGreaterThan(LoginThrottleService::MINUTOS_CURTO, $restante);
        $this->assertLessThanOrEqual(LoginThrottleService::MINUTOS_LONGO, $restante);
    }

    public function test_limpar_zera_o_bloqueio(): void
    {
        $user = User::factory()->create();
        $this->falhar($user, LoginThrottleService::LIMITE_LONGO);

        LoginThrottleService::limpar($user);
        $user->refresh();

        $this->assertNull(LoginThrottleService::minutosRestantes($user));
        $this->assertSame(0, $user->tentativas_login_falhas);
        $this->assertNull($user->bloqueado_ate);
    }

    public function test_bloqueio_expirado_deixa_de_valer(): void
    {
        $user = User::factory()->create();
        $this->falhar($user, LoginThrottleService::LIMITE_CURTO);

        $user->forceFill(['bloqueado_ate' => now()->subMinute()])->save();

        $this->assertNull(LoginThrottleService::minutosRestantes($user->fresh()));
    }

    public function test_contador_reinicia_apos_24h_sem_falha(): void
    {
        $user = User::factory()->create();
        $this->falhar($user, 4);

        $user->forceFill(['ultima_tentativa_falha' => now()->subHours(25)])->save();
        LoginThrottleService::registrarFalha($user, $this->req());

        // A falha antiga caducou, entao esta conta como a primeira.
        $this->assertSame(1, $user->fresh()->tentativas_login_falhas);
        $this->assertNull(LoginThrottleService::minutosRestantes($user->fresh()));
    }
}
```

- [ ] **Step 2: Rodar para confirmar que falha**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/LoginThrottleServiceTest.php`
Expected: FAIL — classe não encontrada.

- [ ] **Step 3: Implementar o serviço**

```php
<?php

namespace App\Services;

use App\Mail\ContaBloqueadaMail;
use App\Models\ActivityLog;
use App\Models\ConfiguracaoSaas;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class LoginThrottleService
{
    public const LIMITE_CURTO = 5;
    public const LIMITE_LONGO = 10;
    public const MINUTOS_CURTO = 15;
    public const MINUTOS_LONGO = 60;

    /** Falhas mais antigas que isso nao contam mais. */
    private const HORAS_JANELA = 24;

    public static function minutosRestantes(User $user): ?int
    {
        if (!$user->bloqueado_ate || $user->bloqueado_ate->isPast()) {
            return null;
        }

        return max(1, (int) ceil(now()->diffInSeconds($user->bloqueado_ate) / 60));
    }

    public static function registrarFalha(User $user, Request $request): void
    {
        $expirou = $user->ultima_tentativa_falha
            && $user->ultima_tentativa_falha->lt(now()->subHours(self::HORAS_JANELA));

        $tentativas = $expirou ? 1 : $user->tentativas_login_falhas + 1;

        $minutos = null;
        if ($tentativas >= self::LIMITE_LONGO) {
            $minutos = self::MINUTOS_LONGO;
        } elseif ($tentativas >= self::LIMITE_CURTO) {
            $minutos = self::MINUTOS_CURTO;
        }

        $user->forceFill([
            'tentativas_login_falhas' => $tentativas,
            'ultima_tentativa_falha' => now(),
            'bloqueado_ate' => $minutos ? now()->addMinutes($minutos) : $user->bloqueado_ate,
        ])->save();

        if ($minutos !== null) {
            self::registrarBloqueio($user, $request, $tentativas, $minutos);
        }
    }

    public static function limpar(User $user): void
    {
        $user->forceFill([
            'tentativas_login_falhas' => 0,
            'bloqueado_ate' => null,
            'ultima_tentativa_falha' => null,
        ])->save();
    }

    private static function registrarBloqueio(User $user, Request $request, int $tentativas, int $minutos): void
    {
        try {
            ActivityLog::create([
                'acao' => 'login_bloqueado',
                'entidade' => 'User',
                'entidade_id' => $user->id,
                'user_id' => $user->id,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'descricao' => "Conta bloqueada por {$minutos} minutos apos {$tentativas} tentativas de login invalidas.",
            ]);
        } catch (\Throwable $e) {
            Log::warning('Falha ao registrar bloqueio em ActivityLog: ' . $e->getMessage());
        }

        try {
            if (!MailConfigService::configurar()) {
                return;
            }

            $config = ConfiguracaoSaas::getConfig();
            $urlLogin = rtrim(config('app.frontend_url', config('app.url')), '/') . '/login';

            Mail::to($user->email)->send(new ContaBloqueadaMail(
                $user->name,
                $user->email,
                (string) $request->ip(),
                now()->format('d/m/Y H:i'),
                $minutos,
                $tentativas,
                $urlLogin,
                $config?->nome_sistema ?? 'NoJurídico',
            ));
        } catch (\Throwable $e) {
            Log::warning('Falha ao enviar aviso de conta bloqueada: ' . $e->getMessage());
        }
    }
}
```

- [ ] **Step 4: Rodar os testes**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/LoginThrottleServiceTest.php`
Expected: PASS (6 testes).

- [ ] **Step 5: Commit**

```bash
git add backend/app/Services/LoginThrottleService.php backend/tests/Feature/Seguranca/LoginThrottleServiceTest.php
git commit -m "feat: progressive login lockout service with audit log and alert email"
```

---

### Task 7: Integrar bloqueio no login e validação no cadastro

**Files:**
- Modify: `backend/app/Http/Controllers/Auth/AuthController.php`
- Test: `backend/tests/Feature/Seguranca/LoginBloqueioTest.php`
- Test: `backend/tests/Feature/Seguranca/CadastroVerificacaoTest.php`

**Interfaces:**
- Consumes: `LoginThrottleService` (Task 6), `EmailValidatorService` (Task 2), `EmailVerificacaoService` (Task 5).
- Produces: resposta de `/api/login` e `/api/me` passam a conter `user.email_verificado` (bool). `/api/cadastro` passa a devolver 422 com `errors.email` e, quando houver, `sugestao_email`.

- [ ] **Step 1: Escrever os testes que falham**

`LoginBloqueioTest.php`:

```php
<?php

namespace Tests\Feature\Seguranca;

use App\Models\User;
use App\Services\LoginThrottleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LoginBloqueioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Este teste mede o bloqueio POR CONTA. O throttle por IP (Task 8)
        // usa cache array, que persiste durante todo o processo do PHPUnit —
        // sem desligar aqui, os testes seguintes desta classe receberiam 429
        // por IP e passariam/falhariam pelo motivo errado.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    private function usuario(): User
    {
        return User::factory()->create([
            'email' => 'pessoa@exemplo.com',
            'password' => Hash::make('senha-correta'),
            'tipo' => 'empresa',
            'ativo' => true,
        ]);
    }

    private function tentarErrado(): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/login', [
            'email' => 'pessoa@exemplo.com',
            'password' => 'senha-errada',
        ]);
    }

    public function test_bloqueia_apos_cinco_tentativas(): void
    {
        $this->usuario();

        for ($i = 0; $i < LoginThrottleService::LIMITE_CURTO; $i++) {
            $this->tentarErrado();
        }

        $this->tentarErrado()->assertStatus(429);
    }

    public function test_login_correto_zera_o_contador(): void
    {
        $user = $this->usuario();
        $this->tentarErrado();
        $this->tentarErrado();

        $this->postJson('/api/login', [
            'email' => 'pessoa@exemplo.com',
            'password' => 'senha-correta',
        ])->assertOk();

        $this->assertSame(0, $user->fresh()->tentativas_login_falhas);
    }

    public function test_login_devolve_email_verificado(): void
    {
        $this->usuario();

        $this->postJson('/api/login', [
            'email' => 'pessoa@exemplo.com',
            'password' => 'senha-correta',
        ])->assertOk()->assertJsonPath('user.email_verificado', true);
    }

    public function test_conta_bloqueada_nao_entra_nem_com_senha_certa(): void
    {
        $user = $this->usuario();
        $user->forceFill(['bloqueado_ate' => now()->addMinutes(10)])->save();

        $this->postJson('/api/login', [
            'email' => 'pessoa@exemplo.com',
            'password' => 'senha-correta',
        ])->assertStatus(429);
    }
}
```

`CadastroVerificacaoTest.php`:

```php
<?php

namespace Tests\Feature\Seguranca;

use App\Models\EmailVerificacao;
use App\Models\User;
use App\Services\EmailValidatorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CadastroVerificacaoTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        EmailValidatorService::$resolvedorDns = null;
        parent::tearDown();
    }

    public function test_rejeita_email_com_dominio_inexistente(): void
    {
        EmailValidatorService::$resolvedorDns = fn () => false;

        $this->postJson('/api/cadastro', [
            'nome' => 'Ana',
            'email' => 'ana@dominio-inexistente-xyz.com',
            'senha' => 'senha123',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_rejeita_email_descartavel(): void
    {
        EmailValidatorService::$resolvedorDns = fn () => true;

        $this->postJson('/api/cadastro', [
            'nome' => 'Ana',
            'email' => 'ana@mailinator.com',
            'senha' => 'senha123',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_cadastro_valido_cria_usuario_nao_verificado_com_token(): void
    {
        EmailValidatorService::$resolvedorDns = fn () => true;

        $this->postJson('/api/cadastro', [
            'nome' => 'Ana',
            'email' => 'ana@gmail.com',
            'senha' => 'senha123',
        ])->assertStatus(201);

        $user = User::where('email', 'ana@gmail.com')->firstOrFail();

        $this->assertNull($user->email_verified_at);
        $this->assertSame(1, EmailVerificacao::where('user_id', $user->id)->count());
    }
}
```

- [ ] **Step 2: Rodar para confirmar que falham**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/LoginBloqueioTest.php tests/Feature/Seguranca/CadastroVerificacaoTest.php`
Expected: FAIL.

- [ ] **Step 3: Alterar `AuthController::login`**

No topo do método, **depois** de validar o request e **antes** de conferir a senha, buscar o usuário e checar bloqueio:

```php
$user = User::where('email', $request->email)->first();

if ($user) {
    $minutos = LoginThrottleService::minutosRestantes($user);
    if ($minutos !== null) {
        return response()->json([
            'message' => "Muitas tentativas de login. Tente novamente em {$minutos} minuto(s).",
            'codigo' => 'conta_bloqueada',
            'minutos_restantes' => $minutos,
        ], 429);
    }
}
```

Onde hoje o controller lança `ValidationException` por credencial inválida, chamar antes:

```php
if ($user) {
    LoginThrottleService::registrarFalha($user, $request);
}
```

No caminho de sucesso (logo após a senha ser aceita), chamar:

```php
LoginThrottleService::limpar($user);
```

Adicionar `email_verificado` ao payload de `user` devolvido (tanto em `login` quanto em `me`):

```php
'email_verificado' => $user->email_verified_at !== null,
```

Importar no topo: `use App\Services\LoginThrottleService;`

- [ ] **Step 4: Alterar `AuthController::cadastroEmpresa`**

Antes de criar o usuário, após a validação padrão:

```php
$checagem = EmailValidatorService::validar($request->email);

if (!$checagem['valido']) {
    return response()->json([
        'message' => $checagem['motivo'],
        'errors' => ['email' => [$checagem['motivo']]],
        'sugestao_email' => $checagem['sugestao'],
    ], 422);
}
```

Criar o usuário com `'email_verified_at' => null` explícito e, depois de criar, disparar o envio sem deixar falha derrubar o cadastro:

```php
try {
    EmailVerificacaoService::enviar($user);
} catch (\Throwable $e) {
    Log::warning('Cadastro criado mas verificacao nao enviada: ' . $e->getMessage());
}
```

Incluir `sugestao_email` (quando houver) também na resposta 201, para o frontend poder avisar.

Importar: `use App\Services\EmailValidatorService;` e `use App\Services\EmailVerificacaoService;`

- [ ] **Step 5: Rodar os testes**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/`
Expected: PASS (todos).

- [ ] **Step 6: Commit**

```bash
git add backend/app/Http/Controllers/Auth/AuthController.php backend/tests/Feature/Seguranca/
git commit -m "feat: enforce login lockout and validate email on signup"
```

---

### Task 8: Rate limiters por IP

**Files:**
- Modify: `backend/app/Providers/AppServiceProvider.php`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/Seguranca/RateLimitTest.php`

**Interfaces:**
- Produces: limiters nomeados `login`, `cadastro`, `recuperacao-senha`, `verificacao-email`.

- [ ] **Step 1: Escrever o teste que falha**

```php
<?php

namespace Tests\Feature\Seguranca;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Cache array persiste no processo do PHPUnit; sem limpar, contagens
        // de outros testes vazariam para dentro deste.
        \Illuminate\Support\Facades\Cache::flush();
    }

    public function test_limiters_estao_registrados(): void
    {
        foreach (['login', 'cadastro', 'recuperacao-senha', 'verificacao-email'] as $nome) {
            $this->assertNotNull(RateLimiter::limiter($nome), "Limiter {$nome} nao registrado");
        }
    }

    public function test_login_bloqueia_por_ip_apos_muitas_tentativas(): void
    {
        // 11 tentativas do mesmo IP com e-mails diferentes: o limite por conta
        // nao pega, so o limite por IP.
        for ($i = 0; $i < 11; $i++) {
            $resposta = $this->postJson('/api/login', [
                'email' => "pessoa{$i}@exemplo.com",
                'password' => 'x',
            ]);
        }

        $this->assertSame(429, $resposta->getStatusCode());
    }
}
```

- [ ] **Step 2: Rodar para confirmar que falha**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/RateLimitTest.php`
Expected: FAIL — limiter não registrado.

- [ ] **Step 3: Registrar os limiters**

Em `AppServiceProvider::boot()`:

```php
RateLimiter::for('login', fn (Request $request) => [
    Limit::perMinute(10)->by($request->ip()),
    Limit::perMinute(5)->by(strtolower((string) $request->input('email')) . '|' . $request->ip()),
]);

RateLimiter::for('cadastro', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));

RateLimiter::for('recuperacao-senha', fn (Request $request) => Limit::perMinute(3)->by($request->ip()));

RateLimiter::for('verificacao-email', fn (Request $request) => Limit::perMinutes(10, 5)
    ->by($request->user()?->id ?: $request->ip()));
```

Importar: `use Illuminate\Cache\RateLimiting\Limit;`, `use Illuminate\Http\Request;`, `use Illuminate\Support\Facades\RateLimiter;`

- [ ] **Step 4: Aplicar nas rotas**

Em `routes/api.php`:

```php
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/cadastro', [AuthController::class, 'cadastroEmpresa'])->middleware('throttle:cadastro');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:recuperacao-senha');
```

- [ ] **Step 5: Rodar os testes**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/RateLimitTest.php`
Expected: PASS.

- [ ] **Step 6: Rodar a suíte inteira** (o throttle pode afetar testes anteriores)

Run: `cd backend && ./vendor/bin/phpunit`
Expected: PASS. Se `LoginBloqueioTest` passar a estourar 429 por IP, adicionar
`$this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);` no `setUp()` daquele teste, já que ele mede o bloqueio por conta, não por IP.

- [ ] **Step 7: Commit**

```bash
git add backend/app/Providers/AppServiceProvider.php backend/routes/api.php backend/tests/Feature/Seguranca/RateLimitTest.php
git commit -m "feat: per-IP rate limiting on login, signup and password recovery"
```

---

### Task 9: Controller e rotas de verificação + middleware de ações críticas

**Files:**
- Create: `backend/app/Http/Controllers/Auth/EmailVerificacaoController.php`
- Create: `backend/app/Http/Middleware/EmailVerificadoMiddleware.php`
- Modify: `backend/bootstrap/app.php`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/Seguranca/EmailVerificacaoEndpointsTest.php`

**Interfaces:**
- Consumes: `EmailVerificacaoService` (Task 5).
- Produces: rotas `POST /api/email/verificacao/enviar`, `POST /api/email/verificacao/confirmar-codigo`, `GET /api/email/verificacao/confirmar/{token}`; alias de middleware `email.verificado`.

- [ ] **Step 1: Escrever o teste que falha**

```php
<?php

namespace Tests\Feature\Seguranca;

use App\Models\User;
use App\Services\EmailVerificacaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailVerificacaoEndpointsTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirma_por_token_publico(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        $dados = EmailVerificacaoService::gerar($user);

        $this->getJson('/api/email/verificacao/confirmar/' . $dados['token'])->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_token_invalido_devolve_422(): void
    {
        $this->getJson('/api/email/verificacao/confirmar/invalido')->assertStatus(422);
    }

    public function test_confirma_por_codigo_autenticado(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        $dados = EmailVerificacaoService::gerar($user);
        Sanctum::actingAs($user);

        $this->postJson('/api/email/verificacao/confirmar-codigo', ['codigo' => $dados['codigo']])
            ->assertOk()
            ->assertJsonPath('email_verificado', true);
    }

    public function test_codigo_errado_devolve_422(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        EmailVerificacaoService::gerar($user);
        Sanctum::actingAs($user);

        $this->postJson('/api/email/verificacao/confirmar-codigo', ['codigo' => '000001'])
            ->assertStatus(422);
    }

    public function test_confirmar_codigo_exige_autenticacao(): void
    {
        $this->postJson('/api/email/verificacao/confirmar-codigo', ['codigo' => '123456'])
            ->assertStatus(401);
    }
}
```

- [ ] **Step 2: Rodar para confirmar que falha**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/EmailVerificacaoEndpointsTest.php`
Expected: FAIL — rota 404.

- [ ] **Step 3: Criar o controller**

```php
<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\EmailVerificacaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmailVerificacaoController extends Controller
{
    public function enviar(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->email_verified_at !== null) {
            return response()->json(['message' => 'Este e-mail já está confirmado.'], 200);
        }

        $enviado = EmailVerificacaoService::enviar($user);

        return response()->json([
            'message' => $enviado
                ? 'Enviamos um novo link de confirmação para o seu e-mail.'
                : 'Não foi possível enviar agora. Tente novamente em alguns minutos.',
        ], $enviado ? 200 : 503);
    }

    public function confirmarCodigo(Request $request): JsonResponse
    {
        $request->validate(['codigo' => ['required', 'string', 'size:6']]);

        $user = $request->user();

        if ($user->email_verified_at !== null) {
            return response()->json(['message' => 'E-mail já confirmado.', 'email_verificado' => true]);
        }

        if (!EmailVerificacaoService::confirmarPorCodigo($user, $request->codigo)) {
            return response()->json([
                'message' => 'Código inválido ou expirado. Solicite um novo envio.',
                'errors' => ['codigo' => ['Código inválido ou expirado.']],
            ], 422);
        }

        return response()->json(['message' => 'E-mail confirmado com sucesso.', 'email_verificado' => true]);
    }

    public function confirmarToken(string $token): JsonResponse
    {
        if (!EmailVerificacaoService::confirmarPorToken($token)) {
            return response()->json([
                'message' => 'Link inválido ou expirado. Solicite um novo e-mail de confirmação.',
            ], 422);
        }

        return response()->json(['message' => 'E-mail confirmado com sucesso.']);
    }
}
```

- [ ] **Step 4: Criar o middleware**

```php
<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EmailVerificadoMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->email_verified_at === null) {
            return response()->json([
                'message' => 'Confirme seu e-mail para liberar esta ação.',
                'codigo' => 'email_nao_verificado',
            ], 403);
        }

        return $next($request);
    }
}
```

Registrar o alias em `bootstrap/app.php`, junto de `admin`/`empresa`:

```php
'email.verificado' => \App\Http\Middleware\EmailVerificadoMiddleware::class,
```

- [ ] **Step 5: Registrar as rotas**

Em `routes/api.php`, na área pública:

```php
Route::get('/email/verificacao/confirmar/{token}', [\App\Http\Controllers\Auth\EmailVerificacaoController::class, 'confirmarToken'])
    ->middleware('throttle:verificacao-email');
```

Dentro do grupo `auth:sanctum` que já contém `/logout` e `/me`:

```php
Route::post('/email/verificacao/enviar', [\App\Http\Controllers\Auth\EmailVerificacaoController::class, 'enviar'])
    ->middleware('throttle:verificacao-email');
Route::post('/email/verificacao/confirmar-codigo', [\App\Http\Controllers\Auth\EmailVerificacaoController::class, 'confirmarCodigo'])
    ->middleware('throttle:verificacao-email');
```

- [ ] **Step 6: Rodar os testes**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/EmailVerificacaoEndpointsTest.php`
Expected: PASS (5 testes).

- [ ] **Step 7: Commit**

```bash
git add backend/app/Http/Controllers/Auth/EmailVerificacaoController.php backend/app/Http/Middleware/EmailVerificadoMiddleware.php backend/bootstrap/app.php backend/routes/api.php backend/tests/Feature/Seguranca/EmailVerificacaoEndpointsTest.php
git commit -m "feat: email verification endpoints and verified-email middleware"
```

---

### Task 10: Aplicar o middleware às ações críticas e auto-verificar os outros fluxos

**Files:**
- Modify: `backend/routes/api.php`
- Modify: `backend/app/Http/Controllers/Auth/GoogleAuthController.php`
- Modify: `backend/app/Http/Controllers/Admin/UserController.php`
- Modify: `backend/app/Http/Controllers/Empresa/UserEmpresaController.php`
- Test: `backend/tests/Feature/Seguranca/AcoesCriticasTest.php`

**Interfaces:**
- Consumes: alias `email.verificado` (Task 9).

- [ ] **Step 1: Escrever o teste que falha**

```php
<?php

namespace Tests\Feature\Seguranca;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AcoesCriticasTest extends TestCase
{
    use RefreshDatabase;

    public function test_usuario_nao_verificado_recebe_403_ao_convidar(): void
    {
        Sanctum::actingAs(User::factory()->create([
            'email_verified_at' => null,
            'tipo' => 'empresa',
        ]));

        $this->postJson('/api/empresa/usuarios', [
            'name' => 'Novo',
            'email' => 'novo@exemplo.com',
            'password' => 'senha123',
        ])->assertStatus(403)->assertJsonPath('codigo', 'email_nao_verificado');
    }

    public function test_usuario_verificado_passa_do_middleware(): void
    {
        Sanctum::actingAs(User::factory()->create([
            'email_verified_at' => now(),
            'tipo' => 'empresa',
        ]));

        // Passa do middleware; o status seguinte depende de permissao/empresa,
        // mas nao pode mais ser o 403 de e-mail nao verificado.
        $resposta = $this->postJson('/api/empresa/usuarios', [
            'name' => 'Novo',
            'email' => 'novo@exemplo.com',
            'password' => 'senha123',
        ]);

        $this->assertNotSame('email_nao_verificado', $resposta->json('codigo'));
    }
}
```

- [ ] **Step 2: Rodar para confirmar que falha**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/AcoesCriticasTest.php`
Expected: FAIL — não retorna 403.

- [ ] **Step 3: Aplicar o middleware**

Em `routes/api.php`, dentro do grupo `prefix('empresa')`:

**CORREÇÃO (verificada empiricamente durante a execução — a orientação original aqui estava errada):**
declarar a rota explícita de `usuarios` **DEPOIS** da linha
`Route::apiResource('usuarios', \App\Http\Controllers\Empresa\UserEmpresaController::class)->names('empresa.usuarios');`

`RouteCollection::addToCollections()` indexa por método+URI (`$this->routes[$method][$uri] = $route`),
então quando duas rotas têm método e URI **idênticos** (ambas `POST usuarios`), a **última**
registrada sobrescreve a anterior. Declarando antes, o middleware some silenciosamente do
`route:list` — falha silenciosa, que em segurança é o pior tipo.

A regra de "o primeiro vence" só vale para URIs **diferentes**, onde especificidade importa
(ex.: `documentos/stats` precisa vir antes de `documentos/{id}`). Não é o caso aqui.

Conferir sempre com `php artisan route:list --json` que o middleware realmente aparece na rota.

```php
Route::post('usuarios', [\App\Http\Controllers\Empresa\UserEmpresaController::class, 'store'])
    ->middleware('email.verificado')
    ->name('empresa.usuarios.store');
```

Adicionar `->middleware('email.verificado')` nas rotas já existentes:

- `documentos/{id}/enviar-ar` (GreenSign)
- `documentos/{id}/enviar-assinatura` (ClickSign)
- `documentos/enviar-assinatura-lote`
- `documentos/enviar-assinatura-multi`
- `partes/gerar-link`
- `partes/{id}/gerar-link`

- [ ] **Step 4: Auto-verificar os fluxos fora do escopo**

Em `GoogleAuthController::callback`, ao criar um usuário novo, incluir no array de criação:

```php
// Google ja validou a posse do endereco; nao faz sentido pedir de novo.
'email_verified_at' => now(),
```

Em `Admin\UserController::store` e `Empresa\UserEmpresaController::store`, incluir o mesmo campo na criação do usuário (a decisão do usuário foi exigir verificação apenas no autocadastro público).

- [ ] **Step 5: Rodar a suíte inteira**

Run: `cd backend && ./vendor/bin/phpunit`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add backend/routes/api.php backend/app/Http/Controllers backend/tests/Feature/Seguranca/AcoesCriticasTest.php
git commit -m "feat: gate outward-facing actions on verified email, auto-verify other signup paths"
```

---

### Task 11: Desbloqueio manual pelo admin

**Files:**
- Modify: `backend/app/Http/Controllers/Admin/UserController.php`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/Seguranca/AdminDesbloqueioTest.php`

**Interfaces:**
- Consumes: `LoginThrottleService::limpar()` (Task 6).
- Produces: `POST /api/admin/usuarios/{id}/desbloquear`.

- [ ] **Step 1: Escrever o teste que falha**

```php
<?php

namespace Tests\Feature\Seguranca;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminDesbloqueioTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_desbloqueia_conta(): void
    {
        Sanctum::actingAs(User::factory()->create(['tipo' => 'admin', 'ativo' => true]));

        $alvo = User::factory()->create([
            'bloqueado_ate' => now()->addHour(),
            'tentativas_login_falhas' => 12,
        ]);

        $this->postJson("/api/admin/usuarios/{$alvo->id}/desbloquear")->assertOk();

        $alvo->refresh();
        $this->assertNull($alvo->bloqueado_ate);
        $this->assertSame(0, $alvo->tentativas_login_falhas);
    }

    public function test_nao_admin_nao_desbloqueia(): void
    {
        Sanctum::actingAs(User::factory()->create(['tipo' => 'empresa', 'ativo' => true]));
        $alvo = User::factory()->create(['bloqueado_ate' => now()->addHour()]);

        $this->postJson("/api/admin/usuarios/{$alvo->id}/desbloquear")->assertForbidden();
    }
}
```

- [ ] **Step 2: Rodar para confirmar que falha**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/AdminDesbloqueioTest.php`
Expected: FAIL — rota 404.

- [ ] **Step 3: Adicionar o método**

Em `Admin\UserController`:

```php
public function desbloquear(int $id): JsonResponse
{
    $user = User::findOrFail($id);

    LoginThrottleService::limpar($user);

    ActivityLog::create([
        'acao' => 'login_desbloqueado',
        'entidade' => 'User',
        'entidade_id' => $user->id,
        'user_id' => auth()->id(),
        'ip_address' => request()->ip(),
        'user_agent' => request()->userAgent(),
        'descricao' => "Bloqueio de login removido manualmente para {$user->email}.",
    ]);

    return response()->json(['message' => 'Conta desbloqueada com sucesso.']);
}
```

Importar `use App\Services\LoginThrottleService;` e `use App\Models\ActivityLog;`.

- [ ] **Step 4: Registrar a rota**

No grupo `prefix('admin')` com middleware `['auth:sanctum','admin']`, **antes** do `apiResource('usuarios', ...)`:

```php
Route::post('usuarios/{id}/desbloquear', [UserController::class, 'desbloquear']);
```

- [ ] **Step 5: Rodar os testes**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Seguranca/AdminDesbloqueioTest.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add backend/app/Http/Controllers/Admin/UserController.php backend/routes/api.php backend/tests/Feature/Seguranca/AdminDesbloqueioTest.php
git commit -m "feat: admin endpoint to clear a login lockout"
```

---

### Task 12: Frontend — página de verificação

**Files:**
- Create: `frontend/src/VerificarEmailPage.tsx`
- Modify: `frontend/index.tsx`

**Interfaces:**
- Consumes: `GET /api/email/verificacao/confirmar/{token}`, `POST /api/email/verificacao/confirmar-codigo`, `POST /api/email/verificacao/enviar`.

- [ ] **Step 1: Criar a página**

Requisitos concretos:
- Lê `token` de `new URLSearchParams(window.location.search)`.
- Havendo token: chama `GET ${API_URL}/email/verificacao/confirmar/${token}` no `useEffect` e mostra três estados — carregando, sucesso (com botão "Ir para o sistema" → `/empresa`), erro (com botão "Reenviar e-mail").
- Não havendo token: mostra formulário de código de 6 dígitos (`inputMode="numeric"`, `maxLength={6}`) que chama `POST ${API_URL}/email/verificacao/confirmar-codigo` com header `Authorization: Bearer ${localStorage.getItem('empresa_token')}`.
- Botão "Reenviar" chama `POST ${API_URL}/email/verificacao/enviar` com o mesmo header; trata 429 mostrando "Aguarde alguns minutos antes de pedir outro e-mail."
- Envolver tudo em `<div className="ds min-h-screen bg-background">`; card com `bg-card border border-border rounded-2xl`; texto `text-foreground` / `text-muted-foreground`; destaque `text-primary`.
- Reaproveitar o cabeçalho com logo do `CadastroPage.tsx` (mesmo padrão de grid `grid-cols-[1fr_auto_1fr]`).
- `API_URL` deve seguir exatamente o mesmo padrão de derivação usado em `CadastroPage.tsx`.

- [ ] **Step 2: Registrar a rota**

Em `frontend/index.tsx`, adicionar **antes** do fallback da landing e depois das rotas de `/cadastro`:

```tsx
if (path.startsWith('/verificar-email')) {
    return <VerificarEmailPage />;
}
```

Com o import correspondente no topo.

- [ ] **Step 3: Build**

Run: `cd frontend && npm run build`
Expected: build sem erro, bundle CSS ~174 kB.

- [ ] **Step 4: Commit**

```bash
git add frontend/src/VerificarEmailPage.tsx frontend/index.tsx
git commit -m "feat: email verification page"
```

---

### Task 13: Frontend — banner, cadastro e login

**Files:**
- Create: `frontend/src/Empresa/components/EmailVerificacaoBanner.tsx`
- Modify: `frontend/src/Empresa/components/EmpresaLayout.tsx`
- Modify: `frontend/src/CadastroPage.tsx`
- Modify: `frontend/src/UnifiedLoginPage.tsx`

- [ ] **Step 1: Criar o banner**

- Lê `empresa_user` do `localStorage`; se `email_verificado !== false`, não renderiza nada.
- Dispensável por sessão via `sessionStorage` (`nj_banner_email_dispensado`).
- Texto: "Confirme seu e-mail para liberar o envio de documentos e convites."
- Dois botões: "Inserir código" (abre modal com input de 6 dígitos, mesma chamada da Task 12) e "Reenviar e-mail".
- Estilo: `bg-warning/10 border border-warning/30 text-foreground rounded-xl`, ícone de alerta.
- Ao confirmar com sucesso, atualiza `empresa_user` no `localStorage` com `email_verificado: true` e some.

- [ ] **Step 2: Montar no layout**

Em `EmpresaLayout.tsx`, renderizar `<EmailVerificacaoBanner />` no topo da área de conteúdo, acima do `children`.

- [ ] **Step 3: Tratar validação no cadastro**

Em `CadastroPage.tsx`, no `handleSubmit`, quando a resposta não for ok:
- Já existe o tratamento de `data.errors`; manter.
- Adicionar: se `data.sugestao_email` existir, guardar em estado e renderizar abaixo do campo um botão discreto — "Quis dizer **{sugestao}**?" — que ao ser clicado preenche `email` com a sugestão e limpa o erro.

- [ ] **Step 4: Tratar bloqueio no login**

Em `UnifiedLoginPage.tsx`, no `handleSubmit`, quando `response.status === 429`:
- Mostrar `data.message` no `Alert variant="destructive"` já existente.
- Não é preciso tratamento especial além de garantir que `data.message` seja exibida (o código atual já faz `data.message || ...`, então basta confirmar que 429 cai nesse caminho e não no genérico).

- [ ] **Step 5: Build**

Run: `cd frontend && npm run build`
Expected: build sem erro.

- [ ] **Step 6: Commit**

```bash
git add frontend/src
git commit -m "feat: unverified-email banner, signup typo suggestion, lockout message"
```

---

### Task 14: Verificação em staging

**Files:** nenhum (procedimento).

- [ ] **Step 1: Rodar a suíte inteira**

Run: `cd backend && ./vendor/bin/phpunit`
Expected: PASS, sem testes pulados.

- [ ] **Step 2: Sincronizar backend e frontend para staging**

Seguir o procedimento já usado nesta sessão: `rsync` de `backend/app`, `backend/routes`, `backend/database/migrations`, `backend/resources/views/emails` e `frontend/` para `/var/www/nojuridico-staging/`, depois `npm run build` no frontend de staging.

- [ ] **Step 3: Rodar as migrations em staging**

Run: `php artisan migrate --force` no backend de staging.
Conferir explicitamente o grandfathering (é o passo com maior risco em produção):

```sql
SELECT COUNT(*) FROM users WHERE email_verified_at IS NULL;
```

Expected: 0 usuários pré-existentes sem `email_verified_at`.

- [ ] **Step 4: Testar o fluxo ponta a ponta em staging**

- Cadastrar com domínio inexistente → erro claro.
- Cadastrar com `@gmial.com` → sugestão aparece.
- Cadastrar válido → e-mail chega com botão e código; conferir que o header do e-mail está azul e legível.
- Clicar no link → confirma. Repetir com outro cadastro usando o código de 6 dígitos.
- Errar a senha 5× → bloqueio com mensagem de tempo; conferir e-mail de alerta e o registro em Activity Logs.
- Desbloquear pelo admin.

- [ ] **Step 5: Só então produção**

Backup de banco antes (`mysqldump`), aplicar arquivos, `php artisan migrate --force`, build do frontend, e verificar o site logo em seguida. Não commitar nem dar push no repositório de produção — a instrução vigente do usuário é substituir arquivos apenas.

---

## Notas de execução

- A ordem das tasks é a ordem de dependência. Tasks 2, 3 e 6 são independentes entre si e podem ser paralelizadas; 4 depende de 3; 5 depende de 1 e 4; 7 depende de 2, 5 e 6.
- O bug pré-existente do `Empresa\EmailTemplateController` (coluna `empresa_id` inexistente) está **fora do escopo** deste plano. Reportar ao usuário ao final, não corrigir por conta própria.
- Linhas já persistidas na tabela `email_templates` em produção continuam com o laranja antigo, pois a migração altera apenas os padrões em código. Avisar o usuário de que ele pode restaurar o padrão pela tela do admin em `/admin/email-templates`.
