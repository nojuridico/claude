# Indicador financeiro nos documentos — plano de implementação

> **Para quem executa:** use `superpowers:subagent-driven-development` (recomendado) ou
> `superpowers:executing-plans` para tocar tarefa por tarefa. Os passos usam `- [ ]` para
> marcação.

**Objetivo:** dar ao documento um valor com direção e status de liquidação, e somar isso no
dashboard, para responder "quanto tenho a receber" sem virar sistema financeiro.

**Arquitetura:** três colunas novas em `documentos`, aproveitando o `valor_contrato` que já
existe como o valor financeiro. Uma invariante validada no request (direção nula ⇒ resto
nulo; concluído ⇒ data obrigatória), uma ação de baixa que grava no histórico, e um bloco
agregado no endpoint de estatísticas que já existe. Nenhuma tabela nova.

**Stack:** Laravel 12, MySQL, PHPUnit, React 19 + Vite, shadcn/ui.

**Spec:** `docs/superpowers/specs/2026-08-28-indicador-financeiro.md`

## Restrições globais

- **Testes rodam em MySQL, não SQLite.** Ver `docs/superpowers/TESTING.md`. Se o Docker
  local não subir, use a sandbox do VPS descrita no mesmo arquivo.
- **Nunca rodar `php artisan config:cache`.** Ver `docs/DEPLOY.md` — quebra o OnlyOffice
  para todos.
- **Nada vai para produção sem confirmação explícita do Hyago.** Staging é o destino de
  toda tarefa deste plano.
- Mensagens de erro para o usuário final em **português**, seguindo o que já está em
  `lang/pt_BR.json` e nos renderers de `bootstrap/app.php`.
- Habilidade usada: **`arquivos.editar`** para escrever, **`arquivos.visualizar`** para ler.
  Não criar habilidade nova — prefixo sem módulo de plano correspondente fica negado em
  silêncio (`docs/DEPLOY.md`, "Habilidade nova precisa de módulo de plano correspondente").
- Toda soma de valores precisa respeitar o scope de pastas sigilosas. `Documento` já carrega
  `RespeitaPastaSigilosa`; não escrever agregação com query builder cru.

---

## Estrutura de arquivos

| Arquivo | Responsabilidade |
|---|---|
| `database/migrations/2026_08_29_100000_add_financeiro_to_documentos.php` | As três colunas |
| `app/Models/Documento.php` | Fillable, casts, accessor `financeiro_vencido` |
| `app/Http/Requests/Empresa/FinanceiroDocumentoRequest.php` (novo) | A invariante, num lugar só, reusada por `store` e `update` |
| `app/Http/Controllers/Empresa/DocumentoController.php` | Validação nos dois pontos, `baixaFinanceira`, bloco no `estatisticas` |
| `app/Services/FinanceiroDocumentoService.php` (novo) | O agregado do dashboard, isolado do controller |
| `routes/api.php` | Rota da baixa |
| `tests/Feature/Financeiro/*` | Um arquivo por área: campo, baixa, dashboard |
| `frontend/src/Empresa/pages/ContratoFormPage.tsx` | Seção "Financeiro" |
| `frontend/src/Empresa/pages/ArquivosPage.tsx` | Ação "Dar baixa" |
| `frontend/src/Empresa/pages/DashboardPage.tsx` | Cartões |

`DocumentoController` já tem mais de 1500 linhas. Não é hora de quebrá-lo, mas o agregado
vai para um service próprio em vez de engordá-lo mais.

---

## Tarefa 1: Colunas e modelo

**Arquivos:**
- Criar: `backend/database/migrations/2026_08_29_100000_add_financeiro_to_documentos.php`
- Modificar: `backend/app/Models/Documento.php`
- Testar: `backend/tests/Feature/Financeiro/CampoFinanceiroTest.php`

**Interfaces:**
- Produz: `Documento->financeiro_direcao` (`'a_receber'|'a_pagar'|null`),
  `Documento->financeiro_status` (`'em_aberto'|'concluido'|null`),
  `Documento->financeiro_liquidado_em` (`Carbon|null`),
  `Documento->financeiro_vencido` (`bool`, accessor calculado).

- [ ] **Passo 1: Escrever o teste que falha**

`backend/tests/Feature/Financeiro/CampoFinanceiroTest.php`:

