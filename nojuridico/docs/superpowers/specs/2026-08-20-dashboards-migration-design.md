# Page migration, batch 1: Dashboards

Status: approved by user (2026-08-20), ready for implementation planning.

## Context

Phases 1 (`docs/superpowers/specs/2026-08-19-design-system-foundation-design.md`)
and 2 (`docs/superpowers/specs/2026-08-19-navigation-shell-design.md`), both
merged to `main`, built the design-system foundation (Tailwind v4, shadcn/ui,
sober `.ds`-scoped tokens, a starter component kit) and the real navigation
chrome (`AppShell`) for both apps — but deliberately left every page's own
content untouched. This is the third and final phase: migrating the 74 real
pages onto the foundation. 74 pages is too large for one spec, so — per the
original phase-1 decomposition — this work is itself broken into batches:
Dashboards (this spec) → List+detail pages → Forms → Settings/config pages →
special cases (rich-text/OnlyOffice editors). Each batch gets its own
spec → plan → subagent-driven-development cycle.

### What's actually live (read from the code, not assumed)

Three files exist with "dashboard" in the name; only two are reachable:

- `frontend/src/Empresa/pages/DashboardPage.tsx` (675 lines) — **live**, rendered
  at `/` and `/dashboard` inside `EmpresaApp.tsx`.
- `frontend/src/Admin/pages/DashboardPage.tsx` (152 lines) — **live**, rendered
  at `/` inside `AdminApp.tsx`. Contains a role branch: if
  `user?.subtipo === 'advogado'`, it renders `<TimesheetPage />` instead of any
  dashboard content at all (an entirely different, large page — out of scope,
  untouched by this batch).
- `frontend/src/Empresa/pages/EmpresaDashboardPage.tsx` (131 lines) — **dead
  code**. No route renders it (confirmed: not imported by `EmpresaApp.tsx`,
  `index.tsx`, or anywhere else). Placeholder content, hardcoded `value: '0'`
  fake stats, an "Em Desenvolvimento" screen. **Deleted as part of this batch**
  (not migrated — it's not user-facing, and leaving a similarly-named dead file
  around only invites confusion with the real one).

## Goals

- Restyle `Empresa/pages/DashboardPage.tsx` and `Admin/pages/DashboardPage.tsx`
  onto the phase 1/2 foundation: shadcn primitives, `.ds` tokens, the
  `KpiCard`/`StatusBadge` components already built, the typography/spacing
  scale from `docs/design-system-guide.md`.
- Delete `EmpresaDashboardPage.tsx` (dead code, confirmed unreachable).
- Recolor both recharts usages (a horizontal bar chart, a donut/pie chart) per
  the `dataviz` skill's method — replacing the current hand-picked 7-hex array
  that mixes legacy ink/primary/accent colors.
- Zero behavior change: every data fetch, every click-to-navigate, every
  conditional (storage-limit banner, module-gate empty state, the
  advogado→TimesheetPage branch, the "attention" section's conditional
  rendering) works exactly as it does on `main` today. This is a visual
  migration, not a feature change.

## Non-goals

- Any page other than these two (the other ~72 pages are later batches).
- `TimesheetPage.tsx` (reached via the advogado branch, but not part of this
  batch — it's a large, separate page that belongs in a later batch).
- Changing what data is fetched, how it's aggregated, or any business logic.
- The dead `nj-eyebrow`/`nj-display`/`nj-script` type family is only being
  removed from these two files — it's still used elsewhere (landing page,
  login, and every other not-yet-migrated page) and stays defined in
  `index.html` until every consumer is migrated in a later batch.

## Design decisions

### Visual hierarchy: one hero, everything else is `KpiCard`

The current pages scatter several full-bleed colored gradient tiles (a dark
`linear-gradient(160deg, #18130f, #2a221c)` pattern appears 3 times: twice in
the Empresa dashboard, once in Admin's revenue tile; a second orange-gradient
variant appears once more for "Vencendo 30d"). This is exactly the "too much
color" the whole redesign exists to fix, and it doesn't match the reference
screenshots (white KPI cards, color only in small accents).

