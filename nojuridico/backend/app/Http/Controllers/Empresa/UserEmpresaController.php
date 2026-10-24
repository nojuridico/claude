<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Models\Grupo;
use App\Models\Empresa;
use App\Models\Assinatura;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use App\Services\PermissaoService;
use App\Services\UsuarioAvisoService;

class UserEmpresaController extends Controller
{
    protected $permissaoService;

    public function __construct(PermissaoService $permissaoService)
    {
        $this->permissaoService = $permissaoService;
    }

    /**
     * Verificar se o usuário tem permissão (is_owner ou tem habilidade)
     */
    /**
     * Verificar limite de usuários do plano da empresa
     */
    private function verificarLimiteUsuarios(int $empresaId): array
    {
        // Buscar assinatura ativa da empresa
        $empresa = Empresa::find($empresaId);
        if (!$empresa) {
            return ['permitido' => false, 'mensagem' => 'Empresa não encontrada'];
        }

        $assinatura = Assinatura::where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->whereDate('data_fim', '>=', now())
            ->with('plano')
            ->first();

        if (!$assinatura || !$assinatura->plano) {
            return ['permitido' => false, 'mensagem' => 'Empresa não possui assinatura ativa'];
        }

        $limite = $assinatura->plano->limite_usuarios;

        // Se limite é null, significa ilimitado
        if ($limite === null) {
            return ['permitido' => true, 'limite' => null, 'atual' => 0];
        }

        // Contar usuários ativos da empresa
        $usuariosAtivos = UserEmpresa::where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->count();

        if ($usuariosAtivos >= $limite) {
            return [
                'permitido' => false,
                'mensagem' => "Limite de usuários atingido ({$usuariosAtivos}/{$limite}). Faça upgrade do seu plano para adicionar mais usuários.",
                'limite' => $limite,
                'atual' => $usuariosAtivos
            ];
        }

        return ['permitido' => true, 'limite' => $limite, 'atual' => $usuariosAtivos];
    }

    /**
     * Listar usuários da empresa
     */
    public function index(Request $request)
    {
        try {
            $empresaId = $request->query('empresa_id') ?: session('empresa_id');

            if (!$empresaId) {
                $empresaAtiva = $request->user()->empresas()->first();
                $empresaId = $empresaAtiva?->id;
            }

            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            if (!PermissaoService::pode($request->user(), $empresaId, 'usuarios.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar usuários'], 403);
            }

            $usuarios = UserEmpresa::where('empresa_id', $empresaId)
                ->with(['user:id,name,email,anonimizado_em', 'grupo:id,nome'])
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($ue) {
                    return [
                        'id' => $ue->id,
                        'user_id' => $ue->user_id,
                        'name' => $ue->user->name ?? 'N/A',
                        'email' => $ue->user->email ?? 'N/A',
                        'grupo_id' => $ue->grupo_id,
                        'grupo_nome' => $ue->grupo->nome ?? 'Sem grupo',
                        'is_owner' => $ue->is_owner,
                        'ativo' => $ue->ativo ?? true,
                        'anonimizado' => $ue->user?->anonimizado_em !== null,
                        'created_at' => $ue->created_at,
                    ];
                });

            // Incluir informações de limite
            $limiteInfo = $this->verificarLimiteUsuarios($empresaId);

