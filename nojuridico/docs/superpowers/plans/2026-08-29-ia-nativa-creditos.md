# IA nativa com medição e créditos — plano de implementação

> **Para quem executa:** use `superpowers:subagent-driven-development` (recomendado) ou
> `superpowers:executing-plans`. Os passos usam `- [ ]` para marcação.

**Objetivo:** medir o consumo de IA por usuário, cobrar em créditos por ação, bloquear ao
esgotar a cota e vender pacote avulso — mais o chat nativo, que hoje não existe para a
empresa.

**Arquitetura:** `AiService::gerarTexto()` passa a devolver texto **e** consumo. Um ledger
imutável (`ia_consumos`) guarda o que o provedor reportou. Um catálogo de créditos por ação
em `config/ia.php`. Saldo calculado sobre o ledger, no ciclo da assinatura. Verificação
antes da chamada e débito depois, num ponto único por onde as 9 ações passam.

**Stack:** Laravel 12, MySQL, PHPUnit, OpenAI Chat Completions, Stripe (`stripe/stripe-php`,
sem Cashier), React 19 + Vite.

**Spec:** `docs/superpowers/specs/2026-08-28-ia-nativa-creditos.md`

## Restrições globais

- **Testes em MySQL, não SQLite.** Ver `docs/superpowers/TESTING.md`.
- **Nunca `php artisan config:cache`.** Ver `docs/DEPLOY.md`. Esta entrega cria
  `config/ia.php` — todo acesso é por `config('ia.…')`, **nunca** `env()` fora de
  `config/`.
- **Produção só com confirmação explícita do Hyago.**
- **As fases 1 e 2 podem ir para produção sozinhas.** Elas só medem. Isso é deliberado:
  ninguém sabe quanto as 6 empresas consomem hoje, e definir a cota sem um ciclo de dado
  real é chute. **Não ligar a Tarefa 4 antes de ter esse dado.**
- Nunca gravar `api_key` em log, resposta de API ou mensagem de erro.
- Mensagens ao usuário em **português**.
- Só o **responsável pela empresa** (owner) compra pacote avulso.

---

## Estrutura de arquivos

| Arquivo | Responsabilidade |
|---|---|
| `app/Services/Ia/RespostaIA.php` (novo) | O par texto + consumo |
| `app/Services/AiService.php` | Passa a devolver `RespostaIA` |
| `config/ia.php` (novo) | Créditos por ação, pacotes, preço do token |
| `database/migrations/…_create_ia_consumos_table.php` | O ledger |
| `database/migrations/…_add_creditos_ia_to_planos.php` | A cota |
| `app/Models/IaConsumo.php` (novo) | Model do ledger |
| `app/Services/Ia/IaCreditoService.php` (novo) | Saldo, ciclo, débito, catálogo |
| `app/Services/Ia/IaExecutor.php` (novo) | Verifica → chama → registra. Ponto único |
| `app/Http/Controllers/Empresa/AiController.php` | Passa a usar o executor |
| `app/Http/Controllers/Admin/AiController.php` | Idem |
| `app/Models/AiConfig.php` | `daPlataforma()` |
| `app/Services/Ia/PacoteCreditoService.php` (novo) | Stripe + webhook idempotente |
| `app/Http/Controllers/Empresa/IaChatController.php` (novo) | Chat |
| `app/Http/Controllers/Empresa/IaConsumoController.php` (novo) | Painel de consumo |

`AiService` já tem 300+ linhas com dois provedores, um deles morto. Não é hora de reescrevê-lo,
mas o que é novo vai para `app/Services/Ia/`, e não engorda o arquivo existente.

---

## Tarefa 1: `RespostaIA` — parar de jogar o consumo fora

**Não muda comportamento.** Move a informação que já chega para onde ela possa ser usada.

**Arquivos:**
- Criar: `backend/app/Services/Ia/RespostaIA.php`
- Modificar: `backend/app/Services/AiService.php` (`gerarTexto` ~50, `callOpenAI` ~248, `callOpenAIWithFile` ~281, `analisarDocumento` ~117), `Empresa\AiController` (linhas 98, 155, 213, 282), `Admin\AiController` (76, 153, 196, 236, 283)
- Testar: `backend/tests/Feature/Ia/RespostaIATest.php`

**Interfaces:**
- Produz:
  ```php
  final class RespostaIA {
      public function __construct(
          public readonly string $texto,
          public readonly int $tokensEntrada,
          public readonly int $tokensSaida,
          public readonly string $modelo,
          public readonly bool $medicaoDoProvedor,
      ) {}
      public function totalTokens(): int;
  }
  AiService::gerarTexto(string $prompt, ?string $systemPrompt = null): RespostaIA
  AiService::analisarDocumento(...): RespostaIA
  ```

- [ ] **Passo 1: Escrever o teste que falha**

`backend/tests/Feature/Ia/RespostaIATest.php`:

```php
<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Services\AiService;
use App\Services\Ia\RespostaIA;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RespostaIATest extends TestCase
{
    use RefreshDatabase;

    private function config(): AiConfig
    {
        return AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-teste', 'ativo' => true, 'max_tokens' => 4096,
            'temperature' => 0.7,
        ]);
    }

    public function test_gerar_texto_devolve_texto_e_consumo(): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'Contrato gerado.']]],
            'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 340, 'total_tokens' => 460],
            'model' => 'gpt-4o-2024-08-06',
        ])]);

        $r = (new AiService($this->config()))->gerarTexto('Gere um contrato', 'Você é jurídico');

        $this->assertInstanceOf(RespostaIA::class, $r);
        $this->assertSame('Contrato gerado.', $r->texto);
        $this->assertSame(120, $r->tokensEntrada);
        $this->assertSame(340, $r->tokensSaida);
        $this->assertSame(460, $r->totalTokens());
        $this->assertTrue($r->medicaoDoProvedor);
    }

    public function test_resposta_sem_usage_marca_medicao_estimada(): void
    {
        // Se o usage nao vier e gravarmos zero, a NoJuridico paga a OpenAI e
        // nao debita ninguem. Estimar e marcar e melhor que zero silencioso.
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'Resposta curta.']]],
        ])]);

        $r = (new AiService($this->config()))->gerarTexto('Oi');

        $this->assertFalse($r->medicaoDoProvedor);
        $this->assertGreaterThan(0, $r->totalTokens(), 'estimativa nunca pode ser zero');
    }

    public function test_erro_do_provedor_continua_lancando(): void
    {
        Http::fake(['*/chat/completions' => Http::response(['error' => 'nope'], 500)]);

        $this->expectException(\RuntimeException::class);
        (new AiService($this->config()))->gerarTexto('Oi');
    }

    public function test_o_modelo_usado_vem_na_resposta(): void
    {
        // Necessario para conciliar custo quando o modelo mudar.
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'x']]],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1],
            'model' => 'gpt-4o-mini',
        ])]);

        $this->assertSame('gpt-4o-mini', (new AiService($this->config()))->gerarTexto('Oi')->modelo);
    }
}
```

