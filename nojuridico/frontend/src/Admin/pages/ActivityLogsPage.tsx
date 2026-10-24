import { useState, useEffect } from 'react';
import { Activity, Search, Filter, Calendar, User, Building2, Eye, Loader2, ChevronLeft, ChevronRight, X, RefreshCw, Plus, Edit, Trash2, Download } from 'lucide-react';
import Select from 'react-select';
import { Button } from '../../components/ui/button';
import { Card, CardContent } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '../../components/ui/dialog';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface ActivityLog {
    id: number;
    acao: string;
    entidade: string;
    entidade_id: number;
    user_id: number | null;
    empresa_id: number | null;
    ip_address: string | null;
    user_agent: string | null;
    dados_antes: Record<string, any> | null;
    dados_depois: Record<string, any> | null;
    campos_alterados: string[] | null;
    descricao: string | null;
    created_at: string;
    user?: { id: number; name: string; email: string };
    empresa?: { id: number; razao_social: string };
}

interface Pagination {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

export default function ActivityLogsPage() {
    const [logs, setLogs] = useState<ActivityLog[]>([]);
    const [loading, setLoading] = useState(true);
    const [exportando, setExportando] = useState(false);
    const [pagination, setPagination] = useState<Pagination>({ current_page: 1, last_page: 1, per_page: 50, total: 0 });
    const [entidades, setEntidades] = useState<string[]>([]);
    const [empresas, setEmpresas] = useState<{ id: number; razao_social: string; nome_fantasia: string | null }[]>([]);

    // Filtros
    const [filtroAcao, setFiltroAcao] = useState('');
    const [filtroEntidade, setFiltroEntidade] = useState('');
    const [filtroEmpresaId, setFiltroEmpresaId] = useState('');
    const [filtroDataInicio, setFiltroDataInicio] = useState('');
    const [filtroDataFim, setFiltroDataFim] = useState('');
    const [filtroIp, setFiltroIp] = useState('');
    const [showFilters, setShowFilters] = useState(false);

    // Modal de detalhes
    const [selectedLog, setSelectedLog] = useState<ActivityLog | null>(null);

    const getAuthHeaders = () => {
        const token = localStorage.getItem('admin_token');
        return {
            Authorization: `Bearer ${token}`,
            'Content-Type': 'application/json',
        };
    };

    const buildFilterParams = () => {
        const params = new URLSearchParams();
        if (filtroAcao) params.append('acao', filtroAcao);
        if (filtroEntidade) params.append('entidade', filtroEntidade);
        if (filtroEmpresaId) params.append('empresa_id', filtroEmpresaId);
        if (filtroDataInicio) params.append('data_inicio', filtroDataInicio);
        if (filtroDataFim) params.append('data_fim', filtroDataFim);
        if (filtroIp) params.append('ip', filtroIp);
        return params;
    };

    const fetchLogs = async (page = 1) => {
        setLoading(true);
        try {
            const params = buildFilterParams();
            params.append('page', page.toString());

            const res = await fetch(`${API_URL}/admin/activity-logs?${params}`, {
                headers: getAuthHeaders(),
            });
            if (res.ok) {
                const data = await res.json();
                setLogs(data.data || []);
                setPagination({
                    current_page: data.current_page,
                    last_page: data.last_page,
                    per_page: data.per_page,
                    total: data.total,
                });
            }
        } catch (error) {
            console.error('Erro ao carregar logs:', error);
        } finally {
            setLoading(false);
        }
    };

    const fetchEntidades = async () => {
        try {
            const res = await fetch(`${API_URL}/admin/activity-logs/entidades`, {
                headers: getAuthHeaders(),
            });
            if (res.ok) {
                const data = await res.json();
                setEntidades(data);
            }
        } catch (error) {
            console.error('Erro ao carregar entidades:', error);
        }
    };

    const fetchEmpresas = async () => {
        try {
            const res = await fetch(`${API_URL}/admin/activity-logs/empresas`, {
                headers: getAuthHeaders(),
            });
            if (res.ok) {
                const data = await res.json();
                setEmpresas(data);
            }
        } catch (error) {
            console.error('Erro ao carregar empresas:', error);
        }
    };

    const exportarCsv = async () => {
        setExportando(true);
        try {
            const params = buildFilterParams();
            const res = await fetch(`${API_URL}/admin/activity-logs/exportar?${params}`, {
                headers: getAuthHeaders(),
            });
            if (!res.ok) throw new Error('Falha ao exportar');
            const blob = await res.blob();
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            const dispo = res.headers.get('Content-Disposition') || '';
            const match = dispo.match(/filename="?([^"]+)"?/);
            a.download = match ? match[1] : `logs_auditoria_${new Date().toISOString().slice(0, 10)}.csv`;
            document.body.appendChild(a);
            a.click();
            a.remove();
            window.URL.revokeObjectURL(url);
        } catch (error) {
            console.error('Erro ao exportar logs:', error);
            alert('Não foi possível exportar os logs.');
        } finally {
            setExportando(false);
        }
    };

