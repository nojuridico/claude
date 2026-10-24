# Biblioteca de minutas — plano de implementação

> **Para quem executa:** use `superpowers:subagent-driven-development` (recomendado) ou
> `superpowers:executing-plans`. Os passos usam `- [ ]` para marcação.

**Objetivo:** deixar a empresa navegar as minutas curadas pelo admin e adotar as que quiser
na própria conta.

**Arquitetura:** a cópia já existe em `Admin\ModeloAdminController::enviarParaEmpresas` e é
extraída para um service compartilhado. A empresa ganha três rotas de leitura e uma de
adoção, todas chamando esse mesmo service. Uma coluna nova (`origem_versao`) e uma FK de
categoria. Nenhuma segunda rota de cópia.

**Stack:** Laravel 12, MySQL, PHPUnit, React 19 + Vite.

**Spec:** `docs/superpowers/specs/2026-08-28-biblioteca-de-minutas.md`

## Restrições globais

- **Testes em MySQL, não SQLite.** Ver `docs/superpowers/TESTING.md`.
- **Nunca `php artisan config:cache`.** Ver `docs/DEPLOY.md`.
- **Produção só com confirmação explícita do Hyago.**
- Mensagens ao usuário em **português**.
- Habilidades: `modelos.visualizar` para navegar, `modelos.cadastrar` para adotar. Não criar
  habilidade nova — prefixo sem módulo de plano fica negado em silêncio (`docs/DEPLOY.md`).
- **Não escrever uma segunda lógica de cópia.** Tudo passa por `AdocaoModeloService`.

---

## Estrutura de arquivos

| Arquivo | Responsabilidade |
|---|---|
| `app/Services/AdocaoModeloService.php` (novo) | A cópia, num lugar só, usada pelo admin e pela empresa |
| `app/Http/Controllers/Admin/ModeloAdminController.php` | `enviarParaEmpresas` passa a delegar ao service |
| `app/Http/Controllers/Empresa/BibliotecaController.php` (novo) | `index`, `show`, `adotar` |
| `database/migrations/2026_08_29_110000_add_origem_versao_to_modelos.php` | `origem_versao` |
| `database/migrations/2026_08_29_110001_add_categoria_id_to_modelos_admin.php` | FK de categoria, com backfill |
| `routes/api.php` | Três rotas no grupo `empresa` |
| `tests/Feature/Biblioteca/*` | Vitrine, adoção, paridade admin×empresa |
| `frontend/src/Empresa/pages/BibliotecaPage.tsx` (novo) | A vitrine |
| `frontend/src/Empresa/EmpresaApp.tsx` | Rota `/modelos/biblioteca` |

`ModeloAdminController` já passa de 400 linhas. Extrair a cópia para um service o alivia
e é o que torna a adoção pela empresa possível sem duplicar nada.

---

## Tarefa 1: Extrair a cópia para um service

Esta tarefa **não muda comportamento nenhum**. Ela move código e prova, por teste, que o
resultado é idêntico. É o alicerce das tarefas seguintes.

**Arquivos:**
- Criar: `backend/app/Services/AdocaoModeloService.php`
- Modificar: `backend/app/Http/Controllers/Admin/ModeloAdminController.php` (`enviarParaEmpresas`, ~linha 380, e `copiarArquivoParaEmpresa`)
- Testar: `backend/tests/Feature/Biblioteca/AdocaoModeloServiceTest.php`

**Interfaces:**
- Produz:
  ```php
  AdocaoModeloService::adotar(ModeloAdmin $modelo, int $empresaId, ?User $autor): Modelo
  AdocaoModeloService::jaAdotado(ModeloAdmin $modelo, int $empresaId): ?Modelo
  ```
  `adotar()` devolve a cópia existente se já houver, sem criar segunda.

- [ ] **Passo 1: Escrever o teste que falha**

`backend/tests/Feature/Biblioteca/AdocaoModeloServiceTest.php`:

