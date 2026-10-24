<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\UserEmpresa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Services\PermissaoService;

class AlertaConfigController extends Controller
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
     * Obter configuração de alertas da empresa
     */
    public function show(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $empresa = Empresa::findOrFail($empresaId);

        // Retornar config existente ou padrão
        $config = $empresa->alertas_config ?? $this->configPadrao();

        return response()->json($config);
    }

    /**
     * Atualizar configuração de alertas da empresa
     */
    public function update(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'configuracoes.editar')) {
            return response()->json(['message' => 'Sem permissão para configurar alertas'], 403);
        }

        $validated = $request->validate([
            'procuracoes.ativo' => 'required|boolean',
            'procuracoes.dias' => 'required|array',
            'procuracoes.dias.*' => 'integer|min:1|max:365',
            'certidoes.ativo' => 'required|boolean',
            'certidoes.dias' => 'required|array',
            'certidoes.dias.*' => 'integer|min:1|max:365',
            'obrigacoes.ativo' => 'required|boolean',
            'obrigacoes.dias' => 'required|array',
            'obrigacoes.dias.*' => 'integer|min:1|max:365',
        ]);

        try {
            $empresa = Empresa::findOrFail($empresaId);
            $empresa->update(['alertas_config' => $validated]);

            return response()->json([
                'message' => 'Configuração de alertas salva com sucesso!',
                'alertas_config' => $empresa->alertas_config,
            ]);
        } catch (\Exception $e) {
            Log::error('Erro ao salvar config de alertas: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao salvar configuração'], 500);
        }
    }

    /**
     * Configuração padrão de alertas
     */
    private function configPadrao(): array
    {
        $diasPadrao = [1, 2, 3, 4, 5, 10, 15, 30, 60, 90];

        return [
            'procuracoes' => ['ativo' => true, 'dias' => $diasPadrao],
            'certidoes' => ['ativo' => true, 'dias' => $diasPadrao],
            'obrigacoes' => ['ativo' => true, 'dias' => $diasPadrao],
        ];
    }
}
