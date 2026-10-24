import React, { useState, useEffect, useRef, useCallback } from 'react';
import { useAuth } from '../components/AuthContext';
import { useToast } from '../components/ToastProvider';
import {
    Clock, Play, Square, Pause, Plus, FileText, Filter, CheckCircle, AlertCircle,
    Briefcase, Star, Calendar, ChevronDown, X, Trash2, Edit, Building2, Loader2
} from 'lucide-react';
import { Button } from '../../components/ui/button';
import { Card, CardContent } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Textarea } from '../../components/ui/textarea';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogDescription } from '../../components/ui/dialog';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

const API_URL = (import.meta as any).env?.VITE_API_URL || 'http://localhost:8000/api';

interface Demanda {
    id: number;
    titulo: string;
    descricao: string | null;
    categoria: string | null;
    status: string;
    prioridade: string;
    tempo_total_segundos: number;
    tempo_formatado: string;
    data_prazo: string | null;
    concluida_em: string | null;
    empresa_id: number | null;
    usuario_id: number;
    usuario?: { id: number; name: string; email: string };
    empresa?: { id: number; nome_fantasia: string } | null;
    timer_ativo: { id: number; inicio: string; segundos_corridos: number } | null;
    created_at: string;
}

interface DashboardData {
    total_demandas: number;
    pendentes: number;
    em_progresso: number;
    concluidas: number;
    horas_semana_segundos: number;
    horas_semana_formatado: string;
    demandas_concluidas_semana: number;
    timer_ativo: {
        entry_id: number;
        demanda_id: number;
        demanda_titulo: string;
        inicio: string;
        segundos_corridos: number;
    } | null;
    categorias: string[];
    advogados: { id: number; name: string; email: string }[];
}

interface Empresa {
    id: number;
    nome_fantasia: string;
}

