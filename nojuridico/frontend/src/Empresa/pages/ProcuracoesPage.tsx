import React, { useState, useEffect, useCallback } from 'react';
import { FileText, Plus, Search, Trash2, Edit, Loader2, CheckCircle, XCircle, X, AlertTriangle, Calendar, User, Building2, Filter, Clock, Download, Square, CheckSquare, Tag as TagIcon, Save } from 'lucide-react';
import { Card, CardContent } from '../../components/ui/card';
import { MetricCard } from '../../components/ui/metric-card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogDescription } from '../../components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../components/ui/table';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';
import { toast } from 'sonner';
import { useHabilidade } from '../hooks/useHabilidade';
import { useTags } from '../hooks/useTags';
import TagChip from '../components/TagChip';
import TagsMultiSelect from '../components/TagsMultiSelect';

interface Parte {
    id: number;
    tipo: 'pf' | 'pj';
    nome_fantasia: string | null;
    razao_social: string | null;
    documento: string | null;
}

interface Procuracao {
    id: number;
    empresa_id: number;
    parte_outorgante_id: number;
    parte_outorgado_id: number;
    outorgante: Parte;
    outorgado: Parte;
    anexo: string | null;
    poderes_outorgados: string | null;
    data_emissao: string | null;
    data_validade: string | null;
    risco: 'baixo' | 'medio' | 'alto';
    ativo: boolean;
    em_uso: boolean;
    codigo_controle: string | null;
    created_at: string;
    // Ajustes 09/26 (prioridade especial): tags da procuração, já vêm prontas na listagem.
    tags?: { id: number; nome: string; cor: string }[];
}