```php
<?php

namespace Tests\Feature\Financeiro;

use App\Models\Documento;
use App\Models\Empresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CampoFinanceiroTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Financeiro',
            'cnpj' => '70.000.000/0001-00',
            'email' => 'financeiro@exemplo.test',
        ]);
    }

    private function documento(array $extra = []): Documento
    {
        return Documento::forceCreate(array_merge([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato',
            'status' => 'rascunho',
        ], $extra));
    }

    public function test_documento_sem_financeiro_continua_valido(): void
    {
        // O financeiro e opcional: a maioria dos documentos nao e dinheiro.
        $doc = $this->documento();

        $this->assertNull($doc->financeiro_direcao);
        $this->assertNull($doc->financeiro_status);
        $this->assertNull($doc->financeiro_liquidado_em);
        $this->assertFalse($doc->financeiro_vencido);
    }

    public function test_grava_direcao_status_e_data(): void
    {
        $doc = $this->documento([
            'valor_contrato' => 1500.50,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'concluido',
            'financeiro_liquidado_em' => '2026-08-20',
        ])->fresh();

        $this->assertSame('a_receber', $doc->financeiro_direcao);
        $this->assertSame('concluido', $doc->financeiro_status);
        $this->assertSame('2026-08-20', $doc->financeiro_liquidado_em->toDateString());
        $this->assertSame('1500.50', $doc->valor_contrato);
    }

    public function test_vencido_e_derivado_nao_gravado(): void
    {
        // Em aberto e com vencimento no passado = vencido.
        $vencido = $this->documento([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto',
            'data_vencimento' => now()->subDay()->toDateString(),
        ]);

        // Mesmo vencimento, mas ja liquidado: nao esta vencido.
        $liquidado = $this->documento([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'concluido',
            'financeiro_liquidado_em' => now()->toDateString(),
            'data_vencimento' => now()->subDay()->toDateString(),
        ]);

        // Em aberto, vencimento no futuro: nao esta vencido.
        $aVencer = $this->documento([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto',
            'data_vencimento' => now()->addDay()->toDateString(),
        ]);

        $this->assertTrue($vencido->financeiro_vencido);
        $this->assertFalse($liquidado->financeiro_vencido);
        $this->assertFalse($aVencer->financeiro_vencido);
    }

    public function test_em_aberto_sem_vencimento_nao_e_vencido(): void
    {
        // Sem data de vencimento nao ha como estar vencido.
        $doc = $this->documento([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_pagar',
            'financeiro_status' => 'em_aberto',
        ]);

        $this->assertFalse($doc->financeiro_vencido);
    }
}
```

- [ ] **Passo 2: Rodar e confirmar que falha**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Financeiro/CampoFinanceiroTest.php
```

Esperado: FAIL. `Unknown column 'financeiro_direcao'` no primeiro teste que grava.

- [ ] **Passo 3: Escrever a migration**

`backend/database/migrations/2026_08_29_100000_add_financeiro_to_documentos.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documentos', function (Blueprint $table) {
            // Nulo e o estado correto: a maioria dos documentos nao e dinheiro.
            // Por isso nao ha backfill — nao existe valor certo para inventar.
            $table->enum('financeiro_direcao', ['a_receber', 'a_pagar'])
                ->nullable()->after('valor_contrato');
            $table->enum('financeiro_status', ['em_aberto', 'concluido'])
                ->nullable()->after('financeiro_direcao');
            $table->date('financeiro_liquidado_em')->nullable()->after('financeiro_status');

            // O dashboard filtra por direcao e status juntos em toda consulta.
            $table->index(['empresa_id', 'financeiro_direcao', 'financeiro_status'], 'documentos_financeiro_idx');
        });
    }

    public function down(): void
    {
        Schema::table('documentos', function (Blueprint $table) {
            $table->dropIndex('documentos_financeiro_idx');
            $table->dropColumn(['financeiro_direcao', 'financeiro_status', 'financeiro_liquidado_em']);
        });
    }
};
```

- [ ] **Passo 4: Ajustar o modelo**

Em `backend/app/Models/Documento.php`, acrescentar ao `$fillable`, depois de
`'valor_contrato',`:

```php
        'financeiro_direcao',
        'financeiro_status',
        'financeiro_liquidado_em',
```

Ao `$casts`, depois de `'data_vencimento' => 'date',`:

```php
        'financeiro_liquidado_em' => 'date',
```

E, junto dos outros accessors do modelo:

```php
    /**
     * Vencido nao e coluna: e derivado. Gravar criaria um estado que precisa de
     * job para virar sozinho, e job que esquece de rodar mente na tela.
     */
    public function getFinanceiroVencidoAttribute(): bool
    {
        return $this->financeiro_status === 'em_aberto'
            && $this->data_vencimento !== null
            && $this->data_vencimento->isPast();
    }
```

Acrescentar `'financeiro_vencido'` ao `$appends` do modelo (se não houver `$appends`, criar
com esse único item).

- [ ] **Passo 5: Rodar e confirmar que passa**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Financeiro/CampoFinanceiroTest.php
```

Esperado: OK (4 testes).

- [ ] **Passo 6: Rodar a suíte inteira**

```bash
cd backend && ./vendor/bin/phpunit
```

Esperado: verde. O `$appends` novo entra em toda serialização de documento — se algum teste
de contrato de API quebrar aqui, é sinal legítimo e precisa ser ajustado agora.

- [ ] **Passo 7: Commit**

```bash
git add backend/database/migrations/2026_08_29_100000_add_financeiro_to_documentos.php \
        backend/app/Models/Documento.php \
        backend/tests/Feature/Financeiro/CampoFinanceiroTest.php
git commit -m "feat(financeiro): direcao, status de liquidacao e vencido derivado no documento"
```

---

## Tarefa 2: A invariante, validada num lugar só

**Arquivos:**
- Criar: `backend/app/Http/Requests/Empresa/FinanceiroDocumentoRequest.php`
- Modificar: `backend/app/Http/Controllers/Empresa/DocumentoController.php` (`store` ~linha 289, `update`)
- Testar: `backend/tests/Feature/Financeiro/InvarianteFinanceiroTest.php`

