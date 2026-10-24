<?php

namespace App\Http\Requests\Empresa\Societario;

use App\Models\Societario\ObrigacaoSocietaria;
use App\Services\Societario\ObrigacaoService;

/**
 * Regras da obrigacao societaria, no padrao da casa (classe de regras
 * estaticas, nao um FormRequest -- ver `AtoRequest`).
 *
 * O que o cliente NUNCA manda: `status`, `origem`, `competencia`,
 * `regra_origem_id`, `administracao_id` e a trilha (`concluida_*`,
 * `cancelada_*`). Status so muda pelas rotas de estado, que aplicam as
 * guardas; os quatro do meio sao do motor de geracao (tarefa 3) -- deixar a
 * tela preencher `competencia` a mao abriria a porta para colidir com a chave
 * de idempotencia do gerador.
 */
class ObrigacaoRequest
{
    private const MAX_ITENS_CHECKLIST = 100;

    /** @return array<string, mixed> */
    public static function regrasCriacao(): array
    {
        return [
            'tipo' => ['required', 'string', 'in:' . implode(',', ObrigacaoSocietaria::TIPOS)],
            'titulo' => ['required', 'string', 'max:200'],
            // Opcional (NOJUR-1): obrigacao de natureza continua nao vence.
            // Ver `regrasEdicao()` para o lado da remocao.
            'data_limite' => ['nullable', 'date'],
            ...self::regrasComuns(),
            // Checklist proprio na criacao: quando vem, SUBSTITUI o template do
            // tipo. Lista vazia e uma escolha valida ("essa eu toco sem passos").
            'checklist' => ['sometimes', 'array', 'max:' . self::MAX_ITENS_CHECKLIST],
            'checklist.*' => ['required', 'string', 'max:200'],
        ];
    }

    /** @return array<string, mixed> */
    public static function regrasEdicao(): array
    {
        return [
            'tipo' => ['sometimes', 'string', 'in:' . implode(',', ObrigacaoSocietaria::TIPOS)],
            'titulo' => ['sometimes', 'required', 'string', 'max:200'],
            // `nullable` e nao `required`: mandar `null` TIRA o prazo. A
            // obrigacao que nasceu com data inventada (o unico jeito que havia
            // antes do NOJUR-1) precisa poder ser corrigida sem ser recriada.
            'data_limite' => ['sometimes', 'nullable', 'date'],
            ...self::regrasComuns(),
        ];
    }

    /** @return array<string, mixed> */
    private static function regrasComuns(): array
    {
        return [
            'descricao' => ['nullable', 'string', 'max:5000'],
            'responsavel_id' => ['sometimes', 'nullable', 'integer'],
            'recorrencia' => ['nullable', 'string', 'in:' . implode(',', ObrigacaoSocietaria::RECORRENCIAS)],
            // Override dos limiares de alerta. Lista vazia vira `null` no
            // servico: `[]` nao desliga alerta nenhum, so volta ao padrao.
            //
            // A FAIXA E A MESMA DA REGRA (`RegraRequest`), de proposito: os dois
            // campos alimentam a MESMA cascata (`alertasEfetivos()`) e o mesmo
            // comando diario. Faixas diferentes deixariam a obrigacao aceitar um
            // limiar (0, ou 3650) que a regra recusa e que o alerta nunca
            // dispararia -- 0 e o proprio dia do vencimento, que o comando ja
            // cobre sozinho, e 3650 esta fora da janela de varredura.
            'alertas_dias' => ['sometimes', 'nullable', 'array', 'max:' . RegraRequest::MAX_ALERTAS],
            'alertas_dias.*' => [
                'integer', 'distinct',
                'min:' . RegraRequest::ALERTA_MINIMO, 'max:' . RegraRequest::ALERTA_MAXIMO,
            ],
        ];
    }

    /**
     * `concluida` e `cancelada` sao aceitos de proposito: os dois sao status
     * validos da obrigacao, e a recusa e do servico -- que aponta o caminho
     * certo ("use concluir", "use cancelar") em vez de devolver campo invalido.
     *
     * @return array<string, mixed>
     */
    public static function regrasStatus(): array
    {
        return [
            'para' => ['required', 'string', 'in:' . implode(',', ObrigacaoSocietaria::STATUS)],
        ];
    }

    /** @return array<string, mixed> */
    public static function regrasConclusao(): array
    {
        return [
            'ato_id' => ['nullable', 'integer'],
            'forcar' => ['sometimes', 'boolean'],
            'motivo' => ['nullable', 'string', 'min:' . ObrigacaoService::MOTIVO_MINIMO, 'max:1000'],
        ];
    }

    /** @return array<string, mixed> */
    public static function regrasCancelamento(): array
    {
        return [
            'motivo' => [
                'required', 'string',
                'min:' . ObrigacaoService::MOTIVO_MINIMO,
                'max:1000',
            ],
        ];
    }

    /**
     * `present` e nao `required`: tirar o responsavel e mandar `null`, que
     * `required` recusaria.
     *
     * @return array<string, mixed>
     */
    public static function regrasResponsavel(): array
    {
        return [
            'responsavel_id' => ['present', 'nullable', 'integer'],
        ];
    }

