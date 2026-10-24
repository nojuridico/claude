// Espelho (nao ha teste de paridade automatizado, ver nota abaixo) de
// backend/app/Services/FormulaCalculadaService.php.
//
// Avalia a formula de um campo de modelo tipo `calculado`
// (ex.: "{valor_total} * {percentual_comissao} / 100"), usada SOMENTE para
// feedback em tempo real durante o preenchimento do formulario de geracao
// (GerarDocumentoPage). O backend NUNCA confia neste calculo: ele reavalia a
// mesma formula a partir do zero na hora de gerar o documento
// (DocumentoController::resolverCamposEspeciais) e e sempre o valor que
// entra no arquivo final.
//
// Por isso nao ha (ainda) um harness de paridade automatizado feito para
// esta dupla, diferente de variaveisAssinatura.ts <-> VariavelAssinatura.php:
// uma divergencia aqui so afeta o NUMERO mostrado durante o preenchimento
// (o documento final sempre sai correto, calculado pelo backend). Se a
// formula digitada usar sintaxe fora do suportado, o campo mostra "erro no
// calculo" em vez de travar a tela.
//
// Deliberadamente SEM eval()/Function(): so reconhece numero, {campo},
// operadores + - * / e parenteses, via tokenizer + parser recursivo (mesma
// gramatica do lado PHP).

export class FormulaInvalidaError extends Error {}

type Token =
    | { type: 'num'; value: number }
    | { type: 'ref'; value: string }
    | { type: 'op'; value: string };

const OPERADORES = ['+', '-', '*', '/', '(', ')'];

function tokenizar(formula: string): Token[] {
    const tokens: Token[] = [];
    const len = formula.length;
    let i = 0;

    while (i < len) {
        const ch = formula[i];

        if (/\s/.test(ch)) {
            i++;
            continue;
        }

        if (OPERADORES.includes(ch)) {
            tokens.push({ type: 'op', value: ch });
            i++;
            continue;
        }

        if (ch === '{') {
            const fim = formula.indexOf('}', i);
            if (fim === -1) {
                throw new FormulaInvalidaError('Fórmula inválida: "{" sem "}" correspondente.');
            }
            const nome = formula.slice(i + 1, fim).trim();
            if (!/^[A-Za-z_][A-Za-z0-9_]*$/.test(nome)) {
                throw new FormulaInvalidaError(`Fórmula inválida: referência de campo "{${nome}}" mal formada.`);
            }
            tokens.push({ type: 'ref', value: nome });
            i = fim + 1;
            continue;
        }

        if (/[0-9.]/.test(ch)) {
            let j = i;
            while (j < len && /[0-9.]/.test(formula[j])) j++;
            const numStr = formula.slice(i, j);
            const num = Number(numStr);
            if (Number.isNaN(num)) {
                throw new FormulaInvalidaError(`Fórmula inválida: número mal formado "${numStr}".`);
            }
            tokens.push({ type: 'num', value: num });
            i = j;
            continue;
        }

        throw new FormulaInvalidaError(
            `Fórmula inválida: caractere "${ch}" não permitido. Use apenas números, {campo}, +, -, *, / e parênteses.`
        );
    }

    return tokens;
}

interface Pos {
    i: number;
}

function parseExpressao(tokens: Token[], pos: Pos, valores: Record<string, number | null>): number {
    let valor = parseTermo(tokens, pos, valores);

    while (pos.i < tokens.length) {
        const token = tokens[pos.i];
        if (token.type !== 'op' || (token.value !== '+' && token.value !== '-')) break;
        pos.i++;
        const direita = parseTermo(tokens, pos, valores);
        valor = token.value === '+' ? valor + direita : valor - direita;
    }

    return valor;
}

function parseTermo(tokens: Token[], pos: Pos, valores: Record<string, number | null>): number {
    let valor = parseFator(tokens, pos, valores);

    while (pos.i < tokens.length) {
        const token = tokens[pos.i];
        if (token.type !== 'op' || (token.value !== '*' && token.value !== '/')) break;
        pos.i++;
        const direita = parseFator(tokens, pos, valores);

        if (token.value === '*') {
            valor *= direita;
        } else {
            if (Math.abs(direita) < 1e-9) {
                throw new FormulaInvalidaError('Divisão por zero ao calcular a fórmula.');
            }
            valor /= direita;
        }
    }

    return valor;
}

function parseFator(tokens: Token[], pos: Pos, valores: Record<string, number | null>): number {
    const token = tokens[pos.i];
    if (!token) {
        throw new FormulaInvalidaError('Fórmula inválida: expressão incompleta.');
    }

    if (token.type === 'op' && token.value === '-') {
        pos.i++;
        return -1 * parseFator(tokens, pos, valores);
    }

    if (token.type === 'op' && token.value === '(') {
        pos.i++;
        const valor = parseExpressao(tokens, pos, valores);
        if (!tokens[pos.i] || tokens[pos.i].value !== ')') {
            throw new FormulaInvalidaError('Fórmula inválida: parêntese não fechado.');
        }
        pos.i++;
        return valor;
    }

    if (token.type === 'num') {
        pos.i++;
        return token.value;
    }

    if (token.type === 'ref') {
        pos.i++;
        const nome = token.value;
        if (!(nome in valores)) {
            throw new FormulaInvalidaError(`Campo "${nome}" referenciado na fórmula não existe neste modelo.`);
        }
        const valor = valores[nome];
        if (valor === null || valor === undefined) {
            throw new FormulaInvalidaError(`Campo "${nome}" usado na fórmula não possui valor numérico válido.`);
        }
        return valor;
    }

    throw new FormulaInvalidaError('Fórmula inválida: token inesperado.');
}

/**
 * @param valores Mapa variavel -> valor numerico (null quando o campo existe
 *   mas ainda nao tem valor numerico valido preenchido).
 */
export function avaliarFormula(formula: string, valores: Record<string, number | null>): number {
    const tokens = tokenizar(formula);
    if (tokens.length === 0) {
        throw new FormulaInvalidaError('Fórmula vazia.');
    }

    const pos: Pos = { i: 0 };
    const resultado = parseExpressao(tokens, pos, valores);

    if (pos.i < tokens.length) {
        throw new FormulaInvalidaError('Fórmula inválida: sobrou conteúdo inesperado após a expressão.');
    }

    return resultado;
}

/**
 * Espelha DocumentoController::paraNumero — converte "R$ 1.234,56" / "12,5%" /
 * "1234.56" para float, aceitando o formato pt-BR das mascaras do formulario.
 */
export function paraNumeroFormula(valor: string | null | undefined): number | null {
    if (valor === null || valor === undefined) return null;
    let limpo = valor.replace(/R\$/g, '').replace(/%/g, '').trim();
    limpo = limpo.replace(/\s/g, '');
    if (limpo === '') return null;

    if (limpo.includes(',')) {
        limpo = limpo.replace(/\./g, '').replace(',', '.');
    }

    const num = Number(limpo);
    return Number.isFinite(num) ? num : null;
}

/**
 * Espelha DocumentoController::formatarNumeroBr — virgula decimal, ponto de
 * milhar, sem ",00" a toa em valores inteiros.
 */
export function formatarNumeroBrFormula(numero: number): string {
    const inteiro = Math.abs(numero - Math.round(numero)) < 0.0001;
    return numero.toLocaleString('pt-BR', {
        minimumFractionDigits: inteiro ? 0 : 2,
        maximumFractionDigits: inteiro ? 0 : 2,
    });
}
