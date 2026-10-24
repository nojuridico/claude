import React, { useState, useEffect } from 'react';
import {
  Building2,
  CreditCard,
  FileText,
  DollarSign,
  TrendingUp,
  Activity,
  Users,
  Info,
  FilePlus,
} from 'lucide-react';
import { useAuth } from '../components/AuthContext';
import TimesheetPage from './TimesheetPage';
import { KpiCard } from '../../components/ui/kpi-card';
import { Card, CardContent } from '../../components/ui/card';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '../../components/ui/tooltip';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface DailyActivityBucket {
  date: string; // YYYY-MM-DD
  label: string; // short display label, e.g. "23/08"
  count: number;
}

const DashboardPage: React.FC = () => {
  const { user } = useAuth();

  // Todos os números "de topo" do dashboard (os 4 KPIs + receita + o card de
  // documentos/empresas novas) vêm de um único endpoint real:
  // GET /admin/dashboard/resumo (App\Http\Controllers\Admin\AdminDashboardController).
  // Antes, os 4 KPIs (Empresas/Planos/Assinaturas/Pagamentos) e a Receita total eram
  // calculados no front com `.length`/`.reduce` sobre `empresaService.list()` etc. —
  // esses endpoints paginam 15 itens por página, então com mais de 15 registros os
  // cards mostravam só a primeira página, não o total (a causa real de "os indicadores
  // funcionam?"). Agora os totais são `count()`/`sum()` direto no banco.
  const [resumo, setResumo] = useState({
    documentosCriados: 0,
    novasEmpresas: 0,
    totalEmpresas: 0,
    totalPlanos: 0,
    totalAssinaturas: 0,
    assinaturasAtivas: 0,
    totalPagamentos: 0,
    receitaTotal: 0,
  });
  const [loading, setLoading] = useState(true);

  // Atividade no sistema (últimos 30 dias) — derivada de App\Models\ActivityLog via
  // GET /admin/activity-logs. Isto é uma contagem de ações de CRUD (criar/editar/excluir),
  // NÃO um log de autenticação — não existe rastreamento de login no backend hoje.
  const [dailyActivity, setDailyActivity] = useState<DailyActivityBucket[]>([]);
  const [usuariosAtivos30d, setUsuariosAtivos30d] = useState(0);
  const [activityLoading, setActivityLoading] = useState(true);

  const isAdvogado = user?.subtipo === 'advogado';

  useEffect(() => {
    if (!isAdvogado) {
      loadResumo();
      loadActivity();
    } else {
      setLoading(false);
      setActivityLoading(false);
    }
  }, [isAdvogado]);

  const loadResumo = async () => {
    setLoading(true);
    try {
      const token = localStorage.getItem('admin_token');
      const res = await fetch(`${API_URL}/admin/dashboard/resumo?dias=30`, {
        headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
      });
      if (res.ok) {
        const json = await res.json();
        setResumo({
          documentosCriados: json.documentos_criados ?? 0,
          novasEmpresas: json.novas_empresas ?? 0,
          totalEmpresas: json.total_empresas ?? 0,
          totalPlanos: json.total_planos ?? 0,
          totalAssinaturas: json.total_assinaturas ?? 0,
          assinaturasAtivas: json.assinaturas_ativas ?? 0,
          totalPagamentos: json.total_pagamentos ?? 0,
          receitaTotal: json.receita_total ?? 0,
        });
      }
    } catch (error) {
      console.error('Erro ao carregar resumo do dashboard:', error);
    } finally {
      setLoading(false);
    }
  };

  // Carrega os últimos 30 dias de logs de auditoria (App\Models\ActivityLog, via
  // GET /admin/activity-logs) e agrega em: (a) contagem diária de ações e (b) usuários
  // distintos que geraram alguma ação no período. Não é uma métrica de login — o backend
  // não possui nenhum rastreamento de autenticação nem de visitas de página hoje.
  const loadActivity = async () => {
    setActivityLoading(true);
    try {
      const dataInicio = new Date();
      dataInicio.setDate(dataInicio.getDate() - 29); // janela de 30 dias, incluindo hoje
      const dataInicioIso = dataInicio.toISOString().slice(0, 10);

      const token = localStorage.getItem('admin_token');
      const res = await fetch(
        `${API_URL}/admin/activity-logs?data_inicio=${dataInicioIso}&per_page=500`,
        { headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' } }
      );

      if (res.ok) {
        const json = await res.json();
        const logs: Array<{ user_id: number | null; created_at: string }> = json.data || [];

        // Monta os 30 buckets de dia (mais antigo -> mais recente) já zerados.
        const buckets: DailyActivityBucket[] = [];
        const dayCounts = new Map<string, number>();
        for (let i = 29; i >= 0; i--) {
          const d = new Date();
          d.setDate(d.getDate() - i);
          const key = d.toISOString().slice(0, 10);
          dayCounts.set(key, 0);
          buckets.push({
            date: key,
            label: d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit' }),
            count: 0,
          });
        }

        const usuarios = new Set<number>();
        for (const log of logs) {
          const dateKey = (log.created_at || '').slice(0, 10);
          if (dayCounts.has(dateKey)) {
            dayCounts.set(dateKey, (dayCounts.get(dateKey) || 0) + 1);
          }
          if (log.user_id != null) {
            usuarios.add(log.user_id);
          }
        }

        for (const bucket of buckets) {
          bucket.count = dayCounts.get(bucket.date) || 0;
        }

        setDailyActivity(buckets);
        setUsuariosAtivos30d(usuarios.size);
      }
    } catch (error) {
      console.error('Erro ao carregar atividade do sistema:', error);
    } finally {
      setActivityLoading(false);
    }
  };

  const formatCurrency = (value: number) => {
    return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(value);
  };

  if (loading) {
    return (
      <div className="flex h-64 items-center justify-center">
        <div className="text-center">
          <div className="mx-auto mb-4 h-8 w-8 animate-spin rounded-full border-4 border-border border-t-foreground" />
          <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Carregando</p>
        </div>
      </div>
    );
  }

  // Advogado vê o Portal do Advogado (Timesheet)
  if (isAdvogado) {
    return <TimesheetPage />;
  }

  const statCards = [
    { label: 'Empresas', value: resumo.totalEmpresas, icon: <Building2 className="size-4" /> },
    { label: 'Planos', value: resumo.totalPlanos, icon: <CreditCard className="size-4" /> },
    { label: 'Assinaturas', value: `${resumo.assinaturasAtivas}/${resumo.totalAssinaturas}`, icon: <FileText className="size-4" /> },
    { label: 'Pagamentos', value: resumo.totalPagamentos, icon: <DollarSign className="size-4" /> },
    { label: 'Usuários ativos (30d)', value: usuariosAtivos30d, icon: <Users className="size-4" /> },
  ];

  const maxAtividadeDiaria = Math.max(1, ...dailyActivity.map((d) => d.count));
  const semAtividadeRegistrada = !activityLoading && dailyActivity.every((d) => d.count === 0);

  return (
    <div className="space-y-6 lg:space-y-8">
      {/* Header */}
      <div>
        <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Visão geral</p>
        <h2 className="mt-1 text-2xl font-semibold">Painel administrativo</h2>
        <p className="mt-2 text-sm text-muted-foreground">Resumo do sistema, planos, assinaturas e receita.</p>
      </div>

      {/* Stats Grid */}
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4 lg:gap-5">
        {statCards.map((c) => (
          <KpiCard key={c.label} label={c.label} value={c.value} icon={c.icon} />
        ))}
      </div>

      {/* Atividade no sistema (últimos 30 dias) */}
      <div>
        <div className="mb-3 flex items-center gap-2">
          <Activity size={16} className="text-muted-foreground" />
          <h3 className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
            Atividade no sistema (últimos 30 dias)
          </h3>
        </div>
        <div className="grid grid-cols-1 gap-3 lg:grid-cols-3 lg:gap-5">
          {/* Real, backend-derived metric: daily count of ActivityLog entries (create/update/
              delete actions), not a login count — there is no authentication-event tracking
              in the backend today. */}
          <Card className="shadow-none lg:col-span-2">
            <CardContent className="p-4 lg:p-6">
              <TooltipProvider>
                <div className="mb-4 flex items-center gap-1.5">
                  <p className="text-xs text-muted-foreground">
                    Ações registradas por dia (criações, atualizações e exclusões).
                  </p>
                  <Tooltip>
                    <TooltipTrigger asChild>
                      <button
                        type="button"
                        className="text-muted-foreground/60 transition-colors hover:text-foreground"
                        aria-label="O que este gráfico mede"
                      >
                        <Info size={13} />
                      </button>
                    </TooltipTrigger>
                    <TooltipContent side="top" className="max-w-64">
                      Não é uma contagem de logins — o backend ainda não rastreia eventos de
                      autenticação, apenas ações de criar/editar/excluir.
                    </TooltipContent>
                  </Tooltip>
                </div>
              </TooltipProvider>
              {activityLoading ? (
                <div className="flex h-32 items-center justify-center">
                  <div className="h-6 w-6 animate-spin rounded-full border-2 border-border border-t-foreground" />
                </div>
              ) : semAtividadeRegistrada ? (
                <div className="flex h-32 items-center justify-center text-xs text-muted-foreground">
                  Nenhuma atividade registrada no período.
                </div>
              ) : (
                <div className="flex h-32 items-end gap-[3px]">
                  {dailyActivity.map((d) => (
                    <div
                      key={d.date}
                      className="group relative flex h-full flex-1 items-end"
                      title={`${d.label}: ${d.count} ${d.count === 1 ? 'ação' : 'ações'}`}
                    >
                      <div
                        className="w-full rounded-sm bg-primary/70 transition-colors group-hover:bg-primary"
                        style={{
                          height: `${(d.count / maxAtividadeDiaria) * 100}%`,
                          minHeight: d.count > 0 ? '3px' : 0,
                        }}
                      />
                    </div>
                  ))}
                </div>
              )}
            </CardContent>
          </Card>

          {/* Antes era um texto placeholder sobre "acessos à landing page" (sem número
              nenhum, o cliente lia isso como indicador quebrado). Rastreamento de visitas na
              landing page continua fora de escopo — requer instrumentação nova no backend
              que não existe hoje. No lugar, dois números reais já disponíveis no banco. */}
          <Card className="shadow-none">
            <CardContent className="flex h-full flex-col justify-center gap-4 p-4 lg:p-6">
              <div className="flex items-center gap-3">
                <div className="flex size-8 shrink-0 items-center justify-center rounded-full bg-muted text-muted-foreground">
                  <FilePlus size={16} />
                </div>
                <div>
                  <p className="text-xs text-muted-foreground">Documentos criados (30d)</p>
                  <p className="text-2xl font-semibold tracking-tight">
                    {resumo.documentosCriados.toLocaleString('pt-BR')}
                  </p>
                </div>
              </div>
              <div className="h-px bg-border" />
              <div className="flex items-center gap-3">
                <div className="flex size-8 shrink-0 items-center justify-center rounded-full bg-muted text-muted-foreground">
                  <Building2 size={16} />
                </div>
                <div>
                  <p className="text-xs text-muted-foreground">Novas empresas (30d)</p>
                  <p className="text-2xl font-semibold tracking-tight">
                    {resumo.novasEmpresas.toLocaleString('pt-BR')}
                  </p>
                </div>
              </div>
            </CardContent>
          </Card>
        </div>
      </div>

      {/* Revenue Card — the one "hero" tile for this dashboard */}
      <div className="rounded-lg bg-foreground p-6 text-background lg:p-10">
        <div className="mb-3 flex flex-col items-start justify-between gap-2 sm:flex-row sm:items-center lg:mb-5">
          <div className="flex items-center gap-2">
            <TrendingUp size={16} className="opacity-70" />
            <span className="text-xs font-bold uppercase tracking-wide opacity-70">Receita total</span>
          </div>
          <span className="text-xs font-medium uppercase tracking-wide opacity-50">Todos os pagamentos</span>
        </div>
        <p className="text-4xl font-semibold tracking-tight sm:text-5xl lg:text-6xl">
          {formatCurrency(resumo.receitaTotal)}
        </p>
      </div>
    </div>
  );
};

export default DashboardPage;
