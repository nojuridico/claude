<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Models\Empresa;
use App\Models\IaConsumo;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Ia\IaCreditoService;
use App\Services\Ia\IaExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * `ocr_documento` (config/ia.php, `creditos_por_acao`) custa ZERO credito --
 * custo de plataforma, nao do cliente (ver spec "IA que le e busca em
 * documentos", secao "Custo em creditos"). O `IaExecutor` precisa executar
 * e REGISTRAR essa acao no ledger (para a margem), sem debitar ninguem e
 * sem ser barrado por cota nula ou saldo zerado -- exatamente as duas
 * condicoes que barram acoes normais (ver `BloqueioPorCreditosTest`).
 */
class AcaoDeCustoZeroTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Custo Zero', 'cnpj' => '95.000.000/0001-00',
            'email' => 'custozero@exemplo.test', 'ativo' => true,
        ]);

        AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-5.6-luna',
            'api_key' => 'sk-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $this->user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->user->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);
    }

    private function assinar(?int $creditos): void
    {
        $plano = Plano::create([
            'nome' => 'Com IA', 'valor' => 100, 'duracao' => 30,
            'modulos' => ['contratos', 'ia'], 'creditos_ia_mensais' => $creditos,
        ]);
        DB::table('assinaturas')->insert([
            'plano_id' => $plano->id, 'empresa_id' => $this->empresa->id,
            'data_inicio' => now()->subMonth()->toDateString(),
            'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true, 'valor_plano' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function fakeOk(): void
    {
        // Volume grande de proposito: em centavos/milhao, poucas centenas de
        // tokens arredondam para 0 e o teste de "custo real medido" nao
        // provaria nada.
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'texto extraido do documento']]],
            'usage' => ['prompt_tokens' => 50_000, 'completion_tokens' => 30_000],
            'model' => 'gpt-5.6-luna',
        ])]);
    }

    private function executarOcr(): \App\Services\Ia\RespostaIA
    {
        return IaExecutor::executar($this->empresa->id, $this->user, 'ocr_documento', function ($servico) {
            return $servico->gerarTexto('Transcreva o documento.');
        });
    }

    public function test_config_ia_php_marca_ocr_documento_com_custo_zero(): void
    {
        $this->assertSame(0, config('ia.creditos_por_acao.ocr_documento'));
        $this->assertSame(0, IaCreditoService::custoDaAcao('ocr_documento'));
    }

    public function test_acao_de_custo_zero_executa_e_registra_no_ledger_sem_debitar_com_cota_nula(): void
    {
        // Cota nula bloquearia qualquer acao PAGA (ver BloqueioPorCreditosTest
        // criterio 8) -- mas `ocr_documento` nao cobra nada, entao a
        // ausencia de cota configurada nao pode ser motivo de bloqueio.
        $this->assinar(creditos: null);
        $this->fakeOk();

        $resposta = $this->executarOcr();

        $this->assertSame('texto extraido do documento', $resposta->texto);

        $consumo = IaConsumo::where('empresa_id', $this->empresa->id)->where('acao', 'ocr_documento')->first();
        $this->assertNotNull($consumo, 'a acao de custo zero precisa ser registrada no ledger para a margem');
        $this->assertSame(0, $consumo->creditos, 'custo zero nao pode debitar credito');
        $this->assertSame(50_000, $consumo->tokens_entrada);
        $this->assertSame(30_000, $consumo->tokens_saida);
        $this->assertGreaterThan(0, $consumo->custo_centavos, 'o custo real pago ao provedor continua sendo medido, so nao e cobrado do cliente');

        // Saldo continua 0 (cota nula) -- nada foi debitado de onde nao havia
        // nada.
        $this->assertSame(0, IaCreditoService::saldo($this->empresa->id));
    }

    public function test_acao_de_custo_zero_executa_com_saldo_zerado(): void
    {
        // Cota normal, mas ja consumida por completo por outras acoes.
        $this->assinar(creditos: 5);
        $this->fakeOk();

        IaCreditoService::registrar($this->empresa->id, $this->user->id, 'gerar_modelo', new \App\Services\Ia\RespostaIA('x', 1, 1, 'gpt-5.6-luna', true));
        $this->assertSame(0, IaCreditoService::saldo($this->empresa->id));

        $resposta = $this->executarOcr();

        $this->assertSame('texto extraido do documento', $resposta->texto);
        $this->assertSame(1, IaConsumo::where('empresa_id', $this->empresa->id)->where('acao', 'ocr_documento')->count());
        $this->assertSame(0, IaCreditoService::saldo($this->empresa->id), 'saldo continua 0 -- acao de custo zero nao debita');
    }

    public function test_acao_de_custo_zero_ainda_respeita_o_direito_ao_modulo(): void
    {
        // Custo zero dispensa cota e saldo, mas NAO dispensa o modulo `ia` no
        // plano -- isso e "direito ao modulo contratado", nao "cota
        // configurada" (ver docblock de IaExecutor::executar).
        $plano = Plano::create([
            'nome' => 'Sem IA', 'valor' => 100, 'duracao' => 30,
            'modulos' => ['contratos'], 'creditos_ia_mensais' => null,
        ]);
        DB::table('assinaturas')->insert([
            'plano_id' => $plano->id, 'empresa_id' => $this->empresa->id,
            'data_inicio' => now()->subMonth()->toDateString(),
            'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true, 'valor_plano' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->fakeOk();

        $this->expectException(\App\Exceptions\CreditosIaEsgotadosException::class);

        $this->executarOcr();
    }

    public function test_acao_paga_continua_barrada_por_cota_nula_ao_lado_da_de_custo_zero(): void
    {
        // Controle: a mudanca em IaExecutor nao pode ter afrouxado o
        // bloqueio das acoes PAGAS -- so a de custo zero ganhou o desvio.
        $this->assinar(creditos: null);
        $this->fakeOk();

        $this->expectException(\App\Exceptions\CreditosIaEsgotadosException::class);

        IaExecutor::executar($this->empresa->id, $this->user, 'chat', function ($servico) {
            return $servico->gerarTexto('Oi');
        });
    }
}
