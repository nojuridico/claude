<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Models\DocumentoAssinatura;
use App\Models\Documento;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhook do DocuSign Connect — POST /api/webhooks/docusign
 * Configurado em DocuSign Admin > Connect.
 *
 * Payload (JSON simplificado):
 * {
 *   "event": "envelope-completed",
 *   "data": {
 *     "envelopeId": "abc-123",
 *     "envelopeSummary": { "status": "completed", ... }
 *   }
 * }
 */
class DocuSignWebhookController extends Controller
{
    private const TAG = '[WEBHOOK:docusign]';

    public function handle(Request $request)
    {
        $event = $request->input('event');
        $envelopeId = $request->input('data.envelopeId') ?? $request->input('envelopeId');
        $statusEnvelope = $request->input('data.envelopeSummary.status') ?? $request->input('status');

        Log::info(self::TAG . ' RECEBIDO', [
            'event' => $event,
            'envelope_id' => $envelopeId,
            'status_envelope' => $statusEnvelope,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'payload' => $request->all(),
        ]);

        try {
            if (!$envelopeId) {
                Log::warning(self::TAG . ' envelopeId ausente — payload ignorado');
                return response()->json(['ok' => false, 'message' => 'envelopeId ausente'], 400);
            }

            // Atualiza TODAS as assinaturas vinculadas a esse envelope (envelope multi-doc)
            $assinaturas = DocumentoAssinatura::where('provider', DocumentoAssinatura::PROVIDER_DOCUSIGN)
                ->where('provider_envelope_id', $envelopeId)
                ->get();

            if ($assinaturas->isEmpty()) {
                Log::warning(self::TAG . ' envelope nao encontrado', ['envelope_id' => $envelopeId, 'event' => $event]);
                return response()->json(['ok' => true, 'message' => 'Envelope nao encontrado — ignorado']);
            }

            Log::info(self::TAG . ' envelope encontrado', [
                'envelope_id' => $envelopeId,
                'qtd_assinaturas' => $assinaturas->count(),
                'documento_ids' => $assinaturas->pluck('documento_id')->all(),
            ]);

            $novoStatus = null;
            if ($event === 'envelope-completed' || $statusEnvelope === 'completed') {
                $novoStatus = DocumentoAssinatura::STATUS_ASSINADO;
            } elseif ($event === 'envelope-declined' || $statusEnvelope === 'declined' || $statusEnvelope === 'voided') {
                $novoStatus = DocumentoAssinatura::STATUS_CANCELADO;
            }

            if ($novoStatus) {
                foreach ($assinaturas as $assinatura) {
                    $assinatura->update([
                        'status' => $novoStatus,
                        'assinado_em' => $novoStatus === DocumentoAssinatura::STATUS_ASSINADO ? now() : $assinatura->assinado_em,
                    ]);

                    if ($novoStatus === DocumentoAssinatura::STATUS_ASSINADO) {
                        $doc = Documento::find($assinatura->documento_id);
                        if ($doc) $doc->update(['status' => 'assinado']);
                    }
                }

                Log::info(self::TAG . ' status atualizado', [
                    'envelope_id' => $envelopeId,
                    'novo_status' => $novoStatus,
                    'assinaturas_atualizadas' => $assinaturas->count(),
                ]);
            } else {
                Log::info(self::TAG . ' evento sem mapeamento — nada alterado', [
                    'event' => $event,
                    'status_envelope' => $statusEnvelope,
                ]);
            }

            return response()->json(['ok' => true, 'updated' => $assinaturas->count()]);
        } catch (\Throwable $e) {
            Log::error(self::TAG . ' ERRO', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 500);
        }
    }
}