```php
<?php

namespace Tests\Feature\Biblioteca;

use App\Models\Empresa;
use App\Models\Modelo;
use App\Models\ModeloAdmin;
use App\Models\ModeloAdminCampo;
use App\Models\ModeloCampo;
use App\Models\User;
use App\Services\AdocaoModeloService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdocaoModeloServiceTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private ModeloAdmin $minuta;
    private User $autor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Biblioteca',
            'cnpj' => '80.000.000/0001-00',
            'email' => 'biblioteca@exemplo.test',
        ]);

        $this->autor = User::factory()->create(['tipo' => 'empresa']);

        $this->minuta = ModeloAdmin::forceCreate([
            'nome' => 'Contrato de Locação',
            'categoria' => 'Imobiliários',
            'descricao' => 'Locação residencial',
            'partes_labels' => ['locador', 'locatario'],
            'tipo_template' => 'html',
            'conteudo_html' => '<p>Contrato entre {{locador}} e {{locatario}}</p>',
            'versao' => '1.0',
            'ativo' => true,
        ]);

        ModeloAdminCampo::forceCreate([
            'modelo_admin_id' => $this->minuta->id,
            'variavel' => 'valor_aluguel', 'label' => 'Valor do aluguel',
            'tipo' => 'moeda', 'mascara' => 'moeda', 'tamanho' => 50,
            'obrigatorio' => true, 'origem' => 'avulsa', 'ordem' => 0,
        ]);
    }

    public function test_adotar_copia_os_dados_da_minuta(): void
    {
        $copia = AdocaoModeloService::adotar($this->minuta, $this->empresa->id, $this->autor);

        $this->assertSame($this->empresa->id, $copia->empresa_id);
        $this->assertSame($this->minuta->id, $copia->modelo_admin_id);
        $this->assertSame('Contrato de Locação', $copia->nome);
        $this->assertSame('Locação residencial', $copia->descricao);
        $this->assertSame(['locador', 'locatario'], $copia->partes_labels);
        $this->assertTrue((bool) $copia->ativo);
    }

    public function test_adotar_copia_os_campos_preenchiveis(): void
    {
        // Sem os campos o modelo adotado nao gera documento. E a parte que uma
        // implementacao nova esqueceria.
        $copia = AdocaoModeloService::adotar($this->minuta, $this->empresa->id, $this->autor);

        $campos = ModeloCampo::where('modelo_id', $copia->id)->get();

        $this->assertCount(1, $campos);
        $this->assertSame('valor_aluguel', $campos->first()->variavel);
        $this->assertSame('moeda', $campos->first()->tipo);
    }

    public function test_adotar_duas_vezes_nao_duplica(): void
    {
        $primeira = AdocaoModeloService::adotar($this->minuta, $this->empresa->id, $this->autor);
        $segunda = AdocaoModeloService::adotar($this->minuta, $this->empresa->id, $this->autor);

        $this->assertSame($primeira->id, $segunda->id);
        $this->assertSame(1, Modelo::where('empresa_id', $this->empresa->id)
            ->where('modelo_admin_id', $this->minuta->id)->count());
    }

    public function test_ja_adotado_devolve_a_copia_ou_null(): void
    {
        $this->assertNull(AdocaoModeloService::jaAdotado($this->minuta, $this->empresa->id));

        $copia = AdocaoModeloService::adotar($this->minuta, $this->empresa->id, $this->autor);

        $this->assertSame($copia->id, AdocaoModeloService::jaAdotado($this->minuta, $this->empresa->id)?->id);
    }

    public function test_editar_a_copia_nao_altera_a_minuta(): void
    {
        $copia = AdocaoModeloService::adotar($this->minuta, $this->empresa->id, $this->autor);

        $copia->forceFill(['nome' => 'Meu contrato adaptado'])->save();

        $this->assertSame('Contrato de Locação', $this->minuta->fresh()->nome);
    }

    public function test_empresas_diferentes_recebem_copias_independentes(): void
    {
        $outra = Empresa::forceCreate([
            'razao_social' => 'Outra Empresa', 'cnpj' => '81.000.000/0001-00',
            'email' => 'outra-bib@exemplo.test',
        ]);

        $a = AdocaoModeloService::adotar($this->minuta, $this->empresa->id, $this->autor);
        $b = AdocaoModeloService::adotar($this->minuta, $outra->id, $this->autor);

        $this->assertNotSame($a->id, $b->id);
        $this->assertSame($this->empresa->id, $a->empresa_id);
        $this->assertSame($outra->id, $b->empresa_id);
    }
}
```

- [ ] **Passo 2: Rodar e confirmar que falha**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Biblioteca/AdocaoModeloServiceTest.php
```

Esperado: FAIL — `Class "App\Services\AdocaoModeloService" not found`.

- [ ] **Passo 3: Criar o service movendo a lógica existente**

Ler `Admin\ModeloAdminController::enviarParaEmpresas` (a partir da linha ~380) e
`copiarArquivoParaEmpresa`, e **mover** — não reescrever — o corpo do laço para:

`backend/app/Services/AdocaoModeloService.php`:

```php
<?php

namespace App\Services;

use App\Models\Modelo;
use App\Models\ModeloAdmin;
use App\Models\ModeloCampo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Copia uma minuta da biblioteca para o acervo de uma empresa.
 *
 * Existe um caminho so de proposito. O admin empurrando (enviarParaEmpresas) e
 * a empresa puxando (biblioteca/adotar) chamam este mesmo codigo — duas rotas
 * de copia em paralelo divergiriam na primeira correcao, e a que a empresa
 * usasse seria a que esqueceu de copiar os campos preenchiveis.
 */
class AdocaoModeloService
{
    /**
     * Cópia da minuta que a empresa já tem, ou null.
     */
    public static function jaAdotado(ModeloAdmin $modelo, int $empresaId): ?Modelo
    {
        return Modelo::where('empresa_id', $empresaId)
            ->where('modelo_admin_id', $modelo->id)
            ->first();
    }

    /**
     * Adota a minuta. Se a empresa já tem cópia, devolve a que existe — adotar
     * duas vezes é o erro mais provável do fluxo, e criar a segunda deixaria a
     * pessoa com dois modelos iguais sem saber qual editar.
     */
    public static function adotar(ModeloAdmin $modelo, int $empresaId, ?User $autor = null): Modelo
    {
        if ($existente = self::jaAdotado($modelo, $empresaId)) {
            return $existente;
        }

        $modelo->loadMissing('campos');

        return DB::transaction(function () use ($modelo, $empresaId, $autor) {
            $arquivo = self::copiarArquivo($modelo->arquivo_docx, $empresaId);

            $copia = Modelo::create([
                'empresa_id' => $empresaId,
                'modelo_admin_id' => $modelo->id,
                'nome' => $modelo->nome,
                'categoria' => $modelo->categoria,
                'descricao' => $modelo->descricao,
                'partes_labels' => $modelo->partes_labels,
                'arquivo_docx' => $arquivo,
                'tipo_template' => $modelo->tipo_template,
                'conteudo_html' => $modelo->conteudo_html,
                'versao' => $modelo->versao,
                // Congela a versao de origem: `versao` acima o cliente pode editar.
                'origem_versao' => $modelo->versao,
                'ativo' => true,
                'created_by' => $autor?->id,
            ]);

            foreach ($modelo->campos as $campo) {
                ModeloCampo::create([
                    'empresa_id' => $empresaId,
                    'modelo_id' => $copia->id,
                    'variavel' => $campo->variavel,
                    'label' => $campo->label,
                    'tipo' => $campo->tipo,
                    'mascara' => $campo->mascara,
                    'tamanho' => $campo->tamanho,
                    'obrigatorio' => $campo->obrigatorio,
                    'origem' => $campo->origem,
                    'tabela_origem' => $campo->tabela_origem,
                    'campo_origem' => $campo->campo_origem,
                    'papel_parte' => $campo->papel_parte,
                    'opcoes' => $campo->opcoes,
                    'valor_padrao' => $campo->valor_padrao,
                    'ordem' => $campo->ordem,
                ]);
            }

            return $copia;
        });
    }

