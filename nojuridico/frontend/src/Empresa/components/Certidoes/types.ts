/**
 * Tipos compartilhados do módulo de Certidões v2 (titular estruturado).
 *
 * O contrato com o backend está em
 * `docs/superpowers/specs/2026-09-24-certidoes-v2-design.md` (seção "API").
 * Resumo do que interessa ao frontend:
 *
 * - `GET certidoes` — cada item traz `parte_id`, `titular: Titular | null`,
 *   `vencimento_estimado`.
 * - `GET certidoes/titulares` — `{ titulares: TitularOpcaoFiltro[], sem_titular: number }`.
 * - `POST certidoes/titulares` — cria/reaproveita uma parte a partir do titular
 *   lido pela IA. Body `{ nome, tipo, documento }` → `{ parte: Titular, criada: boolean }`.
 * - `POST/PUT certidoes` aceitam `parte_id`.
 * - Análise de IA (`certidoes/analisar-ia`, `certidoes/analisar-arquivo-ia`) devolve
 *   `titular: TitularExtraido`, `outros_envolvidos: string[]`, `categoria_sugerida`,
 *   `categoria_id`, `vencimento_estimado`.
 */

export type TipoPessoa = 'pf' | 'pj';

/** Uma Parte já cadastrada, servindo como titular de uma certidão. */
export interface Titular {
    id: number;
    nome: string;
    documento: string | null;
    tipo: TipoPessoa;
}

/** Item da lista de `GET certidoes/titulares` — titular + contagem de certidões. */
export interface TitularOpcaoFiltro extends Titular {
    total: number;
}

/**
 * Titular como a IA extraiu, antes de qualquer decisão do usuário — carrega o
 * `parte_id` já casado pelo `TitularResolver` (ou `null` se nada casou) e o
 * critério do casamento, só para exibição/depuração.
 */
export interface TitularExtraido {
    nome: string | null;
    tipo: TipoPessoa | null;
    documento: string | null;
    parte_id: number | null;
    criterio: 'cnpj' | 'raiz_cnpj' | 'cpf' | 'nome' | null;
    /** Documento tal como a IA leu do papel, antes do casamento com uma Parte
     * (pode divergir do `documento` acima, que passa a ser o da Parte casada) —
     * só para depuração/transparência, nunca usado para decidir nada aqui. */
    documento_lido?: string | null;
}

/**
 * `POST certidoes/analisar-arquivo-ia` também pode devolver `ja_cadastrada`
 * quando o mesmo documento (arquivo/conteúdo) já existe cadastrado — para
 * evitar duplicar ao salvar o lote (T3).
 */
export interface JaCadastrada {
    certidao_id: number;
    nome: string;
    data_emissao: string | null;
    titular_nome: string;
}

/**
 * O que o usuário escolheu para o titular de uma certidão, ainda em edição:
 * - `parte`: uma Parte já existente (tem id).
 * - `novo`: os dados para criar uma Parte nova (nome/tipo/documento lidos ou
 *   digitados). Quem chama decide se cria na hora (`POST certidoes/titulares`,
 *   caso do formulário) ou se posterga a criação para deduplicar (caso do
 *   lote — vários arquivos podem citar o mesmo titular).
 */
export type TitularSelecao =
    | { modo: 'parte'; parte: Titular }
    | { modo: 'novo'; nome: string; tipo: TipoPessoa; documento: string | null }
    | null;

/** Extrai o `parte_id` de uma seleção já resolvida (ignora o modo `novo`). */
export const parteIdDaSelecao = (selecao: TitularSelecao): number | null =>
    selecao?.modo === 'parte' ? selecao.parte.id : null;

/**
 * Converte o `titular` devolvido pela análise de IA (D3) numa `TitularSelecao`:
 * já casado com uma Parte (`parte_id` presente) ou uma criação pendente (nome
 * lido, sem casamento). Sem nome lido, não há titular — `null`.
 */
export const titularSelecaoDeExtracao = (t: TitularExtraido | null | undefined): TitularSelecao => {
    if (!t) return null;
    // Já casou com uma Parte (por CNPJ/raiz/CPF) — mostra a parte casada mesmo
    // que a IA não tenha conseguido ler um nome no papel (ex.: documento
    // manchado, nome só no cabeçalho em imagem de baixa qualidade). Sem isso
    // a linha aparecia como "sem titular" apesar do casamento ter funcionado.
    if (t.parte_id) {
        return { modo: 'parte', parte: { id: t.parte_id, nome: t.nome || 'Titular já cadastrado', documento: t.documento ?? null, tipo: t.tipo || 'pj' } };
    }
    if (!t.nome) return null;
    return { modo: 'novo', nome: t.nome, tipo: t.tipo || 'pj', documento: t.documento ?? null };
};

