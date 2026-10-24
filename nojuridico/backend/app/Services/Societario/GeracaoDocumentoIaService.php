<?php

namespace App\Services\Societario;

use App\Exceptions\Societario\GeracaoIaException;
use App\Http\Requests\Empresa\Societario\AlteracaoRequest;
use App\Http\Requests\Empresa\Societario\GeracaoIaRequest;
use App\Models\Documento;
use App\Models\Parte;
use App\Models\Societario\AlteracaoSocietaria;
use App\Models\Societario\AtoDocumento;
use App\Models\Societario\AtoEvento;
use App\Models\Societario\AtoGeracaoIa;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ObrigacaoEvento;
use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\User;
use App\Services\AiService;
use App\Services\Ia\IaExecutor;
use App\Services\Ia\RespostaIA;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * A geracao de alteracao/ata contratual com IA (C1, C4 -- §12, §13, §16, §22).
 *
 * O que esta classe NUNCA faz, por desenho: escrever `ParticipacaoSocietaria`,
 * `AdministracaoSocietaria`, `Sociedade` ou `VersaoSocietaria`. A IA propoe;
 * quem aplica e a validacao humana do ato registrado, pela fatia A. `aprovar()`
 * so cria o ato em rascunho e as `AlteracaoSocietaria` com `origem = ia` -- a
 * MESMA porta e a MESMA regra do cadastro manual (`AlteracaoRequest`), nunca um
 * atalho que escreve a posicao societaria direto.
 *
 * ## As tres garantias do §22
 *
 * O `prompt_base` de cada entrada do catalogo (`config/societario_documentos.
 * php`) e, de proposito, so a instrucao especifica do documento. As tres regras
 * que valem para TODA geracao entram uma unica vez aqui, em `SYSTEM_PROMPT`:
 *
 * 1. Responder em JSON estrito, no formato exigido.
 * 2. Nunca inventar dado que falte no contexto -- declarar como `pendencias`.
 * 3. Propor, nunca decidir ou aplicar.
 *
 * ## Por que a resposta invalida ainda produz uma linha em `ato_geracoes_ia`
 *
 * A chamada ao provedor ja foi paga (`IaExecutor` mede sempre). Se `propor()`
 * so gravasse quando o JSON presta, o credito debitado ficaria sem contrapartida
 * no banco -- ver o comentario da migration. Por isso `interpretarResposta()`
 * sempre devolve algo para persistir, e quem decide 422 vs. 201 e o chamador
 * (`GeracaoIaController`), depois que a linha ja existe.
 */
class GeracaoDocumentoIaService
{
    private const ACAO = 'societario_gerar_alteracao';