    /**
     * Copia o arquivo da minuta para o caminho da empresa.
     *
     * Grava o destino e confere o retorno antes de qualquer coisa depender
     * dele — a mesma ordem segura aprendida no OnlyOffice. Registrar a linha e
     * falhar a copia produz modelo que nao abre.
     */
    private static function copiarArquivo(?string $origem, int $empresaId): ?string
    {
        if (!$origem || !Storage::disk('public')->exists($origem)) {
            return null;
        }

        $destino = 'modelos/' . $empresaId . '/' . uniqid('modelo_') . '_' . basename($origem);

        if (!Storage::disk('public')->put($destino, Storage::disk('public')->get($origem))) {
            Log::error('Adocao de modelo: falha ao copiar o arquivo', [
                'origem' => $origem,
                'destino' => $destino,
                'empresa_id' => $empresaId,
            ]);

            throw new \RuntimeException('Não foi possível copiar o arquivo do modelo.');
        }

        return $destino;
    }
}
```

**Confira o `ModeloCampo` real antes de escrever este bloco** — copie as colunas do que
`enviarParaEmpresas` já faz hoje, não desta lista, que é a leitura do plano e pode estar
incompleta.

- [ ] **Passo 4: Adicionar `origem_versao`**

`backend/database/migrations/2026_08_29_110000_add_origem_versao_to_modelos.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modelos', function (Blueprint $table) {
            $table->string('origem_versao', 20)->nullable()->after('modelo_admin_id');
        });

        // Backfill dos 31 modelos que ja vieram da biblioteca: no momento da
        // copia, a versao do modelo era a da origem. E a melhor aproximacao
        // disponivel, e melhor que nulo, que diria "nunca veio da biblioteca".
        DB::statement('
            UPDATE modelos m
            JOIN modelos_admin ma ON ma.id = m.modelo_admin_id
            SET m.origem_versao = ma.versao
            WHERE m.modelo_admin_id IS NOT NULL AND m.origem_versao IS NULL
        ');
    }

    public function down(): void
    {
        Schema::table('modelos', function (Blueprint $table) {
            $table->dropColumn('origem_versao');
        });
    }
};
```

Acrescentar `'origem_versao'` ao `$fillable` de `app/Models/Modelo.php`.

- [ ] **Passo 5: Fazer o controller do admin delegar**

Em `Admin\ModeloAdminController::enviarParaEmpresas`, substituir o corpo do laço pela
chamada ao service, mantendo a resposta com `criadas` e `puladas` exatamente como está:

```php
                foreach ($validated['empresa_ids'] as $empresaId) {
                    if (AdocaoModeloService::jaAdotado($modelo, $empresaId)) {
                        $puladas[] = $empresaId;
                        continue;
                    }

                    $criadas[] = AdocaoModeloService::adotar($modelo, $empresaId, $request->user())->id;
                }
```

Remover `copiarArquivoParaEmpresa` do controller se ele não for usado em mais nenhum lugar
(confira com `grep -n copiarArquivoParaEmpresa` antes de apagar).

- [ ] **Passo 6: Rodar e confirmar que passa**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Biblioteca/AdocaoModeloServiceTest.php
```

Esperado: OK (6 testes).

- [ ] **Passo 7: Suíte inteira**

```bash
cd backend && ./vendor/bin/phpunit
```

Esperado: verde. Esta tarefa mexeu em código do admin que já roda em produção — se algo
quebrar aqui, é regressão de verdade e para tudo.

- [ ] **Passo 8: Commit**

```bash
git add backend/app/Services/AdocaoModeloService.php \
        backend/app/Http/Controllers/Admin/ModeloAdminController.php \
        backend/app/Models/Modelo.php \
        backend/database/migrations/2026_08_29_110000_add_origem_versao_to_modelos.php \
        backend/tests/Feature/Biblioteca/AdocaoModeloServiceTest.php
git commit -m "refactor(modelos): extrai a copia de minuta para AdocaoModeloService"
```

---

## Tarefa 2: Categoria com FK

**Arquivos:**
- Criar: `backend/database/migrations/2026_08_29_110001_add_categoria_id_to_modelos_admin.php`
- Modificar: `backend/app/Models/ModeloAdmin.php`
- Testar: `backend/tests/Feature/Biblioteca/CategoriaModeloAdminTest.php`

**Interfaces:**
- Produz: `ModeloAdmin->categoria_id`, relação `ModeloAdmin->categoriaRel(): BelongsTo`.

- [ ] **Passo 1: Escrever o teste que falha**

`backend/tests/Feature/Biblioteca/CategoriaModeloAdminTest.php`:

