/**
 * Cliente tipado do Módulo Societário (fatia A).
 *
 * As páginas de Empresa costumam montar `fetch(`${API_URL}...`)` na mão, com o
 * header `X-Empresa-Id` repetido em cada chamada. Aqui isso mora num lugar só:
 * o módulo tem 20+ rotas e três telas que falam com as mesmas, e o formato das
 * respostas (`soma_percentual`, `quadro_fecha`, `codigo` do 422) é contrato do
 * backend — vale ter tipos.
 *
 * Erros: toda função rejeita com `ErroApi`, que carrega `status`, `codigo`
 * (`autoparticipacao`, `socio_ja_vigente`, `registro_de_ato`…), os `errors` de
 * validação e o corpo inteiro em `dados`. A tela mostra `erro.message` — a
 * mensagem que o backend mandou — em vez de inventar texto próprio; quando o
 * 422 traz um número que a frase não repete (a `soma` do `quadro_nao_fecha`, por
 * exemplo), `detalharErro()` acrescenta o dado ao fim.
 */

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const BASE = `${API_URL}/empresa/societario`;

// ------------------------------------------------------------------ tipos

export type TipoSocietario = 'ltda' | 'sa' | 'eireli' | 'slu' | 'simples' | 'outro';
export type StatusSociedade = 'ativa' | 'inativa';
export type StatusRegistro = 'vigente' | 'encerrada';
export type Cargo =
    | 'administrador'
    | 'diretor'
    | 'diretor_presidente'
    | 'conselheiro'
    | 'presidente_conselho'
    | 'procurador'
    | 'outro';
export type FormaRepresentacao = 'isolada' | 'conjunta' | 'conjunta_com_procurador' | 'outra';

export interface ParteResumo {
    id: number;
    tipo: 'pf' | 'pj';
    documento: string | null;
    nome: string | null;
    razao_social: string | null;
    nome_fantasia: string | null;
}

/** A Parte completa como o módulo de Partes devolve (usada na busca do formulário). */
export interface ParteDaEmpresa {
    id: number;
    tipo: 'pf' | 'pj';
    documento: string | null;
    razao_social: string | null;
    nome_fantasia: string | null;
    email?: string | null;
    cidade?: string | null;
    uf?: string | null;
}

export interface AtoResumo {
    id: number;
    numero: string;
    tipo_ato: string;
    titulo: string;
    status: string;
    data: string | null;
}

export interface AtoDaVisaoGeral extends AtoResumo {
    sociedade_id: number;
    sociedade_nome: string | null;
}

export interface VersaoResumo {
    id: number;
    numero: number;
    rotulo: string;
    situacao: 'vigente' | 'historica';
    vigente_desde: string | null;
    ato: AtoResumo | null;
}

/** Linha da tabela §5 (listagem e visão geral). */
export interface SociedadeLinha {
    id: number;
    parte_id: number;
    razao_social: string | null;
    nome_fantasia: string | null;
    documento: string | null;
    tipo_societario: TipoSocietario;
    status: StatusSociedade;
    capital_social: string | null;
    qtd_socios: number;
    qtd_administradores: number;
    ultimo_ato: AtoResumo | null;
    /** Sempre 0 na fatia A — obrigações e regras são da fatia B. */
    pendencias: number;
}

export interface Sociedade {
    id: number;
    empresa_id: number;
    parte_id: number;
    nire: string | null;
    tipo_societario: TipoSocietario;
    natureza_juridica: string | null;
    data_constituicao: string | null;
    orgao_registro: string | null;
    objeto_social: string | null;
    capital_social: string | null;
    capital_integralizado: string | null;
    capital_a_integralizar: number | string | null;
    quantidade_quotas: number | null;
    valor_nominal: string | null;
    exercicio_inicio: string;
    exercicio_fim: string;
    status: StatusSociedade;
    observacoes: string | null;
    parte?: ParteDaEmpresa & Record<string, unknown>;
}

export interface Participacao {
    id: number;
    sociedade_id?: number;
    parte: ParteResumo | null;
    percentual: string;
    quantidade_quotas: number | null;
    valor_participacao: string | null;
    data_inicio: string | null;
    data_fim?: string | null;
    status?: StatusRegistro;
    ato_origem_id: number | null;
    ato_encerramento_id?: number | null;
    observacoes?: string | null;
}

export interface Administracao {
    id: number;
    sociedade_id?: number;
    parte: ParteResumo | null;
    cargo: Cargo;
    cargo_rotulo: string;
    cargo_descricao: string | null;
    data_nomeacao: string | null;
    data_inicio: string | null;
    data_fim: string | null;
    mandato_indeterminado: boolean;
    forma_representacao: FormaRepresentacao | null;
    poderes?: string | null;
    restricoes?: string | null;
    status?: StatusRegistro;
    ato_nomeacao_id: number | null;
    ato_destituicao_id?: number | null;
}

export interface Ficha {
    sociedade: Sociedade;
    socios: Participacao[];
    administradores: Administracao[];
    ultimo_ato: AtoResumo | null;
    versao_vigente: VersaoResumo | null;
    /** Na ficha vem como número; nas rotas de quadro vem como string de 4 casas. */
    soma_percentual: number;
    quadro_fecha: boolean;
}

export interface VisaoGeral {
    indicadores: {
        sociedades: number;
        socios: number;
        administradores: number;
        atos_em_andamento: number;
        /**
         * Os dois indicadores de obrigações e o bloco "Próximas obrigações"
         * são **opcionais de propósito**: eles entram no `GET visao-geral` numa
         * tarefa própria da fatia B, e a tela não pode quebrar enquanto o
         * backend ainda não os manda. Ausentes, os cards mostram "—" e o bloco
         * não renderiza. Ver `ObrigacaoDaVisaoGeral`.
         */
        obrigacoes_pendentes?: number;
        pendencias_criticas?: number;
    };
    sociedades: SociedadeLinha[];
    ultimos_atos: AtoDaVisaoGeral[];
    proximas_obrigacoes?: ObrigacaoDaVisaoGeral[];
}

/**
 * A linha do bloco "Próximas obrigações". Declarada como um subconjunto
 * mínimo do `resumo` (e não como `ObrigacaoResumo` inteiro) porque quem a
 * produz é outra tarefa: exigir o resumo completo faria a tela quebrar caso o
 * backend mande uma projeção mais enxuta.
 */
export interface ObrigacaoDaVisaoGeral {
    id: number;
    sociedade_id?: number;
    sociedade?: { id: number; razao_social: string | null } | null;
    titulo: string;
    tipo?: TipoObrigacao;
    data_limite: string | null;
    status?: StatusObrigacao;
    criticidade?: Criticidade | null;
    responsavel?: UsuarioResumo | null;
}

export interface Paginado<T> {
    current_page: number;
    data: T[];
    last_page: number;
    per_page: number;
    total: number;
}

export interface ResumoDoQuadro {
    /** String de 4 casas ("100.0000") nestas rotas. */
    soma_percentual: string;
    quadro_fecha: boolean;
}

export interface ListaDeParticipacoes extends ResumoDoQuadro {
    participacoes: Participacao[];
}

export interface ListaDeAdministracoes extends ResumoDoQuadro {
    administracoes: Administracao[];
}

export interface Posicao extends ResumoDoQuadro {
    data: string;
    participacoes: Participacao[];
    administracoes: Administracao[];
}

// ------------------------------------------------------------- infra HTTP

/**
 * Erro de qualquer rota do módulo. `codigo` é o campo que o backend manda no
 * corpo do 422/403 (`autoparticipacao`, `socio_ja_vigente`, `registro_de_ato`,
 * `registro_encerrado`, `campo_imutavel`, `possui_atos`, `cnpj_ja_cadastrado`,
 * `razao_social_obrigatoria`, `sem_permissao`…).
 */
export class ErroApi extends Error {
    status: number;
    codigo?: string;
    errors?: Record<string, string[]>;
    /**
     * O corpo inteiro da resposta de erro. Vários 422 do módulo carregam dados
     * que a `message` não repete — `soma` em `quadro_nao_fecha`,
     * `versao_vigente` em `versao_base_desatualizada`,
     * `vigente_desde`/`versao_numero` em `data_registro_retroativa`. Guardar só
     * `message`/`codigo` jogaria esse número fora. Ver `detalharErro()`.
     */
    dados?: Record<string, unknown>;

    constructor(
        message: string,
        status: number,
        codigo?: string,
        errors?: Record<string, string[]>,
        dados?: Record<string, unknown>
    ) {
        super(message);
        this.name = 'ErroApi';
        this.status = status;
        this.codigo = codigo;
        this.errors = errors;
        this.dados = dados;
    }
}

/**
 * A empresa ativa da sessão. Exportada porque toda página do módulo precisa
 * dela para o `useHabilidade` — antes cada tela redeclarava um `empresaId()`
 * idêntico. Se a casa migrar para o contexto (`useEmpresaAuth`), muda aqui.
 */
export const empresaAtivaId = (): number | null => {
    try {
        const bruto = sessionStorage.getItem('empresa_ativa');
        if (!bruto) return null;
        const empresa = JSON.parse(bruto);
        return empresa?.id ?? null;
    } catch {
        return null;
    }
};

/**
 * Exportado para telas que buscam o arquivo por fora do `pedir()` (visualização
 * rápida, download) e precisam dos mesmos cabeçalhos de autenticação.
 */
export const cabecalhos = (): Record<string, string> => {
    const cabecalho: Record<string, string> = {
        Authorization: `Bearer ${localStorage.getItem('empresa_token') || ''}`,
        'Content-Type': 'application/json',
        Accept: 'application/json',
    };
    const empresaId = empresaAtivaId();
    if (empresaId) cabecalho['X-Empresa-Id'] = String(empresaId);
    return cabecalho;
};

/**
 * A primeira mensagem útil do corpo: `message` do backend ou, num 422 de
 * validação de campo, o primeiro erro de campo (que é mais específico do que o
 * "The given data was invalid" genérico do Laravel).
 */
const mensagemDoCorpo = (corpo: Record<string, unknown> | null, resposta: Response): string => {
    const errors = corpo?.errors as Record<string, string[]> | undefined;
    if (errors) {
        const primeiro = Object.values(errors).flat()[0];
        if (primeiro) return primeiro;
    }
    if (typeof corpo?.message === 'string' && corpo.message) return corpo.message;
    return `Erro ${resposta.status} ao falar com o servidor.`;
};

async function pedir<T>(caminho: string, init?: RequestInit): Promise<T> {
    let resposta: Response;
    try {
        resposta = await fetch(`${BASE}${caminho}`, { ...init, headers: cabecalhos() });
    } catch {
        throw new ErroApi('Erro de conexão com o servidor.', 0);
    }

    const texto = await resposta.text();
    let corpo: Record<string, unknown> | null = null;
    try {
        corpo = texto ? JSON.parse(texto) : null;
    } catch {
        corpo = null;
    }

    if (!resposta.ok) {
        throw new ErroApi(
            mensagemDoCorpo(corpo, resposta),
            resposta.status,
            typeof corpo?.codigo === 'string' ? corpo.codigo : undefined,
            corpo?.errors as Record<string, string[]> | undefined,
            corpo ?? undefined
        );
    }

    return (corpo ?? {}) as T;
}

const queryString = (params: Record<string, string | number | boolean | undefined | null>): string => {
    const busca = new URLSearchParams();
    Object.entries(params).forEach(([chave, valor]) => {
        if (valor === undefined || valor === null || valor === '') return;
        busca.append(chave, String(valor));
    });
    const texto = busca.toString();
    return texto ? `?${texto}` : '';
};

// ------------------------------------------------------------- sociedades

export const getVisaoGeral = () => pedir<VisaoGeral>('/visao-geral');

export interface FiltrosSociedades {
    busca?: string;
    status?: StatusSociedade | '';
    page?: number;
    per_page?: number;
}

export const listarSociedades = (filtros: FiltrosSociedades = {}) =>
    pedir<Paginado<SociedadeLinha>>(`/sociedades${queryString({ ...filtros })}`);

