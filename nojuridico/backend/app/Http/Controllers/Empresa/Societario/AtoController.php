<?php

namespace App\Http\Controllers\Empresa\Societario;

use App\Exceptions\Societario\ConferenciaException;
use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Empresa\Societario\Concerns\AtoDaEmpresa;
use App\Http\Requests\Empresa\Societario\AtoRequest;
use App\Models\Societario\AlteracaoSocietaria;
use App\Models\Societario\AtoConferencia;
use App\Models\Societario\AtoDocumento;
use App\Models\Societario\AtoEvento;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ObrigacaoEvento;
use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\Societario\VersaoSocietaria;
use App\Models\User;
use App\Services\Societario\AtoValidacaoService;
use App\Services\Societario\AtoWorkflowService;
use App\Services\Societario\ConferenciaRegistroService;
use App\Services\Societario\QuadroService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Atos societarios: cadastro, edicao descritiva e workflow.
 *
 * O ato e a unidade de mudanca da sociedade. Ele nasce em `rascunho` guardando
 * a versao vigente do momento (`versao_base_id`) -- e a foto do "antes" que a
 * validacao (T5) vai comparar com o "depois". Nenhuma rota daqui conclui um
 * ato: `concluido` e efeito da validacao do registro, nunca de um clique de
 * avancar.
 *
 * Toda query e escopada por `empresa_id`; id de outra empresa devolve 404.
 */
class AtoController extends Controller
{
    use AtoDaEmpresa;
    use AutorizaAcaoDaEmpresa;

    private const POR_PAGINA_PADRAO = 20;
    private const POR_PAGINA_MAXIMO = 100;

    public function __construct(private readonly ConferenciaRegistroService $conferenciaServico = new ConferenciaRegistroService())
    {
    }

    // ------------------------------------------------------------ listagem

    /**
     * Atos da sociedade, do mais recente para o mais antigo.
     *
     * A ordenacao e por `ordem` -- a sequencia do ato DENTRO da sociedade --,
     * nao por data: cadastrar o historico de uma empresa antiga produz datas
     * retroativas, e a 3a alteracao continua vindo depois da 2a.
     */
    public function index(Request $request, int $sociedadeId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade($request, $sociedadeId);
        if (!$sociedade) {
            return $this->naoEncontrado('Sociedade não encontrada.');
        }

        $query = $sociedade->atos()->with('criador:id,name');

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('tipo_ato')) {
            $query->where('tipo_ato', $request->query('tipo_ato'));
        }

        $porPagina = (int) $request->query('per_page', (string) self::POR_PAGINA_PADRAO);
        $porPagina = max(1, min($porPagina, self::POR_PAGINA_MAXIMO));

        $pagina = $query->orderByDesc('ordem')->orderByDesc('id')->paginate($porPagina);

        $contagens = $this->contagemDeDocumentos($pagina->pluck('id')->all());

