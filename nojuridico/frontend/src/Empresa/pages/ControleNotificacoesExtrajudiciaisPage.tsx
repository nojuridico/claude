import React, { useState, useEffect, useCallback, useRef } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import {
    Loader2, ChevronLeft, ChevronRight, Filter, Search, FileDown, Download, Send,
    MoreVertical, RotateCcw, Lock, X, ArrowUp, ArrowDown, ChevronsUpDown,
    FileSpreadsheet, Tag as TagIcon, Save, Trash2, LayoutDashboard,
} from 'lucide-react';
import * as XLSX from 'xlsx';
import { toast } from 'sonner';
import { useEmpresaAuth } from '../components/EmpresaAuthContext';
import { useHabilidade } from '../hooks/useHabilidade';
import { useTags } from '../hooks/useTags';
import { PageHeader } from '../../components/shell/PageHeader';
import { Card } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogDescription } from '../../components/ui/dialog';
import { cn } from '../../lib/utils';
import { prazoBadge } from '../lib/prazoNotificacaoExtrajudicial';
import TagChip from '../components/TagChip';
import TagsMultiSelect from '../components/TagsMultiSelect';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface NotificacaoLinha {
    id: number;
    referencia: string;
    tipo: string;
    documento_id: number;
    documento_titulo: string | null;
    destinatario_nome: string;
    destinatario_email: string;
    enviado_em: string;
    entregue_em: string | null;
    visualizado_em: string | null;
    data_limite: string | null;
    status_tecnico: string;
    status_retorno: string;
    status_cumprimento: string;
    resultado: string;
    // null (e nao false) quando a pergunta nao cabe: sem prazo ou sem retorno.
    retorno_no_prazo: boolean | null;
    responsavel: { id: number; name: string } | null;
    prazo_esgotado: boolean;
    encerrada: boolean;
    // Ajustes 09/26 (prioridade especial): tags da notificação, já vêm prontas na listagem.
    tags?: { id: number; nome: string; cor: string }[];
}

interface Resumo {
    total: number;
    aguardando_retorno: number;
    prazos: { esgotado: number; vencendo_hoje: number; vencendo_em_breve: number };
    // A JANELA inclusiva (hoje conta) -- o mesmo recorte que o filtro
    // `prazo=vencendo_em_breve` devolve. Somar os baldes aqui no front seria
    // uma segunda definicao da janela, livre para divergir da do backend.
    vencendo_em_breve_total: number;
    // A janela do "vencendo em breve" e configurada pela empresa (a mesma do
    // sino) -- o rotulo do filtro diz quantos dias sao, em vez de mentir "5".
    limiar_vencendo_em_dias: number;
    tipos_disponiveis: string[];
}

// As UNICAS colunas ordenaveis -- espelham a whitelist do backend
// (`ORDENACAO_PERMITIDA`). Valor fora dela e ignorado la, entao um cabecalho
// clicavel a mais aqui so produziria uma seta que nao ordena nada.
type ColunaOrdenavel = 'referencia' | 'destinatario_nome' | 'created_at' | 'data_limite' | 'status_tecnico';

// Colunas de data comecam da mais recente; as de texto, de A a Z.
const DIRECAO_INICIAL: Record<ColunaOrdenavel, 'asc' | 'desc'> = {
    referencia: 'asc',
    destinatario_nome: 'asc',
    status_tecnico: 'asc',
    created_at: 'desc',
    data_limite: 'desc',
};

const DOWNLOAD_LOTE_LIMITE = 50;

const STATUS_TECNICO_LABEL: Record<string, string> = {
    gerada: 'Gerada',
    enviada: 'Enviada',
    entregue: 'Entregue',
    aberta: 'Aberta',
    com_erro: 'Com erro',
    reenviada: 'Reenviada',
};

// Ponto de cor do status técnico na coluna de envio (a leitura por extenso
// fica no texto ao lado).
const STATUS_TECNICO_PONTO: Record<string, string> = {
    gerada: 'bg-muted-foreground/60',
    enviada: 'bg-info',
    entregue: 'bg-info',
    aberta: 'bg-success',
    com_erro: 'bg-destructive',
    reenviada: 'bg-warning',
};

// Resultado consolidado (tabela 6.3 da spec): a leitura unica que substitui
// o cruzamento mental de "status de retorno" com "status de cumprimento".
const RESULTADO_LABEL: Record<string, string> = {
    cumprida: 'Cumprida',
    cumprimento_parcial: 'Parcial',
    providencia_necessaria: 'Providência',
    retorno_em_analise: 'Em análise',
    aguardando_retorno: 'Aguardando',
};

const RESULTADO_BADGE: Record<string, string> = {
    cumprida: 'bg-success/10 text-success',
    cumprimento_parcial: 'bg-warning/10 text-warning',
    providencia_necessaria: 'bg-destructive/10 text-destructive',
    retorno_em_analise: 'bg-info/10 text-info',
    aguardando_retorno: 'bg-muted text-muted-foreground',
};

const PERIODO_OPCOES = [
    { value: '0', label: 'Qualquer período' },
    { value: '7', label: 'Últimos 7 dias' },
    { value: '30', label: 'Últimos 30 dias' },
    { value: '90', label: 'Últimos 90 dias' },
    { value: '365', label: 'Último ano' },
];

const STATUS_PILLS = [
    { id: '', label: 'Todas' },
    { id: 'enviada', label: 'Enviadas' },
    { id: 'entregue', label: 'Entregues' },
    { id: 'aberta', label: 'Abertas' },
    { id: 'com_erro', label: 'Com erro' },
];

const formatarDataCurta = (data: string | null): string => data ? new Date(data + 'T00:00:00').toLocaleDateString('pt-BR') : '—';


