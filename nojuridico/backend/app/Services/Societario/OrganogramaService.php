<?php

namespace App\Services\Societario;

use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\Societario\Sociedade;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * O organograma societario: quem participa de quem, numa DATA.
 *
 * O grafo tem duas familias de no -- `s:<sociedade_id>` para as sociedades
 * cadastradas da empresa e `p:<parte_id>` para as demais pessoas do quadro --
 * e uma aresta por participacao vigente na data, do socio para a sociedade
 * participada. Uma Parte que TAMBEM e sociedade da empresa nunca aparece nas
 * duas familias: ela e um no `s:`, senao a holding apareceria duas vezes na
 * tela, uma como caixa de empresa e outra como caixa de pessoa.
 *
 * ## O que "na data" significa aqui
 *
 * - **Arestas**: `QuadroService::posicaoNaData` -- o registro que ja tinha
 *   comecado e ainda nao tinha terminado naquele dia. E o que permite ver o
 *   quadro de 2022 sem apagar o de hoje.
 * - **Nos de sociedade**: `data_constituicao <= data` (e, quando ela e nula, o
 *   `created_at` do cadastro) mais `status = ativa`. Sao dois criterios de
 *   natureza diferente: o primeiro e temporal, o segundo e um estado ATUAL sem
 *   data. Enquanto nao existir `data_baixa`, uma sociedade marcada inativa some
 *   do organograma em qualquer data -- assumir uma data de baixa seria inventar
 *   historia. Ela continua no grafo como no de PESSOA se ainda constar como
 *   socia de alguem (ver `identificarSocio`), para nao deixar aresta orfa --
 *   mas marcada com `eh_sociedade_fora_do_grafo` e `sociedade_id`, senao a tela
 *   a desenharia como uma pessoa fisica qualquer.
 * - **Nos de pessoa**: so quem tem participacao vigente na data. Administrador
 *   que nao e socio nao vira no -- ele aparece dentro do card da sociedade.
 * - **Pendencias e proxima obrigacao**: SO quando a data e hoje. Obrigacao nao
 *   tem historico reconstruivel (nao guardamos o status que ela tinha em 2022),
 *   entao em data passada os dois campos vem `null` -- explicitamente "nao se
 *   aplica", nunca `0`, que seria afirmar que naquele dia estava tudo em dia.
 *   `proxima_obrigacao` leva `id` para o card poder linkar a ficha dela.
 */
class OrganogramaService
{
    /** Saltos maximos de um caminho no calculo da participacao indireta. */
    public const PROFUNDIDADE_MAXIMA = 10;

    /** Escala interna do bcmath: os percentuais saem com 4 casas, o produto de
     *  ate 10 fatores precisa de folga para nao truncar antes do arredondamento. */
    private const ESCALA = 12;

