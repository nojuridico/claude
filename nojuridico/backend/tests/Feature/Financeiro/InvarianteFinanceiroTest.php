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

    /**
     * Documento ja existente, gravado direto no banco (sem passar pela
     * validacao do controller), para exercitar PUT parcial contra um estado
     * financeiro pre-existente.
     */
    private function documento(array $financeiro = []): Documento
    {
        return Documento::forceCreate(array_merge([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato de teste',
            'status' => 'rascunho',
        ], $financeiro));
    }

    private function atualizar(Documento $documento, array $financeiro)
    {
        return $this->putJson("/api/empresa/documentos/{$documento->id}", $financeiro, $this->h());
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

    public function test_update_com_direcao_ja_gravada_aceita_so_financeiro_status(): void
    {
        // PUT parcial: a direcao ja esta no banco, o payload so manda o
        // status. A invariante e avaliada sobre o estado resultante, entao
        // isto nao pode ser recusado por "faltar" a direcao.
        $documento = $this->documento([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto',
        ]);

        $this->atualizar($documento, ['financeiro_status' => 'em_aberto'])->assertSuccessful();
    }

    public function test_update_com_direcao_ja_gravada_aceita_status_concluido_e_data_juntos(): void
    {
        $documento = $this->documento([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto',
        ]);

        $this->atualizar($documento, [
            'financeiro_status' => 'concluido',
            'financeiro_liquidado_em' => '2026-08-20',
        ])->assertSuccessful();
    }

    public function test_update_sem_direcao_gravada_recusa_so_financeiro_status(): void
    {
        // Documento sem direcao (o padrao). PUT so com o status deve ser
        // recusado, exatamente como no criar().
        $documento = $this->documento();

        $this->atualizar($documento, ['financeiro_status' => 'em_aberto'])->assertStatus(422);
    }

    public function test_update_que_zera_a_direcao_sem_zerar_status_e_recusado(): void
    {
        // Documento com direcao, status e data ja gravados. O PUT manda
        // financeiro_direcao=null sem tambem zerar status/data — o estado
        // resultante teria status/data orfaos de direcao, o que a mesma
        // regra de sempre recusa.
        $documento = $this->documento([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto',
        ]);

        $this->atualizar($documento, ['financeiro_direcao' => null])->assertStatus(422);
    }

    public function test_update_persiste_de_verdade_os_campos_financeiros(): void
    {
        // Mesmo cuidado do store: validar nao basta, o campo precisa
        // realmente chegar na coluna.
        $documento = $this->documento();

        $this->atualizar($documento, [
            'valor_contrato' => 250,
            'financeiro_direcao' => 'a_pagar',
            'financeiro_status' => 'concluido',
            'financeiro_liquidado_em' => '2026-08-25',
        ])->assertSuccessful();

        $this->assertDatabaseHas('documentos', [
            'id' => $documento->id,
            'financeiro_direcao' => 'a_pagar',
            'financeiro_status' => 'concluido',
            'financeiro_liquidado_em' => '2026-08-25',
        ]);
    }
}