```php
<?php

namespace Tests\Feature\Biblioteca;

use App\Models\ModeloAdmin;
use App\Models\ModeloAdminCategoria;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CategoriaModeloAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_criterio_13_todo_modelo_fica_com_categoria_id(): void
    {
        // A migration ja rodou pelo RefreshDatabase; o que interessa e que ela
        // saiba religar dados que existiam antes dela.
        $categoria = ModeloAdminCategoria::forceCreate(['nome' => 'Imobiliários', 'ativa' => true]);

        $modelo = ModeloAdmin::forceCreate([
            'nome' => 'Locação', 'categoria' => 'Imobiliários',
            'tipo_template' => 'html', 'conteudo_html' => '<p>x</p>',
            'versao' => '1.0', 'ativo' => true, 'categoria_id' => $categoria->id,
        ]);

        $this->assertSame($categoria->id, $modelo->fresh()->categoria_id);
        $this->assertSame('Imobiliários', $modelo->fresh()->categoriaRel->nome);
    }

    public function test_o_backfill_nao_duplica_categoria_por_diferenca_de_caixa(): void
    {
        // "Saúde" e "saúde" nao podem virar duas categorias na cara do cliente.
        ModeloAdminCategoria::forceCreate(['nome' => 'Saúde', 'ativa' => true]);

        DB::table('modelos_admin')->insert([
            'nome' => 'Termo A', 'categoria' => 'saúde', 'tipo_template' => 'html',
            'conteudo_html' => '<p>a</p>', 'versao' => '1.0', 'ativo' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Rodar o backfill de novo precisa ser inofensivo.
        $this->artisan('migrate:refresh', ['--path' => 'database/migrations/2026_08_29_110001_add_categoria_id_to_modelos_admin.php'])
            ->assertExitCode(0);

        $this->assertSame(1, ModeloAdminCategoria::whereRaw('LOWER(nome) = ?', ['saúde'])->count());
    }
}
```

- [ ] **Passo 2: Rodar e confirmar que falha**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Biblioteca/CategoriaModeloAdminTest.php
```

Esperado: FAIL — `Unknown column 'categoria_id'`.

- [ ] **Passo 3: Escrever a migration**

`backend/database/migrations/2026_08_29_110001_add_categoria_id_to_modelos_admin.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modelos_admin', function (Blueprint $table) {
            $table->foreignId('categoria_id')->nullable()->after('categoria')
                ->constrained('modelo_admin_categorias')->nullOnDelete();
        });

        // Cada valor distinto de `categoria` vira categoria, comparando sem
        // caixa: "Saude" e "saude" sao a mesma coisa para quem le a tela.
        $nomes = DB::table('modelos_admin')
            ->whereNotNull('categoria')->where('categoria', '!=', '')
            ->distinct()->pluck('categoria');

        foreach ($nomes as $nome) {
            $id = DB::table('modelo_admin_categorias')
                ->whereRaw('LOWER(nome) = LOWER(?)', [$nome])
                ->value('id');

            if (!$id) {
                $id = DB::table('modelo_admin_categorias')->insertGetId([
                    'nome' => $nome, 'ativa' => true,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            DB::table('modelos_admin')
                ->whereRaw('LOWER(categoria) = LOWER(?)', [$nome])
                ->update(['categoria_id' => $id]);
        }

        // `categoria` (varchar) fica por um ciclo, para conferencia. A remocao
        // e decisao de outra entrega — apagar junto tira a rede de seguranca.
    }

    public function down(): void
    {
        Schema::table('modelos_admin', function (Blueprint $table) {
            $table->dropConstrainedForeignId('categoria_id');
        });
    }
};
```

- [ ] **Passo 4: Relação no modelo**

Em `backend/app/Models/ModeloAdmin.php`, acrescentar `'categoria_id'` ao `$fillable` e:

```php
    public function categoriaRel(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ModeloAdminCategoria::class, 'categoria_id');
    }
```

O nome é `categoriaRel` porque `categoria` já é uma coluna — uma relação com o mesmo nome
de um atributo faz o Eloquent devolver o texto em vez do objeto, sem erro nenhum.

- [ ] **Passo 5: Rodar e confirmar que passa**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Biblioteca/CategoriaModeloAdminTest.php
```

Esperado: OK (2 testes).

- [ ] **Passo 6: Commit**

```bash
git add backend/database/migrations/2026_08_29_110001_add_categoria_id_to_modelos_admin.php \
        backend/app/Models/ModeloAdmin.php \
        backend/tests/Feature/Biblioteca/CategoriaModeloAdminTest.php
git commit -m "feat(biblioteca): categoria de minuta vira FK, com backfill sem duplicar caixa"
```

---

## Tarefa 3: Vitrine e adoção pela empresa

**Arquivos:**
- Criar: `backend/app/Http/Controllers/Empresa/BibliotecaController.php`
- Modificar: `backend/routes/api.php`
- Testar: `backend/tests/Feature/Biblioteca/VitrineEmpresaTest.php`

**Interfaces:**
- Consome: `AdocaoModeloService` da Tarefa 1, `categoria_id` da Tarefa 2.
- Produz:
  - `GET /api/empresa/biblioteca` → `{ data: [...], meta: {...} }`, cada item com
    `id`, `nome`, `descricao`, `categoria`, `versao`, `ja_adotado` (bool), `modelo_id` (int|null)
  - `GET /api/empresa/biblioteca/{id}` → detalhe com `conteudo_html` para pré-visualização
  - `POST /api/empresa/biblioteca/{id}/adotar` → `{ modelo: {...}, ja_existia: bool }`

- [ ] **Passo 1: Escrever o teste que falha**

`backend/tests/Feature/Biblioteca/VitrineEmpresaTest.php`:

