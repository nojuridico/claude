<?php

namespace App\Services\Societario;

use App\Models\ActivityLog;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\Societario\RegraSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\User;
use App\Models\UserEmpresa;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * O motor de obrigacoes (secao 9 da spec): le a regra da sociedade e cria as
 * obrigacoes das competencias que ainda nao existem.
 *
 * Duas propriedades mandam no desenho:
 *
 * 1. **Idempotencia.** O comando roda todo dia. A chave e
 *    `(sociedade_id, tipo, competencia)` -- o mesmo unique do banco --, e a
 *    checagem inclui obrigacao CANCELADA e CONCLUIDA: a competencia que alguem
 *    ja resolveu (ou dispensou) nao volta amanha pela porta dos fundos.
 * 2. **Nada e alterado.** O motor so cria. Mudar a regra (periodicidade, prazo,
 *    horizonte) muda o que vai ser gerado dali para frente; o que ja nasceu
 *    pertence a quem esta tocando a obrigacao.
 *
 * `gerar()` e `previa()` usam a MESMA funcao de calculo (`planejar()`): a tela
 * de Regras nao pode prometer uma coisa e o comando gerar outra.
 *
 * A `competencia` e SEMPRE preenchida (`AAAA` no que e anual, `AAAA-MM` no que
 * e periodico). Sem ela o unique do banco nao vale (NULL nao colide com NULL) e
 * a trava de `tipo` imutavel da tarefa 2 fica sem apoio.
 *
 * A excecao e `renovacao_mandato`, cuja competencia e
 * `AAAA-MM/adm{administracao_id}`: o que se renova nao e o mes, e o mandato de
 * UMA pessoa. Dois administradores da mesma sociedade terminando no mesmo mes
 * sao duas obrigacoes distintas, e sem o id na chave a segunda seria tratada
 * para sempre como "ja existe" -- invisivel no sino, no digest, na lista, no
 * calendario e no organograma.
 */
class ObrigacaoGeradorService
{
    /**
     * Quantos meses para tras a janela olha.
     *
     * Nao e simetrico com o horizonte de proposito: obrigacao vencida ha pouco
     * ainda precisa aparecer (o exercicio fechado que ninguem aprovou e
     * justamente o que a tela tem de cobrar), mas ressuscitar anos antigos numa
     * empresa que acabou de cadastrar a sociedade encheria a agenda de passado.
     */
    public const RETROSPECTIVA_MESES = 12;

    /** As demonstracoes vencem este tanto de dias antes da aprovacao (spec). */
    public const DIAS_ANTES_DA_APROVACAO = 30;

    private const MMDD_INICIO_PADRAO = '01-01';

    private const MMDD_FIM_PADRAO = '12-31';

    /** Sem `strftime`/locale: o nome do mes e conteudo, nao configuracao. */
    private const MESES = [
        1 => 'janeiro', 2 => 'fevereiro', 3 => 'março', 4 => 'abril',
        5 => 'maio', 6 => 'junho', 7 => 'julho', 8 => 'agosto',
        9 => 'setembro', 10 => 'outubro', 11 => 'novembro', 12 => 'dezembro',
    ];

    /** Como cada periodicidade se chama no titulo da reuniao de conselho. */
    private const ROTULO_DO_PERIODO = [
        RegraSocietaria::PERIODICIDADE_BIMESTRAL => 'bimestre',
        RegraSocietaria::PERIODICIDADE_TRIMESTRAL => 'trimestre',
        RegraSocietaria::PERIODICIDADE_SEMESTRAL => 'semestre',
    ];

    /** Cargo por extenso -- `outro` cai na descricao livre da administracao. */
    private const ROTULO_DO_CARGO = [
        AdministracaoSocietaria::CARGO_ADMINISTRADOR => 'administrador',
        AdministracaoSocietaria::CARGO_DIRETOR => 'diretor',
        AdministracaoSocietaria::CARGO_DIRETOR_PRESIDENTE => 'diretor-presidente',
        AdministracaoSocietaria::CARGO_CONSELHEIRO => 'conselheiro',
        AdministracaoSocietaria::CARGO_PRESIDENTE_CONSELHO => 'presidente do conselho',
        AdministracaoSocietaria::CARGO_PROCURADOR => 'procurador',
    ];

    // --------------------------------------------------------------- portas

