<?php

namespace App\Services;

use App\Exceptions\FormulaInvalidaException;

/**
 * Avalia a formula de um campo tipo `calculado` (ex.: modelo/documento com um
 * campo "comissao" cuja formula e "{valor_total} * {percentual_comissao} / 100").
 *
 * Deliberadamente NAO usa eval()/create_function nem qualquer coisa que rode
 * PHP arbitrario: a formula e digitada por quem monta o modelo (pode ser um
 * usuario da empresa, nao só admin), entao uma formula tipo
 * "{x}); system('...'); //" nunca pode virar codigo executavel. Em vez disso,
 * um tokenizer + parser recursivo (gramatica classica de expressao aritmetica
 * com precedencia) so reconhece 4 tipos de token: numero, refencia {campo},
 * operador (+ - * /) e parenteses. Qualquer outro caractere e erro de sintaxe.
 *
 * Usado tanto no backend (fonte da verdade, na hora de gerar o documento)
 * quanto espelhado no frontend em TypeScript (services/formulaCalculada.ts)
 * para feedback em tempo real durante o preenchimento — os dois precisam
 * concordar, mas o backend nunca confia no valor que o front calculou.
 */
class FormulaCalculadaService
{
    private const OPERADORES = ['+', '-', '*', '/', '(', ')'];

    /**
     * @param array<string, float|null> $valores Mapa variavel => valor numerico
     *   (null quando o campo existe no modelo mas nao tem valor numerico
     *   valido preenchido ainda).
     *
     * @throws FormulaInvalidaException
     */
    public function avaliar(string $formula, array $valores): float
    {
        $tokens = $this->tokenizar($formula);
        if ($tokens === []) {
            throw new FormulaInvalidaException('Fórmula vazia.');
        }

        $pos = 0;
        $resultado = $this->parseExpressao($tokens, $pos, $valores);

        if ($pos < count($tokens)) {
            throw new FormulaInvalidaException('Fórmula inválida: sobrou conteúdo inesperado após a expressão.');
        }

        return $resultado;
    }

    /**
     * @return list<array{type: 'num'|'ref'|'op', value: float|string}>
     */
    private function tokenizar(string $formula): array
    {
        $tokens = [];
        $len = strlen($formula);
        $i = 0;

        while ($i < $len) {
            $ch = $formula[$i];

            if (ctype_space($ch)) {
                $i++;
                continue;
            }

            if (in_array($ch, self::OPERADORES, true)) {
                $tokens[] = ['type' => 'op', 'value' => $ch];
                $i++;
                continue;
            }

            if ($ch === '{') {
                $fim = strpos($formula, '}', $i);
                if ($fim === false) {
                    throw new FormulaInvalidaException('Fórmula inválida: "{" sem "}" correspondente.');
                }
                $nome = trim(substr($formula, $i + 1, $fim - $i - 1));
                if ($nome === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $nome)) {
                    throw new FormulaInvalidaException("Fórmula inválida: referência de campo \"{{$nome}}\" mal formada.");
                }
                $tokens[] = ['type' => 'ref', 'value' => $nome];
                $i = $fim + 1;
                continue;
            }

            if (ctype_digit($ch) || $ch === '.') {
                $j = $i;
                while ($j < $len && (ctype_digit($formula[$j]) || $formula[$j] === '.')) {
                    $j++;
                }
                $numStr = substr($formula, $i, $j - $i);
                if (!is_numeric($numStr)) {
                    throw new FormulaInvalidaException("Fórmula inválida: número mal formado \"{$numStr}\".");
                }
                $tokens[] = ['type' => 'num', 'value' => (float) $numStr];
                $i = $j;
                continue;
            }

            throw new FormulaInvalidaException(
                "Fórmula inválida: caractere \"{$ch}\" não permitido. Use apenas números, {campo}, +, -, *, / e parênteses."
            );
        }

        return $tokens;
    }

    /**
     * expressao := termo (('+' | '-') termo)*
     */
    private function parseExpressao(array $tokens, int &$pos, array $valores): float
    {
        $valor = $this->parseTermo($tokens, $pos, $valores);

        while ($pos < count($tokens) && $tokens[$pos]['type'] === 'op' && in_array($tokens[$pos]['value'], ['+', '-'], true)) {
            $op = $tokens[$pos]['value'];
            $pos++;
            $direita = $this->parseTermo($tokens, $pos, $valores);
            $valor = $op === '+' ? $valor + $direita : $valor - $direita;
        }

        return $valor;
    }

    /**
     * termo := fator (('*' | '/') fator)*
     */
    private function parseTermo(array $tokens, int &$pos, array $valores): float
    {
        $valor = $this->parseFator($tokens, $pos, $valores);

        while ($pos < count($tokens) && $tokens[$pos]['type'] === 'op' && in_array($tokens[$pos]['value'], ['*', '/'], true)) {
            $op = $tokens[$pos]['value'];
            $pos++;
            $direita = $this->parseFator($tokens, $pos, $valores);

            if ($op === '*') {
                $valor *= $direita;
                continue;
            }

            // Divisao por zero tratada explicitamente (requisito do ajuste) em
            // vez de deixar o PHP gerar INF/NAN silenciosamente dentro do valor
            // que iria pro documento.
            if (abs($direita) < 1e-9) {
                throw new FormulaInvalidaException('Divisão por zero ao calcular a fórmula.');
            }
            $valor /= $direita;
        }

        return $valor;
    }

    /**
     * fator := NUMERO | '{' campo '}' | '(' expressao ')' | '-' fator
     */
    private function parseFator(array $tokens, int &$pos, array $valores): float
    {
        if (!isset($tokens[$pos])) {
            throw new FormulaInvalidaException('Fórmula inválida: expressão incompleta.');
        }

        $token = $tokens[$pos];

        if ($token['type'] === 'op' && $token['value'] === '-') {
            $pos++;
            return -1 * $this->parseFator($tokens, $pos, $valores);
        }

        if ($token['type'] === 'op' && $token['value'] === '(') {
            $pos++;
            $valor = $this->parseExpressao($tokens, $pos, $valores);
            if (!isset($tokens[$pos]) || $tokens[$pos]['value'] !== ')') {
                throw new FormulaInvalidaException('Fórmula inválida: parêntese não fechado.');
            }
            $pos++;
            return $valor;
        }

        if ($token['type'] === 'num') {
            $pos++;
            return (float) $token['value'];
        }

        if ($token['type'] === 'ref') {
            $pos++;
            $nome = (string) $token['value'];

            if (!array_key_exists($nome, $valores)) {
                throw new FormulaInvalidaException("Campo \"{$nome}\" referenciado na fórmula não existe neste modelo.");
            }

            $valor = $valores[$nome];
            if ($valor === null) {
                throw new FormulaInvalidaException("Campo \"{$nome}\" usado na fórmula não possui valor numérico válido.");
            }

            return (float) $valor;
        }

        throw new FormulaInvalidaException('Fórmula inválida: token inesperado.');
    }
}
