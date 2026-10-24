<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Grupo;
use Illuminate\Http\Request;

class GrupoController extends Controller
{
    public function index(Request $request)
    {
        $query = Grupo::with('habilidades');

        if ($request->filled('search')) {
            $query->where('nome', 'like', "%{$request->search}%");
        }

        if ($request->filled('ativo')) {
            $query->where('ativo', $request->boolean('ativo'));
        }

        $grupos = $query->orderBy('nome')->paginate(15);

        return response()->json($grupos);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nome' => 'required|string|max:255|unique:grupos,nome',
            'ativo' => 'boolean',
            'habilidade_ids' => 'nullable|array',
            'habilidade_ids.*' => 'exists:habilidades,id',
        ]);

        $grupo = Grupo::create([
            'nome' => $validated['nome'],
            'ativo' => $validated['ativo'] ?? true,
        ]);

        if (!empty($validated['habilidade_ids'])) {
            $grupo->habilidades()->sync($validated['habilidade_ids']);
        }

        return response()->json($grupo->load('habilidades'), 201);
    }

    public function show(Grupo $grupo)
    {
        return response()->json($grupo->load('habilidades'));
    }

    public function update(Request $request, Grupo $grupo)
    {
        $validated = $request->validate([
            'nome' => 'required|string|max:255|unique:grupos,nome,' . $grupo->id,
            'ativo' => 'boolean',
            'habilidade_ids' => 'nullable|array',
            'habilidade_ids.*' => 'exists:habilidades,id',
        ]);

        $grupo->update([
            'nome' => $validated['nome'],
            'ativo' => $validated['ativo'] ?? $grupo->ativo,
        ]);

        if (array_key_exists('habilidade_ids', $validated)) {
            $grupo->habilidades()->sync($validated['habilidade_ids'] ?? []);
        }

        return response()->json($grupo->load('habilidades'));
    }

    public function destroy(Grupo $grupo)
    {
        // Verificar se existem usuários vinculados
        $usersCount = $grupo->userEmpresas()->count();
        if ($usersCount > 0) {
            return response()->json([
                'message' => "Não é possível excluir. {$usersCount} usuário(s) vinculado(s) a este grupo."
            ], 422);
        }

        $grupo->habilidades()->detach();
        $grupo->delete();

        return response()->json(['message' => 'Grupo excluído com sucesso.']);
    }
}
