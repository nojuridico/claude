<?php

namespace App\Support\Societario;

use App\Models\Societario\AdministracaoSocietaria;

/**
 * As tres regras de coerencia de um cargo na administracao, num lugar so.
 *
 * Elas existiam apenas no cadastro manual (`AdministracaoRequest`), e o
 * contrato de `dados_depois.administracoes` da validacao do ato nao as
 * replicava -- o caminho AUTORITATIVO e IRREVERSIVEL aceitava o que o manual
 * recusa: mandato a prazo sem prazo, mandato indeterminado com data de termino
 * (que o aplicador ainda descartava em silencio) e periodo negativo. A fatia B
 * le exatamente `mandato_indeterminado = false + data_fim` para "renovacao de
 * mandato", e `QuadroService::posicaoNaData` decide presenca no cargo pelas
 * datas: uma linha incoerente mente nos dois lugares.
 *
 * Devolve os erros em vez de lancar para servir aos dois chamadores: o cadastro
 * manual os transforma em `ValidationException` com o nome do campo, e o CRUD
 * de alteracoes prefixa com o indice do item da lista.
 */
class CoerenciaMandato
{
    /**
     * Confere um cargo ja resolvido (o chamador mescla o corpo com o que estiver
     * gravado, no PUT parcial, ou com os defaults, na lista do ato).
     *
     * @param array{cargo?: mixed, cargo_descricao?: mixed, mandato_indeterminado?: mixed, data_inicio?: mixed, data_fim?: mixed} $dados
     * @return array<string, string> campo => mensagem; vazio quando esta coerente
     */
    public static function conferir(array $dados): array
    {
        $erros = [];

        $cargo = $dados['cargo'] ?? null;
        $descricao = $dados['cargo_descricao'] ?? null;

        if ($cargo === AdministracaoSocietaria::CARGO_OUTRO && blank($descricao)) {
            $erros['cargo_descricao'] = 'Descreva o cargo quando ele for "outro".';
        }

        // Sem informacao, o mandato e por prazo indeterminado -- o mesmo default
        // do banco, do model e do aplicador da validacao.
        $indeterminado = (bool) ($dados['mandato_indeterminado'] ?? true);
        $dataFim = $dados['data_fim'] ?? null;
        $dataInicio = $dados['data_inicio'] ?? null;

        if (!$indeterminado && blank($dataFim)) {
            $erros['data_fim'] = 'Mandato com prazo determinado exige a data de término prevista.';
        }

        // Registro encerrado tem `data_fim` com mandato indeterminado, e legitimo
        // -- mas ele nunca chega aqui: quem encerra e a rota propria, e PUT em
        // encerrado ja parou no controller.
        if ($indeterminado && filled($dataFim)) {
            $erros['data_fim'] = 'Mandato por prazo indeterminado não tem data de término prevista.';
        }

        if (filled($dataFim) && filled($dataInicio)
            && strtotime(self::comoData($dataFim)) < strtotime(self::comoData($dataInicio))) {
            $erros['data_fim'] = 'A data de término não pode ser anterior à data de início.';
        }

        return $erros;
    }

    /** Aceita tanto o `Y-m-d` do corpo quanto o Carbon ja gravado. */
    private static function comoData(mixed $valor): string
    {
        return $valor instanceof \DateTimeInterface ? $valor->format('Y-m-d') : (string) $valor;
    }
}
