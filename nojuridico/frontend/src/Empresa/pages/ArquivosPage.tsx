import { useState, useEffect, useCallback, useMemo, useRef, type ReactNode } from 'react';
import ReactDOM from 'react-dom';
import { useNavigate, useLocation } from 'react-router-dom';
import {
    Search, FolderPlus, Upload, Eye, FileText, Folder as FolderIcon, Archive as ArchiveIcon,
    X, FileDown, Calendar, History, TrendingUp, ExternalLink, ChevronRight, ChevronLeft, PlusCircle,
    Clock, ShieldAlert, AlertCircle, AlertTriangle, Trash2, Edit, Plus, RefreshCw, CheckCircle, XCircle, Send, Loader2, MoreVertical, Link2, CheckSquare, Pencil, Save, ChevronDown, ChevronUp, FileSignature, FileCheck2, Mail, Lock, Users, Wallet, Banknote, PanelLeftClose, PanelLeftOpen, Tag as TagIcon, Bot, Inbox
} from 'lucide-react';
import Select from 'react-select';
import { useHabilidade } from '../hooks/useHabilidade';
import { useTags, type Tag as TagType } from '../hooks/useTags';
import * as XLSX from 'xlsx';
import PdfSignaturePositioner from '../components/PdfSignaturePositioner';
import OperacaoCategoriaCombobox from '../components/OperacaoCategoriaCombobox';
import TagChip from '../components/TagChip';
import TagsMultiSelect from '../components/TagsMultiSelect';
import { ObrigacoesCard } from '../components/ObrigacoesCard';
import DocumentViewer from '../components/DocumentViewer';
import DocumentEditor from '../components/DocumentEditor';
import PerguntarDocumentoPanel from '../components/PerguntarDocumentoPanel';
import { MetricCard } from '../../components/ui/metric-card';
import { PageHeader } from '../../components/shell/PageHeader';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { cn } from '../../lib/utils';
import { toast } from 'sonner';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

/** Como cada regra de contagem de prazo é lida na revisão do envio. */
const AR_PRAZO_REGRA_LABEL: Record<string, string> = {
    contado_envio: 'Dias a partir do envio',
    contado_entrega: 'Dias a partir da entrega',
    contado_abertura: 'Dias a partir da abertura',
    data_fixa: 'Data fixa',
};

/** Uma linha "rótulo + valor" da etapa de revisão do envio de notificação. */
const LinhaRevisao = ({ label, children }: { label: string; children: ReactNode }) => (
    <div className="py-2.5 border-b border-border last:border-b-0">
        <p className="text-[10px] font-bold text-muted-foreground uppercase tracking-widest mb-1">{label}</p>
        <div className="text-sm text-foreground break-words">{children}</div>
    </div>
);

interface Pasta {
    id: number;
    nome: string;
    cor: string | null;
    pasta_pai_id: number | null;
    documentos_count: number;
    sigilosa?: boolean;
}

interface AcessoPasta {
    id: number;
    tipo: 'grupo' | 'usuario';
    nome: string;
    grupo_id: number | null;
    user_id: number | null;
}

interface Parte {
    id: number;
    nome_fantasia: string | null;
    razao_social: string | null;
    tipo: string;
    documento: string | null;
    email?: string | null;
    telefone?: string | null;
    representante_legal_nome?: string | null;
    email_representante?: string | null;
    telefone_representante?: string | null;
    conjuge?: boolean;
    conjuge_nome?: string | null;
    conjuge_documento?: string | null;
    conjuge_telefone?: string | null;
    conjuge_email?: string | null;
}

interface DocumentoParte {
    id: number;
    parte_id: number;
    papel: string;
    parte: Parte;
}

interface Historico {
    id: number;
    acao: string;
    detalhes: string | null;
    user_nome: string | null;
    created_at: string;
}

interface Documento {
    id: number;
    titulo: string;
    descricao: string | null;
    status: string;
    tipo_arquivo: string | null;
    arquivo_path: string | null;
    conteudo_html?: string | null;
    valor_contrato: string | null;
    data_vencimento: string | null;
    tipo_operacao: string | null;
    indice_reajuste: string | null;
    prazo_meses: number | null;
    financeiro_direcao: 'a_receber' | 'a_pagar' | null;
    financeiro_status: 'em_aberto' | 'concluido' | null;
    financeiro_liquidado_em: string | null;
    risco_ativo: boolean;
    risco_texto: string | null;
    possui_clausula_sensivel: boolean;
    notas_clausula_sensivel: string | null;
    versao: number;
    created_at: string;
    updated_at: string;
    pasta?: { id: number; nome: string; cor: string | null } | null;
    criado_por?: { id: number; name: string } | null;
    partes: DocumentoParte[];
    // Ajustes 09/26 (prioridade especial): tags do documento, já vêm prontas
    // na listagem (ver TagController/DocumentoController no backend).
    tags?: TagType[];
    modelo?: {
        id: number;
        nome: string;
        partes_labels?: Record<string, string> | null;
    } | null;
    historicos?: Historico[];
    contrato?: {
        id: number;
        nome: string;
        modelo_id?: number;
        modelo?: {
            id: number;
            nome: string;
            campos?: Array<{
                id: number;
                variavel: string;
                label: string;
                ordem: number;
            }>;
        };
    } | null;
    assinatura?: {
        status: string;
        enviado_em: string | null;
        assinado_em: string | null;
        signatarios: Array<{ id: string; nome: string; email: string; status: string }>;
    } | null;
    vinculos?: Array<{
        id: number;
        documento_vinculado: {
            id: number;
            titulo: string;
            status: string;
            tipo_arquivo: string;
        };
    }>;
}

const statusConfig: Record<string, { label: string; color: string; bg: string }> = {
    rascunho: { label: 'Rascunho', color: 'text-gray-500', bg: 'bg-gray-100' },
    em_revisao: { label: 'Em Revisão', color: 'text-amber-600', bg: 'bg-amber-50' },
    revisado: { label: 'Revisado', color: 'text-teal-600', bg: 'bg-teal-50' },
    enviado_assinatura: { label: 'Assinatura', color: 'text-blue-600', bg: 'bg-blue-50' },
    assinado: { label: 'Assinado', color: 'text-green-600', bg: 'bg-green-50' },
    em_execucao: { label: 'Em Execução', color: 'text-indigo-600', bg: 'bg-indigo-50' },
    finalizado: { label: 'Finalizado', color: 'text-slate-600', bg: 'bg-slate-100' },
    rescindido: { label: 'Rescindido', color: 'text-red-600', bg: 'bg-red-50' },
    cancelado: { label: 'Cancelado', color: 'text-primary', bg: 'bg-primary/5' },
    expirado: { label: 'Expirado', color: 'text-rose-600', bg: 'bg-rose-50' },
};

// Calcula a "Próxima Ação" sugerida pra um documento, derivada só do status (+ vencimento
// quando em execução). Puramente client-side — não depende de nenhum campo novo do backend.
function calcularProximaAcao(doc: { status: string; data_vencimento: string | null }): { label: string; tone: 'destructive' | 'warning' | 'muted' } {
    switch (doc.status) {
        case 'rascunho':
            return { label: 'Enviar para revisão', tone: 'muted' };
        case 'em_revisao':
            return { label: 'Revisar e aprovar', tone: 'warning' };
        case 'revisado':
            return { label: 'Enviar para assinatura', tone: 'warning' };
        case 'enviado_assinatura':
            return { label: 'Aguardando assinatura', tone: 'muted' };
        case 'assinado':
            return { label: 'Iniciar execução', tone: 'muted' };
        case 'em_execucao': {
            if (doc.data_vencimento) {
                const hoje = new Date();
                hoje.setHours(0, 0, 0, 0);
                const dateStr = doc.data_vencimento.includes('T') ? doc.data_vencimento : doc.data_vencimento + 'T00:00:00';
                const vencimento = new Date(dateStr);
                vencimento.setHours(0, 0, 0, 0);
                const diffDias = Math.round((vencimento.getTime() - hoje.getTime()) / (1000 * 60 * 60 * 24));
                if (diffDias < 0) {
                    return { label: `Vencido há ${Math.abs(diffDias)}d`, tone: 'destructive' };
                }
                if (diffDias <= 30) {
                    return { label: `Vencimento em ${diffDias}d`, tone: 'warning' };
                }
            }
            return { label: 'Acompanhar execução', tone: 'muted' };
        }
        case 'finalizado':
        case 'rescindido':
        case 'cancelado':
        case 'expirado':
            return { label: '—', tone: 'muted' };
        default:
            return { label: '—', tone: 'muted' };
    }
}

// Dropdown de ações de uma pasta (raiz ou subpasta). Portalizado pro <body> com
// posição calculada via getBoundingClientRect — o menu antigo era absolute dentro
// do painel de pastas (que tem overflow-y-auto pra rolar a lista), então ficava
// cortado/escondido atrás do próprio botão de ações sempre que não cabia dentro
// da área visível do painel.
function FolderActionsMenu({ open, onToggle, onClose, children }: { open: boolean; onToggle: () => void; onClose: () => void; children: React.ReactNode }) {
    const btnRef = useRef<HTMLButtonElement>(null);
    const menuRef = useRef<HTMLDivElement>(null);
    const [pos, setPos] = useState<{ top: number; right: number } | null>(null);

    useEffect(() => {
        if (open && btnRef.current) {
            const rect = btnRef.current.getBoundingClientRect();
            setPos({ top: rect.bottom + 4, right: window.innerWidth - rect.right });
        } else {
            setPos(null);
        }
    }, [open]);

    useEffect(() => {
        if (!open) return;
        const handlePointerDown = (e: PointerEvent) => {
            if (menuRef.current?.contains(e.target as Node) || btnRef.current?.contains(e.target as Node)) return;
            onClose();
        };
        const handleScrollOrResize = () => onClose();
        document.addEventListener('pointerdown', handlePointerDown);
        window.addEventListener('scroll', handleScrollOrResize, true);
        window.addEventListener('resize', handleScrollOrResize);
        return () => {
            document.removeEventListener('pointerdown', handlePointerDown);
            window.removeEventListener('scroll', handleScrollOrResize, true);
            window.removeEventListener('resize', handleScrollOrResize);
        };
    }, [open, onClose]);

    return (
        <>
            <button
                ref={btnRef}
                onClick={onToggle}
                className="rounded p-1 text-muted-foreground transition-all hover:bg-muted hover:text-foreground"
                title="Ações"
            >
                <MoreVertical size={14} />
            </button>
            {open && pos && ReactDOM.createPortal(
                <div
                    ref={menuRef}
                    className="ds fixed z-[80] min-w-[160px] rounded-lg border border-border bg-card py-1 shadow-lg"
                    style={{ top: pos.top, right: pos.right }}
                >
                    {children}
                </div>,
                document.body
            )}
        </>
    );
}

