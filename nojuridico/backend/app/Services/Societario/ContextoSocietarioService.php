<?php

namespace App\Services\Societario;

use App\Models\Parte;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\AtoDocumento;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Services\Documentos\ExtratorDeTexto;
use Illuminate\Support\Facades\Storage;

/**
 * O RETRATO da sociedade que a geracao de documentos consome (C5, §16).
 *
 * Este servico nao fala com IA nenhuma: ele so le o banco e o disco e devolve
 * texto ja formatado em pt-BR. Quem monta prompt e chama modelo sao as tarefas
 * 3 a 5; aqui fica a fonte unica do que elas podem contar como verdade.
 *
 * ## A regra que tudo aqui protege: SO O VIGENTE
 *
 * Historico nao entra no contexto. Participacao encerrada ou administrador
 * destituido no meio do quadro fariam a IA propor alteracao sobre um retrato
 * falso -- e a fatia A inteira existe para que a posicao societaria so mude por
 * validacao humana. As duas nocoes de "vigente" NAO sao iguais (ver
 * QuadroService):
 *
 * - **Participacao**: `status = vigente` <=> `data_fim IS NULL`. Os dois
 *   filtros sao aplicados de proposito -- a invariante e do banco, e uma linha
 *   que a violasse por qualquer motivo nao pode entrar num contrato.
 * - **Administracao**: so o `status`. `data_fim` ali pode ser a data PREVISTA
 *   do fim do mandato e conviver com `vigente` (e o que a fatia B usa para
 *   "renovacao de mandato"); filtrar por ela tiraria do contexto quem ainda
 *   administra a sociedade.
 *
 * ## Sociedade sem versao validada
 *
 * `versao_vigente` volta **null**, e null aqui e informacao ("nao ha base"),
 * nao ausencia de resposta: a tarefa 3 recusa gerar exatamente nesse caso, com
 * explicacao, porque gerar sem base violaria o §22 (toda geracao declara qual
 * versao usou).
 */
class ContextoSocietarioService
{
    /** O mesmo teto do `analisar_arquivo`: 12000 caracteres de documento-base. */
    public const LIMITE_TEXTO = 12000;

    /** Aviso de corte -- cabe DENTRO do limite, nao alem dele. */
    private const MARCADOR_DE_CORTE = "\n\n[texto truncado]";

    /**
     * Ate onde o corte pode recuar procurando uma fronteira decente. Cortar no
     * caractere 12000 cru parte a clausula no meio, e meia clausula e pior que
     * clausula a menos: a IA "completa" o que falta.
     */
    private const JANELA_DE_FRONTEIRA = 800;

    /** Disco dos documentos do ato (o mesmo do AtoDocumentoController). */
    private const DISCO = 'public';

    /**
     * A extracao de DOCX/PDF em si (`textoDeDocx`, `textoDePdf`,
     * `temFonteCidSemToUnicode`) mora em `ExtratorDeTexto` -- compartilhada
     * com `TextoDocumentoService` (Camada 0 da IA que le e busca dentro dos
     * documentos). Este servico so delega, sem mudar comportamento: chama
     * sempre sem marcadores de pagina, exatamente como antes da mudanca.
     */
    private ExtratorDeTexto $extrator;

    /** Quantos atos anteriores acompanham o contexto. */
    private const ULTIMOS_ATOS = 5;

    /** Os tipos que `campos_deliberacao` do catalogo pode usar. */
    public const TIPOS_DE_CAMPO = [
        'texto',
        'texto_longo',
        'data',
        'numero',
        'moeda',
        'percentual',
        'booleano',
        'selecao',
    ];

    private const ROTULOS_TIPO_SOCIETARIO = [
        Sociedade::TIPO_LTDA => 'Sociedade Empresária Limitada',
        Sociedade::TIPO_SA => 'Sociedade Anônima',
        Sociedade::TIPO_EIRELI => 'EIRELI',
        Sociedade::TIPO_SLU => 'Sociedade Limitada Unipessoal',
        Sociedade::TIPO_SIMPLES => 'Sociedade Simples',
        Sociedade::TIPO_OUTRO => 'Outro',
    ];

