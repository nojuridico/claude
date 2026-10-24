<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Services\Ia\IaCatalogo;
use App\Services\Ia\PacoteCreditoService;
use App\Services\PermissaoService;
use Illuminate\Http\Request;

/**
 * Pacote avulso de creditos de IA, comprado quando a cota do plano acaba.
 * Comprar e decisao financeira da empresa: so o responsavel (owner) pode.
 */
class PacoteCreditoController extends Controller
{
    public function index(): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'pacotes' => IaCatalogo::pacotes(),
            // Front usa isso pra decidir se mostra o CTA de comprar, sem
            // precisar tentar comprar so pra descobrir que esta desligado.
            'venda_ativa' => IaCatalogo::vendaDePacoteAtiva(),
        ]);
    }

    public function comprar(Request $request, string $chave): \Illuminate\Http\JsonResponse
    {
        if (!IaCatalogo::vendaDePacoteAtiva()) {
            // Recusa ANTES de qualquer contato com o Stripe -- ver o
            // comentario em config/ia.php sobre por que a venda esta
            // desativada por padrao.
            return response()->json([
                'message' => 'A compra de pacotes de créditos está temporariamente indisponível.',
                'codigo' => 'venda_de_pacote_desativada',
            ], 503);
        }

        $empresaId = (int) $request->attributes->get('empresa_id');
        $vinculo = PermissaoService::vinculoAtivo($request->user(), $empresaId);

        if (!$vinculo || !$vinculo->is_owner) {
            return response()->json([
                'message' => 'Apenas o responsável pela empresa pode comprar pacotes de créditos.',
            ], 403);
        }

        if (IaCatalogo::pacote($chave) === null) {
            return response()->json(['message' => 'Pacote de créditos inexistente.'], 404);
        }

        $intencao = PacoteCreditoService::criarIntencao($empresaId, $chave, $request->user()->email);

        return response()->json([
            'client_secret' => $intencao['client_secret'],
            'payment_intent_id' => $intencao['payment_intent_id'],
        ]);
    }
}
