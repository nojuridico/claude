<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Assinatura;
use App\Models\Plano;
use Illuminate\Http\Request;

class AssinaturaController extends Controller
{
    public function index(Request $request)
    {
        $query = Assinatura::with(['plano', 'empresa']);

        if ($request->filled('empresa_id')) {
            $query->where('empresa_id', $request->empresa_id);
        }

        if ($request->filled('plano_id')) {
            $query->where('plano_id', $request->plano_id);
        }

        if ($request->filled('ativo')) {
            $query->where('ativo', $request->boolean('ativo'));
        }

        $assinaturas = $query->orderBy('created_at', 'desc')->paginate(15);

        return response()->json($assinaturas);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'plano_id' => 'required|exists:planos,id',
            'empresa_id' => 'required|exists:empresas,id',
            'data_inicio' => 'required|date',
            'data_fim' => 'required|date|after_or_equal:data_inicio',
            'ativo' => 'boolean',
            'valor_plano' => 'nullable|numeric|min:0',
        ]);

        // Se valor_plano não foi informado, pegar do plano
        if (empty($validated['valor_plano'])) {
            $plano = Plano::find($validated['plano_id']);
            $validated['valor_plano'] = $plano->valor;
        }

        $validated['ativo'] = $validated['ativo'] ?? true;

        $assinatura = Assinatura::create($validated);

        return response()->json($assinatura->load(['plano', 'empresa']), 201);
    }

    public function show(Assinatura $assinatura)
    {
        return response()->json($assinatura->load(['plano', 'empresa', 'pagamentos']));
    }

    public function update(Request $request, Assinatura $assinatura)
    {
        $validated = $request->validate([
            'plano_id' => 'required|exists:planos,id',
            'empresa_id' => 'required|exists:empresas,id',
            'data_inicio' => 'required|date',
            'data_fim' => 'required|date|after_or_equal:data_inicio',
            'ativo' => 'boolean',
            'valor_plano' => 'required|numeric|min:0',
        ]);

        $assinatura->update($validated);

        return response()->json($assinatura->load(['plano', 'empresa']));
    }

    public function destroy(Assinatura $assinatura)
    {
        $assinatura->delete();

        return response()->json(['message' => 'Assinatura excluída com sucesso.']);
    }
}