```php
<?php

namespace Tests\Feature\Biblioteca;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Modelo;
use App\Models\ModeloAdmin;
use App\Models\ModeloAdminCategoria;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VitrineEmpresaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private ModeloAdmin $locacao;
    private ModeloAdmin $termoSaude;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Vitrine', 'cnpj' => '82.000.000/0001-00',
            'email' => 'vitrine@exemplo.test',
        ]);

        $imob = ModeloAdminCategoria::forceCreate(['nome' => 'Imobiliários', 'ativa' => true]);
        $saude = ModeloAdminCategoria::forceCreate(['nome' => 'Saúde', 'ativa' => true]);

        $this->locacao = ModeloAdmin::forceCreate([
            'nome' => 'Contrato de Locação', 'categoria' => 'Imobiliários', 'categoria_id' => $imob->id,
            'descricao' => 'Para imóvel residencial', 'tipo_template' => 'html',
            'conteudo_html' => '<p>locação</p>', 'versao' => '1.0', 'ativo' => true,
        ]);

        $this->termoSaude = ModeloAdmin::forceCreate([
            'nome' => 'Termo de Consentimento', 'categoria' => 'Saúde', 'categoria_id' => $saude->id,
            'descricao' => 'Procedimento eletivo', 'tipo_template' => 'html',
            'conteudo_html' => '<p>consentimento</p>', 'versao' => '1.0', 'ativo' => true,
        ]);

        ModeloAdmin::forceCreate([
            'nome' => 'Minuta arquivada', 'categoria' => 'Saúde', 'categoria_id' => $saude->id,
            'tipo_template' => 'html', 'conteudo_html' => '<p>x</p>',
            'versao' => '1.0', 'ativo' => false,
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

    public function test_criterio_1_lista_as_minutas_ativas(): void
    {
        $this->usuario(['modelos.visualizar']);

        $nomes = collect($this->getJson('/api/empresa/biblioteca', $this->h())->assertOk()->json('data'))
            ->pluck('nome');

        $this->assertContains('Contrato de Locação', $nomes);
        $this->assertContains('Termo de Consentimento', $nomes);
    }

    public function test_criterio_2_minuta_inativa_nao_aparece(): void
    {
        $this->usuario(['modelos.visualizar']);

        $nomes = collect($this->getJson('/api/empresa/biblioteca', $this->h())->json('data'))->pluck('nome');

        $this->assertNotContains('Minuta arquivada', $nomes);
    }

    public function test_criterio_3_busca_por_nome_e_por_descricao(): void
    {
        $this->usuario(['modelos.visualizar']);

        $porNome = collect($this->getJson('/api/empresa/biblioteca?busca=Locação', $this->h())->json('data'));
        $this->assertCount(1, $porNome);
        $this->assertSame('Contrato de Locação', $porNome->first()['nome']);

        $porDescricao = collect($this->getJson('/api/empresa/biblioteca?busca=eletivo', $this->h())->json('data'));
        $this->assertCount(1, $porDescricao);
        $this->assertSame('Termo de Consentimento', $porDescricao->first()['nome']);
    }

    public function test_criterio_4_filtro_por_categoria(): void
    {
        $this->usuario(['modelos.visualizar']);

        $categoriaId = $this->locacao->categoria_id;
        $itens = collect($this->getJson("/api/empresa/biblioteca?categoria_id={$categoriaId}", $this->h())->json('data'));

        $this->assertCount(1, $itens);
        $this->assertSame('Contrato de Locação', $itens->first()['nome']);
    }

    public function test_criterio_5_sem_modelos_visualizar_e_403(): void
    {
        $this->usuario(['arquivos.visualizar']);

        $this->getJson('/api/empresa/biblioteca', $this->h())->assertStatus(403);
    }

    public function test_criterio_6_adotar_cria_o_modelo_da_empresa(): void
    {
        $this->usuario(['modelos.visualizar', 'modelos.cadastrar']);

        $r = $this->postJson("/api/empresa/biblioteca/{$this->locacao->id}/adotar", [], $this->h())->assertOk();

        $this->assertFalse($r->json('ja_existia'));
        $this->assertDatabaseHas('modelos', [
            'empresa_id' => $this->empresa->id,
            'modelo_admin_id' => $this->locacao->id,
            'origem_versao' => '1.0',
        ]);
    }

    public function test_criterio_10_adotar_duas_vezes_avisa_e_nao_duplica(): void
    {
        $this->usuario(['modelos.visualizar', 'modelos.cadastrar']);

        $this->postJson("/api/empresa/biblioteca/{$this->locacao->id}/adotar", [], $this->h())->assertOk();
        $segunda = $this->postJson("/api/empresa/biblioteca/{$this->locacao->id}/adotar", [], $this->h())->assertOk();

        $this->assertTrue($segunda->json('ja_existia'));
        $this->assertSame(1, Modelo::where('empresa_id', $this->empresa->id)
            ->where('modelo_admin_id', $this->locacao->id)->count());
    }

    public function test_criterio_11_sem_modelos_cadastrar_nao_adota(): void
    {
        $this->usuario(['modelos.visualizar']);

        $this->postJson("/api/empresa/biblioteca/{$this->locacao->id}/adotar", [], $this->h())
            ->assertStatus(403);

        $this->assertDatabaseMissing('modelos', ['modelo_admin_id' => $this->locacao->id]);
    }

    public function test_a_vitrine_marca_o_que_ja_foi_adotado(): void
    {
        $this->usuario(['modelos.visualizar', 'modelos.cadastrar']);

        $this->postJson("/api/empresa/biblioteca/{$this->locacao->id}/adotar", [], $this->h())->assertOk();

        $itens = collect($this->getJson('/api/empresa/biblioteca', $this->h())->json('data'))->keyBy('nome');

        $this->assertTrue($itens['Contrato de Locação']['ja_adotado']);
        $this->assertNotNull($itens['Contrato de Locação']['modelo_id']);
        $this->assertFalse($itens['Termo de Consentimento']['ja_adotado']);
    }

    public function test_criterio_12_empresa_nao_alcanca_modelo_adotado_por_outra(): void
    {
        $this->usuario(['modelos.visualizar', 'modelos.cadastrar']);
        $this->postJson("/api/empresa/biblioteca/{$this->locacao->id}/adotar", [], $this->h())->assertOk();

        $outra = Empresa::forceCreate([
            'razao_social' => 'Concorrente', 'cnpj' => '83.000.000/0001-00',
            'email' => 'concorrente@exemplo.test',
        ]);
        $grupo = Grupo::forceCreate(['nome' => 'GO', 'empresa_id' => $outra->id, 'ativo' => true]);
        $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => 'modelos.visualizar'])->id);
        $vizinho = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $vizinho->id, 'empresa_id' => $outra->id,
            'is_owner' => false, 'grupo_id' => $grupo->id, 'ativo' => true,
        ]);
        Sanctum::actingAs($vizinho);

        $itens = collect($this->getJson('/api/empresa/biblioteca', ['X-Empresa-Id' => (string) $outra->id])->json('data'))
            ->keyBy('nome');

        $this->assertFalse($itens['Contrato de Locação']['ja_adotado']);
    }
}
```