interface ProcuracoesPageProps {
    onNavigate?: (view: string, params?: Record<string, unknown>) => void;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const RISCO_BADGE: Record<string, string> = {
    baixo: 'border-emerald-200 bg-emerald-50 text-emerald-700',
    medio: 'border-amber-200 bg-amber-50 text-amber-700',
    alto: 'border-red-200 bg-red-50 text-red-700',
};

const ProcuracoesPage: React.FC<ProcuracoesPageProps> = ({ onNavigate }) => {
    const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
    const { temHabilidade } = useHabilidade(empresaAtiva?.id || null);
    const podeEditar = temHabilidade('procuracoes.editar');
    // Ajustes 09/26 (prioridade especial): catálogo de tags da empresa.
    const { tags: catalogoTags, criarTag: criarTagCatalogo, vincularTags } = useTags(empresaAtiva?.id || null);

    const [procuracoes, setProcuracoes] = useState<Procuracao[]>([]);
    const [loading, setLoading] = useState(true);
    const [searchTerm, setSearchTerm] = useState('');
    const [filtroRisco, setFiltroRisco] = useState<'todos' | 'baixo' | 'medio' | 'alto'>('todos');
    const [deletando, setDeletando] = useState(false);

    // Filtros de data
    const [filtroDataEmissaoInicio, setFiltroDataEmissaoInicio] = useState('');
    const [filtroDataEmissaoFim, setFiltroDataEmissaoFim] = useState('');
    const [filtroDataValidadeInicio, setFiltroDataValidadeInicio] = useState('');
    const [filtroDataValidadeFim, setFiltroDataValidadeFim] = useState('');
    // Filtro por tag (Ajustes 09/26) — ao contrário dos filtros acima (que
    // recortam a página já carregada, em JS), este vai pro SERVIDOR via
    // `tag_ids[]`: uma tag pode estar em qualquer página, filtrar em JS só
    // acertaria as procurações que calharam de estar na página atual.
    const [filtroTagIds, setFiltroTagIds] = useState<number[]>([]);
    const [showFilters, setShowFilters] = useState(false);

    // Modal de exclusão
    const [deleteModal, setDeleteModal] = useState<{ open: boolean; procuracao: Procuracao | null }>({ open: false, procuracao: null });

    // Modal de edição de tags de UMA procuração
    const [tagsModal, setTagsModal] = useState<{ open: boolean; procuracao: Procuracao | null }>({ open: false, procuracao: null });
    const [tagsSelecionadasModal, setTagsSelecionadasModal] = useState<number[]>([]);
    const [salvandoTagsModal, setSalvandoTagsModal] = useState(false);

    // Paginação
    const [currentPage, setCurrentPage] = useState(1);
    const [lastPage, setLastPage] = useState(1);
    const [total, setTotal] = useState(0);

    // Seleção para download em lote
    const [modoSelecao, setModoSelecao] = useState(false);
    const [selecionadas, setSelecionadas] = useState<number[]>([]);
    const [baixandoLote, setBaixandoLote] = useState(false);
    const [baixandoPdf, setBaixandoPdf] = useState(false);

    const getToken = () => localStorage.getItem('empresa_token');

    const carregarProcuracoes = useCallback(async (page = 1) => {
        setLoading(true);
        try {
            const empresaAtivaAtual = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const params = new URLSearchParams();
            params.set('empresa_id', empresaAtivaAtual.id);
            params.set('page', String(page));
            filtroTagIds.forEach((id) => params.append('tag_ids[]', String(id)));
            const response = await fetch(`${API_URL}/empresa/procuracoes?${params.toString()}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setProcuracoes(data.data || []);
                setCurrentPage(data.current_page || 1);
                setLastPage(data.last_page || 1);
                setTotal(data.total || 0);
            } else {
                const errorData = await response.json();
                toast.error(errorData.message || 'Erro ao carregar procurações');
            }
        } catch (error) {
            console.error('Erro ao carregar procurações:', error);
            toast.error('Erro de conexão');
        } finally {
            setLoading(false);
        }
    }, [filtroTagIds]);

    // Carrega na montagem e sempre que o filtro de tag mudar — volta pra
    // página 1 nesse caso (mesmo padrão dos demais filtros avançados do app).
    useEffect(() => {
        carregarProcuracoes(1);
    }, [carregarProcuracoes]);

    const handleNovaProcuracao = () => {
        if (onNavigate) {
            onNavigate('procuracao_form', { procuracaoId: null });
        }
    };

    const handleEditarProcuracao = (procuracaoId: number) => {
        if (onNavigate) {
            onNavigate('procuracao_form', { procuracaoId });
        }
    };

    const handleDeleteClick = (procuracao: Procuracao) => {
        setDeleteModal({ open: true, procuracao });
    };

    const handleDeleteConfirm = async () => {
        if (!deleteModal.procuracao) return;

        setDeletando(true);
        try {
            const response = await fetch(`${API_URL}/empresa/procuracoes/${deleteModal.procuracao.id}`, {
                method: 'DELETE',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            const data = await response.json();

            if (response.ok) {
                carregarProcuracoes();
                toast.success('Procuração excluída com sucesso!');
            } else {
                toast.error(data.message || 'Erro ao excluir procuração');
            }
        } catch (error) {
            console.error('Erro ao excluir procuração:', error);
            toast.error('Erro de conexão');
        } finally {
            setDeletando(false);
            setDeleteModal({ open: false, procuracao: null });
        }
    };

    const handleAbrirTagsModal = (procuracao: Procuracao) => {
        setTagsSelecionadasModal((procuracao.tags || []).map(t => t.id));
        setTagsModal({ open: true, procuracao });
    };

    // Ajustes 09/26 (prioridade especial): salva o conjunto de tags da
    // procuração. `vincularTags` SUBSTITUI o conjunto inteiro — por isso
    // manda a seleção completa do modal, não só o que mudou.
    const handleSalvarTagsModal = async () => {
        if (!tagsModal.procuracao) return;

        setSalvandoTagsModal(true);
        try {
            const resultado = await vincularTags('procuracao', tagsModal.procuracao.id, tagsSelecionadasModal);
            if (resultado.tags) {
                toast.success('Tags atualizadas!');
                setProcuracoes(prev => prev.map(p => p.id === tagsModal.procuracao!.id ? { ...p, tags: resultado.tags! } : p));
                setTagsModal({ open: false, procuracao: null });
            } else {
                toast.error(resultado.mensagemErro || 'Erro ao salvar tags');
            }
        } finally {
            setSalvandoTagsModal(false);
        }
    };

    const formatDate = (date: string | null) => {
        if (!date) return '-';
        // Adiciona T00:00:00 para evitar problema de timezone (UTC vs local)
        const dateStr = date.includes('T') ? date : date + 'T00:00:00';
        return new Date(dateStr).toLocaleDateString('pt-BR');
    };

    const isVencida = (dataValidade: string | null) => {
        if (!dataValidade) return false;
        return new Date(dataValidade) < new Date();
    };

    const isProximaVencimento = (dataValidade: string | null) => {
        if (!dataValidade) return false;
        const data = new Date(dataValidade);
        const hoje = new Date();
        const em5Dias = new Date();
        em5Dias.setDate(hoje.getDate() + 5);
        return data >= hoje && data <= em5Dias;
    };

    const isUrgente = (proc: Procuracao) => {
        return proc.em_uso && isVencida(proc.data_validade);
    };

    const getParteNome = (parte: Parte) => {
        return parte.nome_fantasia || parte.razao_social || '-';
    };

    const limparFiltros = () => {
        setFiltroDataEmissaoInicio('');
        setFiltroDataEmissaoFim('');
        setFiltroDataValidadeInicio('');
        setFiltroDataValidadeFim('');
        setFiltroRisco('todos');
        setSearchTerm('');
        setFiltroTagIds([]);
    };

    const isInDateRange = (date: string | null, inicio: string, fim: string) => {
        if (!date) return !inicio && !fim;
        const d = new Date(date);
        if (inicio && d < new Date(inicio)) return false;
        if (fim && d > new Date(fim)) return false;
        return true;
    };

    // Download individual
    const handleDownloadAnexo = async (procuracao: Procuracao) => {
        if (!procuracao.anexo) {
            toast.error('Esta procuração não possui anexo');
            return;
        }
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/procuracoes/${procuracao.id}/download`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'X-Empresa-Id': empresaAtiva?.id
                }
            });
            if (!response.ok) throw new Error('Erro ao baixar');
            const blob = await response.blob();
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `procuracao_${procuracao.id}.pdf`;
            document.body.appendChild(a);
            a.click();
            a.remove();
            window.URL.revokeObjectURL(url);
        } catch (err) {
            toast.error('Erro ao baixar anexo');
        }
    };

