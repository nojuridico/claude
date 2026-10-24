<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\CertidaoCategoria;
use App\Models\UserEmpresa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\PermissaoService;

class CertidaoCategoriaController extends Controller
{
    /**
     * Verificar permissão
     */
    /**
     * Obter empresa_id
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


    /**
     * Listar categorias da empresa
     */
    public function index(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);

            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            $categorias = CertidaoCategoria::where('empresa_id', $empresaId)
                ->withCount('certidoes')
                ->orderBy('nome')
                ->get();

            return response()->json($categorias);
        } catch (\Exception $e) {
            Log::error('Erro ao listar categorias de certidões: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar categorias'], 500);
        }
    }

    /**
     * Criar categoria
     */
    public function store(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.cadastrar')) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'ativa' => 'boolean',
        ]);

        try {
            // Verificar se já existe
            $existe = CertidaoCategoria::where('empresa_id', $empresaId)
                ->where('nome', $validated['nome'])
                ->exists();

            if ($existe) {
                return response()->json(['message' => 'Já existe uma categoria com este nome'], 422);
            }

            $categoria = CertidaoCategoria::create([
                'empresa_id' => $empresaId,
                'nome' => $validated['nome'],
                'ativa' => $validated['ativa'] ?? true,
            ]);

            return response()->json([
                'message' => 'Categoria criada com sucesso!',
                'categoria' => $categoria
            ], 201);
        } catch (\Exception $e) {
            Log::error('Erro ao criar categoria de certidão: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar categoria'], 500);
        }
    }

    /**
     * Atualizar categoria
     */
    public function update(Request $request, $id)
    {
        try {
            $categoria = CertidaoCategoria::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $categoria->empresa_id, 'certidoes.editar')) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            $validated = $request->validate([
                'nome' => 'sometimes|string|max:255',
                'ativa' => 'sometimes|boolean',
            ]);

            // Verificar duplicidade
            if (isset($validated['nome'])) {
                $existe = CertidaoCategoria::where('empresa_id', $categoria->empresa_id)
                    ->where('nome', $validated['nome'])
                    ->where('id', '!=', $id)
                    ->exists();

                if ($existe) {
                    return response()->json(['message' => 'Já existe uma categoria com este nome'], 422);
                }
            }

            $categoria->update($validated);

            return response()->json([
                'message' => 'Categoria atualizada!',
                'categoria' => $categoria
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Categoria não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao atualizar categoria: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao atualizar categoria'], 500);
        }
    }

    /**
     * Excluir categoria
     */
    public function destroy(Request $request, $id)
    {
        try {
            $categoria = CertidaoCategoria::withCount('certidoes')->findOrFail($id);

            if (!PermissaoService::pode($request->user(), $categoria->empresa_id, 'certidoes.excluir')) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            if ($categoria->certidoes_count > 0) {
                return response()->json([
                    'message' => "Não é possível excluir. Esta categoria possui {$categoria->certidoes_count} certidão(ões) vinculada(s)."
                ], 400);
            }

            $categoria->delete();

            return response()->json(['message' => 'Categoria excluída!']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Categoria não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao excluir categoria: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao excluir categoria'], 500);
        }
    }
}