**Interfaces:**
- Consome: as colunas da Tarefa 1.
- Produz: `FinanceiroDocumentoRequest::regras(): array` — array de regras de validação para
  os três campos, para `store` e `update` usarem sem duplicar.

- [ ] **Passo 1: Escrever o teste que falha**

`backend/tests/Feature/Financeiro/InvarianteFinanceiroTest.php`:

```php
<?php

namespace Tests\Feature\Financeiro;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Direcao nula => status e data nulos.
 * Direcao preenchida => status obrigatorio.
 * Status concluido => data de liquidacao obrigatoria.
 */
class InvarianteFinanceiroTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Invariante',
            'cnpj' => '71.000.000/0001-00',
            'email' => 'invariante@exemplo.test',
        ]);

        $grupo = Grupo::forceCreate([
            'nome' => 'Edita arquivos', 'empresa_id' => $this->empresa->id, 'ativo' => true,
        ]);
        foreach (['arquivos.visualizar', 'arquivos.cadastrar', 'arquivos.editar'] as $h) {
            $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $h])->id);
        }

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => false, 'grupo_id' => $grupo->id, 'ativo' => true,
        ]);

        Sanctum::actingAs($user);
    }

    private function h(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    private function criar(array $financeiro)
    {
        return $this->postJson('/api/empresa/documentos', array_merge([
            'titulo' => 'Contrato de teste',
        ], $financeiro), $this->h());
    }

    public function test_criterio_4_documento_sem_financeiro_e_aceito(): void
    {
        $this->criar([])->assertSuccessful();
    }

    public function test_direcao_e_valor_com_status_em_aberto_e_aceito(): void
    {
        $this->criar([
            'valor_contrato' => 2500,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto',
        ])->assertSuccessful();
    }

    public function test_criterio_2_status_sem_direcao_e_recusado(): void
    {
        $r = $this->criar(['financeiro_status' => 'em_aberto']);

        $r->assertStatus(422);
        $this->assertStringContainsString('direção', mb_strtolower($r->json('message')));
    }

    public function test_direcao_sem_status_e_recusada(): void
    {
        $this->criar([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_pagar',
        ])->assertStatus(422);
    }

    public function test_criterio_3_concluido_sem_data_e_recusado(): void
    {
        $this->criar([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'concluido',
        ])->assertStatus(422);
    }

    public function test_concluido_com_data_e_aceito(): void
    {
        $this->criar([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'concluido',
            'financeiro_liquidado_em' => '2026-08-15',
        ])->assertSuccessful();
    }

    public function test_data_de_liquidacao_sem_direcao_e_recusada(): void
    {
        $this->criar(['financeiro_liquidado_em' => '2026-08-15'])->assertStatus(422);
    }

    public function test_direcao_invalida_e_recusada(): void
    {
        $this->criar([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'talvez',
            'financeiro_status' => 'em_aberto',
        ])->assertStatus(422);
    }
}
```

- [ ] **Passo 2: Rodar e confirmar que falha**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Financeiro/InvarianteFinanceiroTest.php
```

Esperado: FAIL — os testes que esperam 422 recebem sucesso, porque hoje não há validação
nenhuma dos três campos.

- [ ] **Passo 3: Escrever as regras**

`backend/app/Http/Requests/Empresa/FinanceiroDocumentoRequest.php`:

```php
<?php

namespace App\Http\Requests\Empresa;

/**
 * A invariante do financeiro do documento, num lugar so.
 *
 * Direcao nula significa "documento sem efeito financeiro" — o padrao. Status e
 * data de liquidacao so existem quando ha direcao, e liquidacao concluida sem
 * data seria um "pago" que ninguem sabe quando aconteceu.
 *
 * Nao e um FormRequest do Laravel de proposito: `store` e `update` de
 * DocumentoController validam muitos outros campos juntos, e trocar a forma de
 * validacao deles nao faz parte deste trabalho.
 */
class FinanceiroDocumentoRequest
{
    /** @return array<string, mixed> */
    public static function regras(): array
    {
        return [
            'financeiro_direcao' => 'nullable|in:a_receber,a_pagar',

            // Exigido quando ha direcao; proibido quando nao ha.
            'financeiro_status' => [
                'nullable',
                'in:em_aberto,concluido',
                'required_with:financeiro_direcao',
                'prohibited_unless:financeiro_direcao,a_receber,a_pagar',
            ],

            'financeiro_liquidado_em' => [
                'nullable',
                'date',
                'required_if:financeiro_status,concluido',
                'prohibited_unless:financeiro_direcao,a_receber,a_pagar',
            ],
        ];
    }

