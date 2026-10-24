<?php

namespace App\Http\Requests\Empresa\Societario;

use App\Models\Societario\Sociedade;
use Illuminate\Validation\ValidationException;

/**
 * As regras de validacao da sociedade, num lugar so.
 *
 * Nao e um FormRequest do Laravel de proposito -- o padrao da casa
 * (`FinanceiroDocumentoRequest`) e uma classe de regras estaticas que o
 * controller passa para `$request->validate()`. O que muda entre criar e
 * editar e o CNPJ (obrigatorio no cadastro, imutavel depois) e os campos da
 * Parte, que so sao aceitos quando a Parte esta sendo criada junto.
 */
class SociedadeRequest
{
    /**
     * Exercicio social no formato `MM-DD` do banco, com o dia dentro do mes.
     * `13-01` ou `02-45` passariam por um `max:5` e virariam exercicio invalido
     * na tela sem ninguem perceber.
     */
    private const REGEX_MM_DD = '/^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/';

    /**
     * Folga na comparacao de capital: as colunas sao decimal(15,2) e o valor
     * chega do JSON como float. Um centavo de ruido de representacao nao pode
     * reprovar um cadastro legitimo.
     */
    private const TOLERANCIA_CAPITAL = 0.005;

    /** Campos da Parte PJ aceitos no cadastro (quando ela ainda nao existe). */
    public const CAMPOS_DA_PARTE = [
        'razao_social',
        'nome_fantasia',
        'representante_legal_nome',
        'documento_representante_legal',
        'email_representante',
        'telefone_representante',
        'email',
        'telefone',
        'cep',
        'logradouro',
        'numero',
        'bairro',
        'cidade',
        'uf',
        'complemento',
    ];

    /** Campos que vivem na propria sociedade. */
    public const CAMPOS_DA_SOCIEDADE = [
        'nire',
        'tipo_societario',
        'natureza_juridica',
        'data_constituicao',
        'orgao_registro',
        'objeto_social',
        'capital_social',
        'capital_integralizado',
        'quantidade_quotas',
        'valor_nominal',
        'exercicio_inicio',
        'exercicio_fim',
        'status',
        'observacoes',
    ];

    /** @return array<string, mixed> */
    public static function regrasCriacao(): array
    {
        return [
            // A sociedade e uma Parte PJ: sem CNPJ nao ha como identifica-la
            // nem como evitar cadastrar a mesma empresa duas vezes.
            'documento' => ['required', 'string', 'regex:/^\D*(\d\D*){14}$/'],
            'razao_social' => 'nullable|string|max:255',
            'nome_fantasia' => 'nullable|string|max:255',
            'representante_legal_nome' => 'nullable|string|max:255',
            'documento_representante_legal' => 'nullable|string|max:20',
            'email_representante' => 'nullable|email|max:255',
            'telefone_representante' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'telefone' => 'nullable|string|max:20',
            'cep' => 'nullable|string|max:10',
            'logradouro' => 'nullable|string|max:255',
            'numero' => 'nullable|string|max:20',
            'bairro' => 'nullable|string|max:255',
            'cidade' => 'nullable|string|max:255',
            'uf' => 'nullable|string|max:2',
            'complemento' => 'nullable|string|max:255',
        ] + self::regrasDoSocietario(true);
    }

    /**
     * Edicao: so o societario, e so o que vier no corpo (o front edita a ficha
     * por partes). `parte_id` e proibido -- trocar a Parte de uma sociedade
     * trocaria a identidade dela (CNPJ, razao social, endereco) deixando atos,
     * versoes e quadro apontando para outra empresa.
     */
    public static function regrasEdicao(): array
    {
        return [
            'parte_id' => 'prohibited',
            'documento' => 'prohibited',
        ] + self::regrasDoSocietario(false);
    }

