<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Pagamento;
use Illuminate\Http\Request;

class PagamentoController extends Controller
{
    public function index(Request $request)
    {
        $query = Pagamento::with(['assinatura.empresa', 'plano']);

        if ($request->filled('assinatura_id')) {
            $query->where('assinatura_id', $request->assinatura_id);
        }

        if ($request->filled('forma_pagamento')) {
            $query->where('forma_pagamento', $request->forma_pagamento);
        }

        if ($request->filled('data_inicio') && $request->filled('data_fim')) {
            $query->whereBetween('data_pagamento', [$request->data_inicio, $request->data_fim]);
        }

        $pagamentos = $query->orderBy('created_at', 'desc')->paginate(15);

        return response()->json($pagamentos);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'assinatura_id' => 'required|exists:assinaturas,id',
            'plano_id' => 'nullable|exists:planos,id',
            'forma_pagamento' => 'required|in:pix,boleto,cartao_credito,cartao_debito,transferencia,dinheiro',
            'valor' => 'nullable|numeric|min:0',
            'desconto' => 'nullable|numeric|min:0',
            'valor_pago' => 'required|numeric|min:0',
            'data_pagamento' => 'nullable|date',
            'observacao' => 'nullable|string|max:500',
        ]);

        // Se plano_id não foi informado, pegar da assinatura
        if (empty($validated['plano_id'])) {
            $assinatura = \App\Models\Assinatura::find($validated['assinatura_id']);
            $validated['plano_id'] = $assinatura->plano_id;
            if (empty($validated['valor'])) {
                $validated['valor'] = $assinatura->valor_plano;
            }
        }

        $validated['desconto'] = $validated['desconto'] ?? 0;
        $validated['valor'] = $validated['valor'] ?? $validated['valor_pago'];

        $pagamento = Pagamento::create($validated);

        return response()->json($pagamento->load(['assinatura.empresa', 'plano']), 201);
    }

    public function show(Pagamento $pagamento)
    {
        return response()->json($pagamento->load(['assinatura.empresa', 'plano']));
    }

    public function update(Request $request, Pagamento $pagamento)
    {
        $validated = $request->validate([
            'assinatura_id' => 'required|exists:assinaturas,id',
            'plano_id' => 'required|exists:planos,id',
            'forma_pagamento' => 'required|in:pix,boleto,cartao_credito,cartao_debito,transferencia',
            'valor' => 'required|numeric|min:0',
            'desconto' => 'nullable|numeric|min:0',
            'valor_pago' => 'required|numeric|min:0',
            'data_pagamento' => 'nullable|date',
        ]);

        $pagamento->update($validated);

        return response()->json($pagamento->load(['assinatura.empresa', 'plano']));
    }

    public function destroy(Pagamento $pagamento)
    {
        $pagamento->delete();

        return response()->json(['message' => 'Pagamento excluído com sucesso.']);
    }
}