    /**
     * Cria o que falta e devolve SO o que foi criado nesta passada.
     *
     * Sem regra salva nao gera nada: "sociedade sem regra" e "sociedade que o
     * usuario ainda nao configurou", e adivinhar a configuracao dela encheria a
     * agenda de compromissos que ninguem pediu. (A `previa()` faz o contrario
     * de proposito -- ver la.)
     *
     * @return Collection<int, ObrigacaoSocietaria>
     */
    public static function gerar(Sociedade $sociedade, ?Carbon $hoje = null, ?User $usuario = null): Collection
    {
        $regra = $sociedade->regra;

        if (! $regra) {
            return collect();
        }

        $usuario ??= self::autorPara($sociedade);

        if (! $usuario) {
            return collect();
        }

        $criadas = collect();

        foreach (self::planejar($sociedade, $regra, self::normalizarHoje($hoje)) as $candidato) {
            if ($candidato['ja_existe']) {
                continue;
            }

            $criadas->push(ObrigacaoService::criar(
                $sociedade,
                [
                    'tipo' => $candidato['tipo'],
                    'titulo' => $candidato['titulo'],
                    'descricao' => $candidato['descricao'],
                    'data_limite' => $candidato['data_limite'],
                    'competencia' => $candidato['competencia'],
                    'recorrencia' => $candidato['recorrencia'],
                    'regra_origem_id' => $regra->id,
                    'administracao_id' => $candidato['administracao_id'],
                ],
                $usuario,
                ObrigacaoSocietaria::ORIGEM_REGRA
            ));
        }

        return $criadas;
    }

    /**
     * O plano, sem gravar nada -- o que a tela de Regras mostra em "proximas
     * competencias".
     *
     * Devolve o plano INTEIRO, com `ja_existe` dizendo o que ja foi gerado.
     * Esconder o que existe faria a prévia ficar vazia logo depois de rodar o
     * motor, que e exatamente quando o usuario quer conferir o resultado.
     *
     * Sem regra salva, calcula com os padroes da plataforma: aqui a pergunta e
     * "o que eu ganho se salvar isto?", e responder com uma lista vazia seria
     * inutil.
     *
     * @return list<array<string, mixed>>
     */
    public static function previa(Sociedade $sociedade, ?Carbon $hoje = null): array
    {
        $regra = $sociedade->regra ?: new RegraSocietaria([
            'empresa_id' => $sociedade->empresa_id,
            'sociedade_id' => $sociedade->id,
        ]);

        return array_map(
            static fn (array $c) => [
                'tipo' => $c['tipo'],
                'competencia' => $c['competencia'],
                'titulo' => $c['titulo'],
                'descricao' => $c['descricao'],
                'data_limite' => $c['data_limite'],
                'recorrencia' => $c['recorrencia'],
                'administracao_id' => $c['administracao_id'],
                'ja_existe' => $c['ja_existe'],
            ],
            self::planejar($sociedade, $regra, self::normalizarHoje($hoje))
        );
    }

    /**
     * Quem assina as obrigacoes quando ninguem esta logado (o comando diario).
     *
     * Ordem: o owner da empresa; quem criou a sociedade (pela trilha de
     * auditoria, se ainda tem vinculo ativo); qualquer usuario ativo da
     * empresa. Empresa sem nenhum usuario ativo devolve null e o chamador pula
     * a sociedade -- `ObrigacaoService::criar()` exige um `User`, e inventar um
     * autor seria pior do que nao gerar.
     */
    public static function autorPara(Sociedade $sociedade): ?User
    {
        $empresaId = (int) $sociedade->empresa_id;

        $ativos = UserEmpresa::where('empresa_id', $empresaId)
            ->where(fn ($q) => $q->where('ativo', true)->orWhereNull('ativo'))
            ->orderBy('id')
            ->get();

        if ($ativos->isEmpty()) {
            return null;
        }

        $owner = $ativos->firstWhere('is_owner', true);
        if ($owner) {
            return User::find($owner->user_id);
        }

        // `whereNotNull('user_id')`: a trilha tambem registra criacao feita por
        // comando ou seeder, sem usuario. Uma linha dessas na frente nao pode
        // esconder o criador de carne e osso que veio depois.
        $criadorId = ActivityLog::where('entidade', 'Sociedade')
            ->where('entidade_id', $sociedade->id)
            ->where('acao', ActivityLog::ACAO_CREATED)
            ->whereNotNull('user_id')
            ->orderBy('id')
            ->value('user_id');

        if ($criadorId && $ativos->contains('user_id', $criadorId)) {
            return User::find($criadorId);
        }

        return User::find($ativos->first()->user_id);
    }