    /**
     * O organograma inteiro da empresa (ou o subgrafo de `raiz`) na data.
     *
     * `$raiz` ja deve ter sido conferida como sociedade DA EMPRESA pelo
     * chamador -- aqui uma raiz desconhecida devolve simplesmente um grafo
     * vazio, que e o resultado correto para "sociedade que ainda nao existia
     * nessa data".
     *
     * @return array{data_referencia: string, nos: list<array<string, mixed>>, arestas: list<array<string, mixed>>, indiretas: list<array{de: string, para: string, percentual: string}>}
     */
    public static function montar(int $empresaId, Carbon $data, ?int $raiz = null): array
    {
        $dia = $data->copy()->startOfDay();

        // Uma consulta so para as sociedades da empresa: o recorte da data sai
        // em PHP porque as que FICARAM DE FORA ainda importam -- e por elas que
        // se sabe que um no `p:` e na verdade uma sociedade fora da estrutura
        // naquela data, e nao uma pessoa fisica.
        $todas = self::sociedadesDaEmpresa($empresaId);
        $sociedades = $todas->filter(fn (Sociedade $s) => self::estavaAtivaNaData($s, $dia))->values();
        $porParte = $sociedades->keyBy('parte_id');
        $foraDoGrafo = $todas->keyBy('parte_id')->reject(fn (Sociedade $s) => $porParte->has($s->parte_id));

        $arestas = [];
        $posicoes = [];
        $pessoas = [];

        foreach ($sociedades as $sociedade) {
            $posicao = QuadroService::posicaoNaData($sociedade, $dia);
            $posicoes[$sociedade->id] = $posicao;

            foreach ($posicao['participacoes'] as $participacao) {
                [$de, $pessoa] = self::identificarSocio($participacao, $porParte);

                if ($pessoa !== null) {
                    $pessoas[$participacao->socio_parte_id] = $pessoa;
                }

                $arestas[] = [
                    'de' => $de,
                    'para' => 's:'.$sociedade->id,
                    'percentual_direto' => self::percentual((float) $participacao->percentual),
                    'quotas' => $participacao->quantidade_quotas,
                ];
            }
        }

        if ($raiz !== null) {
            $alcancaveis = self::alcancaveis($arestas, 's:'.$raiz);
            $sociedades = $sociedades->filter(fn (Sociedade $s) => isset($alcancaveis['s:'.$s->id]));
            $pessoas = array_filter($pessoas, fn ($_, $id) => isset($alcancaveis['p:'.$id]), ARRAY_FILTER_USE_BOTH);
            $arestas = array_values(array_filter(
                $arestas,
                fn (array $a) => isset($alcancaveis[$a['de']]) && isset($alcancaveis[$a['para']])
            ));
        }

        $ehHoje = $dia->isSameDay(Carbon::today());
        $sociedadeIds = $sociedades->pluck('id')->all();
        $pendencias = $ehHoje ? self::pendenciasPorSociedade($empresaId, $sociedadeIds) : [];
        $proximas = $ehHoje ? self::proximaObrigacaoPorSociedade($empresaId, $sociedadeIds) : [];

        $nos = [];

        foreach ($sociedades as $sociedade) {
            $nos[] = self::noDaSociedade(
                $sociedade,
                $posicoes[$sociedade->id],
                $ehHoje ? ($pendencias[$sociedade->id] ?? ['total' => 0, 'criticas' => 0]) : null,
                $ehHoje ? ($proximas[$sociedade->id] ?? null) : null
            );
        }

        foreach ($pessoas as $parteId => $parte) {
            $no = [
                'id' => 'p:'.$parteId,
                'tipo' => 'pessoa',
                'nome' => $parte?->nomeExibicao() ?? 'Sem nome',
                'documento' => $parte?->documento,
            ];

            // Sociedade cadastrada que nao entrou no grafo nesta data (inativa,
            // ou constituida depois) entra como no `p:` para nao deixar aresta
            // orfa -- mas MARCADA. Sem a marca ela apareceria na tela como uma
            // pessoa fisica qualquer, que e justamente a leitura errada: ela e
            // uma empresa fora da estrutura naquele dia.
            $sociedadeFora = $foraDoGrafo->get($parteId);

            if ($sociedadeFora) {
                $no['eh_sociedade_fora_do_grafo'] = true;
                $no['sociedade_id'] = (int) $sociedadeFora->id;
            }

            $nos[] = $no;
        }

        return [
            'data_referencia' => $dia->toDateString(),
            'nos' => $nos,
            'arestas' => $arestas,
            'indiretas' => self::indiretas($arestas),
        ];
    }

    // ------------------------------------------------------------------ nos

    /**
     * Todas as sociedades da empresa, com a Parte que da identidade a elas.
     *
     * @return Collection<int, Sociedade>
     */
    private static function sociedadesDaEmpresa(int $empresaId): Collection
    {
        return Sociedade::where('empresa_id', $empresaId)
            ->with('parte:id,tipo,documento,razao_social,nome_fantasia')
            ->orderBy('id')
            ->get();
    }

    /**
     * A sociedade ja existia e estava ativa na data?
     *
     * `data_constituicao` e a verdade quando existe; sem ela sobra o
     * `created_at` do cadastro, que e uma aproximacao grosseira (a sociedade
     * existe desde antes de alguem digita-la no sistema) mas e a unica data
     * disponivel -- e o efeito visivel e conservador: a sociedade so aparece a
     * partir do dia em que passou a ser conhecida.
     */
    private static function estavaAtivaNaData(Sociedade $sociedade, Carbon $dia): bool
    {
        if ($sociedade->status !== Sociedade::STATUS_ATIVA) {
            return false;
        }

        $nascimento = $sociedade->data_constituicao ?? $sociedade->created_at;

        // Sem nenhuma das duas datas nao ha como dizer que ela nao existia --
        // e a duvida joga a favor de mostrar.
        return $nascimento === null || $nascimento->copy()->startOfDay()->lte($dia);
    }

    /**
     * O id do no de origem da aresta e, quando for pessoa, a Parte dela.
     *
     * A sociedade socia vira `s:`; qualquer outra Parte vira `p:`. Sociedade
     * cadastrada mas FORA do conjunto de nos (inativa, ou ainda nao constituida
     * na data) cai no ramo `p:` de proposito: uma aresta apontando para um no
     * que nao existe deixaria o React Flow com uma seta solta.
     *
     * @param Collection<int, Sociedade> $porParte sociedades do grafo, indexadas por `parte_id`
     * @return array{0: string, 1: ?\App\Models\Parte}
     */
    private static function identificarSocio($participacao, Collection $porParte): array
    {
        $sociedadeSocia = $porParte->get($participacao->socio_parte_id);

        if ($sociedadeSocia) {
            return ['s:'.$sociedadeSocia->id, null];
        }

        return ['p:'.$participacao->socio_parte_id, $participacao->socio];
    }

