<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Models\AiConfig;
use App\Models\Empresa;
use Illuminate\Http\Request;

class AiConfigController extends Controller
{
    use AutorizaAcaoDaEmpresa;

    /**
     * Resolve o empresa_id da requisicao (header X-Empresa-Id ou primeira empresa do usuario).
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


    public function index(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'ai_config.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $configs = AiConfig::where('empresa_id', $empresaId)
            ->orderBy('ativo', 'desc')
            ->orderBy('provider')
            ->get();

        // Show masked API keys
        $configs->transform(function ($config) {
            $config->api_key_masked = $config->api_key
                ? substr($config->api_key, 0, 8) . '...' . substr($config->api_key, -4)
                : null;
            return $config;
        });

        return response()->json($configs);
    }

    public function store(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'ai_config.cadastrar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $validated = $request->validate([
            'provider' => 'required|string|in:openai',
            'model' => 'required|string|max:100',
            'api_key' => 'required|string|max:500',
            'api_url' => 'nullable|string|max:500',
            'ativo' => 'boolean',
            'max_tokens' => 'nullable|integer|min:100|max:32000',
            'temperature' => 'nullable|numeric|min:0|max:2',
        ]);

        $validated['empresa_id'] = $empresaId;

        // Se marcar como ativa, desativa as outras DA MESMA EMPRESA.
        if (!empty($validated['ativo'])) {
            AiConfig::where('empresa_id', $empresaId)
                ->where('ativo', true)
                ->update(['ativo' => false]);
        }

        $config = AiConfig::create($validated);

        // `api_key` esta em $hidden no model: a chave entra, nunca volta.
        return response()->json($config, 201);
    }

    public function update(Request $request, $id)
    {
        if ($erro = $this->negarSemPermissao($request, 'ai_config.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $config = AiConfig::where('empresa_id', $empresaId)->findOrFail($id);

        $validated = $request->validate([
            'provider' => 'sometimes|string|in:openai',
            'model' => 'sometimes|string|max:100',
            'api_key' => 'nullable|string|max:500',
            'api_url' => 'nullable|string|max:500',
            'ativo' => 'boolean',
            'max_tokens' => 'nullable|integer|min:100|max:32000',
            'temperature' => 'nullable|numeric|min:0|max:2',
        ]);

        // api_key vazia = manter a que ja esta gravada.
        if (empty($validated['api_key'])) {
            unset($validated['api_key']);
        }

        if (!empty($validated['ativo'])) {
            AiConfig::where('empresa_id', $empresaId)
                ->where('ativo', true)
                ->where('id', '!=', $id)
                ->update(['ativo' => false]);
        }

        $config->update($validated);

        return response()->json($config);
    }

    public function destroy(Request $request, $id)
    {
        if ($erro = $this->negarSemPermissao($request, 'ai_config.excluir')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $config = AiConfig::where('empresa_id', $empresaId)->findOrFail($id);
        $config->delete();

        return response()->json(['message' => 'Configuração removida']);
    }

    public function testar(Request $request, $id)
    {
        if ($erro = $this->negarSemPermissao($request, 'ai_config.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $config = AiConfig::where('empresa_id', $empresaId)->findOrFail($id);

        if ($config->provider !== 'openai') {
            return response()->json([
                'success' => false,
                'message' => 'Gemini está desativado neste ambiente. Use OpenAI.',
            ], 422);
        }

        try {
            // Teste de chave nao passa pelo IaExecutor de proposito: nao e uso
            // do produto, e uma chamada minima so para dizer se a chave
            // responde. Nao debita credito nem em quem esta na plataforma.
            $service = new \App\Services\AiService($config);
            $result = $service->gerarTexto('Responda apenas: OK', 'Responda apenas com a palavra OK.')->texto;

            return response()->json([
                'success' => true,
                'message' => 'Conexão com IA funcionando!',
                'response' => substr($result, 0, 100),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro ao conectar: ' . $e->getMessage(),
            ], 422);
        }
    }

    /**
     * GET /empresa/ia/origem — de onde sai a IA desta empresa hoje, e se ela
     * tem chave propria ativa para poder escolher `propria`.
     */
    public function origem(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'ai_config.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        return response()->json($this->payloadDaOrigem($empresaId));
    }

    /**
     * PUT /empresa/ia/origem — a escolha do modelo hibrido.
     *
     * Trocar para `propria` exige uma chave propria ativa: sem ela a IA da
     * empresa pararia no proximo clique (`AiConfig::paraEmpresa` nao cai na
     * chave da plataforma quando a origem e `propria`, senao a NoJuridico
     * pagaria a OpenAI sem cobrar credito de ninguem).
     */
    public function definirOrigem(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'ai_config.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $validated = $request->validate([
            'ia_origem' => 'required|string|in:propria,plataforma',
        ]);

        if ($validated['ia_origem'] === Empresa::IA_PROPRIA && !$this->temChavePropriaAtiva($empresaId)) {
            return response()->json([
                'message' => 'Cadastre e ative a chave da OpenAI da sua empresa antes de escolher usá-la.',
                'codigo' => 'sem_chave_propria',
            ], 422);
        }

        Empresa::whereKey($empresaId)->update(['ia_origem' => $validated['ia_origem']]);

        return response()->json($this->payloadDaOrigem($empresaId));
    }

    private function temChavePropriaAtiva(int $empresaId): bool
    {
        return AiConfig::where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->where('provider', 'openai')
            ->exists();
    }

    /** Nunca inclui a chave, nem mascarada — quem lista as configs e `index`. */
    private function payloadDaOrigem(int $empresaId): array
    {
        return [
            'ia_origem' => Empresa::iaOrigemDe($empresaId),
            'tem_chave_propria_ativa' => $this->temChavePropriaAtiva($empresaId),
        ];
    }
}