/** Campos aceitos no cadastro: os da sociedade + os da Parte (quando ela nasce junto). */
export interface NovaSociedade {
    documento: string;
    razao_social?: string;
    nome_fantasia?: string;
    email?: string;
    telefone?: string;
    representante_legal_nome?: string;
    cep?: string;
    logradouro?: string;
    numero?: string;
    complemento?: string;
    bairro?: string;
    cidade?: string;
    uf?: string;
    tipo_societario: TipoSocietario;
    nire?: string;
    natureza_juridica?: string;
    data_constituicao?: string;
    orgao_registro?: string;
    objeto_social?: string;
    capital_social?: number;
    capital_integralizado?: number;
    quantidade_quotas?: number;
    valor_nominal?: number;
    exercicio_inicio?: string;
    exercicio_fim?: string;
    status?: StatusSociedade;
    observacoes?: string;
}

export interface RespostaCriacao {
    message: string;
    sociedade: Sociedade;
    /** true quando a Parte PJ foi criada junto — a tela sugere completar o cadastro dela. */
    parte_criada: boolean;
}

export const criarSociedade = (dados: NovaSociedade) =>
    pedir<RespostaCriacao>('/sociedades', { method: 'POST', body: JSON.stringify(dados) });

export const getSociedade = (id: number) => pedir<{ sociedade: Sociedade }>(`/sociedades/${id}`);

/** PUT parcial: só as chaves enviadas são aplicadas. `documento`/`parte_id` são proibidos. */
export const atualizarSociedade = (id: number, dados: Partial<Omit<NovaSociedade, 'documento'>>) =>
    pedir<{ message: string; sociedade: Sociedade }>(`/sociedades/${id}`, {
        method: 'PUT',
        body: JSON.stringify(dados),
    });

export const excluirSociedade = (id: number) =>
    pedir<{ message: string }>(`/sociedades/${id}`, { method: 'DELETE' });

export const getFicha = (id: number) => pedir<Ficha>(`/sociedades/${id}/ficha`);

// ------------------------------------------------------------ participações

export const listarParticipacoes = (sociedadeId: number, historico = false) =>
    pedir<ListaDeParticipacoes>(
        `/sociedades/${sociedadeId}/participacoes${queryString({ historico: historico ? 1 : undefined })}`
    );

export interface NovaParticipacao {
    socio_parte_id: number;
    percentual: number;
    quantidade_quotas?: number | null;
    valor_participacao?: number | null;
    data_inicio: string;
    observacoes?: string | null;
}

export const criarParticipacao = (sociedadeId: number, dados: NovaParticipacao) =>
    pedir<ResumoDoQuadro & { message: string; participacao: Participacao }>(
        `/sociedades/${sociedadeId}/participacoes`,
        { method: 'POST', body: JSON.stringify(dados) }
    );

export const atualizarParticipacao = (id: number, dados: Partial<Omit<NovaParticipacao, 'data_inicio'>>) =>
    pedir<ResumoDoQuadro & { message: string; participacao: Participacao }>(`/participacoes/${id}`, {
        method: 'PUT',
        body: JSON.stringify(dados),
    });

export const excluirParticipacao = (id: number) =>
    pedir<ResumoDoQuadro & { message: string }>(`/participacoes/${id}`, { method: 'DELETE' });

export const encerrarParticipacao = (id: number, dataFim: string) =>
    pedir<ResumoDoQuadro & { message: string; participacao: Participacao }>(`/participacoes/${id}/encerrar`, {
        method: 'POST',
        body: JSON.stringify({ data_fim: dataFim }),
    });

// ----------------------------------------------------------- administrações

export const listarAdministracoes = (sociedadeId: number, historico = false) =>
    pedir<ListaDeAdministracoes>(
        `/sociedades/${sociedadeId}/administracoes${queryString({ historico: historico ? 1 : undefined })}`
    );

export interface NovaAdministracao {
    pessoa_parte_id: number;
    cargo: Cargo;
    cargo_descricao?: string | null;
    data_nomeacao?: string | null;
    data_inicio: string;
    data_fim?: string | null;
    mandato_indeterminado?: boolean;
    forma_representacao?: FormaRepresentacao | null;
    poderes?: string | null;
    restricoes?: string | null;
}

export const criarAdministracao = (sociedadeId: number, dados: NovaAdministracao) =>
    pedir<ResumoDoQuadro & { message: string; administracao: Administracao }>(
        `/sociedades/${sociedadeId}/administracoes`,
        { method: 'POST', body: JSON.stringify(dados) }
    );

export const atualizarAdministracao = (id: number, dados: Partial<Omit<NovaAdministracao, 'data_inicio'>>) =>
    pedir<ResumoDoQuadro & { message: string; administracao: Administracao }>(`/administracoes/${id}`, {
        method: 'PUT',
        body: JSON.stringify(dados),
    });

export const excluirAdministracao = (id: number) =>
    pedir<ResumoDoQuadro & { message: string }>(`/administracoes/${id}`, { method: 'DELETE' });

export const encerrarAdministracao = (id: number, dataFim: string) =>
    pedir<ResumoDoQuadro & { message: string; administracao: Administracao }>(`/administracoes/${id}/encerrar`, {
        method: 'POST',
        body: JSON.stringify({ data_fim: dataFim }),
    });

export const getPosicao = (sociedadeId: number, data?: string) =>
    pedir<Posicao>(`/sociedades/${sociedadeId}/posicao${queryString({ data })}`);

// ------------------------------------------------------------------ partes

/**
 * Busca no cadastro de Partes da empresa — a base de pessoas do societário
 * (decisão 2 da spec: "Pessoas = Partes"). É a rota antiga do módulo de
 * Partes, cujo parâmetro de busca chama-se `search` (não `busca`), e devolve
 * um array simples, sem paginação.
 */
export async function buscarPartes(termo: string, tipo?: 'pf' | 'pj'): Promise<ParteDaEmpresa[]> {
    const empresaId = empresaAtivaId();
    const url = `${API_URL}/empresa/partes${queryString({ search: termo, tipo, empresa_id: empresaId })}`;

    let resposta: Response;
    try {
        resposta = await fetch(url, { headers: cabecalhos() });
    } catch {
        throw new ErroApi('Erro de conexão com o servidor.', 0);
    }

    if (!resposta.ok) {
        throw new ErroApi('Não foi possível buscar as partes.', resposta.status);
    }

    const dados = await resposta.json();
    return Array.isArray(dados) ? dados : (dados?.data ?? []);
}

// -------------------------------------------------------------------- atos

export type StatusAto =
    | 'rascunho'
    | 'em_preparacao'
    | 'em_revisao'
    | 'aguardando_assinatura'
    | 'assinado'
    | 'aguardando_registro'
    | 'registrado'
    | 'concluido'
    | 'cancelado';

export type PapelDocumento = 'minuta' | 'assinado' | 'registrado' | 'anexo';

/** O resumo do ato — o mesmo objeto na listagem, no POST/PUT e dentro do detalhe. */
export interface Ato {
    id: number;
    sociedade_id: number;
    numero: string;
    ordem: number;
    tipo_ato: string;
    titulo: string;
    descricao: string | null;
    status: StatusAto;
    data_assinatura: string | null;
    data_registro: string | null;
    orgao_registro: string | null;
    protocolo: string | null;
    versao_base_id: number | null;
    versao_resultante_id: number | null;
    criado_por: number | null;
    criado_por_nome: string | null;
    criado_em: string | null;
    validado_por: number | null;
    validado_em: string | null;
    cancelado_em: string | null;
    cancelado_por: number | null;
    motivo_cancelamento: string | null;
    documentos_por_papel: Record<PapelDocumento, number>;
}

export interface UsuarioResumo {
    id: number;
    nome: string;
}

/** O ato do `GET atos/{id}`: o resumo + o que a tela pode oferecer agora. */
export interface AtoCompleto extends Ato {
    criador: UsuarioResumo | null;
    validador: UsuarioResumo | null;
    cancelado_por_usuario: UsuarioResumo | null;
    /** Nunca é `concluido` — quem conclui é a validação do registro. */
    proximo_status: StatusAto | null;
    status_anterior: StatusAto | null;
    pode_cancelar: boolean;
    /** Os 8 estados do fluxo, na ordem, sem `cancelado`. */
    status_fluxo: StatusAto[];
}

export interface DocumentoDoAto {
    id: number;
    ato_id: number;
    papel: PapelDocumento;
    versao: number;
    /** A maior versão daquele papel — "qual é a minuta que vale". */
    ativo: boolean;
    origem: 'upload' | 'gerado' | 'ia';
    documento_id: number | null;
    nome_original: string | null;
    mime: string | null;
    tamanho: number | null;
    hash_sha256: string | null;
    uploaded_by: UsuarioResumo | null;
    criado_em: string | null;
    download_url: string;
}

export type DocumentosPorPapel = Record<PapelDocumento, DocumentoDoAto[]>;

export interface EventoDoAto {
    id: number;
    tipo_evento: string;
    de: string | null;
    para: string | null;
    descricao: string | null;
    dados: Record<string, unknown> | null;
    criado_em: string | null;
    user: UsuarioResumo | null;
}

export type TipoAlteracao =
    | 'endereco'
    | 'capital'
    | 'quadro_societario'
    | 'administracao'
    | 'objeto_social'
    | 'razao_social'
    | 'nome_fantasia'
    | 'outro';

/** Linha de `quadro_societario.participacoes` (a lista COMPLETA após o ato). */
export interface LinhaDoQuadro {
    socio_parte_id: number;
    percentual: number | string;
    quantidade_quotas?: number | null;
    valor_participacao?: number | null;
    observacoes?: string | null;
}

/** Linha de `administracao.administracoes` (a lista COMPLETA após o ato). */
export interface LinhaDaAdministracao {
    pessoa_parte_id: number;
    cargo: Cargo;
    cargo_descricao?: string | null;
    data_nomeacao?: string | null;
    mandato_indeterminado?: boolean;
    data_fim?: string | null;
    forma_representacao?: FormaRepresentacao | null;
    poderes?: string | null;
    restricoes?: string | null;
}

export interface Alteracao {
    id: number;
    ato_id?: number;
    tipo: TipoAlteracao;
    dados_antes: Record<string, unknown> | null;
    dados_depois: Record<string, unknown>;
    aplicada_em: string | null;
    origem: 'manual' | 'ia';
}

/** A versão vigente no momento em que o ato foi criado (`resumoDaVersao`). */
export interface VersaoBase {
    id: number;
    numero: number;
    rotulo: string;
    situacao: 'vigente' | 'historica';
    vigente_desde: string | null;
    vigente_ate: string | null;
    ato_id: number | null;
}

export interface AtoDetalhe {
    ato: AtoCompleto;
    documentos: DocumentosPorPapel;
    eventos: EventoDoAto[];
    versao_base: VersaoBase | null;
    alteracoes: Alteracao[];
    /** C3, critério 12 — a validação só avisa com isto, nunca bloqueia. */
    ultima_conferencia: AtoConferencia | null;
}

export interface FiltrosAtos {
    status?: StatusAto | '';
    tipo_ato?: string;
    page?: number;
    per_page?: number;
}

export const listarAtos = (sociedadeId: number, filtros: FiltrosAtos = {}) =>
    pedir<Paginado<Ato>>(`/sociedades/${sociedadeId}/atos${queryString({ ...filtros })}`);

export interface NovoAto {
    tipo_ato: string;
    titulo: string;
    descricao?: string | null;
    data_assinatura?: string | null;
    data_registro?: string | null;
    orgao_registro?: string | null;
    protocolo?: string | null;
}

export const criarAto = (sociedadeId: number, dados: NovoAto) =>
    pedir<{ message: string; ato: Ato }>(`/sociedades/${sociedadeId}/atos`, {
        method: 'POST',
        body: JSON.stringify(dados),
    });

export const getAto = (id: number) => pedir<AtoDetalhe>(`/atos/${id}`);

/** PUT parcial. `numero`, `ordem` e `status` são ignorados pelo backend. */
export const atualizarAto = (id: number, dados: Partial<NovoAto>) =>
    pedir<{ message: string; ato: Ato }>(`/atos/${id}`, { method: 'PUT', body: JSON.stringify(dados) });

/**
 * Um passo do workflow, para frente ou para trás. Os 422 do backend
 * (`transicao_invalida`, `data_registro_ausente`, `documento_registrado_ausente`)
 * viram `ErroApi` com a mensagem pronta — a tela mostra como veio.
 */
export const transicaoDoAto = (id: number, para: StatusAto, motivo?: string) =>
    pedir<{ message: string; ato: Ato }>(`/atos/${id}/transicao`, {
        method: 'POST',
        body: JSON.stringify({ para, motivo }),
    });

