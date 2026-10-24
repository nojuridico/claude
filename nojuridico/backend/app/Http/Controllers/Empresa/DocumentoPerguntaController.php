<?php

namespace App\Http\Controllers\Empresa;

use App\Exceptions\CreditosIaEsgotadosException;
use App\Http\Controllers\Controller;
use App\Models\Documento;
use App\Models\DocumentoTexto;
use App\Services\Documentos\PerguntarDocumentoService;
use App\Services\Documentos\TextoDocumentoService;
use App\Services\PermissaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Camada 1 da IA que le e busca dentro dos documentos (spec
 * `2026-09-22-ia-busca-em-documentos.md`): "perguntar a UM documento" --
 * separado de `DocumentoController` (que ja tem milhares de linhas) de
 * proposito, pra esta fatia caber inteira em um arquivo so.
 *
 * As DUAS rotas seguem o mesmo caminho de sempre para chegar no documento:
 * `Documento::where('empresa_id', $empresaId)->find($id)`, com o global
 * scope `PastaSigilosaScope` (que le o usuario autenticado da request) já
 * aplicado -- quem nao pode ver o documento recebe 404, igual a qualquer
 * outra rota de documento (`DocumentoController::show`, por exemplo). Nunca
 * ha "acesso liberado so pra perguntar": e o MESMO documento, a MESMA regra.
 */
class DocumentoPerguntaController extends Controller
{
    private function empresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }

    /**
     * Estado do texto do documento, para o painel decidir o que mostrar
     * ANTES do usuario perguntar qualquer coisa (sem botao morto quando o
     * texto ainda esta processando, sem custo de IA so pra checar isso).
     *
     * GET empresa/documentos/{id}/texto-status
     */
    public function status(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->empresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.visualizar')) {
            return response()->json(['message' => 'Sem permissão para visualizar documentos.'], 403);
        }

        $documento = Documento::where('empresa_id', $empresaId)->find($id);
        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado.'], 404);
        }

        $registro = DocumentoTexto::where('documento_id', $documento->id)->first();

        return response()->json([
            // Documento sem linha em `documento_textos` ainda (nunca passou
            // pelo comando de extracao) e equivalente a `pendente` do ponto
            // de vista de quem pergunta: nao ha texto pronto ainda.
            'status' => $registro->status ?? DocumentoTexto::STATUS_PENDENTE,
            'motivo' => $registro?->erro,
            'paginas' => $registro?->paginas,
            'tokens_estimados' => $registro?->tokens_estimados,
        ]);
    }

    /**
     * POST empresa/documentos/{id}/perguntar
     *
     * Payload: `{ pergunta: string, historico?: [{papel: 'usuario'|'assistente', texto: string}] }`.
     * Resposta: `{ resposta: string, citacoes: [{trecho, pagina, verificada}], consta: 'sim'|'nao'|'parcial'|null }`.
     */
    public function perguntar(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->empresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.visualizar')) {
            return response()->json(['message' => 'Sem permissão para visualizar documentos.'], 403);
        }

        $dados = $request->validate([
            'pergunta' => 'required|string|max:2000',
            'historico' => 'nullable|array',
            'historico.*.papel' => 'required|string|in:usuario,assistente',
            'historico.*.texto' => 'required|string',
        ]);

        // `find()` (nao `findOrFail`): documento de outra empresa OU
        // escondido pelo `PastaSigilosaScope` para este usuario nao pode se
        // distinguir de "nao existe" -- os dois casos precisam do MESMO 404,
        // senao a resposta do endpoint vira um jeito de descobrir que um id
        // sigiloso existe.
        $documento = Documento::where('empresa_id', $empresaId)->find($id);
        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado.'], 404);
        }

        $textoDocumento = (new TextoDocumentoService())->pronto($documento);

        if (!$textoDocumento) {
            $registro = DocumentoTexto::where('documento_id', $documento->id)->first();
            $status = $registro->status ?? DocumentoTexto::STATUS_PENDENTE;

            // 409: o pedido e legitimo (documento existe, usuario pode ve-lo),
            // mas o estado ATUAL do texto nao permite atende-lo agora -- nunca
            // chama a IA, nunca debita credito. A mensagem diz a verdade sobre
            // POR QUE, nao um "tente novamente" generico.
            $mensagem = match ($status) {
                DocumentoTexto::STATUS_SEM_TEXTO => $registro->erro ?? 'Não foi possível extrair texto deste documento.',
                DocumentoTexto::STATUS_FALHOU => 'A extração de texto deste documento falhou. Tente novamente mais tarde ou contate o suporte.',
                default => 'O texto deste documento ainda está sendo processado. Isso acontece automaticamente a cada poucos minutos -- tente novamente em breve.',
            };

            return response()->json([
                'message' => $mensagem,
                'codigo' => 'texto_nao_disponivel',
                'status_texto' => $status,
            ], 409);
        }

        $historicoLimitado = PerguntarDocumentoService::limitarHistorico($dados['historico'] ?? []);

        $tokensEstimados = PerguntarDocumentoService::estimarTokensEntrada($textoDocumento, $historicoLimitado, $dados['pergunta']);

        if ($tokensEstimados > PerguntarDocumentoService::TETO_TOKENS_ENTRADA) {
            return response()->json([
                'message' => 'Este documento (mais o histórico da conversa) é grande demais para a IA ler de uma vez. Tente uma pergunta mais específica ou comece uma nova conversa.',
                'codigo' => 'documento_grande_demais',
            ], 422);
        }

        try {
            $resultado = (new PerguntarDocumentoService())->responder(
                $documento,
                $textoDocumento,
                $dados['pergunta'],
                $historicoLimitado,
                $request->user()
            );
        } catch (CreditosIaEsgotadosException|\App\Exceptions\ProvedorIaLimiteException $e) {
            // Sem saldo/plano sem IA: deixa subir para o handler global
            // (`bootstrap/app.php`), que devolve 402 no MESMO formato usado
            // por todo o resto do sistema (`avisarErroIa` no front sabe ler).
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Erro ao perguntar a um documento com IA', [
                'documento_id' => $documento->id,
                'empresa_id' => $empresaId,
                'erro' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Não foi possível obter uma resposta da IA agora. Tente novamente.',
                'codigo' => 'falha_ia',
            ], 502);
        }

        return response()->json($resultado);
    }
}