    private const ROTULOS_TIPO_ATO = [
        AtoSocietario::TIPO_CONSTITUICAO => 'Constituição',
        AtoSocietario::TIPO_ALTERACAO_CONTRATUAL => 'Alteração contratual',
        AtoSocietario::TIPO_ATA_REUNIAO => 'Ata de reunião de sócios',
        AtoSocietario::TIPO_ASSEMBLEIA => 'Assembleia',
        AtoSocietario::TIPO_AUMENTO_CAPITAL => 'Aumento de capital',
        AtoSocietario::TIPO_REDUCAO_CAPITAL => 'Redução de capital',
        AtoSocietario::TIPO_CESSAO_QUOTAS => 'Cessão de quotas',
        AtoSocietario::TIPO_NOMEACAO_DESTITUICAO => 'Nomeação ou destituição de administrador',
        AtoSocietario::TIPO_TRANSFORMACAO => 'Transformação',
        AtoSocietario::TIPO_INCORPORACAO => 'Incorporação',
        AtoSocietario::TIPO_FUSAO => 'Fusão',
        AtoSocietario::TIPO_CISAO => 'Cisão',
        AtoSocietario::TIPO_DISSOLUCAO => 'Dissolução',
        AtoSocietario::TIPO_DISTRIBUICAO_LUCROS => 'Distribuição de lucros',
        AtoSocietario::TIPO_APROVACAO_CONTAS => 'Aprovação de contas',
        AtoSocietario::TIPO_OUTRO => 'Outro',
    ];

    private const ROTULOS_STATUS_ATO = [
        AtoSocietario::STATUS_RASCUNHO => 'Rascunho',
        AtoSocietario::STATUS_EM_PREPARACAO => 'Em preparação',
        AtoSocietario::STATUS_EM_REVISAO => 'Em revisão',
        AtoSocietario::STATUS_AGUARDANDO_ASSINATURA => 'Aguardando assinatura',
        AtoSocietario::STATUS_ASSINADO => 'Assinado',
        AtoSocietario::STATUS_AGUARDANDO_REGISTRO => 'Aguardando registro',
        AtoSocietario::STATUS_REGISTRADO => 'Registrado',
        AtoSocietario::STATUS_CONCLUIDO => 'Concluído',
        AtoSocietario::STATUS_CANCELADO => 'Cancelado',
    ];

    private const ROTULOS_CARGO = [
        AdministracaoSocietaria::CARGO_ADMINISTRADOR => 'Administrador',
        AdministracaoSocietaria::CARGO_DIRETOR => 'Diretor',
        AdministracaoSocietaria::CARGO_DIRETOR_PRESIDENTE => 'Diretor-presidente',
        AdministracaoSocietaria::CARGO_CONSELHEIRO => 'Conselheiro',
        AdministracaoSocietaria::CARGO_PRESIDENTE_CONSELHO => 'Presidente do conselho',
        AdministracaoSocietaria::CARGO_PROCURADOR => 'Procurador',
        AdministracaoSocietaria::CARGO_OUTRO => 'Outro',
    ];

    private const ROTULOS_REPRESENTACAO = [
        AdministracaoSocietaria::REPRESENTACAO_ISOLADA => 'Isolada',
        AdministracaoSocietaria::REPRESENTACAO_CONJUNTA => 'Conjunta',
        AdministracaoSocietaria::REPRESENTACAO_CONJUNTA_COM_PROCURADOR => 'Conjunta com procurador',
        AdministracaoSocietaria::REPRESENTACAO_OUTRA => 'Outra',
    ];

    /**
     * `$extrator` opcional para nao exigir DI de quem sempre construiu este
     * servico com `new ContextoSocietarioService()` (inclusive a suite de
     * testes) -- `ExtratorDeTexto` nao tem dependencia nenhuma, entao criar
     * uma instancia propria aqui e tao barato quanto injetar.
     */
    public function __construct(?ExtratorDeTexto $extrator = null)
    {
        $this->extrator = $extrator ?? new ExtratorDeTexto();
    }

    // ------------------------------------------------------------- contexto

