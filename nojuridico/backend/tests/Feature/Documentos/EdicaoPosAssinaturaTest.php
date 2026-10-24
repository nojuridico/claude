<?php

namespace Tests\Feature\Documentos;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * S1.2: decisao de 29/08 do financeiro — documento assinado mantem o
 * CONTEUDO travado (arquivo/texto, via endpoints proprios), mas os
 * metadados que nao tocam o arquivo (titulo, descricao, operacao,
 * vencimento, valores do contrato, riscos, financeiro) continuam
 * editaveis em qualquer status, inclusive assinado.
 */
class EdicaoPosAssinaturaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Edicao Pos Assinatura',
            'cnpj' => '80.111.222/0001-44',
            'email' => 'edicao@exemplo.test',
        ]);

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);
        Sanctum::actingAs($user);

        $this->headers = ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    private function documentoAssinado(array $extra = []): Documento
    {
        return Documento::forceCreate(array_merge([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato assinado',
            'descricao' => 'Descrição original',
            'status' => Documento::STATUS_ASSINADO,
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => 'documentos/1/original.pdf',
            'tamanho_arquivo' => 1000,
        ], $extra));
    }

    public function test_titulo_e_descricao_editaveis_apos_assinatura(): void
    {
        $documento = $this->documentoAssinado();

        $this->putJson("/api/empresa/documentos/{$documento->id}", [
            'titulo' => 'Novo título pós-assinatura',
            'descricao' => 'Nova descrição',
        ], $this->headers)->assertOk();

        $this->assertSame('Novo título pós-assinatura', $documento->fresh()->titulo);
        $this->assertSame('Nova descrição', $documento->fresh()->descricao);
    }

    public function test_vencimento_operacao_e_valores_do_contrato_editaveis_apos_assinatura(): void
    {
        $documento = $this->documentoAssinado();

        $this->putJson("/api/empresa/documentos/{$documento->id}", [
            'tipo_operacao' => 'Locação',
            'data_vencimento' => '2027-01-15',
            'valor_contrato' => 2500.75,
            'indice_reajuste' => 'IGPM',
            'prazo_meses' => 24,
        ], $this->headers)->assertOk();

        $fresco = $documento->fresh();
        $this->assertSame('Locação', $fresco->tipo_operacao);
        $this->assertSame('2027-01-15', $fresco->data_vencimento->toDateString());
        $this->assertSame('2500.75', $fresco->valor_contrato);
        $this->assertSame('IGPM', $fresco->indice_reajuste);
        $this->assertSame(24, $fresco->prazo_meses);
    }

    public function test_flags_de_risco_editaveis_apos_assinatura(): void
    {
        $documento = $this->documentoAssinado();

        $this->putJson("/api/empresa/documentos/{$documento->id}", [
            'risco_ativo' => true,
            'risco_texto' => 'Cláusula de rescisão unilateral',
            'possui_clausula_sensivel' => true,
            'notas_clausula_sensivel' => 'Dados sensíveis de terceiros',
        ], $this->headers)->assertOk();

        $fresco = $documento->fresh();
        $this->assertTrue($fresco->risco_ativo);
        $this->assertSame('Cláusula de rescisão unilateral', $fresco->risco_texto);
        $this->assertTrue($fresco->possui_clausula_sensivel);
        $this->assertSame('Dados sensíveis de terceiros', $fresco->notas_clausula_sensivel);
    }

    public function test_baixa_financeira_funciona_apos_assinatura_via_update(): void
    {
        $documento = $this->documentoAssinado([
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto',
        ]);

        $this->putJson("/api/empresa/documentos/{$documento->id}", [
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'concluido',
            'financeiro_liquidado_em' => '2026-08-31',
        ], $this->headers)->assertOk();

        $fresco = $documento->fresh();
        $this->assertSame('concluido', $fresco->financeiro_status);
        $this->assertSame('2026-08-31', $fresco->financeiro_liquidado_em->toDateString());
    }

    public function test_endpoint_dedicado_de_baixa_financeira_continua_funcionando_apos_assinatura(): void
    {
        $documento = $this->documentoAssinado([
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto',
        ]);

        $this->postJson("/api/empresa/documentos/{$documento->id}/baixa-financeira", [
            'liquidado_em' => '2026-08-31',
        ], $this->headers)->assertOk();

        $this->assertSame('concluido', $documento->fresh()->financeiro_status);
    }

    public function test_conteudo_continua_travado_apos_assinatura(): void
    {
        $documento = $this->documentoAssinado(['tipo_arquivo' => 'docx']);

        $this->putJson("/api/empresa/documentos/{$documento->id}/conteudo", [
            'conteudo_html' => '<p>Tentando editar o conteúdo</p>',
        ], $this->headers)->assertStatus(422);
    }

    public function test_arquivo_continua_travado_apos_assinatura(): void
    {
        $documento = $this->documentoAssinado();

        $this->postJson("/api/empresa/documentos/{$documento->id}/upload", [], $this->headers)
            ->assertStatus(422);
    }

    public function test_partes_fora_do_escopo_de_metadados_e_recusado_quando_assinado(): void
    {
        // "partes" nao esta na lista de metadados liberados — nao afrouxa
        // alem do que a decisao de 29/08 cobre.
        $documento = $this->documentoAssinado();

        $this->putJson("/api/empresa/documentos/{$documento->id}", [
            'titulo' => 'Tentando misturar metadado com campo fora do escopo',
            'partes' => [],
        ], $this->headers)->assertStatus(422);

        $this->assertNotSame('Tentando misturar metadado com campo fora do escopo', $documento->fresh()->titulo);
    }

    public function test_sync_vinculados_acompanhando_metadados_nao_e_recusado_quando_assinado(): void
    {
        // Revisao da Tarefa 2 (minor 2): sync_vinculados e uma flag de
        // controle de request, nao um campo do documento — um PUT de
        // metadados legitimo pode vir acompanhado dela sem ser recusado
        // como "fora do escopo".
        $documento = $this->documentoAssinado();

        $this->putJson("/api/empresa/documentos/{$documento->id}", [
            'titulo' => 'Título com sync_vinculados no payload',
            'sync_vinculados' => false,
        ], $this->headers)->assertOk();

        $this->assertSame('Título com sync_vinculados no payload', $documento->fresh()->titulo);
    }

    public function test_documento_nao_assinado_continua_editavel_normalmente(): void
    {
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Rascunho',
            'status' => Documento::STATUS_RASCUNHO,
        ]);

        $this->putJson("/api/empresa/documentos/{$documento->id}", [
            'titulo' => 'Rascunho renomeado',
            'pasta_id' => null,
        ], $this->headers)->assertOk();

        $this->assertSame('Rascunho renomeado', $documento->fresh()->titulo);
    }
}
