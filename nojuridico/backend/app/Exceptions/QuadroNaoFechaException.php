<?php

namespace App\Exceptions;

/**
 * O quadro societario resultante da validacao de um ato nao fecha em 100%.
 *
 * E o unico erro da validacao que sobe ate o handler central
 * (`bootstrap/app.php`, no padrao de `CreditosIaEsgotadosException`), porque
 * carrega um DADO alem do codigo: a soma que deu errado. O usuario precisa
 * dela para achar a linha que falta -- "faltam 20%" resolve; "o quadro nao
 * fecha" nao.
 *
 * Estende `\Exception` de proposito, e nao `\RuntimeException`: os servicos do
 * modulo usam `RuntimeException` com o CODIGO na mensagem, e os controllers
 * capturam `RuntimeException` para traduzi-la em 422. Se esta excecao fosse
 * uma delas, seria engolida por esse `catch` e perderia a soma no caminho.
 */
class QuadroNaoFechaException extends \Exception
{
    public function __construct(public readonly float $soma)
    {
        parent::__construct(
            'O quadro societário resultante deste ato não fecha em 100%.'
        );
    }
}