    /** @return array<string, string> */
    public static function mensagens(): array
    {
        return [
            'financeiro_status.required_with' => 'Escolha se este valor está em aberto ou concluído.',
            'financeiro_status.prohibited_unless' => 'Defina a direção (a receber ou a pagar) antes do status.',
            'financeiro_liquidado_em.required_if' => 'Informe a data em que o valor foi liquidado.',
            'financeiro_liquidado_em.prohibited_unless' => 'Defina a direção (a receber ou a pagar) antes da data de liquidação.',
            'financeiro_direcao.in' => 'A direção precisa ser "a receber" ou "a pagar".',
        ];
    }
}
```

- [ ] **Passo 4: Ligar em `store` e `update`**

Em `backend/app/Http/Controllers/Empresa/DocumentoController.php`, no topo:

```php
use App\Http\Requests\Empresa\FinanceiroDocumentoRequest;
```

No `store`, trocar a chamada `$request->validate([...])` para incluir as regras. O array de
regras existente termina com outras chaves; junte assim:

```php
        $validated = $request->validate(
            array_merge([
                'titulo' => 'required|string|max:255',
                'descricao' => 'nullable|string',
                'pasta_id' => 'nullable|exists:pastas,id',
                'contrato_id' => 'nullable|exists:contratos,id',
                'parent_id' => 'nullable|exists:documentos,id',
                'valor_contrato' => 'nullable|numeric|min:0',
                'indice_reajuste' => 'nullable|string|max:50',
                'prazo_meses' => 'nullable|integer|min:1',
                'tipo_operacao' => 'nullable|string|max:100',
                'data_vencimento' => 'nullable|date',
                'obrigacoes' => 'nullable|string',
                // ... manter todas as demais chaves que ja estao la, sem alterar
            ], FinanceiroDocumentoRequest::regras()),
            FinanceiroDocumentoRequest::mensagens()
        );
```

Fazer o mesmo no `update`. Depois, garantir que os três campos entrem no array que cria e
que atualiza o documento — **este é o ponto onde `destinatarios_extras` foi perdido antes**
(ver `docs/entregas/2026-08-28-...md`): o controller monta o array campo a campo, então
validar não basta.

- [ ] **Passo 5: Rodar e confirmar que passa**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Financeiro/InvarianteFinanceiroTest.php
```

Esperado: OK (8 testes).

- [ ] **Passo 6: Confirmar que persiste de verdade**

Acrescentar ao mesmo arquivo de teste e rodar:

```php
    public function test_os_campos_sao_realmente_persistidos_pela_rota(): void
    {
        // Validar nao basta: o controller monta o array de criacao campo a
        // campo, e um campo validado mas nao copiado se perde em silencio.
        $r = $this->criar([
            'valor_contrato' => 999.99,
            'financeiro_direcao' => 'a_pagar',
            'financeiro_status' => 'em_aberto',
        ])->assertSuccessful();

        $this->assertDatabaseHas('documentos', [
            'id' => $r->json('documento.id') ?? $r->json('id'),
            'financeiro_direcao' => 'a_pagar',
            'financeiro_status' => 'em_aberto',
        ]);
    }
```

- [ ] **Passo 7: Commit**

```bash
git add backend/app/Http/Requests/Empresa/FinanceiroDocumentoRequest.php \
        backend/app/Http/Controllers/Empresa/DocumentoController.php \
        backend/tests/Feature/Financeiro/InvarianteFinanceiroTest.php
git commit -m "feat(financeiro): invariante de direcao, status e liquidacao"
```

---

## Tarefa 3: Dar baixa

**Arquivos:**
- Modificar: `backend/app/Http/Controllers/Empresa/DocumentoController.php`, `backend/routes/api.php`
- Testar: `backend/tests/Feature/Financeiro/BaixaFinanceiraTest.php`

**Interfaces:**
- Consome: as colunas da Tarefa 1, a permissão `arquivos.editar`.
- Produz: `POST /api/empresa/documentos/{id}/baixa-financeira`, corpo
  `{ "liquidado_em": "YYYY-MM-DD" }` (opcional, padrão hoje). Devolve o documento atualizado.

- [ ] **Passo 1: Escrever o teste que falha**

`backend/tests/Feature/Financeiro/BaixaFinanceiraTest.php`:

