<?php

namespace App\Exceptions;

/**
 * A data de registro do ato esta no futuro.
 *
 * O eixo simetrico de `DataRegistroRetroativaException`. Validar um ato datado
 * para frente (ano digitado errado) grava `versoes_societarias.vigente_desde` e
 * participacoes com `data_inicio` no futuro, e a partir dai:
 *
 * - a ficha (que soma por `status`) e `posicao?data=hoje` (que soma por datas)
 *   passam a discordar -- o quadro "vigente" nao e o quadro de hoje;
 * - **todo ato seguinte daquela sociedade e recusado** com
 *   `data_registro_retroativa` ate a data chegar, e nao ha como desfazer: ato
 *   validado nao se desfaz.
 *
 * Um typo trancaria a sociedade por anos. A guarda esta em dois lugares: na
 * regra do formulario (`AtoRequest`), onde o usuario ainda esta digitando, e
 * dentro do lock da validacao, onde ela e irreversivel.
 *
 * Estende `\Exception` pelo mesmo motivo das irmas: carrega um dado (a data de
 * hoje) e precisa chegar inteira ao handler central sem ser engolida pelo
 * `catch (RuntimeException)` que traduz codigos de servico.
 */
class DataRegistroFuturaException extends \Exception
{
    public function __construct(
        public readonly string $dataRegistro,
        public readonly string $hoje,
    ) {
        parent::__construct(
            "A data de registro deste ato ({$dataRegistro}) está no futuro. "
            . "Um ato só se valida depois de registrado."
        );
    }
}
