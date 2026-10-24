<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Models\Empresa;
use App\Models\IaConsumo;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\AiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Modelo hibrido de IA (Fatia C, Tarefa 0): a empresa escolhe entre usar a
 * PROPRIA chave da OpenAI ou o plano de creditos da NoJuridico.
 *
 * - `propria`: medimos o consumo (a empresa precisa ver uso e custo), mas nao
 *   debitamos credito e nao bloqueamos por cota — quem paga a OpenAI e ela.
 * - `plataforma`: debita e bloqueia ao esgotar, como sempre foi.
 *
 * As chaves usadas aqui sao literais de teste, nunca uma chave real.
 */
class ModeloHibridoTest extends TestCase
{
    use RefreshDatabase;

    private int $seqCnpj = 30;

    private function plataforma(): AiConfig
    {
        return AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-plataforma-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
    }

    /**
     * Empresa com assinatura ativa.
     *
     * As duas coisas que o plano diz sobre IA sao INDEPENDENTES, e por isso
     * sao dois parametros:
     *
     * - `$moduloIa`: `ia` em `planos.modulos` -- o DIREITO ao modulo.
     * - `$creditos`: `planos.creditos_ia_mensais` -- a COTA. `null` aqui e
     *   "cota nao configurada", nao "plano sem IA" (e o retrato de producao
     *   hoje: modulo `ia` contratado, coluna de creditos nula).
     */
    private function empresaComPlano(string $sufixo, ?int $creditos = 1000, bool $moduloIa = true): Empresa
    {
        $empresa = Empresa::forceCreate([
            'razao_social' => "Empresa Hibrida $sufixo",
            'cnpj' => sprintf('%02d.444.555/0001-66', $this->seqCnpj++),
            'email' => "hibrido-$sufixo@exemplo.test",
            'ativo' => true,
        ]);

        $plano = Plano::create([
            'nome' => "Plano $sufixo", 'valor' => 100, 'duracao' => 30,
            'modulos' => $moduloIa ? ['contratos', 'ia'] : ['contratos'],
            'creditos_ia_mensais' => $creditos,
        ]);
        DB::table('assinaturas')->insert([
            'plano_id' => $plano->id, 'empresa_id' => $empresa->id,
            'data_inicio' => now()->subMonth()->toDateString(),
            'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true, 'valor_plano' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $empresa;
    }

    private function autenticar(Empresa $empresa): User
    {
        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id, 'empresa_id' => $empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function fakeOk(): void
    {
        // Volume alto de proposito: com a tabela de custo do Luna (centavos
        // por MILHAO de tokens, bem mais barata que a do gpt-4o), poucas
        // centenas de tokens arredondam para 0 centavo e o teste de "custo >
        // 0" abaixo nao provaria nada.
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => '<p>resultado</p>']]],
            'usage' => ['prompt_tokens' => 20_000, 'completion_tokens' => 50_000],
            'model' => 'gpt-4o',
        ])]);
    }

    private function h(Empresa $empresa): array
    {
        return ['X-Empresa-Id' => (string) $empresa->id];
    }

    /**
     * Criterio 1: chave propria consome sem debito e sem bloqueio, mas com
     * linha de medicao no extrato.
     */
    public function test_criterio_1_chave_propria_consome_sem_debito_e_sem_bloqueio(): void
    {
        $this->plataforma();
        // Cota 0 de proposito: no plano isso barraria com 402. Com chave
        // propria a cota nao tem nada a dizer.
        $empresa = $this->empresaComPlano('propria', creditos: 0);
        AiConfig::forceCreate([
            'empresa_id' => $empresa->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-do-cliente-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
        $empresa->forceFill(['ia_origem' => 'propria'])->save();
        $this->autenticar($empresa);
        $this->fakeOk();

        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h($empresa))
            ->assertSuccessful();

        // A chamada saiu com a chave da empresa, nao com a da plataforma.
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer sk-do-cliente-teste'));

        $linhas = IaConsumo::where('empresa_id', $empresa->id)->get();
        $this->assertCount(1, $linhas, 'a medicao continua acontecendo com chave propria');
        $this->assertSame(0, (int) $linhas->first()->creditos, 'chave propria nao debita credito');
        $this->assertSame('propria', $linhas->first()->origem_credito);
        $this->assertSame(20_000, (int) $linhas->first()->tokens_entrada);
        $this->assertSame(50_000, (int) $linhas->first()->tokens_saida);
        $this->assertGreaterThan(0, (int) $linhas->first()->custo_centavos, 'o cliente precisa ver o custo mesmo pagando a OpenAI direto');

        // Segunda chamada tambem passa: nao ha saldo a esgotar.
        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'y'], $this->h($empresa))
            ->assertSuccessful();
        $this->assertSame(2, IaConsumo::where('empresa_id', $empresa->id)->count());
    }

    /** A chave da propria empresa, ativa -- o que faz `propria` ser uma origem valida. */
    private function darChavePropria(Empresa $empresa): void
    {
        AiConfig::forceCreate([
            'empresa_id' => $empresa->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-do-cliente-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
        $empresa->forceFill(['ia_origem' => 'propria'])->save();
    }

    /**
     * Os SEIS cruzamentos de (modulo `ia` no plano) x (origem) x (cota).
     *
     * Sao TRES perguntas diferentes, e confundi-las custou caro nos dois
     * sentidos:
     *
     * - DIREITO AO MODULO: `ia` em `planos.modulos`. Vale para as duas
     *   origens -- pagar a propria OpenAI nao compra o modulo da NoJuridico.
     * - COTA: `planos.creditos_ia_mensais`. So para a origem `plataforma`.
     * - SALDO: cota menos consumo do ciclo, mais comprado. Idem.
     *
     * `creditos_ia_mensais IS NULL` NAO e "plano sem IA": e cota nao
     * configurada. E o retrato de producao hoje -- as seis empresas de chave
     * propria tem o modulo `ia` contratado E a coluna nula -- entao o caso 3
     * abaixo e o que impede a regressao de voltar.
     */
    public function test_modulo_ia_manda_nas_duas_origens_e_a_cota_so_na_plataforma(): void
    {
        $this->plataforma();
        $this->fakeOk();

        // 1) modulo SIM + plataforma + cota definida: passa e debita.
        $comCota = $this->empresaComPlano('gate-plataforma-com-cota');
        $this->autenticar($comCota);
        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h($comCota))
            ->assertSuccessful();
        $this->assertSame(5, (int) IaConsumo::where('empresa_id', $comCota->id)->sum('creditos'));

        // 2) modulo SIM + plataforma + cota NULA: barrado, exatamente como
        //    antes desta fatia -- sem cota configurada nao ha de onde debitar
        //    o que a NoJuridico paga ao provedor.
        $plataformaSemCota = $this->empresaComPlano('gate-plataforma-sem-cota', creditos: null);
        $this->autenticar($plataformaSemCota);
        $r = $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h($plataformaSemCota));
        $r->assertStatus(402);
        $this->assertStringContainsString('plano', mb_strtolower((string) $r->json('message')));
        $this->assertSame(0, IaConsumo::where('empresa_id', $plataformaSemCota->id)->count());

        // 3) modulo SIM + propria + cota NULA: PASSA. Este e o retrato exato
        //    das seis empresas de producao -- barrar aqui desligaria a IA de
        //    quem esta fatia veio proteger.
        $propriaSemCota = $this->empresaComPlano('gate-propria-sem-cota', creditos: null);
        $this->darChavePropria($propriaSemCota);
        $this->autenticar($propriaSemCota);
        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h($propriaSemCota))
            ->assertSuccessful();
        $linha = IaConsumo::where('empresa_id', $propriaSemCota->id)->firstOrFail();
        $this->assertSame(0, (int) $linha->creditos);
        $this->assertSame('propria', $linha->origem_credito);

        // 4) modulo SIM + propria + cota ZERADA: passa igual -- cota nao tem
        //    nada a dizer para quem paga a propria OpenAI.
        $propriaComCotaZero = $this->empresaComPlano('gate-propria-cota-zero', creditos: 0);
        $this->darChavePropria($propriaComCotaZero);
        $this->autenticar($propriaComCotaZero);
        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h($propriaComCotaZero))
            ->assertSuccessful();
        $this->assertSame(0, (int) IaConsumo::where('empresa_id', $propriaComCotaZero->id)->sum('creditos'));

        // 5) modulo NAO + plataforma: barrado pelo direito ao modulo.
        $semModuloPlataforma = $this->empresaComPlano('gate-sem-modulo-plataforma', moduloIa: false);
        $this->autenticar($semModuloPlataforma);
        $r = $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h($semModuloPlataforma));
        $r->assertStatus(402);
        $this->assertStringContainsString('plano', mb_strtolower((string) $r->json('message')));
        $this->assertSame(0, IaConsumo::where('empresa_id', $semModuloPlataforma->id)->count());

        // 6) modulo NAO + propria: TAMBEM barrado, mesmo com cota cheia e
        //    chave propria ativa. E o furo que o I4 fechou.
        $semModuloPropria = $this->empresaComPlano('gate-sem-modulo-propria', moduloIa: false);
        $this->darChavePropria($semModuloPropria);
        $this->autenticar($semModuloPropria);
        $r = $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h($semModuloPropria));
        $r->assertStatus(402);
        $this->assertStringContainsString('plano', mb_strtolower((string) $r->json('message')));
        $this->assertSame(0, IaConsumo::where('empresa_id', $semModuloPropria->id)->count());
    }

    /** Criterio 2: no plano da plataforma, debita e bloqueia ao esgotar. */
    public function test_criterio_2_plataforma_debita_e_bloqueia_ao_esgotar(): void
    {
        $this->plataforma();
        // gerar_modelo custa 5: a primeira passa, a segunda barra.
        $empresa = $this->empresaComPlano('plataforma', creditos: 5);
        $this->autenticar($empresa);
        $this->fakeOk();

        $this->assertSame('plataforma', $empresa->fresh()->iaOrigem());

        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h($empresa))
            ->assertSuccessful();

        $linha = IaConsumo::where('empresa_id', $empresa->id)->firstOrFail();
        $this->assertSame(5, (int) $linha->creditos);
        $this->assertSame('cota', $linha->origem_credito);

        $r = $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'y'], $this->h($empresa));
        $r->assertStatus(402);
        $this->assertSame('creditos_esgotados', $r->json('codigo'));
    }

    /** Criterio 3: trocar a origem muda o comportamento na chamada seguinte. */
    public function test_criterio_3_trocar_a_origem_muda_o_comportamento_na_chamada_seguinte(): void
    {
        $this->plataforma();
        $empresa = $this->empresaComPlano('troca', creditos: 5);
        AiConfig::forceCreate([
            'empresa_id' => $empresa->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-do-cliente-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
        $this->autenticar($empresa);
        $this->fakeOk();

        // Comeca na plataforma: consome os 5 creditos da cota.
        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h($empresa))
            ->assertSuccessful();
        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'y'], $this->h($empresa))
            ->assertStatus(402);

        // Troca para a chave propria pela tela Configuracoes > IA.
        $this->putJson('/api/empresa/ia/origem', ['ia_origem' => 'propria'], $this->h($empresa))
            ->assertOk()
            ->assertJson(['ia_origem' => 'propria']);

        // A chamada seguinte passa, sem debitar.
        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'z'], $this->h($empresa))
            ->assertSuccessful();
        $this->assertSame(
            5,
            (int) IaConsumo::where('empresa_id', $empresa->id)->sum('creditos'),
            'so o consumo do periodo na plataforma foi debitado'
        );

        // E voltando para a plataforma, volta a barrar.
        $this->putJson('/api/empresa/ia/origem', ['ia_origem' => 'plataforma'], $this->h($empresa))
            ->assertOk();
        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'w'], $this->h($empresa))
            ->assertStatus(402);
    }

    /** Criterio 4: empresa sem config nenhuma e origem plataforma usa a chave da plataforma. */
    public function test_empresa_sem_config_nenhuma_usa_a_chave_da_plataforma(): void
    {
        $this->plataforma();
        $empresa = $this->empresaComPlano('sem-config');
        $this->autenticar($empresa);
        $this->fakeOk();

        $this->assertSame(0, AiConfig::where('empresa_id', $empresa->id)->count());
        $this->assertSame('sk-plataforma-teste', AiConfig::paraEmpresa($empresa->id)->api_key);
        $this->assertSame('sk-plataforma-teste', AiService::paraEmpresa($empresa->id)->configAtual()->api_key);

        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h($empresa))
            ->assertSuccessful();

        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer sk-plataforma-teste'));
        $this->assertSame(5, (int) IaConsumo::where('empresa_id', $empresa->id)->sum('creditos'));
    }

    /**
     * Origem `propria` sem chave ativa NAO cai na chave da plataforma: seria o
     * pior dos mundos — a NoJuridico pagando a OpenAI sem debitar credito.
     */
    public function test_origem_propria_sem_chave_ativa_nao_usa_a_da_plataforma(): void
    {
        $this->plataforma();
        $empresa = $this->empresaComPlano('propria-sem-chave');
        $empresa->forceFill(['ia_origem' => 'propria'])->save();
        $this->autenticar($empresa);
        Http::fake();

        $this->assertNull(AiConfig::paraEmpresa($empresa->id));

        $r = $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h($empresa));

        $r->assertStatus(500);
        $this->assertStringContainsString('chave', mb_strtolower((string) $r->json('message')));
        Http::assertNothingSent();
    }

    /** A troca para `propria` exige uma chave propria ativa — senao a IA pararia. */
    public function test_trocar_para_propria_sem_chave_e_recusado_com_explicacao(): void
    {
        $this->plataforma();
        $empresa = $this->empresaComPlano('troca-sem-chave');
        $this->autenticar($empresa);

        $r = $this->putJson('/api/empresa/ia/origem', ['ia_origem' => 'propria'], $this->h($empresa));

        $r->assertStatus(422);
        $this->assertSame('sem_chave_propria', $r->json('codigo'));
        $this->assertSame('plataforma', $empresa->fresh()->iaOrigem());
    }

    /** A empresa volta a poder cadastrar a propria chave. */
    public function test_empresa_pode_cadastrar_a_propria_chave(): void
    {
        $empresa = $this->empresaComPlano('cadastro');
        $this->autenticar($empresa);

        $r = $this->postJson('/api/empresa/ai-configs', [
            'provider' => 'openai', 'model' => 'gpt-4o', 'api_key' => 'sk-do-cliente-teste', 'ativo' => true,
        ], $this->h($empresa));

        $r->assertStatus(201);
        // A chave nunca volta na resposta.
        $this->assertArrayNotHasKey('api_key', $r->json());
        $this->assertSame(1, AiConfig::where('empresa_id', $empresa->id)->where('ativo', true)->count());
    }

    /** O painel diz qual origem esta em uso; saldo/pacotes so na plataforma. */
    public function test_painel_de_consumo_mostra_a_origem_e_esconde_saldo_na_chave_propria(): void
    {
        $this->plataforma();
        $empresa = $this->empresaComPlano('painel');
        AiConfig::forceCreate([
            'empresa_id' => $empresa->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-do-cliente-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
        $this->autenticar($empresa);
        $this->fakeOk();

        $r = $this->getJson('/api/empresa/ia/consumo', $this->h($empresa));
        $r->assertOk();
        $this->assertSame('plataforma', $r->json('ia_origem'));
        $this->assertNotNull($r->json('saldo'));

        $this->putJson('/api/empresa/ia/origem', ['ia_origem' => 'propria'], $this->h($empresa))->assertOk();
        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h($empresa))->assertSuccessful();

        $r = $this->getJson('/api/empresa/ia/consumo', $this->h($empresa));
        $r->assertOk();
        $this->assertSame('propria', $r->json('ia_origem'));
        $this->assertNull($r->json('saldo'), 'saldo nao faz sentido para quem paga a propria OpenAI');
        $this->assertNull($r->json('pacotes_comprados'));
        // Uso e custo aparecem nos dois casos.
        $this->assertSame(1, $r->json('por_acao.0.chamadas'));
        $this->assertGreaterThan(0, (int) $r->json('custo_centavos'));
    }

    /** As duas migrations, com o `migrations` do banco no estado que se quer testar. */
    private function rodarMigrationsDoHibrido(): string
    {
        $criterio = (require database_path('migrations/2026_09_08_100000_add_ia_origem_to_empresas.php'))->marcarOrigens();
        (require database_path('migrations/2026_09_08_100001_reverter_desativacao_de_chaves_de_empresa.php'))->up();

        return $criterio;
    }

    /**
     * Ramo 1 — banco onde a `120002` JA rodou com o codigo antigo (staging):
     * ela apagou o `ativo` de todas as chaves de empresa, entao so resta a
     * heuristica, e as chaves voltam ao ar.
     */
    public function test_migration_usa_a_heuristica_onde_a_120002_ja_apagou_o_ativo(): void
    {
        $this->plataforma();

        $comChave = $this->empresaComPlano('mig-com-chave');
        $config = AiConfig::forceCreate([
            'empresa_id' => $comChave->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-do-cliente-teste', 'ativo' => false, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $semChave = $this->empresaComPlano('mig-sem-chave');
        AiConfig::forceCreate([
            'empresa_id' => $semChave->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => '', 'ativo' => false, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $soGemini = $this->empresaComPlano('mig-gemini');
        $configGemini = AiConfig::forceCreate([
            'empresa_id' => $soGemini->id, 'provider' => 'gemini', 'model' => 'gemini-pro',
            'api_key' => 'chave-gemini-teste', 'ativo' => false, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $nenhuma = $this->empresaComPlano('mig-nenhuma');

        // Estado exato que a versao antiga da 120002 deixava.
        DB::table('empresas')->update(['ia_origem' => 'plataforma']);
        DB::table('ai_configs')->whereNotNull('empresa_id')->update(['ativo' => false]);
        $this->marcarConsolidacaoComoDeploymentAnterior();

        $this->assertSame('heuristica', $this->rodarMigrationsDoHibrido());

        $this->assertSame('propria', $comChave->fresh()->iaOrigem());
        $this->assertTrue((bool) $config->fresh()->ativo, 'a chave da empresa volta ao ar');

        $this->assertSame('plataforma', $semChave->fresh()->iaOrigem(), 'config sem api_key nao e chave propria');
        $this->assertSame('plataforma', $soGemini->fresh()->iaOrigem(), 'gemini esta desativado no ambiente: reativar quebraria a IA da empresa');
        $this->assertFalse((bool) $configGemini->fresh()->ativo);
        $this->assertSame('plataforma', $nenhuma->fresh()->iaOrigem());
    }

    /**
     * Ramo 2 — banco onde a `120002` NAO rodou (producao): `ativo` e a
     * verdade. Quem esta ligado vira `propria`; quem a empresa DESLIGOU de
     * proposito continua desligado e em `plataforma` — reativar seria fazer
     * ela pagar a propria OpenAI sem ter pedido.
     */
    public function test_migration_respeita_o_ativo_onde_a_120002_nao_rodou(): void
    {
        $this->plataforma();

        $ligada = $this->empresaComPlano('mig-ligada');
        $configLigada = AiConfig::forceCreate([
            'empresa_id' => $ligada->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-do-cliente-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $desligadaDeProposito = $this->empresaComPlano('mig-desligada');
        $configDesligada = AiConfig::forceCreate([
            'empresa_id' => $desligadaDeProposito->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-do-cliente-teste', 'ativo' => false, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        DB::table('empresas')->update(['ia_origem' => 'plataforma']);
        DB::table('migrations')->where('migration', '2026_08_29_120002_consolidar_config_ia_da_plataforma')->delete();

        $this->assertSame('ativo', $this->rodarMigrationsDoHibrido());

        $this->assertSame('propria', $ligada->fresh()->iaOrigem());
        $this->assertTrue((bool) $configLigada->fresh()->ativo);

        $this->assertSame('plataforma', $desligadaDeProposito->fresh()->iaOrigem());
        $this->assertFalse((bool) $configDesligada->fresh()->ativo, 'chave desligada de proposito nao volta sozinha');
    }

    /**
     * A `120002` rodando NESTA MESMA leva (o caso de producao no proximo
     * deploy) nao aciona a heuristica: o codigo dela hoje nao desativa mais
     * chave nenhuma, entao o `ativo` que ela deixa para tras e confiavel.
     */
    public function test_120002_rodando_no_mesmo_deploy_nao_aciona_a_heuristica(): void
    {
        $this->plataforma();

        $desligada = $this->empresaComPlano('mig-mesmo-deploy');
        $config = AiConfig::forceCreate([
            'empresa_id' => $desligada->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-do-cliente-teste', 'ativo' => false, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        DB::table('empresas')->update(['ia_origem' => 'plataforma']);
        // `RefreshDatabase` grava tudo num batch so: a 120002 esta no maior
        // batch da tabela, que e exatamente o retrato de "rodou agora".
        $this->assertSame(
            (int) DB::table('migrations')->max('batch'),
            (int) DB::table('migrations')->where('migration', '2026_08_29_120002_consolidar_config_ia_da_plataforma')->value('batch'),
        );

        $this->assertSame('ativo', $this->rodarMigrationsDoHibrido());

        $this->assertSame('plataforma', $desligada->fresh()->iaOrigem());
        $this->assertFalse((bool) $config->fresh()->ativo);
    }

    /**
     * Terceira condicao da deteccao: a 120002 rodou num deploy anterior, mas
     * alguem religou uma chave depois — `ativo` voltou a significar alguma
     * coisa, entao a heuristica nao entra.
     */
    public function test_chave_religada_depois_da_120002_desarma_a_heuristica(): void
    {
        $this->plataforma();

        $religada = $this->empresaComPlano('mig-religada');
        AiConfig::forceCreate([
            'empresa_id' => $religada->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-do-cliente-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $continuaDesligada = $this->empresaComPlano('mig-continua-desligada');
        $configDesligada = AiConfig::forceCreate([
            'empresa_id' => $continuaDesligada->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-do-cliente-teste', 'ativo' => false, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        DB::table('empresas')->update(['ia_origem' => 'plataforma']);
        $this->marcarConsolidacaoComoDeploymentAnterior();

        $this->assertSame('ativo', $this->rodarMigrationsDoHibrido());

        $this->assertSame('propria', $religada->fresh()->iaOrigem());
        $this->assertSame('plataforma', $continuaDesligada->fresh()->iaOrigem());
        $this->assertFalse((bool) $configDesligada->fresh()->ativo);
    }

    /**
     * O `down()` da `100001` nao pode desligar chave de empresa nenhuma.
     *
     * As migrations desta leva sobem todas no mesmo batch, entao um
     * `migrate:rollback` roda este `down()`. A versao antiga dele desativava
     * TODAS as `ai_configs` de empresa, sem `WHERE` — em producao, onde o
     * `up()` nao reativa nada, o rollback desligaria justamente as chaves que
     * esta fatia veio proteger.
     */
    public function test_down_da_100001_nao_desativa_chave_de_empresa_nenhuma(): void
    {
        $this->plataforma();

        // Chave ligada que o `up()` NAO toca (ela ja estava ativa).
        $ligada = $this->empresaComPlano('down-ligada');
        $configLigada = AiConfig::forceCreate([
            'empresa_id' => $ligada->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-do-cliente-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        // Chave desligada de proposito: continua desligada nos dois sentidos.
        $desligada = $this->empresaComPlano('down-desligada');
        $configDesligada = AiConfig::forceCreate([
            'empresa_id' => $desligada->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-do-cliente-teste', 'ativo' => false, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        DB::table('empresas')->update(['ia_origem' => 'plataforma']);
        DB::table('migrations')->where('migration', '2026_08_29_120002_consolidar_config_ia_da_plataforma')->delete();

        // Producao: a deteccao cai no criterio `ativo` e nada e reativado.
        $this->assertSame('ativo', $this->rodarMigrationsDoHibrido());
        $this->assertTrue((bool) $configLigada->fresh()->ativo);

        (require database_path('migrations/2026_09_08_100001_reverter_desativacao_de_chaves_de_empresa.php'))->down();

        $this->assertTrue(
            (bool) $configLigada->fresh()->ativo,
            'o rollback nao pode desligar a chave de quem o up() nunca tocou'
        );
        $this->assertFalse((bool) $configDesligada->fresh()->ativo);
        $this->assertSame(
            1,
            AiConfig::whereNotNull('empresa_id')->where('ativo', true)->count(),
            'nenhuma chave de empresa muda de estado no down()'
        );
    }

    /**
     * Poe a `120002` num batch anterior ao maior da tabela — o retrato de
     * "rodou num deploy passado", que e a segunda condicao da deteccao.
     */
    private function marcarConsolidacaoComoDeploymentAnterior(): void
    {
        DB::table('migrations')->insert([
            'migration' => '9999_01_01_000000_marcador_de_deploy_posterior',
            'batch' => (int) DB::table('migrations')->max('batch') + 1,
        ]);
    }
}