- [ ] **Passo 2: Rodar e confirmar que falha**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Ia/RespostaIATest.php
```

Esperado: FAIL — `RespostaIA` não existe e `gerarTexto` devolve string.

- [ ] **Passo 3: Criar a classe**

`backend/app/Services/Ia/RespostaIA.php`:

```php
<?php

namespace App\Services\Ia;

/**
 * O texto que a IA devolveu e o que ele custou.
 *
 * Antes, `gerarTexto()` devolvia so a string e o bloco `usage` — que a OpenAI
 * manda na mesma resposta — era descartado na linha do return. Todo o resto
 * desta entrega pende desta classe existir.
 */
final class RespostaIA
{
    public function __construct(
        public readonly string $texto,
        public readonly int $tokensEntrada,
        public readonly int $tokensSaida,
        public readonly string $modelo,
        /** false quando o provedor nao reportou uso e tivemos de estimar */
        public readonly bool $medicaoDoProvedor,
    ) {}

    public function totalTokens(): int
    {
        return $this->tokensEntrada + $this->tokensSaida;
    }
}
```

- [ ] **Passo 4: Mudar `callOpenAI`**

Em `backend/app/Services/AiService.php`, trocar o fim de `callOpenAI` (a partir de
`$data = $response->json();`) por:

```php
        $data = $response->json();
        $texto = $data['choices'][0]['message']['content'] ?? '';
        $usage = $data['usage'] ?? null;

        // Sem `usage`, estimar por tamanho de texto e marcar a linha. Em
        // portugues, ~4 caracteres por token e a aproximacao usual — grosseira,
        // mas honesta, e melhor que registrar zero.
        $temUso = isset($usage['prompt_tokens'], $usage['completion_tokens']);

        return new RespostaIA(
            texto: $texto,
            tokensEntrada: $temUso ? (int) $usage['prompt_tokens'] : (int) ceil(mb_strlen($prompt . $systemPrompt) / 4),
            tokensSaida: $temUso ? (int) $usage['completion_tokens'] : max(1, (int) ceil(mb_strlen($texto) / 4)),
            modelo: $data['model'] ?? $this->config->model,
            medicaoDoProvedor: $temUso,
        );
```

Trocar o tipo de retorno de `callOpenAI` e de `callOpenAIWithFile` para `RespostaIA`, e
importar a classe no topo. `gerarTexto` e `analisarDocumento` passam a declarar
`: RespostaIA` e a repassar o que o método interno devolveu.

`callGemini` e `callGeminiWithFile` são código morto (o construtor rejeita provider
diferente de `openai`). **Não mexer neles nesta tarefa** — mudar assinatura de código que
nunca executa só adiciona risco. Deixar um comentário apontando que estão inertes.

- [ ] **Passo 5: Atualizar os 9 chamadores**

Em `Empresa\AiController` linhas 98, 155, 213, 282 e `Admin\AiController` linhas 76, 153,
196, 236, 283, trocar

```php
$html = $aiService->gerarTexto($prompt, $systemPrompt);
```

por

```php
$html = $aiService->gerarTexto($prompt, $systemPrompt)->texto;
```

mantendo o nome da variável local de cada um (`$html`, `$texto`, `$resposta`).

- [ ] **Passo 6: Rodar e confirmar que passa**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Ia/RespostaIATest.php && ./vendor/bin/phpunit
```

Esperado: os 4 novos passam e a suíte inteira fica verde. Critério 20.

- [ ] **Passo 7: Commit**

```bash
git add backend/app/Services/Ia/RespostaIA.php backend/app/Services/AiService.php \
        backend/app/Http/Controllers/Empresa/AiController.php \
        backend/app/Http/Controllers/Admin/AiController.php \
        backend/tests/Feature/Ia/RespostaIATest.php
git commit -m "refactor(ia): gerarTexto devolve texto e consumo, em vez de descartar o usage"
```

---

## Tarefa 2: Ledger e catálogo

**Arquivos:**
- Criar: `backend/config/ia.php`, `backend/database/migrations/2026_08_29_120000_create_ia_consumos_table.php`, `backend/database/migrations/2026_08_29_120001_add_creditos_ia_to_planos.php`, `backend/app/Models/IaConsumo.php`, `backend/app/Services/Ia/IaCreditoService.php`
- Testar: `backend/tests/Feature/Ia/IaCreditoServiceTest.php`

**Interfaces:**
- Produz:
  ```php
  IaCreditoService::custoDaAcao(string $acao): int
  IaCreditoService::cicloAtual(int $empresaId): CarbonInterface   // data de inicio do ciclo
  IaCreditoService::cotaDoPlano(int $empresaId): ?int             // null = plano sem IA
  IaCreditoService::saldo(int $empresaId): int
  IaCreditoService::registrar(int $empresaId, ?int $userId, string $acao, RespostaIA $r): IaConsumo
  IaCreditoService::lancarCredito(int $empresaId, int $creditos, string $referencia): IaConsumo
  ```

- [ ] **Passo 1: Escrever o teste que falha**

`backend/tests/Feature/Ia/IaCreditoServiceTest.php`:

