<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiConfig;
use Illuminate\Http\Request;

class AiConfigController extends Controller
{
    public function index(Request $request)
    {
        $configs = AiConfig::whereNull('empresa_id')
            ->orderBy('ativo', 'desc')
            ->orderBy('provider')
            ->get();

        $configs->transform(function ($c) {
            $c->api_key_masked = $c->api_key
                ? substr($c->api_key, 0, 8) . '...' . substr($c->api_key, -4)
                : null;
            return $c;
        });

        return response()->json($configs);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'provider' => 'required|string|in:openai',
            'model' => 'required|string|max:100',
            'api_key' => 'required|string|max:500',
            'api_url' => 'nullable|string|max:500',
            'ativo' => 'boolean',
            'max_tokens' => 'nullable|integer|min:100|max:32000',
            'temperature' => 'nullable|numeric|min:0|max:2',
        ]);

        $validated['empresa_id'] = null;

        if (!empty($validated['ativo'])) {
            AiConfig::whereNull('empresa_id')
                ->where('ativo', true)
                ->update(['ativo' => false]);
        }

        $config = AiConfig::create($validated);

        return response()->json($config, 201);
    }

    public function update(Request $request, $id)
    {
        $config = AiConfig::whereNull('empresa_id')->findOrFail($id);

        $validated = $request->validate([
            'provider' => 'sometimes|string|in:openai',
            'model' => 'sometimes|string|max:100',
            'api_key' => 'nullable|string|max:500',
            'api_url' => 'nullable|string|max:500',
            'ativo' => 'boolean',
            'max_tokens' => 'nullable|integer|min:100|max:32000',
            'temperature' => 'nullable|numeric|min:0|max:2',
        ]);

        if (empty($validated['api_key'])) {
            unset($validated['api_key']);
        }

        if (!empty($validated['ativo'])) {
            AiConfig::whereNull('empresa_id')
                ->where('ativo', true)
                ->where('id', '!=', $id)
                ->update(['ativo' => false]);
        }

        $config->update($validated);

        return response()->json($config);
    }

    public function destroy($id)
    {
        $config = AiConfig::whereNull('empresa_id')->findOrFail($id);
        $config->delete();

        return response()->json(['message' => 'Configuração removida']);
    }

    public function testar($id)
    {
        $config = AiConfig::whereNull('empresa_id')->findOrFail($id);

        if ($config->provider !== 'openai') {
            return response()->json([
                'success' => false,
                'message' => 'Provedor não suportado neste ambiente. Use OpenAI.',
            ], 422);
        }

        try {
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
}
