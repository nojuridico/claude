<?php

namespace Tests\Feature\Documentos;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Pasta;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Raiz "Sem pasta" da Gestao de Documentos: `pasta_id=sem_pasta`. */
class DocumentosSemPastaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::forceCreate(['razao_social' => 'Empresa Sem Pasta', 'cnpj' => '85.333.444/0001-55', 'email' => 'sem-pasta@exemplo.test']);
        $dono = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate(['user_id' => $dono->id, 'empresa_id' => $this->empresa->id, 'is_owner' => true, 'ativo' => true]);
        Sanctum::actingAs($dono);

        $pasta = Pasta::forceCreate(['empresa_id' => $this->empresa->id, 'nome' => 'Contratos']);
        foreach (['Solto A', 'Solto B'] as $t) {
            Documento::forceCreate(['empresa_id' => $this->empresa->id, 'titulo' => $t, 'status' => 'rascunho', 'versao' => 1]);
        }
        Documento::forceCreate(['empresa_id' => $this->empresa->id, 'titulo' => 'Na pasta', 'status' => 'rascunho', 'versao' => 1, 'pasta_id' => $pasta->id]);
    }

    private function cabecalho(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    public function test_sem_pasta_lista_so_os_documentos_soltos(): void
    {
        $titulos = collect($this->getJson('/api/empresa/documentos?pasta_id=sem_pasta', $this->cabecalho())->assertOk()->json('data'))
            ->pluck('titulo')->sort()->values()->all();

        $this->assertSame(['Solto A', 'Solto B'], $titulos);
    }

    public function test_sem_filtro_de_pasta_continua_listando_tudo(): void
    {
        $this->getJson('/api/empresa/documentos', $this->cabecalho())->assertOk()->assertJsonPath('total', 3);
    }

    public function test_estatisticas_trazem_o_contador_sem_pasta(): void
    {
        $this->getJson('/api/empresa/documentos/estatisticas', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonPath('sem_pasta', 2);
    }
}
