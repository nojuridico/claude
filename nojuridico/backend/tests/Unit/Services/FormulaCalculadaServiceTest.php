<?php

namespace Tests\Unit\Services;

use App\Exceptions\FormulaInvalidaException;
use App\Services\FormulaCalculadaService;
use PHPUnit\Framework\TestCase;

/**
 * Cobre o avaliador de formula do campo `calculado` (Ajustes-09.26.pptx:
 * "Campo calculado — calcula automaticamente valores com base em outros
 * campos. Ex.: preço total × percentual de comissão").
 *
 * Requisito explicito da tarefa: nada de eval()/execucao de expressao
 * arbitraria. O teste cobre a gramatica suportada (numero, {campo}, + - * /
 * e parenteses, precedencia, unario), alem dos dois erros que a tarefa pede
 * de forma explicita: divisao por zero e referencia a campo inexistente.
 *
 * Puro (sem banco) igual a DocuSignServiceAncoraTest — so processamento de
 * string/parser.
 */
class FormulaCalculadaServiceTest extends TestCase
{
    private FormulaCalculadaService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new FormulaCalculadaService();
    }

    public function test_multiplicacao_e_divisao_do_exemplo_do_cliente(): void
    {
        // "preço total × percentual de comissão" = valor_total * percentual / 100
        $resultado = $this->service->avaliar(
            '{valor_total} * {percentual_comissao} / 100',
            ['valor_total' => 1000.0, 'percentual_comissao' => 10.0]
        );

        $this->assertSame(100.0, $resultado);
    }

    public function test_precedencia_de_operadores_e_respeitada(): void
    {
        // 2 + 3 * 4 = 14, nao 20 -- confirma que * tem precedencia sobre +
        $resultado = $this->service->avaliar('2 + 3 * 4', []);
        $this->assertSame(14.0, $resultado);
    }

    public function test_parenteses_alteram_a_precedencia(): void
    {
        $resultado = $this->service->avaliar('(2 + 3) * 4', []);
        $this->assertSame(20.0, $resultado);
    }

    public function test_menos_unario_e_suportado(): void
    {
        $resultado = $this->service->avaliar('-{x} + 10', ['x' => 4.0]);
        $this->assertSame(6.0, $resultado);
    }

    public function test_subtracao_simples(): void
    {
        $resultado = $this->service->avaliar('{a} - {b}', ['a' => 10.0, 'b' => 3.0]);
        $this->assertSame(7.0, $resultado);
    }

    public function test_divisao_por_zero_lanca_excecao_explicita(): void
    {
        $this->expectException(FormulaInvalidaException::class);
        $this->expectExceptionMessage('Divisão por zero');

        $this->service->avaliar('{a} / {b}', ['a' => 10.0, 'b' => 0.0]);
    }

    public function test_referencia_a_campo_inexistente_lanca_excecao_explicita(): void
    {
        $this->expectException(FormulaInvalidaException::class);
        $this->expectExceptionMessage('não existe neste modelo');

        $this->service->avaliar('{campo_fantasma} * 2', ['valor_total' => 100.0]);
    }

    public function test_campo_existente_mas_sem_valor_numerico_lanca_excecao_explicita(): void
    {
        $this->expectException(FormulaInvalidaException::class);
        $this->expectExceptionMessage('não possui valor numérico válido');

        $this->service->avaliar('{descricao} + 1', ['descricao' => null]);
    }

    public function test_caractere_nao_permitido_lanca_excecao(): void
    {
        // Garante que a gramatica so aceita numero/{campo}/operadores/parenteses
        // -- nada de codigo arbitrario passa pelo tokenizer.
        $this->expectException(FormulaInvalidaException::class);

        $this->service->avaliar('{a}; system("ls")', ['a' => 1.0]);
    }

    public function test_chave_sem_fechamento_lanca_excecao(): void
    {
        $this->expectException(FormulaInvalidaException::class);

        $this->service->avaliar('{a * 2', ['a' => 1.0]);
    }

    public function test_parentese_nao_fechado_lanca_excecao(): void
    {
        $this->expectException(FormulaInvalidaException::class);

        $this->service->avaliar('({a} + 1', ['a' => 1.0]);
    }

    public function test_formula_vazia_lanca_excecao(): void
    {
        $this->expectException(FormulaInvalidaException::class);

        $this->service->avaliar('   ', []);
    }
}
