<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\EmpresaGreenSignConfig;
use App\Services\GreenSignService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Credencial GreenSign por cliente (CNPJ). A GreenSign libera um client_id/secret
 * por empresa registrada; o Admin cadastra aqui em nome de cada cliente.
 */
class GreenSignConfigController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Empresa::query()->select('id', 'razao_social', 'nome_fantasia', 'cnpj');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('razao_social', 'like', "%{$search}%")
                    ->orWhere('nome_fantasia', 'like', "%{$search}%")
                    ->orWhere('cnpj', 'like', "%{$search}%");
            });
        }

        $empresas = $query->orderBy('razao_social')->paginate(20);

        $configs = EmpresaGreenSignConfig::whereIn('empresa_id', collect($empresas->items())->pluck('id'))
            ->get()
            ->keyBy('empresa_id');

        $empresas->getCollection()->transform(function ($empresa) use ($configs) {
            $config = $configs->get($empresa->id);
            $empresa->greensign_configurado = $config?->isConfigurado() ?? false;
            $empresa->greensign_ativo = $config?->ativo ?? false;
            return $empresa;
        });

        return response()->json($empresas);
    }

    public function show(int $empresaId): JsonResponse
    {
        $empresa = Empresa::select('id', 'razao_social', 'nome_fantasia', 'cnpj')->findOrFail($empresaId);
        $config = EmpresaGreenSignConfig::where('empresa_id', $empresaId)->first();

        return response()->json([
            'empresa' => $empresa,
            'configurado' => $config?->isConfigurado() ?? false,
            'user_id' => $config?->user_id,
            'email_remetente' => $config?->email_remetente,
            'nome_remetente' => $config?->nome_remetente,
            'ambiente_producao' => $config?->ambiente_producao ?? false,
            'ativo' => $config?->ativo ?? false,
        ]);
    }

    public function update(Request $request, int $empresaId): JsonResponse
    {
        Empresa::findOrFail($empresaId);

        $validator = Validator::make($request->all(), [
            'client_id' => 'nullable|string',
            'client_secret' => 'nullable|string',
            'user_id' => 'nullable|string|max:50',
            'email_remetente' => 'nullable|email|max:255',
            'nome_remetente' => 'nullable|string|max:255',
            'ambiente_producao' => 'boolean',
            'ativo' => 'boolean',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $config = EmpresaGreenSignConfig::firstOrNew(['empresa_id' => $empresaId]);

        if ($request->filled('client_id')) {
            $config->client_id = $request->client_id;
        }
        if ($request->filled('client_secret')) {
            $config->client_secret = $request->client_secret;
        }
        if ($request->has('user_id')) {
            $config->user_id = $request->user_id;
        }
        if ($request->has('email_remetente')) {
            $config->email_remetente = $request->email_remetente;
        }
        if ($request->has('nome_remetente')) {
            $config->nome_remetente = $request->nome_remetente;
        }
        if ($request->has('ambiente_producao')) {
            $config->ambiente_producao = $request->boolean('ambiente_producao');
        }
        if ($request->has('ativo')) {
            $config->ativo = $request->boolean('ativo');
        }

        $config->save();

        return response()->json([
            'message' => 'Configuração GreenSign salva com sucesso',
            'configurado' => $config->isConfigurado(),
            'user_id' => $config->user_id,
            'email_remetente' => $config->email_remetente,
            'nome_remetente' => $config->nome_remetente,
            'ambiente_producao' => $config->ambiente_producao,
            'ativo' => $config->ativo,
        ]);
    }

    public function testar(int $empresaId): JsonResponse
    {
        $service = GreenSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json([
                'sucesso' => false,
                'mensagem' => 'Configuração GreenSign não encontrada ou inativa para esta empresa.',
            ]);
        }

        return response()->json($service->testarConexao());
    }
}
