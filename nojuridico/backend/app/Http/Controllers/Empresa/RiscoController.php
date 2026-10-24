<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Services\RiscoService;
use Illuminate\Http\Request;

class RiscoController extends Controller
{
    use AutorizaAcaoDaEmpresa;

    protected RiscoService $riscoService;

    public function __construct(RiscoService $riscoService)
    {
        $this->riscoService = $riscoService;
    }

    /**
     * Retorna o score IR-NJ consolidado da empresa
     * GET /empresa/riscos/score
     */
    public function score(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'riscos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        try {
            $resultado = $this->riscoService->calcularIRNJ($empresaId);
            return response()->json($resultado);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Erro ao calcular IR-NJ',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Retorna o detalhamento completo por pilar
     * GET /empresa/riscos/detalhes
     */
    public function detalhes(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'riscos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        try {
            $resultado = $this->riscoService->calcularIRNJ($empresaId);
            return response()->json([
                'score' => $resultado['score'],
                'nivel' => $resultado['nivel'],
                'nivel_label' => $resultado['nivel_label'],
                'pilares' => $resultado['pilares'],
                'atualizado_em' => $resultado['atualizado_em'],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Erro ao obter detalhes do IR-NJ',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Retorna lista de alertas ativos
     * GET /empresa/riscos/alertas
     */
    public function alertas(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'riscos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        try {
            $alertas = $this->riscoService->getAlertasAtivos($empresaId);
            return response()->json([
                'total' => count($alertas),
                'alertas' => $alertas,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Erro ao obter alertas',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Obtém o ID da empresa do usuário autenticado
     */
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

}