```php
<?php

namespace Tests\Feature\Ia;

use App\Models\Empresa;
use App\Models\IaConsumo;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Ia\IaCreditoService;
use App\Services\Ia\RespostaIA;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class IaCreditoServiceTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa IA', 'cnpj' => '90.000.000/0001-00',
            'email' => 'ia@exemplo.test', 'ativo' => true,
        ]);

        $this->user = User::factory()->create(['tipo' => 'empresa']);
        UserEmpresa::forceCreate([
            'user_id' => $this->user->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);

        $this->assinar(creditos: 100, inicio: now()->subMonths(3)->day(20));
    }

    private function assinar(?int $creditos, $inicio): void
    {
        $plano = Plano::create([
            'nome' => 'Plano IA', 'valor' => 200, 'duracao' => 30,
            'modulos' => ['contratos', 'ia'], 'creditos_ia_mensais' => $creditos,
        ]);

        DB::table('assinaturas')->insert([
            'plano_id' => $plano->id, 'empresa_id' => $this->empresa->id,
            'data_inicio' => $inicio->toDateString(), 'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true, 'valor_plano' => 200,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function resposta(int $entrada = 100, int $saida = 200): RespostaIA
    {
        return new RespostaIA('texto', $entrada, $saida, 'gpt-4o', true);
    }

    public function test_criterio_7_o_custo_vem_do_catalogo(): void
    {
        $this->assertSame(5, IaCreditoService::custoDaAcao('gerar_modelo'));
        $this->assertSame(1, IaCreditoService::custoDaAcao('chat'));
    }

    public function test_acao_desconhecida_custa_o_padrao_e_nao_explode(): void
    {
        // Acao nova sem entrada no catalogo nao pode derrubar a chamada nem sair
        // de graca: cobra o padrao e segue.
        $this->assertSame(config('ia.credito_padrao'), IaCreditoService::custoDaAcao('acao_que_nao_existe'));
    }

    public function test_criterio_6_o_ciclo_vira_no_aniversario_da_assinatura(): void
    {
        // Assinatura comecou dia 20. Quem assina dia 20 nao pode receber cota
        // cheia por 10 dias.
        $ciclo = IaCreditoService::cicloAtual($this->empresa->id);

        $this->assertSame(20, $ciclo->day);
        $this->assertTrue($ciclo->lessThanOrEqualTo(now()));
        $this->assertTrue($ciclo->copy()->addMonth()->greaterThan(now()));
    }

    public function test_criterio_1_registrar_grava_uma_linha_com_tudo(): void
    {
        $consumo = IaCreditoService::registrar(
            $this->empresa->id, $this->user->id, 'gerar_modelo', $this->resposta(120, 340)
        );

        $this->assertDatabaseHas('ia_consumos', [
            'id' => $consumo->id,
            'empresa_id' => $this->empresa->id,
            'user_id' => $this->user->id,
            'acao' => 'gerar_modelo',
            'tokens_entrada' => 120,
            'tokens_saida' => 340,
            'creditos' => 5,
            'modelo' => 'gpt-4o',
            'medicao' => 'provedor',
        ]);
    }

    public function test_criterio_3_medicao_estimada_fica_marcada(): void
    {
        $consumo = IaCreditoService::registrar(
            $this->empresa->id, $this->user->id, 'chat',
            new RespostaIA('x', 10, 20, 'gpt-4o', false)
        );

        $this->assertSame('estimada', $consumo->medicao);
    }

    public function test_criterio_5_o_saldo_e_a_cota_menos_o_ciclo(): void
    {
        IaCreditoService::registrar($this->empresa->id, $this->user->id, 'gerar_modelo', $this->resposta());
        IaCreditoService::registrar($this->empresa->id, $this->user->id, 'chat', $this->resposta());

        // 100 de cota - 5 - 1
        $this->assertSame(94, IaCreditoService::saldo($this->empresa->id));
    }

    public function test_consumo_de_ciclo_anterior_nao_conta_no_saldo(): void
    {
        $consumo = IaCreditoService::registrar($this->empresa->id, $this->user->id, 'gerar_modelo', $this->resposta());
        IaConsumo::whereKey($consumo->id)->update([
            'ciclo_inicio' => IaCreditoService::cicloAtual($this->empresa->id)->copy()->subMonth()->toDateString(),
        ]);

        $this->assertSame(100, IaCreditoService::saldo($this->empresa->id));
    }

    public function test_criterio_8_plano_sem_ia_tem_cota_nula(): void
    {
        DB::table('assinaturas')->where('empresa_id', $this->empresa->id)->delete();
        $this->assinar(creditos: null, inicio: now()->subMonth());

        $this->assertNull(IaCreditoService::cotaDoPlano($this->empresa->id));
    }

    public function test_credito_comprado_soma_no_saldo(): void
    {
        IaCreditoService::lancarCredito($this->empresa->id, 50, 'pi_teste_123');

        $this->assertSame(150, IaCreditoService::saldo($this->empresa->id));
    }

    public function test_criterio_7_alterar_o_catalogo_nao_reescreve_o_passado(): void
    {
        $consumo = IaCreditoService::registrar(
            $this->empresa->id, $this->user->id, 'gerar_modelo', $this->resposta()
        );
        $this->assertSame(5, $consumo->creditos);

        config(['ia.creditos_por_acao.gerar_modelo' => 99]);

        $this->assertSame(5, $consumo->fresh()->creditos);
    }
}
```

- [ ] **Passo 2: Rodar e confirmar que falha**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Ia/IaCreditoServiceTest.php
```

Esperado: FAIL — nada disso existe.

- [ ] **Passo 3: O catálogo**

`backend/config/ia.php`:

```php
<?php

return [
    /*
     * Quanto cada acao custa em creditos.
     *
     * Versionado em codigo, nao em banco: mudanca de preco e decisao de produto
     * que merece revisao e historico no git. O valor vigente e gravado no
     * ledger no momento do consumo, entao mexer aqui nao reescreve o passado.
     */
    'creditos_por_acao' => [
        'gerar_modelo' => 5,
        'avaliar' => 3,
        'sugerir_clausula' => 1,
        'melhorar' => 1,
        'sugerir_funcao_partes' => 1,
        'chat' => 1,
    ],

    // Acao sem entrada acima. Nao pode ser 0: acao nova sairia de graca.
    'credito_padrao' => 1,

    /*
     * Custo estimado para a NoJuridico, em centavos por milhao de tokens.
     * Serve para medir margem, nunca para cobrar do cliente — o cliente paga
     * creditos. Conferir contra a tabela de precos da OpenAI ao trocar de modelo.
     */
    'custo_centavos_por_milhao' => [
        'entrada' => 1250,
        'saida' => 5000,
    ],

    // Pacotes avulsos, comprados quando a cota acaba.
    'pacotes' => [
        'p50' => ['creditos' => 50, 'preco_centavos' => 4900, 'nome' => '50 créditos'],
        'p200' => ['creditos' => 200, 'preco_centavos' => 16900, 'nome' => '200 créditos'],
    ],
];
```

- [ ] **Passo 4: As migrations**

`backend/database/migrations/2026_08_29_120000_create_ia_consumos_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ia_consumos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            // nullOnDelete e nao cascade: o extrato que sustenta a fatura nao
            // pode sumir porque um usuario foi excluido (ver LGPD, 28/08).
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('acao', 50);
            $table->unsignedInteger('tokens_entrada')->default(0);
            $table->unsignedInteger('tokens_saida')->default(0);
            // Positivo debita, negativo credita (compra de pacote).
            $table->integer('creditos');
            $table->string('modelo', 100)->nullable();
            $table->unsignedInteger('custo_centavos')->default(0);
            $table->enum('medicao', ['provedor', 'estimada'])->default('provedor');
            $table->string('referencia', 191)->nullable();
            $table->date('ciclo_inicio');
            $table->timestamps();

            $table->index(['empresa_id', 'ciclo_inicio']);
            $table->index(['empresa_id', 'user_id', 'ciclo_inicio']);
            // Idempotencia do webhook do Stripe: a mesma cobranca nao credita duas vezes.
            $table->unique('referencia');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ia_consumos');
    }
};
```

`backend/database/migrations/2026_08_29_120001_add_creditos_ia_to_planos.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('planos', function (Blueprint $table) {
            // Nulo = plano sem IA. Sem backfill: definir cota agora seria chute,
            // e as fases 1-2 existem justamente para gerar o dado que embasa.
            $table->unsignedInteger('creditos_ia_mensais')->nullable()->after('limite_envelopes_greensign');
        });
    }

    public function down(): void
    {
        Schema::table('planos', function (Blueprint $table) {
            $table->dropColumn('creditos_ia_mensais');
        });
    }
};
```

Acrescentar `'creditos_ia_mensais'` ao `$fillable` de `app/Models/Plano.php` e ao
`in:`/validação de `Admin\PlanoController` (`store` e `update`):
`'creditos_ia_mensais' => 'nullable|integer|min:0'`, e ao array que grava.

- [ ] **Passo 5: Model e service**

`backend/app/Models/IaConsumo.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Linha do extrato de consumo de IA. Imutavel por contrato: nunca e atualizada
 * nem apagada pela aplicacao. E o que sustenta a fatura e a conversa com um
 * cliente que discorda do consumo.
 */