    useEffect(() => {
        fetchLogs();
        fetchEntidades();
        fetchEmpresas();
    }, []);

    useEffect(() => {
        fetchLogs(1);
    }, [filtroAcao, filtroEntidade, filtroEmpresaId, filtroDataInicio, filtroDataFim, filtroIp]);

    const getAcaoIcon = (acao: string) => {
        switch (acao) {
            case 'created': return <Plus size={14} />;
            case 'updated': return <Edit size={14} />;
            case 'deleted': return <Trash2 size={14} />;
            default: return <Activity size={14} />;
        }
    };

    const getAcaoLabel = (acao: string) => {
        switch (acao) {
            case 'created': return 'Criado';
            case 'updated': return 'Atualizado';
            case 'deleted': return 'Excluído';
            default: return acao;
        }
    };

    const getAcaoClass = (acao: string) => {
        switch (acao) {
            case 'created': return 'border-success/30 bg-success/10 text-success';
            case 'updated': return 'border-info/30 bg-info/10 text-info';
            case 'deleted': return 'border-destructive/30 bg-destructive/10 text-destructive';
            default: return 'border-border bg-muted text-muted-foreground';
        }
    };

    const limparFiltros = () => {
        setFiltroAcao('');
        setFiltroEntidade('');
        setFiltroEmpresaId('');
        setFiltroDataInicio('');
        setFiltroDataFim('');
        setFiltroIp('');
    };

    const acaoOptions = [
        { value: '', label: 'Todas as ações' },
        { value: 'created', label: 'Criado' },
        { value: 'updated', label: 'Atualizado' },
        { value: 'deleted', label: 'Excluído' },
    ];

    const entidadeOptions = [
        { value: '', label: 'Todas as entidades' },
        ...entidades.map((e) => ({ value: e, label: e })),
    ];

    const empresaOptions = [
        { value: '', label: 'Todos os clientes' },
        ...empresas.map((e) => ({
            value: String(e.id),
            label: e.nome_fantasia ? `${e.razao_social} (${e.nome_fantasia})` : e.razao_social,
        })),
    ];

    const selectStyles = {
        control: (base: any, state: any) => ({
            ...base,
            borderRadius: 'var(--radius-md)',
            borderColor: state.isFocused ? 'var(--primary)' : 'var(--border)',
            padding: '4px',
            minHeight: '38px',
            boxShadow: state.isFocused ? '0 0 0 3px color-mix(in oklab, var(--primary) 15%, transparent)' : 'none',
            '&:hover': { borderColor: 'var(--primary)' },
        }),
        option: (base: any, state: any) => ({
            ...base,
            backgroundColor: state.isSelected ? 'var(--primary)' : state.isFocused ? 'var(--accent)' : 'white',
            color: state.isSelected ? 'var(--primary-foreground)' : 'var(--foreground)',
            padding: '10px 14px',
            fontSize: '14px',
        }),
        menu: (base: any) => ({ ...base, borderRadius: 'var(--radius-md)', boxShadow: '0 10px 40px rgba(0,0,0,0.1)', overflow: 'hidden', zIndex: 20 }),
        singleValue: (base: any) => ({ ...base, color: 'var(--foreground)', fontSize: '14px' }),
        placeholder: (base: any) => ({ ...base, color: 'var(--muted-foreground)', fontSize: '14px' }),
        input: (base: any) => ({ ...base, fontSize: '14px' }),
    };

