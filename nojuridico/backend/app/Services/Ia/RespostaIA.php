<?php

namespace App\Services\Ia;

/**
 * O texto que a IA devolveu e o que ele custou.
 *
 * Antes, `gerarTexto()` devolvia so a string e o bloco `usage` — que a OpenAI
 * manda na mesma resposta — era descartado na linha do return. Todo o resto
 * desta entrega pende desta classe existir.
 */
final class RespostaIA
{
    /**
     * O `IaConsumo` que `IaExecutor::registrar()` gravou para esta chamada --
     * NAO existe ainda quando o `AiService` monta a resposta (a chamada ao
     * provedor termina antes do INSERT do consumo), entao nao da pra ser
     * `readonly` como o resto: `IaExecutor::executar()` preenche este campo
     * DEPOIS de `IaCreditoService::registrar()` devolver a linha criada,
     * mutando o mesmo objeto que ja vai devolver ao chamador. Fica null
     * quando o consumo nao foi gravado (empresa null, ou o INSERT falhou --
     * ver o catch em `IaExecutor`).
     *
     * Existe para quem precisa amarrar OUTRA linha ao consumo exato desta
     * chamada (ex.: `ato_geracoes_ia.ia_consumo_id`) sem reconsultar
     * `ia_consumos` por `empresa_id` + `acao` + "o id mais novo" -- o que
     * quebra sob duas chamadas concorrentes da mesma empresa/acao (gerar e
     * regenerar em sequencia rapida, por exemplo).
     */
    public ?int $consumoId = null;

    public function __construct(
        public readonly string $texto,
        public readonly int $tokensEntrada,
        public readonly int $tokensSaida,
        public readonly string $modelo,
        /** false quando o provedor nao reportou uso e tivemos de estimar */
        public readonly bool $medicaoDoProvedor,
        /**
         * O provedor cortou a resposta por bater no teto de tokens
         * (`finish_reason = "length"`). O texto que veio esta INCOMPLETO --
         * tipicamente cortado no meio de uma frase, o que faz um JSON
         * perfeitamente formado parecer malformado.
         *
         * Quem interpreta a resposta precisa distinguir os dois casos: a
         * causa e outra (tamanho, nao formato) e o que fazer tambem (subir o
         * teto da acao em `config/ia.php` ou pedir um documento menor, nao
         * "ajustar a instrucao"). Ver `AiService::extrairTruncamento()`.
         */
        public readonly bool $truncada = false,
        /**
         * Nomes das ferramentas de consulta (function calling fechado, ver
         * app/Services/Ia/Ferramentas) que o modelo usou para montar esta
         * resposta. Vazio quando a chamada nao usou ferramenta nenhuma --
         * inclusive toda chamada que nao passa `$ferramentas` a
         * `AiService::conversarComFerramentas()`, e toda vez que o modelo
         * respondeu direto sem pedir nenhuma consulta.
         *
         * @var array<int, string>
         */
        public readonly array $fontesConsultadas = [],
        /**
         * Tokens de ENTRADA que vieram do cache do provedor
         * (`usage.prompt_tokens_details.cached_tokens`, so em modelos de
         * raciocinio como o Luna) -- ja estao incluidos em `tokensEntrada`,
         * este campo so diz QUANTOS, porque o cache e cobrado mais barato
         * (ver `config/ia.php`, `custo_centavos_por_milhao.cache_entrada`) e
         * `IaCreditoService::custoEmCentavos` precisa saber a fatia para nao
         * superestimar o custo real na margem. Null (nao 0) quando o
         * provedor nao informou -- 0 seria "sabemos que nao teve cache", que
         * e uma afirmacao mais forte do que "o campo nao veio".
         */
        public readonly ?int $tokensCacheEntrada = null,
        /**
         * Tokens de RACIOCINIO (`usage.completion_tokens_details.
         * reasoning_tokens`), so em modelos de raciocinio. Ja estao
         * incluidos em `tokensSaida` (o provedor cobra e conta os dois
         * dentro do mesmo orcamento de saida) -- este campo existe so para
         * diagnostico (`ia:testar-modelo`) e para quem quiser entender
         * quanto do teto de `max_completion_tokens` foi raciocinio versus
         * texto de fato. Null quando o provedor nao informou.
         */
        public readonly ?int $tokensRaciocinio = null,
        /**
         * O `finish_reason` (ou equivalente, ver `AiService::
         * extrairTruncamento`) CRU que o provedor devolveu -- `"stop"` no
         * caminho feliz, `"length"` quando truncou (`$truncada` ja resume
         * isso para bool), `"tool_calls"`, etc. Existe so para diagnostico
         * (`ia:testar-modelo`): quem precisa decidir comportamento usa
         * `$truncada`, nao este texto solto.
         */
        public readonly ?string $finishReason = null,
    ) {}

    public function totalTokens(): int
    {
        return $this->tokensEntrada + $this->tokensSaida;
    }
}
