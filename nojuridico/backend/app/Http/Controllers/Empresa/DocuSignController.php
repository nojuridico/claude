<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Models\EmpresaDocuSignConfig;
use App\Models\Documento;
use App\Models\DocumentoAssinatura;
use App\Services\DocuSignService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class DocuSignController extends Controller
{
    use AutorizaAcaoDaEmpresa;

    /**
     * GET /empresa/docusign/config
     */
    public function getConfig(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) return response()->json(['message' => 'Empresa não identificada'], 400);

        $config = EmpresaDocuSignConfig::where('empresa_id', $empresaId)->first();
        return response()->json([
            'configurado' => $config && $config->integration_key && $config->user_id && $config->account_id && $config->private_key ? true : false,
            'ambiente_producao' => $config?->ambiente_producao ?? false,
            'ativo' => $config?->ativo ?? false,
            // Per-campo: usuario sabe exatamente qual ainda falta
            'campos' => [
                'integration_key' => (bool) ($config?->integration_key),
                'user_id' => (bool) ($config?->user_id),
                'account_id' => (bool) ($config?->account_id),
                'private_key' => (bool) ($config?->private_key),
            ],
        ]);
    }

    /**
     * POST /empresa/docusign/config
     */
    public function saveConfig(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'configuracoes.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) return response()->json(['message' => 'Empresa não identificada'], 400);

        $validator = Validator::make($request->all(), [
            'integration_key' => 'nullable|string',
            'user_id' => 'nullable|string',
            'account_id' => 'nullable|string',
            'private_key' => 'nullable|string',
            'ambiente_producao' => 'boolean',
            'ativo' => 'boolean',
        ]);
        if ($validator->fails()) return response()->json(['errors' => $validator->errors()], 422);

        $payload = [
            'ambiente_producao' => $request->boolean('ambiente_producao'),
            'ativo' => $request->boolean('ativo'),
        ];
        // Atualiza credenciais apenas se vierem (assim o user pode toggar ativo sem reenviar tudo)
        foreach (['integration_key', 'user_id', 'account_id', 'private_key'] as $field) {
            if ($request->filled($field)) {
                $payload[$field] = $request->input($field);
            }
        }

        $config = EmpresaDocuSignConfig::updateOrCreate(['empresa_id' => $empresaId], $payload);

        $faltando = [];
        if (!$config->integration_key) $faltando[] = 'Integration Key';
        if (!$config->user_id) $faltando[] = 'User ID';
        if (!$config->account_id) $faltando[] = 'Account ID';
        if (!$config->private_key) $faltando[] = 'Private Key';

        return response()->json([
            'message' => empty($faltando)
                ? 'Configuração salva com sucesso'
                : 'Salvo, mas ainda falta preencher: ' . implode(', ', $faltando),
            'configurado' => empty($faltando),
            'ambiente_producao' => $config->ambiente_producao,
            'ativo' => $config->ativo,
            'campos' => [
                'integration_key' => (bool) $config->integration_key,
                'user_id' => (bool) $config->user_id,
                'account_id' => (bool) $config->account_id,
                'private_key' => (bool) $config->private_key,
            ],
        ]);
    }

    /**
     * POST /empresa/docusign/testar
     */
    public function testarConexao(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'configuracoes.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) return response()->json(['message' => 'Empresa não identificada'], 400);

        $service = DocuSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json(['sucesso' => false, 'mensagem' => 'Configuração DocuSign não encontrada ou inativa']);
        }
        return response()->json($service->testarConexao());
    }

    /**
     * POST /empresa/docusign/enviar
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

        $service = DocuSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json(['sucesso' => false, 'message' => 'DocuSign não configurado para esta empresa.'], 400);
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

        foreach ($resultado['documentos'] as $info) {
            DocumentoAssinatura::updateOrCreate(
                ['documento_id' => $info['documento_id'], 'provider' => DocumentoAssinatura::PROVIDER_DOCUSIGN],
                [
                    'provider_envelope_id' => $info['provider_envelope_id'],
                    'provider_document_id' => $info['provider_document_id'],
                    'status' => DocumentoAssinatura::STATUS_ENVIADO,
                    'enviado_em' => now(),
                    'signatarios' => $request->signatarios,
                ]
            );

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
