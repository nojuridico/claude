<?php

namespace App\Http\Requests\Empresa\Societario;

use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\AlteracaoSocietaria;
use App\Support\Societario\CoerenciaMandato;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Regras da alteracao estruturada (padrao da casa: classe de regras estaticas,
 * ver `SociedadeRequest`).
 *
 * O que se valida aqui e o CONTRATO de `dados_depois` por tipo (spec, secao
 * "alteracoes_societarias"). Ele nao e um campo livre: e o que o aplicador da
 * validacao (`AtoValidacaoService`) vai ler para mexer no quadro societario --
 * um `percentual` com cinco casas ou um `cargo` inventado so apareceriam la na
 * frente, no meio da transacao que muda o livro societario.
 *
 * O cliente NUNCA manda `dados_antes` (snapshot tirado pelo servidor),
 * `aplicada_em` (efeito da validacao) nem `origem` (`manual` aqui; a fatia C
 * grava `ia` por outro caminho).
 */
class AlteracaoRequest
{
    /** Mesma faixa e mesma precisao da participacao (coluna `decimal(8,4)`). */
    private const REGRA_PERCENTUAL = [
        'required',
        'numeric',
        'decimal:0,4',
        'between:' . ParticipacaoRequest::PERCENTUAL_MINIMO . ',' . ParticipacaoRequest::PERCENTUAL_MAXIMO,
    ];

    /** @return array<string, mixed> */
    public static function regrasCriacao(): array
    {
        return [
            'tipo' => ['required', Rule::in(AlteracaoSocietaria::TIPOS)],
            'dados_depois' => ['required', 'array'],
            // Derivados: ver o docblock da classe.
            'dados_antes' => ['prohibited'],
            'aplicada_em' => ['prohibited'],
            'origem' => ['prohibited'],
        ];
    }

    /** @return array<string, mixed> */
    public static function regrasEdicao(): array
    {
        return [
            'dados_depois' => ['required', 'array'],
            'dados_antes' => ['prohibited'],
            'aplicada_em' => ['prohibited'],
            'origem' => ['prohibited'],
        ];
    }

    /**
     * As regras do conteudo de `dados_depois`, por tipo.
     *
     * As chaves saem prefixadas com `dados_depois.` para o erro apontar o campo
     * de verdade ("dados_depois.participacoes.0.percentual"), que e o que a
     * tela precisa para marcar a linha certa do formulario.
     *
     * @return array<string, mixed>
     */
    public static function regrasDoConteudo(string $tipo): array
    {
        $regras = match ($tipo) {
            AlteracaoSocietaria::TIPO_RAZAO_SOCIAL => [
                'razao_social' => ['required', 'string', 'max:255'],
            ],
            AlteracaoSocietaria::TIPO_NOME_FANTASIA => [
                'nome_fantasia' => ['required', 'string', 'max:255'],
            ],
            // Endereco parcial e legitimo: uma alteracao pode mudar so o numero
            // e o complemento. O que nao vier fica como esta na Parte.
            AlteracaoSocietaria::TIPO_ENDERECO => [
                'cep' => ['nullable', 'string', 'max:10'],
                'logradouro' => ['nullable', 'string', 'max:255'],
                'numero' => ['nullable', 'string', 'max:20'],
                'complemento' => ['nullable', 'string', 'max:255'],
                'bairro' => ['nullable', 'string', 'max:255'],
                'cidade' => ['nullable', 'string', 'max:255'],
                'uf' => ['nullable', 'string', 'size:2'],
            ],
            AlteracaoSocietaria::TIPO_OBJETO_SOCIAL => [
                'objeto_social' => ['required', 'string', 'max:10000'],
            ],
            AlteracaoSocietaria::TIPO_CAPITAL => [
                'capital_social' => ['required', 'numeric', 'min:0'],
                'capital_integralizado' => ['nullable', 'numeric', 'min:0'],
                'quantidade_quotas' => ['nullable', 'integer', 'min:0'],
                'valor_nominal' => ['nullable', 'numeric', 'min:0'],
            ],
            // A lista COMPLETA do quadro depois do ato -- nunca o delta.
            AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO => [
                'participacoes' => ['required', 'array', 'min:1'],
                'participacoes.*.socio_parte_id' => ['required', 'integer'],
                'participacoes.*.percentual' => self::REGRA_PERCENTUAL,
                'participacoes.*.quantidade_quotas' => ['nullable', 'integer', 'min:0'],
                'participacoes.*.valor_participacao' => ['nullable', 'numeric', 'min:0'],
                'participacoes.*.observacoes' => ['nullable', 'string'],
            ],
            // Idem para quem administra depois do ato.
            AlteracaoSocietaria::TIPO_ADMINISTRACAO => [
                'administracoes' => ['required', 'array', 'min:1'],
                'administracoes.*.pessoa_parte_id' => ['required', 'integer'],
                'administracoes.*.cargo' => ['required', Rule::in(AdministracaoSocietaria::CARGOS)],
                'administracoes.*.cargo_descricao' => [
                    'nullable', 'string', 'max:120',
                    'required_if:dados_depois.administracoes.*.cargo,' . AdministracaoSocietaria::CARGO_OUTRO,
                ],
                'administracoes.*.data_nomeacao' => ['nullable', 'date_format:Y-m-d'],
                'administracoes.*.mandato_indeterminado' => ['sometimes', 'boolean'],
                'administracoes.*.data_fim' => ['nullable', 'date_format:Y-m-d'],
                'administracoes.*.forma_representacao' => [
                    'nullable', Rule::in(AdministracaoSocietaria::FORMAS_REPRESENTACAO),
                ],
                'administracoes.*.poderes' => ['nullable', 'string'],
                'administracoes.*.restricoes' => ['nullable', 'string'],
            ],
            AlteracaoSocietaria::TIPO_OUTRO => [
                'descricao' => ['required', 'string', 'max:5000'],
            ],
            default => [],
        };

        $prefixadas = [];
        foreach ($regras as $campo => $regra) {
            $prefixadas["dados_depois.{$campo}"] = $regra;
        }

        // Tipo cujos campos sao TODOS opcionais (hoje so `endereco`, onde a
        // alteracao parcial e legitima): sem esta regra, um `dados_depois` que
        // so tem chaves fora do contrato passaria na validacao, seria gravado,
        // ganharia `aplicada_em` na validacao do ato e nao mudaria nada na
        // Parte -- uma alteracao registrada que nao altera.
        if (!empty($regras) && !self::temCampoObrigatorio($regras)) {
            $prefixadas['dados_depois'] = [
                'required',
                'array',
                self::regraAoMenosUmCampo(array_keys($regras)),
            ];
        }

        return $prefixadas;
    }