    private const SYSTEM_PROMPT = <<<'TXT'
Você é o redator de atos societários do NoJurídico. Três regras não negociáveis, sempre, em qualquer instrução:

1. Responda SOMENTE com um JSON válido, sem nenhum texto fora dele e sem blocos de código (nunca use ```). O JSON tem exatamente três chaves: "alteracoes" (lista), "minuta_html" (string) e "pendencias" (lista de strings).
2. Nunca invente um dado que não esteja no contexto estruturado fornecido, no texto do contrato vigente, na instrução ou na deliberação informada. Quando um campo não puder ser preenchido com o que foi dado, deixe-o de fora e explique o motivo em "pendencias" — nunca chute, estime ou complete um valor por conta própria.
3. Você PROPÕE, nunca decide nem aplica: nada do que você escrever muda a posição societária por si só. Só um humano, revisando e aprovando, faz isso valer.
TXT;

    public function __construct(
        private readonly ContextoSocietarioService $contexto = new ContextoSocietarioService(),
    ) {
    }

    // -------------------------------------------------------------- propor

    /**
     * Propõe uma alteração/ata: uma chamada de IA, sempre com a versão
     * vigente como base (§22). Devolve a geração gravada -- `valida` ou
     * `invalida` -- e lança `GeracaoIaException::respostaInvalida()` no
     * segundo caso, com o `geracao_id` já disponível para auditoria.
     *
     * @param  array<string, mixed>  $deliberacao
     */
    public function propor(
        Sociedade $sociedade,
        string $tipoDocumento,
        string $instrucao,
        array $deliberacao,
        User $usuario,
        ?int $regeneradaDeId = null,
    ): AtoGeracaoIa {
        $versaoVigente = $sociedade->versaoVigente();

        if (!$versaoVigente) {
            throw GeracaoIaException::semVersaoVigente();
        }

        $contexto = $this->contexto->paraSociedade($sociedade);
        $textoBase = $this->contexto->textoDaVersaoVigente($sociedade);
        $documentoRegistrado = $textoBase === null
            ? $this->contexto->documentoRegistradoDaVersaoVigente($sociedade)
            : null;

        $baseDocumental = match (true) {
            $textoBase !== null => AtoGeracaoIa::BASE_TEXTO_EXTRAIDO,
            $documentoRegistrado !== null => AtoGeracaoIa::BASE_DOCUMENTO_ENVIADO,
            default => AtoGeracaoIa::BASE_SOMENTE_ESTRUTURADO,
        };

        $prompt = $this->montarPrompt($tipoDocumento, $instrucao, $deliberacao, $contexto, $textoBase, $baseDocumental);

        $resposta = IaExecutor::executar(
            $sociedade->empresa_id,
            $usuario,
            self::ACAO,
            function (AiService $ai) use ($prompt, $baseDocumental, $documentoRegistrado): RespostaIA {
                // So aqui, DENTRO do funil unico, o arquivo registrado vai ao
                // modelo -- uma chamada so, medida e cobrada como as demais.
                // Nunca quando a extracao local ja deu texto.
                if ($baseDocumental === AtoGeracaoIa::BASE_DOCUMENTO_ENVIADO && $documentoRegistrado) {
                    $caminho = Storage::disk('public')->path($documentoRegistrado->arquivo);

                    // Este caminho manda um arquivo que ja SABEMOS ser dificil
                    // (nao teve texto extraivel) a um provedor que pode
                    // simplesmente recusa-lo -- 400, arquivo nao aceito, PDF
                    // sem conteudo aproveitavel. A `RuntimeException` do
                    // `AiService` viraria 500 com stack trace, expondo caminho
                    // de arquivo do servidor para dizer, no fim, "anexe outro
                    // PDF". Aqui ela vira a recusa de dominio de sempre: 422
                    // com codigo, no padrao dos outros erros do modulo.
                    try {
                        return $ai->analisarDocumento(
                            $caminho,
                            $documentoRegistrado->mime ?: 'application/pdf',
                            $prompt,
                            self::SYSTEM_PROMPT,
                        );
                    } catch (\Throwable $e) {
                        Log::error('Societário: provedor não leu o documento-base da geração', [
                            'ato_id' => $documentoRegistrado->ato_id,
                            'ato_documento_id' => $documentoRegistrado->id,
                            'mime' => $documentoRegistrado->mime,
                            'erro' => $e->getMessage(),
                        ]);

                        throw GeracaoIaException::documentoBaseIlegivel();
                    }
                }

                return $ai->gerarTexto($prompt, self::SYSTEM_PROMPT);
            },
        );

        // `IaExecutor` grava o `IaConsumo` e devolve o id na propria resposta
        // (`RespostaIA::$consumoId`) -- nada de reconsultar "o mais novo da
        // empresa+acao", que amarraria o consumo errado sob duas geracoes
        // concorrentes da mesma empresa (gerar e regenerar em sequencia
        // rapida, por exemplo).
        $consumoId = $resposta->consumoId;

        [$alteracoes, $minutaHtml, $pendencias, $erros] = $this->interpretarResposta($sociedade, $resposta->texto);

        // Truncamento vem ANTES de qualquer leitura do conteudo: uma resposta
        // cortada no teto de tokens quase sempre tambem falha o `json_decode`,
        // e o erro que ficaria gravado seria "a resposta nao e um JSON valido"
        // -- que manda investigar formato quando o problema e tamanho. Vale
        // mesmo se o JSON tiver fechado por acaso: o documento esta incompleto.
        if ($resposta->truncada) {
            $erros = [
                'A resposta excedeu o limite de tokens desta ação e veio cortada antes do fim '
                .'(finish_reason = "length"). O conteúdo recebido está incompleto.',
            ];
            $alteracoes = [];
            $minutaHtml = null;
            $pendencias = [];
        }

        $geracao = AtoGeracaoIa::create([
            'empresa_id' => $sociedade->empresa_id,
            'sociedade_id' => $sociedade->id,
            'versao_base_id' => $versaoVigente->id,
            'acao' => self::ACAO,
            'tipo_documento' => $tipoDocumento,
            'instrucao' => $instrucao,
            'deliberacao' => $deliberacao,
            'status' => $erros ? AtoGeracaoIa::STATUS_INVALIDA : AtoGeracaoIa::STATUS_VALIDA,
            'modelo' => $resposta->modelo,
            'base_documental' => $baseDocumental,
            'resposta_crua' => $resposta->texto,
            'alteracoes' => $erros ? null : $alteracoes,
            'minuta_html' => $erros ? null : $minutaHtml,
            'pendencias' => $erros ? null : $pendencias,
            'erros' => $erros ?: null,
            'ia_consumo_id' => $consumoId,
            'gerada_por' => $usuario->id,
            'regenerada_de_id' => $regeneradaDeId,
        ]);

        if ($resposta->truncada) {
            throw GeracaoIaException::respostaTruncada($geracao->id);
        }

        if ($erros) {
            throw GeracaoIaException::respostaInvalida(
                $geracao->id,
                'A resposta da IA não obedeceu ao formato exigido.',
                $erros,
            );
        }

        return $geracao;
    }

    /**
     * Regenerar e propor de novo, com a instrucao ajustada -- a geracao
     * anterior NAO e tocada (criterio 6): so ganha uma linha nova apontando
     * para ela via `regenerada_de_id`.
     *
     * @param  array<string, mixed>|null  $deliberacao  null reaproveita a da anterior.
     */
    public function regenerar(AtoGeracaoIa $anterior, string $instrucao, ?array $deliberacao, User $usuario): AtoGeracaoIa
    {
        return $this->propor(
            $anterior->sociedade,
            $anterior->tipo_documento,
            $instrucao,
            $deliberacao ?? ($anterior->deliberacao ?? []),
            $usuario,
            $anterior->id,
        );
    }

    // ------------------------------------------------------------- aprovar

    /**
     * Aprova a geração: cria (ou usa) o ato em rascunho, grava as
     * `AlteracaoSocietaria` com `origem = ia`, converte a minuta em DOCX e a
     * vincula como `papel = minuta`, `origem = ia`. Tudo numa transação -- ou
     * o ato fica pronto inteiro, ou não muda nada.
     *
     * "Nova Alteração com IA" tem dois pontos de entrada (C1): a ficha da
     * sociedade, sem ato nenhum ainda -- `$atoExistente = null`, cria um novo
     * -- e o ato JÁ em rascunho, quando alguém começou manualmente e pediu
     * ajuda da IA no meio do caminho. Sem o segundo caminho, essa pessoa
     * terminaria com dois atos para o mesmo fato. `$atoExistente` só é aceito
     * em `rascunho`: qualquer outro estado do workflow é passo que a Fatia A
     * já governa (documento anexado, alteração aplicada, workflow andado) e
     * a geração com IA não pode mexer por baixo.
     *
     * `$descartarAlteracoes` existe para o caminho da obrigação (C4), que
     * aprova sem parada para revisão: ali nenhuma `AlteracaoSocietaria` pode
     * nascer, porque ninguém viu a tabela Campo/Atual/Proposto antes. Ver
     * `paraObrigacao()` para o porquê de descartar em vez de recusar. O que a
     * IA propôs continua gravado na própria geração (`alteracoes`) e nomeado
     * num evento do ato -- descartar aqui é não ESCREVER, nunca apagar.
     */
    public function aprovar(
        AtoGeracaoIa $geracao,
        User $usuario,
        ?AtoSocietario $atoExistente = null,
        bool $descartarAlteracoes = false,
    ): AtoSocietario {
        if ($geracao->foiAprovada()) {
            throw new GeracaoIaException(
                'geracao_ja_aprovada',
                'Esta geração já foi aprovada e já tem um ato vinculado.',
                ['ato_id' => $geracao->ato_id],
            );
        }

        if (!$geracao->estaValida()) {
            throw new GeracaoIaException(
                'geracao_invalida',
                'Esta geração não passou na validação e não pode ser aprovada. Ajuste a instrução e gere de novo.',
                ['geracao_id' => $geracao->id],
            );
        }

        if ($atoExistente) {
            $this->validarAtoParaAprovacao($geracao, $atoExistente);
        }

        return DB::transaction(function () use ($geracao, $usuario, $atoExistente, $descartarAlteracoes) {
            $sociedade = $geracao->sociedade;
            $catalogo = config("societario_documentos.{$geracao->tipo_documento}");

            if ($atoExistente) {
                $ato = $atoExistente;

                $ato->registrarEvento(
                    AtoEvento::EVENTO_COMENTARIO,
                    $usuario,
                    null,
                    null,
                    "Geração com IA #{$geracao->id} aprovada e aplicada a este ato.",
                    ['geracao_id' => $geracao->id],
                );
            } else {
                $ato = AtoSocietario::create([
                    'empresa_id' => $geracao->empresa_id,
                    'sociedade_id' => $sociedade->id,
                    'tipo_ato' => $catalogo['tipo_ato'],
                    'titulo' => $catalogo['rotulo'],
                    'status' => AtoSocietario::STATUS_RASCUNHO,
                    'versao_base_id' => $geracao->versao_base_id,
                    'criado_por' => $usuario->id,
                ]);

                $ato->registrarEvento(
                    AtoEvento::EVENTO_CRIADO,
                    $usuario,
                    null,
                    AtoSocietario::STATUS_RASCUNHO,
                    "Ato {$ato->numero} criado a partir da geração com IA #{$geracao->id}.",
                    ['geracao_id' => $geracao->id],
                );
            }

            $alteracoesPropostas = $geracao->alteracoes ?? [];

            if ($descartarAlteracoes && $alteracoesPropostas !== []) {
                $tipos = array_map(static fn (array $item) => (string) $item['tipo'], $alteracoesPropostas);

                $ato->registrarEvento(
                    AtoEvento::EVENTO_COMENTARIO,
                    $usuario,
                    null,
                    null,
                    'A IA propôs ' . count($tipos) . ' alteração(ões) estruturada(s) ('
                        . implode(', ', $tipos) . ') que NÃO foram registradas neste ato: este caminho '
                        . 'gera o documento sem parada para revisão, e alteração da posição societária só '
                        . 'entra depois de alguém conferir campo a campo. A proposta está guardada na '
                        . "geração #{$geracao->id}; se ela proceder, registre a alteração à mão antes de "
                        . 'validar o registro.',
                    ['geracao_id' => $geracao->id, 'alteracoes_descartadas' => $tipos],
                );

                $alteracoesPropostas = [];
            }

            foreach ($alteracoesPropostas as $item) {
                $alteracao = AlteracaoSocietaria::create([
                    'empresa_id' => $ato->empresa_id,
                    'ato_id' => $ato->id,
                    'tipo' => $item['tipo'],
                    'dados_depois' => $item['dados_depois'],
                    'origem' => AlteracaoSocietaria::ORIGEM_IA,
                ]);

                $ato->registrarEvento(
                    AtoEvento::EVENTO_ALTERACAO_REGISTRADA,
                    $usuario,
                    null,
                    null,
                    "Alteração de \"{$alteracao->tipo}\" registrada pela IA (geração #{$geracao->id}).",
                    ['alteracao_id' => $alteracao->id, 'tipo' => $alteracao->tipo, 'geracao_id' => $geracao->id],
                );
            }

            $titulo = trim(($catalogo['rotulo'] ?? 'Documento') . ' — ' . ($sociedade->parte?->razao_social ?? "Sociedade #{$sociedade->id}"));
            $documento = $this->gerarDocumentoDaMinuta($ato->empresa_id, $titulo, (string) $geracao->minuta_html, $usuario->id);

            $minuta = AtoDocumento::create([
                'empresa_id' => $ato->empresa_id,
                'ato_id' => $ato->id,
                'papel' => AtoDocumento::PAPEL_MINUTA,
                'documento_id' => $documento->id,
                'nome_original' => $documento->titulo,
                'tamanho' => $documento->tamanho_arquivo,
                'versao' => 1,
                'origem' => AtoDocumento::ORIGEM_IA,
                'uploaded_by' => $usuario->id,
            ]);

            $ato->registrarEvento(
                AtoEvento::EVENTO_MINUTA_VINCULADA,
                $usuario,
                null,
                null,
                "Minuta \"{$documento->titulo}\" (v1) gerada por IA e vinculada ao ato.",
                [
                    'papel' => AtoDocumento::PAPEL_MINUTA,
                    'versao' => 1,
                    'ato_documento_id' => $minuta->id,
                    'documento_id' => $documento->id,
                    'geracao_id' => $geracao->id,
                ],
            );

            $geracao->update([
                'status' => AtoGeracaoIa::STATUS_APROVADA,
                'ato_id' => $ato->id,
                'aprovada_em' => now(),
                'aprovada_por' => $usuario->id,
            ]);

            return $ato->refresh();
        });
    }

    /**
     * As três guardas de um ato oferecido para receber a aprovação: mesma
     * sociedade da geração, mesma empresa e em `rascunho`. Qualquer outro
     * estado do workflow (em preparação, assinado, registrado...) recusa --
     * aprovar dentro de um ato já andando mexeria em algo que só a Fatia A
     * governa a partir daí.
     */
    private function validarAtoParaAprovacao(AtoGeracaoIa $geracao, AtoSocietario $ato): void
    {
        if ($ato->empresa_id !== $geracao->empresa_id) {
            throw new GeracaoIaException(
                'ato_de_outra_empresa',
                'Este ato pertence a outra empresa.',
                ['ato_id' => $ato->id],
            );
        }

        if ($ato->sociedade_id !== $geracao->sociedade_id) {
            throw new GeracaoIaException(
                'ato_de_outra_sociedade',
                'Este ato pertence a outra sociedade e não pode receber esta geração.',
                ['ato_id' => $ato->id, 'geracao_id' => $geracao->id],
            );
        }

        if ($ato->status !== AtoSocietario::STATUS_RASCUNHO) {
            throw new GeracaoIaException(
                'ato_fora_do_rascunho',
                'Este ato já saiu do rascunho e não pode mais receber uma geração com IA.',
                ['ato_id' => $ato->id, 'status' => $ato->status],
            );
        }
    }

    // ------------------------------------------------------- obrigacao (C4)

    /**
     * A obrigação societária já sabe sociedade, sócios, percentuais, capital,
     * administradores e exercício -- o mesmo retrato que `propor()` monta via
     * `ContextoSocietarioService`. O que falta é só a deliberação (resultado
     * da votação, destinação do lucro, ressalvas), e é só isso que esta
     * entrada pede.
     *
     * "Gerar documentos" numa obrigação NÃO para na proposta: como o tipo de
     * documento já vem fixado pela obrigação (nenhuma instrução livre),
     * `propor()` e `aprovar()` rodam em sequência -- o mesmo caminho da T3, só
     * sem a parada para revisão de C2, que existe para instrução livre com
     * risco de propor alteração estrutural errada. O ato nasce em `rascunho`,
     * como qualquer outro: quem gerou ainda revê a minuta e o workflow antes
     * de registrar.
     *
     * ## A guarda contra alteração estrutural, e por que DESCARTAR e não recusar
     *
     * A premissa antiga ("as atas mapeadas aqui não propõem `alteracoes`") não
     * se sustenta: `renovacao_mandato -> nomeacao_destituicao` manda, no
     * `prompt_base` do catálogo, reescrever a cláusula da administração com a
     * composição resultante, e `referenciaDoContrato()` ensina o formato de
     * `alteracoes` em TODO prompt. O modelo pode devolver alteração estruturada
     * neste caminho -- e ela viraria `AlteracaoSocietaria(origem=ia)` sem que
     * ninguém tivesse visto a tabela Campo/Atual/Proposto, que é a revisão que
     * este caminho pula de propósito.
     *
     * A guarda é explícita e o comportamento é deliberado: as `alteracoes` são
     * DESCARTADAS (não escritas) e registradas num evento do ato, em vez de a
     * geração inteira ser recusada. Recusar transformaria a renovação de
     * mandato -- um tipo que o catálogo mapeia e cujo prompt praticamente pede
     * a alteração -- num 422 depois de a chamada de IA já ter sido paga, isto
     * é, um beco sem saída num fluxo legítimo. Descartar preserva a garantia
     * que importa (nada estrutural entra sem revisão humana informada) sem
     * perder o documento, e não perde informação: a proposta continua em
     * `ato_geracoes_ia.alteracoes`, o evento do ato nomeia o que foi
     * descartado e a resposta da API devolve `alteracoes_ignoradas` para a
     * tela avisar quem gerou.
     *
     * @param  array<string, mixed>  $deliberacao
     * @return array{tipo_documento: string, geracao: AtoGeracaoIa, ato: AtoSocietario, alteracoes_ignoradas: array<int, string>}
     *
     * @throws GeracaoIaException `tipo_obrigacao_sem_documento` quando o tipo
     *                            da obrigação não tem documento no catálogo;
     *                            `deliberacao_incompleta` nomeando os campos
     *                            obrigatórios que faltam; `deliberacao_invalida`
     *                            nomeando os campos presentes em formato ou
     *                            valor que o catálogo não aceita (mesma regra
     *                            de `GeracaoIaRequest::regrasDeliberacao()`,
     *                            a que C1 usa); os demais códigos de
     *                            `propor()` e `aprovar()` (ex.:
     *                            `sem_versao_vigente`).
     */
    public function paraObrigacao(ObrigacaoSocietaria $obrigacao, array $deliberacao, User $usuario): array
    {
        $tipoDocumento = self::tipoDocumentoDaObrigacao($obrigacao);

        if ($tipoDocumento === null) {
            throw GeracaoIaException::semDocumentoParaTipoDeObrigacao($obrigacao->tipo);
        }

        $catalogo = config("societario_documentos.{$tipoDocumento}", []);

        $this->validarDeliberacao($tipoDocumento, $catalogo['campos_deliberacao'] ?? [], $deliberacao);

        $sociedade = $obrigacao->sociedade;
        if (!$sociedade) {
            throw new GeracaoIaException(
                'obrigacao_sem_sociedade',
                'Esta obrigação não está vinculada a uma sociedade.',
                ['obrigacao_id' => $obrigacao->id],
            );
        }

        $geracao = $this->propor(
            $sociedade,
            $tipoDocumento,
            $this->instrucaoDaObrigacao($obrigacao, $catalogo),
            $deliberacao,
            $usuario,
        );

        $alteracoesIgnoradas = array_values(array_map(
            static fn (array $item) => (string) $item['tipo'],
            $geracao->alteracoes ?? [],
        ));

        $ato = $this->aprovar($geracao, $usuario, null, descartarAlteracoes: true);

        DB::transaction(function () use ($obrigacao, $ato, $geracao, $usuario) {
            $obrigacao->forceFill(['ato_id' => $ato->id])->save();

            $obrigacao->registrarEvento(
                ObrigacaoEvento::EVENTO_ATO_VINCULADO,
                $usuario,
                "Ato {$ato->numero} gerado por IA e vinculado à obrigação.",
                ['ato_id' => $ato->id, 'numero' => $ato->numero, 'geracao_id' => $geracao->id],
            );
        });

        $ato->registrarEvento(
            AtoEvento::EVENTO_COMENTARIO,
            $usuario,
            null,
            null,
            "Ato gerado por IA a partir da obrigação \"{$obrigacao->titulo}\" (#{$obrigacao->id}).",
            ['obrigacao_id' => $obrigacao->id],
        );

        return [
            'tipo_documento' => $tipoDocumento,
            'geracao' => $geracao,
            'ato' => $ato,
            'alteracoes_ignoradas' => $alteracoesIgnoradas,
        ];
    }

    /**
     * O tipo de documento que esta obrigação produz, pelo mapa do catálogo --
     * ou `null` quando o tipo da obrigação não tem documento correspondente
     * (ex.: `reuniao_conselho`, `integralizacao_capital`, `arquivamento_ato`,
     * `demonstracoes_financeiras`, `personalizada`: nenhum é uma ata ou
     * alteração que a IA redige, e forçar um mapeamento aqui proporia um
     * documento que não é o que a obrigação pede).
     *
     * `ago_reuniao_socios` é o único caso que depende da sociedade: o mesmo
     * tipo de obrigação cobre a AGO de uma S.A. e a reunião de sócios de uma
     * Ltda -- o nome do tipo já junta as duas.
     *
     * Público (e não só interno a `paraObrigacao`) porque o `GET
     * .../documentos-disponiveis` também precisa resolver o tipo sem gerar
     * nada, só para mostrar os campos exigidos.
     */
    public static function tipoDocumentoDaObrigacao(ObrigacaoSocietaria $obrigacao): ?string
    {
        if ($obrigacao->tipo === ObrigacaoSocietaria::TIPO_AGO_REUNIAO_SOCIOS) {
            return $obrigacao->sociedade?->tipo_societario === Sociedade::TIPO_SA
                ? 'ata_assembleia'
                : 'ata_reuniao_socios';
        }

        return match ($obrigacao->tipo) {
            ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS => 'aprovacao_contas',
            ObrigacaoSocietaria::TIPO_ASSEMBLEIA => 'ata_assembleia',
            ObrigacaoSocietaria::TIPO_RENOVACAO_MANDATO => 'nomeacao_destituicao',
            default => null,
        };
    }

    /**
     * A deliberação contra o catálogo, em duas passadas -- presença primeiro,
     * formato depois. **Não reimplementa** "o que é um número" ou "quais são
     * as opções válidas de `selecao`": a segunda passada roda exatamente as
     * regras de `GeracaoIaRequest::regrasDeliberacao()`, a mesma classe que
     * C1 usa para validar o corpo do `POST .../geracoes` -- a mesma porta
     * para o mesmo tipo de dado, em vez de uma segunda regra que pudesse
     * divergir da primeira em silêncio.
     *
     * A ordem importa: só roda a segunda passada depois que a primeira NÃO
     * encontrou nada faltando, então qualquer falha de `Validator` aqui é
     * sempre de formato/valor -- nunca de campo ausente (esse já teria
     * lançado antes) -- e a mensagem certa (`deliberacao_incompleta` vs.
     * `deliberacao_invalida`) sai sem precisar inspecionar qual regra do
     * Laravel falhou.
     *
     * @param  array<int, array<string, mixed>>  $camposDeliberacao
     * @param  array<string, mixed>  $deliberacao
     */
    private function validarDeliberacao(string $tipoDocumento, array $camposDeliberacao, array $deliberacao): void
    {
        if ($camposDeliberacao === []) {
            return;
        }

        $faltando = $this->camposObrigatoriosFaltando($camposDeliberacao, $deliberacao);
        if ($faltando !== []) {
            throw GeracaoIaException::deliberacaoIncompleta($faltando);
        }

        $validador = Validator::make(
            ['deliberacao' => $deliberacao],
            GeracaoIaRequest::regrasDeliberacao($tipoDocumento),
            GeracaoIaRequest::mensagens(),
            GeracaoIaRequest::atributosDeliberacao($tipoDocumento),
        );

        if ($validador->fails()) {
            throw GeracaoIaException::deliberacaoInvalida(
                $this->camposInvalidosDoErro($camposDeliberacao, $validador->errors()->keys())
            );
        }
    }

    /**
     * Os `campos_deliberacao` do catálogo marcados `obrigatorio` que não
     * vieram preenchidos -- vazio, string em branco ou ausentes. `false` de
     * um campo booleano NÃO conta como faltando: é um valor, não um buraco.
     *
     * @param  array<int, array<string, mixed>>  $camposDeliberacao
     * @param  array<string, mixed>  $deliberacao
     * @return array<int, array{nome: string, rotulo: string}>
     */
    private function camposObrigatoriosFaltando(array $camposDeliberacao, array $deliberacao): array
    {
        $faltando = [];

        foreach ($camposDeliberacao as $campo) {
            if (empty($campo['obrigatorio'])) {
                continue;
            }

            $valor = $deliberacao[$campo['nome']] ?? null;
            $vazio = $valor === null || (is_string($valor) && trim($valor) === '');

            if ($vazio) {
                $faltando[] = ['nome' => $campo['nome'], 'rotulo' => $campo['rotulo']];
            }
        }

        return $faltando;
    }

    /**
     * Traduz as chaves que o `Validator` reprovou (`deliberacao.<nome>`) para
     * o mesmo formato de `deliberacao_incompleta` -- `{nome, rotulo}`, mais
     * `esperado` (o que o campo aceita, em pt-BR) para a mensagem dizer o que
     * fazer, não só o que está errado.
     *
     * @param  array<int, array<string, mixed>>  $camposDeliberacao
     * @param  array<int, string>  $chavesComErro
     * @return array<int, array{nome: string, rotulo: string, esperado: string}>
     */
    private function camposInvalidosDoErro(array $camposDeliberacao, array $chavesComErro): array
    {
        $porNome = [];
        foreach ($camposDeliberacao as $campo) {
            $porNome[$campo['nome']] = $campo;
        }

        $invalidos = [];
        foreach ($chavesComErro as $chave) {
            $nome = str_starts_with($chave, 'deliberacao.') ? substr($chave, strlen('deliberacao.')) : $chave;
            $campo = $porNome[$nome] ?? ['nome' => $nome, 'rotulo' => $nome, 'tipo' => null];

            $invalidos[] = [
                'nome' => $nome,
                'rotulo' => $campo['rotulo'] ?? $nome,
                'esperado' => $this->descricaoDoTipoEsperado($campo),
            ];
        }

        return $invalidos;
    }

    /** O que cada `tipo` de `campos_deliberacao` aceita, em pt-BR -- para a mensagem de erro dizer o que fazer. */
    private function descricaoDoTipoEsperado(array $campo): string
    {
        return match ($campo['tipo'] ?? null) {
            'data' => 'uma data no formato AAAA-MM-DD',
            'numero' => 'um número',
            'moeda' => 'um valor monetário (número, sem símbolo)',
            'percentual' => 'um percentual entre 0 e 100',
            'booleano' => 'verdadeiro ou falso',
            'selecao' => 'uma destas opções: ' . implode(', ', array_keys($campo['opcoes'] ?? [])),
            default => 'um texto',
        };
    }

    /**
     * A instrução é gerada aqui, não digitada por ninguém (§17): "gerar
     * documentos" numa obrigação pede só os dados da deliberação, e o resto
     * do prompt (sociedade, quadro, capital, administração) já vem do
     * contexto estruturado que `propor()` monta sozinho.
     *
     * @param  array<string, mixed>  $catalogo
     */
    private function instrucaoDaObrigacao(ObrigacaoSocietaria $obrigacao, array $catalogo): string
    {
        $partes = [
            "Redija o documento \"{$catalogo['rotulo']}\" para cumprir a obrigação societária "
                . "\"{$obrigacao->titulo}\".",
        ];

        if ($obrigacao->descricao) {
            $partes[] = "Descrição da obrigação: {$obrigacao->descricao}.";
        }

        if ($obrigacao->data_limite) {
            $partes[] = 'Prazo da obrigação: ' . $obrigacao->data_limite->format('d/m/Y') . '.';
        }

        $partes[] = 'Use exclusivamente os dados estruturados da sociedade e os dados da '
            . 'deliberação informados a seguir -- nenhum outro dado foi digitado por um humano.';

        return implode(' ', $partes);
    }

    // ---------------------------------------------------- resposta da IA

    /**
     * Decodifica e valida a resposta contra o contrato de `dados_depois` da
     * Fatia A. Nunca preenche o que falta -- so passa adiante o que a IA
     * escreveu, ou reprova.
     *
     * @return array{0: array<int, array{tipo: string, dados_depois: array<string, mixed>}>, 1: ?string, 2: array<int, string>, 3: array<int, string>}
     */
    private function interpretarResposta(Sociedade $sociedade, string $textoCru): array
    {
        $decodificado = $this->decodificarJson($textoCru);

        if ($decodificado === null) {
            return [[], null, [], ['A resposta não é um JSON válido.']];
        }

        if (!isset($decodificado['minuta_html']) || !is_string($decodificado['minuta_html']) || trim($decodificado['minuta_html']) === '') {
            return [[], null, [], ['A resposta não trouxe "minuta_html" como texto.']];
        }

        if (!array_key_exists('alteracoes', $decodificado) || !is_array($decodificado['alteracoes'])) {
            return [[], null, [], ['A resposta não trouxe "alteracoes" como lista.']];
        }

        [$alteracoesValidas, $erros] = $this->validarAlteracoes($sociedade, $decodificado['alteracoes']);

        if ($erros) {
            return [[], null, [], $erros];
        }

        $pendenciasBrutas = is_array($decodificado['pendencias'] ?? null) ? $decodificado['pendencias'] : [];
        $pendencias = array_values(array_map(static fn ($p) => is_string($p) ? $p : json_encode($p), $pendenciasBrutas));

        return [$alteracoesValidas, $decodificado['minuta_html'], $pendencias, []];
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
     * Cada item de `alteracoes` passa pelo MESMO `AlteracaoRequest` do
     * cadastro manual (critério 8) -- mesma porta, mesma regra. Tipo
     * inexistente, tipo repetido (fora `outro`), sócio/pessoa de outra
     * empresa ou duplicado: tudo aqui, na mesma passada.
     *
     * @param  array<int, mixed>  $itens
     * @return array{0: array<int, array{tipo: string, dados_depois: array<string, mixed>}>, 1: array<int, string>}
     */
    private function validarAlteracoes(Sociedade $sociedade, array $itens): array
    {
        $vistos = [];
        $validas = [];
        $erros = [];

        foreach ($itens as $indice => $item) {
            if (!is_array($item) || !isset($item['tipo']) || !is_array($item['dados_depois'] ?? null)) {
                $erros[] = "alteracoes.{$indice}: formato inválido (esperado {\"tipo\", \"dados_depois\"}).";
                continue;
            }

            $tipo = (string) $item['tipo'];

            if (!in_array($tipo, AlteracaoSocietaria::TIPOS, true)) {
                $erros[] = "alteracoes.{$indice}.tipo: \"{$tipo}\" não é um tipo de alteração válido.";
                continue;
            }

            if ($tipo !== AlteracaoSocietaria::TIPO_OUTRO && in_array($tipo, $vistos, true)) {
                $erros[] = "alteracoes.{$indice}.tipo: \"{$tipo}\" duplicado na mesma resposta.";
                continue;
            }

            $validador = Validator::make(
                ['dados_depois' => $item['dados_depois']],
                AlteracaoRequest::regrasDoConteudo($tipo),
                AlteracaoRequest::mensagens(),
            );

            if ($validador->fails()) {
                foreach ($validador->errors()->all() as $mensagem) {
                    $erros[] = "alteracoes.{$indice} ({$tipo}): {$mensagem}";
                }
                continue;
            }

            $dadosDepois = $validador->validated()['dados_depois'];

            if ($tipo === AlteracaoSocietaria::TIPO_ADMINISTRACAO) {
                try {
                    AlteracaoRequest::conferirCoerenciaDosMandatos($dadosDepois);
                } catch (ValidationException $e) {
                    foreach ($e->errors() as $mensagens) {
                        foreach ($mensagens as $mensagem) {
                            $erros[] = "alteracoes.{$indice} ({$tipo}): {$mensagem}";
                        }
                    }
                    continue;
                }
            }

            if ($erroPessoas = $this->conferirPessoas($sociedade, $tipo, $dadosDepois)) {
                $erros[] = "alteracoes.{$indice} ({$tipo}): {$erroPessoas}";
                continue;
            }

            $vistos[] = $tipo;
            $validas[] = ['tipo' => $tipo, 'dados_depois' => $dadosDepois];
        }

        return [$validas, $erros];
    }

    /**
     * As mesmas três conferências de `AlteracaoController::conferirPessoas`:
     * pessoa da mesma empresa, sem repetição e a sociedade nunca sócia de si
     * mesma. Copiado, não reaproveitado -- lá é privado ao controller do
     * cadastro manual, e o formato de retorno aqui é outro (string, não
     * `JsonResponse`).
     *
     * @param  array<string, mixed>  $dados
     */
    private function conferirPessoas(Sociedade $sociedade, string $tipo, array $dados): ?string
    {
        [$chave, $campo] = match ($tipo) {
            AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO => ['participacoes', 'socio_parte_id'],
            AlteracaoSocietaria::TIPO_ADMINISTRACAO => ['administracoes', 'pessoa_parte_id'],
            default => [null, null],
        };

        if (!$chave) {
            return null;
        }

        $ids = array_map(fn ($linha) => (int) ($linha[$campo] ?? 0), $dados[$chave] ?? []);

        if ($tipo === AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO && count($ids) !== count(array_unique($ids))) {
            return 'o mesmo sócio aparece mais de uma vez no quadro proposto.';
        }

        if ($tipo === AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO
            && $sociedade->parte_id
            && in_array((int) $sociedade->parte_id, $ids, true)) {
            return 'a sociedade não pode ser sócia dela mesma.';
        }

        $daEmpresa = Parte::where('empresa_id', $sociedade->empresa_id)
            ->whereIn('id', $ids)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($ids as $id) {
            if (!in_array($id, $daEmpresa, true)) {
                return 'referencia a uma pessoa que não existe nesta empresa.';
            }
        }

        return null;
    }

    // --------------------------------------------------------------- prompt

    /**
     * @param  array<string, mixed>  $deliberacao
     * @param  array<string, mixed>  $contexto
     */
    private function montarPrompt(
        string $tipoDocumento,
        string $instrucao,
        array $deliberacao,
        array $contexto,
        ?string $textoBase,
        string $baseDocumental,
    ): string {
        $catalogo = config("societario_documentos.{$tipoDocumento}", []);

        $blocos = [
            $catalogo['prompt_base'] ?? '',
            "FORMATO DE SAÍDA (JSON estrito, sem texto fora dele):\n" . $this->exemploDeFormato(),
            "CONTRATO DE \"dados_depois\" POR TIPO DE ALTERAÇÃO (use exatamente estas chaves; não crie chaves novas):\n"
                . $this->referenciaDoContrato(),
            "DADOS ESTRUTURADOS ATUAIS DA SOCIEDADE (a posição vigente — verdade para tudo que a instrução NÃO pedir para mudar):\n"
                . json_encode($contexto, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
        ];

        $blocos[] = match ($baseDocumental) {
            AtoGeracaoIa::BASE_TEXTO_EXTRAIDO => "TEXTO DO CONTRATO VIGENTE (documento-base a preservar onde não for alterado):\n{$textoBase}",
            AtoGeracaoIa::BASE_DOCUMENTO_ENVIADO => 'O arquivo do contrato vigente está anexado a esta chamada — leia-o como documento-base.',
            default => 'Não há documento-base disponível para esta sociedade: use somente os dados estruturados acima.',
        };

        if ($deliberacao) {
            $blocos[] = "DADOS DA DELIBERAÇÃO INFORMADOS PELO USUÁRIO:\n"
                . json_encode($deliberacao, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }

        $blocos[] = "INSTRUÇÃO DO USUÁRIO:\n{$instrucao}";

        return implode("\n\n", array_filter($blocos, fn ($b) => trim((string) $b) !== ''));
    }

    private function exemploDeFormato(): string
    {
        return json_encode([
            'alteracoes' => [
                ['tipo' => 'endereco', 'dados_depois' => ['logradouro' => '...', 'numero' => '...']],
            ],
            'minuta_html' => '<p>...</p>',
            'pendencias' => ['descreva aqui o que faltou para completar algum campo, se faltou'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    private function referenciaDoContrato(): string
    {
        return implode("\n", [
            '- "razao_social": {"razao_social": string}',
            '- "nome_fantasia": {"nome_fantasia": string}',
            '- "endereco": {"cep", "logradouro", "numero", "complemento", "bairro", "cidade", "uf": strings, informe só o que muda}',
            '- "objeto_social": {"objeto_social": string}',
            '- "capital": {"capital_social": número (obrigatório), "capital_integralizado", "quantidade_quotas", "valor_nominal": números opcionais}',
            '- "quadro_societario": {"participacoes": [{"socio_parte_id": número, "percentual": número até 4 casas, "quantidade_quotas", "valor_participacao": opcionais}]} — '
                . 'LISTA COMPLETA do quadro após a alteração, nunca o delta; use os "socio_parte_id" do quadro vigente acima, nunca invente um id',
            '- "administracao": {"administracoes": [{"pessoa_parte_id": número, "cargo": administrador|diretor|diretor_presidente|conselheiro|presidente_conselho|procurador|outro, '
                . '"cargo_descricao" (se cargo=outro), "data_nomeacao", "mandato_indeterminado": booleano, "data_fim", "forma_representacao": isolada|conjunta|conjunta_com_procurador|outra}]} — '
                . 'LISTA COMPLETA da administração após a alteração; use os "pessoa_parte_id" já citados no contexto, nunca invente um id',
            '- "outro": {"descricao": string}',
        ]);
    }

    // ---------------------------------------------------------------- docx

    /** A minuta vira um `Documento` do módulo Documentos, como toda minuta do ato (ver `AtoDocumentoController::minuta`). */
    private function gerarDocumentoDaMinuta(int $empresaId, string $titulo, string $minutaHtml, int $userId): Documento
    {
        $dom = new \DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        $dom->loadHTML(
            '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $minutaHtml . '</body></html>',
            LIBXML_NOERROR | LIBXML_NOWARNING,
        );
        libxml_clear_errors();

        $body = $dom->getElementsByTagName('body')->item(0);
        $limpo = '';
        if ($body) {
            foreach ($body->childNodes as $filho) {
                $limpo .= $dom->saveXML($filho);
            }
        }

        $limpo = preg_replace('/<\?xml[^?]*\?>/', '', $limpo) ?? $limpo;
        if (trim(strip_tags($limpo)) === '') {
            $limpo = '<p> </p>';
        }

        // Mesma sanitizacao de DocumentoController::finalizar() para HTML ir
        // ao PhpWord sem quebrar em atributo que ele nao entende.
        $limpo = preg_replace('/\s+colspan\s*=\s*"[^"]*"/i', '', $limpo) ?? $limpo;
        $limpo = preg_replace('/\s+rowspan\s*=\s*"[^"]*"/i', '', $limpo) ?? $limpo;
        $limpo = preg_replace('/\s+bgcolor\s*=\s*"[^"]*"/i', '', $limpo) ?? $limpo;
        $limpo = preg_replace('/\s+data-[a-z-]+\s*=\s*"[^"]*"/i', '', $limpo) ?? $limpo;
        $limpo = preg_replace('/<\/?colgroup[^>]*>/i', '', $limpo) ?? $limpo;
        $limpo = preg_replace('/<col[^>]*\/?>/', '', $limpo) ?? $limpo;

        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $phpWord->setDefaultFontName('Calibri');
        $phpWord->setDefaultFontSize(11);
        $section = $phpWord->addSection([
            'marginTop' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(2.5),
            'marginBottom' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(2.5),
            'marginLeft' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(3),
            'marginRight' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(3),
        ]);
        \PhpOffice\PhpWord\Shared\Html::addHtml($section, '<body>' . $limpo . '</body>', false, false);

        // Caminho resolvido pelo disco `public` (nao por `storage_path()` cru):
        // em teste, `Storage::fake('public')` troca a raiz do disco por um
        // diretorio temporario, e o PhpWord precisa gravar NESSA raiz para que
        // o arquivo exista onde o resto do modulo (download, `exists()`) vai
        // procura-lo depois.
        $relativo = "documentos/{$empresaId}/minuta_ia_" . uniqid() . '.docx';
        $caminhoAbsoluto = Storage::disk('public')->path($relativo);

        $diretorio = dirname($caminhoAbsoluto);
        if (!is_dir($diretorio)) {
            mkdir($diretorio, 0755, true);
        }

        \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007')->save($caminhoAbsoluto);

        return Documento::create([
            'empresa_id' => $empresaId,
            'titulo' => $titulo,
            'descricao' => 'Minuta gerada por IA -- revise antes de assinar.',
            'status' => Documento::STATUS_RASCUNHO,
            'tipo_arquivo' => 'docx',
            'arquivo_path' => $relativo,
            'conteudo_html' => $minutaHtml,
            'tamanho_arquivo' => @filesize($caminhoAbsoluto) ?: null,
            'is_externo' => false,
            'versao' => 1,
            'created_by' => $userId,
        ]);
    }
}
