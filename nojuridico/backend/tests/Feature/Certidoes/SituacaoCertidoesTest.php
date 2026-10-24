<?php

namespace Tests\Feature\Certidoes;

use App\Services\Certidoes\SituacaoCertidoes;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * C4 da spec de certidoes v3: situacao e regularidade calculadas em PHP, a
 * partir de "hoje" -- testado com `Carbon::setTestNow`.
 */
class SituacaoCertidoesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-09-24 09:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function servico(): SituacaoCertidoes
    {
        return new SituacaoCertidoes();
    }

    public function test_data_no_passado_e_vencida(): void
    {
        $this->assertSame(SituacaoCertidoes::VENCIDA, $this->servico()->situacaoData(Carbon::parse('2026-09-01')));
    }

    public function test_data_dentro_da_janela_de_15_dias_e_vencendo(): void
    {
        $this->assertSame(SituacaoCertidoes::VENCENDO, $this->servico()->situacaoData(Carbon::parse('2026-09-25')));
        $this->assertSame(SituacaoCertidoes::VENCENDO, $this->servico()->situacaoData(Carbon::parse('2026-10-09'))); // hoje + 15
    }

    public function test_data_fora_da_janela_e_valida(): void
    {
        $this->assertSame(SituacaoCertidoes::VALIDA, $this->servico()->situacaoData(Carbon::parse('2026-10-10'))); // hoje + 16
    }

    public function test_sem_data_e_valida(): void
    {
        $this->assertSame(SituacaoCertidoes::VALIDA, $this->servico()->situacaoData(null));
    }

    public function test_janela_de_vencendo_e_configuravel(): void
    {
        config(['certidoes.janela_vencendo_dias' => 5]);

        $this->assertSame(SituacaoCertidoes::VALIDA, $this->servico()->situacaoData(Carbon::parse('2026-10-09')));
        $this->assertSame(SituacaoCertidoes::VENCENDO, $this->servico()->situacaoData(Carbon::parse('2026-09-29')));
    }

    // ---- regularidadeEmpresa ----

    public function test_regularidade_com_exigida_faltando_e_irregular(): void
    {
        $resumo = $this->servico()->regularidadeEmpresa([
            ['situacao' => 'valida', 'resultado' => 'negativa'],
            ['situacao' => 'faltando', 'resultado' => null],
        ]);

        $this->assertSame('irregular', $resumo['regularidade']);
        $this->assertSame(50, $resumo['percentual']);
    }

    public function test_regularidade_com_exigida_vencida_e_irregular(): void
    {
        $resumo = $this->servico()->regularidadeEmpresa([
            ['situacao' => 'vencida', 'resultado' => 'negativa'],
        ]);

        $this->assertSame('irregular', $resumo['regularidade']);
        $this->assertSame(0, $resumo['percentual']);
    }

    public function test_regularidade_com_positiva_e_irregular_mesmo_com_data_valida(): void
    {
        $resumo = $this->servico()->regularidadeEmpresa([
            ['situacao' => 'valida', 'resultado' => 'positiva'],
        ]);

        $this->assertSame('irregular', $resumo['regularidade']);
    }

    public function test_regularidade_positiva_com_efeito_de_negativa_conta_como_regular(): void
    {
        $resumo = $this->servico()->regularidadeEmpresa([
            ['situacao' => 'valida', 'resultado' => 'positiva_efeito_negativa'],
            ['situacao' => 'valida', 'resultado' => 'negativa'],
        ]);

        $this->assertSame('regular', $resumo['regularidade']);
        $this->assertSame(100, $resumo['percentual']);
    }

    public function test_regularidade_sem_irregularidade_mas_com_vencendo_e_atencao(): void
    {
        $resumo = $this->servico()->regularidadeEmpresa([
            ['situacao' => 'vencendo', 'resultado' => 'negativa'],
            ['situacao' => 'valida', 'resultado' => 'negativa'],
        ]);

        $this->assertSame('atencao', $resumo['regularidade']);
        $this->assertSame(100, $resumo['percentual']); // vencendo tambem conta como "em dia" no percentual
    }

    public function test_regularidade_tudo_valido_e_regular(): void
    {
        $resumo = $this->servico()->regularidadeEmpresa([
            ['situacao' => 'valida', 'resultado' => 'negativa'],
            ['situacao' => 'valida', 'resultado' => 'negativa'],
        ]);

        $this->assertSame('regular', $resumo['regularidade']);
        $this->assertSame(100, $resumo['percentual']);
    }

    public function test_regularidade_sem_exigidas_e_regular_com_100_por_cento(): void
    {
        $resumo = $this->servico()->regularidadeEmpresa([]);

        $this->assertSame('regular', $resumo['regularidade']);
        $this->assertSame(100, $resumo['percentual']);
        $this->assertSame(0, $resumo['exigidas_total']);
    }

    // ---- janela por tipo (aviso_vencimento_dias) ----

    public function test_janela_do_tipo_substitui_a_padrao(): void
    {
        // hoje + 10: vencendo com a padrao (15), valida com a do tipo (5).
        $this->assertSame(SituacaoCertidoes::VENCENDO, $this->servico()->situacaoData(Carbon::parse('2026-10-04')));
        $this->assertSame(SituacaoCertidoes::VALIDA, $this->servico()->situacaoData(Carbon::parse('2026-10-04'), 5));
        $this->assertSame(SituacaoCertidoes::VENCENDO, $this->servico()->situacaoData(Carbon::parse('2026-09-29'), 5));
    }

    public function test_janela_zero_so_marca_vencendo_no_dia(): void
    {
        $this->assertSame(SituacaoCertidoes::VENCENDO, $this->servico()->situacaoData(Carbon::parse('2026-09-24'), 0));
        $this->assertSame(SituacaoCertidoes::VALIDA, $this->servico()->situacaoData(Carbon::parse('2026-09-25'), 0));
    }
}