    if (loading && logs.length === 0) {
        return (
            <div className="flex min-h-[60vh] items-center justify-center">
                <div className="text-center">
                    <Loader2 size={40} className="mx-auto mb-4 animate-spin text-muted-foreground" />
                    <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Carregando logs...</p>
                </div>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                title="Logs de Auditoria"
                description="Histórico de todas as alterações no sistema"
                actions={
                    <>
                        <Button
                            variant={showFilters ? 'default' : 'outline'}
                            onClick={() => setShowFilters(!showFilters)}
                        >
                            <Filter className="mr-2 size-4" />
                            Filtros
                        </Button>
                        <Button variant="outline" onClick={() => fetchLogs(pagination.current_page)}>
                            <RefreshCw className="mr-2 size-4" />
                            Atualizar
                        </Button>
                        <Button onClick={exportarCsv} disabled={exportando || pagination.total === 0} title="Exportar logs filtrados para Excel">
                            {exportando ? <Loader2 className="mr-2 size-4 animate-spin" /> : <Download className="mr-2 size-4" />}
                            Exportar Excel
                        </Button>
                    </>
                }
            />

            {/* Filtros */}
            {showFilters && (
                <Card className="shadow-none">
                    <CardContent className="p-6">
                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                            <div className="space-y-2">
                                <Label>Ação</Label>
                                <Select
                                    value={acaoOptions.find(o => o.value === filtroAcao) || acaoOptions[0]}
                                    onChange={(opt) => setFiltroAcao(opt?.value || '')}
                                    options={acaoOptions}
                                    styles={selectStyles}
                                    isSearchable
                                    placeholder="Buscar ação..."
                                    noOptionsMessage={() => 'Nenhuma ação encontrada'}
                                />
                            </div>
                            <div className="space-y-2">
                                <Label>Entidade</Label>
                                <Select
                                    value={entidadeOptions.find(o => o.value === filtroEntidade) || entidadeOptions[0]}
                                    onChange={(opt) => setFiltroEntidade(opt?.value || '')}
                                    options={entidadeOptions}
                                    styles={selectStyles}
                                    isSearchable
                                    placeholder="Buscar entidade..."
                                    noOptionsMessage={() => 'Nenhuma entidade encontrada'}
                                />
                            </div>
                            <div className="space-y-2">
                                <Label>Cliente</Label>
                                <Select
                                    value={empresaOptions.find(o => o.value === filtroEmpresaId) || empresaOptions[0]}
                                    onChange={(opt) => setFiltroEmpresaId(opt?.value || '')}
                                    options={empresaOptions}
                                    styles={selectStyles}
                                    isSearchable
                                    placeholder="Buscar cliente..."
                                    noOptionsMessage={() => 'Nenhum cliente encontrado'}
                                />
                            </div>
                            <div className="space-y-2">
                                <Label>Data Início</Label>
                                <Input type="date" value={filtroDataInicio} onChange={(e) => setFiltroDataInicio(e.target.value)} />
                            </div>
                            <div className="space-y-2">
                                <Label>Data Fim</Label>
                                <Input type="date" value={filtroDataFim} onChange={(e) => setFiltroDataFim(e.target.value)} />
                            </div>
                            <div className="space-y-2">
                                <Label>IP</Label>
                                <Input type="text" value={filtroIp} onChange={(e) => setFiltroIp(e.target.value)} placeholder="Buscar por IP..." />
                            </div>
                        </div>
                        {(filtroAcao || filtroEntidade || filtroEmpresaId || filtroDataInicio || filtroDataFim || filtroIp) && (
                            <Button variant="link" size="sm" className="mt-4 h-auto p-0 text-primary" onClick={limparFiltros}>
                                <X className="mr-1 size-3" /> Limpar filtros
                            </Button>
                        )}
                    </CardContent>
                </Card>
            )}

            {/* Contagem */}
            <p className="text-sm text-muted-foreground">
                Exibindo <strong className="text-foreground">{logs.length}</strong> de <strong className="text-foreground">{pagination.total}</strong> registros
            </p>

            {/* Tabela */}
            <Card className="shadow-none overflow-hidden p-0">
                <div className="overflow-x-auto">
                    <table className="w-full text-left">
                        <thead className="border-b bg-muted/30 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">
                            <tr>
                                <th className="px-4 py-3 whitespace-nowrap">Data/Hora</th>
                                <th className="px-4 py-3 whitespace-nowrap">Ação</th>
                                <th className="px-4 py-3 whitespace-nowrap">Entidade</th>
                                <th className="px-4 py-3 whitespace-nowrap">ID</th>
                                <th className="px-4 py-3 whitespace-nowrap">Usuário</th>
                                <th className="px-4 py-3 whitespace-nowrap">Empresa</th>
                                <th className="px-4 py-3 whitespace-nowrap">IP</th>
                                <th className="px-4 py-3 text-center whitespace-nowrap">Ações</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border">
                            {logs.map((log) => (
                                <tr key={log.id} className="transition-colors hover:bg-muted/30">
                                    <td className="px-4 py-3 whitespace-nowrap">
                                        <div className="flex items-center gap-2 text-sm text-muted-foreground">
                                            <Calendar size={14} />
                                            {new Date(log.created_at).toLocaleString('pt-BR')}
                                        </div>
                                    </td>
                                    <td className="px-4 py-3 whitespace-nowrap">
                                        <Badge variant="outline" className={cn('gap-1 text-[10px] font-semibold', getAcaoClass(log.acao))}>
                                            {getAcaoIcon(log.acao)}
                                            {getAcaoLabel(log.acao)}
                                        </Badge>
                                    </td>
                                    <td className="px-4 py-3 whitespace-nowrap">
                                        <span className="text-sm font-semibold">{log.entidade}</span>
                                    </td>
                                    <td className="px-4 py-3 whitespace-nowrap">
                                        <span className="font-mono text-sm text-muted-foreground">#{log.entidade_id}</span>
                                    </td>
                                    <td className="px-4 py-3 whitespace-nowrap">
                                        {log.user ? (
                                            <div className="flex items-center gap-2 text-sm text-muted-foreground">
                                                <User size={14} />
                                                {log.user.name}
                                            </div>
                                        ) : (
                                            <span className="text-sm text-muted-foreground">Sistema</span>
                                        )}
                                    </td>
                                    <td className="px-4 py-3 whitespace-nowrap">
                                        {log.empresa ? (
                                            <div className="flex items-center gap-2 text-sm text-muted-foreground">
                                                <Building2 size={14} />
                                                <span className="max-w-[150px] truncate">{log.empresa.razao_social}</span>
                                            </div>
                                        ) : (
                                            <span className="text-sm text-muted-foreground">—</span>
                                        )}
                                    </td>
                                    <td className="px-4 py-3 whitespace-nowrap">
                                        <span className="font-mono text-xs text-muted-foreground">{log.ip_address || '—'}</span>
                                    </td>
                                    <td className="px-4 py-3 text-center whitespace-nowrap">
                                        <Button variant="ghost" size="icon" onClick={() => setSelectedLog(log)} title="Ver detalhes">
                                            <Eye size={16} />
                                        </Button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                {logs.length === 0 && !loading && (
                    <div className="p-12 text-center">
                        <Activity size={48} className="mx-auto mb-4 text-muted-foreground/40" />
                        <p className="text-muted-foreground">Nenhum log encontrado</p>
                    </div>
                )}
            </Card>

            {/* Paginação */}
            {pagination.last_page > 1 && (
                <div className="flex items-center justify-center gap-2">
                    <Button variant="outline" size="icon" onClick={() => fetchLogs(pagination.current_page - 1)} disabled={pagination.current_page === 1}>
                        <ChevronLeft size={18} />
                    </Button>
                    <span className="px-4 text-sm font-medium text-muted-foreground">
                        Página {pagination.current_page} de {pagination.last_page}
                    </span>
                    <Button variant="outline" size="icon" onClick={() => fetchLogs(pagination.current_page + 1)} disabled={pagination.current_page === pagination.last_page}>
                        <ChevronRight size={18} />
                    </Button>
                </div>
            )}

            {/* Modal de Detalhes */}
            <Dialog open={!!selectedLog} onOpenChange={(open) => !open && setSelectedLog(null)}>
                <DialogContent className="ds max-h-[90vh] max-w-3xl overflow-y-auto">
                    {selectedLog && (
                        <>
                            <DialogHeader>
                                <div className="flex items-center gap-3">
                                    <div className={cn('flex size-9 shrink-0 items-center justify-center rounded-lg border', getAcaoClass(selectedLog.acao))}>
                                        {getAcaoIcon(selectedLog.acao)}
                                    </div>
                                    <div>
                                        <DialogTitle>{selectedLog.entidade} #{selectedLog.entidade_id}</DialogTitle>
                                        <p className="text-xs text-muted-foreground">{new Date(selectedLog.created_at).toLocaleString('pt-BR')}</p>
                                    </div>
                                </div>
                            </DialogHeader>

                            <div className="space-y-6">
                                <div className="grid grid-cols-2 gap-4 md:grid-cols-4">
                                    <div className="rounded-lg bg-muted p-4">
                                        <p className="mb-1 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Usuário</p>
                                        <p className="text-sm font-semibold">{selectedLog.user?.name || 'Sistema'}</p>
                                        {selectedLog.user?.email && <p className="text-xs text-muted-foreground">{selectedLog.user.email}</p>}
                                    </div>
                                    <div className="rounded-lg bg-muted p-4">
                                        <p className="mb-1 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Empresa</p>
                                        <p className="text-sm font-semibold">{selectedLog.empresa?.razao_social || '—'}</p>
                                    </div>
                                    <div className="rounded-lg bg-muted p-4">
                                        <p className="mb-1 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">IP</p>
                                        <p className="font-mono text-sm">{selectedLog.ip_address || '—'}</p>
                                    </div>
                                    <div className="rounded-lg bg-muted p-4">
                                        <p className="mb-1 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Ação</p>
                                        <Badge variant="outline" className={cn('gap-1 text-[10px] font-semibold', getAcaoClass(selectedLog.acao))}>
                                            {getAcaoIcon(selectedLog.acao)}
                                            {getAcaoLabel(selectedLog.acao)}
                                        </Badge>
                                    </div>
                                </div>

                                {selectedLog.campos_alterados && selectedLog.campos_alterados.length > 0 && (
                                    <div>
                                        <p className="mb-2 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Campos Alterados</p>
                                        <div className="flex flex-wrap gap-2">
                                            {selectedLog.campos_alterados.map((campo) => (
                                                <Badge key={campo} variant="outline" className="border-primary/30 bg-primary/10 text-primary">
                                                    {campo}
                                                </Badge>
                                            ))}
                                        </div>
                                    </div>
                                )}

                                <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                    {selectedLog.dados_antes && (
                                        <div>
                                            <p className="mb-2 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Dados Antes</p>
                                            <pre className="max-h-64 overflow-auto rounded-lg border border-destructive/20 bg-destructive/5 p-4 font-mono text-xs text-destructive">
                                                {JSON.stringify(selectedLog.dados_antes, null, 2)}
                                            </pre>
                                        </div>
                                    )}
                                    {selectedLog.dados_depois && (
                                        <div>
                                            <p className="mb-2 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Dados Depois</p>
                                            <pre className="max-h-64 overflow-auto rounded-lg border border-success/20 bg-success/5 p-4 font-mono text-xs text-success">
                                                {JSON.stringify(selectedLog.dados_depois, null, 2)}
                                            </pre>
                                        </div>
                                    )}
                                </div>

                                {selectedLog.user_agent && (
                                    <div>
                                        <p className="mb-2 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">User Agent</p>
                                        <p className="break-all rounded-lg bg-muted p-3 font-mono text-xs text-muted-foreground">{selectedLog.user_agent}</p>
                                    </div>
                                )}
                            </div>
                        </>
                    )}
                </DialogContent>
            </Dialog>
        </div>
    );
}
