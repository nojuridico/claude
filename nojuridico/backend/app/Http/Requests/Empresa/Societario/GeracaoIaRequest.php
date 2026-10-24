<?php

namespace App\Http\Requests\Empresa\Societario;

use App\Services\Societario\ContextoSocietarioService;
use Illuminate\Validation\Rule;

/**
 * Regras de entrada da geracao com IA (C1, §16). Mesmo padrao da casa que
 * `AlteracaoRequest`: classe de regras estaticas, sem estender FormRequest.
 *
 * `deliberacao` e o dado que o CATALOGO (`config/societario_documentos.php`)
 * pede e a IA NAO pode inventar (decisao do dispatch da tarefa 3): cada
 * `campos_deliberacao` com `obrigatorio = true` vira `required` aqui. Antes
 * disso, `obrigatorio` era so documentacao -- um campo obrigatorio ausente
 * seguia para a IA, que teria de chutar ou inventar. Agora e 422 antes de
 * gastar credito nenhum.
 */
class GeracaoIaRequest
{
    /** @return array<string, mixed> */
    public static function regrasCriacao(): array
    {
        return [
            'tipo_documento' => ['required', 'string', Rule::in(array_keys(config('societario_documentos', [])))],
            'instrucao' => ['required', 'string', 'max:5000'],
            'deliberacao' => ['nullable', 'array'],
        ];
    }

    /**
     * As regras de `deliberacao` para um tipo do catalogo -- vazio quando o
     * tipo nao existe (a regra de `tipo_documento` acima ja reclama disso).
     *
     * @return array<string, mixed>
     */
    public static function regrasDeliberacao(string $tipoDocumento): array
    {
        $campos = config("societario_documentos.{$tipoDocumento}.campos_deliberacao", []);

        $regras = [];

        foreach ($campos as $campo) {
            $chave = 'deliberacao.' . $campo['nome'];
            $obrigatorio = $campo['obrigatorio'] ?? false;

            $regras[$chave] = [
                $obrigatorio ? 'required' : 'nullable',
                ...self::regraDoTipo($campo),
            ];
        }

        return $regras;
    }

    /** @param array<string, mixed> $campo */
    private static function regraDoTipo(array $campo): array
    {
        return match ($campo['tipo'] ?? null) {
            'data' => ['date_format:Y-m-d'],
            'numero' => ['numeric'],
            'moeda' => ['numeric', 'min:0'],
            'percentual' => ['numeric', 'between:0,100'],
            'booleano' => ['boolean'],
            'selecao' => [Rule::in(array_keys($campo['opcoes'] ?? []))],
            'texto', 'texto_longo' => ['string'],
            default => in_array($campo['tipo'] ?? null, ContextoSocietarioService::TIPOS_DE_CAMPO, true)
                ? []
                : ['string'],
        };
    }

    /**
     * O nome que cada campo de `deliberacao.*` tem na MENSAGEM de erro: o
     * rotulo do catalogo, nao a chave crua.
     *
     * Sem isto, o Laravel monta o `:attribute` a partir da propria chave e o
     * usuario le "O campo deliberacao.data deliberacao e obrigatorio" -- que
     * cita uma chave de JSON que ele nunca viu, enquanto o catalogo ja tem
     * "Data da deliberacao" (o mesmo rotulo que a tela usa no campo e que
     * `deliberacao_incompleta` ja devolve bem). Nao da pra resolver em
     * `mensagens()`: as chaves de `deliberacao.*` sao dinamicas, por tipo de
     * documento, e so o catalogo sabe quais existem.
     *
     * Feito no backend de proposito: quem conhece o catalogo e ele.
     *
     * @return array<string, string>
     */
    public static function atributosDeliberacao(string $tipoDocumento): array
    {
        $campos = config("societario_documentos.{$tipoDocumento}.campos_deliberacao", []);

        $atributos = [];

        foreach ($campos as $campo) {
            $atributos['deliberacao.' . $campo['nome']] = $campo['rotulo'] ?? $campo['nome'];
        }

        return $atributos;
    }

    /** @return array<string, string> */
    public static function mensagens(): array
    {
        return [
            'tipo_documento.required' => 'Informe o tipo de documento a gerar.',
            'tipo_documento.in' => 'Tipo de documento inválido.',
            'instrucao.required' => 'Descreva, em linguagem natural, o que este documento deve conter.',
            'deliberacao.array' => 'Os dados da deliberação devem ser um objeto.',
        ];
    }
}
