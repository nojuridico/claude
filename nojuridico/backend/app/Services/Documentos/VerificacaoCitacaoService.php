<?php

namespace App\Services\Documentos;

/**
 * O ponto mais importante da Camada 1 (spec `2026-09-22-ia-busca-em-documentos.md`,
 * "perguntar a UM documento"): confere se cada citação que o modelo devolveu
 * existe LITERALMENTE no texto do documento antes de deixá-la chegar ao
 * usuário como citação confiável.
 *
 * O modelo lê o documento inteiro e responde com trechos que ele afirma ter
 * copiado dali -- mas nada garante que ele não parafraseou, resumiu ou (o
 * caso que mais importa para um advogado) inventou um trecho que soa
 * plausível. Comparar o `trecho` contra o texto de origem, aqui, no backend,
 * é o que transforma "o modelo disse que citou" em "nós confirmamos que essa
 * frase está no documento".
 *
 * Comparação por SUBSTRING normalizada, não igualdade: o modelo pode citar
 * um trecho de um parágrafo inteiro, e normalizar (colapsar espaços/quebras
 * de linha, remover os marcadores de página, e comparar sem diferenciar
 * caixa) é o que faz uma citação exata bater mesmo quando a extração do PDF
 * quebrou linha no meio de uma palavra ou o modelo devolveu o trecho com
 * espaçamento levemente diferente do original.
 */
class VerificacaoCitacaoService
{
    /**
     * A citação existe literalmente (após normalização) no texto do
     * documento? Trecho vazio nunca verifica -- não há o que confirmar.
     */
    public static function verificar(string $textoDocumento, string $trecho): bool
    {
        $trechoNormalizado = self::normalizar($trecho);

        if ($trechoNormalizado === '') {
            return false;
        }

        return str_contains(self::normalizar($textoDocumento), $trechoNormalizado);
    }

    /**
     * Remove os marcadores `[[PÁGINA n]]` (para uma citação que atravessa
     * uma quebra de página continuar batendo), colapsa qualquer sequência de
     * espaços/tabs/quebras de linha em um único espaço, e baixa a caixa --
     * a mesma normalização para os dois lados da comparação (documento e
     * citação), senão uma diferença de formatação que não muda o CONTEÚDO
     * marcaria uma citação real como inventada.
     */
    public static function normalizar(string $texto): string
    {
        $texto = preg_replace('/\[\[P[ÁA]GINA\s*\d+\]\]/iu', ' ', $texto) ?? $texto;
        $texto = preg_replace('/\s+/u', ' ', $texto) ?? $texto;

        return mb_strtolower(trim($texto), 'UTF-8');
    }
}
