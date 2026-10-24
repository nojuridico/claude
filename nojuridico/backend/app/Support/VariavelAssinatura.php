<?php

// SENTINELA: precisa continuar IDENTICO a frontend/src/lib/variaveisAssinatura.ts.
// Paridade: fixture backend/tests/fixtures/variaveis_assinatura_paridade.json + `npm run verificar:paridade-assinatura` (ver docs/DEPLOY.md).

namespace App\Support;

/**
 * Deteccao/normalizacao de variaveis de ANCORA de assinatura/rubrica
 * ({{ASSINATURA_N}}, {{ASSINATURA_PARTE_N}}, {{ASSINATURA_CONJUGE_PARTE_N}},
 * e os equivalentes {{RUBRICA_...}}). Essas variaveis NUNCA sao campo de
 * preenchimento do documento -- permanecem como texto no .docx/.pdf pra
 * servir de anchorString do assinador digital (ClickSign/DocuSign).
 *
 * Ponto UNICO de normalizacao: autores de modelo por vezes digitam
 * "ASSINATURA _PARTE_2" (espaco em vez de "_", erro de digitacao comum),
 * "ASSINATURA__PARTE_2" (underscore duplicado), ou colam um espaco
 * nao-quebravel (U+00A0/U+202F -- o Word insere sozinho com Ctrl+Shift+Espaco,
 * autocorrecao, ou colagem de conteudo web) -- todos precisam normalizar pra
 * "ASSINATURA_PARTE_2". O SUFIXO reconhecido e restrito ao que o brief
 * define -- numerico legado ({{ASSINATURA_2}}) ou por papel de parte
 * ({{ASSINATURA_PARTE_2}}/{{ASSINATURA_CONJUGE_PARTE_2}}) -- de proposito:
 * uma variavel comum que so COMECA parecido ("{{ASSINATURA DO CLIENTE}}")
 * precisa continuar sendo uma variavel normal (aparecer no passo Dados, ser
 * substituida na geracao), nao pode ser tratada como ancora e apagada em
 * silencio.
 *
 * Espelho desta logica no front: frontend/src/lib/variaveisAssinatura.ts
 * (mesma normalizacao + mesma restricao de sufixo -- paridade verificada em
 * VariavelAssinaturaTest::test_paridade_com_o_front_usa_fixture_compartilhado,
 * contra o fixture compartilhado
 * backend/tests/fixtures/variaveis_assinatura_paridade.json, e sob demanda
 * por `npm run verificar:paridade-assinatura` no front -- ver docs/DEPLOY.md).
 */
class VariavelAssinatura
{
    /**
     * Classe de separador tolerada entre palavras de um marcador: espaco
     * ASCII/tab/quebra de linha, underscore, NBSP (U+00A0) e narrow no-break
     * space (U+202F). Usar sempre com o modificador /u (os escapes \x{...}
     * sao codepoint Unicode, nao byte cru).
     */
    private const SEPARADOR = '[\s_\x{00A0}\x{202F}]+';

    /**
     * Casa o MARCADOR BRUTO {{ASSINATURA...}}/{{RUBRICA...}} dentro de um
     * texto (XML do .docx ou texto plano), tolerando espaco/underscore/NBSP
     * (ou uma mistura) como separador -- e SOMENTE a gramatica valida
     * (numerico legado ou por papel de parte, com ou sem CONJUGE), pra nunca
     * casar uma variavel comum tipo "{{ASSINATURA DO CLIENTE}}".
     *
     * Grupo 1 = o NOME do marcador (sem chaves, mas com toda a grafia
     * original interna -- espacos/underscores entre as palavras). O MATCH
     * INTEIRO ($m[0]) inclui as chaves e os espacos das BORDAS exatamente
     * como estao no documento ("{{ ASSINATURA_PARTE_2 }}" com os espacos
     * internos as chaves preservados) -- e ESSE texto que deve ser usado
     * como anchorString do DocuSign (ver DocuSignService::obterAncorasAssinatura()
     * e ::montarTabsSignatario()), nunca uma reconstrucao a partir do grupo 1
     * re-embrulhada em chaves, porque isso perde os espacos das bordas e o
     * anchorString deixa de bater com o texto exato do PDF.
     *
     * Usar com delimitador + 'iu' (case-insensitive + unicode, por causa do
     * NBSP/narrow-NBSP na classe de separador).
     */
    public const PADRAO_MARCADOR = '\{\{\s*('
        . '(?:ASSINATURA|RUBRICA)(?:'
        . self::SEPARADOR . '\d+'
        . '|' . self::SEPARADOR . 'PARTE' . self::SEPARADOR . '\d+'
        . '|' . self::SEPARADOR . 'CONJUGE' . self::SEPARADOR . 'PARTE' . self::SEPARADOR . '\d+'
        . ')'
        . ')\s*\}\}';

