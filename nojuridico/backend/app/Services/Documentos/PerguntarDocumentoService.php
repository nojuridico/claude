<?php

namespace App\Services\Documentos;

use App\Models\Documento;
use App\Models\DocumentoTexto;
use App\Models\User;
use App\Services\AiService;
use App\Services\Ia\IaExecutor;
use Illuminate\Support\Facades\Log;

/**
 * Camada 1 da IA que le e busca dentro dos documentos (spec
 * `2026-09-22-ia-busca-em-documentos.md`): responde uma pergunta sobre UM
 * documento com o TEXTO INTEIRO dele no contexto -- sem busca, sem trecho,
 * sem embedding (decisao central da spec: "esse contrato tem a clausula X?"
 * e pergunta de AUSENCIA, e so confiavel com o documento inteiro na frente
 * do modelo).
 *
 * Quem chama garante, ANTES de instanciar este servico: que o usuario pode
 * ver o documento (via `Documento` com o global scope `PastaSigilosaScope`
 * ja aplicado) e que o texto esta `pronto` (`TextoDocumentoService::
 * pronto()`). Este servico nao sabe nada de sigilo nem de permissao -- so
 * sabe montar a chamada, debitar via `IaExecutor` e VERIFICAR cada citacao
 * antes de devolver.
 */
class PerguntarDocumentoService
{
    /**
     * Quantas trocas (pergunta+resposta) do historico enviado pelo front
     * entram na chamada -- o resto e descartado aqui, no servidor, mesmo
     * que o front mande mais. Nao ha persistencia de conversa nesta versao
     * (o front reenvia o historico a cada pergunta), entao o unico lugar
     * que pode aplicar um teto e este.
     *
     * 6 trocas (12 mensagens) cobre uma conversa de esclarecimento tipica
     * ("e a multa? e o reajuste? e se eu rescindir antes?") sem o historico
     * competir de verdade com o orcamento de tokens -- quem domina o
     * orcamento e o documento inteiro (ver TETO_TOKENS_ENTRADA), nao o
     * historico de chat, que aqui e so contexto de conversa, texto curto.
     */
    private const HISTORICO_MAX_TROCAS = 6;

    /**
     * Teto seguro de tokens de ENTRADA (documento + historico + pergunta +
     * prompt de sistema) para a acao `perguntar_documento`.
     *
     * O Luna tem contexto de 1.050.000 tokens, ENTRADA+SAIDA somadas. Este
     * teto deixa 150.000 tokens de folga -- bem mais que o piso de saida
     * declarado para a acao (`config('ia.max_tokens_por_acao.
     * perguntar_documento')`, 16.000): a diferenca (~134.000 tokens) e
     * margem para o erro da propria estimativa, que e grosseira
     * (`ceil(mb_strlen/4)`, a mesma conta de `DocumentoTexto::
     * tokens_estimados`) e tende a UNDERCOUNT texto em portugues
     * (acentuacao, numeros, tabelas de clausula) frente ao tokenizer real.
     * Sem essa folga, um documento perto do teto por chars/4 poderia passar
     * da conta de tokens de verdade e a chamada falhar no provedor em vez
     * de ser recusada aqui, ANTES de gastar credito.
     */
    public const TETO_TOKENS_ENTRADA = 900_000;