/** Exclui um ato que ainda nao mudou o quadro (concluido e recusado: 422 `ato_concluido`). */
export const excluirAto = (id: number) =>
    pedir<{ message: string }>(`/atos/${id}`, { method: 'DELETE' });

export const cancelarAto = (id: number, motivo: string) =>
    pedir<{ message: string; ato: Ato }>(`/atos/${id}/cancelar`, {
        method: 'POST',
        body: JSON.stringify({ motivo }),
    });

// -------------------------------------------------------- documentos do ato

/**
 * Papéis que sobem por upload — os quatro. `minuta` entrou junto: além de
 * vincular um Documento do módulo Documentos (editável, com OnlyOffice e
 * assinatura), agora também aceita um arquivo externo pronto (o Word simples
 * que vem do contador, do cartório ou de outro escritório), igual aos demais
 * papéis — só que, sem Documento por trás, fica sem editor e sem assinatura
 * eletrônica pela casa.
 */
export const PAPEIS_DE_UPLOAD: PapelDocumento[] = ['minuta', 'assinado', 'registrado', 'anexo'];

export const TAMANHO_MAXIMO_MB = 25;
export const EXTENSOES_ACEITAS = '.pdf,.docx,.jpg,.jpeg,.png';

/**
 * Upload multipart com progresso. É o único ponto do módulo que usa
 * `XMLHttpRequest` em vez de `fetch`: a barra de progresso precisa do evento
 * `upload.onprogress`, que o `fetch` não expõe. `Content-Type` fica de fora
 * de propósito — quem escreve o boundary do multipart é o browser.
 */
export function enviarDocumentoDoAto(
    atoId: number,
    papel: PapelDocumento,
    arquivo: File,
    onProgresso?: (porcentagem: number) => void
): Promise<{ message: string; documento: DocumentoDoAto }> {
    return new Promise((resolver, rejeitar) => {
        const formulario = new FormData();
        formulario.append('papel', papel);
        formulario.append('arquivo', arquivo);

        const xhr = new XMLHttpRequest();
        xhr.open('POST', `${BASE}/atos/${atoId}/documentos`);
        xhr.setRequestHeader('Authorization', `Bearer ${localStorage.getItem('empresa_token') || ''}`);
        xhr.setRequestHeader('Accept', 'application/json');
        const empresaId = empresaAtivaId();
        if (empresaId) xhr.setRequestHeader('X-Empresa-Id', String(empresaId));

        xhr.upload.onprogress = (evento) => {
            if (evento.lengthComputable && onProgresso) {
                onProgresso(Math.round((evento.loaded / evento.total) * 100));
            }
        };

        xhr.onerror = () => rejeitar(new ErroApi('Erro de conexão com o servidor.', 0));

        xhr.onload = () => {
            let corpo: Record<string, unknown> | null = null;
            try {
                corpo = xhr.responseText ? JSON.parse(xhr.responseText) : null;
            } catch {
                corpo = null;
            }

            if (xhr.status >= 200 && xhr.status < 300) {
                resolver(corpo as unknown as { message: string; documento: DocumentoDoAto });
                return;
            }

            const errors = corpo?.errors as Record<string, string[]> | undefined;
            const mensagem =
                (errors && Object.values(errors).flat()[0]) ||
                (typeof corpo?.message === 'string' ? corpo.message : `Erro ${xhr.status} ao enviar o arquivo.`);
            rejeitar(
                new ErroApi(
                    mensagem,
                    xhr.status,
                    typeof corpo?.codigo === 'string' ? corpo.codigo : undefined,
                    errors,
                    corpo ?? undefined
                )
            );
        };

        xhr.send(formulario);
    });
}

/** A minuta é um `Documento` do módulo Documentos — aqui ela só é vinculada. */
export const vincularMinuta = (atoId: number, documentoId: number) =>
    pedir<{ message: string; documento: DocumentoDoAto }>(`/atos/${atoId}/minuta`, {
        method: 'POST',
        body: JSON.stringify({ documento_id: documentoId }),
    });

export const excluirDocumentoDoAto = (atoId: number, documentoId: number) =>
    pedir<{ message: string }>(`/atos/${atoId}/documentos/${documentoId}`, { method: 'DELETE' });

/**
 * A URL da rota de download do documento do ato.
 *
 * Remontada a partir do `BASE` (e não do `download_url` do backend, que vem
 * absoluto com o prefixo `/api`) para valer com qualquer `VITE_API_URL` — é o
 * mesmo caminho que `pedir()` usa em todas as outras rotas. O `empresa_id` vai
 * como query: quem consome esta URL fora do `fetch()` com `cabecalhos()` (ex.:
 * o `DocumentViewer`, que só manda o Bearer) ainda cai na empresa certa quando
 * o usuário tem mais de um vínculo — o middleware aceita os dois caminhos.
 */
export function urlDeDownloadDoDocumento(documento: DocumentoDoAto): string {
    const empresaId = empresaAtivaId();
    const base = `${BASE}/atos/${documento.ato_id}/documentos/${documento.id}/download`;
    return empresaId ? `${base}?empresa_id=${empresaId}` : base;
}

/**
 * Baixa o arquivo. A rota é autenticada, então não dá para jogar o
 * `download_url` num `<a href>`: o navegador iria sem o Bearer. Busca o blob
 * com os cabeçalhos e dispara o download a partir dele.
 */
export async function baixarDocumentoDoAto(documento: DocumentoDoAto): Promise<void> {
    const resposta = await fetch(urlDeDownloadDoDocumento(documento), {
        headers: cabecalhos(),
    });
    if (!resposta.ok) {
        throw new ErroApi('Não foi possível baixar o documento.', resposta.status);
    }
    const blob = await resposta.blob();
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = documento.nome_original || `documento-${documento.id}`;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
}

// -------------------------------------------------------------- alterações

export const listarAlteracoes = (atoId: number) =>
    pedir<{ alteracoes: Alteracao[] }>(`/atos/${atoId}/alteracoes`);

export const criarAlteracao = (atoId: number, tipo: TipoAlteracao, dadosDepois: Record<string, unknown>) =>
    pedir<{ message: string; alteracao: Alteracao }>(`/atos/${atoId}/alteracoes`, {
        method: 'POST',
        body: JSON.stringify({ tipo, dados_depois: dadosDepois }),
    });

/** `tipo` é imutável no PUT (422 `tipo_imutavel`) — só o conteúdo muda. */
export const atualizarAlteracao = (id: number, dadosDepois: Record<string, unknown>) =>
    pedir<{ message: string; alteracao: Alteracao }>(`/alteracoes/${id}`, {
        method: 'PUT',
        body: JSON.stringify({ dados_depois: dadosDepois }),
    });

export const excluirAlteracao = (id: number) =>
    pedir<{ message: string }>(`/alteracoes/${id}`, { method: 'DELETE' });

// --------------------------------------------------------------- validação

/**
 * A obrigação que aponta este ato em `ato_id` (C4, §17), quando existe.
 * `pode_concluir` diz se ela ainda está aberta — a validação do ato só
 * OFERECE concluir a obrigação; quem conclui, de fato, é uma ação humana
 * separada (`concluirObrigacao`, critério 14).
 */
export interface ObrigacaoVinculadaAoAto {
    id: number;
    titulo: string;
    status: StatusObrigacao;
    pode_concluir: boolean;
}

export interface RespostaValidacao {
    message: string;
    ato: Ato;
    versao: VersaoDaSociedade | null;
    alteracoes_aplicadas: TipoAlteracao[];
    soma_percentual: string;
    quadro_fecha: boolean;
    obrigacao_vinculada: ObrigacaoVinculadaAoAto | null;
}

/**
 * §15 — a única ação que muda a posição societária oficial. 422 possíveis:
 * `ato_nao_registrado`, `data_registro_ausente`, `documento_registrado_ausente`,
 * `sociedade_inativa`, `versao_base_desatualizada`, `quadro_nao_fecha` (com
 * `soma`), `registro_encerrado`, `data_fim_anterior`.
 */
export const validarAto = (id: number) => pedir<RespostaValidacao>(`/atos/${id}/validar`, { method: 'POST' });

// ------------------------------------------------------------ conferência (C3)

export type StatusConferencia = 'valida' | 'invalida';
export type BaseDaConferencia = 'texto_extraido' | 'documento_enviado';

/** Um trecho onde o registrado e a minuta divergem — ignora formatação, cobre conteúdo. */
export interface DivergenciaTexto {
    trecho_minuta: string;
    trecho_registrado: string;
    comentario: string;
}

/** Um campo estruturado (endereço, capital, sócios, administração, objeto, razão social...) em que o registrado e a base divergem. */
export interface DivergenciaEstruturada {
    campo: string;
    valor_registrado: string;
    valor_base: string;
    comentario: string;
}

/**
 * Uma diferença que a IA apontou e a conferência decidiu não tratar como
 * divergência do órgão de registro. Traz as chaves da lista de origem
 * (`lista`) mais o porquê.
 */
export interface DiferencaIgnorada {
    /** De qual lista o item saiu. */
    lista: 'divergencias_texto' | 'divergencias_estruturadas';
    motivo: 'campo_sem_base' | 'documento_de_alteracao';
    /** O motivo em pt-BR, pronto para a tela. */
    motivo_descricao: string;
    campo?: string;
    valor_registrado?: string;
    valor_base?: string;
    trecho_minuta?: string;
    trecho_registrado?: string;
    comentario?: string;
}

/**
 * O resultado de `POST atos/{id}/conferir` — e o que `GET atos/{id}` devolve
 * em `ultima_conferencia`. **Informa, não decide**: nada aqui muda o status
 * do ato nem a versão da sociedade (ver `ConferenciaRegistroService`).
 */
export interface AtoConferencia {
    id: number;
    ato_id: number;
    status: StatusConferencia;
    modelo: string | null;
    resumo: string | null;
    divergencias_texto: DivergenciaTexto[] | null;
    divergencias_estruturadas: DivergenciaEstruturada[] | null;
    /**
     * O que a IA apontou e a conferência decidiu NÃO tratar como divergência,
     * com o motivo: campo cuja base está vazia (`campo_sem_base`) e a
     * diferença esperada entre uma minuta completa e um documento de
     * alteração (`documento_de_alteracao`). Informa sem gritar — nunca conta
     * como divergência nem acende o aviso da validação.
     */
    diferencas_ignoradas: DiferencaIgnorada[] | null;
    /** O que a tela de validação usa para o aviso do critério 12 — sem reconstruir a regra no front. */
    tem_divergencia_estruturada: boolean;
    erros: string[] | null;
    /** A linha de `ia_consumos` que pagou esta conferência — rastreabilidade do critério 15. */
    ia_consumo_id: number | null;
    conferida_por: number | null;
    conferida_por_usuario: UsuarioResumo | null;
    criado_em: string | null;
}

/**
 * Compara o documento `registrado` com a `minuta` aprovada (C3, §14). 422
 * possíveis: `documentos_ausentes` (com `sem_minuta`/`sem_registrado`),
 * `base_documental_indisponivel`, `documento_ilegivel` (o arquivo foi ao
 * provedor e ele não o interpretou — com `papel`), `resposta_ia_truncada` (a resposta bateu no
 * teto de tokens da ação e veio cortada), `resposta_ia_invalida` (com
 * `conferencia_id`/`erros` — `detalharErro` já acrescenta o primeiro erro).
 * Gate `societario.editar`, o mesmo de anexar o documento que a torna possível.
 */
export const conferirAto = (id: number) =>
    pedir<{ message: string; conferencia: AtoConferencia }>(`/atos/${id}/conferir`, { method: 'POST' });

// ----------------------------------------------------------------- versões

export interface VersaoDaSociedade {
    id: number;
    sociedade_id?: number;
    numero: number;
    rotulo: string;
    situacao: 'vigente' | 'historica';
    vigente_desde: string | null;
    vigente_ate: string | null;
    validada_por?: number | null;
    validada_por_nome?: string | null;
    validada_em?: string | null;
    ato: AtoDaVersao | null;
}

export interface AtoDaVersao {
    id: number;
    numero: string;
    tipo_ato: string;
    titulo: string;
    data_registro: string | null;
    status: StatusAto;
}

