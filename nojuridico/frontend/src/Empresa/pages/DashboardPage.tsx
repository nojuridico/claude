import React, { useState, useEffect } from 'react';
import {
    ArrowRight,
    FilePlus,
    FileText,
    LayoutDashboard,
    CheckCircle2,
    FileCheck,
    PenLine,
    Eye,
    Send,
    ShieldAlert,
    ShieldCheck,
    CalendarDays,
    RefreshCw,
    Loader2,
    ChevronRight,
    HardDrive,
    ArrowDownCircle,
    ArrowUpCircle,
    AlertTriangle,
} from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import { useEmpresaAuth } from '../components/EmpresaAuthContext';
import useHabilidade from '../hooks/useHabilidade';
import { MetricCard } from '../../components/ui/metric-card';
import { DonutChart, type DonutSegment } from '../../components/ui/donut-chart';
import { MiniMonthCalendar, type CalendarMarker } from '../../components/ui/mini-month-calendar';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { PageHeader } from '../../components/shell/PageHeader';
import { Button } from '../../components/ui/button';
import { Separator } from '../../components/ui/separator';
import { cn } from '../../lib/utils';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const STATUS_LABEL: Record<string, string> = {
    rascunho: 'Rascunho',
    em_revisao: 'Em Revisão',
    revisado: 'Revisado',
    enviado_assinatura: 'Aguard. Assinatura',
    assinado: 'Assinado',
    em_execucao: 'Em Execução',
    finalizado: 'Finalizado',
    rescindido: 'Rescindido',
};

// Same ordinal-pipeline treatment as before, but with the reference's literal
// palette (ink/orange/amber/navy/gray) instead of the grayscale --chart-N
// ramp — this dashboard's whole point is a friendlier, more colorful status
// language than the sober one.
const STATUS_CHART_COLOR: Record<string, string> = {
    rascunho: '#a3a3a3',
    em_revisao: '#fbbf24',
    revisado: '#fbbf24',
    enviado_assinatura: '#f97316',
    assinado: '#1e3a8a',
    em_execucao: '#1e3a8a',
    finalizado: '#171717',
    rescindido: '#ef4444',
};

const OPERATION_CHART_COLORS = ['#171717', '#f97316', '#fbbf24', '#1e3a8a', '#a3a3a3'];

const WEEKDAY_FULL = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];
const MONTH_FULL = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

function formatFullDate(date: Date): string {
    const weekday = WEEKDAY_FULL[date.getDay()];
    const month = MONTH_FULL[date.getMonth()];
    return `${weekday.charAt(0).toUpperCase()}${weekday.slice(1)}, ${date.getDate().toString().padStart(2, '0')} de ${month} de ${date.getFullYear()}`;
}

// Formata a string decimal do backend ("1500.50") só na hora de exibir — não
// converte pra número antes de somar nada, porque não há soma nenhuma aqui:
// cada cartão exibe o total que o backend já agregou.
function formatCurrencyString(value: string): string {
    return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(parseFloat(value) || 0);
}

interface DocumentoAPI {
    id: number;
    titulo: string;
    status: string;
    tipo_operacao?: string;
    data_vencimento?: string;
    valor_contrato?: string | number;
    is_externo?: boolean;
    template_nome?: string;
    created_at?: string;
    clausula_sensivel?: boolean;
    risco_ativo?: boolean;
}

interface ObrigacaoAPI {
    id: number;
    descricao: string;
    data_validade: string;
    data_validade_formatada: string;
    dias_restantes: number;
    vencida: boolean;
    proxima_vencimento: boolean;
    concluido: boolean;
    data_conclusao: string | null;
    documento_id?: number | null;
    documento_titulo?: string;
}

// `total` chega como string de duas casas (ex.: "1500.50") de propósito — um
// decimal em JSON viraria float e perderia centavo. É só pra exibição via
// formatCurrencyString; nunca somar os quatro totais entre si (vencido é um
// recorte de a_receber/a_pagar, não uma quinta categoria).
interface FinanceiroCategoria {
    total: string;
    documentos: number;
}

interface FinanceiroResumo {
    a_receber_em_aberto: FinanceiroCategoria;
    a_pagar_em_aberto: FinanceiroCategoria;
    liquidado_no_ciclo: FinanceiroCategoria;
    vencido_sem_baixa: FinanceiroCategoria;
}

interface DashboardData {
    documentos: DocumentoAPI[];
    totalDocumentos: number;
    statusCounts: Record<string, number>;
    statusData: { key: string; name: string; value: number }[];
    documentosVencidos: number;
    documentosVencendo30: number;
    obrigacoes: ObrigacaoAPI[];
    // Contagens reais sobre TODOS os documentos da empresa (endpoint dedicado
    // /documentos/stats) — não apenas a primeira página de 20 que `documentos`
    // acima traz (usada só para a lista "Documentos recentes").
    docInternos: number;
    docExternos: number;
    docComRisco: number;
    docPorTipo: Record<string, number>;
    // Null quando a empresa não usa o financeiro (ou quando a chamada a
    // /documentos/estatisticas falha) — o bloco inteiro some, sem cartões
    // zerados nem título de seção.
    financeiro: FinanceiroResumo | null;
}