class IaConsumo extends Model
{
    protected $table = 'ia_consumos';

    protected $fillable = [
        'empresa_id', 'user_id', 'acao', 'tokens_entrada', 'tokens_saida',
        'creditos', 'modelo', 'custo_centavos', 'medicao', 'referencia', 'ciclo_inicio',
    ];

    protected $casts = ['ciclo_inicio' => 'date'];

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
```

`backend/app/Services/Ia/IaCreditoService.php`:

```php
<?php

namespace App\Services\Ia;

use App\Models\IaConsumo;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Creditos de IA: catalogo, ciclo, saldo e o lancamento no extrato.
 *
 * O saldo e calculado, nunca guardado. Um saldo materializado exige transacao
 * em todo consumo e diverge do extrato no primeiro bug; a soma sobre um indice
 * e barata e nunca mente.
 */
class IaCreditoService
{
    public static function custoDaAcao(string $acao): int
    {
        return (int) (config("ia.creditos_por_acao.{$acao}") ?? config('ia.credito_padrao', 1));
    }

    /**
     * Inicio do ciclo corrente: o aniversario mensal mais recente da data de
     * inicio da assinatura. Nao e o dia 1o — quem assina dia 20 nao pode
     * receber cota cheia por 10 dias.
     *
     * Sem assinatura, cai no mes-calendario: e o unico palpite honesto.
     */
    public static function cicloAtual(int $empresaId): CarbonInterface
    {
        $inicio = DB::table('assinaturas')
            ->where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->orderByDesc('data_inicio')
            ->value('data_inicio');

        if (!$inicio) {
            return now()->startOfMonth();
        }

        $inicio = Carbon::parse($inicio);
        $hoje = now();

        // Ancorar no dia da assinatura, no mes corrente. Se ainda nao chegou,
        // o ciclo comecou no mes passado.
        $dia = min($inicio->day, $hoje->daysInMonth);
        $candidato = $hoje->copy()->day($dia)->startOfDay();

        if ($candidato->greaterThan($hoje)) {
            $candidato = $candidato->subMonthNoOverflow();
        }

        return $candidato->lessThan($inicio) ? $inicio->startOfDay() : $candidato;
    }

    /** null = plano sem IA. */
    public static function cotaDoPlano(int $empresaId): ?int
    {
        $cota = DB::table('assinaturas')
            ->join('planos', 'planos.id', '=', 'assinaturas.plano_id')
            ->where('assinaturas.empresa_id', $empresaId)
            ->where('assinaturas.ativo', true)
            ->orderByDesc('assinaturas.data_inicio')
            ->value('planos.creditos_ia_mensais');

        return $cota === null ? null : (int) $cota;
    }

    public static function saldo(int $empresaId): int
    {
        $cota = self::cotaDoPlano($empresaId);

        if ($cota === null) {
            return 0;
        }

        $gasto = (int) IaConsumo::where('empresa_id', $empresaId)
            ->where('ciclo_inicio', self::cicloAtual($empresaId)->toDateString())
            ->sum('creditos');

        return $cota - $gasto;
    }

    public static function registrar(int $empresaId, ?int $userId, string $acao, RespostaIA $r): IaConsumo
    {
        return IaConsumo::create([
            'empresa_id' => $empresaId,
            'user_id' => $userId,
            'acao' => $acao,
            'tokens_entrada' => $r->tokensEntrada,
            'tokens_saida' => $r->tokensSaida,
            'creditos' => self::custoDaAcao($acao),
            'modelo' => $r->modelo,
            'custo_centavos' => self::custoEmCentavos($r),
            'medicao' => $r->medicaoDoProvedor ? 'provedor' : 'estimada',
            'ciclo_inicio' => self::cicloAtual($empresaId)->toDateString(),
        ]);
    }

    /**
     * Credito comprado. `referencia` e unica no banco: reentrega do webhook do
     * Stripe nao pode creditar duas vezes.
     */
    public static function lancarCredito(int $empresaId, int $creditos, string $referencia): IaConsumo
    {
        return IaConsumo::create([
            'empresa_id' => $empresaId,
            'user_id' => null,
            'acao' => 'compra_pacote',
            'creditos' => -abs($creditos),
            'medicao' => 'provedor',
            'referencia' => $referencia,
            'ciclo_inicio' => self::cicloAtual($empresaId)->toDateString(),
        ]);
    }