const TimesheetPage: React.FC = () => {
    const { user } = useAuth();
    const isAdmin = (user as any)?.subtipo !== 'advogado';
    const toast = useToast();

    const [dashboard, setDashboard] = useState<DashboardData | null>(null);
    const [demandas, setDemandas] = useState<Demanda[]>([]);
    const [empresas, setEmpresas] = useState<Empresa[]>([]);
    const [loading, setLoading] = useState(true);
    const [filtro, setFiltro] = useState('');
    const [statusFilter, setStatusFilter] = useState('');
    const [advogadoFilter, setAdvogadoFilter] = useState<number | ''>('');
    const [advFilterSearch, setAdvFilterSearch] = useState('');
    const [showAdvFilterDropdown, setShowAdvFilterDropdown] = useState(false);
    const advFilterRef = useRef<HTMLDivElement>(null);
    const [showStatusDropdown, setShowStatusDropdown] = useState(false);
    const statusDropdownRef = useRef<HTMLDivElement>(null);

    // Timer state
    const [timerSegundos, setTimerSegundos] = useState(0);
    const [timerAtivo, setTimerAtivo] = useState(false);
    const [timerPausado, setTimerPausado] = useState(false);
    const [timerDemandaId, setTimerDemandaId] = useState<number | null>(null);
    const [timerDemandaTitulo, setTimerDemandaTitulo] = useState('');
    const timerRef = useRef<ReturnType<typeof setInterval> | null>(null);

    // Modal
    const [showModal, setShowModal] = useState(false);
    const [editingDemanda, setEditingDemanda] = useState<Demanda | null>(null);
    const [formData, setFormData] = useState({
        titulo: '',
        descricao: '',
        categoria: '',
        prioridade: 'media' as 'baixa' | 'media' | 'alta',
        empresa_id: '' as string | number,
        usuario_id: '' as string | number,
        data_prazo: '',
    });
    const [showPrioridadeDropdown, setShowPrioridadeDropdown] = useState(false);
    const prioridadeDropdownRef = useRef<HTMLDivElement>(null);

    // Relatório modal
    const [showRelatorio, setShowRelatorio] = useState(false);
    const [relatorioData, setRelatorioData] = useState<any>(null);
    const [relPeriodo, setRelPeriodo] = useState({
        data_inicio: new Date(new Date().getFullYear(), new Date().getMonth(), 1).toISOString().split('T')[0],
        data_fim: new Date().toISOString().split('T')[0],
    });

    // Confirmation modal
    const [confirmModal, setConfirmModal] = useState<{ show: boolean; title: string; message: string; onConfirm: () => void }>({ show: false, title: '', message: '', onConfirm: () => { } });

    // Manual entry modal
    const [showManualModal, setShowManualModal] = useState(false);
    const [manualLoading, setManualLoading] = useState(false);
    const [manualForm, setManualForm] = useState({
        demanda_id: '' as string | number,
        data: new Date().toISOString().split('T')[0],
        horas: 0,
        minutos: 0,
        observacao: '',
        valor_hora_raw: '',
    });
    const [manualDemandaSearch, setManualDemandaSearch] = useState('');
    const [showManualDemandaDropdown, setShowManualDemandaDropdown] = useState(false);
    const manualDemandaRef = useRef<HTMLDivElement>(null);

    // Searchable dropdown states
    const [empresaSearch, setEmpresaSearch] = useState('');
    const [showEmpresaDropdown, setShowEmpresaDropdown] = useState(false);
    const [advogadoSearch, setAdvogadoSearch] = useState('');
    const [showAdvogadoDropdown, setShowAdvogadoDropdown] = useState(false);
    const empresaDropdownRef = useRef<HTMLDivElement>(null);
    const advogadoDropdownRef = useRef<HTMLDivElement>(null);

    const getToken = () => localStorage.getItem('admin_token');
    const headers = () => ({
        'Authorization': `Bearer ${getToken()}`,
        'Content-Type': 'application/json',
    });

    // BRL currency mask: digits only, formats as R$ X.XXX,XX
    const handleValorHoraChange = (rawInput: string) => {
        const digits = rawInput.replace(/\D/g, '');
        setManualForm(prev => ({ ...prev, valor_hora_raw: digits }));
    };
    const formatValorHora = (digits: string) => {
        if (!digits) return '';
        const num = parseInt(digits, 10);
        return (num / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    };
    const getValorHoraNumeric = (digits: string): number | null => {
        if (!digits) return null;
        return parseInt(digits, 10) / 100;
    };

    const submitManualEntry = async () => {
        if (!manualForm.demanda_id) {
            toast.error('Erro', 'Selecione uma demanda');
            return;
        }
        if (manualForm.horas === 0 && manualForm.minutos === 0) {
            toast.error('Erro', 'Informe pelo menos 1 minuto');
            return;
        }
        setManualLoading(true);
        try {
            const body: any = {
                demanda_id: manualForm.demanda_id,
                data: manualForm.data,
                horas: manualForm.horas,
                minutos: manualForm.minutos,
                observacao: manualForm.observacao || null,
            };
            const valorNum = getValorHoraNumeric(manualForm.valor_hora_raw);
            if (valorNum !== null) body.valor_hora = valorNum;

            const res = await fetch(`${API_URL}/admin/timesheet/manual`, {
                method: 'POST',
                headers: headers(),
                body: JSON.stringify(body),
            });
            if (res.ok) {
                const data = await res.json();
                toast.success('Sucesso', data.message || 'Horas registradas!');
                setShowManualModal(false);
                setManualForm({ demanda_id: '', data: new Date().toISOString().split('T')[0], horas: 0, minutos: 0, observacao: '', valor_hora_raw: '' });
                setManualDemandaSearch('');
                carregarDados();
            } else {
                const err = await res.json().catch(() => ({}));
                toast.error('Erro', err.message || 'Falha ao registrar horas');
            }
        } catch {
            toast.error('Erro', 'Falha ao conectar com servidor');
        } finally {
            setManualLoading(false);
        }
    };

    const formatarTempo = (segs: number) => {
        segs = Math.abs(segs);
        const h = Math.floor(segs / 3600);
        const m = Math.floor((segs % 3600) / 60);
        const s = Math.floor(segs % 60);
        return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
    };

    // Load dashboard + demandas
    const carregarDados = useCallback(async () => {
        try {
            const [dashRes, demRes] = await Promise.all([
                fetch(`${API_URL}/admin/demandas/dashboard`, { headers: headers() }),
                fetch(`${API_URL}/admin/demandas?${statusFilter ? `status=${statusFilter}` : ''}`, { headers: headers() }),
            ]);
            if (dashRes.ok) {
                const d = await dashRes.json();
                setDashboard(d);
                // Sync timer
                if (d.timer_ativo) {
                    setTimerAtivo(true);
                    setTimerDemandaId(d.timer_ativo.demanda_id);
                    setTimerDemandaTitulo(d.timer_ativo.demanda_titulo);
                    setTimerSegundos(Math.floor(d.timer_ativo.segundos_corridos));
                }
            }
            if (demRes.ok) {
                setDemandas(await demRes.json());
            }
        } catch (e) {
            console.error('Erro:', e);
        } finally {
            setLoading(false);
        }
    }, [statusFilter]);

    // Load empresas for dropdown
    useEffect(() => {
        const loadEmpresas = async () => {
            try {
                const res = await fetch(`${API_URL}/admin/empresas`, { headers: headers() });
                if (res.ok) {
                    const data = await res.json();
                    const lista = (data.data || data || []).filter((e: any) => e.nome_fantasia);
                    setEmpresas(lista);
                }
            } catch (e) { /* ok */ }
        };
        if (isAdmin) loadEmpresas();
    }, [isAdmin]);

    useEffect(() => {
        carregarDados();
    }, [carregarDados]);

    // Timer interval
    useEffect(() => {
        if (timerAtivo) {
            timerRef.current = setInterval(() => setTimerSegundos(s => s + 1), 1000);
        } else if (timerRef.current) {
            clearInterval(timerRef.current);
        }
        return () => { if (timerRef.current) clearInterval(timerRef.current); };
    }, [timerAtivo]);

    // Close dropdowns on click outside
    useEffect(() => {
        const handler = (e: MouseEvent) => {
            if (empresaDropdownRef.current && !empresaDropdownRef.current.contains(e.target as Node)) setShowEmpresaDropdown(false);
            if (advogadoDropdownRef.current && !advogadoDropdownRef.current.contains(e.target as Node)) setShowAdvogadoDropdown(false);
            if (advFilterRef.current && !advFilterRef.current.contains(e.target as Node)) setShowAdvFilterDropdown(false);
            if (statusDropdownRef.current && !statusDropdownRef.current.contains(e.target as Node)) setShowStatusDropdown(false);
            if (prioridadeDropdownRef.current && !prioridadeDropdownRef.current.contains(e.target as Node)) setShowPrioridadeDropdown(false);
        };
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, []);

    // Horário local do navegador em formato YYYY-MM-DD HH:mm:ss
    const getClientTime = () => {
        const d = new Date();
        const pad = (n: number) => n.toString().padStart(2, '0');
        return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
    };

    // Iniciar timer
    const iniciarTimer = async (demandaId: number) => {
        try {
            const res = await fetch(`${API_URL}/admin/timesheet/iniciar`, {
                method: 'POST',
                headers: headers(),
                body: JSON.stringify({ demanda_id: demandaId, client_time: getClientTime() }),
            });
            if (res.ok) {
                const data = await res.json();
                setTimerAtivo(true);
                setTimerPausado(false);
                setTimerDemandaId(data.demanda_id);
                setTimerDemandaTitulo(data.demanda_titulo);
                setTimerSegundos(data.total_segundos_anteriores || 0);
                carregarDados();
                toast.success('Timer iniciado', `Cronômetro iniciado para "${data.demanda_titulo}"`);
            } else {
                toast.error('Erro', 'Não foi possível iniciar o timer');
            }
        } catch (e) { console.error(e); toast.error('Erro', 'Falha ao conectar com o servidor'); }
    };

    // Parar timer (finaliza e volta demanda para pendente)
    const pararTimer = async () => {
        try {
            const res = await fetch(`${API_URL}/admin/timesheet/parar`, {
                method: 'POST',
                headers: headers(),
                body: JSON.stringify({ client_time: getClientTime() }),
            });
            if (res.ok) {
                setTimerAtivo(false);
                setTimerPausado(false);
                setTimerDemandaId(null);
                setTimerDemandaTitulo('');
                setTimerSegundos(0);
                carregarDados();
                toast.success('Timer parado', 'Tempo registrado com sucesso');
            } else {
                toast.error('Erro', 'Não foi possível parar o timer');
            }
        } catch (e) { console.error(e); toast.error('Erro', 'Falha ao conectar com o servidor'); }
    };

    // Pausar timer (salva tempo mas mantém demanda em progresso — pode retomar)
    const pausarTimer = async () => {
        try {
            const res = await fetch(`${API_URL}/admin/timesheet/pausar`, {
                method: 'POST',
                headers: headers(),
                body: JSON.stringify({ client_time: getClientTime() }),
            });
            if (res.ok) {
                const data = await res.json();
                setTimerAtivo(false);
                setTimerPausado(true);
                // Manter demanda info e congelar o tempo
                setTimerSegundos(prev => prev); // congela
                carregarDados();
                toast.success('Timer pausado', 'Tempo salvo — retome quando quiser');
            } else {
                toast.error('Erro', 'Não foi possível pausar o timer');
            }
        } catch (e) { console.error(e); toast.error('Erro', 'Falha ao conectar com o servidor'); }
    };

    // Criar/editar demanda
    const salvarDemanda = async () => {
        const url = editingDemanda
            ? `${API_URL}/admin/demandas/${editingDemanda.id}`
            : `${API_URL}/admin/demandas`;
        const method = editingDemanda ? 'PUT' : 'POST';

        const body: any = { ...formData };
        if (!body.empresa_id) delete body.empresa_id;
        if (!body.usuario_id) delete body.usuario_id;
        if (!body.data_prazo) delete body.data_prazo;

        try {
            const res = await fetch(url, { method, headers: headers(), body: JSON.stringify(body) });
            if (res.ok) {
                setShowModal(false);
                setEditingDemanda(null);
                resetForm();
                carregarDados();
                toast.success(editingDemanda ? 'Demanda atualizada' : 'Demanda criada', editingDemanda ? 'Alterações salvas com sucesso' : 'Nova demanda criada com sucesso');
            } else {
                toast.error('Erro', 'Não foi possível salvar a demanda');
            }
        } catch (e) { console.error(e); toast.error('Erro', 'Falha ao conectar com o servidor'); }
    };

    // Excluir demanda
    const excluirDemanda = async (id: number) => {
        setConfirmModal({
            show: true,
            title: 'Excluir Demanda',
            message: 'Tem certeza que deseja excluir essa demanda? Essa ação não pode ser desfeita.',
            onConfirm: async () => {
                setConfirmModal(prev => ({ ...prev, show: false }));
                try {
                    const res = await fetch(`${API_URL}/admin/demandas/${id}`, { method: 'DELETE', headers: headers() });
                    if (res.ok) {
                        carregarDados();
                        toast.success('Demanda excluída', 'Demanda removida com sucesso');
                    } else {
                        toast.error('Erro', 'Não foi possível excluir a demanda');
                    }
                } catch (e) { console.error(e); toast.error('Erro', 'Falha ao conectar com o servidor'); }
            },
        });
    };

    // Concluir demanda
    const concluirDemanda = async (id: number) => {
        try {
            const res = await fetch(`${API_URL}/admin/demandas/${id}/concluir`, { method: 'PUT', headers: headers() });
            if (res.ok) {
                carregarDados();
                toast.success('Demanda concluída', 'Demanda marcada como concluída');
            } else {
                toast.error('Erro', 'Não foi possível concluir a demanda');
            }
        } catch (e) { console.error(e); toast.error('Erro', 'Falha ao conectar com o servidor'); }
    };

    // Relatório
    const carregarRelatorio = async () => {
        try {
            const res = await fetch(
                `${API_URL}/admin/timesheet/relatorio?data_inicio=${relPeriodo.data_inicio}&data_fim=${relPeriodo.data_fim}`,
                { headers: headers() }
            );
            if (res.ok) setRelatorioData(await res.json());
        } catch (e) { console.error(e); }
    };

    useEffect(() => {
        if (showRelatorio) carregarRelatorio();
    }, [showRelatorio, relPeriodo]);

    const resetForm = () => {
        setFormData({ titulo: '', descricao: '', categoria: '', prioridade: 'media', empresa_id: '', usuario_id: '', data_prazo: '' });
        setEmpresaSearch('');
        setAdvogadoSearch('');
    };

    const abrirEdicao = (d: Demanda) => {
        setEditingDemanda(d);
        setFormData({
            titulo: d.titulo,
            descricao: d.descricao || '',
            categoria: d.categoria || '',
            prioridade: d.prioridade as any,
            empresa_id: d.empresa_id || '',
            usuario_id: d.usuario_id || '',
            data_prazo: d.data_prazo ? d.data_prazo.split('T')[0] : '',
        });
        setShowModal(true);
        setEmpresaSearch(d.empresa?.nome_fantasia || '');
        const adv = dashboard?.advogados.find(a => a.id === d.usuario_id);
        setAdvogadoSearch(adv?.name || '');
    };

    const demandasFiltradas = demandas.filter(d => {
        if (filtro && !d.titulo.toLowerCase().includes(filtro.toLowerCase()) && !(d.categoria || '').toLowerCase().includes(filtro.toLowerCase())) return false;
        if (advogadoFilter && d.usuario_id !== advogadoFilter) return false;
        return true;
    });

    const prioridadeCor = (p: string) => {
        switch (p) {
            case 'alta': return 'border-destructive/30 bg-destructive/10 text-destructive';
            case 'media': return 'border-warning/30 bg-warning/10 text-warning';
            case 'baixa': return 'border-success/30 bg-success/10 text-success';
            default: return 'border-border bg-muted text-muted-foreground';
        }
    };

    const statusCor = (s: string) => {
        switch (s) {
            case 'em_progresso': return 'border-info/30 bg-info/10 text-info';
            case 'concluida': return 'border-success/30 bg-success/10 text-success';
            case 'cancelada': return 'border-destructive/30 bg-destructive/10 text-destructive';
            default: return 'border-warning/30 bg-warning/10 text-warning';
        }
    };

    const statusLabel = (s: string) => {
        switch (s) {
            case 'pendente': return 'Pendente';
            case 'em_progresso': return 'Em Progresso';
            case 'concluida': return 'Concluída';
            case 'cancelada': return 'Cancelada';
            default: return s;
        }
    };

    const statusOptions = [
        { value: '', label: 'Todos Status' },
        { value: 'pendente', label: 'Pendente' },
        { value: 'em_progresso', label: 'Em Progresso' },
        { value: 'concluida', label: 'Concluída' },
        { value: 'cancelada', label: 'Cancelada' },
    ];

    const prioridadeOptions = [
        { value: 'baixa', label: 'Baixa', cor: 'text-success' },
        { value: 'media', label: 'Média', cor: 'text-warning' },
        { value: 'alta', label: 'Alta', cor: 'text-destructive' },
    ];

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <div className="text-center">
                    <Loader2 className="mx-auto mb-4 size-8 animate-spin text-muted-foreground" />
                    <p className="text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Carregando...</p>
                </div>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                title="Gestão de Horas"
                description="Controle de produtividade e faturamento por hora"
                actions={
                    <>
                        <Button variant="outline" onClick={() => window.location.href = '/admin/relatorio-horas'}>
                            <FileText className="mr-2 size-4" />
                            Relatório
                        </Button>
                        <Button
                            variant="outline"
                            onClick={() => { setManualForm({ demanda_id: '', data: new Date().toISOString().split('T')[0], horas: 0, minutos: 0, observacao: '', valor_hora_raw: '' }); setManualDemandaSearch(''); setShowManualModal(true); }}
                        >
                            <Clock className="mr-2 size-4" />
                            Lançar Manual
                        </Button>
                        <Button onClick={() => { resetForm(); setEditingDemanda(null); setShowModal(true); }}>
                            <Plus className="mr-2 size-4" />
                            Nova Demanda
                        </Button>
                    </>
                }
            />

            {/* Timer Card */}
            <Card className="shadow-none">
                <CardContent className="p-6 lg:p-8">
                    <div className="flex flex-col items-center justify-between gap-4 sm:flex-row">
                        <div className="flex items-center gap-4">
                            <div className={cn('flex size-16 shrink-0 items-center justify-center rounded-2xl', timerAtivo ? 'bg-destructive/10' : timerPausado ? 'bg-warning/10' : 'bg-muted')}>
                                <Clock size={28} className={cn(timerAtivo ? 'animate-pulse text-destructive' : timerPausado ? 'text-warning' : 'text-muted-foreground')} />
                            </div>
                            <div>
                                <p className={cn('mb-1 text-[10px] font-semibold uppercase tracking-wide', timerAtivo ? 'text-destructive' : timerPausado ? 'text-warning' : 'text-muted-foreground')}>
                                    {timerAtivo ? 'Timer em execução' : timerPausado ? '⏸ Pausado' : 'Timesheet disponível'}
                                </p>
                                <p className="text-4xl font-semibold tracking-tight tabular-nums lg:text-5xl">
                                    {formatarTempo(timerSegundos)}
                                </p>
                                {(timerAtivo || timerPausado) && timerDemandaTitulo && (
                                    <p className="mt-1 max-w-xs truncate text-xs font-semibold text-primary">{timerDemandaTitulo}</p>
                                )}
                            </div>
                        </div>
                        {timerAtivo && (
                            <div className="flex items-center gap-2">
                                <Button className="bg-warning text-warning-foreground hover:bg-warning/90" onClick={pausarTimer}>
                                    <Pause className="mr-2 size-4" />
                                    Pausar
                                </Button>
                                <Button variant="destructive" onClick={pararTimer}>
                                    <Square className="mr-2 size-4" />
                                    Parar
                                </Button>
                            </div>
                        )}
                        {timerPausado && timerDemandaId && (
                            <div className="flex items-center gap-2">
                                <Button className="bg-success text-success-foreground hover:bg-success/90" onClick={() => iniciarTimer(timerDemandaId!)}>
                                    <Play className="mr-2 size-4" />
                                    Continuar
                                </Button>
                                <Button variant="outline" onClick={() => { setTimerPausado(false); setTimerDemandaId(null); setTimerDemandaTitulo(''); setTimerSegundos(0); }}>
                                    <X className="mr-2 size-4" />
                                    Descartar
                                </Button>
                            </div>
                        )}
                        {!timerAtivo && !timerPausado && (
                            <p className="text-xs italic text-muted-foreground">Inicie o tempo através de uma demanda abaixo</p>
                        )}
                    </div>
                </CardContent>
            </Card>

            <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
                {/* Demandas List */}
                <div className="space-y-4 lg:col-span-2">
                    {/* Filters */}
                    <div className="flex flex-wrap items-center gap-3">
                        <div className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <Briefcase size={14} />
                            Demandas
                        </div>
                        <div className="flex-1" />
                        <div ref={statusDropdownRef} className="relative">
                            <Button variant="outline" size="sm" className="min-w-[160px] justify-between" onClick={() => setShowStatusDropdown(v => !v)}>
                                <span className="flex-1 text-left">{statusFilter ? statusLabel(statusFilter) : 'Todos Status'}</span>
                                <ChevronDown size={12} />
                            </Button>
                            {showStatusDropdown && (
                                <div className="absolute z-10 mt-1 w-full overflow-hidden rounded-xl border border-border bg-card shadow-lg">
                                    {statusOptions.map(opt => (
                                        <div
                                            key={opt.value}
                                            className={cn('cursor-pointer px-4 py-2.5 text-xs font-semibold transition-all hover:bg-accent', statusFilter === opt.value ? 'bg-primary/10 text-primary' : 'text-foreground')}
                                            onClick={() => { setStatusFilter(opt.value); setShowStatusDropdown(false); }}
                                        >{opt.label}</div>
                                    ))}
                                </div>
                            )}
                        </div>
                        <div className="relative">
                            <Filter size={14} className="absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                type="text"
                                placeholder="Buscar demanda..."
                                value={filtro}
                                onChange={e => setFiltro(e.target.value)}
                                className="w-64 pl-9"
                            />
                        </div>
                        {isAdmin && dashboard && dashboard.advogados.length > 0 && (
                            <div ref={advFilterRef} className="relative">
                                <div className="relative">
                                    <Input
                                        type="text"
                                        value={advFilterSearch}
                                        onChange={e => { setAdvFilterSearch(e.target.value); setShowAdvFilterDropdown(true); }}
                                        onFocus={() => setShowAdvFilterDropdown(true)}
                                        placeholder="Operador..."
                                        className="w-48"
                                    />
                                    {advogadoFilter && (
                                        <button type="button" onClick={() => { setAdvogadoFilter(''); setAdvFilterSearch(''); }} className="absolute right-2 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-destructive">
                                            <X size={12} />
                                        </button>
                                    )}
                                </div>
                                {showAdvFilterDropdown && (
                                    <div className="absolute z-10 mt-1 max-h-48 w-full overflow-y-auto rounded-xl border border-border bg-card shadow-lg">
                                        <div
                                            className={cn('cursor-pointer px-4 py-2 text-xs font-semibold hover:bg-accent', !advogadoFilter ? 'bg-primary/10 text-primary' : 'text-muted-foreground')}
                                            onClick={() => { setAdvogadoFilter(''); setAdvFilterSearch(''); setShowAdvFilterDropdown(false); }}
                                        >Todos</div>
                                        <div
                                            className={cn('cursor-pointer px-4 py-2 text-xs font-semibold hover:bg-accent', advogadoFilter === (user as any)?.id ? 'bg-primary/10 text-primary' : 'text-foreground')}
                                            onClick={() => { setAdvogadoFilter((user as any)?.id); setAdvFilterSearch('Minhas Demandas'); setShowAdvFilterDropdown(false); }}
                                        >Minhas Demandas</div>
                                        <div className="my-1 border-t border-border" />
                                        {dashboard.advogados.filter(a => a.name.toLowerCase().includes(advFilterSearch.toLowerCase()) || advFilterSearch === 'Minhas Demandas').map(adv => (
                                            <div
                                                key={adv.id}
                                                className={cn('cursor-pointer px-4 py-2 text-xs font-semibold hover:bg-accent', advogadoFilter === adv.id ? 'bg-primary/10 text-primary' : 'text-foreground')}
                                                onClick={() => { setAdvogadoFilter(adv.id); setAdvFilterSearch(adv.name); setShowAdvFilterDropdown(false); }}
                                            >{adv.name}</div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}
                    </div>

                    {/* Demand Cards */}
                    <div className="space-y-3">
                        {demandasFiltradas.length === 0 ? (
                            <Card className="shadow-none">
                                <CardContent className="p-10 text-center">
                                    <Briefcase className="mx-auto mb-3 text-muted-foreground/40" size={40} />
                                    <p className="text-sm text-muted-foreground">Nenhuma demanda encontrada</p>
                                </CardContent>
                            </Card>
                        ) : (
                            demandasFiltradas.map(d => (
                                <Card key={d.id} className={cn('shadow-none transition-all hover:shadow-sm', d.timer_ativo && 'border-primary/30')}>
                                    <CardContent className="p-4">
                                        <div className="flex items-center gap-3">
                                            <div className={cn('flex shrink-0 items-center justify-center rounded-lg p-2', d.status === 'concluida' ? 'bg-success/10' : 'bg-primary/10')}>
                                                {d.status === 'concluida' ? <CheckCircle size={18} className="text-success" /> : <Briefcase size={18} className="text-primary" />}
                                            </div>
                                            <div className="min-w-0 flex-1">
                                                <div className="mb-0.5 flex items-center gap-2">
                                                    {d.empresa && (
                                                        <span className="text-[9px] font-semibold uppercase tracking-wide text-muted-foreground">{d.empresa.nome_fantasia}</span>
                                                    )}
                                                    {d.categoria && (
                                                        <span className="text-[9px] font-semibold uppercase tracking-wide text-primary/70">• {d.categoria}</span>
                                                    )}
                                                </div>
                                                <p className="truncate text-sm font-semibold">{d.titulo}</p>
                                                <div className="mt-1 flex flex-wrap items-center gap-2">
                                                    <Badge variant="outline" className={cn('text-[9px] font-semibold uppercase', statusCor(d.status))}>
                                                        {statusLabel(d.status)}
                                                    </Badge>
                                                    <Badge variant="outline" className={cn('text-[9px] font-semibold uppercase', prioridadeCor(d.prioridade))}>
                                                        {d.prioridade}
                                                    </Badge>
                                                    <span className="font-mono text-[10px] text-muted-foreground">
                                                        ⏱ {d.tempo_formatado}
                                                    </span>
                                                    {d.data_prazo && (
                                                        <span className="flex items-center gap-1 text-[10px] text-muted-foreground">
                                                            <Calendar size={10} />
                                                            {new Date(d.data_prazo).toLocaleDateString('pt-BR')}
                                                        </span>
                                                    )}
                                                    {isAdmin && d.usuario && (
                                                        <span className="text-[10px] font-medium text-muted-foreground">👤 {d.usuario.name}</span>
                                                    )}
                                                </div>
                                            </div>
                                            <div className="flex shrink-0 items-center gap-1">
                                                {d.status !== 'concluida' && d.status !== 'cancelada' && (
                                                    <>
                                                        {d.timer_ativo ? (
                                                            <div className="flex items-center gap-1">
                                                                <Button size="icon" className="bg-warning text-warning-foreground hover:bg-warning/90" onClick={pausarTimer} title="Pausar timer">
                                                                    <Pause size={16} />
                                                                </Button>
                                                                <Button size="icon" variant="destructive" onClick={pararTimer} title="Parar timer">
                                                                    <Square size={16} />
                                                                </Button>
                                                            </div>
                                                        ) : (
                                                            <Button size="icon" onClick={() => iniciarTimer(d.id)} disabled={timerAtivo && timerDemandaId !== d.id} title="Iniciar timer">
                                                                <Play size={16} />
                                                            </Button>
                                                        )}
                                                        <Button variant="ghost" size="icon" className="text-success hover:bg-success/10" onClick={() => concluirDemanda(d.id)} title="Concluir">
                                                            <CheckCircle size={16} />
                                                        </Button>
                                                    </>
                                                )}
                                                <Button variant="ghost" size="icon" onClick={() => abrirEdicao(d)} title="Editar">
                                                    <Edit size={14} />
                                                </Button>
                                                <Button variant="ghost" size="icon" className="text-destructive hover:bg-destructive/10" onClick={() => excluirDemanda(d.id)} title="Excluir">
                                                    <Trash2 size={14} />
                                                </Button>
                                            </div>
                                        </div>
                                    </CardContent>
                                </Card>
                            ))
                        )}
                    </div>
                </div>

                {/* Sidebar */}
                <div className="space-y-4">
                    {/* Especialidades */}
                    {dashboard && dashboard.categorias.length > 0 && (
                        <Card className="shadow-none">
                            <CardContent className="p-5">
                                <div className="mb-3 flex items-center gap-2">
                                    <Star size={14} className="text-primary" />
                                    <p className="text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Suas Especialidades</p>
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    {dashboard.categorias.map(c => (
                                        <Badge key={c} variant="outline" className="gap-1 border-primary/20 bg-primary/5 text-primary">
                                            <Star size={10} className="text-primary/50" />
                                            {c}
                                        </Badge>
                                    ))}
                                </div>
                            </CardContent>
                        </Card>
                    )}

                    {/* Resumo Semanal */}
                    {dashboard && (
                        <Card className="shadow-none border-none bg-primary text-primary-foreground">
                            <CardContent className="p-5">
                                <p className="mb-4 text-[10px] font-semibold uppercase tracking-wide text-primary-foreground/70">Resumo Semanal</p>
                                <div className="space-y-3">
                                    <div className="flex items-center justify-between">
                                        <span className="text-xs font-medium text-primary-foreground/80">Horas Faturadas</span>
                                        <span className="text-lg font-semibold tabular-nums">{dashboard.horas_semana_formatado}</span>
                                    </div>
                                    <div className="flex items-center justify-between">
                                        <span className="text-xs font-medium text-primary-foreground/80">Demandas Concluídas</span>
                                        <span className="text-lg font-semibold">{dashboard.demandas_concluidas_semana}</span>
                                    </div>
                                </div>
                            </CardContent>
                        </Card>
                    )}

                    {/* Stats */}
                    {dashboard && (
                        <Card className="shadow-none">
                            <CardContent className="p-5">
                                <p className="mb-3 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Visão Geral</p>
                                <div className="grid grid-cols-2 gap-3">
                                    <div className="rounded-lg bg-warning/10 p-3 text-center">
                                        <p className="text-xl font-semibold text-warning">{dashboard.pendentes}</p>
                                        <p className="text-[9px] font-semibold uppercase tracking-wide text-warning">Pendentes</p>
                                    </div>
                                    <div className="rounded-lg bg-info/10 p-3 text-center">
                                        <p className="text-xl font-semibold text-info">{dashboard.em_progresso}</p>
                                        <p className="text-[9px] font-semibold uppercase tracking-wide text-info">Em Progresso</p>
                                    </div>
                                    <div className="rounded-lg bg-success/10 p-3 text-center">
                                        <p className="text-xl font-semibold text-success">{dashboard.concluidas}</p>
                                        <p className="text-[9px] font-semibold uppercase tracking-wide text-success">Concluídas</p>
                                    </div>
                                    <div className="rounded-lg bg-muted p-3 text-center">
                                        <p className="text-xl font-semibold">{dashboard.total_demandas}</p>
                                        <p className="text-[9px] font-semibold uppercase tracking-wide text-muted-foreground">Total</p>
                                    </div>
                                </div>
                            </CardContent>
                        </Card>
                    )}
                </div>
            </div>

            {/* Modal Nova Demanda */}
            <Dialog open={showModal} onOpenChange={setShowModal}>
                <DialogContent className="ds max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>{editingDemanda ? 'Editar Demanda' : 'Nova Demanda'}</DialogTitle>
                    </DialogHeader>
                    <div className="space-y-4">
                        <div className="space-y-1.5">
                            <Label>Título *</Label>
                            <Input
                                type="text"
                                value={formData.titulo}
                                onChange={e => setFormData({ ...formData, titulo: e.target.value })}
                                placeholder="Ex: Revisão de contrato social"
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label>Descrição</Label>
                            <Textarea
                                value={formData.descricao}
                                onChange={e => setFormData({ ...formData, descricao: e.target.value })}
                                className="h-20 resize-none"
                                placeholder="Detalhes da demanda..."
                            />
                        </div>
                        <div className="grid grid-cols-2 gap-4">
                            <div className="space-y-1.5">
                                <Label>Categoria</Label>
                                <Input
                                    type="text"
                                    value={formData.categoria}
                                    onChange={e => setFormData({ ...formData, categoria: e.target.value })}
                                    placeholder="Ex: Contratos"
                                />
                            </div>
                            <div ref={prioridadeDropdownRef} className="relative space-y-1.5">
                                <Label>Prioridade</Label>
                                <Button type="button" variant="outline" className="w-full justify-between" onClick={() => setShowPrioridadeDropdown(v => !v)}>
                                    <span>{formData.prioridade === 'baixa' ? 'Baixa' : formData.prioridade === 'alta' ? 'Alta' : 'Média'}</span>
                                    <ChevronDown size={14} className="text-muted-foreground" />
                                </Button>
                                {showPrioridadeDropdown && (
                                    <div className="absolute z-10 mt-1 w-full overflow-hidden rounded-xl border border-border bg-card shadow-lg">
                                        {prioridadeOptions.map(opt => (
                                            <div
                                                key={opt.value}
                                                className={cn('cursor-pointer px-4 py-2.5 text-sm transition-all hover:bg-accent', formData.prioridade === opt.value ? cn('bg-primary/10 font-semibold', opt.cor) : 'text-foreground')}
                                                onClick={() => { setFormData({ ...formData, prioridade: opt.value as any }); setShowPrioridadeDropdown(false); }}
                                            >{opt.label}</div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-4">
                            <div ref={empresaDropdownRef} className="relative space-y-1.5">
                                <Label>Empresa (opcional)</Label>
                                <div className="relative">
                                    <Input
                                        type="text"
                                        value={empresaSearch}
                                        onChange={e => { setEmpresaSearch(e.target.value); setShowEmpresaDropdown(true); if (!e.target.value) setFormData({ ...formData, empresa_id: '' }); }}
                                        onFocus={() => setShowEmpresaDropdown(true)}
                                        placeholder="Buscar empresa..."
                                    />
                                    {formData.empresa_id && (
                                        <button type="button" onClick={() => { setFormData({ ...formData, empresa_id: '' }); setEmpresaSearch(''); }} className="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-destructive">
                                            <X size={14} />
                                        </button>
                                    )}
                                </div>
                                {showEmpresaDropdown && (
                                    <div className="absolute z-10 mt-1 max-h-40 w-full overflow-y-auto rounded-xl border border-border bg-card shadow-lg">
                                        <div
                                            className={cn('cursor-pointer px-4 py-2 text-sm hover:bg-accent', !formData.empresa_id ? 'bg-primary/10 font-semibold text-primary' : 'text-muted-foreground')}
                                            onClick={() => { setFormData({ ...formData, empresa_id: '' }); setEmpresaSearch(''); setShowEmpresaDropdown(false); }}
                                        >Sem empresa</div>
                                        {empresas.filter(e => (e.nome_fantasia || '').toLowerCase().includes(empresaSearch.toLowerCase())).map(emp => (
                                            <div
                                                key={emp.id}
                                                className={cn('cursor-pointer px-4 py-2 text-sm hover:bg-accent', String(formData.empresa_id) === String(emp.id) ? 'bg-primary/10 font-semibold text-primary' : 'text-foreground')}
                                                onClick={() => { setFormData({ ...formData, empresa_id: emp.id }); setEmpresaSearch(emp.nome_fantasia || ''); setShowEmpresaDropdown(false); }}
                                            >{emp.nome_fantasia || `Empresa #${emp.id}`}</div>
                                        ))}
                                    </div>
                                )}
                            </div>
                            <div className="space-y-1.5">
                                <Label>Prazo</Label>
                                <Input
                                    type="date"
                                    value={formData.data_prazo}
                                    onChange={e => setFormData({ ...formData, data_prazo: e.target.value })}
                                />
                            </div>
                        </div>
                        {isAdmin && dashboard && dashboard.advogados.length > 0 && (
                            <div ref={advogadoDropdownRef} className="relative space-y-1.5">
                                <Label>Atribuir ao Operador</Label>
                                <div className="relative">
                                    <Input
                                        type="text"
                                        value={advogadoSearch}
                                        onChange={e => { setAdvogadoSearch(e.target.value); setShowAdvogadoDropdown(true); if (!e.target.value) setFormData({ ...formData, usuario_id: '' }); }}
                                        onFocus={() => setShowAdvogadoDropdown(true)}
                                        placeholder="Buscar operador..."
                                    />
                                    {formData.usuario_id && (
                                        <button type="button" onClick={() => { setFormData({ ...formData, usuario_id: '' }); setAdvogadoSearch(''); }} className="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-destructive">
                                            <X size={14} />
                                        </button>
                                    )}
                                </div>
                                {showAdvogadoDropdown && (
                                    <div className="absolute z-10 mt-1 max-h-40 w-full overflow-y-auto rounded-xl border border-border bg-card shadow-lg">
                                        <div
                                            className={cn('cursor-pointer px-4 py-2 text-sm hover:bg-accent', !formData.usuario_id ? 'bg-primary/10 font-semibold text-primary' : 'text-muted-foreground')}
                                            onClick={() => { setFormData({ ...formData, usuario_id: '' }); setAdvogadoSearch(''); setShowAdvogadoDropdown(false); }}
                                        >Eu mesmo</div>
                                        {dashboard.advogados.filter(a => a.name.toLowerCase().includes(advogadoSearch.toLowerCase())).map(adv => (
                                            <div
                                                key={adv.id}
                                                className={cn('cursor-pointer px-4 py-2 text-sm hover:bg-accent', String(formData.usuario_id) === String(adv.id) ? 'bg-primary/10 font-semibold text-primary' : 'text-foreground')}
                                                onClick={() => { setFormData({ ...formData, usuario_id: adv.id }); setAdvogadoSearch(adv.name); setShowAdvogadoDropdown(false); }}
                                            >{adv.name}</div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setShowModal(false)}>Cancelar</Button>
                        <Button onClick={salvarDemanda} disabled={!formData.titulo.trim()}>
                            {editingDemanda ? 'Salvar' : 'Criar Demanda'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Modal Relatório de Horas */}
            <Dialog open={showRelatorio} onOpenChange={setShowRelatorio}>
                <DialogContent className="ds flex max-h-[85vh] max-w-4xl flex-col overflow-hidden">
                    <DialogHeader>
                        <DialogTitle>Relatório de Horas</DialogTitle>
                    </DialogHeader>
                    <div className="flex-1 overflow-y-auto">
                        <div className="mb-6 flex items-center gap-3">
                            <div className="space-y-1.5">
                                <Label>Início</Label>
                                <Input type="date" value={relPeriodo.data_inicio} onChange={e => setRelPeriodo({ ...relPeriodo, data_inicio: e.target.value })} />
                            </div>
                            <div className="space-y-1.5">
                                <Label>Fim</Label>
                                <Input type="date" value={relPeriodo.data_fim} onChange={e => setRelPeriodo({ ...relPeriodo, data_fim: e.target.value })} />
                            </div>
                            {relatorioData && (
                                <div className="ml-auto text-right">
                                    <p className="text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Total</p>
                                    <p className="text-2xl font-semibold tabular-nums text-primary">{relatorioData.total_formatado}</p>
                                </div>
                            )}
                        </div>

                        {relatorioData && relatorioData.entries.length > 0 ? (
                            <div className="overflow-x-auto">
                                <table className="w-full text-xs">
                                    <thead>
                                        <tr className="border-b-2 border-border">
                                            <th className="px-2 py-3 text-left text-[10px] font-semibold uppercase tracking-wide text-muted-foreground whitespace-nowrap">Data</th>
                                            <th className="px-2 py-3 text-left text-[10px] font-semibold uppercase tracking-wide text-muted-foreground whitespace-nowrap">Demanda</th>
                                            <th className="px-2 py-3 text-left text-[10px] font-semibold uppercase tracking-wide text-muted-foreground whitespace-nowrap">Categoria</th>
                                            <th className="px-2 py-3 text-center text-[10px] font-semibold uppercase tracking-wide text-muted-foreground whitespace-nowrap">Início</th>
                                            <th className="px-2 py-3 text-center text-[10px] font-semibold uppercase tracking-wide text-muted-foreground whitespace-nowrap">Fim</th>
                                            <th className="px-2 py-3 text-right text-[10px] font-semibold uppercase tracking-wide text-muted-foreground whitespace-nowrap">Duração</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {relatorioData.entries.map((e: any) => (
                                            <tr key={e.id} className="border-b border-border hover:bg-muted/30">
                                                <td className="px-2 py-2.5 font-medium text-muted-foreground whitespace-nowrap">{e.data}</td>
                                                <td className="px-2 py-2.5 font-semibold whitespace-nowrap">{e.demanda?.titulo || '—'}</td>
                                                <td className="px-2 py-2.5 text-muted-foreground whitespace-nowrap">{e.demanda?.categoria || '—'}</td>
                                                <td className="px-2 py-2.5 text-center text-muted-foreground whitespace-nowrap">{e.hora_inicio}</td>
                                                <td className="px-2 py-2.5 text-center text-muted-foreground whitespace-nowrap">{e.hora_fim}</td>
                                                <td className="px-2 py-2.5 text-right font-semibold tabular-nums text-primary whitespace-nowrap">{e.duracao_formatada}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        ) : (
                            <div className="py-10 text-center">
                                <FileText className="mx-auto mb-3 text-muted-foreground/40" size={40} />
                                <p className="text-sm text-muted-foreground">Nenhum registro no período</p>
                            </div>
                        )}
                    </div>
                </DialogContent>
            </Dialog>

            {/* Confirmation Modal */}
            <Dialog open={confirmModal.show} onOpenChange={(open) => !open && setConfirmModal(prev => ({ ...prev, show: false }))}>
                <DialogContent className="ds max-w-md">
                    <div className="text-center">
                        <div className="mx-auto mb-4 flex size-14 items-center justify-center rounded-full bg-destructive/10">
                            <AlertCircle size={28} className="text-destructive" />
                        </div>
                        <DialogTitle>{confirmModal.title}</DialogTitle>
                        <DialogDescription className="mt-2">{confirmModal.message}</DialogDescription>
                    </div>
                    <DialogFooter className="sm:justify-center">
                        <Button variant="outline" onClick={() => setConfirmModal(prev => ({ ...prev, show: false }))}>Cancelar</Button>
                        <Button variant="destructive" onClick={confirmModal.onConfirm}>Excluir</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Manual Entry Modal */}
            <Dialog open={showManualModal} onOpenChange={setShowManualModal}>
                <DialogContent className="ds max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Lançamento Manual de Horas</DialogTitle>
                        <DialogDescription>Registre horas manualmente para uma demanda</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4">
                        <div ref={manualDemandaRef} className="relative space-y-1.5">
                            <Label>Demanda *</Label>
                            <Input
                                type="text"
                                value={manualDemandaSearch}
                                onChange={e => { setManualDemandaSearch(e.target.value); setShowManualDemandaDropdown(true); }}
                                onFocus={() => setShowManualDemandaDropdown(true)}
                                placeholder="Buscar demanda..."
                            />
                            {showManualDemandaDropdown && (
                                <div className="absolute z-10 mt-1 max-h-48 w-full overflow-y-auto rounded-xl border border-border bg-card shadow-lg">
                                    {demandas.filter(d => d.titulo.toLowerCase().includes(manualDemandaSearch.toLowerCase())).map(d => (
                                        <div
                                            key={d.id}
                                            className={cn('cursor-pointer px-4 py-2.5 text-xs font-semibold hover:bg-accent', manualForm.demanda_id === d.id ? 'bg-primary/10 text-primary' : 'text-foreground')}
                                            onClick={() => { setManualForm(prev => ({ ...prev, demanda_id: d.id })); setManualDemandaSearch(d.titulo); setShowManualDemandaDropdown(false); }}
                                        >{d.titulo}</div>
                                    ))}
                                    {demandas.filter(d => d.titulo.toLowerCase().includes(manualDemandaSearch.toLowerCase())).length === 0 && (
                                        <div className="px-4 py-3 text-center text-xs text-muted-foreground">Nenhuma demanda encontrada</div>
                                    )}
                                </div>
                            )}
                        </div>

                        <div className="space-y-1.5">
                            <Label>Data *</Label>
                            <Input type="date" value={manualForm.data} onChange={e => setManualForm(prev => ({ ...prev, data: e.target.value }))} />
                        </div>

                        <div className="grid grid-cols-2 gap-4">
                            <div className="space-y-1.5">
                                <Label>Horas *</Label>
                                <Input
                                    type="number"
                                    min={0}
                                    max={23}
                                    value={manualForm.horas}
                                    onChange={e => setManualForm(prev => ({ ...prev, horas: parseInt(e.target.value) || 0 }))}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label>Minutos *</Label>
                                <Input
                                    type="number"
                                    min={0}
                                    max={59}
                                    value={manualForm.minutos}
                                    onChange={e => setManualForm(prev => ({ ...prev, minutos: parseInt(e.target.value) || 0 }))}
                                />
                            </div>
                        </div>

                        {isAdmin && (
                            <div className="space-y-1.5">
                                <Label>Valor/Hora (R$) <span className="normal-case text-muted-foreground">— deixe vazio para usar o padrão</span></Label>
                                <div className="relative">
                                    <span className="absolute left-4 top-1/2 -translate-y-1/2 text-sm font-semibold text-muted-foreground">R$</span>
                                    <Input
                                        type="text"
                                        inputMode="numeric"
                                        value={formatValorHora(manualForm.valor_hora_raw)}
                                        onChange={e => handleValorHoraChange(e.target.value)}
                                        placeholder="0,00"
                                        className="pl-12"
                                    />
                                </div>
                            </div>
                        )}

                        <div className="space-y-1.5">
                            <Label>Observação</Label>
                            <Textarea
                                value={manualForm.observacao}
                                onChange={e => setManualForm(prev => ({ ...prev, observacao: e.target.value }))}
                                placeholder="Descrição do trabalho realizado..."
                                rows={3}
                            />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setShowManualModal(false)}>Cancelar</Button>
                        <Button className="bg-success text-success-foreground hover:bg-success/90" onClick={submitManualEntry} disabled={manualLoading}>
                            {manualLoading ? 'Salvando...' : 'Registrar Horas'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
};

export default TimesheetPage;