/** Só dígitos — usado para comparar/deduplicar documentos. */
export const somenteDigitos = (valor: string | null | undefined): string =>
    (valor || '').replace(/\D/g, '');

/** Formata CPF/CNPJ (ou a raiz de 8 dígitos) para exibição; sem documento, mostra "—". */
export const formatarDocumento = (documento: string | null | undefined): string => {
    const digitos = somenteDigitos(documento);
    if (digitos.length === 11) {
        return `${digitos.slice(0, 3)}.${digitos.slice(3, 6)}.${digitos.slice(6, 9)}-${digitos.slice(9)}`;
    }
    if (digitos.length === 14) {
        return `${digitos.slice(0, 2)}.${digitos.slice(2, 5)}.${digitos.slice(5, 8)}/${digitos.slice(8, 12)}-${digitos.slice(12)}`;
    }
    if (digitos.length === 8) {
        return `${digitos.slice(0, 2)}.${digitos.slice(2, 5)}.${digitos.slice(5, 8)} (raiz)`;
    }
    return documento?.trim() ? documento : '—';
};

/** Chave estável para deduplicar criações de parte pendentes num mesmo lote. */
export const chaveDeduplicacaoTitular = (nome: string, documento: string | null): string => {
    const digitos = somenteDigitos(documento);
    if (digitos) return `doc:${digitos}`;
    return `nome:${nome.trim().toUpperCase()}`;
};

// ── Cadastro em lote (D7) ──

export type Gravidade = 'leve' | 'medio' | 'grave';

export const GRAVIDADE_LABELS: Record<Gravidade, string> = {
    leve: 'Leve',
    medio: 'Média',
    grave: 'Grave',
};

/** Selo de gravidade de um apontamento — mesmo tom em qualquer tela (lote, dossiê). */
export const GRAVIDADE_TONE: Record<Gravidade, string> = {
    grave: 'border-destructive/30 bg-destructive/10 text-destructive',
    medio: 'border-warning/30 bg-warning/10 text-warning',
    leve: 'border-info/30 bg-info/10 text-info',
};

export interface ApontamentoLoteLocal {
    tempId: string;
    nome: string;
    descricao_apontamento: string;
    gravidade: Gravidade;
}

export type StatusAnaliseLote = 'pendente' | 'analisando' | 'ok' | 'erro';
export type StatusSalvarLote = 'pendente' | 'salvando' | 'concluido' | 'erro';

/** Um arquivo do lote, do upload até salvar — campos + estado de análise/salvamento. */
export interface BatchItem {
    id: string;
    file: File;
    /** `URL.createObjectURL(file)` — local, sem upload; revogado ao desmontar/remover. */
    previewUrl: string;
    nome: string;
    /** Id do tipo no catálogo (`certidoes/tipos`) — fonte de verdade a partir da v3. */
    tipoId: number | null;
    /** Nome do tipo, só para exibição (sincronizado com `tipoId`). */
    categoriaNome: string;
    orgaoEmissor: string;
    /** Texto lido do documento (raw) — só para exibição/auditoria, nunca editado aqui. */
    nomeEnvolvidosLido: string;
    outrosEnvolvidos: string[];
    dataEmissao: string;
    dataVencimento: string;
    vencimentoEstimado: boolean;
    /** C2 — resultado da certidão; a IA extrai, o usuário confirma. */
    resultado: Resultado;
    /** C3 — presente quando esta certidão vai substituir a vigente do mesmo titular+tipo. */
    substituira: { certidao_id: number; data_emissao: string } | null;
    /** Presente quando a IA identificou que este mesmo documento já está cadastrado
     * (evita duplicar ao salvar o lote). `null` com backend antigo (campo ausente). */
    jaCadastrada: JaCadastrada | null;
    /** Só relevante quando `jaCadastrada` não é nulo — desmarcado por padrão,
     * então a linha não entra em "para salvar" nem em "substituem vigentes"
     * até o usuário confirmar que quer salvar mesmo assim. */
    incluirMesmoAssim: boolean;
    possuiApontamentos: boolean;
    apontamentos: ApontamentoLoteLocal[];
    titular: TitularSelecao;
    titularCriterio: TitularExtraido['criterio'];
    statusAnalise: StatusAnaliseLote;
    erroAnalise?: string;
    statusSalvar: StatusSalvarLote;
    erroSalvar?: string;
}

