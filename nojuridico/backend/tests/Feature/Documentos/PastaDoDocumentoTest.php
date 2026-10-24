<?php

namespace Tests\Feature\Documentos;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Pasta;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\PastaAcessoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A pasta de um documento tem que ser da mesma empresa e visivel para quem salva. */
class PastaDoDocumentoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private Documento $documento;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::forceCreate(['razao_social' => 'Empresa Pasta Doc', 'cnpj' => '83.333.444/0001-55', 'email' => 'pasta-doc@exemplo.test']);
        $this->documento = Documento::forceCreate(['empresa_id' => $this->empresa->id, 'titulo' => 'Contrato', 'status' => 'rascunho', 'versao' => 1]);
    }

    private function colaborador(): User
    {
        $grupo = Grupo::forceCreate(['nome' => 'Equipe', 'empresa_id' => $this->empresa->id, 'ativo' => true]);
        foreach (['arquivos.visualizar', 'arquivos.editar'] as $h) {
            $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $h])->id);
        }
        $u = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate(['user_id' => $u->id, 'empresa_id' => $this->empresa->id, 'is_owner' => false, 'grupo_id' => $grupo->id, 'ativo' => true]);

        return $u;
    }

    private function mover(int $pastaId)
    {
        return $this->putJson("/api/empresa/documentos/{$this->documento->id}", ['pasta_id' => $pastaId], ['X-Empresa-Id' => (string) $this->empresa->id]);
    }

    public function test_pasta_de_outra_empresa_e_recusada(): void
    {
        Sanctum::actingAs($this->colaborador());
        $outra = Empresa::forceCreate(['razao_social' => 'Outra', 'cnpj' => '84.333.444/0001-55', 'email' => 'outra@exemplo.test']);
        $pastaAlheia = Pasta::forceCreate(['empresa_id' => $outra->id, 'nome' => 'Alheia']);

        $this->mover($pastaAlheia->id)->assertStatus(422);
        $this->assertNull($this->documento->fresh()->pasta_id);
    }

    public function test_pasta_sigilosa_sem_acesso_e_recusada_e_propria_passa(): void
    {
        Sanctum::actingAs($this->colaborador());
        $sigilosa = Pasta::forceCreate(['empresa_id' => $this->empresa->id, 'nome' => 'Sigilosos', 'sigilosa' => true]);
        $comum = Pasta::forceCreate(['empresa_id' => $this->empresa->id, 'nome' => 'Contratos']);
        PastaAcessoService::limparCache();

        $this->mover($sigilosa->id)->assertStatus(422);
        $this->mover($comum->id)->assertOk();
        $this->assertSame($comum->id, (int) $this->documento->fresh()->pasta_id);
    }
}
