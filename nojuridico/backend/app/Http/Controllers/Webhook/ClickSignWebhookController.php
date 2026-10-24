<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Models\DocumentoAssinatura;
use App\Models\Documento;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ClickSignWebhookController extends Controller
{
    private const TAG = '[WEBHOOK:clicksign]';

    /**
     * Recebe webhooks da ClickSign
     * POST /webhooks/clicksign
     */
    public function handle(Request $request)
    {
        $event = $request->input('event');

        Log::info(self::TAG . ' RECEBIDO', [
            'event' => $event,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'payload' => $request->all(),
        ]);

        $data = $request->input('data', $request->all());

        try {
            switch ($event) {
                case 'document.signed':
                    return $this->handleDocumentSigned($data);

                case 'document.refused':
                    return $this->handleDocumentRefused($data);

                case 'envelope.closed':
                    return $this->handleEnvelopeClosed($data);

                case 'envelope.canceled':
                    return $this->handleEnvelopeCanceled($data);

                default:
                    Log::info(self::TAG . ' evento sem mapeamento — ignorado', ['event' => $event]);
                    return response()->json(['status' => 'ignored']);
            }
        } catch (\Throwable $e) {
            Log::error(self::TAG . ' ERRO', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Documento foi assinado por um signatário
     */
    protected function handleDocumentSigned(array $data): \Illuminate\Http\JsonResponse
    {
        $envelopeId = $data['envelope']['id'] ?? $data['envelope_id'] ?? null;
        $signerEmail = $data['signer']['email'] ?? null;

        if (!$envelopeId) {
            return response()->json(['status' => 'error', 'message' => 'Envelope ID não encontrado']);
        }

        $assinatura = DocumentoAssinatura::where('clicksign_envelope_id', $envelopeId)
            ->orWhere(function ($q) use ($envelopeId) {
                $q->where('provider', DocumentoAssinatura::PROVIDER_CLICKSIGN)
                  ->where('provider_envelope_id', $envelopeId);
            })
            ->first();

        if (!$assinatura) {
            Log::warning(self::TAG . ' assinatura nao encontrada', ['envelope_id' => $envelopeId]);
            return response()->json(['status' => 'not_found']);
        }

        Log::info(self::TAG . ' assinatura encontrada', [
            'assinatura_id' => $assinatura->id,
            'documento_id' => $assinatura->documento_id,
            'signer' => $signerEmail,
        ]);

        // Atualizar status do signatário
        $signatarios = $assinatura->signatarios ?? [];
        foreach ($signatarios as &$sig) {
            if ($sig['email'] === $signerEmail) {
                $sig['status'] = 'assinado';
                $sig['assinado_em'] = now()->toISOString();
            }
        }
        $assinatura->signatarios = $signatarios;

        // Verificar se todos assinaram
        $todosAssinaram = collect($signatarios)->every(fn($s) => ($s['status'] ?? '') === 'assinado');

        if ($todosAssinaram) {
            $assinatura->status = DocumentoAssinatura::STATUS_ASSINADO;
            $assinatura->assinado_em = now();

            // Atualizar status do documento
            $assinatura->documento?->update(['status' => Documento::STATUS_ASSINADO]);
        }

        $assinatura->save();

        Log::info(self::TAG . ' assinatura processada', [
            'envelope_id' => $envelopeId,
            'signer' => $signerEmail,
            'todos_assinaram' => $todosAssinaram,
            'novo_status' => $assinatura->status,
        ]);

        return response()->json(['status' => 'ok']);
    }

    /**
     * Documento foi recusado
     */
    protected function handleDocumentRefused(array $data): \Illuminate\Http\JsonResponse
    {
        $envelopeId = $data['envelope']['id'] ?? $data['envelope_id'] ?? null;
        $signerEmail = $data['signer']['email'] ?? null;
        $reason = $data['reason'] ?? 'Motivo não informado';

        if (!$envelopeId) {
            return response()->json(['status' => 'error']);
        }

        $assinatura = DocumentoAssinatura::where('clicksign_envelope_id', $envelopeId)->first();

        if ($assinatura) {
            $signatarios = $assinatura->signatarios ?? [];
            foreach ($signatarios as &$sig) {
                if ($sig['email'] === $signerEmail) {
                    $sig['status'] = 'recusado';
                    $sig['motivo'] = $reason;
                }
            }
            $assinatura->signatarios = $signatarios;
            $assinatura->status = DocumentoAssinatura::STATUS_CANCELADO;
            $assinatura->erro_mensagem = "Recusado por {$signerEmail}: {$reason}";
            $assinatura->save();
        }

        return response()->json(['status' => 'ok']);
    }

    /**
     * Envelope foi fechado (todos assinaram)
     */
    protected function handleEnvelopeClosed(array $data): \Illuminate\Http\JsonResponse
    {
        $envelopeId = $data['envelope']['id'] ?? $data['id'] ?? null;

        if (!$envelopeId) {
            return response()->json(['status' => 'error']);
        }

        $assinatura = DocumentoAssinatura::where('clicksign_envelope_id', $envelopeId)->first();

        if ($assinatura) {
            $assinatura->status = DocumentoAssinatura::STATUS_ASSINADO;
            $assinatura->assinado_em = now();
            $assinatura->save();

            $assinatura->documento?->update(['status' => Documento::STATUS_ASSINADO]);
        }

        return response()->json(['status' => 'ok']);
    }

    /**
     * Envelope foi cancelado
     */
    protected function handleEnvelopeCanceled(array $data): \Illuminate\Http\JsonResponse
    {
        $envelopeId = $data['envelope']['id'] ?? $data['id'] ?? null;

        if (!$envelopeId) {
            return response()->json(['status' => 'error']);
        }

        $assinatura = DocumentoAssinatura::where('clicksign_envelope_id', $envelopeId)->first();

        if ($assinatura) {
            $assinatura->status = DocumentoAssinatura::STATUS_CANCELADO;
            $assinatura->erro_mensagem = 'Envelope cancelado';
            $assinatura->save();
        }

        return response()->json(['status' => 'ok']);
    }
}