    /**
     * O retrato completo da sociedade, ja em pt-BR e pronto para virar prompt.
     *
     * @return array{
     *     sociedade: array<string, mixed>,
     *     quadro: array<int, array<string, mixed>>,
     *     administracao: array<int, array<string, mixed>>,
     *     versao_vigente: array<string, mixed>|null,
     *     ultimos_atos: array<int, array<string, mixed>>
     * }
     */
    public function paraSociedade(Sociedade $sociedade): array
    {
        return [
            'sociedade' => $this->dadosDaSociedade($sociedade),
            'quadro' => $this->quadroVigente($sociedade),
            'administracao' => $this->administracaoVigente($sociedade),
            'versao_vigente' => $this->versaoVigente($sociedade),
            'ultimos_atos' => $this->ultimosAtos($sociedade),
        ];
    }

    /** @return array<string, mixed> */
    private function dadosDaSociedade(Sociedade $sociedade): array
    {
        $parte = $sociedade->parte;

        return [
            'razao_social' => $parte?->razao_social,
            'nome_fantasia' => $parte?->nome_fantasia,
            'cnpj' => $this->documento($parte?->documento),
            'nire' => $sociedade->nire,
            'tipo' => self::ROTULOS_TIPO_SOCIETARIO[$sociedade->tipo_societario] ?? $sociedade->tipo_societario,
            'natureza_juridica' => $sociedade->natureza_juridica,
            'data_constituicao' => $this->data($sociedade->data_constituicao),
            'orgao_registro' => $sociedade->orgao_registro,
            'endereco' => $this->endereco($parte),
            'objeto' => $sociedade->objeto_social,
            'capital_social' => $this->moeda($sociedade->capital_social),
            'capital_integralizado' => $this->moeda($sociedade->capital_integralizado),
            'capital_a_integralizar' => $this->moeda($sociedade->capital_a_integralizar),
            'quantidade_quotas' => $this->inteiro($sociedade->quantidade_quotas),
            'valor_nominal' => $this->moeda($sociedade->valor_nominal, 4),
            'exercicio_social' => $this->exercicio($sociedade),
            'status' => $sociedade->estaAtiva() ? 'Ativa' : 'Inativa',
            'representante_legal' => $parte?->representante_legal_nome,
        ];
    }

    /**
     * O quadro societario VIGENTE, do maior para o menor percentual.
     *
     * @return array<int, array<string, mixed>>
     */
    private function quadroVigente(Sociedade $sociedade): array
    {
        return $sociedade->participacoes()
            ->where('status', ParticipacaoSocietaria::STATUS_VIGENTE)
            ->whereNull('data_fim')
            ->with('socio:id,razao_social,nome_fantasia,documento,tipo')
            ->orderByDesc('percentual')
            ->orderBy('id')
            ->get()
            ->map(fn (ParticipacaoSocietaria $p) => [
                'socio' => $p->socio?->razao_social,
                'documento' => $this->documento($p->socio?->documento),
                'pessoa' => $p->socio?->tipo === 'pj' ? 'Pessoa jurídica' : 'Pessoa física',
                'percentual' => $this->percentual($p->percentual),
                'quantidade_quotas' => $this->inteiro($p->quantidade_quotas),
                'valor_participacao' => $this->moeda($p->valor_participacao),
                'desde' => $this->data($p->data_inicio),
            ])
            ->all();
    }

    /**
     * A administracao VIGENTE -- pelo `status`, nunca pela `data_fim`.
     *
     * @return array<int, array<string, mixed>>
     */
    private function administracaoVigente(Sociedade $sociedade): array
    {
        return $sociedade->administracoes()
            ->where('status', AdministracaoSocietaria::STATUS_VIGENTE)
            ->with('pessoa:id,razao_social,documento,tipo')
            ->orderBy('data_inicio')
            ->orderBy('id')
            ->get()
            ->map(fn (AdministracaoSocietaria $a) => [
                'pessoa' => $a->pessoa?->razao_social,
                'documento' => $this->documento($a->pessoa?->documento),
                'cargo' => $a->cargo === AdministracaoSocietaria::CARGO_OUTRO && $a->cargo_descricao
                    ? $a->cargo_descricao
                    : (self::ROTULOS_CARGO[$a->cargo] ?? $a->cargo),
                'desde' => $this->data($a->data_inicio),
                'mandato' => $a->mandato_indeterminado
                    ? 'Prazo indeterminado'
                    : ($a->data_fim ? 'Até ' . $this->data($a->data_fim) : 'Prazo determinado'),
                'forma_representacao' => $a->forma_representacao
                    ? (self::ROTULOS_REPRESENTACAO[$a->forma_representacao] ?? $a->forma_representacao)
                    : null,
                'poderes' => $a->poderes,
                'restricoes' => $a->restricoes,
            ])
            ->all();
    }

