import React, { useState, useEffect, useRef } from 'react';
import { Users, Plus, Search, Trash2, Edit, Building2, User, Loader2, CheckCircle, X, Filter, Download, Upload, FileSpreadsheet, Link2, Check, Ban, Copy, Send, Clock, ExternalLink, ChevronDown, Infinity, CheckSquare, Square, AlertTriangle } from 'lucide-react';
import { toast } from 'sonner';
import { Card } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { Separator } from '../../components/ui/separator';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface Parte {
    id: number;
    tipo: 'pf' | 'pj';
    documento: string | null;
    nome_fantasia: string | null;
    razao_social: string | null;
    email: string | null;
    telefone: string | null;
    cidade: string | null;
    uf: string | null;
    ativo: boolean;
    status_cadastro: 'pendente' | 'aprovada' | 'reprovada';
    observacao_status: string | null;
    ip_cadastro: string | null;
    cadastro_externo_em: string | null;
    created_at: string;
}

interface PartesPageProps {
    onNavigate?: (view: string, params?: Record<string, unknown>) => void;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const PartesPage: React.FC<PartesPageProps> = ({ onNavigate }) => {
    const [partes, setPartes] = useState<Parte[]>([]);
    const [loading, setLoading] = useState(true);
    const [searchTerm, setSearchTerm] = useState('');
    const [filtroTipo, setFiltroTipo] = useState<'todos' | 'pf' | 'pj'>('todos');
    const [filtroStatus, setFiltroStatus] = useState<'todos' | 'pendente' | 'aprovada' | 'reprovada'>('todos');
    const [paginaAtual, setPaginaAtual] = useState(1);
    const TAMANHO_PAGINA = 20;
    const [deletando, setDeletando] = useState(false);
    const [importando, setImportando] = useState(false);
    const [importModal, setImportModal] = useState(false);
    const [importFile, setImportFile] = useState<File | null>(null);
    const [importResult, setImportResult] = useState<{ importados: number; erros: string[] } | null>(null);
    const [gerandoLink, setGerandoLink] = useState(false);
    const [showGerarLinkMenu, setShowGerarLinkMenu] = useState(false);
    const gerarLinkMenuRef = useRef<HTMLDivElement>(null);
    const [linkGerado, setLinkGerado] = useState<string | null>(null);
    const [linkModal, setLinkModal] = useState(false);
    const [aprovando, setAprovando] = useState<number | null>(null);
    const [reprovarModal, setReprovarModal] = useState<{ open: boolean; parte: Parte | null }>({ open: false, parte: null });
    const [observacaoReprovar, setObservacaoReprovar] = useState('');
    const [reprovando, setReprovando] = useState(false);
    const importInputRef = useRef<HTMLInputElement>(null);

    // Modal de exclusão
    const [deleteModal, setDeleteModal] = useState<{ open: boolean; parte: Parte | null }>({ open: false, parte: null });

    // Selecao em massa
    const [modoSelecao, setModoSelecao] = useState(false);
    const [selecionadas, setSelecionadas] = useState<Set<number>>(new Set());
    const [bulkDeleteModal, setBulkDeleteModal] = useState(false);
    const [bulkDeleting, setBulkDeleting] = useState(false);
    const [bulkResult, setBulkResult] = useState<{ excluidas: number[]; bloqueadas: { id: number; nome: string; motivo: string }[] } | null>(null);

    useEffect(() => {
        carregarPartes();
    }, []);

    useEffect(() => {
        setPaginaAtual(1);
    }, [searchTerm, filtroTipo, filtroStatus]);

    useEffect(() => {
        if (!showGerarLinkMenu) return;
        const handleClick = (e: MouseEvent) => {
            if (gerarLinkMenuRef.current && !gerarLinkMenuRef.current.contains(e.target as Node)) {
                setShowGerarLinkMenu(false);
            }
        };
        document.addEventListener('mousedown', handleClick);
        return () => document.removeEventListener('mousedown', handleClick);
    }, [showGerarLinkMenu]);

    const getToken = () => localStorage.getItem('empresa_token');

    const carregarPartes = async () => {
        setLoading(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/partes?empresa_id=${empresaAtiva.id}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setPartes(data);
            } else {
                const errorData = await response.json();
                toast.error(errorData.message || 'Erro ao carregar partes');
            }
        } catch (error) {
            console.error('Erro ao carregar partes:', error);
            toast.error('Erro de conexão');
        } finally {
            setLoading(false);
        }
    };

    const handleNovaParte = () => {
        if (onNavigate) {
            onNavigate('parte_form', { parteId: null });
        }
    };

    const handleEditarParte = (parteId: number) => {
        if (onNavigate) {
            onNavigate('parte_form', { parteId });
        }
    };

    const handleDeleteClick = (parte: Parte) => {
        setDeleteModal({ open: true, parte });
    };

