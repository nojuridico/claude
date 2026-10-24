<?php

namespace App\Http\Controllers\Empresa\Societario;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Http\Requests\Empresa\Societario\SociedadeRequest;
use App\Models\Parte;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\Societario\VersaoSocietaria;
use App\Services\Societario\QuadroService;
use App\Services\Societario\SociedadeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Sociedades: CRUD, ficha e visao geral do modulo Societario.
 *
 * Uma sociedade E uma Parte PJ (1:1). Identidade e sede vivem na Parte; aqui
 * fica o societario. Toda query e escopada por `empresa_id` -- id de outra
 * empresa devolve 404, nunca 403, para nao confirmar que o registro existe.
 */
class SociedadeController extends Controller
{
    use AutorizaAcaoDaEmpresa;

    private const POR_PAGINA_PADRAO = 20;
    private const POR_PAGINA_MAXIMO = 100;

    private function getEmpresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }

    /** A sociedade da empresa do contexto, ou null (o chamador responde 404). */
    private function acharSociedade(int $empresaId, int $id): ?Sociedade
    {
        return Sociedade::where('empresa_id', $empresaId)->where('id', $id)->first();
    }

    private function naoEncontrada(): JsonResponse
    {
        return response()->json(['message' => 'Sociedade não encontrada.'], 404);
    }

    // ------------------------------------------------------------- listagem

    /**
     * Listagem paginada da tela de Sociedades (§5).
     *
     * A busca alcanca a identidade da sociedade (razao social, nome fantasia,
     * CNPJ da Parte) E as pessoas do quadro VIGENTE -- socios e administradores
     * --, que e como o usuario costuma procurar ("a empresa do Fulano").
     * Registros encerrados nao entram: a sociedade nao e mais "do Fulano".
     */
    public function index(Request $request): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $empresaId = (int) $this->getEmpresaId($request);
        $porPagina = (int) $request->query('per_page', (string) self::POR_PAGINA_PADRAO);
        $porPagina = max(1, min($porPagina, self::POR_PAGINA_MAXIMO));

        $pagina = $this->consultaDaListagem($request, $empresaId)
            ->orderBy('id')
            ->paginate($porPagina);

        $ultimosAtos = $this->ultimoAtoDe($pagina->pluck('id')->all());

        return response()->json($pagina->through(
            fn (Sociedade $s) => $this->linha($s, $ultimosAtos[$s->id] ?? null)
        ));
    }

    /** A consulta da listagem, compartilhada com a visao geral. */
    private function consultaDaListagem(Request $request, int $empresaId): Builder
    {
        $query = Sociedade::where('empresa_id', $empresaId)
            ->with(['parte:id,tipo,documento,razao_social,nome_fantasia'])
            ->withCount([
                'participacoes as qtd_socios' => fn ($q) => $q->vigentes(),
                'administracoes as qtd_administradores' => fn ($q) => $q->vigentes(),
            ]);

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('busca')) {
            $termos = $this->termosDaBusca((string) $request->query('busca'));

            $query->where(function (Builder $q) use ($termos) {
                $q->whereHas('parte', fn ($p) => $this->casaComPessoa($p, $termos))
                    ->orWhereHas('participacoes', fn ($part) => $part->vigentes()
                        ->whereHas('socio', fn ($p) => $this->casaComPessoa($p, $termos)))
                    ->orWhereHas('administracoes', fn ($adm) => $adm->vigentes()
                        ->whereHas('pessoa', fn ($p) => $this->casaComPessoa($p, $termos)));
            });
        }

        return $query;
    }

    /**
     * O termo digitado e, quando ele tem digitos, tambem so os digitos: quem
     * cola `11.222.333/0001-81` precisa achar a Parte gravada normalizada, e
     * vice-versa.
     *
     * @return string[]
     */
    private function termosDaBusca(string $busca): array
    {
        $busca = trim($busca);
        $termos = [$busca];
        $digitos = preg_replace('/\D/', '', $busca);

        if ($digitos !== '' && $digitos !== $busca) {
            $termos[] = $digitos;
        }

        return $termos;
    }

    /** Nome (razao social ou fantasia) ou documento de uma Parte. */
    private function casaComPessoa(Builder $query, array $termos): Builder
    {
        return $query->where(function (Builder $q) use ($termos) {
            foreach ($termos as $termo) {
                $q->orWhere('razao_social', 'like', "%{$termo}%")
                    ->orWhere('nome_fantasia', 'like', "%{$termo}%")
                    ->orWhere('documento', 'like', "%{$termo}%");
            }
        });
    }

    /**
     * O ultimo ato de cada sociedade da pagina, numa consulta so.
     *
     * "Ultimo" e a maior `ordem` -- a sequencia por sociedade, nao a data, que
     * pode ser retroativa quando se cadastra o historico de uma empresa antiga.
     * O unico `(sociedade_id, ordem)` garante uma linha por sociedade.
     *
     * @param int[] $sociedadeIds
     * @return array<int, AtoSocietario>
     */
    private function ultimoAtoDe(array $sociedadeIds): array
    {
        if (empty($sociedadeIds)) {
            return [];
        }

        $maiorOrdem = AtoSocietario::query()
            ->selectRaw('sociedade_id, MAX(ordem) as ordem')
            ->whereIn('sociedade_id', $sociedadeIds)
            ->groupBy('sociedade_id');

        return AtoSocietario::query()
            ->select('atos_societarios.*')
            ->whereIn('atos_societarios.sociedade_id', $sociedadeIds)
            ->joinSub($maiorOrdem, 'ultimo', function ($join) {
                $join->on('atos_societarios.sociedade_id', '=', 'ultimo.sociedade_id')
                    ->on('atos_societarios.ordem', '=', 'ultimo.ordem');
            })
            ->get()
            ->keyBy('sociedade_id')
            ->all();
    }

    /** Uma linha da tabela de sociedades. */
    private function linha(Sociedade $sociedade, ?AtoSocietario $ultimoAto): array
    {
        return [
            'id' => $sociedade->id,
            'parte_id' => $sociedade->parte_id,
            'razao_social' => $sociedade->parte?->razao_social,
            'nome_fantasia' => $sociedade->parte?->nome_fantasia,
            'documento' => $sociedade->parte?->documento,
            'tipo_societario' => $sociedade->tipo_societario,
            'status' => $sociedade->status,
            'capital_social' => $sociedade->capital_social,
            'qtd_socios' => (int) ($sociedade->qtd_socios ?? 0),
            'qtd_administradores' => (int) ($sociedade->qtd_administradores ?? 0),
            'ultimo_ato' => $this->resumoDoAto($ultimoAto),
            // Obrigacoes e regras sao da fatia B. O campo existe desde ja para a
            // coluna da tela nascer com o formato final em vez de aparecer depois.
            'pendencias' => 0,
        ];
    }

    private function ultimoAto(Sociedade $sociedade): ?AtoSocietario
    {
        return $sociedade->atos()->orderByDesc('ordem')->first();
    }

    private function resumoDoAto(?AtoSocietario $ato): ?array
    {
        if (!$ato) {
            return null;
        }

        return [
            'id' => $ato->id,
            'numero' => $ato->numero,
            'tipo_ato' => $ato->tipo_ato,
            'titulo' => $ato->titulo,
            'status' => $ato->status,
            // A data que interessa e a mais avancada que o ato ja alcancou.
            'data' => optional($ato->data_registro ?? $ato->data_assinatura)->toDateString()
                ?? $ato->created_at?->toDateString(),
        ];
    }

    // ---------------------------------------------------------------- CRUD

    public function store(Request $request): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.cadastrar')) {
            return $erro;
        }

        $empresaId = (int) $this->getEmpresaId($request);
        $dados = $request->validate(SociedadeRequest::regrasCriacao(), SociedadeRequest::mensagens());
        SociedadeRequest::conferirCapital($dados);

        try {
            $sociedade = SociedadeService::criar($empresaId, $dados, $request->user());
        } catch (RuntimeException $e) {
            return match ($e->getMessage()) {
                'cnpj_ja_cadastrado' => response()->json([
                    'message' => 'Já existe uma sociedade cadastrada com este CNPJ.',
                    'codigo' => 'cnpj_ja_cadastrado',
                ], 422),
                'razao_social_obrigatoria' => response()->json([
                    'message' => 'Informe a razão social: este CNPJ ainda não tem cadastro de parte.',
                    'codigo' => 'razao_social_obrigatoria',
                ], 422),
                default => throw $e,
            };
        }

        return response()->json([
            'message' => 'Sociedade cadastrada com sucesso!',
            'sociedade' => $sociedade,
            'parte_criada' => (bool) $sociedade->parte?->wasRecentlyCreated,
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade((int) $this->getEmpresaId($request), $id);
        if (!$sociedade) {
            return $this->naoEncontrada();
        }

        return response()->json(['sociedade' => $sociedade->load('parte')]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.editar')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade((int) $this->getEmpresaId($request), $id);
        if (!$sociedade) {
            return $this->naoEncontrada();
        }

        $dados = $request->validate(SociedadeRequest::regrasEdicao(), SociedadeRequest::mensagens());
        // Compara com o que ja esta gravado: um PUT que manda so um dos dois
        // capitais tem de fechar com o outro, que nao veio no corpo.
        SociedadeRequest::conferirCapital($dados, $sociedade);

        // So o que veio no corpo: um PUT parcial nao pode apagar campos que o
        // formulario da vez nem mostrou.
        $sociedade->fill(array_intersect_key($dados, array_flip(SociedadeRequest::CAMPOS_DA_SOCIEDADE)));
        $sociedade->save();

        return response()->json([
            'message' => 'Sociedade atualizada com sucesso!',
            'sociedade' => $sociedade->load('parte'),
        ]);
    }

    /**
     * Excluir e para engano de cadastro. Sociedade com ato tem historico
     * societario -- apagar isso reescreveria a memoria da empresa; o caminho e
     * inativar. A Parte NUNCA e apagada junto: ela pode ser socia, parte de
     * contrato ou destinataria de notificacao em outros modulos.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.excluir')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade((int) $this->getEmpresaId($request), $id);
        if (!$sociedade) {
            return $this->naoEncontrada();
        }

        if ($sociedade->atos()->exists()) {
            return response()->json([
                'message' => 'Esta sociedade tem atos registrados e não pode ser excluída. Inative a sociedade.',
                'codigo' => 'possui_atos',
            ], 422);
        }

        $sociedade->delete();

        return response()->json(['message' => 'Sociedade excluída com sucesso!']);
    }

    // --------------------------------------------------------------- ficha

    /**
     * Aba "Visao Geral" da ficha: a sociedade com a identidade da Parte, o
     * quadro e a administracao vigentes, o ultimo ato e a versao vigente.
     */
    public function ficha(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $sociedade = $this->acharSociedade((int) $this->getEmpresaId($request), $id);
        if (!$sociedade) {
            return $this->naoEncontrada();
        }

        $sociedade->load('parte');

        $socios = $sociedade->participacoes()
            ->vigentes()
            ->with('socio:id,tipo,documento,razao_social,nome_fantasia')
            ->orderByDesc('percentual')
            ->get();

        $administradores = $sociedade->administracoes()
            ->vigentes()
            ->with('pessoa:id,tipo,documento,razao_social,nome_fantasia')
            ->orderBy('cargo')
            ->get();

        // A conta do quadro vive no QuadroService (T3): a ficha e as rotas de
        // participacao mostram o mesmo numero, entao ele tem um dono so.
        $soma = QuadroService::somaDosPercentuais($socios);

        return response()->json([
            'sociedade' => $sociedade,
            'socios' => $socios->map(fn (ParticipacaoSocietaria $p) => [
                'id' => $p->id,
                'parte' => $this->resumoDaPessoa($p->socio),
                'percentual' => $p->percentual,
                'quantidade_quotas' => $p->quantidade_quotas,
                'valor_participacao' => $p->valor_participacao,
                'data_inicio' => $p->data_inicio?->toDateString(),
                'ato_origem_id' => $p->ato_origem_id,
            ])->values(),
            'administradores' => $administradores->map(fn (AdministracaoSocietaria $a) => [
                'id' => $a->id,
                'parte' => $this->resumoDaPessoa($a->pessoa),
                'cargo' => $a->cargo,
                'cargo_rotulo' => $a->cargo_rotulo,
                'cargo_descricao' => $a->cargo_descricao,
                'data_nomeacao' => $a->data_nomeacao?->toDateString(),
                'data_inicio' => $a->data_inicio?->toDateString(),
                'data_fim' => $a->data_fim?->toDateString(),
                'mandato_indeterminado' => (bool) $a->mandato_indeterminado,
                'forma_representacao' => $a->forma_representacao,
                'ato_nomeacao_id' => $a->ato_nomeacao_id,
            ])->values(),
            'ultimo_ato' => $this->resumoDoAto($this->ultimoAto($sociedade)),
            'versao_vigente' => $this->resumoDaVersao($sociedade->versaoVigente()),
            'soma_percentual' => $soma,
            'quadro_fecha' => QuadroService::fechaEm100($soma),
        ]);
    }

    private function resumoDaPessoa(?Parte $parte): ?array
    {
        if (!$parte) {
            return null;
        }

        return [
            'id' => $parte->id,
            'tipo' => $parte->tipo,
            'documento' => $parte->documento,
            // A ordem do fallback depende do tipo (PF guarda o nome completo em
            // `nome_fantasia`); quem decide e o model, num lugar so.
            'nome' => $parte->nomeExibicao(),
            'razao_social' => $parte->razao_social,
            'nome_fantasia' => $parte->nome_fantasia,
        ];
    }

    private function resumoDaVersao(?VersaoSocietaria $versao): ?array
    {
        if (!$versao) {
            return null;
        }

        return [
            'id' => $versao->id,
            'numero' => $versao->numero,
            'rotulo' => $versao->rotulo,
            'situacao' => $versao->situacao,
            'vigente_desde' => $versao->vigente_desde?->toDateString(),
            'ato' => $this->resumoDoAto($versao->ato),
        ];
    }

    // ---------------------------------------------------------- visao geral

    /**
     * Tela inicial do modulo: indicadores, a primeira pagina de sociedades, os
     * 10 ultimos atos e as 10 obrigacoes com vencimento mais proximo.
     */
    public function visaoGeral(Request $request): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $empresaId = (int) $this->getEmpresaId($request);

        $primeiras = $this->consultaDaListagem($request, $empresaId)
            ->orderBy('id')
            ->limit(10)
            ->get();

        $ultimosAtoPorSociedade = $this->ultimoAtoDe($primeiras->pluck('id')->all());
        $sociedades = $primeiras
            ->map(fn (Sociedade $s) => $this->linha($s, $ultimosAtoPorSociedade[$s->id] ?? null))
            ->values();

        $ultimosAtos = AtoSocietario::where('empresa_id', $empresaId)
            ->with('sociedade.parte:id,razao_social,nome_fantasia')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn (AtoSocietario $ato) => [
                ...$this->resumoDoAto($ato),
                'sociedade_id' => $ato->sociedade_id,
                'sociedade_nome' => $ato->sociedade?->parte?->razao_social
                    ?: $ato->sociedade?->parte?->nome_fantasia,
            ])
            ->values();

        return response()->json([
            'indicadores' => [
                ...SociedadeService::indicadores($empresaId),
                ...$this->indicadoresDeObrigacoes($empresaId),
            ],
            'sociedades' => $sociedades,
            'ultimos_atos' => $ultimosAtos,
            'proximas_obrigacoes' => $this->proximasObrigacoes($empresaId),
        ]);
    }

    // ------------------------------------------------- obrigacoes na abertura

    /**
     * Os dois cards de obrigacao da visao geral.
     *
     * `pendencias_criticas` e o espelho em SQL de "criticidade `vencida` ou
     * `critica`" -- ou seja, tudo que ja venceu mais o que vence nos proximos
     * `DIAS_CRITICA` dias. A regra existe em PHP no accessor e aqui em SQL (a
     * mesma dupla que a listagem de obrigacoes ja carrega); as constantes sao
     * compartilhadas para os dois degraus andarem juntos.
     *
     * @return array{obrigacoes_pendentes: int, pendencias_criticas: int}
     */
    private function indicadoresDeObrigacoes(int $empresaId): array
    {
        $limiteCritico = now()->startOfDay()->addDays(ObrigacaoSocietaria::DIAS_CRITICA);

        return [
            'obrigacoes_pendentes' => ObrigacaoSocietaria::where('empresa_id', $empresaId)
                ->abertas()
                ->count(),
            'pendencias_criticas' => ObrigacaoSocietaria::where('empresa_id', $empresaId)
                ->abertas()
                ->whereDate('data_limite', '<=', $limiteCritico->toDateString())
                ->count(),
        ];
    }

    /**
     * As 10 obrigacoes abertas com vencimento mais proximo -- vencidas primeiro,
     * porque sao as que a tela precisa gritar.
     *
     * Linha enxuta de proposito (um subconjunto exato do `resumo` que a
     * listagem de obrigacoes devolve): a visao geral mostra vencimento,
     * sociedade, obrigacao, responsavel e criticidade, e carregar checklist e
     * trilha para dez linhas de dashboard seria peso morto. Os eager loads
     * mantem o custo em 3 consultas, nao 31.
     *
     * @return list<array<string, mixed>>
     */
    private function proximasObrigacoes(int $empresaId): array
    {
        return ObrigacaoSocietaria::where('empresa_id', $empresaId)
            ->abertas()
            ->whereNotNull('data_limite')
            ->with([
                'sociedade:id,parte_id',
                'sociedade.parte:id,razao_social,nome_fantasia',
                'responsavel:id,name',
            ])
            ->orderBy('data_limite')
            ->orderBy('id')
            ->limit(10)
            ->get()
            ->map(fn (ObrigacaoSocietaria $o) => [
                'id' => $o->id,
                'sociedade_id' => $o->sociedade_id,
                'sociedade' => $o->sociedade ? [
                    'id' => $o->sociedade->id,
                    'razao_social' => $o->sociedade->parte?->razao_social
                        ?: $o->sociedade->parte?->nome_fantasia,
                ] : null,
                'tipo' => $o->tipo,
                'titulo' => $o->titulo,
                'data_limite' => $o->data_limite?->toDateString(),
                'status' => $o->status,
                'criticidade' => $o->criticidade,
                'responsavel' => $o->responsavel
                    ? ['id' => $o->responsavel->id, 'nome' => $o->responsavel->name]
                    : null,
            ])
            ->values()
            ->all();
    }
}