    // ------------------------------------------------------------- calculo

    /**
     * A fonte unica de verdade do motor: todos os candidatos da janela, cada um
     * ja marcado com `ja_existe`.
     *
     * @return list<array<string, mixed>>
     */
    private static function planejar(Sociedade $sociedade, RegraSocietaria $regra, Carbon $hoje): array
    {
        $inicioJanela = $hoje->copy()->subMonthsNoOverflow(self::RETROSPECTIVA_MESES);
        $fimJanela = $hoje->copy()->addMonthsNoOverflow($regra->horizonteEfetivo());

        $candidatos = [];

        foreach (self::exerciciosNaJanela($sociedade, $inicioJanela, $fimJanela) as $exercicio) {
            array_push($candidatos, ...self::doExercicio($regra, $exercicio, $inicioJanela, $fimJanela));
        }

        array_push($candidatos, ...self::renovacoesDeMandato($sociedade, $hoje, $fimJanela));

        return self::marcarExistentes($sociedade, $candidatos);
    }

    /**
     * Os exercicios sociais cujo FIM cai na janela.
     *
     * O fim e o marco porque e dele que nascem os prazos: aprovar contas e
     * publicar demonstracoes sao consequencias do exercicio encerrado.
     *
     * @return list<array{ano: int, inicio: Carbon, fim: Carbon}>
     */
    private static function exerciciosNaJanela(Sociedade $sociedade, Carbon $inicioJanela, Carbon $fimJanela): array
    {
        $mmddInicio = self::mmdd($sociedade->exercicio_inicio, self::MMDD_INICIO_PADRAO);
        $mmddFim = self::mmdd($sociedade->exercicio_fim, self::MMDD_FIM_PADRAO);

        $exercicios = [];

        for ($ano = $inicioJanela->year - 1; $ano <= $fimJanela->year + 1; $ano++) {
            $fim = self::dataDoAno($mmddFim, $ano);

            if ($fim->lt($inicioJanela) || $fim->gt($fimJanela)) {
                continue;
            }

            // Exercicio que atravessa o ano civil (ex.: 01-07 a 06-30) comeca no
            // ano anterior ao do fim.
            $inicio = self::dataDoAno($mmddInicio, $mmddInicio <= $mmddFim ? $ano : $ano - 1);

            $exercicios[] = ['ano' => $ano, 'inicio' => $inicio, 'fim' => $fim];
        }

        return $exercicios;
    }

    /**
     * Aprovacao de contas, demonstracoes e reunioes de conselho de UM exercicio.
     *
     * @param array{ano: int, inicio: Carbon, fim: Carbon} $exercicio
     * @return list<array<string, mixed>>
     */
    private static function doExercicio(
        RegraSocietaria $regra,
        array $exercicio,
        Carbon $inicioJanela,
        Carbon $fimJanela
    ): array {
        $candidatos = [];

        $ano = $exercicio['ano'];
        $competencia = (string) $ano;
        $fimFormatado = $exercicio['fim']->format('d/m/Y');

        // O prazo da aprovacao e calculado mesmo quando a aprovacao esta
        // desligada: as demonstracoes se posicionam em relacao a ele.
        $limiteAprovacao = $exercicio['fim']->copy()
            ->addMonthsNoOverflow(max(1, (int) $regra->prazo_aprovacao_contas_meses));

        if ($regra->aprovacao_contas_obrigatoria) {
            $candidatos[] = self::candidato(
                ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS,
                $competencia,
                "Aprovação de Contas do Exercício {$ano}",
                "Aprovar as contas do exercício social encerrado em {$fimFormatado}, "
                    . 'dentro do prazo previsto nas regras da sociedade.',
                $limiteAprovacao,
                ObrigacaoSocietaria::RECORRENCIA_ANUAL
            );
        }

        if ($regra->gerar_demonstracoes_financeiras) {
            $candidatos[] = self::candidato(
                ObrigacaoSocietaria::TIPO_DEMONSTRACOES_FINANCEIRAS,
                $competencia,
                "Demonstrações Financeiras do Exercício {$ano}",
                "Levantar e revisar as demonstrações financeiras do exercício encerrado em {$fimFormatado}, "
                    . 'com antecedência de ' . self::DIAS_ANTES_DA_APROVACAO . ' dias sobre a aprovação de contas.',
                $limiteAprovacao->copy()->subDays(self::DIAS_ANTES_DA_APROVACAO),
                ObrigacaoSocietaria::RECORRENCIA_ANUAL
            );
        }

        array_push($candidatos, ...self::reunioesDeConselho($regra, $exercicio, $inicioJanela, $fimJanela));

        return $candidatos;
    }

