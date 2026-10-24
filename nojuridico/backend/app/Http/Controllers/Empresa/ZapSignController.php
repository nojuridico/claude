<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Models\EmpresaZapSignConfig;
use App\Models\Documento;
use App\Models\DocumentoAssinatura;
use App\Services\ZapSignService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ZapSignController extends Controller
{
    use AutorizaAcaoDaEmpresa;

    /**
     * GET /empresa/zapsign/config
     */
    public function getConfig(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) return response()->json(['message' => 'Empresa não identificada'], 400);

        $config = EmpresaZapSignConfig::where('empresa_id', $empresaId)->first();
        return response()->json([
            'configurado' => $config && $config->api_token ? true : false,
            'ambiente_producao' => $config?->ambiente_producao ?? false,
            'ativo' => $config?->ativo ?? false,
        ]);
    }

    /**
     * POST /empresa/zapsign/config
     */
    public function saveConfig(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'configuracoes.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) return response()->json(['message' => 'Empresa não identificada'], 400);

        $validator = Validator::make($request->all(), [
            'api_token' => 'nullable|string',
            'ambiente_producao' => 'boolean',
            'ativo' => 'boolean',
        ]);
        if ($validator->fails()) return response()->json(['errors' => $validator->errors()], 422);

        $config = EmpresaZapSignConfig::updateOrCreate(
            ['empresa_id' => $empresaId],
            [
                'api_token' => $request->api_token,
                'ambiente_producao' => $request->boolean('ambiente_producao'),
                'ativo' => $request->boolean('ativo'),
            ]
        );

        return response()->json([
            'message' => 'Configuração salva com sucesso',
            'configurado' => $config->api_token ? true : false,
            'ambiente_producao' => $config->ambiente_producao,
            'ativo' => $config->ativo,
        ]);
    }

    /**
     * POST /empresa/zapsign/testar
     */
    public function testarConexao(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'configuracoes.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) return response()->json(['message' => 'Empresa não identificada'], 400);

        $service = ZapSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json(['sucesso' => false, 'mensagem' => 'Configuração ZapSign não encontrada ou inativa']);
        }
        return response()->json($service->testarConexao());
    }

    /**
     * POST /empresa/zapsign/enviar
     * Body: { documento_ids: number[], signatarios: [...], opcoes: {} }
     */
    public function enviarParaAssinatura(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) return response()->json(['message' => 'Empresa não identificada'], 400);

        $validator = Validator::make($request->all(), [
            'documento_ids' => 'required|array|min:1',
            'documento_ids.*' => 'integer|exists:documentos,id',
            'signatarios' => 'required|array|min:1',
            'signatarios.*.nome' => 'required|string',
            'signatarios.*.email' => 'required|email',
            'opcoes' => 'nullable|array',
        ]);
        if ($validator->fails()) return response()->json(['errors' => $validator->errors()], 422);

        $service = ZapSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json(['sucesso' => false, 'message' => 'ZapSign não configurado para esta empresa.'], 400);
        }

        $docs = Documento::whereIn('id', $request->documento_ids)
            ->where('empresa_id', $empresaId)
            ->get();

        if ($docs->count() !== count($request->documento_ids)) {
            return response()->json(['message' => 'Alguns documentos não pertencem a esta empresa.'], 403);
        }

        $resultado = $service->enviarParaAssinatura($docs->all(), $request->signatarios, $request->input('opcoes', []));
        if (!$resultado['sucesso']) {
            return response()->json($resultado, 422);
        }

        // Persiste registros de DocumentoAssinatura para cada doc
        foreach ($resultado['documentos'] as $info) {
            DocumentoAssinatura::updateOrCreate(
                ['documento_id' => $info['documento_id'], 'provider' => DocumentoAssinatura::PROVIDER_ZAPSIGN],
                [
                    'provider_envelope_id' => $info['provider_envelope_id'],
                    'provider_document_id' => $info['provider_document_id'],
                    'status' => DocumentoAssinatura::STATUS_ENVIADO,
                    'enviado_em' => now(),
                    'signatarios' => $request->signatarios,
                ]
            );

            // Atualiza status do documento
            $doc = Documento::find($info['documento_id']);
            if ($doc && $doc->status !== 'enviado_assinatura') {
                $doc->update(['status' => 'enviado_assinatura']);
            }
        }

        return response()->json($resultado);
    }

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