export const listarVersoes = (sociedadeId: number) =>
    pedir<{ versoes: VersaoDaSociedade[]; versao_vigente_id: number | null }>(`/sociedades/${sociedadeId}/versoes`);

export const getVersao = (id: number) =>
    pedir<{
        versao: VersaoDaSociedade;
        ato: AtoDaVersao | null;
        documentos: DocumentosPorPapel;
        participacoes: Participacao[];
        administracoes: Administracao[];
        soma_percentual: string;
        quadro_fecha: boolean;
    }>(`/versoes/${id}`);

// ---------------------------------------------------------------- pessoas

export type PapelDaPessoa = 'socio' | 'administrador' | 'diretor' | 'conselheiro' | 'representante' | 'procurador';

export interface PessoaLinha {
    id: number;
    tipo: 'pf' | 'pj';
    nome: string | null;
    razao_social: string | null;
    nome_fantasia: string | null;
    documento: string | null;
    ativo: boolean;
    /** Na ordem fixa do backend — a tela não reordena. */
    papeis: PapelDaPessoa[];
    /** Sociedades VIGENTES hoje (participação ou cargo), não a vida inteira. */
    qtd_sociedades: number;
    eh_sociedade: boolean;
    sociedade_id: number | null;
}

export interface FiltrosPessoas {
    busca?: string;
    papel?: PapelDaPessoa | '';
    tipo?: 'pf' | 'pj' | '';
    page?: number;
    per_page?: number;
    /** 'todos' inclui partes sem vinculo societario (padrao: so com vinculo). */
    vinculo?: 'todos';
}

export const listarPessoas = (filtros: FiltrosPessoas = {}) =>
    pedir<Paginado<PessoaLinha>>(`/pessoas${queryString({ ...filtros })}`);

export interface SociedadeDaPessoa {
    sociedade: { id: number; razao_social: string | null; nome_fantasia: string | null; cnpj: string | null; status: StatusSociedade };
    participacao_vigente: {
        id: number;
        percentual: string;
        quotas: number | null;
        data_inicio: string | null;
        ato_origem_id: number | null;
    } | null;
    cargos_vigentes: {
        id: number;
        cargo: Cargo;
        cargo_rotulo: string;
        cargo_descricao: string | null;
        forma_representacao: FormaRepresentacao | null;
        data_inicio: string | null;
        data_fim: string | null;
        ato_nomeacao_id: number | null;
    }[];
}

export interface ParticipacaoHistorica {
    id: number;
    sociedade: { id: number; razao_social: string | null; nome_fantasia: string | null; cnpj: string | null; status: StatusSociedade };
    percentual: string;
    quotas: number | null;
    data_inicio: string | null;
    data_fim: string | null;
    ato_encerramento: { id: number; numero: string; tipo_ato: string; titulo: string; status: StatusAto; data: string | null } | null;
}

export interface AtoRelacionado {
    id: number;
    numero: string;
    tipo_ato: string;
    titulo: string;
    status: StatusAto;
    data: string | null;
    sociedade_id: number;
    sociedade_nome: string | null;
}

export interface PessoaFicha {
    parte: {
        id: number;
        tipo: 'pf' | 'pj';
        documento: string | null;
        nome: string | null;
        razao_social: string | null;
        nome_fantasia: string | null;
        email: string | null;
        telefone: string | null;
        ativo: boolean;
        representante_legal_nome: string | null;
        documento_representante_legal: string | null;
        cep: string | null;
        logradouro: string | null;
        numero: string | null;
        complemento: string | null;
        bairro: string | null;
        cidade: string | null;
        uf: string | null;
    };
    papeis: PapelDaPessoa[];
    eh_sociedade: boolean;
    sociedade_id: number | null;
    sociedades: SociedadeDaPessoa[];
    historico_participacoes: ParticipacaoHistorica[];
    atos_relacionados: AtoRelacionado[];
}

export const getPessoa = (parteId: number) => pedir<PessoaFicha>(`/pessoas/${parteId}`);

// ------------------------------------------------- documentos (para minuta)

/** O que a busca de minuta precisa saber de um `Documento` do módulo Documentos. */
export interface DocumentoDaEmpresa {
    id: number;
    titulo: string;
    status: string | null;
    tipo_arquivo: string | null;
    created_at?: string | null;
}

/**
 * Busca no módulo Documentos — a minuta do ato **é** um Documento de lá.
 *
 * A rota exige `arquivos.visualizar`: quem só tem o societário recebe 403, e a
 * tela explica isso em vez de mostrar uma lista vazia enganosa.
 */
export async function buscarDocumentosDaEmpresa(termo: string): Promise<DocumentoDaEmpresa[]> {
    const url = `${API_URL}/empresa/documentos${queryString({ busca: termo, per_page: 20 })}`;

    let resposta: Response;
    try {
        resposta = await fetch(url, { headers: cabecalhos() });
    } catch {
        throw new ErroApi('Erro de conexão com o servidor.', 0);
    }

    if (!resposta.ok) {
        throw new ErroApi(
            resposta.status === 403
                ? 'Sem permissão para listar os documentos da empresa (habilidade do módulo Documentos).'
                : 'Não foi possível buscar os documentos.',
            resposta.status
        );
    }

    const dados = await resposta.json();
    return Array.isArray(dados) ? dados : (dados?.data ?? []);
}

// ------------------------------------------------- obrigações societárias

export type TipoObrigacao =
    | 'aprovacao_contas'
    | 'ago_reuniao_socios'
    | 'assembleia'
    | 'reuniao_conselho'
    | 'renovacao_mandato'
    | 'integralizacao_capital'
    | 'arquivamento_ato'
    | 'demonstracoes_financeiras'
    | 'personalizada';

export type StatusObrigacao = 'pendente' | 'em_andamento' | 'concluida' | 'cancelada';

/**
 * Derivada no servidor a partir de `status` + `data_limite` — não é coluna.
 * `nenhuma` é o que uma obrigação concluída ou cancelada devolve.
 *
 * `sem_prazo` é o oposto de `nenhuma`: a obrigação ABERTA que não tem data
 * limite (a de natureza contínua). Uma já passou; a outra nunca vai vencer.
 *
 * Pode vir `null` numa projeção parcial (a guarda do accessor da tarefa 2);
 * a tela trata como "sem badge", igual a `nenhuma`.
 */
export type Criticidade = 'vencida' | 'critica' | 'atencao' | 'normal' | 'sem_prazo' | 'nenhuma';

export type Recorrencia = 'nenhuma' | 'mensal' | 'bimestral' | 'trimestral' | 'semestral' | 'anual';

export type OrigemObrigacao = 'manual' | 'regra';

export type Periodicidade = 'mensal' | 'bimestral' | 'trimestral' | 'semestral' | 'anual';

/** O `resumo` do backend: o item da lista, do calendário e o cabeçalho da ficha. */
export interface ObrigacaoResumo {
    id: number;
    sociedade_id: number;
    sociedade: { id: number; razao_social: string | null } | null;
    tipo: TipoObrigacao;
    titulo: string;
    descricao: string | null;
    data_limite: string | null;
    status: StatusObrigacao;
    criticidade: Criticidade | null;
    recorrencia: Recorrencia;
    /** `AAAA` ou `AAAA-MM` nas geradas por regra; `null` nas manuais. */
    competencia: string | null;
    origem: OrigemObrigacao;
    responsavel: UsuarioResumo | null;
    /** O "X/Y" da tabela — a lista de itens só vem no detalhe. */
    checklist: { total: number; concluidos: number };
    ato_id: number | null;
    administracao_id: number | null;
    regra_origem_id: number | null;
    /** Override cru dos limiares de alerta; `null` = herda da regra. */
    alertas_dias: number[] | null;
    concluida_em: string | null;
    concluida_por: number | null;
    cancelada_em: string | null;
    cancelada_por: number | null;
    motivo_cancelamento: string | null;
    criado_em: string | null;
    atualizado_em: string | null;
}

/** O que o `GET obrigacoes/{o}` acrescenta ao resumo. */
export interface ObrigacaoCompleta extends ObrigacaoResumo {
    /** A cascata resolvida: obrigação ?? regra ?? padrão da plataforma. */
    alertas_efetivos: number[];
    concluida_por_usuario: UsuarioResumo | null;
    cancelada_por_usuario: UsuarioResumo | null;
    ato: { id: number; numero: string; titulo: string; status: StatusAto } | null;
    /** `false` em concluída/cancelada — a tela esconde as ações de escrita. */
    pode_editar: boolean;
}

export interface ItemDoChecklist {
    id: number;
    obrigacao_id: number;
    ordem: number;
    descricao: string;
    concluido: boolean;
    concluido_por: UsuarioResumo | null;
    concluido_em: string | null;
}

/**
 * Um documento **vinculado** (não um upload). `origem` diz de qual acervo ele
 * veio: `documento` é do módulo Documentos, `ato_documento` é de um ato da
 * mesma sociedade — as duas FKs são exclusivas (XOR).
 */
export interface DocumentoDaObrigacao {
    id: number;
    obrigacao_id: number;
    origem: 'documento' | 'ato_documento';
    documento_id: number | null;
    ato_documento_id: number | null;
    ato_id: number | null;
    titulo: string | null;
    nome: string | null;
    papel: PapelDocumento | null;
    criado_em: string | null;
}

export interface EventoDaObrigacao {
    id: number;
    tipo_evento: string;
    descricao: string | null;
    /** As transições guardam `{de, para}` aqui — não há colunas próprias. */
    dados: Record<string, unknown> | null;
    criado_em: string | null;
    user: UsuarioResumo | null;
}

export interface ObrigacaoDetalhe {
    obrigacao: ObrigacaoCompleta;
    checklist: ItemDoChecklist[];
    documentos: DocumentoDaObrigacao[];
    /** Do mais recente para o mais antigo — a `Timeline` consome direto. */
    eventos: EventoDaObrigacao[];
}

export interface FiltrosObrigacoes {
    sociedade_id?: number | '';
    tipo?: TipoObrigacao | '';
    status?: StatusObrigacao | '';
    criticidade?: Criticidade | '';
    responsavel_id?: number | '';
    periodo_inicio?: string;
    periodo_fim?: string;
    page?: number;
    per_page?: number;
}

/**
 * `?calendario=AAAA-MM` troca a página pelo mês agrupado por dia. `dias` é um
 * objeto (`{}` quando o mês está vazio) com só os dias que têm obrigação.
 * `truncado` marca o teto de 500 itens do backend.
 */
export interface CalendarioDeObrigacoes {
    calendario: string;
    inicio: string;
    fim: string;
    total: number;
    truncado: boolean;
    dias: Record<string, ObrigacaoResumo[]>;
}

export const listarObrigacoes = (filtros: FiltrosObrigacoes = {}) =>
    pedir<Paginado<ObrigacaoResumo>>(`/obrigacoes${queryString({ ...filtros })}`);

export const listarObrigacoesDaSociedade = (sociedadeId: number, filtros: FiltrosObrigacoes = {}) =>
    pedir<Paginado<ObrigacaoResumo>>(
        `/sociedades/${sociedadeId}/obrigacoes${queryString({ ...filtros })}`
    );

/** O mesmo `GET obrigacoes` com `?calendario` — os filtros valem aqui também. */
export const calendarioDeObrigacoes = (mes: string, filtros: FiltrosObrigacoes = {}) =>
    pedir<CalendarioDeObrigacoes>(`/obrigacoes${queryString({ ...filtros, calendario: mes, page: undefined })}`);

/**
 * O que a tela manda ao criar. `competencia`, `regra_origem_id`,
 * `administracao_id`, `origem` e `status` são do motor/das rotas de estado — o
 * backend os descarta antes de chegar ao serviço.
 *
 * `checklist`, quando vem, SUBSTITUI o template do tipo (lista vazia é uma
 * escolha válida: "essa eu toco sem passos").
 */
export interface NovaObrigacao {
    tipo: TipoObrigacao;
    titulo: string;
    /**
     * `null` (ou ausente) é a obrigação SEM PRAZO — a de natureza contínua.
     * Mandar `null` numa edição TIRA o prazo que existia.
     */
    data_limite?: string | null;
    descricao?: string | null;
    responsavel_id?: number | null;
    recorrencia?: Recorrencia | null;
    alertas_dias?: number[] | null;
    checklist?: string[];
}

