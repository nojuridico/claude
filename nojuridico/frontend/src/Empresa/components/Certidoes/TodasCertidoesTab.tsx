import React, { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { toast } from 'sonner';
import {
    AlertTriangle, Building2, Calendar, CheckSquare, ChevronDown, Download, Edit,
    Eye as EyeIcon, FileCheck, Filter, Loader2, Plus, Search, Square, Trash2, User, X,
} from 'lucide-react';

import { Card, CardContent } from '../../../components/ui/card';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Skeleton } from '../../../components/ui/skeleton';
import { cn } from '../../../lib/utils';
import { VisualizadorCertidao } from './VisualizadorCertidao';
import { formatarDocumento, resultadoParaExibicao, type Esfera, type Resultado, type Titular, type TitularOpcaoFiltro } from './types';
import { abreviarTipoCertidao } from './types';

interface Apontamento { id: number; nome: string; descricao_apontamento: string | null; }

interface Certidao {
    id: number;
    empresa_id: number;
    nome: string;
    categoria: string | null;
    orgao_emissor: string | null;
    parte_id: number | null;
    titular: Titular | null;
    data_emissao: string | null;
    data_vencimento: string | null;
    vencimento_estimado?: boolean;
    resultado?: Resultado;
    /** C1 — tipo do catálogo; a esfera decide se "resultado" faz sentido (cadastral não tem). */
    tipo?: { id: number; nome: string; esfera: Esfera } | null;
    anexo: string | null;
    possui_apontamentos_pendencias: boolean;
    ativa: boolean;
    apontamentos: Apontamento[];
    apontamentos_count?: number;
}

interface TodasCertidoesTabProps {
    onNovaCertidao: (titularInicial?: Titular | null) => void;
    onEditarCertidao: (certidaoId: number) => void;
    onAbrirLote: () => void;
    getToken: () => string | null;
    apiUrl: string;
    /** Dentro de uma pasta: a lista fica presa a esta empresa (ou às sem
     * titular) e o filtro de titular some — a pasta já é o filtro. */
    parteFixa?: number | 'sem_titular' | null;
}

const API_URL_DEFAULT = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

/**
 * T1 — aba "Todas as certidões": a lista plana de sempre (busca, filtros,
 * seleção em lote), agora sem a navegação por pastas (o Painel e o Dossiê
 * cobrem esse caso melhor). Link de "Sem titular" pendências no Painel abre
 * aqui já filtrado (`?titular=sem_titular`).
 */