    private const SYSTEM_PROMPT = <<<'PROMPT'
Você é um assistente jurídico que responde perguntas sobre UM documento específico, cujo texto integral foi extraído e está na mensagem anterior (marcada "DOCUMENTO"). O texto pode conter marcadores [[PÁGINA n]] indicando o início de cada página.

Regras, sem exceção:
1. Responda SOMENTE com base no conteúdo do documento fornecido. Nunca use conhecimento externo sobre o assunto, nunca invente cláusula, número, data, valor ou nome que não esteja literalmente no texto.
2. Responda sempre em português.
3. Para CADA afirmação relevante da sua resposta, inclua uma citação com o TRECHO LITERAL do documento que a sustenta (copiado exatamente como está no texto, sem paráfrase) e a página de onde veio (o número que aparece no marcador [[PÁGINA n]] mais próximo antes do trecho; null se o documento não tiver marcadores de página).
4. Quando a informação perguntada NÃO existir no documento, diga isso claramente ("Não consta no documento...") em vez de tentar adivinhar ou ficar em silêncio sobre a ausência — dizer "não consta" é o resultado correto e esperado quando o texto inteiro foi lido e a informação de fato não está nele.
5. Distinga duas situações diferentes: (a) a informação simplesmente NÃO APARECE no documento ("não consta"); (b) o documento MENCIONA o assunto mas de forma incompleta, condicional ou pouco clara ("consta, mas é ambíguo/parcial sobre isso") — nesses casos use "parcial", não "não consta".
6. Se a pergunta pedir para localizar algo específico (ex.: "existe cláusula de multa?") e você encontrar mais de uma ocorrência relevante, cite as ocorrências que encontrar, não só a primeira.

Responda SEMPRE em JSON válido, sem markdown, sem blocos de código, apenas o JSON puro, no formato exato:
{
  "resposta": "resposta em texto corrido, em português, explicando o que foi encontrado (ou a ausência)",
  "citacoes": [
    { "trecho": "trecho literal copiado do documento", "pagina": 3 }
  ],
  "consta": "sim" | "nao" | "parcial"
}

"consta" resume o resultado da pergunta em relação ao documento: "sim" quando a informação pedida está claramente presente, "nao" quando não está presente, "parcial" quando o documento toca no assunto sem responder por completo (ambiguidade, condição não detalhada, informação incompleta). Se a pergunta não for do tipo "existe/consta" (ex.: "quem são as partes?"), ainda assim preencha "consta" com o valor que melhor descreve se o documento respondeu à pergunta.

Se não houver nenhuma citação aplicável (por exemplo, a resposta inteira é "não consta"), devolva "citacoes": [].
PROMPT;

    /**
     * Historico bruto (do front, `{papel, texto}[]`) sanitizado e cortado
     * para as ultimas `HISTORICO_MAX_TROCAS` trocas -- item com `papel`
     * fora de usuario/assistente ou `texto` vazio e descartado, nunca
     * mandado ao modelo como veio.
     *
     * @param  array<int, array{papel?: mixed, texto?: mixed}>  $historicoBruto
     * @return array<int, array{papel: string, texto: string}>
     */
    public static function limitarHistorico(array $historicoBruto): array
    {
        $valido = [];

        foreach ($historicoBruto as $item) {
            $papel = $item['papel'] ?? null;
            $texto = trim((string) ($item['texto'] ?? ''));

            if (!in_array($papel, ['usuario', 'assistente'], true) || $texto === '') {
                continue;
            }

            $valido[] = ['papel' => $papel, 'texto' => $texto];
        }

        return array_slice($valido, -(self::HISTORICO_MAX_TROCAS * 2));
    }

    /**
     * Estimativa grosseira (chars/4, a mesma conta de
     * `DocumentoTexto::tokens_estimados`) do total de tokens de ENTRADA que
     * esta chamada vai gastar -- documento + historico + pergunta + prompt
     * de sistema. Comparado contra `TETO_TOKENS_ENTRADA` ANTES de chamar a
     * IA (ver docblock da constante).
     *
     * @param  array<int, array{papel: string, texto: string}>  $historicoLimitado
     */
    public static function estimarTokensEntrada(DocumentoTexto $textoDocumento, array $historicoLimitado, string $pergunta): int
    {
        $tokensDocumento = $textoDocumento->tokens_estimados
            ?? (int) ceil(mb_strlen((string) $textoDocumento->texto) / 4);
        $tokensHistorico = (int) ceil(mb_strlen(implode(' ', array_column($historicoLimitado, 'texto'))) / 4);
        $tokensPergunta = (int) ceil(mb_strlen($pergunta) / 4);
        $tokensSistema = (int) ceil(mb_strlen(self::SYSTEM_PROMPT) / 4);

        return $tokensDocumento + $tokensHistorico + $tokensPergunta + $tokensSistema;
    }

