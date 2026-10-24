<?php

namespace Tests\Feature\Biblioteca;

use App\Models\Empresa;
use App\Models\Modelo;
use App\Models\ModeloAdmin;
use App\Models\ModeloAdminCampo;
use App\Models\ModeloCampo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Prova que `propagarAtualizacao` se comporta exatamente como antes da
 * extracao do AdocaoModeloService: arquivo antigo trocado pelo novo, campos
 * recriados a partir da minuta, filtro por empresa_ids respeitado, e modelos
 * HTML (sem arquivo_docx) continuam sem arquivo depois de propagar.
 */
class PropagarAtualizacaoTest extends TestCase
{
    use RefreshDatabase;

    public function test_propagar_atualiza_arquivo_e_campos_das_copias(): void
    {
        Storage::fake('public');

        $admin = User::factory()->create(['tipo' => 'admin', 'ativo' => true]);
        Sanctum::actingAs($admin);

        $empresaA = Empresa::forceCreate(['razao_social' => 'A', 'cnpj' => '1', 'email' => 'a@x.test']);
        $empresaB = Empresa::forceCreate(['razao_social' => 'B', 'cnpj' => '2', 'email' => 'b@x.test']);

        Storage::disk('public')->put('modelos_admin/origem.docx', 'conteudo-novo');

        $minuta = ModeloAdmin::forceCreate([
            'nome' => 'Nome Atualizado',
            'categoria' => 'Cat Nova',
            'descricao' => 'Desc nova',
            'partes_labels' => ['a', 'b'],
            'arquivo_docx' => 'modelos_admin/origem.docx',
            'tipo_template' => 'docx',
            'versao' => '2.0',
            'ativo' => true,
        ]);

        ModeloAdminCampo::forceCreate([
            'modelo_admin_id' => $minuta->id,
            'variavel' => 'campo_novo', 'label' => 'Campo novo',
            'tipo' => 'texto', 'mascara' => 'nenhuma', 'tamanho' => 100,
            'obrigatorio' => false, 'origem' => 'avulsa', 'ordem' => 0,
        ]);

        Storage::disk('public')->put('modelos/' . $empresaA->id . '/velho.docx', 'conteudo-velho');

        $copiaA = Modelo::create([
            'empresa_id' => $empresaA->id,
            'modelo_admin_id' => $minuta->id,
            'nome' => 'Nome Antigo',
            'categoria' => 'Cat Antiga',
            'descricao' => 'Desc antiga',
            'partes_labels' => ['x'],
            'arquivo_docx' => 'modelos/' . $empresaA->id . '/velho.docx',
            'tipo_template' => 'docx',
            'versao' => '1.0',
            'ativo' => true,
        ]);
        ModeloCampo::create([
            'empresa_id' => $empresaA->id, 'modelo_id' => $copiaA->id,
            'variavel' => 'campo_velho', 'label' => 'Campo velho', 'tipo' => 'texto',
            'obrigatorio' => false, 'origem' => 'avulsa', 'ordem' => 0,
        ]);

        $copiaB = Modelo::create([
            'empresa_id' => $empresaB->id,
            'modelo_admin_id' => $minuta->id,
            'nome' => 'Nome Antigo B',
            'tipo_template' => 'docx',
            'versao' => '1.0',
            'ativo' => true,
        ]);

        // Propaga so para a empresa A.
        $resp = $this->postJson("/api/admin/modelos/{$minuta->id}/propagar", [
            'empresa_ids' => [$empresaA->id],
        ]);

        $resp->assertOk();
        $resp->assertJson(['atualizadas' => [$empresaA->id]]);

        $oldPath = Storage::disk('public')->path('modelos/' . $empresaA->id . '/velho.docx');

        $copiaA->refresh();
        $this->assertSame('Nome Atualizado', $copiaA->nome);
        $this->assertSame('Cat Nova', $copiaA->categoria);
        $this->assertSame('Desc nova', $copiaA->descricao);
        $this->assertSame(['a', 'b'], $copiaA->partes_labels);
        $this->assertSame('2.0', $copiaA->versao);
        $this->assertNotNull($copiaA->arquivo_docx);
        $this->assertNotSame('modelos/' . $empresaA->id . '/velho.docx', $copiaA->arquivo_docx);
        Storage::disk('public')->assertExists($copiaA->arquivo_docx);
        $this->assertSame('conteudo-novo', Storage::disk('public')->get($copiaA->arquivo_docx));
        $this->assertFileDoesNotExist($oldPath);
        $this->assertSame(Storage::disk('public')->size($copiaA->arquivo_docx), $copiaA->tamanho_bytes);

        $camposA = ModeloCampo::where('modelo_id', $copiaA->id)->get();
        $this->assertCount(1, $camposA);
        $this->assertSame('campo_novo', $camposA->first()->variavel);
        $this->assertSame($empresaA->id, $camposA->first()->empresa_id);

        // Empresa B nao foi tocada (fora do filtro empresa_ids).
        $copiaB->refresh();
        $this->assertSame('Nome Antigo B', $copiaB->nome);
    }