    private static function custoEmCentavos(RespostaIA $r): int
    {
        $tabela = config('ia.custo_centavos_por_milhao');

        return (int) round(
            $r->tokensEntrada / 1_000_000 * ($tabela['entrada'] ?? 0)
            + $r->tokensSaida / 1_000_000 * ($tabela['saida'] ?? 0)
        );
    }
}
```

- [ ] **Passo 6: Rodar e confirmar que passa**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Ia/IaCreditoServiceTest.php
```

Esperado: OK (10 testes).

- [ ] **Passo 7: Teste da imutabilidade (critério 4)**

Acrescentar ao mesmo arquivo:

```php
    public function test_criterio_4_nenhum_fluxo_da_aplicacao_altera_o_extrato(): void
    {
        // Varre o codigo procurando update/delete sobre ia_consumos. O extrato
        // sustenta a fatura; reescreve-lo apaga a prova.
        $ocorrencias = [];

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));
        foreach ($it as $arquivo) {
            if ($arquivo->getExtension() !== 'php') {
                continue;
            }
            $conteudo = file_get_contents($arquivo->getPathname());
            if (preg_match('/IaConsumo::[^;]*(update|delete)\s*\(/', $conteudo)
                || preg_match('/ia_consumos[^;]*->(update|delete)\s*\(/', $conteudo)) {
                $ocorrencias[] = str_replace(app_path() . '/', '', $arquivo->getPathname());
            }
        }

        $this->assertSame([], $ocorrencias,
            'ia_consumos e imutavel. Se precisar corrigir, lance uma linha nova. Em: ' . json_encode($ocorrencias));
    }
```

- [ ] **Passo 8: Commit**

```bash
git add backend/config/ia.php backend/database/migrations/2026_08_29_1200*.php \
        backend/app/Models/IaConsumo.php backend/app/Models/Plano.php \
        backend/app/Http/Controllers/Admin/PlanoController.php \
        backend/app/Services/Ia/IaCreditoService.php \
        backend/tests/Feature/Ia/IaCreditoServiceTest.php
git commit -m "feat(ia): ledger de consumo, catalogo de creditos e saldo por ciclo"
```

---

## Tarefa 3: Medir de verdade, sem bloquear ainda

**Esta é a tarefa que pode ir para produção sozinha.** Ela liga a medição nas 9 ações e não
bloqueia nada — é ela que gera o dado para definir a cota.

**Arquivos:**
- Criar: `backend/app/Services/Ia/IaExecutor.php`
- Modificar: `Empresa\AiController`, `Admin\AiController`
- Testar: `backend/tests/Feature/Ia/MedicaoDasAcoesTest.php`

**Interfaces:**
- Produz:
  ```php
  IaExecutor::executar(
      ?int $empresaId, ?User $usuario, string $acao,
      callable $chamada   // fn(AiService $s): RespostaIA
  ): RespostaIA
  ```
  Chama, registra o consumo, devolve a resposta. **Não bloqueia** — o bloqueio entra na
  Tarefa 4, neste mesmo ponto.

- [ ] **Passo 1: Escrever o teste que falha**

`backend/tests/Feature/Ia/MedicaoDasAcoesTest.php`:

```php
<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Models\Empresa;
use App\Models\IaConsumo;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MedicaoDasAcoesTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Medicao', 'cnpj' => '91.000.000/0001-00',
            'email' => 'medicao@exemplo.test', 'ativo' => true,
        ]);

        $plano = Plano::create([
            'nome' => 'Com IA', 'valor' => 100, 'duracao' => 30,
            'modulos' => ['contratos', 'ia'], 'creditos_ia_mensais' => 1000,
        ]);
        DB::table('assinaturas')->insert([
            'plano_id' => $plano->id, 'empresa_id' => $this->empresa->id,
            'data_inicio' => now()->subMonth()->toDateString(),
            'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true, 'valor_plano' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
        AiConfig::forceCreate([
            'empresa_id' => $this->empresa->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $this->user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->user->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);
        Sanctum::actingAs($this->user);
    }

    private function fakeOk(): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => '<p>resultado</p>']]],
            'usage' => ['prompt_tokens' => 200, 'completion_tokens' => 500],
            'model' => 'gpt-4o',
        ])]);
    }

    private function h(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    public function test_criterio_1_gerar_modelo_grava_uma_linha_com_o_usuario(): void
    {
        $this->fakeOk();

        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'contrato de locação'], $this->h())
            ->assertSuccessful();

        $consumos = IaConsumo::where('empresa_id', $this->empresa->id)->get();

        $this->assertCount(1, $consumos);
        $this->assertSame($this->user->id, $consumos->first()->user_id);
        $this->assertSame('gerar_modelo', $consumos->first()->acao);
        $this->assertSame(200, $consumos->first()->tokens_entrada);
        $this->assertSame(500, $consumos->first()->tokens_saida);
    }

    public function test_criterio_2_falha_do_provedor_nao_grava_consumo(): void
    {
        Http::fake(['*/chat/completions' => Http::response(['error' => 'x'], 500)]);

        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h());

        $this->assertSame(0, IaConsumo::where('empresa_id', $this->empresa->id)->count());
    }

    public function test_medicao_nao_bloqueia_nesta_fase(): void
    {
        // Fase 3 so mede. Mesmo com a cota estourada, a acao passa — o bloqueio
        // entra na Tarefa 4, depois de um ciclo de dado real.
        $this->fakeOk();
        DB::table('planos')->update(['creditos_ia_mensais' => 1]);

        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h())
            ->assertSuccessful();
    }

    public function test_criterio_21_toda_acao_de_ia_passa_pelo_executor(): void
    {
        // Uso de IA fora do executor nao entra no ledger, e a NoJuridico paga
        // sem debitar. Esta varredura e a trava.
        $foraDoExecutor = [];

        foreach (['Empresa', 'Admin'] as $contexto) {
            $arquivo = app_path("Http/Controllers/{$contexto}/AiController.php");
            $conteudo = file_get_contents($arquivo);

            if (preg_match_all('/AiService::paraEmpresa|AiService::paraAdmin|new AiService/', $conteudo, $m)) {
                $foraDoExecutor[$contexto] = count($m[0]);
            }
        }

        $this->assertSame([], $foraDoExecutor,
            'AiService instanciado direto no controller — deve passar por IaExecutor. Em: ' . json_encode($foraDoExecutor));
    }
}
```

- [ ] **Passo 2: Rodar e confirmar que falha**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Ia/MedicaoDasAcoesTest.php
```

- [ ] **Passo 3: Escrever o executor**

`backend/app/Services/Ia/IaExecutor.php`:

```php
<?php

namespace App\Services\Ia;

use App\Models\User;
use App\Services\AiService;

/**
 * Ponto unico por onde toda chamada de IA passa.
 *
 * Existe para que a medicao nao dependa de cada controller lembrar de
 * registrar. Uso de IA fora daqui nao entra no ledger, e a NoJuridico paga o
 * provedor sem debitar ninguem — por isso ha um teste que varre os controllers.
 *
 * Nesta fase o executor apenas mede. A verificacao de saldo entra aqui, antes
 * da chamada, quando a cota estiver definida com base em dado real.
 */
class IaExecutor
{
    /**
     * @param  callable(AiService): RespostaIA  $chamada
     */
    public static function executar(?int $empresaId, ?User $usuario, string $acao, callable $chamada): RespostaIA
    {
        $servico = AiService::paraEmpresa($empresaId);

        // O registro vem depois da resposta: chamada que falhou lanca excecao
        // aqui e nao chega a debitar nada.
        $resposta = $chamada($servico);

        if ($empresaId !== null) {
            IaCreditoService::registrar($empresaId, $usuario?->id, $acao, $resposta);
        }

        return $resposta;
    }
}
```

Consumo do admin (`$empresaId === null`) não entra no ledger de nenhuma empresa: é uso
interno, não vendido.

- [ ] **Passo 4: Ligar nos 9 pontos**

Em `Empresa\AiController`, trocar cada par

```php
            $aiService = AiService::paraEmpresa($empresaId);
            $html = $aiService->gerarTexto($prompt, $systemPrompt)->texto;
```

por

```php
            $html = IaExecutor::executar(
                $empresaId, $request->user(), 'gerar_modelo',
                fn (AiService $s) => $s->gerarTexto($prompt, $systemPrompt)
            )->texto;
```

usando o nome de ação correto em cada método: `gerar_modelo`, `sugerir_clausula`,
`melhorar`, `sugerir_funcao_partes`. Em `Admin\AiController`, o mesmo, com `null` como
`$empresaId` e as ações `gerar_modelo`, `avaliar`, `chat` (para `tirarDuvida`),
`sugerir_clausula`, `melhorar`.

- [ ] **Passo 5: Rodar e confirmar que passa**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Ia/MedicaoDasAcoesTest.php && ./vendor/bin/phpunit
```

- [ ] **Passo 6: Commit**

```bash
git add backend/app/Services/Ia/IaExecutor.php \
        backend/app/Http/Controllers/Empresa/AiController.php \
        backend/app/Http/Controllers/Admin/AiController.php \
        backend/tests/Feature/Ia/MedicaoDasAcoesTest.php
git commit -m "feat(ia): mede o consumo das 9 acoes, sem bloquear"
```

- [ ] **Passo 7: Subir para staging e depois produção**

Esta e a Tarefa 1–2 podem ir para produção **antes** do resto, com confirmação do Hyago.
Depois de um ciclo, rodar para embasar a cota:

```bash
ssh root@76.13.175.17 'mysql -u root nojuridico -e "
  SELECT e.razao_social, COUNT(*) chamadas, SUM(c.creditos) creditos,
         SUM(c.tokens_entrada + c.tokens_saida) tokens,
         ROUND(SUM(c.custo_centavos)/100, 2) custo_reais,
         SUM(c.medicao = \"estimada\") estimadas
  FROM ia_consumos c JOIN empresas e ON e.id = c.empresa_id
  GROUP BY c.empresa_id ORDER BY creditos DESC;"'
```

**Só depois desse número definir `creditos_ia_mensais` nos planos.**

---

## Tarefa 4: Bloqueio

**Não começar sem o dado da Tarefa 3.**

**Arquivos:**
- Modificar: `backend/app/Services/Ia/IaExecutor.php`, `backend/bootstrap/app.php`
- Criar: `backend/app/Exceptions/CreditosIaEsgotadosException.php`
- Testar: `backend/tests/Feature/Ia/BloqueioPorCreditosTest.php`

**Interfaces:**
- Produz: `CreditosIaEsgotadosException` com `saldo`, `custoDaAcao`, `renovaEm`,
  renderizada como **402**.

- [ ] **Passo 1: Escrever o teste que falha**

`backend/tests/Feature/Ia/BloqueioPorCreditosTest.php` — reusar o `setUp` de
`MedicaoDasAcoesTest` (copiar, não herdar: testes que herdam setup ficam difíceis de ler)
e acrescentar:

```php
    public function test_criterio_9_sem_saldo_devolve_402_com_o_que_a_tela_precisa(): void
    {
        $this->fakeOk();
        DB::table('planos')->update(['creditos_ia_mensais' => 4]); // gerar_modelo custa 5

        $r = $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h());

        $r->assertStatus(402);
        $this->assertSame('creditos_esgotados', $r->json('codigo'));
        $this->assertSame(4, $r->json('saldo'));
        $this->assertSame(5, $r->json('custo_da_acao'));
        $this->assertNotNull($r->json('renova_em'));
    }

    public function test_criterio_11_bloqueio_acontece_antes_de_chamar_o_provedor(): void
    {
        // Nenhum custo com a OpenAI pode ser gasto numa acao que sera recusada.
        Http::fake();
        DB::table('planos')->update(['creditos_ia_mensais' => 4]);

        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h())
            ->assertStatus(402);

        Http::assertNothingSent();
        $this->assertSame(0, IaConsumo::where('empresa_id', $this->empresa->id)->count());
    }

    public function test_criterio_10_bloqueio_de_ia_nao_derruba_o_resto(): void
    {
        DB::table('planos')->update(['creditos_ia_mensais' => 0]);

        $this->getJson('/api/empresa/documentos', $this->h())->assertOk();
        $this->getJson('/api/empresa/modelos', $this->h())->assertOk();
        $this->getJson('/api/me')->assertOk();
    }

    public function test_criterio_8_plano_sem_ia_avisa_que_o_plano_nao_inclui(): void
    {
        DB::table('planos')->update(['creditos_ia_mensais' => null]);

        $r = $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h());

        $r->assertStatus(402);
        $this->assertStringContainsString('plano', mb_strtolower($r->json('message')));
    }

    public function test_acao_barata_ainda_passa_com_saldo_baixo(): void
    {
        // Saldo 2: gerar_modelo (5) barra, mas melhorar (1) passa.
        $this->fakeOk();
        DB::table('planos')->update(['creditos_ia_mensais' => 2]);

        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h())->assertStatus(402);
        $this->postJson('/api/empresa/ai/melhorar', ['texto' => 'melhore isto'], $this->h())->assertSuccessful();
    }
```

- [ ] **Passo 2: Rodar e confirmar que falha**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Ia/BloqueioPorCreditosTest.php
```

- [ ] **Passo 3: A exceção**

`backend/app/Exceptions/CreditosIaEsgotadosException.php`:

```php
<?php

namespace App\Exceptions;

class CreditosIaEsgotadosException extends \RuntimeException
{
    public function __construct(
        public readonly int $saldo,
        public readonly int $custoDaAcao,
        public readonly ?string $renovaEm,
        public readonly bool $planoSemIa = false,
    ) {
        parent::__construct($planoSemIa
            ? 'Seu plano não inclui o assistente de IA.'
            : 'Seus créditos de IA acabaram.');
    }
}
```

- [ ] **Passo 4: Verificar no executor**

No começo de `IaExecutor::executar`, antes de instanciar o `AiService`:

```php
        if ($empresaId !== null) {
            $cota = IaCreditoService::cotaDoPlano($empresaId);
            $custo = IaCreditoService::custoDaAcao($acao);

            if ($cota === null) {
                throw new CreditosIaEsgotadosException(0, $custo, null, planoSemIa: true);
            }

            $saldo = IaCreditoService::saldo($empresaId);

            if ($saldo < $custo) {
                throw new CreditosIaEsgotadosException(
                    $saldo,
                    $custo,
                    IaCreditoService::cicloAtual($empresaId)->copy()->addMonth()->toDateString(),
                );
            }
        }
```

- [ ] **Passo 5: Renderizar como 402**

Em `backend/bootstrap/app.php`, junto dos outros renderers em pt-BR:

```php
        $exceptions->render(function (CreditosIaEsgotadosException $e, $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'codigo' => $e->planoSemIa ? 'plano_sem_ia' : 'creditos_esgotados',
                    'saldo' => $e->saldo,
                    'custo_da_acao' => $e->custoDaAcao,
                    'renova_em' => $e->renovaEm,
                ], 402);
            }
        });
