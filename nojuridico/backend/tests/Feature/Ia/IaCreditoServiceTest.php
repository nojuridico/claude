<?php

namespace Tests\Feature\Ia;

use App\Models\ConfiguracaoSaas;
use App\Models\Empresa;
use App\Models\IaConsumo;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Ia\IaCreditoService;
use App\Services\Ia\RespostaIA;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IaCreditoServiceTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa IA', 'cnpj' => '90.000.000/0001-00',
            'email' => 'ia@exemplo.test', 'ativo' => true,
        ]);

        $this->user = User::factory()->create(['tipo' => 'empresa']);
        UserEmpresa::forceCreate([
            'user_id' => $this->user->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);

        $this->assinar(creditos: 100, inicio: now()->subMonths(3)->day(20));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function assinar(?int $creditos, $inicio): void
    {
        $plano = Plano::create([
            'nome' => 'Plano IA', 'valor' => 200, 'duracao' => 30,
            'modulos' => ['contratos', 'ia'], 'creditos_ia_mensais' => $creditos,
        ]);

        DB::table('assinaturas')->insert([
            'plano_id' => $plano->id, 'empresa_id' => $this->empresa->id,
            'data_inicio' => $inicio->toDateString(), 'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true, 'valor_plano' => 200,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function resposta(int $entrada = 100, int $saida = 200): RespostaIA
    {
        return new RespostaIA('texto', $entrada, $saida, 'gpt-4o', true);
    }

    /**
     * Recria a assinatura da empresa com o `inicio` dado e congela "hoje" em
     * `$hoje`, para testar cicloAtual() em combinacoes especificas de
     * aniversario x data corrente (dias 29/30/31, viradas de mes e de ano).
     */
    private function cicloParaAniversario(string $inicioAssinatura, string $hoje): \Carbon\CarbonInterface
    {
        DB::table('assinaturas')->where('empresa_id', $this->empresa->id)->delete();
        $this->assinar(creditos: 100, inicio: Carbon::parse($inicioAssinatura));

        Carbon::setTestNow(Carbon::parse($hoje));

        return IaCreditoService::cicloAtual($this->empresa->id);
    }

    public function test_criterio_7_o_custo_vem_do_catalogo(): void
    {
        $this->assertSame(5, IaCreditoService::custoDaAcao('gerar_modelo'));
        $this->assertSame(1, IaCreditoService::custoDaAcao('chat'));
    }

    public function test_acao_desconhecida_custa_o_padrao_e_nao_explode(): void
    {
        // Acao nova sem entrada no catalogo nao pode derrubar a chamada nem sair
        // de graca: cobra o padrao e segue.
        $this->assertSame(config('ia.credito_padrao'), IaCreditoService::custoDaAcao('acao_que_nao_existe'));
    }

    /**
     * R6: o custo passa a honrar o override que o Admin grava em
     * `configuracoes_saas.ia_catalogo` — sem override, cai no default de
     * config/ia.php (comportamento de sempre, coberto acima).
     */
    public function test_custo_da_acao_honra_o_override_do_admin(): void
    {
        ConfiguracaoSaas::getConfig()->update([
            'ia_catalogo' => ['creditos_por_acao' => ['gerar_modelo' => 9]],
        ]);

        $this->assertSame(9, IaCreditoService::custoDaAcao('gerar_modelo'));
        // Acao nao tocada pelo override continua no default.
        $this->assertSame(1, IaCreditoService::custoDaAcao('chat'));
    }

    public function test_custo_da_acao_desconhecida_honra_o_credito_padrao_do_override(): void
    {
        ConfiguracaoSaas::getConfig()->update([
            'ia_catalogo' => ['credito_padrao' => 4],
        ]);

        $this->assertSame(4, IaCreditoService::custoDaAcao('acao_que_nao_existe'));
    }

    public function test_sem_override_o_custo_da_acao_cai_no_default_de_config(): void
    {
        $this->assertNull(ConfiguracaoSaas::getConfig()->ia_catalogo);
        $this->assertSame(config('ia.creditos_por_acao.gerar_modelo'), IaCreditoService::custoDaAcao('gerar_modelo'));
    }

    public function test_criterio_6_o_ciclo_vira_no_aniversario_da_assinatura(): void
    {
        // Assinatura comecou dia 20. Quem assina dia 20 nao pode receber cota
        // cheia por 10 dias.
        $ciclo = IaCreditoService::cicloAtual($this->empresa->id);

        $this->assertSame(20, $ciclo->day);
        $this->assertTrue($ciclo->lessThanOrEqualTo(now()));
        $this->assertTrue($ciclo->copy()->addMonth()->greaterThan(now()));
    }

    public function test_criterio_1_registrar_grava_uma_linha_com_tudo(): void
    {
        $consumo = IaCreditoService::registrar(
            $this->empresa->id, $this->user->id, 'gerar_modelo', $this->resposta(120, 340)
        );

        $this->assertDatabaseHas('ia_consumos', [
            'id' => $consumo->id,
            'empresa_id' => $this->empresa->id,
            'user_id' => $this->user->id,
            'acao' => 'gerar_modelo',
            'tokens_entrada' => 120,
            'tokens_saida' => 340,
            'creditos' => 5,
            'modelo' => 'gpt-4o',
            'medicao' => 'provedor',
        ]);
    }

    public function test_criterio_3_medicao_estimada_fica_marcada(): void
    {
        $consumo = IaCreditoService::registrar(
            $this->empresa->id, $this->user->id, 'chat',
            new RespostaIA('x', 10, 20, 'gpt-4o', false)
        );

        $this->assertSame('estimada', $consumo->medicao);
    }

    public function test_criterio_5_o_saldo_e_a_cota_menos_o_ciclo(): void
    {
        IaCreditoService::registrar($this->empresa->id, $this->user->id, 'gerar_modelo', $this->resposta());
        IaCreditoService::registrar($this->empresa->id, $this->user->id, 'chat', $this->resposta());

        // 100 de cota - 5 - 1
        $this->assertSame(94, IaCreditoService::saldo($this->empresa->id));
    }

    public function test_consumo_de_ciclo_anterior_nao_conta_no_saldo(): void
    {
        $consumo = IaCreditoService::registrar($this->empresa->id, $this->user->id, 'gerar_modelo', $this->resposta());
        IaConsumo::whereKey($consumo->id)->update([
            'ciclo_inicio' => IaCreditoService::cicloAtual($this->empresa->id)->copy()->subMonth()->toDateString(),
        ]);

        $this->assertSame(100, IaCreditoService::saldo($this->empresa->id));
    }

    public function test_criterio_8_plano_sem_ia_tem_cota_nula(): void
    {
        DB::table('assinaturas')->where('empresa_id', $this->empresa->id)->delete();
        $this->assinar(creditos: null, inicio: now()->subMonth());

        $this->assertNull(IaCreditoService::cotaDoPlano($this->empresa->id));
    }

    public function test_credito_comprado_soma_no_saldo(): void
    {
        IaCreditoService::lancarCredito($this->empresa->id, 50, 'pi_teste_123');

        $this->assertSame(150, IaCreditoService::saldo($this->empresa->id));
    }

    public function test_criterio_7_alterar_o_catalogo_nao_reescreve_o_passado(): void
    {
        $consumo = IaCreditoService::registrar(
            $this->empresa->id, $this->user->id, 'gerar_modelo', $this->resposta()
        );
        $this->assertSame(5, $consumo->creditos);

        config(['ia.creditos_por_acao.gerar_modelo' => 99]);

        $this->assertSame(5, $consumo->fresh()->creditos);
    }

    public function test_criterio_4_nenhum_fluxo_da_aplicacao_altera_o_extrato(): void
    {
        // Varre o codigo procurando update/delete sobre ia_consumos. O extrato
        // sustenta a fatura; reescreve-lo apaga a prova.
        $ocorrencias = [];

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));
        foreach ($it as $arquivo) {
            if ($arquivo->getExtension() !== 'php') {
                continue;
            }
            $conteudo = file_get_contents($arquivo->getPathname());
            if (preg_match('/IaConsumo::[^;]*(update|delete|increment|decrement)\s*\(/', $conteudo)
                || preg_match('/ia_consumos[^;]*->(update|delete|increment|decrement)\s*\(/', $conteudo)) {
                $ocorrencias[] = str_replace(app_path() . '/', '', $arquivo->getPathname());
            }
        }

        $this->assertSame([], $ocorrencias,
            'ia_consumos e imutavel (update/delete/increment/decrement). Se precisar corrigir, lance uma linha nova. Em: ' . json_encode($ocorrencias));
    }

    public function test_referencia_nula_coexiste_em_multiplas_linhas_de_consumo(): void
    {
        // MySQL permite multiplos NULL em coluna unique: linhas de consumo
        // (sem referencia) nao podem colidir entre si.
        $primeiro = IaCreditoService::registrar($this->empresa->id, $this->user->id, 'chat', $this->resposta());
        $segundo = IaCreditoService::registrar($this->empresa->id, $this->user->id, 'chat', $this->resposta());

        $this->assertNull($primeiro->referencia);
        $this->assertNull($segundo->referencia);
        $this->assertNotSame($primeiro->id, $segundo->id);
        $this->assertSame(2, IaConsumo::whereNull('referencia')->count());
    }

    public static function casosDeCicloComAniversarioEmDiaAltoNoMes(): array
    {
        return [
            'dezembro 31, hoje fevereiro 01' => ['2025-12-31', '2026-02-01', '2026-01-31'],
            'dezembro 31, hoje fevereiro 15' => ['2025-12-31', '2026-02-15', '2026-01-31'],
            'janeiro 31, hoje abril 15' => ['2026-01-31', '2026-04-15', '2026-03-31'],
            'janeiro 30, hoje marco 01' => ['2026-01-30', '2026-03-01', '2026-02-28'],
            'janeiro 20, hoje fevereiro 25 (ancora comum)' => ['2026-01-20', '2026-02-25', '2026-02-20'],
            'dezembro 31, hoje fevereiro 28' => ['2025-12-31', '2026-02-28', '2026-02-28'],
            'dezembro 31, hoje marco 01' => ['2025-12-31', '2026-03-01', '2026-02-28'],
            'dezembro 31, hoje marco 31' => ['2025-12-31', '2026-03-31', '2026-03-31'],
            'fevereiro 28, hoje marco 27' => ['2026-02-28', '2026-03-27', '2026-02-28'],
            'fevereiro 28, hoje marco 28' => ['2026-02-28', '2026-03-28', '2026-03-28'],
            'virada de ano: novembro 30, hoje janeiro 15' => ['2025-11-30', '2026-01-15', '2025-12-30'],
        ];
    }

    #[DataProvider('casosDeCicloComAniversarioEmDiaAltoNoMes')]
    public function test_ciclo_atual_clampa_corretamente_para_assinaturas_em_dias_altos_do_mes(
        string $inicio, string $hoje, string $esperado
    ): void {
        $ciclo = $this->cicloParaAniversario($inicio, $hoje);

        $this->assertSame($esperado, $ciclo->toDateString());
    }

    public function test_ciclo_atual_e_estavel_ao_longo_do_ciclo_para_ancora_no_dia_31(): void
    {
        // Bug original: o clamp usava min(dia, diasDoMesAtual) e, ao voltar um
        // mes com subMonthNoOverflow(), mantinha o dia ja clampado em vez de
        // reclampar para o tamanho do mes anterior — o ciclo mudava de valor
        // um dia depois de comecar (31/01 -> ciclo 31/01, mas 01/02 -> ciclo
        // 28/01, quando deveria continuar 31/01 ate o proximo aniversario).
        DB::table('assinaturas')->where('empresa_id', $this->empresa->id)->delete();
        $this->assinar(creditos: 100, inicio: Carbon::parse('2026-01-31'));

        $valores = [];
        for ($dia = 1; $dia <= 27; $dia++) {
            Carbon::setTestNow(Carbon::parse(sprintf('2026-02-%02d', $dia)));
            $valores[] = IaCreditoService::cicloAtual($this->empresa->id)->toDateString();
        }

        $this->assertCount(1, array_unique($valores),
            'cicloAtual() mudou de valor dentro do mesmo ciclo: ' . json_encode(array_unique($valores)));
        $this->assertSame('2026-01-31', $valores[0]);
    }

    public function test_ia_consumo_lanca_excecao_ao_tentar_atualizar_linha_existente(): void
    {
        // Fecha o furo do teste de varredura: `IaConsumo::find($id)->update([...])`
        // escapa do regex porque o `;` fecha o `find()` antes do `update()`.
        // A guarda tem de ser estrutural, no model.
        $consumo = IaCreditoService::registrar($this->empresa->id, $this->user->id, 'chat', $this->resposta());

        $this->expectException(\LogicException::class);

        IaConsumo::find($consumo->id)->update(['creditos' => 999]);
    }

    public function test_ia_consumo_lanca_excecao_ao_tentar_deletar_linha_existente(): void
    {
        $consumo = IaCreditoService::registrar($this->empresa->id, $this->user->id, 'chat', $this->resposta());

        $this->expectException(\LogicException::class);

        IaConsumo::find($consumo->id)->delete();
    }

    /**
     * Luna cobra tokens de entrada em cache mais barato que os "cheios" (ver
     * config/ia.php, `custo_centavos_por_milhao.cache_entrada`) --
     * `custoEmCentavos` precisa separar a fatia em cache do resto para o
     * relatorio de margem do Admin nao superestimar o custo real.
     */
    public function test_custo_em_centavos_usa_preco_de_cache_quando_informado(): void
    {
        $tabela = config('ia.custo_centavos_por_milhao');

        // Volume grande de proposito: em centavos/milhao a fatia de poucas
        // centenas de tokens arredonda pra 0 dos dois lados e o teste nao
        // provaria nada. 1.000.000 de entrada, 400.000 dos quais vieram do
        // cache; 500.000 de saida.
        $resposta = new RespostaIA(
            texto: 'x',
            tokensEntrada: 1_000_000,
            tokensSaida: 500_000,
            modelo: 'gpt-5.6-luna',
            medicaoDoProvedor: true,
            tokensCacheEntrada: 400_000,
        );

        $consumo = IaCreditoService::registrar($this->empresa->id, $this->user->id, 'chat', $resposta);

        $esperado = (int) round(
            600_000 / 1_000_000 * $tabela['entrada']
            + 400_000 / 1_000_000 * $tabela['cache_entrada']
            + 500_000 / 1_000_000 * $tabela['saida']
        );

        $this->assertSame($esperado, $consumo->custo_centavos);
        $this->assertLessThan(
            (int) round(1_000_000 / 1_000_000 * $tabela['entrada'] + 500_000 / 1_000_000 * $tabela['saida']),
            $consumo->custo_centavos,
            'ignorar o cache deveria custar MAIS do que considera-lo — senao a separacao nao esta valendo'
        );
    }

    /**
     * Sem `tokensCacheEntrada` (modelo antigo, ou provedor que nao manda o
     * bloco de detalhe), o calculo cai no de sempre -- tudo pelo preco cheio
     * de entrada. Retrocompatibilidade explicita: nenhum consumidor antigo
     * de `RespostaIA` (que nunca preenchia este campo) pode mudar de custo.
     */
    public function test_custo_em_centavos_sem_cache_informado_e_retrocompativel(): void
    {
        $tabela = config('ia.custo_centavos_por_milhao');

        $consumo = IaCreditoService::registrar($this->empresa->id, $this->user->id, 'chat', $this->resposta(1000, 500));

        $esperado = (int) round(1000 / 1_000_000 * $tabela['entrada'] + 500 / 1_000_000 * $tabela['saida']);

        $this->assertSame($esperado, $consumo->custo_centavos);
    }
}
