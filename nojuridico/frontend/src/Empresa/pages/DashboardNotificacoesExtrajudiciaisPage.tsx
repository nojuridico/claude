import React, { useState, useEffect, useCallback, useMemo } from 'react';
import { useNavigate } from 'react-router-dom';
import {
    ListFilter, Loader2, ShieldAlert, CheckCircle2, Send, FileCheck, Eye as EyeIcon, Reply, Search, ChevronRight, FileText,
} from 'lucide-react';
import { toast } from 'sonner';
import { useEmpresaAuth } from '../components/EmpresaAuthContext';
import { useHabilidade } from '../hooks/useHabilidade';
import { PageHeader } from '../../components/shell/PageHeader';
import { Card, CardContent } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { cn } from '../../lib/utils';
import { prazoBadge } from '../lib/prazoNotificacaoExtrajudicial';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface ProximaAcao {
    tipo: string;
    texto_curto: string;
    texto_longo: string;
    botao: string;
}

interface Resumo {
    total: number;
    ativas: number;
    encerradas: number;
    entregues: number;
    abertas: number;
    retornos: number;
    aguardando_retorno: number;
    por_status_cumprimento: Record<string, number>;
    por_resultado: Record<string, number>;
    prazos: {
        esgotado: number;
        vencendo_hoje: number;
        vencendo_em_breve: number;
        dentro_do_prazo: number;
        sem_prazo: number;
    };
    // A janela do "vencendo em breve" e configurada pela empresa (o mesmo
    // limiar do alerta de prazo); 5 e so o padrao.
    limiar_vencendo_em_dias: number;
    acoes_necessarias: {
        id: number;
        referencia: string;
        destinatario_nome: string;
        data_limite: string | null;
        status_cumprimento: string;
        status_retorno: string;
        resultado: string;
        proxima_acao: ProximaAcao;
    }[];
}

const formatarDataCurta = (data: string | null): string => data ? new Date(data + 'T00:00:00').toLocaleDateString('pt-BR') : '—';


