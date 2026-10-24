<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Models\Empresa;
use App\Models\IaConsumo;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Ia\IaCreditoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BloqueioPorCreditosTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Medicao', 'cnpj' => '91.000.000/0001-00',
            'email' => 'medicao@exemplo.test', 'ativo' => true,
        ]);

        $plano = Plano::create([
            'nome' => 'Com IA', 'valor' => 100, 'duracao' => 30,
            'modulos' => ['contratos', 'ia'], 'creditos_ia_mensais' => 1000,
        ]);
        DB::table('assinaturas')->insert([
            'plano_id' => $plano->id, 'empresa_id' => $this->empresa->id,
            'data_inicio' => now()->subMonth()->toDateString(),
            'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true, 'valor_plano' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
        AiConfig::forceCreate([
            'empresa_id' => $this->empresa->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $this->user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->user->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);
        Sanctum::actingAs($this->user);
    }

    private function fakeOk(): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => '<p>resultado</p>']]],
            'usage' => ['prompt_tokens' => 200, 'completion_tokens' => 500],
            'model' => 'gpt-4o',
        ])]);
    }

    private function h(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    public function test_criterio_9_sem_saldo_devolve_402_com_o_que_a_tela_precisa(): void
    {
        $this->fakeOk();
        DB::table('planos')->update(['creditos_ia_mensais' => 4]); // gerar_modelo custa 5

        $r = $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h());

        $r->assertStatus(402);
        $this->assertSame('creditos_esgotados', $r->json('codigo'));
        $this->assertSame(4, $r->json('saldo'));
        $this->assertSame(5, $r->json('custo_da_acao'));
        $this->assertNotNull($r->json('renova_em'));
    }

    public function test_criterio_11_bloqueio_acontece_antes_de_chamar_o_provedor(): void
    {
        // Nenhum custo com a OpenAI pode ser gasto numa acao que sera recusada.
        Http::fake();
        DB::table('planos')->update(['creditos_ia_mensais' => 4]);

        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h())
            ->assertStatus(402);

        Http::assertNothingSent();
        $this->assertSame(0, IaConsumo::where('empresa_id', $this->empresa->id)->count());
    }

    public function test_criterio_10_bloqueio_de_ia_nao_derruba_o_resto(): void
    {
        DB::table('planos')->update(['creditos_ia_mensais' => 0]);

        $this->getJson('/api/empresa/documentos', $this->h())->assertOk();
        $this->getJson('/api/empresa/modelos', $this->h())->assertOk();
        $this->getJson('/api/me')->assertOk();
    }

    public function test_criterio_8_plano_sem_ia_avisa_que_o_plano_nao_inclui(): void
    {
        DB::table('planos')->update(['creditos_ia_mensais' => null]);

        $r = $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h());

        $r->assertStatus(402);
        $this->assertStringContainsString('plano', mb_strtolower($r->json('message')));
    }

    public function test_acao_barata_ainda_passa_com_saldo_baixo(): void
    {
        // Saldo 2: gerar_modelo (5) barra, mas melhorar (1) passa.
        $this->fakeOk();
        DB::table('planos')->update(['creditos_ia_mensais' => 2]);

        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h())->assertStatus(402);
        $this->postJson('/api/empresa/ai/melhorar', ['html' => '<p>melhore isto</p>', 'instrucao' => 'deixe mais formal'], $this->h())->assertSuccessful();
    }

    public function test_402_soma_cota_e_comprado_quando_nenhuma_das_duas_cobre_o_custo(): void
    {
        // Cota 0, comprado 2: gerar_modelo custa 5 — nem a soma (2) cobre.
        $this->fakeOk();
        DB::table('planos')->update(['creditos_ia_mensais' => 0]);
        IaCreditoService::lancarCredito($this->empresa->id, 2, 'pi_bloqueio_1');

        $r = $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h());

        $r->assertStatus(402);
        $this->assertSame('creditos_esgotados', $r->json('codigo'));
        $this->assertSame(2, $r->json('saldo'));
        $this->assertSame(5, $r->json('custo_da_acao'));
    }

    public function test_cota_zerada_gasta_do_comprado_e_passa(): void
    {
        // Cota 0, comprado 5: gerar_modelo custa 5 — cabe inteiro no comprado.
        $this->fakeOk();
        DB::table('planos')->update(['creditos_ia_mensais' => 0]);
        IaCreditoService::lancarCredito($this->empresa->id, 5, 'pi_bloqueio_2');

        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h())
            ->assertSuccessful();

        $consumo = IaConsumo::where('empresa_id', $this->empresa->id)->where('acao', 'gerar_modelo')->first();
        $this->assertNotNull($consumo);
        $this->assertSame('compra', $consumo->origem_credito);
        $this->assertSame(0, IaCreditoService::saldo($this->empresa->id));
    }
}
