<?php

namespace Tests\Feature\Ia;

use App\Models\ConfiguracaoSaas;
use App\Models\Empresa;
use App\Models\IaConsumo;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Ia\IaCatalogo;
use App\Services\Ia\PacoteEmUsoException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * R6: pagina Admin pra editar o catalogo de creditos de IA (preco por acao e
 * pacotes avulsos), hoje travado em config/ia.php e so alteravel com deploy.
 */
class IaCatalogoAdminTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['tipo' => 'admin', 'ativo' => true, 'email_verified_at' => now()]);
    }

    private function empresaUser(): User
    {
        $empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Catalogo ' . uniqid(),
            'cnpj' => '93.' . random_int(100, 999) . '.000/0001-00',
            'email' => uniqid() . '@exemplo.test', 'ativo' => true,
        ]);
        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id, 'empresa_id' => $empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);

        return $user;
    }

    /** Payload valido de PUT, a partir do estado atual (default, sem override). */
    private function payloadValido(array $extra = []): array
    {
        return array_merge([
            'creditos_por_acao' => config('ia.creditos_por_acao'),
            'credito_padrao' => config('ia.credito_padrao'),
            'pacotes' => config('ia.pacotes'),
        ], $extra);
    }

    // ---- Autenticacao/autorizacao --------------------------------------

    public function test_empresa_nao_acessa_o_catalogo(): void
    {
        Sanctum::actingAs($this->empresaUser());

        $this->getJson('/api/admin/ia/catalogo')->assertStatus(403);
        $this->putJson('/api/admin/ia/catalogo', $this->payloadValido())->assertStatus(403);
    }

    public function test_sem_autenticacao_nao_acessa_o_catalogo(): void
    {
        $this->getJson('/api/admin/ia/catalogo')->assertStatus(401);
    }

    // ---- GET: defaults + override mesclados ----------------------------

    public function test_get_sem_override_devolve_os_defaults_do_config(): void
    {
        Sanctum::actingAs($this->admin());

        $resposta = $this->getJson('/api/admin/ia/catalogo')->assertOk();

        $resposta->assertJsonPath('credito_padrao', config('ia.credito_padrao'));
        $acoes = collect($resposta->json('acoes'))->keyBy('acao');
        $this->assertSame(5, $acoes['gerar_modelo']['creditos']);
        $this->assertFalse($acoes['gerar_modelo']['personalizado']);

        $pacotes = collect($resposta->json('pacotes'))->keyBy('chave');
        $this->assertSame(50, $pacotes['p50']['creditos']);
        $this->assertFalse($pacotes['p50']['personalizado']);
    }

    public function test_get_com_override_marca_o_que_foi_personalizado(): void
    {
        ConfiguracaoSaas::getConfig()->update([
            'ia_catalogo' => ['creditos_por_acao' => ['gerar_modelo' => 8]],
        ]);
        Sanctum::actingAs($this->admin());

        $resposta = $this->getJson('/api/admin/ia/catalogo')->assertOk();

        $acoes = collect($resposta->json('acoes'))->keyBy('acao');
        $this->assertSame(8, $acoes['gerar_modelo']['creditos']);
        $this->assertTrue($acoes['gerar_modelo']['personalizado']);
        $this->assertFalse($acoes['chat']['personalizado']);
    }

    // ---- PUT: grava o override e valida limites ------------------------

    public function test_put_grava_o_override_e_devolve_o_estado_mesclado(): void
    {
        Sanctum::actingAs($this->admin());

        $payload = $this->payloadValido([
            'creditos_por_acao' => array_merge(config('ia.creditos_por_acao'), ['gerar_modelo' => 10]),
        ]);

        $this->putJson('/api/admin/ia/catalogo', $payload)
            ->assertOk()
            ->assertJsonFragment(['acao' => 'gerar_modelo', 'creditos' => 10, 'personalizado' => true]);

        $this->assertSame(10, IaCatalogo::credito('gerar_modelo'));

        // Persistiu: uma nova leitura do GET confirma.
        $this->getJson('/api/admin/ia/catalogo')
            ->assertOk()
            ->assertJsonFragment(['acao' => 'gerar_modelo', 'creditos' => 10]);
    }

    public function test_put_recusa_creditos_de_acao_fora_do_limite(): void
    {
        Sanctum::actingAs($this->admin());

        $payload = $this->payloadValido([
            'creditos_por_acao' => array_merge(config('ia.creditos_por_acao'), ['gerar_modelo' => 101]),
        ]);

        $this->putJson('/api/admin/ia/catalogo', $payload)->assertStatus(422);
    }

    public function test_put_recusa_credito_padrao_fora_do_limite(): void
    {
        Sanctum::actingAs($this->admin());

        $this->putJson('/api/admin/ia/catalogo', $this->payloadValido(['credito_padrao' => 101]))
            ->assertStatus(422);
    }

    /**
     * Critical da revisao: `credito_padrao` e o custo cobrado de QUALQUER
     * acao sem entrada em `creditos_por_acao` (nome errado, acao nova sem
     * entrada em config/ia.php ainda) — 0 aqui e uso ilimitado e gratuito de
     * IA pra essas acoes. `config/ia.php:25` documenta isso.
     */
    public function test_put_recusa_credito_padrao_zero(): void
    {
        Sanctum::actingAs($this->admin());

        $this->putJson('/api/admin/ia/catalogo', $this->payloadValido(['credito_padrao' => 0]))
            ->assertStatus(422);

        // Nao gravou: o override continua o de antes (nenhum, aqui).
        $this->assertSame(config('ia.credito_padrao'), IaCatalogo::creditoPadrao());
    }

    /**
     * Defesa em profundidade: mesmo que `credito_padrao` chegue a 0 (ou
     * negativo) no override por qualquer caminho que nao seja o PUT validado
     * (bug futuro, escrita direta no banco, migracao de dados malfeita), o
     * helper que todo consumidor de dinheiro le nunca devolve menos que 1.
     */
    public function test_credito_padrao_tem_piso_de_seguranca_mesmo_com_override_zero(): void
    {
        ConfiguracaoSaas::getConfig()->update(['ia_catalogo' => ['credito_padrao' => 0]]);

        $this->assertSame(1, IaCatalogo::creditoPadrao());
        $this->assertSame(1, IaCatalogo::credito('acao_que_nao_existe'));
    }

    public function test_credito_padrao_tem_piso_de_seguranca_mesmo_com_override_negativo(): void
    {
        ConfiguracaoSaas::getConfig()->update(['ia_catalogo' => ['credito_padrao' => -5]]);

        $this->assertSame(1, IaCatalogo::creditoPadrao());
    }

    /**
     * Important da revisao: `IaCatalogo::salvar()` recalcula o override do
     * zero a partir do payload — uma acao AUSENTE reverteria seu override em
     * silencio para o default, sem erro nenhum. O PUT tem que recusar
     * payload incompleto em vez de aceitar um "PATCH disfarcado de PUT".
     */
    public function test_put_recusa_creditos_por_acao_incompleto(): void
    {
        ConfiguracaoSaas::getConfig()->update([
            'ia_catalogo' => ['creditos_por_acao' => ['gerar_modelo' => 9]],
        ]);
        Sanctum::actingAs($this->admin());

        $incompleto = config('ia.creditos_por_acao');
        unset($incompleto['gerar_modelo']);

        $this->putJson('/api/admin/ia/catalogo', $this->payloadValido(['creditos_por_acao' => $incompleto]))
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($msg) => str_contains($msg, 'gerar_modelo'));

        // Nao apagou o override existente em silencio.
        $this->assertSame(9, IaCatalogo::credito('gerar_modelo'));
    }

    public function test_put_recusa_creditos_por_acao_com_chave_desconhecida(): void
    {
        Sanctum::actingAs($this->admin());

        $comChaveExtra = array_merge(config('ia.creditos_por_acao'), ['acao_fantasma' => 5]);

        $this->putJson('/api/admin/ia/catalogo', $this->payloadValido(['creditos_por_acao' => $comChaveExtra]))
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($msg) => str_contains($msg, 'acao_fantasma'));
    }

    public function test_put_recusa_pacote_alem_do_limite_de_quantidade(): void
    {
        Sanctum::actingAs($this->admin());

        $pacotes = config('ia.pacotes');
        for ($i = 0; $i < 20; $i++) {
            $pacotes["extra{$i}"] = ['nome' => "Extra {$i}", 'creditos' => 10, 'preco_centavos' => 1000];
        }
        $this->assertGreaterThan(20, count($pacotes));

        $this->putJson('/api/admin/ia/catalogo', $this->payloadValido(['pacotes' => $pacotes]))
            ->assertStatus(422);
    }

    public function test_put_recusa_nome_de_pacote_acima_de_50_caracteres(): void
    {
        Sanctum::actingAs($this->admin());

        $payload = $this->payloadValido([
            'pacotes' => array_merge(config('ia.pacotes'), [
                'p50' => ['nome' => str_repeat('a', 51), 'creditos' => 50, 'preco_centavos' => 4900],
            ]),
        ]);

        $this->putJson('/api/admin/ia/catalogo', $payload)->assertStatus(422);
    }

    public function test_put_recusa_pacote_com_preco_abaixo_de_um_real(): void
    {
        Sanctum::actingAs($this->admin());

        $payload = $this->payloadValido([
            'pacotes' => array_merge(config('ia.pacotes'), [
                'p50' => ['nome' => '50 créditos', 'creditos' => 50, 'preco_centavos' => 99],
            ]),
        ]);

        $this->putJson('/api/admin/ia/catalogo', $payload)->assertStatus(422);
    }

    public function test_put_recusa_pacote_com_creditos_zero(): void
    {
        Sanctum::actingAs($this->admin());

        $payload = $this->payloadValido([
            'pacotes' => array_merge(config('ia.pacotes'), [
                'p50' => ['nome' => '50 créditos', 'creditos' => 0, 'preco_centavos' => 4900],
            ]),
        ]);

        $this->putJson('/api/admin/ia/catalogo', $payload)->assertStatus(422);
    }

    public function test_put_recusa_chave_de_pacote_invalida(): void
    {
        Sanctum::actingAs($this->admin());

        $payload = $this->payloadValido([
            'pacotes' => array_merge(config('ia.pacotes'), [
                'Pacote Invalido!' => ['nome' => 'x', 'creditos' => 10, 'preco_centavos' => 1000],
            ]),
        ]);

        $this->putJson('/api/admin/ia/catalogo', $payload)->assertStatus(422);
    }

    public function test_put_permite_adicionar_um_pacote_novo(): void
    {
        Sanctum::actingAs($this->admin());

        $payload = $this->payloadValido([
            'pacotes' => array_merge(config('ia.pacotes'), [
                'p10' => ['nome' => '10 créditos', 'creditos' => 10, 'preco_centavos' => 1500],
            ]),
        ]);

        $this->putJson('/api/admin/ia/catalogo', $payload)
            ->assertOk()
            ->assertJsonFragment(['chave' => 'p10', 'creditos' => 10, 'preco_centavos' => 1500]);

        $this->assertSame(['nome' => '10 créditos', 'creditos' => 10, 'preco_centavos' => 1500], IaCatalogo::pacote('p10'));
    }

    public function test_put_permite_remover_pacote_sem_compra_recente(): void
    {
        Sanctum::actingAs($this->admin());

        $pacotes = config('ia.pacotes');
        unset($pacotes['p200']);

        $this->putJson('/api/admin/ia/catalogo', $this->payloadValido(['pacotes' => $pacotes]))
            ->assertOk()
            ->assertJsonMissing(['chave' => 'p200']);

        $this->assertNull(IaCatalogo::pacote('p200'));
    }

    // ---- Removal safety: compra recente bloqueia a remocao -------------

    public function test_put_recusa_remover_pacote_com_compra_nos_ultimos_90_dias(): void
    {
        $empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Compradora', 'cnpj' => '94.000.000/0001-00',
            'email' => 'compradora@exemplo.test', 'ativo' => true,
        ]);
        IaConsumo::create([
            'empresa_id' => $empresa->id, 'user_id' => null, 'acao' => 'compra_pacote',
            'creditos' => -200, 'origem_credito' => 'compra', 'pacote_chave' => 'p200',
            'custo_centavos' => 16900, 'medicao' => 'provedor',
            'referencia' => 'pi_compra_recente', 'ciclo_inicio' => now()->startOfMonth()->toDateString(),
        ]);

        Sanctum::actingAs($this->admin());

        $pacotes = config('ia.pacotes');
        unset($pacotes['p200']);

        $this->putJson('/api/admin/ia/catalogo', $this->payloadValido(['pacotes' => $pacotes]))
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($msg) => str_contains($msg, 'p200'));

        // Nao removeu: o pacote continua no catalogo.
        $this->assertNotNull(IaCatalogo::pacote('p200'));
    }

    public function test_put_permite_remover_pacote_com_compra_com_mais_de_90_dias(): void
    {
        $empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Compradora Antiga', 'cnpj' => '95.000.000/0001-00',
            'email' => 'compradora-antiga@exemplo.test', 'ativo' => true,
        ]);
        $consumo = IaConsumo::create([
            'empresa_id' => $empresa->id, 'user_id' => null, 'acao' => 'compra_pacote',
            'creditos' => -200, 'origem_credito' => 'compra', 'pacote_chave' => 'p200',
            'custo_centavos' => 16900, 'medicao' => 'provedor',
            'referencia' => 'pi_compra_antiga', 'ciclo_inicio' => now()->subMonths(5)->startOfMonth()->toDateString(),
        ]);
        // Eloquent sobrescreve created_at no insert mesmo se passado no
        // create(); precisa de um UPDATE direto na tabela pra "voltar no
        // tempo" — o model recusa update() (imutavel por contrato), entao
        // isso e feito na tabela, nunca via IaConsumo::update().
        DB::table('ia_consumos')->where('id', $consumo->id)->update(['created_at' => now()->subDays(120)]);

        Sanctum::actingAs($this->admin());

        $pacotes = config('ia.pacotes');
        unset($pacotes['p200']);

        $this->putJson('/api/admin/ia/catalogo', $this->payloadValido(['pacotes' => $pacotes]))
            ->assertOk();

        $this->assertNull(IaCatalogo::pacote('p200'));
    }

    // ---- Minor: memoizacao por request -----------------------------------

    /**
     * `estadoAdmin()` chama `credito()`/`pacotes()`/`creditoPadrao()` varias
     * vezes (uma por acao, mais pacotes, mais o padrao) — sem memoizar o
     * override, cada uma dispara sua propria query em `configuracoes_saas`.
     */
    public function test_override_e_memoizado_por_request(): void
    {
        // Garante a linha singleton ja criada antes de medir: senao a
        // primeira leitura tambem dispara o INSERT do getConfig() e
        // contaminaria a contagem que queremos isolar (a do cache).
        ConfiguracaoSaas::getConfig();

        DB::enableQueryLog();

        IaCatalogo::estadoAdmin();

        $queries = array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'configuracoes_saas'));
        DB::disableQueryLog();

        $this->assertCount(1, $queries, 'estadoAdmin() deveria ler configuracoes_saas uma unica vez (cache por request).');
    }

    // ---- Servico direto: mensagem da excecao ----------------------------

    public function test_service_lanca_excecao_com_a_chave_do_pacote_em_uso(): void
    {
        $empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Servico', 'cnpj' => '96.000.000/0001-00',
            'email' => 'servico@exemplo.test', 'ativo' => true,
        ]);
        IaConsumo::create([
            'empresa_id' => $empresa->id, 'user_id' => null, 'acao' => 'compra_pacote',
            'creditos' => -50, 'origem_credito' => 'compra', 'pacote_chave' => 'p50',
            'custo_centavos' => 4900, 'medicao' => 'provedor',
            'referencia' => 'pi_servico_direto', 'ciclo_inicio' => now()->startOfMonth()->toDateString(),
        ]);

        $this->expectException(PacoteEmUsoException::class);

        IaCatalogo::salvar(
            config('ia.creditos_por_acao'),
            config('ia.credito_padrao'),
            ['p200' => config('ia.pacotes.p200')]
        );
    }
}
