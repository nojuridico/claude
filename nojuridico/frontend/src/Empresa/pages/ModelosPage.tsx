import React, { useState, useEffect } from 'react';
import { FileText, Plus, Search, Trash2, Edit, Loader2, CheckCircle, XCircle, Filter, Eye, Upload, Download, BookOpen, Sparkles } from 'lucide-react';
import { toast } from 'sonner';
import { useHabilidade } from '../hooks/useHabilidade';
import { MetricCard } from '../../components/ui/metric-card';
import { Card } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface Modelo {
    id: number;
    empresa_id: number;
    nome: string;
    categoria: string | null;
    descricao: string | null;
    arquivo_docx: string;
    versao: string;
    ativo: boolean;
    created_by: number | null;
    criado_por: { id: number; name: string } | null;
    created_at: string;
    /** Opcional: só chega quando o backend já calcula a comparação com a biblioteca. */
    desatualizado?: boolean;
}

interface ModelosPageProps {
    onNavigate?: (view: string, params?: Record<string, unknown>) => void;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const ModelosPage: React.FC<ModelosPageProps> = ({ onNavigate }) => {
    const [modelos, setModelos] = useState<Modelo[]>([]);
    const [loading, setLoading] = useState(true);
    const [searchTerm, setSearchTerm] = useState('');
    const [filtroCategoria, setFiltroCategoria] = useState('');
    const [filtroStatus, setFiltroStatus] = useState<'todos' | 'ativos' | 'inativos'>('todos');
    const [paginaAtual, setPaginaAtual] = useState(1);
    const TAMANHO_PAGINA = 20;
    const [deletando, setDeletando] = useState(false);
    const [showFilters, setShowFilters] = useState(false);

    // Categorias disponíveis (extraídas dos modelos)
    const [categorias, setCategorias] = useState<string[]>([]);

    // Modal de exclusão
    const [deleteModal, setDeleteModal] = useState<{ open: boolean; modelo: Modelo | null }>({ open: false, modelo: null });

    // Hook de habilidades
    const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
    const { podeAcessar } = useHabilidade(empresaAtiva?.id || null);

    useEffect(() => {
        carregarModelos();
    }, []);

    useEffect(() => {
        setPaginaAtual(1);
    }, [searchTerm, filtroCategoria, filtroStatus]);

    const getToken = () => localStorage.getItem('empresa_token');

    const carregarModelos = async () => {
        setLoading(true);
        try {
            const response = await fetch(`${API_URL}/empresa/modelos?empresa_id=${empresaAtiva.id}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setModelos(data);

                // Extrair categorias únicas
                const cats = [...new Set(data.map((m: Modelo) => m.categoria).filter(Boolean))] as string[];
                setCategorias(cats);
            } else {
                const errorData = await response.json();
                toast.error(errorData.message || 'Erro ao carregar modelos');
            }
        } catch (error) {
            console.error('Erro ao carregar modelos:', error);
            toast.error('Erro de conexão');
        } finally {
            setLoading(false);
        }
    };

    const handleNovoModelo = () => {
        if (onNavigate) {
            onNavigate('modelo_form', { modeloId: null });
        }
    };

    const handleEditarModelo = (modeloId: number) => {
        if (onNavigate) {
            onNavigate('modelo_form', { modeloId });
        }
    };

    const handleDeleteClick = (modelo: Modelo) => {
        setDeleteModal({ open: true, modelo });
    };

    const handleDeleteConfirm = async () => {
        if (!deleteModal.modelo) return;

        setDeletando(true);
        try {
            const response = await fetch(`${API_URL}/empresa/modelos/${deleteModal.modelo.id}`, {
                method: 'DELETE',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            const data = await response.json();

            if (response.ok) {
                carregarModelos();
                toast.success('Modelo excluído com sucesso!');
            } else {
                toast.error(data.message || 'Erro ao excluir modelo');
            }
        } catch (error) {
            console.error('Erro ao excluir modelo:', error);
            toast.error('Erro de conexão');
        } finally {
            setDeletando(false);
            setDeleteModal({ open: false, modelo: null });
        }
    };

    const formatDate = (date: string | null) => {
        if (!date) return '-';
        // Adiciona T00:00:00 para evitar problema de timezone (UTC vs local)
        const dateStr = date.includes('T') ? date : date + 'T00:00:00';
        return new Date(dateStr).toLocaleDateString('pt-BR');
    };

    const limparFiltros = () => {
        setFiltroCategoria('');
        setFiltroStatus('todos');
        setSearchTerm('');
    };

    const modelosFiltrados = modelos.filter(m => {
        const matchSearch =
            m.nome.toLowerCase().includes(searchTerm.toLowerCase()) ||
            (m.categoria?.toLowerCase().includes(searchTerm.toLowerCase()) || false) ||
            (m.descricao?.toLowerCase().includes(searchTerm.toLowerCase()) || false);

        const matchCategoria = !filtroCategoria || m.categoria === filtroCategoria;

        const matchStatus =
            filtroStatus === 'todos' ||
            (filtroStatus === 'ativos' && m.ativo) ||
            (filtroStatus === 'inativos' && !m.ativo);

        return matchSearch && matchCategoria && matchStatus;
    });

    // Contadores
    const totalModelos = modelosFiltrados.length;
    const totalAtivos = modelosFiltrados.filter(m => m.ativo).length;
    const totalInativos = modelosFiltrados.filter(m => !m.ativo).length;

    const totalPaginas = Math.max(1, Math.ceil(modelosFiltrados.length / TAMANHO_PAGINA));
    const modelosPaginados = modelosFiltrados.slice((paginaAtual - 1) * TAMANHO_PAGINA, paginaAtual * TAMANHO_PAGINA);

    const renderPaginacao = () => (
        <div className="flex items-center justify-end gap-3 px-4 py-2 text-xs text-muted-foreground">
            <span>Página {paginaAtual} de {totalPaginas} · {modelosFiltrados.length} modelo(s)</span>
            <div className="flex items-center gap-2">
                <Button
                    variant="outline"
                    size="sm"
                    onClick={() => setPaginaAtual(p => Math.max(1, p - 1))}
                    disabled={paginaAtual <= 1}
                >
                    Anterior
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    onClick={() => setPaginaAtual(p => Math.min(totalPaginas, p + 1))}
                    disabled={paginaAtual >= totalPaginas}
                >
                    Próxima
                </Button>
            </div>
        </div>
    );

    const handleBiblioteca = () => {
        if (onNavigate) {
            onNavigate('biblioteca');
        }
    };

    // Validação de permissões
    const podeCriar = podeAcessar('modelos', 'criar');
    const podeEditar = podeAcessar('modelos', 'editar');
    const podeExcluir = podeAcessar('modelos', 'excluir');
    const podeVerBiblioteca = podeAcessar('modelos', 'visualizar');

    if (loading) {
        return (
            <div className="flex items-center justify-center h-64">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Modal de Exclusão */}
            {deleteModal.open && deleteModal.modelo && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
                    <div className="absolute inset-0 bg-black/50" onClick={() => setDeleteModal({ open: false, modelo: null })} />
                    <Card className="relative w-full max-w-md p-6 shadow-lg">
                        <div className="mb-6 flex items-center gap-4">
                            <div className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-destructive/10">
                                <Trash2 className="text-destructive" size={22} />
                            </div>
                            <div>
                                <h3 className="text-lg font-semibold">Excluir Modelo</h3>
                                <p className="text-sm text-muted-foreground">Esta ação não pode ser desfeita</p>
                            </div>
                        </div>

                        <div className="mb-6 rounded-lg bg-muted p-4">
                            <p className="text-sm font-semibold">{deleteModal.modelo.nome}</p>
                            {deleteModal.modelo.categoria && (
                                <p className="mt-1 text-sm text-muted-foreground">{deleteModal.modelo.categoria}</p>
                            )}
                        </div>

                        <p className="mb-6 text-sm text-muted-foreground">
                            Tem certeza que deseja excluir este modelo e todos os seus campos configurados?
                        </p>

                        <div className="flex gap-3">
                            <Button
                                variant="outline"
                                className="flex-1"
                                onClick={() => setDeleteModal({ open: false, modelo: null })}
                                disabled={deletando}
                            >
                                Cancelar
                            </Button>
                            <Button
                                variant="destructive"
                                className="flex-1"
                                onClick={handleDeleteConfirm}
                                disabled={deletando}
                            >
                                {deletando && <Loader2 size={16} className="animate-spin" />}
                                Excluir
                            </Button>
                        </div>
                    </Card>
                </div>
            )}

            {/* Header */}
            <PageHeader
                title="Modelos de Documentos"
                description="Gerencie modelos de documentos com variáveis dinâmicas"
                actions={
                    <>
                        {podeVerBiblioteca && (
                            <Button variant="outline" onClick={handleBiblioteca}>
                                <BookOpen className="mr-2 size-4" />
                                Biblioteca de modelos
                            </Button>
                        )}
                        {podeCriar && (
                            <Button onClick={handleNovoModelo}>
                                <Plus className="mr-2 size-4" />
                                Novo Modelo
                            </Button>
                        )}
                    </>
                }
            />

            {/* Cards de Resumo */}
            <div className="grid grid-cols-2 gap-3 md:grid-cols-3">
                <MetricCard icon={FileText} value={totalModelos} label="Total" detail="Modelos cadastrados" tone="border-border" />
                <MetricCard icon={CheckCircle} value={totalAtivos} label="Ativos" detail="Disponíveis para uso" tone="border-success/30 bg-success/10 text-success" />
                <MetricCard icon={XCircle} value={totalInativos} label="Inativos" detail="Fora de uso" tone="border-border" />
            </div>

            {/* Search and Filters */}
            <div className="space-y-3">
                <div className="flex flex-wrap gap-2">
                    <div className="flex min-w-[250px] flex-1 items-center gap-2 rounded-md border border-border bg-card px-3">
                        <Search className="size-4 shrink-0 text-muted-foreground" />
                        <input
                            type="text"
                            placeholder="Buscar por nome, categoria ou descrição..."
                            value={searchTerm}
                            onChange={e => setSearchTerm(e.target.value)}
                            className="h-11 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                        />
                    </div>
                    <Button variant={showFilters ? 'default' : 'outline'} onClick={() => setShowFilters(!showFilters)}>
                        <Filter className="mr-2 size-4" />
                        Filtros
                    </Button>
                    <div className="flex gap-2">
                        <Badge
                            variant="outline"
                            onClick={() => setFiltroStatus('todos')}
                            className={cn('cursor-pointer text-xs', filtroStatus === 'todos' && 'border-transparent bg-primary text-primary-foreground')}
                        >
                            Todos
                        </Badge>
                        <Badge
                            variant="outline"
                            onClick={() => setFiltroStatus('ativos')}
                            className={cn('cursor-pointer text-xs', filtroStatus === 'ativos' && 'border-emerald-200 bg-emerald-100 text-emerald-700')}
                        >
                            Ativos
                        </Badge>
                        <Badge
                            variant="outline"
                            onClick={() => setFiltroStatus('inativos')}
                            className={cn('cursor-pointer text-xs', filtroStatus === 'inativos' && 'bg-muted text-foreground')}
                        >
                            Inativos
                        </Badge>
                    </div>
                </div>

                {/* Filtros expandidos */}
                {showFilters && (
                    <Card className="shadow-none">
                        <div className="space-y-4 p-4">
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <div className="space-y-2">
                                    <label className="flex items-center gap-2 text-sm font-medium">
                                        <FileText size={14} />
                                        Categoria
                                    </label>
                                    <select
                                        value={filtroCategoria}
                                        onChange={e => setFiltroCategoria(e.target.value)}
                                        className="h-9 w-full rounded-md border border-border bg-transparent px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring/50"
                                    >
                                        <option value="">Todas</option>
                                        {categorias.map(cat => (
                                            <option key={cat} value={cat}>{cat}</option>
                                        ))}
                                    </select>
                                </div>
                            </div>
                            <div className="flex justify-end">
                                <Button variant="link" className="h-auto p-0 text-sm text-primary" onClick={limparFiltros}>
                                    Limpar filtros
                                </Button>
                            </div>
                        </div>
                    </Card>
                )}
            </div>

            {/* Lista de Modelos */}
            <Card className="shadow-none overflow-hidden py-0">
                {totalPaginas > 1 && (
                    <div className="border-b border-border">
                        {renderPaginacao()}
                    </div>
                )}
                {modelosFiltrados.length === 0 ? (
                    <div className="p-12 text-center">
                        <FileText className="mx-auto mb-4 text-muted-foreground/40" size={48} />
                        <p className="font-medium text-foreground">Nenhum modelo encontrado</p>
                        <p className="mt-1 text-sm text-muted-foreground">Adicione um novo modelo para começar</p>
                    </div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left">
                            <thead className="border-b bg-muted/30 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">
                                <tr>
                                    <th className="px-4 py-3 whitespace-nowrap">Nome</th>
                                    <th className="px-4 py-3 whitespace-nowrap">Categoria</th>
                                    <th className="px-4 py-3 whitespace-nowrap">Versão</th>
                                    <th className="px-4 py-3 whitespace-nowrap">Criado por</th>
                                    <th className="px-4 py-3 whitespace-nowrap">Data</th>
                                    <th className="px-4 py-3 whitespace-nowrap">Status</th>
                                    <th className="px-4 py-3 text-right whitespace-nowrap">Ações</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border">
                                {modelosPaginados.map(modelo => (
                                    <tr key={modelo.id} className="hover:bg-muted/30 transition-colors">
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <div>
                                                <div className="flex items-center gap-2">
                                                    <span className="text-sm font-semibold">{modelo.nome}</span>
                                                    {modelo.desatualizado === true && (
                                                        <Badge
                                                            variant="outline"
                                                            className="gap-1 border-amber-200 bg-amber-50 text-[9px] font-semibold text-amber-700"
                                                        >
                                                            <Sparkles size={10} />
                                                            Versão nova na biblioteca
                                                        </Badge>
                                                    )}
                                                </div>
                                                {modelo.descricao && (
                                                    <p className="mt-0.5 max-w-[200px] truncate text-xs text-muted-foreground">{modelo.descricao}</p>
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <span className="text-sm text-muted-foreground">{modelo.categoria || '-'}</span>
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <Badge variant="outline" className="border-blue-200 bg-blue-50 text-[10px] font-semibold text-blue-700">
                                                v{modelo.versao}
                                            </Badge>
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <span className="text-sm text-muted-foreground">{modelo.criado_por?.name || '-'}</span>
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <span className="text-sm text-muted-foreground">{formatDate(modelo.created_at)}</span>
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <Badge
                                                variant="outline"
                                                className={cn(
                                                    'text-[9px] font-semibold uppercase',
                                                    modelo.ativo ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'text-muted-foreground'
                                                )}
                                            >
                                                {modelo.ativo ? 'Ativo' : 'Inativo'}
                                            </Badge>
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <div className="flex items-center justify-end gap-1">
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    className="size-8 text-muted-foreground"
                                                    aria-label="Baixar DOCX"
                                                    onClick={async () => {
                                                        try {
                                                            const response = await fetch(`${API_URL}/empresa/modelos/${modelo.id}/download?t=${Date.now()}`, {
                                                                headers: {
                                                                    'Authorization': `Bearer ${getToken()}`,
                                                                },
                                                            });
                                                            if (response.ok) {
                                                                const blob = await response.blob();
                                                                const url = window.URL.createObjectURL(blob);
                                                                const a = document.createElement('a');
                                                                a.href = url;
                                                                a.download = `${modelo.nome}.docx`;
                                                                document.body.appendChild(a);
                                                                a.click();
                                                                window.URL.revokeObjectURL(url);
                                                                a.remove();
                                                            } else {
                                                                toast.error('Erro ao baixar arquivo');
                                                            }
                                                        } catch (error) {
                                                            console.error('Erro ao baixar:', error);
                                                            toast.error('Erro ao baixar arquivo');
                                                        }
                                                    }}
                                                >
                                                    <Download size={16} />
                                                </Button>
                                                {podeEditar && (
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-8 text-muted-foreground"
                                                        onClick={() => handleEditarModelo(modelo.id)}
                                                        aria-label="Editar modelo"
                                                    >
                                                        <Edit size={16} />
                                                    </Button>
                                                )}
                                                {podeExcluir && (
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-8 text-muted-foreground hover:text-destructive"
                                                        onClick={() => handleDeleteClick(modelo)}
                                                        aria-label="Excluir modelo"
                                                    >
                                                        <Trash2 size={16} />
                                                    </Button>
                                                )}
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
        </div>
    );
};

export default ModelosPage;
