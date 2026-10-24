<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Models\ConfiguracaoSaas;
use App\Models\Empresa;
use App\Models\IaConsumo;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Ia\IaCreditoService;
use App\Services\Ia\IaExecutor;
use App\Services\Ia\PacoteCreditoService;
use App\Services\Ia\RespostaIA;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PacoteCreditoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;

    /** Nunca um segredo real — so um valor de teste, gravado no banco de teste. */
    private string $webhookSecret = 'whsec_teste_nao_e_segredo_de_verdade';

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Pacote', 'cnpj' => '92.000.000/0001-00',
            'email' => 'pacote@exemplo.test', 'ativo' => true,
        ]);

        $plano = Plano::create([
            'nome' => 'Com IA', 'valor' => 100, 'duracao' => 30,
            'modulos' => ['contratos', 'ia'], 'creditos_ia_mensais' => 5,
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

        $this->user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->user->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);
        Sanctum::actingAs($this->user);

        // Segredo de teste do webhook do Stripe — nunca um segredo real.
        ConfiguracaoSaas::getConfig()->update(['stripe_webhook_secret' => $this->webhookSecret]);

        // Este arquivo testa o fluxo de compra em si (Stripe, catalogo,
        // permissao, webhook) — a venda esta desativada por padrao desde
        // 20/09 (ver config/ia.php), mas esse interruptor tem cobertura
        // propria em VendaPacoteDesativadaTest. Aqui liga de volta pra nao
        // duplicar "venda desativada" em todo teste deste arquivo.
        config(['ia.venda_pacote_ativa' => true]);
    }

    private function h(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    /** Debita uma acao sem sair pra rede — RespostaIA e devolvida direto. */
    private function gastar(string $acao): IaConsumo
    {
        IaExecutor::executar($this->empresa->id, $this->user, $acao, fn () => new RespostaIA('ok', 10, 20, 'gpt-4o', true));

        return IaConsumo::where('empresa_id', $this->empresa->id)->where('acao', $acao)->latest('id')->first();
    }

    private function assinarPayload(array $payload, ?string $segredo = null): array
    {
        $body = json_encode($payload);
        $t = time();
        $sig = "t={$t},v1=" . hash_hmac('sha256', "{$t}.{$body}", $segredo ?? $this->webhookSecret);

        return [$body, $sig];
    }

    private function enviarWebhook(array $payload, ?string $segredo = null): \Illuminate\Testing\TestResponse
    {
        [$body, $sig] = $this->assinarPayload($payload, $segredo);

        return $this->call('POST', '/api/webhooks/stripe/ia', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => $sig,
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    private function eventoPagamentoConfirmado(string $paymentIntentId, string $pacote = 'p50'): array
    {
        return [
            'id' => 'evt_' . $paymentIntentId,
            'object' => 'event',
            'type' => 'payment_intent.succeeded',
            'created' => time(),
            'data' => [
                'object' => [
                    'id' => $paymentIntentId,
                    'object' => 'payment_intent',
                    'amount' => 4900,
                    'currency' => 'brl',
                    'status' => 'succeeded',
                    'metadata' => [
                        'empresa_id' => (string) $this->empresa->id,
                        'pacote' => $pacote,
                    ],
                ],
            ],
        ];
    }

    // ---- Passo 1: criterios do brief ----------------------------------

    public function test_criterio_12_pagamento_confirmado_credita_e_o_saldo_sobe(): void
    {
        $antes = IaCreditoService::saldo($this->empresa->id);

        PacoteCreditoService::confirmar('pi_teste_1', $this->empresa->id, 'p50');

        $this->assertSame($antes + 50, IaCreditoService::saldo($this->empresa->id));
    }

    public function test_criterio_12_reentrega_do_webhook_nao_credita_duas_vezes(): void
    {
        // O Stripe reentrega webhook. Creditar duas vezes e o erro classico.
        PacoteCreditoService::confirmar('pi_teste_2', $this->empresa->id, 'p50');
        $depoisDaPrimeira = IaCreditoService::saldo($this->empresa->id);

        PacoteCreditoService::confirmar('pi_teste_2', $this->empresa->id, 'p50');

        $this->assertSame($depoisDaPrimeira, IaCreditoService::saldo($this->empresa->id));
        $this->assertSame(1, IaConsumo::where('referencia', 'pi_teste_2')->count());
    }

    public function test_criterio_13_pagamento_nao_confirmado_nao_credita(): void
    {
        // Adaptado ao contrato do webhook: assinatura de verdade, sem ela o
        // controller devolveria 400 antes mesmo de olhar o `type`.
        $antes = IaCreditoService::saldo($this->empresa->id);

        $payload = [
            'id' => 'evt_pi_falhou',
            'object' => 'event',
            'type' => 'payment_intent.payment_failed',
            'created' => time(),
            'data' => ['object' => [
                'id' => 'pi_falhou', 'object' => 'payment_intent',
                'metadata' => ['empresa_id' => (string) $this->empresa->id, 'pacote' => 'p50'],
            ]],
        ];

        $this->enviarWebhook($payload)
            ->assertOk()
            ->assertJsonPath('status', 'ignored');

        $this->assertSame($antes, IaCreditoService::saldo($this->empresa->id));
    }

    public function test_criterio_14_credito_comprado_nao_expira_no_fim_do_ciclo(): void
    {
        PacoteCreditoService::confirmar('pi_teste_3', $this->empresa->id, 'p50');

        // Vira o ciclo: a cota do plano renova, o credito comprado continua.
        $this->travel(35)->days();

        $this->assertGreaterThan(
            IaCreditoService::cotaDoPlano($this->empresa->id),
            IaCreditoService::saldo($this->empresa->id)
        );
    }

    public function test_index_devolve_os_pacotes_do_catalogo(): void
    {
        $this->getJson('/api/empresa/ia/pacotes', $this->h())
            ->assertOk()
            ->assertJsonPath('pacotes.p50.creditos', 50)
            ->assertJsonPath('pacotes.p200.creditos', 200);
    }

    /**
     * R6: o pacote editado pelo Admin (override em configuracoes_saas) tem
     * que refletir na listagem que a empresa ve e no valor usado ao criar a
     * intencao de pagamento — sem isso, o Admin edita o preco no catalogo e a
     * empresa continua vendo/pagando o valor antigo.
     *
     * `criarIntencao()` busca o pacote (via IaCatalogo, ja com o override) e
     * so DEPOIS chama o Stripe — o teste nao tem credencial real de Stripe,
     * entao confere a etapa do catalogo (o que veio antes) por reflection na
     * mesma resolucao privada que `criarIntencao()` usa, e confirma que a
     * chamada segue adiante (RuntimeException de Stripe nao configurado, e
     * nao InvalidArgumentException de pacote inexistente).
     */
    public function test_pacote_editado_pelo_admin_reflete_na_listagem_e_na_compra(): void
    {
        ConfiguracaoSaas::getConfig()->update([
            'ia_catalogo' => ['pacotes' => [
                'p50' => ['nome' => '50 créditos promo', 'creditos' => 60, 'preco_centavos' => 3900],
            ]],
        ]);

        $this->getJson('/api/empresa/ia/pacotes', $this->h())
            ->assertOk()
            ->assertJsonPath('pacotes.p50.creditos', 60)
            ->assertJsonPath('pacotes.p50.preco_centavos', 3900)
            ->assertJsonPath('pacotes.p200.creditos', 200);

        $resolverPacote = new \ReflectionMethod(PacoteCreditoService::class, 'pacote');
        $resolverPacote->setAccessible(true);
        $this->assertSame(
            ['nome' => '50 créditos promo', 'creditos' => 60, 'preco_centavos' => 3900],
            $resolverPacote->invoke(null, 'p50')
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stripe nao configurado.');
        PacoteCreditoService::criarIntencao($this->empresa->id, 'p50', $this->user->email);
    }

    public function test_pacote_editado_pelo_admin_credita_o_valor_novo_na_confirmacao(): void
    {
        ConfiguracaoSaas::getConfig()->update([
            'ia_catalogo' => ['pacotes' => [
                'p50' => ['nome' => '50 créditos promo', 'creditos' => 60, 'preco_centavos' => 3900],
            ]],
        ]);

        $antes = IaCreditoService::saldo($this->empresa->id);

        PacoteCreditoService::confirmar('pi_pacote_editado', $this->empresa->id, 'p50');

        $this->assertSame($antes + 60, IaCreditoService::saldo($this->empresa->id));
        $consumo = IaConsumo::where('referencia', 'pi_pacote_editado')->first();
        $this->assertSame(3900, $consumo->custo_centavos);
        $this->assertSame('p50', $consumo->pacote_chave);
    }

    public function test_pacote_removido_pelo_admin_deixa_de_existir_no_catalogo(): void
    {
        ConfiguracaoSaas::getConfig()->update([
            'ia_catalogo' => ['pacotes_removidos' => ['p200']],
        ]);

        $this->getJson('/api/empresa/ia/pacotes', $this->h())
            ->assertOk()
            ->assertJsonMissingPath('pacotes.p200')
            ->assertJsonPath('pacotes.p50.creditos', 50);

        $this->postJson('/api/empresa/ia/pacotes/p200/comprar', [], $this->h())
            ->assertStatus(404);
    }

    public function test_so_o_responsavel_compra_pacote(): void
    {
        $comum = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $comum->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => false, 'grupo_id' => null, 'ativo' => true,
        ]);
        Sanctum::actingAs($comum);

        $this->postJson('/api/empresa/ia/pacotes/p50/comprar', [], $this->h())->assertStatus(403);
    }

    // ---- Contrato do webhook (fatos verificados no codigo) ------------

    public function test_sem_segredo_configurado_devolve_503_e_nao_credita(): void
    {
        ConfiguracaoSaas::getConfig()->update(['stripe_webhook_secret' => null]);
        $antes = IaCreditoService::saldo($this->empresa->id);

        $this->enviarWebhook($this->eventoPagamentoConfirmado('pi_sem_segredo'))
            ->assertStatus(503)
            ->assertJsonPath('erro', 'webhook_nao_configurado');

        $this->assertSame($antes, IaCreditoService::saldo($this->empresa->id));
    }

    public function test_assinatura_invalida_devolve_400_e_nao_credita(): void
    {
        $antes = IaCreditoService::saldo($this->empresa->id);

        [$body, ] = $this->assinarPayload($this->eventoPagamentoConfirmado('pi_assinatura_errada'), 'segredo_errado');

        $this->call('POST', '/api/webhooks/stripe/ia', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 't=' . time() . ',v1=assinatura_invalida',
            'CONTENT_TYPE' => 'application/json',
        ], $body)->assertStatus(400);

        $this->assertSame($antes, IaCreditoService::saldo($this->empresa->id));
    }

    public function test_tipo_irrelevante_devolve_200_ignored(): void
    {
        $payload = [
            'id' => 'evt_irrelevante',
            'object' => 'event',
            'type' => 'customer.subscription.updated',
            'created' => time(),
            'data' => ['object' => ['id' => 'sub_123', 'object' => 'subscription']],
        ];

        $this->enviarWebhook($payload)
            ->assertOk()
            ->assertJsonPath('status', 'ignored');
    }

    public function test_webhook_confirma_pagamento_e_credita_via_http(): void
    {
        $antes = IaCreditoService::saldo($this->empresa->id);

        $this->enviarWebhook($this->eventoPagamentoConfirmado('pi_http_1'))
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $this->assertSame($antes + 50, IaCreditoService::saldo($this->empresa->id));
        $this->assertSame(1, IaConsumo::where('referencia', 'pi_http_1')->count());
    }

    // ---- Ruling 9: duas contas (cota renova, comprado nao expira) -----

    public function test_debita_primeiro_da_cota_depois_do_comprado(): void
    {
        // Cota 5 (setUp), compra p50 (50 creditos).
        PacoteCreditoService::confirmar('pi_ledger_1', $this->empresa->id, 'p50');
        $this->assertSame(['cota' => 5, 'comprado' => 50], IaCreditoService::saldoDetalhado($this->empresa->id));

        // Gasta 5 (gerar_modelo): cabe inteiro na cota.
        $consumo1 = $this->gastar('gerar_modelo');
        $this->assertSame('cota', $consumo1->origem_credito);
        $this->assertSame(['cota' => 0, 'comprado' => 50], IaCreditoService::saldoDetalhado($this->empresa->id));

        // Gasta 3 (avaliar): cota ja zerou, sai do comprado — nao fraciona.
        $consumo2 = $this->gastar('avaliar');
        $this->assertSame('compra', $consumo2->origem_credito);
        $this->assertSame(['cota' => 0, 'comprado' => 47], IaCreditoService::saldoDetalhado($this->empresa->id));
    }

    public function test_virada_de_ciclo_renova_a_cota_e_preserva_o_comprado(): void
    {
        PacoteCreditoService::confirmar('pi_ledger_2', $this->empresa->id, 'p50');
        $this->gastar('gerar_modelo'); // cota 5 -> 0, origem cota
        $this->gastar('avaliar');      // comprado 50 -> 47, origem compra
        $this->assertSame(['cota' => 0, 'comprado' => 47], IaCreditoService::saldoDetalhado($this->empresa->id));

        $this->travel(35)->days();

        $this->assertSame(['cota' => 5, 'comprado' => 47], IaCreditoService::saldoDetalhado($this->empresa->id));
    }

    public function test_reentrega_do_webhook_nao_dobra_o_saldo_comprado(): void
    {
        PacoteCreditoService::confirmar('pi_ledger_3', $this->empresa->id, 'p50');
        $comprado = IaCreditoService::saldoDetalhado($this->empresa->id)['comprado'];

        PacoteCreditoService::confirmar('pi_ledger_3', $this->empresa->id, 'p50');

        $this->assertSame($comprado, IaCreditoService::saldoDetalhado($this->empresa->id)['comprado']);
    }

    // ---- Fix round 1: C1/I1 — destino invalido nao credita, nao vira 500 --

    public function test_pagamento_com_empresa_inexistente_nao_credita_e_fica_ignored(): void
    {
        Log::spy();

        $resultado = PacoteCreditoService::confirmar('pi_empresa_invalida', 999999999, 'p50');

        $this->assertSame(['status' => 'ignored', 'motivo' => 'destino_invalido'], $resultado);
        $this->assertSame(0, IaConsumo::where('referencia', 'pi_empresa_invalida')->count());
        Log::shouldHaveReceived('error')->once();
    }

    public function test_pagamento_com_pacote_invalido_nao_credita_e_fica_ignored(): void
    {
        Log::spy();

        $resultado = PacoteCreditoService::confirmar('pi_pacote_invalido', $this->empresa->id, 'pacote_que_nao_existe');

        $this->assertSame(['status' => 'ignored', 'motivo' => 'destino_invalido'], $resultado);
        $this->assertSame(0, IaConsumo::where('referencia', 'pi_pacote_invalido')->count());
        Log::shouldHaveReceived('error')->once();
    }

    public function test_webhook_http_com_pacote_invalido_devolve_200_ignored_sem_500(): void
    {
        // Regressao do bug do relatorio: pacote invalido no metadata do
        // Stripe estourava InvalidArgumentException sem catch -> 500, e o
        // Stripe reentregaria o mesmo evento invalido por ate 3 dias a toa.
        $this->enviarWebhook($this->eventoPagamentoConfirmado('pi_http_invalido', 'pacote_fantasma'))
            ->assertOk()
            ->assertJsonPath('status', 'ignored')
            ->assertJsonPath('motivo', 'destino_invalido');

        $this->assertSame(0, IaConsumo::where('referencia', 'pi_http_invalido')->count());
    }

    // ---- Fix round 1: I3 — plano sem IA congela o credito comprado --------

    public function test_saldo_fica_zero_quando_plano_nao_tem_ia_mesmo_com_credito_comprado(): void
    {
        PacoteCreditoService::confirmar('pi_sem_ia', $this->empresa->id, 'p50');
        $this->assertSame(50, IaCreditoService::saldoDetalhado($this->empresa->id)['comprado']);

        DB::table('planos')->update(['creditos_ia_mensais' => null]);

        // As DUAS contas voltam 0 — consistente com o 402 "plano_sem_ia" do
        // executor, que tambem devolve saldo 0.
        $this->assertSame(['cota' => 0, 'comprado' => 0], IaCreditoService::saldoDetalhado($this->empresa->id));
        $this->assertSame(0, IaCreditoService::saldo($this->empresa->id));

        // O credito nao foi apagado, so congelado: volta a contar se a
        // empresa reassinar um plano com IA.
        DB::table('planos')->update(['creditos_ia_mensais' => 5]);
        $this->assertSame(50, IaCreditoService::saldoDetalhado($this->empresa->id)['comprado']);
    }
}