```php
<?php

namespace Tests\Feature\Financeiro;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BaixaFinanceiraTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private Documento $documento;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Baixa',
            'cnpj' => '72.000.000/0001-00',
            'email' => 'baixa@exemplo.test',
        ]);

        $this->documento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato a receber',
            'status' => 'em_execucao',
            'valor_contrato' => 3000,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto',
        ]);
    }

    private function usuario(array $habilidades): User
    {
        $grupo = Grupo::forceCreate([
            'nome' => 'G' . uniqid(), 'empresa_id' => $this->empresa->id, 'ativo' => true,
        ]);
        foreach ($habilidades as $h) {
            $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $h])->id);
        }

        $u = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $u->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => false, 'grupo_id' => $grupo->id, 'ativo' => true,
        ]);
        Sanctum::actingAs($u);

        return $u;
    }

    private function h(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    public function test_criterio_5_baixa_marca_concluido_com_a_data_de_hoje(): void
    {
        $this->usuario(['arquivos.visualizar', 'arquivos.editar']);

        $this->postJson("/api/empresa/documentos/{$this->documento->id}/baixa-financeira", [], $this->h())
            ->assertOk();

        $doc = $this->documento->fresh();
        $this->assertSame('concluido', $doc->financeiro_status);
        $this->assertSame(now()->toDateString(), $doc->financeiro_liquidado_em->toDateString());
    }

    public function test_baixa_aceita_data_informada(): void
    {
        $this->usuario(['arquivos.visualizar', 'arquivos.editar']);

        $this->postJson("/api/empresa/documentos/{$this->documento->id}/baixa-financeira",
            ['liquidado_em' => '2026-07-10'], $this->h())->assertOk();

        $this->assertSame('2026-07-10', $this->documento->fresh()->financeiro_liquidado_em->toDateString());
    }

    public function test_criterio_6_a_baixa_entra_no_historico(): void
    {
        $user = $this->usuario(['arquivos.visualizar', 'arquivos.editar']);

        $this->postJson("/api/empresa/documentos/{$this->documento->id}/baixa-financeira", [], $this->h())
            ->assertOk();

        $this->assertDatabaseHas('documento_historico', [
            'documento_id' => $this->documento->id,
            'acao' => 'Baixa financeira registrada',
            'user_id' => $user->id,
        ]);
    }

    public function test_criterio_7_sem_arquivos_editar_e_403(): void
    {
        $this->usuario(['arquivos.visualizar']);

        $this->postJson("/api/empresa/documentos/{$this->documento->id}/baixa-financeira", [], $this->h())
            ->assertStatus(403);

        $this->assertSame('em_aberto', $this->documento->fresh()->financeiro_status);
    }

    public function test_documento_sem_direcao_nao_aceita_baixa(): void
    {
        // Baixar o que nao e dinheiro nao faz sentido.
        $semFinanceiro = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Documento comum',
            'status' => 'rascunho',
        ]);

        $this->usuario(['arquivos.visualizar', 'arquivos.editar']);

        $this->postJson("/api/empresa/documentos/{$semFinanceiro->id}/baixa-financeira", [], $this->h())
            ->assertStatus(422);
    }

    public function test_documento_de_outra_empresa_e_404(): void
    {
        $outra = Empresa::forceCreate([
            'razao_social' => 'Outra', 'cnpj' => '73.000.000/0001-00', 'email' => 'outra@exemplo.test',
        ]);
        $alheio = Documento::forceCreate([
            'empresa_id' => $outra->id, 'titulo' => 'Alheio', 'status' => 'rascunho',
            'valor_contrato' => 10, 'financeiro_direcao' => 'a_receber', 'financeiro_status' => 'em_aberto',
        ]);

        $this->usuario(['arquivos.visualizar', 'arquivos.editar']);

        $this->postJson("/api/empresa/documentos/{$alheio->id}/baixa-financeira", [], $this->h())
            ->assertStatus(404);
    }
}
```

- [ ] **Passo 2: Rodar e confirmar que falha**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Financeiro/BaixaFinanceiraTest.php
```

Esperado: FAIL com 404 em todos — a rota não existe.

- [ ] **Passo 3: Implementar o método**

Em `backend/app/Http/Controllers/Empresa/DocumentoController.php`:

```php
    /**
     * Marca o valor do documento como liquidado.
     *
     * E acao separada de propria: enterrar a baixa dentro do formulario de
     * edicao garante que ninguem da baixa. Esta e a acao usada toda semana.
     */
    public function baixaFinanceira(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.editar')) {
            return response()->json(['message' => 'Sem permissão para editar documentos.'], 403);
        }

        // O scope de pasta sigilosa ja limita o alcance; documento de outra
        // empresa ou de pasta bloqueada cai em 404 pelo findOrFail.
        $documento = Documento::where('empresa_id', $empresaId)->findOrFail($id);

        if ($documento->financeiro_direcao === null) {
            return response()->json([
                'message' => 'Este documento não tem valor financeiro para baixar.',
            ], 422);
        }

        $dados = $request->validate([
            'liquidado_em' => 'nullable|date',
        ], [
            'liquidado_em.date' => 'Informe uma data válida para a liquidação.',
        ]);

        $data = $dados['liquidado_em'] ?? now()->toDateString();

        $documento->forceFill([
            'financeiro_status' => 'concluido',
            'financeiro_liquidado_em' => $data,
        ])->save();

        $documento->registrarHistorico(
            'Baixa financeira registrada',
            'Liquidado em ' . \Carbon\Carbon::parse($data)->format('d/m/Y'),
            $request->user()
        );

        return response()->json(['documento' => $documento->fresh()]);
    }
```

- [ ] **Passo 4: Registrar a rota**

Em `backend/routes/api.php`, junto das demais rotas de documento do grupo `empresa`:

```php
    Route::post('documentos/{id}/baixa-financeira', [\App\Http\Controllers\Empresa\DocumentoController::class, 'baixaFinanceira']);
```

Colocar **antes** de qualquer `apiResource('documentos', ...)` que exista no mesmo grupo,
para a URI específica não ser capturada por uma rota de parâmetro.

- [ ] **Passo 5: Rodar e confirmar que passa**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Financeiro/BaixaFinanceiraTest.php
```

Esperado: OK (6 testes).

- [ ] **Passo 6: Commit**

```bash
git add backend/app/Http/Controllers/Empresa/DocumentoController.php \
        backend/routes/api.php \
        backend/tests/Feature/Financeiro/BaixaFinanceiraTest.php
git commit -m "feat(financeiro): acao de dar baixa, com registro no historico"
```

---

## Tarefa 4: Agregado do dashboard

**Arquivos:**
- Criar: `backend/app/Services/FinanceiroDocumentoService.php`
- Modificar: `backend/app/Http/Controllers/Empresa/DocumentoController.php` (`estatisticas`, ~linha 124)
- Testar: `backend/tests/Feature/Financeiro/DashboardFinanceiroTest.php`

