<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\UserEmpresa;
use App\Services\PermissaoService;
use Illuminate\Http\Request;

class RiscoConfigController extends Controller
{
    /**
     * Empresa do contexto, ja validada pelo middleware `empresa.contexto`.
     *
     * Antes cada controller relia o header `X-Empresa-Id` por conta propria e
     * confiava nele. A resolucao e a checagem de vinculo agora acontecem uma
     * vez so, antes do controller rodar.
     */
    private function getEmpresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }


    /**
     * Retorna o criterio personalizado de risco declarado da empresa (usado
     * pela IA ao sugerir "Risco Declarado" na analise de upload).
     */
    public function show(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $empresa = Empresa::findOrFail($empresaId);

        return response()->json([
            'prompt_risco_personalizado' => $empresa->prompt_risco_personalizado,
        ]);
    }

    /**
     * Atualiza o criterio personalizado de risco declarado da empresa.
     */
    public function update(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'configuracoes.editar')) {
            return response()->json(['message' => 'Sem permissão para configurar isso'], 403);
        }

        $validated = $request->validate([
            'prompt_risco_personalizado' => 'nullable|string|max:4000',
        ]);

        $empresa = Empresa::findOrFail($empresaId);
        $empresa->update(['prompt_risco_personalizado' => $validated['prompt_risco_personalizado'] ?? null]);

        return response()->json([
            'message' => 'Critério de risco salvo com sucesso!',
            'prompt_risco_personalizado' => $empresa->prompt_risco_personalizado,
        ]);
    }
}