const selectClassName = 'h-8 rounded-md border border-input bg-card px-2 text-xs text-foreground outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

/**
 * Cabecalho clicavel com indicador de ordenacao. A seta so aparece cheia na
 * coluna ativa; nas demais fica o icone neutro, que e o que avisa "da para
 * ordenar por aqui" -- sem ele o usuario nao descobre que o cabecalho e um
 * botao.
 */
const CabecalhoOrdenavel: React.FC<{
    coluna: ColunaOrdenavel;
    ativo: ColunaOrdenavel;
    direcao: 'asc' | 'desc';
    aoClicar: (coluna: ColunaOrdenavel) => void;
    children: React.ReactNode;
}> = ({ coluna, ativo, direcao, aoClicar, children }) => {
    const ehAtiva = ativo === coluna;
    const Icone = !ehAtiva ? ChevronsUpDown : direcao === 'asc' ? ArrowUp : ArrowDown;

    return (
        <th className="px-3 py-2.5" aria-sort={ehAtiva ? (direcao === 'asc' ? 'ascending' : 'descending') : 'none'}>
            <button
                type="button"
                onClick={() => aoClicar(coluna)}
                className={cn(
                    'flex items-center gap-1 text-[11px] font-medium uppercase tracking-wide transition-colors hover:text-foreground',
                    ehAtiva ? 'text-primary' : 'text-muted-foreground'
                )}
            >
                {children}
                <Icone size={12} className={ehAtiva ? '' : 'opacity-40'} />
            </button>
        </th>
    );
};