    const toggleSelecao = (parteId: number) => {
        setSelecionadas(prev => {
            const next = new Set(prev);
            if (next.has(parteId)) next.delete(parteId);
            else next.add(parteId);
            return next;
        });
    };

    const toggleSelecionarTodas = () => {
        const idsVisiveis = partesFiltradas.map(p => p.id);
        const todasSelecionadas = idsVisiveis.every(id => selecionadas.has(id));
        if (todasSelecionadas) {
            setSelecionadas(prev => {
                const next = new Set(prev);
                idsVisiveis.forEach(id => next.delete(id));
                return next;
            });
        } else {
            setSelecionadas(prev => new Set([...Array.from(prev), ...idsVisiveis]));
        }
    };

    const sairModoSelecao = () => {
        setModoSelecao(false);
        setSelecionadas(new Set());
    };

    const handleBulkDeleteConfirm = async () => {
        if (selecionadas.size === 0) return;
        setBulkDeleting(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/partes/excluir-em-massa`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': empresaAtiva.id,
                },
                body: JSON.stringify({ ids: Array.from(selecionadas) }),
            });
            const data = await response.json();
            if (response.ok) {
                setBulkResult({ excluidas: data.excluidas || [], bloqueadas: data.bloqueadas || [] });
                (data.bloqueadas?.length > 0 ? toast.error : toast.success)(data.message);
                carregarPartes();
                setSelecionadas(new Set());
                setModoSelecao(false);
            } else {
                toast.error(data.message || 'Erro ao excluir partes em massa');
            }
        } catch (error) {
            console.error('Erro ao excluir em massa:', error);
            toast.error('Erro de conexão');
        } finally {
            setBulkDeleting(false);
            setBulkDeleteModal(false);
        }
    };

    const handleDeleteConfirm = async () => {
        if (!deleteModal.parte) return;

        setDeletando(true);
        try {
            const response = await fetch(`${API_URL}/empresa/partes/${deleteModal.parte.id}`, {
                method: 'DELETE',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            const data = await response.json();

            if (response.ok) {
                carregarPartes();
                toast.success('Parte excluída com sucesso!');
            } else {
                toast.error(data.message || 'Erro ao excluir parte');
            }
        } catch (error) {
            console.error('Erro ao excluir parte:', error);
            toast.error('Erro de conexão');
        } finally {
            setDeletando(false);
            setDeleteModal({ open: false, parte: null });
        }
    };

    const formatDocumento = (doc: string | null, tipo: string) => {
        if (!doc) return '-';
        if (tipo === 'pf' && doc.length === 11) {
            return doc.replace(/(\d{3})(\d{3})(\d{3})(\d{2})/, '$1.$2.$3-$4');
        }
        if (tipo === 'pj' && doc.length === 14) {
            return doc.replace(/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/, '$1.$2.$3/$4-$5');
        }
        return doc;
    };

    // Exportar para Excel/CSV
    const handleExportarExcel = () => {
        const dados = partesFiltradas.map(p => ({
            'Tipo': p.tipo === 'pf' ? 'Pessoa Física' : 'Pessoa Jurídica',
            'Nome / Razão Social': p.razao_social || p.nome_fantasia || '-',
            'Nome Fantasia': p.nome_fantasia || '-',
            'Documento': formatDocumento(p.documento, p.tipo),
            'Email': p.email || '-',
            'Telefone': p.telefone || '-',
            'Cidade': p.cidade || '-',
            'UF': p.uf || '-',
            'Ativo': p.ativo ? 'Sim' : 'Não',
            'Cadastrado em': new Date(p.created_at).toLocaleDateString('pt-BR')
        }));

        // Criar CSV
        const headers = Object.keys(dados[0] || {});
        const csvContent = [
            headers.join(';'),
            ...dados.map(row => headers.map(h => `"${row[h as keyof typeof row] || ''}"`).join(';'))
        ].join('\n');

        // Download
        const blob = new Blob(['\ufeff' + csvContent], { type: 'text/csv;charset=utf-8;' });
        const url = window.URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `partes_${new Date().toISOString().split('T')[0]}.csv`;
        document.body.appendChild(a);
        a.click();
        a.remove();
        window.URL.revokeObjectURL(url);
        toast.success(`${dados.length} registro(s) exportado(s) com sucesso!`);
    };

    const handleBaixarModelo = async () => {
        try {
            const response = await fetch(`${API_URL}/empresa/partes-modelo-planilha`, {
                headers: { 'Authorization': `Bearer ${getToken()}` },
            });
            if (response.ok) {
                const blob = await response.blob();
                const url = window.URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = 'modelo_partes.csv';
                document.body.appendChild(a);
                a.click();
                a.remove();
                window.URL.revokeObjectURL(url);
            } else {
                toast.error('Erro ao baixar modelo');
            }
        } catch {
            toast.error('Erro de conexão');
        }
    };

    const handleImportar = async () => {
        if (!importFile) return;
        setImportando(true);
        setImportResult(null);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const formData = new FormData();
            formData.append('arquivo', importFile);
            formData.append('empresa_id', empresaAtiva.id);

            const response = await fetch(`${API_URL}/empresa/partes-importar`, {
                method: 'POST',
                headers: { 'Authorization': `Bearer ${getToken()}` },
                body: formData,
            });

            const data = await response.json();

            if (response.ok) {
                setImportResult({ importados: data.importados, erros: data.erros || [] });
                if (data.importados > 0) {
                    toast.success(data.message);
                    carregarPartes();
                }
            } else {
                toast.error(data.message || 'Erro ao importar');
            }
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setImportando(false);
        }
    };

    const handleGerarLink = async (semExpiracao = false) => {
        setShowGerarLinkMenu(false);
        setGerandoLink(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/partes/gerar-link`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': empresaAtiva.id,
                },
                body: JSON.stringify({ sem_expiracao: semExpiracao }),
            });
            if (response.ok) {
                const data = await response.json();
                setLinkGerado(data.link);
                setLinkModal(true);
                carregarPartes();
            } else {
                toast.error('Erro ao gerar link');
            }
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setGerandoLink(false);
        }
    };

    const handleGerarLinkParte = async (parteId: number, semExpiracao = false) => {
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/partes/${parteId}/gerar-link`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': empresaAtiva.id,
                },
                body: JSON.stringify({ sem_expiracao: semExpiracao }),
            });
            if (response.ok) {
                const data = await response.json();
                setLinkGerado(data.link);
                setLinkModal(true);
            } else {
                toast.error('Erro ao gerar link');
            }
        } catch {
            toast.error('Erro de conexão');
        }
    };

    const handleAprovar = async (parteId: number) => {
        setAprovando(parteId);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/partes/${parteId}/aprovar`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': empresaAtiva.id,
                },
            });
            if (response.ok) {
                toast.success('Parte aprovada!');
                carregarPartes();
            } else {
                toast.error('Erro ao aprovar');
            }
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setAprovando(null);
        }
    };

    const handleReprovar = async () => {
        if (!reprovarModal.parte) return;
        setReprovando(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/partes/${reprovarModal.parte.id}/reprovar`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': empresaAtiva.id,
                },
                body: JSON.stringify({ observacao: observacaoReprovar }),
            });
            if (response.ok) {
                toast.success('Parte reprovada');
                carregarPartes();
            } else {
                toast.error('Erro ao reprovar');
            }
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setReprovando(false);
            setReprovarModal({ open: false, parte: null });
            setObservacaoReprovar('');
        }
    };

    const copiarLink = () => {
        if (linkGerado) {
            navigator.clipboard.writeText(linkGerado);
            toast.success('Link copiado!');
        }
    };

    const statusBadge = (status: string) => {
        const styles: Record<string, string> = {
            pendente: 'border-amber-200 bg-amber-50 text-amber-700',
            aprovada: 'border-emerald-200 bg-emerald-50 text-emerald-700',
            reprovada: 'border-red-200 bg-red-50 text-red-700',
        };
        const icons: Record<string, React.ReactNode> = {
            pendente: <Clock size={12} />,
            aprovada: <Check size={12} />,
            reprovada: <Ban size={12} />,
        };
        return (
            <Badge variant="outline" className={cn('gap-1 text-[10px] font-semibold', styles[status] || 'text-muted-foreground')}>
                {icons[status]}
                {status.charAt(0).toUpperCase() + status.slice(1)}
            </Badge>
        );
    };

    const partesFiltradas = partes.filter(p => {
        const matchSearch = !searchTerm ||
            (p.nome_fantasia?.toLowerCase().includes(searchTerm.toLowerCase()) || false) ||
            (p.razao_social?.toLowerCase().includes(searchTerm.toLowerCase()) || false) ||
            (p.documento?.includes(searchTerm) || false) ||
            (p.email?.toLowerCase().includes(searchTerm.toLowerCase()) || false);

        const matchTipo = filtroTipo === 'todos' || p.tipo === filtroTipo;
        const matchStatus = filtroStatus === 'todos' || p.status_cadastro === filtroStatus;

        return matchSearch && matchTipo && matchStatus;
    });

    const totalPaginas = Math.max(1, Math.ceil(partesFiltradas.length / TAMANHO_PAGINA));
    const partesPaginadas = partesFiltradas.slice((paginaAtual - 1) * TAMANHO_PAGINA, paginaAtual * TAMANHO_PAGINA);

    const renderPaginacao = () => (
        <div className="flex items-center justify-end gap-3 px-4 py-2 text-xs text-muted-foreground">
            <span>Página {paginaAtual} de {totalPaginas} · {partesFiltradas.length} parte(s)</span>
            <div className="flex items-center gap-2">
                <Button variant="outline" size="sm" onClick={() => setPaginaAtual(p => Math.max(1, p - 1))} disabled={paginaAtual <= 1}>
                    Anterior
                </Button>
                <Button variant="outline" size="sm" onClick={() => setPaginaAtual(p => Math.min(totalPaginas, p + 1))} disabled={paginaAtual >= totalPaginas}>
                    Próxima
                </Button>
            </div>
        </div>
    );

    if (loading) {
        return (
            <div className="flex items-center justify-center h-64">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Modal de Exclusão em Massa */}
            {bulkDeleteModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4 pointer-events-none">
                    <Card className="pointer-events-auto relative w-full max-w-md p-6 shadow-lg">
                        <div className="mb-6 flex items-center gap-4">
                            <div className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-destructive/10">
                                <Trash2 className="text-destructive" size={22} />
                            </div>
                            <div>
                                <h3 className="text-lg font-semibold">Excluir {selecionadas.size} parte(s)?</h3>
                                <p className="text-sm text-muted-foreground">Esta ação não pode ser desfeita</p>
                            </div>
                        </div>
                        <div className="mb-6 flex gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4">
                            <AlertTriangle size={18} className="mt-0.5 shrink-0 text-amber-600" />
                            <p className="text-sm text-amber-800">
                                Apenas partes <strong>sem vínculos</strong> com documentos ou procurações serão excluídas.
                                As demais serão mantidas e listadas após a operação.
                            </p>
                        </div>
                        <div className="flex gap-3">
                            <Button variant="outline" className="flex-1" onClick={() => setBulkDeleteModal(false)} disabled={bulkDeleting}>
                                Cancelar
                            </Button>
                            <Button variant="destructive" className="flex-1" onClick={handleBulkDeleteConfirm} disabled={bulkDeleting}>
                                {bulkDeleting && <Loader2 size={16} className="animate-spin" />}
                                Excluir Selecionadas
                            </Button>
                        </div>
                    </Card>
                </div>
            )}

            {/* Modal de Resultado da Exclusão em Massa */}
            {bulkResult && bulkResult.bloqueadas.length > 0 && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4 pointer-events-none">
                    <Card className="pointer-events-auto relative w-full max-w-lg p-6 shadow-lg">
                        <div className="mb-4 flex items-center gap-4">
                            <div className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-amber-100">
                                <AlertTriangle className="text-amber-600" size={22} />
                            </div>
                            <div>
                                <h3 className="text-lg font-semibold">Exclusão parcial</h3>
                                <p className="text-sm text-muted-foreground">
                                    {bulkResult.excluidas.length} excluída(s) · {bulkResult.bloqueadas.length} mantida(s)
                                </p>
                            </div>
                        </div>
                        <p className="mb-3 text-sm text-muted-foreground">As seguintes partes possuem vínculos e não puderam ser excluídas:</p>
                        <div className="mb-6 max-h-64 space-y-2 overflow-y-auto rounded-xl bg-muted p-3">
                            {bulkResult.bloqueadas.map(b => (
                                <div key={b.id} className="text-sm">
                                    <p className="font-semibold">{b.nome}</p>
                                    <p className="text-xs text-muted-foreground">{b.motivo}</p>
                                </div>
                            ))}
                        </div>
                        <Button className="w-full" onClick={() => setBulkResult(null)}>
                            Entendi
                        </Button>
                    </Card>
                </div>
            )}

            {/* Modal de Exclusão */}
            {deleteModal.open && deleteModal.parte && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
                    <div className="absolute inset-0 bg-black/50" onClick={() => setDeleteModal({ open: false, parte: null })} />
                    <Card className="relative w-full max-w-md p-6 shadow-lg">
                        <div className="mb-6 flex items-center gap-4">
                            <div className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-destructive/10">
                                <Trash2 className="text-destructive" size={22} />
                            </div>
                            <div>
                                <h3 className="text-lg font-semibold">Excluir Parte</h3>
                                <p className="text-sm text-muted-foreground">Esta ação não pode ser desfeita</p>
                            </div>
                        </div>

                        <div className="mb-6 rounded-xl bg-muted p-4">
                            <div className="flex items-center gap-3">
                                {deleteModal.parte.tipo === 'pf' ? (
                                    <User size={20} className="text-blue-600" />
                                ) : (
                                    <Building2 size={20} className="text-purple-600" />
                                )}
                                <div>
                                    <p className="font-semibold">
                                        {deleteModal.parte.nome_fantasia || deleteModal.parte.razao_social}
                                    </p>
                                    <p className="font-mono text-sm text-muted-foreground">
                                        {formatDocumento(deleteModal.parte.documento, deleteModal.parte.tipo)}
                                    </p>
                                </div>
                            </div>
                        </div>

                        <p className="mb-6 text-sm text-muted-foreground">
                            Tem certeza que deseja excluir esta parte? Todos os dados associados serão perdidos permanentemente.
                        </p>

                        <div className="flex gap-3">
                            <Button variant="outline" className="flex-1" onClick={() => setDeleteModal({ open: false, parte: null })} disabled={deletando}>
                                Cancelar
                            </Button>
                            <Button variant="destructive" className="flex-1" onClick={handleDeleteConfirm} disabled={deletando}>
                                {deletando && <Loader2 size={16} className="animate-spin" />}
                                Excluir Parte
                            </Button>
                        </div>
                    </Card>
                </div>
            )}

            {/* Header */}
            <PageHeader
                title="Gerenciar Partes"
                description="Cadastre e gerencie clientes, fornecedores e parceiros"
                actions={
                    <>
                        {modoSelecao ? (
                            <>
                                <Button variant="destructive" onClick={() => setBulkDeleteModal(true)} disabled={selecionadas.size === 0}>
                                    <Trash2 className="mr-2 size-4" />
                                    Excluir Selecionadas ({selecionadas.size})
                                </Button>
                                <Button variant="outline" onClick={sairModoSelecao}>
                                    <X className="mr-2 size-4" />
                                    Cancelar
                                </Button>
                            </>
                        ) : (
                            <Button variant="outline" onClick={() => setModoSelecao(true)} disabled={partesFiltradas.length === 0} title="Selecionar várias partes para exclusão em massa">
                                <CheckSquare className="mr-2 size-4" />
                                Selecionar
                            </Button>
                        )}
                        <div className="relative inline-flex" ref={gerarLinkMenuRef}>
                            <Button
                                className="rounded-r-none bg-primary hover:bg-primary/90"
                                onClick={() => handleGerarLink(false)}
                                disabled={gerandoLink}
                            >
                                {gerandoLink ? <Loader2 className="mr-2 size-4 animate-spin" /> : <Link2 className="mr-2 size-4" />}
                                Gerar Link
                            </Button>
                            <Button
                                className="rounded-l-none border-l border-white/20 bg-primary px-2 hover:bg-primary/90"
                                onClick={() => setShowGerarLinkMenu(s => !s)}
                                disabled={gerandoLink}
                                aria-label="Mais opções"
                            >
                                <ChevronDown className="size-4" />
                            </Button>
                            {showGerarLinkMenu && (
                                <div className="absolute left-0 top-full z-30 mt-2 w-64 max-w-[calc(100vw-2rem)] rounded-xl border border-border bg-card py-2 shadow-lg sm:left-auto sm:right-0">
                                    <button onClick={() => handleGerarLink(false)}
                                        className="flex w-full items-center gap-3 px-4 py-2.5 text-left text-sm hover:bg-muted">
                                        <Clock size={14} />
                                        <div>
                                            <p className="font-semibold">Padrão (48h)</p>
                                            <p className="text-[10px] text-muted-foreground">Expira em 48 horas</p>
                                        </div>
                                    </button>
                                    <button onClick={() => handleGerarLink(true)}
                                        className="flex w-full items-center gap-3 px-4 py-2.5 text-left text-sm hover:bg-muted">
                                        <Infinity size={14} className="text-primary" />
                                        <div>
                                            <p className="font-semibold">Sem expiração</p>
                                            <p className="text-[10px] text-muted-foreground">O link nunca vai expirar</p>
                                        </div>
                                    </button>
                                </div>
                            )}
                        </div>
                        <Button variant="outline" onClick={handleExportarExcel} disabled={partesFiltradas.length === 0}>
                            <Download className="mr-2 size-4" />
                            Exportar
                        </Button>
                        <Button variant="outline" onClick={() => { setImportModal(true); setImportFile(null); setImportResult(null); }}>
                            <Upload className="mr-2 size-4" />
                            Importar
                        </Button>
                        <Button onClick={handleNovaParte}>
                            <Plus className="mr-2 size-4" />
                            Nova Parte
                        </Button>
                    </>
                }
            />

            {/* Search and Filters */}
            <div className="flex flex-wrap gap-3">
                <div className="flex min-w-[250px] flex-1 items-center gap-2 rounded-md border border-border bg-card px-3">
                    <Search className="size-4 shrink-0 text-muted-foreground" />
                    <input
                        type="text"
                        placeholder="Buscar por nome, documento ou email..."
                        value={searchTerm}
                        onChange={e => setSearchTerm(e.target.value)}
                        className="h-11 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                    />
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <Badge variant="outline" onClick={() => setFiltroTipo('todos')} className={cn('cursor-pointer text-xs', filtroTipo === 'todos' && 'border-transparent bg-primary text-primary-foreground')}>
                        Todos
                    </Badge>
                    <Badge variant="outline" onClick={() => setFiltroTipo('pf')} className={cn('cursor-pointer gap-1 text-xs', filtroTipo === 'pf' && 'border-blue-200 bg-blue-100 text-blue-700')}>
                        <User size={12} />
                        PF
                    </Badge>
                    <Badge variant="outline" onClick={() => setFiltroTipo('pj')} className={cn('cursor-pointer gap-1 text-xs', filtroTipo === 'pj' && 'border-purple-200 bg-purple-100 text-purple-700')}>
                        <Building2 size={12} />
                        PJ
                    </Badge>
                    <Separator className="mx-1 hidden h-5 w-px sm:block" />
                    <Badge variant="outline" onClick={() => setFiltroStatus('pendente')} className={cn('cursor-pointer gap-1 text-xs', filtroStatus === 'pendente' && 'border-amber-200 bg-amber-100 text-amber-700')}>
                        <Clock size={12} />
                        Pendentes
                    </Badge>
                    <Badge variant="outline" onClick={() => setFiltroStatus('aprovada')} className={cn('cursor-pointer gap-1 text-xs', filtroStatus === 'aprovada' && 'border-emerald-200 bg-emerald-100 text-emerald-700')}>
                        <Check size={12} />
                        Aprovadas
                    </Badge>
                    <Badge variant="outline" onClick={() => setFiltroStatus('reprovada')} className={cn('cursor-pointer gap-1 text-xs', filtroStatus === 'reprovada' && 'border-red-200 bg-red-100 text-red-700')}>
                        <Ban size={12} />
                        Reprovadas
                    </Badge>
                    {filtroStatus !== 'todos' && (
                        <Button variant="link" size="sm" className="h-auto p-0 text-xs text-primary" onClick={() => setFiltroStatus('todos')}>
                            Limpar status
                        </Button>
                    )}
                </div>
            </div>

            {/* Lista de Partes */}
            <Card className="shadow-none overflow-hidden py-0">
                {totalPaginas > 1 && (
                    <div className="border-b border-border">
                        {renderPaginacao()}
                    </div>
                )}
                {partesFiltradas.length === 0 ? (
                    <div className="p-12 text-center">
                        <Users className="mx-auto mb-4 text-muted-foreground/40" size={48} />
                        <p className="font-medium text-foreground">Nenhuma parte encontrada</p>
                        <p className="mt-1 text-sm text-muted-foreground">Adicione uma nova parte para começar</p>
                    </div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left">
                            <thead className="border-b bg-muted/30 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">
                                <tr>
                                    {modoSelecao && (
                                        <th className="px-4 py-3 w-12 whitespace-nowrap">
                                            <button
                                                onClick={toggleSelecionarTodas}
                                                className="text-muted-foreground hover:text-foreground"
                                                title={partesFiltradas.every(p => selecionadas.has(p.id)) ? 'Desmarcar todas' : 'Selecionar todas'}
                                            >
                                                {partesFiltradas.length > 0 && partesFiltradas.every(p => selecionadas.has(p.id)) ? (
                                                    <CheckSquare size={18} />
                                                ) : (
                                                    <Square size={18} />
                                                )}
                                            </button>
                                        </th>
                                    )}
                                    <th className="px-4 py-3 whitespace-nowrap">Tipo</th>
                                    <th className="px-4 py-3 whitespace-nowrap">Nome</th>
                                    <th className="px-4 py-3 whitespace-nowrap">Documento</th>
                                    <th className="px-4 py-3 whitespace-nowrap">Contato</th>
                                    <th className="px-4 py-3 whitespace-nowrap">Cidade/UF</th>
                                    <th className="px-4 py-3 whitespace-nowrap">Status</th>
                                    <th className="px-4 py-3 text-right whitespace-nowrap">Ações</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border">
                                {partesPaginadas.map(parte => (
                                    <tr
                                        key={parte.id}
                                        className={cn('transition-colors', selecionadas.has(parte.id) ? 'bg-primary/5' : 'hover:bg-muted/30')}
                                        onClick={modoSelecao ? () => toggleSelecao(parte.id) : undefined}
                                        style={modoSelecao ? { cursor: 'pointer' } : undefined}
                                    >
                                        {modoSelecao && (
                                            <td className="px-4 py-3 w-12 whitespace-nowrap" onClick={e => e.stopPropagation()}>
                                                <button
                                                    onClick={() => toggleSelecao(parte.id)}
                                                    className={selecionadas.has(parte.id) ? 'text-foreground' : 'text-muted-foreground hover:text-foreground'}
                                                >
                                                    {selecionadas.has(parte.id) ? <CheckSquare size={18} /> : <Square size={18} />}
                                                </button>
                                            </td>
                                        )}
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <Badge variant="outline" className={cn('gap-1 text-[10px] font-semibold', parte.tipo === 'pf' ? 'border-blue-200 bg-blue-50 text-blue-700' : 'border-purple-200 bg-purple-50 text-purple-700')}>
                                                {parte.tipo === 'pf' ? <User size={12} /> : <Building2 size={12} />}
                                                {parte.tipo.toUpperCase()}
                                            </Badge>
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <p className="text-sm font-semibold">{parte.nome_fantasia || parte.razao_social || '-'}</p>
                                            {parte.nome_fantasia && parte.razao_social && (
                                                <p className="text-xs text-muted-foreground">{parte.razao_social}</p>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <span className="font-mono text-sm text-muted-foreground">
                                                {formatDocumento(parte.documento, parte.tipo)}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <p className="text-sm">{parte.email || '-'}</p>
                                            <p className="text-xs text-muted-foreground">{parte.telefone || ''}</p>
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <span className="text-sm text-muted-foreground">
                                                {parte.cidade && parte.uf ? `${parte.cidade}/${parte.uf}` : '-'}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            {statusBadge(parte.status_cadastro || 'aprovada')}
                                            {parte.observacao_status && (
                                                <p className="mt-1 max-w-[150px] truncate text-xs text-destructive" title={parte.observacao_status}>{parte.observacao_status}</p>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <div className="flex items-center justify-end gap-1">
                                                {parte.status_cadastro === 'pendente' && (
                                                    <>
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            className="size-8 text-muted-foreground hover:text-emerald-600"
                                                            onClick={() => handleAprovar(parte.id)}
                                                            disabled={aprovando === parte.id}
                                                            aria-label="Aprovar"
                                                        >
                                                            {aprovando === parte.id ? <Loader2 size={16} className="animate-spin" /> : <Check size={16} />}
                                                        </Button>
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            className="size-8 text-muted-foreground hover:text-destructive"
                                                            onClick={() => { setReprovarModal({ open: true, parte }); setObservacaoReprovar(''); }}
                                                            aria-label="Reprovar"
                                                        >
                                                            <Ban size={16} />
                                                        </Button>
                                                    </>
                                                )}
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    className="size-8 text-muted-foreground"
                                                    onClick={() => handleGerarLinkParte(parte.id)}
                                                    aria-label="Enviar link de atualização"
                                                >
                                                    <Send size={16} />
                                                </Button>
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    className="size-8 text-muted-foreground"
                                                    onClick={() => handleEditarParte(parte.id)}
                                                    aria-label="Editar parte"
                                                >
                                                    <Edit size={16} />
                                                </Button>
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    className="size-8 text-muted-foreground hover:text-destructive"
                                                    onClick={() => handleDeleteClick(parte)}
                                                    aria-label="Excluir parte"
                                                >
                                                    <Trash2 size={16} />
                                                </Button>
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                {totalPaginas > 1 && (
                    <div className="border-t border-border">
                        {renderPaginacao()}
                    </div>
                )}
            </Card>

            {/* Modal Link Gerado */}
            {linkModal && linkGerado && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4 pointer-events-none">
                    <Card className="pointer-events-auto relative w-full max-w-lg p-6 shadow-lg">
                        <div className="mb-6 flex items-center gap-4">
                            <div className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-primary/10">
                                <Link2 className="text-primary" size={22} />
                            </div>
                            <div>
                                <h3 className="text-lg font-semibold">Link Gerado!</h3>
                                <p className="text-sm text-muted-foreground">Válido por 48 horas</p>
                            </div>
                        </div>
                        <div className="mb-4 rounded-xl bg-muted p-4">
                            <div className="flex items-center gap-2">
                                <input
                                    type="text"
                                    value={linkGerado}
                                    readOnly
                                    className="flex-1 truncate bg-transparent font-mono text-sm outline-none"
                                />
                                <Button variant="ghost" size="icon" className="size-8 text-muted-foreground" onClick={copiarLink} aria-label="Copiar">
                                    <Copy size={16} />
                                </Button>
                            </div>
                        </div>
                        <p className="mb-4 text-xs text-muted-foreground">
                            Envie este link para a parte preencher seus dados. O link expira automaticamente por segurança.
                        </p>
                        <div className="flex gap-3">
                            <Button variant="outline" className="flex-1" onClick={() => setLinkModal(false)}>
                                Fechar
                            </Button>
                            <Button className="flex-1" onClick={copiarLink}>
                                <Copy className="mr-2 size-4" /> Copiar Link
                            </Button>
                        </div>
                    </Card>
                </div>
            )}

            {/* Modal Reprovar */}
            {reprovarModal.open && reprovarModal.parte && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
                    <div className="absolute inset-0 bg-black/50" onClick={() => setReprovarModal({ open: false, parte: null })} />
                    <Card className="relative w-full max-w-md p-6 shadow-lg">
                        <div className="mb-6 flex items-center gap-4">
                            <div className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-destructive/10">
                                <Ban className="text-destructive" size={22} />
                            </div>
                            <div>
                                <h3 className="text-lg font-semibold">Reprovar Cadastro</h3>
                                <p className="text-sm text-muted-foreground">{reprovarModal.parte.nome_fantasia || reprovarModal.parte.razao_social}</p>
                            </div>
                        </div>
                        <div className="mb-4">
                            <label className="mb-2 block text-sm font-medium">Motivo da reprovação</label>
                            <textarea
                                value={observacaoReprovar}
                                onChange={e => setObservacaoReprovar(e.target.value)}
                                className="w-full rounded-md border border-border px-3 py-2 text-sm outline-none focus-visible:ring-2 focus-visible:ring-destructive/30"
                                rows={3}
                                placeholder="Ex: Documentos incompletos, dados incorretos..."
                            />
                        </div>
                        <div className="flex gap-3">
                            <Button variant="outline" className="flex-1" onClick={() => setReprovarModal({ open: false, parte: null })} disabled={reprovando}>
                                Cancelar
                            </Button>
                            <Button variant="destructive" className="flex-1" onClick={handleReprovar} disabled={reprovando}>
                                {reprovando && <Loader2 size={16} className="animate-spin" />}
                                Reprovar
                            </Button>
                        </div>
                    </Card>
                </div>
            )}

            {/* Modal de Importação */}
            {importModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
                    <div className="absolute inset-0 bg-black/50" onClick={() => setImportModal(false)} />
                    <Card className="relative w-full max-w-lg p-6 shadow-lg">
                        <div className="mb-6 flex items-center gap-4">
                            <div className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-amber-100">
                                <Upload className="text-amber-600" size={22} />
                            </div>
                            <div>
                                <h3 className="text-lg font-semibold">Importar Partes</h3>
                                <p className="text-sm text-muted-foreground">Importe partes via planilha CSV</p>
                            </div>
                            <Button variant="ghost" size="icon" className="ml-auto text-muted-foreground" onClick={() => setImportModal(false)} aria-label="Fechar">
                                <X size={20} />
                            </Button>
                        </div>

                        <div className="space-y-4">
                            {/* Download modelo */}
                            <button
                                onClick={handleBaixarModelo}
                                className="group flex w-full items-center gap-3 rounded-xl border-2 border-dashed border-blue-200 bg-blue-50 p-4 transition-all hover:bg-blue-100"
                            >
                                <FileSpreadsheet size={22} className="text-blue-600" />
                                <div className="text-left">
                                    <p className="text-sm font-semibold text-blue-700">Baixar Planilha Modelo</p>
                                    <p className="text-xs text-blue-500">Faça o download do modelo CSV com as colunas corretas</p>
                                </div>
                                <Download size={18} className="ml-auto shrink-0 text-blue-400 transition-transform group-hover:translate-y-0.5" />
                            </button>

                            {/* Upload */}
                            <div
                                onClick={() => importInputRef.current?.click()}
                                className={cn(
                                    'flex w-full cursor-pointer flex-col items-center justify-center gap-3 rounded-xl border-2 border-dashed p-8 transition-all',
                                    importFile ? 'border-emerald-300 bg-emerald-50' : 'border-border hover:border-ring hover:bg-muted'
                                )}
                            >
                                <input
                                    ref={importInputRef}
                                    type="file"
                                    accept=".csv,.txt"
                                    className="hidden"
                                    onChange={e => setImportFile(e.target.files?.[0] || null)}
                                />
                                {importFile ? (
                                    <>
                                        <CheckCircle size={28} className="text-emerald-500" />
                                        <p className="text-sm font-semibold text-emerald-700">{importFile.name}</p>
                                        <p className="text-xs text-emerald-600">Clique para trocar o arquivo</p>
                                    </>
                                ) : (
                                    <>
                                        <Upload size={28} className="text-muted-foreground/40" />
                                        <p className="text-sm font-medium text-muted-foreground">Clique para selecionar o arquivo CSV</p>
                                        <p className="text-xs text-muted-foreground/70">Formato: CSV (máx. 5MB)</p>
                                    </>
                                )}
                            </div>

                            {/* Resultado */}
                            {importResult && (
                                <div className="space-y-2 rounded-xl bg-muted p-4">
                                    <p className="text-sm font-semibold">
                                        {importResult.importados} parte(s) importada(s)
                                    </p>
                                    {importResult.erros.length > 0 && (
                                        <div className="mt-2">
                                            <p className="mb-1 text-xs font-semibold text-destructive">Erros ({importResult.erros.length}):</p>
                                            <div className="max-h-32 space-y-1 overflow-y-auto">
                                                {importResult.erros.map((e, i) => (
                                                    <p key={i} className="text-xs text-destructive">{e}</p>
                                                ))}
                                            </div>
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>

                        <div className="mt-6 flex gap-3">
                            <Button variant="outline" className="flex-1" onClick={() => setImportModal(false)}>
                                Fechar
                            </Button>
                            <Button
                                className="flex-1 bg-amber-500 text-white hover:bg-amber-600"
                                onClick={handleImportar}
                                disabled={!importFile || importando}
                            >
                                {importando && <Loader2 size={16} className="animate-spin" />}
                                Importar
                            </Button>
                        </div>
                    </Card>
                </div>
            )}
        </div>
    );
};

export default PartesPage;