export const criarObrigacao = (sociedadeId: number, dados: NovaObrigacao) =>
    pedir<{ message: string; obrigacao: ObrigacaoResumo; checklist: ItemDoChecklist[] }>(
        `/sociedades/${sociedadeId}/obrigacoes`,
        { method: 'POST', body: JSON.stringify(dados) }
    );

export const getObrigacao = (id: number) => pedir<ObrigacaoDetalhe>(`/obrigacoes/${id}`);

/**
 * PUT parcial. Em obrigação encerrada, um corpo que só traga `responsavel_id`
 * passa (delega para a rota de responsável); qualquer campo descritivo é 422
 * `obrigacao_encerrada`. `tipo` é imutável quando `origem = regra`
 * (422 `tipo_imutavel`).
 */
export const atualizarObrigacao = (id: number, dados: Partial<Omit<NovaObrigacao, 'checklist'>>) =>
    pedir<{ message: string; obrigacao: ObrigacaoResumo }>(`/obrigacoes/${id}`, {
        method: 'PUT',
        body: JSON.stringify(dados),
    });

/**
 * Só anda entre `pendente` e `em_andamento`: mandar `concluida`/`cancelada`
 * aqui é 422 `status_invalido` apontando a rota certa.
 */
export const mudarStatusDaObrigacao = (id: number, para: StatusObrigacao) =>
    pedir<{ message: string; obrigacao: ObrigacaoResumo }>(`/obrigacoes/${id}/status`, {
        method: 'POST',
        body: JSON.stringify({ para }),
    });

/**
 * Item de checklist em aberto é 422 `checklist_pendente`. `forcar` exige
 * `motivo` (mínimo 5) SEMPRE, mesmo com o checklist completo — mandar
 * `forcar: true` é uma declaração, e declaração sem justificativa vira dívida
 * invisível. `ato_id` de outra sociedade é 422 `ato_de_outra_sociedade`.
 */
export const concluirObrigacao = (
    id: number,
    dados: { ato_id?: number | null; forcar?: boolean; motivo?: string | null } = {}
) =>
    pedir<{ message: string; obrigacao: ObrigacaoResumo }>(`/obrigacoes/${id}/concluir`, {
        method: 'POST',
        body: JSON.stringify(dados),
    });

export const cancelarObrigacao = (id: number, motivo: string) =>
    pedir<{ message: string; obrigacao: ObrigacaoResumo }>(`/obrigacoes/${id}/cancelar`, {
        method: 'POST',
        body: JSON.stringify({ motivo }),
    });

/** `null` remove o responsável. Usuário de fora da empresa é 422 `responsavel_invalido`. */
export const atribuirResponsavel = (id: number, responsavelId: number | null) =>
    pedir<{ message: string; obrigacao: ObrigacaoResumo }>(`/obrigacoes/${id}/responsavel`, {
        method: 'PUT',
        body: JSON.stringify({ responsavel_id: responsavelId }),
    });

// ------------------------------------------------- checklist da obrigação

/**
 * Toda rota do checklist devolve a lista inteira **mais** o resumo da
 * obrigação (o "X/Y" muda a cada toggle). O nome do topo é `itens`, e não
 * `checklist`, porque dentro do resumo `checklist` já é o par
 * `{total, concluidos}`.
 */
export interface RespostaDoChecklist {
    message: string;
    itens: ItemDoChecklist[];
    obrigacao: ObrigacaoResumo;
}

export const criarItemDoChecklist = (obrigacaoId: number, descricao: string) =>
    pedir<RespostaDoChecklist>(`/obrigacoes/${obrigacaoId}/checklist`, {
        method: 'POST',
        body: JSON.stringify({ descricao }),
    });

export const atualizarItemDoChecklist = (obrigacaoId: number, itemId: number, descricao: string) =>
    pedir<RespostaDoChecklist>(`/obrigacoes/${obrigacaoId}/checklist/${itemId}`, {
        method: 'PUT',
        body: JSON.stringify({ descricao }),
    });

export const excluirItemDoChecklist = (obrigacaoId: number, itemId: number) =>
    pedir<RespostaDoChecklist>(`/obrigacoes/${obrigacaoId}/checklist/${itemId}`, { method: 'DELETE' });

export const alternarItemDoChecklist = (obrigacaoId: number, itemId: number) =>
    pedir<RespostaDoChecklist>(`/obrigacoes/${obrigacaoId}/checklist/${itemId}/toggle`, { method: 'POST' });

/**
 * A nova ordem é a própria lista de ids (posição 1 é o primeiro). Id de outra
 * obrigação é 422 `itens_invalidos` e nada é aplicado — por isso a tela manda
 * a lista COMPLETA, não só os dois que trocaram de lugar.
 */
export const reordenarChecklist = (obrigacaoId: number, itens: number[]) =>
    pedir<RespostaDoChecklist>(`/obrigacoes/${obrigacaoId}/checklist/ordem`, {
        method: 'PUT',
        body: JSON.stringify({ itens }),
    });

// ------------------------------------------------ documentos da obrigação

/**
 * Vínculo, não upload: **exatamente uma** das duas FKs (422 `vinculo_invalido`
 * nas duas direções — nenhuma e as duas). O mesmo documento duas vezes é 422
 * `documento_ja_vinculado`.
 */
export const vincularDocumentoNaObrigacao = (
    obrigacaoId: number,
    dados: { documento_id?: number | null; ato_documento_id?: number | null; titulo?: string | null }
) =>
    pedir<{ message: string; documentos: DocumentoDaObrigacao[] }>(`/obrigacoes/${obrigacaoId}/documentos`, {
        method: 'POST',
        body: JSON.stringify(dados),
    });

/** `vinculoId` é o id do VÍNCULO (`obrigacao_documentos.id`), não o do arquivo. */
export const desvincularDocumentoDaObrigacao = (obrigacaoId: number, vinculoId: number) =>
    pedir<{ message: string; documentos: DocumentoDaObrigacao[] }>(
        `/obrigacoes/${obrigacaoId}/documentos/${vinculoId}`,
        { method: 'DELETE' }
    );

// ---------------------------------------------------- regras da sociedade

export interface RegraSocietaria {
    /** `null` enquanto não houver linha no banco (ver `existe`). */
    id: number | null;
    sociedade_id: number;
    aprovacao_contas_obrigatoria: boolean;
    prazo_aprovacao_contas_meses: number;
    possui_conselho: boolean;
    periodicidade_conselho: Periodicidade | null;
    /** `null` = mandato por prazo indeterminado. */
    mandato_administradores_anos: number | null;
    gerar_demonstracoes_financeiras: boolean;
    horizonte_meses: number;
    /** Override cru — é o que o formulário edita. */
    alertas_dias: number[] | null;
    /** Cascata resolvida — é o que o formulário mostra quando não há override. */
    alertas_efetivos: number[];
    criado_em: string | null;
    atualizado_em: string | null;
}

export interface RespostaDasRegras {
    regra: RegraSocietaria;
    /** `false` = ainda não há linha; o formulário nem por isso vem vazio. */
    existe: boolean;
    opcoes: { periodicidades: Periodicidade[]; alertas_padrao: number[] };
}

export type CamposDaRegra = Partial<
    Omit<RegraSocietaria, 'id' | 'sociedade_id' | 'alertas_efetivos' | 'criado_em' | 'atualizado_em'>
>;

export const getRegras = (sociedadeId: number) =>
    pedir<RespostaDasRegras>(`/sociedades/${sociedadeId}/regras`);

/**
 * Upsert + roda o motor na hora: `criadas` traz as obrigações que nasceram
 * nesta chamada, no mesmo formato da lista. Corpo parcial é válido.
 *
 * `possui_conselho: true` sem periodicidade é 422 `periodicidade_obrigatoria`;
 * `alertas_dias: []` é 422 (lista vazia parece desligar alertas e não desliga).
 */
export const salvarRegras = (sociedadeId: number, dados: CamposDaRegra) =>
    pedir<RespostaDasRegras & { message: string; criadas: ObrigacaoResumo[] }>(
        `/sociedades/${sociedadeId}/regras`,
        { method: 'PUT', body: JSON.stringify(dados) }
    );

/** Sem regra salva é 422 `regra_inexistente` — use a prévia antes de salvar. */
export const gerarObrigacoes = (sociedadeId: number) =>
    pedir<{ message: string; criadas: ObrigacaoResumo[] }>(`/sociedades/${sociedadeId}/regras/gerar`, {
        method: 'POST',
    });

/** Uma competência do plano do motor. `ja_existe` marca o que não será criado. */
export interface ItemDaPrevia {
    tipo: TipoObrigacao;
    competencia: string;
    titulo: string;
    descricao: string | null;
    data_limite: string;
    recorrencia: Recorrencia;
    administracao_id: number | null;
    ja_existe: boolean;
}

/**
 * O plano INTEIRO com `ja_existe` por item, não só o que falta — esconder o
 * que já existe deixaria a prévia vazia logo depois de rodar o motor, que é
 * quando o usuário mais quer conferir. `novas` é quanto "Gerar agora" criaria.
 */
export interface RespostaDaPrevia {
    previa: ItemDaPrevia[];
    total: number;
    novas: number;
    existe_regra: boolean;
}

export const getPreviaDasRegras = (sociedadeId: number) =>
    pedir<RespostaDaPrevia>(`/sociedades/${sociedadeId}/regras/previa`);

// -------------------------------------------------------------- organograma

/** Um administrador dentro do card da sociedade — `cargo` vem cru do enum. */
export interface AdministradorDoNo {
    nome: string;
    cargo: Cargo | string;
}

/** As duas contagens do backend. Ambas as chaves só valem quando a data é hoje. */
export interface PendenciasDoNo {
    total: number;
    criticas: number;
}

export interface ProximaObrigacaoDoNo {
    id: number;
    titulo: string;
    data_limite: string | null;
}

/**
 * O nó de sociedade — o card §10.2 inteiro.
 *
 * `pendencias` e `proxima_obrigacao` são `null` quando a data de referência
 * **não é hoje**: o backend diz "não se aplica" em vez de `0`, porque obrigação
 * não tem histórico reconstruível. A tela precisa distinguir os dois — `0`
 * afirma que estava tudo em dia; `null` afirma que não dá para saber.
 */
export interface NoDaSociedade {
    id: string;
    tipo: 'sociedade';
    nome: string | null;
    documento: string | null;
    capital_social: string | null;
    qtd_socios: number;
    administradores: AdministradorDoNo[];
    pendencias: PendenciasDoNo | null;
    proxima_obrigacao: ProximaObrigacaoDoNo | null;
}

/**
 * O nó de pessoa — enxuto de propósito: as chaves de card não existem nele.
 *
 * `eh_sociedade_fora_do_grafo` marca o caso de borda: uma sociedade CADASTRADA
 * que ficou fora do grafo nesta data (inativa, ou constituída depois) mas que
 * ainda consta como sócia de alguém. Ela cai no ramo `p:` para não deixar uma
 * aresta apontando para um nó inexistente; a marca existe para a tela não a
 * desenhar como pessoa física, que seria a leitura errada. `sociedade_id` linka
 * a ficha dela. Pessoa física de verdade não tem nenhuma das duas chaves.
 */
export interface NoDaPessoa {
    id: string;
    tipo: 'pessoa';
    nome: string | null;
    documento: string | null;
    eh_sociedade_fora_do_grafo?: boolean;
    sociedade_id?: number;
}

export type NoDoOrganograma = NoDaSociedade | NoDaPessoa;

/** Participação vigente na data: sócio (`de`) → participada (`para`). */
export interface ArestaDoOrganograma {
    de: string;
    para: string;
    percentual_direto: string;
    quotas: number | null;
}

/**
 * A parcela **indireta** (caminhos de 2+ saltos). O total de A em B é a aresta
 * direta (quando existe) **mais** isto — o backend não soma porque a visão
 * "diretas × indiretas" precisa dos dois separados.
 */
export interface IndiretaDoOrganograma {
    de: string;
    para: string;
    percentual: string;
}

export interface Organograma {
    data_referencia: string;
    nos: NoDoOrganograma[];
    arestas: ArestaDoOrganograma[];
    indiretas: IndiretaDoOrganograma[];
}

export interface FiltrosOrganograma {
    /** `AAAA-MM-DD`; ausente = hoje. Formato diferente → 422. */
    data?: string;
    /** Sociedade raiz: restringe ao subgrafo que ela CONTROLA (desce, não sobe). */
    raiz?: number | '';
}

