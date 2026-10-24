<?php

namespace App\Services\Certidoes;

/**
 * C2 da spec de certidoes v3 (legado), revisão pós-staging: a regra antiga
 * só aplicava `resultado` quando `possui_apontamentos_pendencias = true`, e
 * NUNCA tocava numa certidão que já estava no default 'indeterminado' sem
 * apontamento -- ou seja, toda certidão legada sem esse flag ficava
 * "indeterminado" pra sempre, mesmo quando o PRÓPRIO PDF já diz o
 * resultado.
 *
 * Esta classe lê o TEXTO do PDF (quando existe) e deriva o resultado direto
 * do que a certidão AFIRMA, por precedência (mais específico primeiro):
 *
 * 1. "positiva com efeito(s) de negativa"           -> positiva_efeito_negativa
 * 2. "certidão positiva" / "consta(m) ... débito(s)/processo(s)"
 *    (fora de uma negação)                          -> positiva
 * 3. "nada consta(r)" / "não consta(m)" / "certidão negativa" /
 *    "inexistem" / "regular" (CRF: "situação regular")
 *                                                    -> negativa
 *
 * Duas janelas de texto, nunca o corpo inteiro:
 * - CABEÇALHO (primeiros ~1500 caracteres) -- onde fica o TÍTULO da certidão
 *   ("CERTIDÃO POSITIVA COM EFEITOS DE NEGATIVA", "CERTIDÃO NEGATIVA..."),
 *   normalmente ANTES da frase que efetivamente certifica.
 * - SENTENÇA CERTIFICANTE (os ~600 caracteres depois de
 *   "certifica"/"certificamos"/"certifico") -- onde a certidão AFIRMA o
 *   resultado por extenso.
 *
 * O marcador solto "consta(m) ... débito(s)/processo(s)" (o mais sujeito a
 * falso positivo) só é procurado na sentença certificante: o texto do TJSP
 * de 1º grau, por exemplo, diz "verificamos NADA CONSTAR" logo na sentença,
 * mas uma ressalva mais adiante ainda cita "processos" -- olhar o corpo
 * inteiro faria essa ressalva contaminar o resultado. Os demais marcadores
 * (título e negativa) são checados nas DUAS janelas, porque o título
 * costuma vir antes da sentença certificante.
 */
class ResultadoDocumento
{
    private const TAMANHO_SENTENCA_CERTIFICANTE = 600;

    private const TAMANHO_CABECALHO = 1500;

    private const MARCADORES_NEGATIVA = [
        '/\bNADA CONSTA\b/',
        '/\bNADA CONSTAR\b/',
        '/\bNAO CONSTA\b/',
        '/\bNAO CONSTAM\b/',
        '/\bCERTIDAO NEGATIVA\b/',
        '/\bINEXISTEM\b/',
        '/\bREGULAR\b/',
    ];

    /** @return string|null 'positiva_efeito_negativa'|'positiva'|'negativa', ou null se nenhum marcador foi achado. */
    public function detectar(?string $textoDocumento): ?string
    {
        if ($textoDocumento === null || trim($textoDocumento) === '') {
            return null;
        }

        $normalizado = ClassificadorTipo::normalizar($textoDocumento);
        $cabecalho = substr($normalizado, 0, self::TAMANHO_CABECALHO);
        $sentenca = $this->sentencaCertificante($normalizado) ?? $cabecalho;

        $regioes = $sentenca === $cabecalho ? [$cabecalho] : [$cabecalho, $sentenca];

        foreach ($regioes as $regiao) {
            if (preg_match('/\bPOSITIVA COM EFEITOS? DE NEGATIVA\b/', $regiao)) {
                return 'positiva_efeito_negativa';
            }
        }

        foreach ($regioes as $regiao) {
            if (preg_match('/\bCERTIDAO POSITIVA\b/', $regiao)) {
                return 'positiva';
            }
        }

        if ($this->pareceConstaDebitoOuProcesso($sentenca)) {
            return 'positiva';
        }

        foreach ($regioes as $regiao) {
            if ($this->pareceNegativa($regiao)) {
                return 'negativa';
            }
        }

        return null;
    }

    /** Os ~600 caracteres a partir de "certifica"/"certificamos"/"certifico" -- null se a palavra não aparece. */
    private function sentencaCertificante(string $normalizado): ?string
    {
        if (!preg_match('/\bCERTIFIC(?:AMOS|A|O)\b/', $normalizado, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        return substr($normalizado, $m[0][1], self::TAMANHO_SENTENCA_CERTIFICANTE);
    }

    /**
     * "CONSTA(M) ... DEBITO(S)/PROCESSO(S)", sem ser uma negação ("NÃO
     * CONSTA(M)"/"NADA CONSTA") -- olhando só até o fim da frase (o próximo
     * ponto), pra não atravessar frase.
     */
    private function pareceConstaDebitoOuProcesso(string $regiao): bool
    {
        $semNegacaoAntes = '(?<!NAO )(?<!NADA )(?<!NEM )';

        return (bool) preg_match(
            '/' . $semNegacaoAntes . '\bCONSTAM?\b[^.]{0,80}?\b(?:DEBITOS?|PROCESSOS?)\b/',
            $regiao
        );
    }

    private function pareceNegativa(string $regiao): bool
    {
        foreach (self::MARCADORES_NEGATIVA as $marcador) {
            if (preg_match($marcador, $regiao)) {
                return true;
            }
        }

        return false;
    }
}