    /** @return array<string, mixed> */
    private static function regrasDoSocietario(bool $tipoObrigatorio): array
    {
        return [
            'nire' => 'nullable|string|max:20',
            'tipo_societario' => [
                $tipoObrigatorio ? 'required' : 'sometimes',
                'in:' . implode(',', Sociedade::TIPOS),
            ],
            'natureza_juridica' => 'nullable|string|max:120',
            'data_constituicao' => 'nullable|date',
            'orgao_registro' => 'nullable|string|max:120',
            'objeto_social' => 'nullable|string',
            'capital_social' => 'nullable|numeric|min:0',
            'capital_integralizado' => 'nullable|numeric|min:0',
            'quantidade_quotas' => 'nullable|integer|min:0',
            'valor_nominal' => 'nullable|numeric|min:0',
            // MM-DD, e o dia tem de existir no calendario. `sometimes` e nao
            // `nullable`: a coluna e NOT NULL com default no banco, entao null
            // explicito tem de virar 422 e nao erro de insercao.
            'exercicio_inicio' => ['sometimes', 'string', 'regex:' . self::REGEX_MM_DD],
            'exercicio_fim' => ['sometimes', 'string', 'regex:' . self::REGEX_MM_DD],
            'status' => ['sometimes', 'in:' . implode(',', Sociedade::STATUS)],
            'observacoes' => 'nullable|string',
        ];
    }

    /** @return array<string, string> */
    public static function mensagens(): array
    {
        return [
            'documento.required' => 'Informe o CNPJ da sociedade.',
            'documento.regex' => 'O CNPJ precisa ter 14 dígitos.',
            'tipo_societario.required' => 'Informe o tipo societário.',
            'parte_id.prohibited' => 'A parte vinculada à sociedade não pode ser trocada.',
            'documento.prohibited' => 'O CNPJ da sociedade é editado no cadastro da parte.',
            'exercicio_inicio.regex' => 'O início do exercício social usa o formato MM-DD (ex.: 01-01).',
            'exercicio_fim.regex' => 'O fim do exercício social usa o formato MM-DD (ex.: 12-31).',
            'status.in' => 'O status da sociedade precisa ser "ativa" ou "inativa".',
        ];
    }

    /**
     * Integralizado nunca passa do subscrito: `capital_a_integralizar` viraria
     * negativo e o front mostraria "falta -R$ 10.000 a integralizar".
     *
     * Nao da para expressar como regra de campo porque a edicao e parcial: um
     * PUT que manda so `capital_integralizado` tem de comparar com o
     * `capital_social` que ja esta gravado, nao com um campo ausente do corpo.
     *
     * @param array<string, mixed> $dados dados ja validados do corpo
     * @param Sociedade|null $atual a sociedade sendo editada (null no cadastro)
     *
     * @throws ValidationException
     */
    public static function conferirCapital(array $dados, ?Sociedade $atual = null): void
    {
        $social = array_key_exists('capital_social', $dados)
            ? $dados['capital_social']
            : $atual?->capital_social;

        $integralizado = array_key_exists('capital_integralizado', $dados)
            ? $dados['capital_integralizado']
            : $atual?->capital_integralizado;

        if ($social === null || $integralizado === null) {
            return;
        }

        if ((float) $integralizado > (float) $social + self::TOLERANCIA_CAPITAL) {
            throw ValidationException::withMessages([
                'capital_integralizado' => 'O capital integralizado não pode ser maior que o capital social.',
            ]);
        }
    }

    /** Só os dígitos — é como o módulo grava e compara CNPJ. */
    public static function normalizarDocumento(?string $documento): string
    {
        return preg_replace('/\D/', '', (string) $documento) ?? '';
    }

    /** O mesmo CNPJ com a máscara do formulário, para achar Partes antigas. */
    public static function mascararDocumento(string $digitos): string
    {
        if (strlen($digitos) !== 14) {
            return $digitos;
        }

        return substr($digitos, 0, 2) . '.' . substr($digitos, 2, 3) . '.' . substr($digitos, 5, 3)
            . '/' . substr($digitos, 8, 4) . '-' . substr($digitos, 12, 2);
    }
}