Replacing this: **each dashboard gets exactly one "hero" tile** for its single
most important aggregate number — solid `bg-foreground text-background`, no
gradient, no decorative blob:
- Empresa: "Documentos total" (currently the dark-gradient tile with
  internos/externos counts) — stays clickable → `/arquivos`, same as today.
- Admin: "Receita total" (currently the dark-gradient revenue tile).

Every other stat group becomes `KpiCard` (`frontend/src/components/ui/
kpi-card.tsx`, from phase 1) laid out in a grid — this covers: Admin's 4-tile
stat grid (Empresas/Planos/Assinaturas/Pagamentos), Empresa's "Obrigações"
trio (vencidas/vencendo/concluídas), and Empresa's "Resumo" trio (vencidos/
vencendo 30d/concluídos — the second, orange-gradient tile family also goes
away here). Each `KpiCard` that was previously clickable (most of them) keeps
its `onClick`-to-navigate behavior — `KpiCard` doesn't have a built-in click
prop, so these render as `<button className="text-left w-full">
<KpiCard .../></button>` wrappers, same pattern used for the pipeline steps
below.

### New: `PipelineSteps` (Empresa dashboard only, inline — not a shared component)

The 5-stage horizontal stepper (rascunho → revisão → assinatura → execução →
finalizado, each clickable, each showing a count) has no existing equivalent
in the component kit. Since only this one page uses it, build it as a private
component inside `DashboardPage.tsx` itself (or a same-directory
`PipelineSteps.tsx` if the implementer finds the JSX unwieldy inline) rather
than adding it to the shared kit — YAGNI until a second consumer exists.

### Lists (Obrigações pendentes, Documentos recentes, Precisam de atenção)

Become `Card` (phase 1) wrapping mapped rows, each row's status rendered via
`StatusBadge` (phase 1) instead of the current inline `STATUS_CONFIG` map.
`StatusBadge`'s 5 variants (`success`/`warning`/`destructive`/`info`/
`default`) cover the 8 document-status keys found in `STATUS_CONFIG`:

| Document status | StatusBadge variant |
|---|---|
| `rascunho` | `default` |
| `em_revisao` | `warning` |
| `revisado` | `info` |
| `enviado_assinatura` | `warning` |
| `assinado` | `success` |
| `em_execucao` | `info` |
| `finalizado` | `success` |
| `rescindido` | `destructive` |

Click-to-navigate behavior on rows (only where a `documento_id`/id exists
today) is preserved exactly.

### Charts, per the `dataviz` skill

Two recharts usages, two different color jobs — the skill's method (pick the
job, then color, then validate) applies differently to each:

