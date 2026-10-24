<?php

namespace App\Http\Controllers\Empresa\Societario;

use App\Exceptions\Societario\GeracaoIaException;
use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Empresa\Societario\Concerns\AtoDaEmpresa;
use App\Http\Requests\Empresa\Societario\GeracaoIaRequest;
use App\Models\Societario\AtoGeracaoIa;
use App\Services\Societario\GeracaoDocumentoIaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A geração de alteração/ata contratual com IA (C1, §12, §13).
 *
 * Toda escrita de verdade (o ato, as `AlteracaoSocietaria`, a minuta) só
 * acontece em `aprovar` -- e só depois de um humano ter visto a proposta.
 * `store` e `regenerar` nunca mudam a posição societária; eles só produzem
 * uma proposta gravada para revisão (§22). Gate `societario.gerar_documentos`
 * em tudo que gera ou aprova; `societario.visualizar` só para reler.
 */
class GeracaoIaController extends Controller
{
    use AtoDaEmpresa;
    use AutorizaAcaoDaEmpresa;

    public function __construct(private readonly GeracaoDocumentoIaService $servico)
    {
    }

    /** POST societario/sociedades/{sociedade}/geracoes */
    public function store(Request $request, int $sociedadeId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.gerar_documentos')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade($request, $sociedadeId);
        if (!$sociedade) {
            return $this->naoEncontrado('Sociedade não encontrada.');
        }

        $tipoDocumento = (string) $request->input('tipo_documento');

        $dados = $request->validate(
            [
                ...GeracaoIaRequest::regrasCriacao(),
                ...GeracaoIaRequest::regrasDeliberacao($tipoDocumento),
            ],
            GeracaoIaRequest::mensagens(),
            // Os rotulos do catalogo nomeiam os campos na mensagem ("Data da
            // deliberacao"), em vez da chave crua do JSON ("deliberacao.data
            // deliberacao") -- o mesmo nome que a tela mostra no campo.
            GeracaoIaRequest::atributosDeliberacao($tipoDocumento),
        );

        try {
            $geracao = $this->servico->propor(
                $sociedade,
                $dados['tipo_documento'],
                $dados['instrucao'],
                $dados['deliberacao'] ?? [],
                $request->user(),
            );
        } catch (GeracaoIaException $e) {
            return $this->erroDeGeracao($e);
        }

        return response()->json([
            'message' => 'Proposta gerada. Revise antes de aprovar.',
            'geracao' => $this->resumo($geracao),
        ], 201);
    }

    /** GET societario/geracoes/{geracao} */
    public function show(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $geracao = $this->acharGeracao($request, $id);
        if (!$geracao) {
            return $this->geracaoNaoEncontrada();
        }

        return response()->json(['geracao' => $this->resumo($geracao)]);
    }

    /** POST societario/geracoes/{geracao}/aprovar */
    public function aprovar(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.gerar_documentos')) {
            return $erro;
        }

        $geracao = $this->acharGeracao($request, $id);
        if (!$geracao) {
            return $this->geracaoNaoEncontrada();
        }

        // Os dois pontos de entrada de "Nova Alteração com IA" (C1): sem
        // `ato_id`, aprovar cria um ato novo (entrada pela ficha da
        // sociedade); com `ato_id`, usa o ato em rascunho informado (entrada
        // de dentro do próprio ato). `acharAto` já escopa por empresa -- id
        // de outra empresa é 404 antes mesmo de chegar no serviço.
        $atoExistente = null;
        if ($request->filled('ato_id')) {
            $atoExistente = $this->acharAto($request, (int) $request->input('ato_id'));
            if (!$atoExistente) {
                return $this->atoNaoEncontrado();
            }
        }

        try {
            $ato = $this->servico->aprovar($geracao, $request->user(), $atoExistente);
        } catch (GeracaoIaException $e) {
            return $this->erroDeGeracao($e);
        }

        return response()->json([
            'message' => $atoExistente ? 'Geração aprovada e aplicada ao ato.' : 'Geração aprovada! Ato criado em rascunho.',
            'ato_id' => $ato->id,
            'geracao' => $this->resumo($geracao->refresh()),
        ]);
    }

    /** POST societario/geracoes/{geracao}/regenerar */
    public function regenerar(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.gerar_documentos')) {
            return $erro;
        }

        $anterior = $this->acharGeracao($request, $id);
        if (!$anterior) {
            return $this->geracaoNaoEncontrada();
        }

        $dados = $request->validate([
            'instrucao' => ['required', 'string', 'max:5000'],
            'deliberacao' => ['nullable', 'array'],
        ], [
            'instrucao.required' => 'Informe a instrução ajustada para regenerar.',
        ]);

        // A deliberacao so e revalidada contra o catalogo quando o cliente
        // manda uma nova -- omitida, a regeneracao reaproveita a da geracao
        // anterior (ela ja passou pela mesma regra quando foi criada).
        if (array_key_exists('deliberacao', $dados) && $dados['deliberacao'] !== null) {
            $dados = array_merge($dados, $request->validate(
                GeracaoIaRequest::regrasDeliberacao($anterior->tipo_documento),
                GeracaoIaRequest::mensagens(),
                GeracaoIaRequest::atributosDeliberacao($anterior->tipo_documento),
            ));
        }

        try {
            $nova = $this->servico->regenerar(
                $anterior,
                $dados['instrucao'],
                $dados['deliberacao'] ?? null,
                $request->user(),
            );
        } catch (GeracaoIaException $e) {
            return $this->erroDeGeracao($e);
        }

        return response()->json([
            'message' => 'Nova geração criada a partir da anterior.',
            'geracao' => $this->resumo($nova),
        ], 201);
    }

    // ----------------------------------------------------------- barreiras

    private function acharGeracao(Request $request, int $id): ?AtoGeracaoIa
    {
        return AtoGeracaoIa::where('empresa_id', $this->getEmpresaId($request))
            ->where('id', $id)
            ->first();
    }

    private function geracaoNaoEncontrada(): JsonResponse
    {
        return $this->naoEncontrado('Geração não encontrada.');
    }

    private function erroDeGeracao(GeracaoIaException $e): JsonResponse
    {
        return response()->json([
            'message' => $e->getMessage(),
            'codigo' => $e->codigo,
            ...$e->extra,
        ], 422);
    }

    // ------------------------------------------------------------- formato

    private function resumo(AtoGeracaoIa $geracao): array
    {
        return [
            'id' => $geracao->id,
            'sociedade_id' => $geracao->sociedade_id,
            'ato_id' => $geracao->ato_id,
            'versao_base_id' => $geracao->versao_base_id,
            'acao' => $geracao->acao,
            'tipo_documento' => $geracao->tipo_documento,
            'instrucao' => $geracao->instrucao,
            'deliberacao' => $geracao->deliberacao,
            'status' => $geracao->status,
            'modelo' => $geracao->modelo,
            'base_documental' => $geracao->base_documental,
            'resposta_crua' => $geracao->resposta_crua,
            'alteracoes' => $geracao->alteracoes,
            'minuta_html' => $geracao->minuta_html,
            'pendencias' => $geracao->pendencias,
            'erros' => $geracao->erros,
            'ia_consumo_id' => $geracao->ia_consumo_id,
            'gerada_por' => $geracao->gerada_por,
            'aprovada_em' => $geracao->aprovada_em?->toISOString(),
            'aprovada_por' => $geracao->aprovada_por,
            'regenerada_de_id' => $geracao->regenerada_de_id,
            'criado_em' => $geracao->created_at?->toISOString(),
        ];
    }
}
