import React, { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { Bell, Check, Loader2, Filter, Trash2, X } from 'lucide-react';
import { Card, CardContent } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface Notificacao {
    id: number;
    titulo: string;
    mensagem: string;
    tipo?: string;
    ticket_id?: number | null;
    procuracao_id?: number | null;
    certidao_id?: number | null;
    obrigacao_id?: number | null;
    deep_link?: string | null;
    lida: boolean;
    created_at: string;
}

/**
 * Pagina lista todas as notificacoes da empresa.
 * Click em uma notificacao navega pro item (mesma logica do dropdown).
 */
const NotificacoesPage: React.FC = () => {
    const navigate = useNavigate();
    const [notificacoes, setNotificacoes] = useState<Notificacao[]>([]);
    const [loading, setLoading] = useState(true);
    const [filtro, setFiltro] = useState<'todas' | 'nao_lidas' | 'lidas'>('todas');

    const getEmpresaActivaId = (): number | null => {
        try {
            const raw = sessionStorage.getItem('empresa_ativa');
            return raw ? JSON.parse(raw)?.id || null : null;
        } catch {
            return null;
        }
    };

    const headers = (): Record<string, string> => {
        const t = localStorage.getItem('empresa_token');
        const empresaId = getEmpresaActivaId();
        const h: Record<string, string> = {
            'Content-Type': 'application/json',
            ...(t ? { Authorization: `Bearer ${t}` } : {}),
        };
        if (empresaId) h['X-Empresa-Id'] = JSON.stringify({ id: empresaId });
        return h;
    };

    const carregar = async () => {
        setLoading(true);
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes`, { headers: headers() });
            if (res.ok) {
                const data = await res.json();
                setNotificacoes(Array.isArray(data) ? data : (data.data || data.notificacoes || []));
            }
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => { carregar(); }, []);

    const marcarComoLida = async (id: number) => {
        try {
            await fetch(`${API_URL}/empresa/notificacoes/${id}/lida`, {
                method: 'POST',
                headers: headers(),
            });
            setNotificacoes(prev => prev.map(n => n.id === id ? { ...n, lida: true } : n));
        } catch { /* ignore */ }
    };

    const marcarTodasComoLidas = async () => {
        try {
            await fetch(`${API_URL}/empresa/notificacoes/marcar-todas-lidas`, {
                method: 'POST',
                headers: headers(),
            });
            setNotificacoes(prev => prev.map(n => ({ ...n, lida: true })));
        } catch { /* ignore */ }
    };

    const excluir = async (id: number, e?: React.MouseEvent) => {
        e?.stopPropagation();
        try {
            await fetch(`${API_URL}/empresa/notificacoes/${id}`, {
                method: 'DELETE',
                headers: headers(),
            });
            setNotificacoes(prev => prev.filter(n => n.id !== id));
        } catch { /* ignore */ }
    };

    const limparTodas = async (apenasLidas: boolean) => {
        const msg = apenasLidas
            ? 'Excluir todas as notificações já lidas?'
            : 'Excluir TODAS as notificações? Esta ação não pode ser desfeita.';
        if (!confirm(msg)) return;
        try {
            const url = `${API_URL}/empresa/notificacoes/limpar${apenasLidas ? '?apenas_lidas=true' : ''}`;
            await fetch(url, { method: 'DELETE', headers: headers() });
            setNotificacoes(prev => apenasLidas ? prev.filter(n => !n.lida) : []);
        } catch { /* ignore */ }
    };

    // Mesma logica do dropdown
    const getNotificacaoRoute = (n: Notificacao): string => {
        if (n.deep_link) return n.deep_link;
        if (n.certidao_id) return '/certidoes';
        if (n.procuracao_id) return '/procuracoes';
        if (n.obrigacao_id) return '/arquivos';
        if (n.ticket_id) return '/tickets';
        if (n.tipo?.includes('certidao') || n.tipo?.includes('certidão')) return '/certidoes';
        if (n.tipo?.includes('procuracao') || n.tipo?.includes('procuração')) return '/procuracoes';
        if (n.tipo?.includes('obrigacao') || n.tipo?.includes('obrigação')) return '/arquivos';
        if (n.tipo?.includes('ticket')) return '/tickets';
        return '/dashboard';
    };

    const handleClick = async (n: Notificacao) => {
        if (!n.lida) await marcarComoLida(n.id);
        navigate(getNotificacaoRoute(n));
    };

    const filtradas = notificacoes.filter(n => {
        if (filtro === 'nao_lidas') return !n.lida;
        if (filtro === 'lidas') return n.lida;
        return true;
    });

    const naoLidas = notificacoes.filter(n => !n.lida).length;

    return (
        <div className="space-y-6">
            <PageHeader
                title="Notificações"
                description={`${notificacoes.length} no total · ${naoLidas} não lida${naoLidas !== 1 ? 's' : ''}`}
                actions={
                    <>
                        {naoLidas > 0 && (
                            <Button size="sm" onClick={marcarTodasComoLidas}>
                                <Check className="mr-2 size-4" /> Marcar todas como lidas
                            </Button>
                        )}
                        {notificacoes.length > 0 && notificacoes.length - naoLidas > 0 && (
                            <Button variant="outline" size="sm" onClick={() => limparTodas(true)}>
                                <Trash2 className="mr-2 size-4" /> Limpar lidas
                            </Button>
                        )}
                        {notificacoes.length > 0 && (
                            <Button variant="outline" size="sm" className="border-red-200 text-red-600 hover:bg-red-50" onClick={() => limparTodas(false)}>
                                <Trash2 className="mr-2 size-4" /> Limpar todas
                            </Button>
                        )}
                    </>
                }
            />

            {/* Filtros */}
            <div className="flex flex-wrap items-center gap-2">
                <Filter size={14} className="text-muted-foreground" />
                {[
                    { id: 'todas' as const, label: 'Todas', count: notificacoes.length },
                    { id: 'nao_lidas' as const, label: 'Não lidas', count: naoLidas },
                    { id: 'lidas' as const, label: 'Lidas', count: notificacoes.length - naoLidas },
                ].map(f => (
                    <Badge
                        key={f.id}
                        variant="outline"
                        onClick={() => setFiltro(f.id)}
                        className={cn(
                            'cursor-pointer text-[10px] font-semibold uppercase',
                            filtro === f.id && 'border-transparent bg-primary text-primary-foreground'
                        )}
                    >
                        {f.label} ({f.count})
                    </Badge>
                ))}
            </div>

            {/* Lista */}
            <Card className="shadow-none overflow-hidden py-0">
                <CardContent className="p-0">
                    {loading ? (
                        <div className="flex items-center justify-center py-16">
                            <Loader2 className="animate-spin text-muted-foreground" size={28} />
                        </div>
                    ) : filtradas.length === 0 ? (
                        <div className="py-16 text-center">
                            <Bell className="mx-auto mb-3 text-muted-foreground/30" size={48} />
                            <p className="font-semibold text-muted-foreground">
                                {filtro === 'nao_lidas' ? 'Nenhuma notificação não lida' : filtro === 'lidas' ? 'Nenhuma notificação lida' : 'Nenhuma notificação ainda'}
                            </p>
                            <p className="mt-1 text-xs text-muted-foreground">As notificações aparecerão aqui automaticamente.</p>
                        </div>
                    ) : (
                        <div className="divide-y divide-border">
                            {filtradas.map(n => (
                                <div
                                    key={n.id}
                                    onClick={() => handleClick(n)}
                                    className={cn('group cursor-pointer px-5 py-4 transition-colors hover:bg-muted/50', !n.lida && 'bg-primary/5')}
                                >
                                    <div className="flex items-start gap-3">
                                        <span className={cn('mt-1.5 size-2.5 shrink-0 rounded-full', !n.lida ? 'bg-primary' : 'bg-muted-foreground/20')} />
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <p className="text-sm font-semibold">{n.titulo}</p>
                                                {!n.lida && (
                                                    <Badge className="bg-primary text-[9px] uppercase tracking-wide text-white hover:bg-primary/90">Nova</Badge>
                                                )}
                                            </div>
                                            <p className="mt-0.5 text-sm text-muted-foreground">{n.mensagem}</p>
                                            <p className="mt-1.5 text-[11px] text-muted-foreground/70">
                                                {new Date(n.created_at).toLocaleString('pt-BR')}
                                            </p>
                                        </div>
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            onClick={(e) => excluir(n.id, e)}
                                            title="Excluir notificação"
                                            className="size-8 shrink-0 text-muted-foreground opacity-0 hover:text-red-600 hover:bg-red-50 group-hover:opacity-100"
                                        >
                                            <X size={16} />
                                        </Button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </CardContent>
            </Card>
        </div>
    );
};

export default NotificacoesPage;