**Bar chart ("por tipo de operação")** is a **single series** (one count per
`tipo_operacao` bar) — per the skill, a single-series nominal categorical
chart takes one color for every bar, not a rainbow, and needs no legend (the
card title already names the dimension). The current code already does this
correctly in spirit (`fill="#18130f"` hardcoded) — the fix is just sourcing
that fill from a real token instead of a hardcoded hex. Use `--foreground`
(via Tailwind's `fill-foreground`, or the equivalent hex read at render time
since recharts wants a literal color prop, not a class — the implementer
should resolve `getComputedStyle` or use the token's hex directly, whichever
the project's other recharts-adjacent code, if any, already does).

**Donut chart ("por status")** groups by the *same* document-status dimension
as the badges above — and that dimension is fundamentally a **pipeline
position** (rascunho → ... → finalizado is a strict progression, the exact
same order the `PipelineSteps` stepper shows), not an arbitrary set of
unrelated categories. Per the `color-formula` reference: "position in a
sequence... is ordinal and takes a one-hue ramp so the reader sees the order
in the color" — treat the ~5 pipeline-stage groupings as an **ordinal** ramp,
not a categorical one. Reuse the project's existing `--chart-1`..`--chart-5`
tokens (`globals.css`, already a 5-step monotone-lightness scale) mapped in
pipeline order. `rescindido` is a genuine terminal/bad state outside the
normal pipeline — give it the `destructive` status token instead of folding
it into the ordinal ramp (per the skill's collision rule: a slice that
*means* good/bad wears status tokens, not categorical/ordinal ones).

Concretely, in the implementation task: run
`node scripts/validate_palette.js --ordinal "<chart-1..5 hexes>" --mode light`
(and `--mode dark`) from the `dataviz` skill's directory to confirm the
existing tokens actually pass the ordinal checks (monotone L, adjacent ΔL ≥
0.06, light-end contrast ≥ 2:1) before wiring them in — if they don't, nudge
per the skill's snap-to-passing procedure rather than eyeballing new values.
Keep the pie chart's existing legend (required for ≥2 series) and add hover
tooltips per the skill's interaction guidance if not already present in a
usable form (recharts' `<Tooltip>` is already imported; verify it renders
something legible on the new palette, don't rebuild it from scratch).

### Typography

Both files depend on `nj-eyebrow`/`nj-display`/`nj-script` (a second, parallel
type system defined only in `index.html`, unrelated to the shadcn token
system). Replace, per `docs/design-system-guide.md`'s scale:
- `nj-eyebrow` (small uppercase label above a title) → `text-xs font-semibold
  uppercase tracking-wide text-muted-foreground`.
- `nj-display`/`nj-script` page titles → `text-2xl font-semibold` (the guide's
  "Page titles" row).
- Every arbitrary-value violation found in these two files (`text-[9px]`,
  `text-[10px]`, `text-[11px]`, `text-[12px]`, `text-[#666]`, `tracking-[0.2em]`,
  `tracking-[0.18em]`, inline `style={{ fontSize: 9 }}`) gets mapped to the
  nearest step in the guide's scale (`text-xs` for anything in the 9-12px
  range) — not preserved as arbitrary values.

### Other legacy-class cleanup, scoped to these two files only

`text-ink`/`bg-ink`/`bg-paper`/`border-ink/*` (and their opacity variants) →
the equivalent new tokens (`text-foreground`/`bg-foreground`/`bg-muted`/
`border-border`). `rounded-xl`/`rounded-2xl`/`rounded-3xl` → `rounded-lg`
(guide's radius rule). `shadow-[var(--nj-shadow)]` → `shadow-sm`/`shadow-md`
(a real Tailwind utility, not an arbitrary CSS-var reference). Plain
untokenized Tailwind colors (`bg-gray-100`, `text-gray-500/600`, `bg-red-50`,
`text-red-500/600`, `border-red-200`, `text-teal-600`, `bg-teal-50`) → the
matching semantic token (`bg-muted`, `text-muted-foreground`,
`bg-destructive/10` + `text-destructive`, etc., picking the token whose
*meaning* matches what the color was communicating, not just the nearest
hue).

## Testing / validation

No test framework exists (unchanged from phases 1-2) — verification is build
success + manual checks, same pattern as before:
- `npm run build` succeeds.
- Log in as `empresa@teste.com` and `admin@sistema.com` (seeded test users)
  and visually compare `/dashboard` (Empresa) and `/` (Admin) against `main`
  for **functional** parity: every clickable tile/row still navigates to the
  same place, the storage-limit banner and module-gate empty state still
  appear under the same conditions (may need to temporarily contrive the
  data to trigger them, or verify by code inspection if the seeded test data
  doesn't naturally hit those branches — call this out explicitly rather than
  silently skipping it), the advogado-role branch still renders
  `TimesheetPage` unchanged.
- Run the `dataviz` skill's palette validator for the donut chart's ordinal
  ramp as described above; confirm no hard FAIL.
- `console --errors` clean on both routes.
- Visually confirm: one hero tile per dashboard (not several colored ones),
  `KpiCard` grids read as sober/white with color only in small accents,
  charts render with the new palette and remain legible.

## Risks

- The Admin dashboard's advogado→`TimesheetPage` branch means this "page" is
  really two unrelated UIs behind one route — the migration only touches the
  non-advogado branch; verify the branch condition itself isn't accidentally
  disturbed while restyling the surrounding file.
- `KpiCard`'s prop surface (from phase 1: `label`, `value`, `delta?`,
  `trend?`, `caption?`, `icon?`, `size?`) doesn't include a built-in
  click/href — confirmed via reading the component. Wrapping it in a
  `<button>` is straightforward but must preserve existing keyboard/
  accessibility behavior (a real `<button>`, not a `<div onClick>`, exactly
  like `SidebarNavLink`'s existing pattern of a real interactive element).
