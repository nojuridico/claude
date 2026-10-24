<?php

namespace App\Http\Requests\Empresa\Societario;

use App\Models\Societario\RegraSocietaria;

/**
 * Regras da regra societaria (secao 9), no padrao da casa: classe de regras
 * estaticas, nao um FormRequest -- ver `AtoRequest` e `ObrigacaoRequest`.
 *
 * As faixas numericas existem SO aqui. A tarefa 1 gravou as colunas como
 * `unsignedTinyInteger` puro (o banco aceita 0 e 255), e um `horizonte_meses`
 * de 200 faria o motor gerar dezesseis anos de competencias de uma vez. Esta
 * validacao e a unica guarda -- por isso ela e testada valor a valor.
 *
 * O exercicio social NAO entra aqui: ele mora em `sociedades.exercicio_inicio/
 * fim` e se edita na ficha da sociedade (fatia A), fonte unica.
 */
class RegraRequest
{
    /** Faixa da spec para o prazo de aprovacao de contas, em meses. */
    public const PRAZO_MINIMO = 1;

    public const PRAZO_MAXIMO = 12;

    /** Faixa da spec para o mandato dos administradores, em anos. */
    public const MANDATO_MINIMO = 1;

    public const MANDATO_MAXIMO = 10;

    /** Faixa da spec para o horizonte de geracao, em meses. */
    public const HORIZONTE_MINIMO = 3;

    public const HORIZONTE_MAXIMO = 24;

    /** Um alerta e "dias antes do vencimento": 0 seria o proprio dia. */
    public const ALERTA_MINIMO = 1;

    public const ALERTA_MAXIMO = 365;

    public const MAX_ALERTAS = 10;

    /**
     * PUT e upsert e aceita corpo parcial: o que nao vem fica como esta (ou,
     * na criacao, como o default do model). Por isso tudo e `sometimes`.
     *
     * @return array<string, mixed>
     */
    public static function regras(): array
    {
        return [
            'aprovacao_contas_obrigatoria' => ['sometimes', 'boolean'],
            'prazo_aprovacao_contas_meses' => [
                'sometimes', 'integer',
                'min:' . self::PRAZO_MINIMO, 'max:' . self::PRAZO_MAXIMO,
            ],

            'possui_conselho' => ['sometimes', 'boolean'],
            // Nulo e valido na forma (conselho desligado nao tem periodicidade);
            // com o conselho ligado, quem recusa e o controller, com codigo
            // proprio -- a regra "so e obrigatorio se o outro campo for true"
            // depende do estado JA SALVO, que a validacao nao enxerga.
            'periodicidade_conselho' => [
                'sometimes', 'nullable', 'string',
                'in:' . implode(',', RegraSocietaria::PERIODICIDADES),
            ],

            // Null = mandato por prazo indeterminado, que e um valor de negocio
            // legitimo -- nao e "campo em branco".
            'mandato_administradores_anos' => [
                'sometimes', 'nullable', 'integer',
                'min:' . self::MANDATO_MINIMO, 'max:' . self::MANDATO_MAXIMO,
            ],

            'gerar_demonstracoes_financeiras' => ['sometimes', 'boolean'],

            'horizonte_meses' => [
                'sometimes', 'integer',
                'min:' . self::HORIZONTE_MINIMO, 'max:' . self::HORIZONTE_MAXIMO,
            ],

            // `null` volta ao padrao da plataforma; lista VAZIA e recusada de
            // proposito (achado da tarefa 1): `[]` parece "desligar alertas" e
            // nao desliga -- `alertasEfetivos()` cai no padrao do mesmo jeito.
            'alertas_dias' => ['sometimes', 'nullable', 'array', 'min:1', 'max:' . self::MAX_ALERTAS],
            'alertas_dias.*' => [
                'integer', 'distinct',
                'min:' . self::ALERTA_MINIMO, 'max:' . self::ALERTA_MAXIMO,
            ],
        ];
    }

    /** @return array<string, string> */
    public static function mensagens(): array
    {
        return [
            'prazo_aprovacao_contas_meses.min' => 'O prazo de aprovação de contas vai de '
                . self::PRAZO_MINIMO . ' a ' . self::PRAZO_MAXIMO . ' meses.',
            'prazo_aprovacao_contas_meses.max' => 'O prazo de aprovação de contas vai de '
                . self::PRAZO_MINIMO . ' a ' . self::PRAZO_MAXIMO . ' meses.',
            'mandato_administradores_anos.min' => 'O mandato vai de ' . self::MANDATO_MINIMO
                . ' a ' . self::MANDATO_MAXIMO . ' anos — deixe em branco para prazo indeterminado.',
            'mandato_administradores_anos.max' => 'O mandato vai de ' . self::MANDATO_MINIMO
                . ' a ' . self::MANDATO_MAXIMO . ' anos — deixe em branco para prazo indeterminado.',
            'horizonte_meses.min' => 'O horizonte de geração vai de ' . self::HORIZONTE_MINIMO
                . ' a ' . self::HORIZONTE_MAXIMO . ' meses.',
            'horizonte_meses.max' => 'O horizonte de geração vai de ' . self::HORIZONTE_MINIMO
                . ' a ' . self::HORIZONTE_MAXIMO . ' meses.',
            'periodicidade_conselho.in' => 'Periodicidade inválida para as reuniões de conselho.',
            'alertas_dias.min' => 'Informe ao menos um limiar de alerta ou deixe o campo nulo '
                . 'para usar o padrão da plataforma.',
            'alertas_dias.*.min' => 'Cada alerta é a quantidade de dias ANTES do vencimento, de '
                . self::ALERTA_MINIMO . ' a ' . self::ALERTA_MAXIMO . '.',
            'alertas_dias.*.max' => 'Cada alerta é a quantidade de dias ANTES do vencimento, de '
                . self::ALERTA_MINIMO . ' a ' . self::ALERTA_MAXIMO . '.',
            'alertas_dias.*.distinct' => 'Há limiares de alerta repetidos.',
        ];
    }
}