export const getOrganograma = (filtros: FiltrosOrganograma = {}) =>
    pedir<Organograma>(`/organograma${queryString({ data: filtros.data, raiz: filtros.raiz || undefined })}`);

/** As 5 visões do §10.1 — o seletor da tela e o que cada card destaca. */
export type VisaoOrganograma = 'estrutura' | 'participacoes' | 'administracao' | 'obrigacoes' | 'pendencias';

export const VISOES_DO_ORGANOGRAMA: { valor: VisaoOrganograma; rotulo: string; ajuda: string }[] = [
    { valor: 'estrutura', rotulo: 'Estrutura', ajuda: 'Quem participa de quem, com o percentual direto.' },
    { valor: 'participacoes', rotulo: 'Participações', ajuda: 'Selecione um nó para ver as participações indiretas dele.' },
    { valor: 'administracao', rotulo: 'Administração', ajuda: 'Quem administra cada sociedade.' },
    { valor: 'obrigacoes', rotulo: 'Obrigações', ajuda: 'A próxima obrigação de cada sociedade.' },
    { valor: 'pendencias', rotulo: 'Pendências', ajuda: 'Quantas obrigações estão abertas e quantas são críticas.' },
];

/** O id de sociedade dentro de `s:<id>`; `null` para qualquer outro nó. */
export const sociedadeDoNo = (id: string): number | null => {
    if (!id.startsWith('s:')) return null;
    const numero = Number(id.slice(2));
    return Number.isFinite(numero) ? numero : null;
};

// ------------------------------------------------------ usuários da empresa

/**
 * Quem pode ser responsável por uma obrigação. É a rota antiga do módulo de
 * Usuários, e ela devolve o VÍNCULO (`user_empresas`): `id` é o id do vínculo
 * e `user_id` é o usuário — que é o que `responsavel_id` referencia. Mandar
 * `id` daria 422 `responsavel_invalido` num id que existe mas é de outra
 * tabela, o pior tipo de erro para depurar.
 *
 * Exige `usuarios.visualizar`: quem só tem o societário recebe 403, e a tela
 * explica isso em vez de mostrar uma lista vazia enganosa.
 */
export async function listarUsuariosDaEmpresa(): Promise<UsuarioResumo[]> {
    const empresaId = empresaAtivaId();
    const url = `${API_URL}/empresa/usuarios${queryString({ empresa_id: empresaId })}`;

    let resposta: Response;
    try {
        resposta = await fetch(url, { headers: cabecalhos() });
    } catch {
        throw new ErroApi('Erro de conexão com o servidor.', 0);
    }

    if (!resposta.ok) {
        throw new ErroApi(
            resposta.status === 403
                ? 'Sem permissão para listar os usuários da empresa (habilidade do módulo Usuários).'
                : 'Não foi possível buscar os usuários.',
            resposta.status
        );
    }

    const corpo = await resposta.json();
    const lista: Record<string, unknown>[] = Array.isArray(corpo)
        ? corpo
        : ((corpo?.usuarios ?? corpo?.data ?? []) as Record<string, unknown>[]);

    return lista
        .filter((u) => u.ativo !== false)
        .map((u) => ({
            id: Number(u.user_id ?? u.id),
            nome: String(u.name ?? u.nome ?? u.email ?? `Usuário #${u.user_id ?? u.id}`),
        }));
}

// ---------------------------------------------------------------- rótulos

export const TIPOS_SOCIETARIOS: { valor: TipoSocietario; rotulo: string }[] = [
    { valor: 'ltda', rotulo: 'Sociedade Limitada (LTDA)' },
    { valor: 'sa', rotulo: 'Sociedade Anônima (S/A)' },
    { valor: 'eireli', rotulo: 'EIRELI' },
    { valor: 'slu', rotulo: 'Sociedade Limitada Unipessoal (SLU)' },
    { valor: 'simples', rotulo: 'Sociedade Simples' },
    { valor: 'outro', rotulo: 'Outro' },
];

export const TIPO_SOCIETARIO_CURTO: Record<TipoSocietario, string> = {
    ltda: 'LTDA',
    sa: 'S/A',
    eireli: 'EIRELI',
    slu: 'SLU',
    simples: 'Simples',
    outro: 'Outro',
};

export const CARGOS: { valor: Cargo; rotulo: string }[] = [
    { valor: 'administrador', rotulo: 'Administrador' },
    { valor: 'diretor', rotulo: 'Diretor' },
    { valor: 'diretor_presidente', rotulo: 'Diretor-Presidente' },
    { valor: 'conselheiro', rotulo: 'Conselheiro' },
    { valor: 'presidente_conselho', rotulo: 'Presidente do Conselho' },
    { valor: 'procurador', rotulo: 'Procurador' },
    { valor: 'outro', rotulo: 'Outro' },
];

/** `CARGOS` indexado — o organograma recebe o valor cru do enum e traduz. */
export const ROTULO_DO_CARGO: Record<string, string> = CARGOS.reduce(
    (mapa, cargo) => ({ ...mapa, [cargo.valor]: cargo.rotulo }),
    {} as Record<string, string>
);

export const FORMAS_REPRESENTACAO: { valor: FormaRepresentacao; rotulo: string }[] = [
    { valor: 'isolada', rotulo: 'Isolada' },
    { valor: 'conjunta', rotulo: 'Conjunta' },
    { valor: 'conjunta_com_procurador', rotulo: 'Conjunta com procurador' },
    { valor: 'outra', rotulo: 'Outra' },
];

export const TIPOS_DE_ATO: Record<string, string> = {
    constituicao: 'Constituição',
    alteracao_contratual: 'Alteração contratual',
    ata_reuniao: 'Ata de reunião',
    assembleia: 'Assembleia',
    aumento_capital: 'Aumento de capital',
    reducao_capital: 'Redução de capital',
    cessao_quotas: 'Cessão de quotas',
    nomeacao_destituicao: 'Nomeação/destituição',
    transformacao: 'Transformação',
    incorporacao: 'Incorporação',
    fusao: 'Fusão',
    cisao: 'Cisão',
    dissolucao: 'Dissolução',
    distribuicao_lucros: 'Distribuição de lucros',
    aprovacao_contas: 'Aprovação de contas',
    outro: 'Outro',
};

export const STATUS_DO_ATO: Record<string, string> = {
    rascunho: 'Rascunho',
    em_preparacao: 'Em preparação',
    em_revisao: 'Em revisão',
    aguardando_assinatura: 'Aguardando assinatura',
    assinado: 'Assinado',
    aguardando_registro: 'Aguardando registro',
    registrado: 'Registrado',
    concluido: 'Concluído',
    cancelado: 'Cancelado',
};

/** Os 8 estados do workflow, na ordem. `cancelado` fica fora — é um desvio. */
export const FLUXO_DO_ATO: StatusAto[] = [
    'rascunho',
    'em_preparacao',
    'em_revisao',
    'aguardando_assinatura',
    'assinado',
    'aguardando_registro',
    'registrado',
    'concluido',
];

export const PAPEIS_DE_DOCUMENTO: { valor: PapelDocumento; rotulo: string; ajuda: string }[] = [
    {
        valor: 'minuta',
        rotulo: 'Minuta',
        ajuda: 'Vincule um Documento do módulo Documentos (editável, com OnlyOffice, PDF e assinatura) ou envie um arquivo externo pronto (Word/PDF, só leitura).',
    },
    { valor: 'assinado', rotulo: 'Assinado', ajuda: 'O documento com as assinaturas das partes.' },
    { valor: 'registrado', rotulo: 'Registrado', ajuda: 'A via registrada no órgão — exigida para validar o registro.' },
    { valor: 'anexo', rotulo: 'Anexos', ajuda: 'Documentos de apoio (procurações, certidões, protocolos).' },
];

export const TIPOS_DE_ALTERACAO: { valor: TipoAlteracao; rotulo: string; descricao: string }[] = [
    { valor: 'razao_social', rotulo: 'Razão social', descricao: 'Muda a razão social na Parte da sociedade.' },
    { valor: 'nome_fantasia', rotulo: 'Nome fantasia', descricao: 'Muda o nome fantasia na Parte da sociedade.' },
    { valor: 'endereco', rotulo: 'Endereço', descricao: 'Muda a sede na Parte da sociedade (campos em branco não são apagados).' },
    { valor: 'objeto_social', rotulo: 'Objeto social', descricao: 'Muda o objeto social da sociedade.' },
    { valor: 'capital', rotulo: 'Capital', descricao: 'Capital social, integralizado, quotas e valor nominal.' },
    { valor: 'quadro_societario', rotulo: 'Quadro societário', descricao: 'A lista COMPLETA de sócios após o ato — deve fechar em 100%.' },
    { valor: 'administracao', rotulo: 'Administração', descricao: 'A lista COMPLETA de administradores após o ato.' },
    { valor: 'outro', rotulo: 'Outro (descritivo)', descricao: 'Texto livre — nada é aplicado automaticamente.' },
];

export const ROTULO_DA_ALTERACAO: Record<TipoAlteracao, string> = TIPOS_DE_ALTERACAO.reduce(
    (mapa, item) => ({ ...mapa, [item.valor]: item.rotulo }),
    {} as Record<TipoAlteracao, string>
);

/** Papéis derivados da pessoa, na ordem que o backend devolve. */
export const PAPEIS_DA_PESSOA: { valor: PapelDaPessoa; rotulo: string }[] = [
    { valor: 'socio', rotulo: 'Sócio' },
    { valor: 'administrador', rotulo: 'Administrador' },
    { valor: 'diretor', rotulo: 'Diretor' },
    { valor: 'conselheiro', rotulo: 'Conselheiro' },
    { valor: 'representante', rotulo: 'Representante' },
    { valor: 'procurador', rotulo: 'Procurador' },
];

export const ROTULO_DO_PAPEL: Record<PapelDaPessoa, string> = PAPEIS_DA_PESSOA.reduce(
    (mapa, item) => ({ ...mapa, [item.valor]: item.rotulo }),
    {} as Record<PapelDaPessoa, string>
);

/** Rótulos dos eventos da trilha do ato (`AtoEvento::tipo_evento`). */
export const TIPOS_DE_EVENTO: Record<string, string> = {
    criado: 'Ato criado',
    transicao: 'Mudança de status',
    cancelado: 'Ato cancelado',
    validado: 'Registro validado',
    documento_anexado: 'Documento anexado',
    minuta_vinculada: 'Minuta vinculada',
    documento_removido: 'Documento removido',
    alteracao_removida: 'Alteração removida',
};

export const TIPOS_DE_OBRIGACAO: Record<TipoObrigacao, string> = {
    aprovacao_contas: 'Aprovação de contas',
    ago_reuniao_socios: 'AGO / Reunião de sócios',
    assembleia: 'Assembleia',
    reuniao_conselho: 'Reunião de conselho',
    renovacao_mandato: 'Renovação de mandato',
    integralizacao_capital: 'Integralização de capital',
    arquivamento_ato: 'Arquivamento de ato',
    demonstracoes_financeiras: 'Demonstrações financeiras',
    personalizada: 'Personalizada',
};

export const STATUS_DA_OBRIGACAO: Record<StatusObrigacao, string> = {
    pendente: 'Pendente',
    em_andamento: 'Em andamento',
    concluida: 'Concluída',
    cancelada: 'Cancelada',
};

export const CRITICIDADES: Record<Criticidade, string> = {
    vencida: 'Vencida',
    critica: 'Crítica',
    atencao: 'Atenção',
    normal: 'Normal',
    sem_prazo: 'Sem prazo',
    nenhuma: 'Encerrada',
};

export const RECORRENCIAS: Record<Recorrencia, string> = {
    nenhuma: 'Não se repete',
    mensal: 'Mensal',
    bimestral: 'Bimestral',
    trimestral: 'Trimestral',
    semestral: 'Semestral',
    anual: 'Anual',
};

export const PERIODICIDADES: Record<Periodicidade, string> = {
    mensal: 'Mensal',
    bimestral: 'Bimestral',
    trimestral: 'Trimestral',
    semestral: 'Semestral',
    anual: 'Anual',
};

/**
 * A cor da criticidade, num lugar só: a badge da lista, o ponto do calendário e
 * o cabeçalho do detalhe têm de concordar. `nenhuma`/`null` não pinta nada —
 * quem chama decide se mostra a badge (a lista não mostra).
 */
