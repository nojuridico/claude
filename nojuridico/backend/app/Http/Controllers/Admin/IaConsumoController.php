<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Consumo de IA por empresa, visao Admin — a mesma consulta do levantamento
 * de staging/producao (T3, passo 7) exposta como endpoint, com tokens e
 * custo em centavos: dado de margem que a empresa nunca ve (ver
 * Empresa\IaConsumoController, que fala so em creditos).
 *
 * Sem filtro de ciclo de proposito: e o extrato completo por empresa, a
 * mesma base que embasa a decisao de cota por plano.
 *
 * Compra de pacote (`acao = 'compra_pacote'`) fica de fora de toda agregacao
 * aqui: nao e chamada de IA, nao consome tokens do provedor, e o valor que
 * grava em `custo_centavos` e o preco pago pelo cliente (ver
 * IaCreditoService::lancarCredito), nao custo de provedor — somar misturaria
 * receita com custo na mesma coluna. Ver Empresa\IaConsumoController, que
 * exclui a mesma acao do lado da empresa.
 */
class IaConsumoController extends Controller
{
    public function index(): JsonResponse
    {
        $linhas = DB::table('ia_consumos as c')
            ->join('empresas as e', 'e.id', '=', 'c.empresa_id')
            ->where('c.acao', '!=', 'compra_pacote')
            ->selectRaw(
                'e.id as empresa_id, e.razao_social as empresa, ' .
                'COUNT(*) as chamadas, ' .
                'SUM(c.creditos) as creditos, ' .
                'SUM(c.tokens_entrada + c.tokens_saida) as tokens, ' .
                'SUM(c.custo_centavos) as custo_centavos, ' .
                "SUM(c.medicao = 'estimada') as estimadas"
            )
            ->groupBy('c.empresa_id', 'e.id', 'e.razao_social')
            ->orderByDesc('creditos')
            ->get()
            ->map(fn ($linha) => [
                'empresa_id' => (int) $linha->empresa_id,
                'empresa' => $linha->empresa,
                'chamadas' => (int) $linha->chamadas,
                'creditos' => (int) $linha->creditos,
                'tokens' => (int) $linha->tokens,
                'custo_centavos' => (int) $linha->custo_centavos,
                'estimadas' => (int) $linha->estimadas,
            ])
            ->values();

        return response()->json($linhas);
    }
}