    /**
     * trim (inclusive NBSP/U+202F, que nem o trim() nativo do PHP remove) +
     * colapsa qualquer sequencia de espaco/underscore/NBSP num unico "_" +
     * uppercase. "ASSINATURA _PARTE_2", "assinatura  _ parte_2" e
     * "ASSINATURA_PARTE_2" normalizam todos pro mesmo resultado -- e tambem
     * "ASSINATURA\u{00A0}PARTE_2" (NBSP), que sem isso ficava DIFERENTE da
     * versao com espaco ASCII (regressao silenciosa: o Word insere NBSP
     * sozinho, e o PHP nativo nao trata isso como espaco em `\s`/`trim()`).
     */
    public static function normalizar(string $nome): string
    {
        $comEspacoComum = preg_replace('/[\x{00A0}\x{202F}]/u', ' ', $nome) ?? $nome;
        $normalizado = preg_replace('/[\s_]+/u', '_', trim($comEspacoComum)) ?? '';

        return mb_strtoupper($normalizado);
    }

    /**
     * Verdadeiro se o nome (normalizado) e uma ancora de assinatura/rubrica --
     * EXATAMENTE o formato legado por posicao ({{ASSINATURA_2}}) ou por papel
     * de parte ({{ASSINATURA_PARTE_2}}/{{ASSINATURA_CONJUGE_PARTE_2}}), nunca
     * "ASSINATURA_" seguido de qualquer coisa (isso trataria uma variavel
     * comum tipo "{{ASSINATURA DO CLIENTE}}" como ancora e a apagaria da
     * geracao/envio em silencio). Usar pra excluir a variavel do passo
     * "Dados" / validacao de obrigatorios / validacao de pendencias do
     * editor -- ela NUNCA e campo de preenchimento.
     */
    public static function eAncora(string $nome): bool
    {
        return self::partirMarcador($nome) !== null;
    }

    /**
     * Separa um marcador (bruto ou ja normalizado) em tipo ('assinatura'|
     * 'rubrica') + sufixo (a parte depois de "ASSINATURA_"/"RUBRICA_", ja
     * normalizada) -- SOMENTE quando o sufixo bate com a gramatica valida
     * (numerico legado, ou papel de parte com CONJUGE opcional). Null pra
     * qualquer outra coisa, incluindo sufixos que nao sao ancora nenhuma
     * ("DO_CLIENTE") -- ver eAncora().
     */
    public static function partirMarcador(string $marcador): ?array
    {
        if (!preg_match('/^(ASSINATURA|RUBRICA)_(\d+|(?:CONJUGE_)?PARTE_\d+)$/', self::normalizar($marcador), $m)) {
            return null;
        }

        return [
            'tipo' => strtolower($m[1]) === 'assinatura' ? 'assinatura' : 'rubrica',
            'sufixo' => $m[2],
        ];
    }

    /**
     * Se o nome for uma ancora por PAPEL de parte ("ASSINATURA_PARTE_2"/
     * "ASSINATURA_CONJUGE_PARTE_2"), devolve o numero da parte e se e ancora
     * do CONJUGE dela. Null pra ancora numerica legada ({{ASSINATURA_2}}) ou
     * se o nome nao for ancora nenhuma. Usado pra decidir se o envio de
     * assinatura deve incluir automaticamente o conjuge de uma parte.
     */
    public static function papelDaAncora(string $nome): ?array
    {
        $partes = self::partirMarcador($nome);
        if ($partes === null) {
            return null;
        }

        if (!preg_match('/^(CONJUGE_)?PARTE_(\d+)$/', $partes['sufixo'], $m)) {
            return null;
        }

        return [
            'tipo' => $partes['tipo'],
            'conjuge' => $m[1] !== '',
            'numero_parte' => (int) $m[2],
        ];
    }
}
