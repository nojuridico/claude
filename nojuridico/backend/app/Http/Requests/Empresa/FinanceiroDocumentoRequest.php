<?php

namespace App\Http\Requests\Empresa;

/**
 * A invariante do financeiro do documento, num lugar so.
 *
 * Direcao nula significa "documento sem efeito financeiro" — o padrao. Status e
 * data de liquidacao so existem quando ha direcao, e liquidacao concluida sem
 * data seria um "pago" que ninguem sabe quando aconteceu.
 *
 * Nao e um FormRequest do Laravel de proposito: `store` e `update` de
 * DocumentoController validam muitos outros campos juntos, e trocar a forma de
 * validacao deles nao faz parte deste trabalho.
 */
class FinanceiroDocumentoRequest
{
    /** @return array<string, mixed> */
    public static function regras(): array
    {
        return [
            'financeiro_direcao' => 'nullable|in:a_receber,a_pagar',

            // Exigido quando ha direcao; proibido quando nao ha.
            'financeiro_status' => [
                'nullable',
                'in:em_aberto,concluido',
                'required_with:financeiro_direcao',
                'prohibited_unless:financeiro_direcao,a_receber,a_pagar',
            ],

            'financeiro_liquidado_em' => [
                'nullable',
                'date',
                'required_if:financeiro_status,concluido',
                'prohibited_unless:financeiro_direcao,a_receber,a_pagar',
            ],
        ];
    }

    /** @return array<string, string> */
    public static function mensagens(): array
    {
        return [
            'financeiro_status.required_with' => 'Escolha se este valor está em aberto ou concluído.',
            'financeiro_status.prohibited_unless' => 'Defina a direção (a receber ou a pagar) antes do status.',
            'financeiro_liquidado_em.required_if' => 'Informe a data em que o valor foi liquidado.',
            'financeiro_liquidado_em.prohibited_unless' => 'Defina a direção (a receber ou a pagar) antes da data de liquidação.',
            'financeiro_direcao.in' => 'A direção precisa ser "a receber" ou "a pagar".',
        ];
    }
}
