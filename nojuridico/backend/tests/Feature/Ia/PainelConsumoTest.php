<?php

namespace Tests\Feature\Ia;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\IaConsumo;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Ia\IaCreditoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tarefa 8: painel de consumo de IA (empresa e admin).
 *
 * Nao passa pelo IaExecutor — os testes seguram os fatos direto no ledger
 * (`IaConsumo::create`) e conferem so o que o painel devolve, que e o
 * contrato desta tarefa.
 */
class PainelConsumoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private Plano $plano;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Painel Consumo', 'cnpj' => '92.000.000/0001-00',
            'email' => 'painel@exemplo.test', 'ativo' => true,
        ]);

        $this->plano = Plano::create([
            'nome' => 'Com IA', 'valor' => 100, 'duracao' => 30,
            'modulos' => ['contratos', 'ia'], 'creditos_ia_mensais' => 100,
        ]);
        DB::table('assinaturas')->insert([
            'plano_id' => $this->plano->id, 'empresa_id' => $this->empresa->id,
            'data_inicio' => now()->subMonth()->toDateString(),
            'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true, 'valor_plano' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function h(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    private function ownerUser(): User
    {
        $u = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $u->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);

        return $u;
    }

    private function usuarioCom(array $habilidades): User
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

        return $u;
    }

    private function registrarConsumo(int $userId, string $acao, int $creditos, string $medicao = 'provedor'): IaConsumo
    {
        return IaConsumo::create([
            'empresa_id' => $this->empresa->id,
            'user_id' => $userId,
            'acao' => $acao,
            'tokens_entrada' => 100,
            'tokens_saida' => 200,
            'creditos' => $creditos,
            'origem_credito' => 'cota',
            'custo_centavos' => 10,
            'medicao' => $medicao,
            'ciclo_inicio' => IaCreditoService::cicloAtual($this->empresa->id)->toDateString(),
        ]);
    }

    public function test_por_usuario_ausente_sem_habilidade_presente_com_ela_e_owner_sempre_ve(): void
    {
        $owner = $this->ownerUser();
        $semUsuarios = $this->usuarioCom(['ai_config.visualizar']);
        $comUsuarios = $this->usuarioCom(['ai_config.visualizar', 'usuarios.visualizar']);

        $this->registrarConsumo($owner->id, 'melhorar', 1);

        Sanctum::actingAs($owner);
        $rOwner = $this->getJson('/api/empresa/ia/consumo', $this->h());
        $rOwner->assertOk();
        $this->assertArrayHasKey('por_usuario', $rOwner->json());

        Sanctum::actingAs($semUsuarios);
        $rSem = $this->getJson('/api/empresa/ia/consumo', $this->h());
        $rSem->assertOk();
        $this->assertArrayNotHasKey('por_usuario', $rSem->json());

        Sanctum::actingAs($comUsuarios);
        $rCom = $this->getJson('/api/empresa/ia/consumo', $this->h());
        $rCom->assertOk();
        $this->assertArrayHasKey('por_usuario', $rCom->json());
    }

    public function test_endpoint_agregado_exige_permissao_de_visualizacao_de_ia(): void
    {
        $semPermissaoNenhuma = $this->usuarioCom(['usuarios.visualizar']);

        Sanctum::actingAs($semPermissaoNenhuma);
        $this->getJson('/api/empresa/ia/consumo', $this->h())->assertStatus(403);
    }

    public function test_meu_de_a_nao_inclui_consumo_de_b(): void
    {
        $userA = $this->ownerUser();
        $userB = $this->usuarioCom([]);

        $this->registrarConsumo($userA->id, 'melhorar', 1);
        $this->registrarConsumo($userB->id, 'chat', 1);

        Sanctum::actingAs($userA);
        $r = $this->getJson('/api/empresa/ia/consumo/meu', $this->h());
        $r->assertOk();

        $acoes = collect($r->json('por_acao'))->pluck('acao')->all();
        $this->assertSame(['melhorar'], $acoes);
        $this->assertSame(1, $r->json('gasto'));
    }

    public function test_meu_esta_sempre_disponivel_mesmo_sem_nenhuma_habilidade(): void
    {
        $semNada = $this->usuarioCom([]);

        Sanctum::actingAs($semNada);
        $this->getJson('/api/empresa/ia/consumo/meu', $this->h())->assertOk();
    }

    /**
     * A identidade que vale por construcao no modelo de duas contas e
     * `gasto == cota - saldo_cota` — nao `cota - saldo` (saldo total). `saldo`
     * soma tambem `saldo_comprado`, que acumula de TODOS os ciclos (nao so o
     * atual) e nao entra no `gasto` do ciclo corrente; um saldo comprado
     * residual faria `cota - saldo` divergir de `gasto` sem que nada esteja
     * errado. Este teste lanca um credito comprado de proposito, para provar
     * que a igualdade correta se sustenta mesmo com `saldo_comprado > 0`.
     */
    public function test_soma_por_acao_igual_gasto_igual_cota_menos_saldo_cota(): void
    {
        $owner = $this->ownerUser();
        $this->registrarConsumo($owner->id, 'gerar_modelo', 5);
        $this->registrarConsumo($owner->id, 'melhorar', 1);
        $this->registrarConsumo($owner->id, 'melhorar', 1);
        IaCreditoService::lancarCredito($this->empresa->id, 30, 'pi_painel_identidade');

        Sanctum::actingAs($owner);
        $r = $this->getJson('/api/empresa/ia/consumo', $this->h());
        $r->assertOk();

        $data = $r->json();
        $somaPorAcao = collect($data['por_acao'])->sum('creditos');

        $this->assertSame(7, $somaPorAcao);
        $this->assertSame($somaPorAcao, $data['gasto']);
        $this->assertSame($data['gasto'], $data['cota'] - $data['saldo_cota']);
        $this->assertSame(30, $data['saldo_comprado']);
        $this->assertSame($data['saldo'], $data['saldo_cota'] + $data['saldo_comprado']);
    }

    public function test_compra_de_pacote_nao_entra_em_por_acao_nem_em_gasto(): void
    {
        $owner = $this->ownerUser();
        $this->registrarConsumo($owner->id, 'melhorar', 1);
        IaCreditoService::lancarCredito($this->empresa->id, 50, 'pi_painel_1');

        Sanctum::actingAs($owner);
        $r = $this->getJson('/api/empresa/ia/consumo', $this->h());
        $r->assertOk();

        $data = $r->json();
        $acoes = collect($data['por_acao'])->pluck('acao')->all();
        $this->assertNotContains('compra_pacote', $acoes);
        $this->assertSame(1, $data['gasto']);
        $this->assertSame(50, $data['saldo_comprado']);
        $this->assertCount(1, $data['pacotes_comprados']);
        $this->assertSame(50, $data['pacotes_comprados'][0]['creditos']);
    }

    /**
     * Ruling 27 (final review, I2): consumo debitado da conta comprada tambem
     * grava `origem_credito = 'compra'` — sem o filtro por `acao =
     * 'compra_pacote'`, cada chamada apos a cota acabar apareceria em
     * "pacotes comprados" como uma compra fantasma.
     */
    public function test_consumo_com_origem_compra_nao_aparece_como_pacote_comprado(): void
    {
        $owner = $this->ownerUser();
        IaCreditoService::lancarCredito($this->empresa->id, 50, 'pi_painel_2');

        IaConsumo::create([
            'empresa_id' => $this->empresa->id,
            'user_id' => $owner->id,
            'acao' => 'melhorar',
            'tokens_entrada' => 100,
            'tokens_saida' => 200,
            'creditos' => 1,
            'origem_credito' => 'compra',
            'custo_centavos' => 10,
            'medicao' => 'provedor',
            'ciclo_inicio' => IaCreditoService::cicloAtual($this->empresa->id)->toDateString(),
        ]);

        Sanctum::actingAs($owner);
        $r = $this->getJson('/api/empresa/ia/consumo', $this->h());
        $r->assertOk();

        $data = $r->json();
        $this->assertCount(1, $data['pacotes_comprados']);
        $this->assertSame(50, $data['pacotes_comprados'][0]['creditos']);
    }

    /**
     * Ruling 26 (final review, I1): compra de pacote nao e chamada de IA nem
     * custo de provedor — `custo_centavos` da compra e o preco pago pelo
     * cliente (ver IaCreditoService::lancarCredito), nao o custo do
     * provedor. Misturar os dois faria o painel de margem mentir.
     */
    public function test_admin_nao_soma_compra_de_pacote_como_consumo_nem_como_custo(): void
    {
        $owner = $this->ownerUser();
        $this->registrarConsumo($owner->id, 'melhorar', 1);
        IaCreditoService::lancarCredito($this->empresa->id, 50, 'pi_painel_admin', 999);

        $admin = User::factory()->create(['tipo' => 'admin', 'ativo' => true]);
        Sanctum::actingAs($admin);

        $r = $this->getJson('/api/admin/ia/consumo');
        $r->assertOk();

        $linha = collect($r->json())->firstWhere('empresa_id', $this->empresa->id);
        $this->assertNotNull($linha);
        $this->assertSame(1, $linha['chamadas']);
        $this->assertSame(1, $linha['creditos']);
        $this->assertSame(10, $linha['custo_centavos']);
    }

    public function test_admin_lista_por_empresa_e_empresa_com_medicao_estimada_aparece_com_estimadas_maior_que_zero(): void
    {
        $owner = $this->ownerUser();
        $this->registrarConsumo($owner->id, 'melhorar', 1, 'provedor');
        $this->registrarConsumo($owner->id, 'chat', 1, 'estimada');

        $admin = User::factory()->create(['tipo' => 'admin', 'ativo' => true]);
        Sanctum::actingAs($admin);

        $r = $this->getJson('/api/admin/ia/consumo');
        $r->assertOk();

        $linha = collect($r->json())->firstWhere('empresa_id', $this->empresa->id);
        $this->assertNotNull($linha);
        $this->assertSame(2, $linha['chamadas']);
        $this->assertSame(2, $linha['creditos']);
        $this->assertGreaterThan(0, $linha['tokens']);
        $this->assertGreaterThan(0, $linha['custo_centavos']);
        $this->assertGreaterThan(0, $linha['estimadas']);
    }

    public function test_admin_nao_e_acessivel_por_usuario_de_empresa(): void
    {
        $owner = $this->ownerUser();
        Sanctum::actingAs($owner);

        $this->getJson('/api/admin/ia/consumo')->assertStatus(403);
    }
}
