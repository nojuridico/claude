<?php

namespace Tests\Feature\Documentos;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Obrigacao;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * "Obrigações com prazo vinculado" — pedido do cliente: uma obrigação vence
 * N dias depois do vencimento de OUTRA obrigação (ex.: escritura com
 * Parcela 1, Parcela 2 = 30 dias após a Parcela 1, Parcela 3 = 30 dias após a
 * Parcela 2). A data calculada é gravada direto em `data_validade`, e muda em
 * cadeia sempre que a data da base muda.
 */
class ObrigacaoPrazoVinculadoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private Documento $documento;
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Prazo Vinculado',
            'cnpj' => '11.222.333/0001-44',
            'email' => 'prazovinculado@exemplo.test',
        ]);

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);
        Sanctum::actingAs($user);

        $this->documento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Escritura com parcelas',
            'status' => Documento::STATUS_ASSINADO,
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => 'documentos/1/original.pdf',
            'tamanho_arquivo' => 1000,
        ]);

        $this->headers = ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    private function criarViaApi(?string $dataValidade = null, array $extra = [], ?Documento $documento = null): Obrigacao
    {
        $documento ??= $this->documento;

        $resposta = $this->postJson("/api/empresa/documentos/{$documento->id}/obrigacoes", array_merge([
            'descricao' => 'Obrigação',
            'data_validade' => $dataValidade,
        ], $extra), $this->headers)->assertCreated();

        return Obrigacao::find($resposta->json('obrigacao.id'));
    }

    private function atualizarViaApi(int $id, array $dados)
    {
        return $this->putJson("/api/empresa/obrigacoes/{$id}", $dados, $this->headers);
    }

    public function test_cadeia_recalcula_ate_o_fim_quando_a_data_da_base_muda(): void
    {
        $a = $this->criarViaApi(now()->addDays(10)->toDateString(), ['descricao' => 'Parcela 1']);
        $b = $this->criarViaApi(null, [
            'descricao' => 'Parcela 2',
            'depende_de_obrigacao_id' => $a->id,
            'prazo_relativo_dias' => 30,
        ]);
        $c = $this->criarViaApi(null, [
            'descricao' => 'Parcela 3',
            'depende_de_obrigacao_id' => $b->id,
            'prazo_relativo_dias' => 15,
        ]);

        $this->assertSame($a->data_validade->copy()->addDays(30)->toDateString(), $b->fresh()->data_validade->toDateString());
        $this->assertSame($b->fresh()->data_validade->copy()->addDays(15)->toDateString(), $c->fresh()->data_validade->toDateString());

        $novaDataA = now()->addDays(20)->toDateString();
        $this->atualizarViaApi($a->id, ['data_validade' => $novaDataA])->assertOk();

        $bAtualizada = $b->fresh();
        $cAtualizada = $c->fresh();

        $this->assertSame(
            now()->addDays(20)->addDays(30)->toDateString(),
            $bAtualizada->data_validade->toDateString()
        );
        $this->assertSame(
            now()->addDays(20)->addDays(30)->addDays(15)->toDateString(),
            $cAtualizada->data_validade->toDateString()
        );
    }

    public function test_base_sem_data_deixa_dependente_sem_data_e_atualiza_quando_a_base_ganha_data(): void
    {
        $a = $this->criarViaApi(null, ['descricao' => 'Base sem data']);
        $b = $this->criarViaApi(null, [
            'descricao' => 'Dependente',
            'depende_de_obrigacao_id' => $a->id,
            'prazo_relativo_dias' => 30,
        ]);

        $this->assertNull($b->fresh()->data_validade);

        $novaData = now()->addDays(7)->toDateString();
        $this->atualizarViaApi($a->id, ['data_validade' => $novaData])->assertOk();

        $this->assertSame(
            now()->addDays(7)->addDays(30)->toDateString(),
            $b->fresh()->data_validade->toDateString()
        );
    }

    public function test_ciclo_direto_e_recusado(): void
    {
        $a = $this->criarViaApi(now()->addDays(5)->toDateString(), ['descricao' => 'A']);
        $b = $this->criarViaApi(null, [
            'descricao' => 'B',
            'depende_de_obrigacao_id' => $a->id,
            'prazo_relativo_dias' => 10,
        ]);

        $this->atualizarViaApi($a->id, [
            'depende_de_obrigacao_id' => $b->id,
            'prazo_relativo_dias' => 5,
        ])->assertStatus(422);

        $this->assertNull($a->fresh()->depende_de_obrigacao_id);
    }

    public function test_ciclo_indireto_e_recusado(): void
    {
        $a = $this->criarViaApi(now()->addDays(5)->toDateString(), ['descricao' => 'A']);
        $b = $this->criarViaApi(null, [
            'descricao' => 'B',
            'depende_de_obrigacao_id' => $a->id,
            'prazo_relativo_dias' => 10,
        ]);
        $c = $this->criarViaApi(null, [
            'descricao' => 'C',
            'depende_de_obrigacao_id' => $b->id,
            'prazo_relativo_dias' => 10,
        ]);

        // A -> C fecharia o ciclo A -> B -> C -> A.
        $this->atualizarViaApi($a->id, [
            'depende_de_obrigacao_id' => $c->id,
            'prazo_relativo_dias' => 5,
        ])->assertStatus(422);

        $this->assertNull($a->fresh()->depende_de_obrigacao_id);
    }

    public function test_vinculo_entre_documentos_diferentes_e_recusado(): void
    {
        $outroDocumento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Outro documento',
            'status' => Documento::STATUS_ASSINADO,
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => 'documentos/2/original.pdf',
            'tamanho_arquivo' => 1000,
        ]);

        $a = $this->criarViaApi(now()->addDays(5)->toDateString(), ['descricao' => 'A']);

        $resposta = $this->postJson("/api/empresa/documentos/{$outroDocumento->id}/obrigacoes", [
            'descricao' => 'B de outro documento',
            'depende_de_obrigacao_id' => $a->id,
            'prazo_relativo_dias' => 10,
        ], $this->headers);

        $resposta->assertStatus(422);
    }

    public function test_vinculo_com_obrigacao_de_outra_empresa_e_recusado(): void
    {
        $outraEmpresa = Empresa::forceCreate([
            'razao_social' => 'Outra Empresa',
            'cnpj' => '55.666.777/0001-88',
            'email' => 'outra@exemplo.test',
        ]);

        $documentoOutraEmpresa = Documento::forceCreate([
            'empresa_id' => $outraEmpresa->id,
            'titulo' => 'Documento de outra empresa',
            'status' => Documento::STATUS_ASSINADO,
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => 'documentos/3/original.pdf',
            'tamanho_arquivo' => 1000,
        ]);

        $obrigacaoOutraEmpresa = Obrigacao::create([
            'empresa_id' => $outraEmpresa->id,
            'documento_id' => $documentoOutraEmpresa->id,
            'descricao' => 'Obrigação de outra empresa',
            'data_validade' => now()->addDays(5)->toDateString(),
            'alerta_dias' => [],
        ]);

        $resposta = $this->postJson("/api/empresa/documentos/{$this->documento->id}/obrigacoes", [
            'descricao' => 'Tentando vincular fora da empresa',
            'depende_de_obrigacao_id' => $obrigacaoOutraEmpresa->id,
            'prazo_relativo_dias' => 10,
        ], $this->headers);

        $resposta->assertStatus(422);
    }

    public function test_excluir_a_base_mantem_a_ultima_data_e_zera_o_prazo_relativo(): void
    {
        $a = $this->criarViaApi(now()->addDays(5)->toDateString(), ['descricao' => 'A']);
        $b = $this->criarViaApi(null, [
            'descricao' => 'B',
            'depende_de_obrigacao_id' => $a->id,
            'prazo_relativo_dias' => 30,
        ]);

        $dataCalculada = $b->fresh()->data_validade->toDateString();

        $this->deleteJson("/api/empresa/obrigacoes/{$a->id}", [], $this->headers)->assertOk();

        $bDepoisDeExcluirABase = $b->fresh();
        $this->assertNull($bDepoisDeExcluirABase->depende_de_obrigacao_id);
        $this->assertNull($bDepoisDeExcluirABase->prazo_relativo_dias);
        $this->assertSame($dataCalculada, $bDepoisDeExcluirABase->data_validade->toDateString());
    }

    public function test_notificado_e_zerado_quando_o_recalculo_muda_a_data(): void
    {
        $a = $this->criarViaApi(now()->addDays(5)->toDateString(), ['descricao' => 'A']);
        $b = $this->criarViaApi(null, [
            'descricao' => 'B',
            'depende_de_obrigacao_id' => $a->id,
            'prazo_relativo_dias' => 30,
        ]);

        // Nada no sistema hoje marca `notificado = true` de fato (o alerta
        // diario nunca chegou a setar essa coluna), mas a coluna existe
        // exatamente para isso -- simula-se o estado "ja avisado" a mao.
        $b->forceFill(['notificado' => true])->save();

        $this->atualizarViaApi($a->id, ['data_validade' => now()->addDays(9)->toDateString()])->assertOk();

        $this->assertFalse((bool) $b->fresh()->notificado);
    }

    public function test_data_validade_enviada_e_ignorada_quando_a_obrigacao_esta_vinculada(): void
    {
        $a = $this->criarViaApi(now()->addDays(5)->toDateString(), ['descricao' => 'A']);
        $b = $this->criarViaApi(null, [
            'descricao' => 'B',
            'depende_de_obrigacao_id' => $a->id,
            'prazo_relativo_dias' => 30,
        ]);

        $dataEsperada = $b->fresh()->data_validade->toDateString();

        $this->atualizarViaApi($b->id, [
            'descricao' => 'B renomeada',
            'data_validade' => now()->addYears(5)->toDateString(),
        ])->assertOk()->assertJsonPath('obrigacao.data_validade', $dataEsperada);

        $this->assertSame($dataEsperada, $b->fresh()->data_validade->toDateString());
        $this->assertSame('B renomeada', $b->fresh()->descricao);
    }

    public function test_desfazer_o_vinculo_mantem_a_data_atual_fixa(): void
    {
        $a = $this->criarViaApi(now()->addDays(5)->toDateString(), ['descricao' => 'A']);
        $b = $this->criarViaApi(null, [
            'descricao' => 'B',
            'depende_de_obrigacao_id' => $a->id,
            'prazo_relativo_dias' => 30,
        ]);

        $dataCongelada = $b->fresh()->data_validade->toDateString();

        $this->atualizarViaApi($b->id, ['depende_de_obrigacao_id' => null])
            ->assertOk()
            ->assertJsonPath('obrigacao.depende_de_obrigacao_id', null)
            ->assertJsonPath('obrigacao.data_validade', $dataCongelada);

        $bDesvinculada = $b->fresh();
        $this->assertNull($bDesvinculada->depende_de_obrigacao_id);
        $this->assertNull($bDesvinculada->prazo_relativo_dias);
        $this->assertSame($dataCongelada, $bDesvinculada->data_validade->toDateString());

        // A base muda de data, mas B ja nao depende mais dela.
        $this->atualizarViaApi($a->id, ['data_validade' => now()->addDays(99)->toDateString()])->assertOk();

        $this->assertSame($dataCongelada, $b->fresh()->data_validade->toDateString());
    }

    public function test_serializacao_inclui_dados_do_vinculo(): void
    {
        $a = $this->criarViaApi(now()->addDays(5)->toDateString(), ['descricao' => 'Parcela 1']);
        $b = $this->criarViaApi(null, [
            'descricao' => 'Parcela 2',
            'depende_de_obrigacao_id' => $a->id,
            'prazo_relativo_dias' => 30,
        ]);

        $resposta = $this->getJson("/api/empresa/documentos/{$this->documento->id}/obrigacoes", $this->headers)
            ->assertOk();

        $item = collect($resposta->json())->firstWhere('id', $b->id);

        $this->assertSame($a->id, $item['depende_de_obrigacao_id']);
        $this->assertSame(30, $item['prazo_relativo_dias']);
        $this->assertSame($a->id, $item['depende_de']['id']);
        $this->assertSame('Parcela 1', $item['depende_de']['descricao']);
    }
}
