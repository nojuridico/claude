<?php

namespace App\Http\Controllers\Empresa\Societario;

use App\Exceptions\Societario\GeracaoIaException;
use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Empresa\Societario\Concerns\ObrigacaoDaEmpresa;
use App\Http\Requests\Empresa\Societario\ObrigacaoRequest;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ObrigacaoEvento;
use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\User;
use App\Services\Societario\GeracaoDocumentoIaService;
use App\Services\Societario\ObrigacaoAvisoService;
use App\Services\Societario\ObrigacaoService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Obrigacoes societarias: cadastro, edicao, estado e conclusao.
 *
 * A obrigacao e o compromisso com prazo da sociedade -- aprovar contas, renovar
 * mandato, arquivar ato. Ela nasce a mao aqui ou pelo motor da regra (tarefa 3),
 * pelo MESMO servico, e a partir dai anda por estados que a trilha registra um
 * a um.
 *
 * O que este controller nao faz: mudar checklist (`ObrigacaoChecklistController`)
 * nem vincular documentos (`ObrigacaoDocumentoController`). Toda query e
 * escopada por `empresa_id`; id de outra empresa devolve 404.
 */
class ObrigacaoController extends Controller
{
    use AutorizaAcaoDaEmpresa;
    use ObrigacaoDaEmpresa;

    private const POR_PAGINA_PADRAO = 20;

    private const POR_PAGINA_MAXIMO = 100;

    public function __construct(private readonly GeracaoDocumentoIaService $geracaoServico = new GeracaoDocumentoIaService())
    {
    }

    /** Teto do calendario: um mes com mais que isto e um bug, nao uma agenda. */
    private const CALENDARIO_MAXIMO = 500;

    // ------------------------------------------------------------ listagem

    /**
     * Obrigacoes da empresa inteira, com filtros -- a aba "Obrigacoes".
     *
     * Com `?calendario=AAAA-MM` a resposta muda de forma: em vez da pagina,
     * vem o mes agrupado por dia, que e o que a grade do calendario consome.
     * Sao a mesma consulta e o mesmo item; muda so o empacotamento.
     */
    public function index(Request $request): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $filtros = $request->validate(ObrigacaoRequest::regrasListagem(), ObrigacaoRequest::mensagens());

        $query = $this->consultaBase()->where('empresa_id', $this->getEmpresaId($request));
        $this->aplicarFiltros($query, $filtros);

        if (! empty($filtros['calendario'])) {
            return $this->calendario($query, $filtros['calendario']);
        }

