<?php

namespace App\Http\Controllers\Empresa\Societario;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Models\Societario\Sociedade;
use App\Services\Societario\OrganogramaService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * O organograma societario da empresa (secao 10): quem participa de quem, numa
 * data, com a participacao indireta ja calculada no servidor.
 *
 * Leitura pura -- nada aqui grava. O trabalho todo vive no
 * `OrganogramaService`; o controller so traduz a query string e o escopo por
 * empresa.
 */
class OrganogramaController extends Controller
{
    use AutorizaAcaoDaEmpresa;

    /**
     * `?data=AAAA-MM-DD` (padrao hoje) e `?raiz=<sociedade_id>` (opcional).
     *
     * Os dois sao query string, entao o `whereNumber` das rotas do modulo nao
     * alcanca `raiz`: a validacao aqui e que impede um `raiz=abc` de virar
     * `(int) 0` silenciosamente. Raiz de outra empresa devolve 404, nunca 403 --
     * confirmar que o id existe ja seria vazar a existencia dela.
     */
    public function index(Request $request): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $dados = $request->validate([
            'data' => ['nullable', 'date_format:Y-m-d'],
            'raiz' => ['nullable', 'integer'],
        ]);

        $empresaId = (int) $request->attributes->get('empresa_id');
        $data = isset($dados['data'])
            ? Carbon::createFromFormat('Y-m-d', $dados['data'])->startOfDay()
            : Carbon::today();
        $raiz = isset($dados['raiz']) ? (int) $dados['raiz'] : null;

        if ($raiz !== null && !Sociedade::where('empresa_id', $empresaId)->where('id', $raiz)->exists()) {
            return response()->json(['message' => 'Sociedade não encontrada.'], 404);
        }

        return response()->json(OrganogramaService::montar($empresaId, $data, $raiz));
    }
}