// A left-border "priority" row — ring dot + title/subtitle + action button,
// matching the reference's "Prioridades de hoje" list treatment.
function PriorityRow({ tone, title, subtitle, actionLabel, onAction }: {
    tone: 'red' | 'amber' | 'orange';
    title: string;
    subtitle?: string;
    actionLabel: string;
    onAction: () => void;
}) {
    const ringClass = tone === 'red' ? 'border-red-400' : tone === 'amber' ? 'border-amber-400' : 'border-primary/40';
    return (
        <div className="flex items-start gap-3 border-t border-border py-4 first:border-t-0">
            <span className={cn('mt-0.5 size-3.5 shrink-0 rounded-full border-2', ringClass)} />
            <div className="min-w-0 flex-1">
                <p className="text-xs font-semibold">{title}</p>
                {subtitle && <p className="mt-1 text-xs text-muted-foreground">{subtitle}</p>}
            </div>
            <Button variant="outline" size="sm" onClick={onAction} className="hidden shrink-0 text-[10px] sm:flex">
                {actionLabel}
            </Button>
        </div>
    );
}

export default function DashboardPage() {
    const navigate = useNavigate();
    const { user, empresaAtiva } = useEmpresaAuth();
    const { temModuloPlano, loading: permissoesLoading } = useHabilidade(empresaAtiva?.id || null);
    const temModuloDocumentos = temModuloPlano('contratos');
    const temModuloCertidoes = temModuloPlano('certidoes');
    const temModuloProcuracoes = temModuloPlano('procuracoes');
    const [loading, setLoading] = useState(true);
    const [data, setData] = useState<DashboardData | null>(null);
    const [refreshing, setRefreshing] = useState(false);
    const [armazenamento, setArmazenamento] = useState<{ limite_gb: number | null; usado_gb: number; atingiu_limite: boolean } | null>(null);
    const [certidoesStats, setCertidoesStats] = useState<{ total: number; vencidas: number } | null>(null);
    const [procuracoesStats, setProcuracoesStats] = useState<{ total: number; vencidas: number } | null>(null);

    const getAuthHeaders = () => {
        const token = localStorage.getItem('empresa_token');
        const empresaAtivaRaw = sessionStorage.getItem('empresa_ativa');
        const empresaId = empresaAtivaRaw ? (JSON.parse(empresaAtivaRaw)?.id ?? '') : '';
        return {
            'Authorization': `Bearer ${token}`,
            'Content-Type': 'application/json',
            ...(empresaId ? { 'X-Empresa-Id': String(empresaId) } : {}),
        };
    };

    const fetchDashboardData = async () => {
        setRefreshing(true);
        setLoading(true);
        try {
            const [documentosRes, obrigacoesRes, statsRes, estatisticasRes] = await Promise.all([
                fetch(`${API_URL}/empresa/documentos`, { headers: getAuthHeaders() }),
                fetch(`${API_URL}/empresa/obrigacoes`, { headers: getAuthHeaders() }),
                fetch(`${API_URL}/empresa/documentos/stats`, { headers: getAuthHeaders() }),
                fetch(`${API_URL}/empresa/documentos/estatisticas`, { headers: getAuthHeaders() }),
            ]);

            let documentos: DocumentoAPI[] = [];
            let obrigacoes: ObrigacaoAPI[] = [];

            if (documentosRes.ok) {
                const docData = await documentosRes.json();
                documentos = docData.data || docData || [];
            }
            if (obrigacoesRes.ok) {
                const obData = await obrigacoesRes.json();
                obrigacoes = Array.isArray(obData) ? obData : obData.data || [];
            }

            // Contagens reais sobre TODOS os documentos (não só a 1ª página de
            // `documentos` acima, que tem no máximo 20) — vêm do endpoint
            // dedicado /documentos/stats, agregado via SQL no backend.
            let statsJson: {
                total?: number; internos?: number; externos?: number;
                vencidos?: number; vencendo_30?: number; com_risco?: number;
                por_status?: Record<string, number>; por_tipo?: Record<string, number>;
            } = {};
            if (statsRes.ok) {
                statsJson = await statsRes.json();
            }

            // Chave `financeiro` de /documentos/estatisticas — null quando a empresa
            // não usa o recurso. Se a chamada falhar, trata como ausência de dado
            // (mesmo caminho de null) em vez de quebrar o dashboard.
            let financeiro: FinanceiroResumo | null = null;
            if (estatisticasRes.ok) {
                const estatisticasJson = await estatisticasRes.json();
                financeiro = estatisticasJson.financeiro ?? null;
            }

            const statusMap: Record<string, string> = {
                'em_execucao': 'Em Execução',
                'enviado_assinatura': 'Aguard. Assinatura',
                'finalizado': 'Finalizado',
                'assinado': 'Assinado',
                'rascunho': 'Rascunho',
                'em_revisao': 'Em Revisão',
                'revisado': 'Revisado',
                'rescindido': 'Rescindido',
            };

            const statusCounts = statsJson.por_status || {};
            const statusData = Object.entries(statusCounts)
                .filter(([_, v]) => v > 0)
                .map(([k, v]) => ({ key: k, name: statusMap[k] || k, value: v }));

            setData({
                documentos,
                totalDocumentos: statsJson.total ?? documentos.length,
                statusCounts,
                statusData,
                documentosVencidos: statsJson.vencidos ?? 0,
                documentosVencendo30: statsJson.vencendo_30 ?? 0,
                docInternos: statsJson.internos ?? 0,
                docExternos: statsJson.externos ?? 0,
                docComRisco: statsJson.com_risco ?? 0,
                docPorTipo: statsJson.por_tipo || {},
                obrigacoes,
                financeiro,
            });
        } catch (error) {
            console.error('Erro ao carregar dashboard:', error);
        } finally {
            setLoading(false);
            setRefreshing(false);
        }
    };

    useEffect(() => {
        if (permissoesLoading) return;
        if (!temModuloDocumentos) {
            setLoading(false);
            return;
        }
        fetchDashboardData();
    }, [permissoesLoading, temModuloDocumentos]);

    useEffect(() => {
        fetch(`${API_URL}/empresa/armazenamento`, { headers: getAuthHeaders() })
            .then(res => res.ok ? res.json() : null)
            .then(json => { if (json) setArmazenamento(json); })
            .catch(() => {});
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => {
        if (permissoesLoading || !temModuloCertidoes || !empresaAtiva?.id) return;
        fetch(`${API_URL}/empresa/certidoes/stats?empresa_id=${empresaAtiva.id}`, { headers: getAuthHeaders() })
            .then(res => res.ok ? res.json() : null)
            .then(json => { if (json) setCertidoesStats({ total: json.total || 0, vencidas: json.vencidas || 0 }); })
            .catch(() => {});
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [permissoesLoading, temModuloCertidoes, empresaAtiva?.id]);

    useEffect(() => {
        if (permissoesLoading || !temModuloProcuracoes || !empresaAtiva?.id) return;
        Promise.all([
            fetch(`${API_URL}/empresa/procuracoes?empresa_id=${empresaAtiva.id}&per_page=1`, { headers: getAuthHeaders() })
                .then(res => res.ok ? res.json() : null),
            fetch(`${API_URL}/empresa/procuracoes?empresa_id=${empresaAtiva.id}&vencidas=true&per_page=1`, { headers: getAuthHeaders() })
                .then(res => res.ok ? res.json() : null),
        ])
            .then(([totalRes, vencidasRes]) => {
                setProcuracoesStats({ total: totalRes?.total || 0, vencidas: vencidasRes?.total || 0 });
            })
            .catch(() => {});
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [permissoesLoading, temModuloProcuracoes, empresaAtiva?.id]);

    if (permissoesLoading || loading) {
        return (
            <div className="flex min-h-[60vh] items-center justify-center">
                <div className="text-center">
                    <Loader2 size={40} className="mx-auto mb-4 animate-spin text-muted-foreground" />
                    <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Carregando</p>
                </div>
            </div>
        );
    }

    if (!temModuloDocumentos) {
        const primeiroNome = (user?.name || '').split(' ')[0] || '';
        return (
            <div className="flex min-h-[60vh] items-center justify-center">
                <Card className="w-full max-w-2xl text-center">
                    <CardContent className="p-10">
                        <div className="mb-6 inline-flex rounded-lg bg-muted p-4 text-foreground">
                            <LayoutDashboard size={32} />
                        </div>
                        <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Bem-vindo</p>
                        <h2 className="text-2xl font-semibold">
                            {primeiroNome ? `Olá, ${primeiroNome}` : 'Olá'} de novo.
                        </h2>
                        {empresaAtiva?.razao_social && (
                            <p className="mt-2 text-sm text-muted-foreground">{empresaAtiva.razao_social}</p>
                        )}
                        <p className="mt-5 text-sm leading-relaxed text-muted-foreground">
                            O módulo de documentos não está incluso no plano contratado.
                            Use o menu lateral para acessar os módulos disponíveis para a sua empresa.
                        </p>
                    </CardContent>
                </Card>
            </div>
        );
    }

    if (!data) {
        return (
            <div className="flex min-h-[40vh] items-center justify-center">
                <p className="text-muted-foreground">Erro ao carregar dados</p>
            </div>
        );
    }

    const { documentos, statusData, obrigacoes, financeiro } = data;

    const stats = {
        total: data.totalDocumentos,
        rascunhos: data.statusCounts['rascunho'] || 0,
        emRevisao: data.statusCounts['em_revisao'] || 0,
        aguardandoAssinatura: data.statusCounts['enviado_assinatura'] || 0,
        assinados: data.statusCounts['assinado'] || 0,
        emExecucao: data.statusCounts['em_execucao'] || 0,
        finalizados: data.statusCounts['finalizado'] || 0,
        rescindidos: data.statusCounts['rescindido'] || 0,
        vencendo30: data.documentosVencendo30,
        vencidos: data.documentosVencidos,
        externos: data.docExternos,
        internos: data.docInternos,
    };

    const documentosComRiscoTotal = data.docComRisco;

    const obrigacoesPendentes = obrigacoes.filter(o => !o.concluido);
    const obrigacoesPendentesOrdenadas = [...obrigacoesPendentes].sort((a, b) => a.dias_restantes - b.dias_restantes);
    const obrigacoesVencidas = obrigacoesPendentes.filter(o => o.vencida);
    const obrigacoesVencendo = obrigacoesPendentes.filter(o => !o.vencida && o.proxima_vencimento);
    const obrigacoesConcluidas = obrigacoes.filter(o => o.concluido);

    const hoje = new Date();
    const recentDocuments = [...documentos]
        .sort((a, b) => new Date(b.created_at || '').getTime() - new Date(a.created_at || '').getTime())
        .slice(0, 5);

    const attentionDocuments = documentos.filter(d => {
        if (d.data_vencimento && new Date(d.data_vencimento) < hoje) return true;
        if (d.clausula_sensivel) return true;
        if (d.risco_ativo) return true;
        if (d.data_vencimento) {
            const venc = new Date(d.data_vencimento);
            const limit = new Date();
            limit.setDate(hoje.getDate() + 15);
            if (venc >= hoje && venc <= limit) return true;
        }
        return false;
    }).slice(0, 6);

    const operationData = (() => {
        const sorted = Object.entries(data.docPorTipo)
            .map(([name, value]) => ({ name, value }))
            .sort((a, b) => b.value - a.value);
        if (sorted.length <= 5) return sorted;
        const top = sorted.slice(0, 4);
        const outros = sorted.slice(4).reduce((sum, d) => sum + d.value, 0);
        return [...top, { name: 'Outros', value: outros }];
    })();

    // "Prioridades de hoje" — same real data already computed above, just
    // surfaced as a compact today-focused summary.
    const obrigacoesVencemHoje = obrigacoesPendentes.filter(o => o.dias_restantes === 0);
    const prioridadesHoje = [
        ...(obrigacoesVencemHoje.length > 0 ? [{
            key: 'vencem-hoje',
            tone: 'red' as const,
            title: obrigacoesVencemHoje.length === 1 ? '1 obrigação vence hoje' : `${obrigacoesVencemHoje.length} obrigações vencem hoje`,
            subtitle: obrigacoesVencemHoje[0]?.descricao,
            actionLabel: 'Ver pendências',
            onAction: () => navigate('/arquivos?obrigacoes=vencidas'),
        }] : []),
        ...(stats.emRevisao > 0 ? [{
            key: 'em-revisao',
            tone: 'amber' as const,
            title: stats.emRevisao === 1 ? '1 documento aguarda revisão' : `${stats.emRevisao} documentos aguardam revisão`,
            subtitle: 'Contratos e termos em análise',
            actionLabel: 'Abrir fila',
            onAction: () => navigate('/arquivos?status=em_revisao'),
        }] : []),
        ...(stats.aguardandoAssinatura > 0 ? [{
            key: 'aguardando-assinatura',
            tone: 'orange' as const,
            title: stats.aguardandoAssinatura === 1 ? '1 documento aguarda assinatura' : `${stats.aguardandoAssinatura} documentos aguardam assinatura`,
            subtitle: 'Contratos, instrumentos e procurações',
            actionLabel: 'Abrir fila',
            onAction: () => navigate('/arquivos?status=enviado_assinatura'),
        }] : []),
    ];

    const calendarMarkers: CalendarMarker[] = obrigacoesPendentes
        .filter(o => o.data_validade)
        .map(o => ({
            date: new Date(o.data_validade),
            tone: o.vencida ? 'overdue' : o.dias_restantes === 0 ? 'today' : o.dias_restantes <= 7 ? 'week' : 'later',
        }));

    const pipelineSteps = [
        { key: 'rascunho', label: 'Rascunho', count: stats.rascunhos, icon: <PenLine size={16} /> },
        { key: 'em_revisao', label: 'Revisão', count: stats.emRevisao, icon: <Eye size={16} /> },
        { key: 'enviado_assinatura', label: 'Assinatura', count: stats.aguardandoAssinatura, icon: <Send size={16} /> },
        { key: 'em_execucao', label: 'Execução', count: stats.emExecucao, icon: <FileCheck size={16} /> },
        { key: 'finalizado', label: 'Finalizado', count: stats.finalizados, icon: <CheckCircle2 size={16} /> },
    ];

    const statusSegments: DonutSegment[] = statusData.map(item => ({
        label: item.name,
        value: item.value,
        color: STATUS_CHART_COLOR[item.key] || '#a3a3a3',
    }));

    const operationSegments: DonutSegment[] = operationData.map((item, i) => ({
        label: item.name,
        value: item.value,
        color: OPERATION_CHART_COLORS[i % OPERATION_CHART_COLORS.length],
    }));

    return (
        <div className="space-y-4">

            {/* HEADER */}
            <PageHeader
                eyebrow={formatFullDate(hoje)}
                title="Central Jurídica"
                description="Acompanhe documentos, obrigações e riscos em um só lugar."
                actions={
                    <>
                        <Button variant="outline" size="sm" onClick={fetchDashboardData} disabled={refreshing}>
                            <RefreshCw className={cn('mr-2 size-3.5', refreshing && 'animate-spin')} />
                            {refreshing ? 'Atualizando...' : 'Atualizar dados'}
                        </Button>
                        <Button size="sm" onClick={() => navigate('/contratos/novo')}>
                            <FilePlus className="mr-2 size-4" />
                            Novo documento
                        </Button>
                    </>
                }
            />

            {/* ARMAZENAMENTO */}
            {armazenamento && armazenamento.limite_gb !== null && (
                <Card className={cn('shadow-none', armazenamento.atingiu_limite && 'border-red-300')}>
                    <CardContent className="space-y-2 p-4 sm:p-5">
                        <div className="flex items-center justify-between">
                            <span className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                <HardDrive size={16} className={armazenamento.atingiu_limite ? 'text-red-500' : 'text-muted-foreground'} />
                                Armazenamento
                            </span>
                            <span className={cn('text-xs font-medium', armazenamento.atingiu_limite ? 'text-red-600' : 'text-muted-foreground')}>
                                {armazenamento.usado_gb.toFixed(2)} GB de {armazenamento.limite_gb.toFixed(2)} GB
                            </span>
                        </div>
                        <div className="h-1.5 w-full overflow-hidden rounded-full bg-muted">
                            <div
                                className={cn('h-full rounded-full transition-all', armazenamento.atingiu_limite ? 'bg-red-500' : 'bg-primary')}
                                style={{ width: `${Math.min(100, (armazenamento.usado_gb / armazenamento.limite_gb) * 100)}%` }}
                            />
                        </div>
                        {armazenamento.atingiu_limite && (
                            <p className="text-xs text-red-600">
                                Limite de armazenamento atingido — novos uploads estão bloqueados até liberar espaço ou ampliar o limite.
                            </p>
                        )}
                    </CardContent>
                </Card>
            )}

            {/* KPIs */}
            <section className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <button type="button" onClick={() => navigate('/arquivos')} className="text-left">
                    <MetricCard icon={FileText} label="Documentos" value={stats.total} detail={`${stats.internos} internos • ${stats.externos} externos`} clickable />
                </button>
                <button type="button" onClick={() => navigate('/arquivos?status=enviado_assinatura')} className="text-left">
                    <MetricCard
                        icon={Send}
                        label="Aguardando assinatura"
                        value={stats.aguardandoAssinatura}
                        detail="Aguardando ação das partes"
                        tone="border-primary/30 bg-primary/5 text-primary"
                        clickable
                    />
                </button>
                <button type="button" onClick={() => navigate('/arquivos?obrigacoes=vencendo_30')} className="text-left">
                    <MetricCard
                        icon={CalendarDays}
                        label="Obrigações"
                        value={obrigacoesVencendo.length}
                        detail="Vencendo em 30 dias"
                        tone="border-warning/30 bg-warning/10 text-warning"
                        clickable
                    />
                </button>
                <button type="button" onClick={() => navigate('/arquivos?risco=declarado')} className="text-left">
                    <MetricCard
                        icon={ShieldAlert}
                        label="Riscos"
                        value={documentosComRiscoTotal}
                        detail="Risco declarado"
                        tone="border-destructive/30 bg-destructive/10 text-destructive"
                        clickable
                    />
                </button>
            </section>

            {/* CERTIDÕES + PROCURAÇÕES (modular — só aparece se o módulo estiver no plano) */}
            {(temModuloCertidoes || temModuloProcuracoes) && (
                <section className="grid gap-3 sm:grid-cols-2">
                    {temModuloCertidoes && (
                        <button type="button" onClick={() => navigate('/certidoes')} className="text-left">
                            <MetricCard
                                icon={ShieldCheck}
                                label="Certidões"
                                value={certidoesStats?.total ?? 0}
                                detail={`${certidoesStats?.vencidas ?? 0} vencidas`}
                                tone={certidoesStats && certidoesStats.vencidas > 0 ? 'border-warning/30 bg-warning/10 text-warning' : undefined}
                                clickable
                            />
                        </button>
                    )}
                    {temModuloProcuracoes && (
                        <button type="button" onClick={() => navigate('/procuracoes')} className="text-left">
                            <MetricCard
                                icon={FileCheck}
                                label="Procurações"
                                value={procuracoesStats?.total ?? 0}
                                detail={`${procuracoesStats?.vencidas ?? 0} vencidas`}
                                tone={procuracoesStats && procuracoesStats.vencidas > 0 ? 'border-warning/30 bg-warning/10 text-warning' : undefined}
                                clickable
                            />
                        </button>
                    )}
                </section>
            )}

            {/* FINANCEIRO — só renderiza quando a empresa usa o recurso (financeiro !== null).
                Nada aqui, nem título: painel de quatro zeros no dia do deploy não ensina nada
                e sugere sistema quebrado. */}
            {financeiro && (
                <section className="space-y-2">
                    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                        <button type="button" onClick={() => navigate('/arquivos')} className="text-left">
                            <MetricCard
                                icon={ArrowDownCircle}
                                label="A receber em aberto"
                                value={formatCurrencyString(financeiro.a_receber_em_aberto.total)}
                                detail={`${financeiro.a_receber_em_aberto.documentos} documento${financeiro.a_receber_em_aberto.documentos === 1 ? '' : 's'}`}
                                tone="border-info/30 bg-info/10 text-info"
                                clickable
                            />
                        </button>
                        <button type="button" onClick={() => navigate('/arquivos')} className="text-left">
                            <MetricCard
                                icon={ArrowUpCircle}
                                label="A pagar em aberto"
                                value={formatCurrencyString(financeiro.a_pagar_em_aberto.total)}
                                detail={`${financeiro.a_pagar_em_aberto.documentos} documento${financeiro.a_pagar_em_aberto.documentos === 1 ? '' : 's'}`}
                                tone="border-border"
                                clickable
                            />
                        </button>
                        <button type="button" onClick={() => navigate('/arquivos')} className="text-left">
                            <MetricCard
                                icon={CheckCircle2}
                                label="Liquidado no mês"
                                value={formatCurrencyString(financeiro.liquidado_no_ciclo.total)}
                                detail={`${financeiro.liquidado_no_ciclo.documentos} documento${financeiro.liquidado_no_ciclo.documentos === 1 ? '' : 's'}`}
                                tone="border-success/30 bg-success/10 text-success"
                                clickable
                            />
                        </button>
                        <button type="button" onClick={() => navigate('/arquivos')} className="text-left">
                            <MetricCard
                                icon={AlertTriangle}
                                label="Vencido sem baixa"
                                value={formatCurrencyString(financeiro.vencido_sem_baixa.total)}
                                detail={`${financeiro.vencido_sem_baixa.documentos} documento${financeiro.vencido_sem_baixa.documentos === 1 ? '' : 's'}`}
                                tone="border-warning/30 bg-warning/10 text-warning"
                                clickable
                            />
                        </button>
                    </div>
                    <p className="text-xs text-muted-foreground">
                        Vencido não é uma quinta categoria: são os valores em aberto — a receber ou a pagar — cujo vencimento já passou. Ele já está contado nos dois cartões acima.
                    </p>
                </section>
            )}

            {/* PRIORIDADES + AGENDA + COMPROMISSOS */}
            <section className="grid gap-4 xl:grid-cols-[1.05fr_1.05fr_0.9fr]">
                <Card className="shadow-none">
                    <CardHeader className="flex flex-row items-center justify-between pb-3">
                        <CardTitle className="text-sm">Prioridades de hoje</CardTitle>
                        {prioridadesHoje.length > 0 && (
                            <Badge variant="secondary" className="bg-primary/10 text-primary">{prioridadesHoje.length} {prioridadesHoje.length === 1 ? 'item' : 'itens'}</Badge>
                        )}
                    </CardHeader>
                    <CardContent className="flex flex-col gap-1 pt-0">
                        {prioridadesHoje.length > 0 ? prioridadesHoje.map((p) => (
                            <PriorityRow key={p.key} tone={p.tone} title={p.title} subtitle={p.subtitle} actionLabel={p.actionLabel} onAction={p.onAction} />
                        )) : (
                            <p className="py-8 text-center text-xs text-muted-foreground">Nenhuma prioridade para hoje</p>
                        )}
                        {obrigacoesPendentes.length > 0 && (
                            <Button variant="link" onClick={() => navigate('/arquivos?obrigacoes=vencidas')} className="mt-2 self-center text-xs text-primary">
                                Ver todas as pendências <ArrowRight className="ml-1 size-3" />
                            </Button>
                        )}
                    </CardContent>
                </Card>

                <Card className="shadow-none">
                    <CardHeader className="pb-2">
                        <CardTitle className="text-sm">Agenda Jurídica</CardTitle>
                    </CardHeader>
                    <CardContent className="pt-1">
                        <MiniMonthCalendar markers={calendarMarkers} className="border-none p-0" />
                    </CardContent>
                </Card>

                <Card className="shadow-none">
                    <CardHeader className="pb-3">
                        <CardTitle className="text-sm">Próximos compromissos</CardTitle>
                    </CardHeader>
                    <CardContent className="flex flex-col gap-0 pt-0">
                        {obrigacoesPendentesOrdenadas.slice(0, 4).length > 0 ? obrigacoesPendentesOrdenadas.slice(0, 4).map((ob) => {
                            const color = ob.vencida ? 'bg-red-500' : ob.dias_restantes <= 3 ? 'bg-primary' : 'bg-amber-400';
                            const when = ob.vencida ? `Venceu há ${Math.abs(ob.dias_restantes)}d` : ob.dias_restantes === 0 ? 'Hoje' : `${ob.dias_restantes} dias`;
                            const podeAbrir = !!ob.documento_id;
                            return (
                                <button
                                    type="button"
                                    key={ob.id}
                                    onClick={podeAbrir ? () => navigate(`/arquivos?documento=${ob.documento_id}`) : undefined}
                                    className={cn('flex gap-3 border-t border-border py-3 text-left first:border-t-0', podeAbrir && 'cursor-pointer')}
                                >
                                    <span className={cn('mt-1.5 size-2 shrink-0 rounded-full', color)} />
                                    <div className="min-w-0 flex-1">
                                        <p className="text-[11px] font-semibold">
                                            {ob.data_validade_formatada} <span className={ob.vencida ? 'text-red-500' : 'text-primary'}>• {when}</span>
                                        </p>
                                        <p className="mt-1 text-xs font-medium">{ob.descricao}</p>
                                        {ob.documento_titulo && <p className="truncate text-[10px] text-muted-foreground">{ob.documento_titulo}</p>}
                                    </div>
                                    <ChevronRight className="mt-2 size-3.5 shrink-0 text-muted-foreground" />
                                </button>
                            );
                        }) : (
                            <p className="py-8 text-center text-xs text-muted-foreground">Nenhum compromisso pendente</p>
                        )}
                        {obrigacoesPendentes.length > 0 && (
                            <Button variant="link" onClick={() => navigate('/arquivos?obrigacoes=vencidas')} className="mt-2 self-start px-0 text-xs text-primary">
                                Ver todas as obrigações <ArrowRight className="ml-1 size-3" />
                            </Button>
                        )}
                    </CardContent>
                </Card>
            </section>

            {/* PIPELINE + ATENÇÃO */}
            <section className="grid gap-4 xl:grid-cols-[1.15fr_0.85fr]">
                <Card className="shadow-none">
                    <CardHeader className="flex flex-row items-center justify-between pb-3">
                        <CardTitle className="text-sm">Pipeline de documentos</CardTitle>
                    </CardHeader>
                    <CardContent className="pt-0">
                        <div className="grid grid-cols-5 gap-2">
                            {pipelineSteps.map((step) => (
                                <button
                                    type="button"
                                    key={step.key}
                                    onClick={() => navigate(`/arquivos?status=${step.key}`)}
                                    className="flex flex-col items-center gap-2 text-center"
                                >
                                    <div className={cn(
                                        'flex size-10 items-center justify-center rounded-full',
                                        step.key === 'enviado_assinatura' ? 'bg-primary text-white' : 'bg-muted text-muted-foreground'
                                    )}>
                                        {step.icon}
                                    </div>
                                    <p className="text-[10px] text-muted-foreground">{step.label}</p>
                                    <p className="text-sm font-semibold">{step.count}</p>
                                </button>
                            ))}
                        </div>
                        <Separator className="my-4" />
                        <Button variant="link" onClick={() => navigate('/arquivos')} className="w-full text-xs text-primary">
                            Ver pipeline completo <ArrowRight className="ml-1 size-3" />
                        </Button>
                    </CardContent>
                </Card>

                <Card className="shadow-none">
                    <CardHeader className="flex flex-row items-center justify-between pb-3">
                        <CardTitle className="text-sm">Precisam de atenção</CardTitle>
                        {attentionDocuments.length > 0 && <Badge variant="destructive">{attentionDocuments.length}</Badge>}
                    </CardHeader>
                    <CardContent className="flex flex-col gap-2 pt-0">
                        {attentionDocuments.length > 0 ? attentionDocuments.slice(0, 4).map((doc) => {
                            const vencido = doc.data_vencimento ? new Date(doc.data_vencimento) < hoje : false;
                            const reason = vencido ? 'Vencido' : doc.clausula_sensivel ? 'Atenção necessária' : doc.risco_ativo ? 'Risco declarado' : 'Vencendo em breve';
                            return (
                                <button
                                    type="button"
                                    key={doc.id}
                                    onClick={() => navigate(`/arquivos?documento=${doc.id}`)}
                                    className="flex items-center gap-3 rounded-lg border border-border p-3 text-left"
                                >
                                    <div className="flex size-7 shrink-0 items-center justify-center rounded-full bg-red-50 text-red-500">
                                        <ShieldAlert className="size-3.5" />
                                    </div>
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-[11px] font-semibold">{doc.titulo}</p>
                                        <p className="text-[10px] text-muted-foreground">{reason}</p>
                                    </div>
                                    <Badge variant="outline" className="hidden border-red-200 bg-red-50 text-[9px] text-red-600 sm:block">
                                        {reason.toUpperCase()}
                                    </Badge>
                                    <ChevronRight className="size-3.5 shrink-0 text-muted-foreground" />
                                </button>
                            );
                        }) : (
                            <p className="py-8 text-center text-xs text-muted-foreground">Nada precisa de atenção agora</p>
                        )}
                        {attentionDocuments.length > 0 && (
                            <Button variant="link" onClick={() => navigate('/arquivos')} className="mt-1 text-xs text-primary">
                                Ver todos os riscos <ArrowRight className="ml-1 size-3" />
                            </Button>
                        )}
                    </CardContent>
                </Card>
            </section>

            {/* OBRIGAÇÕES */}
            <section className="grid gap-3 sm:grid-cols-3">
                <button type="button" onClick={() => navigate('/arquivos?obrigacoes=vencidas')} className="text-left">
                    <MetricCard
                        icon={ShieldAlert}
                        label="Obrigações vencidas"
                        value={obrigacoesVencidas.length}
                        detail="Crítico"
                        tone="border-destructive/30 bg-destructive/10 text-destructive"
                        clickable
                    />
                </button>
                <button type="button" onClick={() => navigate('/arquivos?obrigacoes=vencendo_30')} className="text-left">
                    <MetricCard
                        icon={CalendarDays}
                        label="Obrigações vencendo"
                        value={obrigacoesVencendo.length}
                        detail="Nos próximos 30 dias"
                        tone="border-warning/30 bg-warning/10 text-warning"
                        clickable
                    />
                </button>
                <button type="button" onClick={() => navigate('/arquivos?obrigacoes=concluidas')} className="text-left">
                    <MetricCard
                        icon={CheckCircle2}
                        label="Obrigações concluídas"
                        value={obrigacoesConcluidas.length}
                        detail="OK"
                        clickable
                    />
                </button>
            </section>

            {/* RECENTES + 30 DIAS + DONUTS */}
            <section className="grid gap-4 lg:grid-cols-[minmax(0,1.4fr)_minmax(0,0.7fr)_minmax(0,1fr)_minmax(0,1fr)]">
                <Card className="shadow-none">
                    <CardHeader className="flex flex-row items-center justify-between pb-2">
                        <CardTitle className="text-sm">Documentos recentes</CardTitle>
                        <Button variant="link" onClick={() => navigate('/arquivos')} className="text-xs text-primary">Ver todos</Button>
                    </CardHeader>
                    <CardContent className="pt-0">
                        {recentDocuments.length > 0 ? recentDocuments.map((doc) => (
                            <button
                                type="button"
                                key={doc.id}
                                onClick={() => navigate(`/arquivos?documento=${doc.id}`)}
                                className="flex w-full items-center gap-2 border-t border-border py-3 text-left first:border-t-0"
                            >
                                <div className="flex size-7 shrink-0 items-center justify-center rounded-md bg-muted">
                                    <FileText className="size-3.5 text-muted-foreground" />
                                </div>
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-[11px] font-semibold">{doc.titulo}</p>
                                    <p className="text-[10px] text-muted-foreground">
                                        {doc.created_at ? new Date(doc.created_at).toLocaleDateString('pt-BR') : '—'} • Documento
                                    </p>
                                </div>
                                <Badge variant="outline" className="hidden text-[9px] sm:block">
                                    {(STATUS_LABEL[doc.status] || doc.status).toUpperCase()}
                                </Badge>
                                <ChevronRight className="size-3.5 shrink-0 text-muted-foreground" />
                            </button>
                        )) : (
                            <p className="py-8 text-center text-xs text-muted-foreground">Nenhum documento cadastrado</p>
                        )}
                    </CardContent>
                </Card>

                <Card className="shadow-none">
                    <CardHeader className="pb-2">
                        <CardTitle className="text-sm">Próximos 30 dias</CardTitle>
                    </CardHeader>
                    <CardContent className="flex flex-col gap-3 pt-0">
                        {[
                            [String(obrigacoesVencendo.length), 'Obrigações no período', false],
                            [String(obrigacoesVencidas.length), 'Obrigações urgentes', obrigacoesVencidas.length > 0],
                            [String(stats.vencendo30), 'Documentos vencendo', stats.vencendo30 > 0],
                            [String(stats.vencidos), 'Documentos vencidos', stats.vencidos > 0],
                            [String(documentosComRiscoTotal), 'Documentos com risco', documentosComRiscoTotal > 0],
                        ].map(([n, label, urgent]) => (
                            <div key={label as string} className="flex items-center gap-2">
                                <span className={cn('flex size-6 items-center justify-center rounded-md text-xs font-semibold', urgent ? 'bg-red-50 text-red-600' : 'bg-muted')}>
                                    {n as string}
                                </span>
                                <span className="text-[10px] text-muted-foreground">{label as string}</span>
                            </div>
                        ))}
                        <Button variant="link" onClick={() => navigate('/arquivos?obrigacoes=vencendo_30')} className="px-0 text-xs text-primary">
                            Ver agenda completa <ArrowRight className="ml-1 size-3" />
                        </Button>
                    </CardContent>
                </Card>

                <Card className="shadow-none">
                    <CardHeader className="pb-3">
                        <CardTitle className="text-sm">Por status</CardTitle>
                    </CardHeader>
                    <CardContent className="pt-0">
                        {statusSegments.length > 0 ? (
                            <DonutChart segments={statusSegments} centerLabel={String(stats.total)} />
                        ) : (
                            <p className="py-8 text-center text-xs text-muted-foreground">Sem dados</p>
                        )}
                    </CardContent>
                </Card>

                <Card className="shadow-none">
                    <CardHeader className="pb-3">
                        <CardTitle className="text-sm">Por tipo</CardTitle>
                    </CardHeader>
                    <CardContent className="pt-0">
                        {operationSegments.length > 0 ? (
                            <DonutChart segments={operationSegments} centerLabel={String(operationData.reduce((s, d) => s + d.value, 0))} />
                        ) : (
                            <p className="py-8 text-center text-xs text-muted-foreground">Nenhum documento cadastrado</p>
                        )}
                    </CardContent>
                </Card>
            </section>
        </div>
    );
}