    /**
     * A versao vigente e o ato que a produziu -- ou **null** quando a sociedade
     * ainda nao teve nenhum ato validado.
     *
     * @return array<string, mixed>|null
     */
    private function versaoVigente(Sociedade $sociedade): ?array
    {
        $versao = $sociedade->versaoVigente();

        if (!$versao) {
            return null;
        }

        $ato = $versao->ato;

        return [
            'id' => $versao->id,
            'numero' => (int) $versao->numero,
            'rotulo' => $versao->rotulo,
            'vigente_desde' => $this->data($versao->vigente_desde),
            'validada_em' => $this->data($versao->validada_em),
            'ato' => $ato ? [
                'id' => $ato->id,
                'numero' => $ato->numero,
                'tipo' => self::ROTULOS_TIPO_ATO[$ato->tipo_ato] ?? $ato->tipo_ato,
                'titulo' => $ato->titulo,
                'data_registro' => $this->data($ato->data_registro),
                'orgao_registro' => $ato->orgao_registro,
                'protocolo' => $ato->protocolo,
            ] : null,
        ];
    }

    /**
     * Os ultimos atos da sociedade, do mais recente para o mais antigo.
     *
     * Cancelado fica de fora: e a decisao registrada de NAO fazer aquilo, e
     * lista-lo junto com os demais sugeriria a IA um historico que nao existe.
     *
     * @return array<int, array<string, mixed>>
     */
    private function ultimosAtos(Sociedade $sociedade): array
    {
        return $sociedade->atos()
            ->where('status', '!=', AtoSocietario::STATUS_CANCELADO)
            ->orderByDesc('ordem')
            ->orderByDesc('id')
            ->limit(self::ULTIMOS_ATOS)
            ->get()
            ->map(fn (AtoSocietario $a) => [
                'id' => $a->id,
                'numero' => $a->numero,
                'tipo' => self::ROTULOS_TIPO_ATO[$a->tipo_ato] ?? $a->tipo_ato,
                'titulo' => $a->titulo,
                'status' => self::ROTULOS_STATUS_ATO[$a->status] ?? $a->status,
                'data_assinatura' => $this->data($a->data_assinatura),
                'data_registro' => $this->data($a->data_registro),
            ])
            ->all();
    }

    // ------------------------------------------- texto da versao vigente

    /**
     * O texto do documento `registrado` do ato da versao vigente.
     *
     * Null quando nao ha versao vigente, quando o ato dela nao tem documento
     * registrado, quando o arquivo sumiu do disco ou quando o formato nao
     * entrega texto -- e cada um desses casos e informacao para quem chamou,
     * nao acidente.
     *
     * **Limite conhecido do PDF**: a extracao e local, via `smalot/pdfparser`
     * (nao gasta IA), entao ela le o que estiver na camada de texto do
     * arquivo -- inclusive fonte Type0/CID com subconjunto embutido, o caso
     * comum de PDF gerado por Word/LibreOffice/dompdf. So PDF digitalizado
     * (sem nenhuma camada de texto) continua voltando null -- de proposito:
     * melhor nada do que texto embaralhado dentro de um contrato. Quem
     * precisar do conteudo nesse caso tem o arquivo em
     * `documentoRegistradoDaVersaoVigente()` e pode manda-lo para
     * `AiService::analisarDocumento`, que e uma chamada de IA e por isso nao
     * mora aqui.
     */
    public function textoDaVersaoVigente(Sociedade $sociedade): ?string
    {
        $documento = $this->documentoRegistradoDaVersaoVigente($sociedade);

        if (!$documento || !$documento->arquivo) {
            return null;
        }

        return $this->textoDoArquivo($documento->arquivo);
    }

