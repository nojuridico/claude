<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Models\ConfiguracaoSaas;
use App\Services\Ia\PacoteCreditoService;
use App\Services\StripeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhook do Stripe para a compra de pacote avulso de creditos de IA.
 * Rota publica (fora de auth:sanctum) — quem autentica e a assinatura do
 * Stripe, verificada com o segredo guardado em configuracoes_saas.
 *
 * Sem segredo configurado, `StripeService::processarWebhook` aceita o evento
 * SEM verificar assinatura — esse caminho e util pra outros fluxos legados,
 * mas aqui creditaria saldo pra qualquer um que soubesse o formato do
 * payload. Por isso a checagem de segredo vazio acontece ANTES de chamar
 * processarWebhook, com 503 em vez de seguir sem verificar.
 */
class StripeIaWebhookController extends Controller
{
    private const TAG = '[WEBHOOK:stripe:ia]';

    public function handle(Request $request): \Illuminate\Http\JsonResponse
    {
        $segredoConfigurado = !empty(ConfiguracaoSaas::getConfig()->stripe_webhook_secret);

        if (!$segredoConfigurado) {
            Log::error(self::TAG . ' webhook_secret nao configurado — recusando sem creditar');

            return response()->json(['erro' => 'webhook_nao_configurado'], 503);
        }

        $stripe = new StripeService();
        $assinatura = $request->header('Stripe-Signature', '');
        $event = $stripe->processarWebhook($request->getContent(), $assinatura);

        if (!$event) {
            return response()->json(['erro' => 'assinatura_invalida'], 400);
        }

        if ($event->type !== 'payment_intent.succeeded') {
            return response()->json(['status' => 'ignored']);
        }

        $paymentIntent = $event->data->object;
        $metadata = $paymentIntent->metadata?->toArray() ?? [];
        $empresaId = $metadata['empresa_id'] ?? null;
        $pacote = $metadata['pacote'] ?? null;

        if (!$empresaId || !$pacote) {
            // Nivel debug, nao warning: todo payment_intent.succeeded de OUTRO
            // fluxo do Stripe na mesma conta (ex.: assinatura recorrente) cai
            // aqui tambem, porque e o mesmo evento entregue a este endpoint —
            // e comportamento correto (200 ignored), nao teria por que virar
            // ruido constante no log.
            Log::debug(self::TAG . ' payment_intent.succeeded sem metadata esperada — nao e um pacote de IA', [
                'payment_intent_id' => $paymentIntent->id,
            ]);

            return response()->json(['status' => 'ignored']);
        }

        $resultado = PacoteCreditoService::confirmar($paymentIntent->id, (int) $empresaId, (string) $pacote);

        return response()->json($resultado);
    }
}
