<?php

namespace App\Http\Requests\Empresa\Societario;

use App\Models\Societario\AdministracaoSocietaria;
use App\Support\Societario\CoerenciaMandato;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Regras da administracao societaria (padrao `SociedadeRequest`).
 *
 * Diferenca proposital para a participacao: aqui `data_fim` E um campo do
 * usuario -- e a data PREVISTA do fim do mandato, que convive com
 * `status = vigente`. O que o cliente nunca manda e `status` (so `encerrar`
 * muda) nem as FKs de ato.
 */
class AdministracaoRequest
{
    /**
     * Imutaveis mesmo em registro vigente (criterio 8).
     *
     * `data_fim` fica de fora: no mandato a prazo ela e previsao, e corrigir
     * uma previsao errada nao reescreve historia. O que encerra o mandato e a
     * rota de encerrar, que mexe em `status`.
     */
    public const CAMPOS_IMUTAVEIS = [
        'data_inicio',
        'status',
        'ato_nomeacao_id',
        'ato_destituicao_id',
    ];

    /** O que o PUT aceita. */
    public const CAMPOS_EDITAVEIS = [
        'pessoa_parte_id',
        'cargo',
        'cargo_descricao',
        'data_nomeacao',
        'data_fim',
        'mandato_indeterminado',
        'forma_representacao',
        'poderes',
        'restricoes',
    ];

    /** @return array<string, mixed> */
    public static function regrasCriacao(): array
    {
        return [
            'pessoa_parte_id' => ['required', 'integer'],
            'cargo' => ['required', Rule::in(AdministracaoSocietaria::CARGOS)],
            'cargo_descricao' => ['nullable', 'string', 'max:120'],
            'data_nomeacao' => ['nullable', 'date_format:Y-m-d'],
            'data_inicio' => ['required', 'date_format:Y-m-d'],
            'data_fim' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:data_inicio'],
            'mandato_indeterminado' => ['sometimes', 'boolean'],
            'forma_representacao' => ['nullable', Rule::in(AdministracaoSocietaria::FORMAS_REPRESENTACAO)],
            'poderes' => ['nullable', 'string'],
            'restricoes' => ['nullable', 'string'],
            'status' => ['prohibited'],
            'ato_nomeacao_id' => ['prohibited'],
            'ato_destituicao_id' => ['prohibited'],
        ];
    }

    /** @return array<string, mixed> */
    public static function regrasEdicao(): array
    {
        return [
            'pessoa_parte_id' => ['sometimes', 'integer'],
            'cargo' => ['sometimes', Rule::in(AdministracaoSocietaria::CARGOS)],
            'cargo_descricao' => ['nullable', 'string', 'max:120'],
            'data_nomeacao' => ['nullable', 'date_format:Y-m-d'],
            'data_fim' => ['nullable', 'date_format:Y-m-d'],
            'mandato_indeterminado' => ['sometimes', 'boolean'],
            'forma_representacao' => ['nullable', Rule::in(AdministracaoSocietaria::FORMAS_REPRESENTACAO)],
            'poderes' => ['nullable', 'string'],
            'restricoes' => ['nullable', 'string'],
        ];
    }

    /** @return array<string, mixed> */
    public static function regrasEncerramento(): array
    {
        return [
            'data_fim' => ['required', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Coerencia de cargo e mandato, considerando o que ja esta gravado.
     *
     * O PUT e parcial: um corpo que muda so `mandato_indeterminado` tem de
     * fechar com a `data_fim` que ja estava la, e vice-versa. Por isso a
     * conferencia nao cabe nas regras de campo.
     *
     * @param array<string, mixed> $dados
     *
     * @throws ValidationException
     */
    public static function conferirCoerencia(array $dados, ?AdministracaoSocietaria $atual = null): void
    {
        $valor = fn (string $campo, $padrao) => array_key_exists($campo, $dados) ? $dados[$campo] : $padrao;

        // As tres regras moram em `CoerenciaMandato`, compartilhadas com o
        // contrato de `dados_depois.administracoes` da validacao do ato: os
        // dois caminhos produzem a MESMA linha, entao precisam recusar as
        // mesmas incoerencias. O que e proprio daqui e a mescla com o registro
        // gravado -- o PUT e parcial, e um corpo que muda so
        // `mandato_indeterminado` tem de fechar com a `data_fim` que ja estava
        // la, e vice-versa.
        $erros = CoerenciaMandato::conferir([
            'cargo' => $valor('cargo', $atual?->cargo),
            'cargo_descricao' => $valor('cargo_descricao', $atual?->cargo_descricao),
            'mandato_indeterminado' => $valor('mandato_indeterminado', $atual?->mandato_indeterminado ?? true),
            'data_inicio' => $valor('data_inicio', $atual?->data_inicio),
            'data_fim' => $valor('data_fim', $atual?->data_fim),
        ]);

        if ($erros) {
            throw ValidationException::withMessages($erros);
        }
    }

    /** @return array<string, string> */
    public static function mensagens(): array
    {
        return [
            'pessoa_parte_id.required' => 'Informe a pessoa.',
            'cargo.required' => 'Informe o cargo.',
            'cargo.in' => 'Cargo inválido.',
            'forma_representacao.in' => 'Forma de representação inválida.',
            'data_inicio.required' => 'Informe a data de início do mandato.',
            'data_inicio.date_format' => 'A data de início deve estar no formato AAAA-MM-DD.',
            'data_fim.date_format' => 'A data de término deve estar no formato AAAA-MM-DD.',
            'data_fim.after_or_equal' => 'A data de término não pode ser anterior à data de início.',
            'data_fim.required' => 'Informe a data de encerramento.',
            'status.prohibited' => 'O status é derivado do encerramento e não pode ser enviado.',
            'ato_nomeacao_id.prohibited' => 'A administração de um ato é criada pela validação do ato.',
            'ato_destituicao_id.prohibited' => 'O ato de destituição é preenchido pela validação do ato.',
        ];
    }
}
