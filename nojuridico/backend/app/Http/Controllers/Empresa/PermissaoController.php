<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\UserEmpresa;
use App\Services\PermissaoService;
use Illuminate\Http\Request;

class PermissaoController extends Controller
{
    /**
     * Retorna as habilidades do usuário para uma empresa específica
     */
    public function minhasHabilidades(Request $request)
    {
        $user = $request->user();
        $empresaId = $request->input('empresa_id');

        if (!$empresaId) {
            return response()->json(['message' => 'empresa_id é obrigatório'], 400);
        }

        $dados = PermissaoService::getHabilidades($user, $empresaId);

        return response()->json($dados);
    }

    /**
     * Valida se o usuário tem uma habilidade específica
     */
    public function validarHabilidade(Request $request)
    {
        $user = $request->user();
        $empresaId = $request->input('empresa_id');
        $habilidade = $request->input('habilidade');

        if (!$empresaId || !$habilidade) {
            return response()->json(['message' => 'empresa_id e habilidade são obrigatórios'], 400);
        }

        $autorizado = PermissaoService::temHabilidade($user, $empresaId, $habilidade);
        $dados = PermissaoService::getHabilidades($user, $empresaId);

        return response()->json([
            'autorizado' => $autorizado,
            'is_owner' => $dados['is_owner'],
            'habilidade' => $habilidade,
        ]);
    }

    /**
     * Retorna se o usuario tem a habilidade de receber notificacoes e se optou
     * por ativa-las (o toggle so faz efeito se ele de fato tiver a habilidade).
     */
    public function preferenciaNotificacoes(Request $request)
    {
        $user = $request->user();
        $empresaId = $request->input('empresa_id');

        if (!$empresaId) {
            return response()->json(['message' => 'empresa_id é obrigatório'], 400);
        }

        $temHabilidade = PermissaoService::temHabilidade($user, $empresaId, 'notificacoes.receber');

        $userEmpresa = UserEmpresa::where('user_id', $user->id)
            ->where('empresa_id', $empresaId)
            ->first();

        return response()->json([
            'tem_habilidade' => $temHabilidade,
            'notificacoes_ativas' => $userEmpresa?->notificacoes_ativas ?? true,
        ]);
    }

    /**
     * Ativa/desativa o recebimento de alertas (email + sino) para o usuario logado
     * nesta empresa. So tem efeito pratico se ele tiver a habilidade notificacoes.receber.
     */
    public function atualizarPreferenciaNotificacoes(Request $request)
    {
        $user = $request->user();
        $validated = $request->validate([
            'empresa_id' => 'required|integer',
            'ativas' => 'required|boolean',
        ]);

        if (!PermissaoService::temHabilidade($user, $validated['empresa_id'], 'notificacoes.receber')) {
            return response()->json(['message' => 'Sem permissão para gerenciar notificações'], 403);
        }

        $userEmpresa = UserEmpresa::where('user_id', $user->id)
            ->where('empresa_id', $validated['empresa_id'])
            ->firstOrFail();

        $userEmpresa->update(['notificacoes_ativas' => $validated['ativas']]);

        return response()->json([
            'message' => $validated['ativas'] ? 'Alertas ativados' : 'Alertas desativados',
            'notificacoes_ativas' => $userEmpresa->notificacoes_ativas,
        ]);
    }
}