    /**
     * O documento `registrado` mais recente do ato que produziu a versao
     * vigente -- a prova documental do contrato em vigor.
     */
    public function documentoRegistradoDaVersaoVigente(Sociedade $sociedade): ?AtoDocumento
    {
        $versao = $sociedade->versaoVigente();

        if (!$versao || !$versao->ato_id) {
            return null;
        }

        return AtoDocumento::query()
            ->where('ato_id', $versao->ato_id)
            ->doPapel(AtoDocumento::PAPEL_REGISTRADO)
            ->maisRecentesPrimeiro()
            ->first();
    }

    /**
     * Le o arquivo do disco e devolve o texto ja normalizado e truncado.
     *
     * Publico (e nao so consumido internamente por `textoDaVersaoVigente`)
     * porque a Tarefa 4 (C3, conferencia do registrado x minuta) precisa
     * extrair texto de QUALQUER `AtoDocumento` -- minuta e registrado do ato
     * sendo conferido, nao so o registrado da versao vigente da sociedade.
     * Mesma extracao reforcada (DOCX/PDF, `temFonteCidSemToUnicode`), um
     * unico lugar.
     */
    public function textoDoArquivo(string $caminho): ?string
    {
        $disco = Storage::disk(self::DISCO);

        if (!$disco->exists($caminho)) {
            return null;
        }

        $absoluto = $disco->path($caminho);
        $extensao = strtolower((string) pathinfo($caminho, PATHINFO_EXTENSION));

        $texto = match ($extensao) {
            'docx', 'doc' => $this->textoDeDocx($absoluto),
            'pdf' => $this->textoDePdf($absoluto),
            'txt' => (string) @file_get_contents($absoluto),
            default => null,
        };

        if ($texto === null) {
            return null;
        }

        $texto = $this->normalizar($texto);

        return $texto === '' ? null : $this->truncar($texto);
    }

    /**
     * DOCX pelo PhpWord -- delega para `ExtratorDeTexto::textoDeDocx()`
     * (mesma extracao usada pela Camada 0 da IA que le e busca dentro dos
     * documentos comuns). Sem mudanca de comportamento: as fronteiras de
     * paragrafo continuam virando quebra de linha antes do `strip_tags`,
     * porque aqui o documento vai virar base de uma minuta e cada paragrafo
     * e onde comeca e termina uma CLAUSULA.
     */
    private function textoDeDocx(string $absoluto): ?string
    {
        return $this->extrator->textoDeDocx($absoluto);
    }

    /**
     * PDF via `smalot/pdfparser` -- delega para `ExtratorDeTexto::textoDePdf()`,
     * sem marcadores de pagina (`$comMarcadoresDePagina = false`, o default),
     * exatamente o texto que este servico sempre devolveu. A garantia
     * estrutural contra fonte Type0/CID sem `/ToUnicode` (nunca confiar em
     * "texto com cara de texto e conteudo errado") mora la, em
     * `temFonteCidSemToUnicode()`.
     */
    private function textoDePdf(string $absoluto): ?string
    {
        return $this->extrator->textoDePdf($absoluto);
    }

    // ------------------------------------------------- normalizacao e corte

    /** Espacos colapsados, quebras preservadas, controles fora. */
    private function normalizar(string $texto): string
    {
        $texto = str_replace(["\r\n", "\r"], "\n", $texto);
        $texto = preg_replace('/[^\P{C}\n\t]+/u', '', $texto) ?? $texto;
        $texto = preg_replace('/[ \t\x{00A0}]+/u', ' ', $texto) ?? $texto;
        $texto = preg_replace('/ *\n */', "\n", $texto) ?? $texto;
        $texto = preg_replace('/\n{3,}/', "\n\n", $texto) ?? $texto;

        return trim($texto);
    }