    /**
     * O card da sociedade. `pendencias`/`proxima_obrigacao` chegam prontos --
     * `null` significa "nao se aplica nesta data", nao "nenhuma".
     *
     * @param array{participacoes: Collection, administracoes: Collection} $posicao
     */
    private static function noDaSociedade(
        Sociedade $sociedade,
        array $posicao,
        ?array $pendencias,
        ?array $proximaObrigacao
    ): array {
        return [
            'id' => 's:'.$sociedade->id,
            'tipo' => 'sociedade',
            'nome' => $sociedade->parte?->nomeExibicao() ?? 'Sem nome',
            'documento' => $sociedade->parte?->documento,
            'capital_social' => $sociedade->capital_social,
            'qtd_socios' => $posicao['participacoes']->count(),
            'administradores' => $posicao['administracoes']
                ->map(fn ($administracao) => [
                    'nome' => $administracao->pessoa?->nomeExibicao() ?? 'Sem nome',
                    'cargo' => $administracao->cargo,
                ])
                ->values()
                ->all(),
            'pendencias' => $pendencias,
            'proxima_obrigacao' => $proximaObrigacao,
        ];
    }

    // ---------------------------------------------------------- obrigacoes

    /**
     * Total de obrigacoes abertas e quantas ja estao no vermelho, por
     * sociedade, em UMA consulta agregada.
     *
     * `criticas` e o espelho em SQL de "criticidade `vencida` ou `critica`" --
     * a mesma conta da visao geral, com as constantes compartilhadas para os
     * dois degraus nao andarem separados.
     *
     * @param list<int> $sociedadeIds
     * @return array<int, array{total: int, criticas: int}>
     */
    private static function pendenciasPorSociedade(int $empresaId, array $sociedadeIds): array
    {
        if ($sociedadeIds === []) {
            return [];
        }

        $limiteCritico = Carbon::today()->addDays(ObrigacaoSocietaria::DIAS_CRITICA)->toDateString();

        return ObrigacaoSocietaria::where('empresa_id', $empresaId)
            ->whereIn('sociedade_id', $sociedadeIds)
            ->abertas()
            ->selectRaw(
                'sociedade_id, COUNT(*) as total, '
                .'SUM(CASE WHEN data_limite IS NOT NULL AND data_limite <= ? THEN 1 ELSE 0 END) as criticas',
                [$limiteCritico]
            )
            ->groupBy('sociedade_id')
            ->get()
            ->mapWithKeys(fn ($linha) => [
                (int) $linha->sociedade_id => [
                    'total' => (int) $linha->total,
                    'criticas' => (int) $linha->criticas,
                ],
            ])
            ->all();
    }

    /**
     * A obrigacao aberta de vencimento mais proximo de cada sociedade -- as
     * vencidas na frente, que sao as que a tela precisa gritar.
     *
     * Uma consulta ordenada para todas as sociedades e o corte por sociedade em
     * PHP: um `MIN` correlacionado por sociedade custaria uma consulta por card.
     *
     * O `id` viaja junto porque o card do organograma linka para
     * `/societario/obrigacoes/{id}`: sem ele a tela teria de procurar a
     * obrigacao pelo titulo, que nao e chave de nada.
     *
     * @param list<int> $sociedadeIds
     * @return array<int, array{id: int, titulo: string, data_limite: string}>
     */
    private static function proximaObrigacaoPorSociedade(int $empresaId, array $sociedadeIds): array
    {
        if ($sociedadeIds === []) {
            return [];
        }

        $proximas = [];

        $obrigacoes = ObrigacaoSocietaria::where('empresa_id', $empresaId)
            ->whereIn('sociedade_id', $sociedadeIds)
            ->abertas()
            ->whereNotNull('data_limite')
            ->orderBy('data_limite')
            ->orderBy('id')
            ->get(['id', 'sociedade_id', 'titulo', 'data_limite']);

        foreach ($obrigacoes as $obrigacao) {
            $sociedadeId = (int) $obrigacao->sociedade_id;

            if (isset($proximas[$sociedadeId])) {
                continue;
            }

            $proximas[$sociedadeId] = [
                'id' => (int) $obrigacao->id,
                'titulo' => $obrigacao->titulo,
                'data_limite' => $obrigacao->data_limite?->toDateString(),
            ];
        }

        return $proximas;
    }

    // ------------------------------------------------------------ subgrafo

