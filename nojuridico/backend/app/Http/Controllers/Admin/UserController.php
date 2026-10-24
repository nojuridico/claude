<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use App\Services\LoginThrottleService;
use App\Services\UsuarioAvisoService;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $query = User::with([
            'empresas' => function ($q) {
                $q->withPivot('is_owner', 'grupo_id');
            }
        ]);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($request->filled('tipo')) {
            $query->where('tipo', $request->tipo);
        }

        if ($request->filled('ativo')) {
            $query->where('ativo', $request->boolean('ativo'));
        }

        // Contas excluidas pelo titular continuam no banco (LGPD: anonimizadas,
        // nao apagadas). Sem o filtro elas pareceriam cadastro corrompido.
        if ($request->filled('anonimizado')) {
            $request->boolean('anonimizado')
                ? $query->whereNotNull('anonimizado_em')
                : $query->whereNull('anonimizado_em');
        }

        $users = $query->orderBy('created_at', 'desc')->paginate(15);

        return response()->json($users);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:6',
            'tipo' => 'required|in:admin,empresa',
            'subtipo' => 'nullable|string|in:admin,advogado',
            'ativo' => 'boolean',
            'ver_todos_tickets' => 'nullable|boolean',
            'valor_hora' => 'nullable|numeric|min:0',
            'setores_ids' => 'nullable|array',
            'setores_ids.*' => 'exists:setores,id',
            'empresas' => 'nullable|array',
            'empresas.*.empresa_id' => 'required|exists:empresas,id',
            'empresas.*.is_owner' => 'boolean',
        ]);

        DB::beginTransaction();
        try {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'tipo' => $validated['tipo'],
                'subtipo' => $validated['subtipo'] ?? null,
                'ativo' => $validated['ativo'] ?? true,
                'ver_todos_tickets' => $validated['ver_todos_tickets'] ?? false,
                'valor_hora' => $validated['valor_hora'] ?? null,
                'setores_ids' => $validated['setores_ids'] ?? null,
                // Verificacao de e-mail e exigida apenas no autocadastro publico.
                'email_verified_at' => now(),
            ]);

            // Vincular empresas com is_owner
            if (!empty($validated['empresas'])) {
                foreach ($validated['empresas'] as $empresaData) {
                    UserEmpresa::create([
                        'user_id' => $user->id,
                        'empresa_id' => $empresaData['empresa_id'],
                        'is_owner' => $empresaData['is_owner'] ?? false,
                    ]);
                }
            }

            DB::commit();

            // Boas-vindas por e-mail (com a senha) + aviso no sino para quem
            // administra usuarios em CADA empresa vinculada. Antes so o e-mail.
            UsuarioAvisoService::avisarCriacao($user, $validated['password']);

            return response()->json($user->load('empresas'), 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Erro ao criar usuário: ' . $e->getMessage()], 500);
        }
    }

    public function show(User $usuario)
    {
        return response()->json($usuario->load([
            'empresas' => function ($q) {
                $q->withPivot('is_owner', 'grupo_id');
            }
        ]));
    }

    public function update(Request $request, User $usuario)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', Rule::unique('users')->ignore($usuario->id)],
            'password' => 'nullable|string|min:6',
            'tipo' => 'required|in:admin,empresa',
            'subtipo' => 'nullable|string|in:admin,advogado',
            'ativo' => 'boolean',
            'ver_todos_tickets' => 'nullable|boolean',
            'valor_hora' => 'nullable|numeric|min:0',
            'setores_ids' => 'nullable|array',
            'setores_ids.*' => 'exists:setores,id',
            'empresas' => 'nullable|array',
            'empresas.*.empresa_id' => 'required|exists:empresas,id',
            'empresas.*.is_owner' => 'boolean',
        ]);

        DB::beginTransaction();
        try {
            $updateData = [
                'name' => $validated['name'],
                'email' => $validated['email'],
                'tipo' => $validated['tipo'],
                'subtipo' => array_key_exists('subtipo', $validated) ? $validated['subtipo'] : $usuario->subtipo,
                'ativo' => $validated['ativo'] ?? $usuario->ativo,
                'ver_todos_tickets' => $validated['ver_todos_tickets'] ?? $usuario->ver_todos_tickets,
                'valor_hora' => array_key_exists('valor_hora', $validated) ? $validated['valor_hora'] : $usuario->valor_hora,
                'setores_ids' => array_key_exists('setores_ids', $validated) ? $validated['setores_ids'] : $usuario->setores_ids,
            ];

            if (!empty($validated['password'])) {
                $updateData['password'] = Hash::make($validated['password']);
            }

            $usuario->update($updateData);

            // Sincronizar empresas com is_owner
            if (array_key_exists('empresas', $validated)) {
                // Remove todas as associações atuais
                UserEmpresa::where('user_id', $usuario->id)->delete();

                // Recria com os novos dados
                if (!empty($validated['empresas'])) {
                    foreach ($validated['empresas'] as $empresaData) {
                        UserEmpresa::create([
                            'user_id' => $usuario->id,
                            'empresa_id' => $empresaData['empresa_id'],
                            'is_owner' => $empresaData['is_owner'] ?? false,
                        ]);
                    }
                }
            }

            DB::commit();
            return response()->json($usuario->load('empresas'));
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Erro ao atualizar usuário: ' . $e->getMessage()], 500);
        }
    }

    public function destroy(User $usuario)
    {
        // Não permitir excluir o próprio usuário
        if ($usuario->id === auth()->id()) {
            return response()->json(['message' => 'Você não pode excluir seu próprio usuário.'], 403);
        }

        // Remove vínculos com empresas
        $usuario->empresas()->detach();
        $usuario->delete();

        return response()->json(['message' => 'Usuário excluído com sucesso.']);
    }

    public function desbloquear(int $id): JsonResponse
    {
        $user = User::findOrFail($id);

        LoginThrottleService::limpar($user);

        ActivityLog::create([
            'acao' => 'login_desbloqueado',
            'entidade' => 'User',
            'entidade_id' => $user->id,
            'user_id' => auth()->id(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'descricao' => "Bloqueio de login removido manualmente para {$user->email}.",
        ]);

        return response()->json(['message' => 'Conta desbloqueada com sucesso.']);
    }
}