export const COR_DA_CRITICIDADE: Record<Criticidade, string> = {
    vencida: 'bg-destructive/10 text-destructive',
    critica: 'bg-orange-500/10 text-orange-600 dark:text-orange-400',
    atencao: 'bg-warning/10 text-warning',
    normal: 'bg-muted text-muted-foreground',
    // Neutra de propósito: obrigação sem prazo é trabalho a fazer, não urgência.
    sem_prazo: 'bg-muted text-muted-foreground',
    nenhuma: 'bg-muted text-muted-foreground',
};

/** O ponto do calendário — a mesma escala, preenchida em vez de tingida. */
export const PONTO_DA_CRITICIDADE: Record<Criticidade, string> = {
    vencida: 'bg-destructive',
    critica: 'bg-orange-500',
    atencao: 'bg-warning',
    normal: 'bg-muted-foreground/50',
    // Nunca aparece na grade (sem data não há dia), mas o mapa é total.
    sem_prazo: 'bg-muted-foreground/25',
    nenhuma: 'bg-muted-foreground/25',
};

/** Da mais urgente para a menos — o ponto do dia mostra a pior do dia. */
export const ORDEM_DA_CRITICIDADE: Criticidade[] = ['vencida', 'critica', 'atencao', 'normal', 'sem_prazo', 'nenhuma'];

/** Rótulos da trilha da obrigação (`ObrigacaoEvento::tipo_evento`). */
export const TIPOS_DE_EVENTO_DA_OBRIGACAO: Record<string, string> = {
    criada: 'Obrigação criada',
    atualizada: 'Dados alterados',
    status_alterado: 'Mudança de status',
    checklist_item_concluido: 'Item concluído',
    checklist_item_reaberto: 'Item reaberto',
    checklist_alterado: 'Checklist alterado',
    responsavel_alterado: 'Responsável alterado',
    ato_vinculado: 'Ato vinculado',
    // C4, critério 14: o lado da obrigação da trilha quando o ato que a cumpre é validado.
    ato_concluido: 'Ato vinculado concluído',
    documento_vinculado: 'Documento vinculado',
    documento_removido: 'Documento desvinculado',
    concluida: 'Obrigação concluída',
    cancelada: 'Obrigação cancelada',
    comentario: 'Comentário',
};

/** O mínimo que o backend exige em todo campo de motivo (`ObrigacaoService`). */
export const MOTIVO_MINIMO = 5;

export const MESES = [
    { valor: '01', rotulo: 'Janeiro' },
    { valor: '02', rotulo: 'Fevereiro' },
    { valor: '03', rotulo: 'Março' },
    { valor: '04', rotulo: 'Abril' },
    { valor: '05', rotulo: 'Maio' },
    { valor: '06', rotulo: 'Junho' },
    { valor: '07', rotulo: 'Julho' },
    { valor: '08', rotulo: 'Agosto' },
    { valor: '09', rotulo: 'Setembro' },
    { valor: '10', rotulo: 'Outubro' },
    { valor: '11', rotulo: 'Novembro' },
    { valor: '12', rotulo: 'Dezembro' },
];

// -------------------------------------------------------------- formatação

export const somenteDigitos = (valor: string): string => valor.replace(/\D/g, '');

export const mascararCnpj = (valor: string): string => {
    const digitos = somenteDigitos(valor).slice(0, 14);
    if (digitos.length <= 2) return digitos;
    if (digitos.length <= 5) return `${digitos.slice(0, 2)}.${digitos.slice(2)}`;
    if (digitos.length <= 8) return `${digitos.slice(0, 2)}.${digitos.slice(2, 5)}.${digitos.slice(5)}`;
    if (digitos.length <= 12)
        return `${digitos.slice(0, 2)}.${digitos.slice(2, 5)}.${digitos.slice(5, 8)}/${digitos.slice(8)}`;
    return `${digitos.slice(0, 2)}.${digitos.slice(2, 5)}.${digitos.slice(5, 8)}/${digitos.slice(8, 12)}-${digitos.slice(12)}`;
};

/** CNPJ (14 dígitos) ou CPF (11) — as Partes guardam os dois formatos. */
export const mascararDocumento = (valor: string | null | undefined): string => {
    if (!valor) return '—';
    const digitos = somenteDigitos(valor);
    if (digitos.length === 11) {
        return `${digitos.slice(0, 3)}.${digitos.slice(3, 6)}.${digitos.slice(6, 9)}-${digitos.slice(9)}`;
    }
    if (digitos.length === 14) return mascararCnpj(digitos);
    return valor;
};

export const formatarMoeda = (valor: string | number | null | undefined): string => {
    if (valor === null || valor === undefined || valor === '') return '—';
    const numero = typeof valor === 'number' ? valor : Number(valor);
    if (Number.isNaN(numero)) return '—';
    return numero.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
};

/** Máscara BRL de digitação: "123456" → "1.234,56". */
export const mascararMoeda = (valor: string): string => {
    const digitos = somenteDigitos(valor).slice(0, 15);
    if (!digitos) return '';
    const numero = Number(digitos) / 100;
    return numero.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
};

/** O inverso da máscara BRL — o número que vai no corpo da requisição. */
export const moedaParaNumero = (valor: string): number | undefined => {
    const digitos = somenteDigitos(valor);
    if (!digitos) return undefined;
    return Number(digitos) / 100;
};

/**
 * O inverso de `mascararMoeda` no sentido contrário: um valor já salvo (ex.:
 * `"1500.00"` vindo do backend) vira o texto mascarado do campo de edição
 * (`"1.500,00"`). Sem isto, abrir "Editar" com um valor existente mostraria o
 * campo vazio até o usuário digitar de novo.
 */
export const numeroParaMascara = (valor: string | number | null | undefined): string => {
    if (valor === null || valor === undefined || valor === '') return '';
    const numero = typeof valor === 'number' ? valor : Number(valor);
    if (Number.isNaN(numero)) return '';
    return numero.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
};

/**
 * Um percentual salvo (`"33.3333"`) como texto editável (`"33,3333"`) — sem
 * separador de milhar, para o campo aceitar de volta o que exibe.
 */
export const numeroParaCampoPercentual = (valor: string | number | null | undefined): string => {
    if (valor === null || valor === undefined || valor === '') return '';
    const numero = typeof valor === 'number' ? valor : Number(valor);
    if (Number.isNaN(numero)) return '';
    return numero.toLocaleString('pt-BR', { maximumFractionDigits: 4, useGrouping: false });
};

export const formatarPercentual = (valor: string | number | null | undefined): string => {
    if (valor === null || valor === undefined || valor === '') return '—';
    const numero = typeof valor === 'number' ? valor : Number(valor);
    if (Number.isNaN(numero)) return '—';
    // Até 4 casas, sem zeros à direita inúteis: 33,3333% e 50%.
    return `${numero.toLocaleString('pt-BR', { maximumFractionDigits: 4 })}%`;
};

/**
 * O percentual do rótulo de uma aresta do organograma: `"70.0000"` → `70%`,
 * `"33.3333"` → `33,33%`.
 *
 * Duas casas, não quatro: o rótulo é escrito por cima da linha, e num grafo com
 * dezenas de arestas `33,3333%` empurra as caixas para longe e sobrepõe o
 * vizinho. Onde o número precisa ser exato (o painel de participações, a ficha)
 * continua valendo `formatarPercentual`.
 */
export const formatarPercentualCurto = (valor: string | number | null | undefined): string => {
    if (valor === null || valor === undefined || valor === '') return '—';
    const numero = typeof valor === 'number' ? valor : Number(valor);
    if (Number.isNaN(numero)) return '—';
    return `${numero.toLocaleString('pt-BR', { maximumFractionDigits: 2 })}%`;
};

/** Data `YYYY-MM-DD` do backend em `DD/MM/AAAA`, sem passar por fuso. */
export const formatarData = (valor: string | null | undefined): string => {
    if (!valor) return '—';
    const [data] = valor.split('T');
    const partes = data.split('-');
    if (partes.length !== 3) return valor;
    return `${partes[2]}/${partes[1]}/${partes[0]}`;
};

/**
 * O prazo de uma obrigação societária como a tela o escreve.
 *
 * Um "—" não serve numa coluna chamada Prazo/Vencimento: ele é o mesmo traço
 * que a tela usa para "vazio" em toda parte, e o leitor não sabe se a data
 * falta por cadastro incompleto ou porque a obrigação não tem prazo. Dizer
 * "Sem prazo definido" responde a pergunta de uma vez.
 */
export const formatarPrazo = (valor: string | null | undefined): string =>
    valor ? formatarData(valor) : 'Sem prazo definido';