/** "Precisa de atenção" (D7): sem titular, sem data de emissão ou sem tipo. */
export const itemPrecisaAtencao = (item: BatchItem): boolean =>
    !item.titular || !item.dataEmissao || !item.tipoId;

/** Chave para detectar "duplicada no lote" (T3): mesmo titular + mesmo tipo. */
export const chaveDuplicidadeLote = (item: BatchItem): string | null => {
    if (!item.titular || !item.tipoId) return null;
    const doc = item.titular.modo === 'parte' ? item.titular.parte.documento : item.titular.documento;
    const nome = item.titular.modo === 'parte' ? item.titular.parte.nome : item.titular.nome;
    const titularChave = somenteDigitos(doc) || `nome:${nome.trim().toUpperCase()}`;
    return `${titularChave}::${item.tipoId}`;
};

/** Um item entra em "para salvar" a menos que já esteja cadastrado E o
 * usuário não tenha marcado "incluir mesmo assim" (T3 — evita duplicar). */
export const itemEntraNoSalvar = (item: BatchItem): boolean => !(item.jaCadastrada && !item.incluirMesmoAssim);

// ────────────────────────────────────────────────────────────────────────
// Certidões v3 — catálogo de tipos, resultado, situação/regularidade,
// painel, matriz e dossiê (docs/superpowers/specs/2026-09-25-certidoes-v3-dossie-design.md).
// ────────────────────────────────────────────────────────────────────────

/** C1 — esfera do tipo de certidão. */
export type Esfera = 'federal' | 'estadual' | 'municipal' | 'trabalhista' | 'judicial' | 'cadastral' | 'outra';

export const ESFERAS: Esfera[] = ['federal', 'estadual', 'municipal', 'trabalhista', 'judicial', 'cadastral', 'outra'];

export const ESFERA_LABELS: Record<Esfera, string> = {
    federal: 'Federal',
    estadual: 'Estadual',
    municipal: 'Municipal',
    trabalhista: 'Trabalhista',
    judicial: 'Judicial',
    cadastral: 'Cadastral',
    outra: 'Outra',
};

/** C1 — catálogo de tipos de certidão (era "categoria"). */
export interface TipoCertidao {
    id: number;
    nome: string;
    esfera: Esfera;
    exigida: boolean;
    validade_padrao_dias: number | null;
    /** Janela de "vencendo" do tipo, em dias; null = padrão do sistema (15). */
    aviso_vencimento_dias?: number | null;
    ordem: number;
    palavras_chave: string[];
    descricao: string | null;
    ativa?: boolean;
    certidoes_count?: number;
}

/** C2 — resultado da certidão. */
export type Resultado = 'negativa' | 'positiva' | 'positiva_efeito_negativa' | 'indeterminado';

export const RESULTADO_LABELS: Record<Resultado, string> = {
    negativa: 'Negativa',
    positiva: 'Positiva',
    positiva_efeito_negativa: 'Positiva c/ efeito de negativa',
    indeterminado: 'Indeterminado',
};

/** Regra do escritório (C4): conta como regular mesmo tendo apontamento. */
export const resultadoConfereIrregularidade = (r: Resultado | null | undefined): boolean => r === 'positiva';

/**
 * Esferas cujos tipos são cadastrais (Comprovante de Inscrição CNPJ,
 * Certidão Simplificada/Específica da Junta) — não têm resultado
 * negativa/positiva, então "Indeterminado" nunca se aplica a elas.
 */
export const esferaSemResultado = (esfera: Esfera | null | undefined): boolean => esfera === 'cadastral';

/**
 * Como exibir o resultado de uma certidão em qualquer tela (dossiê, tabela do
 * lote, lista, formulário): tipos cadastrais (ou resultado nulo) não têm
 * negativa/positiva — "Não se aplica", discreto. Só um tipo NÃO cadastral sem
 * resultado informado é de fato "Indeterminado" — aí vira alerta leve ("A
 * confirmar"), porque alguém ainda precisa conferir a certidão.
 */
export const resultadoParaExibicao = (
    resultado: Resultado | null | undefined,
    esfera: Esfera | null | undefined
): { texto: string; variante: 'valor' | 'nao_se_aplica' | 'a_confirmar' } => {
    if (esferaSemResultado(esfera) || resultado == null) {
        return { texto: 'Não se aplica', variante: 'nao_se_aplica' };
    }
    if (resultado === 'indeterminado') {
        return { texto: 'A confirmar', variante: 'a_confirmar' };
    }
    return { texto: RESULTADO_LABELS[resultado], variante: 'valor' };
};

