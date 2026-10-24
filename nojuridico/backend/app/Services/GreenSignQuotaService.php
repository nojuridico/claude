<?php

namespace App\Services;

use App\Models\Assinatura;
use App\Models\DocumentoArDigitalEnvio;
use Carbon\Carbon;

/**
 * Cota mensal de envelopes GreenSign por empresa (definida no Plano).
 * Cada destinatario de um envio consome 1 envelope. Soft-limit: ao atingir o
 * limite o envio continua liberado, apenas sinaliza que entrou no excedente.
 */
class GreenSignQuotaService
{
    public function consultarUso(int $empresaId): array
    {
        $assinatura = Assinatura::where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->whereDate('data_fim', '>=', now())
            ->with('plano')
            ->first();

        $limite = $assinatura?->plano?->limite_envelopes_greensign;
        $valorExcedente = $assinatura?->plano?->valor_excedente_envelope;

        $usado = DocumentoArDigitalEnvio::where('empresa_id', $empresaId)
            ->whereBetween('enviado_em', [Carbon::now()->startOfMonth(), Carbon::now()->endOfMonth()])
            ->get()
            ->sum(fn ($envio) => count($envio->destinatarios ?? []));

        $excedente = $limite !== null ? max(0, $usado - $limite) : 0;

        return [
            'limite' => $limite !== null ? (int) $limite : null,
            'usado' => $usado,
            'excedente' => $excedente,
            'valor_excedente_unitario' => $valorExcedente !== null ? (float) $valorExcedente : null,
            'atingiu_limite' => $limite !== null && $usado >= $limite,
        ];
    }
}
