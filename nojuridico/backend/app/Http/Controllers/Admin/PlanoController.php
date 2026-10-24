<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Plano;
use App\Models\ItemPlano;
use Illuminate\Http\Request;

class PlanoController extends Controller
{
    public function index(Request $request)
    {
        $query = Plano::with('itens');

        if ($request->filled('search')) {
            $query->where('nome', 'like', "%{$request->search}%");
        }

        if ($request->filled('ativo')) {
            $query->where('ativo', $request->boolean('ativo'));
        }

        $planos = $query->orderBy('nome')->paginate(15);

        return response()->json($planos);
    }

    /**
     * Lista planos ativos (rota pública para site institucional)
     */
    public function indexPublico()
    {
        $planos = Plano::with('itens')
            ->where('ativo', true)
            ->where('visivel_landing_page', true)
            ->orderBy('valor')
            ->get()
            ->map(function ($plano) {
                return [
                    'id' => $plano->id,
                    'nome' => $plano->nome,
                    'descricao' => $plano->descricao,
                    'valor' => $plano->valor,
                    'duracao' => $plano->duracao,
                    'modulos' => $plano->modulos,
                    'limite_usuarios' => $plano->limite_usuarios,
                    'recursos' => $plano->itens->pluck('descricao')->toArray(),
                    'destaque' => false,
                ];
            });

        return response()->json($planos);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'valor' => 'required|numeric|min:0',
            'gratuito' => 'boolean',
            'duracao' => 'required|integer|min:1',
            'modulos' => 'nullable|array',
            'modulos.*' => 'string|in:' . implode(',', Plano::MODULOS_DISPONIVEIS),
            'limite_usuarios' => 'nullable|integer|min:1',
            'limite_envelopes_greensign' => 'nullable|integer|min:1',
            'creditos_ia_mensais' => 'nullable|integer|min:0',
            'valor_excedente_envelope' => 'nullable|numeric|min:0',
            'ativo' => 'boolean',
            'visivel_landing_page' => 'boolean',
            'itens' => 'array',
            'itens.*.descricao' => 'required|string|max:255',
        ]);

        $plano = Plano::create([
            'nome' => $validated['nome'],
            'valor' => $validated['valor'],
            'gratuito' => $validated['gratuito'] ?? false,
            'duracao' => $validated['duracao'],
            'modulos' => $validated['modulos'] ?? [],
            'limite_usuarios' => $validated['limite_usuarios'] ?? null,
            'limite_envelopes_greensign' => $validated['limite_envelopes_greensign'] ?? null,
            'creditos_ia_mensais' => $validated['creditos_ia_mensais'] ?? null,
            'valor_excedente_envelope' => $validated['valor_excedente_envelope'] ?? null,
            'ativo' => $validated['ativo'] ?? true,
            'visivel_landing_page' => $validated['visivel_landing_page'] ?? false,
        ]);

        if (!empty($validated['itens'])) {
            foreach ($validated['itens'] as $item) {
                $plano->itens()->create(['descricao' => $item['descricao']]);
            }
        }

        return response()->json($plano->load('itens'), 201);
    }

    public function show(Plano $plano)
    {
        return response()->json($plano->load('itens'));
    }

    public function update(Request $request, Plano $plano)
    {
        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'valor' => 'required|numeric|min:0',
            'gratuito' => 'boolean',
            'duracao' => 'required|integer|min:1',
            'modulos' => 'nullable|array',
            'modulos.*' => 'string|in:' . implode(',', Plano::MODULOS_DISPONIVEIS),
            'limite_usuarios' => 'nullable|integer|min:1',
            'limite_envelopes_greensign' => 'nullable|integer|min:1',
            'creditos_ia_mensais' => 'nullable|integer|min:0',
            'valor_excedente_envelope' => 'nullable|numeric|min:0',
            'ativo' => 'boolean',
            'visivel_landing_page' => 'boolean',
            'itens' => 'array',
            'itens.*.id' => 'nullable|integer',
            'itens.*.descricao' => 'required|string|max:255',
        ]);

        $plano->update([
            'nome' => $validated['nome'],
            'valor' => $validated['valor'],
            'gratuito' => $validated['gratuito'] ?? $plano->gratuito,
            'duracao' => $validated['duracao'],
            'modulos' => $validated['modulos'] ?? $plano->modulos,
            'limite_usuarios' => array_key_exists('limite_usuarios', $validated) ? $validated['limite_usuarios'] : $plano->limite_usuarios,
            'limite_envelopes_greensign' => array_key_exists('limite_envelopes_greensign', $validated) ? $validated['limite_envelopes_greensign'] : $plano->limite_envelopes_greensign,
            'creditos_ia_mensais' => array_key_exists('creditos_ia_mensais', $validated) ? $validated['creditos_ia_mensais'] : $plano->creditos_ia_mensais,
            'valor_excedente_envelope' => array_key_exists('valor_excedente_envelope', $validated) ? $validated['valor_excedente_envelope'] : $plano->valor_excedente_envelope,
            'ativo' => $validated['ativo'] ?? $plano->ativo,
            'visivel_landing_page' => $validated['visivel_landing_page'] ?? $plano->visivel_landing_page,
        ]);

        // Sync itens
        $existingIds = [];
        if (!empty($validated['itens'])) {
            foreach ($validated['itens'] as $itemData) {
                if (!empty($itemData['id'])) {
                    $item = ItemPlano::find($itemData['id']);
                    if ($item && $item->plano_id === $plano->id) {
                        $item->update(['descricao' => $itemData['descricao']]);
                        $existingIds[] = $item->id;
                    }
                } else {
                    $newItem = $plano->itens()->create(['descricao' => $itemData['descricao']]);
                    $existingIds[] = $newItem->id;
                }
            }
        }

        // Delete removed itens
        $plano->itens()->whereNotIn('id', $existingIds)->delete();

        return response()->json($plano->load('itens'));
    }

    public function destroy(Plano $plano)
    {
        // Verificar se há assinaturas vinculadas
        $assinaturasCount = \App\Models\Assinatura::where('plano_id', $plano->id)->count();
        if ($assinaturasCount > 0) {
            return response()->json([
                'message' => "Não é possível excluir este plano. Existem {$assinaturasCount} assinatura(s) vinculada(s)."
            ], 422);
        }

        // Verificar se há pagamentos vinculados
        $pagamentosCount = \App\Models\Pagamento::where('plano_id', $plano->id)->count();
        if ($pagamentosCount > 0) {
            return response()->json([
                'message' => "Não é possível excluir este plano. Existem {$pagamentosCount} pagamento(s) vinculado(s)."
            ], 422);
        }

        // Remove os itens do plano
        $plano->itens()->delete();
        $plano->delete();

        return response()->json(['message' => 'Plano excluído com sucesso.']);
    }
}
