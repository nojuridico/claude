<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Services\StorageQuotaService;
use Illuminate\Http\Request;

class ArmazenamentoController extends Controller
{
    use AutorizaAcaoDaEmpresa;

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
     * Uso de armazenamento (GB) da empresa vs limite do plano/customizado.
     */
    public function show(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        return response()->json((new StorageQuotaService())->consultarUso($empresaId));
    }
}
