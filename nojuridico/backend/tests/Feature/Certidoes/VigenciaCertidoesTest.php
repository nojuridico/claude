<?php

namespace Tests\Feature\Certidoes;

use App\Models\Certidao;
use App\Models\CertidaoCategoria;
use App\Models\Empresa;
use App\Models\Parte;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * C3 da spec de certidoes v3: por titular+tipo existe UMA certidao vigente;
 * ao salvar outra mais recente, a anterior vira `substituida_por_id`, sem
 * apagar nada. Nunca substitui quando a nova e mais antiga.
 */
class VigenciaCertidoesTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/empresa/certidoes';

    private Empresa $empresa;

    private User $dono;

    private Parte $parte;

    private CertidaoCategoria $tipo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Grupo Vigencia', 'cnpj' => '11.222.333/0001-44',
            'email' => 'vigencia@exemplo.test', 'ativo' => true,
        ]);

        $this->dono = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->dono->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'ativo' => true,
        ]);

        $this->parte = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Alfa Holding', 'ativo' => true,
        ]);

        $this->tipo = CertidaoCategoria::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'CRF', 'ativa' => true, 'exigida' => true,
        ]);

        Sanctum::actingAs($this->dono);
    }

    private function cabecalho(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    private function criar(string $emissao): int
    {
        $resposta = $this->postJson(self::BASE, [
            'nome' => 'CRF',
            'categoria_id' => $this->tipo->id,
            'parte_id' => $this->parte->id,
            'data_emissao' => $emissao,
            'data_vencimento' => $emissao,
        ], $this->cabecalho())->assertCreated();

        return $resposta->json('certidao.id');
    }

    public function test_certidao_mais_recente_substitui_a_vigente_do_mesmo_titular_e_tipo(): void
    {
        $antigaId = $this->criar('2026-01-01');
        $novaId = $this->criar('2026-06-01');

        $antiga = Certidao::find($antigaId);
        $nova = Certidao::find($novaId);

        $this->assertSame($novaId, $antiga->substituida_por_id);
        $this->assertNull($nova->substituida_por_id);
    }

    public function test_certidao_mais_antiga_nao_substitui_a_vigente(): void
    {
        $vigenteId = $this->criar('2026-06-01');
        $antigaId = $this->criar('2026-01-01');

        $vigente = Certidao::find($vigenteId);
        $antiga = Certidao::find($antigaId);

        // Nenhuma substitui a outra -- a spec so prescreve substituicao "pra
        // frente" (emissao mais nova supera a mais antiga), nunca o inverso.
        $this->assertNull($vigente->substituida_por_id);
        $this->assertNull($antiga->substituida_por_id);
    }

    public function test_vigente_sem_data_de_emissao_e_sempre_substituida(): void
    {
        $semEmissaoResposta = $this->postJson(self::BASE, [
            'nome' => 'CRF', 'categoria_id' => $this->tipo->id, 'parte_id' => $this->parte->id,
        ], $this->cabecalho())->assertCreated();
        $semEmissaoId = $semEmissaoResposta->json('certidao.id');

        $novaId = $this->criar('2026-06-01');

        $semEmissao = Certidao::find($semEmissaoId);
        $this->assertSame($novaId, $semEmissao->substituida_por_id);
    }

    public function test_listagem_padrao_mostra_todas_com_substituida_por_id_e_vigentes_1_filtra(): void
    {
        $antigaId = $this->criar('2026-01-01');
        $novaId = $this->criar('2026-06-01');

        $todas = $this->getJson(self::BASE, $this->cabecalho())->assertOk();
        $this->assertCount(2, $todas->json('data'));

        $antigaNaLista = collect($todas->json('data'))->firstWhere('id', $antigaId);
        $this->assertSame($novaId, $antigaNaLista['substituida_por_id']);

        $vigentes = $this->getJson(self::BASE . '?vigentes=1', $this->cabecalho())->assertOk();
        $this->assertSame([$novaId], array_column($vigentes->json('data'), 'id'));
    }

    public function test_nada_e_apagado_pela_substituicao(): void
    {
        $antigaId = $this->criar('2026-01-01');
        $this->criar('2026-06-01');

        $this->assertNotNull(Certidao::find($antigaId));
    }

    public function test_update_tambem_reavalia_a_substituicao(): void
    {
        $antigaId = $this->criar('2026-01-01');

        $novaResposta = $this->postJson(self::BASE, [
            'nome' => 'CRF outra parte', 'categoria_id' => $this->tipo->id,
        ], $this->cabecalho())->assertCreated();
        $novaId = $novaResposta->json('certidao.id');

        // Ao atualizar a "nova" com o MESMO titular+tipo e emissao mais
        // recente, ela passa a substituir a antiga.
        $this->putJson(self::BASE . '/' . $novaId, [
            'nome' => 'CRF outra parte',
            'categoria_id' => $this->tipo->id,
            'parte_id' => $this->parte->id,
            'data_emissao' => '2026-06-01',
        ], $this->cabecalho())->assertOk();

        $antiga = Certidao::find($antigaId);
        $this->assertSame($novaId, $antiga->substituida_por_id);
    }
}