const DashboardNotificacoesExtrajudiciaisPage: React.FC = () => {
    const navigate = useNavigate();
    const { empresaAtiva } = useEmpresaAuth();
    const { temHabilidade, loading: loadingPermissoes } = useHabilidade(empresaAtiva?.id || null);
    const podeVisualizar = temHabilidade('notificacoes_extrajudiciais.visualizar');
    const getToken = () => localStorage.getItem('empresa_token');
    const authHeaders = useCallback((): Record<string, string> => ({
        Authorization: `Bearer ${getToken()}`,
        'X-Empresa-Id': empresaAtiva?.id?.toString() || '',
    }), [empresaAtiva?.id]);

    const [loading, setLoading] = useState(true);
    const [indisponivel, setIndisponivel] = useState(false);
    const [dados, setDados] = useState<Resumo | null>(null);
    const [busca, setBusca] = useState('');

    const carregar = useCallback(async () => {
        if (!empresaAtiva?.id) return;
        setLoading(true);
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/dashboard`, { headers: authHeaders() });
            if (res.status === 403) {
                setIndisponivel(true);
                return;
            }
            if (res.ok) {
                setDados(await res.json());
                setIndisponivel(false);
            } else {
                toast.error('Erro ao carregar o dashboard.');
            }
        } catch {
            toast.error('Erro de conexão ao carregar o dashboard.');
        } finally {
            setLoading(false);
        }
    }, [empresaAtiva?.id, authHeaders]);

    useEffect(() => {
        if (loadingPermissoes) return;
        if (!podeVisualizar) { setLoading(false); return; }
        carregar();
    }, [carregar, loadingPermissoes, podeVisualizar]);

    const [baixando, setBaixando] = useState(false);
    const baixarRelatorio = async () => {
        setBaixando(true);
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/exportar-pdf`, { headers: authHeaders() });
            if (!res.ok) { toast.error('Não foi possível gerar o relatório.'); return; }
            const url = URL.createObjectURL(await res.blob());
            const a = document.createElement('a');
            a.href = url;
            a.download = `notificacoes-extrajudiciais-${new Date().toISOString().slice(0, 10)}.pdf`;
            document.body.appendChild(a);
            a.click();
            a.remove();
            URL.revokeObjectURL(url);
        } catch {
            toast.error('Erro de conexão ao gerar o relatório.');
        } finally {
            setBaixando(false);
        }
    };

    const irParaControle = (params: Record<string, string> = {}) => {
        const qs = new URLSearchParams(params).toString();
        navigate(qs ? `/notificacoes-extrajudiciais/controle?${qs}` : '/notificacoes-extrajudiciais/controle');
    };

    const acoesFiltradas = useMemo(() => {
        if (!dados) return [];
        let lista = dados.acoes_necessarias;
        if (busca.trim()) {
            const termo = busca.trim().toLowerCase();
            lista = lista.filter(a => a.referencia.toLowerCase().includes(termo) || a.destinatario_nome.toLowerCase().includes(termo));
        }
        return lista;
    }, [dados, busca]);

    if (loadingPermissoes) {
        return (
            <div className="flex items-center justify-center py-24">
                <Loader2 className="animate-spin text-muted-foreground" size={32} />
            </div>
        );
    }

    if (!podeVisualizar) {
        return (
            <div className="space-y-6">
                <PageHeader title="Notificações" description="Acompanhe envios, prazos, retornos e providências." />
                <Card className="shadow-none">
                    <CardContent className="flex flex-col items-center gap-3 py-16 text-center">
                        <ShieldAlert size={40} className="text-muted-foreground/40" />
                        <p className="text-sm font-semibold text-foreground">Você não tem permissão para acessar esta página.</p>
                    </CardContent>
                </Card>
            </div>
        );
    }

    if (indisponivel) {
        return (
            <div className="space-y-6">
                <PageHeader title="Notificações" description="Acompanhe envios, prazos, retornos e providências." />
                <Card className="shadow-none">
                    <CardContent className="flex flex-col items-center gap-3 py-16 text-center">
                        <ShieldAlert size={40} className="text-muted-foreground/40" />
                        <p className="text-sm font-semibold text-foreground">Módulo GreenSign não disponível no seu plano</p>
                    </CardContent>
                </Card>
            </div>
        );
    }

    if (loading || !dados) {
        return (
            <div className="flex items-center justify-center py-24">
                <Loader2 className="animate-spin text-muted-foreground" size={32} />
            </div>
        );
    }

    const cumpridas = dados.por_resultado['cumprida'] || 0;
    const p = dados.prazos;
    const comPrazo = p.dentro_do_prazo + p.vencendo_em_breve + p.vencendo_hoje + p.esgotado;

    // Funil do envio: cada etapa com a taxa em relacao a anterior.
    const funil = [
        { label: 'Enviadas', value: dados.total, icon: Send, params: {} as Record<string, string> },
        { label: 'Entregues', value: dados.entregues, icon: FileCheck, params: { entrega: 'entregue' } },
        { label: 'Abertas', value: dados.abertas, icon: EyeIcon, params: { entrega: 'aberta' } },
        { label: 'Com retorno', value: dados.retornos, icon: Reply, params: {} as Record<string, string> },
    ];

    return (
        <div className="space-y-5">
            <PageHeader
                title="Notificações"
                description="Envios, prazos, retornos e providências das notificações extrajudiciais"
                actions={
                    <>
                        <Button variant="outline" size="sm" onClick={baixarRelatorio} disabled={baixando}>
                            {baixando ? <Loader2 className="size-4 animate-spin" /> : <FileText className="size-4" />}
                            Relatório PDF
                        </Button>
                        <Button size="sm" onClick={() => irParaControle()}>
                            <ListFilter className="size-4" />
                            Ver notificações
                        </Button>
                    </>
                }
            />

            {/* Resumo: situação dos prazos + o que exige ação */}
            <Card className="gap-0 py-0 shadow-none">
                <CardContent className="grid gap-6 p-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.35fr)]">
                    <div>
                        <div className="flex items-baseline justify-between">
                            <p className="text-xs font-medium text-muted-foreground">Situação dos prazos</p>
                            <p className="text-xs text-muted-foreground">{comPrazo} {comPrazo === 1 ? 'notificação ativa com prazo' : 'notificações ativas com prazo'}</p>
                        </div>
                        <div className="mt-3 flex h-2 w-full overflow-hidden rounded-full bg-muted">
                            {comPrazo > 0 && (
                                <>
                                    <div className="bg-success" style={{ width: `${(p.dentro_do_prazo / comPrazo) * 100}%` }} />
                                    <div className="bg-warning" style={{ width: `${((p.vencendo_em_breve + p.vencendo_hoje) / comPrazo) * 100}%` }} />
                                    <div className="bg-destructive" style={{ width: `${(p.esgotado / comPrazo) * 100}%` }} />
                                </>
                            )}
                        </div>
                        <div className="mt-3 flex flex-wrap gap-x-5 gap-y-1.5">
                            {([
                                ['dentro_do_prazo', 'Dentro do prazo', p.dentro_do_prazo, 'bg-success'],
                                ['vencendo_em_breve', `Vencendo (até ${dados.limiar_vencendo_em_dias} dias)`, p.vencendo_em_breve + p.vencendo_hoje, 'bg-warning'],
                                ['esgotado', 'Esgotados', p.esgotado, 'bg-destructive'],
                            ] as const).map(([filtro, rotulo, valor, cor]) => (
                                <button
                                    key={filtro}
                                    type="button"
                                    onClick={() => irParaControle({ prazo: filtro })}
                                    className="inline-flex items-center gap-1.5 text-sm text-muted-foreground transition-colors hover:text-foreground"
                                >
                                    <span className={cn('size-2 rounded-full', cor)} />
                                    <span className="font-semibold tabular-nums text-foreground">{valor}</span> {rotulo}
                                </button>
                            ))}
                        </div>
                        {p.sem_prazo > 0 && (
                            <p className="mt-2 text-xs text-muted-foreground">+ {p.sem_prazo} {p.sem_prazo === 1 ? 'ativa sem prazo definido' : 'ativas sem prazo definido'}</p>
                        )}
                    </div>

                    <div className="grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-border bg-border sm:grid-cols-4">
                        {([
                            ['Prazo esgotado', p.esgotado, 'text-destructive', { prazo: 'esgotado' }, 'Prazo vencido sem providência registrada'],
                            ['Vencem em breve', p.vencendo_em_breve + p.vencendo_hoje, 'text-warning', { prazo: 'vencendo_em_breve' }, `Prazo vence em até ${dados.limiar_vencendo_em_dias} dias`],
                            ['Sem retorno', dados.aguardando_retorno, 'text-foreground', { sem_retorno: '1' }, 'Ativas que ainda não tiveram retorno do destinatário'],
                            ['Cumpridas', cumpridas, 'text-success', { resultado: 'cumprida' }, 'Providência atendida pelo destinatário'],
                        ] as const).map(([rotulo, valor, cor, params, dica]) => (
                            <button
                                key={rotulo}
                                type="button"
                                title={dica}
                                onClick={() => irParaControle(params as Record<string, string>)}
                                className="bg-card px-4 py-3 text-left transition-colors hover:bg-muted/50"
                            >
                                <span className={cn('block text-2xl font-semibold tabular-nums tracking-tight', valor > 0 ? cor : 'text-muted-foreground/50')}>{valor}</span>
                                <span className="mt-0.5 block text-xs text-muted-foreground">{rotulo}</span>
                            </button>
                        ))}
                    </div>
                </CardContent>
            </Card>

            {/* Andamento: funil do envio */}
            <Card className="gap-0 py-0 shadow-none">
                <CardContent className="p-5">
                    <p className="text-xs font-medium text-muted-foreground">Andamento dos envios</p>
                    <ol className="mt-3 grid grid-cols-2 gap-3 md:grid-cols-4">
                        {funil.map((etapa, i) => {
                            const anterior = i > 0 ? funil[i - 1].value : null;
                            const taxa = anterior ? Math.round((etapa.value / anterior) * 100) : null;
                            return (
                                <li key={etapa.label} className="relative">
                                    <button
                                        type="button"
                                        onClick={() => irParaControle(etapa.params)}
                                        className="flex w-full items-center gap-3 rounded-lg border border-border px-3.5 py-3 text-left transition-colors hover:border-primary/30 hover:bg-muted/40"
                                    >
                                        <span className="flex size-9 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground">
                                            <etapa.icon size={17} />
                                        </span>
                                        <span className="min-w-0">
                                            <span className="block text-xl font-semibold tabular-nums leading-tight">{etapa.value}</span>
                                            <span className="block truncate text-xs text-muted-foreground">
                                                {etapa.label}{taxa !== null && <> · <span className="tabular-nums">{taxa}%</span></>}
                                            </span>
                                        </span>
                                    </button>
                                    {i < funil.length - 1 && (
                                        <ChevronRight size={16} className="absolute -right-3 top-1/2 hidden -translate-y-1/2 text-muted-foreground/50 md:block" />
                                    )}
                                </li>
                            );
                        })}
                    </ol>
                </CardContent>
            </Card>

            {/* Ações necessárias */}
            <section className="space-y-2">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-sm font-semibold text-foreground">
                        Ações necessárias
                        {dados.acoes_necessarias.length > 0 && <span className="ml-1.5 font-normal text-muted-foreground">({dados.acoes_necessarias.length})</span>}
                    </h2>
                    <div className="flex w-full max-w-xs items-center gap-2 rounded-md border border-border bg-card px-2.5">
                        <Search className="size-3.5 shrink-0 text-muted-foreground" />
                        <input
                            type="text"
                            placeholder="Buscar referência ou destinatário"
                            value={busca}
                            onChange={e => setBusca(e.target.value)}
                            className="h-8 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                        />
                    </div>
                </div>
                <Card className="gap-0 overflow-hidden py-0 shadow-none">
                    {acoesFiltradas.length === 0 ? (
                        <div className="flex flex-col items-center gap-2 py-12 text-center">
                            <CheckCircle2 className="text-success/60" size={30} />
                            <p className="text-sm font-medium text-foreground">{busca ? 'Nenhuma ação encontrada' : 'Nenhuma ação pendente'}</p>
                            {!busca && <p className="text-xs text-muted-foreground">Todas as notificações ativas estão em dia.</p>}
                        </div>
                    ) : (
                        <ul className="divide-y divide-border">
                            {acoesFiltradas.map(a => {
                                const prazo = prazoBadge(a.data_limite, { limiarEmDias: dados.limiar_vencendo_em_dias });
                                const tom = prazo.classe.includes('destructive') ? 'border-l-destructive' : prazo.classe.includes('warning') ? 'border-l-warning' : 'border-l-border';
                                return (
                                    <li key={a.id}>
                                        <div
                                            role="link"
                                            tabIndex={0}
                                            onClick={() => navigate(`/notificacoes-extrajudiciais/${a.id}`)}
                                            onKeyDown={e => { if (e.key === 'Enter') navigate(`/notificacoes-extrajudiciais/${a.id}`); }}
                                            className={cn('group grid cursor-pointer grid-cols-1 items-center gap-2 border-l-2 px-5 py-3.5 transition-colors hover:bg-muted/40 md:grid-cols-[minmax(0,1.4fr)_140px_minmax(0,1.2fr)_170px] md:gap-4', tom)}
                                        >
                                            <div className="min-w-0">
                                                <p className="truncate text-sm font-medium text-foreground group-hover:text-primary">{a.destinatario_nome}</p>
                                                <p className="mt-0.5 font-mono text-xs text-muted-foreground">{a.referencia}</p>
                                            </div>
                                            <div>
                                                <Badge variant="outline" className={cn('border-transparent text-[11px] font-semibold', prazo.classe)}>{prazo.texto}</Badge>
                                                <p className="mt-1 text-xs tabular-nums text-muted-foreground">Limite {formatarDataCurta(a.data_limite)}</p>
                                            </div>
                                            <p className="text-xs text-muted-foreground">{a.proxima_acao.texto_longo}</p>
                                            <span className="inline-flex items-center gap-1 whitespace-nowrap text-xs font-semibold text-primary md:justify-self-end">
                                                {a.proxima_acao.texto_curto} <ChevronRight size={14} className="transition-transform group-hover:translate-x-0.5" />
                                            </span>
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </Card>
            </section>
        </div>
    );
};

export default DashboardNotificacoesExtrajudiciaisPage;
