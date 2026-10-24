import React, { useState, useEffect, useRef, useCallback } from 'react';
import { useAuth } from '../components/AuthContext';
import { useToast } from '../components/ToastProvider';
import {
    Clock, Calendar, X, FileText, Download, Search, User, Briefcase, DollarSign, Loader2
} from 'lucide-react';
import { Button } from '../../components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card';
import { MetricCard } from '../../components/ui/metric-card';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

const API_URL = (import.meta as any).env?.VITE_API_URL || 'http://localhost:8000/api';

interface TimesheetEntry {
    id: number;
    demanda_id: number;
    usuario_id: number;
    inicio: string;
    fim: string;
    duracao_segundos: number;
    duracao_formatada: string;
    data: string;
    hora_inicio: string;
    hora_fim: string;
    demanda?: {
        id: number;
        titulo: string;
        categoria: string;
        empresa_id?: number;
        empresa?: { id: number; nome_fantasia: string };
    };
    usuario?: { id: number; name: string };
    valor_calculado?: number;
    valor_hora_usado?: number;
}

interface Advogado {
    id: number;
    name: string;
    email: string;
}

const RelatorioTimesheetPage: React.FC = () => {
    const { user } = useAuth();
    const toast = useToast();
    const isAdmin = (user as any)?.subtipo !== 'advogado';

    const [entries, setEntries] = useState<TimesheetEntry[]>([]);
    const [totalFormatado, setTotalFormatado] = useState('00:00:00');
    const [totalSegundos, setTotalSegundos] = useState(0);
    const [totalValor, setTotalValor] = useState(0);
    const [valorHoraGlobal, setValorHoraGlobal] = useState(0);
    const [loading, setLoading] = useState(true);
    const [advogados, setAdvogados] = useState<Advogado[]>([]);

    // Filters
    const [dataInicio, setDataInicio] = useState(
        new Date(new Date().getFullYear(), new Date().getMonth(), 1).toISOString().split('T')[0]
    );
    const [dataFim, setDataFim] = useState(new Date().toISOString().split('T')[0]);
    const [advogadoFilter, setAdvogadoFilter] = useState<number | ''>('');
    const [advFilterSearch, setAdvFilterSearch] = useState('');
    const [showAdvDropdown, setShowAdvDropdown] = useState(false);
    const [searchText, setSearchText] = useState('');
    const advDropdownRef = useRef<HTMLDivElement>(null);

    const [baixandoPdf, setBaixandoPdf] = useState(false);

    const getToken = () => localStorage.getItem('admin_token');
    const headers = () => ({
        'Authorization': `Bearer ${getToken()}`,
        'Content-Type': 'application/json',
    });

    const handleDownloadPdf = async () => {
        setBaixandoPdf(true);
        try {
            const params = new URLSearchParams({ data_inicio: dataInicio, data_fim: dataFim });
            if (advogadoFilter) params.append('usuario_id', String(advogadoFilter));
            const res = await fetch(`${API_URL}/admin/timesheet/relatorio-pdf?${params}`, {
                headers: { 'Authorization': `Bearer ${getToken()}` },
            });
            if (!res.ok) throw new Error('Erro ao gerar PDF');
            const blob = await res.blob();
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `relatorio_horas_${new Date().toISOString().split('T')[0]}.pdf`;
            document.body.appendChild(a);
            a.click();
            a.remove();
            window.URL.revokeObjectURL(url);
            toast.success('Sucesso', 'Relatório PDF gerado!');
        } catch {
            toast.error('Erro', 'Não foi possível gerar o relatório PDF');
        } finally {
            setBaixandoPdf(false);
        }
    };

    // Close dropdown on outside click
    useEffect(() => {
        const handler = (e: MouseEvent) => {
            if (advDropdownRef.current && !advDropdownRef.current.contains(e.target as Node)) {
                setShowAdvDropdown(false);
            }
        };
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, []);

    // Load advogados list for admin
    useEffect(() => {
        if (!isAdmin) return;
        const load = async () => {
            try {
                const res = await fetch(`${API_URL}/admin/demandas/dashboard`, { headers: headers() });
                if (res.ok) {
                    const d = await res.json();
                    setAdvogados(d.advogados || []);
                }
            } catch (e) { /* ok */ }
        };
        load();
    }, [isAdmin]);

    // Load report
    const carregarRelatorio = useCallback(async () => {
        setLoading(true);
        try {
            const params = new URLSearchParams({
                data_inicio: dataInicio,
                data_fim: dataFim,
            });
            if (advogadoFilter) params.append('usuario_id', String(advogadoFilter));

            const res = await fetch(`${API_URL}/admin/timesheet/relatorio?${params}`, { headers: headers() });
            if (res.ok) {
                const data = await res.json();
                setEntries(data.entries || []);
                setTotalFormatado(data.total_formatado || '00:00:00');
                setTotalSegundos(data.total_segundos || 0);
                setTotalValor(data.total_valor || 0);
                setValorHoraGlobal(data.valor_hora_global || 0);
            } else {
                toast.error('Erro', 'Não foi possível carregar o relatório');
            }
        } catch (e) {
            console.error(e);
            toast.error('Erro', 'Falha ao conectar com o servidor');
        } finally {
            setLoading(false);
        }
    }, [dataInicio, dataFim, advogadoFilter]);

    useEffect(() => {
        carregarRelatorio();
    }, [carregarRelatorio]);

    const formatarTempo = (segs: number) => {
        const h = Math.floor(segs / 3600);
        const m = Math.floor((segs % 3600) / 60);
        const s = Math.floor(segs % 60);
        return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
    };

    const formatarMoeda = (valor: number) => {
        return valor.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
    };

    // Group entries by date
    const entriesByDate = entries.reduce<Record<string, TimesheetEntry[]>>((acc, entry) => {
        const date = entry.data;
        if (!acc[date]) acc[date] = [];
        acc[date].push(entry);
        return acc;
    }, {});

    // Filter entries by search text
    const filteredEntries = searchText
        ? entries.filter(e =>
            e.demanda?.titulo.toLowerCase().includes(searchText.toLowerCase()) ||
            (e.demanda?.categoria || '').toLowerCase().includes(searchText.toLowerCase()) ||
            (e.demanda?.empresa?.nome_fantasia || '').toLowerCase().includes(searchText.toLowerCase()) ||
            (e.usuario?.name || '').toLowerCase().includes(searchText.toLowerCase())
        )
        : entries;

    // Group filtered entries by date
    const filteredByDate = filteredEntries.reduce<Record<string, TimesheetEntry[]>>((acc, entry) => {
        const date = entry.data;
        if (!acc[date]) acc[date] = [];
        acc[date].push(entry);
        return acc;
    }, {});

    // Per-advogado summary for admin
    const advogadoSummary = isAdmin && !advogadoFilter
        ? entries.reduce<Record<number, { name: string; totalSegundos: number; count: number }>>((acc, e) => {
            const uid = e.usuario_id;
            if (!acc[uid]) acc[uid] = { name: e.usuario?.name || `Usuário #${uid}`, totalSegundos: 0, count: 0 };
            acc[uid].totalSegundos += e.duracao_segundos;
            acc[uid].count += 1;
            return acc;
        }, {})
        : {};

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                title="Relatório de Horas"
                description="Controle de produtividade e faturamento por hora"
                actions={
                    <Button onClick={handleDownloadPdf} disabled={baixandoPdf}>
                        {baixandoPdf ? <Loader2 className="mr-2 size-4 animate-spin" /> : <Download className="mr-2 size-4" />}
                        {baixandoPdf ? 'Gerando...' : 'Baixar PDF'}
                    </Button>
                }
            />

            {/* Filters Card */}
            <Card className="shadow-none">
                <CardContent className="p-6">
                    <div className="flex flex-wrap items-end gap-4">
                        <div className="space-y-1.5">
                            <Label>Data Início</Label>
                            <Input type="date" value={dataInicio} onChange={e => setDataInicio(e.target.value)} />
                        </div>
                        <div className="space-y-1.5">
                            <Label>Data Fim</Label>
                            <Input type="date" value={dataFim} onChange={e => setDataFim(e.target.value)} />
                        </div>

                        {isAdmin && advogados.length > 0 && (
                            <div ref={advDropdownRef} className="relative space-y-1.5">
                                <Label>Operador</Label>
                                <div className="relative">
                                    <Input
                                        type="text"
                                        value={advFilterSearch}
                                        onChange={e => { setAdvFilterSearch(e.target.value); setShowAdvDropdown(true); }}
                                        onFocus={() => setShowAdvDropdown(true)}
                                        placeholder="Todos operadores..."
                                        className="w-52 pr-8"
                                    />
                                    {advogadoFilter && (
                                        <button type="button" onClick={() => { setAdvogadoFilter(''); setAdvFilterSearch(''); }} className="absolute right-2.5 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-destructive">
                                            <X size={14} />
                                        </button>
                                    )}
                                </div>
                                {showAdvDropdown && (
                                    <div className="absolute z-10 mt-1 w-full max-h-48 overflow-y-auto rounded-md border border-border bg-card shadow-lg">
                                        <div
                                            className={cn('cursor-pointer px-4 py-2.5 text-xs font-semibold hover:bg-accent', !advogadoFilter ? 'bg-primary/10 text-primary' : 'text-muted-foreground')}
                                            onClick={() => { setAdvogadoFilter(''); setAdvFilterSearch(''); setShowAdvDropdown(false); }}
                                        >Todos Operadores</div>
                                        {isAdmin && (
                                            <div
                                                className={cn('cursor-pointer px-4 py-2.5 text-xs font-semibold hover:bg-accent', advogadoFilter === (user as any)?.id ? 'bg-primary/10 text-primary' : 'text-foreground')}
                                                onClick={() => { setAdvogadoFilter((user as any)?.id); setAdvFilterSearch('Minhas Horas'); setShowAdvDropdown(false); }}
                                            >Minhas Horas</div>
                                        )}
                                        <div className="my-0.5 border-t border-border" />
                                        {advogados.filter(a => a.name.toLowerCase().includes(advFilterSearch.toLowerCase()) || advFilterSearch === 'Minhas Horas').map(adv => (
                                            <div
                                                key={adv.id}
                                                className={cn('cursor-pointer px-4 py-2.5 text-xs font-semibold hover:bg-accent', advogadoFilter === adv.id ? 'bg-primary/10 text-primary' : 'text-foreground')}
                                                onClick={() => { setAdvogadoFilter(adv.id); setAdvFilterSearch(adv.name); setShowAdvDropdown(false); }}
                                            >{adv.name}</div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}

                        <div className="min-w-[200px] flex-1 space-y-1.5">
                            <Label>Buscar</Label>
                            <div className="relative">
                                <Search size={14} className="absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                                <Input
                                    type="text"
                                    value={searchText}
                                    onChange={e => setSearchText(e.target.value)}
                                    placeholder="Buscar por demanda, categoria, empresa..."
                                    className="pl-9"
                                />
                            </div>
                        </div>
                    </div>
                </CardContent>
            </Card>

            {/* Summary Cards */}
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
                <MetricCard icon={Clock} label="Total Horas" value={totalFormatado} detail="No período" />
                <MetricCard icon={FileText} label="Registros" value={entries.length} detail="Lançamentos" />
                <MetricCard icon={Calendar} label="Dias Ativos" value={Object.keys(entriesByDate).length} detail="Com lançamento" />
                <MetricCard
                    icon={Briefcase}
                    label="Média/Dia"
                    value={Object.keys(entriesByDate).length > 0
                        ? formatarTempo(Math.floor(totalSegundos / Object.keys(entriesByDate).length))
                        : '00:00:00'}
                    detail="Horas por dia"
                />
                <MetricCard icon={DollarSign} label="Valor Total" value={formatarMoeda(totalValor)} detail="Faturamento" tone="border-success/30 bg-success/10 text-success" />
            </div>

            {/* Advogado Summary (admin only, when viewing all) */}
            {isAdmin && !advogadoFilter && Object.keys(advogadoSummary).length > 1 && (
                <Card className="shadow-none overflow-hidden p-0">
                    <CardHeader className="border-b py-4">
                        <CardTitle className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <User size={14} />
                            Horas por Operador
                        </CardTitle>
                    </CardHeader>
                    <div className="divide-y divide-border">
                        {Object.entries(advogadoSummary)
                            .sort(([, a], [, b]) => b.totalSegundos - a.totalSegundos)
                            .map(([uid, data]) => (
                                <div key={uid} className="flex items-center justify-between px-6 py-3 transition-colors hover:bg-muted/30">
                                    <div className="flex items-center gap-3">
                                        <div className="flex size-8 items-center justify-center rounded-lg bg-primary/10">
                                            <span className="text-xs font-bold text-primary">{data.name.charAt(0).toUpperCase()}</span>
                                        </div>
                                        <div>
                                            <p className="text-sm font-semibold">{data.name}</p>
                                            <p className="text-[10px] text-muted-foreground">{data.count} registros</p>
                                        </div>
                                    </div>
                                    <div className="text-right">
                                        <p className="text-sm font-semibold tabular-nums">{formatarTempo(data.totalSegundos)}</p>
                                        <div className="mt-1 h-1.5 w-24 rounded-full bg-muted">
                                            <div
                                                className="h-1.5 rounded-full bg-primary transition-all"
                                                style={{ width: `${Math.min((data.totalSegundos / totalSegundos) * 100, 100)}%` }}
                                            />
                                        </div>
                                    </div>
                                </div>
                            ))}
                    </div>
                </Card>
            )}

            {/* Entries Table */}
            <Card className="shadow-none overflow-hidden p-0">
                <CardHeader className="flex flex-row items-center justify-between border-b py-4">
                    <CardTitle className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                        <Clock size={14} />
                        Detalhamento
                    </CardTitle>
                    <span className="text-xs font-medium text-muted-foreground">{filteredEntries.length} registros</span>
                </CardHeader>

                {loading ? (
                    <div className="p-10 text-center">
                        <Loader2 className="mx-auto mb-3 size-8 animate-spin text-muted-foreground" />
                        <p className="text-xs font-medium text-muted-foreground">Carregando relatório...</p>
                    </div>
                ) : filteredEntries.length === 0 ? (
                    <div className="p-10 text-center">
                        <Clock className="mx-auto mb-3 text-muted-foreground/40" size={40} />
                        <p className="text-sm text-muted-foreground">Nenhum registro encontrado no período</p>
                    </div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b bg-muted/30">
                                    <th className="px-6 py-3 text-left text-[10px] font-semibold uppercase tracking-wide text-muted-foreground whitespace-nowrap">Data</th>
                                    <th className="px-6 py-3 text-left text-[10px] font-semibold uppercase tracking-wide text-muted-foreground whitespace-nowrap">Demanda</th>
                                    {isAdmin && <th className="px-6 py-3 text-left text-[10px] font-semibold uppercase tracking-wide text-muted-foreground whitespace-nowrap">Operador</th>}
                                    <th className="px-6 py-3 text-left text-[10px] font-semibold uppercase tracking-wide text-muted-foreground whitespace-nowrap">Empresa</th>
                                    <th className="px-6 py-3 text-left text-[10px] font-semibold uppercase tracking-wide text-muted-foreground whitespace-nowrap">Início</th>
                                    <th className="px-6 py-3 text-left text-[10px] font-semibold uppercase tracking-wide text-muted-foreground whitespace-nowrap">Fim</th>
                                    <th className="px-6 py-3 text-right text-[10px] font-semibold uppercase tracking-wide text-muted-foreground whitespace-nowrap">Duração</th>
                                    <th className="px-6 py-3 text-right text-[10px] font-semibold uppercase tracking-wide text-muted-foreground whitespace-nowrap">Valor/Hora</th>
                                    <th className="px-6 py-3 text-right text-[10px] font-semibold uppercase tracking-wide text-muted-foreground whitespace-nowrap">Valor</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border">
                                {Object.entries(filteredByDate).map(([date, dateEntries]) => (
                                    <React.Fragment key={date}>
                                        {dateEntries.map((entry, idx) => (
                                            <tr key={entry.id} className="transition-colors hover:bg-muted/30">
                                                {idx === 0 && (
                                                    <td rowSpan={dateEntries.length} className="px-6 py-3 align-top">
                                                        <span className="rounded-md bg-muted px-2.5 py-1 text-xs font-semibold">{date}</span>
                                                    </td>
                                                )}
                                                <td className="px-6 py-3 whitespace-nowrap">
                                                    <p className="text-xs font-semibold">{entry.demanda?.titulo || '—'}</p>
                                                    {entry.demanda?.categoria && (
                                                        <p className="text-[10px] text-muted-foreground">{entry.demanda.categoria}</p>
                                                    )}
                                                </td>
                                                {isAdmin && (
                                                    <td className="px-6 py-3 text-xs text-muted-foreground whitespace-nowrap">
                                                        {entry.usuario?.name || `#${entry.usuario_id}`}
                                                    </td>
                                                )}
                                                <td className="px-6 py-3 text-xs text-muted-foreground whitespace-nowrap">
                                                    {entry.demanda?.empresa?.nome_fantasia || '—'}
                                                </td>
                                                <td className="px-6 py-3 text-xs tabular-nums text-muted-foreground whitespace-nowrap">{entry.hora_inicio}</td>
                                                <td className="px-6 py-3 text-xs tabular-nums text-muted-foreground whitespace-nowrap">{entry.hora_fim}</td>
                                                <td className="px-6 py-3 text-right whitespace-nowrap">
                                                    <span className="text-xs font-semibold tabular-nums text-primary">{entry.duracao_formatada}</span>
                                                </td>
                                                <td className="px-6 py-3 text-right whitespace-nowrap">
                                                    <span className="text-xs font-medium tabular-nums text-muted-foreground">{formatarMoeda(entry.valor_hora_usado || 0)}</span>
                                                </td>
                                                <td className="px-6 py-3 text-right whitespace-nowrap">
                                                    <span className="text-xs font-semibold tabular-nums text-success">{formatarMoeda(entry.valor_calculado || 0)}</span>
                                                </td>
                                            </tr>
                                        ))}
                                        {/* Subtotal per date */}
                                        <tr className="bg-muted/30">
                                            <td colSpan={isAdmin ? 7 : 6} className="px-6 py-2 text-right">
                                                <span className="text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Subtotal {date}</span>
                                            </td>
                                            <td className="px-6 py-2 text-right whitespace-nowrap">
                                                <span className="text-xs font-semibold tabular-nums">
                                                    {formatarTempo(dateEntries.reduce((sum, e) => sum + e.duracao_segundos, 0))}
                                                </span>
                                            </td>
                                            <td className="px-6 py-2 text-right whitespace-nowrap">
                                                <span className="text-xs font-semibold tabular-nums text-success">
                                                    {formatarMoeda(dateEntries.reduce((sum, e) => sum + (e.valor_calculado || 0), 0))}
                                                </span>
                                            </td>
                                        </tr>
                                    </React.Fragment>
                                ))}
                                {/* Grand Total */}
                                <tr className="border-t-2 border-primary/20 bg-primary/5">
                                    <td colSpan={isAdmin ? 7 : 6} className="px-6 py-3 text-right">
                                        <span className="text-xs font-semibold uppercase tracking-wide text-primary">Total Geral</span>
                                    </td>
                                    <td className="px-6 py-3 text-right whitespace-nowrap">
                                        <span className="text-sm font-semibold tabular-nums text-primary">{totalFormatado}</span>
                                    </td>
                                    <td className="px-6 py-3 text-right whitespace-nowrap">
                                        <span className="text-sm font-semibold tabular-nums text-success">{formatarMoeda(totalValor)}</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                )}
            </Card>
        </div>
    );
};

export default RelatorioTimesheetPage;