```

- [ ] **Passo 6: Rodar e confirmar que passa**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Ia/BloqueioPorCreditosTest.php && ./vendor/bin/phpunit
```

- [ ] **Passo 7: Commit**

```bash
git add backend/app/Exceptions/CreditosIaEsgotadosException.php \
        backend/app/Services/Ia/IaExecutor.php backend/bootstrap/app.php \
        backend/tests/Feature/Ia/BloqueioPorCreditosTest.php
git commit -m "feat(ia): bloqueia ao esgotar a cota, antes de gastar com o provedor"
```

---

## Tarefa 5: Chave única da plataforma

**Arquivos:**
- Modificar: `backend/app/Models/AiConfig.php`, `backend/app/Services/AiService.php`
- Criar: `backend/database/migrations/2026_08_29_120002_consolidar_config_ia_da_plataforma.php`
- Testar: `backend/tests/Feature/Ia/ChaveDaPlataformaTest.php`

**Interfaces:**
- Produz: `AiConfig::daPlataforma(): ?AiConfig`. `AiConfig::ativaPara()` **deixa de existir**.

- [ ] **Passo 1: Escrever o teste que falha**

`backend/tests/Feature/Ia/ChaveDaPlataformaTest.php`:

```php
<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Models\Empresa;
use App\Services\AiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChaveDaPlataformaTest extends TestCase
{
    use RefreshDatabase;

    public function test_criterio_17_empresa_com_chave_propria_usa_a_da_plataforma(): void
    {
        $empresa = Empresa::forceCreate([
            'razao_social' => 'Com Chave', 'cnpj' => '92.000.000/0001-00',
            'email' => 'chave@exemplo.test',
        ]);

        AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-plataforma', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
        AiConfig::forceCreate([
            'empresa_id' => $empresa->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-do-cliente', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $this->assertSame('sk-plataforma', AiConfig::daPlataforma()->api_key);
        $this->assertSame('sk-plataforma', AiService::paraEmpresa($empresa->id)->configAtual()->api_key);
    }

    public function test_criterio_19_empresa_sem_config_propria_tem_ia(): void
    {
        // Antes, empresa sem linha propria nao tinha IA alguma.
        $empresa = Empresa::forceCreate([
            'razao_social' => 'Sem Chave', 'cnpj' => '93.000.000/0001-00',
            'email' => 'semchave@exemplo.test',
        ]);

        AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-plataforma', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $this->assertSame('sk-plataforma', AiService::paraEmpresa($empresa->id)->configAtual()->api_key);
    }

    public function test_sem_config_da_plataforma_a_mensagem_e_clara(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/configura[çc][ãa]o de IA/i');

        AiService::paraEmpresa(1);
    }
}
```

