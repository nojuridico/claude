<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\OperacaoCategoria;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Services\PermissaoService;

/**
 * CRUD do catalogo de categorias de operacao (Tarefa 4 / decisao 2 do plano
 * "Ajustes Finais"). Espelha `Empresa\CertidaoCategoriaController`, mas sem
 * a flag `ativa` (o plano nao pediu) e sem bloquear a exclusao por uso: o
 * campo `tipo_operacao` do documento e uma coluna de texto solta, nao uma
 * FK pra essa tabela — apagar a categoria aqui nao apaga (nem desvincula)
 * o valor ja gravado nos documentos.
 *
 * Habilidade: reaproveita o prefixo `arquivos.*`, que ja esta mapeado pro
 * modulo de plano `contratos` em PermissaoService::MAPA_MODULO_PLANO. Um
 * prefixo novo sem entrada nesse mapa e negado em silencio pra quem nao e
 * owner — essa e a armadilha que o plano avisa pra nao repetir.
 */
class OperacaoCategoriaController extends Controller
{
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

            if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.visualizar')) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            $categorias = OperacaoCategoria::where('empresa_id', $empresaId)
                ->orderBy('nome')
                ->get();

            return response()->json($categorias);
        } catch (\Exception $e) {
            Log::error('Erro ao listar categorias de operação: ' . $e->getMessage());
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

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.cadastrar')) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        $validated = $request->validate([
            'nome' => 'required|string|max:255',
        ]);

        try {
            $existe = OperacaoCategoria::where('empresa_id', $empresaId)
                ->where('nome', $validated['nome'])
                ->exists();

            if ($existe) {
                return response()->json(['message' => 'Já existe uma categoria com este nome'], 422);
            }

            $categoria = OperacaoCategoria::create([
                'empresa_id' => $empresaId,
                'nome' => $validated['nome'],
            ]);

            return response()->json([
                'message' => 'Categoria criada com sucesso!',
                'categoria' => $categoria,
            ], 201);
        } catch (\Exception $e) {
            Log::error('Erro ao criar categoria de operação: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar categoria'], 500);
        }
    }

    /**
     * Atualizar (renomear) categoria
     */
    public function update(Request $request, $id)
    {
        try {
            $categoria = OperacaoCategoria::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $categoria->empresa_id, 'arquivos.editar')) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            $validated = $request->validate([
                'nome' => 'required|string|max:255',
            ]);

            $existe = OperacaoCategoria::where('empresa_id', $categoria->empresa_id)
                ->where('nome', $validated['nome'])
                ->where('id', '!=', $id)
                ->exists();

            if ($existe) {
                return response()->json(['message' => 'Já existe uma categoria com este nome'], 422);
            }

            $categoria->update($validated);

            return response()->json([
                'message' => 'Categoria atualizada!',
                'categoria' => $categoria,
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Categoria não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao atualizar categoria de operação: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao atualizar categoria'], 500);
        }
    }

    /**
     * Excluir categoria. Nao apaga (nem desvincula) o `tipo_operacao` ja
     * gravado nos documentos — e so o catalogo do combobox.
     */
    public function destroy(Request $request, $id)
    {
        try {
            $categoria = OperacaoCategoria::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $categoria->empresa_id, 'arquivos.excluir')) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            $categoria->delete();

            return response()->json(['message' => 'Categoria excluída!']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Categoria não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao excluir categoria de operação: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao excluir categoria'], 500);
        }
    }
}
