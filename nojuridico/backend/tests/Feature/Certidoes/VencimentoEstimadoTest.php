<?php

namespace Tests\Feature\Certidoes;

use App\Models\Certidao;
use App\Models\Empresa;
use App\Models\User;
use App\Models\UserEmpresa;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * D4 da spec de certidoes v2: certidão sem vencimento informado/lido vence
 * `config('certidoes.validade_padrao_dias')` (30) dias após a emissão, e
 * fica marcada `vencimento_estimado` -- a regra do escritório era aplicada
 * só na cabeça de quem digitava a certidão, nunca no sistema.
 */
class VencimentoEstimadoTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/empresa/certidoes';

    private Empresa $empresa;

    private User $dono;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-09-24 09:00:00'));

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Grupo Vencimento', 'cnpj' => '11.222.333/0001-44',
            'email' => 'vencimento@exemplo.test', 'ativo' => true,
        ]);

        $this->dono = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->dono->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'ativo' => true,
        ]);
    }

    private function cabecalho(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    public function test_store_sem_vencimento_estima_30_dias_apos_a_emissao(): void
    {
        Sanctum::actingAs($this->dono);

        $resposta = $this->postJson(self::BASE, [
            'nome' => 'CND Federal',
            'data_emissao' => '2026-09-01',
        ], $this->cabecalho())->assertCreated();

        $certidao = $resposta->json('certidao');
        $this->assertSame('2026-10-01', substr((string) $certidao['data_vencimento'], 0, 10));
        $this->assertTrue($certidao['vencimento_estimado']);
    }

    public function test_store_com_vencimento_informado_nao_e_estimado(): void
    {
        Sanctum::actingAs($this->dono);

        $resposta = $this->postJson(self::BASE, [
            'nome' => 'CND Federal',
            'data_emissao' => '2026-09-01',
            'data_vencimento' => '2027-03-01',
        ], $this->cabecalho())->assertCreated();

        $certidao = $resposta->json('certidao');
        $this->assertSame('2027-03-01', substr((string) $certidao['data_vencimento'], 0, 10));
        $this->assertFalse($certidao['vencimento_estimado']);
    }

    public function test_store_sem_emissao_e_sem_vencimento_nao_estima_nada(): void
    {
        Sanctum::actingAs($this->dono);

        $resposta = $this->postJson(self::BASE, ['nome' => 'CND sem datas'], $this->cabecalho())
            ->assertCreated();

        $certidao = $resposta->json('certidao');
        $this->assertNull($certidao['data_vencimento']);
        $this->assertFalse($certidao['vencimento_estimado']);
    }

    public function test_update_limpando_o_vencimento_recalcula_a_estimativa(): void
    {
        Sanctum::actingAs($this->dono);

        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id,
            'nome' => 'CND com vencimento manual',
            'data_emissao' => '2026-09-01',
            'data_vencimento' => '2026-12-25',
            'vencimento_estimado' => false,
            'ativa' => true,
        ]);

        $resposta = $this->putJson(self::BASE . '/' . $certidao->id, [
            'nome' => $certidao->nome,
            'data_emissao' => '2026-09-01',
            'data_vencimento' => null,
        ], $this->cabecalho())->assertOk();

        $atualizada = $resposta->json('certidao');
        $this->assertSame('2026-10-01', substr((string) $atualizada['data_vencimento'], 0, 10));
        $this->assertTrue($atualizada['vencimento_estimado']);
    }

    public function test_update_que_nao_toca_nas_datas_preserva_a_marca_de_estimado(): void
    {
        Sanctum::actingAs($this->dono);

        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id,
            'nome' => 'CND estimada',
            'data_emissao' => '2026-09-01',
            'data_vencimento' => '2026-10-01',
            'vencimento_estimado' => true,
            'ativa' => true,
        ]);

        // PUT que só edita o nome -- sem mandar data_emissao/data_vencimento.
        $resposta = $this->putJson(self::BASE . '/' . $certidao->id, [
            'nome' => 'CND estimada (renomeada)',
        ], $this->cabecalho())->assertOk();

        $atualizada = $resposta->json('certidao');
        $this->assertTrue($atualizada['vencimento_estimado']);
        $this->assertSame('2026-10-01', substr((string) $atualizada['data_vencimento'], 0, 10));
    }

    public function test_config_validade_padrao_dias_e_configuravel(): void
    {
        config(['certidoes.validade_padrao_dias' => 45]);
        Sanctum::actingAs($this->dono);

        $resposta = $this->postJson(self::BASE, [
            'nome' => 'CND Federal',
            'data_emissao' => '2026-09-01',
        ], $this->cabecalho())->assertCreated();

        $this->assertSame('2026-10-16', substr((string) $resposta->json('certidao.data_vencimento'), 0, 10));
    }

    /** Categoria sugerida pela IA que ainda nao existe vira categoria cadastrada. */
    public function test_categoria_nova_no_store_e_criada_e_reaproveitada_sem_diferenciar_maiusculas(): void
    {
        Sanctum::actingAs($this->dono);

        $a = $this->postJson(self::BASE, ['nome' => 'CNDT', 'categoria' => 'Trabalhista'], $this->cabecalho())->assertCreated();
        $b = $this->postJson(self::BASE, ['nome' => 'CNDT 2', 'categoria' => 'trabalhista'], $this->cabecalho())->assertCreated();

        $this->assertNotNull($a->json('certidao.categoria_id'));
        $this->assertSame($a->json('certidao.categoria_id'), $b->json('certidao.categoria_id'));
        $this->assertSame(1, \App\Models\CertidaoCategoria::where('empresa_id', $this->empresa->id)->count());
    }
}