    /**
     * Corta em `LIMITE_TEXTO`, recuando ate a fronteira decente mais proxima.
     *
     * O marcador cabe DENTRO do limite e existe porque texto cortado sem aviso
     * e lido pela IA como documento inteiro -- ela "consolidaria" um contrato
     * que termina na metade.
     */
    private function truncar(string $texto): string
    {
        if (mb_strlen($texto) <= self::LIMITE_TEXTO) {
            return $texto;
        }

        $limite = self::LIMITE_TEXTO - mb_strlen(self::MARCADOR_DE_CORTE);
        $corte = mb_substr($texto, 0, $limite);

        // Fronteiras da melhor para a pior. O segundo item de cada par diz
        // quantos caracteres da propria fronteira ficam (o ponto final fica; a
        // quebra de linha e o espaco, nao).
        foreach ([["\n\n", 0], [".\n", 1], ['. ', 1], ["\n", 0], [' ', 0]] as [$fronteira, $mantem]) {
            $posicao = mb_strrpos($corte, $fronteira);

            if ($posicao !== false && $posicao >= $limite - self::JANELA_DE_FRONTEIRA) {
                $corte = mb_substr($corte, 0, $posicao + $mantem);
                break;
            }
        }

        return rtrim($corte) . self::MARCADOR_DE_CORTE;
    }

    // ------------------------------------------------------- formatadores

    private function data(mixed $valor): ?string
    {
        if (!$valor) {
            return null;
        }

        try {
            return \Carbon\Carbon::parse($valor)->format('d/m/Y');
        } catch (\Throwable) {
            return is_string($valor) ? $valor : null;
        }
    }

    /** `R$ 1.234,56` -- com ate `$casas` decimais quando elas significam algo. */
    private function moeda(mixed $valor, int $casas = 2): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        $numero = (float) $valor;
        $decimais = 2;

        if ($casas > 2 && round($numero, 2) !== round($numero, $casas)) {
            $decimais = $casas;
        }

        return 'R$ ' . number_format($numero, $decimais, ',', '.');
    }

    private function percentual(mixed $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        return number_format((float) $valor, 4, ',', '.') . '%';
    }

    private function inteiro(mixed $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        return number_format((float) $valor, 0, ',', '.');
    }

    /** CPF ou CNPJ pontuado; o que nao for nenhum dos dois volta como veio. */
    private function documento(?string $documento): ?string
    {
        if (!$documento) {
            return null;
        }

        $numeros = preg_replace('/\D/', '', $documento) ?? '';

        if (strlen($numeros) === 11) {
            return substr($numeros, 0, 3).'.'.substr($numeros, 3, 3).'.'.substr($numeros, 6, 3).'-'.substr($numeros, 9, 2);
        }

        if (strlen($numeros) === 14) {
            return substr($numeros, 0, 2).'.'.substr($numeros, 2, 3).'.'.substr($numeros, 5, 3).'/'
                .substr($numeros, 8, 4).'-'.substr($numeros, 12, 2);
        }

        return $documento;
    }

    /** Uma linha so, do jeito que entra no preambulo de um contrato. */
    private function endereco(?Parte $parte): ?string
    {
        if (!$parte) {
            return null;
        }

        $partes = array_filter([
            $parte->logradouro,
            $parte->numero,
            $parte->complemento,
            $parte->bairro,
            $parte->cidade && $parte->uf ? "{$parte->cidade}/{$parte->uf}" : ($parte->cidade ?: $parte->uf),
            $parte->cep ? 'CEP ' . $parte->cep : null,
        ], fn ($p) => $p !== null && trim((string) $p) !== '');

        return $partes ? implode(', ', $partes) : null;
    }

    /** `01-01` e `12-31` viram `01/01 a 31/12`. */
    private function exercicio(Sociedade $sociedade): ?string
    {
        $inicio = $this->diaMes($sociedade->exercicio_inicio);
        $fim = $this->diaMes($sociedade->exercicio_fim);

        return $inicio && $fim ? "{$inicio} a {$fim}" : null;
    }

    private function diaMes(?string $valor): ?string
    {
        if (!$valor || !preg_match('/^(\d{2})-(\d{2})$/', $valor, $m)) {
            return $valor ?: null;
        }

        return "{$m[2]}/{$m[1]}";
    }
}