**Interfaces:**
- Consome: `Documento` com o scope `RespeitaPastaSigilosa` já aplicado.
- Produz: `FinanceiroDocumentoService::resumo(int $empresaId): ?array` — devolve `null`
  quando a empresa não tem nenhum documento com `financeiro_direcao`, e caso contrário:
  ```php
  [
      'a_receber_em_aberto' => ['total' => '1500.50', 'documentos' => 2],
      'a_pagar_em_aberto'   => ['total' => '0.00',    'documentos' => 0],
      'liquidado_no_ciclo'  => ['total' => '800.00',  'documentos' => 1],
      'vencido_sem_baixa'   => ['total' => '500.00',  'documentos' => 1],
  ]
  ```

- [ ] **Passo 1: Escrever o teste que falha**

`backend/tests/Feature/Financeiro/DashboardFinanceiroTest.php`:

```php
<?php

namespace Tests\Feature\Financeiro;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Pasta;
use App\Models\PastaAcesso;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\PastaAcessoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DashboardFinanceiroTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        PastaAcessoService::limparCache();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Dashboard',
            'cnpj' => '74.000.000/0001-00',
            'email' => 'dashboard@exemplo.test',
        ]);
    }

    private function doc(array $extra): Documento
    {
        return Documento::forceCreate(array_merge([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Doc ' . uniqid(),
            'status' => 'em_execucao',
        ], $extra));
    }

    private function usuario(bool $owner = false): User
    {
        $grupoId = null;

        if (!$owner) {
            $grupo = Grupo::forceCreate([
                'nome' => 'G' . uniqid(), 'empresa_id' => $this->empresa->id, 'ativo' => true,
            ]);
            $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => 'arquivos.visualizar'])->id);
            $grupoId = $grupo->id;
        }

        $u = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $u->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => $owner, 'grupo_id' => $grupoId, 'ativo' => true,
        ]);

        return $u;
    }

    private function financeiro(User $user): ?array
    {
        Sanctum::actingAs($user);
        PastaAcessoService::limparCache();

        return $this->getJson('/api/empresa/documentos/estatisticas', [
            'X-Empresa-Id' => (string) $this->empresa->id,
        ])->assertOk()->json('financeiro');
    }

    public function test_criterio_11_empresa_sem_financeiro_nao_recebe_o_bloco(): void
    {
        // Sem isso, todas as empresas ganhariam um painel de quatro zeros no
        // dia do deploy — que nao ensina nada e sugere sistema quebrado.
        $this->doc(['titulo' => 'Documento comum']);

        $this->assertNull($this->financeiro($this->usuario()));
    }

    public function test_criterio_8_os_quatro_numeros_batem(): void
    {
        $this->doc(['valor_contrato' => 1000, 'financeiro_direcao' => 'a_receber', 'financeiro_status' => 'em_aberto']);
        $this->doc(['valor_contrato' => 500.50, 'financeiro_direcao' => 'a_receber', 'financeiro_status' => 'em_aberto']);
        $this->doc(['valor_contrato' => 300, 'financeiro_direcao' => 'a_pagar', 'financeiro_status' => 'em_aberto']);
        $this->doc([
            'valor_contrato' => 800, 'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'concluido', 'financeiro_liquidado_em' => now()->toDateString(),
        ]);
        // Liquidado em ciclo anterior: nao entra em liquidado_no_ciclo.
        $this->doc([
            'valor_contrato' => 9999, 'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'concluido', 'financeiro_liquidado_em' => now()->subMonths(2)->toDateString(),
        ]);

        $f = $this->financeiro($this->usuario());

        $this->assertSame('1500.50', $f['a_receber_em_aberto']['total']);
        $this->assertSame(2, $f['a_receber_em_aberto']['documentos']);
        $this->assertSame('300.00', $f['a_pagar_em_aberto']['total']);
        $this->assertSame('800.00', $f['liquidado_no_ciclo']['total']);
    }

    public function test_criterio_10_vencido_tambem_conta_em_a_receber(): void
    {
        // Sao recortes, nao categorias exclusivas. A tela precisa deixar claro.
        $this->doc([
            'valor_contrato' => 700, 'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto', 'data_vencimento' => now()->subDays(5)->toDateString(),
        ]);

        $f = $this->financeiro($this->usuario());

        $this->assertSame('700.00', $f['vencido_sem_baixa']['total']);
        $this->assertSame('700.00', $f['a_receber_em_aberto']['total']);
    }

    public function test_criterio_9_valor_em_pasta_sigilosa_nao_entra_na_soma_de_quem_nao_alcanca(): void
    {
        // Uma soma que vaza valor de pasta sigilosa e o mesmo vazamento do
        // titulo, em forma de numero.
        $sigilosa = Pasta::forceCreate([
            'empresa_id' => $this->empresa->id, 'nome' => 'Sigilosa', 'sigilosa' => true,
        ]);

        $this->doc(['valor_contrato' => 100, 'financeiro_direcao' => 'a_receber', 'financeiro_status' => 'em_aberto']);
        $this->doc([
            'valor_contrato' => 50000, 'pasta_id' => $sigilosa->id,
            'financeiro_direcao' => 'a_receber', 'financeiro_status' => 'em_aberto',
        ]);

        $semAcesso = $this->usuario();
        $comAcesso = $this->usuario();
        PastaAcesso::forceCreate(['pasta_id' => $sigilosa->id, 'user_id' => $comAcesso->id]);

        $this->assertSame('100.00', $this->financeiro($semAcesso)['a_receber_em_aberto']['total']);
        $this->assertSame('50100.00', $this->financeiro($comAcesso)['a_receber_em_aberto']['total']);
        $this->assertSame('50100.00', $this->financeiro($this->usuario(owner: true))['a_receber_em_aberto']['total']);
    }

    public function test_documento_com_direcao_e_valor_nulo_conta_como_zero(): void
    {
        // Direcao sem valor e cadastro pela metade, nao erro: conta o
        // documento, soma zero.
        $this->doc(['financeiro_direcao' => 'a_receber', 'financeiro_status' => 'em_aberto']);

        $f = $this->financeiro($this->usuario());

        $this->assertSame('0.00', $f['a_receber_em_aberto']['total']);
        $this->assertSame(1, $f['a_receber_em_aberto']['documentos']);
    }
}
```

