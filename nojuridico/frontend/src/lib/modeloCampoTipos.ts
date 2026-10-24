// Tipos de campo de formulario de modelo (usados tanto pelo editor de
// "Campos" dedicado -- ModeloCamposPage -- quanto pelo editor principal do
// modelo -- ModeloFormPage, aba "Campos") -- compartilhado para nao duplicar
// listas/validacoes que precisam ficar alinhadas com o backend. Foi
// exatamente a duplicacao que causou o bug original: ModeloFormPage ficou
// parado nos 5 tipos antigos (texto/numero/moeda/data/textarea) enquanto
// ModeloCamposPage ganhou select/multiselect/checkbox/radio/percentual/
// calculado, e nenhum botao do sistema abre o ModeloCamposPage -- o cliente
// nunca via os tipos novos.
//
// Fonte da verdade para os tipos aceitos: `campos.*.tipo` em
// ModeloController::validarCamposDoModelo (empresa) e no equivalente do
// ModeloAdminController (admin) -- ambos aceitam a mesma lista.
export type TipoCampoModelo =
    | 'texto' | 'numero' | 'moeda' | 'data' | 'textarea'
    | 'select' | 'multiselect' | 'checkbox' | 'radio' | 'percentual'
    | 'calculado' | 'assinatura';

export interface OpcaoTipoCampoModelo {
    value: TipoCampoModelo;
    label: string;
}

// Lista para o seletor "Tipo" no editor de campos. Nao inclui 'assinatura':
// esse tipo e detectado automaticamente a partir do nome da variavel
// ({{ASSINATURA_...}}/{{RUBRICA_...}}), nunca escolhido manualmente.
export const TIPOS_FIELD_MODELO: OpcaoTipoCampoModelo[] = [
    { value: 'texto', label: 'Texto' },
    { value: 'numero', label: 'Número' },
    { value: 'moeda', label: 'Moeda (R$)' },
    { value: 'percentual', label: 'Percentual (%)' },
    { value: 'data', label: 'Data' },
    { value: 'textarea', label: 'Texto Longo' },
    { value: 'select', label: 'Seleção única (Dropdown)' },
    { value: 'multiselect', label: 'Múltipla seleção' },
    { value: 'checkbox', label: 'Checkbox' },
    { value: 'radio', label: 'Botões de opção (Radio)' },
    { value: 'calculado', label: 'Campo calculado' },
];

// Tipos cuja definicao depende de uma lista de opcoes (mesma regra do
// backend, no `after()` de ModeloController::validarCamposDoModelo).
export const TIPOS_COM_OPCOES: TipoCampoModelo[] = ['select', 'multiselect', 'radio'];

export const precisaDeOpcoes = (tipo: TipoCampoModelo): boolean => TIPOS_COM_OPCOES.includes(tipo);
export const precisaDeFormula = (tipo: TipoCampoModelo): boolean => tipo === 'calculado';

interface CampoValidavel {
    label: string;
    tipo: TipoCampoModelo;
    opcoes?: string[] | null;
    formula?: string | null;
}

/**
 * Espelha a validacao `after()` do backend (ModeloController /
 * ModeloAdminController :: validarCamposDoModelo): select/multiselect/radio
 * exigem >= 2 opcoes preenchidas; calculado exige formula. Retorna a
 * mensagem do primeiro problema encontrado, ou null se tudo certo.
 */
export function validarOpcoesEFormula(campos: CampoValidavel[]): string | null {
    for (const campo of campos) {
        if (precisaDeOpcoes(campo.tipo)) {
            const opcoesValidas = (campo.opcoes || []).map(o => o.trim()).filter(Boolean);
            if (opcoesValidas.length < 2) {
                return `O campo "${campo.label}" precisa de pelo menos 2 opções`;
            }
        }
        if (precisaDeFormula(campo.tipo) && !campo.formula?.trim()) {
            return `O campo "${campo.label}" precisa de uma fórmula`;
        }
    }
    return null;
}

/**
 * Nomes de variavel dos demais campos avulsos -- dica de quais {variavel} a
 * formula de um campo calculado pode referenciar. Nao valida (o backend
 * recusa formula com referencia invalida na hora de gerar o documento), so
 * orienta quem esta montando o modelo.
 */
export function camposReferenciaveis<T extends { variavel: string }>(campos: T[], indexAtual: number): string[] {
    return campos
        .filter((c, i) => i !== indexAtual && c.variavel.trim() !== '')
        .map(c => c.variavel);
}

/**
 * Ao trocar o tipo de um campo, descarta configuracao que so fazia sentido
 * no tipo anterior -- evita salvar uma `formula` orfa num campo que virou
 * 'select', ou opcoes vazias/ausentes num campo que virou 'select' sem
 * nunca ter tido opcoes. Mesma regra usada nas duas telas.
 */
export function aplicarResetAoTrocarTipo<T extends { tipo: TipoCampoModelo; opcoes?: string[] | null; formula?: string | null }>(
    campo: T,
    novoTipo: TipoCampoModelo
): T {
    const atualizado: T = { ...campo, tipo: novoTipo };

    if (!precisaDeOpcoes(novoTipo)) {
        atualizado.opcoes = null;
    } else if (!atualizado.opcoes || atualizado.opcoes.length === 0) {
        atualizado.opcoes = ['', ''];
    }

    if (!precisaDeFormula(novoTipo)) {
        atualizado.formula = null;
    }

    return atualizado;
}
