<?php

namespace Tests\Feature\Financeiro;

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

        $historico = $this->documento->historicos()->latest('id')->first();
        $this->assertSame(
            'Liquidado em ' . now()->format('d/m/Y'),
            $historico->detalhes
        );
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

    public function test_documento_em_pasta_sigilosa_que_usuario_nao_alcanca_e_404(): void
    {
        // `baixaFinanceira` usa `Documento::where('empresa_id', ...)->findOrFail($id)`,
        // que herda o escopo global de pastas sigilosas. O comportamento e
        // certo — mas sem teste, trocar por `Documento::findOrFail($id)`
        // amanha nao quebraria nada. A baixa e uma escrita apoiada nesse
        // escopo, entao merece o mesmo teste que a soma do dashboard.
        $sigilosa = Pasta::forceCreate([
            'empresa_id' => $this->empresa->id, 'nome' => 'Sigilosa', 'sigilosa' => true,
        ]);

        $alheio = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato sigiloso',
            'status' => 'em_execucao',
            'pasta_id' => $sigilosa->id,
            'valor_contrato' => 4000,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto',
        ]);

        $this->usuario(['arquivos.visualizar', 'arquivos.editar']);
        // O cache de acesso a pasta e estatico e vaza entre asserções — limpa
        // antes de trocar de usuário.
        PastaAcessoService::limparCache();

        $this->postJson("/api/empresa/documentos/{$alheio->id}/baixa-financeira", [], $this->h())
            ->assertStatus(404);

        $this->assertSame('em_aberto', $alheio->fresh()->financeiro_status);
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