        return $this->paginar($query, $filtros);
    }

    /** As obrigacoes de UMA sociedade -- a aba da ficha. Mesmos filtros. */
    public function indexSociedade(Request $request, int $sociedadeId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade($request, $sociedadeId);
        if (! $sociedade) {
            return $this->naoEncontrado('Sociedade não encontrada.');
        }

        $filtros = $request->validate(ObrigacaoRequest::regrasListagem(), ObrigacaoRequest::mensagens());

        $query = $this->consultaBase()
            ->where('empresa_id', $sociedade->empresa_id)
            ->where('sociedade_id', $sociedade->id);

        // `sociedade_id` na query string nao pode ampliar o escopo da rota.
        unset($filtros['sociedade_id']);
        $this->aplicarFiltros($query, $filtros);

        if (! empty($filtros['calendario'])) {
            return $this->calendario($query, $filtros['calendario']);
        }

        return $this->paginar($query, $filtros);
    }

    private function paginar(Builder $query, array $filtros): JsonResponse
    {
        $porPagina = (int) ($filtros['per_page'] ?? self::POR_PAGINA_PADRAO);
        $porPagina = max(1, min($porPagina, self::POR_PAGINA_MAXIMO));

        // Nulo por ULTIMO. A ordem e por prazo, e obrigacao sem prazo (NOJUR-1)
        // nao tem lugar natural nela: no ASC do MySQL o NULL vem na frente de
        // tudo, o que poria a obrigacao continua acima da que venceu ontem --
        // a lista abriria pelo que nao corre, escondendo o que corre. Ela nao
        // some (isso seria pior), so vai para depois de tudo que tem data.
        $pagina = $query
            ->orderByRaw('data_limite IS NULL')
            ->orderBy('data_limite')
            ->orderBy('id')
            ->paginate($porPagina);

        return response()->json($pagina->through(
            fn (ObrigacaoSocietaria $o) => $this->resumoDaObrigacao($o)
        ));
    }

    /**
     * O mes inteiro agrupado por dia, sem paginacao.
     *
     * Paginar um calendario nao faz sentido -- a grade mostra os 30 dias de uma
     * vez --, mas "sem paginacao" nao pode virar "sem limite": o teto corta em
     * `CALENDARIO_MAXIMO` e avisa (`truncado`) em vez de derrubar a tela.
     */
    private function calendario(Builder $query, string $mes): JsonResponse
    {
        $inicio = Carbon::createFromFormat('Y-m-d', $mes . '-01')->startOfMonth();
        $fim = $inicio->copy()->endOfMonth();

        $obrigacoes = $query
            ->whereBetween('data_limite', [$inicio->toDateString(), $fim->toDateString()])
            ->orderBy('data_limite')
            ->orderBy('id')
            ->limit(self::CALENDARIO_MAXIMO + 1)
            ->get();

        $truncado = $obrigacoes->count() > self::CALENDARIO_MAXIMO;
        $obrigacoes = $obrigacoes->take(self::CALENDARIO_MAXIMO);

        $dias = [];
        foreach ($obrigacoes as $obrigacao) {
            $dia = $obrigacao->data_limite?->toDateString();
            if ($dia === null) {
                continue;
            }

            $dias[$dia][] = $this->resumoDaObrigacao($obrigacao);
        }

        return response()->json([
            'calendario' => $mes,
            'inicio' => $inicio->toDateString(),
            'fim' => $fim->toDateString(),
            'total' => $obrigacoes->count(),
            'truncado' => $truncado,
            // Objeto vazio, nao lista vazia: o front indexa por data.
            'dias' => (object) $dias,
        ]);
    }

    /**
     * Quem pode ser responsavel por uma obrigacao -- o seletor da tela.
     *
     * Mesma lista que `ObrigacaoAvisoService` avisa quando a obrigacao nao tem
     * dono (quem tem `societario.editar`, com o owner por cima da habilidade),
     * porque e a mesma pergunta: quem cuida do societario desta empresa. Pede
     * so `societario.visualizar` -- exigir `usuarios.visualizar` para preencher
     * um combo esconderia o seletor de quem trabalha no modulo todo dia.
     */
    public function responsaveis(Request $request): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $usuarios = ObrigacaoAvisoService::podemEditarOSocietario($this->getEmpresaId($request));

        return response()->json(
            $usuarios
                ->sortBy(fn (User $user) => mb_strtolower((string) $user->name))
                ->map(fn (User $user) => [
                    'user_id' => $user->id,
                    'nome' => $user->name,
                    'email' => $user->email,
                ])
                ->values()
                ->all()
        );
    }

    /**
     * Os filtros da tela. `criticidade` merece atencao: ela e DERIVADA, entao
     * nao existe coluna para comparar -- o filtro vira a mesma aritmetica do
     * accessor, so que em SQL.
     */
    private function aplicarFiltros(Builder $query, array $filtros): void
    {
        foreach (['sociedade_id', 'tipo', 'status', 'responsavel_id'] as $campo) {
            if (! empty($filtros[$campo])) {
                $query->where($campo, $filtros[$campo]);
            }
        }

        // Os dois recortes de periodo sao sobre a DATA: obrigacao sem prazo
        // (NOJUR-1) fica de fora dos dois, como fica do calendario -- perguntar
        // "o que vence entre abril e maio" nao e perguntar por ela. Quem a
        // procura usa `criticidade=sem_prazo`, ou a lista sem filtro.
        if (! empty($filtros['periodo_inicio'])) {
            $query->whereDate('data_limite', '>=', $filtros['periodo_inicio']);
        }

        if (! empty($filtros['periodo_fim'])) {
            $query->whereDate('data_limite', '<=', $filtros['periodo_fim']);
        }

        if (! empty($filtros['criticidade'])) {
            $this->filtrarPorCriticidade($query, $filtros['criticidade']);
        }
    }

    /**
     * Espelho em SQL de `ObrigacaoSocietaria::getCriticidadeAttribute()`.
     *
     * O filtro aceita um degrau ou VARIOS separados por virgula
     * (`?criticidade=vencida,critica`), porque "o que esta no vermelho" e um
     * clique so na tela e nao a uniao de duas requisicoes. Cada degrau vira a
     * mesma condicao de sempre e os degraus se somam em `OR` -- os degraus sao
     * mutuamente exclusivos por construcao, entao a uniao nunca conta a mesma
     * obrigacao duas vezes.
     */
    private function filtrarPorCriticidade(Builder $query, string $criticidade): void
    {
        $degraus = ObrigacaoRequest::criticidadesDe($criticidade);

        if ($degraus === []) {
            return;
        }

        $hoje = Carbon::today();
        $critica = $hoje->copy()->addDays(ObrigacaoSocietaria::DIAS_CRITICA);
        $atencao = $hoje->copy()->addDays(ObrigacaoSocietaria::DIAS_ATENCAO);

        $query->where(function (Builder $uniao) use ($degraus, $hoje, $critica, $atencao) {
            foreach ($degraus as $degrau) {
                $uniao->orWhere(fn (Builder $q) => $this->condicaoDoDegrau($q, $degrau, $hoje, $critica, $atencao));
            }
        });
    }

    /** Um degrau de criticidade como condicao isolada -- o tijolo da uniao. */
    private function condicaoDoDegrau(
        Builder $query,
        string $degrau,
        Carbon $hoje,
        Carbon $critica,
        Carbon $atencao
    ): void {
        if ($degrau === ObrigacaoSocietaria::CRITICIDADE_NENHUMA) {
            $query->whereNotIn('status', ObrigacaoSocietaria::STATUS_ABERTOS);

            return;
        }

        $query->whereIn('status', ObrigacaoSocietaria::STATUS_ABERTOS);

        // `sem_prazo` e o unico degrau cujo SQL e `IS NULL`. Os outros quatro
        // dispensam um `whereNotNull` explicito porque toda comparacao com NULL
        // e desconhecida em SQL -- a obrigacao sem prazo ja cai fora deles
        // sozinha, que e o mesmo que o accessor diz.
        match ($degrau) {
            ObrigacaoSocietaria::CRITICIDADE_SEM_PRAZO => $query
                ->whereNull('data_limite'),
            ObrigacaoSocietaria::CRITICIDADE_VENCIDA => $query
                ->whereDate('data_limite', '<', $hoje->toDateString()),
            ObrigacaoSocietaria::CRITICIDADE_CRITICA => $query
                ->whereDate('data_limite', '>=', $hoje->toDateString())
                ->whereDate('data_limite', '<=', $critica->toDateString()),
            ObrigacaoSocietaria::CRITICIDADE_ATENCAO => $query
                ->whereDate('data_limite', '>', $critica->toDateString())
                ->whereDate('data_limite', '<=', $atencao->toDateString()),
            ObrigacaoSocietaria::CRITICIDADE_NORMAL => $query
                ->whereDate('data_limite', '>', $atencao->toDateString()),
            default => null,
        };
    }

    // ---------------------------------------------------------------- CRUD

    /** Cria a obrigacao a mao. O motor da tarefa 3 usa o mesmo servico. */
    public function store(Request $request, int $sociedadeId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade($request, $sociedadeId);
        if (! $sociedade) {
            return $this->naoEncontrado('Sociedade não encontrada.');
        }

        $dados = $request->validate(ObrigacaoRequest::regrasCriacao(), ObrigacaoRequest::mensagens());

        try {
            $obrigacao = ObrigacaoService::criar($sociedade, $dados, $request->user());
        } catch (RuntimeException $e) {
            return $this->erroDoServico($e);
        }

        return response()->json([
            'message' => 'Obrigação criada com sucesso!',
            'obrigacao' => $this->resumoDaObrigacao($this->recarregarParaResumo($obrigacao)),
            'checklist' => $this->itensDaObrigacao($obrigacao),
        ], 201);
    }

    /** A obrigacao inteira: cabecalho, checklist, documentos e trilha. */
    public function show(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $obrigacao = $this->acharObrigacao($request, $id);
        if (! $obrigacao) {
            return $this->obrigacaoNaoEncontrada();
        }

        $completa = $this->recarregarParaResumo($obrigacao);
        $completa->load(['concluidaPor:id,name', 'canceladaPor:id,name', 'ato:id,numero,titulo,status,sociedade_id']);

        $eventos = $obrigacao->eventos()
            ->with('user:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (ObrigacaoEvento $e) => $this->resumoDoEvento($e))
            ->all();

        return response()->json([
            'obrigacao' => [
                ...$this->resumoDaObrigacao($completa),
                // A cascata resolvida (obrigacao ?? regra ?? padrao): a tela de
                // alertas mostra o que VALE, nao so o override.
                'alertas_efetivos' => $completa->alertasEfetivos(),
                'concluida_por_usuario' => $this->resumoDoUsuario($completa->concluidaPor),
                'cancelada_por_usuario' => $this->resumoDoUsuario($completa->canceladaPor),
                'ato' => $completa->ato ? [
                    'id' => $completa->ato->id,
                    'numero' => $completa->ato->numero,
                    'titulo' => $completa->ato->titulo,
                    'status' => $completa->ato->status,
                ] : null,
                'pode_editar' => $completa->estaAberta(),
            ],
            'checklist' => $this->itensDaObrigacao($obrigacao),
            'documentos' => $this->documentosDaObrigacao($obrigacao),
            'eventos' => $eventos,
        ]);
    }

    /**
     * Edicao descritiva.
     *
     * Obrigacao encerrada recusa o PUT -- com UMA excecao: um corpo que so traz
     * `responsavel_id`. Trocar quem responde por um assunto e o que continua
     * acontecendo depois do prazo (a pessoa sai da empresa, o time muda), e e
     * a mesma escrita que a rota `PUT .../responsavel` faz.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $obrigacao = $this->acharObrigacao($request, $id);
        if (! $obrigacao) {
            return $this->obrigacaoNaoEncontrada();
        }

        $dados = $request->validate(ObrigacaoRequest::regrasEdicao(), ObrigacaoRequest::mensagens());

        $descritivos = array_intersect_key($dados, array_flip(ObrigacaoService::CAMPOS_EDICAO));

        if (! $obrigacao->estaAberta() && $descritivos !== []) {
            return $this->barrarObrigacaoEncerrada($obrigacao);
        }

        // Uma transacao para as DUAS escritas: o corpo do PUT chega junto e ou
        // vale inteiro ou nao vale. Sem isto, um `responsavel_id` de outra
        // empresa devolveria 422 com o titulo novo ja gravado -- a resposta
        // dizendo que nada mudou enquanto o banco dizia o contrario.
        try {
            $obrigacao = DB::transaction(function () use ($obrigacao, $descritivos, $dados, $request) {
                if ($descritivos !== []) {
                    $obrigacao = ObrigacaoService::atualizar($obrigacao, $descritivos, $request->user());
                }

                if (array_key_exists('responsavel_id', $dados)) {
                    $obrigacao = ObrigacaoService::atribuirResponsavel(
                        $obrigacao,
                        $request->user(),
                        $dados['responsavel_id'] === null ? null : (int) $dados['responsavel_id'],
                    );
                }

                return $obrigacao;
            });
        } catch (RuntimeException $e) {
            return $this->erroDoServico($e);
        }

        return response()->json([
            'message' => 'Obrigação atualizada com sucesso!',
            'obrigacao' => $this->resumoDaObrigacao($this->recarregarParaResumo($obrigacao)),
        ]);
    }

    // -------------------------------------------------------------- estados

    /** Anda entre `pendente` e `em_andamento`. */
    public function status(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $obrigacao = $this->acharObrigacao($request, $id);
        if (! $obrigacao) {
            return $this->obrigacaoNaoEncontrada();
        }

        $dados = $request->validate(ObrigacaoRequest::regrasStatus(), ObrigacaoRequest::mensagens());

        try {
            $obrigacao = ObrigacaoService::alterarStatus($obrigacao, $request->user(), $dados['para']);
        } catch (RuntimeException $e) {
            return $this->erroDoServico($e);
        }

        return response()->json([
            'message' => 'Status da obrigação atualizado.',
            'obrigacao' => $this->resumoDaObrigacao($this->recarregarParaResumo($obrigacao)),
        ]);
    }

    /**
     * Conclui, opcionalmente vinculando o ato que cumpriu a obrigacao.
     *
     * O ato e resolvido AQUI, escopado por empresa (id alheio e 404); a regra
     * de que ele precisa ser da mesma SOCIEDADE e do servico (422), porque e
     * regra de dominio e vale tambem para quem chamar sem passar pelo HTTP.
     */
    public function concluir(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $obrigacao = $this->acharObrigacao($request, $id);
        if (! $obrigacao) {
            return $this->obrigacaoNaoEncontrada();
        }

        $dados = $request->validate(ObrigacaoRequest::regrasConclusao(), ObrigacaoRequest::mensagens());

        $ato = null;
        if (! empty($dados['ato_id'])) {
            $ato = AtoSocietario::where('empresa_id', $this->getEmpresaId($request))
                ->where('id', (int) $dados['ato_id'])
                ->first();

            if (! $ato) {
                return $this->naoEncontrado('Ato societário não encontrado.');
            }
        }

        try {
            $obrigacao = ObrigacaoService::concluir(
                $obrigacao,
                $request->user(),
                $ato,
                (bool) ($dados['forcar'] ?? false),
                $dados['motivo'] ?? null,
            );
        } catch (RuntimeException $e) {
            return $this->erroDoServico($e);
        }

        return response()->json([
            'message' => 'Obrigação concluída.',
            'obrigacao' => $this->resumoDaObrigacao($this->recarregarParaResumo($obrigacao)),
        ]);
    }

    /** Cancela com motivo obrigatorio. */
    public function cancelar(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $obrigacao = $this->acharObrigacao($request, $id);
        if (! $obrigacao) {
            return $this->obrigacaoNaoEncontrada();
        }

        $dados = $request->validate(ObrigacaoRequest::regrasCancelamento(), ObrigacaoRequest::mensagens());

        try {
            $obrigacao = ObrigacaoService::cancelar($obrigacao, $request->user(), $dados['motivo']);
        } catch (RuntimeException $e) {
            return $this->erroDoServico($e);
        }

        return response()->json([
            'message' => 'Obrigação cancelada.',
            'obrigacao' => $this->resumoDaObrigacao($this->recarregarParaResumo($obrigacao)),
        ]);
    }

    /** Troca (ou remove) o responsavel -- permitido mesmo em obrigacao encerrada. */
    public function responsavel(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $obrigacao = $this->acharObrigacao($request, $id);
        if (! $obrigacao) {
            return $this->obrigacaoNaoEncontrada();
        }

        $dados = $request->validate(ObrigacaoRequest::regrasResponsavel(), ObrigacaoRequest::mensagens());

        try {
            $obrigacao = ObrigacaoService::atribuirResponsavel(
                $obrigacao,
                $request->user(),
                $dados['responsavel_id'] === null ? null : (int) $dados['responsavel_id'],
            );
        } catch (RuntimeException $e) {
            return $this->erroDoServico($e);
        }

        return response()->json([
            'message' => 'Responsável atualizado.',
            'obrigacao' => $this->resumoDaObrigacao($this->recarregarParaResumo($obrigacao)),
        ]);
    }

    // ------------------------------------------------------- geracao (C4)

    /**
     * O documento que "Gerar documentos" produziria para esta obrigação, e os
     * dados de deliberação que ela vai pedir -- sem gerar nada. É o que a
     * tela usa para montar o formulário (ou explicar por que não há botão).
     *
     * Devolve também os IMPEDIMENTOS conhecidos antes do formulário. Hoje há
     * um: a geração parte sempre da versão societária vigente (herdado de
     * `GeracaoDocumentoIaService::propor()`, §22), e o cliente novo -- que
     * ainda não validou nenhum ato -- preenchia a deliberação inteira para só
     * então receber `sem_versao_vigente`. A exigência não muda; ela só passa a
     * ser visível cedo, com o mesmo código e a mesma mensagem que a geração
     * usaria, para o front avisar em vez de deixar a pessoa trabalhar à toa.
     */
    public function documentosDisponiveis(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $obrigacao = $this->acharObrigacao($request, $id);
        if (! $obrigacao) {
            return $this->obrigacaoNaoEncontrada();
        }

        $tipoDocumento = GeracaoDocumentoIaService::tipoDocumentoDaObrigacao($obrigacao);

        if ($tipoDocumento === null) {
            return response()->json([
                'disponivel' => false,
                'tipo_documento' => null,
                'message' => "Obrigações do tipo \"{$obrigacao->tipo}\" não têm um documento "
                    . 'correspondente no catálogo de geração.',
            ]);
        }

        $catalogo = config("societario_documentos.{$tipoDocumento}", []);

        $temVersaoVigente = (bool) $obrigacao->sociedade?->versaoVigente();

        // Mesma exceção que `propor()` lançaria: um só texto e um só código
        // para o impedimento, dito antes em vez de depois.
        $impedimento = $temVersaoVigente ? null : GeracaoIaException::semVersaoVigente();

        return response()->json([
            'disponivel' => true,
            'tipo_documento' => $tipoDocumento,
            'rotulo' => $catalogo['rotulo'] ?? null,
            'campos_deliberacao' => $catalogo['campos_deliberacao'] ?? [],
            // A exigência é sempre a mesma; o que varia é se ela já está
            // satisfeita para ESTA sociedade.
            'exige_versao_vigente' => true,
            'tem_versao_vigente' => $temVersaoVigente,
            'impedimento' => $impedimento === null ? null : [
                'codigo' => $impedimento->codigo,
                'message' => $impedimento->getMessage(),
            ],
        ]);
    }

    /**
     * "Gerar documentos" (C4, §17, critério 13): pede só os dados da
     * deliberação -- sociedade, sócios, capital e administração já vêm do
     * contexto da obrigação -- e cria ato + minuta vinculados a ela.
     *
     * A IA continua só propondo (nenhuma alteração estrutural é aplicada
     * fora da validação humana do registro); o que esta ação adianta é o
     * trabalho mecânico de montar o documento, não a validação do ato.
     */
    public function gerarDocumentos(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.gerar_documentos')) {
            return $erro;
        }

        $obrigacao = $this->acharObrigacao($request, $id);
        if (! $obrigacao) {
            return $this->obrigacaoNaoEncontrada();
        }

        if ($erro = $this->barrarObrigacaoEncerrada($obrigacao)) {
            return $erro;
        }

        $dados = $request->validate(['deliberacao' => ['nullable', 'array']]);

        try {
            $resultado = $this->geracaoServico->paraObrigacao(
                $obrigacao,
                $dados['deliberacao'] ?? [],
                $request->user(),
            );
        } catch (GeracaoIaException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'codigo' => $e->codigo,
                ...$e->extra,
            ], 422);
        }

        return response()->json([
            'message' => 'Documento gerado e vinculado à obrigação.',
            'tipo_documento' => $resultado['tipo_documento'],
            'geracao_id' => $resultado['geracao']->id,
            'ato_id' => $resultado['ato']->id,
            // Vazio na esmagadora maioria das vezes. Quando não estiver, a IA
            // propôs alteração da posição societária num caminho que não tem
            // parada para revisão -- ela NÃO foi registrada, e a tela precisa
            // dizer isso a quem gerou (ver `paraObrigacao`).
            'alteracoes_ignoradas' => $resultado['alteracoes_ignoradas'],
            'obrigacao' => $this->resumoDaObrigacao($this->recarregarParaResumo($obrigacao->refresh())),
        ], 201);
    }
}
