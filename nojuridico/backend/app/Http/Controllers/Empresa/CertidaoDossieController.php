<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Services\Certidoes\DossieService;
use App\Services\Certidoes\PacoteDossie;
use App\Services\Certidoes\RelatorioDossie;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Services\PermissaoService;

/**
 * T1/T2 da spec de certidoes v3: painel do grupo, matriz empresas x tipos, e
 * o dossie de UMA empresa (com relatorio e pacote em PDF).
 *
 * Controller NOVO -- `CertidaoController` ja e enorme (>1700 linhas antes
 * desta fatia) e o que muda aqui e leitura pura sobre o catalogo/situacao,
 * nada a ver com o CRUD de certidao em si. Toda a logica mora em
 * `DossieService`/`RelatorioDossie`/`PacoteDossie`; este controller so
 * autentica, escopa por empresa e traduz pra HTTP.
 */
class CertidaoDossieController extends Controller
{
    private function getEmpresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }

    public function painel(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);
            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }
            if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            return response()->json((new DossieService())->painel($empresaId));
        } catch (\Exception $e) {
            Log::error('Erro ao montar painel de certidões: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar painel'], 500);
        }
    }

    public function matriz(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);
            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }
            if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            return response()->json((new DossieService())->matriz($empresaId));
        } catch (\Exception $e) {
            Log::error('Erro ao montar matriz de certidões: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar matriz'], 500);
        }
    }

    public function dossie(Request $request, $parteId)
    {
        try {
            $empresaId = $this->getEmpresaId($request);
            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }
            if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            $dossie = (new DossieService())->dossie($empresaId, (int) $parteId);

            if ($dossie === null) {
                return response()->json(['message' => 'Empresa/titular não encontrado'], 404);
            }

            return response()->json($dossie);
        } catch (\Exception $e) {
            Log::error('Erro ao montar dossiê de certidões: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar dossiê'], 500);
        }
    }

    public function relatorio(Request $request, $parteId)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }
        if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.visualizar')) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        $dossie = (new DossieService())->dossie($empresaId, (int) $parteId);
        if ($dossie === null) {
            return response()->json(['message' => 'Empresa/titular não encontrado'], 404);
        }

        $empresa = Empresa::findOrFail($empresaId);
        $pdfBytes = (new RelatorioDossie())->gerarPdf($dossie, $empresa);
        $nomeArquivo = (new RelatorioDossie())->nomeArquivo($dossie['parte']['nome'], $dossie['parte']['documento']);

        return response($pdfBytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $nomeArquivo . '"',
        ]);
    }

    public function pacote(Request $request, $parteId)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }
        if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.visualizar')) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        $dossie = (new DossieService())->dossie($empresaId, (int) $parteId);
        if ($dossie === null) {
            return response()->json(['message' => 'Empresa/titular não encontrado'], 404);
        }

        $empresa = Empresa::findOrFail($empresaId);
        $relatorioPdf = new RelatorioDossie();
        $relatorioBytes = $relatorioPdf->gerarPdf($dossie, $empresa);
        $pacoteBytes = (new PacoteDossie())->gerar($dossie, $relatorioBytes);
        $nomeArquivo = $relatorioPdf->nomeArquivo($dossie['parte']['nome'], $dossie['parte']['documento']);

        return response($pacoteBytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $nomeArquivo . '"',
        ]);
    }
}
