<?php

namespace Tests\Feature\Ia;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Obrigacao;
use App\Models\User;
use App\Services\Ia\Ferramentas\ConsultaPrazosFerramenta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ferramenta 2 do chat de IA: prazos/obrigacoes vencendo num periodo.
 *
 * O crivo de sigilo (obrigacao presa a documento em pasta sigilosa) depende
 * do `request()` autenticado -- ver `ChatComFerramentasTest` para esse
 * cenario fim-a-fim. Aqui o foco e a janela de datas, o isolamento por
 * empresa e as flags `incluir_concluidas`/`incluir_vencidas`.
 */
class FerramentaConsultaPrazosTest extends TestCase
{
    use RefreshDatabase;

    private function empresa(string $sufixo): Empresa
    {
        return Empresa::forceCreate([
            'razao_social' => "Empresa {$sufixo}",
            'cnpj' => "1{$sufixo}.000.000/0001-00",
            'email' => "empresa{$sufixo}@exemplo.test",
        ]);
    }

    private function usuario(): User
    {
        return User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
    }

    private function obrigacao(Empresa $empresa, array $atributos = []): Obrigacao
    {
        return Obrigacao::create(array_merge([
            'empresa_id' => $empresa->id,
            'descricao' => 'Obrigação de teste',
        ], $atributos));
    }

    public function test_isola_por_empresa(): void
    {
        $empresaA = $this->empresa('A');
        $empresaB = $this->empresa('B');

        $this->obrigacao($empresaA, ['data_validade' => now()->addDays(5)]);
        $this->obrigacao($empresaB, ['data_validade' => now()->addDays(5)]);
        $this->obrigacao($empresaB, ['data_validade' => now()->addDays(5)]);

        $resultado = (new ConsultaPrazosFerramenta())->executar($empresaA->id, $this->usuario(), []);

        $this->assertSame(1, $resultado['total_encontrado']);
    }

    public function test_janela_padrao_de_30_dias_e_inclui_vencidas(): void
    {
        $empresa = $this->empresa('A');
        $this->obrigacao($empresa, ['data_validade' => now()->addDays(10)]); // dentro da janela
        $this->obrigacao($empresa, ['data_validade' => now()->subDays(3)]);  // vencida
        $this->obrigacao($empresa, ['data_validade' => now()->addDays(60)]); // fora da janela

        $resultado = (new ConsultaPrazosFerramenta())->executar($empresa->id, $this->usuario(), []);

        $this->assertSame(2, $resultado['total_encontrado']);
    }

    public function test_incluir_vencidas_false_tira_o_prazo_ja_vencido(): void
    {
        $empresa = $this->empresa('A');
        $this->obrigacao($empresa, ['data_validade' => now()->addDays(10)]);
        $this->obrigacao($empresa, ['data_validade' => now()->subDays(3)]);

        $resultado = (new ConsultaPrazosFerramenta())->executar(
            $empresa->id, $this->usuario(), ['incluir_vencidas' => false]
        );

        $this->assertSame(1, $resultado['total_encontrado']);
    }

    public function test_ignora_concluida_por_padrao_mas_inclui_se_pedido(): void
    {
        $empresa = $this->empresa('A');
        $this->obrigacao($empresa, ['data_validade' => now()->addDays(5), 'concluido' => true]);
        $this->obrigacao($empresa, ['data_validade' => now()->addDays(5), 'concluido' => false]);

        $semConcluidas = (new ConsultaPrazosFerramenta())->executar($empresa->id, $this->usuario(), []);
        $this->assertSame(1, $semConcluidas['total_encontrado']);

        $comConcluidas = (new ConsultaPrazosFerramenta())->executar(
            $empresa->id, $this->usuario(), ['incluir_concluidas' => true]
        );
        $this->assertSame(2, $comConcluidas['total_encontrado']);
    }

    public function test_prazo_indeterminado_nunca_aparece_como_vencendo(): void
    {
        $empresa = $this->empresa('A');
        $this->obrigacao($empresa, ['data_validade' => null]);
        $this->obrigacao($empresa, ['data_validade' => now()->addDays(5)]);

        $resultado = (new ConsultaPrazosFerramenta())->executar($empresa->id, $this->usuario(), ['dias' => 365]);

        $this->assertSame(1, $resultado['total_encontrado']);
    }

    public function test_obrigacao_sem_documento_aparece_normalmente(): void
    {
        $empresa = $this->empresa('A');
        $this->obrigacao($empresa, ['data_validade' => now()->addDays(5), 'documento_id' => null]);

        $resultado = (new ConsultaPrazosFerramenta())->executar($empresa->id, $this->usuario(), []);

        $this->assertSame(1, $resultado['total_encontrado']);
        $this->assertNull($resultado['prazos'][0]['documento']);
    }

    public function test_periodo_customizado_por_data_inicio_e_fim(): void
    {
        $empresa = $this->empresa('A');
        $this->obrigacao($empresa, ['data_validade' => now()->addDays(100)]);
        $this->obrigacao($empresa, ['data_validade' => now()->addDays(5)]);

        $resultado = (new ConsultaPrazosFerramenta())->executar($empresa->id, $this->usuario(), [
            'data_inicio' => now()->addDays(90)->toDateString(),
            'data_fim' => now()->addDays(110)->toDateString(),
            'incluir_vencidas' => false,
        ]);

        $this->assertSame(1, $resultado['total_encontrado']);
    }
}
