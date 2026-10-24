<?php

namespace App\Http\Requests\Empresa\Societario;

use App\Models\Societario\AtoSocietario;
use App\Services\Societario\AtoWorkflowService;

/**
 * Regras do ato societario, no padrao da casa (classe de regras estaticas, nao
 * um FormRequest -- ver `SociedadeRequest`).
 *
 * O que o cliente NUNCA manda: `numero`, `ordem`, `status`, `versao_base_id`,
 * `versao_resultante_id` e a trilha (`criado_por`, `validado_*`,
 * `cancelado_*`). Numero e ordem sao do sistema; o status so muda pelas rotas
 * de transicao/cancelamento, que aplicam as guardas; o resto e da validacao
 * (tarefa 5).
 */
class AtoRequest
{
    /** Campos descritivos -- os unicos que o PUT alcanca. */
    public const CAMPOS_EDITAVEIS = [
        'titulo',
        'descricao',
        'data_assinatura',
        'data_registro',
        'orgao_registro',
        'protocolo',
    ];

    /** @return array<string, mixed> */
    public static function regrasCriacao(): array
    {
        return [
            'tipo_ato' => ['required', 'string', 'in:' . implode(',', AtoSocietario::TIPOS)],
            'titulo' => ['required', 'string', 'max:200'],
            ...self::regrasDescritivas(),
        ];
    }

    /** @return array<string, mixed> */
    public static function regrasEdicao(): array
    {
        return [
            'tipo_ato' => ['sometimes', 'string', 'in:' . implode(',', AtoSocietario::TIPOS)],
            'titulo' => ['sometimes', 'required', 'string', 'max:200'],
            ...self::regrasDescritivas(),
        ];
    }

    /** @return array<string, mixed> */
    private static function regrasDescritivas(): array
    {
        return [
            'descricao' => ['nullable', 'string', 'max:5000'],
            'data_assinatura' => ['nullable', 'date'],
            // Registro no futuro nao existe: o ato so se diz registrado depois
            // de a Junta ter registrado. E a data que a validacao usa para
            // datar versao, participacoes e administracoes -- gravada no
            // futuro, ela faz o quadro "vigente" divergir do quadro de hoje e
            // tranca todo ato seguinte da sociedade em
            // `data_registro_retroativa` ate a data chegar, sem desfazer.
            // A validacao repete a guarda dentro do lock, onde e irreversivel.
            'data_registro' => ['nullable', 'date', 'before_or_equal:today'],
            'orgao_registro' => ['nullable', 'string', 'max:120'],
            'protocolo' => ['nullable', 'string', 'max:80'],
        ];
    }

    /**
     * O destino aceito inclui `concluido` e `cancelado` de proposito: os dois
     * sao status validos do ato, e a recusa deles e do workflow -- que explica
     * o caminho certo ("valide o registro", "use cancelar") em vez de devolver
     * um erro de campo invalido.
     *
     * @return array<string, mixed>
     */
    public static function regrasTransicao(): array
    {
        return [
            'para' => ['required', 'string', 'in:' . implode(',', AtoSocietario::STATUS)],
            'motivo' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, mixed> */
    public static function regrasCancelamento(): array
    {
        return [
            'motivo' => ['required', 'string', 'min:' . AtoWorkflowService::MOTIVO_MINIMO, 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public static function mensagens(): array
    {
        return [
            'tipo_ato.required' => 'Informe o tipo do ato.',
            'tipo_ato.in' => 'Tipo de ato inválido.',
            'titulo.required' => 'Informe o título do ato.',
            'titulo.max' => 'O título deve ter no máximo 200 caracteres.',
            'data_assinatura.date' => 'Data de assinatura inválida.',
            'data_registro.date' => 'Data de registro inválida.',
            'data_registro.before_or_equal' => 'A data de registro não pode ser futura.',
            'para.required' => 'Informe o status de destino.',
            'para.in' => 'Status de destino inválido.',
            'motivo.required' => 'Informe o motivo do cancelamento.',
            'motivo.min' => 'Explique o motivo do cancelamento em pelo menos '
                . AtoWorkflowService::MOTIVO_MINIMO . ' caracteres.',
        ];
    }
}
