<?php

namespace Tests\Feature\PastasSigilosas;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Modelo;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * O perfil que gera documento sem editar modelo. Depende de `modelos.usar`
 * existir separada de `modelos.editar`.
 */
class PerfilGeradorTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private Modelo $modelo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Gerador',
            'cnpj' => '40.000.000/0001-00',
            'email' => 'gerador@exemplo.test',
        ]);
        $this->modelo = Modelo::forceCreate([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Modelo QA',
            'arquivo_docx' => 'modelos/1/x.docx',
            'ativo' => true,
        ]);
    }

    private function usuarioCom(array $habilidades): User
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

    public function test_o_grupo_pre_configurado_existe_para_a_empresa(): void
    {
        $this->assertDatabaseHas('grupos', [
            'empresa_id' => $this->empresa->id,
            'nome' => 'Gera documentos',
        ]);
    }

    public function test_o_grupo_pre_configurado_nao_edita_modelo(): void
    {
        $grupo = Grupo::where('empresa_id', $this->empresa->id)->where('nome', 'Gera documentos')->firstOrFail();
        $nomes = $grupo->habilidades()->pluck('nome')->all();

        $this->assertContains('modelos.usar', $nomes);
        $this->assertNotContains('modelos.editar', $nomes);
        $this->assertNotContains('modelos.excluir', $nomes);
        $this->assertNotContains('arquivos.excluir', $nomes);
    }

    public function test_sem_modelos_usar_nao_gera_documento(): void
    {
        $this->usuarioCom(['arquivos.visualizar', 'arquivos.cadastrar']);

        $this->postJson('/api/empresa/documentos/gerar', [
            'modelo_id' => $this->modelo->id, 'titulo' => 'X',
        ], $this->h())->assertStatus(403);
    }

    public function test_quem_usa_modelo_nao_abre_o_editor_de_modelo(): void
    {
        $this->usuarioCom(['arquivos.visualizar', 'arquivos.cadastrar', 'modelos.visualizar', 'modelos.usar']);

        $this->getJson("/api/empresa/modelos/{$this->modelo->id}/onlyoffice-config", $this->h())
            ->assertStatus(403);
    }

    public function test_quem_edita_modelo_continua_abrindo_o_editor(): void
    {
        $this->usuarioCom(['arquivos.visualizar', 'modelos.visualizar', 'modelos.editar']);

        $r = $this->getJson("/api/empresa/modelos/{$this->modelo->id}/onlyoffice-config", $this->h());

        $this->assertNotSame(403, $r->getStatusCode(), 'modelos.editar precisa continuar abrindo o editor');
    }
}
