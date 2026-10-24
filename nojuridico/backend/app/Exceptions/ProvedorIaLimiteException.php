<?php

namespace App\Exceptions;

/**
 * O provedor de IA recusou a chamada com 429. Dois casos que a OpenAI manda
 * com o mesmo status e so o `error.code` separa:
 *  - limite de uso por minuto (TPM/RPM): passa sozinho em segundos;
 *  - `insufficient_quota`: a conta da chave esta sem saldo -- nao passa
 *    esperando.
 *
 * Antes caia no `catch (\Throwable)` dos controllers e virava um 500 com
 * "Erro na API OpenAI: 429". Agora o handler global (`bootstrap/app.php`)
 * devolve uma resposta que o usuario entende.
 */
class ProvedorIaLimiteException extends \RuntimeException
{
    public function __construct(
        public readonly bool $semSaldo,
        public readonly bool $chaveDaEmpresa,
        public readonly ?int $tentarEmSegundos = null,
    ) {
        parent::__construct(match (true) {
            $semSaldo && $chaveDaEmpresa => 'A chave de IA da sua empresa está sem saldo na OpenAI. Recarregue a conta na OpenAI ou volte a usar os créditos da NoJurídico em Configurações > IA.',
            $semSaldo => 'O assistente de IA está temporariamente indisponível. Tente de novo em alguns minutos.',
            default => 'A IA está recebendo muitas solicitações neste momento. Aguarde alguns segundos e tente de novo.',
        });
    }
}
