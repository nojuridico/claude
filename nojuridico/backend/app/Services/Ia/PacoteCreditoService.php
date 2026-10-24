<?php

namespace App\Services\Ia;

use App\Models\Empresa;
use App\Models\IaConsumo;
use App\Services\StripeService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Compra de pacote avulso de creditos de IA via Stripe (PaymentIntent).
 *
 * `criarIntencao()` abre o pagamento com `empresa_id` e `pacote` na metadata,
 * para o webhook conseguir identificar o que creditar sem depender de nada
 * que o cliente mande de volta. `confirmar()` e quem credita, chamado pelo
 * webhook quando o Stripe confirma o pagamento — e idempotente pela unique
 * de `ia_consumos.referencia`, porque o Stripe reentrega webhook.
 */
class PacoteCreditoService
{
    public static function criarIntencao(int $empresaId, string $chave, string $email): array
    {
        $pacote = self::pacote($chave);

        $stripe = new StripeService();

        $intent = $stripe->criarPaymentIntent([
            'valor' => $pacote['preco_centavos'] / 100,
            'descricao' => "Pacote de créditos de IA: {$pacote['nome']}",
            'email' => $email,
            'metadata_extra' => [
                'empresa_id' => (string) $empresaId,
                'pacote' => $chave,
            ],
        ]);

        return [
            'client_secret' => $intent['client_secret'],
            'payment_intent_id' => $intent['id'],
        ];
    }

    /**
     * Credita o pacote. Idempotente: se `$paymentIntentId` ja tem uma linha no
     * extrato (reentrega do webhook), nao faz nada. A checagem previa cobre o
     * caso comum; o catch cobre a corrida entre duas chamadas concorrentes —
     * a unique em `referencia` recusa a segunda insercao no banco, e isso nao
     * e erro, e o mecanismo de idempotencia funcionando.
     *
     * `empresa_id`/`pacote` vem do metadata do Stripe, nao e input confiavel
     * por si so: valida os dois ANTES do insert. Um destino invalido (empresa
     * excluida, pacote renomeado/removido do catalogo entre a criacao da
     * intencao e a confirmacao) nao pode virar excecao nem 500 — o Stripe
     * reentregaria o mesmo evento invalido por ate 3 dias sem que reentregar
     * resolva nada. Fica logado como erro para reconciliacao manual e o
     * webhook responde 200 `ignored`, que e o unico jeito de fazer o Stripe
     * parar de reentregar.
     *
     * @return array{status:'ok'|'ignored', motivo?:string}
     */
    public static function confirmar(string $paymentIntentId, int $empresaId, string $chave): array
    {
        if (IaConsumo::where('referencia', $paymentIntentId)->exists()) {
            Log::info('IA: pacote — reentrega do webhook, credito ja lancado', [
                'payment_intent' => $paymentIntentId,
            ]);

            return ['status' => 'ok'];
        }

        $pacote = IaCatalogo::pacote($chave);
        $empresaExiste = Empresa::whereKey($empresaId)->exists();

        if (!is_array($pacote) || !$empresaExiste) {
            Log::error('IA: pagamento sem destino', [
                'payment_intent' => $paymentIntentId,
                'empresa_id' => $empresaId,
                'pacote' => $chave,
            ]);

            return ['status' => 'ignored', 'motivo' => 'destino_invalido'];
        }

        try {
            IaCreditoService::lancarCredito($empresaId, $pacote['creditos'], $paymentIntentId, $pacote['preco_centavos'], $chave);
        } catch (QueryException $e) {
            if (!self::eDuplicateKey($e)) {
                throw $e;
            }

            // O `exists()` previo ja cobre a reentrega comum; chegar aqui so
            // acontece numa corrida real entre duas chamadas concorrentes. Se
            // a linha nao existe de fato, o 1062 nao era desta unique — pode
            // ser outra constraint disfarcada do mesmo errno — e engolir sem
            // logar faria o pagamento evaporar em silencio.
            if (!IaConsumo::where('referencia', $paymentIntentId)->exists()) {
                Log::error('IA: violacao de integridade nao identificada como reentrega — relancando', [
                    'payment_intent' => $paymentIntentId,
                    'empresa_id' => $empresaId,
                    'pacote' => $chave,
                    'erro' => $e->getMessage(),
                ]);

                throw $e;
            }

            Log::info('IA: pacote — reentrega concorrente do webhook, credito ja lancado', [
                'payment_intent' => $paymentIntentId,
            ]);
        }

        return ['status' => 'ok'];
    }

    private static function pacote(string $chave): array
    {
        $pacote = IaCatalogo::pacote($chave);

        if (!is_array($pacote)) {
            throw new \InvalidArgumentException("Pacote de creditos inexistente: {$chave}");
        }

        return $pacote;
    }

    private static function eDuplicateKey(QueryException $e): bool
    {
        // Estreito de proposito: 1062 e SOMENTE "chave duplicada" no MySQL —
        // ao contrario do SQLSTATE 23000, que tambem cobre FK e NOT NULL.
        // Um INSERT que falhe por FK de empresa_id (empresa excluida) tem que
        // continuar sendo erro, nao virar "reentrega tratada" em silencio.
        return (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
}