/**
 * Rótulo curto e legível para o cabeçalho de coluna da matriz (T1) — mapa por
 * palavra-chave do nome do tipo (independe de cadastro em cada empresa),
 * com fallback para as duas primeiras palavras do nome completo. O nome
 * completo continua disponível no tooltip da coluna.
 */
interface RegraAbreviacao {
    chaves: string[];
    rotulo: string;
}

const REGRAS_ABREVIACAO_TIPO: RegraAbreviacao[] = [
    { chaves: ['simplificada'], rotulo: 'Simplificada' },
    { chaves: ['específica', 'especifica'], rotulo: 'Específica' },
    { chaves: ['comprovante de inscrição', 'comprovante cnpj', 'inscrição cnpj'], rotulo: 'Comprovante CNPJ' },
    { chaves: ['dívida ativa', 'divida ativa'], rotulo: 'Dívida Ativa' },
    { chaves: ['fgts', 'crf', 'fundo de garantia'], rotulo: 'FGTS' },
    { chaves: ['cndt', 'débitos trabalhistas', 'debitos trabalhistas'], rotulo: 'CNDT' },
    { chaves: ['criminal', 'criminais'], rotulo: 'Criminal' },
    { chaves: ['saj'], rotulo: 'Cível 1º SAJ' },
    { chaves: ['eproc'], rotulo: 'Cível 1º eproc' },
    { chaves: ['2º grau', '2ª instância', 'segundo grau', 'segunda instância'], rotulo: 'Cível 2º' },
    { chaves: ['trf', 'justiça federal', 'justica federal', 'distribuição federal', 'distribuicao federal'], rotulo: 'Federal TRF' },
    { chaves: ['falência', 'falencia', 'recuperação judicial', 'recuperacao judicial', 'recuperações', 'recuperacoes'], rotulo: 'Falência' },
    { chaves: ['protesto'], rotulo: 'Protestos' },
    // "imobiliário" antes de "mobiliário": o segundo é substring do primeiro.
    { chaves: ['imobiliário', 'imobiliario', 'iptu'], rotulo: 'Municipal Imob.' },
    { chaves: ['mobiliário', 'mobiliario'], rotulo: 'Municipal Mob.' },
    { chaves: ['pgfn', 'receita federal', 'tributos federais'], rotulo: 'CND Federal' },
    { chaves: ['estadual'], rotulo: 'CND Estadual' },
    { chaves: ['cível', 'civel'], rotulo: 'Cível 1º' },
];

export const abreviarTipoCertidao = (nome: string): string => {
    const alvo = nome.toLowerCase();
    const regra = REGRAS_ABREVIACAO_TIPO.find(r => r.chaves.some(chave => alvo.includes(chave)));
    if (regra) return regra.rotulo;

    const palavras = nome.split(/\s+/).filter(Boolean);
    const curto = palavras.slice(0, 2).join(' ');
    return curto.length > 22 ? `${curto.slice(0, 20)}…` : curto;
};

/** C4 — situação calculada de uma certidão vigente (ou "faltando" p/ tipo exigido sem vigente). */
export type Situacao = 'valida' | 'vencendo' | 'vencida' | 'faltando';

export const SITUACAO_LABELS: Record<Situacao, string> = {
    valida: 'Válida',
    vencendo: 'Vencendo',
    vencida: 'Vencida',
    faltando: 'Não apresentada',
};

/** Classes de cor (token-backed) por situação — sempre acompanhadas de texto/ícone, nunca só cor. */
export const SITUACAO_TONE: Record<Situacao, string> = {
    valida: 'border-success/30 bg-success/10 text-success',
    vencendo: 'border-warning/30 bg-warning/10 text-warning',
    vencida: 'border-destructive/30 bg-destructive/10 text-destructive',
    faltando: 'border-border bg-muted text-muted-foreground',
};

/** C4 — regularidade calculada da empresa (só tipos exigidos contam). */
export type Regularidade = 'regular' | 'atencao' | 'irregular';

export const REGULARIDADE_LABELS: Record<Regularidade, string> = {
    regular: 'Regular',
    atencao: 'Atenção',
    irregular: 'Irregular',
};

export const REGULARIDADE_TONE: Record<Regularidade, string> = {
    regular: 'border-success/30 bg-success/10 text-success',
    atencao: 'border-warning/30 bg-warning/10 text-warning',
    irregular: 'border-destructive/30 bg-destructive/10 text-destructive',
};

/** Uma certidão dentro do dossiê/checklist de uma empresa. */
export interface CertidaoDossie {
    id: number;
    nome: string;
    orgao_emissor: string | null;
    data_emissao: string | null;
    data_vencimento: string | null;
    vencimento_estimado: boolean;
    resultado: Resultado;
    situacao: Situacao;
    anexo: string | null;
    apontamentos?: { id: number; nome: string; descricao_apontamento: string | null }[];
}

