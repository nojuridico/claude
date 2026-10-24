<?php

namespace Tests\Feature\Biblioteca;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Modelo;
use App\Models\ModeloAdmin;
use App\Models\ModeloAdminCampo;
use App\Models\ModeloCampo;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\AdocaoModeloService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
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
        // Duas rotas de copia divergiriam na primeira correcao. Chamar
        // AdocaoModeloService::adotar duas vezes nao pegaria um controller que
        // parasse de delegar para o service — este teste vai pelas DUAS rotas
        // de verdade: o admin empurrando e a empresa puxando.
        $viaAdmin = Empresa::forceCreate([
            'razao_social' => 'Via Admin', 'cnpj' => '84.000.000/0001-00', 'email' => 'a@exemplo.test',
        ]);
        $viaEmpresa = Empresa::forceCreate([
            'razao_social' => 'Via Empresa', 'cnpj' => '85.000.000/0001-00', 'email' => 'b@exemplo.test',
        ]);

        // Lado admin: POST /api/admin/modelos/{id}/enviar. Tambem cobre
        // enviarParaEmpresas, que ate aqui nao tinha nenhum teste proprio.
        $admin = User::factory()->create(['tipo' => 'admin', 'ativo' => true]);
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/modelos/{$this->minuta->id}/enviar", [
            'empresa_ids' => [$viaAdmin->id],
        ])->assertOk();

        // Lado empresa: POST /api/empresa/biblioteca/{id}/adotar.
        $grupo = Grupo::forceCreate(['nome' => 'G' . uniqid(), 'empresa_id' => $viaEmpresa->id, 'ativo' => true]);
        $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => 'modelos.cadastrar'])->id);
        $usuarioEmpresa = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $usuarioEmpresa->id, 'empresa_id' => $viaEmpresa->id,
            'is_owner' => false, 'grupo_id' => $grupo->id, 'ativo' => true,
        ]);
        Sanctum::actingAs($usuarioEmpresa);
        $this->postJson("/api/empresa/biblioteca/{$this->minuta->id}/adotar", [], [
            'X-Empresa-Id' => (string) $viaEmpresa->id,
        ])->assertOk();

        $a = Modelo::where('empresa_id', $viaAdmin->id)->where('modelo_admin_id', $this->minuta->id)->firstOrFail();
        $b = Modelo::where('empresa_id', $viaEmpresa->id)->where('modelo_admin_id', $this->minuta->id)->firstOrFail();

        $comparaveis = ['nome', 'descricao', 'tipo_template', 'conteudo_html', 'versao', 'origem_versao', 'modelo_admin_id'];
        foreach ($comparaveis as $campo) {
            $this->assertSame($a->{$campo}, $b->{$campo}, "divergiu em {$campo}");
        }

        $this->assertSame($a->partes_labels, $b->partes_labels);

        // Compara tambem label, tipo, mascara, obrigatorio e ordem dos campos
        // preenchiveis — nao so a variavel.
        $camposA = ModeloCampo::where('modelo_id', $a->id)->orderBy('variavel')->get();
        $camposB = ModeloCampo::where('modelo_id', $b->id)->orderBy('variavel')->get();

        $this->assertSame($camposA->pluck('variavel')->all(), $camposB->pluck('variavel')->all());

        $camposComparaveis = ['label', 'tipo', 'mascara', 'obrigatorio', 'ordem'];
        foreach ($camposA->values() as $indice => $campoA) {
            $campoB = $camposB->values()->get($indice);
            foreach ($camposComparaveis as $campo) {
                $this->assertSame($campoA->{$campo}, $campoB->{$campo}, "campo {$campoA->variavel} divergiu em {$campo}");
            }
        }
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