    /**
     * Manda o documento inteiro + historico + pergunta para a IA (via
     * `IaExecutor`, acao `perguntar_documento`) e devolve a resposta JA com
     * cada citacao verificada contra o texto de origem.
     *
     * @param  array<int, array{papel: string, texto: string}>  $historicoLimitado  Ja passado por `limitarHistorico()`.
     * @return array{resposta: string, citacoes: array<int, array{trecho: string, pagina: ?int, verificada: bool}>, consta: ?string}
     */
    public function responder(Documento $documento, DocumentoTexto $textoDocumento, string $pergunta, array $historicoLimitado, ?User $usuario): array
    {
        $textoOrigem = (string) $textoDocumento->texto;

        $mensagens = [
            ['role' => 'user', 'content' => "DOCUMENTO (texto integral extraído do arquivo atual, com marcadores de página quando existem):\n\n{$textoOrigem}"],
            // Fecha o turno do documento antes do historico/pergunta comecarem
            // -- sem esta resposta sintetica, a lista de mensagens teria dois
            // "user" em sequencia, formato que a API de chat aceita mas que
            // deixa a conversa mais clara para o proprio modelo interpretar.
            ['role' => 'assistant', 'content' => 'Li o documento inteiro. Vou responder só com base nele, citando o trecho literal e a página de cada afirmação, e dizendo claramente quando algo não constar.'],
        ];

        foreach ($historicoLimitado as $item) {
            $mensagens[] = [
                'role' => $item['papel'] === 'usuario' ? 'user' : 'assistant',
                'content' => $item['texto'],
            ];
        }

        $mensagens[] = ['role' => 'user', 'content' => $pergunta];

        $resposta = IaExecutor::executar(
            $documento->empresa_id,
            $usuario,
            'perguntar_documento',
            fn (AiService $s) => $s->conversar($mensagens, self::SYSTEM_PROMPT)
        );

        $dados = $this->decodificarResposta($resposta->texto);

        $citacoes = [];
        foreach ((array) ($dados['citacoes'] ?? []) as $citacao) {
            if (!is_array($citacao)) {
                continue;
            }

            $trecho = trim((string) ($citacao['trecho'] ?? ''));
            if ($trecho === '') {
                continue;
            }

            $pagina = $citacao['pagina'] ?? null;

            $citacoes[] = [
                'trecho' => $trecho,
                'pagina' => is_numeric($pagina) ? (int) $pagina : null,
                // O PONTO CENTRAL desta camada: citação que o modelo devolveu
                // mas que não existe literalmente no texto de origem chega ao
                // usuário MARCADA como não verificada -- nunca escondida, e
                // nunca apresentada como se fosse confiável (ver
                // VerificacaoCitacaoService e a interface, que exibe o aviso).
                'verificada' => VerificacaoCitacaoService::verificar($textoOrigem, $trecho),
            ];
        }

        $consta = $dados['consta'] ?? null;
        if (!in_array($consta, ['sim', 'nao', 'parcial'], true)) {
            // Fora do enum esperado (ou ausente): o front trata null como
            // "sem classificação" em vez de fingir uma resposta que a IA não
            // deu nesse formato.
            $consta = null;
        }

        return [
            'resposta' => trim((string) ($dados['resposta'] ?? '')),
            'citacoes' => $citacoes,
            'consta' => $consta,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodificarResposta(string $texto): array
    {
        $limpo = preg_replace('/^```(json)?\s*/i', '', $texto) ?? $texto;
        $limpo = preg_replace('/\s*```\s*$/', '', $limpo) ?? $limpo;
        $limpo = trim($limpo);

        $dados = json_decode($limpo, true);

        if (!is_array($dados)) {
            Log::warning('IA retornou JSON invalido em perguntar_documento', ['resultado' => $texto]);
            throw new \RuntimeException('A IA não conseguiu formular uma resposta válida para esta pergunta. Tente reformular.');
        }

        return $dados;
    }
}
