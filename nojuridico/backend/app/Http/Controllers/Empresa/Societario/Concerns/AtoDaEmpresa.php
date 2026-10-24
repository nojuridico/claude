<?php

namespace App\Http\Controllers\Empresa\Societario\Concerns;

use App\Models\Societario\AtoDocumento;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\Sociedade;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * O que o ato e os documentos do ato fazem igual: escopo por empresa, a
 * barreira do ato encerrado e o formato de um documento na resposta.
 *
 * Os dois controllers (`AtoController` e `AtoDocumentoController`) operam sobre
 * o mesmo agregado; sem isto a segunda copia das regras envelheceria diferente
 * da primeira.
 */
trait AtoDaEmpresa
{
    protected function getEmpresaId(Request $request): int
    {
        return (int) $request->attributes->get('empresa_id');
    }

    /** A sociedade da empresa do contexto, ou null (o chamador responde 404). */
    protected function acharSociedade(Request $request, int $id): ?Sociedade
    {
        return Sociedade::where('empresa_id', $this->getEmpresaId($request))
            ->where('id', $id)
            ->first();
    }

    /** O ato da empresa do contexto, ou null. Id alheio e 404, nunca 403. */
    protected function acharAto(Request $request, int $id): ?AtoSocietario
    {
        return AtoSocietario::where('empresa_id', $this->getEmpresaId($request))
            ->where('id', $id)
            ->first();
    }

    protected function naoEncontrado(string $mensagem): JsonResponse
    {
        return response()->json(['message' => $mensagem], 404);
    }

    protected function atoNaoEncontrado(): JsonResponse
    {
        return $this->naoEncontrado('Ato societário não encontrado.');
    }

    protected function erro(string $codigo, string $mensagem): JsonResponse
    {
        return response()->json(['message' => $mensagem, 'codigo' => $codigo], 422);
    }

    /**
     * Ato concluido ou cancelado nao recebe mais nada.
     *
     * Concluido ja virou versao societaria: editar o ato faria a versao
     * divergir do documento que a originou. Cancelado e a decisao registrada de
     * que aquele caminho foi abandonado -- mexer nele reescreveria a decisao.
     */
    protected function barrarAtoEncerrado(AtoSocietario $ato): ?JsonResponse
    {
        if ($ato->estaConcluido()) {
            return $this->erro('ato_concluido', 'Este ato está concluído e não pode mais ser alterado.');
        }

        if ($ato->estaCancelado()) {
            return $this->erro('ato_cancelado', 'Este ato está cancelado e não pode mais ser alterado.');
        }

        return null;
    }

    /**
     * Um documento do ato na resposta.
     *
     * `ativo` e a resposta a "qual e a minuta que vale?": a de maior versao do
     * papel. As anteriores continuam na lista -- reenviar nunca substitui.
     */
    protected function resumoDoDocumento(AtoDocumento $documento, ?int $versaoAtiva = null): array
    {
        return [
            'id' => $documento->id,
            'ato_id' => $documento->ato_id,
            'papel' => $documento->papel,
            'versao' => (int) $documento->versao,
            'ativo' => $versaoAtiva !== null && (int) $documento->versao === $versaoAtiva,
            'origem' => $documento->origem,
            'documento_id' => $documento->documento_id,
            'nome_original' => $documento->nome_original,
            'mime' => $documento->mime,
            'tamanho' => $documento->tamanho,
            'hash_sha256' => $documento->hash_sha256,
            'uploaded_by' => $documento->uploader
                ? ['id' => $documento->uploader->id, 'nome' => $documento->uploader->name]
                : null,
            'criado_em' => $documento->created_at?->toISOString(),
            'download_url' => "/api/empresa/societario/atos/{$documento->ato_id}/documentos/{$documento->id}/download",
        ];
    }
}
