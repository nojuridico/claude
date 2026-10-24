<?php

namespace App\Services;

use App\Models\Documento;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Aviso no sino quando um documento termina de ser assinado por todas as
 * partes (Ajustes 09/26, slide 1). Disparado pelo proprio model na transicao
 * de status para `assinado` (ver `Documento::booted`), entao vale para todos os
 * caminhos -- webhooks de ZapSign/ClickSign/DocuSign, sincronizacao agendada e
 * sincronizacao manual -- sem repetir a chamada em cada um e sem duplicar.
 *
 * Quem recebe: quem pode ver documentos na empresa (`arquivos.visualizar`,
 * owner passa direto) e o autor do documento, respeitando a pasta sigilosa --
 * quem nao enxerga a pasta nao recebe aviso de documento que esta nela.
 */
class DocumentoAssinadoAvisoService
{
    public static function avisar(Documento $documento): void
    {
        try {
            $empresaId = (int) $documento->empresa_id;

            $candidatos = AvisoService::equipeQuePode($empresaId, 'arquivos.visualizar');
            if ($documento->created_by && ($autor = User::find($documento->created_by))) {
                $candidatos->push($autor);
            }

            $destinatarios = $candidatos
                ->unique('id')
                ->filter(fn (User $u) => !$documento->pasta_id
                    || !in_array((int) $documento->pasta_id, PastaAcessoService::pastasBloqueadasPara($u, $empresaId), true))
                ->values();

            AvisoService::despachar(
                tipo: 'documento_assinado',
                titulo: 'Documento assinado',
                mensagem: "\u{201C}{$documento->titulo}\u{201D} foi assinado por todas as partes.",
                empresaId: $empresaId,
                vinculo: ['documento_id' => $documento->id],
                sino: $destinatarios,
            );
        } catch (Throwable $e) {
            // Aviso e efeito colateral: nunca derruba o webhook/sincronizacao.
            Log::warning('Aviso de documento assinado nao gravado', ['documento_id' => $documento->id, 'erro' => $e->getMessage()]);
        }
    }
}