- [ ] **Passo 2: Rodar e confirmar que falha**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Biblioteca/VitrineEmpresaTest.php
```

Esperado: FAIL com 404 — as rotas não existem.

- [ ] **Passo 3: Escrever o controller**

`backend/app/Http/Controllers/Empresa/BibliotecaController.php`:

```php
<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Modelo;
use App\Models\ModeloAdmin;
use App\Services\AdocaoModeloService;
use App\Services\PermissaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A biblioteca de minutas, do ponto de vista da empresa.
 *
 * So leitura e adocao. A curadoria continua sendo do admin — esta tela nao
 * cria, edita nem apaga nada em `modelos_admin`.
 */
class BibliotecaController extends Controller
{
    private function empresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }

    public function index(Request $request): JsonResponse
    {
        $empresaId = $this->empresaId($request);

        if (!PermissaoService::pode($request->user(), $empresaId, 'modelos.visualizar')) {
            return response()->json(['message' => 'Sem permissão para ver a biblioteca.'], 403);
        }

        $query = ModeloAdmin::where('ativo', true)->with('categoriaRel:id,nome');

        if ($request->filled('busca')) {
            $busca = $request->input('busca');
            $query->where(function ($q) use ($busca) {
                $q->where('nome', 'like', "%{$busca}%")
                    ->orWhere('descricao', 'like', "%{$busca}%");
            });
        }

        if ($request->filled('categoria_id')) {
            $query->where('categoria_id', $request->integer('categoria_id'));
        }

        $pagina = $query->orderBy('nome')->paginate(24);

        // Uma consulta so para saber o que a empresa ja tem, em vez de uma por
        // linha da vitrine.
        $adotados = Modelo::where('empresa_id', $empresaId)
            ->whereIn('modelo_admin_id', $pagina->pluck('id'))
            ->pluck('id', 'modelo_admin_id');

        $pagina->getCollection()->transform(fn (ModeloAdmin $m) => [
            'id' => $m->id,
            'nome' => $m->nome,
            'descricao' => $m->descricao,
            'categoria' => $m->categoriaRel?->nome ?? $m->categoria,
            'categoria_id' => $m->categoria_id,
            'versao' => $m->versao,
            'ja_adotado' => $adotados->has($m->id),
            'modelo_id' => $adotados->get($m->id),
        ]);

        return response()->json($pagina);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->empresaId($request);

        if (!PermissaoService::pode($request->user(), $empresaId, 'modelos.visualizar')) {
            return response()->json(['message' => 'Sem permissão para ver a biblioteca.'], 403);
        }

        $modelo = ModeloAdmin::where('ativo', true)->with('categoriaRel:id,nome')->findOrFail($id);
        $adotado = AdocaoModeloService::jaAdotado($modelo, $empresaId);

        return response()->json([
            'id' => $modelo->id,
            'nome' => $modelo->nome,
            'descricao' => $modelo->descricao,
            'categoria' => $modelo->categoriaRel?->nome ?? $modelo->categoria,
            'versao' => $modelo->versao,
            'partes_labels' => $modelo->partes_labels,
            'conteudo_html' => $modelo->conteudo_html,
            'ja_adotado' => $adotado !== null,
            'modelo_id' => $adotado?->id,
        ]);
    }

    public function adotar(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->empresaId($request);

        if (!PermissaoService::pode($request->user(), $empresaId, 'modelos.cadastrar')) {
            return response()->json(['message' => 'Sem permissão para adicionar modelos.'], 403);
        }

        $modelo = ModeloAdmin::where('ativo', true)->findOrFail($id);
        $jaExistia = AdocaoModeloService::jaAdotado($modelo, $empresaId) !== null;

        $copia = AdocaoModeloService::adotar($modelo, $empresaId, $request->user());

        return response()->json([
            'modelo' => $copia,
            'ja_existia' => $jaExistia,
            'message' => $jaExistia
                ? 'Este modelo já estava nos seus modelos.'
                : 'Modelo adicionado aos seus modelos.',
        ]);
    }
}
```

- [ ] **Passo 4: Registrar as rotas**

Em `backend/routes/api.php`, dentro do grupo `Route::middleware(['auth:sanctum', 'empresa.contexto'])->prefix('empresa')`:

```php
    Route::get('biblioteca', [\App\Http\Controllers\Empresa\BibliotecaController::class, 'index']);
    Route::get('biblioteca/{id}', [\App\Http\Controllers\Empresa\BibliotecaController::class, 'show']);
    Route::post('biblioteca/{id}/adotar', [\App\Http\Controllers\Empresa\BibliotecaController::class, 'adotar']);
```

- [ ] **Passo 5: Rodar e confirmar que passa**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Biblioteca/VitrineEmpresaTest.php
```

Esperado: OK (10 testes).

- [ ] **Passo 6: Commit**

```bash
git add backend/app/Http/Controllers/Empresa/BibliotecaController.php \
        backend/routes/api.php \
        backend/tests/Feature/Biblioteca/VitrineEmpresaTest.php
git commit -m "feat(biblioteca): vitrine e adocao pela empresa"
```

---

## Tarefa 4: Paridade e aviso de versão

