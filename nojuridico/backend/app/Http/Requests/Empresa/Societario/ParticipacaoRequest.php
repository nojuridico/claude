<?php

namespace App\Http\Requests\Empresa\Societario;

/**
 * Regras da participacao societaria, no padrao da casa (classe de regras
 * estaticas, nao um FormRequest -- ver `SociedadeRequest`).
 *
 * O que o cliente NUNCA manda: `status`, `data_fim` e as FKs de ato. O status
 * e derivado (`vigente` <=> sem `data_fim`) e quem o muda e o servico, pela
 * rota de encerrar; deixar o cliente escolher permitiria uma linha "encerrada"
 * sem data de fim, que quebra a reconstrucao historica.
 */
class ParticipacaoRequest
{
    /** Percentual util: 0 nao e participacao e 100 e o teto do quadro. */
    public const PERCENTUAL_MINIMO = '0.0001';
    public const PERCENTUAL_MAXIMO = '100';

    /**
     * A coluna e `decimal(8,4)`: a quinta casa seria truncada em silencio pelo
     * banco, e o quadro passaria a somar um numero que ninguem digitou.
     */
    private const REGRA_PERCENTUAL = [
        'numeric',
        'decimal:0,4',
        'between:'.self::PERCENTUAL_MINIMO.','.self::PERCENTUAL_MAXIMO,
    ];

    /**
     * Campos que nenhuma edicao toca, nem em registro vigente (criterio 8).
     *
     * `data_inicio` e `ato_origem_id` sao a ancora historica da linha: mudar
     * qualquer um dos dois reescreveria o passado em vez de registrar um fato
     * novo. `status`/`data_fim`/`ato_encerramento_id` so mudam por `encerrar`.
     */
    public const CAMPOS_IMUTAVEIS = [
        'data_inicio',
        'data_fim',
        'status',
        'ato_origem_id',
        'ato_encerramento_id',
    ];

    /** O que o PUT aceita. */
    public const CAMPOS_EDITAVEIS = [
        'socio_parte_id',
        'percentual',
        'quantidade_quotas',
        'valor_participacao',
        'observacoes',
    ];

    /** @return array<string, mixed> */
    public static function regrasCriacao(): array
    {
        return [
            'socio_parte_id' => ['required', 'integer'],
            'percentual' => ['required', ...self::REGRA_PERCENTUAL],
            'quantidade_quotas' => ['nullable', 'integer', 'min:0'],
            'valor_participacao' => ['nullable', 'numeric', 'min:0'],
            'data_inicio' => ['required', 'date_format:Y-m-d'],
            'observacoes' => ['nullable', 'string'],
            // Derivados: ver o docblock da classe.
            'status' => ['prohibited'],
            'data_fim' => ['prohibited'],
            'ato_origem_id' => ['prohibited'],
            'ato_encerramento_id' => ['prohibited'],
        ];
    }

    /**
     * PUT parcial: so o que veio no corpo e alterado.
     *
     * Os imutaveis nao aparecem aqui porque o controller os barra antes, com
     * codigo proprio (`campo_imutavel`) em vez de um erro de campo generico.
     *
     * @return array<string, mixed>
     */
    public static function regrasEdicao(): array
    {
        return [
            'socio_parte_id' => ['sometimes', 'integer'],
            'percentual' => ['sometimes', ...self::REGRA_PERCENTUAL],
            'quantidade_quotas' => ['nullable', 'integer', 'min:0'],
            'valor_participacao' => ['nullable', 'numeric', 'min:0'],
            'observacoes' => ['nullable', 'string'],
        ];
    }

    /** @return array<string, mixed> */
    public static function regrasEncerramento(): array
    {
        return [
            'data_fim' => ['required', 'date_format:Y-m-d'],
        ];
    }

    /** @return array<string, string> */
    public static function mensagens(): array
    {
        return [
            'socio_parte_id.required' => 'Informe o sócio.',
            'percentual.required' => 'Informe o percentual de participação.',
            'percentual.between' => 'O percentual deve ficar entre 0,0001 e 100.',
            'percentual.decimal' => 'O percentual aceita no máximo 4 casas decimais.',
            'data_inicio.required' => 'Informe a data de início da participação.',
            'data_inicio.date_format' => 'A data de início deve estar no formato AAAA-MM-DD.',
            'data_fim.required' => 'Informe a data de encerramento.',
            'data_fim.date_format' => 'A data de encerramento deve estar no formato AAAA-MM-DD.',
            'data_fim.prohibited' => 'A data de fim é definida ao encerrar a participação.',
            'status.prohibited' => 'O status é derivado do encerramento e não pode ser enviado.',
            'ato_origem_id.prohibited' => 'A participação de um ato é criada pela validação do ato.',
            'ato_encerramento_id.prohibited' => 'O ato de encerramento é preenchido pela validação do ato.',
        ];
    }
}