    /**
     * Os nos alcancaveis DESCENDO a partir de `$raiz` (ela inclusa).
     *
     * Descer e seguir a aresta no sentido socio -> participada: o recorte por
     * raiz responde "o que esta sociedade controla", nao "quem a controla" --
     * por isso os socios diretos dela ficam de fora.
     *
     * @param list<array{de: string, para: string}> $arestas
     * @return array<string, true>
     */
    private static function alcancaveis(array $arestas, string $raiz): array
    {
        $saidas = [];

        foreach ($arestas as $aresta) {
            $saidas[$aresta['de']][] = $aresta['para'];
        }

        $vistos = [$raiz => true];
        $fila = [$raiz];

        while ($fila) {
            $atual = array_shift($fila);

            foreach ($saidas[$atual] ?? [] as $proximo) {
                if (!isset($vistos[$proximo])) {
                    $vistos[$proximo] = true;
                    $fila[] = $proximo;
                }
            }
        }

        return $vistos;
    }

    // ------------------------------------------------------------ indiretas

    /**
     * A participacao INDIRETA de cada par (origem, destino) ligado por 2 ou
     * mais saltos.
     *
     * Regra: o percentual de um caminho e o produto dos percentuais das
     * arestas, e caminhos distintos entre o mesmo par SOMAM (quem detem 50% de
     * B e 50% de C, que detem 40% e 60% de D, detem 50% de D). O caminho direto
     * nao entra -- ele ja e uma aresta; o front soma direto + indireta quando
     * quer o total.
     *
     * Duas guardas seguram o que seria uma busca infinita: participacao
     * cruzada (A socia de B que e socia de A) e um CICLO, e caminho que
     * revisita um no que ja esta nele para ali -- se nao parasse, cada volta
     * multiplicaria de novo o mesmo percentual e a resposta cresceria sem
     * limite; e nenhum caminho passa de PROFUNDIDADE_MAXIMA saltos, teto para o
     * numero de caminhos simples num grafo denso.
     *
     * Aritmetica em bcmath, nao em float: um organograma real encadeia
     * dizimas (33,3333%) e o erro do binario apareceria na quarta casa que a
     * tela mostra.
     *
     * @param list<array{de: string, para: string, percentual_direto: string}> $arestas
     * @return list<array{de: string, para: string, percentual: string}>
     */
    public static function indiretas(array $arestas): array
    {
        $saidas = [];

        foreach ($arestas as $aresta) {
            $saidas[$aresta['de']][] = [
                'para' => $aresta['para'],
                // Fracao, nao percentual: multiplicar percentuais direto daria
                // 80 x 70 = 5600.
                'fator' => bcdiv((string) $aresta['percentual_direto'], '100', self::ESCALA),
            ];
        }

        $somas = [];

        foreach (array_keys($saidas) as $origem) {
            self::caminhar($saidas, $origem, $origem, '1', [$origem => true], 0, $somas);
        }

        ksort($somas);
        $indiretas = [];

        foreach ($somas as $origem => $destinos) {
            ksort($destinos);

            foreach ($destinos as $destino => $fator) {
                $indiretas[] = [
                    'de' => $origem,
                    'para' => $destino,
                    'percentual' => self::percentual((float) bcmul($fator, '100', self::ESCALA)),
                ];
            }
        }

        return $indiretas;
    }

    /**
     * Um passo da busca em profundidade por caminhos simples.
     *
     * @param array<string, list<array{para: string, fator: string}>> $saidas
     * @param array<string, true> $noCaminho
     * @param array<string, array<string, string>> $somas
     */
    private static function caminhar(
        array $saidas,
        string $origem,
        string $atual,
        string $fator,
        array $noCaminho,
        int $saltos,
        array &$somas
    ): void {
        if ($saltos >= self::PROFUNDIDADE_MAXIMA) {
            return;
        }

        foreach ($saidas[$atual] ?? [] as $aresta) {
            $proximo = $aresta['para'];

            if (isset($noCaminho[$proximo])) {
                continue;
            }

            $acumulado = bcmul($fator, $aresta['fator'], self::ESCALA);
            $percorridos = $saltos + 1;

            if ($percorridos >= 2) {
                $somas[$origem][$proximo] = bcadd(
                    $somas[$origem][$proximo] ?? '0',
                    $acumulado,
                    self::ESCALA
                );
            }

            self::caminhar(
                $saidas,
                $origem,
                $proximo,
                $acumulado,
                $noCaminho + [$proximo => true],
                $percorridos,
                $somas
            );
        }
    }

    /** O percentual como a API o devolve: string com as 4 casas do `decimal(8,4)`. */
    private static function percentual(float $valor): string
    {
        return number_format($valor, 4, '.', '');
    }
}