- [ ] **Passo 2: Rodar e confirmar que falha**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Ia/ChaveDaPlataformaTest.php
```

- [ ] **Passo 3: Trocar a resolução**

Em `backend/app/Models/AiConfig.php`, substituir `ativaPara` por:

```php
    /**
     * A configuracao da plataforma. Uma so, para todos.
     *
     * Substitui `ativaPara($empresaId)`, que filtrava por empresa exata e sem
     * fallback — o que deixava 3 das 9 empresas sem IA nenhuma.
     */
    public static function daPlataforma(): ?self
    {
        return static::whereNull('empresa_id')->where('ativo', true)->orderBy('id')->first();
    }
```

Em `AiService`, `paraEmpresa()` passa a chamar `daPlataforma()` e a mensagem de erro vira
"Nenhuma configuração de IA ativa na plataforma. Configure em Configurações > IA." Manter a
assinatura `paraEmpresa(?int $empresaId)` para não mexer nos chamadores — o parâmetro passa
a ser ignorado na escolha da chave. Acrescentar `configAtual(): AiConfig` ao `AiService`
para o teste poder inspecionar.

- [ ] **Passo 4: Migration de consolidação**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Uma configuracao de plataforma so: as globais redundantes ficam
        // inativas. `daPlataforma()` pega a de menor id entre as ativas.
        $manter = DB::table('ai_configs')
            ->whereNull('empresa_id')->where('ativo', true)
            ->orderBy('id')->value('id');

        if ($manter) {
            DB::table('ai_configs')
                ->whereNull('empresa_id')->where('id', '!=', $manter)
                ->update(['ativo' => false, 'updated_at' => now()]);
        }

        // Chaves de empresa saem de uso. Desativadas, nao apagadas: a chave e
        // do cliente, e apagar dado dele sem pedir nao e nossa decisao.
        DB::table('ai_configs')->whereNotNull('empresa_id')
            ->update(['ativo' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Sem volta automatica: reativar as chaves de empresa recriaria dois
        // regimes convivendo, que e o que esta entrega veio eliminar.
    }
};
```

- [ ] **Passo 5: Rodar e confirmar que passa**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Ia/ChaveDaPlataformaTest.php && ./vendor/bin/phpunit
```

- [ ] **Passo 6: Verificar o critério 18 em staging**

```bash
ssh root@76.13.175.17 'mysql -u root nojuridico_staging -e "
  SELECT id, empresa_id, ativo, CASE WHEN api_key IS NULL OR api_key=\"\" THEN \"vazia\" ELSE \"preservada\" END chave
  FROM ai_configs ORDER BY empresa_id;"'
```

Esperado: uma linha global ativa, todas as de empresa inativas, **todas com chave
preservada**.

- [ ] **Passo 7: Commit**

```bash
git add backend/app/Models/AiConfig.php backend/app/Services/AiService.php \
        backend/database/migrations/2026_08_29_120002_consolidar_config_ia_da_plataforma.php \
        backend/tests/Feature/Ia/ChaveDaPlataformaTest.php
