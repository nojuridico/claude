<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ModeloAdmin;
use App\Models\ModeloAdminCategoria;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ModeloCategoriaController extends Controller
{
    public function index(Request $request)
    {
        $query = ModeloAdminCategoria::query();

        if ($request->filled('search')) {
            $query->where('nome', 'like', "%{$request->search}%");
        }

        if ($request->filled('ativa')) {
            $query->where('ativa', $request->boolean('ativa'));
        }

        $categorias = $query->orderBy('nome')->get();

        $modelosPorCategoria = ModeloAdmin::query()
            ->selectRaw('categoria, COUNT(*) as total')
            ->whereNotNull('categoria')
            ->groupBy('categoria')
            ->pluck('total', 'categoria');

        $categorias->each(function ($cat) use ($modelosPorCategoria) {
            $cat->modelos_count = $modelosPorCategoria[$cat->nome] ?? 0;
        });

        return response()->json($categorias);
    }

    public function show($id)
    {
        try {
            $cat = ModeloAdminCategoria::findOrFail($id);
            $cat->modelos_count = ModeloAdmin::where('categoria', $cat->nome)->count();
            return response()->json($cat);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Categoria não encontrada'], 404);
        }
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nome' => 'required|string|max:100|unique:modelo_admin_categorias,nome',
            'descricao' => 'nullable|string|max:255',
            'ativa' => 'boolean',
        ], [
            'nome.required' => 'O nome da categoria é obrigatório.',
            'nome.unique' => 'Já existe uma categoria com esse nome.',
        ]);

        try {
            $cat = ModeloAdminCategoria::create([
                'nome' => $validated['nome'],
                'descricao' => $validated['descricao'] ?? null,
                'ativa' => $validated['ativa'] ?? true,
                'created_by' => $request->user()->id,
            ]);

            return response()->json([
                'message' => 'Categoria criada com sucesso!',
                'categoria' => $cat,
            ], 201);
        } catch (\Exception $e) {
            Log::error('Erro ao criar categoria modelo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar categoria.'], 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $cat = ModeloAdminCategoria::findOrFail($id);

            $validated = $request->validate([
                'nome' => 'required|string|max:100|unique:modelo_admin_categorias,nome,' . $id,
                'descricao' => 'nullable|string|max:255',
                'ativa' => 'boolean',
            ]);

            $nomeAntigo = $cat->nome;

            DB::transaction(function () use ($cat, $validated, $nomeAntigo) {
                $cat->update([
                    'nome' => $validated['nome'],
                    'descricao' => $validated['descricao'] ?? null,
                    'ativa' => $validated['ativa'] ?? $cat->ativa,
                ]);

                if ($nomeAntigo !== $cat->nome) {
                    ModeloAdmin::where('categoria', $nomeAntigo)
                        ->update(['categoria' => $cat->nome]);
                }
            });

            return response()->json([
                'message' => 'Categoria atualizada!',
                'categoria' => $cat->fresh(),
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Categoria não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao atualizar categoria modelo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao atualizar categoria.'], 500);
        }
    }

    public function destroy($id)
    {
        try {
            $cat = ModeloAdminCategoria::findOrFail($id);

            $emUso = ModeloAdmin::where('categoria', $cat->nome)->count();
            if ($emUso > 0) {
                return response()->json([
                    'message' => "Não é possível excluir: {$emUso} modelo(s) usam essa categoria. Mude a categoria desses modelos antes."
                ], 422);
            }

            $cat->delete();

            return response()->json(['message' => 'Categoria excluída com sucesso!']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Categoria não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao excluir categoria modelo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao excluir categoria.'], 500);
        }
    }
}