        return response()->json($pagina->through(
            fn (AtoSocietario $ato) => $this->resumoDoAto($ato, $contagens[$ato->id] ?? null)
        ));
    }

    /**
     * Quantos documentos de cada papel cada ato da pagina tem, numa consulta.
     *
     * @param int[] $atoIds
     * @return array<int, array<string, int>>
     */
    private function contagemDeDocumentos(array $atoIds): array
    {
        if (empty($atoIds)) {
            return [];
        }

        $linhas = AtoDocumento::query()
            ->selectRaw('ato_id, papel, COUNT(*) as total')
            ->whereIn('ato_id', $atoIds)
            ->groupBy('ato_id', 'papel')
            ->get();

        $contagens = [];
        foreach ($linhas as $linha) {
            $contagens[(int) $linha->ato_id][$linha->papel] = (int) $linha->total;
        }

        return $contagens;
    }

    /** Zero em todo papel: a tela mostra a mesma estrutura com ou sem documento. */
    private function papeisZerados(): array
    {
        return array_fill_keys(AtoDocumento::PAPEIS, 0);
    }

    // -------------------------------------------------------------- CRUD

    /**
     * Cria o ato em `rascunho`, amarrado a versao vigente da sociedade.
     *
     * `versao_base_id` e null quando a sociedade ainda nao tem versao -- o caso
     * do ato de constituicao, que e justamente quem cria a V1.
     */
    public function store(Request $request, int $sociedadeId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade($request, $sociedadeId);
        if (!$sociedade) {
            return $this->naoEncontrado('Sociedade não encontrada.');
        }

        $dados = $request->validate(AtoRequest::regrasCriacao(), AtoRequest::mensagens());

        $ato = AtoSocietario::create([
            ...array_intersect_key($dados, array_flip(AtoRequest::CAMPOS_EDITAVEIS)),
            'tipo_ato' => $dados['tipo_ato'],
            'empresa_id' => $sociedade->empresa_id,
            'sociedade_id' => $sociedade->id,
            'status' => AtoSocietario::STATUS_RASCUNHO,
            'versao_base_id' => $sociedade->versaoVigente()?->id,
            'criado_por' => $request->user()?->id,
        ]);

        $ato->registrarEvento(
            AtoEvento::EVENTO_CRIADO,
            $request->user(),
            null,
            AtoSocietario::STATUS_RASCUNHO,
            "Ato {$ato->numero} criado.",
        );

        return response()->json([
            'message' => 'Ato criado com sucesso!',
            'ato' => $this->resumoDoAto($ato->load('criador:id,name')),
        ], 201);
    }

    /**
     * O ato inteiro: cabecalho, documentos por papel, trilha, versao base e as
     * alteracoes estruturadas.
     *
     * `alteracoes` traz o que o ato MUDA em forma de dados -- o mesmo item do
     * `GET atos/{id}/alteracoes`, com `aplicada_em` preenchido nas que a
     * validacao ja aplicou.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $ato = $this->acharAto($request, $id);
        if (!$ato) {
            return $this->atoNaoEncontrado();
        }

        $ato->load(['criador:id,name', 'validador:id,name', 'canceladoPor:id,name', 'versaoBase']);

        $documentos = $ato->documentos()
            ->with('uploader:id,name')
            ->orderByDesc('versao')
            ->orderByDesc('id')
            ->get();

        $eventos = $ato->eventos()
            ->with('user:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $contagem = [];
        $porPapel = [];
        foreach (AtoDocumento::PAPEIS as $papel) {
            $doPapel = $documentos->where('papel', $papel)->values();
            $versaoAtiva = $doPapel->max('versao');
            $contagem[$papel] = $doPapel->count();
            $porPapel[$papel] = $doPapel
                ->map(fn (AtoDocumento $d) => $this->resumoDoDocumento($d, $versaoAtiva ? (int) $versaoAtiva : null))
                ->all();
        }

        return response()->json([
            'ato' => [
                ...$this->resumoDoAto($ato, $contagem),
                'criador' => $this->resumoDoUsuario($ato->criador),
                'validador' => $this->resumoDoUsuario($ato->validador),
                'cancelado_por_usuario' => $this->resumoDoUsuario($ato->canceladoPor),
                // O que a tela pode oferecer agora, sem adivinhar a regra.
                'proximo_status' => AtoWorkflowService::proximoStatus($ato),
                'status_anterior' => AtoWorkflowService::statusAnterior($ato),
                'pode_cancelar' => !$ato->estaConcluido() && !$ato->estaCancelado(),
                'status_fluxo' => AtoSocietario::STATUS_FLUXO,
            ],
            'documentos' => $porPapel,
            'eventos' => $eventos->map(fn (AtoEvento $e) => [
                'id' => $e->id,
                'tipo_evento' => $e->tipo_evento,
                'de' => $e->de,
                'para' => $e->para,
                'descricao' => $e->descricao,
                'dados' => $e->dados,
                'criado_em' => $e->created_at?->toISOString(),
                'user' => $this->resumoDoUsuario($e->user),
            ])->all(),
            'versao_base' => $this->resumoDaVersao($ato->versaoBase),
            // Tarefa 5: as alteracoes estruturadas do ato.
            'alteracoes' => $ato->alteracoes()
                ->orderBy('id')
                ->get()
                ->map(fn (AlteracaoSocietaria $a) => [
                    'id' => $a->id,
                    'tipo' => $a->tipo,
                    'dados_antes' => $a->dados_antes,
                    'dados_depois' => $a->dados_depois,
                    'aplicada_em' => $a->aplicada_em?->toISOString(),
                    'origem' => $a->origem,
                ])->all(),
            // C3, criterio 12: a tela de validacao usa isto so para avisar --
            // a conferencia nunca bloqueia nem autoriza a validacao.
            'ultima_conferencia' => $this->resumoDaConferencia(
                $ato->conferencias()->with('usuario:id,name')->orderByDesc('id')->first()
            ),
        ]);
    }

    /**
     * Edicao descritiva: titulo, descricao, datas, orgao e protocolo.
     *
     * `tipo_ato` so muda enquanto o ato e `rascunho` -- depois disso ja existe
     * minuta escrita para aquele tipo, e trocar o tipo faria o documento e o
     * registro contarem historias diferentes.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $ato = $this->acharAto($request, $id);
        if (!$ato) {
            return $this->atoNaoEncontrado();
        }

        if ($erro = $this->barrarAtoEncerrado($ato)) {
            return $erro;
        }

        $dados = $request->validate(AtoRequest::regrasEdicao(), AtoRequest::mensagens());

        if (array_key_exists('tipo_ato', $dados) && $dados['tipo_ato'] !== $ato->tipo_ato) {
            if ($ato->status !== AtoSocietario::STATUS_RASCUNHO) {
                return $this->erro(
                    'tipo_ato_imutavel',
                    'O tipo do ato só pode ser alterado enquanto ele é rascunho.'
                );
            }

            $ato->tipo_ato = $dados['tipo_ato'];
        }

        // So o que veio no corpo: um PUT parcial nao apaga campo que o
        // formulario da vez nem mostrou.
        $ato->fill(array_intersect_key($dados, array_flip(AtoRequest::CAMPOS_EDITAVEIS)));
        $ato->save();

        return response()->json([
            'message' => 'Ato atualizado com sucesso!',
            'ato' => $this->resumoDoAto($ato->load('criador:id,name')),
        ]);
    }

    // ----------------------------------------------------------- workflow

    /**
     * Move o ato um passo no fluxo (para frente ou para tras).
     *
     * `aguardando_assinatura` e o unico destino com habilidade propria: quem
     * edita o ato prepara a minuta, mas declarar a minuta pronta para assinar e
     * decisao de quem aprova minutas.
     */
    public function transicao(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $ato = $this->acharAto($request, $id);
        if (!$ato) {
            return $this->atoNaoEncontrado();
        }

        $dados = $request->validate(AtoRequest::regrasTransicao(), AtoRequest::mensagens());

        if ($dados['para'] === AtoSocietario::STATUS_AGUARDANDO_ASSINATURA) {
            if ($erro = $this->negarSemPermissao($request, 'societario.aprovar_minutas')) {
                return $erro;
            }
        }

        try {
            $ato = AtoWorkflowService::transicionar(
                $ato,
                $dados['para'],
                $request->user(),
                $dados['motivo'] ?? null,
            );
        } catch (RuntimeException $e) {
            return $this->erroDoWorkflow($e);
        }

        return response()->json([
            'message' => 'Status do ato atualizado.',
            'ato' => $this->resumoDoAto($ato->load('criador:id,name')),
        ]);
    }

    /**
     * Valida o registro: aplica as alteracoes, promove a versao e conclui.
     *
     * E a UNICA acao que muda a posicao societaria oficial a partir de um ato
     * -- por isso tem habilidade propria (`societario.validar_registros`),
     * separada de `editar`. O trabalho todo esta no `AtoValidacaoService`, numa
     * transacao so: aqui ficam apenas o gate, o escopo e a traducao dos erros.
     *
     * Fatia C, C4, criterio 14: quando este ato e o que uma obrigacao
     * societaria aponta em `ato_id` (§17 -- vinculo feito ao gerar documentos
     * a partir da obrigacao), concluir o ato AQUI so OFERECE concluir a
     * obrigacao -- `obrigacao_vinculada.pode_concluir` na resposta. A
     * conclusao da obrigacao continua sendo acao explicita de um humano
     * (`POST obrigacoes/{id}/concluir`); esta rota nunca a conclui sozinha.
     * A trilha fica nos dois lados: o ato ja grava `EVENTO_VALIDADO` (acima),
     * e a obrigacao ganha `EVENTO_ATO_CONCLUIDO` aqui.
     */
    public function validar(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.validar_registros')) {
            return $erro;
        }

        $ato = $this->acharAto($request, $id);
        if (!$ato) {
            return $this->atoNaoEncontrado();
        }

        try {
            // `QuadroNaoFechaException` NAO e uma RuntimeException e passa
            // direto por este catch: ela carrega a soma e e renderizada pelo
            // handler central (bootstrap/app.php).
            $versao = AtoValidacaoService::validar($ato, $request->user());
        } catch (RuntimeException $e) {
            return $this->erroDaValidacao($ato, $e);
        }

        $sociedade = $ato->sociedade;
        $soma = $sociedade ? QuadroService::somaVigente($sociedade) : 0.0;

        return response()->json([
            'message' => $versao
                ? "Registro validado. A sociedade passa a vigorar na versão V{$versao->numero}."
                : 'Registro validado. O ato foi concluído sem criar versão nova.',
            'ato' => $this->resumoDoAto($ato->refresh()->load('criador:id,name')),
            'versao' => $this->resumoDaVersao($versao),
            'alteracoes_aplicadas' => $ato->alteracoes()
                ->whereNotNull('aplicada_em')
                ->orderBy('id')
                ->pluck('tipo')
                ->all(),
            'soma_percentual' => QuadroService::formatarSoma($soma),
            'quadro_fecha' => QuadroService::fechaEm100($soma),
            'obrigacao_vinculada' => $this->ofereceConcluirObrigacao($ato, $request->user()),
        ]);
    }

    /**
     * A obrigação que aponta este ato em `ato_id`, se houver -- e o registro,
     * do lado dela, de que o ato que a cumpre foi concluído. Só REGISTRA o
     * evento e devolve `pode_concluir`; nunca muda `status` da obrigação
     * (critério 14 -- a conclusão continua sendo ação explícita do humano em
     * `ObrigacaoController::concluir`).
     */
    private function ofereceConcluirObrigacao(AtoSocietario $ato, ?User $usuario): ?array
    {
        $obrigacao = ObrigacaoSocietaria::where('ato_id', $ato->id)->first();

        if (!$obrigacao) {
            return null;
        }

        if ($obrigacao->estaAberta()) {
            $obrigacao->registrarEvento(
                ObrigacaoEvento::EVENTO_ATO_CONCLUIDO,
                $usuario,
                "O ato {$ato->numero}, vinculado a esta obrigação, foi concluído. A obrigação pode ser concluída.",
                ['ato_id' => $ato->id, 'numero' => $ato->numero],
            );
        }

        return [
            'id' => $obrigacao->id,
            'titulo' => $obrigacao->titulo,
            'status' => $obrigacao->status,
            'pode_concluir' => $obrigacao->estaAberta(),
        ];
    }

    /**
     * Traduz os codigos do `AtoValidacaoService` em 422 com mensagem.
     *
     * `versao_base_desatualizada` sai com a versao vigente ATUAL no corpo: sem
     * ela a tela so pode dizer "desatualizado"; com ela consegue dizer "este
     * ato partia da V1, mas a sociedade ja esta na V2".
     */
    private function erroDaValidacao(AtoSocietario $ato, RuntimeException $e): JsonResponse
    {
        if ($e->getMessage() === 'versao_base_desatualizada') {
            return response()->json([
                'message' => 'Outro ato foi validado depois que este foi criado. '
                    . 'Revise as alterações sobre a versão vigente antes de validar.',
                'codigo' => 'versao_base_desatualizada',
                'versao_vigente' => $this->resumoDaVersao($ato->sociedade?->versaoVigente()),
            ], 422);
        }

        return match ($e->getMessage()) {
            'ato_nao_registrado' => $this->erro(
                'ato_nao_registrado',
                'Só um ato com status "registrado" pode ser validado.'
            ),
            'data_registro_ausente' => $this->erro(
                'data_registro_ausente',
                'Informe a data de registro antes de validar o ato.'
            ),
            'documento_registrado_ausente' => $this->erro(
                'documento_registrado_ausente',
                'Anexe o documento registrado antes de validar o ato.'
            ),
            'sociedade_inativa' => $this->erro(
                'sociedade_inativa',
                'A sociedade está inativa e não recebe validação de registros.'
            ),
            'versao_vigente_duplicada' => $this->erro(
                'versao_vigente_duplicada',
                'A sociedade ficaria com mais de uma versão vigente. Nada foi alterado.'
            ),
            'registro_encerrado' => $this->erro(
                'registro_encerrado',
                'Um registro do quadro já estava encerrado. Nada foi alterado.'
            ),
            'data_fim_anterior' => $this->erro(
                'data_fim_anterior',
                'A data de registro do ato é anterior ao início de um registro vigente do quadro.'
            ),
            default => throw $e,
        };
    }

    // --------------------------------------------------------- conferencia

    /**
     * Confere o documento registrado contra a minuta aprovada (C3, §14): a
     * IA aponta divergências de texto e de campos estruturados.
     *
     * Esta ação NUNCA muda status, versão ou posição societária -- ela só
     * grava o que a IA encontrou, para a tela de validação avisar (critério
     * 12). Gate `societario.editar`, o mesmo dos outros atos sobre o ato:
     * conferir não é mais sensível que anexar o documento que a torna
     * possível.
     */
    public function conferir(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $ato = $this->acharAto($request, $id);
        if (!$ato) {
            return $this->atoNaoEncontrado();
        }

        try {
            $conferencia = $this->conferenciaServico->conferir($ato, $request->user());
        } catch (ConferenciaException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'codigo' => $e->codigo,
                ...$e->extra,
            ], 422);
        }

        return response()->json([
            'message' => 'Conferência concluída. O resultado não altera o status nem a versão do ato -- é só um aviso para a validação.',
            'conferencia' => $this->resumoDaConferencia($conferencia),
        ], 201);
    }

    /** Cancela o ato com motivo obrigatorio (a trilha guarda quem, quando e por que). */
    /**
     * Exclui um ato que ainda nao mudou o quadro (Ajustes 09/26, slide 4:
     * "importante quase tudo poder ser excluido"). Ato CONCLUIDO fica: ele
     * gerou a versao do quadro e e o historico legal da sociedade -- apaga-lo
     * deixaria participacoes e cargos sem origem.
     *
     * Documentos, eventos, conferencias e alteracoes do ato vao junto (FKs em
     * cascata); obrigacoes societarias ligadas a ele ficam, sem o vinculo.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.excluir')) {
            return $erro;
        }

        $ato = $this->acharAto($request, $id);
        if (!$ato) {
            return $this->atoNaoEncontrado();
        }

        $jaMudouOQuadro = $ato->status === AtoSocietario::STATUS_CONCLUIDO
            || \App\Models\Societario\VersaoSocietaria::where('ato_id', $ato->id)->exists();
        if ($jaMudouOQuadro) {
            return $this->erro(
                'ato_concluido',
                'Este ato já foi concluído e alterou o quadro da sociedade — ele faz parte do histórico e não pode ser excluído.'
            );
        }

        \Illuminate\Support\Facades\DB::transaction(fn () => $ato->delete());

        return response()->json(['message' => 'Ato excluído.']);
    }

    public function cancelar(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $ato = $this->acharAto($request, $id);
        if (!$ato) {
            return $this->atoNaoEncontrado();
        }

        $dados = $request->validate(AtoRequest::regrasCancelamento(), AtoRequest::mensagens());

        try {
            $ato = AtoWorkflowService::cancelar($ato, $request->user(), $dados['motivo']);
        } catch (RuntimeException $e) {
            return $this->erroDoWorkflow($e);
        }

        return response()->json([
            'message' => 'Ato cancelado.',
            'ato' => $this->resumoDoAto($ato->load('criador:id,name')),
        ]);
    }

    /**
     * Traduz os codigos do `AtoWorkflowService` em 422 com mensagem.
     *
     * Os tres jeitos de nao poder mudar de estado saem com o MESMO codigo
     * publico (`transicao_invalida`) e mensagens diferentes: para o cliente e
     * sempre "essa transicao nao existe"; o que muda e o caminho certo.
     */
    private function erroDoWorkflow(RuntimeException $e): JsonResponse
    {
        return match ($e->getMessage()) {
            'transicao_invalida' => $this->erro(
                'transicao_invalida',
                'O ato só pode avançar para o próximo estado ou voltar para o anterior.'
            ),
            'transicao_concluido' => $this->erro(
                'transicao_invalida',
                'O ato é concluído pela validação do registro — use "Validar registro".'
            ),
            'transicao_cancelado' => $this->erro(
                'transicao_invalida',
                'Para cancelar o ato use a ação de cancelamento, que exige motivo.'
            ),
            'ato_encerrado' => $this->erro(
                'transicao_invalida',
                'Ato concluído ou cancelado não muda mais de estado.'
            ),
            'data_registro_ausente' => $this->erro(
                'data_registro_ausente',
                'Informe a data de registro antes de marcar o ato como registrado.'
            ),
            'documento_registrado_ausente' => $this->erro(
                'documento_registrado_ausente',
                'Anexe o documento registrado antes de marcar o ato como registrado.'
            ),
            'ato_concluido' => $this->erro(
                'ato_concluido',
                'Ato concluído não pode ser cancelado.'
            ),
            'ato_cancelado' => $this->erro(
                'ato_cancelado',
                'Este ato já está cancelado.'
            ),
            'motivo_obrigatorio' => $this->erro(
                'motivo_obrigatorio',
                'Explique o motivo do cancelamento.'
            ),
            default => throw $e,
        };
    }

    // ------------------------------------------------------------ formatos

    /** @param array<string, int>|null $contagemDeDocumentos */
    private function resumoDoAto(AtoSocietario $ato, ?array $contagemDeDocumentos = null): array
    {
        return [
            'id' => $ato->id,
            'sociedade_id' => $ato->sociedade_id,
            'numero' => $ato->numero,
            'ordem' => (int) $ato->ordem,
            'tipo_ato' => $ato->tipo_ato,
            'titulo' => $ato->titulo,
            'descricao' => $ato->descricao,
            'status' => $ato->status,
            'data_assinatura' => $ato->data_assinatura?->toDateString(),
            'data_registro' => $ato->data_registro?->toDateString(),
            'orgao_registro' => $ato->orgao_registro,
            'protocolo' => $ato->protocolo,
            'versao_base_id' => $ato->versao_base_id,
            'versao_resultante_id' => $ato->versao_resultante_id,
            'criado_por' => $ato->criado_por,
            'criado_por_nome' => $ato->criador?->name,
            'criado_em' => $ato->created_at?->toISOString(),
            'validado_por' => $ato->validado_por,
            'validado_em' => $ato->validado_em?->toISOString(),
            'cancelado_em' => $ato->cancelado_em?->toISOString(),
            'cancelado_por' => $ato->cancelado_por,
            'motivo_cancelamento' => $ato->motivo_cancelamento,
            'documentos_por_papel' => [...$this->papeisZerados(), ...($contagemDeDocumentos ?? [])],
        ];
    }

    private function resumoDoUsuario(mixed $usuario): ?array
    {
        if (!$usuario) {
            return null;
        }

        return ['id' => $usuario->id, 'nome' => $usuario->name];
    }

    private function resumoDaConferencia(?AtoConferencia $conferencia): ?array
    {
        if (!$conferencia) {
            return null;
        }

        return [
            'id' => $conferencia->id,
            'ato_id' => $conferencia->ato_id,
            'status' => $conferencia->status,
            'modelo' => $conferencia->modelo,
            'resumo' => $conferencia->resumo,
            'divergencias_texto' => $conferencia->divergencias_texto,
            'divergencias_estruturadas' => $conferencia->divergencias_estruturadas,
            // O que a IA apontou e a conferencia decidiu NAO tratar como
            // divergencia, com o motivo -- campo sem base e a diferenca
            // esperada entre minuta completa e documento de alteracao. Lista
            // separada de proposito: informa sem gritar (ver o achado N3).
            'diferencas_ignoradas' => $conferencia->diferencas_ignoradas,
            'tem_divergencia_estruturada' => $conferencia->temDivergenciaEstruturada(),
            'erros' => $conferencia->erros,
            // Rastreabilidade ate o consumo de IA (criterio 15), no mesmo
            // formato que a geracao usa (`GeracaoIaController::resumo`): o
            // dado sempre esteve gravado, faltava expor.
            'ia_consumo_id' => $conferencia->ia_consumo_id,
            'conferida_por' => $conferencia->conferida_por,
            'conferida_por_usuario' => $this->resumoDoUsuario($conferencia->usuario),
            'criado_em' => $conferencia->created_at?->toISOString(),
        ];
    }

    private function resumoDaVersao(?VersaoSocietaria $versao): ?array
    {
        if (!$versao) {
            return null;
        }

        return [
            'id' => $versao->id,
            'numero' => (int) $versao->numero,
            'rotulo' => $versao->rotulo,
            'situacao' => $versao->situacao,
            'vigente_desde' => $versao->vigente_desde?->toDateString(),
            'vigente_ate' => $versao->vigente_ate?->toDateString(),
            'ato_id' => $versao->ato_id,
        ];
    }
}