    /**
     * A coerencia de cargo e mandato de cada item de `administracoes`.
     *
     * Nao cabe nas regras de campo: as tres regras cruzam
     * `mandato_indeterminado`, `data_fim`, `data_inicio` e `cargo`. Fica aqui,
     * e nao no aplicador, porque a linha nasce da validacao do ato -- um
     * caminho irreversivel: descobrir o mandato a prazo sem prazo depois de
     * commitado seria tarde demais.
     *
     * `data_inicio` de uma administracao criada por ato E a `data_registro`
     * dele; quando o ato ainda nao tem data (rascunho), a conferencia de ordem
     * das datas nao roda -- e a validacao que a cobra, com a data ja definida.
     *
     * @param array<string, mixed> $dadosDepois
     *
     * @throws ValidationException com o indice do item no nome do campo
     */
    public static function conferirCoerenciaDosMandatos(array $dadosDepois, ?string $dataInicio = null): void
    {
        $erros = [];

        foreach (($dadosDepois['administracoes'] ?? []) as $indice => $item) {
            if (!is_array($item)) {
                continue;
            }

            foreach (CoerenciaMandato::conferir([...$item, 'data_inicio' => $dataInicio]) as $campo => $mensagem) {
                $erros["dados_depois.administracoes.{$indice}.{$campo}"] = $mensagem;
            }
        }

        if ($erros) {
            throw ValidationException::withMessages($erros);
        }
    }

    /** @param array<string, array<int, mixed>> $regras */
    private static function temCampoObrigatorio(array $regras): bool
    {
        foreach ($regras as $regra) {
            if (in_array('required', $regra, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ao menos um dos campos do contrato veio preenchido.
     *
     * @param string[] $campos
     */
    private static function regraAoMenosUmCampo(array $campos): \Closure
    {
        return function (string $atributo, mixed $valor, \Closure $falhar) use ($campos): void {
            if (!is_array($valor)) {
                return; // a regra `array` ja reclamou
            }

            foreach ($campos as $campo) {
                if (($valor[$campo] ?? null) !== null && $valor[$campo] !== '') {
                    return;
                }
            }

            $falhar('Informe ao menos um campo desta alteração: ' . implode(', ', $campos) . '.');
        };
    }

    /** @return array<string, string> */
    public static function mensagens(): array
    {
        return [
            'tipo.required' => 'Informe o tipo da alteração.',
            'tipo.in' => 'Tipo de alteração inválido.',
            'dados_depois.required' => 'Informe o que o ato altera.',
            'dados_depois.array' => 'O conteúdo da alteração deve ser um objeto.',
            'dados_antes.prohibited' => 'A situação anterior é registrada pelo sistema na validação.',
            'aplicada_em.prohibited' => 'A data de aplicação é efeito da validação do ato.',
            'origem.prohibited' => 'A origem da alteração é definida pelo sistema.',

            'dados_depois.razao_social.required' => 'Informe a nova razão social.',
            'dados_depois.nome_fantasia.required' => 'Informe o novo nome fantasia.',
            'dados_depois.objeto_social.required' => 'Informe o novo objeto social.',
            'dados_depois.uf.size' => 'A UF deve ter 2 letras.',
            'dados_depois.capital_social.required' => 'Informe o novo capital social.',
            'dados_depois.descricao.required' => 'Descreva o que este ato altera.',

            'dados_depois.participacoes.required' => 'Informe o quadro societário completo após o ato.',
            'dados_depois.participacoes.min' => 'O quadro societário precisa de ao menos um sócio.',
            'dados_depois.participacoes.*.socio_parte_id.required' => 'Informe o sócio de cada participação.',
            'dados_depois.participacoes.*.percentual.required' => 'Informe o percentual de cada sócio.',
            'dados_depois.participacoes.*.percentual.between' => 'O percentual deve ficar entre 0,0001 e 100.',
            'dados_depois.participacoes.*.percentual.decimal' => 'O percentual aceita no máximo 4 casas decimais.',

            'dados_depois.administracoes.required' => 'Informe a administração completa após o ato.',
            'dados_depois.administracoes.min' => 'A administração precisa de ao menos uma pessoa.',
            'dados_depois.administracoes.*.pessoa_parte_id.required' => 'Informe a pessoa de cada cargo.',
            'dados_depois.administracoes.*.cargo.required' => 'Informe o cargo.',
            'dados_depois.administracoes.*.cargo.in' => 'Cargo inválido.',
            'dados_depois.administracoes.*.cargo_descricao.required_if' => 'Descreva o cargo quando ele for "outro".',
        ];
    }
}