    public function test_propagar_com_modelo_html_nao_gera_arquivo(): void
    {
        Storage::fake('public');
        Sanctum::actingAs(User::factory()->create(['tipo' => 'admin', 'ativo' => true]));

        $empresa = Empresa::forceCreate(['razao_social' => 'C', 'cnpj' => '3', 'email' => 'c@x.test']);

        $minuta = ModeloAdmin::forceCreate([
            'nome' => 'Modelo HTML',
            'tipo_template' => 'html',
            'conteudo_html' => '<p>oi</p>',
            'versao' => '1.0',
            'ativo' => true,
        ]);

        $copia = Modelo::create([
            'empresa_id' => $empresa->id,
            'modelo_admin_id' => $minuta->id,
            'nome' => 'Antigo',
            'tipo_template' => 'html',
            'versao' => '1.0',
            'ativo' => true,
        ]);

        $resp = $this->postJson("/api/admin/modelos/{$minuta->id}/propagar", []);
        $resp->assertOk();

        $copia->refresh();
        $this->assertNull($copia->arquivo_docx);
        $this->assertSame('Modelo HTML', $copia->nome);
    }

    public function test_propagar_limpa_o_aviso_de_desatualizado(): void
    {
        Sanctum::actingAs(User::factory()->create(['tipo' => 'admin', 'ativo' => true]));

        $empresa = Empresa::forceCreate(['razao_social' => 'D', 'cnpj' => '4', 'email' => 'd@x.test']);

        $minuta = ModeloAdmin::forceCreate([
            'nome' => 'Modelo HTML',
            'tipo_template' => 'html',
            'conteudo_html' => '<p>oi</p>',
            'versao' => '1.0',
            'ativo' => true,
        ]);

        $copia = Modelo::create([
            'empresa_id' => $empresa->id,
            'modelo_admin_id' => $minuta->id,
            'origem_versao' => '1.0',
            'nome' => 'Antigo',
            'tipo_template' => 'html',
            'conteudo_html' => '<p>oi</p>',
            'versao' => '1.0',
            'ativo' => true,
        ]);

        $this->assertFalse($copia->fresh()->desatualizado);

        // A origem sobe de versao: a copia passa a ser marcada como desatualizada.
        $minuta->forceFill(['versao' => '2.0'])->save();
        $this->assertTrue($copia->fresh()->desatualizado);

        // Propagar traz a copia para a versao atual: o aviso some.
        $resp = $this->postJson("/api/admin/modelos/{$minuta->id}/propagar", []);
        $resp->assertOk();

        $copia->refresh();
        $this->assertSame('2.0', $copia->versao);
        $this->assertSame('2.0', $copia->origem_versao);
        $this->assertFalse($copia->fresh()->desatualizado);
    }
}