    /**
     * As reunioes de conselho do exercicio, no passo da periodicidade.
     *
     * Os periodos correm a partir do INICIO do exercicio (nao de janeiro): numa
     * sociedade com exercicio de julho a junho, o "1o trimestre" e julho-setembro.
     * O prazo de cada uma e o ultimo dia do seu periodo.
     *
     * @param array{ano: int, inicio: Carbon, fim: Carbon} $exercicio
     * @return list<array<string, mixed>>
     */
    private static function reunioesDeConselho(
        RegraSocietaria $regra,
        array $exercicio,
        Carbon $inicioJanela,
        Carbon $fimJanela
    ): array {
        if (! $regra->possui_conselho) {
            return [];
        }

        $passo = RegraSocietaria::MESES_POR_PERIODICIDADE[$regra->periodicidade_conselho] ?? null;

        if (! $passo) {
            return [];
        }

        $candidatos = [];

        for ($indice = 0; $indice * $passo < 12; $indice++) {
            $inicioPeriodo = $exercicio['inicio']->copy()->addMonthsNoOverflow($indice * $passo);
            $fimPeriodo = $inicioPeriodo->copy()->addMonthsNoOverflow($passo)->subDay();

            if ($fimPeriodo->lt($inicioJanela) || $fimPeriodo->gt($fimJanela)) {
                continue;
            }

            $rotulo = self::rotuloDoPeriodo($regra->periodicidade_conselho, $indice, $inicioPeriodo, $exercicio['ano']);

            $candidatos[] = self::candidato(
                ObrigacaoSocietaria::TIPO_REUNIAO_CONSELHO,
                $inicioPeriodo->format('Y-m'),
                "Reunião de Conselho — {$rotulo}",
                "Reunião do conselho referente a {$rotulo}, no exercício social encerrado em "
                    . $exercicio['fim']->format('d/m/Y') . '.',
                $fimPeriodo,
                $regra->periodicidade_conselho
            );
        }

        return $candidatos;
    }

    /**
     * Renovacao de mandato: uma por administracao VIGENTE cujo `data_fim` cai
     * entre hoje e o fim do horizonte.
     *
     * A janela aqui comeca em HOJE, nao 12 meses atras: mandato que ja venceu
     * ou foi encerrado nao se renova retroativamente -- o que se faz e nomear
     * de novo, e isso e um ato, nao uma obrigacao vencida.
     *
     * A competencia carrega o id da administracao (`AAAA-MM/adm12`) porque a
     * unidade aqui e o mandato, nao o mes: dois administradores que terminam
     * em junho precisam de duas obrigacoes, cada uma com a sua deliberacao.
     *
     * @return list<array<string, mixed>>
     */
    private static function renovacoesDeMandato(Sociedade $sociedade, Carbon $hoje, Carbon $fimJanela): array
    {
        $administracoes = AdministracaoSocietaria::where('sociedade_id', $sociedade->id)
            ->vigentes()
            ->whereNotNull('data_fim')
            ->whereDate('data_fim', '>=', $hoje->toDateString())
            ->whereDate('data_fim', '<=', $fimJanela->toDateString())
            ->with('pessoa')
            ->orderBy('data_fim')
            ->orderBy('id')
            ->get();

        $candidatos = [];

        foreach ($administracoes as $administracao) {
            $fim = $administracao->data_fim->copy();
            $nome = $administracao->pessoa?->nomeExibicao() ?: 'administrador sem nome';
            $cargo = self::rotuloDoCargo($administracao);

            $candidatos[] = self::candidato(
                ObrigacaoSocietaria::TIPO_RENOVACAO_MANDATO,
                $fim->format('Y-m') . '/adm' . $administracao->id,
                "Renovação de mandato — {$nome} ({$cargo})",
                "O mandato de {$nome} como {$cargo} termina em " . $fim->format('d/m/Y')
                    . '. Delibere a recondução ou a nova nomeação antes dessa data.',
                $fim,
                ObrigacaoSocietaria::RECORRENCIA_NENHUMA,
                (int) $administracao->id
            );
        }

        return $candidatos;
    }

