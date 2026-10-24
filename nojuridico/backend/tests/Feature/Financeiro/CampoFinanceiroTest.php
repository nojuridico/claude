<?php

namespace Tests\Feature\Financeiro;

use App\Models\Documento;
use App\Models\Empresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CampoFinanceiroTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Financeiro',
            'cnpj' => '70.000.000/0001-00',
            'email' => 'financeiro@exemplo.test',
        ]);
    }

    private function documento(array $extra = []): Documento
    {
        return Documento::forceCreate(array_merge([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato',
            'status' => 'rascunho',
        ], $extra));
    }

    public function test_documento_sem_financeiro_continua_valido(): void
    {
        // O financeiro e opcional: a maioria dos documentos nao e dinheiro.
        $doc = $this->documento();

        $this->assertNull($doc->financeiro_direcao);
        $this->assertNull($doc->financeiro_status);
        $this->assertNull($doc->financeiro_liquidado_em);
        $this->assertFalse($doc->financeiro_vencido);
    }

    public function test_grava_direcao_status_e_data(): void
    {
        $doc = $this->documento([
            'valor_contrato' => 1500.50,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'concluido',
            'financeiro_liquidado_em' => '2026-08-20',
        ])->fresh();

        $this->assertSame('a_receber', $doc->financeiro_direcao);
        $this->assertSame('concluido', $doc->financeiro_status);
        $this->assertSame('2026-08-20', $doc->financeiro_liquidado_em->toDateString());
        $this->assertSame('1500.50', $doc->valor_contrato);
    }

    public function test_vencido_e_derivado_nao_gravado(): void
    {
        // Em aberto e com vencimento no passado = vencido.
        $vencido = $this->documento([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto',
            'data_vencimento' => now()->subDay()->toDateString(),
        ]);

        // Mesmo vencimento, mas ja liquidado: nao esta vencido.
        $liquidado = $this->documento([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'concluido',
            'financeiro_liquidado_em' => now()->toDateString(),
            'data_vencimento' => now()->subDay()->toDateString(),
        ]);

        // Em aberto, vencimento no futuro: nao esta vencido.
        $aVencer = $this->documento([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto',
            'data_vencimento' => now()->addDay()->toDateString(),
        ]);

        $this->assertTrue($vencido->financeiro_vencido);
        $this->assertFalse($liquidado->financeiro_vencido);
        $this->assertFalse($aVencer->financeiro_vencido);
    }

    public function test_vencido_nas_bordas_do_dia(): void
    {
        // Vence ontem: vencido.
        $venceOntem = $this->documento([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto',
            'data_vencimento' => now()->subDay()->toDateString(),
        ]);

        // Vence hoje: ainda nao vencido. O cast `date` devolve Carbon as 00:00 do
        // dia, entao isPast() classificava hoje como passado — esse e o caso que
        // importa.
        $venceHoje = $this->documento([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto',
            'data_vencimento' => now()->toDateString(),
        ]);

        // Vence amanha: nao vencido.
        $venceAmanha = $this->documento([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto',
            'data_vencimento' => now()->addDay()->toDateString(),
        ]);

        $this->assertTrue($venceOntem->financeiro_vencido);
        $this->assertFalse($venceHoje->financeiro_vencido);
        $this->assertFalse($venceAmanha->financeiro_vencido);
    }

    public function test_em_aberto_sem_vencimento_nao_e_vencido(): void
    {
        // Sem data de vencimento nao ha como estar vencido.
        $doc = $this->documento([
            'valor_contrato' => 100,
            'financeiro_direcao' => 'a_pagar',
            'financeiro_status' => 'em_aberto',
        ]);

        $this->assertFalse($doc->financeiro_vencido);
    }
}