- [ ] **Passo 2: Rodar e confirmar que falha**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Financeiro/DashboardFinanceiroTest.php
```

Esperado: FAIL — `financeiro` não existe na resposta.

- [ ] **Passo 3: Implementar o service**

`backend/app/Services/FinanceiroDocumentoService.php`:

```php
<?php

namespace App\Services;

use App\Models\Documento;

/**
 * Agregado financeiro do dashboard.
 *
 * Mora fora do DocumentoController de proposito: o controller ja passa de 1500
 * linhas, e uma agregacao que soma dinheiro merece um lugar onde caiba na
 * cabeca de quem for revisar.
 *
 * Todas as consultas passam pelo model Documento, nunca por query builder cru:
 * o scope global de pastas sigilosas precisa continuar valendo. Somar por fora
 * dele vazaria valor de pasta que a pessoa nao alcanca.
 */
class FinanceiroDocumentoService
{
    /**
     * @return array<string, array{total: string, documentos: int}>|null
     *         null quando a empresa nao tem nenhum documento com direcao.
     */
    public static function resumo(int $empresaId): ?array
    {
        $base = fn () => Documento::where('empresa_id', $empresaId)
            ->whereNotNull('financeiro_direcao');

        if (!$base()->exists()) {
            return null;
        }

        $emAberto = fn (string $direcao) => $base()
            ->where('financeiro_direcao', $direcao)
            ->where('financeiro_status', 'em_aberto');

        $liquidado = $base()
            ->where('financeiro_status', 'concluido')
            ->whereBetween('financeiro_liquidado_em', [
                now()->startOfMonth()->toDateString(),
                now()->endOfMonth()->toDateString(),
            ]);

        // Vencido e derivado, nunca coluna: em aberto com vencimento no passado.
        $vencido = $base()
            ->where('financeiro_status', 'em_aberto')
            ->whereNotNull('data_vencimento')
            ->whereDate('data_vencimento', '<', now()->toDateString());

        return [
            'a_receber_em_aberto' => self::soma($emAberto('a_receber')),
            'a_pagar_em_aberto' => self::soma($emAberto('a_pagar')),
            'liquidado_no_ciclo' => self::soma($liquidado),
            'vencido_sem_baixa' => self::soma($vencido),
        ];
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return array{total: string, documentos: int}
     */
    private static function soma($query): array
    {
        return [
            // String com duas casas: decimal em JSON vira float e perde centavo.
            'total' => number_format((float) (clone $query)->sum('valor_contrato'), 2, '.', ''),
            'documentos' => (clone $query)->count(),
        ];
    }
}
```

- [ ] **Passo 4: Ligar no endpoint**

Em `backend/app/Http/Controllers/Empresa/DocumentoController.php`, no topo:

```php
use App\Services\FinanceiroDocumentoService;
```

No `estatisticas`, acrescentar a chave ao array do `response()->json([...])`, depois de
`'criados_este_mes' => ...`:

```php
            // Null quando a empresa nao usa o financeiro; o front esconde o
            // bloco em vez de mostrar quatro zeros.
            'financeiro' => FinanceiroDocumentoService::resumo($empresaId),
```

- [ ] **Passo 5: Rodar e confirmar que passa**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Financeiro/DashboardFinanceiroTest.php
```

Esperado: OK (5 testes).

- [ ] **Passo 6: Rodar a suíte inteira**

```bash
cd backend && ./vendor/bin/phpunit
```

Esperado: verde. Critério 12.

- [ ] **Passo 7: Commit**

```bash
git add backend/app/Services/FinanceiroDocumentoService.php \
        backend/app/Http/Controllers/Empresa/DocumentoController.php \
        backend/tests/Feature/Financeiro/DashboardFinanceiroTest.php
git commit -m "feat(financeiro): resumo no dashboard, respeitando pastas sigilosas"
```

---

## Tarefa 5: Interface

**Arquivos:**
- Modificar: `frontend/src/Empresa/pages/ContratoFormPage.tsx`,
  `frontend/src/Empresa/pages/ArquivosPage.tsx`,
  `frontend/src/Empresa/pages/DashboardPage.tsx`

**Interfaces:**
- Consome: `POST /api/empresa/documentos/{id}/baixa-financeira` e a chave `financeiro` de
  `GET /api/empresa/documentos/estatisticas`.

- [ ] **Passo 1: Seção "Financeiro" no formulário do documento**

Em `ContratoFormPage.tsx`, dentro do formulário, uma seção recolhida por padrão com três
controles: direção (select com "Sem efeito financeiro" / "A receber" / "A pagar"), valor
(já existe como `valorContrato`) e status. A data de liquidação só aparece quando o status é
`concluido`.

Regra de interface que espelha a invariante do backend: escolher "Sem efeito financeiro"
limpa status e data antes de enviar. Sem isso o backend devolve 422 e o usuário não entende
por quê.

- [ ] **Passo 2: Ação "Dar baixa"**

Em `ArquivosPage.tsx`, no menu de ações do documento (o mesmo `DropdownMenu` que já tem
"Mover para pasta" e "Vincular documento"), acrescentar **"Dar baixa"**, visível somente
quando `documento.financeiro_direcao` não é nulo, `financeiro_status === 'em_aberto'` e
`temHabilidade('arquivos.editar')`.

Abre um diálogo pequeno com a data pré-preenchida em hoje e um botão "Confirmar baixa".

- [ ] **Passo 3: Cartões no dashboard**

Em `DashboardPage.tsx`, ler `estatisticas.financeiro`. Quando vier `null`, **não renderizar
nada** — nem título de seção.

Quando vier preenchido, quatro cartões: A receber em aberto, A pagar em aberto, Liquidado no
mês, Vencido sem baixa. O último em cor de alerta, usando o token `warning` do design system
(nunca cor literal). Abaixo dos cartões, uma linha de texto: *"Vencido também está contado
em 'a receber' — são recortes, não categorias separadas."* — o critério 10 existe porque essa
confusão é garantida sem o aviso.

- [ ] **Passo 4: Build**

```bash
cd frontend && npm run build
```

Esperado: build passa. Ignorar erros de `tsc --noEmit` em arquivos não tocados; eles são
pré-existentes (ver `PerfilPage.tsx`, `DocumentViewer.tsx`, `BrandingPage.tsx`).

- [ ] **Passo 5: Commit**

```bash
git add frontend/src/Empresa/pages/ContratoFormPage.tsx \
        frontend/src/Empresa/pages/ArquivosPage.tsx \
        frontend/src/Empresa/pages/DashboardPage.tsx
git commit -m "feat(financeiro): secao no formulario, acao de baixa e cartoes no dashboard"
```

---

## Tarefa 6: Verificação em staging

- [ ] **Passo 1: Suíte inteira, verde**

```bash
cd backend && ./vendor/bin/phpunit
```

- [ ] **Passo 2: Subir para staging**

```bash
git push origin worktree-dashboards-migration
```

O CI dispara `/var/www/nojuridico-staging/deploy-staging.sh`. Confirmar que terminou:

```bash
gh run list --branch worktree-dashboards-migration --limit 1
```

- [ ] **Passo 3: Conferir a migration no banco de staging**

```bash
ssh root@76.13.175.17 'mysql -u root nojuridico_staging -e "SHOW COLUMNS FROM documentos LIKE \"financeiro%\";"'
```

Esperado: as três colunas, todas nulas nos documentos existentes.

- [ ] **Passo 4: Roteiro manual em staging**

Com a conta `gestor@teste.nojuridico` na empresa TESTE QA:

1. Criar documento com valor 1.000, a receber, em aberto, vencimento ontem.
2. Conferir no dashboard: aparece em **a receber** e em **vencido**.
3. Dar baixa. Conferir que sai de vencido e entra em **liquidado no mês**.
4. Abrir o histórico do documento e confirmar a linha "Baixa financeira registrada".
5. Entrar com `leitura@teste.nojuridico` (sem `arquivos.editar`) e confirmar que a ação
   "Dar baixa" não aparece.
6. Criar documento **sem** direção e confirmar que salva normalmente.

- [ ] **Passo 5: Produção**

**Só com confirmação explícita do Hyago.** Seguir `docs/DEPLOY.md`: backup do banco antes,
conferir o dump com `Dump completed`, push para `main`, e verificar que
`bootstrap/cache/config.php` continua ausente.

---

## Auto-revisão

**Cobertura da spec:** os 12 critérios estão distribuídos — 1–4 na Tarefa 2 (mais os de
modelo na Tarefa 1), 5–7 na Tarefa 3, 8–11 na Tarefa 4, 12 na Tarefa 4 passo 6. A regra
"o bloco só aparece quando há o que mostrar" está no critério 11 e no passo 3 da Tarefa 5.

**Consistência de tipos:** `FinanceiroDocumentoService::resumo()` devolve `?array` e o
controller passa direto para o JSON; o front trata `null`. `total` é string de duas casas em
todos os pontos — decimal em JSON viraria float e perderia centavo.

**Ponto de atenção herdado:** o passo 4 da Tarefa 2 chama atenção para o array montado campo
a campo em `store`/`update`. Foi exatamente assim que `destinatarios_extras` foi validado e
nunca persistido, e o passo 6 existe para pegar isso com teste, não com olho.