            return response()->json([
                'usuarios' => $usuarios,
                'limite_usuarios' => $limiteInfo['limite'] ?? null,
                'usuarios_ativos' => $limiteInfo['atual'] ?? $usuarios->where('ativo', true)->count(),
            ]);
        } catch (\Exception $e) {
            Log::error('Erro ao listar usuários da empresa: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar usuários'], 500);
        }
    }

    /**
     * Criar novo usuário na empresa
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'password' => 'required|string|min:6',
            'grupo_id' => 'nullable|exists:grupos,id',
            'is_owner' => 'boolean',
        ]);

        $empresaId = $request->input('empresa_id') ?: session('empresa_id');

        if (!$empresaId) {
            $empresaAtiva = $request->user()->empresas()->first();
            $empresaId = $empresaAtiva?->id;
        }

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'usuarios.cadastrar')) {
            return response()->json(['message' => 'Sem permissão para criar usuários'], 403);
        }

        // Verificar limite de usuários do plano
        $limiteCheck = $this->verificarLimiteUsuarios($empresaId);
        if (!$limiteCheck['permitido']) {
            return response()->json(['message' => $limiteCheck['mensagem']], 422);
        }

        // Verificar se grupo pertence à empresa
        if (!empty($validated['grupo_id'])) {
            $grupo = Grupo::where('id', $validated['grupo_id'])
                ->where('empresa_id', $empresaId)
                ->first();

            if (!$grupo) {
                return response()->json(['message' => 'Grupo inválido para esta empresa'], 422);
            }
        }

        try {
            $result = DB::transaction(function () use ($validated, $empresaId, $request) {
                // Verificar se email já existe
                $user = User::where('email', $validated['email'])->first();

                if ($user) {
                    // Verificar se já está vinculado à empresa
                    $jaVinculado = UserEmpresa::where('user_id', $user->id)
                        ->where('empresa_id', $empresaId)
                        ->exists();

                    if ($jaVinculado) {
                        throw new \Exception('Este email já está vinculado a esta empresa');
                    }
                } else {
                    // Criar novo usuário
                    $user = User::create([
                        'name' => $validated['name'],
                        'email' => $validated['email'],
                        'password' => Hash::make($validated['password']),
                        // Verificacao de e-mail e exigida apenas no autocadastro publico.
                        'email_verified_at' => now(),
                    ]);
                }

                // Criar vínculo com empresa
                $userEmpresa = UserEmpresa::create([
                    'user_id' => $user->id,
                    'empresa_id' => $empresaId,
                    'grupo_id' => $validated['grupo_id'] ?? null,
                    'is_owner' => $validated['is_owner'] ?? false,
                    'ativo' => true,
                ]);

                return [
                    'user' => $user,
                    'user_empresa' => $userEmpresa,
                    'senha_original' => $validated['password'],
                    'novo_usuario' => !User::where('email', $validated['email'])->where('id', '!=', $user->id)->exists(),
                ];
            });

            // Boas-vindas por e-mail (com a senha) + aviso no sino para quem
            // administra usuarios. Antes so havia o e-mail.
            UsuarioAvisoService::avisarCriacao(
                $result['user'],
                $result['senha_original'],
                Empresa::find($empresaId)?->razao_social,
                [$result['user_empresa']],
            );

            return response()->json([
                'message' => 'Usuário criado com sucesso!',
                'usuario' => [
                    'id' => $result['user_empresa']->id,
                    'user_id' => $result['user']->id,
                    'name' => $result['user']->name,
                    'email' => $result['user']->email,
                    'grupo_id' => $result['user_empresa']->grupo_id,
                    'is_owner' => $result['user_empresa']->is_owner,
                ]
            ], 201);
        } catch (\Exception $e) {
            Log::error('Erro ao criar usuário: ' . $e->getMessage());
            return response()->json(['message' => $e->getMessage() ?: 'Erro ao criar usuário. Tente novamente.'], 500);
        }
    }

    /**
     * Exibir um usuário
     */
    public function show(Request $request, $id)
    {
        try {
            $userEmpresa = UserEmpresa::with(['user:id,name,email', 'grupo:id,nome'])->findOrFail($id);

            if (!PermissaoService::pode($request->user(), $userEmpresa->empresa_id, 'usuarios.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar este usuário'], 403);
            }

            return response()->json([
                'id' => $userEmpresa->id,
                'user_id' => $userEmpresa->user_id,
                'name' => $userEmpresa->user->name ?? 'N/A',
                'email' => $userEmpresa->user->email ?? 'N/A',
                'grupo_id' => $userEmpresa->grupo_id,
                'grupo_nome' => $userEmpresa->grupo->nome ?? 'Sem grupo',
                'is_owner' => $userEmpresa->is_owner,
                'ativo' => $userEmpresa->ativo ?? true,
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Usuário não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao buscar usuário: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao buscar usuário'], 500);
        }
    }

    /**
     * Atualizar usuário
     */
    public function update(Request $request, $id)
    {
        try {
            $userEmpresa = UserEmpresa::with('user')->findOrFail($id);

            if (!PermissaoService::pode($request->user(), $userEmpresa->empresa_id, 'usuarios.editar')) {
                return response()->json(['message' => 'Sem permissão para editar este usuário'], 403);
            }

            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'email' => 'required|email|max:255',
                'password' => 'nullable|string|min:6',
                'grupo_id' => 'nullable|exists:grupos,id',
                'is_owner' => 'boolean',
                'ativo' => 'boolean',
            ]);

            // Verificar se grupo pertence à empresa
            if (!empty($validated['grupo_id'])) {
                $grupo = Grupo::where('id', $validated['grupo_id'])
                    ->where('empresa_id', $userEmpresa->empresa_id)
                    ->first();

                if (!$grupo) {
                    return response()->json(['message' => 'Grupo inválido para esta empresa'], 422);
                }
            }

            // Verificar se email está sendo alterado e já existe em outro usuário
            if ($validated['email'] !== $userEmpresa->user->email) {
                $emailExiste = User::where('email', $validated['email'])
                    ->where('id', '!=', $userEmpresa->user_id)
                    ->exists();

                if ($emailExiste) {
                    return response()->json(['message' => 'Este email já está em uso por outro usuário'], 422);
                }
            }

            DB::transaction(function () use ($userEmpresa, $validated) {
                // Atualizar User
                $userData = [
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                ];

                if (!empty($validated['password'])) {
                    $userData['password'] = Hash::make($validated['password']);
                }

                $userEmpresa->user->update($userData);

                // Atualizar UserEmpresa
                $userEmpresa->update([
                    'grupo_id' => $validated['grupo_id'] ?? null,
                    'is_owner' => $validated['is_owner'] ?? $userEmpresa->is_owner,
                    'ativo' => $validated['ativo'] ?? $userEmpresa->ativo,
                ]);
            });

            return response()->json([
                'message' => 'Usuário atualizado com sucesso!',
                'usuario' => [
                    'id' => $userEmpresa->id,
                    'user_id' => $userEmpresa->user_id,
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'grupo_id' => $validated['grupo_id'] ?? null,
                    'is_owner' => $validated['is_owner'] ?? $userEmpresa->is_owner,
                ]
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Usuário não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao atualizar usuário: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao atualizar usuário. Tente novamente.'], 500);
        }
    }

    /**
     * Excluir usuário da empresa
     */
    public function destroy(Request $request, $id)
    {
        try {
            $userEmpresa = UserEmpresa::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $userEmpresa->empresa_id, 'usuarios.excluir')) {
                return response()->json(['message' => 'Sem permissão para excluir este usuário'], 403);
            }

            // Não permitir excluir a si mesmo
            if ($userEmpresa->user_id === $request->user()->id) {
                return response()->json(['message' => 'Você não pode excluir seu próprio usuário'], 422);
            }

            // Não permitir excluir o último owner
            if ($userEmpresa->is_owner) {
                $outrosOwners = UserEmpresa::where('empresa_id', $userEmpresa->empresa_id)
                    ->where('is_owner', true)
                    ->where('id', '!=', $id)
                    ->count();

                if ($outrosOwners === 0) {
                    return response()->json(['message' => 'Não é possível excluir o único proprietário da empresa'], 422);
                }
            }

            DB::transaction(function () use ($userEmpresa) {
                // Apenas remove o vínculo, não exclui o usuário
                $userEmpresa->delete();
            });

            return response()->json(['message' => 'Usuário removido da empresa com sucesso!']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Usuário não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao excluir usuário: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao excluir usuário. Tente novamente.'], 500);
        }
    }

    /**
     * Listar grupos da empresa (para select)
     */
    public function grupos(Request $request)
    {
        try {
            $empresaId = $request->query('empresa_id') ?: session('empresa_id');

            if (!$empresaId) {
                $empresaAtiva = $request->user()->empresas()->first();
                $empresaId = $empresaAtiva?->id;
            }

            $grupos = Grupo::where('empresa_id', $empresaId)
                ->where('ativo', true)
                ->orderBy('nome')
                ->get(['id', 'nome']);

            return response()->json($grupos);
        } catch (\Exception $e) {
            Log::error('Erro ao listar grupos: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar grupos'], 500);
        }
    }
}
