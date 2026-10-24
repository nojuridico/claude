<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setor;
use Illuminate\Http\Request;

class SetorController extends Controller
{
    public function index(Request $request)
    {
        $query = Setor::query();

        if ($request->filled('search')) {
            $query->where('nome', 'like', "%{$request->search}%");
        }

        if ($request->filled('ativo')) {
            $query->where('ativo', $request->boolean('ativo'));
        }

        $setores = $query->orderBy('nome')->paginate(15);

        return response()->json($setores);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nome' => 'required|string|max:255|unique:setores,nome',
            'descricao' => 'nullable|string|max:500',
            'ativo' => 'boolean',
        ]);

        $setor = Setor::create([
            'nome' => $validated['nome'],
            'descricao' => $validated['descricao'] ?? null,
            'ativo' => $validated['ativo'] ?? true,
        ]);

        return response()->json($setor, 201);
    }

    public function show($id)
    {
        $setor = Setor::findOrFail($id);
        return response()->json($setor);
    }

    public function update(Request $request, $id)
    {
        $setor = Setor::findOrFail($id);

        $validated = $request->validate([
            'nome' => 'required|string|max:255|unique:setores,nome,' . $setor->id,
            'descricao' => 'nullable|string|max:500',
            'ativo' => 'boolean',
        ]);

        $setor->update([
            'nome' => $validated['nome'],
            'descricao' => $validated['descricao'] ?? $setor->descricao,
            'ativo' => $validated['ativo'] ?? $setor->ativo,
        ]);

        return response()->json($setor);
    }

    public function destroy($id)
    {
        $setor = Setor::findOrFail($id);
        $setor->delete();
        return response()->json(['message' => 'Setor excluído com sucesso.']);
    }

    /**
     * Lista todos os setores ativos (para select)
     */
    public function listar()
    {
        $setores = Setor::where('ativo', true)->orderBy('nome')->get(['id', 'nome']);
        return response()->json($setores);
    }
}