export const TodasCertidoesTab: React.FC<TodasCertidoesTabProps> = ({ onNovaCertidao, onEditarCertidao, onAbrirLote, getToken, apiUrl = API_URL_DEFAULT, parteFixa = null }) => {
    const [searchParams, setSearchParams] = useSearchParams();

    const [certidoes, setCertidoes] = useState<Certidao[]>([]);
    const [loading, setLoading] = useState(true);
    const [primeiraCarga, setPrimeiraCarga] = useState(true);
    const [searchTerm, setSearchTerm] = useState('');
    const [buscaAplicada, setBuscaAplicada] = useState('');
    const [filtroCategoria, setFiltroCategoria] = useState('');
    const [filtroStatus, setFiltroStatus] = useState<'todos' | 'ativas' | 'inativas'>('todos');
    const [filtroParteId, setFiltroParteId] = useState<number | 'sem_titular' | ''>(() => {
        if (parteFixa != null) return parteFixa;
        const t = searchParams.get('titular');
        if (t === 'sem_titular') return 'sem_titular';
        const n = Number(t);
        return t && Number.isFinite(n) && n > 0 ? n : '';
    });
    const [filtroComApontamentos, setFiltroComApontamentos] = useState(false);
    const [filtroVencimentoInicio, setFiltroVencimentoInicio] = useState('');
    const [filtroVencimentoFim, setFiltroVencimentoFim] = useState('');
    const [showFilters, setShowFilters] = useState(false);

    const [tipos, setTipos] = useState<{ id: number; nome: string }[]>([]);
    const [tiposDropdownOpen, setTiposDropdownOpen] = useState(false);
    const [tipoBusca, setTipoBusca] = useState('');

    const [titulares, setTitulares] = useState<TitularOpcaoFiltro[]>([]);
    const [semTitularTotal, setSemTitularTotal] = useState(0);
    const [titularDropdownOpen, setTitularDropdownOpen] = useState(false);
    const [titularBusca, setTitularBusca] = useState('');

    const [visualizando, setVisualizando] = useState<{ open: boolean; certidaoId: number | null; nome: string }>({ open: false, certidaoId: null, nome: '' });

    const [deleteModal, setDeleteModal] = useState<{ open: boolean; certidao: Certidao | null }>({ open: false, certidao: null });
    const [deleteLoteModal, setDeleteLoteModal] = useState(false);
    const [deletando, setDeletando] = useState(false);

    const [modoSelecao, setModoSelecao] = useState(false);
    const [selecionadas, setSelecionadas] = useState<number[]>([]);
    const [baixandoLote, setBaixandoLote] = useState(false);
    const [baixandoPdf, setBaixandoPdf] = useState(false);

    const [currentPage, setCurrentPage] = useState(1);
    const [lastPage, setLastPage] = useState(1);
    const [total, setTotal] = useState(0);

    useEffect(() => { carregarTipos(); carregarTitulares(); }, []);

    useEffect(() => {
        const t = setTimeout(() => setBuscaAplicada(searchTerm.trim()), 350);
        return () => clearTimeout(t);
    }, [searchTerm]);

    // Sincroniza com `?titular=` na URL (link vindo do Painel).
    useEffect(() => {
        if (parteFixa != null) return;
        const t = searchParams.get('titular');
        if (t === null) return;
        if (t === 'sem_titular') setFiltroParteId('sem_titular');
        else {
            const n = Number(t);
            if (Number.isFinite(n) && n > 0) setFiltroParteId(n);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => {
        carregarCertidoes(1);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [buscaAplicada, filtroParteId, filtroCategoria, filtroStatus, filtroComApontamentos, filtroVencimentoInicio, filtroVencimentoFim]);

    const empresaAtiva = () => {
        try { return JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}'); } catch { return {}; }
    };

    const filtrosQuery = () => {
        const p = new URLSearchParams();
        if (buscaAplicada) p.set('search', buscaAplicada);
        if (filtroParteId) p.set('parte_id', String(filtroParteId));
        if (filtroCategoria) p.set('categoria', filtroCategoria);
        if (filtroStatus === 'ativas') p.set('ativa', '1');
        if (filtroStatus === 'inativas') p.set('ativa', '0');
        if (filtroComApontamentos) p.set('com_apontamentos', '1');
        if (filtroVencimentoInicio) p.set('vencimento_inicio', filtroVencimentoInicio);
        if (filtroVencimentoFim) p.set('vencimento_fim', filtroVencimentoFim);
        return p;
    };

    const carregarTitulares = async () => {
        try {
            const ea = empresaAtiva();
            const resp = await fetch(`${apiUrl}/empresa/certidoes/titulares?empresa_id=${ea.id}`, {
                headers: { Authorization: `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            if (resp.ok) {
                const data = await resp.json();
                setTitulares(data.titulares || []);
                setSemTitularTotal(data.sem_titular || 0);
            }
        } catch { /* silencioso — filtro por titular fica indisponível */ }
    };

    const carregarTipos = async () => {
        try {
            const ea = empresaAtiva();
            const resp = await fetch(`${apiUrl}/empresa/certidoes/tipos?empresa_id=${ea.id}`, {
                headers: { Authorization: `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            if (resp.ok) {
                const data = await resp.json();
                setTipos(Array.isArray(data) ? data : (data.data || []));
            }
        } catch { /* silencioso — filtro por tipo fica indisponível */ }
    };

    const carregarCertidoes = async (page = 1) => {
        setLoading(true);
        try {
            const ea = empresaAtiva();
            const params = filtrosQuery();
            params.set('empresa_id', String(ea.id ?? ''));
            params.set('page', String(page));
            const resp = await fetch(`${apiUrl}/empresa/certidoes?${params.toString()}`, {
                headers: { Authorization: `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            if (resp.ok) {
                const data = await resp.json();
                setCertidoes(data.data || []);
                setCurrentPage(data.current_page || 1);
                setLastPage(data.last_page || 1);
                setTotal(data.total || 0);
            } else {
                const err = await resp.json().catch(() => ({}));
                toast.error(err.message || 'Erro ao carregar certidões');
            }
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setLoading(false);
            setPrimeiraCarga(false);
        }
    };

    const titularSelecionadoFiltro: Titular | null = typeof filtroParteId === 'number' ? (titulares.find(t => t.id === filtroParteId) ?? null) : null;

    const formatDate = (date: string | null) => {
        if (!date) return '-';
        const d = new Date(date);
        d.setDate(d.getDate() + 1);
        return d.toLocaleDateString('pt-BR');
    };

    const isVencida = (dataVencimento: string | null) => {
        if (!dataVencimento) return false;
        const venc = new Date(dataVencimento);
        venc.setDate(venc.getDate() + 1);
        venc.setHours(23, 59, 59, 999);
        return venc < new Date();
    };

    const isProximaVencimento = (dataVencimento: string | null) => {
        if (!dataVencimento) return false;
        const data = new Date(dataVencimento);
        data.setDate(data.getDate() + 1);
        const hoje = new Date();
        hoje.setHours(0, 0, 0, 0);
        const em5Dias = new Date();
        em5Dias.setDate(hoje.getDate() + 5);
        return data >= hoje && data <= em5Dias;
    };

    const limparFiltros = () => {
        setFiltroVencimentoInicio('');
        setFiltroVencimentoFim('');
        setFiltroCategoria('');
        setFiltroStatus('todos');
        setFiltroParteId(parteFixa ?? '');
        setFiltroComApontamentos(false);
        setSearchTerm('');
        const next = new URLSearchParams(searchParams);
        next.delete('titular');
        setSearchParams(next, { replace: true });
    };

    const handleDeleteConfirm = async () => {
        if (!deleteModal.certidao) return;
        setDeletando(true);
        try {
            const resp = await fetch(`${apiUrl}/empresa/certidoes/${deleteModal.certidao.id}`, {
                method: 'DELETE',
                headers: { Authorization: `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            const data = await resp.json();
            if (resp.ok) {
                carregarCertidoes(currentPage);
                carregarTitulares();
                toast.success('Certidão excluída com sucesso!');
            } else {
                toast.error(data.message || 'Erro ao excluir certidão');
            }
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setDeletando(false);
            setDeleteModal({ open: false, certidao: null });
        }
    };

    const handleDeleteLoteConfirm = async () => {
        if (selecionadas.length === 0) return;
        setDeletando(true);
        try {
            const ea = empresaAtiva();
            const resp = await fetch(`${apiUrl}/empresa/certidoes/excluir-em-massa`, {
                method: 'POST',
                headers: { Authorization: `Bearer ${getToken()}`, 'Content-Type': 'application/json', 'X-Empresa-Id': String(ea?.id || '') },
                body: JSON.stringify({ ids: selecionadas }),
            });
            const data = await resp.json();
            if (resp.ok) {
                setSelecionadas([]);
                setModoSelecao(false);
                carregarCertidoes(currentPage);
                carregarTitulares();
                toast.success(data.message || 'Certidões excluídas com sucesso!');
            } else {
                toast.error(data.message || 'Erro ao excluir certidões');
            }
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setDeletando(false);
            setDeleteLoteModal(false);
        }
    };

    const handleDownloadLote = async () => {
        const comAnexo = certidoes.filter(c => selecionadas.includes(c.id) && c.anexo);
        if (comAnexo.length === 0) {
            toast.error('Nenhuma certidão selecionada possui anexo');
            return;
        }
        setBaixandoLote(true);
        try {
            const ea = empresaAtiva();
            const resp = await fetch(`${apiUrl}/empresa/certidoes/download-lote`, {
                method: 'POST',
                headers: { Authorization: `Bearer ${getToken()}`, 'Content-Type': 'application/json', 'X-Empresa-Id': String(ea?.id || '') },
                body: JSON.stringify({ ids: comAnexo.map(c => c.id) }),
            });
            if (!resp.ok) throw new Error((await resp.json()).message || 'Erro ao baixar');
            const blob = await resp.blob();
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `certidoes_${new Date().toISOString().split('T')[0]}.zip`;
            document.body.appendChild(a);
            a.click();
            a.remove();
            window.URL.revokeObjectURL(url);
            toast.success(`${comAnexo.length} ${comAnexo.length === 1 ? 'arquivo baixado' : 'arquivos baixados'} com sucesso!`);
            setModoSelecao(false);
            setSelecionadas([]);
        } catch (err: any) {
            toast.error(err.message || 'Erro ao baixar arquivos');
        } finally {
            setBaixandoLote(false);
        }
    };

    const handleDownloadPdf = async () => {
        setBaixandoPdf(true);
        try {
            const ea = empresaAtiva();
            const params = filtrosQuery();
            params.set('empresa_id', String(ea.id ?? ''));
            const resp = await fetch(`${apiUrl}/empresa/certidoes-relatorio-pdf?${params.toString()}`, {
                headers: { Authorization: `Bearer ${getToken()}` },
            });
            if (!resp.ok) throw new Error();
            const blob = await resp.blob();
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `relatorio_certidoes_${new Date().toISOString().split('T')[0]}.pdf`;
            document.body.appendChild(a);
            a.click();
            a.remove();
            window.URL.revokeObjectURL(url);
            toast.success('Relatório PDF gerado com sucesso!');
        } catch {
            toast.error('Erro ao gerar relatório PDF');
        } finally {
            setBaixandoPdf(false);
        }
    };

    const toggleSelecao = (id: number) => setSelecionadas(prev => (prev.includes(id) ? prev.filter(i => i !== id) : [...prev, id]));
    const toggleTodas = () => {
        const ids = certidoes.map(c => c.id);
        const todas = ids.length > 0 && ids.every(id => selecionadas.includes(id));
        setSelecionadas(todas ? [] : ids);
    };

    if (loading && primeiraCarga) {
        return (
            <div className="space-y-3">
                <Skeleton className="h-11 w-full" />
                <Skeleton className="h-80 w-full" />
            </div>
        );
    }

    return (
        <div className="space-y-4">
            <Dialog open={deleteModal.open} onOpenChange={(open) => !open && setDeleteModal({ open: false, certidao: null })}>
                <DialogContent className="ds">
                    <DialogHeader><DialogTitle>Excluir Certidão</DialogTitle></DialogHeader>
                    {deleteModal.certidao && (
                        <div className="space-y-4">
                            <div className="rounded-lg bg-muted p-4">
                                <p className="text-sm font-semibold">{deleteModal.certidao.nome}</p>
                                {deleteModal.certidao.orgao_emissor && <p className="mt-1 text-sm text-muted-foreground">{deleteModal.certidao.orgao_emissor}</p>}
                            </div>
                            <p className="text-sm text-muted-foreground">Tem certeza que deseja excluir esta certidão e todos os seus apontamentos? Esta ação não pode ser desfeita.</p>
                        </div>
                    )}
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleteModal({ open: false, certidao: null })} disabled={deletando}>Cancelar</Button>
                        <Button variant="destructive" onClick={handleDeleteConfirm} disabled={deletando}>
                            {deletando && <Loader2 size={16} className="animate-spin" />} Excluir
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={deleteLoteModal} onOpenChange={(open) => !open && !deletando && setDeleteLoteModal(false)}>
                <DialogContent className="ds">
                    <DialogHeader><DialogTitle>Excluir Certidões</DialogTitle></DialogHeader>
                    <div className="space-y-4">
                        <div className="rounded-lg border border-destructive/30 bg-destructive/10 p-4">
                            <p className="text-sm font-semibold text-destructive">
                                {selecionadas.length} {selecionadas.length === 1 ? 'certidão selecionada' : 'certidões selecionadas'}
                            </p>
                            <p className="mt-1 text-xs text-destructive/80">Os anexos e apontamentos vinculados também serão removidos.</p>
                        </div>
                        <p className="text-sm text-muted-foreground">Tem certeza que deseja excluir todas as certidões selecionadas? Esta ação não pode ser desfeita.</p>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleteLoteModal(false)} disabled={deletando}>Cancelar</Button>
                        <Button variant="destructive" onClick={handleDeleteLoteConfirm} disabled={deletando || selecionadas.length === 0}>
                            {deletando && <Loader2 size={16} className="animate-spin" />} Excluir
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-sm text-muted-foreground">{total} {total === 1 ? 'certidão' : 'certidões'}</p>
                <div className="flex flex-wrap items-center gap-2">
                    {modoSelecao ? (
                        <>
                            <Button size="sm" onClick={handleDownloadLote} disabled={selecionadas.length === 0 || baixandoLote}>
                                {baixandoLote ? <Loader2 size={14} className="animate-spin" /> : <Download size={14} />} Baixar ({selecionadas.length})
                            </Button>
                            <Button size="sm" variant="destructive" onClick={() => setDeleteLoteModal(true)} disabled={selecionadas.length === 0 || deletando}>
                                {deletando ? <Loader2 size={14} className="animate-spin" /> : <Trash2 size={14} />} Excluir ({selecionadas.length})
                            </Button>
                            <Button size="sm" variant="outline" onClick={() => { setModoSelecao(false); setSelecionadas([]); }}>
                                <X size={14} /> Cancelar
                            </Button>
                        </>
                    ) : (
                        <>
                            <Button size="sm" variant="outline" onClick={handleDownloadPdf} disabled={baixandoPdf} title="Gerar relatório PDF">
                                {baixandoPdf ? <Loader2 size={14} className="animate-spin" /> : <FileCheck size={14} />} Relatório PDF
                            </Button>
                            <Button size="sm" variant="outline" onClick={() => setModoSelecao(true)}>
                                <CheckSquare size={14} /> Selecionar em lote
                            </Button>
                        </>
                    )}
                </div>
            </div>

            <div className="space-y-4">
                <div className="flex flex-wrap gap-3">
                    <div className="flex min-w-[250px] flex-1 items-center gap-2 rounded-md border border-border bg-card px-3">
                        <Search className="size-4 shrink-0 text-muted-foreground" />
                        <input
                            type="text"
                            placeholder="Buscar por nome, tipo ou órgão emissor..."
                            value={searchTerm}
                            onChange={e => setSearchTerm(e.target.value)}
                            className="h-11 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                        />
                    </div>
                    <Button variant={showFilters ? 'default' : 'outline'} onClick={() => setShowFilters(!showFilters)}>
                        <Filter size={16} /> Filtros
                    </Button>
                    <div className="flex gap-2">
                        <Badge variant="outline" onClick={() => setFiltroStatus('todos')} className={cn('cursor-pointer text-[10px] font-semibold uppercase', filtroStatus === 'todos' && 'border-transparent bg-primary text-primary-foreground')}>Todos</Badge>
                        <Badge variant="outline" onClick={() => setFiltroStatus('ativas')} className={cn('cursor-pointer text-[10px] font-semibold uppercase', filtroStatus === 'ativas' && 'border-success/30 bg-success/10 text-success')}>Ativas</Badge>
                        <Badge variant="outline" onClick={() => setFiltroStatus('inativas')} className={cn('cursor-pointer text-[10px] font-semibold uppercase', filtroStatus === 'inativas' && 'border-border bg-muted text-foreground')}>Inativas</Badge>
                        <Badge variant="outline" onClick={() => setFiltroComApontamentos(v => !v)} className={cn('cursor-pointer text-[10px] font-semibold uppercase', filtroComApontamentos && 'border-transparent bg-primary text-primary-foreground')}>C/ Apontamento</Badge>
                    </div>
                </div>

                {showFilters && (
                    <Card className="shadow-none">
                        <CardContent className="space-y-4 p-4">
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-4">
                                <div className="space-y-2">
                                    <label className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                        <Building2 size={14} /> Tipo
                                    </label>
                                    <div className="relative">
                                        <button type="button" onClick={() => setTiposDropdownOpen(!tiposDropdownOpen)} className="flex w-full items-center justify-between rounded-md border border-border bg-card px-3 py-2 text-left text-sm outline-none focus:ring-2 focus:ring-ring">
                                            <span className={filtroCategoria ? 'text-foreground' : 'text-muted-foreground'}>{filtroCategoria || 'Todos'}</span>
                                            <ChevronDown className={cn('size-4 text-muted-foreground transition-transform', tiposDropdownOpen && 'rotate-180')} />
                                        </button>
                                        {tiposDropdownOpen && (
                                            <div className="absolute z-50 mt-1 max-h-60 w-full overflow-hidden rounded-lg border border-border bg-card shadow-lg">
                                                <div className="border-b border-border p-2">
                                                    <input type="text" value={tipoBusca} onChange={e => setTipoBusca(e.target.value)} placeholder="Buscar tipo..." className="w-full rounded-md border border-border px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-ring" autoFocus />
                                                </div>
                                                <div className="max-h-48 overflow-y-auto">
                                                    <button type="button" onClick={() => { setFiltroCategoria(''); setTiposDropdownOpen(false); setTipoBusca(''); }} className={cn('w-full px-3 py-2 text-left text-sm hover:bg-muted', !filtroCategoria ? 'font-medium text-primary' : 'text-foreground')}>Todos</button>
                                                    {tipos.filter(t => t.nome.toLowerCase().includes(tipoBusca.toLowerCase())).map(t => (
                                                        <button key={t.id} type="button" onClick={() => { setFiltroCategoria(t.nome); setTiposDropdownOpen(false); setTipoBusca(''); }} className={cn('w-full px-3 py-2 text-left text-sm hover:bg-muted', filtroCategoria === t.nome ? 'font-medium text-primary' : 'text-foreground')}>{t.nome}</button>
                                                    ))}
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                </div>

                                {parteFixa == null && (
                                <div className="space-y-2">
                                    <label className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                        <Building2 size={14} /> Titular
                                    </label>
                                    <div className="relative">
                                        <button type="button" onClick={() => setTitularDropdownOpen(!titularDropdownOpen)} className="flex w-full items-center justify-between rounded-md border border-border bg-card px-3 py-2 text-left text-sm outline-none focus:ring-2 focus:ring-ring">
                                            <span className={cn('truncate', filtroParteId ? 'text-foreground' : 'text-muted-foreground')}>
                                                {filtroParteId === 'sem_titular' ? `Sem titular (${semTitularTotal})` : filtroParteId
                                                    ? (() => { const t = titulares.find(t => t.id === filtroParteId); return t ? `${t.nome} (${t.total})` : 'Todos'; })()
                                                    : 'Todos'}
                                            </span>
                                            <ChevronDown className={cn('size-4 shrink-0 text-muted-foreground transition-transform', titularDropdownOpen && 'rotate-180')} />
                                        </button>
                                        {titularDropdownOpen && (
                                            <div className="absolute z-50 mt-1 max-h-72 w-full overflow-hidden rounded-lg border border-border bg-card shadow-lg">
                                                <div className="border-b border-border p-2">
                                                    <input type="text" value={titularBusca} onChange={e => setTitularBusca(e.target.value)} placeholder="Buscar titular..." className="w-full rounded-md border border-border px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-ring" autoFocus />
                                                </div>
                                                <div className="max-h-56 overflow-y-auto">
                                                    <button type="button" onClick={() => { setFiltroParteId(''); setTitularDropdownOpen(false); setTitularBusca(''); }} className={cn('w-full px-3 py-2 text-left text-sm hover:bg-muted', !filtroParteId ? 'font-medium text-primary' : 'text-foreground')}>Todos</button>
                                                    <button type="button" onClick={() => { setFiltroParteId('sem_titular'); setTitularDropdownOpen(false); setTitularBusca(''); }} className={cn('flex w-full items-center justify-between px-3 py-2 text-left text-sm hover:bg-muted', filtroParteId === 'sem_titular' ? 'font-medium text-primary' : 'text-muted-foreground')}>
                                                        <span>Sem titular</span><span className="text-xs text-muted-foreground">{semTitularTotal}</span>
                                                    </button>
                                                    {titulares.filter(t => t.nome.toLowerCase().includes(titularBusca.toLowerCase()) || (t.documento || '').includes(titularBusca)).map(t => (
                                                        <button key={t.id} type="button" onClick={() => { setFiltroParteId(t.id); setTitularDropdownOpen(false); setTitularBusca(''); }} className={cn('flex w-full items-center justify-between gap-2 px-3 py-2 text-left text-sm hover:bg-muted', filtroParteId === t.id ? 'font-medium text-primary' : 'text-foreground')}>
                                                            <span className="min-w-0 flex-1 truncate">{t.nome}<span className="ml-1 text-xs text-muted-foreground">{formatarDocumento(t.documento)}</span></span>
                                                            <span className="shrink-0 text-xs text-muted-foreground">{t.total}</span>
                                                        </button>
                                                    ))}
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                </div>
                                )}

                                <div className="space-y-2 md:col-span-2">
                                    <label className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                        <Calendar size={14} /> Data de Vencimento
                                    </label>
                                    <div className="flex items-center gap-2">
                                        <input type="date" value={filtroVencimentoInicio} onChange={e => setFiltroVencimentoInicio(e.target.value)} className="flex-1 rounded-md border border-border px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-ring" />
                                        <span className="text-muted-foreground">até</span>
                                        <input type="date" value={filtroVencimentoFim} onChange={e => setFiltroVencimentoFim(e.target.value)} className="flex-1 rounded-md border border-border px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-ring" />
                                    </div>
                                </div>
                            </div>
                            <div className="flex justify-end">
                                <Button variant="link" onClick={limparFiltros} className="h-auto p-0 text-sm text-primary">Limpar filtros</Button>
                            </div>
                        </CardContent>
                    </Card>
                )}
            </div>

            <Card className="shadow-none overflow-hidden py-0">
                {certidoes.length === 0 ? (
                    <div className="p-12 text-center">
                        <FileCheck className="mx-auto mb-4 text-muted-foreground/30" size={48} />
                        <p className="font-medium text-muted-foreground">Nenhuma certidão encontrada</p>
                        <p className="mt-1 text-sm text-muted-foreground">Ajuste os filtros ou adicione uma nova certidão.</p>
                    </div>
                ) : (
                    <>
                        <div className="overflow-x-auto">
                            <table className="w-full">
                                <thead className="border-b bg-muted/30">
                                    <tr>
                                        {modoSelecao && (
                                            <th className="w-12 px-4 py-3 whitespace-nowrap">
                                                <button onClick={toggleTodas} className="text-muted-foreground transition-colors hover:text-primary">
                                                    {certidoes.length > 0 && certidoes.every(c => selecionadas.includes(c.id)) ? <CheckSquare size={18} className="text-primary" /> : <Square size={18} />}
                                                </button>
                                            </th>
                                        )}
                                        <th className="px-4 py-3 text-left text-[9px] font-semibold uppercase tracking-wider text-muted-foreground whitespace-nowrap">Nome</th>
                                        <th className="px-4 py-3 text-left text-[9px] font-semibold uppercase tracking-wider text-muted-foreground whitespace-nowrap">Tipo</th>
                                        <th className="px-4 py-3 text-left text-[9px] font-semibold uppercase tracking-wider text-muted-foreground whitespace-nowrap">Órgão</th>
                                        {parteFixa == null && <th className="px-4 py-3 text-left text-[9px] font-semibold uppercase tracking-wider text-muted-foreground whitespace-nowrap">Titular</th>}
                                        <th className="px-4 py-3 text-left text-[9px] font-semibold uppercase tracking-wider text-muted-foreground whitespace-nowrap">Emissão</th>
                                        <th className="px-4 py-3 text-left text-[9px] font-semibold uppercase tracking-wider text-muted-foreground whitespace-nowrap">Vencimento</th>
                                        <th className="px-4 py-3 text-left text-[9px] font-semibold uppercase tracking-wider text-muted-foreground whitespace-nowrap">Resultado</th>
                                        <th className="px-4 py-3 text-right text-[9px] font-semibold uppercase tracking-wider text-muted-foreground whitespace-nowrap">Ações</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border">
                                    {certidoes.map(cert => (
                                        <tr key={cert.id} className={cn('transition-colors hover:bg-muted/50', modoSelecao && selecionadas.includes(cert.id) && 'bg-primary/5')}>
                                            {modoSelecao && (
                                                <td className="w-12 px-4 py-4 whitespace-nowrap">
                                                    <button onClick={() => toggleSelecao(cert.id)} className="text-muted-foreground transition-colors hover:text-primary">
                                                        {selecionadas.includes(cert.id) ? <CheckSquare size={18} className="text-primary" /> : <Square size={18} />}
                                                    </button>
                                                </td>
                                            )}
                                            <td className="min-w-[220px] max-w-[360px] px-4 py-3">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <span className="text-sm font-semibold">{cert.nome}</span>
                                                    {(cert.apontamentos_count ?? cert.apontamentos?.length ?? 0) > 0 && (
                                                        <Badge variant="outline" className="border-primary/20 bg-primary/5 text-[9px] text-primary">
                                                            {cert.apontamentos_count ?? cert.apontamentos.length} APONTAM.
                                                        </Badge>
                                                    )}
                                                    {!cert.ativa && <Badge variant="outline" className="border-border bg-muted text-[9px] text-muted-foreground">Inativa</Badge>}
                                                </div>
                                            </td>
                                            <td className="px-4 py-3 whitespace-nowrap">
                                                <span className="text-sm text-foreground" title={cert.tipo?.nome ?? cert.categoria ?? undefined}>
                                                    {cert.tipo ? abreviarTipoCertidao(cert.tipo.nome) : cert.categoria || <span className="text-muted-foreground">Sem tipo</span>}
                                                </span>
                                            </td>
                                            <td className="max-w-[200px] px-4 py-3"><span className="line-clamp-2 text-xs text-muted-foreground" title={cert.orgao_emissor ?? undefined}>{cert.orgao_emissor || '—'}</span></td>
                                            {parteFixa == null && (<td className="max-w-[220px] px-4 py-3 align-top">
                                                {cert.titular ? (
                                                    <div className="flex items-center gap-1.5" title={`${cert.titular.nome} · ${formatarDocumento(cert.titular.documento)}`}>
                                                        {cert.titular.tipo === 'pj' ? <Building2 size={13} className="shrink-0 text-muted-foreground" /> : <User size={13} className="shrink-0 text-muted-foreground" />}
                                                        <div className="min-w-0">
                                                            <p className="line-clamp-2 text-[13px] font-medium leading-snug">{cert.titular.nome}</p>
                                                            <p className="truncate text-xs text-muted-foreground">{formatarDocumento(cert.titular.documento)}</p>
                                                        </div>
                                                    </div>
                                                ) : (
                                                    <span className="text-xs italic text-muted-foreground/60">Sem titular</span>
                                                )}
                                            </td>)}
                                            <td className="px-4 py-3 whitespace-nowrap"><span className="text-sm text-muted-foreground">{formatDate(cert.data_emissao)}</span></td>
                                            <td className="px-4 py-3 whitespace-nowrap">
                                                <div className="flex items-center gap-2">
                                                    <span className={cn('text-sm', isVencida(cert.data_vencimento) ? 'font-semibold text-destructive' : isProximaVencimento(cert.data_vencimento) ? 'font-semibold text-warning' : 'text-muted-foreground')}>
                                                        {formatDate(cert.data_vencimento)}
                                                    </span>
                                                    {isVencida(cert.data_vencimento) && <Badge variant="outline" className="border-destructive/30 bg-destructive/10 text-[9px] text-destructive">VENCIDA</Badge>}
                                                    {isProximaVencimento(cert.data_vencimento) && <AlertTriangle size={14} className="text-warning" />}
                                                    {cert.vencimento_estimado && <Badge variant="outline" className="border-border bg-muted text-[9px] text-muted-foreground" title="Sem validade informada — estimado em 30 dias após a emissão">estimado</Badge>}
                                                </div>
                                            </td>
                                            <td className="px-4 py-3 whitespace-nowrap">
                                                {(() => {
                                                    const resultado = resultadoParaExibicao(cert.resultado ?? null, cert.tipo?.esfera ?? null);
                                                    if (resultado.variante === 'valor') {
                                                        return (
                                                            <Badge variant="outline" className={cn('text-[10px]', cert.resultado === 'negativa' ? 'border-success/30 bg-success/10 text-success' : cert.resultado === 'positiva' ? 'border-destructive/30 bg-destructive/10 text-destructive' : 'border-warning/30 bg-warning/10 text-warning')}>
                                                                {resultado.texto}
                                                            </Badge>
                                                        );
                                                    }
                                                    if (resultado.variante === 'a_confirmar') {
                                                        return <span className="text-xs font-medium text-warning">{resultado.texto}</span>;
                                                    }
                                                    return <span className="text-xs text-muted-foreground/60">{resultado.texto}</span>;
                                                })()}
                                            </td>
                                            <td className="px-4 py-3 whitespace-nowrap">
                                                <div className="flex items-center justify-end gap-1">
                                                    <Button variant="ghost" size="icon" onClick={() => setVisualizando({ open: true, certidaoId: cert.id, nome: cert.nome })} disabled={!cert.anexo} title={cert.anexo ? 'Visualizar certidão' : 'Sem arquivo anexado'} aria-label="Visualizar certidão">
                                                        <EyeIcon className="size-4" />
                                                    </Button>
                                                    <Button variant="ghost" size="icon" onClick={() => onEditarCertidao(cert.id)} title="Editar certidão" aria-label="Editar certidão">
                                                        <Edit className="size-4" />
                                                    </Button>
                                                    <Button variant="ghost" size="icon" className="text-destructive hover:bg-destructive/10 hover:text-destructive" onClick={() => setDeleteModal({ open: true, certidao: cert })} title="Excluir certidão" aria-label="Excluir certidão">
                                                        <Trash2 className="size-4" />
                                                    </Button>
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        {lastPage > 1 && (
                            <div className="flex items-center justify-between border-t border-border px-4 py-3">
                                <p className="text-sm text-muted-foreground">Página {currentPage} de {lastPage} ({total} certidões)</p>
                                <div className="flex items-center gap-2">
                                    <Button variant="outline" size="sm" onClick={() => carregarCertidoes(currentPage - 1)} disabled={currentPage === 1}>Anterior</Button>
                                    <div className="flex items-center gap-1">
                                        {Array.from({ length: Math.min(5, lastPage) }, (_, i) => {
                                            let pageNum;
                                            if (lastPage <= 5) pageNum = i + 1;
                                            else if (currentPage <= 3) pageNum = i + 1;
                                            else if (currentPage >= lastPage - 2) pageNum = lastPage - 4 + i;
                                            else pageNum = currentPage - 2 + i;
                                            return (
                                                <Button key={pageNum} variant={currentPage === pageNum ? 'default' : 'outline'} size="icon" className="size-9" onClick={() => carregarCertidoes(pageNum)}>
                                                    {pageNum}
                                                </Button>
                                            );
                                        })}
                                    </div>
                                    <Button variant="outline" size="sm" onClick={() => carregarCertidoes(currentPage + 1)} disabled={currentPage === lastPage}>Próxima</Button>
                                </div>
                            </div>
                        )}
                    </>
                )}
            </Card>

            <VisualizadorCertidao
                open={visualizando.open}
                onOpenChange={(open) => setVisualizando(v => ({ ...v, open }))}
                certidaoId={visualizando.certidaoId}
                nome={visualizando.nome}
                getToken={getToken}
                apiUrl={apiUrl}
            />
        </div>
    );
};

export default TodasCertidoesTab;