export function ArquivosPage() {
    const navigate = useNavigate();
    const location = useLocation();
    const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
    const empresaId = empresaAtiva?.id || null;
    const isOwner = empresaAtiva?.pivot?.is_owner === true || empresaAtiva?.pivot?.is_owner === 1;
    const { temHabilidade, temModuloPlano, loading: loadingPermissoes } = useHabilidade(empresaId);
    const podeVisualizar = temHabilidade('arquivos.visualizar');
    const podeCadastrar = temHabilidade('arquivos.cadastrar');
    // Gerar exige criar documento E poder usar modelo — quem so envia
    // arquivo pronto nao ve o botao.
    const podeGerar = podeCadastrar && temHabilidade('modelos.usar');
    const podeEditar = temHabilidade('arquivos.editar');
    const podeExcluir = temHabilidade('arquivos.excluir') || isOwner;
    // Enviar notificacao extrajudicial (AR digital via GreenSign) e uma acao
    // que "sai da empresa" -- mesma natureza de enviar/reenviar/encerrar no
    // modulo de notificacoes, por isso usa .gerenciar (nao .editar).
    const podeGerenciarNotificacoes = temHabilidade('notificacoes_extrajudiciais.gerenciar');
    // Ajustes 09/26 (prioridade especial): catálogo de tags da empresa, usado
    // no filtro avançado e no editor de tags de cada documento.
    const { tags: catalogoTags, criarTag: criarTagCatalogo, vincularTags: vincularTagsDocumento } = useTags(empresaId);
    const paramsUrl = new URLSearchParams(location.search);
    const statusFiltroUrl = paramsUrl.get('status') || '';
    const obrigacoesFiltroUrl = paramsUrl.get('obrigacoes') || '';
    const riscoFiltroUrl = paramsUrl.get('risco_ativo') || '';
    const sensivelFiltroUrl = paramsUrl.get('possui_clausula_sensivel') || '';
    // S2: card "Com risco / sensível" do resumo — risco_ativo OU possui_clausula_sensivel.
    const atencaoFiltroUrl = paramsUrl.get('atencao_necessaria') || '';
    const criadosEsteMesFiltroUrl = paramsUrl.get('criados_este_mes') || '';
    // Filtros avançados (slide 15) — parte, tipo de operação e faixa de vencimento
    const parteIdFiltroUrl = paramsUrl.get('parte_id') || '';
    const tipoOperacaoFiltroUrl = paramsUrl.get('tipo_operacao') || '';
    const dataVencimentoDeFiltroUrl = paramsUrl.get('data_vencimento_de') || '';
    const dataVencimentoAteFiltroUrl = paramsUrl.get('data_vencimento_ate') || '';
    // Ajustes 09/26 (prioridade especial): filtro por tag, junto dos demais
    // filtros avançados — a URL guarda os ids separados por vírgula
    // (`?tags=1,2`) e o fetch traduz pra `tag_ids[]` (o que o backend espera,
    // semântica OR). Não filtra em JS sobre a página carregada: cada troca
    // de seleção manda um novo fetch ao servidor, igual aos outros filtros.
    // Guarda a STRING crua (não o array já parseado) nas dependências dos
    // effects/useCallback abaixo — um array literal novo a cada render
    // dispararia o fetch em loop.
    const tagsFiltroUrl = paramsUrl.get('tags') || '';
    const tagIdsFiltroUrl = useMemo(
        () => tagsFiltroUrl.split(',').map((id) => Number(id)).filter((id) => Number.isFinite(id) && id > 0),
        [tagsFiltroUrl]
    );
    const filtrosAvancadosAtivos = Boolean(parteIdFiltroUrl || tipoOperacaoFiltroUrl || dataVencimentoDeFiltroUrl || dataVencimentoAteFiltroUrl || tagIdsFiltroUrl.length > 0);
    const filtroUrlAtivoLabel = statusFiltroUrl
        ? `Status: ${statusConfig[statusFiltroUrl]?.label || statusFiltroUrl}`
        : atencaoFiltroUrl === 'true'
            ? 'Com risco ou atenção necessária'
            : riscoFiltroUrl === 'true'
                ? 'Com risco declarado'
                : sensivelFiltroUrl === 'true'
                    ? 'Com atenção necessária'
                    : obrigacoesFiltroUrl === 'vencidas'
                    ? 'Obrigações vencidas'
                    : obrigacoesFiltroUrl === 'vencendo_30'
                        ? 'Obrigações vencendo em 30 dias'
                        : obrigacoesFiltroUrl === 'concluidas'
                            ? 'Obrigações concluídas'
                            : '';

    const fileInputRef = useRef<HTMLInputElement>(null);

    // State
    const [pastas, setPastas] = useState<Pasta[]>([]);
    const [documentos, setDocumentos] = useState<Documento[]>([]);
    const [loading, setLoading] = useState(true);
    const [pastaAtiva, setPastaAtiva] = useState<number | null>(null);
    const [busca, setBusca] = useState('');
    const [paginaAtual, setPaginaAtual] = useState(1);
    const [ultimaPagina, setUltimaPagina] = useState(1);
    const [totalDocumentos, setTotalDocumentos] = useState(0);
    // Raiz da coluna de pastas: por padrão mostra só os documentos sem pasta
    // ("Sem pasta"); "Toda a base" lista tudo. Busca e filtros sempre
    // procuram na base inteira -- senão um documento dentro de uma pasta
    // "sumiria" da busca feita na raiz.
    const [verTodaBase, setVerTodaBase] = useState(false);
    const algumFiltroAtivo = !!(busca || statusFiltroUrl || obrigacoesFiltroUrl || riscoFiltroUrl || sensivelFiltroUrl
        || atencaoFiltroUrl || criadosEsteMesFiltroUrl || parteIdFiltroUrl || tipoOperacaoFiltroUrl
        || dataVencimentoDeFiltroUrl || dataVencimentoAteFiltroUrl || tagIdsFiltroUrl.length > 0);
    const somenteSemPasta = pastaAtiva === null && !verTodaBase && !algumFiltroAtivo;
    const [selectedDoc, setSelectedDoc] = useState<Documento | null>(null);
    const [previewDoc, setPreviewDoc] = useState<Documento | null>(null);

    // Modal states
    const [isAddingFolder, setIsAddingFolder] = useState(false);
    const [newFolderName, setNewFolderName] = useState('');
    const [newFolderParentId, setNewFolderParentId] = useState<number | null>(null);
    const [migrating, setMigrating] = useState(false);

    // Estados do modal de migração
    const [showMigracaoModal, setShowMigracaoModal] = useState(false);
    const [migracaoValor, setMigracaoValor] = useState('');
    const [migracaoReajuste, setMigracaoReajuste] = useState('');
    const [migracaoPrazo, setMigracaoPrazo] = useState('');
    const [migracaoTipoOperacao, setMigracaoTipoOperacao] = useState('');

    // Estados de edição de documento
    const [isEditingDoc, setIsEditingDoc] = useState(false);
    const [editTitulo, setEditTitulo] = useState('');
    const [editDescricao, setEditDescricao] = useState('');
    const [editDataVencimento, setEditDataVencimento] = useState('');
    const [editValor, setEditValor] = useState('');
    const [editReajuste, setEditReajuste] = useState('');
    const [editPrazo, setEditPrazo] = useState('');
    const [editTipoOperacao, setEditTipoOperacao] = useState('');
    const [editClausulaSensivel, setEditClausulaSensivel] = useState(false);
    const [editRiscoAtivo, setEditRiscoAtivo] = useState(false);
    const [editNotasClausula, setEditNotasClausula] = useState('');
    const [editRiscoTexto, setEditRiscoTexto] = useState('');
    const [savingEdit, setSavingEdit] = useState(false);

    // Estados da seção "Financeiro" do card de edição (direção/status/liquidação)
    const [financeiroSecaoAberta, setFinanceiroSecaoAberta] = useState(false);
    const [editFinanceiroDirecao, setEditFinanceiroDirecao] = useState<'' | 'a_receber' | 'a_pagar'>('');
    const [editFinanceiroStatus, setEditFinanceiroStatus] = useState<'' | 'em_aberto' | 'concluido'>('');
    const [editFinanceiroLiquidadoEm, setEditFinanceiroLiquidadoEm] = useState('');

    // Estados do modal "Dar baixa" (baixa financeira rápida, fora do modo de edição)
    const [showBaixaModal, setShowBaixaModal] = useState(false);
    const [baixaLiquidadoEm, setBaixaLiquidadoEm] = useState('');
    const [loadingBaixa, setLoadingBaixa] = useState(false);

    // Estado do modal de gerar documento a partir de modelo

    // Estados do modal de vinculação de documentos
    const [showVincularModal, setShowVincularModal] = useState(false);
    const [documentosDisponiveis, setDocumentosDisponiveis] = useState<Array<{ id: number; titulo: string; status: string; tipo_arquivo: string }>>([]);
    const [documentoSelecionadoVincular, setDocumentoSelecionadoVincular] = useState<number | null>(null);
    const [loadingVincular, setLoadingVincular] = useState(false);
    const [searchVincular, setSearchVincular] = useState('');

    // Painel "Perguntar ao documento" (IA que lê e busca dentro dos
    // documentos, Camada 1 -- ver PerguntarDocumentoPanel). Toda a lógica de
    // chat mora no componente; a página só guarda se está aberto.
    const [perguntarDocumentoAberto, setPerguntarDocumentoAberto] = useState(false);

    // Estados de obrigações
    const [obrigacoes, setObrigacoes] = useState<Array<{ id: number; titulo: string; descricao: string | null; data_vencimento: string | null; status: string; notificar_dias_antes: number | null }>>([]);
    const [loadingObrigacoes, setLoadingObrigacoes] = useState(false);
    const [showObrigacaoModal, setShowObrigacaoModal] = useState(false);
    const [editingObrigacao, setEditingObrigacao] = useState<{ id: number; titulo: string; descricao: string | null; data_vencimento: string | null; status: string; notificar_dias_antes: number | null } | null>(null);
    const [obrigacaoForm, setObrigacaoForm] = useState({ titulo: '', descricao: '', data_vencimento: '', status: 'pendente', notificar_dias_antes: '7' });
    const [savingObrigacao, setSavingObrigacao] = useState(false);

    // Estado para renomear inline na listagem
    const [renamingDocId, setRenamingDocId] = useState<number | null>(null);
    const [renamingDocTitulo, setRenamingDocTitulo] = useState('');
    const [savingRename, setSavingRename] = useState(false);

    // Quick preview state
    const [quickPreviewDoc, setQuickPreviewDoc] = useState<Documento | null>(null);
    const [quickPreviewHtml, setQuickPreviewHtml] = useState<string>('');
    const [quickPreviewType, setQuickPreviewType] = useState<'pdf' | 'docx' | 'html'>('html');
    const [quickPreviewBuffer, setQuickPreviewBuffer] = useState<ArrayBuffer | null>(null);

    // Edit title state
    const [editingDetailTitle, setEditingDetailTitle] = useState(false);
    const [detailTitleValue, setDetailTitleValue] = useState('');
    const [savingDetailTitle, setSavingDetailTitle] = useState(false);

    // Estados do modal de assinatura ClickSign
    const [showAssinaturaModal, setShowAssinaturaModal] = useState(false);
    const [showPdfPositioner, setShowPdfPositioner] = useState(false);
    const [pdfUrlForSignature, setPdfUrlForSignature] = useState<string | null>(null);
    // papel: identificador de MAQUINA ("PARTE_1", "CONJUGE_PARTE_1") usado pelo
    // DocuSign pra achar a ancora {{ASSINATURA_PARTE_1}}/{{ASSINATURA_CONJUGE_PARTE_1}}
    // no documento por QUEM a parte e, nao pela posicao na lista de signatarios --
    // preenchido pelo backend em signatarios-sugeridos (ver abrirModalAssinatura).
    // pendente: true quando o backend detectou que o modelo pede assinatura
    // do conjuge de uma parte, mas ela nao tem conjuge cadastrado (I4) -- a
    // linha entra vazia e editavel, com aviso no modal, e bloqueia o envio
    // enquanto ficar vazia (ver handleEnviarAssinatura).
    const [signatarios, setSignatarios] = useState<{ nome: string; email: string; telefone: string; label?: string; variavel?: string; papel?: string; pendente?: boolean }[]>([{ nome: '', email: '', telefone: '' }]);
    // Guarda se o usuario ja editou a lista manualmente (digitou, removeu,
    // adicionou) desde que o modal foi aberto -- carregarSignatariosSugeridos
    // (fetch assincrono) nunca pisa em cima de uma edicao feita nesse meio-
    // tempo (I5). Ref (nao state) porque so precisa do valor mais recente
    // dentro de closures assincronas, sem disparar re-render.
    const signatariosEditadosRef = useRef(false);
    // Guarda o id do documento da requisicao de signatarios-sugeridos MAIS
    // RECENTE -- uma resposta de uma requisicao antiga (usuario trocou de
    // documento antes dela voltar) e descartada (I5).
    const signatariosSugeridosDocIdRef = useRef<number | null>(null);
    // true quando o usuario confirmou explicitamente que quer enviar SEM a
    // assinatura do conjuge de alguma parte (ao remover a linha do conjuge --
    // ver removerSignatario) -- manda opcoes.ignorar_conjuge=true no envio,
    // pra nao ser bloqueado de novo pela guarda do backend
    // (DocuSignService::aplicarGuardaConjuge, rodada 2 da revisao).
    const ignorarConjugeRef = useRef(false);
    // Provedores de assinatura disponiveis para a empresa
    const [provedoresDisponiveis, setProvedoresDisponiveis] = useState<Array<{ id: 'clicksign' | 'zapsign' | 'docusign'; label: string; ambiente_producao: boolean }>>([]);
    const [provedorSelecionado, setProvedorSelecionado] = useState<'clicksign' | 'zapsign' | 'docusign' | null>(null);
    // Anexos: documentos extras que vao no mesmo envelope
    const [anexosAssinatura, setAnexosAssinatura] = useState<Array<{ id: number; titulo: string; tipo_arquivo: string }>>([]);
    const [docsParaAnexar, setDocsParaAnexar] = useState<Array<{ id: number; titulo: string; status: string; tipo_arquivo: string }>>([]);
    const [partesEmpresa, setPartesEmpresa] = useState<Parte[]>([]);
    const [carregandoPartes, setCarregandoPartes] = useState(false);
    const [enviandoAssinatura, setEnviandoAssinatura] = useState(false);
    const [statusAssinatura, setStatusAssinatura] = useState<{ enviado: boolean; status: string | null; provider?: string | null; enviado_em?: string | null; assinado_em?: string | null; signatarios?: any[] } | null>(null);

    // GreenSign — envio avulso de documento por e-mail com AR digital
    const [greensignDisponivel, setGreensignDisponivel] = useState(false);
    const [arUso, setArUso] = useState<{
        limite: number | null;
        usado: number;
        excedente: number;
        valor_excedente_unitario: number | null;
        atingiu_limite: boolean;
    } | null>(null);
    const [arDigitalEnvios, setArDigitalEnvios] = useState<Array<{
        id: number;
        identificador_cliente: string;
        assunto: string;
        status: string;
        enviado_em: string | null;
        destinatarios: Array<{ nome: string; email: string; status: string; entregue_em?: string | null; visualizado_em?: string | null; laudo_url?: string | null }>;
        anexos_extra?: Array<{ id: number; titulo: string }>;
        prazo_retorno?: string | null;
        prazo_vencido?: boolean;
    }>>([]);
    const [showArDigitalModal, setShowArDigitalModal] = useState(false);
    const [arDestinatarios, setArDestinatarios] = useState<{ nome: string; email: string; parteId?: number; origem?: 'parte' | 'conjuge' }[]>([{ nome: '', email: '' }]);
    const [arAssunto, setArAssunto] = useState('');
    const [arCorpo, setArCorpo] = useState('');
    const [arAnexosExtras, setArAnexosExtras] = useState<Array<{ id: number; titulo: string; tipo_arquivo: string }>>([]);
    const [arDocsParaAnexar, setArDocsParaAnexar] = useState<Array<{ id: number; titulo: string; status: string; tipo_arquivo: string }>>([]);
    const [loadingArDigital, setLoadingArDigital] = useState(false);
    const [loadingAtualizarAr, setLoadingAtualizarAr] = useState(false);
    const [loadingLaudoEmail, setLoadingLaudoEmail] = useState<string | null>(null);

    // Acompanhamento jurídico opcional do envio (tipo/providência/prazo/responsável/equipe)
    // -- "enviar AR digital" e "enviar como notificação" são a mesma ação, esses campos
    // só existem pra quem quer controlar prazo/retorno/cumprimento além do envio em si.
    const [arTipo, setArTipo] = useState('');
    const [arProvidencia, setArProvidencia] = useState('');
    const [arPrazoRegra, setArPrazoRegra] = useState<'' | 'contado_envio' | 'contado_entrega' | 'contado_abertura' | 'data_fixa'>('');
    const [arPrazoDias, setArPrazoDias] = useState('15');
    const [arPrazoDataFixa, setArPrazoDataFixa] = useState('');
    const [arResponsavelId, setArResponsavelId] = useState<number | null>(null);
    const [arEquipe, setArEquipe] = useState<{ id: number; name: string }[]>([]);
    // Notificação extrajudicial é ato com consequência jurídica e não tem
    // desfazer: o modal passa obrigatoriamente por uma etapa de revisão antes
    // de disparar. 'formulario' preenche, 'revisao' confere e confirma.
    const [arEtapa, setArEtapa] = useState<'formulario' | 'revisao'>('formulario');
    const [usuariosEmpresa, setUsuariosEmpresa] = useState<{ id: number; name: string; email: string }[]>([]);
    const [carregandoUsuarios, setCarregandoUsuarios] = useState(false);
    const [loadingAtualizarStatus, setLoadingAtualizarStatus] = useState(false);
    const [loadingCancelarAssinatura, setLoadingCancelarAssinatura] = useState(false);
    const [showConfirmCancelarModal, setShowConfirmCancelarModal] = useState(false);
    const [showMoverPastaModal, setShowMoverPastaModal] = useState(false);
    // Ajustes 09/26 (prioridade especial): modal de edição das tags de UM documento.
    const [showTagsModal, setShowTagsModal] = useState(false);
    const [tagsSelecionadasModal, setTagsSelecionadasModal] = useState<number[]>([]);
    const [salvandoTagsModal, setSalvandoTagsModal] = useState(false);
    const [showPreviewChoiceModal, setShowPreviewChoiceModal] = useState(false);
    const [previewChoiceDoc, setPreviewChoiceDoc] = useState<Documento | null>(null);
    const [showAcoesDropdown, setShowAcoesDropdown] = useState(false);
    const [rowAcoesAbertoId, setRowAcoesAbertoId] = useState<number | null>(null);
    const [rowAcoesDirecao, setRowAcoesDirecao] = useState<'up' | 'down'>('down');
    const rowAcoesRef = useRef<HTMLDivElement>(null);
    const acoesDropdownRef = useRef<HTMLDivElement>(null);
    const [pastaDestinoId, setPastaDestinoId] = useState<number | null>(null);
    const [loadingMoverPasta, setLoadingMoverPasta] = useState(false);
    // Estados para mover pasta (hierarquia)
    const [showMoverPastaPaiModal, setShowMoverPastaPaiModal] = useState(false);
    const [pastaSelecionadaParaMover, setPastaSelecionadaParaMover] = useState<Pasta | null>(null);
    const [pastaPaiDestinoId, setPastaPaiDestinoId] = useState<number | null>(null);
    // Estados para renomear pasta
    const [showRenomearPastaModal, setShowRenomearPastaModal] = useState(false);
    const [pastaParaRenomear, setPastaParaRenomear] = useState<Pasta | null>(null);
    const [novoNomePasta, setNovoNomePasta] = useState('');
    const [loadingRenomearPasta, setLoadingRenomearPasta] = useState(false);
    // Estados para excluir pasta
    const [showConfirmExcluirPastaModal, setShowConfirmExcluirPastaModal] = useState(false);
    const [pastaParaExcluir, setPastaParaExcluir] = useState<Pasta | null>(null);
    const [loadingExcluirPasta, setLoadingExcluirPasta] = useState(false);
    // Estados para modal de exclusão de documento
    const [showConfirmExcluirModal, setShowConfirmExcluirModal] = useState(false);
    const [documentoParaExcluir, setDocumentoParaExcluir] = useState<Documento | null>(null);
    const [loadingExcluir, setLoadingExcluir] = useState(false);
    // Estado para dropdown de ações de pasta
    const [dropdownPastaId, setDropdownPastaId] = useState<number | null>(null);

    // Sigilo de pasta
    const [showAcessoModal, setShowAcessoModal] = useState(false);
    const [pastaDoAcesso, setPastaDoAcesso] = useState<Pasta | null>(null);
    const [acessos, setAcessos] = useState<AcessoPasta[]>([]);
    const [loadingAcessos, setLoadingAcessos] = useState(false);
    const [gruposDisponiveis, setGruposDisponiveis] = useState<{ id: number; nome: string }[]>([]);
    const [usuariosDisponiveis, setUsuariosDisponiveis] = useState<{ id: number; name: string }[]>([]);
    const [novoAcesso, setNovoAcesso] = useState<string>('');
    // Estado para substituir arquivo
    const replaceFileInputRef = useRef<HTMLInputElement>(null);
    const [replacingFile, setReplacingFile] = useState(false);

    // Estados de seleção múltipla (envelope lote)
    const [selectedDocs, setSelectedDocs] = useState<Set<number>>(new Set());
    const [modoSelecao, setModoSelecao] = useState(false);
    const selectAllCheckboxRef = useRef<HTMLInputElement>(null);
    const [showAssinaturaLoteModal, setShowAssinaturaLoteModal] = useState(false);
    const [enviandoAssinaturaLote, setEnviandoAssinaturaLote] = useState(false);
    const [signatariosLote, setSignatariosLote] = useState<{ nome: string; email: string; telefone: string }[]>([{ nome: '', email: '', telefone: '' }]);
    const [baixandoSelecionados, setBaixandoSelecionados] = useState(false);
    const [exportandoExcel, setExportandoExcel] = useState(false);
    const [exportProgresso, setExportProgresso] = useState<{ feitos: number; total: number } | null>(null);

    // ESC também sai do modo de seleção, igual ao X da barra flutuante — mas só quando
    // não há nenhum modal/overlay por cima (a lista abaixo cobre os diálogos de
    // documento/pasta e o preview rápido) nem um campo de texto focado (input/textarea/
    // select/contenteditable, via document.activeElement). Sem essa guarda, ESC para
    // fechar um modal (ex.: showAssinaturaLoteModal, que só fecha pelo clique no fundo)
    // ou para sair de uma edição inline também limpava a seleção por baixo, deixando o
    // modal aberto mostrando "0 documentos" ao vivo. Nenhum desses modais ganhou
    // fechamento por ESC aqui — a guarda só faz o ESC não fazer nada além do que já fazia.
    useEffect(() => {
        if (!modoSelecao) return;
        const handleKeyDown = (e: KeyboardEvent) => {
            if (e.key !== 'Escape') return;

            const modalOuOverlayAberto =
                showAssinaturaLoteModal ||
                showMigracaoModal ||
                showConfirmExcluirModal ||
                showPreviewChoiceModal ||
                showMoverPastaPaiModal ||
                showRenomearPastaModal ||
                showConfirmExcluirPastaModal ||
                showAcessoModal ||
                showVincularModal ||
                showArDigitalModal ||
                showPdfPositioner ||
                showBaixaModal ||
                showMoverPastaModal ||
                showTagsModal ||
                showAssinaturaModal ||
                showConfirmCancelarModal ||
                !!quickPreviewDoc ||
                showAcoesDropdown ||
                dropdownPastaId !== null;
            if (modalOuOverlayAberto) return;

            const ativo = document.activeElement as HTMLElement | null;
            const editandoCampo = !!ativo && (
                ativo.tagName === 'INPUT' ||
                ativo.tagName === 'TEXTAREA' ||
                ativo.tagName === 'SELECT' ||
                ativo.isContentEditable
            );
            if (editandoCampo) return;

            setModoSelecao(false);
            setSelectedDocs(new Set());
        };
        window.addEventListener('keydown', handleKeyDown);
        return () => window.removeEventListener('keydown', handleKeyDown);
    }, [
        modoSelecao,
        showAssinaturaLoteModal,
        showMigracaoModal,
        showConfirmExcluirModal,
        showPreviewChoiceModal,
        showMoverPastaPaiModal,
        showRenomearPastaModal,
        showConfirmExcluirPastaModal,
        showAcessoModal,
        showVincularModal,
        showArDigitalModal,
        showPdfPositioner,
        showBaixaModal,
        showMoverPastaModal,
        showTagsModal,
        showAssinaturaModal,
        showConfirmCancelarModal,
        quickPreviewDoc,
        showAcoesDropdown,
        dropdownPastaId,
    ]);

    // Largura redimensionável da sidebar de pastas (persistida por viewer, igual ao padrão do AppShell)
    const SIDEBAR_WIDTH_STORAGE_KEY = 'nj_arquivos_sidebar_width';
    const SIDEBAR_WIDTH_MIN = 240;
    const SIDEBAR_WIDTH_MAX = 480;
    const [sidebarWidth, setSidebarWidth] = useState<number>(() => {
        if (typeof window === 'undefined') return 352;
        const salvo = Number(window.localStorage.getItem(SIDEBAR_WIDTH_STORAGE_KEY));
        if (Number.isFinite(salvo) && salvo >= SIDEBAR_WIDTH_MIN && salvo <= SIDEBAR_WIDTH_MAX) return salvo;
        return 352;
    });
    const [resizingSidebar, setResizingSidebar] = useState(false);
    const [isDesktopViewport, setIsDesktopViewport] = useState(() => {
        if (typeof window === 'undefined') return true;
        return window.matchMedia('(min-width: 768px)').matches;
    });

    useEffect(() => {
        const mql = window.matchMedia('(min-width: 768px)');
        const handleChange = (e: MediaQueryListEvent) => setIsDesktopViewport(e.matches);
        mql.addEventListener('change', handleChange);
        return () => mql.removeEventListener('change', handleChange);
    }, []);

    useEffect(() => {
        try {
            window.localStorage.setItem(SIDEBAR_WIDTH_STORAGE_KEY, String(sidebarWidth));
        } catch {
            // localStorage indisponível (modo privado etc.) — segue sem persistir
        }
    }, [sidebarWidth]);

    useEffect(() => {
        if (!resizingSidebar) return;
        const handleMouseMove = (e: MouseEvent) => {
            setSidebarWidth(prev => {
                const novo = prev + e.movementX;
                return Math.min(SIDEBAR_WIDTH_MAX, Math.max(SIDEBAR_WIDTH_MIN, novo));
            });
        };
        const handleMouseUp = () => setResizingSidebar(false);
        document.addEventListener('mousemove', handleMouseMove);
        document.addEventListener('mouseup', handleMouseUp);
        return () => {
            document.removeEventListener('mousemove', handleMouseMove);
            document.removeEventListener('mouseup', handleMouseUp);
        };
    }, [resizingSidebar]);

    // Minimizar 100% a coluna de pastas e/ou o card de "Visualizações Rápidas"
    // (pedido da Dois Continentes: cliente real tem dezenas de pastas e a lista
    // come a largura da tabela de documentos). Persistido por viewer, mesmo
    // padrão de localStorage com try/catch usado pelo HelpFloatingButton
    // (chave nj:ajuda-minimizada).
    const CHAVE_PASTAS_COLAPSADAS = 'nj:arquivos-pastas-colapsadas';
    const CHAVE_VISUALIZACOES_COLAPSADAS = 'nj:arquivos-visualizacoes-colapsadas';

    const lerPreferenciaColapso = (chave: string) => {
        try {
            return window.localStorage.getItem(chave) === '1';
        } catch {
            return false;
        }
    };

    const [pastasColapsadas, setPastasColapsadas] = useState<boolean>(() => lerPreferenciaColapso(CHAVE_PASTAS_COLAPSADAS));
    const [visualizacoesColapsadas, setVisualizacoesColapsadas] = useState<boolean>(() => lerPreferenciaColapso(CHAVE_VISUALIZACOES_COLAPSADAS));

    useEffect(() => {
        try {
            window.localStorage.setItem(CHAVE_PASTAS_COLAPSADAS, pastasColapsadas ? '1' : '0');
        } catch {
            // localStorage indisponível: a preferência só não sobrevive ao reload
        }
    }, [pastasColapsadas]);

    useEffect(() => {
        try {
            window.localStorage.setItem(CHAVE_VISUALIZACOES_COLAPSADAS, visualizacoesColapsadas ? '1' : '0');
        } catch {
            // localStorage indisponível: a preferência só não sobrevive ao reload
        }
    }, [visualizacoesColapsadas]);

    // Estado do painel de filtros avançados (slide 15)
    const [showFiltrosAvancados, setShowFiltrosAvancados] = useState(false);

    const getAuthHeaders = () => {
        const token = localStorage.getItem('empresa_token');
        const empresaAtivaStr = sessionStorage.getItem('empresa_ativa');
        const empresaAtivaObj = empresaAtivaStr ? JSON.parse(empresaAtivaStr) : null;
        return {
            'Authorization': `Bearer ${token}`,
            'X-Empresa-Id': empresaAtivaObj?.id?.toString() || '',
        };
    };

    const fetchPastas = useCallback(async () => {
        try {
            const response = await fetch(`${API_URL}/empresa/pastas`, {
                headers: getAuthHeaders(),
            });
            if (response.ok) {
                const data = await response.json();
                // Usar lista flat de todas as pastas
                setPastas(data.todas || data);
            }
        } catch (error) {
            console.error('Erro ao buscar pastas:', error);
        }
    }, []);

    const fetchDocumentos = useCallback(async () => {
        try {
            setLoading(true);
            const params = new URLSearchParams();
            if (pastaAtiva) params.append('pasta_id', pastaAtiva.toString());
            else if (somenteSemPasta) params.append('pasta_id', 'sem_pasta');
            if (busca) params.append('busca', busca);
            if (statusFiltroUrl) params.append('status', statusFiltroUrl);
            if (obrigacoesFiltroUrl) params.append('obrigacoes', obrigacoesFiltroUrl);
            if (riscoFiltroUrl) params.append('risco_ativo', riscoFiltroUrl);
            if (sensivelFiltroUrl) params.append('possui_clausula_sensivel', sensivelFiltroUrl);
            if (atencaoFiltroUrl) params.append('atencao_necessaria', atencaoFiltroUrl);
            if (criadosEsteMesFiltroUrl) params.append('criados_este_mes', criadosEsteMesFiltroUrl);
            if (parteIdFiltroUrl) params.append('parte_id', parteIdFiltroUrl);
            if (tipoOperacaoFiltroUrl) params.append('tipo_operacao', tipoOperacaoFiltroUrl);
            if (dataVencimentoDeFiltroUrl) params.append('data_vencimento_de', dataVencimentoDeFiltroUrl);
            if (dataVencimentoAteFiltroUrl) params.append('data_vencimento_ate', dataVencimentoAteFiltroUrl);
            tagIdsFiltroUrl.forEach((id) => params.append('tag_ids[]', String(id)));
            params.append('page', paginaAtual.toString());

            const response = await fetch(`${API_URL}/empresa/documentos?${params}`, {
                headers: getAuthHeaders(),
            });
            if (response.ok) {
                const data = await response.json();
                setDocumentos(data.data || []);
                setUltimaPagina(data.last_page || 1);
                setTotalDocumentos(data.total || 0);
            }
        } catch (error) {
            console.error('Erro ao buscar documentos:', error);
        } finally {
            setLoading(false);
        }
    }, [pastaAtiva, somenteSemPasta, busca, statusFiltroUrl, obrigacoesFiltroUrl, riscoFiltroUrl, sensivelFiltroUrl, atencaoFiltroUrl, criadosEsteMesFiltroUrl, parteIdFiltroUrl, tipoOperacaoFiltroUrl, dataVencimentoDeFiltroUrl, dataVencimentoAteFiltroUrl, tagIdsFiltroUrl, paginaAtual]);

    const [estatisticas, setEstatisticas] = useState({
        total: 0,
        em_execucao: 0,
        aguardando_assinatura: 0,
        assinado: 0,
        finalizado: 0,
        com_risco_ou_sensivel: 0,
        com_risco: 0,
        sensiveis: 0,
        criados_este_mes: 0,
        sem_pasta: 0,
    });

    const fetchEstatisticas = useCallback(async () => {
        try {
            const params = new URLSearchParams();
            if (pastaAtiva) params.append('pasta_id', pastaAtiva.toString());
            if (busca) params.append('busca', busca);
            const response = await fetch(`${API_URL}/empresa/documentos/estatisticas?${params}`, {
                headers: getAuthHeaders(),
            });
            if (response.ok) {
                setEstatisticas(await response.json());
            }
        } catch (error) {
            console.error('Erro ao buscar estatísticas:', error);
        }
    }, [pastaAtiva, busca]);

    // Volta pra pagina 1 sempre que o filtro mudar (evita ficar preso numa pagina sem resultados).
    // A seleção em lote some junto — trocar de pasta/filtro com documentos de outra
    // listagem ainda marcados é confuso; já a seleção sobrevive à troca de página
    // (só a paginação, não os filtros), contanto que a contagem na barra continue certa.
    useEffect(() => {
        setPaginaAtual(1);
        setSelectedDocs(new Set());
    }, [pastaAtiva, verTodaBase, busca, statusFiltroUrl, obrigacoesFiltroUrl, riscoFiltroUrl, sensivelFiltroUrl, atencaoFiltroUrl, criadosEsteMesFiltroUrl, parteIdFiltroUrl, tipoOperacaoFiltroUrl, dataVencimentoDeFiltroUrl, dataVencimentoAteFiltroUrl, tagsFiltroUrl]);

    const fetchDocumentoDetalhes = async (id: number) => {
        try {
            const response = await fetch(`${API_URL}/empresa/documentos/${id}`, {
                headers: getAuthHeaders(),
            });
            if (response.ok) {
                const data = await response.json();
                setSelectedDoc(data);

                // Mantém o documento aberto na URL, pra sobreviver a um refresh de página
                const params = new URLSearchParams(location.search);
                if (params.get('documento') !== String(id)) {
                    params.set('documento', String(id));
                    navigate({ search: params.toString() }, { replace: true });
                }

                // Buscar status de assinatura automaticamente
                const assinaturaRes = await fetch(`${API_URL}/empresa/documentos/${id}/status-assinatura`, {
                    headers: getAuthHeaders(),
                });
                if (assinaturaRes.ok) {
                    const assinaturaData = await assinaturaRes.json();
                    setStatusAssinatura(assinaturaData);
                }

                if (temModuloPlano('greensign')) {
                    fetchArDigital(id);
                }

                // Buscar obrigações do documento
                const obrigacoesRes = await fetch(`${API_URL}/empresa/documentos/${id}/obrigacoes`, {
                    headers: getAuthHeaders(),
                });
                if (obrigacoesRes.ok) {
                    const obrigacoesData = await obrigacoesRes.json();
                    setObrigacoes(obrigacoesData);
                }
            }
        } catch (error) {
            console.error('Erro ao buscar detalhes:', error);
        }
    };

    useEffect(() => {
        fetchPastas();
    }, [fetchPastas]);

    useEffect(() => {
        if (podeVisualizar) {
            fetchDocumentos();
        }
    }, [fetchDocumentos, podeVisualizar]);

    // `pastas` entra nas dependências porque toda movimentação de documento
    // recarrega as pastas -- e o contador "Sem pasta" vem das estatísticas.
    useEffect(() => {
        if (podeVisualizar) {
            fetchEstatisticas();
        }
    }, [fetchEstatisticas, podeVisualizar, pastas]);

    // Abre detalhe do documento quando vier ?documento=<id> na URL — tanto de
    // deep-link (notificacao) quanto ao recarregar a pagina com um documento aberto.
    useEffect(() => {
        if (!podeVisualizar) return;
        const params = new URLSearchParams(location.search);
        const docId = params.get('documento');
        if (!docId) return;
        const id = parseInt(docId, 10);
        if (!Number.isFinite(id) || id <= 0) return;
        if (selectedDoc?.id === id) return;
        fetchDocumentoDetalhes(id);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [location.search, podeVisualizar]);

    // Atualização automática do status de assinatura: enquanto o documento aberto
    // tem uma assinatura pendente ("enviado"), consulta o provedor periodicamente em
    // segundo plano — sem isso, o status só mudava quando o usuário clicava manualmente
    // em "Atualizar status" (ou nunca, se o webhook do provedor não chegasse).
    useEffect(() => {
        if (!selectedDoc?.id) return;
        if (!statusAssinatura?.enviado) return;
        if (statusAssinatura.status === 'assinado' || statusAssinatura.status === 'cancelado') return;

        const docId = selectedDoc.id;
        const interval = setInterval(async () => {
            try {
                const res = await fetch(`${API_URL}/empresa/documentos/${docId}/atualizar-status-multi`, {
                    headers: getAuthHeaders(),
                });
                if (res.ok) {
                    fetchStatusAssinatura(docId);
                    fetchDocumentos();
                }
            } catch {
                // Falha silenciosa — próxima rodada do polling tenta de novo.
            }
        }, 20000);

        return () => clearInterval(interval);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [selectedDoc?.id, statusAssinatura?.enviado, statusAssinatura?.status]);

    useEffect(() => {
        if (!loadingPermissoes && empresaId) {
            fetchGreensignDisponivel();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [loadingPermissoes, empresaId]);

    // Fechar dropdown de ações ao clicar fora
    useEffect(() => {
        if (!showAcoesDropdown) return;
        const handleClick = (e: MouseEvent) => {
            if (acoesDropdownRef.current && !acoesDropdownRef.current.contains(e.target as Node)) {
                setShowAcoesDropdown(false);
            }
        };
        document.addEventListener('mousedown', handleClick);
        return () => document.removeEventListener('mousedown', handleClick);
    }, [showAcoesDropdown]);

    // Fechar dropdown de ações da linha (lista) ao clicar fora
    useEffect(() => {
        if (rowAcoesAbertoId === null) return;
        const handleClick = (e: MouseEvent) => {
            if (rowAcoesRef.current && !rowAcoesRef.current.contains(e.target as Node)) {
                setRowAcoesAbertoId(null);
            }
        };
        document.addEventListener('mousedown', handleClick);
        return () => document.removeEventListener('mousedown', handleClick);
    }, [rowAcoesAbertoId]);

    // Handlers
    const abrirAcessos = async (pasta: Pasta) => {
        setPastaDoAcesso(pasta);
        setShowAcessoModal(true);
        setLoadingAcessos(true);
        setNovoAcesso('');
        try {
            const [ac, gr, us] = await Promise.all([
                fetch(`${API_URL}/empresa/pastas/${pasta.id}/acessos`, { headers: getAuthHeaders() }),
                fetch(`${API_URL}/empresa/grupos`, { headers: getAuthHeaders() }),
                fetch(`${API_URL}/empresa/usuarios`, { headers: getAuthHeaders() }),
            ]);
            if (ac.ok) setAcessos(await ac.json());
            if (gr.ok) {
                const d = await gr.json();
                setGruposDisponiveis((Array.isArray(d) ? d : d.data ?? []).map((g: any) => ({ id: g.id, nome: g.nome })));
            }
            if (us.ok) {
                const d = await us.json();
                setUsuariosDisponiveis((Array.isArray(d) ? d : d.data ?? []).map((u: any) => ({ id: u.id, name: u.name || u.email })));
            }
        } catch { /* painel apenas informativo se falhar */ }
        setLoadingAcessos(false);
    };

    const alternarSigilo = async (pasta: Pasta) => {
        const res = await fetch(`${API_URL}/empresa/pastas/${pasta.id}`, {
            method: 'PUT',
            headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
            body: JSON.stringify({ nome: pasta.nome, sigilosa: !pasta.sigilosa }),
        });
        if (res.ok) {
            await fetchPastas();
            if (!pasta.sigilosa) abrirAcessos({ ...pasta, sigilosa: true });
        }
    };

    const adicionarAcesso = async () => {
        if (!pastaDoAcesso || !novoAcesso) return;
        const [tipo, id] = novoAcesso.split(':');
        const res = await fetch(`${API_URL}/empresa/pastas/${pastaDoAcesso.id}/acessos`, {
            method: 'POST',
            headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
            body: JSON.stringify(tipo === 'grupo' ? { grupo_id: Number(id) } : { user_id: Number(id) }),
        });
        if (res.ok) { setNovoAcesso(''); abrirAcessos(pastaDoAcesso); }
    };

    const removerAcesso = async (acessoId: number) => {
        if (!pastaDoAcesso) return;
        const res = await fetch(`${API_URL}/empresa/pastas/${pastaDoAcesso.id}/acessos/${acessoId}`, {
            method: 'DELETE', headers: getAuthHeaders(),
        });
        if (res.ok) abrirAcessos(pastaDoAcesso);
    };

    const handleCreateFolder = async () => {
        if (!newFolderName.trim()) return;
        try {
            const response = await fetch(`${API_URL}/empresa/pastas`, {
                method: 'POST',
                headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                body: JSON.stringify({ nome: newFolderName, pasta_pai_id: newFolderParentId }),
            });
            if (response.ok) {
                fetchPastas();
                setNewFolderName('');
                setNewFolderParentId(null);
                setIsAddingFolder(false);
                toast.success('Pasta criada com sucesso!');
            } else {
                const data = await response.json();
                toast.error(data.message || 'Erro ao criar pasta');
            }
        } catch (error) {
            console.error('Erro ao criar pasta:', error);
            toast.error('Erro ao criar pasta');
        }
    };

    // Drag-and-drop: arrastar documento da lista pra uma pasta na barra lateral
    const [draggingDocId, setDraggingDocId] = useState<number | null>(null);
    const [dragOverPastaId, setDragOverPastaId] = useState<number | 'root' | null>(null);

    const moverDocumentoParaPasta = async (documentoId: number, pastaId: number | null) => {
        try {
            const response = await fetch(`${API_URL}/empresa/documentos/${documentoId}/mover-pasta`, {
                method: 'POST',
                headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                body: JSON.stringify({ pasta_id: pastaId }),
            });
            if (response.ok) {
                toast.success('Documento movido com sucesso!');
                fetchDocumentos();
                fetchPastas();
            } else {
                const data = await response.json();
                toast.error(data.message || 'Erro ao mover documento');
            }
        } catch (error) {
            console.error('Erro ao mover documento:', error);
            toast.error('Erro ao mover documento');
        }
    };

    const abrirModalBaixa = () => {
        if (!selectedDoc) return;
        setBaixaLiquidadoEm(new Date().toISOString().substring(0, 10));
        setShowBaixaModal(true);
    };

    const handleConfirmarBaixa = async () => {
        if (!selectedDoc || loadingBaixa) return;
        setLoadingBaixa(true);
        try {
            const response = await fetch(`${API_URL}/empresa/documentos/${selectedDoc.id}/baixa-financeira`, {
                method: 'POST',
                headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                body: JSON.stringify({ liquidado_em: baixaLiquidadoEm || undefined }),
            });
            const data = await response.json().catch(() => ({}));
            if (response.ok) {
                toast.success('Baixa financeira registrada!');
                setShowBaixaModal(false);
                fetchDocumentos();
                fetchDocumentoDetalhes(selectedDoc.id);
            } else {
                toast.error(data.message || 'Erro ao dar baixa no documento');
            }
        } catch (error) {
            console.error('Erro ao dar baixa financeira:', error);
            toast.error('Erro de conexão ao dar baixa');
        } finally {
            setLoadingBaixa(false);
        }
    };

    const handleMoverPasta = async () => {
        if (!selectedDoc) return;

        setLoadingMoverPasta(true);
        try {
            const response = await fetch(`${API_URL}/empresa/documentos/${selectedDoc.id}/mover-pasta`, {
                method: 'POST',
                headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                body: JSON.stringify({ pasta_id: pastaDestinoId }),
            });
            const data = await response.json();
            if (response.ok) {
                toast.success('Documento movido com sucesso!');
                setShowMoverPastaModal(false);
                setPastaDestinoId(null);
                fetchDocumentos();
                fetchPastas();
                fetchDocumentoDetalhes(selectedDoc.id);
            } else {
                toast.error(data.message || 'Erro ao mover documento');
            }
        } catch (error) {
            console.error('Erro ao mover documento:', error);
            toast.error('Erro ao mover documento');
        } finally {
            setLoadingMoverPasta(false);
        }
    };

    // Ajustes 09/26 (prioridade especial): salva o conjunto de tags do
    // documento em edição no modal. `vincularTags` SUBSTITUI o conjunto (não
    // é incremental) — por isso manda a seleção inteira do modal, não só o
    // que mudou.
    const handleSalvarTagsModal = async () => {
        if (!selectedDoc) return;

        setSalvandoTagsModal(true);
        try {
            const resultado = await vincularTagsDocumento('documento', selectedDoc.id, tagsSelecionadasModal);
            if (resultado.tags) {
                toast.success('Tags atualizadas!');
                setShowTagsModal(false);
                setDocumentos(prev => prev.map(d => d.id === selectedDoc.id ? { ...d, tags: resultado.tags! } : d));
                setSelectedDoc(prev => prev && prev.id === selectedDoc.id ? { ...prev, tags: resultado.tags! } : prev);
                setPreviewDoc(prev => prev && prev.id === selectedDoc.id ? { ...prev, tags: resultado.tags! } : prev);
            } else {
                toast.error(resultado.mensagemErro || 'Erro ao salvar tags');
            }
        } finally {
            setSalvandoTagsModal(false);
        }
    };

    const handleMoverPastaPai = async () => {
        if (!pastaSelecionadaParaMover) return;

        setLoadingMoverPasta(true);
        try {
            const response = await fetch(`${API_URL}/empresa/pastas/${pastaSelecionadaParaMover.id}/mover`, {
                method: 'POST',
                headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                body: JSON.stringify({ pasta_pai_id: pastaPaiDestinoId }),
            });
            const data = await response.json();
            if (response.ok) {
                toast.success('Pasta movida com sucesso!');
                setShowMoverPastaPaiModal(false);
                setPastaSelecionadaParaMover(null);
                setPastaPaiDestinoId(null);
                fetchPastas();
            } else {
                toast.error(data.message || 'Erro ao mover pasta');
            }
        } catch (error) {
            console.error('Erro ao mover pasta:', error);
            toast.error('Erro ao mover pasta');
        } finally {
            setLoadingMoverPasta(false);
        }
    };

    const handleRenomearPasta = async () => {
        if (!pastaParaRenomear || !novoNomePasta.trim()) return;
        setLoadingRenomearPasta(true);
        try {
            const response = await fetch(`${API_URL}/empresa/pastas/${pastaParaRenomear.id}`, {
                method: 'PUT',
                headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                body: JSON.stringify({ nome: novoNomePasta.trim() }),
            });
            const data = await response.json();
            if (response.ok) {
                toast.success('Pasta renomeada com sucesso!');
                setShowRenomearPastaModal(false);
                setPastaParaRenomear(null);
                setNovoNomePasta('');
                fetchPastas();
            } else {
                toast.error(data.message || 'Erro ao renomear pasta');
            }
        } catch (error) {
            console.error('Erro ao renomear pasta:', error);
            toast.error('Erro ao renomear pasta');
        } finally {
            setLoadingRenomearPasta(false);
        }
    };

    const handleExcluirPasta = async () => {
        if (!pastaParaExcluir) return;
        setLoadingExcluirPasta(true);
        try {
            const response = await fetch(`${API_URL}/empresa/pastas/${pastaParaExcluir.id}`, {
                method: 'DELETE',
                headers: getAuthHeaders(),
            });
            const data = await response.json();
            if (response.ok) {
                toast.success('Pasta excluída com sucesso!');
                setShowConfirmExcluirPastaModal(false);
                setPastaParaExcluir(null);
                if (pastaAtiva === pastaParaExcluir.id) setPastaAtiva(null);
                fetchPastas();
                fetchDocumentos();
            } else {
                toast.error(data.message || 'Erro ao excluir pasta');
            }
        } catch (error) {
            console.error('Erro ao excluir pasta:', error);
            toast.error('Erro ao excluir pasta');
        } finally {
            setLoadingExcluirPasta(false);
        }
    };

    const handleUpdateStatus = async (doc: Documento, newStatus: string) => {
        console.log('[handleUpdateStatus] click', { docId: doc.id, atual: doc.status, novo: newStatus, podeEditar });
        if (doc.status === newStatus) {
            console.log('[handleUpdateStatus] mesmo status, ignorando');
            return;
        }
        if (!podeEditar) {
            toast.error('Você não tem permissão para alterar o status.');
            return;
        }
        const statusAnterior = doc.status;
        // Optimistic update: usa funcao callback pra evitar race com re-fetch
        setSelectedDoc(prev => prev && prev.id === doc.id ? { ...prev, status: newStatus } : prev);
        setDocumentos(prev => prev.map(d => d.id === doc.id ? { ...d, status: newStatus } : d));
        try {
            const response = await fetch(`${API_URL}/empresa/documentos/${doc.id}/status`, {
                method: 'POST',
                headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                body: JSON.stringify({ status: newStatus }),
            });
            console.log('[handleUpdateStatus] response', response.status);
            if (response.ok) {
                toast.success('Status alterado com sucesso!');
                fetchDocumentos();
                fetchDocumentoDetalhes(doc.id);
            } else {
                // Reverte o optimistic update
                setSelectedDoc(prev => prev && prev.id === doc.id ? { ...prev, status: statusAnterior } : prev);
                setDocumentos(prev => prev.map(d => d.id === doc.id ? { ...d, status: statusAnterior } : d));
                const data = await response.json().catch(() => ({}));
                const erros = data.errors ? Object.values(data.errors).flat().join(' ') : '';
                toast.error(erros || data.message || 'Erro ao alterar status');
            }
        } catch (error) {
            console.error('Erro ao alterar status:', error);
            setSelectedDoc(prev => prev && prev.id === doc.id ? { ...prev, status: statusAnterior } : prev);
            setDocumentos(prev => prev.map(d => d.id === doc.id ? { ...d, status: statusAnterior } : d));
            toast.error('Erro de conexão ao alterar status');
        }
    };

    const startEditingDoc = () => {
        if (!selectedDoc || !podeEditar) return;
        // Formatar valor existente como moeda
        const valorFormatado = selectedDoc.valor_contrato
            ? formatMoedaInput(Math.round(parseFloat(selectedDoc.valor_contrato) * 100).toString())
            : '';
        setEditTitulo(selectedDoc.titulo || '');
        setEditDescricao(selectedDoc.descricao || '');
        setEditDataVencimento(selectedDoc.data_vencimento ? selectedDoc.data_vencimento.substring(0, 10) : '');
        setEditValor(valorFormatado);
        setEditReajuste(selectedDoc.indice_reajuste || '');
        setEditPrazo(selectedDoc.prazo_meses?.toString() || '');
        setEditTipoOperacao(selectedDoc.tipo_operacao || '');
        setEditClausulaSensivel(selectedDoc.possui_clausula_sensivel || false);
        setEditRiscoAtivo(selectedDoc.risco_ativo || false);
        setEditNotasClausula(selectedDoc.notas_clausula_sensivel || '');
        setEditRiscoTexto(selectedDoc.risco_texto || '');
        setEditFinanceiroDirecao(selectedDoc.financeiro_direcao || '');
        setEditFinanceiroStatus(selectedDoc.financeiro_status || '');
        setEditFinanceiroLiquidadoEm(selectedDoc.financeiro_liquidado_em ? selectedDoc.financeiro_liquidado_em.substring(0, 10) : '');
        // Recolhida por padrão — só abre sozinha quando o documento já tem efeito financeiro.
        setFinanceiroSecaoAberta(!!selectedDoc.financeiro_direcao);
        setIsEditingDoc(true);
    };

    // Renomear inline na listagem
    const handleRenameInline = async (docId: number) => {
        if (!renamingDocTitulo.trim() || savingRename) return;
        setSavingRename(true);
        try {
            const response = await fetch(`${API_URL}/empresa/documentos/${docId}`, {
                method: 'PUT',
                headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                body: JSON.stringify({ titulo: renamingDocTitulo.trim() }),
            });
            if (response.ok) {
                toast.success('Título atualizado!');
                setRenamingDocId(null);
                fetchDocumentos();
                if (selectedDoc?.id === docId) {
                    fetchDocumentoDetalhes(docId);
                }
            } else {
                const error = await response.json();
                toast.error(error.message || 'Erro ao renomear');
            }
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setSavingRename(false);
        }
    };

    const cancelEditingDoc = () => {
        setIsEditingDoc(false);
        setEditTitulo('');
        setEditDescricao('');
        setEditDataVencimento('');
        setEditValor('');
        setEditReajuste('');
        setEditPrazo('');
        setEditTipoOperacao('');
        setEditClausulaSensivel(false);
        setEditRiscoAtivo(false);
        setEditNotasClausula('');
        setEditRiscoTexto('');
        setEditFinanceiroDirecao('');
        setEditFinanceiroStatus('');
        setEditFinanceiroLiquidadoEm('');
        setFinanceiroSecaoAberta(false);
    };

    const handleSaveDocEdit = async () => {
        if (!selectedDoc || savingEdit) return;
        setSavingEdit(true);
        try {
            // Espelha a invariante do backend antes de enviar: direção nula implica
            // status e data de liquidação nulos também. Recalculado aqui (em vez de
            // confiar só nos onChange que já limpam esses campos) porque é o backend
            // quem recusa com 422 se isso não bater — mandar direção nula com status
            // preenchido não é "limpeza automática", é erro de validação.
            const financeiroDirecao = editFinanceiroDirecao || null;
            const financeiroStatus = financeiroDirecao ? (editFinanceiroStatus || null) : null;
            const financeiroLiquidadoEm = financeiroDirecao && financeiroStatus === 'concluido'
                ? (editFinanceiroLiquidadoEm || null)
                : null;

            const response = await fetch(`${API_URL}/empresa/documentos/${selectedDoc.id}`, {
                method: 'PUT',
                headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    titulo: editTitulo || undefined,
                    descricao: editDescricao || null,
                    data_vencimento: editDataVencimento || null,
                    valor_contrato: editValor ? getValorNumerico(editValor) : null,
                    indice_reajuste: editReajuste || null,
                    prazo_meses: editPrazo ? parseInt(editPrazo) : null,
                    tipo_operacao: editTipoOperacao || null,
                    possui_clausula_sensivel: editClausulaSensivel,
                    risco_ativo: editRiscoAtivo,
                    notas_clausula_sensivel: editNotasClausula || null,
                    risco_texto: editRiscoTexto || null,
                    financeiro_direcao: financeiroDirecao,
                    financeiro_status: financeiroStatus,
                    financeiro_liquidado_em: financeiroLiquidadoEm,
                }),
            });
            if (response.ok) {
                fetchDocumentos();
                fetchDocumentoDetalhes(selectedDoc.id);
                setIsEditingDoc(false);
            } else {
                const error = await response.json();
                alert(error.message || 'Erro ao salvar');
            }
        } catch (error) {
            console.error('Erro ao salvar documento:', error);
        } finally {
            setSavingEdit(false);
        }
    };

    const abrirModalVincular = async () => {
        if (!selectedDoc) return;
        setLoadingVincular(true);
        setShowVincularModal(true);
        try {
            const response = await fetch(`${API_URL}/empresa/documentos/${selectedDoc.id}/disponiveis-vincular`, {
                headers: getAuthHeaders(),
            });
            if (response.ok) {
                const docs = await response.json();
                setDocumentosDisponiveis(docs);
            }
        } catch (error) {
            console.error('Erro ao buscar documentos:', error);
        } finally {
            setLoadingVincular(false);
        }
    };

    const handleVincularDocumento = async () => {
        if (!selectedDoc || !documentoSelecionadoVincular || loadingVincular) return;
        setLoadingVincular(true);
        try {
            const response = await fetch(`${API_URL}/empresa/documentos/${selectedDoc.id}/vincular`, {
                method: 'POST',
                headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    documento_vinculado_id: documentoSelecionadoVincular,
                    tipo_vinculo: 'relacionado',
                }),
            });
            const data = await response.json();
            if (response.ok) {
                toast.success('Documento vinculado com sucesso');
                fetchDocumentoDetalhes(selectedDoc.id);
                setShowVincularModal(false);
                setDocumentoSelecionadoVincular(null);
                setSearchVincular('');
            } else {
                toast.error(data.message || 'Erro ao vincular documento');
            }
        } catch (error) {
            console.error('Erro ao vincular documento:', error);
            toast.error('Erro ao vincular documento');
        } finally {
            setLoadingVincular(false);
        }
    };

    const handleDesvincular = async (vinculoId: number) => {
        if (!selectedDoc) return;
        try {
            const response = await fetch(`${API_URL}/empresa/documentos/${selectedDoc.id}/vincular/${vinculoId}`, {
                method: 'DELETE',
                headers: getAuthHeaders(),
            });
            if (response.ok) {
                toast.success('Vínculo removido');
                fetchDocumentoDetalhes(selectedDoc.id);
            } else {
                const data = await response.json();
                toast.error(data.message || 'Erro ao desvincular');
            }
        } catch (error) {
            toast.error('Erro ao desvincular');
        }
    };

    // Funções de Obrigações
    const fetchObrigacoes = async (docId: number) => {
        setLoadingObrigacoes(true);
        try {
            const response = await fetch(`${API_URL}/empresa/documentos/${docId}/obrigacoes`, {
                headers: getAuthHeaders(),
            });
            if (response.ok) {
                const data = await response.json();
                setObrigacoes(data);
            }
        } catch (error) {
            console.error('Erro ao buscar obrigações:', error);
        } finally {
            setLoadingObrigacoes(false);
        }
    };

    const openObrigacaoModal = (obrigacao?: typeof obrigacoes[0]) => {
        if (obrigacao) {
            setEditingObrigacao(obrigacao);
            setObrigacaoForm({
                titulo: obrigacao.titulo,
                descricao: obrigacao.descricao || '',
                data_vencimento: obrigacao.data_vencimento || '',
                status: obrigacao.status,
                notificar_dias_antes: obrigacao.notificar_dias_antes?.toString() || '7',
            });
        } else {
            setEditingObrigacao(null);
            setObrigacaoForm({ titulo: '', descricao: '', data_vencimento: '', status: 'pendente', notificar_dias_antes: '7' });
        }
        setShowObrigacaoModal(true);
    };

    const handleSaveObrigacao = async () => {
        if (!selectedDoc || !obrigacaoForm.titulo || savingObrigacao) return;
        setSavingObrigacao(true);
        try {
            const url = editingObrigacao
                ? `${API_URL}/empresa/obrigacoes/${editingObrigacao.id}`
                : `${API_URL}/empresa/documentos/${selectedDoc.id}/obrigacoes`;
            const method = editingObrigacao ? 'PUT' : 'POST';

            const response = await fetch(url, {
                method,
                headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    titulo: obrigacaoForm.titulo,
                    descricao: obrigacaoForm.descricao || null,
                    data_vencimento: obrigacaoForm.data_vencimento || null,
                    status: obrigacaoForm.status,
                    notificar_dias_antes: obrigacaoForm.notificar_dias_antes ? parseInt(obrigacaoForm.notificar_dias_antes) : null,
                }),
            });
            if (response.ok) {
                toast.success(editingObrigacao ? 'Obrigação atualizada' : 'Obrigação criada');
                fetchObrigacoes(selectedDoc.id);
                setShowObrigacaoModal(false);
            } else {
                const data = await response.json();
                toast.error(data.message || 'Erro ao salvar obrigação');
            }
        } catch (error) {
            toast.error('Erro ao salvar obrigação');
        } finally {
            setSavingObrigacao(false);
        }
    };

    const handleDeleteObrigacao = async (obrigacaoId: number) => {
        if (!selectedDoc) return;
        if (!confirm('Excluir esta obrigação?')) return;
        try {
            const response = await fetch(`${API_URL}/empresa/obrigacoes/${obrigacaoId}`, {
                method: 'DELETE',
                headers: getAuthHeaders(),
            });
            if (response.ok) {
                toast.success('Obrigação excluída');
                fetchObrigacoes(selectedDoc.id);
            } else {
                toast.error('Erro ao excluir obrigação');
            }
        } catch (error) {
            toast.error('Erro ao excluir');
        }
    };

    const handleQuickPreview = async (doc: Documento) => {
        const tipo = (doc.tipo_arquivo || '').toLowerCase();

        // PDF e Word → OnlyOffice viewer em página dedicada
        if (tipo === 'pdf' || tipo === 'docx' || tipo === 'doc') {
            navigate(`/documentos/${doc.id}/preview-onlyoffice`);
            return;
        }

        // Outros tipos (HTML, texto) → DocumentViewer em modal
        try {
            const response = await fetch(`${API_URL}/empresa/documentos/${doc.id}/download?t=${Date.now()}`, {
                headers: getAuthHeaders(),
                cache: 'no-store',
            });
            if (!response.ok) {
                toast.error('Erro ao carregar documento para pré-visualização');
                return;
            }
            const arrayBuffer = await response.arrayBuffer();
            const text = new TextDecoder().decode(arrayBuffer);
            setQuickPreviewType('html');
            setQuickPreviewHtml(text);
            setQuickPreviewBuffer(null);
            setQuickPreviewDoc(doc);
        } catch (error) {
            console.error('Erro ao pré-visualizar:', error);
            toast.error('Erro ao carregar pré-visualização');
        }
    };

    const handleDownload = async (doc: Documento) => {
        try {
            const response = await fetch(`${API_URL}/empresa/documentos/${doc.id}/download?t=${Date.now()}`, {
                headers: getAuthHeaders(),
                cache: 'no-store',
            });
            if (response.ok) {
                const blob = await response.blob();
                const url = window.URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = `${doc.titulo}.${doc.tipo_arquivo}`;
                document.body.appendChild(a);
                a.click();
                window.URL.revokeObjectURL(url);
                a.remove();
            }
        } catch (error) {
            console.error('Erro ao baixar documento:', error);
        }
    };

    const handleDownloadFormato = async (doc: Documento, formato: 'pdf' | 'docx') => {
        try {
            toast.success(`Gerando ${formato.toUpperCase()}...`);
            const response = await fetch(`${API_URL}/empresa/documentos/${doc.id}/baixar/${formato}?t=${Date.now()}`, {
                headers: getAuthHeaders(),
                cache: 'no-store',
            });
            if (response.ok) {
                const blob = await response.blob();
                const url = window.URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = `${doc.titulo}.${formato}`;
                document.body.appendChild(a);
                a.click();
                window.URL.revokeObjectURL(url);
                a.remove();
            } else {
                const data = await response.json().catch(() => null);
                toast.error(data?.message || `Não foi possível baixar como ${formato.toUpperCase()}`);
            }
        } catch (error) {
            console.error('Erro ao baixar documento:', error);
            toast.error('Erro ao baixar documento');
        }
    };

    const handleDownloadAssinado = async (doc: Documento) => {
        try {
            toast.success('Obtendo documento assinado...');
            const response = await fetch(`${API_URL}/empresa/documentos/${doc.id}/download-assinado`, {
                headers: getAuthHeaders(),
            });
            const data = await response.json();

            if (response.ok && data.download_url) {
                // Abrir URL de download em nova aba
                window.open(data.download_url, '_blank');
                toast.success('Download do documento assinado iniciado!');
            } else {
                toast.error(data.message || 'Erro ao obter documento assinado');
            }
        } catch (error) {
            console.error('Erro ao baixar documento assinado:', error);
            toast.error('Erro ao baixar documento assinado');
        }
    };

    // Pre-visualizar documento assinado — baixa PDF e abre no OnlyOffice
    // `onIndisponivel` é um fallback opcional: quando informado (hoje só pelo item
    // "Ver documento" do menu de ações), uma falha ao carregar o assinado (ex.: arquivo
    // ainda processando logo após o webhook marcar status "assinado") cai para essa
    // callback em vez de só mostrar o toast de erro. Chamadores que não passam esse
    // callback (ex.: modal "Qual versão deseja abrir?", onde o usuário já escolheu
    // explicitamente "assinado") mantêm o comportamento antigo, sem fallback automático.
    const handleQuickPreviewAssinado = async (doc: Documento, onIndisponivel?: () => void) => {
        try {
            toast.success('Carregando documento assinado...');
            const response = await fetch(`${API_URL}/empresa/documentos/${doc.id}/prepare-assinado-temp`, {
                headers: getAuthHeaders(),
                cache: 'no-store',
            });
            if (!response.ok) {
                if (onIndisponivel) {
                    toast.error('Documento assinado ainda não disponível — mostrando a versão original.');
                    onIndisponivel();
                    return;
                }
                let msg = 'Erro ao carregar documento assinado';
                try { const data = await response.json(); msg = data.message || msg; } catch { /* ignore */ }
                toast.error(msg);
                return;
            }
            const data = await response.json();
            // "from" leva de volta ao documento especifico (nao a lista genérica) — sem isso,
            // sair da pre-visualizacao do assinado te jogava na lista em vez de reabrir o
            // documento que voce estava vendo.
            navigate(`/documentos/preview-temp/${data.token}?from=${encodeURIComponent(`/arquivos?documento=${doc.id}`)}`);
        } catch (error) {
            console.error('Erro ao pré-visualizar assinado:', error);
            if (onIndisponivel) {
                toast.error('Documento assinado ainda não disponível — mostrando a versão original.');
                onIndisponivel();
                return;
            }
            toast.error('Erro ao carregar pré-visualização');
        }
    };

    const handleReplaceFile = async (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file || !selectedDoc) return;
        setReplacingFile(true);
        try {
            const formData = new FormData();
            formData.append('arquivo', file);
            const response = await fetch(`${API_URL}/empresa/documentos/${selectedDoc.id}/upload`, {
                method: 'POST',
                headers: getAuthHeaders(),
                body: formData,
            });
            if (response.ok) {
                toast.success('Arquivo substituído com sucesso!');
                fetchDocumentos();
                fetchDocumentoDetalhes(selectedDoc.id);
            } else {
                const data = await response.json();
                toast.error(data.message || 'Erro ao substituir arquivo');
            }
        } catch (error) {
            console.error('Erro ao substituir arquivo:', error);
            toast.error('Erro ao substituir arquivo');
        } finally {
            setReplacingFile(false);
            if (replaceFileInputRef.current) replaceFileInputRef.current.value = '';
        }
    };

    // S8: espelha a checagem do backend (DocumentoController::destroy) — um
    // documento com envelope de assinatura ativo (enviado, aguardando
    // assinaturas) nao pode ser excluido. Uma vez cancelado ou concluido o
    // envelope, o status do documento sai de 'enviado_assinatura', entao
    // basta olhar o status.
    const possuiEnvelopeAtivo = (doc: Documento) => doc.status === 'enviado_assinatura';

    const handleExcluirDocumento = (doc: Documento) => {
        if (!podeExcluir) {
            toast.error('Você não tem permissão para excluir documentos');
            return;
        }
        if (possuiEnvelopeAtivo(doc)) {
            toast.error('Cancele o envelope de assinatura antes de excluir o documento.');
            return;
        }
        setDocumentoParaExcluir(doc);
        setShowConfirmExcluirModal(true);
    };

    const confirmarExcluirDocumento = async () => {
        if (!documentoParaExcluir) return;

        setLoadingExcluir(true);
        try {
            const response = await fetch(`${API_URL}/empresa/documentos/${documentoParaExcluir.id}`, {
                method: 'DELETE',
                headers: getAuthHeaders(),
            });

            const data = await response.json();

            if (response.ok) {
                toast.success('Documento excluído com sucesso!');
                setSelectedDoc(null);
                fetchDocumentos();
                fetchPastas();
            } else {
                toast.error(data.mensagem || data.message || 'Erro ao excluir documento');
            }
        } catch (error) {
            console.error('Erro ao excluir documento:', error);
            toast.error('Erro ao excluir documento');
        } finally {
            setLoadingExcluir(false);
            setShowConfirmExcluirModal(false);
            setDocumentoParaExcluir(null);
        }
    };

    // Funções de Assinatura Digital ClickSign
    const fetchStatusAssinatura = async (docId: number) => {
        try {
            const res = await fetch(`${API_URL}/empresa/documentos/${docId}/status-assinatura`, {
                headers: getAuthHeaders(),
            });
            if (res.ok) {
                const data = await res.json();
                setStatusAssinatura(data);
            }
        } catch (error) {
            console.error('Erro ao buscar status:', error);
        }
    };

    const fetchGreensignDisponivel = async () => {
        if (!temModuloPlano('greensign')) {
            setGreensignDisponivel(false);
            return;
        }
        try {
            const res = await fetch(`${API_URL}/empresa/greensign/disponivel`, { headers: getAuthHeaders() });
            if (res.ok) {
                const data = await res.json();
                setGreensignDisponivel(!!data.disponivel);
                setArUso(data.uso || null);
            }
        } catch {
            setGreensignDisponivel(false);
        }
    };

    const fetchArDigital = async (docId: number) => {
        if (!temModuloPlano('greensign')) return;
        try {
            const res = await fetch(`${API_URL}/empresa/greensign/documentos/${docId}/ar-digital`, {
                headers: getAuthHeaders(),
            });
            if (res.ok) {
                const data = await res.json();
                setArDigitalEnvios(data.envios || []);
            }
        } catch (error) {
            console.error('Erro ao buscar AR digital:', error);
        }
    };

    const abrirModalArDigital = () => {
        if (!selectedDoc) return;
        setArAssunto(selectedDoc.titulo);
        setArCorpo(`Segue em anexo o documento "${selectedDoc.titulo}" para sua ciência.`);
        setArDestinatarios([{ nome: '', email: '' }]);
        setArAnexosExtras([]);
        setArTipo('');
        setArProvidencia('');
        setArPrazoRegra('');
        setArPrazoDias('15');
        setArPrazoDataFixa('');
        setArResponsavelId(null);
        setArEquipe([]);
        setArEtapa('formulario');
        carregarArDocsParaAnexar();
        carregarPartesEmpresa();
        carregarUsuariosEmpresa();
        setShowArDigitalModal(true);
    };

    const carregarUsuariosEmpresa = async () => {
        if (usuariosEmpresa.length > 0 || carregandoUsuarios) return;
        setCarregandoUsuarios(true);
        try {
            const res = await fetch(`${API_URL}/empresa/usuarios`, { headers: getAuthHeaders() });
            if (res.ok) {
                const data = await res.json();
                // O "id" que a API devolve por usuario e o id do VINCULO (user_empresa),
                // nao o id do usuario -- usar user_id, que e o que o backend de
                // notificacao extrajudicial espera pra responsavel_id/equipe_ids.
                const lista = (data.usuarios || []).map((u: any) => ({ id: u.user_id, name: u.name, email: u.email }));
                setUsuariosEmpresa(lista);
            }
        } catch {
            // silencioso
        } finally {
            setCarregandoUsuarios(false);
        }
    };

    const adicionarArEquipe = (usuario: { id: number; name: string }) => {
        setArEquipe(prev => prev.some(u => u.id === usuario.id) ? prev : [...prev, usuario]);
    };

    // Adiciona destinatário do AR digital a partir de uma Parte cadastrada
    const adicionarArDestinatarioDeParte = (parte: Parte, origem: 'parte' | 'conjuge' = 'parte') => {
        const dados = origem === 'conjuge' ? dadosSignatarioDeConjuge(parte) : dadosSignatarioDeParte(parte);
        if (!dados.email) {
            toast.error(origem === 'conjuge'
                ? 'O cônjuge não possui e-mail cadastrado'
                : 'Esta parte não possui e-mail cadastrado');
            return;
        }
        setArDestinatarios(prev => {
            const idxVazio = prev.findIndex(d => !d.nome && !d.email);
            const novoItem = { nome: dados.nome, email: dados.email, parteId: parte.id, origem };
            if (idxVazio >= 0) {
                const novos = [...prev];
                novos[idxVazio] = novoItem;
                return novos;
            }
            return [...prev, novoItem];
        });
    };

    // Carrega documentos disponiveis pra anexar ao e-mail (mesma logica de vincular)
    const carregarArDocsParaAnexar = async () => {
        if (!selectedDoc) return;
        try {
            const res = await fetch(`${API_URL}/empresa/documentos/${selectedDoc.id}/disponiveis-vincular`, { headers: getAuthHeaders() });
            if (res.ok) {
                const data = await res.json();
                setArDocsParaAnexar(data.documentos || []);
            }
        } catch {
            // silencioso
        }
    };

    /** Os destinatários que de fato vão para a API (linha em branco não conta). */
    const arDestinatariosValidos = () => arDestinatarios
        .map(d => ({ nome: d.nome.trim(), email: d.email.trim(), parte_id: d.parteId, origem: d.origem }))
        .filter(d => d.email);

    /**
     * A mesma validação de sempre, agora no botão "Continuar": a etapa de
     * revisão só faz sentido depois que o formulário está completo.
     */
    const validarNotificacao = () => {
        if (arDestinatariosValidos().length === 0) {
            toast.error('Informe ao menos um destinatário com e-mail.');
            return false;
        }
        if (arPrazoRegra === 'data_fixa' && !arPrazoDataFixa) { toast.error('Informe a data limite do prazo.'); return false; }
        if (arPrazoRegra && arPrazoRegra !== 'data_fixa' && !arPrazoDias.trim()) { toast.error('Informe os dias de prazo.'); return false; }
        return true;
    };

    /**
     * A data limite que o backend vai gravar, calculada aqui só para o usuário
     * conferir antes de confirmar -- a conta é a mesma do
     * NotificacaoExtrajudicialController::store. `contado_entrega` e
     * `contado_abertura` não têm data nenhuma até a GreenSign confirmar o
     * evento, e por isso devolvem null (a revisão diz isso em texto).
     */
    const arDataLimitePrevista = (): string | null => {
        if (arPrazoRegra === 'data_fixa') return arPrazoDataFixa || null;
        if (arPrazoRegra !== 'contado_envio') return null;
        const dias = Number(arPrazoDias);
        if (!Number.isFinite(dias) || dias <= 0) return null;
        // Data local montada à mão: toISOString() converte para UTC e pode
        // devolver o dia anterior dependendo do fuso.
        const d = new Date();
        d.setDate(d.getDate() + dias);
        return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    };

    const enviarNotificacao = async () => {
        if (!selectedDoc) return;
        const dests = arDestinatariosValidos();
        if (!validarNotificacao()) return;

        setLoadingArDigital(true);
        try {
            const res = await fetch(`${API_URL}/empresa/documentos/${selectedDoc.id}/notificacoes-extrajudiciais`, {
                method: 'POST',
                headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    tipo: arTipo.trim() || undefined,
                    assunto: arAssunto.trim() || undefined,
                    corpo: arCorpo.trim() || undefined,
                    destinatarios: dests,
                    providencia_exigida: arProvidencia.trim() || undefined,
                    prazo_regra: arPrazoRegra || undefined,
                    prazo_dias: arPrazoRegra && arPrazoRegra !== 'data_fixa' ? Number(arPrazoDias) : undefined,
                    prazo_data_fixa: arPrazoRegra === 'data_fixa' ? arPrazoDataFixa : undefined,
                    responsavel_id: arResponsavelId || undefined,
                    equipe_ids: arEquipe.map(u => u.id),
                    anexos_documento_ids: arAnexosExtras.map(a => a.id),
                }),
            });
            const data = await res.json();
            if (res.ok) {
                toast.success(data.mensagem || 'Notificação enviada!');
                setShowArDigitalModal(false);
                fetchArDigital(selectedDoc.id);
                fetchGreensignDisponivel();
            } else {
                toast.error(data.mensagem || data.message || 'Falha ao enviar notificação.');
            }
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setLoadingArDigital(false);
        }
    };

    const atualizarStatusArDigital = async (envioId: number) => {
        if (!selectedDoc) return;
        setLoadingAtualizarAr(true);
        try {
            const res = await fetch(`${API_URL}/empresa/greensign/documentos/${selectedDoc.id}/ar-digital/${envioId}/atualizar`, {
                method: 'POST',
                headers: getAuthHeaders(),
            });
            if (res.ok) {
                toast.success('Status AR atualizado!');
                fetchArDigital(selectedDoc.id);
            } else {
                const data = await res.json();
                toast.error(data.message || 'Erro ao atualizar status AR');
            }
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setLoadingAtualizarAr(false);
        }
    };

    // Baixa o ARQUIVO do laudo de verdade (bytes autenticados pelo backend --
    // a laudo_url crua é da API da GreenSign, não um link público, então
    // abrir ela direto no navegador não funciona). Se ainda não sabe se o
    // laudo existe (sem cache), consulta a GreenSign primeiro; se já sabe,
    // pula direto pro download.
    const baixarLaudo = async (envioId: number, email: string, laudoUrlCache?: string | null) => {
        if (!selectedDoc) return;
        setLoadingLaudoEmail(email);
        try {
            if (!laudoUrlCache) {
                const resConsulta = await fetch(`${API_URL}/empresa/greensign/documentos/${selectedDoc.id}/ar-digital/${envioId}/laudo`, {
                    method: 'POST',
                    headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                    body: JSON.stringify({ email }),
                });
                const dataConsulta = await resConsulta.json();
                if (!resConsulta.ok || !dataConsulta.sucesso || !dataConsulta.laudo_url) {
                    toast.error(dataConsulta.message || 'O laudo ainda não foi disponibilizado pela API da GreenSign.');
                    return;
                }
                fetchArDigital(selectedDoc.id);
            }

            const resArquivo = await fetch(`${API_URL}/empresa/greensign/documentos/${selectedDoc.id}/ar-digital/${envioId}/laudo/arquivo?email=${encodeURIComponent(email)}`, {
                headers: getAuthHeaders(),
            });
            if (!resArquivo.ok) {
                const erro = await resArquivo.json().catch(() => ({}));
                toast.error(erro.message || 'Erro ao baixar o laudo.');
                return;
            }
            const blob = await resArquivo.blob();
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `${selectedDoc.titulo}-laudo.pdf`;
            document.body.appendChild(a);
            a.click();
            window.URL.revokeObjectURL(url);
            a.remove();
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setLoadingLaudoEmail(null);
        }
    };

    const labelStatusAr = (status: string) => {
        const map: Record<string, string> = {
            enviado: 'Enviado',
            entregue: 'Entregue',
            visualizado: 'Visualizado',
            erro: 'Erro',
            cancelado: 'Cancelado',
        };
        return map[status] || status;
    };

    const atualizarStatusAssinatura = async () => {
        if (!selectedDoc) return;
        // Verifica se o documento tem assinatura digital antes de tentar atualizar
        if (!statusAssinatura || !statusAssinatura.enviado) {
            toast.error('Este documento não foi enviado para assinatura digital');
            return;
        }
        setLoadingAtualizarStatus(true);
        try {
            const res = await fetch(`${API_URL}/empresa/documentos/${selectedDoc.id}/atualizar-status-multi`, {
                headers: getAuthHeaders(),
            });
            if (res.ok) {
                const data = await res.json();
                toast.success('Status atualizado!');
                fetchStatusAssinatura(selectedDoc.id);
                fetchDocumentos();
                fetchDocumentoDetalhes(selectedDoc.id);
            } else if (res.status === 400) {
                // Erro esperado: documento não foi enviado para assinatura
                const data = await res.json();
                toast.error(data.message || 'Documento não tem assinatura digital');
            } else {
                toast.error('Erro ao atualizar status');
            }
        } catch (error) {
            toast.error('Erro de conexão');
        } finally {
            setLoadingAtualizarStatus(false);
        }
    };

    // Abre modal de confirmação
    const abrirConfirmCancelar = () => {
        setShowConfirmCancelarModal(true);
    };

    // Executa o cancelamento após confirmação
    const confirmarCancelarAssinatura = async () => {
        if (!selectedDoc) return;

        setShowConfirmCancelarModal(false);
        setLoadingCancelarAssinatura(true);
        try {
            const res = await fetch(`${API_URL}/empresa/documentos/${selectedDoc.id}/cancelar-assinatura-multi`, {
                method: 'POST',
                headers: getAuthHeaders(),
            });
            const data = await res.json();
            if (res.ok && data.sucesso) {
                toast.success('Assinatura cancelada!');
                setStatusAssinatura(null);
                setShowAssinaturaModal(false);
                fetchDocumentos();
                fetchDocumentoDetalhes(selectedDoc.id);
            } else {
                toast.error(data.message || 'Erro ao cancelar');
            }
        } catch (error) {
            toast.error('Erro de conexão');
        } finally {
            setLoadingCancelarAssinatura(false);
        }
    };

    const reenviarNotificacao = async () => {
        if (!selectedDoc) return;
        try {
            const res = await fetch(`${API_URL}/empresa/documentos/${selectedDoc.id}/reenviar-notificacao-multi`, {
                method: 'POST',
                headers: getAuthHeaders(),
            });
            const data = await res.json();
            if (res.ok && data.sucesso) {
                toast.success('Notificação reenviada aos signatários!');
            } else {
                toast.error(data.message || 'Erro ao reenviar');
            }
        } catch (error) {
            toast.error('Erro de conexão');
        }
    };

    // Faz a chamada ao endpoint multi e devolve {res, data}. Se o backend devolver
    // 409 + requires_confirmation, pergunta ao usuario e (se ele aceitar) refaz com force=true.
    const postEnvioAssinaturaMulti = async (body: any): Promise<{ ok: boolean; data: any }> => {
        let res = await fetch(`${API_URL}/empresa/documentos/enviar-assinatura-multi`, {
            method: 'POST',
            headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
            body: JSON.stringify(body),
        });
        let data = await res.json();
        if (res.status === 409 && data?.requires_confirmation) {
            const aceitar = window.confirm(data.message || 'Documento ja enviado para assinatura. Deseja reenviar mesmo assim?');
            if (!aceitar) return { ok: false, data: { canceled: true } };
            res = await fetch(`${API_URL}/empresa/documentos/enviar-assinatura-multi`, {
                method: 'POST',
                headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                body: JSON.stringify({ ...body, force: true }),
            });
            data = await res.json();
        }
        // Guarda do cônjuge (revisão rodada 2, residuo de C1/I4): o backend
        // detectou uma parte ativa com âncora de cônjuge no modelo mas sem
        // signatário cônjuge na lista enviada -- mostra a mensagem com opção
        // de confirmar o envio mesmo assim (reenvia com ignorar_conjuge=true).
        // Cobre também o caso em que o front não sabia da pendência (ex.:
        // signatarios-sugeridos falhou e caiu no fallback local, que não tem
        // a lógica de cônjuge).
        if (res.status === 422 && data?.erro === 'conjuge_ausente') {
            const aceitar = window.confirm(
                `${data.mensagem || 'O modelo exige a assinatura do cônjuge de uma das partes.'} Confirmar envio mesmo assim?`
            );
            if (!aceitar) return { ok: false, data: { canceled: true } };
            res = await fetch(`${API_URL}/empresa/documentos/enviar-assinatura-multi`, {
                method: 'POST',
                headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                body: JSON.stringify({ ...body, opcoes: { ...(body.opcoes || {}), ignorar_conjuge: true } }),
            });
            data = await res.json();
        }
        return { ok: res.ok, data };
    };

    const handleEnviarAssinatura = async () => {
        if (!selectedDoc) return;

        // I4: uma linha "pendente" (o modelo pede assinatura do cônjuge de uma
        // parte, mas ele não está cadastrado) totalmente vazia seria descartada
        // em silêncio pelo filtro de "linhas preenchidas" abaixo — bloqueia
        // ANTES disso, nomeando a linha, em vez de enviar sem o cônjuge que o
        // modelo previa.
        const pendentesNaoResolvidos = signatarios.filter(s => s.pendente && !s.nome.trim() && !s.email.trim());
        if (pendentesNaoResolvidos.length > 0) {
            const labels = pendentesNaoResolvidos.map(s => s.label || 'cônjuge pendente').join(', ');
            toast.error(`Preencha nome e e-mail ou remova a(s) linha(s) pendente(s): ${labels}.`);
            return;
        }

        // Validar signatários — linhas totalmente vazias (slots de template não preenchidos)
        // são ignoradas silenciosamente, mas uma linha parcialmente preenchida (ex.: tem nome
        // mas não tem e-mail, porque a Parte cadastrada não tem e-mail) BLOQUEIA o envio em vez
        // de ser descartada sem aviso — do contrário o documento é enviado sem aquele signatário
        // e ninguém percebe.
        const linhasPreenchidas = signatarios.filter(s => s.nome.trim() || s.email.trim() || s.telefone?.trim());
        const semContato = linhasPreenchidas.filter(s => !s.email.trim() && !s.telefone?.trim());
        if (semContato.length > 0) {
            const nomes = semContato.map(s => s.nome.trim() || 'signatário sem nome').join(', ');
            toast.error(`Cadastre e-mail ou telefone para continuar: ${nomes} não possui nenhum dos dois.`);
            return;
        }
        const semEmail = linhasPreenchidas.filter(s => !s.email.trim());
        if (semEmail.length > 0) {
            const nomes = semEmail.map(s => s.nome.trim() || 'signatário sem nome').join(', ');
            toast.error(`Cadastre um e-mail para continuar: ${nomes} está sem e-mail.`);
            return;
        }
        if (linhasPreenchidas.length === 0) {
            toast.error('Adicione pelo menos um signatário com nome e email');
            return;
        }
        const signatariosValidos = linhasPreenchidas;

        // Validar que todos os nomes têm pelo menos 2 palavras (requisito ClickSign)
        const nomeInvalido = signatariosValidos.find(s => s.nome.trim().split(/\s+/).length < 2);
        if (nomeInvalido) {
            toast.error(`O nome "${nomeInvalido.nome}" precisa ter nome e sobrenome (ex: "João Silva")`);
            return;
        }

        if (!provedorSelecionado) {
            toast.error('Selecione um provedor de assinatura.');
            return;
        }

        const documentoIds = [selectedDoc.id, ...anexosAssinatura.map(a => a.id)];

        setEnviandoAssinatura(true);
        try {
            const { ok, data } = await postEnvioAssinaturaMulti({
                provider: provedorSelecionado,
                documento_ids: documentoIds,
                signatarios: signatariosValidos.map(s => ({
                    nome: s.nome, email: s.email, telefone: s.telefone || '', papel: s.papel,
                })),
                // true quando o usuário já confirmou explicitamente que quer
                // enviar sem a assinatura de algum cônjuge (ao remover a linha
                // dele -- ver removerSignatario). Sem isso, a guarda do backend
                // (DocuSignService::aplicarGuardaConjuge) bloquearia de novo.
                opcoes: { ignorar_conjuge: ignorarConjugeRef.current },
            });
            if (data?.canceled) return;
            if (ok && (data.sucesso || data.envelope_id)) {
                toast.success(`Enviado via ${provedorSelecionado.toUpperCase()}!`);
                setShowAssinaturaModal(false);
                setSignatarios([{ nome: '', email: '', telefone: '' }]);
                setAnexosAssinatura([]);
                fetchStatusAssinatura(selectedDoc.id);
                fetchDocumentos();
            } else {
                toast.error(data.mensagem || data.message || 'Erro ao enviar');
            }
        } catch (error) {
            toast.error('Erro de conexão');
        } finally {
            setEnviandoAssinatura(false);
        }
    };

    // Extrai dados de signatário (nome/email/telefone) de uma Parte cadastrada.
    // PJ: usa o representante legal; PF: usa os dados da própria parte.
    const dadosSignatarioDeParte = (parte: Parte) => {
        if (parte.tipo === 'pj') {
            return {
                nome: parte.representante_legal_nome || parte.nome_fantasia || parte.razao_social || '',
                email: parte.email_representante || parte.email || '',
                telefone: parte.telefone_representante || parte.telefone || '',
            };
        }
        return {
            nome: parte.nome_fantasia || parte.razao_social || '',
            email: parte.email || '',
            telefone: parte.telefone || '',
        };
    };

    // Dados de signatário do cônjuge (quando parte.conjuge=true)
    const dadosSignatarioDeConjuge = (parte: Parte) => ({
        nome: parte.conjuge_nome || '',
        email: parte.conjuge_email || '',
        telefone: parte.conjuge_telefone || '',
    });

    // Monta as opções do Select: 1 por parte e +1 por cônjuge (quando houver)
    type OpcaoSignatario = {
        value: string;
        label: string;
        parte: Parte;
        origem: 'parte' | 'conjuge';
    };
    const opcoesSignatariosDePartes = (lista: Parte[]): OpcaoSignatario[] => {
        const opcoes: OpcaoSignatario[] = [];
        lista.forEach(p => {
            const dados = dadosSignatarioDeParte(p);
            const nomeExib = p.nome_fantasia || p.razao_social || dados.nome || 'Sem nome';
            opcoes.push({
                value: `parte-${p.id}`,
                label: dados.email ? `${nomeExib} — ${dados.email}` : nomeExib,
                parte: p,
                origem: 'parte',
            });
            if (p.conjuge && (p.conjuge_nome || p.conjuge_email)) {
                const conj = dadosSignatarioDeConjuge(p);
                const baseNome = p.nome_fantasia || p.razao_social || 'parte';
                const label = conj.email
                    ? `${conj.nome || 'Cônjuge'} (cônjuge de ${baseNome}) — ${conj.email}`
                    : `${conj.nome || 'Cônjuge'} (cônjuge de ${baseNome})`;
                opcoes.push({
                    value: `conjuge-${p.id}`,
                    label,
                    parte: p,
                    origem: 'conjuge',
                });
            }
        });
        return opcoes;
    };

    const filtrarOpcaoSignatario = (opt: { data: OpcaoSignatario }, raw: string) => {
        const q = raw.trim().toLowerCase();
        if (!q) return true;
        const { parte, origem } = opt.data;
        const campos = origem === 'conjuge'
            ? [parte.conjuge_nome, parte.conjuge_documento, parte.conjuge_email, parte.nome_fantasia, parte.razao_social]
            : [parte.nome_fantasia, parte.razao_social, parte.documento, parte.email, parte.representante_legal_nome, parte.email_representante];
        return campos.some(v => v?.toLowerCase().includes(q));
    };

    const carregarPartesEmpresa = async () => {
        if (!empresaId || partesEmpresa.length > 0 || carregandoPartes) return;
        setCarregandoPartes(true);
        try {
            const res = await fetch(`${API_URL}/empresa/partes?empresa_id=${empresaId}`, {
                headers: getAuthHeaders(),
            });
            if (res.ok) {
                const data = await res.json();
                setPartesEmpresa(Array.isArray(data) ? data : []);
            }
        } catch {
            // silencioso: o seletor apenas fica vazio
        } finally {
            setCarregandoPartes(false);
        }
    };

    // Carrega provedores de assinatura ativos da empresa
    const carregarProvedoresAssinatura = async () => {
        try {
            const res = await fetch(`${API_URL}/empresa/assinadores`, { headers: getAuthHeaders() });
            if (!res.ok) return;
            const data = await res.json();
            const lista = data.providers || [];
            setProvedoresDisponiveis(lista);
            if (lista.length > 0) {
                setProvedorSelecionado(prev => prev ?? lista[0].id);
            }
        } catch {
            // silencioso — modal cai no estado "nenhum configurado"
        }
    };

    // Carrega documentos disponiveis pra anexar (mesma logica de vincular)
    const carregarDocsParaAnexar = async () => {
        if (!selectedDoc) return;
        try {
            const res = await fetch(`${API_URL}/empresa/documentos/${selectedDoc.id}/disponiveis-vincular`, { headers: getAuthHeaders() });
            if (res.ok) {
                const data = await res.json();
                setDocsParaAnexar(data.documentos || []);
            }
        } catch {
            // silencioso
        }
    };

    // Monta a lista de signatários LOCALMENTE a partir das partes já
    // carregadas em memória (selectedDoc.partes) -- sem depender de rede.
    // Usada como pré-preenchimento imediato ao abrir o modal e como
    // fallback se a busca de signatarios-sugeridos falhar (I5): antes dessa
    // função, uma falha de rede deixava o modal com 1 linha em branco sem
    // nenhum contexto, mesmo com os dados da parte já disponíveis.
    const construirSignatariosLocais = (doc: Documento): { nome: string; email: string; telefone: string; papel?: string }[] => {
        const partesDoc = (doc.partes || []).filter((dp): dp is DocumentoParte & { parte: Parte } => !!dp.parte);
        if (partesDoc.length === 0) return [{ nome: '', email: '', telefone: '' }];
        return partesDoc.map(dp => {
            const dados = dadosSignatarioDeParte(dp.parte);
            return { nome: dados.nome, email: dados.email, telefone: dados.telefone, papel: dp.papel };
        });
    };

    // Busca a lista de signatários sugerida pro documento: uma linha por parte
    // vinculada a ele, mais o cônjuge de cada parte cujo modelo tenha âncora
    // {{ASSINATURA_CONJUGE_PARTE_N}}/{{RUBRICA_CONJUGE_PARTE_N}} (ver
    // SignatarioAssinaturaService no backend). Cônjuge sem e-mail cadastrado
    // ainda entra na lista (linha com e-mail vazio, editável) -- é a validação
    // de handleEnviarAssinatura que bloqueia o envio nesse caso, em vez de
    // descartar o cônjuge em silêncio (S23). Cônjuge SEM CADASTRO nenhum
    // entra como linha "pendente" (I4), tratada à parte no render e na
    // validação de envio.
    const carregarSignatariosSugeridos = async (documentoId: number) => {
        signatariosSugeridosDocIdRef.current = documentoId;
        try {
            const res = await fetch(`${API_URL}/empresa/documentos/${documentoId}/signatarios-sugeridos`, {
                headers: getAuthHeaders(),
            });
            // Resposta de uma requisição obsoleta (usuário já trocou de
            // documento) -- descarta sem tocar no estado atual (I5).
            if (signatariosSugeridosDocIdRef.current !== documentoId) return;
            if (!res.ok) throw new Error('Falha ao buscar signatários sugeridos');

            const data = await res.json();
            const sugeridos = (data.signatarios || []) as Array<{ papel: string; label: string; nome: string; email: string; telefone: string; pendente?: boolean }>;
            if (sugeridos.length > 0 && !signatariosEditadosRef.current) {
                setSignatarios(sugeridos.map(s => ({
                    nome: s.nome, email: s.email, telefone: s.telefone, label: s.label, papel: s.papel, pendente: s.pendente,
                })));
            }
        } catch {
            if (signatariosSugeridosDocIdRef.current !== documentoId) return;
            if (signatariosEditadosRef.current) return; // usuário já mexeu, não pisa em cima
            // Falha de rede/servidor: cai no fallback local a partir das
            // partes já carregadas em memória, em vez de deixar o modal com
            // 1 linha em branco sem explicação (I5).
            toast.error('Não foi possível carregar os signatários sugeridos automaticamente. Preencha manualmente ou tente novamente.');
            if (selectedDoc && selectedDoc.id === documentoId) {
                setSignatarios(construirSignatariosLocais(selectedDoc));
            }
        }
    };

    // Abrir modal de assinatura simplificado (usa as partes vinculadas ao documento)
    const abrirModalAssinatura = () => {
        if (!selectedDoc) {
            toast.error('Selecione um documento');
            return;
        }
        // Reset dos anexos a cada abertura
        setAnexosAssinatura([]);
        carregarProvedoresAssinatura();
        carregarDocsParaAnexar();

        // Pré-preenche IMEDIATAMENTE com as partes já carregadas em memória
        // (sem depender de rede, I5) -- carregarSignatariosSugeridos pode
        // substituir por uma lista mais completa (com cônjuge automático)
        // quando a resposta chegar, mas nunca deixa o modal com uma linha em
        // branco sem contexto nem pisa em cima do que o usuário já digitou.
        signatariosEditadosRef.current = false;
        ignorarConjugeRef.current = false;
        setSignatarios(construirSignatariosLocais(selectedDoc));
        carregarSignatariosSugeridos(selectedDoc.id);

        carregarPartesEmpresa();
        setShowAssinaturaModal(true);
    };

    // Adiciona signatário a partir de uma Parte cadastrada (preenche campos vazios primeiro)
    const adicionarSignatarioDeParte = (parte: Parte, origem: 'parte' | 'conjuge' = 'parte') => {
        const dados = origem === 'conjuge' ? dadosSignatarioDeConjuge(parte) : dadosSignatarioDeParte(parte);
        if (!dados.nome && !dados.email) {
            toast.error(origem === 'conjuge'
                ? 'O cônjuge não possui nome ou e-mail cadastrados'
                : 'Esta parte não possui nome ou e-mail cadastrados');
            return;
        }
        // Nome preenchido mas sem nenhum contato válido: bloqueia aqui — sem este aviso, o
        // signatário entrava na lista com e-mail vazio e era descartado em silêncio no envio.
        if (!dados.email && !dados.telefone) {
            toast.error(origem === 'conjuge'
                ? 'O cônjuge não possui e-mail nem telefone cadastrados. Cadastre um dos dois para enviar para assinatura.'
                : 'Esta parte não possui e-mail nem telefone cadastrados. Cadastre um dos dois para enviar para assinatura.');
            return;
        }
        if (!dados.email) {
            toast.error(origem === 'conjuge'
                ? 'O cônjuge não possui e-mail cadastrado. Cadastre um e-mail para enviar para assinatura.'
                : 'Esta parte não possui e-mail cadastrado. Cadastre um e-mail para enviar para assinatura.');
            return;
        }
        signatariosEditadosRef.current = true;
        setSignatarios(prev => {
            // Reaproveita um slot vazio (ex.: vindo do modelo) preservando label/variavel
            const idxVazio = prev.findIndex(s => !s.nome && !s.email);
            if (idxVazio >= 0) {
                const novos = [...prev];
                novos[idxVazio] = { ...novos[idxVazio], ...dados };
                return novos;
            }
            return [...prev, dados];
        });
    };

    // Versão para o modal de assinatura em lote (signatariosLote)
    const adicionarSignatarioLoteDeParte = (parte: Parte, origem: 'parte' | 'conjuge' = 'parte') => {
        const dados = origem === 'conjuge' ? dadosSignatarioDeConjuge(parte) : dadosSignatarioDeParte(parte);
        if (!dados.nome && !dados.email) {
            toast.error(origem === 'conjuge'
                ? 'O cônjuge não possui nome ou e-mail cadastrados'
                : 'Esta parte não possui nome ou e-mail cadastrados');
            return;
        }
        if (!dados.email && !dados.telefone) {
            toast.error(origem === 'conjuge'
                ? 'O cônjuge não possui e-mail nem telefone cadastrados. Cadastre um dos dois para enviar para assinatura.'
                : 'Esta parte não possui e-mail nem telefone cadastrados. Cadastre um dos dois para enviar para assinatura.');
            return;
        }
        if (!dados.email) {
            toast.error(origem === 'conjuge'
                ? 'O cônjuge não possui e-mail cadastrado. Cadastre um e-mail para enviar para assinatura.'
                : 'Esta parte não possui e-mail cadastrado. Cadastre um e-mail para enviar para assinatura.');
            return;
        }
        setSignatariosLote(prev => {
            const idxVazio = prev.findIndex(s => !s.nome && !s.email);
            if (idxVazio >= 0) {
                const novos = [...prev];
                novos[idxVazio] = { ...novos[idxVazio], ...dados };
                return novos;
            }
            return [...prev, dados];
        });
    };

    // Abre o modal de assinatura em lote carregando as partes e provedores da empresa
    const abrirAssinaturaLote = () => {
        carregarPartesEmpresa();
        carregarProvedoresAssinatura();
        setShowAssinaturaLoteModal(true);
    };

    // Confirmar assinatura vindo do visualizador
    const handleConfirmAssinaturaFromPositioner = async (
        signatariosData: { id: string; nome: string; email: string; telefone?: string }[],
        positions: { id: string; signatarioId: string; page: number; x: number; y: number; width: number; height: number }[]
    ) => {
        if (!selectedDoc) return;

        setEnviandoAssinatura(true);
        try {
            const signatariosPayload = signatariosData.map(s => ({
                nome: s.nome,
                email: s.email,
                telefone: s.telefone || '',
            }));

            const res = await fetch(`${API_URL}/empresa/documentos/${selectedDoc.id}/enviar-assinatura`, {
                method: 'POST',
                headers: getAuthHeaders(),
                body: JSON.stringify({
                    signatarios: signatariosPayload,
                    posicoes: positions, // Enviar posições para futuro uso
                }),
            });

            const data = await res.json();
            if (res.ok && data.sucesso) {
                toast.success('Documento enviado para assinatura!');
                setShowPdfPositioner(false);
                setPdfUrlForSignature(null);
                fetchStatusAssinatura(selectedDoc.id);
            } else {
                toast.error(data.mensagem || data.message || 'Erro ao enviar');
            }
        } catch (error) {
            toast.error('Erro de conexão');
        } finally {
            setEnviandoAssinatura(false);
        }
    };

    const adicionarSignatario = () => {
        signatariosEditadosRef.current = true;
        setSignatarios([...signatarios, { nome: '', email: '', telefone: '' }]);
    };

    const removerSignatario = (index: number) => {
        if (signatarios.length <= 1) return;

        // Remover a linha do cônjuge (pendente ou já preenchida) é uma decisão
        // deliberada de enviar sem essa assinatura que o modelo pede — confirma
        // explicitamente antes, e só então autoriza o envio a seguir sem ela
        // (ignorar_conjuge=true), pra não ser bloqueado de novo pela guarda do
        // backend (DocuSignService::aplicarGuardaConjuge, revisão rodada 2).
        const papel = signatarios[index]?.papel;
        const matchConjuge = papel?.match(/^CONJUGE_PARTE_(\d+)$/);
        if (matchConjuge) {
            const numeroParte = matchConjuge[1];
            const confirmar = window.confirm(`Enviar sem a assinatura do cônjuge da parte ${numeroParte}?`);
            if (!confirmar) return;
            ignorarConjugeRef.current = true;
        }

        signatariosEditadosRef.current = true;
        setSignatarios(signatarios.filter((_, i) => i !== index));
    };

    const atualizarSignatario = (index: number, campo: string, valor: string) => {
        signatariosEditadosRef.current = true;
        const novos = [...signatarios];
        novos[index] = { ...novos[index], [campo]: valor };
        setSignatarios(novos);
    };

    // Handlers de seleção múltipla
    const toggleDocSelection = (docId: number) => {
        setSelectedDocs(prev => {
            const next = new Set(prev);
            if (next.has(docId)) next.delete(docId);
            else next.add(docId);
            return next;
        });
    };

    // Marca/desmarca todos os documentos da PÁGINA ATUAL (filteredDocs é sempre a página
    // carregada, já que a paginação é feita no servidor). Antes comparava só o tamanho
    // dos conjuntos (`selectedDocs.size === filteredDocs.length`): se a página 2 tivesse,
    // por coincidência, o mesmo número de itens que já estavam selecionados na página 1,
    // o checkbox do cabeçalho aparecia marcado sem nada da página 2 estar selecionado — e
    // clicar nele apagava a seleção da página 1 inteira. Agora comparamos por id: só marca
    // como "tudo selecionado" quando todo item desta página está no conjunto, e o toggle
    // adiciona/remove só os ids desta página, preservando o que foi marcado em outras.
    const toggleSelectAll = () => {
        const idsPagina = filteredDocs.map(d => d.id);
        const todosDaPaginaSelecionados = idsPagina.length > 0 && idsPagina.every(id => selectedDocs.has(id));
        setSelectedDocs(prev => {
            const next = new Set(prev);
            if (todosDaPaginaSelecionados) {
                idsPagina.forEach(id => next.delete(id));
            } else {
                idsPagina.forEach(id => next.add(id));
            }
            return next;
        });
    };

    // Baixa um ZIP com os arquivos dos documentos selecionados na seleção múltipla
    const handleBaixarSelecionados = async () => {
        if (selectedDocs.size === 0) return;
        setBaixandoSelecionados(true);
        try {
            const response = await fetch(`${API_URL}/empresa/documentos/download-lote`, {
                method: 'POST',
                headers: {
                    ...getAuthHeaders(),
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ ids: Array.from(selectedDocs) }),
            });
            if (!response.ok) {
                const data = await response.json().catch(() => null);
                toast.error(data?.message || 'Erro ao baixar documentos selecionados.');
                return;
            }
            const blob = await response.blob();
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `documentos_${new Date().toISOString().slice(0, 10)}.zip`;
            document.body.appendChild(a);
            a.click();
            a.remove();
            window.URL.revokeObjectURL(url);
        } catch (error) {
            console.error('Erro ao baixar documentos selecionados:', error);
            toast.error('Erro ao baixar documentos selecionados.');
        } finally {
            setBaixandoSelecionados(false);
        }
    };

    // Atualiza um único parâmetro de filtro avançado na URL preservando os demais filtros já aplicados
    const aplicarFiltroAvancado = (campo: string, valor: string) => {
        const params = new URLSearchParams(location.search);
        if (valor) params.set(campo, valor); else params.delete(campo);
        navigate({ search: params.toString() }, { replace: true });
    };

    // Mesma ideia de aplicarFiltroAvancado, mas pra lista de ids da tag
    // (`?tags=1,2`) em vez de um único valor.
    const aplicarFiltroTags = (ids: number[]) => {
        const params = new URLSearchParams(location.search);
        if (ids.length > 0) params.set('tags', ids.join(',')); else params.delete('tags');
        navigate({ search: params.toString() }, { replace: true });
    };

    const limparFiltrosAvancados = () => {
        const params = new URLSearchParams(location.search);
        params.delete('parte_id');
        params.delete('tipo_operacao');
        params.delete('data_vencimento_de');
        params.delete('data_vencimento_ate');
        params.delete('tags');
        navigate({ search: params.toString() }, { replace: true });
    };

    const handleEnviarAssinaturaLote = async () => {
        const linhasPreenchidas = signatariosLote.filter(s => s.nome.trim() || s.email.trim() || s.telefone?.trim());
        const semContato = linhasPreenchidas.filter(s => !s.email.trim() && !s.telefone?.trim());
        if (semContato.length > 0) {
            const nomes = semContato.map(s => s.nome.trim() || 'signatário sem nome').join(', ');
            toast.error(`Cadastre e-mail ou telefone para continuar: ${nomes} não possui nenhum dos dois.`);
            return;
        }
        const semEmail = linhasPreenchidas.filter(s => !s.email.trim());
        if (semEmail.length > 0) {
            const nomes = semEmail.map(s => s.nome.trim() || 'signatário sem nome').join(', ');
            toast.error(`Cadastre um e-mail para continuar: ${nomes} está sem e-mail.`);
            return;
        }
        if (linhasPreenchidas.length === 0) {
            toast.error('Adicione pelo menos um signatário com nome e email');
            return;
        }
        const signatariosValidos = linhasPreenchidas;
        const nomeInvalido = signatariosValidos.find(s => s.nome.trim().split(/\s+/).length < 2);
        if (nomeInvalido) {
            toast.error(`O nome "${nomeInvalido.nome}" precisa ter nome e sobrenome`);
            return;
        }
        if (!provedorSelecionado) {
            toast.error('Selecione um provedor de assinatura.');
            return;
        }
        setEnviandoAssinaturaLote(true);
        try {
            const { ok, data } = await postEnvioAssinaturaMulti({
                provider: provedorSelecionado,
                documento_ids: Array.from(selectedDocs),
                signatarios: signatariosValidos.map(s => ({ nome: s.nome, email: s.email, telefone: s.telefone || '' })),
            });
            if (data?.canceled) return;
            if (ok && (data.sucesso ?? true)) {
                toast.success(data.mensagem || 'Documentos enviados para assinatura!');
                setShowAssinaturaLoteModal(false);
                setSelectedDocs(new Set());
                setModoSelecao(false);
                setSignatariosLote([{ nome: '', email: '', telefone: '' }]);
                fetchDocumentos();
            } else {
                toast.error(data.mensagem || data.message || 'Erro ao enviar lote');
            }
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setEnviandoAssinaturaLote(false);
        }
    };

    // S15: "Exportar Gestão" gerava o XLSX a partir de `documentos` (a lista
    // JA paginada — 20 linhas). Busca TODAS as linhas que batem nos filtros
    // atuais antes de montar a planilha: um request com per_page alto cobre
    // o caso normal (index() aceita ate 5000 — ver DocumentoController), e o
    // laço continua paginando no caso raro de estourar esse teto.
    const buscarTodosDocumentosParaExportar = async (): Promise<Documento[]> => {
        const paramsBase = new URLSearchParams();
        if (pastaAtiva) paramsBase.append('pasta_id', pastaAtiva.toString());
        else if (somenteSemPasta) paramsBase.append('pasta_id', 'sem_pasta');
        if (busca) paramsBase.append('busca', busca);
        if (statusFiltroUrl) paramsBase.append('status', statusFiltroUrl);
        if (obrigacoesFiltroUrl) paramsBase.append('obrigacoes', obrigacoesFiltroUrl);
        if (riscoFiltroUrl) paramsBase.append('risco_ativo', riscoFiltroUrl);
        if (sensivelFiltroUrl) paramsBase.append('possui_clausula_sensivel', sensivelFiltroUrl);
        if (atencaoFiltroUrl) paramsBase.append('atencao_necessaria', atencaoFiltroUrl);
        if (criadosEsteMesFiltroUrl) paramsBase.append('criados_este_mes', criadosEsteMesFiltroUrl);
        if (parteIdFiltroUrl) paramsBase.append('parte_id', parteIdFiltroUrl);
        if (tipoOperacaoFiltroUrl) paramsBase.append('tipo_operacao', tipoOperacaoFiltroUrl);
        if (dataVencimentoDeFiltroUrl) paramsBase.append('data_vencimento_de', dataVencimentoDeFiltroUrl);
        if (dataVencimentoAteFiltroUrl) paramsBase.append('data_vencimento_ate', dataVencimentoAteFiltroUrl);
        tagIdsFiltroUrl.forEach((id) => paramsBase.append('tag_ids[]', String(id)));
        paramsBase.append('per_page', '5000');

        const todos: Documento[] = [];
        let pagina = 1;
        for (;;) {
            const params = new URLSearchParams(paramsBase);
            params.append('page', pagina.toString());
            const response = await fetch(`${API_URL}/empresa/documentos?${params}`, {
                headers: getAuthHeaders(),
            });
            if (!response.ok) break;
            const data = await response.json();
            todos.push(...(data.data || []));
            const ultimaPaginaResposta = data.last_page || 1;
            if (pagina >= ultimaPaginaResposta) break;
            pagina++;
        }
        return todos;
    };

    // Revisão da Tarefa 2 (important 1): buscar obrigações de TODOS os
    // documentos em paralelo (um fetch por doc, sem limite) vira potencial
    // DoS no próprio servidor agora que per_page pode trazer milhares de
    // documentos de uma vez. Faz em lotes sequenciais de no máximo
    // `tamanhoLote` requisições concorrentes, reportando progresso pro
    // indicador do botão.
    const buscarObrigacoesEmLotes = async (
        docs: Documento[],
        tamanhoLote = 10,
        onProgresso?: (feitos: number, total: number) => void
    ): Promise<Map<number, any[]>> => {
        const mapa = new Map<number, any[]>();

        for (let i = 0; i < docs.length; i += tamanhoLote) {
            const lote = docs.slice(i, i + tamanhoLote);
            const resultadosLote = await Promise.all(lote.map(async (doc) => {
                try {
                    const response = await fetch(`${API_URL}/empresa/documentos/${doc.id}/obrigacoes`, {
                        headers: getAuthHeaders(),
                    });
                    if (response.ok) {
                        const data = await response.json();
                        return { docId: doc.id, obrigacoes: data };
                    }
                } catch (error) {
                    console.error(`Erro ao buscar obrigações do documento ${doc.id}:`, error);
                }
                return { docId: doc.id, obrigacoes: [] };
            }));

            for (const resultado of resultadosLote) {
                mapa.set(resultado.docId, resultado.obrigacoes);
            }
            onProgresso?.(mapa.size, docs.length);
        }

        return mapa;
    };

    const handleExportExcel = async () => {
        if (exportandoExcel || totalDocumentos === 0) return;

        setExportandoExcel(true);
        toast.success('Gerando relatório... Aguarde.');

        try {
            const documentosParaExportar = await buscarTodosDocumentosParaExportar();

            if (documentosParaExportar.length === 0) {
                toast.error('Nenhum documento para exportar.');
                return;
            }

            // Obrigações em lotes de no máximo 10 requisições concorrentes
            // (ver buscarObrigacoesEmLotes) — evita disparar milhares de
            // fetches simultâneos numa exportação grande.
            setExportProgresso({ feitos: 0, total: documentosParaExportar.length });
            const obrigacoesMap = await buscarObrigacoesEmLotes(documentosParaExportar, 10, (feitos, total) => {
                setExportProgresso({ feitos, total });
            });

            const dataToExport = documentosParaExportar.map(d => {
                const docObrigacoes = obrigacoesMap.get(d.id) || [];
                const obrigacoesTexto = docObrigacoes.length > 0
                    ? docObrigacoes.map((o: { titulo: string; periodicidade: string; proxima_data: string }) =>
                        `${o.titulo} (${o.periodicidade}) - Próxima: ${o.proxima_data ? new Date(o.proxima_data).toLocaleDateString('pt-BR') : 'N/A'}`
                    ).join(' | ')
                    : 'Sem obrigações';

                return {
                    Título: d.titulo,
                    Status: statusConfig[d.status]?.label || d.status,
                    Operação: d.tipo_operacao || 'N/A',
                    Prazo: d.prazo_meses ? `${d.prazo_meses} meses` : 'N/A',
                    Vencimento: d.data_vencimento ? new Date(d.data_vencimento).toLocaleDateString('pt-BR') : 'Indeterminado',
                    Versão: d.versao,
                    'Atenção Necessária': d.possui_clausula_sensivel ? 'SIM' : 'NÃO',
                    'Risco Declarado': d.risco_ativo ? 'SIM' : 'NÃO',
                    'Qtd Obrigações': docObrigacoes.length,
                    'Obrigações': obrigacoesTexto,
                };
            });

            const worksheet = XLSX.utils.json_to_sheet(dataToExport);
            const workbook = XLSX.utils.book_new();
            XLSX.utils.book_append_sheet(workbook, worksheet, "Gestao_Contratos");
            XLSX.writeFile(workbook, "Relatorio_Estrategico_Contratos.xlsx");

            toast.success('Relatório exportado com sucesso!');
        } catch (error) {
            console.error('Erro ao exportar:', error);
            toast.error('Erro ao gerar relatório');
        } finally {
            setExportandoExcel(false);
            setExportProgresso(null);
        }
    };

    const handleMigrarContratos = async () => {
        if (migrating) return;
        setMigrating(true);
        try {
            const response = await fetch(`${API_URL}/empresa/contratos/migrar-para-documentos`, {
                method: 'POST',
                headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    valor_contrato: migracaoValor ? getValorNumerico(migracaoValor) : null,
                    indice_reajuste: migracaoReajuste || null,
                    prazo_meses: migracaoPrazo ? parseInt(migracaoPrazo) : null,
                    tipo_operacao: migracaoTipoOperacao || null,
                }),
            });
            const data = await response.json();
            if (response.ok) {
                toast.success(data.message);
                if (data.migrados > 0) {
                    fetchDocumentos();
                }
                setShowMigracaoModal(false);
                resetMigracaoForm();
            } else {
                toast.error(data.message || 'Erro ao migrar contratos');
            }
        } catch (error) {
            console.error('Erro ao migrar contratos:', error);
            toast.error('Erro ao migrar contratos');
        } finally {
            setMigrating(false);
        }
    };

    const resetMigracaoForm = () => {
        setMigracaoValor('');
        setMigracaoReajuste('');
        setMigracaoPrazo('');
        setMigracaoTipoOperacao('');
    };

    // Formatar entrada de moeda (R$ 1.234,56)
    const formatMoedaInput = (value: string) => {
        // Remove tudo que não é número
        const numeros = value.replace(/\D/g, '');
        if (!numeros) return '';

        // Converte para número (centavos)
        const centavos = parseInt(numeros, 10);
        const reais = centavos / 100;

        return new Intl.NumberFormat('pt-BR', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        }).format(reais);
    };

    const handleValorChange = (value: string) => {
        const formatted = formatMoedaInput(value);
        setEditValor(formatted);
    };

    const getValorNumerico = (formatted: string): number => {
        if (!formatted) return 0;
        // Remove pontos e troca vírgula por ponto
        return parseFloat(formatted.replace(/\./g, '').replace(',', '.')) || 0;
    };

    const formatCurrency = (value: string | null) => {
        if (!value) return 'Sob Consulta';
        return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(parseFloat(value));
    };

    const formatDate = (dateString: string) => {
        // Adiciona T00:00:00 para evitar problema de timezone (UTC vs local)
        const dateStr = dateString.includes('T') ? dateString : dateString + 'T00:00:00';
        return new Date(dateStr).toLocaleDateString('pt-BR');
    };

    const formatDateTime = (dateString: string) => {
        return new Date(dateString).toLocaleString('pt-BR');
    };

    const renderPaginacao = () => (
        <div className="flex items-center justify-end gap-3 px-4 py-2 text-[11px] text-gray-500">
            {pastaAtiva === null && !verTodaBase && algumFiltroAtivo && (
                <span className="mr-auto inline-flex items-center gap-1.5 text-muted-foreground">
                    <Search className="size-3" /> Resultados de toda a base, inclusive dentro de pastas
                </span>
            )}
            <span>Página {paginaAtual} de {ultimaPagina} · {totalDocumentos} documento(s)</span>
            <div className="flex items-center gap-2">
                <button
                    onClick={() => setPaginaAtual(p => Math.max(1, p - 1))}
                    disabled={paginaAtual <= 1}
                    className="px-3 py-1.5 rounded-lg border border-gray-200 font-bold uppercase tracking-wide text-[10px] disabled:opacity-40 disabled:cursor-not-allowed hover:bg-gray-50"
                >
                    Anterior
                </button>
                <button
                    onClick={() => setPaginaAtual(p => Math.min(ultimaPagina, p + 1))}
                    disabled={paginaAtual >= ultimaPagina}
                    className="px-3 py-1.5 rounded-lg border border-gray-200 font-bold uppercase tracking-wide text-[10px] disabled:opacity-40 disabled:cursor-not-allowed hover:bg-gray-50"
                >
                    Próxima
                </button>
            </div>
        </div>
    );

    const filteredDocs = documentos.filter(doc => {
        const matchesSearch = doc.titulo.toLowerCase().includes(busca.toLowerCase()) ||
            (doc.tipo_operacao || "").toLowerCase().includes(busca.toLowerCase());
        return matchesSearch;
    });

    // Estado indeterminado do checkbox "selecionar todos" do cabeçalho: marcado quando
    // toda a página está selecionada, vazio quando nenhum item está, e "indeterminate"
    // (traço) quando só parte da página está — o React não expõe essa prop no JSX, então
    // é preciso setar via ref direto no DOM.
    useEffect(() => {
        if (!selectAllCheckboxRef.current) return;
        const selecionadosNaPagina = filteredDocs.filter(d => selectedDocs.has(d.id)).length;
        selectAllCheckboxRef.current.indeterminate =
            selecionadosNaPagina > 0 && selecionadosNaPagina < filteredDocs.length;
    }, [filteredDocs, selectedDocs]);

    // Valores distintos de tipo_operacao presentes na página carregada, pro filtro avançado
    // (mesma ideia de agrupamento que o Dashboard já usa pra tipo_operacao).
    const tiposOperacaoDisponiveis = Array.from(
        new Set(documentos.map(d => d.tipo_operacao).filter((v): v is string => Boolean(v && v.trim())))
    ).sort((a, b) => a.localeCompare(b));

    // Função recursiva para renderizar subpastas em qualquer nível
    const renderSubpastas = (parentId: number, level: number): React.ReactNode => {
        return pastas.filter(sub => sub.pasta_pai_id === parentId).map(subpasta => (
            <div key={subpasta.id}>
                <div className="flex items-center gap-1" style={{ marginLeft: `${level * 12}px` }}>
                    <div className="h-full border-l-2 border-border" />
                    <button
                        onClick={() => setPastaAtiva(subpasta.id)}
                        onDragOver={(e) => { e.preventDefault(); setDragOverPastaId(subpasta.id); }}
                        onDragLeave={() => setDragOverPastaId(prev => prev === subpasta.id ? null : prev)}
                        onDrop={(e) => {
                            e.preventDefault();
                            setDragOverPastaId(null);
                            if (draggingDocId) { moverDocumentoParaPasta(draggingDocId, subpasta.id); setDraggingDocId(null); }
                        }}
                        className={cn(
                            'flex-1 flex items-center justify-between gap-2 rounded-md px-3 py-2 text-left text-xs',
                            pastaAtiva === subpasta.id ? 'bg-primary/10 font-semibold text-primary' : 'hover:bg-muted',
                            dragOverPastaId === subpasta.id && 'ring-2 ring-primary/30'
                        )}
                    >
                        <span className="flex items-center gap-2 truncate">
                            {subpasta.sigilosa
                                ? <Lock className="size-4 shrink-0 text-primary" aria-label="Pasta sigilosa" />
                                : <FolderIcon className="size-4 shrink-0" />}
                            <span className="truncate">{subpasta.nome}</span>
                        </span>
                        <span className="text-muted-foreground">{subpasta.documentos_count}</span>
                    </button>
                    <FolderActionsMenu
                        open={dropdownPastaId === subpasta.id}
                        onToggle={() => setDropdownPastaId(dropdownPastaId === subpasta.id ? null : subpasta.id)}
                        onClose={() => setDropdownPastaId(null)}
                    >
                        <button
                            onClick={() => { setNewFolderParentId(subpasta.id); setIsAddingFolder(true); setDropdownPastaId(null); }}
                            className="w-full flex items-center gap-2 px-3 py-2 text-xs text-foreground hover:bg-muted"
                        >
                            <FolderPlus size={12} /> Criar Subpasta
                        </button>
                        <button
                            onClick={() => { setPastaSelecionadaParaMover(subpasta); setPastaPaiDestinoId(subpasta.pasta_pai_id); setShowMoverPastaPaiModal(true); setDropdownPastaId(null); }}
                            className="w-full flex items-center gap-2 px-3 py-2 text-xs text-foreground hover:bg-muted"
                        >
                            <ChevronRight size={12} /> Mover
                        </button>
                        <button
                            onClick={() => { setPastaParaRenomear(subpasta); setNovoNomePasta(subpasta.nome); setShowRenomearPastaModal(true); setDropdownPastaId(null); }}
                            className="w-full flex items-center gap-2 px-3 py-2 text-xs text-foreground hover:bg-muted"
                        >
                            <Edit size={12} /> Renomear
                        </button>
                        <button
                            onClick={() => { alternarSigilo(subpasta); setDropdownPastaId(null); }}
                            className="w-full flex items-center gap-2 px-3 py-2 text-xs text-foreground hover:bg-muted"
                        >
                            <Lock size={12} /> {subpasta.sigilosa ? 'Tornar aberta' : 'Tornar sigilosa'}
                        </button>
                        {subpasta.sigilosa && (
                            <button
                                onClick={() => { abrirAcessos(subpasta); setDropdownPastaId(null); }}
                                className="w-full flex items-center gap-2 px-3 py-2 text-xs text-foreground hover:bg-muted"
                            >
                                <Users size={12} /> Gerenciar acesso
                            </button>
                        )}
                        <button
                            onClick={() => { setPastaParaExcluir(subpasta); setShowConfirmExcluirPastaModal(true); setDropdownPastaId(null); }}
                            className="w-full flex items-center gap-2 px-3 py-2 text-xs text-destructive hover:bg-destructive/10"
                        >
                            <Trash2 size={12} /> Excluir
                        </button>
                    </FolderActionsMenu>
                </div>
                {/* Subpastas desta subpasta (recursivo) */}
                {renderSubpastas(subpasta.id, level + 1)}
            </div>
        ));
    };

    // Aguardar carregamento das permissões
    if (loadingPermissoes) {
        return (
            <div className="flex items-center justify-center h-96">
                <div className="animate-spin rounded-full h-10 w-10 border-b-2 border-primary"></div>
            </div>
        );
    }

    if (!podeVisualizar) {
        return (
            <div className="flex items-center justify-center h-96">
                <p className="text-gray-400">Você não tem permissão para acessar esta página.</p>
            </div>
        );
    }

    // Nome da pasta ativa, exibido na aba fina quando a coluna de pastas está
    // colapsada — para a pessoa não perder o contexto de onde está filtrada.
    const nomePastaAtiva = pastaAtiva === null
        ? (verTodaBase ? 'Toda a base' : 'Sem pasta')
        : (pastas.find(p => p.id === pastaAtiva)?.nome ?? 'Pasta');

    return (
        <div className="min-h-screen space-y-4 animate-fadeIn flex flex-col relative">
            {!selectedDoc && (<>
                {/* CABEÇALHO */}
                <PageHeader
                    title="Gestão de Documentos"
                    description="Controle completo do ciclo de vida e histórico documental."
                    actions={
                        <>
                            {/* S9: com a barra compacta de seleção ativa (rodapé), o botão
                                "Cancelar" fica redundante com o X da barra — ele some para
                                não duplicar a ação; volta a aparecer quando a seleção está
                                vazia (a barra não é exibida nesse caso). */}
                            {!(modoSelecao && selectedDocs.size > 0) && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => { setModoSelecao(!modoSelecao); setSelectedDocs(new Set()); }}
                                    className={modoSelecao ? 'bg-primary text-primary-foreground hover:bg-primary/90' : undefined}
                                >
                                    <CheckSquare className="mr-2 size-4" /> {modoSelecao ? 'Cancelar' : 'Selecionar'}
                                </Button>
                            )}
                            {!modoSelecao && (
                                <>
                                    <Button variant="outline" size="sm" onClick={handleExportExcel} disabled={exportandoExcel}>
                                        {exportandoExcel ? <Loader2 className="mr-2 size-4 animate-spin" /> : <FileDown className="mr-2 size-4" />}
                                        {exportandoExcel
                                            ? (exportProgresso ? `Exportando ${exportProgresso.feitos}/${exportProgresso.total}...` : 'Exportando...')
                                            : 'Exportar Gestão'}
                                    </Button>
                                    {podeGerar && (
                                        <Button size="sm" onClick={() => navigate(`/arquivos/gerar${pastaAtiva ? `?pasta=${pastaAtiva}` : ''}`)}>
                                            <FileText className="mr-2 size-4" /> Gerar Documento
                                        </Button>
                                    )}
                                    {podeCadastrar && (
                                        <Button size="sm" className="bg-primary text-white hover:bg-primary/90" onClick={() => navigate(`/arquivos/upload${pastaAtiva ? `?pasta=${pastaAtiva}` : ''}`)}>
                                            <Upload className="mr-2 size-4" /> Upload Contrato
                                        </Button>
                                    )}
                                </>
                            )}
                        </>
                    }
                />

                {/* CARDS DE RESUMO */}
                <section className="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                    <button onClick={() => navigate('/arquivos')} className="text-left">
                        <MetricCard icon={ArchiveIcon} value={estatisticas.total} label="Documentos" detail="Total na base" tone="border-primary/30 bg-primary/5" />
                    </button>
                    <button onClick={() => navigate('/arquivos?status=em_execucao')} className="text-left">
                        <MetricCard icon={RefreshCw} value={estatisticas.em_execucao} label="Em execução" detail="Em andamento" tone="border-border" />
                    </button>
                    <button onClick={() => navigate('/arquivos?status=enviado_assinatura')} className="text-left">
                        <MetricCard icon={FileSignature} value={estatisticas.aguardando_assinatura} label="Aguardando assinatura" detail="Pendentes" tone="border-border" />
                    </button>
                    <button onClick={() => navigate('/arquivos?status=finalizado')} className="text-left">
                        <MetricCard icon={CheckSquare} value={estatisticas.finalizado} label="Finalizado" detail="Concluído" tone="border-border" />
                    </button>
                    <button onClick={() => navigate('/arquivos?atencao_necessaria=true')} className={cn('text-left rounded-xl', atencaoFiltroUrl === 'true' && 'ring-2 ring-destructive/50')}>
                        <MetricCard icon={ShieldAlert} value={estatisticas.com_risco_ou_sensivel} label="Com risco / sensível" detail="Atenção necessária" tone="border-destructive/30 bg-destructive/10 text-destructive" />
                    </button>
                </section>

                <div className="flex flex-col gap-4 md:flex-row flex-1 overflow-hidden">
                    {/* COLUNA DE PASTAS — colapsável (item pedido pela Dois Continentes:
                        no cliente real a árvore tem dezenas de pastas e come a largura
                        da tabela de documentos). A largura anima suavemente entre o modo
                        aberto (sidebarWidth) e a aba fina colapsada, para o layout não
                        "pular" quando a pessoa alterna. */}
                    <div
                        className={cn(
                            'flex shrink-0 gap-3 overflow-hidden transition-[width] duration-200 ease-in-out',
                            pastasColapsadas
                                ? 'w-full items-center rounded-lg border border-border bg-card px-3 py-2 md:w-11 md:flex-col md:justify-start md:px-2 md:py-3'
                                : 'w-full flex-col md:w-auto'
                        )}
                        style={isDesktopViewport && !pastasColapsadas ? { width: sidebarWidth } : undefined}
                    >
                    {pastasColapsadas ? (
                        <>
                            <Button
                                variant="ghost"
                                size="icon"
                                className="size-7 shrink-0 text-muted-foreground hover:text-foreground"
                                onClick={() => setPastasColapsadas(false)}
                                title="Mostrar pastas"
                                aria-label="Mostrar pastas"
                            >
                                <PanelLeftOpen className="size-4" />
                            </Button>
                            {/* Nome da pasta ativa: em pé (vertical) no desktop para caber
                                na aba fina; na horizontal quando empilhado no mobile. */}
                            <span
                                className="min-w-0 flex-1 truncate text-xs font-medium text-muted-foreground md:overflow-hidden md:truncate md:text-[11px] md:[writing-mode:vertical-rl]"
                                title={nomePastaAtiva}
                            >
                                {nomePastaAtiva}
                            </span>
                        </>
                    ) : (
                    <>
                    <Card className="shadow-none overflow-hidden flex flex-col">
                        <CardHeader className="flex flex-row items-center justify-between border-b pb-3">
                            <CardTitle className="flex items-center gap-2 text-xs uppercase tracking-wide text-muted-foreground">
                                <FolderIcon className="size-4" /> Pastas
                            </CardTitle>
                            <div className="flex items-center gap-1">
                                {podeCadastrar && (
                                    <Button variant="outline" size="icon" className="size-8" onClick={() => setIsAddingFolder(true)} aria-label="Adicionar pasta">
                                        <FolderPlus className="size-4" />
                                    </Button>
                                )}
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    className="size-8 text-muted-foreground hover:text-foreground"
                                    onClick={() => setPastasColapsadas(true)}
                                    title="Minimizar pastas"
                                    aria-label="Minimizar pastas"
                                >
                                    <PanelLeftClose className="size-4" />
                                </Button>
                            </div>
                        </CardHeader>
                        <CardContent className="flex-1 overflow-y-auto pt-3 space-y-1">
                            <button
                                onClick={() => { setPastaAtiva(null); setVerTodaBase(true); }}
                                className={cn(
                                    'w-full flex items-center justify-between gap-2 rounded-md px-3 py-2 text-left text-xs',
                                    pastaAtiva === null && verTodaBase ? 'bg-primary/10 font-semibold text-primary' : 'hover:bg-muted',
                                )}
                            >
                                <span className="flex items-center gap-2"><ArchiveIcon className="size-4" /> Toda a base</span>
                            </button>
                            {/* Soltar aqui tira o documento da pasta. */}
                            <button
                                onClick={() => { setPastaAtiva(null); setVerTodaBase(false); }}
                                onDragOver={(e) => { e.preventDefault(); setDragOverPastaId('root'); }}
                                onDragLeave={() => setDragOverPastaId(prev => prev === 'root' ? null : prev)}
                                onDrop={(e) => {
                                    e.preventDefault();
                                    setDragOverPastaId(null);
                                    if (draggingDocId) { moverDocumentoParaPasta(draggingDocId, null); setDraggingDocId(null); }
                                }}
                                className={cn(
                                    'w-full flex items-center justify-between gap-2 rounded-md px-3 py-2 text-left text-xs',
                                    pastaAtiva === null && !verTodaBase ? 'bg-primary/10 font-semibold text-primary' : 'hover:bg-muted',
                                    dragOverPastaId === 'root' && 'ring-2 ring-primary/30'
                                )}
                                title="Documentos que não estão em nenhuma pasta"
                            >
                                <span className="flex items-center gap-2"><Inbox className="size-4" /> Sem pasta</span>
                                <span className="text-muted-foreground">{estatisticas.sem_pasta}</span>
                            </button>
                            <div className="mx-3 my-1 border-t border-border" />

                            {/* Pastas raiz (sem pai) */}
                            {pastas.filter(p => !p.pasta_pai_id).map(pasta => (
                                <div key={pasta.id}>
                                    <div className="flex items-center gap-1">
                                        <button
                                            onClick={() => setPastaAtiva(pasta.id)}
                                            onDragOver={(e) => { e.preventDefault(); setDragOverPastaId(pasta.id); }}
                                            onDragLeave={() => setDragOverPastaId(prev => prev === pasta.id ? null : prev)}
                                            onDrop={(e) => {
                                                e.preventDefault();
                                                setDragOverPastaId(null);
                                                if (draggingDocId) { moverDocumentoParaPasta(draggingDocId, pasta.id); setDraggingDocId(null); }
                                            }}
                                            className={cn(
                                                'flex-1 flex items-center justify-between gap-2 rounded-md px-3 py-2 text-left text-xs',
                                                pastaAtiva === pasta.id ? 'bg-primary/10 font-semibold text-primary' : 'hover:bg-muted',
                                                dragOverPastaId === pasta.id && 'ring-2 ring-primary/30'
                                            )}
                                        >
                                            <span className="flex items-center gap-2 truncate">
                                                <FolderIcon className="size-4 shrink-0" />
                                                <span className="truncate">{pasta.nome}</span>
                                            </span>
                                            <span className="text-muted-foreground">{pasta.documentos_count}</span>
                                        </button>
                                        <FolderActionsMenu
                                            open={dropdownPastaId === pasta.id}
                                            onToggle={() => setDropdownPastaId(dropdownPastaId === pasta.id ? null : pasta.id)}
                                            onClose={() => setDropdownPastaId(null)}
                                        >
                                            <button
                                                onClick={() => { setNewFolderParentId(pasta.id); setIsAddingFolder(true); setDropdownPastaId(null); }}
                                                className="w-full flex items-center gap-2 px-3 py-2 text-xs text-foreground hover:bg-muted"
                                            >
                                                <FolderPlus size={12} /> Criar Subpasta
                                            </button>
                                            <button
                                                onClick={() => { setPastaSelecionadaParaMover(pasta); setPastaPaiDestinoId(pasta.pasta_pai_id); setShowMoverPastaPaiModal(true); setDropdownPastaId(null); }}
                                                className="w-full flex items-center gap-2 px-3 py-2 text-xs text-foreground hover:bg-muted"
                                            >
                                                <ChevronRight size={12} /> Mover Pasta
                                            </button>
                                            <button
                                                onClick={() => { setPastaParaRenomear(pasta); setNovoNomePasta(pasta.nome); setShowRenomearPastaModal(true); setDropdownPastaId(null); }}
                                                className="w-full flex items-center gap-2 px-3 py-2 text-xs text-foreground hover:bg-muted"
                                            >
                                                <Edit size={12} /> Renomear
                                            </button>
                                            <button
                                                onClick={() => { setPastaParaExcluir(pasta); setShowConfirmExcluirPastaModal(true); setDropdownPastaId(null); }}
                                                className="w-full flex items-center gap-2 px-3 py-2 text-xs text-destructive hover:bg-destructive/10"
                                            >
                                                <Trash2 size={12} /> Excluir
                                            </button>
                                        </FolderActionsMenu>
                                    </div>

                                    {/* Subpastas recursivas */}
                                    {renderSubpastas(pasta.id, 1)}
                                </div>
                            ))}

                            {/* Form adicionar pasta */}
                            {isAddingFolder && (
                                <div className="mt-2 space-y-2">
                                    {newFolderParentId && (
                                        <p className="pl-2 text-[10px] font-medium text-primary">
                                            ↳ Subpasta de: {pastas.find(p => p.id === newFolderParentId)?.nome}
                                        </p>
                                    )}
                                    <div className="flex gap-2">
                                        <input
                                            type="text"
                                            value={newFolderName}
                                            onChange={(e) => setNewFolderName(e.target.value)}
                                            placeholder={newFolderParentId ? "Nome da subpasta" : "Nome da pasta"}
                                            className="flex-1 rounded-md border border-border px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-ring"
                                            autoFocus
                                            onKeyDown={(e) => e.key === 'Enter' && handleCreateFolder()}
                                        />
                                        <Button size="icon" onClick={handleCreateFolder} aria-label="Criar pasta">
                                            <Plus className="size-4" />
                                        </Button>
                                        <Button variant="ghost" size="icon" onClick={() => { setIsAddingFolder(false); setNewFolderParentId(null); }} aria-label="Cancelar">
                                            <X className="size-4" />
                                        </Button>
                                    </div>
                                </div>
                            )}
                        </CardContent>
                    </Card>

                    {/* VISUALIZAÇÕES RÁPIDAS — colapsa independente da coluna de pastas
                        (mesmo motivo: ocupa espaço vertical e raramente muda). */}
                    <Card className="shadow-none overflow-hidden">
                        <CardHeader className="flex flex-row items-center justify-between border-b pb-3">
                            <CardTitle className="flex items-center gap-2 text-xs uppercase tracking-wide text-muted-foreground">
                                <TrendingUp className="size-4" /> Visualizações Rápidas
                            </CardTitle>
                            <Button
                                variant="ghost"
                                size="icon"
                                className="size-7 text-muted-foreground hover:text-foreground"
                                onClick={() => setVisualizacoesColapsadas(prev => !prev)}
                                title={visualizacoesColapsadas ? 'Mostrar visualizações rápidas' : 'Minimizar visualizações rápidas'}
                                aria-label={visualizacoesColapsadas ? 'Mostrar visualizações rápidas' : 'Minimizar visualizações rápidas'}
                            >
                                {visualizacoesColapsadas ? <ChevronDown className="size-4" /> : <ChevronUp className="size-4" />}
                            </Button>
                        </CardHeader>
                        {!visualizacoesColapsadas && (
                            <CardContent className="pt-3 space-y-1">
                                {[
                                    { label: 'Aguardando assinatura', icon: FileSignature, count: estatisticas.aguardando_assinatura, url: '/arquivos?status=enviado_assinatura', ativo: statusFiltroUrl === 'enviado_assinatura' },
                                    { label: 'Assinados', icon: FileCheck2, count: estatisticas.assinado, url: '/arquivos?status=assinado', ativo: statusFiltroUrl === 'assinado' },
                                    { label: 'Em execução', icon: RefreshCw, count: estatisticas.em_execucao, url: '/arquivos?status=em_execucao', ativo: statusFiltroUrl === 'em_execucao' },
                                    { label: 'Finalizados', icon: CheckSquare, count: estatisticas.finalizado, url: '/arquivos?status=finalizado', ativo: statusFiltroUrl === 'finalizado' },
                                    { label: 'Sensíveis', icon: AlertCircle, count: estatisticas.sensiveis, url: '/arquivos?possui_clausula_sensivel=true', ativo: sensivelFiltroUrl === 'true' },
                                    { label: 'Com risco', icon: ShieldAlert, count: estatisticas.com_risco, url: '/arquivos?risco_ativo=true', ativo: riscoFiltroUrl === 'true' },
                                    { label: 'Criados este mês', icon: Calendar, count: estatisticas.criados_este_mes, url: '/arquivos?criados_este_mes=true', ativo: criadosEsteMesFiltroUrl === 'true' },
                                ].map(item => (
                                    <button
                                        key={item.label}
                                        onClick={() => navigate(item.url)}
                                        className={cn(
                                            'w-full flex items-center gap-2 rounded-md px-3 py-2 text-left text-xs',
                                            item.ativo ? 'bg-primary/10 font-semibold text-primary' : 'hover:bg-muted'
                                        )}
                                    >
                                        <item.icon className="size-4" />
                                        <span className="flex-1 truncate">{item.label}</span>
                                        <span className="text-muted-foreground">{item.count}</span>
                                    </button>
                                ))}
                            </CardContent>
                        )}
                    </Card>
                    </>
                    )}
                    </div>

                    {/* DIVISOR REDIMENSIONÁVEL DA SIDEBAR (só no desktop, e só com a coluna aberta) */}
                    {!pastasColapsadas && (
                        <div
                            role="separator"
                            aria-orientation="vertical"
                            aria-label="Redimensionar painel de pastas"
                            onMouseDown={(e) => { e.preventDefault(); setResizingSidebar(true); }}
                            className={cn(
                                'hidden md:block w-1 shrink-0 cursor-col-resize rounded-full hover:bg-primary/30 active:bg-primary/40',
                                resizingSidebar && 'bg-primary/40'
                            )}
                        />
                    )}

                    {/* LISTA DE CONTRATOS */}
                    <div className="flex-1 flex flex-col space-y-4 min-w-0">
                        <div className="flex items-center gap-2 rounded-md border border-border bg-card px-3">
                            <Search className="size-4 shrink-0 text-muted-foreground" />
                            <input
                                type="text"
                                placeholder="Buscar por título, parte ou metadados..."
                                className="h-11 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                                value={busca}
                                onChange={e => setBusca(e.target.value)}
                            />
                        </div>

                        {/* FILTROS RÁPIDOS */}
                        <div className="flex items-center gap-2 flex-wrap">
                            <Badge
                                variant="outline"
                                onClick={() => navigate('/arquivos')}
                                className={cn('cursor-pointer text-[10px] font-semibold uppercase', !statusFiltroUrl && !riscoFiltroUrl && !sensivelFiltroUrl && !atencaoFiltroUrl && 'border-transparent bg-primary text-primary-foreground')}
                            >
                                Todos
                            </Badge>
                            <Badge
                                variant="outline"
                                onClick={() => navigate('/arquivos?status=em_execucao')}
                                className={cn('cursor-pointer text-[10px] font-semibold uppercase', statusFiltroUrl === 'em_execucao' && 'border-blue-200 bg-blue-100 text-blue-700')}
                            >
                                Em execução
                            </Badge>
                            <Badge
                                variant="outline"
                                onClick={() => navigate('/arquivos?status=enviado_assinatura')}
                                className={cn('cursor-pointer text-[10px] font-semibold uppercase', statusFiltroUrl === 'enviado_assinatura' && 'border-primary/20 bg-primary/10 text-primary')}
                            >
                                Aguardando assinatura
                            </Badge>
                            <Badge
                                variant="outline"
                                onClick={() => navigate('/arquivos?status=assinado')}
                                className={cn('cursor-pointer text-[10px] font-semibold uppercase', statusFiltroUrl === 'assinado' && 'border-green-200 bg-green-50 text-green-700')}
                            >
                                Assinados
                            </Badge>
                            <Badge
                                variant="outline"
                                onClick={() => navigate('/arquivos?status=finalizado')}
                                className={cn('cursor-pointer text-[10px] font-semibold uppercase', statusFiltroUrl === 'finalizado' && 'border-emerald-200 bg-emerald-100 text-emerald-700')}
                            >
                                Finalizados
                            </Badge>
                            <Badge
                                variant="outline"
                                onClick={() => navigate('/arquivos?possui_clausula_sensivel=true')}
                                className={cn('cursor-pointer text-[10px] font-semibold uppercase', sensivelFiltroUrl === 'true' && 'border-amber-200 bg-amber-100 text-amber-700')}
                            >
                                Atenção necessária
                            </Badge>
                            <Badge
                                variant="outline"
                                onClick={() => navigate('/arquivos?risco_ativo=true')}
                                className={cn('cursor-pointer text-[10px] font-semibold uppercase', riscoFiltroUrl === 'true' && 'border-red-200 bg-red-100 text-red-700')}
                            >
                                Com risco
                            </Badge>
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => {
                                    const abrindo = !showFiltrosAvancados;
                                    setShowFiltrosAvancados(abrindo);
                                    if (abrindo) carregarPartesEmpresa();
                                }}
                                className={cn('h-6 rounded-full px-3 text-[10px] font-semibold uppercase', filtrosAvancadosAtivos && 'border-primary/30 bg-primary/10 text-primary')}
                            >
                                Filtros avançados{filtrosAvancadosAtivos ? ` (${[parteIdFiltroUrl, tipoOperacaoFiltroUrl, dataVencimentoDeFiltroUrl, dataVencimentoAteFiltroUrl].filter(Boolean).length + (tagIdsFiltroUrl.length > 0 ? 1 : 0)})` : ''}
                                <ChevronDown className={cn('ml-1 size-3 transition-transform', showFiltrosAvancados && 'rotate-180')} />
                            </Button>
                        </div>

                        {showFiltrosAvancados && (
                            <Card className="shadow-none">
                                <CardContent className="grid gap-3 pt-4 sm:grid-cols-2 lg:grid-cols-4">
                                    <div>
                                        <label className="mb-1 block text-[10px] font-bold uppercase tracking-wide text-muted-foreground">Parte envolvida</label>
                                        <select
                                            value={parteIdFiltroUrl}
                                            onChange={(e) => aplicarFiltroAvancado('parte_id', e.target.value)}
                                            className="w-full rounded-lg border border-border bg-background px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-ring"
                                        >
                                            <option value="">Todas as partes</option>
                                            {partesEmpresa.map(parte => (
                                                <option key={parte.id} value={parte.id}>
                                                    {parte.nome_fantasia || parte.razao_social || `Parte #${parte.id}`}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-[10px] font-bold uppercase tracking-wide text-muted-foreground">Status</label>
                                        <select
                                            value={statusFiltroUrl}
                                            onChange={(e) => aplicarFiltroAvancado('status', e.target.value)}
                                            className="w-full rounded-lg border border-border bg-background px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-ring"
                                        >
                                            <option value="">Todos os status</option>
                                            {Object.entries(statusConfig).map(([valor, cfg]) => (
                                                <option key={valor} value={valor}>{cfg.label}</option>
                                            ))}
                                        </select>
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-[10px] font-bold uppercase tracking-wide text-muted-foreground">Tipo de operação</label>
                                        <select
                                            value={tipoOperacaoFiltroUrl}
                                            onChange={(e) => aplicarFiltroAvancado('tipo_operacao', e.target.value)}
                                            className="w-full rounded-lg border border-border bg-background px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-ring"
                                        >
                                            <option value="">Todos os tipos</option>
                                            {tiposOperacaoDisponiveis.map(tipo => (
                                                <option key={tipo} value={tipo}>{tipo}</option>
                                            ))}
                                        </select>
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-[10px] font-bold uppercase tracking-wide text-muted-foreground">Vencimento de</label>
                                        <input
                                            type="date"
                                            value={dataVencimentoDeFiltroUrl}
                                            onChange={(e) => aplicarFiltroAvancado('data_vencimento_de', e.target.value)}
                                            className="w-full rounded-lg border border-border bg-background px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-ring"
                                        />
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-[10px] font-bold uppercase tracking-wide text-muted-foreground">Vencimento até</label>
                                        <input
                                            type="date"
                                            value={dataVencimentoAteFiltroUrl}
                                            onChange={(e) => aplicarFiltroAvancado('data_vencimento_ate', e.target.value)}
                                            className="w-full rounded-lg border border-border bg-background px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-ring"
                                        />
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-[10px] font-bold uppercase tracking-wide text-muted-foreground">Tags</label>
                                        <TagsMultiSelect
                                            tags={catalogoTags}
                                            selectedIds={tagIdsFiltroUrl}
                                            onChange={aplicarFiltroTags}
                                            allowCreate={false}
                                            placeholder="Todas as tags"
                                        />
                                    </div>
                                    {filtrosAvancadosAtivos && (
                                        <div className="sm:col-span-2 lg:col-span-4">
                                            <Button variant="link" size="sm" onClick={limparFiltrosAvancados} className="h-auto p-0 text-xs text-primary">
                                                Limpar filtros avançados
                                            </Button>
                                        </div>
                                    )}
                                </CardContent>
                            </Card>
                        )}

                        {filtroUrlAtivoLabel && (
                            <div className="flex items-center gap-2">
                                <Badge variant="outline" className="border-primary/20 bg-primary/5 text-[10px] font-semibold uppercase text-primary">
                                    {filtroUrlAtivoLabel}
                                </Badge>
                                <Button variant="link" size="sm" onClick={() => navigate('/arquivos')} className="h-auto p-0 text-xs text-primary">
                                    Limpar filtro
                                </Button>
                            </div>
                        )}

                        <Card className={cn(
                            'shadow-none flex-1 overflow-hidden flex flex-col min-h-0 py-0',
                            // S9: encolhe o Card (tabela + paginação, que é irmã da
                            // tabela mais abaixo) quando a barra de seleção está
                            // ativa, pra nenhuma das duas ficar atrás dela — um
                            // padding só na tabela não alcançava a paginação, que
                            // fica DEPOIS da tabela dentro deste mesmo Card. A barra
                            // agora flutua em `bottom-6` com `h-12` (ver abaixo), ou
                            // seja termina a 72px do rodapé — `mb-20` (80px) cobre
                            // essa distância com folga.
                            modoSelecao && selectedDocs.size > 0 && 'mb-20'
                        )}>
                            {!loading && ultimaPagina > 1 && (
                                <div className="border-b border-border">
                                    {renderPaginacao()}
                                </div>
                            )}
                            {loading ? (
                                <div className="flex items-center justify-center h-64">
                                    <Loader2 className="size-8 animate-spin text-muted-foreground" />
                                </div>
                            ) : filteredDocs.length === 0 ? (
                                <div className="flex flex-col items-center justify-center h-64 text-muted-foreground">
                                    <FileText size={48} className="mb-4 opacity-50" />
                                    <p>Nenhum documento encontrado</p>
                                </div>
                            ) : (
                                <div className="overflow-x-auto overflow-y-auto flex-1">
                                    <table className="w-full min-w-[420px] text-left sm:min-w-[640px]">
                                        <thead className="sticky top-0 z-10 border-b bg-muted/30 text-[9px] font-semibold uppercase text-muted-foreground">
                                            <tr>
                                                {modoSelecao && (
                                                    <th className="px-2 py-3 w-10">
                                                        <input
                                                            type="checkbox"
                                                            ref={selectAllCheckboxRef}
                                                            checked={filteredDocs.length > 0 && filteredDocs.every(d => selectedDocs.has(d.id))}
                                                            onChange={toggleSelectAll}
                                                            className="size-4 cursor-pointer rounded border-border accent-primary"
                                                            aria-label="Selecionar todos os documentos desta página"
                                                        />
                                                    </th>
                                                )}
                                                <th className="px-4 py-3">Documento</th>
                                                <th className="hidden px-4 py-3 sm:table-cell">Status</th>
                                                <th className="hidden px-4 py-3 sm:table-cell">Próxima Ação</th>
                                                <th className="sticky right-0 z-10 bg-muted/30 px-4 py-3 text-right">Ações</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-border">
                                            {filteredDocs.map((doc) => {
                                                const config = statusConfig[doc.status] || statusConfig.rascunho;
                                                return (
                                                    <tr
                                                        key={doc.id}
                                                        draggable
                                                        onDragStart={(e) => { e.dataTransfer.effectAllowed = 'move'; setDraggingDocId(doc.id); }}
                                                        onDragEnd={() => setDraggingDocId(null)}
                                                        onClick={(e) => {
                                                            if (modoSelecao) return;
                                                            const target = e.target as HTMLElement;
                                                            if (target.closest('button, a, input, select, textarea')) return;
                                                            setPreviewDoc(doc);
                                                        }}
                                                        className={cn(
                                                            'hover:bg-muted/30 group transition-colors cursor-grab active:cursor-grabbing',
                                                            (selectedDocs.has(doc.id) || previewDoc?.id === doc.id) && 'bg-primary/5',
                                                            draggingDocId === doc.id && 'opacity-40'
                                                        )}
                                                    >
                                                        {modoSelecao && (
                                                            <td className="px-2 py-3 w-10">
                                                                <input type="checkbox" checked={selectedDocs.has(doc.id)} onChange={() => toggleDocSelection(doc.id)} className="size-4 cursor-pointer rounded border-border accent-primary" />
                                                            </td>
                                                        )}
                                                        <td className="px-4 py-3">
                                                            <div className="flex items-center gap-3">
                                                                <div className={cn('flex size-8 shrink-0 items-center justify-center rounded-md', doc.tipo_arquivo === 'pdf' ? 'bg-red-50 text-red-500' : 'bg-muted text-muted-foreground')}>
                                                                    <FileText size={16} />
                                                                </div>
                                                                <div className="flex-1 min-w-0">
                                                                    {renamingDocId === doc.id ? (
                                                                        <div className="flex items-center gap-1.5">
                                                                            <input
                                                                                type="text"
                                                                                value={renamingDocTitulo}
                                                                                onChange={(e) => setRenamingDocTitulo(e.target.value)}
                                                                                onKeyDown={(e) => { if (e.key === 'Enter') handleRenameInline(doc.id); if (e.key === 'Escape') setRenamingDocId(null); }}
                                                                                className="flex-1 min-w-0 rounded border border-input bg-background px-1.5 py-0.5 text-[11px] font-semibold outline-none focus:ring-1 focus:ring-ring sm:text-sm"
                                                                                autoFocus
                                                                            />
                                                                            <button onClick={() => handleRenameInline(doc.id)} disabled={savingRename} className="p-1 text-emerald-600 hover:bg-emerald-50 rounded transition-all disabled:opacity-50" title="Salvar">
                                                                                {savingRename ? <Loader2 size={14} className="animate-spin" /> : <Save size={14} />}
                                                                            </button>
                                                                            <button onClick={() => setRenamingDocId(null)} className="p-1 text-muted-foreground hover:bg-muted rounded transition-all" title="Cancelar">
                                                                                <X size={14} />
                                                                            </button>
                                                                        </div>
                                                                    ) : (
                                                                        <div className="flex items-center gap-1 group/title">
                                                                            <p className="line-clamp-2 text-[11px] font-semibold leading-tight sm:text-sm">{doc.titulo}</p>
                                                                            {podeEditar && (
                                                                                <button
                                                                                    onClick={(e) => { e.stopPropagation(); setRenamingDocId(doc.id); setRenamingDocTitulo(doc.titulo); }}
                                                                                    className="p-0.5 text-muted-foreground hover:bg-muted hover:text-foreground rounded transition-all opacity-0 group-hover/title:opacity-100"
                                                                                    title="Renomear"
                                                                                >
                                                                                    <Pencil size={12} />
                                                                                </button>
                                                                            )}
                                                                        </div>
                                                                    )}
                                                                    <p className="text-[10px] text-muted-foreground">
                                                                        Versão {doc.versao} • {formatDate(doc.created_at)}
                                                                    </p>
                                                                    {/* Status/Próxima Ação viram colunas próprias a partir de sm: — no
                                                                        mobile (colunas escondidas) mostra um resumo compacto aqui. */}
                                                                    <div className="mt-1 flex flex-wrap items-center gap-1 sm:hidden">
                                                                        <Badge variant="outline" className={cn('text-[9px] font-semibold uppercase', config.bg, config.color, 'border-current/15')}>
                                                                            {config.label}
                                                                        </Badge>
                                                                        <Badge
                                                                            variant="outline"
                                                                            className={cn(
                                                                                'whitespace-nowrap text-[9px] font-semibold',
                                                                                calcularProximaAcao(doc).tone === 'destructive' && 'border-destructive/30 bg-destructive/10 text-destructive',
                                                                                calcularProximaAcao(doc).tone === 'warning' && 'border-warning/30 bg-warning/10 text-warning',
                                                                                calcularProximaAcao(doc).tone === 'muted' && 'border-border text-muted-foreground'
                                                                            )}
                                                                        >
                                                                            {calcularProximaAcao(doc).label}
                                                                        </Badge>
                                                                    </div>
                                                                    {doc.vinculos && doc.vinculos.length > 0 && (
                                                                        <p className="mt-0.5 flex items-center gap-1 text-[10px] text-primary">
                                                                            <Link2 size={10} />
                                                                            Vinculado a: {doc.vinculos.map(v => v.documento_vinculado?.titulo).join(', ')}
                                                                        </p>
                                                                    )}
                                                                    {doc.tags && doc.tags.length > 0 && (
                                                                        <div className="mt-1 flex flex-wrap gap-1">
                                                                            {doc.tags.map(tag => (
                                                                                <TagChip key={tag.id} nome={tag.nome} cor={tag.cor} size="sm" />
                                                                            ))}
                                                                        </div>
                                                                    )}
                                                                </div>
                                                            </div>
                                                        </td>
                                                        <td className="hidden px-4 py-3 sm:table-cell">
                                                            <div className="flex flex-wrap items-center gap-1">
                                                                <Badge variant="outline" className={cn('text-[9px] font-semibold uppercase', config.bg, config.color, 'border-current/15')}>
                                                                    {config.label}
                                                                </Badge>
                                                                {doc.possui_clausula_sensivel && (
                                                                    <Badge variant="outline" className="border-red-200 bg-red-50 text-[9px] text-red-600">
                                                                        <ShieldAlert size={10} className="mr-1" /> Sensível
                                                                    </Badge>
                                                                )}
                                                                {doc.risco_ativo && (
                                                                    <Badge variant="outline" className="border-amber-200 bg-amber-50 text-[9px] text-amber-700">
                                                                        <AlertCircle size={10} className="mr-1" /> Risco
                                                                    </Badge>
                                                                )}
                                                            </div>
                                                        </td>

                                                        <td className="hidden px-4 py-3 sm:table-cell">
                                                            {(() => {
                                                                const proximaAcao = calcularProximaAcao(doc);
                                                                return (
                                                                    <Badge
                                                                        variant="outline"
                                                                        className={cn(
                                                                            'whitespace-nowrap text-[9px] font-semibold',
                                                                            proximaAcao.tone === 'destructive' && 'border-destructive/30 bg-destructive/10 text-destructive',
                                                                            proximaAcao.tone === 'warning' && 'border-warning/30 bg-warning/10 text-warning',
                                                                            proximaAcao.tone === 'muted' && 'border-border text-muted-foreground'
                                                                        )}
                                                                    >
                                                                        {proximaAcao.label}
                                                                    </Badge>
                                                                );
                                                            })()}
                                                        </td>

                                                        <td className="sticky right-0 z-[5] bg-card px-4 py-3 text-right group-hover:bg-muted/30">
                                                            <div className="relative inline-block" ref={rowAcoesAbertoId === doc.id ? rowAcoesRef : undefined}>
                                                                <Button
                                                                    variant="ghost"
                                                                    size="icon"
                                                                    className="size-8 text-muted-foreground"
                                                                    onClick={(e) => {
                                                                        const rect = e.currentTarget.getBoundingClientRect();
                                                                        const abrePraCima = window.innerHeight - rect.bottom < 220;
                                                                        setRowAcoesDirecao(abrePraCima ? 'up' : 'down');
                                                                        setRowAcoesAbertoId(prev => prev === doc.id ? null : doc.id);
                                                                    }}
                                                                    aria-label="Ações"
                                                                >
                                                                    <MoreVertical className="size-4" />
                                                                </Button>
                                                                {rowAcoesAbertoId === doc.id && (
                                                                    <div className={cn('absolute right-0 z-20 w-52 rounded-lg border border-border bg-card py-1 shadow-lg', rowAcoesDirecao === 'up' ? 'bottom-full mb-1' : 'top-full mt-1')}>
                                                                        <button
                                                                            onClick={() => { setRowAcoesAbertoId(null); fetchDocumentoDetalhes(doc.id); }}
                                                                            className="w-full flex items-center gap-2 px-3 py-2 text-sm text-foreground hover:bg-muted"
                                                                        >
                                                                            <Eye size={14} className="text-primary" /> Detalhes
                                                                        </button>
                                                                        {doc.arquivo_path && (
                                                                            <button
                                                                                onClick={() => {
                                                                                    setRowAcoesAbertoId(null);
                                                                                    if (doc.status === 'assinado') {
                                                                                        setPreviewChoiceDoc(doc);
                                                                                        setShowPreviewChoiceModal(true);
                                                                                    } else {
                                                                                        handleQuickPreview(doc);
                                                                                    }
                                                                                }}
                                                                                className="w-full flex items-center gap-2 px-3 py-2 text-sm text-foreground hover:bg-muted"
                                                                            >
                                                                                <FileText size={14} className="text-emerald-600" /> Pré-visualizar
                                                                            </button>
                                                                        )}
                                                                        {podeEditar && (
                                                                            <button
                                                                                onClick={() => {
                                                                                    setRowAcoesAbertoId(null);
                                                                                    setSelectedDoc(doc);
                                                                                    setPastaDestinoId(doc.pasta?.id || null);
                                                                                    setShowMoverPastaModal(true);
                                                                                }}
                                                                                className="w-full flex items-center gap-2 px-3 py-2 text-sm text-foreground hover:bg-muted"
                                                                            >
                                                                                <FolderIcon size={14} className="text-primary" /> Mover
                                                                            </button>
                                                                        )}
                                                                        {podeEditar && (
                                                                            <button
                                                                                onClick={() => {
                                                                                    setRowAcoesAbertoId(null);
                                                                                    setSelectedDoc(doc);
                                                                                    setTagsSelecionadasModal((doc.tags || []).map(t => t.id));
                                                                                    setShowTagsModal(true);
                                                                                }}
                                                                                className="w-full flex items-center gap-2 px-3 py-2 text-sm text-foreground hover:bg-muted"
                                                                            >
                                                                                <TagIcon size={14} className="text-primary" /> Tags
                                                                            </button>
                                                                        )}
                                                                        {podeEditar && (
                                                                            <button
                                                                                onClick={async () => {
                                                                                    setRowAcoesAbertoId(null);
                                                                                    setSelectedDoc(doc);
                                                                                    setLoadingVincular(true);
                                                                                    setShowVincularModal(true);
                                                                                    try {
                                                                                        const response = await fetch(`${API_URL}/empresa/documentos/${doc.id}/disponiveis-vincular`, {
                                                                                            headers: getAuthHeaders(),
                                                                                        });
                                                                                        if (response.ok) {
                                                                                            const docs = await response.json();
                                                                                            setDocumentosDisponiveis(docs);
                                                                                        }
                                                                                    } catch (error) {
                                                                                        console.error('Erro ao buscar documentos:', error);
                                                                                    } finally {
                                                                                        setLoadingVincular(false);
                                                                                    }
                                                                                }}
                                                                                className="w-full flex items-center gap-2 px-3 py-2 text-sm text-foreground hover:bg-muted"
                                                                            >
                                                                                <Link2 size={14} className="text-blue-600" /> Vincular
                                                                            </button>
                                                                        )}
                                                                        {podeEditar && doc.financeiro_direcao && doc.financeiro_status === 'em_aberto' && (
                                                                            <button
                                                                                onClick={() => {
                                                                                    setRowAcoesAbertoId(null);
                                                                                    setSelectedDoc(doc);
                                                                                    setBaixaLiquidadoEm(new Date().toISOString().substring(0, 10));
                                                                                    setShowBaixaModal(true);
                                                                                }}
                                                                                className="w-full flex items-center gap-2 px-3 py-2 text-sm text-foreground hover:bg-muted"
                                                                            >
                                                                                <Banknote size={14} className="text-success" /> Dar baixa
                                                                            </button>
                                                                        )}
                                                                        {podeExcluir && (
                                                                            <button
                                                                                onClick={() => { if (possuiEnvelopeAtivo(doc)) return; setRowAcoesAbertoId(null); handleExcluirDocumento(doc); }}
                                                                                disabled={possuiEnvelopeAtivo(doc)}
                                                                                title={possuiEnvelopeAtivo(doc) ? 'Cancele o envelope de assinatura antes de excluir o documento.' : undefined}
                                                                                className={cn(
                                                                                    'w-full flex items-center gap-2 px-3 py-2 text-sm',
                                                                                    possuiEnvelopeAtivo(doc)
                                                                                        ? 'text-muted-foreground cursor-not-allowed opacity-60'
                                                                                        : 'text-red-600 hover:bg-red-50'
                                                                                )}
                                                                            >
                                                                                <Trash2 size={14} /> Excluir
                                                                            </button>
                                                                        )}
                                                                    </div>
                                                                )}
                                                            </div>
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                            {!loading && ultimaPagina > 1 && (
                                <div className="border-t border-border">
                                    {renderPaginacao()}
                                </div>
                            )}
                        </Card>
                    </div>

                    {/* PAINEL DE PRÉVIA RÁPIDA */}
                    {previewDoc && (
                        <Card className="w-full md:w-80 shadow-none shrink-0 animate-fadeIn overflow-y-auto py-0">
                            <CardHeader className="flex flex-row items-start justify-between border-b py-3">
                                <CardTitle className="truncate pr-2 text-sm leading-tight">{previewDoc.titulo}</CardTitle>
                                <button onClick={() => setPreviewDoc(null)} aria-label="Fechar detalhe" className="shrink-0 text-muted-foreground hover:text-foreground">
                                    <X className="size-4" />
                                </button>
                            </CardHeader>
                            <CardContent className="flex flex-col gap-4 pt-4 text-xs">
                                <Badge variant="outline" className={cn('w-fit text-[10px] font-semibold uppercase', statusConfig[previewDoc.status]?.bg, statusConfig[previewDoc.status]?.color)}>
                                    {statusConfig[previewDoc.status]?.label || previewDoc.status}
                                </Badge>

                                {previewDoc.partes && previewDoc.partes.length > 0 && (
                                    <div>
                                        <p className="text-[9px] font-semibold uppercase text-muted-foreground">Parte relacionada</p>
                                        <p className="mt-1 font-semibold">
                                            {previewDoc.partes.map(p => p.parte.nome_fantasia || p.parte.razao_social || 'Sem nome').join(', ')}
                                        </p>
                                    </div>
                                )}
                                <div>
                                    <p className="text-[9px] font-semibold uppercase text-muted-foreground">Tipo de documento</p>
                                    <p className="mt-1 font-semibold">{previewDoc.tipo_operacao || 'N/A'}</p>
                                </div>
                                <div>
                                    <div className="flex items-center justify-between">
                                        <p className="text-[9px] font-semibold uppercase text-muted-foreground">Tags</p>
                                        {podeEditar && (
                                            <button
                                                onClick={() => {
                                                    setSelectedDoc(previewDoc);
                                                    setTagsSelecionadasModal((previewDoc.tags || []).map(t => t.id));
                                                    setShowTagsModal(true);
                                                }}
                                                className="text-[9px] font-semibold text-primary hover:underline"
                                            >
                                                Editar
                                            </button>
                                        )}
                                    </div>
                                    {previewDoc.tags && previewDoc.tags.length > 0 ? (
                                        <div className="mt-1 flex flex-wrap gap-1">
                                            {previewDoc.tags.map(tag => (
                                                <TagChip key={tag.id} nome={tag.nome} cor={tag.cor} size="sm" />
                                            ))}
                                        </div>
                                    ) : (
                                        <p className="mt-1 text-muted-foreground">Sem tags</p>
                                    )}
                                </div>
                                <div>
                                    <p className="text-[9px] font-semibold uppercase text-muted-foreground">Pasta</p>
                                    <p className="mt-1 font-semibold">{previewDoc.pasta?.nome || 'Toda a base'}</p>
                                </div>
                                <div>
                                    <p className="text-[9px] font-semibold uppercase text-muted-foreground">Criado em</p>
                                    <p className="mt-1 font-semibold">{formatDateTime(previewDoc.created_at)}{previewDoc.criado_por ? ` por ${previewDoc.criado_por.name}` : ''}</p>
                                </div>
                                <div>
                                    <p className="text-[9px] font-semibold uppercase text-muted-foreground">Última atualização</p>
                                    <p className="mt-1 font-semibold">{formatDateTime(previewDoc.updated_at)}</p>
                                </div>
                                <div>
                                    <p className="text-[9px] font-semibold uppercase text-muted-foreground">Versão</p>
                                    <p className="mt-1 font-semibold">{previewDoc.versao}</p>
                                </div>
                                {(previewDoc.risco_ativo || previewDoc.possui_clausula_sensivel) && (
                                    <div className="flex gap-2">
                                        {previewDoc.possui_clausula_sensivel && (
                                            <Badge variant="outline" className="border-amber-200 bg-amber-50 text-amber-700">Atenção Necessária</Badge>
                                        )}
                                        {previewDoc.risco_ativo && (
                                            <Badge variant="outline" className="border-red-200 bg-red-50 text-red-600">Com Risco</Badge>
                                        )}
                                    </div>
                                )}

                                <div className="flex flex-col gap-2">
                                    <Button className="w-full bg-primary text-white hover:bg-primary/90" onClick={() => { fetchDocumentoDetalhes(previewDoc.id); setPreviewDoc(null); }}>
                                        <Eye className="mr-2 size-4" /> Abrir Documento
                                    </Button>
                                    <div className="grid grid-cols-2 gap-2">
                                        <Button variant="outline" size="sm" onClick={() => handleDownloadFormato(previewDoc, 'pdf')}>
                                            <FileDown className="mr-2 size-3.5" /> PDF
                                        </Button>
                                        <Button variant="outline" size="sm" onClick={() => handleDownloadFormato(previewDoc, 'docx')}>
                                            <FileDown className="mr-2 size-3.5" /> Word
                                        </Button>
                                    </div>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => {
                                            const link = `${window.location.origin}/empresa/arquivos?documento=${previewDoc.id}`;
                                            navigator.clipboard.writeText(link);
                                            toast.success('Link copiado! (acesso requer login no sistema)');
                                        }}
                                    >
                                        <Link2 className="mr-2 size-3.5" /> Copiar Link
                                    </Button>
                                </div>
                            </CardContent>
                        </Card>
                    )}
                </div>

                {/* S9: barra de ações em massa — flutuante e centralizada (não mais
                    uma faixa full-bleed colada no rodapé), com os tokens do design
                    system em vez de cor chapada, pra não pesar visualmente sobre
                    uma ação secundária nem destoar dos cards claros do resto da
                    tela. Fica em `bottom-6` com `h-12`: termina a 72px do rodapé,
                    abaixo dos 80px onde começa o balão de ajuda flutuante
                    (HelpFloatingButton, `bottom-20 right-6`), então as duas nunca
                    se encostam. `max-w-lg` mantém largura de conteúdo mesmo em
                    telas largas; o wrapper da tabela+paginação reserva esse espaço
                    com `mb-20` (ver Card abaixo). No mobile os rótulos dos botões
                    somem (`hidden sm:inline`) e só os ícones ficam, pra não
                    estourar nem quebrar feio. */}
                {modoSelecao && selectedDocs.size > 0 && (
                    <div
                        className="fixed bottom-6 left-1/2 z-40 flex h-12 w-[calc(100%-2rem)] max-w-lg -translate-x-1/2 items-center gap-3 rounded-full border border-border bg-card px-4 text-foreground shadow-lg"
                        role="toolbar"
                        aria-label="Ações de documentos selecionados"
                    >
                        <button
                            onClick={() => { setSelectedDocs(new Set()); setModoSelecao(false); }}
                            className="shrink-0 rounded-full p-1.5 text-muted-foreground transition-colors hover:bg-accent hover:text-foreground"
                            aria-label="Sair da seleção"
                        >
                            <X size={18} />
                        </button>
                        <span className="text-sm font-semibold whitespace-nowrap">
                            {selectedDocs.size} selecionado{selectedDocs.size > 1 ? 's' : ''}
                        </span>
                        <div className="ml-auto flex shrink-0 items-center gap-2">
                            <Button size="sm" variant="outline" onClick={handleBaixarSelecionados} disabled={baixandoSelecionados} aria-label="Baixar selecionados">
                                {baixandoSelecionados ? <Loader2 className="size-3.5 animate-spin" /> : <FileDown className="size-3.5" />}
                                <span className="hidden sm:inline">Baixar</span>
                            </Button>
                            <Button size="sm" variant="default" onClick={abrirAssinaturaLote} aria-label="Enviar para assinatura">
                                <Send className="size-3.5" />
                                <span className="hidden sm:inline">Enviar para Assinatura</span>
                            </Button>
                        </div>
                    </div>
                )}

                {/* MODAL DE ASSINATURA EM LOTE */}
                {showAssinaturaLoteModal && ReactDOM.createPortal(
                    <div className="ds fixed inset-0 z-50 flex items-center justify-center p-4" onClick={() => setShowAssinaturaLoteModal(false)}>
                        <div className="bg-card rounded-2xl shadow-2xl w-full max-w-lg max-h-[90vh] overflow-y-auto" onClick={e => e.stopPropagation()}>
                            <div className="p-6 border-b border-gray-100">
                                <h3 className="font-black text-lg text-gray-800 flex items-center gap-2">
                                    <Send size={20} className="text-primary" />
                                    Enviar {selectedDocs.size} Documento(s) para Assinatura
                                </h3>
                                <p className="text-gray-400 text-sm mt-1">Todos os documentos serão agrupados em um único envelope.</p>
                            </div>
                            <div className="p-6 space-y-4">
                                <div className="bg-primary/5 rounded-xl p-3">
                                    <p className="text-[10px] text-primary font-bold uppercase tracking-wider mb-2">Documentos selecionados</p>
                                    <ul className="space-y-1">
                                        {filteredDocs.filter(d => selectedDocs.has(d.id)).map(d => (
                                            <li key={d.id} className="text-sm text-gray-700 flex items-center gap-2">
                                                <FileText size={12} className="text-primary/60" /> {d.titulo}
                                            </li>
                                        ))}
                                    </ul>
                                </div>

                                {/* Seletor de provedor */}
                                {provedoresDisponiveis.length === 0 ? (
                                    <div className="p-4 bg-amber-50 border border-amber-200 rounded-xl text-xs text-amber-700">
                                        Nenhum provedor de assinatura configurado. Acesse <strong>Integrações</strong> para configurar ClickSign, ZapSign ou DocuSign.
                                    </div>
                                ) : provedoresDisponiveis.length > 1 && (
                                    <div>
                                        <label className="text-[10px] font-bold text-gray-400 uppercase tracking-wider mb-2 block">Provedor</label>
                                        <div className="grid grid-cols-3 gap-2">
                                            {provedoresDisponiveis.map(p => (
                                                <button
                                                    key={p.id}
                                                    type="button"
                                                    onClick={() => setProvedorSelecionado(p.id)}
                                                    className={`px-3 py-2.5 rounded-xl border text-xs font-bold transition-all ${
                                                        provedorSelecionado === p.id
                                                            ? 'bg-primary text-primary-foreground border-primary'
                                                            : 'bg-white text-gray-500 border-gray-200 hover:border-primary/40'
                                                    }`}
                                                >
                                                    {p.label}
                                                    {!p.ambiente_producao && (
                                                        <span className="block text-[8px] font-normal opacity-70 mt-0.5">SANDBOX</span>
                                                    )}
                                                </button>
                                            ))}
                                        </div>
                                    </div>
                                )}

                                <div>
                                    <div className="flex items-center justify-between mb-3">
                                        <label className="text-[10px] font-bold uppercase tracking-wider text-gray-400">Signatários</label>
                                        <button onClick={() => setSignatariosLote([...signatariosLote, { nome: '', email: '', telefone: '' }])} className="text-primary hover:text-primary/80 flex items-center gap-1 text-xs font-bold">
                                            <PlusCircle size={14} /> Adicionar
                                        </button>
                                    </div>
                                    {signatariosLote.map((sig, idx) => (
                                        <div key={idx} className="flex gap-2 mb-2">
                                            <input type="text" placeholder="Nome completo" value={sig.nome} onChange={e => { const n = [...signatariosLote]; n[idx] = { ...n[idx], nome: e.target.value }; setSignatariosLote(n); }} className="flex-1 px-3 py-2 border border-gray-200 rounded-lg text-sm focus:ring-2 focus:ring-primary outline-none" />
                                            <input type="email" placeholder="Email" value={sig.email} onChange={e => { const n = [...signatariosLote]; n[idx] = { ...n[idx], email: e.target.value }; setSignatariosLote(n); }} className="flex-1 px-3 py-2 border border-gray-200 rounded-lg text-sm focus:ring-2 focus:ring-primary outline-none" />
                                            {signatariosLote.length > 1 && (
                                                <button onClick={() => setSignatariosLote(signatariosLote.filter((_, i) => i !== idx))} className="text-red-400 hover:text-red-600 p-2">
                                                    <Trash2 size={14} />
                                                </button>
                                            )}
                                        </div>
                                    ))}
                                </div>

                                {/* Buscar parte cadastrada */}
                                <div>
                                    <label className="text-[10px] font-bold text-gray-400 uppercase mb-1 block">
                                        Buscar parte cadastrada
                                    </label>
                                    <Select
                                        isClearable
                                        isLoading={carregandoPartes}
                                        placeholder={carregandoPartes ? 'Carregando partes...' : 'Buscar por nome, documento ou e-mail (inclui cônjuges)...'}
                                        noOptionsMessage={() => partesEmpresa.length === 0 ? 'Nenhuma parte cadastrada' : 'Nenhuma parte encontrada'}
                                        options={opcoesSignatariosDePartes(partesEmpresa)}
                                        filterOption={(option, raw) => filtrarOpcaoSignatario(option as { data: OpcaoSignatario }, raw)}
                                        value={null}
                                        onChange={(opt: any) => {
                                            if (opt?.parte) adicionarSignatarioLoteDeParte(opt.parte, opt.origem);
                                        }}
                                        styles={{
                                            control: (base) => ({ ...base, borderRadius: 12, fontSize: 14, minHeight: 40 }),
                                            menu: (base) => ({ ...base, zIndex: 70 }),
                                        }}
                                    />
                                </div>
                            </div>
                            <div className="p-6 border-t border-gray-100 flex justify-end gap-3">
                                <button onClick={() => setShowAssinaturaLoteModal(false)} className="px-4 py-2 text-gray-500 hover:text-gray-700 font-bold text-sm">Cancelar</button>
                                <button
                                    onClick={handleEnviarAssinaturaLote}
                                    disabled={enviandoAssinaturaLote}
                                    className="bg-primary text-primary-foreground px-6 py-2 rounded-xl font-bold text-sm flex items-center gap-2 hover:bg-primary/90 disabled:opacity-50 transition-all"
                                >
                                    {enviandoAssinaturaLote ? <><Loader2 size={16} className="animate-spin" /> Enviando...</> : <><Send size={16} /> Enviar para Assinatura</>}
                                </button>
                            </div>
                        </div>
                    </div>,
                    document.body
                )}
            </>)}

            {/* PAINEL DE DETALHES (TELA) */}
            {selectedDoc && (() => {
                const tipoArquivoLower = (selectedDoc.tipo_arquivo || '').toLowerCase();
                const docEhPdf = tipoArquivoLower === 'pdf';
                const docEhAssinado = selectedDoc.status === 'assinado';
                // Bloqueia edicao de CONTEUDO/ARQUIVO se o documento ja esta assinado
                // (decisao de 29/08 do financeiro — ver bloqueiaEdicaoMetadados abaixo
                // para o que continua editavel nesse estado).
                const bloqueiaEdicao = docEhAssinado;
                // Bloqueia edicao de conteudo tambem para PDFs (sem editor de PDF nativo)
                const bloqueiaEdicaoConteudo = docEhPdf || docEhAssinado;
                // S1.2: metadados que nao tocam o arquivo (titulo, descricao, operacao,
                // vencimento, valores do contrato, riscos, financeiro — bloco "Dados do
                // Contrato") continuam editaveis mesmo com o documento assinado. O
                // backend (DocumentoController::update) aplica a mesma regra.
                const bloqueiaEdicaoMetadados = false;

                // ── Status atual / progresso / pendencias / proxima acao (derivados do status + assinatura) ──
                const signatariosPendentes = (statusAssinatura?.signatarios || []).filter((s: any) => s.status !== 'assinado');
                const totalSignatarios = statusAssinatura?.signatarios?.length || 0;
                const signatariosAssinados = totalSignatarios - signatariosPendentes.length;

                let progressoPercent = 0;
                let statusDescricao = '';
                if (['rascunho', 'em_revisao', 'revisado'].includes(selectedDoc.status)) {
                    progressoPercent = 10;
                    statusDescricao = 'Documento ainda não foi enviado para assinatura.';
                } else if (selectedDoc.status === 'enviado_assinatura') {
                    progressoPercent = totalSignatarios > 0 ? Math.round((signatariosAssinados / totalSignatarios) * 100) : 50;
                    statusDescricao = totalSignatarios > 0
                        ? `${signatariosAssinados} de ${totalSignatarios} assinatura(s) concluída(s).`
                        : 'Aguardando assinatura.';
                } else if (selectedDoc.status === 'assinado') {
                    progressoPercent = 100;
                    statusDescricao = 'Todas as assinaturas foram concluídas.';
                } else if (selectedDoc.status === 'em_execucao') {
                    progressoPercent = 100;
                    statusDescricao = 'Documento assinado e em execução.';
                } else if (selectedDoc.status === 'finalizado') {
                    progressoPercent = 100;
                    statusDescricao = 'Ciclo de vida do documento concluído.';
                } else {
                    progressoPercent = 100;
                    statusDescricao = statusConfig[selectedDoc.status]?.label || '';
                }

                const proximaAcaoRecomendada = (() => {
                    if (['rascunho', 'em_revisao', 'revisado'].includes(selectedDoc.status)) {
                        return 'Revise o conteúdo e envie para assinatura quando estiver pronto.';
                    }
                    if (selectedDoc.status === 'enviado_assinatura') {
                        return signatariosPendentes.length > 0
                            ? `Aguardando assinatura de: ${signatariosPendentes.map((s: any) => s.nome).join(', ')}.`
                            : 'Aguardando confirmação das assinaturas.';
                    }
                    if (selectedDoc.status === 'assinado') {
                        return 'Documento assinado. Nenhuma ação necessária.';
                    }
                    if (selectedDoc.status === 'em_execucao') {
                        return 'Documento em execução. Acompanhe as obrigações e o vencimento.';
                    }
                    if (selectedDoc.status === 'finalizado') {
                        return 'Nenhuma ação necessária.';
                    }
                    return '';
                })();

                return (
                <div className="flex flex-col bg-card rounded-2xl shadow-sm border border-border animate-fadeIn" style={{ minHeight: 'calc(100vh - 120px)' }}>
                    {/* Header responsivo */}
                    <div className="border-b shrink-0 bg-card rounded-t-2xl">
                        {/* Linha superior - título e fechar */}
                        <div className="h-14 flex items-center justify-between px-4 md:px-6">
                            <div className="flex items-center gap-2 md:gap-3 min-w-0 flex-1">
                                <button
                                    onClick={() => {
                                        setSelectedDoc(null);
                                        const params = new URLSearchParams(location.search);
                                        params.delete('documento');
                                        navigate({ search: params.toString() }, { replace: true });
                                    }}
                                    className="flex items-center gap-1 p-2 hover:bg-muted rounded-lg transition-all shrink-0 text-muted-foreground hover:text-foreground"
                                >
                                    <ChevronLeft size={20} />
                                    <span className="text-xs font-bold uppercase tracking-wide hidden sm:inline">Voltar</span>
                                </button>
                                {editingDetailTitle ? (
                                    <div className="flex items-center gap-2 min-w-0 flex-1">
                                        <input
                                            value={detailTitleValue}
                                            onChange={(e) => setDetailTitleValue(e.target.value)}
                                            onKeyDown={(e) => {
                                                if (e.key === 'Enter') {
                                                    (async () => {
                                                        if (!detailTitleValue.trim()) return;
                                                        setSavingDetailTitle(true);
                                                        try {
                                                            const res = await fetch(`${API_URL}/empresa/documentos/${selectedDoc.id}`, {
                                                                method: 'PUT',
                                                                headers: { ...getAuthHeaders(), 'Content-Type': 'application/json' },
                                                                body: JSON.stringify({ titulo: detailTitleValue.trim() }),
                                                            });
                                                            if (res.ok) {
                                                                toast.success('Título atualizado!');
                                                                setEditingDetailTitle(false);
                                                                fetchDocumentos();
                                                                fetchDocumentoDetalhes(selectedDoc.id);
                                                            } else {
                                                                const err = await res.json();
                                                                toast.error(err.message || 'Erro ao renomear');
                                                            }
                                                        } catch { toast.error('Erro de conexão'); }
                                                        finally { setSavingDetailTitle(false); }
                                                    })();
                                                }
                                                if (e.key === 'Escape') setEditingDetailTitle(false);
                                            }}
                                            className="flex-1 px-2 py-1 border border-primary/40 rounded-lg text-sm font-bold text-foreground focus:outline-none focus:ring-2 focus:ring-primary/50"
                                            autoFocus
                                            disabled={savingDetailTitle}
                                        />
                                        <button onClick={() => setEditingDetailTitle(false)} className="p-1 text-muted-foreground hover:text-foreground rounded">
                                            <X size={14} />
                                        </button>
                                    </div>
                                ) : (
                                    <div className="flex items-center gap-2 min-w-0 flex-1">
                                        <h2 className="font-bold text-sm md:text-base text-foreground tracking-tight truncate">{selectedDoc.titulo}</h2>
                                        {podeEditar && !bloqueiaEdicaoMetadados && (
                                            <button
                                                onClick={() => { setDetailTitleValue(selectedDoc.titulo); setEditingDetailTitle(true); }}
                                                className="p-1 text-muted-foreground hover:text-primary hover:bg-primary/10 rounded transition-all shrink-0"
                                                title="Editar título"
                                            >
                                                <Pencil size={14} />
                                            </button>
                                        )}
                                    </div>
                                )}
                            </div>
                            {/* Dropdown de Ações (à direita do título) */}
                            {(() => {
                                const tipo = (selectedDoc.tipo_arquivo || '').toLowerCase();
                                const ehWord = ['doc', 'docx'].includes(tipo);
                                const ehPdf = tipo === 'pdf';
                                const ehHtml = !!selectedDoc.conteudo_html && !selectedDoc.arquivo_path;
                                const podeBaixarPdf = ehHtml || ehPdf || ehWord;
                                const podeBaixarWord = ehHtml || ehWord;
                                const documentoAssinado = selectedDoc.assinatura?.status === 'assinado';
                                const close = () => setShowAcoesDropdown(false);
                                return (
                                    <div className="relative inline-block shrink-0" ref={acoesDropdownRef}>
                                        <button
                                            onClick={() => setShowAcoesDropdown(s => !s)}
                                            className="bg-primary text-white px-3 md:px-5 py-2 md:py-2.5 rounded-lg font-bold text-[10px] md:text-xs uppercase tracking-wider shadow-lg flex items-center gap-1 md:gap-2 hover:bg-primary/90 transition-colors"
                                        >
                                            <MoreVertical size={16} /> <span className="hidden sm:inline">Ações</span> <ChevronDown size={14} className={showAcoesDropdown ? 'rotate-180 transition-transform' : 'transition-transform'} />
                                        </button>
                                        {showAcoesDropdown && (
                                            <div className="absolute right-0 top-full mt-2 z-30 w-72 bg-card border border-border rounded-xl shadow-2xl py-2">
                                                {/* 1. Ver documento (unifica Pré-visualizar / Pré-visualizar assinado: usa o assinado quando existir) */}
                                                {(selectedDoc.arquivo_path || documentoAssinado) && (
                                                    <button
                                                        onClick={() => {
                                                            close();
                                                            documentoAssinado
                                                                ? handleQuickPreviewAssinado(selectedDoc, () => handleQuickPreview(selectedDoc))
                                                                : handleQuickPreview(selectedDoc);
                                                        }}
                                                        className="w-full text-left px-4 py-2.5 text-sm hover:bg-muted/50 flex items-center gap-3">
                                                        <Eye size={16} className="text-success" />
                                                        <span>Ver documento</span>
                                                    </button>
                                                )}

                                                {/* 2. Ver assinaturas (status/detalhes/enviar) + Atualizar status + Cancelar assinatura */}
                                                {temModuloPlano('clicksign') && (
                                                    <>
                                                        {selectedDoc.status === 'enviado_assinatura' || selectedDoc.status === 'assinado' ? (
                                                            <>
                                                                <button onClick={() => { close(); fetchStatusAssinatura(selectedDoc.id); abrirModalAssinatura(); }}
                                                                    className="w-full text-left px-4 py-2.5 text-sm hover:bg-muted/50 flex items-center gap-3">
                                                                    {selectedDoc.status === 'assinado' ? <CheckCircle size={16} className="text-success" /> : <Eye size={16} className="text-info" />}
                                                                    <span>{selectedDoc.status === 'assinado' ? 'Ver assinatura' : 'Ver detalhes'}</span>
                                                                </button>
                                                                <button onClick={() => { close(); atualizarStatusAssinatura(); }} disabled={loadingAtualizarStatus}
                                                                    className="w-full text-left px-4 py-2.5 text-sm hover:bg-muted/50 flex items-center gap-3 disabled:opacity-50">
                                                                    {loadingAtualizarStatus ? <Loader2 size={16} className="animate-spin text-warning" /> : <RefreshCw size={16} className="text-warning" />}
                                                                    <span>{loadingAtualizarStatus ? 'Atualizando...' : 'Atualizar status'}</span>
                                                                </button>
                                                                {selectedDoc.status !== 'assinado' && (
                                                                    <button onClick={() => { close(); abrirConfirmCancelar(); }} disabled={loadingCancelarAssinatura}
                                                                        className="w-full text-left px-4 py-2.5 text-sm hover:bg-muted/50 flex items-center gap-3 disabled:opacity-50">
                                                                        {loadingCancelarAssinatura ? <Loader2 size={16} className="animate-spin text-destructive" /> : <XCircle size={16} className="text-destructive" />}
                                                                        <span>{loadingCancelarAssinatura ? 'Cancelando...' : 'Cancelar assinatura'}</span>
                                                                    </button>
                                                                )}
                                                            </>
                                                        ) : (
                                                            <button onClick={() => { close(); fetchStatusAssinatura(selectedDoc.id); abrirModalAssinatura(); }}
                                                                className="w-full text-left px-4 py-2.5 text-sm hover:bg-muted/50 flex items-center gap-3">
                                                                <Send size={16} className="text-success" />
                                                                <span>Enviar para assinatura</span>
                                                            </button>
                                                        )}
                                                    </>
                                                )}

                                                {/* Edição/substituição (fora da lista do cliente, entram entre "Ver assinaturas" e "Enviar AR digital") */}
                                                {podeEditar && selectedDoc.tipo_arquivo && !ehWord && !bloqueiaEdicaoConteudo && (
                                                    <button onClick={() => { close(); navigate(`/documentos/${selectedDoc.id}/editar`); }}
                                                        className="w-full text-left px-4 py-2.5 text-sm hover:bg-muted/50 flex items-center gap-3">
                                                        <Pencil size={16} className="text-primary" />
                                                        <span>Editar conteúdo</span>
                                                    </button>
                                                )}
                                                {podeEditar && ehWord && !bloqueiaEdicao && (
                                                    <button onClick={() => { close(); navigate(`/documentos/${selectedDoc.id}/editar-onlyoffice`); }}
                                                        className="w-full text-left px-4 py-2.5 text-sm hover:bg-muted/50 flex items-center gap-3">
                                                        <Pencil size={16} className="text-info" />
                                                        <span>Editar no OnlyOffice</span>
                                                    </button>
                                                )}
                                                {podeEditar && !bloqueiaEdicao && (
                                                    <button onClick={() => { close(); replaceFileInputRef.current?.click(); }} disabled={replacingFile}
                                                        className="w-full text-left px-4 py-2.5 text-sm hover:bg-muted/50 flex items-center gap-3 disabled:opacity-50">
                                                        <Upload size={16} className="text-warning" />
                                                        <span>{replacingFile ? 'Enviando...' : 'Substituir arquivo'}</span>
                                                    </button>
                                                )}

                                                {/* 3. Enviar AR digital (Envio por e-mail com AR digital -- GreenSign) */}
                                                {temModuloPlano('greensign') && podeGerenciarNotificacoes && (
                                                    <button
                                                        onClick={() => {
                                                            close();
                                                            if (!greensignDisponivel) {
                                                                toast.error('Integração GreenSign não configurada ou indisponível. Fale com o suporte.');
                                                                return;
                                                            }
                                                            abrirModalArDigital();
                                                        }}
                                                        className="w-full text-left px-4 py-2.5 text-sm hover:bg-muted/50 flex items-center gap-3"
                                                    >
                                                        <ShieldAlert size={16} className="text-primary" />
                                                        <span>Enviar notificação</span>
                                                    </button>
                                                )}

                                                {/* 4. Baixar (submenu: PDF / DOCX / Documento assinado) + 5. Mover para pasta + 6. Vincular documento */}
                                                <div className="my-1 border-t border-border" />
                                                <p className="px-4 pt-1 pb-1 text-[9px] font-bold text-muted-foreground uppercase tracking-widest">Baixar</p>
                                                {podeBaixarPdf && (
                                                    <button onClick={() => { close(); handleDownloadFormato(selectedDoc, 'pdf'); }}
                                                        className="w-full text-left px-4 py-2.5 text-sm hover:bg-muted/50 flex items-center gap-3">
                                                        <FileDown size={16} className="text-destructive" />
                                                        <span>Baixar como PDF</span>
                                                    </button>
                                                )}
                                                {podeBaixarWord && (
                                                    <button onClick={() => { close(); handleDownloadFormato(selectedDoc, 'docx'); }}
                                                        className="w-full text-left px-4 py-2.5 text-sm hover:bg-muted/50 flex items-center gap-3">
                                                        <FileDown size={16} className="text-info" />
                                                        <span>Baixar como Word (DOCX)</span>
                                                    </button>
                                                )}
                                                {documentoAssinado && (
                                                    <button onClick={() => { close(); handleDownloadAssinado(selectedDoc); }}
                                                        className="w-full text-left px-4 py-2.5 text-sm hover:bg-muted/50 flex items-center gap-3">
                                                        <FileSignature size={16} className="text-success" />
                                                        <span>Baixar assinado</span>
                                                    </button>
                                                )}
                                                <button onClick={() => { close(); setPastaDestinoId(selectedDoc.pasta?.id || null); setShowMoverPastaModal(true); }}
                                                    className="w-full text-left px-4 py-2.5 text-sm hover:bg-muted/50 flex items-center gap-3">
                                                    <FolderIcon size={16} className="text-primary" />
                                                    <span>Mover para pasta</span>
                                                </button>
                                                <button onClick={() => { close(); abrirModalVincular(); }}
                                                    className="w-full text-left px-4 py-2.5 text-sm hover:bg-muted/50 flex items-center gap-3">
                                                    <Link2 size={16} className="text-info" />
                                                    <span>Vincular documento</span>
                                                </button>
                                                {/* Dar baixa (fora da lista do cliente, permanece na seção do meio) */}
                                                {podeEditar && selectedDoc.financeiro_direcao && selectedDoc.financeiro_status === 'em_aberto' && (
                                                    <button onClick={() => { close(); abrirModalBaixa(); }}
                                                        className="w-full text-left px-4 py-2.5 text-sm hover:bg-muted/50 flex items-center gap-3">
                                                        <Banknote size={16} className="text-success" />
                                                        <span>Dar baixa</span>
                                                    </button>
                                                )}

                                                {/* 7. Excluir */}
                                                {podeExcluir && (
                                                    <>
                                                        <div className="my-1 border-t border-border" />
                                                        <button
                                                            onClick={() => { if (possuiEnvelopeAtivo(selectedDoc)) return; close(); handleExcluirDocumento(selectedDoc); }}
                                                            disabled={possuiEnvelopeAtivo(selectedDoc)}
                                                            title={possuiEnvelopeAtivo(selectedDoc) ? 'Cancele o envelope de assinatura antes de excluir o documento.' : undefined}
                                                            className={cn(
                                                                'w-full text-left px-4 py-2.5 text-sm flex items-center gap-3',
                                                                possuiEnvelopeAtivo(selectedDoc)
                                                                    ? 'text-muted-foreground cursor-not-allowed opacity-60'
                                                                    : 'hover:bg-destructive/10 text-destructive'
                                                            )}
                                                        >
                                                            <Trash2 size={16} />
                                                            <span>Excluir documento</span>
                                                        </button>
                                                    </>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                );
                            })()}
                        </div>
                    </div>

                    {/* FAIXA DE STATUS + AÇÕES EM DESTAQUE */}
                    <div className="px-4 md:px-6 py-3 border-b border-border flex flex-col md:flex-row md:items-center md:justify-between gap-3">
                        <div className="flex items-center gap-2 flex-wrap">
                            <span className={`inline-flex items-center px-2.5 py-1 rounded-lg text-[10px] font-bold uppercase ${statusConfig[selectedDoc.status]?.bg || 'bg-muted'} ${statusConfig[selectedDoc.status]?.color || 'text-muted-foreground'}`}>
                                {statusConfig[selectedDoc.status]?.label || selectedDoc.status}
                            </span>
                            {statusAssinatura?.enviado && statusAssinatura?.signatarios && (
                                <>
                                    <span className="inline-flex items-center px-2.5 py-1 rounded-lg text-[10px] font-bold uppercase bg-muted text-muted-foreground">
                                        {statusAssinatura.signatarios.length} SIGNATÁRIO{statusAssinatura.signatarios.length !== 1 ? 'S' : ''}
                                    </span>
                                    {statusAssinatura.signatarios.some((s: any) => s.status !== 'assinado') && (
                                        <span className="inline-flex items-center px-2.5 py-1 rounded-lg text-[10px] font-bold uppercase bg-warning/10 text-warning">
                                            {statusAssinatura.signatarios.filter((s: any) => s.status !== 'assinado').length} PENDENTE{statusAssinatura.signatarios.filter((s: any) => s.status !== 'assinado').length !== 1 ? 'S' : ''}
                                        </span>
                                    )}
                                    {statusAssinatura.enviado_em && (
                                        <span className="text-[10px] text-muted-foreground font-medium">
                                            Enviado em {new Date(statusAssinatura.enviado_em).toLocaleDateString('pt-BR')}
                                        </span>
                                    )}
                                </>
                            )}
                        </div>
                        <div className="flex items-center gap-2 flex-wrap">
                            <button
                                onClick={() => setPerguntarDocumentoAberto(true)}
                                className="flex items-center gap-1.5 px-3 py-1.5 bg-primary/10 border border-primary/20 rounded-lg text-[10px] font-bold uppercase tracking-wide text-primary hover:bg-primary/20 transition-all"
                            >
                                <Bot size={12} /> Perguntar ao documento
                            </button>
                            <button
                                onClick={() => handleDownloadFormato(selectedDoc, 'pdf')}
                                className="flex items-center gap-1.5 px-3 py-1.5 bg-card border border-border rounded-lg text-[10px] font-bold uppercase tracking-wide text-foreground hover:bg-muted/50 transition-all"
                            >
                                <FileDown size={12} /> Baixar PDF
                            </button>
                            <button
                                onClick={() => handleDownloadFormato(selectedDoc, 'docx')}
                                className="flex items-center gap-1.5 px-3 py-1.5 bg-card border border-border rounded-lg text-[10px] font-bold uppercase tracking-wide text-foreground hover:bg-muted/50 transition-all"
                            >
                                <FileDown size={12} /> Baixar Word
                            </button>
                            {statusAssinatura?.status === 'enviado' && (
                                <button
                                    onClick={reenviarNotificacao}
                                    className="flex items-center gap-1.5 px-3 py-1.5 bg-card border border-border rounded-lg text-[10px] font-bold uppercase tracking-wide text-foreground hover:bg-muted/50 transition-all"
                                >
                                    <Send size={12} /> Enviar Lembrete
                                </button>
                            )}
                            <button
                                onClick={() => {
                                    const link = `${window.location.origin}/empresa/arquivos?documento=${selectedDoc.id}`;
                                    navigator.clipboard.writeText(link);
                                    toast.success('Link copiado! (acesso requer login no sistema)');
                                }}
                                className="flex items-center gap-1.5 px-3 py-1.5 bg-card border border-border rounded-lg text-[10px] font-bold uppercase tracking-wide text-foreground hover:bg-muted/50 transition-all"
                            >
                                <Link2 size={12} /> Copiar Link
                            </button>
                        </div>
                    </div>

                    <PerguntarDocumentoPanel
                        documentoId={selectedDoc.id}
                        aberto={perguntarDocumentoAberto}
                        onOpenChange={setPerguntarDocumentoAberto}
                    />

                    <div className="flex-1 overflow-y-auto p-6 grid grid-cols-1 lg:grid-cols-3 gap-6 bg-muted/50/30">
                        {/* COLUNA ESQUERDA: METADADOS */}
                        <div className="lg:col-span-2 space-y-4">
                            {/* Resumo do Documento */}
                            <div className="bg-card p-4 rounded-xl border border-border shadow-sm">
                                <p className="text-[9px] font-bold text-muted-foreground uppercase tracking-wide mb-3">Resumo do Documento</p>
                                <div className="grid grid-cols-2 md:grid-cols-3 gap-3">
                                    <div>
                                        <p className="text-[9px] text-muted-foreground uppercase font-bold tracking-wide">Tipo de documento</p>
                                        <p className="text-sm text-foreground font-medium truncate">{selectedDoc.tipo_operacao || 'N/A'}</p>
                                    </div>
                                    <div>
                                        <p className="text-[9px] text-muted-foreground uppercase font-bold tracking-wide">Status</p>
                                        <p className="text-sm text-foreground font-medium truncate">{statusConfig[selectedDoc.status]?.label || selectedDoc.status}</p>
                                    </div>
                                    <div>
                                        <p className="text-[9px] text-muted-foreground uppercase font-bold tracking-wide">Pasta</p>
                                        <p className="text-sm text-foreground font-medium truncate">{selectedDoc.pasta?.nome || 'Toda a base'}</p>
                                    </div>
                                    <div>
                                        <p className="text-[9px] text-muted-foreground uppercase font-bold tracking-wide">Vencimento</p>
                                        <p className="text-sm text-foreground font-medium truncate">{selectedDoc.data_vencimento ? formatDate(selectedDoc.data_vencimento) : 'Sem vencimento'}</p>
                                    </div>
                                    <div>
                                        <p className="text-[9px] text-muted-foreground uppercase font-bold tracking-wide">Criado em</p>
                                        <p className="text-sm text-foreground font-medium truncate">{formatDateTime(selectedDoc.created_at)}{selectedDoc.criado_por ? ` por ${selectedDoc.criado_por.name}` : ''}</p>
                                    </div>
                                    <div>
                                        <p className="text-[9px] text-muted-foreground uppercase font-bold tracking-wide">Última atualização</p>
                                        <p className="text-sm text-foreground font-medium truncate">{formatDateTime(selectedDoc.updated_at)}</p>
                                    </div>
                                </div>
                            </div>

                            {/* Card Editável de Metadados */}
                            <div className="bg-card p-4 rounded-xl border border-border shadow-sm">
                                <div className="flex items-center justify-between mb-3">
                                    <p className="text-[9px] font-bold text-muted-foreground uppercase tracking-wide">Dados do Contrato</p>
                                    {podeEditar && !isEditingDoc && !bloqueiaEdicaoMetadados && (
                                        <button
                                            onClick={startEditingDoc}
                                            className="text-xs text-primary hover:text-primary font-bold flex items-center gap-1"
                                        >
                                            <Edit size={12} /> Editar
                                        </button>
                                    )}
                                    {isEditingDoc && (
                                        <div className="flex gap-2">
                                            <button
                                                onClick={cancelEditingDoc}
                                                className="text-xs text-muted-foreground hover:text-foreground font-bold"
                                            >
                                                Cancelar
                                            </button>
                                            <button
                                                onClick={handleSaveDocEdit}
                                                disabled={savingEdit}
                                                className="text-xs text-success hover:text-success font-bold flex items-center gap-1 disabled:opacity-50"
                                            >
                                                {savingEdit ? 'Salvando...' : 'Salvar'}
                                            </button>
                                        </div>
                                    )}
                                </div>

                                {/* Título e Descrição */}
                                {isEditingDoc ? (
                                    <div className="space-y-3 mb-4">
                                        <div>
                                            <p className="text-[9px] font-bold text-muted-foreground uppercase tracking-wide mb-1">Título</p>
                                            <input
                                                type="text"
                                                value={editTitulo}
                                                onChange={(e) => setEditTitulo(e.target.value)}
                                                className="w-full px-2 py-1 border border-border rounded text-sm focus:ring-2 focus:ring-primary/50"
                                                placeholder="Título do documento"
                                            />
                                        </div>
                                        <div>
                                            <p className="text-[9px] font-bold text-muted-foreground uppercase tracking-wide mb-1">Descrição</p>
                                            <textarea
                                                value={editDescricao}
                                                onChange={(e) => setEditDescricao(e.target.value)}
                                                className="w-full px-2 py-1 border border-border rounded text-sm focus:ring-2 focus:ring-primary/50 resize-none"
                                                placeholder="Descrição do documento"
                                                rows={2}
                                            />
                                        </div>
                                        {selectedDoc.vinculos && selectedDoc.vinculos.length > 0 && (
                                            <div className="flex items-center gap-2 px-3 py-2 bg-info/10 rounded-lg border border-info/30">
                                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" className="text-info shrink-0"><circle cx="12" cy="12" r="10" /><path d="M12 16v-4" /><path d="M12 8h.01" /></svg>
                                                <span className="text-[10px] text-info font-medium">
                                                    Título e descrição serão sincronizados com {selectedDoc.vinculos.length} documento(s) vinculado(s)
                                                </span>
                                            </div>
                                        )}
                                    </div>
                                ) : (
                                    <div className="mb-4">
                                        {selectedDoc.descricao && (
                                            <p className="text-xs text-foreground mb-2">{selectedDoc.descricao}</p>
                                        )}
                                        <div className="flex items-center gap-4">
                                            <div>
                                                <p className="text-[9px] font-bold text-muted-foreground uppercase tracking-wide mb-0.5">Vencimento</p>
                                                <h4 className="text-sm font-bold text-foreground">
                                                    {selectedDoc.data_vencimento
                                                        ? new Date(selectedDoc.data_vencimento + 'T12:00:00').toLocaleDateString('pt-BR')
                                                        : 'Sem vencimento'}
                                                </h4>
                                            </div>
                                        </div>
                                    </div>
                                )}

                                {/* Operação */}
                                {(isEditingDoc || selectedDoc.tipo_operacao) && (
                                    <div>
                                        <p className="text-[9px] font-bold text-muted-foreground uppercase tracking-wide mb-1">Operação</p>
                                        {isEditingDoc ? (
                                            <OperacaoCategoriaCombobox
                                                empresaId={empresaId}
                                                value={editTipoOperacao}
                                                onChange={setEditTipoOperacao}
                                                selectClassName="w-full px-2 py-1 border border-border rounded text-sm focus:ring-2 focus:ring-primary/50"
                                                inputClassName="w-full px-2 py-1 border border-border rounded text-sm focus:ring-2 focus:ring-primary/50"
                                                placeholder="Digite a operação"
                                            />
                                        ) : (
                                            <h4 className="text-sm font-bold text-foreground">{selectedDoc.tipo_operacao || 'N/A'}</h4>
                                        )}
                                    </div>
                                )}

                                {/* Financeiro — recolhida por padrão; só se abre sozinha quando o
                                    documento já tem direção definida. Direção nula limpa status e
                                    data antes de enviar (ver handleSaveDocEdit) — o backend recusa
                                    com 422 se status/data vierem preenchidos sem direção. */}
                                {(isEditingDoc || selectedDoc.financeiro_direcao) && (
                                    <div className="pt-3 border-t border-border">
                                        {isEditingDoc ? (
                                            <>
                                                <button
                                                    type="button"
                                                    onClick={() => setFinanceiroSecaoAberta(s => !s)}
                                                    className="w-full flex items-center justify-between text-[9px] font-bold text-muted-foreground uppercase tracking-wide mb-1"
                                                >
                                                    <span className="flex items-center gap-1.5">
                                                        <Wallet size={12} className="text-primary" /> Financeiro
                                                    </span>
                                                    {financeiroSecaoAberta ? <ChevronDown size={14} /> : <ChevronRight size={14} />}
                                                </button>
                                                {financeiroSecaoAberta && (
                                                    <div className="space-y-3 mt-2">
                                                        <div>
                                                            <label className="block text-[9px] font-bold text-muted-foreground uppercase tracking-wide mb-1">Direção</label>
                                                            <select
                                                                value={editFinanceiroDirecao}
                                                                onChange={(e) => {
                                                                    const valor = e.target.value as '' | 'a_receber' | 'a_pagar';
                                                                    setEditFinanceiroDirecao(valor);
                                                                    if (!valor) {
                                                                        // "Sem efeito financeiro" limpa status e data — espelha a invariante do backend.
                                                                        setEditFinanceiroStatus('');
                                                                        setEditFinanceiroLiquidadoEm('');
                                                                    } else if (!editFinanceiroStatus) {
                                                                        setEditFinanceiroStatus('em_aberto');
                                                                    }
                                                                }}
                                                                className="w-full px-2 py-1.5 border border-border rounded text-sm bg-card focus:ring-2 focus:ring-primary/50"
                                                            >
                                                                <option value="">Sem efeito financeiro</option>
                                                                <option value="a_receber">A receber</option>
                                                                <option value="a_pagar">A pagar</option>
                                                            </select>
                                                        </div>

                                                        <div>
                                                            <label className="block text-[9px] font-bold text-muted-foreground uppercase tracking-wide mb-1">Valor</label>
                                                            <input
                                                                type="text"
                                                                inputMode="numeric"
                                                                value={editValor}
                                                                onChange={(e) => handleValorChange(e.target.value)}
                                                                className="w-full px-2 py-1 border border-border rounded text-sm focus:ring-2 focus:ring-primary/50"
                                                                placeholder="0,00"
                                                            />
                                                        </div>

                                                        <div>
                                                            <label className="block text-[9px] font-bold text-muted-foreground uppercase tracking-wide mb-1">Vencimento</label>
                                                            <input
                                                                type="date"
                                                                value={editDataVencimento}
                                                                onChange={(e) => setEditDataVencimento(e.target.value)}
                                                                className="w-full px-2 py-1 border border-border rounded text-sm focus:ring-2 focus:ring-primary/50"
                                                            />
                                                        </div>

                                                        {editFinanceiroDirecao && (
                                                            <div>
                                                                <label className="block text-[9px] font-bold text-muted-foreground uppercase tracking-wide mb-1">Status</label>
                                                                <select
                                                                    value={editFinanceiroStatus || 'em_aberto'}
                                                                    onChange={(e) => {
                                                                        const valor = e.target.value as 'em_aberto' | 'concluido';
                                                                        setEditFinanceiroStatus(valor);
                                                                        if (valor !== 'concluido') {
                                                                            setEditFinanceiroLiquidadoEm('');
                                                                        } else if (!editFinanceiroLiquidadoEm) {
                                                                            setEditFinanceiroLiquidadoEm(new Date().toISOString().substring(0, 10));
                                                                        }
                                                                    }}
                                                                    className="w-full px-2 py-1.5 border border-border rounded text-sm bg-card focus:ring-2 focus:ring-primary/50"
                                                                >
                                                                    <option value="em_aberto">Em aberto</option>
                                                                    <option value="concluido">Concluído</option>
                                                                </select>
                                                            </div>
                                                        )}

                                                        {editFinanceiroDirecao && editFinanceiroStatus === 'concluido' && (
                                                            <div>
                                                                <label className="block text-[9px] font-bold text-muted-foreground uppercase tracking-wide mb-1">Data de liquidação</label>
                                                                <input
                                                                    type="date"
                                                                    value={editFinanceiroLiquidadoEm}
                                                                    onChange={(e) => setEditFinanceiroLiquidadoEm(e.target.value)}
                                                                    className="w-full px-2 py-1 border border-border rounded text-sm focus:ring-2 focus:ring-primary/50"
                                                                />
                                                            </div>
                                                        )}
                                                    </div>
                                                )}
                                            </>
                                        ) : (
                                            selectedDoc.financeiro_direcao && (
                                                <div className="flex items-center gap-2 flex-wrap">
                                                    <span className="flex items-center gap-1 text-xs font-medium text-foreground">
                                                        <Wallet size={12} className="text-primary" />
                                                        {selectedDoc.financeiro_direcao === 'a_receber' ? 'A receber' : 'A pagar'}
                                                    </span>
                                                    <Badge variant={selectedDoc.financeiro_status === 'concluido' ? 'secondary' : 'outline'} className="text-[10px]">
                                                        {selectedDoc.financeiro_status === 'concluido' ? 'Liquidado' : 'Em aberto'}
                                                    </Badge>
                                                    {selectedDoc.financeiro_status === 'concluido' && selectedDoc.financeiro_liquidado_em && (
                                                        <span className="text-xs text-muted-foreground">
                                                            em {formatDate(selectedDoc.financeiro_liquidado_em)}
                                                        </span>
                                                    )}
                                                </div>
                                            )
                                        )}
                                    </div>
                                )}

                                {/* Flags de Risco */}
                                {isEditingDoc ? (
                                    <div className="pt-3 border-t border-border space-y-3">
                                        <div className="flex items-center gap-6">
                                            <label className="flex items-center gap-2 cursor-pointer">
                                                <input
                                                    type="checkbox"
                                                    checked={editClausulaSensivel}
                                                    onChange={(e) => setEditClausulaSensivel(e.target.checked)}
                                                    className="w-4 h-4 text-destructive rounded focus:ring-destructive/50"
                                                />
                                                <span className="text-xs font-medium text-foreground flex items-center gap-1">
                                                    <ShieldAlert size={12} className="text-destructive" />
                                                    Atenção Necessária
                                                </span>
                                            </label>
                                            <label className="flex items-center gap-2 cursor-pointer">
                                                <input
                                                    type="checkbox"
                                                    checked={editRiscoAtivo}
                                                    onChange={(e) => setEditRiscoAtivo(e.target.checked)}
                                                    className="w-4 h-4 text-warning rounded focus:ring-warning/50"
                                                />
                                                <span className="text-xs font-medium text-foreground flex items-center gap-1">
                                                    <AlertCircle size={12} className="text-warning" />
                                                    Risco Declarado
                                                </span>
                                            </label>
                                        </div>
                                        {editClausulaSensivel && (
                                            <div>
                                                <label className="block text-[9px] font-bold text-muted-foreground uppercase tracking-wide mb-1">Notas sobre atenção necessária</label>
                                                <textarea
                                                    value={editNotasClausula}
                                                    onChange={(e) => setEditNotasClausula(e.target.value)}
                                                    className="w-full px-2 py-1 border border-border rounded text-sm focus:ring-2 focus:ring-destructive/50 resize-none"
                                                    rows={2}
                                                    placeholder="Descreva o risco ou fragilidade..."
                                                />
                                            </div>
                                        )}
                                        {editRiscoAtivo && (
                                            <div>
                                                <label className="block text-[9px] font-bold text-muted-foreground uppercase tracking-wide mb-1">Descrição do risco declarado</label>
                                                <textarea
                                                    value={editRiscoTexto}
                                                    onChange={(e) => setEditRiscoTexto(e.target.value)}
                                                    className="w-full px-2 py-1 border border-border rounded text-sm focus:ring-2 focus:ring-warning/50 resize-none"
                                                    rows={2}
                                                    placeholder="Descreva o risco identificado..."
                                                />
                                            </div>
                                        )}
                                    </div>
                                ) : (
                                    (selectedDoc.possui_clausula_sensivel || selectedDoc.risco_ativo) && (
                                        <div className="pt-3 border-t border-border flex items-center gap-4">
                                            {selectedDoc.possui_clausula_sensivel && (
                                                <span className="flex items-center gap-1 text-xs text-destructive font-medium">
                                                    <ShieldAlert size={12} /> Atenção Necessária
                                                </span>
                                            )}
                                            {selectedDoc.risco_ativo && (
                                                <span className="flex items-center gap-1 text-xs text-warning font-medium">
                                                    <AlertCircle size={12} /> Risco Declarado
                                                </span>
                                            )}
                                        </div>
                                    )
                                )}
                            </div>

                            {/* Notas de Atenção Necessária (apenas visualização, fora do modo edição) */}
                            {!isEditingDoc && selectedDoc.possui_clausula_sensivel && selectedDoc.notas_clausula_sensivel && (
                                <div className="bg-card p-4 rounded-xl border border-destructive/10 shadow-sm">
                                    <p className="text-[9px] font-bold text-destructive/70 uppercase tracking-wide mb-2">Detalhes de Atenção Necessária</p>
                                    <p className="text-sm text-foreground bg-destructive/10 p-3 rounded-lg">{selectedDoc.notas_clausula_sensivel}</p>
                                </div>
                            )}

                            {/* Texto do Risco Declarado (apenas visualização, fora do modo edição) */}
                            {!isEditingDoc && selectedDoc.risco_ativo && selectedDoc.risco_texto && (
                                <div className="bg-card p-4 rounded-xl border border-warning/10 shadow-sm">
                                    <p className="text-[9px] font-bold text-warning uppercase tracking-wide mb-2">Descrição do Risco Declarado</p>
                                    <p className="text-sm text-foreground bg-warning/10 p-3 rounded-lg">{selectedDoc.risco_texto}</p>
                                </div>
                            )}

                            {/* Partes Envolvidas */}
                            {selectedDoc.partes && selectedDoc.partes.length > 0 && (
                                <div className="bg-card p-4 rounded-xl border border-border shadow-sm">
                                    <h3 className="text-[10px] font-bold uppercase text-muted-foreground tracking-wide mb-3">Partes Envolvidas</h3>
                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                                        {selectedDoc.partes.map((p) => {
                                            const funcao = selectedDoc.modelo?.partes_labels?.[p.papel]?.trim();
                                            const labelExibido = funcao || (p.papel?.startsWith('PARTE_') ? `Parte ${p.papel.replace('PARTE_', '')}` : p.papel);
                                            return (
                                                <div key={p.id} className="bg-muted/50 rounded-xl p-3 border border-border">
                                                    <span className="text-[9px] bg-primary/10 text-primary px-2 py-0.5 rounded-full font-bold uppercase inline-block mb-2">
                                                        {labelExibido}
                                                    </span>
                                                    <p className="font-medium text-foreground text-sm">{p.parte.nome_fantasia || p.parte.razao_social || 'Sem nome'}</p>
                                                    <p className="text-[10px] text-muted-foreground mt-0.5">{p.parte.tipo} {p.parte.documento ? `• ${p.parte.documento}` : ''}</p>
                                                </div>
                                            );
                                        })}
                                    </div>
                                </div>
                            )}

                            {/* Documentos Vinculados — permite desvincular */}
                            {selectedDoc.vinculos && selectedDoc.vinculos.length > 0 && (
                                <div className="bg-card p-4 rounded-xl border border-border shadow-sm">
                                    <div className="flex items-center justify-between mb-3">
                                        <h3 className="text-[10px] font-bold uppercase text-muted-foreground tracking-wide flex items-center gap-1.5">
                                            <Link2 size={12} /> Documentos Vinculados
                                        </h3>
                                        <span className="text-[10px] font-semibold text-ink/50 bg-paper px-2 py-0.5 rounded-md">
                                            {selectedDoc.vinculos.length}
                                        </span>
                                    </div>
                                    <div className="space-y-2">
                                        {selectedDoc.vinculos.map((v) => {
                                            const docVinculadoId = v.documento_vinculado?.id;
                                            const docVinculadoTitulo = v.documento_vinculado?.titulo || 'Documento';
                                            const handleAbrirVinculado = () => {
                                                if (!docVinculadoId) return;
                                                toast.success(`Abrindo "${docVinculadoTitulo}"...`);
                                                fetchDocumentoDetalhes(docVinculadoId);
                                                if (typeof window !== 'undefined') {
                                                    window.scrollTo({ top: 0, behavior: 'smooth' });
                                                }
                                            };
                                            return (
                                            <div
                                                key={v.id}
                                                onClick={handleAbrirVinculado}
                                                role="button"
                                                tabIndex={0}
                                                onKeyDown={(e) => {
                                                    if (e.key === 'Enter' || e.key === ' ') {
                                                        e.preventDefault();
                                                        handleAbrirVinculado();
                                                    }
                                                }}
                                                className="flex items-center justify-between bg-muted/50 rounded-lg px-3 py-2 hover:bg-paper transition-colors group cursor-pointer"
                                                title={`Abrir "${docVinculadoTitulo}"`}
                                            >
                                                <div className="flex items-center gap-2 min-w-0 flex-1">
                                                    <Link2 size={14} className="text-ink/50 shrink-0" />
                                                    <div className="min-w-0">
                                                        <p className="font-medium text-foreground text-sm truncate">
                                                            {docVinculadoTitulo}
                                                        </p>
                                                        <p className="text-[10px] text-muted-foreground uppercase tracking-wide">
                                                            {v.tipo_vinculo}
                                                            {v.documento_vinculado?.tipo_arquivo && ` • ${v.documento_vinculado.tipo_arquivo.toUpperCase()}`}
                                                        </p>
                                                    </div>
                                                </div>
                                                {podeEditar && (
                                                    <button
                                                        type="button"
                                                        onClick={(e) => {
                                                            e.stopPropagation();
                                                            if (window.confirm(`Remover o vínculo com "${docVinculadoTitulo}"?`)) {
                                                                handleDesvincular(v.id);
                                                            }
                                                        }}
                                                        className="opacity-0 group-hover:opacity-100 p-1.5 text-ink/40 hover:text-destructive hover:bg-destructive/10 rounded-lg transition-all shrink-0"
                                                        title="Desvincular documento"
                                                    >
                                                        <Trash2 size={14} />
                                                    </button>
                                                )}
                                            </div>
                                            );
                                        })}
                                    </div>
                                </div>
                            )}

                            {/* Seção de Obrigações */}
                            <div className="bg-card p-4 rounded-xl border border-border shadow-sm">
                                <ObrigacoesCard
                                    tipo="documento"
                                    entidadeId={selectedDoc.id}
                                    empresaId={empresaId}
                                />
                            </div>

                            {/* Signatários (Assinatura Digital) */}
                            {statusAssinatura?.enviado && statusAssinatura?.signatarios && statusAssinatura.signatarios.length > 0 && (() => {
                                const todosAssinaram = statusAssinatura.status === 'assinado'
                                    || statusAssinatura.signatarios.every((s: any) => s.status === 'assinado');
                                return (
                                <div className={`bg-card p-4 rounded-xl border shadow-sm ${todosAssinaram ? 'border-success/30' : 'border-info/10'}`}>
                                    <div className="flex items-center justify-between mb-3">
                                        <h3 className={`text-[10px] font-bold uppercase tracking-wide flex items-center gap-2 ${todosAssinaram ? 'text-success' : 'text-info'}`}>
                                            <Send size={14} /> Signatários
                                        </h3>
                                        <span className={`text-[9px] px-2 py-0.5 rounded-full font-bold uppercase flex items-center gap-1 ${todosAssinaram ? 'bg-success/10 text-success' : 'bg-warning/10 text-warning'}`}>
                                            {todosAssinaram ? <><CheckCircle size={10} /> Concluído</> : <><Clock size={10} /> Aguardando assinatura</>}
                                        </span>
                                    </div>
                                    <div className="space-y-2">
                                        {statusAssinatura.signatarios.map((sig: { id: string; nome: string; email: string; status: string }, idx: number) => {
                                            const assinou = sig.status === 'assinado' || todosAssinaram;
                                            return (
                                            <div key={sig.id || idx} className={`flex items-center justify-between rounded-lg px-3 py-2 ${assinou ? 'bg-success/10/60' : 'bg-info/10/50'}`}>
                                                <div>
                                                    <p className="font-medium text-foreground text-sm">{sig.nome}</p>
                                                    <p className="text-[10px] text-muted-foreground">{sig.email}</p>
                                                </div>
                                                <span className={`text-[9px] px-2 py-0.5 rounded-full font-bold uppercase flex items-center gap-1 ${assinou ? 'bg-success/10 text-success' : 'bg-warning/10 text-warning'}`}>
                                                    {assinou ? <><CheckCircle size={10} /> Assinado</> : <><Clock size={10} /> Pendente</>}
                                                </span>
                                            </div>
                                            );
                                        })}
                                    </div>
                                    {statusAssinatura.enviado_em && (
                                        <p className="text-[9px] text-muted-foreground mt-3 text-right">
                                            Enviado em: {new Date(statusAssinatura.enviado_em).toLocaleString('pt-BR')}
                                            {todosAssinaram && statusAssinatura.assinado_em && (
                                                <> • Concluído em: {new Date(statusAssinatura.assinado_em).toLocaleString('pt-BR')}</>
                                            )}
                                        </p>
                                    )}
                                </div>
                                );
                            })()}

                            {/* Envio avulso por e-mail com prova de envio/recebimento/visualização (GreenSign) */}
                            {temModuloPlano('greensign') && (
                                <div className="bg-card p-4 rounded-xl border border-primary/10 shadow-sm">
                                    <div className="flex items-center justify-between mb-3">
                                        <h3 className="text-[10px] font-bold uppercase tracking-wide flex items-center gap-2 text-primary">
                                            <Mail size={14} /> Envio por e-mail (AR digital)
                                        </h3>
                                        {greensignDisponivel && podeGerenciarNotificacoes ? (
                                            <button
                                                onClick={abrirModalArDigital}
                                                className="text-[9px] font-bold uppercase text-primary bg-primary/10 px-2 py-1 rounded-full hover:bg-primary/10"
                                            >
                                                Novo envio
                                            </button>
                                        ) : greensignDisponivel ? null : (
                                            <span className="text-[9px] text-muted-foreground">Integração não configurada</span>
                                        )}
                                    </div>
                                    <p className="text-[10px] text-muted-foreground mb-3">
                                        Envie este documento por e-mail a um ou mais destinatários, com rastreio de entrega e visualização (AR digital).
                                    </p>
                                    {arUso && arUso.limite !== null && (
                                        <div className={`flex items-start gap-2 p-2.5 rounded-lg mb-3 text-[10px] ${arUso.atingiu_limite ? 'bg-warning/10 text-warning border border-warning/10' : 'bg-muted/50 text-muted-foreground'}`}>
                                            {arUso.atingiu_limite && <AlertTriangle size={13} className="flex-shrink-0 mt-0.5" />}
                                            <span>
                                                {arUso.usado}/{arUso.limite} envelopes usados este mês.
                                                {arUso.atingiu_limite && arUso.valor_excedente_unitario != null && (
                                                    <> Limite atingido — envios adicionais serão cobrados a R$ {arUso.valor_excedente_unitario.toFixed(2).replace('.', ',')} por envelope excedente ({arUso.excedente} até agora).</>
                                                )}
                                            </span>
                                        </div>
                                    )}
                                    {arDigitalEnvios.length === 0 ? (
                                        <p className="text-xs text-muted-foreground italic">Nenhum envio registrado para este documento.</p>
                                    ) : (
                                        <div className="space-y-4">
                                            {arDigitalEnvios.map((envio) => (
                                                <div key={envio.id} className="border border-border rounded-lg p-3">
                                                    <div className="flex items-center justify-between mb-2">
                                                        <p className="text-xs font-medium text-foreground truncate flex-1">{envio.assunto}</p>
                                                        <div className="flex items-center gap-1 ml-2">
                                                            {envio.prazo_vencido && (
                                                                <span className="text-[9px] px-2 py-0.5 rounded-full font-bold uppercase bg-destructive/10 text-destructive flex items-center gap-1">
                                                                    <AlertTriangle size={10} /> Prazo vencido
                                                                </span>
                                                            )}
                                                            <span className="text-[9px] px-2 py-0.5 rounded-full font-bold uppercase bg-primary/10 text-primary">
                                                                {labelStatusAr(envio.status)}
                                                            </span>
                                                        </div>
                                                    </div>
                                                    {envio.enviado_em && (
                                                        <p className="text-[9px] text-muted-foreground mb-2">
                                                            Enviado em: {new Date(envio.enviado_em).toLocaleString('pt-BR')}
                                                            {envio.prazo_retorno && <> · Prazo de retorno: {new Date(envio.prazo_retorno + 'T00:00:00').toLocaleDateString('pt-BR')}</>}
                                                        </p>
                                                    )}
                                                    {!!envio.anexos_extra?.length && (
                                                        <p className="text-[9px] text-muted-foreground mb-2">
                                                            Anexos: {envio.anexos_extra.map(a => a.titulo).join(', ')}
                                                        </p>
                                                    )}
                                                    <div className="space-y-1.5">
                                                        {(envio.destinatarios || []).map((dest, idx) => (
                                                            <div key={idx} className="flex items-center justify-between rounded px-2 py-1.5 bg-muted/50 text-xs">
                                                                <div>
                                                                    <p className="font-medium text-foreground">{dest.nome}</p>
                                                                    <p className="text-[10px] text-muted-foreground">{dest.email}</p>
                                                                </div>
                                                                <div className="text-right">
                                                                    <span className={`text-[9px] px-1.5 py-0.5 rounded font-bold uppercase ${
                                                                        dest.status === 'visualizado' ? 'bg-success/10 text-success'
                                                                        : dest.status === 'entregue' ? 'bg-info/10 text-info'
                                                                        : 'bg-warning/10 text-warning'
                                                                    }`}>
                                                                        {labelStatusAr(dest.status)}
                                                                    </span>
                                                                    {dest.visualizado_em && (
                                                                        <p className="text-[8px] text-muted-foreground mt-0.5">
                                                                            {new Date(dest.visualizado_em).toLocaleString('pt-BR')}
                                                                        </p>
                                                                    )}
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => baixarLaudo(envio.id, dest.email, dest.laudo_url)}
                                                                        disabled={loadingLaudoEmail === dest.email}
                                                                        className="text-[8px] text-primary underline block mt-0.5 disabled:opacity-50"
                                                                    >
                                                                        {loadingLaudoEmail === dest.email ? 'Consultando...' : 'Baixar laudo'}
                                                                    </button>
                                                                </div>
                                                            </div>
                                                        ))}
                                                    </div>
                                                    <button
                                                        onClick={() => atualizarStatusArDigital(envio.id)}
                                                        disabled={loadingAtualizarAr}
                                                        className="mt-2 text-[10px] font-bold text-primary flex items-center gap-1 hover:underline disabled:opacity-50"
                                                    >
                                                        {loadingAtualizarAr ? <Loader2 size={12} className="animate-spin" /> : <RefreshCw size={12} />}
                                                        Atualizar status AR
                                                    </button>
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            )}

                            {/* Linha do Tempo */}
                            <div className="bg-card p-4 rounded-xl border border-border shadow-sm">
                                <h3 className="text-[10px] font-bold uppercase text-muted-foreground tracking-wide mb-3 flex items-center gap-2">
                                    <History size={14} /> Linha do Tempo
                                </h3>
                                <div className="space-y-3">
                                    {selectedDoc.historicos?.map((h) => (
                                        <div key={h.id} className="relative pl-6 pb-3 border-l-2 border-border last:border-0 last:pb-0">
                                            <div className="absolute -left-[7px] top-0 w-3 h-3 rounded-full bg-card border-2 border-primary"></div>
                                            <p className="text-xs font-medium text-foreground">{h.acao}</p>
                                            {h.detalhes && <p className="text-[10px] text-muted-foreground mt-0.5">{h.detalhes}</p>}
                                            <p className="text-[10px] text-muted-foreground font-medium mt-0.5">{h.user_nome || 'Sistema'} • {formatDateTime(h.created_at)}</p>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        </div>

                        {/* COLUNA DIREITA: AÇÕES RÁPIDAS */}
                        <div className="space-y-4">
                            {/* Status Atual */}
                            <div className="bg-card p-4 rounded-xl border border-border shadow-sm">
                                <h3 className="text-[10px] font-bold uppercase text-muted-foreground tracking-wide mb-3">Status Atual</h3>
                                <div className="flex items-center gap-2 mb-2">
                                    <span className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-[10px] font-bold uppercase ${statusConfig[selectedDoc.status]?.bg || 'bg-muted'} ${statusConfig[selectedDoc.status]?.color || 'text-muted-foreground'}`}>
                                        {statusConfig[selectedDoc.status]?.label || selectedDoc.status}
                                    </span>
                                </div>
                                <p className="text-xs text-muted-foreground mb-3">{statusDescricao}</p>
                                <div className="w-full h-2 bg-muted rounded-full overflow-hidden">
                                    <div
                                        className={`h-full rounded-full transition-all ${progressoPercent === 100 ? 'bg-success' : 'bg-primary'}`}
                                        style={{ width: `${progressoPercent}%` }}
                                    />
                                </div>
                                {totalSignatarios > 0 && (
                                    <p className="text-[10px] text-muted-foreground mt-1.5">{signatariosAssinados} / {totalSignatarios} assinaturas</p>
                                )}
                            </div>

                            {/* Fluxo do Documento */}
                            {(() => {
                                const enviado = !!statusAssinatura?.enviado || !['rascunho', 'em_revisao', 'revisado'].includes(selectedDoc.status);
                                const todasAssinadas = totalSignatarios > 0
                                    ? signatariosPendentes.length === 0
                                    : ['assinado', 'em_execucao', 'finalizado'].includes(selectedDoc.status);
                                const finalizado = selectedDoc.status === 'finalizado';

                                const etapas = [
                                    { titulo: 'Documento criado', done: true, data: formatDateTime(selectedDoc.created_at) },
                                    { titulo: 'Enviado para assinatura', done: enviado, data: statusAssinatura?.enviado_em ? formatDateTime(statusAssinatura.enviado_em) : null },
                                    { titulo: 'Todas as assinaturas concluídas', done: todasAssinadas, data: statusAssinatura?.assinado_em ? formatDateTime(statusAssinatura.assinado_em) : null },
                                    { titulo: 'Finalizado', done: finalizado, data: finalizado ? formatDateTime(selectedDoc.updated_at) : null },
                                ];
                                const indiceAtual = etapas.findIndex(e => !e.done);

                                return (
                                    <div className="bg-card p-4 rounded-xl border border-border shadow-sm">
                                        <h3 className="text-[10px] font-bold uppercase text-muted-foreground tracking-wide mb-3">Fluxo do Documento</h3>
                                        <div className="space-y-3">
                                            {etapas.map((etapa, idx) => {
                                                const atual = !etapa.done && idx === indiceAtual;
                                                return (
                                                    <div key={etapa.titulo} className="flex items-start gap-2.5">
                                                        <div className={`mt-0.5 w-4 h-4 rounded-full flex items-center justify-center shrink-0 ${etapa.done ? 'bg-success' : atual ? 'bg-primary' : 'bg-muted'}`}>
                                                            {etapa.done && <CheckCircle size={12} className="text-white" />}
                                                        </div>
                                                        <div className="min-w-0">
                                                            <p className={`text-xs font-bold ${etapa.done ? 'text-foreground' : atual ? 'text-primary' : 'text-muted-foreground'}`}>
                                                                {etapa.titulo}
                                                            </p>
                                                            <p className="text-[10px] text-muted-foreground">{etapa.data || 'Pendente'}</p>
                                                        </div>
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    </div>
                                );
                            })()}

                            {/* Próxima Ação Recomendada */}
                            {proximaAcaoRecomendada && (
                                <div className="bg-primary/10 p-4 rounded-xl border border-primary/20">
                                    <h3 className="text-[10px] font-bold uppercase text-primary/70 tracking-wide mb-2 flex items-center gap-2">
                                        <TrendingUp size={14} /> Próxima Ação Recomendada
                                    </h3>
                                    <p className="text-xs text-primary font-medium">{proximaAcaoRecomendada}</p>
                                </div>
                            )}

                            {/* Pendências */}
                            {signatariosPendentes.length > 0 && (
                                <div className="bg-warning/10 p-4 rounded-xl border border-warning/10">
                                    <h3 className="text-[10px] font-bold uppercase text-warning tracking-wide mb-2 flex items-center gap-2">
                                        <AlertTriangle size={14} /> Pendências ({signatariosPendentes.length})
                                    </h3>
                                    <div className="space-y-1.5">
                                        {signatariosPendentes.map((sig: any, idx: number) => (
                                            <p key={idx} className="text-xs text-warning">
                                                Assinatura pendente — <span className="font-bold">{sig.nome}</span>
                                            </p>
                                        ))}
                                    </div>
                                </div>
                            )}

                            <div className="bg-card p-4 rounded-xl border border-border shadow-sm">
                                <h3 className="text-[10px] font-bold uppercase text-muted-foreground tracking-wide mb-3">Mudar Status</h3>
                                <div className="space-y-1">
                                    {Object.keys(statusConfig).map(status => (
                                        <button
                                            key={status}
                                            onClick={() => podeEditar && handleUpdateStatus(selectedDoc, status)}
                                            disabled={!podeEditar}
                                            className={`w-full text-left px-3 py-2 rounded-lg text-[10px] font-bold uppercase tracking-wide transition-all ${selectedDoc.status === status
                                                ? 'bg-primary text-white shadow'
                                                : podeEditar
                                                    ? 'hover:bg-muted/50 text-muted-foreground'
                                                    : 'text-muted-foreground/60 cursor-not-allowed'
                                                }`}
                                        >
                                            {statusConfig[status].label}
                                        </button>
                                    ))}
                                </div>
                            </div>


                        </div>
                    </div>

                    {/* File input para substituir arquivo — fora do dropdown para nao desmontar enquanto o OS picker esta aberto */}
                    <input
                        type="file"
                        ref={replaceFileInputRef}
                        onChange={handleReplaceFile}
                        accept=".pdf,.doc,.docx"
                        className="hidden"
                    />
                </div>
                );
            })()}

            {/* MODAL MIGRAÇÃO */}
            {
                showMigracaoModal && ReactDOM.createPortal(
                    <div className="ds fixed inset-0 flex items-center justify-center z-50">
                        <div className="bg-card rounded-xl p-6 w-full max-w-md shadow-2xl">
                            <h2 className="text-lg font-bold text-foreground uppercase tracking-tight mb-4 flex items-center gap-2">
                                <RefreshCw className="text-success" size={20} />
                                Importar Contratos
                            </h2>

                            <p className="text-sm text-muted-foreground mb-4">
                                Configure os valores padrão que serão aplicados aos contratos migrados.
                                Deixe em branco para definir individualmente depois.
                            </p>

                            <div className="space-y-4">
                                <div className="grid grid-cols-2 gap-4">
                                    <div>
                                        <label className="block text-[10px] font-bold text-muted-foreground uppercase tracking-wide mb-1">Valor do Contrato</label>
                                        <div className="relative">
                                            <span className="absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground text-sm">R$</span>
                                            <input
                                                type="text"
                                                value={migracaoValor}
                                                onChange={(e) => setMigracaoValor(formatMoedaInput(e.target.value))}
                                                className="w-full pl-10 pr-3 py-2 border border-border rounded-lg focus:ring-2 focus:ring-success/50 text-sm"
                                                placeholder="0,00"
                                            />
                                        </div>
                                    </div>
                                    <div>
                                        <label className="block text-[10px] font-bold text-muted-foreground uppercase tracking-wide mb-1">Prazo (meses)</label>
                                        <input
                                            type="number"
                                            value={migracaoPrazo}
                                            onChange={(e) => setMigracaoPrazo(e.target.value)}
                                            className="w-full px-3 py-2 border border-border rounded-lg focus:ring-2 focus:ring-success/50 text-sm"
                                            placeholder="Ex: 12"
                                        />
                                    </div>
                                </div>

                                <div>
                                    <label className="block text-[10px] font-bold text-muted-foreground uppercase tracking-wide mb-1">Índice de Reajuste</label>
                                    <select
                                        value={migracaoReajuste}
                                        onChange={(e) => setMigracaoReajuste(e.target.value)}
                                        className="w-full px-3 py-2 border border-border rounded-lg focus:ring-2 focus:ring-success/50 text-sm"
                                    >
                                        <option value="">Não Definido</option>
                                        <option value="IPCA">IPCA</option>
                                        <option value="IGPM">IGP-M</option>
                                        <option value="INPC">INPC</option>
                                        <option value="SELIC">SELIC</option>
                                        <option value="TR">TR</option>
                                    </select>
                                </div>

                                <div>
                                    <label className="block text-[10px] font-bold text-muted-foreground uppercase tracking-wide mb-1">Tipo de Operação</label>
                                    <input
                                        type="text"
                                        value={migracaoTipoOperacao}
                                        onChange={(e) => setMigracaoTipoOperacao(e.target.value)}
                                        className="w-full px-3 py-2 border border-border rounded-lg focus:ring-2 focus:ring-success/50 text-sm"
                                        placeholder="Ex: Prestação de Serviços"
                                    />
                                </div>
                            </div>

                            <div className="flex justify-end gap-3 mt-6">
                                <button
                                    onClick={() => { setShowMigracaoModal(false); resetMigracaoForm(); }}
                                    className="px-4 py-2 text-muted-foreground hover:bg-muted rounded-lg font-bold text-xs uppercase"
                                >
                                    Cancelar
                                </button>
                                <button
                                    onClick={handleMigrarContratos}
                                    disabled={migrating}
                                    className="px-6 py-2 bg-success text-white rounded-lg font-bold text-xs uppercase shadow disabled:opacity-50 flex items-center gap-2"
                                >
                                    {migrating ? (
                                        <div className="animate-spin rounded-full h-4 w-4 border-b-2 border-white"></div>
                                    ) : (
                                        <RefreshCw size={16} />
                                    )}
                                    {migrating ? 'Migrando...' : 'Importar'}
                                </button>
                            </div>
                        </div>
                    </div>,
                    document.body
                )
            }

            {/* MODAL VINCULAR DOCUMENTO */}
            {
                showVincularModal && selectedDoc && ReactDOM.createPortal(
                    <div className="ds fixed inset-0 flex items-center justify-center z-[60]">
                        <div className="bg-card rounded-xl p-6 w-full max-w-lg shadow-2xl max-h-[80vh] flex flex-col">
                            <h2 className="text-lg font-bold text-foreground uppercase tracking-tight mb-2 flex items-center gap-2">
                                <Link2 className="text-primary" size={20} />
                                Vincular Documento
                            </h2>

                            <p className="text-sm text-muted-foreground mb-4">
                                Selecione um documento para vincular a: <strong>{selectedDoc.titulo}</strong>
                            </p>

                            <div className="mb-4">
                                <input
                                    type="text"
                                    placeholder="Buscar documento..."
                                    value={searchVincular}
                                    onChange={(e) => setSearchVincular(e.target.value)}
                                    className="w-full px-3 py-2 border border-border rounded-lg focus:ring-2 focus:ring-primary/50 text-sm"
                                />
                            </div>

                            <div className="flex-1 overflow-y-auto border rounded-lg min-h-[200px] max-h-[300px]">
                                {loadingVincular ? (
                                    <div className="flex items-center justify-center h-full">
                                        <Loader2 className="animate-spin text-primary" size={24} />
                                    </div>
                                ) : documentosDisponiveis.filter(d =>
                                    d.titulo.toLowerCase().includes(searchVincular.toLowerCase())
                                ).length === 0 ? (
                                    <div className="flex items-center justify-center h-full text-muted-foreground text-sm">
                                        Nenhum documento disponível
                                    </div>
                                ) : (
                                    <div className="divide-y">
                                        {documentosDisponiveis
                                            .filter(d => d.titulo.toLowerCase().includes(searchVincular.toLowerCase()))
                                            .map((doc) => (
                                                <button
                                                    key={doc.id}
                                                    onClick={() => setDocumentoSelecionadoVincular(doc.id)}
                                                    className={`w-full text-left px-4 py-3 hover:bg-muted/50 transition-colors flex items-center gap-3 ${documentoSelecionadoVincular === doc.id ? 'bg-primary/10 border-l-4 border-primary' : ''
                                                        }`}
                                                >
                                                    <div className={`p-2 rounded-lg ${doc.tipo_arquivo === 'pdf' ? 'bg-destructive/10 text-destructive' : 'bg-primary/10 text-primary'}`}>
                                                        <FileText size={16} />
                                                    </div>
                                                    <div className="flex-1 min-w-0">
                                                        <p className="font-medium text-foreground text-sm break-words">{doc.titulo}</p>
                                                        <p className="text-[10px] text-muted-foreground uppercase">
                                                            {statusConfig[doc.status]?.label || doc.status}
                                                        </p>
                                                    </div>
                                                    {documentoSelecionadoVincular === doc.id && (
                                                        <CheckCircle className="text-primary" size={18} />
                                                    )}
                                                </button>
                                            ))}
                                    </div>
                                )}
                            </div>

                            <div className="flex justify-end gap-3 mt-6">
                                <button
                                    onClick={() => { setShowVincularModal(false); setSearchVincular(''); setDocumentoSelecionadoVincular(null); }}
                                    className="px-4 py-2 text-muted-foreground hover:bg-muted rounded-lg font-bold text-xs uppercase"
                                >
                                    Cancelar
                                </button>
                                <button
                                    onClick={handleVincularDocumento}
                                    disabled={loadingVincular || !documentoSelecionadoVincular}
                                    className="px-6 py-2 bg-primary text-white rounded-lg font-bold text-xs uppercase shadow disabled:opacity-50 flex items-center gap-2"
                                >
                                    {loadingVincular ? (
                                        <div className="animate-spin rounded-full h-4 w-4 border-b-2 border-white"></div>
                                    ) : (
                                        <Link2 size={16} />
                                    )}
                                    {loadingVincular ? 'Vinculando...' : 'Vincular'}
                                </button>
                            </div>
                        </div>
                    </div>,
                    document.body
                )
            }

            {/* MODAL ENVIAR NOTIFICAÇÃO (GreenSign AR digital -- acompanhamento de tipo/prazo/providência é opcional) */}
            {
                showArDigitalModal && selectedDoc && ReactDOM.createPortal(
                    <div className="ds fixed inset-0 flex items-center justify-center z-[60] p-4 bg-black/40">
                        <div className="bg-card rounded-2xl shadow-2xl w-full max-w-6xl max-h-[95vh] overflow-y-auto">
                            <div className="p-6 border-b">
                                <div className="flex justify-between items-center">
                                    <h3 className="font-bold text-lg text-foreground flex items-center gap-2">
                                        <ShieldAlert size={20} className="text-primary" />
                                        {arEtapa === 'formulario' ? 'Enviar notificação' : 'Revisar antes de enviar'}
                                    </h3>
                                    <button onClick={() => setShowArDigitalModal(false)} className="p-2 hover:bg-muted rounded-lg">
                                        <X size={20} />
                                    </button>
                                </div>
                                <p className="text-xs text-muted-foreground mt-2">
                                    {arEtapa === 'formulario'
                                        ? 'Envio com prova jurídica de entrega e visualização (AR digital via GreenSign). Os campos de tipo, providência e prazo são opcionais — preencha se quiser acompanhar retorno e cumprimento.'
                                        : 'Etapa 2 de 2: confira o que vai ser enviado. Use "Voltar" para corrigir qualquer campo.'}
                                </p>
                                <div className="mt-3 px-3 py-2 bg-primary/10 border border-primary/10 rounded-lg flex items-center gap-2">
                                    <FileText size={14} className="text-primary shrink-0" />
                                    <span className="text-xs text-primary truncate">
                                        Você está enviando o documento <strong>{selectedDoc.titulo}</strong>
                                    </span>
                                </div>
                            </div>
                            {arEtapa === 'formulario' && (
                                <div className="p-6 grid grid-cols-1 md:grid-cols-2 gap-x-8 gap-y-6">
                                    <div className="space-y-4">
                                        <div>
                                            <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Assunto do e-mail</label>
                                            <input
                                                type="text"
                                                value={arAssunto}
                                                onChange={(e) => setArAssunto(e.target.value)}
                                                className="w-full px-3 py-2 border border-border rounded-lg text-sm focus:ring-2 focus:ring-primary outline-none"
                                            />
                                        </div>
                                        <div>
                                            <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Corpo do e-mail</label>
                                            <textarea
                                                value={arCorpo}
                                                onChange={(e) => setArCorpo(e.target.value)}
                                                rows={5}
                                                className="w-full px-3 py-2 border border-border rounded-lg text-sm focus:ring-2 focus:ring-primary outline-none resize-none"
                                                placeholder="Mensagem que aparecerá no corpo do e-mail..."
                                            />
                                        </div>
                                        <div>
                                            <div className="flex items-center justify-between mb-2">
                                                <label className="text-xs font-bold text-muted-foreground uppercase">Destinatários</label>
                                                <button
                                                    type="button"
                                                    onClick={() => setArDestinatarios([...arDestinatarios, { nome: '', email: '' }])}
                                                    className="text-xs text-primary font-bold flex items-center gap-1"
                                                >
                                                    <Plus size={14} /> Adicionar
                                                </button>
                                            </div>
                                            {arDestinatarios.map((dest, idx) => (
                                                <div key={idx} className="flex gap-2 mb-2">
                                                    <input
                                                        type="text"
                                                        placeholder="Nome (opcional)"
                                                        value={dest.nome}
                                                        onChange={(e) => {
                                                            const n = [...arDestinatarios];
                                                            n[idx] = { ...n[idx], nome: e.target.value };
                                                            setArDestinatarios(n);
                                                        }}
                                                        className="flex-1 px-3 py-2 border border-border rounded-lg text-sm outline-none"
                                                    />
                                                    <input
                                                        type="email"
                                                        placeholder="E-mail"
                                                        value={dest.email}
                                                        onChange={(e) => {
                                                            const n = [...arDestinatarios];
                                                            n[idx] = { ...n[idx], email: e.target.value };
                                                            setArDestinatarios(n);
                                                        }}
                                                        className="flex-1 px-3 py-2 border border-border rounded-lg text-sm outline-none"
                                                    />
                                                    {arDestinatarios.length > 1 && (
                                                        <button
                                                            type="button"
                                                            onClick={() => setArDestinatarios(arDestinatarios.filter((_, i) => i !== idx))}
                                                            className="p-2 text-destructive hover:bg-destructive/10 rounded-lg"
                                                        >
                                                            <X size={16} />
                                                        </button>
                                                    )}
                                                </div>
                                            ))}
                                            {partesEmpresa.length > 0 && (
                                                <Select
                                                    className="mt-1"
                                                    placeholder="Buscar parte cadastrada..."
                                                    noOptionsMessage={() => 'Nenhuma parte encontrada'}
                                                    isLoading={carregandoPartes}
                                                    options={opcoesSignatariosDePartes(partesEmpresa)}
                                                    filterOption={(option, raw) => filtrarOpcaoSignatario(option as { data: OpcaoSignatario }, raw)}
                                                    value={null}
                                                    onChange={(opt: any) => {
                                                        if (opt?.parte) adicionarArDestinatarioDeParte(opt.parte, opt.origem);
                                                    }}
                                                    styles={{
                                                        control: (base) => ({ ...base, borderRadius: 12, fontSize: 13, minHeight: 38 }),
                                                        menu: (base) => ({ ...base, zIndex: 70 }),
                                                    }}
                                                />
                                            )}
                                        </div>
                                        <div>
                                            <label className="text-xs font-bold text-muted-foreground uppercase mb-2 block">Documentos no e-mail</label>
                                            <div className="space-y-1.5">
                                                <div className="flex items-center justify-between px-3 py-2 bg-muted/50 rounded-lg border border-border">
                                                    <span className="text-xs font-bold text-foreground truncate">{selectedDoc.titulo}</span>
                                                    <span className="text-[9px] uppercase tracking-wide text-muted-foreground">Principal</span>
                                                </div>
                                                {arAnexosExtras.map(doc => (
                                                    <div key={doc.id} className="flex items-center justify-between px-3 py-2 bg-muted/50 rounded-lg border border-border">
                                                        <span className="text-xs text-foreground truncate">{doc.titulo}</span>
                                                        <button
                                                            type="button"
                                                            onClick={() => setArAnexosExtras(prev => prev.filter(a => a.id !== doc.id))}
                                                            className="text-[10px] text-destructive hover:text-destructive font-bold"
                                                        >
                                                            Remover
                                                        </button>
                                                    </div>
                                                ))}
                                            </div>
                                            {arDocsParaAnexar.length > 0 && (
                                                <Select
                                                    className="mt-2"
                                                    isClearable
                                                    placeholder="+ Anexar outro documento (opcional)..."
                                                    noOptionsMessage={() => 'Nenhum documento disponível'}
                                                    options={arDocsParaAnexar
                                                        .filter(d => !arAnexosExtras.some(a => a.id === d.id))
                                                        .map(d => ({
                                                            value: d.id,
                                                            label: d.titulo + (d.tipo_arquivo ? ` (${d.tipo_arquivo.toUpperCase()})` : ''),
                                                            doc: d,
                                                        }))}
                                                    value={null}
                                                    onChange={(opt: any) => {
                                                        if (opt?.doc) {
                                                            setArAnexosExtras(prev => [...prev, { id: opt.doc.id, titulo: opt.doc.titulo, tipo_arquivo: opt.doc.tipo_arquivo }]);
                                                        }
                                                    }}
                                                    styles={{
                                                        control: (base) => ({ ...base, borderRadius: 12, fontSize: 13, minHeight: 38 }),
                                                        menu: (base) => ({ ...base, zIndex: 70 }),
                                                    }}
                                                />
                                            )}
                                        </div>
                                    </div>
                                    <div className="border-t border-border pt-4 md:border-t-0 md:pt-0 md:border-l md:pl-8">
                                        <p className="text-[10px] font-bold text-muted-foreground uppercase tracking-widest mb-3">Acompanhamento (opcional)</p>
                                        <div className="space-y-4">
                                            <div>
                                                <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Tipo da notificação</label>
                                                <input
                                                    type="text"
                                                    placeholder="Ex: Cobrança, Rescisão, Aviso de vencimento..."
                                                    value={arTipo}
                                                    onChange={(e) => setArTipo(e.target.value)}
                                                    className="w-full px-3 py-2 border border-border rounded-lg text-sm focus:ring-2 focus:ring-primary outline-none"
                                                />
                                            </div>
                                            <div>
                                                <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Providência exigida</label>
                                                <textarea
                                                    placeholder="O que o destinatário precisa fazer para regularizar a situação..."
                                                    value={arProvidencia}
                                                    onChange={(e) => setArProvidencia(e.target.value)}
                                                    rows={2}
                                                    className="w-full px-3 py-2 border border-border rounded-lg text-sm focus:ring-2 focus:ring-primary outline-none resize-none"
                                                />
                                            </div>
                                            <div>
                                                <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Prazo para providência</label>
                                                <div className="grid grid-cols-2 gap-2">
                                                    <select
                                                        value={arPrazoRegra}
                                                        onChange={(e) => setArPrazoRegra(e.target.value as any)}
                                                        className="px-3 py-2 border border-border rounded-lg text-sm outline-none"
                                                    >
                                                        <option value="">Sem prazo definido</option>
                                                        <option value="contado_envio">Dias a partir do envio</option>
                                                        <option value="contado_entrega">Dias a partir da entrega</option>
                                                        <option value="contado_abertura">Dias a partir da abertura</option>
                                                        <option value="data_fixa">Data fixa</option>
                                                    </select>
                                                    {arPrazoRegra === 'data_fixa' ? (
                                                        <input
                                                            type="date"
                                                            value={arPrazoDataFixa}
                                                            onChange={(e) => setArPrazoDataFixa(e.target.value)}
                                                            className="px-3 py-2 border border-border rounded-lg text-sm outline-none"
                                                        />
                                                    ) : arPrazoRegra !== '' ? (
                                                        <input
                                                            type="number"
                                                            min={1}
                                                            placeholder="Dias"
                                                            value={arPrazoDias}
                                                            onChange={(e) => setArPrazoDias(e.target.value)}
                                                            className="px-3 py-2 border border-border rounded-lg text-sm outline-none"
                                                        />
                                                    ) : <div />}
                                                </div>
                                                {(arPrazoRegra === 'contado_entrega' || arPrazoRegra === 'contado_abertura') && (
                                                    <p className="text-[10px] text-muted-foreground mt-1">
                                                        A data limite só é calculada quando a entrega/abertura for confirmada pela GreenSign — até lá, aparece como "prazo não iniciado".
                                                    </p>
                                                )}
                                            </div>
                                            <div className="space-y-4">
                                                <div>
                                                    <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Responsável</label>
                                                    <Select
                                                        placeholder="Selecionar responsável (opcional)..."
                                                        isClearable
                                                        noOptionsMessage={() => 'Nenhum usuário encontrado'}
                                                        isLoading={carregandoUsuarios}
                                                        options={usuariosEmpresa.map(u => ({ value: u.id, label: `${u.name} — ${u.email}` }))}
                                                        value={arResponsavelId ? (() => {
                                                            const u = usuariosEmpresa.find(x => x.id === arResponsavelId);
                                                            return u ? { value: u.id, label: `${u.name} — ${u.email}` } : null;
                                                        })() : null}
                                                        onChange={(opt: any) => setArResponsavelId(opt?.value ?? null)}
                                                        styles={{
                                                            control: (base) => ({ ...base, borderRadius: 12, fontSize: 13, minHeight: 38 }),
                                                            menu: (base) => ({ ...base, zIndex: 70 }),
                                                        }}
                                                    />
                                                </div>
                                                <div>
                                                    <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Equipe (avisos internos)</label>
                                                    <Select
                                                        placeholder="Adicionar usuário à equipe..."
                                                        noOptionsMessage={() => 'Nenhum usuário encontrado'}
                                                        isLoading={carregandoUsuarios}
                                                        options={usuariosEmpresa.filter(u => !arEquipe.some(e => e.id === u.id)).map(u => ({ value: u.id, label: `${u.name} — ${u.email}`, usuario: u }))}
                                                        value={null}
                                                        onChange={(opt: any) => { if (opt?.usuario) adicionarArEquipe(opt.usuario); }}
                                                        styles={{
                                                            control: (base) => ({ ...base, borderRadius: 12, fontSize: 13, minHeight: 38 }),
                                                            menu: (base) => ({ ...base, zIndex: 70 }),
                                                        }}
                                                    />
                                                    {arEquipe.length > 0 && (
                                                        <div className="flex flex-wrap gap-1.5 mt-2">
                                                            {arEquipe.map(u => (
                                                                <span key={u.id} className="inline-flex items-center gap-1 px-2 py-1 bg-muted rounded-full text-[10px] font-medium">
                                                                    {u.name}
                                                                    <button type="button" onClick={() => setArEquipe(prev => prev.filter(x => x.id !== u.id))} className="text-muted-foreground hover:text-destructive">
                                                                        <X size={10} />
                                                                    </button>
                                                                </span>
                                                            ))}
                                                        </div>
                                                    )}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            )}
                            {arEtapa === 'revisao' && (() => {
                                const dests = arDestinatariosValidos();
                                const dataLimite = arDataLimitePrevista();
                                const responsavel = usuariosEmpresa.find(u => u.id === arResponsavelId);
                                return (
                                    <div className="p-6 space-y-4">
                                        <div className="px-3 py-2.5 bg-warning/10 border border-warning/20 rounded-lg flex items-start gap-2">
                                            <AlertTriangle size={14} className="text-warning shrink-0 mt-0.5" />
                                            <span className="text-xs text-warning">
                                                Confira antes de confirmar: a notificação sai com prova jurídica de envio e <strong>não tem desfazer</strong>. Para corrigir depois, só reenviando ou encerrando.
                                            </span>
                                        </div>
                                        <div className="rounded-lg border border-border px-4 py-1">
                                            <LinhaRevisao label={dests.length > 1 ? `Destinatários (${dests.length})` : 'Destinatário'}>
                                                <ul className="space-y-1">
                                                    {dests.map((d, idx) => (
                                                        <li key={idx} className="flex items-center gap-2">
                                                            <Mail size={12} className="text-muted-foreground shrink-0" />
                                                            <span className="truncate">
                                                                {d.nome ? <strong>{d.nome}</strong> : null} {d.email}
                                                            </span>
                                                        </li>
                                                    ))}
                                                </ul>
                                                <p className="text-[10px] text-muted-foreground mt-1.5">
                                                    Uma notificação é criada para cada destinatário, todas ligadas a este mesmo envio.
                                                </p>
                                            </LinhaRevisao>
                                            <LinhaRevisao label="Assunto do e-mail">
                                                {arAssunto.trim() || <span className="text-muted-foreground">Sem assunto</span>}
                                            </LinhaRevisao>
                                            <LinhaRevisao label="Tipo da notificação">
                                                {arTipo.trim() || <span className="text-muted-foreground">AR Digital (padrão)</span>}
                                            </LinhaRevisao>
                                            <LinhaRevisao label="Providência exigida">
                                                {arProvidencia.trim()
                                                    ? <span className="whitespace-pre-wrap">{arProvidencia.trim()}</span>
                                                    : <span className="text-muted-foreground">Nenhuma providência registrada</span>}
                                            </LinhaRevisao>
                                            <LinhaRevisao label="Prazo para providência">
                                                {arPrazoRegra === '' ? (
                                                    <span className="text-muted-foreground">Sem prazo definido</span>
                                                ) : (
                                                    <>
                                                        <span className="flex items-center gap-2">
                                                            <Clock size={12} className="text-muted-foreground shrink-0" />
                                                            {AR_PRAZO_REGRA_LABEL[arPrazoRegra]}
                                                            {arPrazoRegra !== 'data_fixa' ? ` — ${arPrazoDias} dia(s)` : ''}
                                                        </span>
                                                        {dataLimite ? (
                                                            <span className="mt-1.5 inline-flex items-center gap-1.5 px-2 py-1 bg-primary/10 text-primary rounded-lg text-xs font-bold">
                                                                <Calendar size={12} /> Data limite: {formatDate(dataLimite)}
                                                            </span>
                                                        ) : (
                                                            <p className="text-[10px] text-muted-foreground mt-1">
                                                                A data limite só é calculada quando a GreenSign confirmar a {arPrazoRegra === 'contado_abertura' ? 'abertura' : 'entrega'} — até lá, a notificação aparece como "prazo não iniciado".
                                                            </p>
                                                        )}
                                                    </>
                                                )}
                                            </LinhaRevisao>
                                            <LinhaRevisao label={arAnexosExtras.length > 0 ? `Documentos no e-mail (${arAnexosExtras.length + 1})` : 'Documento no e-mail'}>
                                                <ul className="space-y-1">
                                                    <li className="flex items-center gap-2">
                                                        <FileText size={12} className="text-primary shrink-0" />
                                                        <span className="truncate">{selectedDoc.titulo}</span>
                                                        <span className="text-[9px] uppercase tracking-wide text-muted-foreground">Principal</span>
                                                    </li>
                                                    {arAnexosExtras.map(doc => (
                                                        <li key={doc.id} className="flex items-center gap-2">
                                                            <FileText size={12} className="text-muted-foreground shrink-0" />
                                                            <span className="truncate">{doc.titulo}</span>
                                                        </li>
                                                    ))}
                                                </ul>
                                            </LinhaRevisao>
                                            <LinhaRevisao label="Responsável">
                                                {responsavel
                                                    ? `${responsavel.name} — ${responsavel.email}`
                                                    : <span className="text-muted-foreground">Sem responsável definido</span>}
                                            </LinhaRevisao>
                                            <LinhaRevisao label="Equipe (avisos internos)">
                                                {arEquipe.length > 0 ? (
                                                    <span className="flex flex-wrap gap-1.5">
                                                        {arEquipe.map(u => (
                                                            <span key={u.id} className="inline-flex items-center gap-1 px-2 py-1 bg-muted rounded-full text-[10px] font-medium">
                                                                <Users size={10} /> {u.name}
                                                            </span>
                                                        ))}
                                                    </span>
                                                ) : <span className="text-muted-foreground">Ninguém além do responsável</span>}
                                            </LinhaRevisao>
                                        </div>
                                    </div>
                                );
                            })()}
                            <div className="p-6 border-t flex justify-end gap-3">
                                {arEtapa === 'formulario' ? (
                                    <>
                                        <button
                                            onClick={() => setShowArDigitalModal(false)}
                                            className="px-4 py-2 text-muted-foreground hover:bg-muted rounded-lg font-bold text-xs uppercase"
                                        >
                                            Cancelar
                                        </button>
                                        <button
                                            onClick={() => { if (validarNotificacao()) setArEtapa('revisao'); }}
                                            className="px-6 py-2 bg-primary text-white rounded-lg font-bold text-xs uppercase shadow flex items-center gap-2"
                                        >
                                            Continuar <ChevronRight size={16} />
                                        </button>
                                    </>
                                ) : (
                                    <>
                                        <button
                                            onClick={() => setArEtapa('formulario')}
                                            disabled={loadingArDigital}
                                            className="px-4 py-2 text-muted-foreground hover:bg-muted rounded-lg font-bold text-xs uppercase disabled:opacity-50 flex items-center gap-2"
                                        >
                                            <ChevronLeft size={16} /> Voltar
                                        </button>
                                        <button
                                            onClick={enviarNotificacao}
                                            disabled={loadingArDigital || !podeGerenciarNotificacoes}
                                            className="px-6 py-2 bg-primary text-white rounded-lg font-bold text-xs uppercase shadow disabled:opacity-50 flex items-center gap-2"
                                        >
                                            {loadingArDigital ? <Loader2 size={16} className="animate-spin" /> : <Send size={16} />}
                                            {loadingArDigital ? 'Enviando...' : 'Confirmar envio'}
                                        </button>
                                    </>
                                )}
                            </div>
                        </div>
                    </div>,
                    document.body
                )
            }

            {/* MODAL DE ASSINATURA DIGITAL */}
            {
                showAssinaturaModal && ReactDOM.createPortal(
                    <div className="ds fixed inset-0 flex items-center justify-center z-[60] p-4">
                        <div className="bg-card rounded-2xl shadow-2xl w-full max-w-lg max-h-[90vh] overflow-y-auto">
                            <div className="p-6 border-b">
                                <div className="flex justify-between items-center">
                                    <h3 className="font-bold text-lg text-foreground">Enviar para Assinatura Digital</h3>
                                    <button onClick={() => setShowAssinaturaModal(false)} className="p-2 hover:bg-muted rounded-lg">
                                        <X size={20} />
                                    </button>
                                </div>
                            </div>

                            <div className="p-6 space-y-4">
                                {/* Status atual */}
                                {statusAssinatura?.enviado && (
                                    <div className={`p-4 rounded-xl ${statusAssinatura.status === 'assinado' ? 'bg-success/10 text-success' : 'bg-warning/10 text-warning'}`}>
                                        <p className="font-bold text-sm flex items-center gap-2">
                                            Status: {statusAssinatura.status === 'assinado' ? (
                                                <><CheckCircle size={14} /> Assinado</>
                                            ) : statusAssinatura.status === 'enviado' ? (
                                                <><Clock size={14} /> Aguardando assinatura</>
                                            ) : statusAssinatura.status}
                                        </p>
                                        {statusAssinatura.signatarios && (
                                            <div className="mt-2 text-xs space-y-1">
                                                {statusAssinatura.signatarios.map((s: any, i: number) => (
                                                    <p key={i} className="flex items-center gap-1">
                                                        {s.nome}: {s.status === 'assinado' ? (
                                                            <span className="flex items-center gap-1 text-success"><CheckCircle size={12} /> Assinou</span>
                                                        ) : (
                                                            <span className="flex items-center gap-1 text-warning"><Clock size={12} /> Pendente</span>
                                                        )}
                                                    </p>
                                                ))}
                                            </div>
                                        )}

                                        {/* Botões de Ações */}
                                        {statusAssinatura.status === 'enviado' && (
                                            <div className="mt-4 flex flex-wrap gap-2">
                                                <button
                                                    onClick={atualizarStatusAssinatura}
                                                    className="px-3 py-1.5 bg-info/10 text-info rounded-lg text-xs font-bold uppercase flex items-center gap-1 hover:bg-info/20 transition-all"
                                                >
                                                    <RefreshCw size={12} /> Atualizar Status
                                                </button>
                                                <button
                                                    onClick={reenviarNotificacao}
                                                    className="px-3 py-1.5 bg-warning/10 text-warning rounded-lg text-xs font-bold uppercase flex items-center gap-1 hover:bg-warning/20 transition-all"
                                                >
                                                    <Send size={12} /> Reenviar Notificação
                                                </button>
                                                <button
                                                    onClick={abrirConfirmCancelar}
                                                    className="px-3 py-1.5 bg-destructive/10 text-destructive rounded-lg text-xs font-bold uppercase flex items-center gap-1 hover:bg-destructive/20 transition-all"
                                                >
                                                    <XCircle size={12} /> Cancelar
                                                </button>
                                            </div>
                                        )}
                                    </div>
                                )}

                                {/* Formulário de signatários */}
                                {!statusAssinatura?.enviado && (
                                    <>
                                        {/* Seletor de provedor */}
                                        {provedoresDisponiveis.length === 0 ? (
                                            <div className="p-4 bg-warning/10 border border-warning/30 rounded-xl text-xs text-warning">
                                                Nenhum provedor de assinatura configurado. Acesse <strong>Integrações</strong> para configurar ClickSign, ZapSign ou DocuSign.
                                            </div>
                                        ) : provedoresDisponiveis.length > 1 && (
                                            <div>
                                                <label className="text-[10px] font-bold text-ink/60 uppercase tracking-[0.12em] mb-2 block">Provedor</label>
                                                <div className="grid grid-cols-3 gap-2">
                                                    {provedoresDisponiveis.map(p => (
                                                        <button
                                                            key={p.id}
                                                            type="button"
                                                            onClick={() => setProvedorSelecionado(p.id)}
                                                            className={`px-3 py-2.5 rounded-xl border text-xs font-bold transition-all ${
                                                                provedorSelecionado === p.id
                                                                    ? 'bg-primary text-primary-foreground border-primary'
                                                                    : 'bg-card text-ink/60 border-ink/15 hover:border-primary/40'
                                                            }`}
                                                        >
                                                            {p.label}
                                                            {!p.ambiente_producao && (
                                                                <span className="block text-[8px] font-normal opacity-70 mt-0.5">SANDBOX</span>
                                                            )}
                                                        </button>
                                                    ))}
                                                </div>
                                            </div>
                                        )}

                                        {/* Anexos: outros documentos no mesmo envelope */}
                                        {provedoresDisponiveis.length > 0 && (
                                            <div>
                                                <label className="text-[10px] font-bold text-ink/60 uppercase tracking-[0.12em] mb-2 block">
                                                    Documentos no envelope
                                                </label>
                                                <div className="space-y-1.5">
                                                    {/* Documento principal (sempre presente) */}
                                                    <div className="flex items-center justify-between px-3 py-2 bg-paper rounded-lg border border-ink/8">
                                                        <span className="text-xs font-bold text-ink truncate">{selectedDoc.titulo}</span>
                                                        <span className="text-[9px] uppercase tracking-wide text-ink/50">Principal</span>
                                                    </div>
                                                    {anexosAssinatura.map(doc => (
                                                        <div key={doc.id} className="flex items-center justify-between px-3 py-2 bg-muted/50 rounded-lg border border-border">
                                                            <span className="text-xs text-ink/80 truncate">{doc.titulo}</span>
                                                            <button
                                                                type="button"
                                                                onClick={() => setAnexosAssinatura(prev => prev.filter(a => a.id !== doc.id))}
                                                                className="text-[10px] text-destructive hover:text-destructive font-bold"
                                                            >
                                                                Remover
                                                            </button>
                                                        </div>
                                                    ))}
                                                </div>
                                                {docsParaAnexar.length > 0 && (
                                                    <Select
                                                        className="mt-2"
                                                        isClearable
                                                        placeholder="+ Adicionar anexo (opcional)..."
                                                        noOptionsMessage={() => 'Nenhum documento disponível'}
                                                        options={docsParaAnexar
                                                            .filter(d => !anexosAssinatura.some(a => a.id === d.id))
                                                            .map(d => ({
                                                                value: d.id,
                                                                label: d.titulo + (d.tipo_arquivo ? ` (${d.tipo_arquivo.toUpperCase()})` : ''),
                                                                doc: d,
                                                            }))}
                                                        value={null}
                                                        onChange={(opt: any) => {
                                                            if (opt?.doc) {
                                                                setAnexosAssinatura(prev => [...prev, { id: opt.doc.id, titulo: opt.doc.titulo, tipo_arquivo: opt.doc.tipo_arquivo }]);
                                                            }
                                                        }}
                                                        styles={{
                                                            control: (base) => ({ ...base, borderRadius: 12, fontSize: 13, minHeight: 38 }),
                                                            menu: (base) => ({ ...base, zIndex: 70 }),
                                                        }}
                                                    />
                                                )}
                                            </div>
                                        )}

                                        <p className="text-xs text-muted-foreground">Adicione os signatários que receberão o documento para assinatura.</p>

                                        {signatarios.map((sig, idx) => (
                                            <div key={idx} className={cn('p-4 rounded-xl space-y-3', sig.pendente ? 'bg-amber-50 border border-amber-300' : 'bg-muted/50')}>
                                                <div className="flex justify-between items-center">
                                                    <span className="text-[10px] font-bold text-muted-foreground uppercase">{sig.label || `Signatário ${idx + 1}`}</span>
                                                    {signatarios.length > 1 && (
                                                        <button onClick={() => removerSignatario(idx)} className="text-destructive hover:text-destructive text-xs">
                                                            Remover
                                                        </button>
                                                    )}
                                                </div>
                                                {sig.pendente && (
                                                    <p className="text-xs text-amber-700 font-medium">
                                                        O modelo pede assinatura do cônjuge desta parte, que não está cadastrado — preencha nome e e-mail ou remova esta linha.
                                                    </p>
                                                )}
                                                <input
                                                    type="text"
                                                    placeholder="Nome e sobrenome (ex: João Silva)"
                                                    value={sig.nome}
                                                    onChange={(e) => atualizarSignatario(idx, 'nome', e.target.value)}
                                                    className="w-full px-3 py-2 border rounded-lg text-sm"
                                                />
                                                <input
                                                    type="email"
                                                    placeholder="E-mail"
                                                    value={sig.email}
                                                    onChange={(e) => atualizarSignatario(idx, 'email', e.target.value)}
                                                    className="w-full px-3 py-2 border rounded-lg text-sm"
                                                />
                                                <input
                                                    type="tel"
                                                    placeholder="Telefone (opcional)"
                                                    value={sig.telefone}
                                                    onChange={(e) => atualizarSignatario(idx, 'telefone', e.target.value)}
                                                    className="w-full px-3 py-2 border rounded-lg text-sm"
                                                />
                                            </div>
                                        ))}

                                        {/* Selecionar parte cadastrada */}
                                        <div>
                                            <label className="text-[10px] font-bold text-muted-foreground uppercase mb-1 block">
                                                Buscar parte cadastrada
                                            </label>
                                            <Select
                                                isClearable
                                                isLoading={carregandoPartes}
                                                placeholder={carregandoPartes ? 'Carregando partes...' : 'Buscar por nome, documento ou e-mail (inclui cônjuges)...'}
                                                noOptionsMessage={() => partesEmpresa.length === 0 ? 'Nenhuma parte cadastrada' : 'Nenhuma parte encontrada'}
                                                options={opcoesSignatariosDePartes(partesEmpresa)}
                                                filterOption={(option, raw) => filtrarOpcaoSignatario(option as { data: OpcaoSignatario }, raw)}
                                                value={null}
                                                onChange={(opt: any) => {
                                                    if (opt?.parte) adicionarSignatarioDeParte(opt.parte, opt.origem);
                                                }}
                                                styles={{
                                                    control: (base) => ({ ...base, borderRadius: 12, fontSize: 14, minHeight: 40 }),
                                                    menu: (base) => ({ ...base, zIndex: 70 }),
                                                }}
                                            />
                                        </div>

                                        <button
                                            onClick={adicionarSignatario}
                                            className="w-full py-2 border-2 border-dashed border-border rounded-xl text-muted-foreground hover:border-primary/40 hover:text-primary text-xs font-bold uppercase flex items-center justify-center gap-2"
                                        >
                                            <Plus size={14} /> Adicionar Signatário Manual
                                        </button>
                                    </>
                                )}
                            </div>

                            <div className="p-6 border-t flex justify-end gap-3">
                                <button
                                    onClick={() => setShowAssinaturaModal(false)}
                                    className="px-4 py-2 text-foreground hover:bg-muted rounded-lg font-bold text-xs uppercase"
                                >
                                    Fechar
                                </button>
                                {!statusAssinatura?.enviado && (
                                    <button
                                        onClick={handleEnviarAssinatura}
                                        disabled={enviandoAssinatura}
                                        className="px-6 py-2 bg-success text-white rounded-lg font-bold text-xs uppercase shadow disabled:opacity-50 flex items-center gap-2"
                                    >
                                        {enviandoAssinatura ? <Loader2 size={16} className="animate-spin" /> : <Send size={16} />}
                                        {enviandoAssinatura ? 'Enviando...' : 'Enviar'}
                                    </button>
                                )}
                            </div>
                        </div>
                    </div>,
                    document.body
                )
            }

            {/* VISUALIZADOR PDF PARA POSICIONAR ASSINATURAS */}
            {
                showPdfPositioner && pdfUrlForSignature && selectedDoc && (
                    <PdfSignaturePositioner
                        pdfUrl={pdfUrlForSignature}
                        authHeaders={getAuthHeaders()}
                        signatarios={
                            // Gerar signatários baseado nos campos de assinatura do modelo
                            selectedDoc.contrato?.modelo?.campos && selectedDoc.contrato.modelo.campos.length > 0
                                ? selectedDoc.contrato.modelo.campos.map((campo, index) => ({
                                    id: `sig-${index + 1}`,
                                    nome: '',
                                    email: '',
                                    telefone: '',
                                    label: campo.label, // ex: "Assinatura 1"
                                    variavel: campo.variavel // ex: "ASSINATURA_1"
                                }))
                                : [{ id: 'sig-1', nome: '', email: '', telefone: '' }]
                        }
                        onConfirm={handleConfirmAssinaturaFromPositioner}
                        onCancel={() => { setShowPdfPositioner(false); setPdfUrlForSignature(null); }}
                        isSubmitting={enviandoAssinatura}
                    />
                )
            }

            {/* MODAL ESCOLHA DE VISUALIZAÇÃO (original vs assinado) */}
            {showPreviewChoiceModal && previewChoiceDoc && ReactDOM.createPortal(
                <div className="ds fixed inset-0 flex items-center justify-center z-[70]">
                    <div className="absolute inset-0 bg-black/40" onClick={() => setShowPreviewChoiceModal(false)} />
                    <div className="relative bg-card rounded-2xl shadow-2xl w-full max-w-sm p-6 animate-fadeIn">
                        <div className="flex items-center gap-3 mb-5">
                            <div className="p-2.5 bg-success/10 rounded-xl">
                                <FileText size={22} className="text-success" />
                            </div>
                            <div>
                                <h3 className="font-bold text-foreground text-base">Visualizar documento</h3>
                                <p className="text-xs text-muted-foreground mt-0.5">Qual versão deseja abrir?</p>
                            </div>
                        </div>
                        <div className="flex flex-col gap-3">
                            <button
                                onClick={() => {
                                    setShowPreviewChoiceModal(false);
                                    handleQuickPreview(previewChoiceDoc);
                                }}
                                className="flex items-center gap-3 w-full px-4 py-3 border-2 border-border hover:border-primary/60 hover:bg-primary/10 rounded-xl text-left transition-all group"
                            >
                                <FileText size={18} className="text-muted-foreground group-hover:text-primary shrink-0" />
                                <div>
                                    <p className="font-semibold text-sm text-foreground group-hover:text-primary">Documento original</p>
                                    <p className="text-xs text-muted-foreground">Versão antes das assinaturas</p>
                                </div>
                            </button>
                            <button
                                onClick={() => {
                                    setShowPreviewChoiceModal(false);
                                    handleQuickPreviewAssinado(previewChoiceDoc);
                                }}
                                className="flex items-center gap-3 w-full px-4 py-3 border-2 border-success/30 hover:border-success hover:bg-success/10 rounded-xl text-left transition-all group"
                            >
                                <CheckCircle size={18} className="text-success group-hover:text-success shrink-0" />
                                <div>
                                    <p className="font-semibold text-sm text-foreground group-hover:text-success">Documento assinado</p>
                                    <p className="text-xs text-muted-foreground">PDF com todas as assinaturas</p>
                                </div>
                            </button>
                        </div>
                        <button
                            onClick={() => setShowPreviewChoiceModal(false)}
                            className="mt-4 w-full py-2 text-sm text-muted-foreground hover:text-foreground font-medium"
                        >
                            Cancelar
                        </button>
                    </div>
                </div>,
                document.body
            )}

            {/* MODAL CONFIRMAÇÃO DE CANCELAMENTO */}
            {
                showConfirmCancelarModal && ReactDOM.createPortal(
                    <div className="ds fixed inset-0 flex items-center justify-center z-[70]">
                        <div className="bg-card rounded-2xl shadow-2xl w-full max-w-md p-6 animate-fadeIn">
                            <div className="flex items-center gap-4 mb-4">
                                <div className="p-3 bg-destructive/10 rounded-full">
                                    <XCircle size={28} className="text-destructive" />
                                </div>
                                <div>
                                    <h3 className="text-lg font-bold text-foreground">Cancelar Assinatura</h3>
                                    <p className="text-sm text-muted-foreground">Esta ação não pode ser desfeita</p>
                                </div>
                            </div>

                            <div className="bg-destructive/10 border border-destructive/10 rounded-xl p-4 mb-6">
                                <p className="text-sm text-destructive">
                                    Tem certeza que deseja cancelar a assinatura digital deste documento?
                                    Todos os signatários serão notificados e o processo será interrompido.
                                </p>
                            </div>

                            <div className="flex justify-end gap-3">
                                <button
                                    onClick={() => setShowConfirmCancelarModal(false)}
                                    className="px-5 py-2.5 text-foreground hover:bg-muted rounded-xl font-bold text-sm uppercase tracking-wide transition-all"
                                >
                                    Voltar
                                </button>
                                <button
                                    onClick={confirmarCancelarAssinatura}
                                    disabled={loadingCancelarAssinatura}
                                    className="px-5 py-2.5 bg-destructive text-white rounded-xl font-bold text-sm uppercase tracking-wide shadow-lg hover:bg-destructive transition-all disabled:opacity-50 flex items-center gap-2"
                                >
                                    {loadingCancelarAssinatura ? (
                                        <Loader2 size={16} className="animate-spin" />
                                    ) : (
                                        <XCircle size={16} />
                                    )}
                                    {loadingCancelarAssinatura ? 'Cancelando...' : 'Sim, Cancelar'}
                                </button>
                            </div>
                        </div>
                    </div>,
                    document.body
                )
            }

            {/* MODAL CONFIRMAÇÃO DE EXCLUSÃO */}
            {
                showConfirmExcluirModal && documentoParaExcluir && ReactDOM.createPortal(
                    <div className="ds fixed inset-0 flex items-center justify-center z-[100]">
                        <div className="bg-card rounded-2xl shadow-2xl w-full max-w-md p-6 animate-fadeIn">
                            <div className="flex items-center gap-4 mb-4">
                                <div className="p-3 bg-destructive/10 rounded-full">
                                    <Trash2 size={28} className="text-destructive" />
                                </div>
                                <div>
                                    <h3 className="text-lg font-bold text-foreground">Excluir Documento</h3>
                                    <p className="text-sm text-muted-foreground">Esta ação é irreversível</p>
                                </div>
                            </div>

                            <div className="bg-destructive/10 border border-destructive/10 rounded-xl p-4 mb-6">
                                <p className="text-sm text-foreground mb-2">
                                    Tem certeza que deseja excluir o documento:
                                </p>
                                <p className="text-sm font-bold text-foreground">
                                    "{documentoParaExcluir.titulo}"
                                </p>
                                <p className="text-xs text-destructive mt-2">
                                    O arquivo será removido permanentemente do servidor.
                                </p>
                            </div>

                            <div className="flex justify-end gap-3">
                                <button
                                    onClick={() => { setShowConfirmExcluirModal(false); setDocumentoParaExcluir(null); }}
                                    className="px-5 py-2.5 text-foreground hover:bg-muted rounded-xl font-bold text-sm uppercase tracking-wide transition-all"
                                >
                                    Cancelar
                                </button>
                                <button
                                    onClick={confirmarExcluirDocumento}
                                    disabled={loadingExcluir}
                                    className="px-5 py-2.5 bg-destructive text-white rounded-xl font-bold text-sm uppercase tracking-wide shadow-lg hover:bg-destructive transition-all disabled:opacity-50 flex items-center gap-2"
                                >
                                    {loadingExcluir ? (
                                        <Loader2 size={16} className="animate-spin" />
                                    ) : (
                                        <Trash2 size={16} />
                                    )}
                                    {loadingExcluir ? 'Excluindo...' : 'Sim, Excluir'}
                                </button>
                            </div>
                        </div>
                    </div>,
                    document.body
                )
            }

            {/* MODAL DAR BAIXA (baixa financeira) */}
            {
                showBaixaModal && selectedDoc && ReactDOM.createPortal(
                    <div className="ds fixed inset-0 flex items-center justify-center z-[70]">
                        <div className="bg-card rounded-2xl shadow-2xl w-full max-w-md p-6 animate-fadeIn">
                            <div className="flex items-center gap-4 mb-4">
                                <div className="p-3 bg-success/10 rounded-full">
                                    <Banknote size={28} className="text-success" />
                                </div>
                                <div>
                                    <h3 className="text-lg font-bold text-foreground">Dar baixa</h3>
                                    <p className="text-sm text-muted-foreground">Marca este documento como liquidado</p>
                                </div>
                            </div>

                            <div className="mb-6">
                                <p className="text-xs text-muted-foreground uppercase font-bold tracking-wide mb-2">Documento</p>
                                <p className="text-sm font-medium text-foreground truncate">{selectedDoc.titulo}</p>
                                <p className="text-xs text-muted-foreground mt-1">
                                    {selectedDoc.financeiro_direcao === 'a_receber' ? 'A receber' : 'A pagar'}
                                    {selectedDoc.valor_contrato ? ` • ${formatCurrency(selectedDoc.valor_contrato)}` : ''}
                                </p>
                            </div>

                            <div className="mb-6">
                                <label className="block text-xs text-muted-foreground uppercase font-bold tracking-wide mb-2">Data de liquidação</label>
                                <input
                                    type="date"
                                    value={baixaLiquidadoEm}
                                    onChange={(e) => setBaixaLiquidadoEm(e.target.value)}
                                    className="w-full px-3 py-2 border border-border rounded-lg text-sm focus:ring-2 focus:ring-primary/50"
                                />
                            </div>

                            <div className="flex justify-end gap-2">
                                <Button
                                    variant="outline"
                                    onClick={() => setShowBaixaModal(false)}
                                    disabled={loadingBaixa}
                                >
                                    Cancelar
                                </Button>
                                <Button
                                    onClick={handleConfirmarBaixa}
                                    disabled={loadingBaixa}
                                >
                                    {loadingBaixa ? (
                                        <Loader2 size={16} className="animate-spin" />
                                    ) : (
                                        <Banknote size={16} />
                                    )}
                                    {loadingBaixa ? 'Confirmando...' : 'Confirmar baixa'}
                                </Button>
                            </div>
                        </div>
                    </div>,
                    document.body
                )
            }

            {/* MODAL MOVER PARA PASTA */}
            {
                showMoverPastaModal && selectedDoc && ReactDOM.createPortal(
                    <div className="ds fixed inset-0 flex items-center justify-center z-[70]">
                        <div className="bg-card rounded-2xl shadow-2xl w-full max-w-md p-6 animate-fadeIn">
                            <div className="flex items-center gap-4 mb-4">
                                <div className="p-3 bg-primary/10 rounded-full">
                                    <FolderIcon size={28} className="text-primary" />
                                </div>
                                <div>
                                    <h3 className="text-lg font-bold text-foreground">Mover Documento</h3>
                                    <p className="text-sm text-muted-foreground">Selecione a pasta de destino</p>
                                </div>
                            </div>

                            <div className="mb-6">
                                <p className="text-xs text-muted-foreground uppercase font-bold tracking-wide mb-2">Documento</p>
                                <p className="text-sm font-medium text-foreground truncate">{selectedDoc.titulo}</p>
                            </div>

                            <div className="mb-6">
                                <p className="text-xs text-muted-foreground uppercase font-bold tracking-wide mb-2">Pasta de Destino</p>
                                <Select
                                    value={pastaDestinoId === null
                                        ? { value: null, label: '📁 Sem pasta (raiz)' }
                                        : { value: pastaDestinoId, label: `📂 ${pastas.find(p => p.id === pastaDestinoId)?.nome || ''}` }
                                    }
                                    onChange={(option) => setPastaDestinoId(option?.value ?? null)}
                                    options={[
                                        { value: null, label: '📁 Sem pasta (raiz)' },
                                        ...pastas.map(pasta => ({
                                            value: pasta.id,
                                            label: `${pasta.pasta_pai_id ? '   ↳ 📂' : '📂'} ${pasta.nome}`
                                        }))
                                    ]}
                                    placeholder="Buscar pasta..."
                                    isClearable={false}
                                    isSearchable={true}
                                    noOptionsMessage={() => 'Nenhuma pasta encontrada'}
                                    styles={{
                                        control: (base) => ({
                                            ...base,
                                            borderRadius: '0.75rem',
                                            borderColor: 'var(--border)',
                                            padding: '4px',
                                            boxShadow: 'none',
                                            '&:hover': { borderColor: 'var(--primary)' },
                                            '&:focus-within': { borderColor: 'var(--primary)', boxShadow: '0 0 0 2px color-mix(in srgb, var(--primary) 20%, transparent)' }
                                        }),
                                        option: (base, state) => ({
                                            ...base,
                                            backgroundColor: state.isSelected ? 'var(--primary)' : state.isFocused ? 'var(--accent)' : 'var(--card)',
                                            color: state.isSelected ? 'var(--primary-foreground)' : 'var(--foreground)',
                                            fontSize: '14px',
                                            cursor: 'pointer'
                                        }),
                                        menu: (base) => ({ ...base, borderRadius: '0.75rem', overflow: 'hidden', backgroundColor: 'var(--card)' }),
                                        singleValue: (base) => ({ ...base, color: 'var(--foreground)' }),
                                    }}
                                />
                            </div>

                            <div className="flex justify-end gap-2">
                                <Button
                                    variant="outline"
                                    onClick={() => { setShowMoverPastaModal(false); setPastaDestinoId(null); }}
                                >
                                    Cancelar
                                </Button>
                                <Button
                                    onClick={handleMoverPasta}
                                    disabled={loadingMoverPasta}
                                >
                                    {loadingMoverPasta ? (
                                        <Loader2 size={16} className="animate-spin" />
                                    ) : (
                                        <FolderIcon size={16} />
                                    )}
                                    {loadingMoverPasta ? 'Movendo...' : 'Mover'}
                                </Button>
                            </div>
                        </div>
                    </div>,
                    document.body
                )
            }

            {/* MODAL TAGS DO DOCUMENTO (Ajustes 09/26, prioridade especial) */}
            {
                showTagsModal && selectedDoc && ReactDOM.createPortal(
                    <div className="ds fixed inset-0 flex items-center justify-center z-[70]">
                        <div className="bg-card rounded-2xl shadow-2xl w-full max-w-md p-6 animate-fadeIn">
                            <div className="flex items-center gap-4 mb-4">
                                <div className="p-3 bg-primary/10 rounded-full">
                                    <TagIcon size={28} className="text-primary" />
                                </div>
                                <div>
                                    <h3 className="text-lg font-bold text-foreground">Tags do Documento</h3>
                                    <p className="text-sm text-muted-foreground">Organize e filtre documentos por tag</p>
                                </div>
                            </div>

                            <div className="mb-6">
                                <p className="text-xs text-muted-foreground uppercase font-bold tracking-wide mb-2">Documento</p>
                                <p className="text-sm font-medium text-foreground truncate">{selectedDoc.titulo}</p>
                            </div>

                            <div className="mb-6">
                                <p className="text-xs text-muted-foreground uppercase font-bold tracking-wide mb-2">Tags</p>
                                <TagsMultiSelect
                                    tags={catalogoTags}
                                    selectedIds={tagsSelecionadasModal}
                                    onChange={setTagsSelecionadasModal}
                                    onCreateTag={async (nome, cor) => (await criarTagCatalogo(nome, cor)).tag}
                                    placeholder="Nenhuma tag selecionada"
                                />
                            </div>

                            <div className="flex justify-end gap-2">
                                <Button
                                    variant="outline"
                                    onClick={() => { setShowTagsModal(false); setTagsSelecionadasModal([]); }}
                                >
                                    Cancelar
                                </Button>
                                <Button
                                    onClick={handleSalvarTagsModal}
                                    disabled={salvandoTagsModal}
                                >
                                    {salvandoTagsModal ? (
                                        <Loader2 size={16} className="animate-spin" />
                                    ) : (
                                        <Save size={16} />
                                    )}
                                    {salvandoTagsModal ? 'Salvando...' : 'Salvar'}
                                </Button>
                            </div>
                        </div>
                    </div>,
                    document.body
                )
            }

            {/* MODAL MOVER PASTA (HIERARQUIA) */}
            {
                showMoverPastaPaiModal && pastaSelecionadaParaMover && ReactDOM.createPortal(
                    <div className="ds fixed inset-0 flex items-center justify-center z-[70]">
                        <div className="bg-card rounded-2xl shadow-2xl w-full max-w-md p-6 animate-fadeIn">
                            <div className="flex items-center gap-4 mb-4">
                                <div className="p-3 bg-primary/10 rounded-full">
                                    <FolderIcon size={28} className="text-primary" />
                                </div>
                                <div>
                                    <h3 className="text-lg font-bold text-foreground">Mover Pasta</h3>
                                    <p className="text-sm text-muted-foreground">Selecione a pasta pai ou mova para raiz</p>
                                </div>
                            </div>

                            <div className="mb-6">
                                <p className="text-xs text-muted-foreground uppercase font-bold tracking-wide mb-2">Pasta</p>
                                <p className="text-sm font-medium text-foreground">{pastaSelecionadaParaMover.nome}</p>
                            </div>

                            <div className="mb-6">
                                <p className="text-xs text-muted-foreground uppercase font-bold tracking-wide mb-2">Mover para</p>
                                <Select
                                    value={pastaPaiDestinoId === null
                                        ? { value: null, label: '📁 Raiz (sem pasta pai)' }
                                        : { value: pastaPaiDestinoId, label: `📂 ${pastas.find(p => p.id === pastaPaiDestinoId)?.nome || ''}` }
                                    }
                                    onChange={(option) => setPastaPaiDestinoId(option?.value ?? null)}
                                    options={[
                                        { value: null, label: '📁 Raiz (sem pasta pai)' },
                                        ...pastas.filter(p => p.id !== pastaSelecionadaParaMover.id && p.pasta_pai_id !== pastaSelecionadaParaMover.id).map(pasta => ({
                                            value: pasta.id,
                                            label: `${pasta.pasta_pai_id ? '   ↳ 📂' : '📂'} ${pasta.nome}`
                                        }))
                                    ]}
                                    placeholder="Buscar pasta..."
                                    isClearable={false}
                                    isSearchable={true}
                                    noOptionsMessage={() => 'Nenhuma pasta encontrada'}
                                    styles={{
                                        control: (base) => ({
                                            ...base,
                                            borderRadius: '0.75rem',
                                            borderColor: '#e5e7eb',
                                            padding: '4px',
                                            boxShadow: 'none',
                                            '&:hover': { borderColor: '#6366f1' },
                                            '&:focus-within': { borderColor: '#6366f1', boxShadow: '0 0 0 2px rgba(99, 102, 241, 0.2)' }
                                        }),
                                        option: (base, state) => ({
                                            ...base,
                                            backgroundColor: state.isSelected ? '#6366f1' : state.isFocused ? '#eef2ff' : 'white',
                                            color: state.isSelected ? 'white' : '#374151',
                                            fontSize: '14px',
                                            cursor: 'pointer'
                                        }),
                                        menu: (base) => ({ ...base, borderRadius: '0.75rem', overflow: 'hidden' }),
                                    }}
                                />
                            </div>

                            <div className="flex justify-end gap-3">
                                <button
                                    onClick={() => { setShowMoverPastaPaiModal(false); setPastaSelecionadaParaMover(null); setPastaPaiDestinoId(null); }}
                                    className="px-5 py-2.5 text-foreground hover:bg-muted rounded-xl font-bold text-sm uppercase tracking-wide transition-all"
                                >
                                    Cancelar
                                </button>
                                <button
                                    onClick={handleMoverPastaPai}
                                    disabled={loadingMoverPasta}
                                    className="px-5 py-2.5 bg-primary text-white rounded-xl font-bold text-sm uppercase tracking-wide shadow-lg hover:bg-primary/90 transition-all disabled:opacity-50 flex items-center gap-2"
                                >
                                    {loadingMoverPasta ? (
                                        <Loader2 size={16} className="animate-spin" />
                                    ) : (
                                        <FolderIcon size={16} />
                                    )}
                                    {loadingMoverPasta ? 'Movendo...' : 'Mover'}
                                </button>
                            </div>
                        </div>
                    </div>,
                    document.body
                )}

            {/* MODAL RENOMEAR PASTA */}
            {showAcessoModal && pastaDoAcesso && ReactDOM.createPortal(
                <div className="fixed inset-0 z-[9999] flex items-center justify-center bg-black/50 p-4"
                     onClick={() => setShowAcessoModal(false)}>
                    <div className="w-full max-w-lg rounded-2xl border border-border bg-card p-6 shadow-xl"
                         onClick={(e) => e.stopPropagation()}>
                        <div className="mb-1 flex items-center gap-2">
                            <Lock size={16} className="text-primary" />
                            <h3 className="text-base font-semibold text-foreground">Quem acessa esta pasta</h3>
                        </div>
                        <p className="mb-4 text-xs text-muted-foreground">
                            {pastaDoAcesso.nome} · o sigilo vale também para as subpastas
                        </p>

                        {loadingAcessos ? (
                            <p className="py-6 text-center text-sm text-muted-foreground">Carregando...</p>
                        ) : acessos.length === 0 ? (
                            <div className="mb-4 rounded-lg border border-warning/30 bg-warning/10 p-3">
                                <p className="text-xs text-foreground">
                                    Ninguém liberado ainda. Enquanto estiver assim, só o dono da empresa
                                    enxerga esta pasta e os documentos dela.
                                </p>
                            </div>
                        ) : (
                            <ul className="mb-4 space-y-1">
                                {acessos.map((a) => (
                                    <li key={a.id} className="flex items-center justify-between rounded-lg border border-border px-3 py-2">
                                        <span className="flex items-center gap-2 text-sm text-foreground">
                                            <span className="rounded bg-muted px-1.5 py-0.5 text-[10px] uppercase tracking-wide text-muted-foreground">
                                                {a.tipo === 'grupo' ? 'Grupo' : 'Pessoa'}
                                            </span>
                                            {a.nome}
                                        </span>
                                        <button onClick={() => removerAcesso(a.id)}
                                                className="text-muted-foreground transition-colors hover:text-destructive"
                                                aria-label={`Remover ${a.nome}`}>
                                            <X size={14} />
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}

                        <div className="flex items-center gap-2">
                            <select value={novoAcesso} onChange={(e) => setNovoAcesso(e.target.value)}
                                    className="flex-1 rounded-lg border border-border bg-card px-3 py-2 text-sm text-foreground outline-none">
                                <option value="">Liberar para...</option>
                                {gruposDisponiveis.length > 0 && (
                                    <optgroup label="Grupos">
                                        {gruposDisponiveis.map((g) => (
                                            <option key={`g${g.id}`} value={`grupo:${g.id}`}>{g.nome}</option>
                                        ))}
                                    </optgroup>
                                )}
                                {usuariosDisponiveis.length > 0 && (
                                    <optgroup label="Pessoas">
                                        {usuariosDisponiveis.map((u) => (
                                            <option key={`u${u.id}`} value={`usuario:${u.id}`}>{u.name}</option>
                                        ))}
                                    </optgroup>
                                )}
                            </select>
                            <button onClick={adicionarAcesso} disabled={!novoAcesso}
                                    className="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-primary-foreground disabled:opacity-40">
                                Liberar
                            </button>
                        </div>

                        <div className="mt-5 flex justify-end">
                            <button onClick={() => setShowAcessoModal(false)}
                                    className="rounded-lg px-4 py-2 text-sm text-muted-foreground hover:bg-muted">
                                Fechar
                            </button>
                        </div>
                    </div>
                </div>,
                document.body
            )}

            {showRenomearPastaModal && pastaParaRenomear && ReactDOM.createPortal(
                <div className="ds fixed inset-0 flex items-center justify-center z-[70]">
                    <div className="bg-card rounded-2xl shadow-2xl w-full max-w-md p-6 animate-fadeIn border border-border">
                        <div className="flex items-center gap-4 mb-4">
                            <div className="p-3 bg-warning/10 rounded-full">
                                <Edit size={28} className="text-warning" />
                            </div>
                            <div>
                                <h3 className="text-lg font-bold text-foreground">Renomear Pasta</h3>
                                <p className="text-sm text-muted-foreground">Digite o novo nome da pasta</p>
                            </div>
                        </div>
                        <div className="mb-6">
                            <input
                                type="text"
                                value={novoNomePasta}
                                onChange={(e) => setNovoNomePasta(e.target.value)}
                                className="w-full px-4 py-3 border border-border rounded-xl focus:ring-2 focus:ring-warning/50 font-medium"
                                placeholder="Nome da pasta"
                                autoFocus
                                onKeyDown={(e) => e.key === 'Enter' && handleRenomearPasta()}
                            />
                        </div>
                        <div className="flex justify-end gap-3">
                            <button
                                onClick={() => { setShowRenomearPastaModal(false); setPastaParaRenomear(null); setNovoNomePasta(''); }}
                                className="px-5 py-2.5 text-foreground hover:bg-muted rounded-xl font-bold text-sm uppercase tracking-wide transition-all"
                            >
                                Cancelar
                            </button>
                            <button
                                onClick={handleRenomearPasta}
                                disabled={loadingRenomearPasta || !novoNomePasta.trim()}
                                className="px-5 py-2.5 bg-warning text-white rounded-xl font-bold text-sm uppercase tracking-wide shadow-lg hover:bg-warning transition-all disabled:opacity-50 flex items-center gap-2"
                            >
                                {loadingRenomearPasta ? (
                                    <Loader2 size={16} className="animate-spin" />
                                ) : (
                                    <CheckCircle size={16} />
                                )}
                                {loadingRenomearPasta ? 'Salvando...' : 'Salvar'}
                            </button>
                        </div>
                    </div>
                </div>,
                document.body
            )}

            {/* MODAL EXCLUIR PASTA */}
            {showConfirmExcluirPastaModal && pastaParaExcluir && ReactDOM.createPortal(
                <div className="ds fixed inset-0 flex items-center justify-center z-[70]">
                    <div className="bg-card rounded-2xl shadow-2xl w-full max-w-md p-6 animate-fadeIn border border-border">
                        <div className="flex items-center gap-4 mb-4">
                            <div className="p-3 bg-destructive/10 rounded-full">
                                <Trash2 size={28} className="text-destructive" />
                            </div>
                            <div>
                                <h3 className="text-lg font-bold text-foreground">Excluir Pasta</h3>
                                <p className="text-sm text-muted-foreground">Esta ação não pode ser desfeita</p>
                            </div>
                        </div>
                        <div className="mb-6 p-4 bg-destructive/10 rounded-xl border border-destructive/10">
                            <p className="text-sm text-foreground">
                                Deseja realmente excluir a pasta <strong>"{pastaParaExcluir.nome}"</strong>?
                            </p>
                            {pastaParaExcluir.documentos_count > 0 && (
                                <p className="text-xs text-destructive mt-2 font-medium">
                                    ⚠️ Esta pasta contém {pastaParaExcluir.documentos_count} documento(s) que serão movidos para a raiz.
                                </p>
                            )}
                        </div>
                        <div className="flex justify-end gap-3">
                            <button
                                onClick={() => { setShowConfirmExcluirPastaModal(false); setPastaParaExcluir(null); }}
                                className="px-5 py-2.5 text-foreground hover:bg-muted rounded-xl font-bold text-sm uppercase tracking-wide transition-all"
                            >
                                Cancelar
                            </button>
                            <button
                                onClick={handleExcluirPasta}
                                disabled={loadingExcluirPasta}
                                className="px-5 py-2.5 bg-destructive text-white rounded-xl font-bold text-sm uppercase tracking-wide shadow-lg hover:bg-destructive transition-all disabled:opacity-50 flex items-center gap-2"
                            >
                                {loadingExcluirPasta ? (
                                    <Loader2 size={16} className="animate-spin" />
                                ) : (
                                    <Trash2 size={16} />
                                )}
                                {loadingExcluirPasta ? 'Excluindo...' : 'Excluir'}
                            </button>
                        </div>
                    </div>
                </div>,
                document.body
            )}

            {/* QUICK PREVIEW MODAL */}
            {quickPreviewDoc && (
                <DocumentViewer
                    buffer={quickPreviewBuffer || undefined}
                    htmlContent={quickPreviewType === 'html' ? quickPreviewHtml : undefined}
                    fileType={quickPreviewType}
                    title={quickPreviewDoc.titulo || 'Documento'}
                    onClose={() => { setQuickPreviewDoc(null); setQuickPreviewHtml(''); setQuickPreviewBuffer(null); }}
                    downloadUrl={`${API_URL}/empresa/documentos/${quickPreviewDoc.id}/download?t=${Date.now()}`}
                    token={localStorage.getItem('empresa_token') || undefined}
                />
            )}
        </div>
    );
}
