<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminImpersonateToken;
use App\Models\Empresa;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ImpersonateController extends Controller
{
    /**
     * Gera um token de impersonate para acessar uma empresa
     */
    public function gerarToken(Request $request)
    {
        $validated = $request->validate([
            'empresa_id' => 'required|exists:empresas,id',
            'user_id' => 'nullable|exists:users,id', // Opcional: usuário específico
        ]);

        $admin = Auth::user();
        $empresa = Empresa::findOrFail($validated['empresa_id']);

        // Se não especificou usuário, pegar o owner da empresa
        $targetUserId = $validated['user_id'] ?? null;
        if (!$targetUserId) {
            $owner = UserEmpresa::where('empresa_id', $empresa->id)
                ->where('is_owner', true)
                ->first();
            $targetUserId = $owner?->user_id;
        }

        if (!$targetUserId) {
            return response()->json([
                'message' => 'Empresa não possui usuários cadastrados.'
            ], 422);
        }

        // Verificar se o usuário pertence à empresa
        $userEmpresa = UserEmpresa::where('empresa_id', $empresa->id)
            ->where('user_id', $targetUserId)
            ->first();

        if (!$userEmpresa) {
            return response()->json([
                'message' => 'Usuário não pertence a esta empresa.'
            ], 422);
        }

        // Gerar token com validade de 15 minutos
        $token = AdminImpersonateToken::create([
            'admin_user_id' => $admin->id,
            'empresa_id' => $empresa->id,
            'target_user_id' => $targetUserId,
            'token' => AdminImpersonateToken::generateToken(),
            'expires_at' => now()->addHours(1),
        ]);

        $targetUser = User::find($targetUserId);

        return response()->json([
            'token' => $token->token,
            'expires_at' => $token->expires_at,
            'empresa' => [
                'id' => $empresa->id,
                'nome' => $empresa->nome_fantasia ?: $empresa->razao_social,
            ],
            'usuario' => [
                'id' => $targetUser->id,
                'nome' => $targetUser->name,
                'email' => $targetUser->email,
            ],
        ]);
    }

    /**
     * Valida um token de impersonate e retorna dados para login
     */
    public function validarToken(Request $request)
    {
        $validated = $request->validate([
            'token' => 'required|string|size:64',
        ]);

        $impersonateToken = AdminImpersonateToken::where('token', $validated['token'])->first();

        if (!$impersonateToken) {
            return response()->json([
                'message' => 'Token inválido ou não encontrado.'
            ], 404);
        }

        if (!$impersonateToken->isValid()) {
            $message = $impersonateToken->used_at
                ? 'Token já foi utilizado. Gere um novo token para acessar.'
                : 'Token expirado. Gere um novo token para acessar.';
            return response()->json([
                'message' => $message
            ], 422);
        }

        // Buscar dados do usuário e empresa
        $user = User::find($impersonateToken->target_user_id);
        $empresa = Empresa::find($impersonateToken->empresa_id);
        $admin = User::find($impersonateToken->admin_user_id);

        if (!$user || !$empresa) {
            return response()->json([
                'message' => 'Usuário ou empresa não encontrados.'
            ], 404);
        }

        // Verificar vinculo
        $userEmpresa = UserEmpresa::where('user_id', $user->id)
            ->where('empresa_id', $empresa->id)
            ->first();

        if (!$userEmpresa) {
            return response()->json([
                'message' => 'Usuário não está mais vinculado a esta empresa.'
            ], 422);
        }

        // Marcar token como usado
        $impersonateToken->markAsUsed();

        // Gerar token de autenticação para o usuário
        $authToken = $user->createToken('impersonate-token')->plainTextToken;

        return response()->json([
            'token' => $authToken,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'tipo' => $user->tipo,
            ],
            'empresa' => [
                'id' => $empresa->id,
                'razao_social' => $empresa->razao_social,
                'nome_fantasia' => $empresa->nome_fantasia,
                'cnpj' => $empresa->cnpj,
            ],
            'is_owner' => $userEmpresa->is_owner,
            'impersonate' => true,
            'admin_name' => $admin->name,
        ]);
    }

    /**
     * Lista tokens de impersonate recentes (para auditoria)
     */
    public function listar(Request $request)
    {
        $tokens = AdminImpersonateToken::with(['admin', 'empresa', 'targetUser'])
            ->orderBy('created_at', 'desc')
            ->limit(50)
            ->get()
            ->map(function ($token) {
                return [
                    'id' => $token->id,
                    'admin' => $token->admin->name ?? 'N/A',
                    'empresa' => $token->empresa->nome_fantasia ?? $token->empresa->razao_social ?? 'N/A',
                    'usuario' => $token->targetUser->name ?? 'N/A',
                    'created_at' => $token->created_at,
                    'expires_at' => $token->expires_at,
                    'used_at' => $token->used_at,
                    'status' => $token->used_at ? 'usado' : ($token->expires_at->isPast() ? 'expirado' : 'ativo'),
                ];
            });

        return response()->json($tokens);
    }
}