    // ------------------------------------------------------------ auxiliares

    /** @return array<string, mixed> */
    private static function candidato(
        string $tipo,
        string $competencia,
        string $titulo,
        string $descricao,
        Carbon $dataLimite,
        string $recorrencia,
        ?int $administracaoId = null
    ): array {
        return [
            'tipo' => $tipo,
            'competencia' => $competencia,
            'titulo' => mb_substr($titulo, 0, 200),
            'descricao' => $descricao,
            'data_limite' => $dataLimite->toDateString(),
            'recorrencia' => $recorrencia,
            'administracao_id' => $administracaoId,
            'ja_existe' => false,
        ];
    }

    /**
     * Marca o que ja existe -- inclusive cancelada e concluida.
     *
     * A chave repetida DENTRO do mesmo plano tambem e marcada: o unique do
     * banco so admite uma linha por chave, e um plano que a repetisse estouraria
     * a geracao inteira em vez de gerar o resto. Ganha o primeiro da ordem em
     * que o plano foi montado; os demais aparecem na previa como "ja existe".
     * Hoje isso e so uma rede -- a competencia da renovacao de mandato carrega
     * o id da administracao, entao dois mandatos no mesmo mes nao colidem mais.
     *
     * @param list<array<string, mixed>> $candidatos
     * @return list<array<string, mixed>>
     */
    private static function marcarExistentes(Sociedade $sociedade, array $candidatos): array
    {
        if ($candidatos === []) {
            return [];
        }

        $existentes = ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->whereNotNull('competencia')
            ->get(['tipo', 'competencia'])
            ->map(fn ($o) => $o->tipo . '|' . $o->competencia)
            ->flip();

        $vistos = [];

        foreach ($candidatos as $indice => $candidato) {
            $chave = $candidato['tipo'] . '|' . $candidato['competencia'];

            $candidatos[$indice]['ja_existe'] = $existentes->has($chave) || isset($vistos[$chave]);
            $vistos[$chave] = true;
        }

        return $candidatos;
    }

    private static function normalizarHoje(?Carbon $hoje): Carbon
    {
        return ($hoje ? $hoje->copy() : Carbon::today())->startOfDay();
    }

    /** `MM-DD` valido, ou o padrao. O banco guarda string, nao data. */
    private static function mmdd(?string $valor, string $padrao): string
    {
        if (! is_string($valor) || ! preg_match('/^(\d{2})-(\d{2})$/', $valor, $partes)) {
            return $padrao;
        }

        $mes = (int) $partes[1];
        $dia = (int) $partes[2];

        return ($mes >= 1 && $mes <= 12 && $dia >= 1 && $dia <= 31) ? $valor : $padrao;
    }

    /**
     * `MM-DD` + ano = data. O dia e limitado ao tamanho do mes: sociedade com
     * exercicio fechando em 29-02 nao pode virar 01/03 em ano comum.
     */
    private static function dataDoAno(string $mmdd, int $ano): Carbon
    {
        [$mes, $dia] = array_map('intval', explode('-', $mmdd));

        $data = Carbon::create($ano, $mes, 1, 0, 0, 0);

        return $data->day(min($dia, $data->daysInMonth));
    }

    /** "1º trimestre/2026", "janeiro/2026", "exercício 2026". */
    private static function rotuloDoPeriodo(
        string $periodicidade,
        int $indice,
        Carbon $inicioPeriodo,
        int $anoDoExercicio
    ): string {
        if ($periodicidade === RegraSocietaria::PERIODICIDADE_MENSAL) {
            return self::MESES[$inicioPeriodo->month] . '/' . $inicioPeriodo->year;
        }

        if ($periodicidade === RegraSocietaria::PERIODICIDADE_ANUAL) {
            return "exercício {$anoDoExercicio}";
        }

        $rotulo = self::ROTULO_DO_PERIODO[$periodicidade] ?? 'período';

        return ($indice + 1) . "º {$rotulo}/" . $inicioPeriodo->year;
    }

    private static function rotuloDoCargo(AdministracaoSocietaria $administracao): string
    {
        if ($administracao->cargo === AdministracaoSocietaria::CARGO_OUTRO) {
            return $administracao->cargo_descricao ?: 'administrador';
        }

        return self::ROTULO_DO_CARGO[$administracao->cargo] ?? $administracao->cargo;
    }
}
