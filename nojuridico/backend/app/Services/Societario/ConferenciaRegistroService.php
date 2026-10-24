<?php

namespace App\Services\Societario;

use App\Exceptions\Societario\ConferenciaException;
use App\Models\Societario\AtoConferencia;
use App\Models\Societario\AtoDocumento;
use App\Models\Societario\AtoSocietario;
use App\Models\User;
use App\Services\AiService;
use App\Services\Ia\IaExecutor;
use App\Services\Ia\RespostaIA;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * A conferência do documento registrado contra a minuta aprovada (C3, §14).
 *
 * ## O que esta classe é -- e o que ela não é
 *
 * Depois que o documento `registrado` é anexado ao ato, a IA compara o texto
 * dele com a `minuta` aprovada e aponta divergências de texto e de campos
 * estruturados. **A conferência informa; ela não bloqueia e não autoriza.**
 * Esta classe NUNCA muda `atos_societarios.status`, nunca cria
 * `versoes_societarias` e nunca escreve `ParticipacaoSocietaria`,
 * `AdministracaoSocietaria` ou `Sociedade` -- isso continua sendo ato humano,
 * só pela validação do registro (`AtoValidacaoService`, fatia A). `conferir()`
 * só grava o que a IA encontrou; quem decide o que fazer com a divergência é
 * quem valida.
 *
 * ## Os dois papéis, a maior versão de cada
 *
 * `minuta` e `registrado` são objetos distintos do ato (ver `AtoDocumento`);
 * reenviar um papel nunca substitui, então o que vale é sempre a de maior
 * `versao`. Falta qualquer um dos dois -> `ConferenciaException::
 * documentosAusentes()`, 422, antes de qualquer chamada de IA -- sem os dois
 * lados não há o que comparar, e não faz sentido pagar a chamada.
 *
 * ## PDF sem texto extraível: a decisão desta tarefa
 *
 * O documento registrado por uma junta comercial costuma ser um PDF
 * digitalizado -- `ContextoSocietarioService::textoDoArquivo()` devolve
 * `null` HONESTAMENTE nesse caso (ver o comentário de `textoDePdf`), não um
 * erro genérico. A escolha aqui é: quando só UM dos dois papéis não tem texto
 * extraível, o arquivo desse papel vai direto à IA via `AiService::
 * analisarDocumento()` -- dentro do MESMO `IaExecutor::executar()`, uma
 * chamada só, com o texto do outro papel embutido no prompt (mesmo desenho
 * da Tarefa 3 para o contrato vigente sem texto).
 *
 * Quando os DOIS papéis não têm texto extraível, esta classe RECUSA com
 * `ConferenciaException::baseIndisponivel()` em vez de arriscar uma segunda
 * chamada de IA por conferência (dobrando o custo de uma ação que já é cara)
 * ou uma comparação às cegas: `AiService::analisarDocumento()` só aceita um
 * arquivo por chamada, e a conferência de dois documentos digitalizados sem
 * nenhuma camada de texto é um caso raro o bastante (minuta nasce de HTML/
 * DOCX gerado, quase sempre com texto) para não justificar essa complexidade
 * ou esse custo especulativo.
 *
 * ## Contra o que cada lista compara (critério 10)
 *
 * As duas listas NÃO comparam a mesma coisa, e isso é o ponto:
 *
 * - `divergencias_texto`: registrado **x minuta** -- redação, cláusulas,
 *   trechos. É a pergunta "o órgão de registro mexeu no que assinamos?".
 * - `divergencias_estruturadas`: registrado **x base estruturada da
 *   sociedade** (`ContextoSocietarioService::paraSociedade()`) -- endereço,
 *   capital, quadro, administração, razão social, objeto. É a pergunta "o que
 *   voltou registrado bate com a posição que o sistema tem gravada?".
 *
 * ## O que NÃO vira divergência (achado N3, confirmado em staging)
 *
 * Duas diferenças aparecem em conferência normal sem serem erro do órgão de
 * registro, e apontá-las corrói a confiança no aviso -- um alerta que grita no
 * caso comum deixa de ser lido no caso que importa:
 *
 * - Campo cuja BASE está vazia: diverge de qualquer coisa que o documento
 *   diga, sempre. É falta de dado nosso, não divergência do cartório.
 * - A diferença de forma entre uma minuta completa e um documento de
 *   alteração ("As demais cláusulas permanecem inalteradas").
 *
 * As duas saem das listas de divergência e vão para `diferencas_ignoradas`,
 * cada uma com o seu `motivo` -- lista separada, outro nome, outro peso, e o
 * julgamento fica registrado em vez de sumir em silêncio. O prompt pede as
 * duas coisas ao modelo E `interpretarResposta()` as filtra: prompt é pedido,
 * não garantia, e em staging veio assim mesmo.
 *
 * E o `resumo` acompanha o filtro: a prosa do modelo descreve as listas como
 * ELE as escreveu, então filtrar sem mexer nela deixaria o resumo afirmando
 * uma divergência que não aparece em lugar nenhum abaixo dele (foi o que
 * aconteceu na segunda verificação em staging). Quando o filtro tira alguma
 * coisa, o resumo passa a ser contado das listas finais
 * (`resumoDoQueSobrou()`); quando não tira nada, o do modelo passa intacto.
 *
 * Comparar campo estruturado contra a MINUTA deixaria passar exatamente o caso
 * que esta conferência existe para pegar: minuta anexada à mão já com o
 * endereço errado, registrado igual a ela, banco divergente -- nenhuma
 * divergência apontada, e a tela de validação (critério 12) sem aviso no
 * momento em que aquela posição vai ser aplicada. Por isso `montarPrompt()`
 * recebe o retrato estruturado da sociedade, e `valor_base` é, por contrato,
 * o que a BASE diz -- nunca o que a minuta diz.
 *
 * ## Por que a resposta inválida ainda produz uma linha em `ato_conferencias`
 *
 * A chamada ao provedor já foi paga (`IaExecutor` mede sempre). Se
 * `conferir()` só gravasse quando o JSON presta, o crédito debitado ficaria
 * sem contrapartida no banco. Por isso `interpretarResposta()` sempre devolve
 * algo para persistir, e quem decide 422 é este método, depois que a linha já
 * existe -- mesmo desenho de `GeracaoDocumentoIaService::propor()`.
 */
