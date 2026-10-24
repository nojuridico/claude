// SENTINELA: precisa continuar IDENTICO a backend/app/Support/VariavelAssinatura.php.
// Paridade: fixture backend/tests/fixtures/variaveis_assinatura_paridade.json + `npm run verificar:paridade-assinatura` (ver docs/DEPLOY.md).

// Deteccao/normalizacao de variaveis de ANCORA de assinatura/rubrica
// ({{ASSINATURA_N}}, {{ASSINATURA_PARTE_N}}, {{ASSINATURA_CONJUGE_PARTE_N}},
// e os equivalentes {{RUBRICA_...}}). Essas variaveis NUNCA sao campo de
// preenchimento do documento -- permanecem como texto no .docx/.pdf pra
// servir de anchorString do assinador digital (ClickSign/DocuSign).
//
// Ponto UNICO de normalizacao no front: autores de modelo por vezes digitam
// "ASSINATURA _PARTE_2" (espaco em vez de "_", erro de digitacao comum),
// "ASSINATURA__PARTE_2" (underscore duplicado), ou colam um espaco
// nao-quebravel (NBSP / U+00A0, narrow no-break space / U+202F -- o Word
// insere sozinho com Ctrl+Shift+Espaco, autocorrecao, ou colagem de
// conteudo web) -- todos precisam normalizar pra "ASSINATURA_PARTE_2".
//
// O SUFIXO reconhecido e restrito ao que o brief define -- numerico legado
// ({{ASSINATURA_2}}) ou por papel de parte ({{ASSINATURA_PARTE_2}}/
// {{ASSINATURA_CONJUGE_PARTE_2}}) -- de proposito: uma variavel comum que
// so COMECA parecido ("{{ASSINATURA DO CLIENTE}}") precisa continuar sendo
// uma variavel normal (aparecer no passo Dados, ser substituida na
// geracao), nunca tratada como ancora e apagada em silencio.
//
// Espelho desta logica no backend: backend/app/Support/VariavelAssinatura.php
// (mesma normalizacao + mesma restricao de sufixo). Nao ha test runner JS
// neste repo -- a paridade entre os dois lados e verificada por
// backend/tests/Unit/Support/VariavelAssinaturaTest.php::test_paridade_com_o_front_usa_fixture_compartilhado,
// que roda ESTE arquivo (via import nativo de .ts, Node 22+) contra o
// mesmo fixture JSON usado pelo teste PHP -- ver
// frontend/scripts/verificar-paridade-assinatura.mjs (rode com
// `npm run verificar:paridade-assinatura`). AO MUDAR normalizarNomeVariavel/
// ehAncoraDeAssinatura, atualize o fixture compartilhado
// (backend/tests/fixtures/variaveis_assinatura_paridade.json) e rode os dois
// lados de novo.

// NBSP (U+00A0) e narrow no-break space (U+202F) -- \s do JS ja os trata como
// espaco (categoria Unicode "Space_Separator"), mas deixamos explicito aqui
// pra documentar a simetria com o backend (onde \s SEM /u nao os reconhece) e
// pra nao depender de detalhe sutil da engine de regex.
const ESPACO_NAO_QUEBRAVEL = /[  ]/g;

/** trim (incl. NBSP/narrow-NBSP) + colapsa qualquer sequencia de espaco/underscore num unico "_" + uppercase. */
export function normalizarNomeVariavel(nome: string): string {
    const comEspacoComum = nome.replace(ESPACO_NAO_QUEBRAVEL, ' ');
    return comEspacoComum.trim().replace(/[\s_]+/g, '_').toUpperCase();
}

// Sufixo permitido depois de "ASSINATURA_"/"RUBRICA_": numerico legado
// ({{ASSINATURA_2}}) ou por papel de parte ({{ASSINATURA_PARTE_2}}/
// {{ASSINATURA_CONJUGE_PARTE_2}}) -- exatamente o que o brief define. Nao
// "ASSINATURA_" + qualquer coisa (isso tratava "{{ASSINATURA DO CLIENTE}}"
// como ancora e a fazia sumir da geracao do documento).
const PADRAO_ANCORA = /^(ASSINATURA|RUBRICA)_(\d+|(?:CONJUGE_)?PARTE_\d+)$/;

/**
 * Verdadeiro se o nome (normalizado) e uma ancora de assinatura/rubrica --
 * formato legado por posicao ({{ASSINATURA_2}}) ou por papel de parte
 * ({{ASSINATURA_PARTE_2}}/{{ASSINATURA_CONJUGE_PARTE_2}}). Usar pra excluir
 * a variavel do passo "Dados" / validacao de obrigatorios -- ela NUNCA e
 * campo de preenchimento.
 */
export function ehAncoraDeAssinatura(nome: string): boolean {
    return PADRAO_ANCORA.test(normalizarNomeVariavel(nome));
}