/** Uma linha do checklist do dossiê: um tipo, com ou sem certidão vigente. */
export interface ItemDossie {
    tipo: TipoCertidao;
    situacao: Situacao;
    certidao: CertidaoDossie | null;
    historico: CertidaoDossie[];
}

export interface EsferaDossie {
    esfera: Esfera;
    itens: ItemDossie[];
}

export interface PendenciaDossie {
    certidao_id: number;
    resultado?: Resultado | null;
    orgao_emissor?: string | null;
    data_emissao?: string | null;
    tipo: { id: number; nome: string; esfera: Esfera; ordem: number };
    apontamentos: { id: number; nome: string; descricao_apontamento: string | null; gravidade: Gravidade }[];
}

/** `GET certidoes/dossie/{parteId}`. */
export interface DossieResponse {
    parte: Titular;
    regularidade: Regularidade;
    percentual: number;
    exigidas_total: number;
    exigidas_em_dia: number;
    vencendo?: number;
    vencidas?: number;
    faltando?: number;
    positivas?: number;
    esferas: EsferaDossie[];
    pendencias: PendenciaDossie[];
}

/** Ordem de leitura das esferas no dossiê e no relatório: do que mais pesa
 * na regularidade (federal/trabalhista) ao meramente cadastral. */
export const ORDEM_ESFERAS: Esfera[] = ['federal', 'trabalhista', 'estadual', 'municipal', 'judicial', 'cadastral', 'outra'];

/** 'YYYY-MM-DD' -> 'DD/MM/AAAA' sem passar por Date (evita o dia a menos do fuso). */
export const fmtDataIso = (iso: string | null | undefined): string | null => {
    if (!iso) return null;
    const [a, m, d] = iso.slice(0, 10).split('-');
    return d && m && a ? `${d}/${m}/${a}` : iso;
};

/** Dias corridos de hoje até a data ISO (negativo = já passou). */
export const diasAteIso = (iso: string): number => {
    const [a, m, d] = iso.slice(0, 10).split('-').map(Number);
    const hoje = new Date();
    return Math.round((Date.UTC(a, m - 1, d) - Date.UTC(hoje.getFullYear(), hoje.getMonth(), hoje.getDate())) / 86_400_000);
};

/** Uma linha do painel: uma empresa/titular com seus indicadores agregados. */
export interface EmpresaPainel {
    parte: Titular;
    regularidade: Regularidade;
    exigidas_total: number;
    exigidas_em_dia: number;
    vencendo: number;
    vencidas: number;
    faltando: number;
    positivas: number;
    proximo_vencimento: string | null;
    proximo_vencimento_vencendo?: boolean;
}

/** `GET certidoes/painel`. */
export interface PainelResponse {
    indicadores: {
        empresas_regulares: number;
        empresas_atencao: number;
        empresas_irregulares: number;
        vencendo: number;
        vencidas: number;
        faltando: number;
        positivas: number;
    };
    empresas: EmpresaPainel[];
    sem_titular: number;
    tipos_exigidos: { id: number; nome: string; esfera: Esfera; ordem: number }[];
}

/** Uma célula da matriz empresas × tipos. */
export interface CelulaMatriz {
    situacao: Situacao;
    certidao_id: number | null;
    data_vencimento: string | null;
    dias: number | null;
    resultado: Resultado | null;
}

export interface LinhaMatriz {
    parte: Titular;
    celulas: Record<number, CelulaMatriz>;
}

/** `GET certidoes/matriz`. */
export interface MatrizResponse {
    tipos: { id: number; nome: string; esfera: Esfera; ordem: number }[];
    linhas: LinhaMatriz[];
}

/** Ordena empresas por gravidade — irregulares primeiro, depois atenção, depois regulares;
 * dentro do mesmo grupo, mais pendências (vencidas+faltando+positivas) primeiro. */
export const ordenarPorGravidade = (empresas: EmpresaPainel[]): EmpresaPainel[] => {
    const peso: Record<Regularidade, number> = { irregular: 0, atencao: 1, regular: 2 };
    return [...empresas].sort((a, b) => {
        if (peso[a.regularidade] !== peso[b.regularidade]) return peso[a.regularidade] - peso[b.regularidade];
        const graveA = a.vencidas + a.faltando + a.positivas;
        const graveB = b.vencidas + b.faltando + b.positivas;
        return graveB - graveA;
    });
};
