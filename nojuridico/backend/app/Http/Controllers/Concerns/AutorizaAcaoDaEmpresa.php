<?php

namespace App\Http\Controllers\Concerns;

use App\Services\PermissaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Guarda de permissao para acoes dentro do contexto de uma empresa.
 *
 * A empresa ja vem validada pelo middleware `empresa.contexto`; o que falta
 * aqui e a permissao granular. Uso:
 *
 *     if ($erro = $this->negarSemPermissao($request, 'arquivos.editar')) {
 *         return $erro;
 *     }
 */
trait AutorizaAcaoDaEmpresa
{
    protected function negarSemPermissao(Request $request, string $habilidade): ?JsonResponse
    {
        $empresaId = $request->attributes->get('empresa_id');

        if (!$empresaId) {
            return response()->json([
                'message' => 'Empresa não identificada.',
                'codigo' => 'empresa_nao_identificada',
            ], 403);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, $habilidade)) {
            return response()->json([
                'message' => 'Sem permissão para esta ação.',
                'codigo' => 'sem_permissao',
                'habilidade' => $habilidade,
            ], 403);
        }

        return null;
    }
}