git commit -m "feat(ia): chave unica da plataforma; chaves de empresa desativadas, nao apagadas"
```

---

## Tarefa 6: Pacote avulso

**Arquivos:**
- Criar: `backend/app/Services/Ia/PacoteCreditoService.php`, `backend/app/Http/Controllers/Empresa/PacoteCreditoController.php`
- Modificar: `backend/routes/api.php`
- Testar: `backend/tests/Feature/Ia/PacoteCreditoTest.php`

**Interfaces:**
- Produz:
  - `GET /api/empresa/ia/pacotes` → os pacotes de `config('ia.pacotes')`
  - `POST /api/empresa/ia/pacotes/{chave}/comprar` → `{ client_secret, payment_intent_id }`
  - `POST /api/webhooks/stripe/ia` → confirma e credita (rota **fora** do `auth:sanctum`)

- [ ] **Passo 1: Escrever o teste que falha**

`backend/tests/Feature/Ia/PacoteCreditoTest.php`, cobrindo:

```php
    public function test_criterio_12_pagamento_confirmado_credita_e_o_saldo_sobe(): void
    {
        $antes = IaCreditoService::saldo($this->empresa->id);

        PacoteCreditoService::confirmar('pi_teste_1', $this->empresa->id, 'p50');

        $this->assertSame($antes + 50, IaCreditoService::saldo($this->empresa->id));
    }

    public function test_criterio_12_reentrega_do_webhook_nao_credita_duas_vezes(): void
    {
        // O Stripe reentrega webhook. Creditar duas vezes e o erro classico.
        PacoteCreditoService::confirmar('pi_teste_2', $this->empresa->id, 'p50');
        $depoisDaPrimeira = IaCreditoService::saldo($this->empresa->id);

        PacoteCreditoService::confirmar('pi_teste_2', $this->empresa->id, 'p50');

        $this->assertSame($depoisDaPrimeira, IaCreditoService::saldo($this->empresa->id));
        $this->assertSame(1, IaConsumo::where('referencia', 'pi_teste_2')->count());
    }

    public function test_criterio_13_pagamento_nao_confirmado_nao_credita(): void
    {
        $antes = IaCreditoService::saldo($this->empresa->id);

        $this->postJson('/api/webhooks/stripe/ia', [
            'type' => 'payment_intent.payment_failed',
            'data' => ['object' => ['id' => 'pi_falhou', 'metadata' => [
                'empresa_id' => $this->empresa->id, 'pacote' => 'p50',
            ]]],
        ])->assertOk();

        $this->assertSame($antes, IaCreditoService::saldo($this->empresa->id));
    }

    public function test_criterio_14_credito_comprado_nao_expira_no_fim_do_ciclo(): void
    {
        PacoteCreditoService::confirmar('pi_teste_3', $this->empresa->id, 'p50');

        // Vira o ciclo: a cota do plano renova, o credito comprado continua.
        $this->travel(35)->days();

        $this->assertGreaterThan(
            IaCreditoService::cotaDoPlano($this->empresa->id),
            IaCreditoService::saldo($this->empresa->id)
        );
    }

    public function test_so_o_responsavel_compra_pacote(): void
    {
        $comum = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $comum->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => false, 'grupo_id' => null, 'ativo' => true,
        ]);
        Sanctum::actingAs($comum);

        $this->postJson('/api/empresa/ia/pacotes/p50/comprar', [], $this->h())->assertStatus(403);
    }
```

> **Atenção ao critério 14.** Crédito comprado é lançado com o `ciclo_inicio` do momento da
> compra. Se o saldo soma só o ciclo corrente, o crédito comprado sumiria na virada. A
> implementação precisa somar **os créditos comprados de todos os ciclos**, ou lançar a
> compra sem `ciclo_inicio`. Escolha uma e deixe o teste provar; a segunda é mais simples e
> exige tornar `ciclo_inicio` nullable.

- [ ] **Passo 2 a 7**

Implementar `PacoteCreditoService` com `criarIntencao()` (PaymentIntent com
`metadata: { empresa_id, pacote }`) e `confirmar()` (idempotente pela unique em
`referencia`), o controller com o gate de owner, a rota de webhook **fora** do
`auth:sanctum` e com verificação de assinatura do Stripe, rodar, e commitar.

---

## Tarefa 7: Chat nativo

**Arquivos:**
- Criar: migrations de `ia_conversas` e `ia_mensagens`, models,
  `backend/app/Http/Controllers/Empresa/IaChatController.php`
- Testar: `backend/tests/Feature/Ia/ChatNativoTest.php`

Cobrir critérios 15 (cada resposta debita 1 crédito e gera linha no ledger) e 16 (histórico
visível só para quem conversou — mesma regra do sino: quem não alcança não vê).

---

## Tarefa 8: Painel de consumo e verificação

Painel para a empresa (consumo do ciclo, saldo, quebra por usuário atrás de
`usuarios.visualizar`), para o usuário (o próprio consumo, sempre) e para o admin (consumo
por empresa, custo e margem).

Seguindo a referência do Nexo, mostrar em linguagem de valor — "12 documentos gerados" —
com os créditos ao lado, nunca tokens.

Verificação em staging com **cota pequena de propósito**, para exercitar o bloqueio de
verdade, e o relatório de linhas `estimada` por ciclo. Produção conforme `docs/DEPLOY.md`,
só com confirmação explícita.

---

## Auto-revisão

**Cobertura da spec:** critérios 1–3 nas Tarefas 2 e 3; 4 na Tarefa 2 passo 7; 5–8 na
Tarefa 2; 9–11 na Tarefa 4; 12–14 na Tarefa 6; 15–16 na Tarefa 7; 17–19 na Tarefa 5;
20 na Tarefa 1; 21 na Tarefa 3.

**Placeholders:** as Tarefas 6, 7 e 8 estão em granularidade menor que as cinco primeiras, e
isso é deliberado, não esquecimento. Elas dependem de decisões que só o dado da Tarefa 3
fecha — a cota real, e se o volume justifica o chat — e escrever passos detalhados agora
produziria um plano que mente quando chegar a vez. **Antes de executar a Tarefa 6, volte
aqui e detalhe as três**, com o mesmo nível das anteriores.

**Consistência de tipos:** `RespostaIA` é devolvida por `gerarTexto`, `analisarDocumento` e
`IaExecutor::executar`. `IaCreditoService::saldo()` e `custoDaAcao()` devolvem `int`;
`cotaDoPlano()` devolve `?int`, com `null` significando "plano sem IA" em todos os pontos.
`cicloAtual()` devolve `CarbonInterface` e é convertido com `->toDateString()` sempre que
vira coluna.

**Risco de ordem:** a Tarefa 5 (chave única) desativa as chaves das 6 empresas. Se for
executada antes da Tarefa 2, essas empresas passam a consumir uma cota que ainda não existe
e a IA para para todas elas. **A ordem 1 → 2 → 3 → 5 → 4 → 6 → 7 → 8 é mais segura**: mede
tudo, unifica a chave, e só então bloqueia.