    /** @return array<string, mixed> */
    public static function regrasItemNovo(): array
    {
        return [
            'descricao' => ['required', 'string', 'max:200'],
            'ordem' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, mixed> */
    public static function regrasItemEdicao(): array
    {
        return [
            'descricao' => ['sometimes', 'required', 'string', 'max:200'],
            'ordem' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /** A nova ordem e a propria lista de ids -- posicao 1 e o primeiro. */
    public static function regrasOrdem(): array
    {
        return [
            'itens' => ['required', 'array', 'min:1', 'max:' . self::MAX_ITENS_CHECKLIST],
            'itens.*' => ['required', 'integer'],
        ];
    }

    /**
     * O vinculo aponta para UM documento: o do modulo Documentos ou o do ato.
     * Exigir exatamente uma das duas FKs e regra de dominio, verificada no
     * controller com codigo proprio (`vinculo_invalido`) -- aqui so os tipos.
     *
     * @return array<string, mixed>
     */
    public static function regrasDocumento(): array
    {
        return [
            'documento_id' => ['nullable', 'integer'],
            'ato_documento_id' => ['nullable', 'integer'],
            'titulo' => ['nullable', 'string', 'max:200'],
        ];
    }

    /** Filtros da listagem (e do calendario, que usa os mesmos). */
    public static function regrasListagem(): array
    {
        return [
            'sociedade_id' => ['nullable', 'integer'],
            'tipo' => ['nullable', 'string', 'in:' . implode(',', ObrigacaoSocietaria::TIPOS)],
            'status' => ['nullable', 'string', 'in:' . implode(',', ObrigacaoSocietaria::STATUS)],
            'criticidade' => ['nullable', 'string', self::regraCriticidade()],
            'responsavel_id' => ['nullable', 'integer'],
            'periodo_inicio' => ['nullable', 'date'],
            'periodo_fim' => ['nullable', 'date'],
            // `AAAA-MM`: o mes que a grade do calendario esta mostrando.
            'calendario' => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * Os degraus de criticidade pedidos na query string.
     *
     * Aceita um so (`critica`) ou varios separados por virgula
     * (`vencida,critica`) -- "o que esta no vermelho" e um clique so na tela.
     * Espacos em volta caem fora e repetidos viram um, para `vencida, vencida`
     * nao virar dois ramos identicos no SQL.
     *
     * @return list<string>
     */
    public static function criticidadesDe(string $valor): array
    {
        return array_values(array_unique(array_filter(
            array_map('trim', explode(',', $valor)),
            fn (string $degrau) => $degrau !== ''
        )));
    }

    /**
     * Cada degrau da lista tem de existir nas constantes.
     *
     * Regra propria em vez de `in:`: o `in:` compara a string INTEIRA, entao
     * `vencida,critica` seria reprovado como se fosse um degrau chamado
     * "vencida,critica". A mensagem devolve os invalidos, nao a lista toda --
     * quem digitou `vencida,critca` precisa saber qual das duas errou.
     */
    private static function regraCriticidade(): \Closure
    {
        return function (string $atributo, mixed $valor, \Closure $falhar): void {
            if (! is_string($valor)) {
                return;
            }

            $invalidos = array_values(array_diff(
                self::criticidadesDe($valor),
                ObrigacaoSocietaria::CRITICIDADES
            ));

            if ($invalidos !== []) {
                $falhar('Criticidade inválida: ' . implode(', ', $invalidos) . '.');
            }
        };
    }

    /** @return array<string, string> */
    public static function mensagens(): array
    {
        return [
            'tipo.required' => 'Informe o tipo da obrigação.',
            'tipo.in' => 'Tipo de obrigação inválido.',
            'titulo.required' => 'Informe o título da obrigação.',
            'titulo.max' => 'O título deve ter no máximo 200 caracteres.',
            'data_limite.date' => 'Data limite inválida.',
            'recorrencia.in' => 'Recorrência inválida.',
            'status.in' => 'Status inválido.',
            'para.required' => 'Informe o status de destino.',
            'para.in' => 'Status de destino inválido.',
            'motivo.required' => 'Informe o motivo.',
            'motivo.min' => 'Explique o motivo em pelo menos '
                . ObrigacaoService::MOTIVO_MINIMO . ' caracteres.',
            'responsavel_id.present' => 'Informe o responsável (ou null para remover).',
            'descricao.required' => 'Informe a descrição do item.',
            'descricao.max' => 'A descrição do item deve ter no máximo 200 caracteres.',
            'itens.required' => 'Informe a nova ordem dos itens.',
            'calendario.regex' => 'Informe o mês do calendário no formato AAAA-MM.',
            'alertas_dias.*.min' => 'Cada alerta é a quantidade de dias ANTES do vencimento, de '
                . RegraRequest::ALERTA_MINIMO . ' a ' . RegraRequest::ALERTA_MAXIMO . '.',
            'alertas_dias.*.max' => 'Cada alerta é a quantidade de dias ANTES do vencimento, de '
                . RegraRequest::ALERTA_MINIMO . ' a ' . RegraRequest::ALERTA_MAXIMO . '.',
            'alertas_dias.*.distinct' => 'Há limiares de alerta repetidos.',
        ];
    }
}
