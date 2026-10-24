<?php

namespace App\Http\Controllers\Empresa\Societario;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Empresa\Societario\Concerns\RegistroDoQuadro;
use App\Models\Parte;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Services\Societario\PapeisService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Pessoas (secao 7): a leitura da base unica de pessoas do societario.
 *
 * Nao existe tabela de pessoas -- ela E a tabela `partes`, a mesma dos
 * contratos, notificacoes e procuracoes. Este controller nao escreve nada:
 * cruza as relacoes societarias e devolve papeis DERIVADOS (PapeisService) e a
 * ficha da pessoa. Uma sociedade tambem aparece aqui, porque ela e uma Parte PJ
 * -- e quando participa de outra, aparece com o papel `socio` (criterio 4).
 *
 * O formato dos resumos de pessoa vem do `RegistroDoQuadro` (T3): pessoa
 * formatada de um jeito so no modulo inteiro.
 */
class PessoaController extends Controller
{
    use AutorizaAcaoDaEmpresa;
    use RegistroDoQuadro;

    private const POR_PAGINA_PADRAO = 20;
    private const POR_PAGINA_MAXIMO = 100;

    // ------------------------------------------------------------- listagem

    /**
     * Lista paginada das Partes da empresa com os chips de papel.
     *
     * Filtros: `busca` (nome, razao social, fantasia, documento), `papel` (um
     * dos seis derivados) e `tipo` (`pf`/`pj`).
     */
    public function index(Request $request): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);

        $papel = $request->filled('papel') ? (string) $request->query('papel') : null;
        if ($papel !== null && !PapeisService::ehPapel($papel)) {
            return $this->erro('papel_invalido', 'Papel desconhecido. Use um dos papéis derivados do societário.');
        }

        $query = Parte::query()
            ->where('empresa_id', $empresaId)
            // So o que a listagem usa -- inclusive `representante_legal_nome`,
            // que e de onde sai o papel `representante`.
            ->select([
                'id', 'empresa_id', 'tipo', 'documento',
                'razao_social', 'nome_fantasia', 'representante_legal_nome', 'ativo',
            ]);

        if (in_array($request->query('tipo'), ['pf', 'pj'], true)) {
            $query->where('tipo', $request->query('tipo'));
        }

        if ($request->filled('busca')) {
            $this->aplicarBusca($query, (string) $request->query('busca'));
        }

        if ($papel !== null) {
            PapeisService::filtrar($query, $papel, $empresaId);
        } elseif ($request->query('vinculo') !== 'todos') {
            // Por padrao, so quem tem vinculo societario: socio ou cargo
            // vigente, ou a propria sociedade. Antes vinham todas as partes da
            // empresa -- a tela virava uma lista de "Sem vinculo societario"
            // (Ajustes 09/26, slide 6). `?vinculo=todos` traz todas.
            $query->where(fn (Builder $q) => $q
                ->whereHas('participacoes', fn (Builder $p) => $p->vigentes()->where('empresa_id', $empresaId))
                ->orWhereHas('administracoes', fn (Builder $a) => $a->vigentes()->where('empresa_id', $empresaId))
                ->orWhereIn('id', Sociedade::where('empresa_id', $empresaId)->whereNotNull('parte_id')->select('parte_id')));
        }

        $porPagina = (int) $request->query('per_page', (string) self::POR_PAGINA_PADRAO);
        $porPagina = max(1, min($porPagina, self::POR_PAGINA_MAXIMO));

        $pagina = $query
            ->orderBy('razao_social')
            ->orderBy('nome_fantasia')
            ->orderBy('id')
            ->paginate($porPagina);

        // Duas consultas em lote para a pagina inteira (papeis/sociedades e
        // "esta Parte E uma sociedade?"), nunca uma por linha.
        $resumo = PapeisService::mapa($pagina->getCollection());
        $sociedadePorParte = $this->sociedadesDasPartes($empresaId, $pagina->getCollection()->pluck('id')->all());

        return response()->json($pagina->through(fn (Parte $parte) => [
            'id' => $parte->id,
            'tipo' => $parte->tipo,
            // PF guarda o nome completo em `nome_fantasia` e o apelido em
            // `razao_social`; PJ e o contrario. Quem sabe disso e o model.
            'nome' => $parte->nomeExibicao(),
            'razao_social' => $parte->razao_social,
            'nome_fantasia' => $parte->nome_fantasia,
            'documento' => $parte->documento,
            'ativo' => (bool) $parte->ativo,
            'papeis' => $resumo[$parte->id]['papeis'] ?? [],
            'qtd_sociedades' => count($resumo[$parte->id]['sociedades'] ?? []),
            'eh_sociedade' => isset($sociedadePorParte[$parte->id]),
            'sociedade_id' => $sociedadePorParte[$parte->id] ?? null,
        ]));
    }

    /**
     * Nome, razao social, fantasia ou documento.
     *
     * O termo digitado e, quando ele tem pontuacao, tambem so os digitos: quem
     * cola `11.222.333/0001-81` precisa achar o CNPJ gravado normalizado. Mesmo
     * criterio da listagem de sociedades (T2).
     */
    private function aplicarBusca(Builder $query, string $busca): void
    {
        $busca = trim($busca);
        $termos = [$busca];
        $digitos = preg_replace('/\D/', '', $busca);

        if ($digitos !== '' && $digitos !== $busca) {
            $termos[] = $digitos;
        }

        $query->where(function (Builder $q) use ($termos) {
            foreach ($termos as $termo) {
                $q->orWhere('razao_social', 'like', "%{$termo}%")
                    ->orWhere('nome_fantasia', 'like', "%{$termo}%")
                    ->orWhere('documento', 'like', "%{$termo}%");
            }
        });
    }

    /**
     * As Partes da lista que SAO sociedades, numa consulta.
     *
     * @param int[] $parteIds
     * @return array<int, int> parte_id => sociedade_id
     */
    private function sociedadesDasPartes(int $empresaId, array $parteIds): array
    {
        if (empty($parteIds)) {
            return [];
        }

        return Sociedade::where('empresa_id', $empresaId)
            ->whereIn('parte_id', $parteIds)
            ->pluck('id', 'parte_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    // ---------------------------------------------------------------- ficha

    /**
     * A ficha da pessoa (criterio 6): tudo que o societario sabe sobre ela.
     *
     * `sociedades` sao as em que ela esta VIGENTE hoje -- com o percentual, se
     * for socia, e os cargos, se administrar. `historico_participacoes` traz as
     * saidas, com o ato que as encerrou. `atos_relacionados` sao os atos que
     * criaram ou encerraram alguma dessas linhas: e o caminho da ficha da
     * pessoa para o documento que a colocou (ou tirou) de la.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'societario.visualizar')) {
            return $erro;
        }

        $parte = $this->acharParteDaEmpresa($request, $id);
        if (!$parte) {
            return $this->naoEncontrado('Pessoa não encontrada.');
        }

        // Tudo de uma vez: vigentes e historicas juntas, separadas em memoria.
        // Os atos relacionados saem das mesmas linhas, sem consulta extra.
        $participacoes = $parte->participacoes()
            ->with(['sociedade.parte:id,tipo,documento,razao_social,nome_fantasia', 'atoEncerramento'])
            ->orderBy('sociedade_id')
            ->orderByDesc('data_inicio')
            ->get();

        $administracoes = $parte->administracoes()
            ->with('sociedade.parte:id,tipo,documento,razao_social,nome_fantasia')
            ->orderBy('sociedade_id')
            ->orderBy('cargo')
            ->get();

        $sociedadeQueEla = Sociedade::where('empresa_id', $parte->empresa_id)
            ->where('parte_id', $parte->id)
            ->first();

        return response()->json([
            'parte' => $this->dadosDaParte($parte),
            'papeis' => PapeisService::papeis($parte),
            'eh_sociedade' => $sociedadeQueEla !== null,
            'sociedade_id' => $sociedadeQueEla?->id,
            'sociedades' => $this->sociedadesDaPessoa($participacoes, $administracoes),
            'historico_participacoes' => $this->historicoDaPessoa($participacoes),
            'atos_relacionados' => $this->atosRelacionados($parte, $participacoes, $administracoes),
        ]);
    }

    /** Os dados basicos da Parte -- a identidade, sem o cadastro inteiro. */
    private function dadosDaParte(Parte $parte): array
    {
        return [
            ...$this->resumoDaPessoa($parte),
            'email' => $parte->email,
            'telefone' => $parte->telefone,
            'ativo' => (bool) $parte->ativo,
            'representante_legal_nome' => $parte->representante_legal_nome,
            'documento_representante_legal' => $parte->documento_representante_legal,
            'cep' => $parte->cep,
            'logradouro' => $parte->logradouro,
            'numero' => $parte->numero,
            'complemento' => $parte->complemento,
            'bairro' => $parte->bairro,
            'cidade' => $parte->cidade,
            'uf' => $parte->uf,
        ];
    }

    /**
     * Uma linha por sociedade em que a pessoa esta vigente -- por
     * participacao, por cargo, ou pelos dois.
     *
     * @param Collection<int, ParticipacaoSocietaria> $participacoes
     * @param Collection<int, AdministracaoSocietaria> $administracoes
     */
    private function sociedadesDaPessoa(Collection $participacoes, Collection $administracoes): array
    {
        $vigentesNoQuadro = $participacoes->where('status', ParticipacaoSocietaria::STATUS_VIGENTE);
        $cargosVigentes = $administracoes->where('status', AdministracaoSocietaria::STATUS_VIGENTE);

        // `concat`, nao `merge`: numa Collection de models o merge deduplica
        // pela chave primaria, e participacao 7 e administracao 7 nao sao a
        // mesma linha. Aqui a deduplicacao certa e por sociedade.
        $sociedades = $vigentesNoQuadro->pluck('sociedade')
            ->concat($cargosVigentes->pluck('sociedade'))
            ->filter()
            ->unique('id')
            ->sortBy('id');

        return $sociedades->map(function (Sociedade $sociedade) use ($vigentesNoQuadro, $cargosVigentes) {
            $participacao = $vigentesNoQuadro->firstWhere('sociedade_id', $sociedade->id);

            return [
                'sociedade' => $this->resumoDaSociedade($sociedade),
                'participacao_vigente' => $participacao ? [
                    'id' => $participacao->id,
                    'percentual' => $participacao->percentual,
                    'quotas' => $participacao->quantidade_quotas,
                    'data_inicio' => $participacao->data_inicio?->toDateString(),
                    'ato_origem_id' => $participacao->ato_origem_id,
                ] : null,
                'cargos_vigentes' => $cargosVigentes
                    ->where('sociedade_id', $sociedade->id)
                    ->map(fn (AdministracaoSocietaria $a) => [
                        'id' => $a->id,
                        'cargo' => $a->cargo,
                        'cargo_rotulo' => $a->cargo_rotulo,
                        'cargo_descricao' => $a->cargo_descricao,
                        'forma_representacao' => $a->forma_representacao,
                        'data_inicio' => $a->data_inicio?->toDateString(),
                        'data_fim' => $a->data_fim?->toDateString(),
                        'ato_nomeacao_id' => $a->ato_nomeacao_id,
                    ])
                    ->values(),
            ];
        })->values()->all();
    }

    /**
     * As participacoes encerradas: de onde a pessoa ja saiu, e por qual ato.
     *
     * @param Collection<int, ParticipacaoSocietaria> $participacoes
     */
    private function historicoDaPessoa(Collection $participacoes): array
    {
        return $participacoes
            ->where('status', ParticipacaoSocietaria::STATUS_ENCERRADA)
            ->map(fn (ParticipacaoSocietaria $p) => [
                'id' => $p->id,
                'sociedade' => $this->resumoDaSociedade($p->sociedade),
                'percentual' => $p->percentual,
                'quotas' => $p->quantidade_quotas,
                'data_inicio' => $p->data_inicio?->toDateString(),
                'data_fim' => $p->data_fim?->toDateString(),
                'ato_encerramento' => $this->resumoDoAto($p->atoEncerramento),
            ])
            ->values()
            ->all();
    }

    /**
     * Os atos que originaram ou encerraram alguma linha desta pessoa --
     * distintos, numa consulta so.
     *
     * @param Collection<int, ParticipacaoSocietaria> $participacoes
     * @param Collection<int, AdministracaoSocietaria> $administracoes
     */
    private function atosRelacionados(Parte $parte, Collection $participacoes, Collection $administracoes): array
    {
        $ids = $participacoes->pluck('ato_origem_id')
            ->merge($participacoes->pluck('ato_encerramento_id'))
            ->merge($administracoes->pluck('ato_nomeacao_id'))
            ->merge($administracoes->pluck('ato_destituicao_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($ids)) {
            return [];
        }

        return AtoSocietario::where('empresa_id', $parte->empresa_id)
            ->whereIn('id', $ids)
            ->with('sociedade.parte:id,razao_social,nome_fantasia')
            ->orderBy('numero')
            ->get()
            ->map(fn (AtoSocietario $ato) => [
                ...$this->resumoDoAto($ato),
                'sociedade_id' => $ato->sociedade_id,
                'sociedade_nome' => $ato->sociedade?->parte?->razao_social
                    ?: $ato->sociedade?->parte?->nome_fantasia,
            ])
            ->all();
    }

    /** A sociedade como a ficha da pessoa a mostra: identidade, nada mais. */
    private function resumoDaSociedade(?Sociedade $sociedade): ?array
    {
        if (!$sociedade) {
            return null;
        }

        return [
            'id' => $sociedade->id,
            'razao_social' => $sociedade->parte?->razao_social,
            'nome_fantasia' => $sociedade->parte?->nome_fantasia,
            'cnpj' => $sociedade->parte?->documento,
            'status' => $sociedade->status,
        ];
    }

    /**
     * O ato como um link: numero, tipo, status e a data mais avancada que ele
     * ja alcancou. Mesmo formato da listagem de sociedades (T2).
     */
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
            'data' => optional($ato->data_registro ?? $ato->data_assinatura)->toDateString()
                ?? $ato->created_at?->toDateString(),
        ];
    }
}