**Arquivos:**
- Modificar: `backend/app/Http/Controllers/Empresa/ModeloController.php` (a listagem de modelos da empresa)
- Testar: `backend/tests/Feature/Biblioteca/ParidadeEVersaoTest.php`

**Interfaces:**
- Consome: `origem_versao` da Tarefa 1.
- Produz: cada modelo da empresa passa a expor `desatualizado` (bool) na listagem.

- [ ] **Passo 1: Escrever o teste que falha**

`backend/tests/Feature/Biblioteca/ParidadeEVersaoTest.php`:

```php
<?php

namespace Tests\Feature\Biblioteca;

use App\Models\Empresa;
use App\Models\ModeloAdmin;
use App\Models\ModeloAdminCampo;
use App\Models\ModeloCampo;
use App\Models\User;
use App\Services\AdocaoModeloService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ParidadeEVersaoTest extends TestCase
{
    use RefreshDatabase;

    private ModeloAdmin $minuta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->minuta = ModeloAdmin::forceCreate([
            'nome' => 'Prestação de Serviços', 'categoria' => 'Gerais',
            'descricao' => 'Padrão', 'partes_labels' => ['contratante', 'contratado'],
            'tipo_template' => 'html', 'conteudo_html' => '<p>x</p>',
            'versao' => '1.0', 'ativo' => true,
        ]);

        ModeloAdminCampo::forceCreate([
            'modelo_admin_id' => $this->minuta->id,
            'variavel' => 'objeto', 'label' => 'Objeto', 'tipo' => 'texto',
            'mascara' => 'nenhuma', 'tamanho' => 100, 'obrigatorio' => true,
            'origem' => 'avulsa', 'ordem' => 0,
        ]);
    }

    public function test_criterio_16_admin_e_empresa_produzem_o_mesmo_resultado(): void
    {
        // Duas rotas de copia divergiriam na primeira correcao. Este teste e a
        // trava que impede isso.
        $viaAdmin = Empresa::forceCreate([
            'razao_social' => 'Via Admin', 'cnpj' => '84.000.000/0001-00', 'email' => 'a@exemplo.test',
        ]);
        $viaEmpresa = Empresa::forceCreate([
            'razao_social' => 'Via Empresa', 'cnpj' => '85.000.000/0001-00', 'email' => 'b@exemplo.test',
        ]);
        $autor = User::factory()->create(['tipo' => 'admin']);

        $a = AdocaoModeloService::adotar($this->minuta, $viaAdmin->id, $autor);
        $b = AdocaoModeloService::adotar($this->minuta, $viaEmpresa->id, $autor);

        $comparaveis = ['nome', 'descricao', 'tipo_template', 'conteudo_html', 'versao', 'origem_versao', 'modelo_admin_id'];
        foreach ($comparaveis as $campo) {
            $this->assertSame($a->{$campo}, $b->{$campo}, "divergiu em {$campo}");
        }

        $this->assertSame($a->partes_labels, $b->partes_labels);
        $this->assertSame(
            ModeloCampo::where('modelo_id', $a->id)->pluck('variavel')->sort()->values()->all(),
            ModeloCampo::where('modelo_id', $b->id)->pluck('variavel')->sort()->values()->all()
        );
    }

    public function test_criterio_14_copia_fica_marcada_como_desatualizada(): void
    {
        $empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Versao', 'cnpj' => '86.000.000/0001-00', 'email' => 'v@exemplo.test',
        ]);
        $autor = User::factory()->create(['tipo' => 'empresa']);

        $copia = AdocaoModeloService::adotar($this->minuta, $empresa->id, $autor);
        $this->assertSame('1.0', $copia->origem_versao);
        $this->assertFalse($copia->fresh()->desatualizado);

        // O admin corrige a minuta.
        $this->minuta->forceFill(['versao' => '2.0'])->save();

        // Nada no modelo da empresa mudou — so o aviso.
        $this->assertTrue($copia->fresh()->desatualizado);
        $this->assertSame('1.0', $copia->fresh()->origem_versao);
    }

    public function test_modelo_que_nao_veio_da_biblioteca_nunca_e_desatualizado(): void
    {
        $empresa = Empresa::forceCreate([
            'razao_social' => 'Propria', 'cnpj' => '87.000.000/0001-00', 'email' => 'p@exemplo.test',
        ]);

        $proprio = \App\Models\Modelo::forceCreate([
            'empresa_id' => $empresa->id, 'nome' => 'Feito em casa',
            'tipo_template' => 'html', 'conteudo_html' => '<p>y</p>',
            'versao' => '3.0', 'ativo' => true,
        ]);

        $this->assertFalse($proprio->desatualizado);
    }
}
```

- [ ] **Passo 2: Rodar e confirmar que falha**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Biblioteca/ParidadeEVersaoTest.php
```

Esperado: FAIL — `desatualizado` não existe.

- [ ] **Passo 3: Accessor no modelo**

Em `backend/app/Models/Modelo.php`:

```php
    /**
     * A biblioteca tem versao mais nova que a copiada.
     *
     * E aviso, nunca atualizacao automatica: sobrescrever um modelo que o
     * cliente adaptou destruiria trabalho dele.
     */
    public function getDesatualizadoAttribute(): bool
    {
        if ($this->modelo_admin_id === null || $this->origem_versao === null) {
            return false;
        }

        return $this->modeloAdmin?->versao !== null
            && $this->modeloAdmin->versao !== $this->origem_versao;
    }