/** ISO-8601 do backend em `DD/MM/AAAA HH:MM` (a trilha do ato tem hora). */
export const formatarDataHora = (valor: string | null | undefined): string => {
    if (!valor) return '—';
    const data = new Date(valor);
    if (Number.isNaN(data.getTime())) return valor;
    return data.toLocaleString('pt-BR', {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
};

export const formatarTamanho = (bytes: number | null | undefined): string => {
    if (!bytes && bytes !== 0) return '—';
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(0)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
};

export const hojeISO = (): string => {
    const agora = new Date();
    const mes = String(agora.getMonth() + 1).padStart(2, '0');
    const dia = String(agora.getDate()).padStart(2, '0');
    return `${agora.getFullYear()}-${mes}-${dia}`;
};

/** O mês corrente como `AAAA-MM` — o parâmetro `?calendario` do backend. */
export const mesAtualISO = (): string => hojeISO().slice(0, 7);

/**
 * Dias inteiros entre hoje e uma data `AAAA-MM-DD` (positivo no futuro,
 * negativo no passado, 0 hoje).
 *
 * As duas datas viram UTC a partir das PARTES da string. `new Date('2026-09-03')`
 * é meia-noite UTC, que num fuso a oeste é o dia anterior em horário local — a
 * conta erraria por um dia exatamente na borda que decide "vence hoje".
 */
export const diasAte = (data: string | null | undefined): number | null => {
    if (!data) return null;
    const partes = data.split('T')[0].split('-').map(Number);
    if (partes.length !== 3 || partes.some(Number.isNaN)) return null;
    const alvo = Date.UTC(partes[0], partes[1] - 1, partes[2]);
    const agora = new Date();
    const hoje = Date.UTC(agora.getFullYear(), agora.getMonth(), agora.getDate());
    return Math.round((alvo - hoje) / 86_400_000);
};

/** "vence hoje" · "faltam 12 dias" · "vencida há 3 dias". */
export const prazoRelativo = (data: string | null | undefined): string | null => {
    const dias = diasAte(data);
    if (dias === null) return null;
    if (dias === 0) return 'vence hoje';
    if (dias === 1) return 'falta 1 dia';
    if (dias > 1) return `faltam ${dias} dias`;
    if (dias === -1) return 'vencida há 1 dia';
    return `vencida há ${Math.abs(dias)} dias`;
};


/**
 * O nome que se mostra de uma Parte.
 *
 * Quando o backend manda `nome` (o `Parte::nomeExibicao()` do model), ele
 * manda: as duas colunas TROCAM de papel conforme o tipo — numa PF o nome
 * completo mora em `nome_fantasia` e `razao_social` é o apelido; numa PJ é o
 * contrário. O fallback local repete essa regra para os objetos que não trazem
 * `nome` (a busca de Partes do módulo antigo, por exemplo).
 */
export const nomeDaParte = (
    parte:
        | { tipo?: 'pf' | 'pj'; razao_social?: string | null; nome_fantasia?: string | null; nome?: string | null }
        | null
        | undefined
): string => {
    if (!parte) return 'Sem nome';
    if (parte.nome) return parte.nome;
    const porTipo = parte.tipo === 'pf'
        ? parte.nome_fantasia || parte.razao_social
        : parte.razao_social || parte.nome_fantasia;
    return porTipo || 'Sem nome';
};

/** Rótulo do exercício social gravado como `MM-DD`. */
export const formatarExercicio = (mmdd: string | null | undefined): string => {
    if (!mmdd) return '—';
    const [mes, dia] = mmdd.split('-');
    return dia && mes ? `${dia}/${mes}` : mmdd;
};

/**
 * Competência das obrigações societárias, pronta para exibição.
 *
 * O motor grava `AAAA` ou `AAAA-MM` para a maioria dos tipos, mas para
 * `renovacao_mandato` sufixa com `/adm{id}` — o id do administrador cujo
 * mandato gerou a obrigação, necessário para que dois administradores com
 * mandato terminando no mesmo mês virem duas obrigações em vez de uma. Esse
 * id é um detalhe interno do motor, não algo que o usuário deva ver: esta
 * função devolve só a parte `AAAA`/`AAAA-MM`, e é só para exibição — o valor
 * cru continua sendo o que a tela usa como filtro, chave ou envia ao backend.
 */
export const formatarCompetencia = (competencia: string | null): string => {
    if (!competencia) return '';
    return competencia.replace(/\/adm\d+$/, '');
};

// ------------------------------------------------------- mensagens de erro

/**
 * A mensagem do backend **mais** o dado que só o corpo do 422 carrega.
 *
 * O módulo mostra o texto do backend como veio — ele escreve em pt-BR e diz o
 * caminho certo. Mas três erros mandam no corpo um número que a frase não
 * repete, e é justamente o número que resolve o problema do usuário:
 *
 * - `quadro_nao_fecha` → `soma`: "não fecha em 100%" sem dizer em quanto fecha
 *   obriga o usuário a somar as linhas na mão.
 * - `versao_base_desatualizada` → `versao_vigente`: qual versão passou na
 *   frente.
 * - `data_registro_retroativa` → `vigente_desde`/`versao_numero`: a data-limite
 *   a partir da qual o registro é aceito.
 * - `data_registro_futura` → `data_registro`/`hoje`: a data que o ato tem e a de
 *   hoje, para o usuário ver o ano digitado errado.
 *
 * O que a função acrescenta é sempre o DADO, nunca uma reescrita da mensagem.
 */
export const detalharErro = (erro: ErroApi): string => {
    const dados = erro.dados ?? {};

    if (erro.codigo === 'quadro_nao_fecha' && dados.soma !== undefined && dados.soma !== null) {
        return `${erro.message} Soma atual: ${formatarPercentual(dados.soma as string)}.`;
    }

    if (erro.codigo === 'versao_base_desatualizada') {
        const vigente = dados.versao_vigente as
            | { numero?: number; rotulo?: string; vigente_desde?: string | null }
            | null
            | undefined;
        if (!vigente) return `${erro.message} A sociedade ainda não tem versão vigente.`;
        const rotulo = vigente.rotulo || (vigente.numero ? `V${vigente.numero}` : 'a mais recente');
        const desde = vigente.vigente_desde ? ` (em vigor desde ${formatarData(vigente.vigente_desde)})` : '';
        return `${erro.message} A vigente agora é a ${rotulo}${desde}.`;
    }

    if (erro.codigo === 'data_registro_futura' && dados.data_registro) {
        return `${erro.message} O ato está datado em ${formatarData(dados.data_registro as string)}${
            dados.hoje ? `, e hoje é ${formatarData(dados.hoje as string)}` : ''
        }.`;
    }

    if (erro.codigo === 'data_registro_retroativa' && dados.vigente_desde) {
        const numero = dados.versao_numero ? `V${dados.versao_numero}` : 'a versão vigente';
        return `${erro.message} ${numero} está em vigor desde ${formatarData(dados.vigente_desde as string)}.`;
    }

    if (erro.codigo === 'resposta_ia_invalida' && Array.isArray(dados.erros) && dados.erros.length > 0) {
        return `${erro.message} Detalhe: ${(dados.erros as string[])[0]}.`;
    }

    return erro.message;
};

/** O texto de um erro qualquer para o toast — `ErroApi` ganha o detalhamento. */
export const mensagemDeErro = (erro: unknown, padrao: string): string =>
    erro instanceof ErroApi ? detalharErro(erro) : padrao;

// ------------------------------------------------------- geração com IA (C1, C2)

/**
 * A chave de uma entrada do catálogo (`config/societario_documentos.php`,
 * C5) — sempre uma `chave` vinda de `GET societario/catalogo-documentos`
 * (`getCatalogoDocumentos`, mais abaixo), nunca uma lista fixa aqui: quem
 * decide quais tipos existem é o catálogo, não este arquivo.
 */
export type TipoDocumentoIa = string;

export interface CampoDeliberacaoIa {
    nome: string;
    rotulo: string;
    tipo: 'data' | 'texto' | 'texto_longo' | 'booleano' | 'numero' | 'moeda' | 'percentual' | 'selecao';
    obrigatorio: boolean;
    opcoes?: Record<string, string>;
}

/** Um item de `alteracoes` — mesmo contrato de `dados_depois` da fatia A (Alteracao). */
export interface AlteracaoProposta {
    tipo: TipoAlteracao;
    dados_depois: Record<string, unknown>;
}

export type StatusGeracaoIa = 'valida' | 'invalida' | 'aprovada';
export type BaseDocumentalIa = 'texto_extraido' | 'documento_enviado' | 'somente_estruturado';

/** Rótulo de `base_documental` — o que serviu de documento-base nesta geração. */
export const ROTULO_DA_BASE_DOCUMENTAL: Record<BaseDocumentalIa, string> = {
    texto_extraido: 'o texto do contrato vigente, extraído do documento registrado',
    documento_enviado: 'o arquivo do contrato vigente, lido diretamente pela IA',
    somente_estruturado: 'somente os dados estruturados da sociedade (não há documento-base)',
};

/** `GET/POST .../geracoes` — o formato de `GeracaoIaController::resumo()`. */
export interface GeracaoIa {
    id: number;
    sociedade_id: number;
    ato_id: number | null;
    versao_base_id: number | null;
    acao: string;
    tipo_documento: string;
    instrucao: string;
    deliberacao: Record<string, unknown> | null;
    status: StatusGeracaoIa;
    modelo: string | null;
    base_documental: BaseDocumentalIa;
    resposta_crua: string | null;
    alteracoes: AlteracaoProposta[] | null;
    minuta_html: string | null;
    pendencias: string[] | null;
    erros: string[] | null;
    ia_consumo_id: number | null;
    gerada_por: number | null;
    aprovada_em: string | null;
    aprovada_por: number | null;
    regenerada_de_id: number | null;
    /** Só presente quando a geração nasceu de "Gerar documentos" numa obrigação (C4). */
    obrigacao_id?: number | null;
    criado_em: string | null;
}

/** POST sociedades/{sociedade}/geracoes — a chamada única do C1 (§22). */
export const gerarPropostaIa = (
    sociedadeId: number,
    dados: { tipo_documento: TipoDocumentoIa; instrucao: string; deliberacao?: Record<string, unknown> }
) =>
    pedir<{ message: string; geracao: GeracaoIa }>(`/sociedades/${sociedadeId}/geracoes`, {
        method: 'POST',
        body: JSON.stringify(dados),
    });

export const getGeracaoIa = (id: number) => pedir<{ geracao: GeracaoIa }>(`/geracoes/${id}`);

/**
 * `ato_id` omitido cria um ato novo em rascunho; informado, aplica a geração
 * ao ato em rascunho já aberto (entrada de dentro do ato — critério C1).
 */
export const aprovarGeracaoIa = (id: number, atoId?: number | null) =>
    pedir<{ message: string; ato_id: number; geracao: GeracaoIa }>(`/geracoes/${id}/aprovar`, {
        method: 'POST',
        body: JSON.stringify(atoId ? { ato_id: atoId } : {}),
    });

/** A geração anterior nunca é tocada (critério 6) — regenerar só cria uma linha nova. */
export const regenerarGeracaoIa = (
    id: number,
    dados: { instrucao: string; deliberacao?: Record<string, unknown> | null }
) =>
    pedir<{ message: string; geracao: GeracaoIa }>(`/geracoes/${id}/regenerar`, {
        method: 'POST',
        body: JSON.stringify(dados),
    });

// ---------------------------------------------------------- catálogo (C5)

/** Uma entrada do catálogo (`config/societario_documentos.php`) pela rota — nunca copiada à mão. */
export interface ItemDoCatalogoDeDocumentos {
    chave: string;
    rotulo: string;
    tipo_ato: string | null;
    campos_deliberacao: CampoDeliberacaoIa[];
}

/**
 * `GET societario/catalogo-documentos` (C5, §16.2) — a fonte única do
 * catálogo. `InstrucaoIaForm` ("Nova Alteração com IA", C1) lê daqui e
 * filtra pelas entradas com `tipo_ato === 'alteracao_contratual'` — as
 * únicas que fazem sentido para instrução livre sobre o contrato vigente; as
 * demais são atas e só existem no fluxo de "Gerar documentos" da obrigação.
 *
 * O modal "Gerar documentos" da obrigação (C4) não precisa desta rota: `GET
 * obrigacoes/{o}/documentos-disponiveis` já resolve o tipo certo PARA aquela
 * obrigação (inclusive o caso `ago_reuniao_socios`, que depende do tipo
 * societário) e devolve os `campos_deliberacao` prontos — repetir a
 * resolução aqui seria a mesma duplicação que esta rota existe para evitar.
 */
export const getCatalogoDocumentos = () =>
    pedir<{ catalogo: ItemDoCatalogoDeDocumentos[] }>('/catalogo-documentos');

// ---------------------------------------------------- documentos por obrigação (C4)

/**
 * `GET obrigacoes/{o}/documentos-disponiveis` — o tipo de documento que ESTA
 * obrigação produz (resolvido pelo `tipo` dela, ver
 * `GeracaoDocumentoIaService::tipoDocumentoDaObrigacao()`) e os
 * `campos_deliberacao` do catálogo que faltam preencher. `disponivel: false`
 * quando o tipo da obrigação não tem documento correspondente (ex.:
 * `reuniao_conselho`, `personalizada`) — `message` já explica o porquê e o
 * caminho (cadastrar o ato à mão).
 */
export interface DocumentosDisponiveisDaObrigacao {
    disponivel: boolean;
    tipo_documento: string | null;
    rotulo?: string;
    campos_deliberacao?: CampoDeliberacaoIa[];
    message?: string;
    /**
     * A geração sempre parte da versão societária vigente (herdado de
     * `propor()`, §22) — `exige_versao_vigente` é sempre `true` quando
     * `disponivel`; o que varia por sociedade é `tem_versao_vigente`.
     * `impedimento` vem preenchido com o mesmo código e a mesma mensagem que
     * a geração lançaria (`GeracaoIaException::semVersaoVigente()`), só que
     * ANTES do formulário em vez de depois de preenchê-lo.
     */
    exige_versao_vigente?: boolean;
    tem_versao_vigente?: boolean;
    impedimento?: { codigo: string; message: string } | null;
}

export const getDocumentosDisponiveisDaObrigacao = (obrigacaoId: number) =>
    pedir<DocumentosDisponiveisDaObrigacao>(`/obrigacoes/${obrigacaoId}/documentos-disponiveis`);

/**
 * `POST obrigacoes/{o}/gerar-documentos` (C4, critério 13). Diferente do C1:
 * aqui não há parada para revisão — o tipo já vem fixado pela obrigação (sem
 * instrução livre) e as atas que este caminho cobre não propõem alterações
 * estruturadas, então `propor()` e `aprovar()` rodam em sequência no backend.
 * A resposta já traz o `ato_id` pronto, em `rascunho`, vinculado a
 * `obrigacoes_societarias.ato_id` — a tela só precisa navegar para ele. 422
 * possível: `deliberacao_incompleta` (a própria `message` já nomeia os
 * campos que faltam), `tipo_obrigacao_sem_documento`.
 */
export const gerarDocumentosDaObrigacao = (obrigacaoId: number, dados: { deliberacao: Record<string, unknown> }) =>
    pedir<{
        message: string;
        tipo_documento: string;
        geracao_id: number;
        ato_id: number;
        /**
         * Vazio na esmagadora maioria das vezes. Quando não estiver, a IA
         * propôs alteração da posição societária (tipo aqui) num caminho sem
         * parada para revisão — ela NÃO foi registrada como
         * `AlteracaoSocietaria`. O texto que orienta o que fazer está no
         * evento do ato (`GET atos/{id}` → `eventos`), não aqui.
         */
        alteracoes_ignoradas: string[];
        obrigacao: ObrigacaoResumo;
    }>(`/obrigacoes/${obrigacaoId}/gerar-documentos`, { method: 'POST', body: JSON.stringify(dados) });