    // Download em lote
    const handleDownloadLote = async () => {
        if (selecionadas.length === 0) {
            toast.error('Selecione ao menos uma procuração');
            return;
        }
        const comAnexo = procuracoesFiltradas.filter(p => selecionadas.includes(p.id) && p.anexo);
        if (comAnexo.length === 0) {
            toast.error('Nenhuma procuração selecionada possui anexo');
            return;
        }
        setBaixandoLote(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/procuracoes/download-lote`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': empresaAtiva?.id
                },
                body: JSON.stringify({ ids: comAnexo.map(p => p.id) })
            });
            if (!response.ok) {
                const err = await response.json();
                throw new Error(err.message || 'Erro ao baixar');
            }
            const blob = await response.blob();
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `procuracoes_${new Date().toISOString().split('T')[0]}.zip`;
            document.body.appendChild(a);
            a.click();
            a.remove();
            window.URL.revokeObjectURL(url);
            toast.success(`${comAnexo.length} arquivo(s) baixado(s) com sucesso!`);
            setModoSelecao(false);
            setSelecionadas([]);
        } catch (err: any) {
            toast.error(err.message || 'Erro ao baixar arquivos');
        } finally {
            setBaixandoLote(false);
        }
    };

    // Toggle seleção
    const toggleSelecao = (id: number) => {
        setSelecionadas(prev => prev.includes(id) ? prev.filter(x => x !== id) : [...prev, id]);
    };

    // Selecionar/Desmarcar todas
    const toggleTodas = () => {
        const comAnexo = procuracoesFiltradas.filter(p => p.anexo).map(p => p.id);
        if (selecionadas.length === comAnexo.length) {
            setSelecionadas([]);
        } else {
            setSelecionadas(comAnexo);
        }
    };

    const procuracoesFiltradas = procuracoes.filter(p => {
        const matchSearch =
            getParteNome(p.outorgante).toLowerCase().includes(searchTerm.toLowerCase()) ||
            getParteNome(p.outorgado).toLowerCase().includes(searchTerm.toLowerCase()) ||
            (p.poderes_outorgados?.toLowerCase().includes(searchTerm.toLowerCase()) || false) ||
            (p.codigo_controle?.toLowerCase().includes(searchTerm.toLowerCase()) || false);

        const matchRisco = filtroRisco === 'todos' || p.risco === filtroRisco;

        const matchEmissao = isInDateRange(p.data_emissao, filtroDataEmissaoInicio, filtroDataEmissaoFim);
        const matchValidade = isInDateRange(p.data_validade, filtroDataValidadeInicio, filtroDataValidadeFim);

        return matchSearch && matchRisco && matchEmissao && matchValidade;
    });

    // Contadores
    const totalProcuracoes = procuracoesFiltradas.length;
    const totalVencidas = procuracoesFiltradas.filter(p => isVencida(p.data_validade)).length;
    const totalProximasVencimento = procuracoesFiltradas.filter(p => isProximaVencimento(p.data_validade)).length;
    const totalAltoRisco = procuracoesFiltradas.filter(p => p.risco === 'alto').length;
    const totalAtivas = procuracoesFiltradas.filter(p => p.ativo).length;
    const totalInativas = procuracoesFiltradas.filter(p => !p.ativo).length;
    const totalUrgentes = procuracoesFiltradas.filter(p => isUrgente(p)).length;
    const totalEmUso = procuracoesFiltradas.filter(p => p.em_uso).length;

    // Download relatório PDF
    const handleDownloadPdf = async () => {
        setBaixandoPdf(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/procuracoes-relatorio-pdf?empresa_id=${empresaAtiva.id}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                }
            });
            if (!response.ok) throw new Error('Erro ao gerar relatório');
            const blob = await response.blob();
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `relatorio_procuracoes_${new Date().toISOString().split('T')[0]}.pdf`;
            document.body.appendChild(a);
            a.click();
            a.remove();
            window.URL.revokeObjectURL(url);
            toast.success('Relatório PDF gerado com sucesso!');
        } catch (err) {
            toast.error('Erro ao gerar relatório PDF');
        } finally {
            setBaixandoPdf(false);
        }
    };

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Modal de Exclusão */}
            <Dialog open={deleteModal.open} onOpenChange={(open) => { if (!open) setDeleteModal({ open: false, procuracao: null }); }}>
                <DialogContent className="ds">
                    {deleteModal.procuracao && (
                        <>
                            <DialogHeader>
                                <div className="flex items-center gap-3">
                                    <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-red-50 text-red-600">
                                        <Trash2 size={20} />
                                    </div>
                                    <div>
                                        <DialogTitle>Excluir Procuração</DialogTitle>
                                        <DialogDescription>Esta ação não pode ser desfeita</DialogDescription>
                                    </div>
                                </div>
                            </DialogHeader>

                            <div className="rounded-lg bg-muted p-4 text-sm">
                                <p className="mb-1"><strong>Outorgante:</strong> {getParteNome(deleteModal.procuracao.outorgante)}</p>
                                <p><strong>Outorgado:</strong> {getParteNome(deleteModal.procuracao.outorgado)}</p>
                            </div>

                            <p className="text-sm text-muted-foreground">Tem certeza que deseja excluir esta procuração?</p>

                            <DialogFooter>
                                <Button type="button" variant="outline" onClick={() => setDeleteModal({ open: false, procuracao: null })} disabled={deletando}>
                                    Cancelar
                                </Button>
                                <Button type="button" onClick={handleDeleteConfirm} disabled={deletando} className="bg-red-600 text-white hover:bg-red-700">
                                    {deletando && <Loader2 size={16} className="animate-spin" />}
                                    Excluir
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </DialogContent>
            </Dialog>

            {/* Modal de edição de tags (Ajustes 09/26, prioridade especial) */}
            <Dialog open={tagsModal.open} onOpenChange={(open) => !open && setTagsModal({ open: false, procuracao: null })}>
                <DialogContent className="ds">
                    {tagsModal.procuracao && (
                        <>
                            <DialogHeader>
                                <div className="flex items-center gap-3">
                                    <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
                                        <TagIcon size={20} />
                                    </div>
                                    <div>
                                        <DialogTitle>Tags da Procuração</DialogTitle>
                                        <DialogDescription>Organize e filtre procurações por tag</DialogDescription>
                                    </div>
                                </div>
                            </DialogHeader>
                            <div className="space-y-2">
                                <Label>Tags</Label>
                                <TagsMultiSelect
                                    tags={catalogoTags}
                                    selectedIds={tagsSelecionadasModal}
                                    onChange={setTagsSelecionadasModal}
                                    onCreateTag={async (nome, cor) => (await criarTagCatalogo(nome, cor)).tag}
                                    placeholder="Nenhuma tag selecionada"
                                />
                            </div>
                            <DialogFooter>
                                <Button type="button" variant="outline" onClick={() => setTagsModal({ open: false, procuracao: null })} disabled={salvandoTagsModal}>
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

            {/* Header */}
            <PageHeader
                title="Procurações"
                description="Gerencie procurações entre partes"
                actions={
                    !modoSelecao ? (
                        <>
                            <Button variant="outline" size="sm" onClick={handleDownloadPdf} disabled={baixandoPdf}>
                                {baixandoPdf ? <Loader2 size={16} className="animate-spin" /> : <FileText size={16} />}
                                Relatório PDF
                            </Button>
                            <Button variant="outline" size="sm" onClick={() => { setModoSelecao(true); setSelecionadas([]); }}>
                                <Download size={16} />
                                Baixar em Lote
                            </Button>
                            <Button size="sm" onClick={handleNovaProcuracao}>
                                <Plus size={16} />
                                Nova Procuração
                            </Button>
                        </>
                    ) : (
                        <>
                            <Button variant="outline" size="sm" onClick={toggleTodas}>
                                {selecionadas.length === procuracoesFiltradas.filter(p => p.anexo).length ? <CheckSquare size={16} /> : <Square size={16} />}
                                {selecionadas.length} selecionada(s)
                            </Button>
                            <Button size="sm" onClick={handleDownloadLote} disabled={selecionadas.length === 0 || baixandoLote} className="bg-emerald-600 text-white hover:bg-emerald-700">
                                {baixandoLote ? <Loader2 size={16} className="animate-spin" /> : <Download size={16} />}
                                Baixar Selecionadas
                            </Button>
                            <Button variant="outline" size="sm" onClick={() => { setModoSelecao(false); setSelecionadas([]); }}>
                                <X size={16} />
                                Cancelar
                            </Button>
                        </>
                    )
                }
            />

            {/* Cards de Resumo */}
            <section className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                <MetricCard icon={FileText} label="Total" value={totalProcuracoes} detail="Procurações" />
                <MetricCard icon={CheckCircle} label="Ativas" value={totalAtivas} detail="Em vigor" tone="border-success/30 bg-success/10 text-success" />
                <MetricCard icon={XCircle} label="Inativas" value={totalInativas} detail="Fora de vigor" tone="border-border bg-muted text-muted-foreground" />
                <MetricCard icon={XCircle} label="Vencidas" value={totalVencidas} detail="Prazo expirado" tone="border-destructive/30 bg-destructive/10 text-destructive" />
                <MetricCard icon={Clock} label="Expirando" value={totalProximasVencimento} detail="Próximos 5 dias" tone="border-warning/30 bg-warning/10 text-warning" />
                <MetricCard icon={AlertTriangle} label="Alto Risco" value={totalAltoRisco} detail="Requer atenção" tone="border-primary/30 bg-primary/5 text-primary" />
            </section>

            {/* Search and Filters */}
            <div className="space-y-3">
                <div className="flex flex-wrap gap-2">
                    <div className="relative min-w-[250px] flex-1">
                        <Search className="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                        <Input
                            type="text"
                            placeholder="Buscar por outorgante, outorgado, poderes ou código..."
                            value={searchTerm}
                            onChange={e => setSearchTerm(e.target.value)}
                            className="h-10 pl-9"
                        />
                    </div>
                    <Button variant={showFilters ? 'default' : 'outline'} onClick={() => setShowFilters(!showFilters)}>
                        <Filter size={16} />
                        Filtros
                    </Button>
                    <div className="flex gap-1.5">
                        {([
                            ['todos', 'Todos'],
                            ['baixo', 'Baixo'],
                            ['medio', 'Médio'],
                            ['alto', 'Alto'],
                        ] as const).map(([r, label]) => (
                            <Badge
                                key={r}
                                variant="outline"
                                onClick={() => setFiltroRisco(r)}
                                className={cn(
                                    'cursor-pointer px-3 py-1.5 text-xs font-semibold',
                                    filtroRisco === r && (r === 'todos'
                                        ? 'border-transparent bg-primary text-primary-foreground'
                                        : cn('border-transparent', RISCO_BADGE[r].replace('50', '100')))
                                )}
                            >
                                {label}
                            </Badge>
                        ))}
                    </div>
                </div>

                {/* Filtros expandidos */}
                {showFilters && (
                    <Card className="shadow-none">
                        <CardContent className="space-y-4 p-4">
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <div className="space-y-2">
                                    <Label className="flex items-center gap-2">
                                        <Calendar size={14} />
                                        Data de Emissão
                                    </Label>
                                    <div className="flex items-center gap-2">
                                        <Input type="date" value={filtroDataEmissaoInicio} onChange={e => setFiltroDataEmissaoInicio(e.target.value)} className="h-9" />
                                        <span className="text-sm text-muted-foreground">até</span>
                                        <Input type="date" value={filtroDataEmissaoFim} onChange={e => setFiltroDataEmissaoFim(e.target.value)} className="h-9" />
                                    </div>
                                </div>
                                <div className="space-y-2">
                                    <Label className="flex items-center gap-2">
                                        <Calendar size={14} />
                                        Data de Validade
                                    </Label>
                                    <div className="flex items-center gap-2">
                                        <Input type="date" value={filtroDataValidadeInicio} onChange={e => setFiltroDataValidadeInicio(e.target.value)} className="h-9" />
                                        <span className="text-sm text-muted-foreground">até</span>
                                        <Input type="date" value={filtroDataValidadeFim} onChange={e => setFiltroDataValidadeFim(e.target.value)} className="h-9" />
                                    </div>
                                </div>
                                <div className="space-y-2 md:col-span-2">
                                    <Label className="flex items-center gap-2">
                                        <TagIcon size={14} />
                                        Tags
                                    </Label>
                                    <TagsMultiSelect
                                        tags={catalogoTags}
                                        selectedIds={filtroTagIds}
                                        onChange={setFiltroTagIds}
                                        allowCreate={false}
                                        placeholder="Todas as tags"
                                    />
                                </div>
                            </div>
                            <div className="flex justify-end">
                                <Button variant="link" onClick={limparFiltros} className="h-auto p-0 text-primary">
                                    Limpar filtros
                                </Button>
                            </div>
                        </CardContent>
                    </Card>
                )}
            </div>

            {/* Lista de Procurações */}
            <Card className="shadow-none">
                {procuracoesFiltradas.length === 0 ? (
                    <CardContent className="p-12 text-center">
                        <FileText className="mx-auto mb-4 size-12 text-muted-foreground/40" />
                        <p className="font-medium text-muted-foreground">Nenhuma procuração encontrada</p>
                        <p className="mt-1 text-sm text-muted-foreground">Adicione uma nova procuração para começar</p>
                    </CardContent>
                ) : (
                    <>
                        <div className="overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        {modoSelecao && (
                                            <TableHead className="w-10">
                                                <button onClick={toggleTodas} className="rounded p-1 hover:bg-muted">
                                                    {selecionadas.length === procuracoesFiltradas.filter(p => p.anexo).length && selecionadas.length > 0 ? (
                                                        <CheckSquare size={16} className="text-primary" />
                                                    ) : (
                                                        <Square size={16} className="text-muted-foreground" />
                                                    )}
                                                </button>
                                            </TableHead>
                                        )}
                                        <TableHead>Código</TableHead>
                                        <TableHead>Outorgante</TableHead>
                                        <TableHead>Outorgado</TableHead>
                                        <TableHead>Emissão</TableHead>
                                        <TableHead>Validade</TableHead>
                                        <TableHead>Risco</TableHead>
                                        <TableHead>Em Uso</TableHead>
                                        <TableHead>Status</TableHead>
                                        <TableHead>Tags</TableHead>
                                        <TableHead className="text-right">Ações</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {procuracoesFiltradas.map(proc => (
                                        <TableRow key={proc.id} className={cn(isUrgente(proc) && 'bg-red-50/50', modoSelecao && selecionadas.includes(proc.id) && 'bg-primary/5')}>
                                            {modoSelecao && (
                                                <TableCell>
                                                    {proc.anexo ? (
                                                        <button onClick={() => toggleSelecao(proc.id)} className="rounded p-1 hover:bg-muted">
                                                            {selecionadas.includes(proc.id) ? (
                                                                <CheckSquare size={16} className="text-primary" />
                                                            ) : (
                                                                <Square size={16} className="text-muted-foreground" />
                                                            )}
                                                        </button>
                                                    ) : (
                                                        <span className="text-muted-foreground/40" title="Sem anexo">
                                                            <Square size={16} />
                                                        </span>
                                                    )}
                                                </TableCell>
                                            )}
                                            <TableCell>
                                                <div className="flex items-center gap-2">
                                                    <span className="font-mono text-xs font-semibold text-muted-foreground">{proc.codigo_controle || '-'}</span>
                                                    {isUrgente(proc) && (
                                                        <Badge variant="destructive" className="text-[9px]">URGENTE</Badge>
                                                    )}
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                <div className="flex items-center gap-2">
                                                    {proc.outorgante.tipo === 'pf' ? (
                                                        <User size={14} className="text-muted-foreground" />
                                                    ) : (
                                                        <Building2 size={14} className="text-muted-foreground" />
                                                    )}
                                                    <span className="text-sm font-medium">{getParteNome(proc.outorgante)}</span>
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                <div className="flex items-center gap-2">
                                                    {proc.outorgado.tipo === 'pf' ? (
                                                        <User size={14} className="text-muted-foreground" />
                                                    ) : (
                                                        <Building2 size={14} className="text-muted-foreground" />
                                                    )}
                                                    <span className="text-sm font-medium">{getParteNome(proc.outorgado)}</span>
                                                </div>
                                            </TableCell>
                                            <TableCell className="text-sm text-muted-foreground">{formatDate(proc.data_emissao)}</TableCell>
                                            <TableCell>
                                                <div className="flex items-center gap-2">
                                                    <span className={cn(
                                                        'text-sm',
                                                        isVencida(proc.data_validade) ? 'font-semibold text-red-600' : isProximaVencimento(proc.data_validade) ? 'font-semibold text-amber-600' : 'text-muted-foreground'
                                                    )}>
                                                        {formatDate(proc.data_validade)}
                                                    </span>
                                                    {isVencida(proc.data_validade) && <Badge variant="outline" className="border-red-200 bg-red-50 text-[10px] text-red-700">VENCIDA</Badge>}
                                                    {isProximaVencimento(proc.data_validade) && <AlertTriangle size={13} className="text-amber-500" />}
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                <Badge variant="outline" className={cn('text-[10px] capitalize', RISCO_BADGE[proc.risco])}>{proc.risco}</Badge>
                                            </TableCell>
                                            <TableCell>
                                                <Badge variant="outline" className={proc.em_uso ? 'border-blue-200 bg-blue-50 text-[10px] text-blue-700' : 'text-[10px] text-muted-foreground'}>
                                                    {proc.em_uso ? 'Sim' : 'Não'}
                                                </Badge>
                                            </TableCell>
                                            <TableCell>
                                                <Badge variant="outline" className={proc.ativo ? 'border-emerald-200 bg-emerald-50 text-[10px] text-emerald-700' : 'text-[10px] text-muted-foreground'}>
                                                    {proc.ativo ? 'Ativa' : 'Inativa'}
                                                </Badge>
                                            </TableCell>
                                            <TableCell>
                                                <div className="flex max-w-[180px] flex-wrap items-center gap-1">
                                                    {(proc.tags || []).map(tag => (
                                                        <TagChip key={tag.id} nome={tag.nome} cor={tag.cor} size="sm" />
                                                    ))}
                                                    {podeEditar && (
                                                        <button
                                                            onClick={() => handleAbrirTagsModal(proc)}
                                                            className="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                                                            title="Editar tags"
                                                        >
                                                            <TagIcon size={13} />
                                                        </button>
                                                    )}
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                <div className="flex items-center justify-end gap-1">
                                                    <Button variant="ghost" size="icon" className="size-8" onClick={() => handleEditarProcuracao(proc.id)} title="Editar procuração">
                                                        <Edit size={16} />
                                                    </Button>
                                                    <Button variant="ghost" size="icon" className="size-8 text-red-500 hover:bg-red-50 hover:text-red-600" onClick={() => handleDeleteClick(proc)} title="Excluir procuração">
                                                        <Trash2 size={16} />
                                                    </Button>
                                                </div>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>

                        {/* Paginação */}
                        {lastPage > 1 && (
                            <div className="flex items-center justify-between border-t border-border p-4">
                                <p className="text-sm text-muted-foreground">
                                    Página {currentPage} de {lastPage} ({total} procurações)
                                </p>
                                <div className="flex items-center gap-2">
                                    <Button variant="outline" size="sm" onClick={() => carregarProcuracoes(currentPage - 1)} disabled={currentPage === 1}>
                                        Anterior
                                    </Button>
                                    <div className="flex items-center gap-1">
                                        {Array.from({ length: Math.min(5, lastPage) }, (_, i) => {
                                            let pageNum;
                                            if (lastPage <= 5) {
                                                pageNum = i + 1;
                                            } else if (currentPage <= 3) {
                                                pageNum = i + 1;
                                            } else if (currentPage >= lastPage - 2) {
                                                pageNum = lastPage - 4 + i;
                                            } else {
                                                pageNum = currentPage - 2 + i;
                                            }
                                            return (
                                                <Button
                                                    key={pageNum}
                                                    variant={currentPage === pageNum ? 'default' : 'outline'}
                                                    size="icon"
                                                    className="size-9"
                                                    onClick={() => carregarProcuracoes(pageNum)}
                                                >
                                                    {pageNum}
                                                </Button>
                                            );
                                        })}
                                    </div>
                                    <Button variant="outline" size="sm" onClick={() => carregarProcuracoes(currentPage + 1)} disabled={currentPage === lastPage}>
                                        Próxima
                                    </Button>
                                </div>
                            </div>
                        )}
                    </>
                )}
            </Card>
        </div>
    );
};

export default ProcuracoesPage;