```

Acrescentar `'desatualizado'` ao `$appends` de `Modelo`.

Na listagem de modelos da empresa (`Empresa\ModeloController::index`), acrescentar
`->with('modeloAdmin:id,versao')` para o accessor não disparar uma consulta por linha.

- [ ] **Passo 4: Rodar e confirmar que passa**

```bash
cd backend && ./vendor/bin/phpunit tests/Feature/Biblioteca/ParidadeEVersaoTest.php
```

Esperado: OK (3 testes).

- [ ] **Passo 5: Suíte inteira**

```bash
cd backend && ./vendor/bin/phpunit
```

Esperado: verde. Critério 15.

- [ ] **Passo 6: Commit**

```bash
git add backend/app/Models/Modelo.php \
        backend/app/Http/Controllers/Empresa/ModeloController.php \
        backend/tests/Feature/Biblioteca/ParidadeEVersaoTest.php
git commit -m "feat(biblioteca): aviso de versao nova na origem, sem sobrescrever a copia"
```

---

## Tarefa 5: Interface

**Arquivos:**
- Criar: `frontend/src/Empresa/pages/BibliotecaPage.tsx`
- Modificar: `frontend/src/Empresa/EmpresaApp.tsx`, `frontend/src/Empresa/pages/ModelosPage.tsx`

- [ ] **Passo 1: A vitrine**

`BibliotecaPage.tsx`: grade de cartões com nome, descrição, categoria e botão
**"Usar este modelo"**. Cartão do que já foi adotado mostra "Já está nos seus modelos" e
leva para o modelo em vez de adotar de novo.

Acima da grade: campo de busca e chips de categoria, no padrão que `ModelosPage` já usa.

- [ ] **Passo 2: Rota protegida**

Em `EmpresaApp.tsx`:

```tsx
                <Route path="/modelos/biblioteca" element={
                    <ProtectedRoute modulo="modelos" habilidade="modelos.visualizar">
                        <BibliotecaPage />
                    </ProtectedRoute>
                } />
```

A prop `habilidade` já existe no `ProtectedRoute` — foi acrescentada na entrega de 28/08.

- [ ] **Passo 3: Porta de entrada**

Em `ModelosPage.tsx`, um botão **"Biblioteca de modelos"** ao lado de "Novo modelo", visível
com `modelos.visualizar`. Sem ele, a vitrine existe e ninguém acha.

Nos cartões de modelo que vierem com `desatualizado: true`, um selo discreto
"Versão nova na biblioteca".

- [ ] **Passo 4: Build**

```bash
cd frontend && npm run build
```

- [ ] **Passo 5: Commit**

```bash
git add frontend/src/Empresa/pages/BibliotecaPage.tsx \
        frontend/src/Empresa/EmpresaApp.tsx \
        frontend/src/Empresa/pages/ModelosPage.tsx
git commit -m "feat(biblioteca): vitrine de minutas na interface da empresa"
```

---

## Tarefa 6: Verificação em staging

- [ ] **Passo 1: Suíte verde**

```bash
cd backend && ./vendor/bin/phpunit
```

- [ ] **Passo 2: Subir e aguardar o CI**

```bash
git push origin worktree-dashboards-migration
gh run list --branch worktree-dashboards-migration --limit 1
```

- [ ] **Passo 3: Conferir o backfill em staging**

```bash
ssh root@76.13.175.17 'mysql -u root nojuridico_staging -e "
  SELECT COUNT(*) total, COUNT(categoria_id) com_categoria FROM modelos_admin;
  SELECT COUNT(*) total, COUNT(origem_versao) com_origem FROM modelos WHERE modelo_admin_id IS NOT NULL;"'
```

Esperado: `com_categoria` igual ao total; `com_origem` igual ao total de modelos com origem.

- [ ] **Passo 4: Roteiro manual**

1. Entrar com `gestor@teste.nojuridico`, abrir Modelos → Biblioteca.
2. Buscar e filtrar por categoria.
3. Adotar um modelo. Conferir que aparece em Meus Modelos **com os campos preenchíveis**.
4. Gerar um documento a partir dele, de ponta a ponta.
5. Adotar o mesmo de novo e conferir a mensagem de que já estava lá.
6. Entrar com `leitura@teste.nojuridico` e conferir que a Biblioteca não aparece.
7. No admin, subir a versão de uma minuta adotada e conferir o selo na empresa.

**O passo 4 é o que importa mais.** Um modelo adotado sem campos lista bonito e falha na
hora de gerar — o erro que este plano existe para evitar.

- [ ] **Passo 5: Produção**

**Só com confirmação explícita do Hyago.** Antes: revisar nome, descrição e categoria dos
31 modelos, porque a vitrine os expõe a quem paga (risco registrado na spec). Seguir
`docs/DEPLOY.md`.

---

## Auto-revisão

**Cobertura da spec:** critérios 1–5 na Tarefa 3, 6/6a/7/9 na Tarefa 1 e 3, 8 no roteiro
manual (passo 4 da Tarefa 6) e implicitamente na Tarefa 1, 10–12 na Tarefa 3, 13 na
Tarefa 2, 14 e 16 na Tarefa 4, 15 no passo 5 da Tarefa 4.

**Critério 8 não tem teste automatizado** — gerar documento de ponta a ponta a partir do
modelo adotado depende do fluxo de geração inteiro, que tem suas próprias dependências de
arquivo. Está coberto pelo roteiro manual, e o teste que garante a parte crítica (os campos
copiados) é `test_adotar_copia_os_campos_preenchiveis` na Tarefa 1. Registrado aqui para
não parecer esquecimento.

**Consistência de tipos:** `AdocaoModeloService::adotar()` devolve `Modelo` em todos os
usos; `jaAdotado()` devolve `?Modelo`. A vitrine expõe `ja_adotado` (bool) e `modelo_id`
(int|null) — nomes iguais no `index` e no `show`.

**Ordem das tarefas importa.** A Tarefa 1 precisa vir primeiro: ela mexe em código do admin
que já roda em produção, e é a única que pode causar regressão. Fazer a vitrine antes
significaria escrever a segunda rota de cópia que este plano existe para evitar.