const ControleNotificacoesExtrajudiciaisPage: React.FC = () => {
    const navigate = useNavigate();
    const [searchParams] = useSearchParams();
    const { empresaAtiva } = useEmpresaAuth();
    const { temHabilidade, loading: loadingPermissoes } = useHabilidade(empresaAtiva?.id || null);
    const podeVisualizar = temHabilidade('notificacoes_extrajudiciais.visualizar');
    const podeGerenciar = temHabilidade('notificacoes_extrajudiciais.gerenciar');
    // Editar as tags de UMA notificação é uma edição de dado do item, não uma
    // ação que "sai da empresa" — por isso usa `.editar` (mesma habilidade
    // que o backend exige em TagController::HABILIDADE_EDITAR_POR_TIPO),
    // não `.gerenciar` (reenviar/encerrar).
    const podeEditarTags = temHabilidade('notificacoes_extrajudiciais.editar');
    const getToken = () => localStorage.getItem('empresa_token');
    const authHeaders = useCallback((): Record<string, string> => ({
        Authorization: `Bearer ${getToken()}`,
        'X-Empresa-Id': empresaAtiva?.id?.toString() || '',
    }), [empresaAtiva?.id]);
    // Ajustes 09/26 (prioridade especial): catálogo de tags da empresa.
    const { tags: catalogoTags, criarTag: criarTagCatalogo, vincularTags } = useTags(empresaAtiva?.id || null);

    const [loading, setLoading] = useState(true);
    const [indisponivel, setIndisponivel] = useState(false);
    const [linhas, setLinhas] = useState<NotificacaoLinha[]>([]);
    const [total, setTotal] = useState(0);
    const [page, setPage] = useState(1);
    const perPage = 20;

    const [resumo, setResumo] = useState<Resumo | null>(null);
    const [usuarios, setUsuarios] = useState<{ id: number; name: string }[]>([]);
    const [menuAbertoId, setMenuAbertoId] = useState<number | null>(null);
    const menuRef = useRef<HTMLDivElement>(null);
    // Modal de edição de tags de UMA notificação (Ajustes 09/26, prioridade especial).
    const [tagsModal, setTagsModal] = useState<{ open: boolean; linha: NotificacaoLinha | null }>({ open: false, linha: null });
    const [tagsSelecionadasModal, setTagsSelecionadasModal] = useState<number[]>([]);
    const [salvandoTagsModal, setSalvandoTagsModal] = useState(false);

    const [busca, setBusca] = useState('');
    const [statusTecnico, setStatusTecnico] = useState(() => searchParams.get('status_tecnico') || '');
    const [tipo, setTipo] = useState('');
    // O filtro da UI e o `resultado` (derivado). O parametro cru
    // `status_cumprimento` continua aceito pelo backend e pela URL -- link
    // antigo nao pode passar a trazer a lista inteira.
    const [resultado, setResultado] = useState(() => searchParams.get('resultado') || '');
    const [statusCumprimento] = useState(() => searchParams.get('status_cumprimento') || '');
    const [prazoFiltro, setPrazoFiltro] = useState(() => searchParams.get('prazo') || '');
    // Os cards "Entregues" e "Abertas" do dashboard caem aqui. NAO e
    // `status_tecnico`: aquele e o estado ATUAL (o sync avanca entregue ->
    // aberta) e este e cumulativo -- "a entrega aconteceu", que e o que o
    // card conta. Com o filtro cru o card dizia 10 e a lista mostrava 6.
    const [entrega, setEntrega] = useState(() => searchParams.get('entrega') || '');
    // O card "Aguardando" do dashboard cai aqui. O nome do parametro diz o
    // recorte de proposito: NAO e `resultado=aguardando_retorno` (esse exige
    // tambem cumprimento pendente e nao olha o encerramento). Este e "ativa e
    // sem retorno", o que o contador do dashboard mostra.
    const [semRetorno, setSemRetorno] = useState(() => searchParams.get('sem_retorno') === '1');
    const [responsavelId, setResponsavelId] = useState(() => searchParams.get('responsavel_id') || '');
    const [periodo, setPeriodo] = useState('0');
    // Filtro por tag (Ajustes 09/26) — igual aos demais filtros desta tela,
    // vai pro SERVIDOR via `tag_ids[]` (nunca em JS sobre a página carregada).
    const [tagIds, setTagIds] = useState<number[]>([]);

    const [ordenar, setOrdenar] = useState<ColunaOrdenavel>('created_at');
    const [direcao, setDirecao] = useState<'asc' | 'desc'>('desc');
    const [selecionados, setSelecionados] = useState<number[]>([]);
    const [exportando, setExportando] = useState<'pdf' | 'xlsx' | 'lote' | null>(null);

    // Um lugar só monta os filtros: a listagem, o PDF e o XLSX precisam
    // enxergar exatamente o mesmo recorte, senão o relatório sai diferente da
    // tela que o gerou.
    const filtrosParams = useCallback((): URLSearchParams => {
        const params = new URLSearchParams();
        if (busca.trim()) params.set('busca', busca.trim());
        if (statusTecnico) params.set('status_tecnico', statusTecnico);
        if (tipo) params.set('tipo', tipo);
        if (resultado) params.set('resultado', resultado);
        if (statusCumprimento) params.set('status_cumprimento', statusCumprimento);
        if (prazoFiltro) params.set('prazo', prazoFiltro);
        if (entrega) params.set('entrega', entrega);
        if (semRetorno) params.set('sem_retorno', '1');
        if (responsavelId) params.set('responsavel_id', responsavelId);
        if (periodo !== '0') params.set('periodo', periodo);
        tagIds.forEach((id) => params.append('tag_ids[]', String(id)));
        params.set('ordenar', ordenar);
        params.set('direcao', direcao);
        return params;
    }, [busca, statusTecnico, tipo, resultado, statusCumprimento, prazoFiltro, entrega, semRetorno, responsavelId, periodo, tagIds, ordenar, direcao]);

    const carregarResumo = useCallback(async () => {
        if (!empresaAtiva?.id) return;
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/dashboard`, { headers: authHeaders() });
            if (res.ok) setResumo(await res.json());
        } catch {
            // silencioso -- os chips de resumo sao um complemento, nao bloqueiam a tela
        }
    }, [empresaAtiva?.id, authHeaders]);

    // Quem pode ser responsavel vem do endpoint DO MODULO, gateado por
    // `notificacoes_extrajudiciais.visualizar`. Antes vinha de
    // `GET empresa/usuarios`, que exige `usuarios.visualizar`: quem tinha
    // acesso ao Controle e nao ao modulo de usuarios via o filtro de
    // responsavel vazio, sem nenhum aviso de que faltava permissao.
    const carregarResponsaveis = useCallback(async () => {
        if (!empresaAtiva?.id) return;
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/responsaveis`, { headers: authHeaders() });
            if (res.ok) {
                const data = await res.json();
                setUsuarios((Array.isArray(data) ? data : []).map((u: any) => ({ id: u.user_id, name: u.nome })));
            }
        } catch {
            // silencioso
        }
    }, [empresaAtiva?.id, authHeaders]);

    const carregar = useCallback(async () => {
        if (!empresaAtiva?.id) return;
        setLoading(true);
        try {
            const params = filtrosParams();
            params.set('page', String(page));
            params.set('per_page', String(perPage));
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais?${params.toString()}`, { headers: authHeaders() });
            if (res.status === 403) {
                setIndisponivel(true);
                return;
            }
            if (res.ok) {
                const data = await res.json();
                setLinhas(data.notificacoes || []);
                setTotal(data.total || 0);
                setIndisponivel(false);
            } else {
                toast.error('Erro ao carregar notificações.');
            }
        } catch {
            toast.error('Erro de conexão ao carregar notificações.');
        } finally {
            setLoading(false);
        }
    }, [empresaAtiva?.id, filtrosParams, page, authHeaders]);

    useEffect(() => {
        if (loadingPermissoes) return;
        if (!podeVisualizar) { setLoading(false); return; }
        carregar();
    }, [carregar, loadingPermissoes, podeVisualizar]);
    useEffect(() => {
        if (loadingPermissoes || !podeVisualizar) return;
        carregarResumo(); carregarResponsaveis();
    }, [carregarResumo, carregarResponsaveis, loadingPermissoes, podeVisualizar]);
    // Trocar o filtro volta para a primeira pagina e LIMPA a selecao: manter
    // marcada uma linha que o novo recorte nem mostra e o caminho mais curto
    // para o usuario baixar um lote que ele nao ve.
    useEffect(() => {
        setPage(1);
        setSelecionados([]);
    }, [busca, statusTecnico, tipo, resultado, statusCumprimento, prazoFiltro, entrega, semRetorno, responsavelId, periodo, tagIds]);

    useEffect(() => {
        const fechar = (e: MouseEvent) => {
            if (menuRef.current && !menuRef.current.contains(e.target as Node)) setMenuAbertoId(null);
        };
        document.addEventListener('mousedown', fechar);
        return () => document.removeEventListener('mousedown', fechar);
    }, []);

    const limparFiltros = () => {
        setBusca(''); setStatusTecnico(''); setTipo(''); setResultado('');
        setPrazoFiltro(''); setEntrega(''); setSemRetorno(false); setResponsavelId(''); setPeriodo('0');
        setTagIds([]);
    };

    const filtrosAtivos = !!(busca || statusTecnico || tipo || resultado || prazoFiltro || entrega || semRetorno || responsavelId || periodo !== '0' || tagIds.length > 0);

    // Clicar no cabecalho: mesma coluna inverte a direcao, coluna nova comeca
    // pela direcao que faz sentido para ela (datas, da mais recente).
    const ordenarPor = (coluna: ColunaOrdenavel) => {
        if (ordenar === coluna) {
            setDirecao(d => (d === 'asc' ? 'desc' : 'asc'));
        } else {
            setOrdenar(coluna);
            setDirecao(DIRECAO_INICIAL[coluna]);
        }
        setPage(1);
    };

    const idsDaPagina = linhas.map(l => l.id);
    const paginaInteiraSelecionada = idsDaPagina.length > 0 && idsDaPagina.every(id => selecionados.includes(id));

    const alternarPagina = () => {
        setSelecionados(atuais => paginaInteiraSelecionada
            ? atuais.filter(id => !idsDaPagina.includes(id))
            : [...new Set([...atuais, ...idsDaPagina])]);
    };

    const alternarLinha = (id: number) => {
        setSelecionados(atuais => atuais.includes(id) ? atuais.filter(x => x !== id) : [...atuais, id]);
    };

    // O download nasce de um fetch autenticado (o token vai no header, entao
    // um <a href> simples receberia 401): vira blob e um clique sintetico.
    const salvarBlob = async (res: Response, nomeArquivo: string) => {
        const blob = await res.blob();
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = nomeArquivo;
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
    };

    const hojeArquivo = () => new Date().toISOString().slice(0, 10);

    const exportarPdf = async () => {
        setExportando('pdf');
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/exportar-pdf?${filtrosParams().toString()}`, { headers: authHeaders() });
            if (!res.ok) {
                toast.error('Não foi possível gerar o relatório em PDF.');
                return;
            }
            await salvarBlob(res, `notificacoes-extrajudiciais-${hojeArquivo()}.pdf`);
            toast.success('Relatório PDF gerado.');
        } catch {
            toast.error('Erro de conexão ao gerar o relatório.');
        } finally {
            setExportando(null);
        }
    };

    // XLSX no cliente (padrao do "Exportar Gestao" de ArquivosPage), a partir
    // do MESMO endpoint do PDF em `formato=json`: as colunas vem prontas do
    // backend, entao a planilha e o PDF nunca divergem.
    const exportarXlsx = async () => {
        setExportando('xlsx');
        try {
            const params = filtrosParams();
            params.set('formato', 'json');
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/exportar-pdf?${params.toString()}`, { headers: authHeaders() });
            if (!res.ok) {
                toast.error('Não foi possível gerar a planilha.');
                return;
            }
            const dados = await res.json();
            if (!dados.linhas?.length) {
                toast.error('Nenhuma notificação para exportar.');
                return;
            }
            const planilha = XLSX.utils.json_to_sheet(dados.linhas, { header: dados.colunas });
            const pasta = XLSX.utils.book_new();
            XLSX.utils.book_append_sheet(pasta, planilha, 'Notificacoes');
            XLSX.writeFile(pasta, `notificacoes-extrajudiciais-${hojeArquivo()}.xlsx`);
            toast.success(dados.truncado
                ? `Planilha exportada com as ${dados.limite} primeiras de ${dados.total} notificações.`
                : 'Planilha exportada.');
        } catch {
            toast.error('Erro de conexão ao gerar a planilha.');
        } finally {
            setExportando(null);
        }
    };

    const baixarLote = async () => {
        if (selecionados.length === 0) {
            toast.error('Selecione ao menos uma notificação.');
            return;
        }
        if (selecionados.length > DOWNLOAD_LOTE_LIMITE) {
            toast.error(`Selecione no máximo ${DOWNLOAD_LOTE_LIMITE} notificações por download.`);
            return;
        }
        setExportando('lote');
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/download-lote`, {
                method: 'POST',
                headers: { ...authHeaders(), 'Content-Type': 'application/json' },
                body: JSON.stringify({ ids: selecionados }),
            });
            if (!res.ok) {
                const erro = await res.json().catch(() => ({}));
                toast.error(erro.message || 'Não foi possível preparar o download.');
                return;
            }
            await salvarBlob(res, `notificacoes-${hojeArquivo()}.zip`);
            toast.success(`${selecionados.length} notificaç${selecionados.length === 1 ? 'ão baixada' : 'ões baixadas'}.`);
        } catch {
            toast.error('Erro de conexão ao baixar o lote.');
        } finally {
            setExportando(null);
        }
    };

    const reenviar = async (id: number) => {
        setMenuAbertoId(null);
        if (!confirm('Reenviar esta notificação para o mesmo destinatário via GreenSign?')) return;
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/${id}/reenviar`, {
                method: 'POST', headers: { ...authHeaders(), 'Content-Type': 'application/json' }, body: JSON.stringify({}),
            });
            const data = await res.json();
            toast[res.ok ? 'success' : 'error'](data.mensagem || data.message || (res.ok ? 'Reenviada.' : 'Erro ao reenviar.'));
            carregar();
        } catch {
            toast.error('Erro de conexão.');
        }
    };

    const encerrar = async (id: number) => {
        setMenuAbertoId(null);
        if (!confirm('Encerrar esta notificação? Retorno, cumprimento e reenvio não poderão mais ser alterados.')) return;
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/${id}/encerrar`, {
                method: 'POST', headers: { ...authHeaders(), 'Content-Type': 'application/json' }, body: JSON.stringify({}),
            });
            const data = await res.json();
            toast[res.ok ? 'success' : 'error'](data.message || (res.ok ? 'Encerrada.' : 'Erro ao encerrar.'));
            carregar();
        } catch {
            toast.error('Erro de conexão.');
        }
    };

    const excluir = async (id: number, referencia: string) => {
        setMenuAbertoId(null);
        if (!confirm(`Excluir definitivamente a notificação ${referencia}? Essa ação não pode ser desfeita.`)) return;
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/${id}`, {
                method: 'DELETE', headers: authHeaders(),
            });
            if (res.ok) {
                toast.success('Notificação excluída.');
                carregar();
            } else {
                const data = await res.json().catch(() => ({}));
                toast.error(data.message || 'Erro ao excluir.');
            }
        } catch {
            toast.error('Erro de conexão.');
        }
    };

    const abrirModalTags = (linha: NotificacaoLinha) => {
        setTagsSelecionadasModal((linha.tags || []).map(t => t.id));
        setTagsModal({ open: true, linha });
    };

    // `vincularTags` SUBSTITUI o conjunto inteiro de tags do item — por isso
    // manda a seleção completa do modal, não só o que mudou.
    const handleSalvarTagsModal = async () => {
        if (!tagsModal.linha) return;
        setSalvandoTagsModal(true);
        try {
            const resultado = await vincularTags('notificacao_extrajudicial', tagsModal.linha.id, tagsSelecionadasModal);
            if (resultado.tags) {
                toast.success('Tags atualizadas!');
                setLinhas(prev => prev.map(l => l.id === tagsModal.linha!.id ? { ...l, tags: resultado.tags! } : l));
                setTagsModal({ open: false, linha: null });
            } else {
                toast.error(resultado.mensagemErro || 'Erro ao salvar tags');
            }
        } finally {
            setSalvandoTagsModal(false);
        }
    };

    const totalPaginas = Math.max(1, Math.ceil(total / perPage));
    const numerosPagina = Array.from({ length: totalPaginas }, (_, i) => i + 1).slice(Math.max(0, page - 3), Math.max(0, page - 3) + 5);

    if (loadingPermissoes) {
        return (
            <div className="flex items-center justify-center py-24">
                <Loader2 className="animate-spin text-muted-foreground" size={28} />
            </div>
        );
    }

    if (!podeVisualizar) {
        return (
            <div className="space-y-6">
                <PageHeader title="Controle de Notificações" description="Consulte e acompanhe a situação de cada notificação." />
                <Card className="shadow-none">
                    <div className="flex flex-col items-center gap-3 py-16 text-center">
                        <Filter size={40} className="text-muted-foreground/40" />
                        <p className="text-sm font-semibold text-foreground">Você não tem permissão para acessar esta página.</p>
                    </div>
                </Card>
            </div>
        );
    }

    if (indisponivel) {
        return (
            <div className="space-y-6">
                <PageHeader title="Controle de Notificações" description="Consulte e acompanhe a situação de cada notificação." />
                <Card className="shadow-none">
                    <div className="flex flex-col items-center gap-3 py-16 text-center">
                        <Filter size={40} className="text-muted-foreground/40" />
                        <p className="text-sm font-semibold text-foreground">Módulo GreenSign não disponível no seu plano</p>
                    </div>
                </Card>
            </div>
        );
    }

    const alternarPrazo = (valor: string) => setPrazoFiltro(atual => (atual === valor ? '' : valor));

    // Os números do topo são também atalhos de filtro (mesmo padrão do painel
    // de certidões): clicar de novo desfaz.
    const indicadores = resumo ? ([
        { chave: 'aguardando', rotulo: 'Aguardando retorno', valor: resumo.aguardando_retorno, cor: 'text-foreground', ativo: semRetorno, aoClicar: () => setSemRetorno(v => !v), dica: 'Notificações ativas sem retorno do destinatário' },
        { chave: 'vencendo', rotulo: `Vencem em ${resumo.limiar_vencendo_em_dias} dias`, valor: resumo.vencendo_em_breve_total, cor: 'text-warning', ativo: prazoFiltro === 'vencendo_em_breve', aoClicar: () => alternarPrazo('vencendo_em_breve'), dica: 'Prazos que vencem na janela configurada pela empresa' },
        { chave: 'esgotado', rotulo: 'Prazo esgotado', valor: resumo.prazos.esgotado, cor: 'text-destructive', ativo: prazoFiltro === 'esgotado', aoClicar: () => alternarPrazo('esgotado'), dica: 'Prazo encerrado sem a notificação ter sido concluída' },
    ] as const) : [];

    return (
        <div className="space-y-5">
            <PageHeader
                title="Controle de Notificações"
                description="Consulte e acompanhe a situação de cada notificação."
                actions={
                    <>
                        <Button variant="ghost" size="sm" onClick={() => navigate('/notificacoes-extrajudiciais')} className="text-muted-foreground">
                            <LayoutDashboard size={15} /> Painel
                        </Button>
                        <Button variant="outline" size="sm" onClick={exportarXlsx} disabled={exportando !== null}>
                            {exportando === 'xlsx' ? <Loader2 size={15} className="animate-spin" /> : <FileSpreadsheet size={15} />}
                            Exportar XLSX
                        </Button>
                        <Button size="sm" onClick={exportarPdf} disabled={exportando !== null}>
                            {exportando === 'pdf' ? <Loader2 size={15} className="animate-spin" /> : <FileDown size={15} />}
                            Relatório PDF
                        </Button>
                    </>
                }
            />

            {/* Visões por status técnico + busca na mesma faixa */}
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border">
                <nav className="-mb-px flex gap-5 overflow-x-auto" aria-label="Status do envio">
                    {STATUS_PILLS.map(p => (
                        <button
                            key={p.id}
                            type="button"
                            onClick={() => setStatusTecnico(p.id)}
                            aria-current={statusTecnico === p.id ? 'page' : undefined}
                            className={cn(
                                'shrink-0 border-b-2 px-0.5 pb-2.5 pt-1 text-sm font-medium transition-colors',
                                statusTecnico === p.id ? 'border-primary text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground'
                            )}
                        >
                            {p.label}
                        </button>
                    ))}
                </nav>
                <div className="mb-2 flex w-full max-w-sm items-center gap-2 rounded-md border border-border bg-card px-2.5">
                    <Search className="size-3.5 shrink-0 text-muted-foreground" />
                    <input
                        type="text"
                        placeholder="Referência, destinatário, assunto ou documento"
                        value={busca}
                        onChange={e => setBusca(e.target.value)}
                        className="h-8 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                    />
                </div>
            </div>

            {resumo && (
                <div className="grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-border bg-border sm:grid-cols-4">
                    <div className="bg-card px-4 py-3">
                        <span className="block text-2xl font-semibold tabular-nums tracking-tight text-foreground">{resumo.total}</span>
                        <span className="mt-0.5 block text-xs text-muted-foreground">{resumo.total === 1 ? 'Notificação' : 'Notificações'}</span>
                    </div>
                    {indicadores.map(i => (
                        <button
                            key={i.chave}
                            type="button"
                            onClick={i.aoClicar}
                            aria-pressed={i.ativo}
                            title={i.dica}
                            className={cn(
                                'bg-card px-4 py-3 text-left transition-colors hover:bg-muted/50',
                                i.ativo && 'bg-primary/5 shadow-[inset_0_-2px_0_var(--primary)]'
                            )}
                        >
                            <span className={cn('block text-2xl font-semibold tabular-nums tracking-tight', i.valor > 0 ? i.cor : 'text-muted-foreground/50')}>{i.valor}</span>
                            <span className="mt-0.5 block text-xs text-muted-foreground">{i.rotulo}</span>
                        </button>
                    ))}
                </div>
            )}

            <div className="flex flex-wrap items-center gap-2">
                <Filter size={14} className="text-muted-foreground" aria-hidden />
                <select className={selectClassName} value={tipo} onChange={e => setTipo(e.target.value)} aria-label="Tipo de notificação">
                    <option value="">Todos os tipos</option>
                    {(resumo?.tipos_disponiveis || []).map(t => <option key={t} value={t}>{t}</option>)}
                </select>
                <select className={selectClassName} value={prazoFiltro} onChange={e => setPrazoFiltro(e.target.value)} aria-label="Situação de prazo">
                    <option value="">Qualquer prazo</option>
                    <option value="dentro_do_prazo">Dentro do prazo</option>
                    {/* A janela e a configurada pela empresa (a mesma do sino
                        e do dashboard), por isso o rotulo diz o numero. */}
                    <option value="vencendo_em_breve">Vencendo em {resumo?.limiar_vencendo_em_dias ?? 5} dias</option>
                    <option value="vencendo_hoje">Vence hoje</option>
                    <option value="esgotado">Esgotado</option>
                    <option value="sem_prazo">Sem prazo definido</option>
                </select>
                {/* Cumulativo, ao contrario das abas de status tecnico: "foi
                    entregue" continua valendo depois que o destinatario abre. */}
                <select className={selectClassName} value={entrega} onChange={e => setEntrega(e.target.value)} aria-label="Entrega">
                    <option value="">Qualquer entrega</option>
                    <option value="entregue">Entregues</option>
                    <option value="aberta">Abertas</option>
                </select>
                <select className={selectClassName} value={resultado} onChange={e => setResultado(e.target.value)} aria-label="Resultado">
                    <option value="">Qualquer resultado</option>
                    <option value="cumprida">Cumprida</option>
                    <option value="cumprimento_parcial">Cumprimento parcial</option>
                    <option value="providencia_necessaria">Providência necessária</option>
                    <option value="retorno_em_analise">Retorno em análise</option>
                    <option value="aguardando_retorno">Aguardando retorno</option>
                </select>
                <select className={selectClassName} value={responsavelId} onChange={e => setResponsavelId(e.target.value)} aria-label="Responsável">
                    <option value="">Qualquer responsável</option>
                    {usuarios.map(u => <option key={u.id} value={u.id}>{u.name}</option>)}
                </select>
                <select className={selectClassName} value={periodo} onChange={e => setPeriodo(e.target.value)} aria-label="Período">
                    {PERIODO_OPCOES.map(o => <option key={o.value} value={o.value}>{o.label}</option>)}
                </select>
                <TagsMultiSelect
                    tags={catalogoTags}
                    selectedIds={tagIds}
                    onChange={setTagIds}
                    allowCreate={false}
                    placeholder="Tags"
                    className="w-40"
                />
                {filtrosAtivos && (
                    <button type="button" onClick={limparFiltros} className="ml-1 inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline">
                        <X size={12} /> Limpar filtros
                    </button>
                )}
            </div>

            <Card className="gap-0 overflow-hidden py-0 shadow-none">
                <div className="flex min-h-11 flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-2">
                    {selecionados.length > 0 ? (
                        <>
                            <span className={cn('text-sm font-medium', selecionados.length > DOWNLOAD_LOTE_LIMITE ? 'text-destructive' : 'text-foreground')}>
                                {selecionados.length} selecionada{selecionados.length !== 1 ? 's' : ''}
                                {selecionados.length > DOWNLOAD_LOTE_LIMITE ? ` · máximo ${DOWNLOAD_LOTE_LIMITE} por download` : ''}
                            </span>
                            <div className="flex items-center gap-2">
                                <button type="button" onClick={() => setSelecionados([])} className="text-xs font-medium text-muted-foreground hover:text-foreground">
                                    Limpar seleção
                                </button>
                                <Button size="sm" variant="outline" onClick={baixarLote} disabled={exportando !== null}>
                                    {exportando === 'lote' ? <Loader2 size={14} className="animate-spin" /> : <Download size={14} />}
                                    Baixar PDFs
                                </Button>
                            </div>
                        </>
                    ) : (
                        <span className="text-sm text-muted-foreground">
                            <strong className="font-semibold text-foreground">{total}</strong> {total === 1 ? 'notificação' : 'notificações'}
                            {filtrosAtivos ? ' com os filtros aplicados' : ''}
                        </span>
                    )}
                </div>
                {loading ? (
                    <div className="flex items-center justify-center py-16">
                        <Loader2 className="animate-spin text-muted-foreground" size={28} />
                    </div>
                ) : linhas.length === 0 ? (
                    <div className="flex flex-col items-center gap-2 py-16 text-center">
                        <Send className="text-muted-foreground/30" size={32} />
                        <p className="text-sm font-medium text-muted-foreground">Nenhuma notificação encontrada</p>
                        <p className="text-xs text-muted-foreground">Ajuste os filtros ou envie uma notificação a partir de um documento.</p>
                    </div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b border-border bg-muted/40 text-left text-[11px] font-medium uppercase tracking-wide text-muted-foreground">
                                    <th className="w-10 py-2.5 pl-4 pr-2">
                                        <input
                                            type="checkbox"
                                            className="size-3.5 cursor-pointer accent-primary align-middle"
                                            checked={paginaInteiraSelecionada}
                                            onChange={alternarPagina}
                                            aria-label="Selecionar página"
                                            title="Selecionar página"
                                        />
                                    </th>
                                    <CabecalhoOrdenavel coluna="destinatario_nome" ativo={ordenar} direcao={direcao} aoClicar={ordenarPor}>Destinatário</CabecalhoOrdenavel>
                                    <CabecalhoOrdenavel coluna="created_at" ativo={ordenar} direcao={direcao} aoClicar={ordenarPor}>Envio</CabecalhoOrdenavel>
                                    <CabecalhoOrdenavel coluna="data_limite" ativo={ordenar} direcao={direcao} aoClicar={ordenarPor}>Prazo</CabecalhoOrdenavel>
                                    <th className="px-3 py-2.5 font-medium">Resultado</th>
                                    <th className="px-3 py-2.5 font-medium">Tags</th>
                                    <th className="px-3 py-2.5"><span className="sr-only">Ações</span></th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border">
                                {linhas.map((l) => {
                                    const prazo = prazoBadge(l.data_limite, {
                                        encerrada: l.encerrada,
                                        limiarEmDias: resumo?.limiar_vencendo_em_dias,
                                        rotuloEncerrada: 'Encerrada',
                                        rotuloSemPrazo: 'Não iniciada',
                                    });
                                    const abrir = () => navigate(`/notificacoes-extrajudiciais/${l.id}`);
                                    const entregaTexto = l.visualizado_em
                                        ? `Aberta em ${formatarDataCurta(l.visualizado_em.slice(0, 10))}`
                                        : l.entregue_em
                                            ? `Entregue em ${formatarDataCurta(l.entregue_em.slice(0, 10))}`
                                            : STATUS_TECNICO_LABEL[l.status_tecnico] || l.status_tecnico;
                                    return (
                                        <tr
                                            key={l.id}
                                            onClick={abrir}
                                            className={cn('group cursor-pointer align-top transition-colors hover:bg-muted/40', selecionados.includes(l.id) && 'bg-primary/5')}
                                        >
                                            <td className="py-3 pl-4 pr-2" onClick={e => e.stopPropagation()}>
                                                <input
                                                    type="checkbox"
                                                    className="mt-0.5 size-3.5 cursor-pointer accent-primary"
                                                    checked={selecionados.includes(l.id)}
                                                    onChange={() => alternarLinha(l.id)}
                                                    aria-label={`Selecionar ${l.referencia}`}
                                                />
                                            </td>
                                            <td className="max-w-[320px] px-3 py-3">
                                                <p className="truncate font-medium text-foreground group-hover:text-primary" title={l.destinatario_nome}>{l.destinatario_nome}</p>
                                                <p className="mt-0.5 truncate text-xs text-muted-foreground" title={l.documento_titulo || ''}>
                                                    <span className="font-mono">{l.referencia}</span>
                                                    {l.documento_titulo ? ` · ${l.documento_titulo}` : ''}
                                                </p>
                                            </td>
                                            <td className="whitespace-nowrap px-3 py-3">
                                                <p className="tabular-nums text-foreground">{formatarDataCurta(l.enviado_em.slice(0, 10))}</p>
                                                <p className="mt-0.5 flex items-center gap-1.5 text-xs text-muted-foreground">
                                                    <span className={cn('size-1.5 rounded-full', STATUS_TECNICO_PONTO[l.status_tecnico] || 'bg-muted-foreground')} />
                                                    {l.status_tecnico === 'com_erro' || l.status_tecnico === 'reenviada'
                                                        ? STATUS_TECNICO_LABEL[l.status_tecnico]
                                                        : entregaTexto}
                                                </p>
                                            </td>
                                            <td className="whitespace-nowrap px-3 py-3">
                                                <Badge variant="outline" className={cn('border-transparent text-[11px] font-semibold', prazo.classe)}>{prazo.texto}</Badge>
                                                {l.data_limite && (
                                                    <p className="mt-1 text-xs tabular-nums text-muted-foreground">Limite {formatarDataCurta(l.data_limite)}</p>
                                                )}
                                            </td>
                                            <td className="whitespace-nowrap px-3 py-3">
                                                <Badge variant="outline" className={cn('border-transparent text-[11px] font-semibold', RESULTADO_BADGE[l.resultado] || 'bg-muted text-muted-foreground')}>
                                                    {RESULTADO_LABEL[l.resultado] || l.resultado}
                                                </Badge>
                                                <p className="mt-1 text-xs text-muted-foreground">
                                                    {l.status_retorno === 'recebido' ? 'Retorno recebido' : 'Sem retorno'}
                                                    {/* null nao vira texto: sem prazo ou sem retorno a pergunta nao cabe. */}
                                                    {l.retorno_no_prazo !== null && (
                                                        <span className={cn('font-medium', l.retorno_no_prazo ? 'text-success' : 'text-destructive')}>
                                                            {l.retorno_no_prazo ? ' · no prazo' : ' · fora do prazo'}
                                                        </span>
                                                    )}
                                                </p>
                                            </td>
                                            <td className="max-w-[180px] px-3 py-3" onClick={e => e.stopPropagation()}>
                                                <div className="flex flex-wrap items-center gap-1">
                                                    {(l.tags || []).map(tag => (
                                                        <TagChip key={tag.id} nome={tag.nome} cor={tag.cor} size="sm" />
                                                    ))}
                                                    {podeEditarTags && (
                                                        <button
                                                            type="button"
                                                            onClick={() => abrirModalTags(l)}
                                                            className="rounded p-1 text-muted-foreground/60 hover:bg-muted hover:text-foreground"
                                                            title="Editar tags"
                                                            aria-label="Editar tags"
                                                        >
                                                            <TagIcon size={13} />
                                                        </button>
                                                    )}
                                                </div>
                                            </td>
                                            <td className="px-3 py-2.5" onClick={e => e.stopPropagation()}>
                                                <div className="flex items-center justify-end gap-0.5">
                                                    {/* Reenviar/encerrar exigem .gerenciar -- sem ela o menu nao teria
                                                        nenhuma acao util, entao o botao de "mais acoes" nem aparece. */}
                                                    {podeGerenciar && (
                                                        <div className="relative">
                                                            <Button variant="ghost" size="icon" className="size-8 text-muted-foreground" aria-label="Mais ações" onClick={() => setMenuAbertoId(menuAbertoId === l.id ? null : l.id)}>
                                                                <MoreVertical size={15} />
                                                            </Button>
                                                            {menuAbertoId === l.id && (
                                                                <div ref={menuRef} className="absolute right-0 top-9 z-20 w-44 rounded-lg border border-border bg-card py-1 shadow-lg">
                                                                    {!l.encerrada && (
                                                                        <>
                                                                            <button type="button" onClick={() => reenviar(l.id)} className="flex w-full items-center gap-2 px-3 py-2 text-left text-xs text-foreground hover:bg-muted">
                                                                                <RotateCcw size={13} /> Reenviar
                                                                            </button>
                                                                            <button type="button" onClick={() => encerrar(l.id)} className="flex w-full items-center gap-2 px-3 py-2 text-left text-xs text-destructive hover:bg-destructive/5">
                                                                                <Lock size={13} /> Encerrar
                                                                            </button>
                                                                        </>
                                                                    )}
                                                                    <button type="button" onClick={() => excluir(l.id, l.referencia)} className="flex w-full items-center gap-2 px-3 py-2 text-left text-xs text-destructive hover:bg-destructive/5">
                                                                        <Trash2 size={13} /> Excluir
                                                                    </button>
                                                                </div>
                                                            )}
                                                        </div>
                                                    )}
                                                    <button type="button" onClick={abrir} aria-label="Ver detalhes" className="flex size-8 items-center justify-center rounded-md text-muted-foreground/60 hover:text-primary">
                                                        <ChevronRight size={16} className="transition-transform group-hover:translate-x-0.5" />
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
                {!loading && linhas.length > 0 && totalPaginas > 1 && (
                    <div className="flex items-center justify-between border-t border-border px-4 py-3 text-xs text-muted-foreground">
                        <span>{(page - 1) * perPage + 1}–{Math.min(page * perPage, total)} de {total}</span>
                        <div className="flex items-center gap-1">
                            <Button variant="outline" size="icon" className="size-8" disabled={page <= 1} onClick={() => setPage(p => Math.max(1, p - 1))} aria-label="Página anterior">
                                <ChevronLeft size={14} />
                            </Button>
                            {numerosPagina.map(n => (
                                <Button key={n} variant={n === page ? 'default' : 'ghost'} size="icon" className="size-8" onClick={() => setPage(n)}>
                                    {n}
                                </Button>
                            ))}
                            <Button variant="outline" size="icon" className="size-8" disabled={page >= totalPaginas} onClick={() => setPage(p => Math.min(totalPaginas, p + 1))} aria-label="Próxima página">
                                <ChevronRight size={14} />
                            </Button>
                        </div>
                    </div>
                )}
            </Card>


            {/* Modal de edição de tags (Ajustes 09/26, prioridade especial) */}
            <Dialog open={tagsModal.open} onOpenChange={(open) => !open && setTagsModal({ open: false, linha: null })}>
                <DialogContent className="ds">
                    {tagsModal.linha && (
                        <>
                            <DialogHeader>
                                <div className="flex items-center gap-3">
                                    <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
                                        <TagIcon size={20} />
                                    </div>
                                    <div>
                                        <DialogTitle>Tags da Notificação</DialogTitle>
                                        <DialogDescription>{tagsModal.linha.referencia} · {tagsModal.linha.destinatario_nome}</DialogDescription>
                                    </div>
                                </div>
                            </DialogHeader>
                            <TagsMultiSelect
                                tags={catalogoTags}
                                selectedIds={tagsSelecionadasModal}
                                onChange={setTagsSelecionadasModal}
                                onCreateTag={async (nome, cor) => (await criarTagCatalogo(nome, cor)).tag}
                                placeholder="Nenhuma tag selecionada"
                            />
                            <DialogFooter>
                                <Button type="button" variant="outline" onClick={() => setTagsModal({ open: false, linha: null })} disabled={salvandoTagsModal}>
                                    Cancelar
                                </Button>
                                <Button type="button" onClick={handleSalvarTagsModal} disabled={salvandoTagsModal}>
                                    {salvandoTagsModal ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                                    Salvar
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </DialogContent>
            </Dialog>
        </div>
    );
};

export default ControleNotificacoesExtrajudiciaisPage;
