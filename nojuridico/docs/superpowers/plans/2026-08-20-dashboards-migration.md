# Dashboards Migration (Phase 3, Batch 1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Restyle the two live dashboard pages (Empresa, Admin) onto the phase 1/2 foundation — shadcn primitives, `.ds` tokens, `KpiCard`/`StatusBadge`/`Card` — and delete the confirmed-dead third dashboard file. Zero behavior change: every fetch, computation, and click-to-navigate stays exactly as it is on `main`.

**Architecture:** Both pages already render inside `AppShell`'s `.ds`-scoped content section (wired in phase 2), so no new wrapping is needed — only each page's own JSX changes. All data-fetching/aggregation logic (everything before each file's `return (`) stays untouched; only the rendered output and its styling change. Two small, explicitly-scoped exceptions where the render migration genuinely needs a data-shape change: `statusData` gains a `key` field (the raw status key alongside its display label) so the donut chart can look up a semantic color per slice — this is additive, nothing existing is removed or altered.

**Tech Stack:** React 19, phase 1/2 components (`KpiCard`, `StatusBadge`, `Card`, `Button`), recharts (already a dependency), the `dataviz` skill's ordinal-ramp method for the donut chart.

**Spec:** `docs/superpowers/specs/2026-08-20-dashboards-migration-design.md`

## Global Constraints

- Repo root: `/Users/hyago/Documents/nojuridico/nojuridico`. Work happens in an isolated git worktree (see the subagent-driven-development skill's Setup step) branched from `main` — this branch already contains the phase 1/2 foundation and the navigation shell, merged there in earlier sessions.
- Scope: `frontend/src/Empresa/pages/DashboardPage.tsx` (modified), `frontend/src/Admin/pages/DashboardPage.tsx` (modified), `frontend/src/Empresa/pages/EmpresaDashboardPage.tsx` (deleted). Nothing else — not `EmpresaLayout.tsx`/`AdminLayout.tsx`/`AppShell.tsx` (all already correct from phase 2), not any other page, not `TimesheetPage.tsx` (reached via the advogado branch but not touched).
- After every task, run `npm run build` (inside `frontend/`) and confirm it exits 0.
- No unit test framework exists in `frontend/` — verification is build success + manual dev-server checks (login as the seeded test users, visually compare against `main`), matching phases 1-2. Backend runs via `php artisan serve` on port 8000; frontend dev server via `npm run dev` inside `frontend/`. Test credentials: `admin@sistema.com` / `123456` (→ `/admin`), `empresa@teste.com` / `123456` (→ `/empresa`, has an active subscription and a linked company).
- Every new/changed JSX in these two files must use token-backed classes (`bg-card`, `text-foreground`, `text-muted-foreground`, `border-border`, `bg-muted`, semantic tokens for status) — no `text-ink`/`bg-paper`/`bg-primary` (legacy names), no arbitrary-value classes (`text-[10px]`, `tracking-[0.2em]`, inline `fontSize:`), no `nj-eyebrow`/`nj-display`/`nj-script`. This is enforced per-task by each task's reviewer.
- Both pages already render inside `.ds` (via `AppShell`, from phase 2) — do not add a second `.ds` wrapper.

---

### Task 1: Delete dead `EmpresaDashboardPage.tsx`

**Files:**
- Delete: `frontend/src/Empresa/pages/EmpresaDashboardPage.tsx`
- Modify: `frontend/src/Empresa/index.ts` (or wherever it's exported — remove the dead export)

**Interfaces:** None — this is pure removal, nothing in this plan consumes this file.

- [ ] **Step 1: Confirm it's genuinely unreferenced**

```bash
cd frontend
grep -rn "EmpresaDashboardPage" src --include="*.tsx" --include="*.ts"
```

Expected: only the export line in `src/Empresa/index.ts` (or equivalent barrel file) and the file's own `export default` — no import/render site anywhere else. If you find an actual consumer, STOP and report BLOCKED — the spec's premise (dead code) would be wrong and this task shouldn't proceed on a false assumption.

- [ ] **Step 2: Delete the file and its export**

```bash
rm frontend/src/Empresa/pages/EmpresaDashboardPage.tsx
```

Remove the corresponding `export { default as EmpresaDashboardPage } from './pages/EmpresaDashboardPage';` (or equivalent) line from wherever Step 1 found it re-exported.

- [ ] **Step 3: Verify the build**

```bash
cd frontend
npm run build
```

Expected: exits 0. No "module not found" errors (confirming nothing actually imported it).

- [ ] **Step 4: Commit**

```bash
git add -A
git commit -m "$(cat <<'EOF'
chore: delete dead EmpresaDashboardPage

Confirmed unreachable — no route renders it, only its own barrel
export referenced it. Placeholder content with hardcoded fake stats,
superseded by the real dashboard at Empresa/pages/DashboardPage.tsx.
EOF
)"
```

---

### Task 2: Migrate `Admin/pages/DashboardPage.tsx`

**Files:**
- Modify: `frontend/src/Admin/pages/DashboardPage.tsx`

**Interfaces:**
- Consumes: `KpiCard` (`@/components/ui/kpi-card` or the relative path this file already uses for other imports — check the file's existing import style and match it).

This file is simple (152 lines, no charts) — a good first proof before the larger Empresa file in Task 3.

- [ ] **Step 1: Replace the file**

Read the current file first to confirm it still matches what's described here (line numbers may have drifted). Replace its entire content with:

```tsx
import React, { useState, useEffect } from 'react';
import {
  Building2,
  CreditCard,
  FileText,
  DollarSign,
  TrendingUp,
} from 'lucide-react';
import { empresaService, planoService, assinaturaService, pagamentoService } from '../services/api';
import { useAuth } from '../components/AuthContext';
import TimesheetPage from './TimesheetPage';
import { KpiCard } from '../../components/ui/kpi-card';

const DashboardPage: React.FC = () => {
  const { user } = useAuth();
  const [stats, setStats] = useState({
    empresas: 0,
    planos: 0,
    assinaturas: 0,
    assinaturasAtivas: 0,
    pagamentos: 0,
    receitaTotal: 0,
  });
  const [loading, setLoading] = useState(true);

  const isAdvogado = user?.subtipo === 'advogado';

  useEffect(() => {
    if (!isAdvogado) {
      loadStats();
    } else {
      setLoading(false);
    }
  }, [isAdvogado]);

  const loadStats = async () => {
    try {
      const [empresasRes, planosRes, assinaturasRes, pagamentosRes] = await Promise.all([
        empresaService.list(),
        planoService.list(),
        assinaturaService.list(),
        pagamentoService.list(),
      ]);

      const empresas = empresasRes.data.data || empresasRes.data || [];
      const planos = planosRes.data.data || planosRes.data || [];
      const assinaturas = assinaturasRes.data.data || assinaturasRes.data || [];
      const pagamentos = pagamentosRes.data.data || pagamentosRes.data || [];

      const receitaTotal = pagamentos.reduce((sum: number, p: any) => sum + parseFloat(p.valor_pago || 0), 0);
      const assinaturasAtivas = assinaturas.filter((a: any) => a.ativo).length;

      setStats({
        empresas: empresas.length,
        planos: planos.length,
        assinaturas: assinaturas.length,
        assinaturasAtivas,
        pagamentos: pagamentos.length,
        receitaTotal,
      });
    } catch (error) {
      console.error('Erro ao carregar estatísticas:', error);
    } finally {
      setLoading(false);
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
    { label: 'Empresas', value: stats.empresas, icon: <Building2 className="size-4" /> },
    { label: 'Planos', value: stats.planos, icon: <CreditCard className="size-4" /> },
    { label: 'Assinaturas', value: `${stats.assinaturasAtivas}/${stats.assinaturas}`, icon: <FileText className="size-4" /> },
    { label: 'Pagamentos', value: stats.pagamentos, icon: <DollarSign className="size-4" /> },
  ];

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
          {formatCurrency(stats.receitaTotal)}
        </p>
      </div>
    </div>
  );
};

export default DashboardPage;
```

(Everything above the `return` — state, `loadStats`, `formatCurrency`, the `isAdvogado` branch — is byte-identical to the current file. Only the JSX in `return` and the `statCards` array's `icon` values — component references become rendered elements, `<Building2 className="size-4" />` instead of `Building2` — changed.)

- [ ] **Step 2: Verify the build**

```bash
cd frontend
npm run build
```

Expected: exits 0.

- [ ] **Step 3: Manual verification**

```bash
cd frontend
npm run dev
```

Log in as `admin@sistema.com` / `123456`, land on `/admin`. Confirm:
- The 4 stat tiles render as `KpiCard`s (white/card background, icon top-right, not the old `bg-white rounded-3xl` cards).
- The revenue tile is a solid dark tile (no gradient, no decorative blob), still shows the correct formatted currency.
- Loading spinner still appears briefly on load/refresh (hard to catch — fine to verify by code inspection if it's too fast to see).
- If you have access to a `subtipo === 'advogado'` test user, confirm `TimesheetPage` still renders unchanged; if not, verify by code inspection that the branch condition (`isAdvogado`) is untouched.
- `console --errors` clean.

- [ ] **Step 4: Commit**

```bash
git add frontend/src/Admin/pages/DashboardPage.tsx
git commit -m "$(cat <<'EOF'
refactor: migrate Admin DashboardPage to the design system foundation

Replaces the 4 hand-rolled stat tiles with KpiCard and the gradient
revenue tile with a sober solid hero tile. All data-fetching and the
advogado-role branch are unchanged.
EOF
)"
```

---

### Task 3: Migrate `Empresa/pages/DashboardPage.tsx`

**Files:**
- Modify: `frontend/src/Empresa/pages/DashboardPage.tsx`

**Interfaces:**
- Consumes: `KpiCard`, `StatusBadge`, `Card`/`CardHeader`/`CardTitle`/`CardContent`, `Button` (all from `@/components/ui/*` or the relative path this file's existing imports use — check and match).

This is the larger, more complex file (675 lines, 2 charts, a pipeline stepper). Read the current file in full before starting — line numbers below may have drifted from earlier edits.

- [ ] **Step 1: Replace the top-of-file constants**

Replace the `CHART_COLORS` and `STATUS_CONFIG` declarations (currently near the top of the file, right after the `API_URL` constant) with:

```tsx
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

const STATUS_VARIANT: Record<string, 'success' | 'warning' | 'destructive' | 'info' | 'default'> = {
    rascunho: 'default',
    em_revisao: 'warning',
    revisado: 'info',
    enviado_assinatura: 'warning',
    assinado: 'success',
    em_execucao: 'info',
    finalizado: 'success',
    rescindido: 'destructive',
};

// Document status is fundamentally a pipeline position (rascunho -> ... ->
// finalizado is a strict progression, the same order the pipeline stepper
// below shows) — treated as an ORDINAL ramp per the dataviz skill, reusing
// the existing --chart-1..5 tokens in pipeline order. `rescindido` is a
// genuine terminal/bad state outside the normal pipeline, so it gets the
// `destructive` status token instead of an ordinal step. `revisado` and
// `assinado` sit between two ordinal steps in the underlying data model (the
// 5-stage pipeline stepper groups them into their neighboring stage) — see
// docs/superpowers/specs/2026-08-20-dashboards-migration-design.md for the
// full reasoning.
const STATUS_CHART_COLOR: Record<string, string> = {
    rascunho: 'var(--chart-1)',
    em_revisao: 'var(--chart-2)',
    revisado: 'var(--chart-2)',
    enviado_assinatura: 'var(--chart-3)',
    assinado: 'var(--chart-4)',
    em_execucao: 'var(--chart-4)',
    finalizado: 'var(--chart-5)',
    rescindido: 'var(--destructive)',
};
```

Before wiring these in (later steps), run the `dataviz` skill's ordinal validator against the actual `--chart-1`..`--chart-5` hex values in `frontend/src/styles/globals.css`'s `:root` block (read the file to get the real hex/oklch values, the validator needs literal colors not `var()` references):

```bash
node <dataviz-skill-base-directory>/scripts/validate_palette.js --ordinal "<chart-1-hex>,<chart-2-hex>,<chart-3-hex>,<chart-4-hex>,<chart-5-hex>" --mode light
```

(The `dataviz` skill's base directory path is printed at the top of its own skill prompt — invoke the skill if you need to re-find it, or check this session's earlier skill invocation for the path.) If it FAILs, do not silently proceed — report the failure and either nudge the ramp per the skill's snap-to-passing procedure (documenting the change) or escalate to the controller with NEEDS_CONTEXT; do not invent new hex values without running the check.

- [ ] **Step 2: Add a `key` field to `statusData`**

Find where `statusData` is constructed inside `fetchDashboardData` (currently):
```tsx
const statusData = Object.entries(statusCounts)
    .filter(([_, v]) => v > 0)
    .map(([k, v]) => ({ name: statusMap[k] || k, value: v }));
```
Change to:
```tsx
const statusData = Object.entries(statusCounts)
    .filter(([_, v]) => v > 0)
    .map(([k, v]) => ({ key: k, name: statusMap[k] || k, value: v }));
```
(Adds `key` — the raw status code — alongside the existing `name`/`value`. Nothing existing is removed; the donut chart's cell coloring in Step 4 needs this to look up `STATUS_CHART_COLOR[key]`.) The local `statusMap` object a few lines above this is unchanged — it still supplies the Portuguese display label for `name`.

- [ ] **Step 3: Replace the loading/empty/error states**

Replace:
```tsx
if (permissoesLoading || loading) {
    return (
        <div className="min-h-[60vh] flex items-center justify-center">
            <div className="text-center">
                <Loader2 size={40} className="mx-auto mb-4 text-ink animate-spin" />
                <p className="nj-eyebrow">Carregando</p>
            </div>
        </div>
    );
}

if (!temModuloDocumentos) {
    const primeiroNome = (user?.name || '').split(' ')[0] || '';
    return (
        <div className="min-h-[60vh] flex items-center justify-center">
            <div className="bg-white p-10 rounded-3xl border border-ink/5 shadow-[var(--nj-shadow)] max-w-2xl w-full text-center">
                <div className="inline-flex p-4 bg-paper text-ink rounded-2xl mb-6">
                    <LayoutDashboard size={32} />
                </div>
                <p className="nj-eyebrow mb-2">Bem-vindo</p>
                <h2 className="nj-display text-3xl font-bold text-ink">
                    {primeiroNome ? `Olá, ${primeiroNome}` : 'Olá'} <span className="nj-script">de novo.</span>
                </h2>
                {empresaAtiva?.razao_social && (
                    <p className="text-[#666] text-sm mt-2">{empresaAtiva.razao_social}</p>
                )}
                <p className="text-[#666] text-sm mt-5 leading-relaxed">
                    O módulo de documentos não está incluso no plano contratado.
                    Use o menu lateral para acessar os módulos disponíveis para a sua empresa.
                </p>
            </div>
        </div>
    );
}

if (!data) {
    return (
        <div className="min-h-[40vh] flex items-center justify-center">
            <p className="text-[#666]">Erro ao carregar dados</p>
        </div>
    );
}
```
with:
```tsx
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
```

- [ ] **Step 4: Update `pipelineSteps`' `color` field, then replace the entire main `return` block**

Everything from `const { documentos, statusData, obrigacoes } = data;` down through `pipelineSteps` (the data-derivation section right before the main `return`) is pure computation with **one exception**: the `pipelineSteps` array's `color` field embeds legacy Tailwind classes as data, not JSX — it needs the same token migration as everything else. Find:
```tsx
const pipelineSteps = [
    { key: 'rascunho', label: 'Rascunho', count: stats.rascunhos, icon: <PenLine size={18} />, color: 'bg-paper text-ink border border-ink/10' },
    { key: 'em_revisao', label: 'Revisão', count: stats.emRevisao, icon: <Eye size={18} />, color: 'bg-ink text-white' },
    { key: 'enviado_assinatura', label: 'Assinatura', count: stats.aguardandoAssinatura, icon: <Send size={18} />, color: 'bg-accent text-white' },
    { key: 'em_execucao', label: 'Execução', count: stats.emExecucao, icon: <FileCheck size={18} />, color: 'bg-ink text-white' },
    { key: 'finalizado', label: 'Finalizado', count: stats.finalizados, icon: <CheckCircle2 size={18} />, color: 'bg-accent text-white' },
];
```
Replace with (same keys/labels/counts/icons, only `color` changes — preserving the original's dark/accent/neutral rhythm across stages, now on real tokens):
```tsx
const pipelineSteps = [
    { key: 'rascunho', label: 'Rascunho', count: stats.rascunhos, icon: <PenLine size={18} />, color: 'bg-muted text-foreground' },
    { key: 'em_revisao', label: 'Revisão', count: stats.emRevisao, icon: <Eye size={18} />, color: 'bg-foreground text-background' },
    { key: 'enviado_assinatura', label: 'Assinatura', count: stats.aguardandoAssinatura, icon: <Send size={18} />, color: 'bg-primary text-primary-foreground' },
    { key: 'em_execucao', label: 'Execução', count: stats.emExecucao, icon: <FileCheck size={18} />, color: 'bg-foreground text-background' },
    { key: 'finalizado', label: 'Finalizado', count: stats.finalizados, icon: <CheckCircle2 size={18} />, color: 'bg-primary text-primary-foreground' },
];
```
Everything else in this pre-`return` section (the `stats` object, `obrigacoesPendentes*`, `recentDocuments`, `attentionDocuments`, `operationData`) is unchanged. Then replace the final `return (...)` JSX with:

```tsx
    return (
        <div className="space-y-6">

            {/* HEADER */}
            <div className="flex flex-col items-start justify-between gap-6 lg:flex-row lg:items-center">
                <div>
                    <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Visão geral</p>
                    <h2 className="mt-1 text-2xl font-semibold">Central de documentos</h2>
                    <p className="mt-2 text-sm text-muted-foreground">Acompanhe documentos e obrigações em um só lugar.</p>
                </div>
                <div className="flex gap-3">
                    <Button variant="outline" onClick={fetchDashboardData}>
                        <RefreshCw size={16} />
                        Atualizar
                    </Button>
                    <Button onClick={() => navigate('/contratos/novo')}>
                        <FilePlus size={18} />
                        Novo Documento
                    </Button>
                </div>
            </div>

            {/* ARMAZENAMENTO */}
            {armazenamento && armazenamento.limite_gb !== null && (
                <Card className={armazenamento.atingiu_limite ? 'border-destructive' : undefined}>
                    <CardContent className="p-5">
                        <div className="mb-2 flex items-center justify-between">
                            <span className="flex items-center gap-2 text-xs font-bold uppercase tracking-wide text-muted-foreground">
                                <HardDrive size={16} className={armazenamento.atingiu_limite ? 'text-destructive' : 'text-muted-foreground'} />
                                Armazenamento
                            </span>
                            <span className={`text-xs font-bold ${armazenamento.atingiu_limite ? 'text-destructive' : 'text-muted-foreground'}`}>
                                {armazenamento.usado_gb.toFixed(2)} GB de {armazenamento.limite_gb.toFixed(2)} GB
                            </span>
                        </div>
                        <div className="h-2 w-full overflow-hidden rounded-full bg-muted">
                            <div
                                className={`h-full rounded-full transition-all ${armazenamento.atingiu_limite ? 'bg-destructive' : 'bg-foreground'}`}
                                style={{ width: `${Math.min(100, (armazenamento.usado_gb / armazenamento.limite_gb) * 100)}%` }}
                            />
                        </div>
                        {armazenamento.atingiu_limite && (
                            <p className="mt-2 text-xs text-destructive">
                                Limite de armazenamento atingido — novos uploads estão bloqueados até liberar espaço ou ampliar o limite.
                            </p>
                        )}
                    </CardContent>
                </Card>
            )}

            {/* TOTAL + PIPELINE */}
            <div className="grid grid-cols-1 gap-5 lg:grid-cols-12">
                <button
                    type="button"
                    onClick={() => navigate('/arquivos')}
                    className="flex flex-col justify-between rounded-lg bg-foreground p-7 text-left text-background lg:col-span-3"
                >
                    <div>
                        <div className="mb-1 flex items-center gap-2">
                            <FileText size={14} className="opacity-60" />
                            <span className="text-xs font-bold uppercase tracking-wide opacity-60">Documentos</span>
                        </div>
                        <p className="mt-2 text-6xl font-semibold tracking-tight">{stats.total}</p>
                        <p className="mt-1 text-xs opacity-60">no total</p>
                    </div>
                    <div className="mt-6 flex gap-4 text-xs font-medium opacity-70">
                        <span className="flex items-center gap-1"><FolderOpen size={11} /> {stats.internos} internos</span>
                        <span className="flex items-center gap-1"><Archive size={11} /> {stats.externos} externos</span>
                    </div>
                </button>

                <Card className="lg:col-span-9">
                    <CardContent className="p-7">
                        <p className="mb-7 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Pipeline</p>
                        <div className="flex items-center justify-between gap-1">
                            {pipelineSteps.map((step, i) => (
                                <React.Fragment key={step.key}>
                                    <button
                                        type="button"
                                        onClick={() => navigate(`/arquivos?status=${step.key}`)}
                                        className="group flex flex-1 flex-col items-center text-center"
                                    >
                                        <div className={`mb-3 rounded-lg p-3.5 transition-all duration-200 group-hover:scale-105 ${step.color}`}>
                                            {step.icon}
                                        </div>
                                        <span className="text-2xl font-semibold tracking-tight">{step.count}</span>
                                        <span className="mt-1 text-[11px] font-bold uppercase tracking-wide text-muted-foreground">{step.label}</span>
                                    </button>
                                    {i < pipelineSteps.length - 1 && (
                                        <div className="mt-[-16px] h-px w-6 flex-shrink-0 bg-border" />
                                    )}
                                </React.Fragment>
                            ))}
                        </div>
                    </CardContent>
                </Card>
            </div>

            {/* OBRIGAÇÕES CARDS */}
            <div className="grid grid-cols-1 gap-5 md:grid-cols-3">
                <button type="button" onClick={() => navigate('/arquivos?obrigacoes=vencidas')} className="text-left">
                    <KpiCard
                        label="Obrigações vencidas"
                        value={obrigacoesVencidas.length}
                        caption="Crítico"
                        icon={<AlertCircle className="size-4 text-destructive" />}
                        size="lg"
                    />
                </button>
                <button type="button" onClick={() => navigate('/arquivos?obrigacoes=vencendo_30')} className="text-left">
                    <KpiCard
                        label="Vencendo em 30 dias"
                        value={obrigacoesVencendo.length}
                        caption="Atenção"
                        icon={<AlertTriangle className="size-4 text-warning" />}
                        size="lg"
                    />
                </button>
                <button type="button" onClick={() => navigate('/arquivos?obrigacoes=concluidas')} className="text-left">
                    <KpiCard
                        label="Obrigações concluídas"
                        value={obrigacoes.filter(o => o.concluido).length}
                        caption="OK"
                        icon={<CircleCheck className="size-4 text-success" />}
                        size="lg"
                    />
                </button>
            </div>

            {/* OBRIGAÇÕES PENDENTES */}
            <Card>
                <CardContent className="p-7">
                    <div className="mb-6 flex items-center justify-between">
                        <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Obrigações pendentes</p>
                        <div className="flex items-center gap-2">
                            {obrigacoesPendentes.length > 5 && (
                                <button
                                    type="button"
                                    onClick={() => setMostrarTodasObrigacoes(v => !v)}
                                    className="text-xs font-bold uppercase tracking-wide text-primary hover:text-foreground"
                                >
                                    {mostrarTodasObrigacoes ? 'Ver menos' : `Ver mais (${obrigacoesPendentes.length - 5})`}
                                </button>
                            )}
                            <span className="rounded-md bg-muted px-3 py-1.5 text-xs font-semibold text-muted-foreground">
                                {obrigacoesPendentes.length} pendentes
                            </span>
                        </div>
                    </div>
                    <div className="space-y-2">
                        {obrigacoesPendentesVisiveis.length > 0 ? obrigacoesPendentesVisiveis.map(ob => {
                                const isVencida = ob.vencida;
                                const isProxima = !isVencida && ob.proxima_vencimento;
                                const podeAbrir = !!ob.documento_id;
                                return (
                                    <div
                                        key={ob.id}
                                        onClick={podeAbrir ? () => navigate(`/arquivos?documento=${ob.documento_id}`) : undefined}
                                        className={`flex items-center justify-between rounded-lg border border-border p-4 transition-all hover:bg-muted ${podeAbrir ? 'cursor-pointer' : ''}`}
                                        title={podeAbrir ? 'Abrir documento' : undefined}
                                    >
                                        <div className="flex min-w-0 flex-1 items-center gap-4">
                                            <div className={`flex-shrink-0 rounded-lg p-2.5 ${isVencida ? 'bg-destructive/10 text-destructive' : isProxima ? 'bg-warning/10 text-warning' : 'bg-muted text-foreground'}`}>
                                                <ClipboardList size={16} />
                                            </div>
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate text-sm font-bold">{ob.descricao}</p>
                                                <div className="mt-0.5 flex items-center gap-2 text-xs text-muted-foreground">
                                                    {ob.documento_titulo && <span className="font-medium">{ob.documento_titulo}</span>}
                                                    <span>{'•'} Vence {ob.data_validade_formatada}</span>
                                                </div>
                                            </div>
                                        </div>
                                        <StatusBadge
                                            status={isVencida ? 'destructive' : isProxima ? 'warning' : 'default'}
                                            leftLabel={isVencida ? `Vencida há ${Math.abs(ob.dias_restantes)}d` : `${ob.dias_restantes}d restantes`}
                                            className="ml-4 flex-shrink-0"
                                        />
                                    </div>
                                );
                            }) : (
                            <p className="py-12 text-center text-xs font-semibold text-muted-foreground">Nenhuma obrigação pendente</p>
                        )}
                    </div>
                </CardContent>
            </Card>

            {/* GRÁFICOS */}
            <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
                <Card className="lg:col-span-2">
                    <CardContent className="p-7">
                        <p className="mb-6 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Por tipo de operação</p>
                        <div className="h-[280px]">
                            {operationData.length > 0 ? (
                                <ResponsiveContainer width="100%" height="100%">
                                    <BarChart data={operationData} layout="vertical">
                                        <XAxis type="number" fontSize={10} stroke="var(--muted-foreground)" />
                                        <YAxis dataKey="name" type="category" fontSize={10} fontWeight="600" width={120} stroke="var(--muted-foreground)" />
                                        <Tooltip contentStyle={{ borderRadius: 'var(--radius)', border: '1px solid var(--border)', backgroundColor: 'var(--popover)', color: 'var(--popover-foreground)', fontSize: '12px' }} />
                                        <Bar dataKey="value" fill="var(--foreground)" radius={[0, 6, 6, 0]} name="Documentos" />
                                    </BarChart>
                                </ResponsiveContainer>
                            ) : (
                                <div className="flex h-full items-center justify-center">
                                    <p className="text-xs font-semibold text-muted-foreground">Nenhum documento cadastrado</p>
                                </div>
                            )}
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardContent className="p-7">
                        <p className="mb-6 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Por status</p>
                        <div className="h-[200px]">
                            {statusData.length > 0 ? (
                                <ResponsiveContainer width="100%" height="100%">
                                    <PieChart>
                                        <Pie data={statusData} innerRadius={50} outerRadius={70} paddingAngle={3} dataKey="value" strokeWidth={0}>
                                            {statusData.map((entry) => (
                                                <Cell key={entry.key} fill={STATUS_CHART_COLOR[entry.key] || 'var(--muted-foreground)'} />
                                            ))}
                                        </Pie>
                                        <Tooltip contentStyle={{ borderRadius: 'var(--radius)', border: '1px solid var(--border)', backgroundColor: 'var(--popover)', color: 'var(--popover-foreground)', fontSize: '12px' }} />
                                    </PieChart>
                                </ResponsiveContainer>
                            ) : (
                                <div className="flex h-full items-center justify-center">
                                    <p className="text-xs font-semibold text-muted-foreground">Sem dados</p>
                                </div>
                            )}
                        </div>
                        <div className="mt-3 space-y-2">
                            {statusData.map((item) => (
                                <div key={item.key} className="flex items-center justify-between text-xs">
                                    <div className="flex items-center gap-2">
                                        <div className="h-2 w-2 rounded-full" style={{ backgroundColor: STATUS_CHART_COLOR[item.key] || 'var(--muted-foreground)' }} />
                                        <span className="font-medium text-muted-foreground">{item.name}</span>
                                    </div>
                                    <span className="font-bold">{item.value}</span>
                                </div>
                            ))}
                        </div>
                    </CardContent>
                </Card>
            </div>

            {/* DOCUMENTOS RECENTES */}
            <Card>
                <CardContent className="p-7">
                    <p className="mb-6 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Documentos recentes</p>
                    <div className="space-y-1">
                        {recentDocuments.length > 0 ? recentDocuments.map(doc => {
                            const vencido = doc.data_vencimento ? new Date(doc.data_vencimento) < hoje : false;
                            return (
                                <div
                                    key={doc.id}
                                    onClick={() => navigate(`/arquivos?documento=${doc.id}`)}
                                    className="group flex cursor-pointer items-center justify-between rounded-lg p-3.5 transition-all hover:bg-muted"
                                    title="Abrir documento"
                                >
                                    <div className="flex min-w-0 flex-1 items-center gap-3.5">
                                        <div className="flex-shrink-0 rounded-lg bg-muted p-2.5 text-foreground transition-colors group-hover:bg-background">
                                            <FileText size={16} />
                                        </div>
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-bold">{doc.titulo}</p>
                                            <div className="mt-0.5 flex items-center gap-2 text-xs text-muted-foreground">
                                                {doc.template_nome && <span>{doc.template_nome}</span>}
                                                {doc.tipo_operacao && <span>{'•'} {doc.tipo_operacao}</span>}
                                                {doc.created_at && <span>{'•'} {new Date(doc.created_at).toLocaleDateString('pt-BR')}</span>}
                                                {doc.is_externo && <span className="text-primary">{'•'} Externo</span>}
                                            </div>
                                        </div>
                                    </div>
                                    <div className="ml-4 flex flex-shrink-0 items-center gap-2">
                                        {doc.data_vencimento && (
                                            <StatusBadge
                                                status={vencido ? 'destructive' : 'default'}
                                                leftLabel={vencido ? 'Vencido' : `Vence ${new Date(doc.data_vencimento).toLocaleDateString('pt-BR')}`}
                                            />
                                        )}
                                        <StatusBadge
                                            status={STATUS_VARIANT[doc.status] || 'default'}
                                            leftLabel={STATUS_LABEL[doc.status] || doc.status}
                                        />
                                    </div>
                                </div>
                            );
                        }) : (
                            <p className="py-12 text-center text-xs font-semibold text-muted-foreground">Nenhum documento cadastrado</p>
                        )}
                    </div>
                </CardContent>
            </Card>

            {/* ATENÇÃO NECESSÁRIA */}
            {attentionDocuments.length > 0 && (
                <Card>
                    <CardContent className="p-7">
                        <p className="mb-6 text-xs font-semibold uppercase tracking-wide text-destructive">Precisam de atenção</p>
                        <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                            {attentionDocuments.map(doc => {
                                const vencido = doc.data_vencimento ? new Date(doc.data_vencimento) < hoje : false;
                                const reason = vencido ? 'Vencido' : doc.clausula_sensivel ? 'Atenção Necessária' : doc.risco_ativo ? 'Risco Declarado' : 'Vencendo em breve';
                                const isUrgent = vencido || doc.clausula_sensivel || doc.risco_ativo;
                                return (
                                    <div
                                        key={doc.id}
                                        onClick={() => navigate(`/arquivos?documento=${doc.id}`)}
                                        className="flex cursor-pointer items-center justify-between rounded-lg border border-border p-4 transition-all hover:bg-muted"
                                        title="Abrir documento"
                                    >
                                        <div className="flex items-center gap-3">
                                            <div className={`rounded-lg p-2.5 ${isUrgent ? 'bg-destructive/10 text-destructive' : 'bg-warning/10 text-warning'}`}>
                                                <AlertCircle size={16} />
                                            </div>
                                            <div>
                                                <p className="text-sm font-bold">{doc.titulo}</p>
                                                <p className="mt-0.5 text-xs text-muted-foreground">
                                                    {reason} {doc.data_vencimento ? `${'•'} ${new Date(doc.data_vencimento).toLocaleDateString('pt-BR')}` : ''}
                                                </p>
                                            </div>
                                        </div>
                                        <StatusBadge status={isUrgent ? 'destructive' : 'warning'} leftLabel={reason} />
                                    </div>
                                );
                            })}
                        </div>
                    </CardContent>
                </Card>
            )}

            {/* RESUMO */}
            <div className="grid grid-cols-1 gap-5 md:grid-cols-3">
                <KpiCard
                    label="Vencidos"
                    value={stats.vencidos}
                    caption="Documentos com validade expirada"
                    icon={<Shield className="size-4 text-destructive" />}
                    size="lg"
                />
                <KpiCard
                    label="Vencendo 30d"
                    value={stats.vencendo30}
                    caption="Próximos do vencimento"
                    icon={<TrendingUp className="size-4 text-warning" />}
                    size="lg"
                />
                <KpiCard
                    label="Concluídos"
                    value={stats.finalizados + stats.assinados}
                    caption="Assinados + finalizados"
                    icon={<CheckCircle2 className="size-4 text-success" />}
                    size="lg"
                />
            </div>
        </div>
    );
}
```

- [ ] **Step 5: Fix imports**

Add to the top-of-file imports:
```tsx
import { KpiCard } from '../../components/ui/kpi-card';
import { StatusBadge } from '../../components/ui/status-badge';
import { Card, CardContent } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
```

Remove any now-unused `lucide-react` icons from the import list at the top (check against the new JSX above — icons still used: `FilePlus`, `FileText`, `LayoutDashboard`, `AlertCircle`, `CheckCircle2`, `FileCheck`, `FolderOpen`, `PenLine`, `Eye`, `Send`, `Archive`, `RefreshCw`, `Loader2`, `ClipboardList`, `AlertTriangle`, `CircleCheck`, `TrendingUp`, `Shield`, `HardDrive`; `XCircle` was only used inside the deleted `STATUS_CONFIG` map's `rescindido` icon — check if it's still referenced anywhere else in the file before removing it).

- [ ] **Step 6: Verify the build**

```bash
cd frontend
npm run build
```

Expected: exits 0.

- [ ] **Step 7: Manual verification**

```bash
cd frontend
npm run dev
```

Log in as `empresa@teste.com` / `123456`, land on `/dashboard`. Confirm, comparing against `main`'s current behavior:
- Header, "Atualizar" and "Novo Documento" buttons — both still work (refetch, navigate to `/contratos/novo`).
- Storage banner — appears/disappears under the same condition as before (if the seeded test company has no storage limit configured, this may not render at all; verify by code inspection that the condition is untouched if you can't trigger it live).
- One dark hero tile ("Documentos"), clickable → `/arquivos`.
- Pipeline stepper — 5 clickable steps, each navigates to `/arquivos?status={key}`.
- 3 `KpiCard`s for Obrigações, each clickable to the right filtered URL.
- Obrigações pendentes list — "Ver mais/Ver menos" toggle still works, rows only clickable when `documento_id` exists, badge shows the right urgency.
- Both charts render with the new palette (no legacy orange/blue), donut chart's legend and tooltip still work.
- Documentos recentes list — rows navigate correctly, status badges show the right variant/label.
- "Precisam de atenção" section — only appears when there are attention-worthy documents; if the seeded data doesn't trigger it, verify by code inspection that the `attentionDocuments.length > 0` guard is untouched.
- Resumo trio — 3 `KpiCard`s with correct values.
- `console --errors` clean.

- [ ] **Step 8: Commit**

```bash
git add frontend/src/Empresa/pages/DashboardPage.tsx
git commit -m "$(cat <<'EOF'
refactor: migrate Empresa DashboardPage to the design system foundation

Replaces the scattered colored gradient tiles with one sober hero tile
plus KpiCard grids, STATUS_CONFIG with StatusBadge, and recolors both
recharts usages per the dataviz skill (single-hue bar chart, ordinal
donut reusing the existing chart-1..5 tokens with rescindido on the
destructive status token). All data-fetching, aggregation, and
click-to-navigate behavior is unchanged.
EOF
)"
```

## Self-review notes

- **Spec coverage:** dead-code deletion (Task 1), both live dashboards migrated (Tasks 2-3), chart recoloring per the `dataviz` skill's ordinal method (Task 3 Step 1), `STATUS_CONFIG`→`StatusBadge` mapping (Task 3), one-hero-plus-`KpiCard` hierarchy (Tasks 2-3), typography/legacy-class cleanup (both tasks) — every spec goal has a task.
- **Type consistency:** `KpiCard`'s `icon` prop is confirmed `React.ReactNode` (verified against the actual component source, not assumed) — every usage above passes a rendered element (`<Icon className="size-4" />`), never a bare component reference. `StatusBadge`'s `status` values (`success`/`warning`/`destructive`/`info`/`default`) match its actual variant set exactly.
- **New data-shape addition, disclosed:** `statusData` gains a `key` field in Task 3 Step 2 — additive only, needed for the donut chart's semantic coloring; nothing existing is removed or renamed.
- **Self-caught inconsistency, fixed inline:** the plan initially said "everything before `return` stays unchanged" for Task 3, but `pipelineSteps`' `color` field embeds legacy Tailwind classes as data — Step 4 now explicitly updates those 5 values (same keys/labels/counts/icons) instead of leaving a contradiction between "unchanged" and "no legacy classes anywhere."
