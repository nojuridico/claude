<?php

namespace App\Exceptions;

/**
 * A data de registro do ato e anterior ao inicio da versao societaria vigente.
 *
 * Validar um ato assim inverteria a linha do tempo: a versao vigente fecharia
 * com `vigente_ate` ANTERIOR ao proprio `vigente_desde`, e a versao nova
 * comecaria antes da que ela substitui. A listagem de versoes viraria uma
 * historia impossivel e o detalhe da versao nova reconstruiria a posicao numa
 * data anterior ao ato que criou a anterior -- tudo isso sem caminho de volta,
 * porque ato validado nao se desfaz.
 *
 * O caso analogo no quadro ja era barrado (`data_fim_anterior`, do
 * `QuadroService::encerrar`); esta excecao fecha o mesmo buraco no eixo das
 * versoes, inclusive para os atos que NAO versionam -- a data do ato nao pode
 * ser anterior a posicao vigente que ele pressupoe.
 *
 * Estende `\Exception` pelo mesmo motivo de `QuadroNaoFechaException`: os
 * servicos do modulo usam `RuntimeException` com o codigo na mensagem e os
 * controllers a capturam para traduzir; como esta carrega um DADO (a data), ela
 * precisa chegar inteira ao handler central (`bootstrap/app.php`).
 */
class DataRegistroRetroativaException extends \Exception
{
    public function __construct(
        public readonly string $vigenteDesde,
        public readonly int $versaoNumero,
    ) {
        parent::__construct(
            "A data de registro deste ato é anterior ao início da versão vigente "
            . "(V{$versaoNumero}, em vigor desde {$vigenteDesde})."
        );
    }
}
