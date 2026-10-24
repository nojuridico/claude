<?php

namespace App\Exceptions;

class CreditosIaEsgotadosException extends \RuntimeException
{
    public function __construct(
        public readonly int $saldo,
        public readonly int $custoDaAcao,
        public readonly ?string $renovaEm,
        public readonly bool $planoSemIa = false,
    ) {
        parent::__construct($planoSemIa
            ? 'Seu plano não inclui o assistente de IA.'
            : 'Seus créditos de IA acabaram.');
    }
}
