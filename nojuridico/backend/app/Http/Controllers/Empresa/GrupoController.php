<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Models\Grupo;
use App\Models\Habilidade;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GrupoController extends Controller
{
    use AutorizaAcaoDaEmpresa;

    /**
     * Listar grupos da empresa
     */
    public function index(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'grupos.visualizar')) {
            return $erro;
        }

        try {
            $empresaId = $request->query('empresa_id') ?: session('empresa_id');

            if (!$empresaId) {
                $empresaAtiva = $request->user()->empresas()->first();
                $empresaId = $empresaAtiva?->id;
            }

            $grupos = Grupo::where('empresa_id', $empresaId)
                ->with(['habilidades'])
                ->withCount(['userEmpresas as users_count'])
                ->orderBy('nome')
                ->get();

            return response()->json($grupos);
        } catch (\Exception $e) {
            Log::error('Erro ao listar grupos: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar grupos'], 500);
        }
    }

    /**
     * Criar novo grupo
     */
    public function store(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'grupos.cadastrar')) {
            return $erro;
        }

        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'descricao' => 'nullable|string',
            'ativo' => 'boolean',
            'empresa_id' => 'required|exists:empresas,id',
            'habilidades' => 'array',
            'habilidades.*' => 'exists:habilidades,id',
        ]);

        // Verificar se o usuário tem acesso à empresa
        $user = $request->user();
        $temAcesso = $user->empresas()->where('empresas.id', $validated['empresa_id'])->exists();

        if (!$temAcesso) {
            return response()->json(['message' => 'Sem permissão para esta empresa'], 403);
        }

        try {
            $grupo = DB::transaction(function () use ($validated) {
                $grupo = Grupo::create([
                    'nome' => $validated['nome'],
                    'descricao' => $validated['descricao'] ?? null,
                    'ativo' => $validated['ativo'] ?? true,
                    'empresa_id' => $validated['empresa_id'],
                ]);

                if (!empty($validated['habilidades'])) {
                    $grupo->habilidades()->sync($validated['habilidades']);
                }

                return $grupo;
            });

            return response()->json([
                'message' => 'Grupo criado com sucesso!',
                'grupo' => $grupo->load('habilidades')
            ], 201);
        } catch (\Exception $e) {
            Log::error('Erro ao criar grupo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar grupo. Tente novamente.'], 500);
        }
    }

    /**
     * Exibir um grupo
     */
    public function show(Request $request, $id)
    {
        if ($erro = $this->negarSemPermissao($request, 'grupos.visualizar')) {
            return $erro;
        }

        try {
            $grupo = Grupo::with(['habilidades'])->findOrFail($id);

            // Verificar se o usuário tem acesso à empresa do grupo
            $temAcesso = $request->user()->empresas()->where('empresas.id', $grupo->empresa_id)->exists();

            if (!$temAcesso) {
                return response()->json(['message' => 'Sem permissão para acessar este grupo'], 403);
            }

            return response()->json($grupo);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Grupo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao buscar grupo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao buscar grupo'], 500);
        }
    }

    /**
     * Atualizar grupo
     */
    public function update(Request $request, $id)
    {
        if ($erro = $this->negarSemPermissao($request, 'grupos.editar')) {
            return $erro;
        }

        try {
            $grupo = Grupo::findOrFail($id);

            // Verificar se o usuário tem acesso à empresa do grupo
            $temAcesso = $request->user()->empresas()->where('empresas.id', $grupo->empresa_id)->exists();

            if (!$temAcesso) {
                return response()->json(['message' => 'Sem permissão para editar este grupo'], 403);
            }

            $validated = $request->validate([
                'nome' => 'required|string|max:255',
                'descricao' => 'nullable|string',
                'ativo' => 'boolean',
                'habilidades' => 'array',
                'habilidades.*' => 'exists:habilidades,id',
            ]);

            DB::transaction(function () use ($grupo, $validated) {
                $grupo->update([
                    'nome' => $validated['nome'],
                    'descricao' => $validated['descricao'] ?? null,
                    'ativo' => $validated['ativo'] ?? $grupo->ativo,
                ]);

                if (isset($validated['habilidades'])) {
                    $grupo->habilidades()->sync($validated['habilidades']);
                }
            });

            return response()->json([
                'message' => 'Grupo atualizado com sucesso!',
                'grupo' => $grupo->load('habilidades')
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Grupo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao atualizar grupo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao atualizar grupo. Tente novamente.'], 500);
        }
    }

    /**
     * Excluir grupo
     */
    public function destroy(Request $request, $id)
    {
        if ($erro = $this->negarSemPermissao($request, 'grupos.excluir')) {
            return $erro;
        }

        try {
            $grupo = Grupo::withCount('userEmpresas')->findOrFail($id);

            // Verificar se o usuário tem acesso à empresa do grupo
            $temAcesso = $request->user()->empresas()->where('empresas.id', $grupo->empresa_id)->exists();

            if (!$temAcesso) {
                return response()->json(['message' => 'Sem permissão para excluir este grupo'], 403);
            }

            // Verificar se há usuários vinculados
            if ($grupo->user_empresas_count > 0) {
                return response()->json([
                    'message' => 'Não é possível excluir o grupo pois há ' . $grupo->user_empresas_count . ' usuário(s) vinculado(s).'
                ], 422);
            }

            DB::transaction(function () use ($grupo) {
                $grupo->habilidades()->detach();
                $grupo->delete();
            });

            return response()->json(['message' => 'Grupo excluído com sucesso!']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Grupo não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao excluir grupo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao excluir grupo. Tente novamente.'], 500);
        }
    }
}
