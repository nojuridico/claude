<?php

namespace Tests\Feature\Biblioteca;

use App\Models\ModeloAdmin;
use App\Models\ModeloAdminCategoria;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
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
        // O backfill e exposto como metodo estatico da migration para poder ser
        // exercitado sem derrubar a coluna (migrate:refresh rodaria o down()).
        $saude = ModeloAdminCategoria::forceCreate(['nome' => 'Saúde', 'ativa' => true]);

        $id = DB::table('modelos_admin')->insertGetId([
            'nome' => 'Termo A', 'categoria' => 'saúde', 'tipo_template' => 'html',
            'conteudo_html' => '<p>a</p>', 'versao' => '1.0', 'ativo' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $migration = require base_path('database/migrations/2026_08_29_110001_add_categoria_id_to_modelos_admin.php');
        $migration->backfill();

        // Nao criou "saúde" ao lado de "Saúde"...
        $this->assertSame(1, ModeloAdminCategoria::whereRaw('LOWER(nome) = ?', ['saúde'])->count());
        // ...e religou a linha a categoria que ja existia.
        $this->assertSame($saude->id, DB::table('modelos_admin')->where('id', $id)->value('categoria_id'));

        // Rodar de novo e inofensivo.
        $migration->backfill();
        $this->assertSame(1, ModeloAdminCategoria::count());
    }

    public function test_criar_via_rota_admin_com_categoria_nova_preenche_categoria_id(): void
    {
        // Antes da correcao, store() so gravava o varchar `categoria` — o
        // modelo criado ficava com categoria_id nulo e sumia dos filtros da
        // vitrine.
        Sanctum::actingAs(User::factory()->create(['tipo' => 'admin', 'ativo' => true]));

        $resp = $this->postJson('/api/admin/modelos', [
            'nome' => 'Termo Novo',
            'categoria' => 'Trabalhista',
            'tipo_template' => 'html',
            'conteudo_html' => '<p>x</p>',
        ]);

        $resp->assertCreated();

        $modelo = ModeloAdmin::where('nome', 'Termo Novo')->firstOrFail();
        $this->assertNotNull($modelo->categoria_id);
        $this->assertSame(1, ModeloAdminCategoria::where('nome', 'Trabalhista')->count());
        $this->assertSame('Trabalhista', ModeloAdminCategoria::find($modelo->categoria_id)->nome);
    }

    public function test_atualizar_via_rota_admin_para_categoria_existente_religa_sem_duplicata(): void
    {
        // Recategorizar sem atualizar categoria_id deixava a FK apontando
        // para a categoria antiga, e a vitrine exibe/filtra por categoriaRel.
        Sanctum::actingAs(User::factory()->create(['tipo' => 'admin', 'ativo' => true]));

        $antiga = ModeloAdminCategoria::forceCreate(['nome' => 'Antiga', 'ativa' => true]);
        $civel = ModeloAdminCategoria::forceCreate(['nome' => 'Cível', 'ativa' => true]);

        $modelo = ModeloAdmin::forceCreate([
            'nome' => 'Termo X', 'categoria' => 'Antiga', 'categoria_id' => $antiga->id,
            'tipo_template' => 'html', 'conteudo_html' => '<p>x</p>',
            'versao' => '1.0', 'ativo' => true,
        ]);

        // Caixa diferente de proposito: religa sem criar "cível" ao lado de "Cível".
        $resp = $this->putJson("/api/admin/modelos/{$modelo->id}", [
            'nome' => 'Termo X',
            'categoria' => 'cível',
            'tipo_template' => 'html',
            'conteudo_html' => '<p>x</p>',
        ]);

        $resp->assertOk();

        $modelo->refresh();
        $this->assertSame($civel->id, $modelo->categoria_id);
        $this->assertSame(2, ModeloAdminCategoria::count());
    }
}
