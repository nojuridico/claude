<?php

namespace Tests\Feature\PastasSigilosas;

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

class GestaoDoSigiloTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        PastaAcessoService::limparCache();
        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Gestao',
            'cnpj' => '30.000.000/0001-00',
            'email' => 'gestao@exemplo.test',
        ]);
    }

    private function usuario(bool $owner = false, array $habilidades = []): User
    {
        $grupoId = null;
        if (!$owner) {
            $grupo = Grupo::forceCreate([
                'nome' => 'G' . uniqid(), 'empresa_id' => $this->empresa->id, 'ativo' => true,
            ]);
            foreach ($habilidades as $h) {
                $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $h])->id);
            }
            $grupoId = $grupo->id;
        }

        $u = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $u->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => $owner, 'grupo_id' => $grupoId, 'ativo' => true,
        ]);

        return $u;
    }

    private function h(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    public function test_quem_cria_pasta_sigilosa_entra_na_lista_de_acesso(): void
    {
        $user = $this->usuario(false, ['arquivos.cadastrar', 'arquivos.visualizar', 'arquivos.editar']);
        Sanctum::actingAs($user);

        $r = $this->postJson('/api/empresa/pastas', [
            'nome' => 'Confidencial', 'sigilosa' => true,
        ], $this->h())->assertStatus(201);

        $pastaId = $r->json('pasta.id') ?? $r->json('id');
        PastaAcessoService::limparCache();

        $this->assertDatabaseHas('pasta_acessos', ['pasta_id' => $pastaId, 'user_id' => $user->id]);
        $this->assertTrue(PastaAcessoService::podeAcessar($user->fresh(), Pasta::find($pastaId)));
    }

    public function test_marcar_pasta_existente_como_sigilosa_inclui_quem_marcou(): void
    {
        $user = $this->usuario(false, ['arquivos.cadastrar', 'arquivos.visualizar', 'arquivos.editar']);
        Sanctum::actingAs($user);

        $pasta = Pasta::forceCreate([
            'empresa_id' => $this->empresa->id, 'nome' => 'Depois', 'sigilosa' => false,
        ]);

        $this->putJson("/api/empresa/pastas/{$pasta->id}", ['nome' => 'Depois', 'sigilosa' => true], $this->h())
            ->assertOk();

        $this->assertDatabaseHas('pasta_acessos', ['pasta_id' => $pasta->id, 'user_id' => $user->id]);
    }

    public function test_sem_acesso_nao_pode_gerenciar_a_lista(): void
    {
        // Senao qualquer um se autoconcederia acesso a pasta sigilosa alheia.
        $dono = $this->usuario(true);
        $pasta = Pasta::forceCreate([
            'empresa_id' => $this->empresa->id, 'nome' => 'Fechada', 'sigilosa' => true,
        ]);

        $intruso = $this->usuario(false, ['arquivos.visualizar', 'arquivos.editar']);
        Sanctum::actingAs($intruso);
        PastaAcessoService::limparCache();

        // 404, nao 403: para quem nao tem acesso, a pasta sigilosa nem
        // existe. Responder 403 confirmaria que ela existe e e sigilosa.
        $this->postJson("/api/empresa/pastas/{$pasta->id}/acessos", [
            'user_id' => $intruso->id,
        ], $this->h())->assertStatus(404);

        $this->assertDatabaseMissing('pasta_acessos', ['pasta_id' => $pasta->id, 'user_id' => $intruso->id]);
    }

    public function test_owner_gerencia_a_lista(): void
    {
        $owner = $this->usuario(true);
        $convidado = $this->usuario(false, ['arquivos.visualizar']);
        $pasta = Pasta::forceCreate([
            'empresa_id' => $this->empresa->id, 'nome' => 'Fechada', 'sigilosa' => true,
        ]);

        Sanctum::actingAs($owner);
        PastaAcessoService::limparCache();

        $this->postJson("/api/empresa/pastas/{$pasta->id}/acessos", [
            'user_id' => $convidado->id,
        ], $this->h())->assertStatus(201);

        $this->assertDatabaseHas('pasta_acessos', ['pasta_id' => $pasta->id, 'user_id' => $convidado->id]);
    }

    public function test_owner_pode_remover_alguem_da_lista(): void
    {
        $owner = $this->usuario(true);
        $convidado = $this->usuario(false, ['arquivos.visualizar']);
        $pasta = Pasta::forceCreate([
            'empresa_id' => $this->empresa->id, 'nome' => 'Fechada', 'sigilosa' => true,
        ]);
        $acesso = PastaAcesso::forceCreate(['pasta_id' => $pasta->id, 'user_id' => $convidado->id]);

        Sanctum::actingAs($owner);
        PastaAcessoService::limparCache();

        $this->deleteJson("/api/empresa/pastas/{$pasta->id}/acessos/{$acesso->id}", [], $this->h())
            ->assertOk();

        $this->assertDatabaseMissing('pasta_acessos', ['id' => $acesso->id]);
    }

    public function test_lista_de_acesso_mostra_grupos_e_pessoas(): void
    {
        $owner = $this->usuario(true);
        $convidado = $this->usuario(false, ['arquivos.visualizar']);
        $grupo = Grupo::forceCreate(['nome' => 'Juridico', 'empresa_id' => $this->empresa->id, 'ativo' => true]);
        $pasta = Pasta::forceCreate([
            'empresa_id' => $this->empresa->id, 'nome' => 'Fechada', 'sigilosa' => true,
        ]);
        PastaAcesso::forceCreate(['pasta_id' => $pasta->id, 'user_id' => $convidado->id]);
        PastaAcesso::forceCreate(['pasta_id' => $pasta->id, 'grupo_id' => $grupo->id]);

        Sanctum::actingAs($owner);
        PastaAcessoService::limparCache();

        $r = $this->getJson("/api/empresa/pastas/{$pasta->id}/acessos", $this->h())->assertOk();

        $this->assertCount(2, $r->json());
    }

    public function test_acesso_precisa_indicar_grupo_ou_pessoa_exatamente_um(): void
    {
        $owner = $this->usuario(true);
        $pasta = Pasta::forceCreate([
            'empresa_id' => $this->empresa->id, 'nome' => 'Fechada', 'sigilosa' => true,
        ]);
        Sanctum::actingAs($owner);
        PastaAcessoService::limparCache();

        $this->postJson("/api/empresa/pastas/{$pasta->id}/acessos", [], $this->h())->assertStatus(422);
    }
}
