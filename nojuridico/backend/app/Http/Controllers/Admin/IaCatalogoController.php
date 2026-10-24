<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Ia\IaCatalogo;
use App\Services\Ia\PacoteEmUsoException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Catalogo de creditos de IA (preco por acao + pacotes avulsos), editavel
 * pelo Admin sem deploy (R6). A cota mensal por plano continua em
 * Admin\PlanoController — este endpoint nao mexe nela.
 */
class IaCatalogoController extends Controller
{
    /**
     * Rotulo legivel de cada acao, so pra exibicao nesta tela — o mesmo
     * catalogo de textos de Empresa\IaConsumoController::ROTULOS. Duplicado
     * de proposito: sao telas diferentes (uma edita preco, a outra so exibe
     * consumo) e nao vale a pena acoplar as duas por causa de texto.
     */
    private const ROTULOS = [
        'gerar_modelo' => 'Gerar modelo/documento',
        'analisar_arquivo' => 'Analisar arquivo (certidão/documento)',
        'avaliar' => 'Avaliar',
        'sugerir_obrigacoes' => 'Sugerir obrigações',
        'analisar_metadados' => 'Analisar metadados',
        'sugerir_clausula' => 'Sugerir cláusula',
        'melhorar' => 'Melhorar texto',
        'sugerir_funcao_partes' => 'Sugerir função das partes',
        'chat' => 'Chat com o assistente',
        'chat_com_ferramentas' => 'Chat com o assistente (consultando dados da plataforma)',
    ];

    public function show(): JsonResponse
    {
        return response()->json($this->comRotulos(IaCatalogo::estadoAdmin()));
    }

    public function update(Request $request): JsonResponse
    {
        $acoesConhecidas = array_keys(config('ia.creditos_por_acao', []));

        $validated = $request->validate([
            'creditos_por_acao' => 'required|array',
            'creditos_por_acao.*' => 'required|integer|min:0|max:100',
            // Nao pode ser 0 (ver config/ia.php): e o custo cobrado de
            // qualquer acao SEM entrada em creditos_por_acao — 0 aqui e uso
            // ilimitado e gratuito de IA pra qualquer acao nao catalogada.
            'credito_padrao' => 'required|integer|min:1|max:100',
            'pacotes' => 'required|array|min:1|max:20',
            'pacotes.*.nome' => 'required|string|max:50',
            'pacotes.*.creditos' => 'required|integer|min:1|max:10000',
            'pacotes.*.preco_centavos' => 'required|integer|min:100|max:10000000',
        ]);

        // `IaCatalogo::salvar()` recalcula o override do zero a partir deste
        // payload (por design): uma acao AUSENTE aqui teria seu override
        // apagado em silencio e voltaria pro default de config/ia.php sem
        // erro nenhum. Por isso o conjunto recebido precisa bater EXATAMENTE
        // com o conhecido — nem faltando, nem sobrando —, nao so "as que
        // vierem sao validas".
        $acoesRecebidas = array_keys($validated['creditos_por_acao']);
        $faltando = array_diff($acoesConhecidas, $acoesRecebidas);
        $desconhecidas = array_diff($acoesRecebidas, $acoesConhecidas);
        if ($faltando || $desconhecidas) {
            $partes = [];
            if ($faltando) {
                $partes[] = 'faltando: ' . implode(', ', $faltando);
            }
            if ($desconhecidas) {
                $partes[] = 'desconhecida(s): ' . implode(', ', $desconhecidas);
            }

            return response()->json([
                'message' => 'creditos_por_acao precisa conter exatamente as ações conhecidas (' . implode('; ', $partes) . ').',
            ], 422);
        }

        foreach (array_keys($validated['pacotes']) as $chave) {
            if (!preg_match('/^[a-z0-9_]{1,20}$/', $chave)) {
                return response()->json([
                    'message' => "Chave de pacote inválida: \"{$chave}\". Use apenas letras minúsculas, números e underscore, até 20 caracteres.",
                ], 422);
            }
        }

        try {
            $estado = IaCatalogo::salvar(
                $validated['creditos_por_acao'],
                $validated['credito_padrao'],
                $validated['pacotes']
            );
        } catch (PacoteEmUsoException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->comRotulos($estado));
    }

    private function comRotulos(array $estado): array
    {
        $estado['acoes'] = array_map(
            fn (array $linha) => $linha + ['rotulo' => self::ROTULOS[$linha['acao']] ?? $linha['acao']],
            $estado['acoes']
        );

        return $estado;
    }
}