class ConferenciaRegistroService
{
    private const ACAO = 'societario_conferir_registro';

    private const SYSTEM_PROMPT = <<<'TXT'
Você é o conferente de atos societários do NoJurídico. Três regras não negociáveis:

1. Responda SOMENTE com um JSON válido, sem nenhum texto fora dele e sem blocos de código (nunca use ```). O JSON tem exatamente três chaves: "resumo" (string), "divergencias_texto" (lista) e "divergencias_estruturadas" (lista).
2. Você só aponta o que o documento registrado, a minuta e a base estruturada realmente dizem. Nunca invente um trecho, um campo ou um valor que não esteja em nenhum deles -- se não houver divergência, devolva as duas listas vazias e diga isso no resumo.
3. Você INFORMA, nunca decide: nada do que você escrever muda o status do ato, a versão da sociedade, o quadro societário, o capital ou a administração. Só a validação humana do registro faz isso valer.
TXT;

    public function __construct(
        private readonly ContextoSocietarioService $contexto = new ContextoSocietarioService(),
    ) {
    }

    public function conferir(AtoSocietario $ato, User $usuario): AtoConferencia
    {
        $minuta = $this->maiorVersao($ato, AtoDocumento::PAPEL_MINUTA);
        $registrado = $this->maiorVersao($ato, AtoDocumento::PAPEL_REGISTRADO);

        if (!$minuta || !$registrado) {
            throw ConferenciaException::documentosAusentes(!$minuta, !$registrado);
        }

        [$caminhoMinuta, $mimeMinuta] = $this->caminhoEMime($minuta);
        [$caminhoRegistrado, $mimeRegistrado] = $this->caminhoEMime($registrado);

        $textoMinuta = $caminhoMinuta ? $this->contexto->textoDoArquivo($caminhoMinuta) : null;
        $textoRegistrado = $caminhoRegistrado ? $this->contexto->textoDoArquivo($caminhoRegistrado) : null;

        if ($textoMinuta === null && $textoRegistrado === null) {
            throw ConferenciaException::baseIndisponivel();
        }

        $baseMinuta = $textoMinuta !== null ? AtoConferencia::BASE_TEXTO_EXTRAIDO : AtoConferencia::BASE_DOCUMENTO_ENVIADO;
        $baseRegistrado = $textoRegistrado !== null ? AtoConferencia::BASE_TEXTO_EXTRAIDO : AtoConferencia::BASE_DOCUMENTO_ENVIADO;

        // A base estruturada é o outro lado da comparação de campos (critério
        // 10): sem ela, `divergencias_estruturadas` compararia texto com
        // texto e nunca veria o banco.
        $sociedade = $ato->sociedade;
        $contexto = $sociedade ? $this->contexto->paraSociedade($sociedade) : null;

        $prompt = $this->montarPrompt($textoMinuta, $textoRegistrado, $contexto);

        // No máximo UM dos dois vai como arquivo -- os dois só chegariam aqui
        // com texto nulo se `baseIndisponivel()` já tivesse recusado acima.
        [$caminhoParaEnviar, $mimeParaEnviar, $papelParaEnviar] = match (true) {
            $textoRegistrado === null => [$caminhoRegistrado, $mimeRegistrado, AtoDocumento::PAPEL_REGISTRADO],
            $textoMinuta === null => [$caminhoMinuta, $mimeMinuta, AtoDocumento::PAPEL_MINUTA],
            default => [null, null, null],
        };

        $resposta = IaExecutor::executar(
            $ato->empresa_id,
            $usuario,
            self::ACAO,
            function (AiService $ai) use ($prompt, $caminhoParaEnviar, $mimeParaEnviar, $papelParaEnviar): RespostaIA {
                // So aqui, DENTRO do funil unico, o arquivo vai ao modelo --
                // uma chamada so, medida e cobrada como as demais.
                if ($caminhoParaEnviar) {
                    $absoluto = Storage::disk('public')->path($caminhoParaEnviar);

                    // O arquivo que vai daqui e justamente o que NAO teve
                    // texto extraivel -- o provedor pode recusa-lo. Sem este
                    // try, a `RuntimeException` do `AiService` sobe ate o
                    // handler e vira 500 com stack trace.
                    try {
                        return $ai->analisarDocumento($absoluto, $mimeParaEnviar ?: 'application/pdf', $prompt, self::SYSTEM_PROMPT);
                    } catch (\Throwable $e) {
                        Log::error('Societário: provedor não leu o arquivo da conferência', [
                            'papel' => $papelParaEnviar,
                            'mime' => $mimeParaEnviar,
                            'erro' => $e->getMessage(),
                        ]);

                        throw ConferenciaException::documentoIlegivel((string) $papelParaEnviar);
                    }
                }

                return $ai->gerarTexto($prompt, self::SYSTEM_PROMPT);
            },
        );

        // `IaExecutor` grava o `IaConsumo` e devolve o id na propria resposta
        // -- nada de reconsultar "o mais novo da empresa+acao", que amarraria
        // o consumo errado sob duas conferencias concorrentes da mesma
        // empresa.
        $consumoId = $resposta->consumoId;

        [$resumo, $divergenciasTexto, $divergenciasEstruturadas, $diferencasIgnoradas, $erros] = $this->interpretarResposta($resposta->texto);

        // Resposta cortada no teto de tokens: mesma leitura da geracao (ver
        // `GeracaoDocumentoIaService::propor`). O conteudo recebido esta
        // incompleto -- divergencia que "nao apareceu" aqui pode ser so a que
        // ficou depois do corte, e gravar meia conferencia como valida seria
        // pior que recusar.
        if ($resposta->truncada) {
            $erros = [
                'A resposta excedeu o limite de tokens desta ação e veio cortada antes do fim '
                .'(finish_reason = "length"). O conteúdo recebido está incompleto.',
            ];
            $resumo = null;
            $divergenciasTexto = [];
            $divergenciasEstruturadas = [];
            $diferencasIgnoradas = [];
        }

        $conferencia = AtoConferencia::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'status' => $erros ? AtoConferencia::STATUS_INVALIDA : AtoConferencia::STATUS_VALIDA,
            'modelo' => $resposta->modelo,
            'base_minuta' => $baseMinuta,
            'base_registrado' => $baseRegistrado,
            'resposta_crua' => $resposta->texto,
            'resumo' => $erros ? null : $resumo,
            'divergencias_texto' => $erros ? null : $divergenciasTexto,
            'divergencias_estruturadas' => $erros ? null : $divergenciasEstruturadas,
            'diferencas_ignoradas' => $erros ? null : $diferencasIgnoradas,
            'erros' => $erros ?: null,
            'ia_consumo_id' => $consumoId,
            'conferida_por' => $usuario->id,
        ]);

        if ($resposta->truncada) {
            throw ConferenciaException::respostaTruncada($conferencia->id);
        }

        if ($erros) {
            throw ConferenciaException::respostaInvalida($conferencia->id, $erros);
        }

        return $conferencia;
    }

    private function maiorVersao(AtoSocietario $ato, string $papel): ?AtoDocumento
    {
        return AtoDocumento::query()
            ->where('ato_id', $ato->id)
            ->doPapel($papel)
            ->with('documento')
            ->maisRecentesPrimeiro()
            ->first();
    }

    /**
     * Onde mora o arquivo de um documento do ato, e o mime dele.
     *
     * A minuta VINCULADA é a exceção de origem do módulo (ver `AtoDocumento`):
     * ela É um `Documento` do módulo Documentos (`documento_id` preenchido), e
     * o arquivo mora em `documento->arquivo_path` -- não em `arquivo`, que
     * fica nulo para ela. A minuta EXTERNA (upload direto, sem `Documento` por
     * trás -- o caso do cliente que só tem um Word simples vindo de fora) cai
     * no mesmo caminho dos demais papéis (registrado, assinado, anexo): tem
     * `arquivo` e `mime` próprios. Mesma leitura de
     * `AtoDocumentoController::arquivoDe()`.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function caminhoEMime(AtoDocumento $documento): array
    {
        if ($documento->papel === AtoDocumento::PAPEL_MINUTA && $documento->documento_id) {
            $vinculado = $documento->documento;

            if (!$vinculado || !$vinculado->arquivo_path) {
                return [null, null];
            }

            $mime = match ($vinculado->tipo_arquivo) {
                'pdf' => 'application/pdf',
                'docx', 'doc' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                default => 'application/octet-stream',
            };

            return [$vinculado->arquivo_path, $mime];
        }

        return [$documento->arquivo, $documento->mime];
    }

    // --------------------------------------------------------------- prompt

    /**
     * @param  array<string, mixed>|null  $contexto  O retrato estruturado da sociedade.
     */
    private function montarPrompt(?string $textoMinuta, ?string $textoRegistrado, ?array $contexto = null): string
    {
        $blocos = [
            'Confira o documento REGISTRADO deste ato societário, apontando só divergências relevantes de '
            .'CONTEÚDO -- ignore formatação, quebra de linha, numeração de cláusula/página e diferenças '
            ."puramente estéticas. São DUAS comparações diferentes, cada uma com a sua lista:\n"
            ."- \"divergencias_texto\": REGISTRADO x MINUTA aprovada -- cláusulas, redação, trechos. É onde "
            ."aparece o que o órgão de registro mudou em relação ao que foi aprovado.\n"
            .'- "divergencias_estruturadas": REGISTRADO x BASE ESTRUTURADA DA SOCIEDADE (o bloco de dados '
            .'abaixo, que é a posição gravada no sistema) -- campo a campo: endereço, capital, quadro de '
            .'sócios e percentuais, administração e cargos, objeto social, razão social. Compare o '
            .'registrado com a BASE, NUNCA com a minuta: se o registrado bate com a minuta mas diverge da '
            .'base, isso É uma divergência estruturada e precisa ser apontada -- é justamente o caso mais '
            .'importante, porque a minuta pode ter sido escrita com o dado errado. Em cada item, '
            .'"valor_registrado" é o que o documento registrado diz e "valor_base" é o que a base '
            .'estruturada diz.',
            'DUAS DIFERENÇAS QUE NÃO SÃO DIVERGÊNCIA -- não as inclua em nenhuma das duas listas '
            ."(cite-as no resumo, se forem relevantes):\n"
            .'- Campo cuja base está vazia, nula ou ausente. Sem valor na base não há contra o que '
            .'comparar: apontar isso é relatar falta de dado NOSSO como erro do órgão de registro. '
            ."Nunca devolva um item com \"valor_base\" vazio.\n"
            .'- A diferença de FORMA entre uma minuta completa e um documento de alteração. O registrado '
            .'costuma reproduzir só as cláusulas alteradas e fechar com uma ratificação do tipo "as '
            .'demais cláusulas permanecem inalteradas" -- isso é a forma normal do instrumento, não uma '
            .'cláusula que sumiu. Só aponte cláusula ausente quando ela estava entre as ALTERADAS e o '
            .'registrado não a trouxe.',
            "FORMATO DE SAÍDA (JSON estrito, sem texto fora dele):\n" . $this->exemploDeFormato(),
        ];

        $blocos[] = $contexto !== null
            ? "BASE ESTRUTURADA DA SOCIEDADE (a posição vigente gravada no sistema -- o lado \"valor_base\" "
                ."da comparação estruturada):\n" . json_encode($contexto, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
            : 'Não há base estruturada disponível para esta sociedade: aponte em '
                .'"divergencias_estruturadas" só o que divergir entre o registrado e a minuta.';

        $blocos[] = $textoMinuta !== null
            ? "TEXTO DA MINUTA APROVADA:\n{$textoMinuta}"
            : 'O arquivo da MINUTA está anexado a esta chamada -- leia-o como o documento aprovado.';

        $blocos[] = $textoRegistrado !== null
            ? "TEXTO DO DOCUMENTO REGISTRADO:\n{$textoRegistrado}"
            : 'O arquivo do DOCUMENTO REGISTRADO está anexado a esta chamada -- leia-o como o que voltou do órgão de registro.';

        return implode("\n\n", $blocos);
    }

    private function exemploDeFormato(): string
    {
        return json_encode([
            'resumo' => 'Uma ou duas frases sobre o que foi comparado e se há divergência relevante.',
            'divergencias_texto' => [
                ['trecho_minuta' => '...', 'trecho_registrado' => '...', 'comentario' => 'o que mudou e por que importa'],
            ],
            'divergencias_estruturadas' => [
                [
                    'campo' => 'endereco',
                    'valor_registrado' => 'o que o DOCUMENTO REGISTRADO diz neste campo',
                    'valor_base' => 'o que a BASE ESTRUTURADA da sociedade diz neste campo',
                    'comentario' => 'o que difere e por que importa',
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    // ---------------------------------------------------- resposta da IA

    /**
     * Decodifica e valida a resposta contra o formato do brief. Nunca
     * preenche o que falta -- ou a resposta bate no formato inteiro, ou vira
     * erro e nada de divergência é gravado como se fosse dado bom.
     *
     * A quarta posição do retorno são as `diferencas_ignoradas`: o que a IA
     * apontou mas NÃO é divergência do órgão de registro (ver
     * `separarCamposSemBase` e `separarDiferencasDeAlteracao`). Some das
     * listas de divergência, mas não some do registro.
     *
     * @return array{0: ?string, 1: array<int, array<string, string>>, 2: array<int, array<string, string>>, 3: array<int, array<string, string>>, 4: array<int, string>}
     */
    private function interpretarResposta(string $textoCru): array
    {
        $decodificado = $this->decodificarJson($textoCru);

        if ($decodificado === null) {
            return [null, [], [], [], ['A resposta não é um JSON válido.']];
        }

        if (!isset($decodificado['resumo']) || !is_string($decodificado['resumo']) || trim($decodificado['resumo']) === '') {
            return [null, [], [], [], ['A resposta não trouxe "resumo" como texto.']];
        }

        if (!array_key_exists('divergencias_texto', $decodificado) || !is_array($decodificado['divergencias_texto'])) {
            return [null, [], [], [], ['A resposta não trouxe "divergencias_texto" como lista.']];
        }

        if (!array_key_exists('divergencias_estruturadas', $decodificado) || !is_array($decodificado['divergencias_estruturadas'])) {
            return [null, [], [], [], ['A resposta não trouxe "divergencias_estruturadas" como lista.']];
        }

        [$divergenciasTexto, $errosTexto] = $this->validarLista(
            $decodificado['divergencias_texto'],
            ['trecho_minuta', 'trecho_registrado', 'comentario'],
            'divergencias_texto',
        );

        [$divergenciasEstruturadas, $errosEstruturadas] = $this->validarLista(
            $decodificado['divergencias_estruturadas'],
            ['campo', 'valor_registrado', 'valor_base', 'comentario'],
            'divergencias_estruturadas',
        );

        $erros = [...$errosTexto, ...$errosEstruturadas];

        if ($erros) {
            return [null, [], [], [], $erros];
        }

        // O filtro do achado N3, depois da validacao de formato: o prompt ja
        // pede que estas duas diferencas nao virem divergencia, mas prompt e
        // pedido, nao garantia -- em staging vieram assim mesmo. Aqui vira
        // regra, deterministica e testavel.
        [$divergenciasTexto, $ignoradasTexto] = $this->separarDiferencasDeAlteracao($divergenciasTexto);
        [$divergenciasEstruturadas, $ignoradasSemBase] = $this->separarCamposSemBase($divergenciasEstruturadas);

        $ignoradas = [...$ignoradasSemBase, ...$ignoradasTexto];

        return [
            // O `resumo` do modelo descreve as listas COMO ELE AS ESCREVEU. Se
            // o filtro mexeu nelas, essa prosa ficou velha no mesmo instante --
            // em staging ela seguia afirmando "divergência estruturada também
            // no endereço" com a lista de estruturadas ja vazia. Resumo e
            // listas nao podem divergir: quando o filtro tira alguma coisa, o
            // resumo passa a ser montado do que SOBROU (ver `resumoDoQueSobrou`).
            $ignoradas === []
                ? $decodificado['resumo']
                : $this->resumoDoQueSobrou($divergenciasTexto, $divergenciasEstruturadas, $ignoradas),
            $divergenciasTexto,
            $divergenciasEstruturadas,
            $ignoradas,
            [],
        ];
    }

    /**
     * O resumo montado a partir das listas FINAIS, para quando o filtro do
     * achado N3 tirou alguma coisa.
     *
     * Por que não manter a prosa do modelo e só acrescentar uma ressalva: a
     * prosa afirma, em português, uma divergência que não está mais em lugar
     * nenhum da tela. Uma ressalva depois dela deixa duas frases se
     * contradizendo no mesmo parágrafo e ainda obriga quem lê a decidir em
     * qual acreditar -- exatamente o tipo de ruído que o item 5 veio tirar.
     * Montado daqui, o resumo não PODE discordar das listas: ele é contado
     * delas, no mesmo lugar em que elas são gravadas.
     *
     * O que se perde (a explicação do modelo sobre o que difere) não se perde
     * de verdade: cada divergência carrega o seu `comentario` logo abaixo, e a
     * resposta original inteira fica em `resposta_crua` para auditoria.
     *
     * Quando o filtro não tira nada -- o caso comum -- o resumo do modelo
     * passa intacto e nada disto acontece.
     *
     * @param  array<int, array<string, string>>  $texto
     * @param  array<int, array<string, string>>  $estruturadas
     * @param  array<int, array<string, string>>  $ignoradas
     */
    private function resumoDoQueSobrou(array $texto, array $estruturadas, array $ignoradas): string
    {
        $frases = [
            'A conferência encontrou '
                . $this->contagem(count($texto), 'divergência de texto', 'divergências de texto')
                . ' e '
                . $this->contagem(count($estruturadas), 'divergência em campo estruturado', 'divergências em campos estruturados')
                . '.',
        ];

        $semBase = count(array_filter(
            $ignoradas,
            static fn (array $i) => ($i['motivo'] ?? null) === AtoConferencia::MOTIVO_CAMPO_SEM_BASE,
        ));
        $deAlteracao = count($ignoradas) - $semBase;

        $detalhes = [];

        if ($semBase > 0) {
            $detalhes[] = $this->contagem($semBase, 'campo sem valor na base do sistema', 'campos sem valor na base do sistema')
                . ' (não há contra o que comparar — complete o cadastro)';
        }

        if ($deAlteracao > 0) {
            $detalhes[] = $this->contagem($deAlteracao, 'trecho que é a diferença esperada', 'trechos que são a diferença esperada')
                . ' entre uma minuta completa e um documento de alteração';
        }

        $frases[] = 'Além disso, '
            . $this->contagem(count($ignoradas), 'diferença apontada pela IA não foi contada', 'diferenças apontadas pela IA não foram contadas')
            . ' como divergência do órgão de registro: ' . implode('; ', $detalhes) . '.';

        return implode(' ', $frases);
    }

    /** "nenhuma divergência de texto", "1 divergência de texto", "3 divergências de texto". */
    private function contagem(int $quantidade, string $singular, string $plural): string
    {
        return match (true) {
            $quantidade === 0 => 'nenhuma ' . $singular,
            $quantidade === 1 => '1 ' . $singular,
            default => $quantidade . ' ' . $plural,
        };
    }

    /**
     * Campo cuja BASE está vazia não é divergência do órgão de registro.
     *
     * `valor_base` é, por contrato, o que a base estruturada diz (ver o
     * cabeçalho desta classe). Vazio ali significa que o sistema não tem o
     * dado -- e um campo sem dado diverge de QUALQUER coisa que o documento
     * diga, sempre. Apontar isso é relatar a nossa própria falta de cadastro
     * como erro do cartório, e um aviso que grita no caso normal deixa de ser
     * lido no caso que importa (o mesmo motivo por que o alerta de prazo tem
     * deduplicação).
     *
     * Vai para `diferencas_ignoradas` com `motivo = campo_sem_base`: continua
     * visível, em lista separada e com outro nome, para quem quiser completar
     * o cadastro.
     *
     * @param  array<int, array<string, string>>  $itens
     * @return array{0: array<int, array<string, string>>, 1: array<int, array<string, string>>}
     */
    private function separarCamposSemBase(array $itens): array
    {
        $divergencias = [];
        $ignoradas = [];

        foreach ($itens as $item) {
            if (trim($item['valor_base'] ?? '') === '') {
                $ignoradas[] = [
                    ...$item,
                    'lista' => 'divergencias_estruturadas',
                    'motivo' => AtoConferencia::MOTIVO_CAMPO_SEM_BASE,
                    'motivo_descricao' => 'A base estruturada da sociedade não tem valor para este campo: '
                        .'não há contra o que comparar. Complete o cadastro para que a conferência possa '
                        .'checar este campo.',
                ];
                continue;
            }

            $divergencias[] = $item;
        }

        return [$divergencias, $ignoradas];
    }

    /**
     * A diferença de FORMA entre uma minuta completa e um documento de
     * alteração não é divergência de conteúdo.
     *
     * O caso visto em staging: minuta "CLÁUSULA QUARTA - OBJETO SOCIAL..."
     * contra registrado "As demais cláusulas permanecem inalteradas". O
     * instrumento de alteração reproduz só as cláusulas alteradas e ratifica
     * o resto numa linha -- é a forma normal do documento, não uma cláusula
     * que o cartório apagou.
     *
     * O reconhecimento é deliberadamente estreito: um dos lados precisa ser
     * CURTO (até 200 caracteres, isto é, a própria frase de ratificação, não
     * uma cláusula longa que por acaso a contenha) e dizer as duas coisas --
     * "demais cláusulas/disposições" E "permanecem/inalteradas/em vigor".
     * Cláusula alterada que sumiu do registrado continua sendo divergência:
     * ali os dois lados trazem texto de cláusula.
     *
     * @param  array<int, array<string, string>>  $itens
     * @return array{0: array<int, array<string, string>>, 1: array<int, array<string, string>>}
     */
    private function separarDiferencasDeAlteracao(array $itens): array
    {
        $divergencias = [];
        $ignoradas = [];

        foreach ($itens as $item) {
            $ehRatificacao = $this->ehFraseDeRatificacao($item['trecho_registrado'] ?? '')
                || $this->ehFraseDeRatificacao($item['trecho_minuta'] ?? '');

            if ($ehRatificacao) {
                $ignoradas[] = [
                    ...$item,
                    'lista' => 'divergencias_texto',
                    'motivo' => AtoConferencia::MOTIVO_DIFERENCA_DE_ALTERACAO,
                    'motivo_descricao' => 'Diferença esperada entre uma minuta completa e um documento de '
                        .'alteração, que reproduz só as cláusulas alteradas e ratifica as demais numa '
                        .'linha. Não é mudança feita pelo órgão de registro.',
                ];
                continue;
            }

            $divergencias[] = $item;
        }

        return [$divergencias, $ignoradas];
    }

    /**
     * A frase de ratificação em si ("as demais cláusulas permanecem
     * inalteradas"), não uma cláusula que por acaso a contenha.
     *
     * Três exigências, todas para manter o reconhecimento estreito -- errar
     * para o lado de apontar demais é muito menos grave que engolir uma
     * divergência real:
     *
     * 1. Curta (até 200 caracteres): a frase de fecho, não uma cláusula.
     * 2. Sem número e sem dois-pontos: a ratificação não traz valor, data,
     *    numeração nem cabeçalho de cláusula ("CLÁUSULA TERCEIRA - ... :").
     *    Basta um deles para o trecho ser conteúdo de verdade.
     * 3. Diz as DUAS coisas: "demais cláusulas/disposições" E
     *    "permanecem/inalteradas/em vigor/ratificadas".
     */
    private function ehFraseDeRatificacao(string $trecho): bool
    {
        $limpo = trim($trecho);

        if ($limpo === '' || mb_strlen($limpo) > 200) {
            return false;
        }

        if (preg_match('/[0-9:]/u', $limpo) === 1) {
            return false;
        }

        $temDemais = preg_match('/demais\s+(cl[aá]usulas|disposi[cç][oõ]es|artigos|termos|condi[cç][oõ]es)/iu', $limpo) === 1;
        $temRatificacao = preg_match('/(inalterad|sem\s+altera|n[aã]o\s+alterad|permanec|continuam|em\s+vigor|vigentes|ratificad)/iu', $limpo) === 1;

        return $temDemais && $temRatificacao;
    }

    /** @return array<string, mixed>|null */
    private function decodificarJson(string $texto): ?array
    {
        $limpo = trim($texto);

        // A IA as vezes embrulha o JSON num bloco de codigo mesmo quando
        // instruida a nao fazer isso -- tolerar SO a cerca, nunca o conteudo.
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $limpo, $m)) {
            $limpo = trim($m[1]);
        }

        $decodificado = json_decode($limpo, true);

        return is_array($decodificado) && json_last_error() === JSON_ERROR_NONE ? $decodificado : null;
    }

    /**
     * Cada item da lista precisa trazer TODAS as chaves esperadas -- um item
     * incompleto vira erro (nada de gravar divergência pela metade).
     *
     * @param  array<int, mixed>  $itens
     * @param  array<int, string>  $chaves
     * @return array{0: array<int, array<string, string>>, 1: array<int, string>}
     */
    private function validarLista(array $itens, array $chaves, string $rotulo): array
    {
        $validos = [];
        $erros = [];

        foreach ($itens as $indice => $item) {
            if (!is_array($item)) {
                $erros[] = "{$rotulo}.{$indice}: formato inválido (esperado objeto).";
                continue;
            }

            $linha = [];
            $faltando = [];

            foreach ($chaves as $chave) {
                if (!array_key_exists($chave, $item)) {
                    $faltando[] = $chave;
                    continue;
                }

                $valor = $item[$chave];
                $linha[$chave] = match (true) {
                    is_string($valor) => $valor,
                    $valor === null => '',
                    is_scalar($valor) => (string) $valor,
                    default => json_encode($valor),
                };
            }

            if ($faltando) {
                $erros[] = "{$rotulo}.{$indice}: faltam as chaves " . implode(', ', $faltando) . '.';
                continue;
            }

            $validos[] = $linha;
        }

        return [$validos, $erros];
    }
}
