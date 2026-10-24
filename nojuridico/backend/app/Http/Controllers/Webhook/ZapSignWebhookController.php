<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Models\DocumentoAssinatura;
use App\Models\Documento;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhook do ZapSign — POST /api/webhooks/zapsign
 * Eventos: doc_signed, doc_refused, doc_deleted, signer_signed, etc.
 *
 * Payload tipico:
 * {
 *   "event_type": "doc_signed",
 *   "open_id": 123,
 *   "token": "abc-doc-token",
 *   "name": "Contrato",
 *   "status": "signed",
 *   "signed_file": "https://..."
 * }
 */
class ZapSignWebhookController extends Controller
{
    private const TAG = '[WEBHOOK:zapsign]';

    public function handle(Request $request)
    {
        $event = $request->input('event_type');
        $token = $request->input('token');
        $status = $request->input('status');

        Log::info(self::TAG . ' RECEBIDO', [
            'event' => $event,
            'token' => $token,
            'status' => $status,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'payload' => $request->all(),
        ]);

        try {
            if (!$token) {
                Log::warning(self::TAG . ' token ausente — payload ignorado');
                return response()->json(['ok' => false, 'message' => 'Token ausente'], 400);
            }

            // Busca a assinatura por provider_document_id (token do ZapSign)
            $assinatura = DocumentoAssinatura::where('provider', DocumentoAssinatura::PROVIDER_ZAPSIGN)
                ->where('provider_document_id', $token)
                ->first();

            if (!$assinatura) {
                Log::warning(self::TAG . ' assinatura nao encontrada', ['token' => $token, 'event' => $event]);
                return response()->json(['ok' => true, 'message' => 'Assinatura nao encontrada — ignorado']);
            }

            Log::info(self::TAG . ' assinatura encontrada', [
                'assinatura_id' => $assinatura->id,
                'documento_id' => $assinatura->documento_id,
                'status_atual' => $assinatura->status,
            ]);

            // Mapeia status
            $novoStatus = null;
            if ($event === 'doc_signed' || $status === 'signed') {
                $novoStatus = DocumentoAssinatura::STATUS_ASSINADO;
            } elseif ($event === 'doc_refused' || $event === 'doc_deleted') {
                $novoStatus = DocumentoAssinatura::STATUS_CANCELADO;
            }

            if ($novoStatus) {
                $assinatura->update([
                    'status' => $novoStatus,
                    'assinado_em' => $novoStatus === DocumentoAssinatura::STATUS_ASSINADO ? now() : $assinatura->assinado_em,
                ]);

                $doc = Documento::find($assinatura->documento_id);
                if ($doc && $novoStatus === DocumentoAssinatura::STATUS_ASSINADO) {
                    $doc->update(['status' => 'assinado']);
                }

                Log::info(self::TAG . ' status atualizado', [
                    'assinatura_id' => $assinatura->id,
                    'documento_id' => $assinatura->documento_id,
                    'novo_status' => $novoStatus,
                ]);
            } else {
                Log::info(self::TAG . ' evento sem mapeamento — nada alterado', ['event' => $event, 'status' => $status]);
            }

            return response()->json(['ok' => true]);
        } catch (\Throwable $e) {
            Log::error(self::TAG . ' ERRO', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 500);
        }
    }
}
