<?php

namespace App\Exceptions;

/**
 * Formula de um campo `calculado` (App\Services\FormulaCalculadaService) que
 * nao pode ser avaliada: sintaxe invalida, referencia a campo inexistente,
 * campo referenciado sem valor numerico, ou divisao por zero.
 *
 * A mensagem ja vem pronta pra exibir ao usuario (nome do campo/token
 * problematico incluido pelo chamador), entao os controllers so precisam
 * repassar `getMessage()` numa resposta 422 — sem mapear codigos.
 */
class FormulaInvalidaException extends \RuntimeException
{
}
