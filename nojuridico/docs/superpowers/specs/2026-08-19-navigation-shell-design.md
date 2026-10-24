# Navigation shell (phase 2) — retractable sidebar + header

Status: approved by user (2026-08-19), ready for implementation planning.

## Context

Phase 1 (`docs/superpowers/specs/2026-08-19-design-system-foundation-design.md`,
merged to `main`) built the design-system foundation — Tailwind v4, shadcn/ui
primitives, sober tokens scoped to a `.ds` class, and 4 components adapted
from 21st.dev, proven on an isolated `/dev/design-system` route. It
deliberately touched no real page or layout.

This phase is the second of three (see phase 1's spec for the full
breakdown): build the real, production navigation shell — sidebar +
header — for both `src/Empresa/components/EmpresaLayout.tsx` (43 pages)
and `src/Admin/components/AdminLayout.tsx` (31 pages), using phase 1's
foundation. Phase 3 (later, not this spec) migrates the 74 individual
page bodies onto the foundation; this phase only touches the chrome
around them.

The user's ask, in their words: standardize fonts/scale, a retractable
side menu, fewer/soberer colors, shadcn-style components — with a
reference screenshot of a dark-rail SaaS dashboard whose sidebar
collapses to an icon-only rail via a `>>`/`<<` toggle.

### Current state (read from the code, not assumed)

`EmpresaLayout.tsx` and `AdminLayout.tsx` are ~90% structurally
identical — mobile drawer sidebar (no desktop collapse exists today,
only mobile open/close), notification bell with a hand-positioned
dropdown, profile menu with a hand-positioned dropdown, a `nj-sidebar-*`
class family (Task 1 of phase 1 preserved these classes' old values
verbatim, so they still render as before) — but their **navigation
models differ**:

- `EmpresaLayout` drives navigation via `react-router` (`useNavigate`/
  `useLocation`, real paths), filters its menu by `podeAcessar()`
  (habilidade) and `temModuloPlano()` (plan module), and its menu items
  support one level of nested children rendered as an expand/collapse
  accordion (e.g. "CERTIDÕES" → "MINHAS CERTIDÕES" / "CATEGORIAS").
  It also has an empresa switcher (`trocarEmpresa`) when the user
  belongs to more than one company, and an "impersonate mode" banner.
- `AdminLayout` drives navigation via a prop-passed `activeTab`/
  `setActiveTab` pair (no react-router paths), filters its menu by
  `user.subtipo === 'advogado'` (a completely different, smaller menu
  for that subtype), and has no nested/child items today.

Both fetch `/configuracoes-saas` on mount for `logo_url` — this exact
fetch is duplicated a third time in `src/UnifiedLoginPage.tsx`.

Phase 1's `sidebar-nav-group.tsx` (adapted from 21st.dev id 24865)
renders one collapsible section of **flat** items (`{label, href?,
onClick?, active?}`) — it does not support nested children, so it
cannot represent `EmpresaLayout`'s accordion menu as-is.

## Goals

- A single shared, presentational `AppShell` component (sidebar +
  header chrome) that both `EmpresaLayout` and `AdminLayout` render,
  replacing each file's ~250-line hand-rolled `<aside>`/`<header>` JSX
  with a call into `AppShell` plus their own data/permission logic.
- Desktop sidebar collapse to an icon-only rail (~64px), toggled by a
  `>>`/`<<` button, state persisted across reloads.
- Notification bell and profile menu rebuilt on shadcn's `DropdownMenu`
  (Radix-based, correct positioning by construction — no more manual
  `absolute`/click-outside-ref bookkeeping).
- `sidebar-nav-group.tsx` extended to support one level of nested
  children, so `EmpresaLayout`'s accordion menu keeps working.
- The sidebar + header chrome renders in the phase-1 sober palette
  (wrapped in `.ds`); the page content area (`{children}`) is
  deliberately left exactly as it renders today — this phase does not
  touch page content, only chrome.
- A small shared `useSaasConfig()` hook replacing the 2 (soon 3, if
  left alone) duplicated `/configuracoes-saas` fetches this work
  already touches.

## Non-goals

- Any of the 74 individual page bodies (`{children}` content) — their
  visual migration is phase 3.
- Changing what's IN either menu (which routes exist, what's visible to
  which role/plan) — only how the menu is rendered and collapsed.
  `podeAcessarMenu`/`temModuloPlano`/`subtipo==='advogado'` filtering
  logic moves verbatim into each wrapper, unchanged in behavior.
- Mobile: the existing full-width drawer behavior is preserved as-is;
  mobile does not get icon-only collapse (collapsing on a small screen
  has no real estate benefit and shrinks touch targets).
- Dark mode toggle (still not built — phase 1 only defined the tokens).
- `site/`, `backend/`, or anything outside `frontend/src/{Admin,Empresa,
  components,hooks}`.

## Approach

### Component boundary

```
AppShell (presentational, .ds-scoped)
├── Sidebar
│   ├── logo + collapse toggle
│   ├── nav (built from SidebarNavGroup, extended for nested items)
│   └── logout button
└── Header
    ├── headerLeft slot (EmpresaLayout passes the empresa switcher here; AdminLayout passes nothing)
    ├── NotificationsMenu (shadcn DropdownMenu)
    └── ProfileMenu (shadcn DropdownMenu)

EmpresaLayout (wrapper)          AdminLayout (wrapper)
- react-router nav                - activeTab/setActiveTab nav
- podeAcessar/temModuloPlano       - subtipo==='advogado' filtering
- empresa switcher                 - (no switcher)
- notification fetch (empresa API) - notification fetch (admin API)
→ build AppShell props, render <AppShell {...props}>{children}</AppShell>
```

`AppShell` never calls `fetch`, never imports `react-router` or an auth
context, and never knows about "habilidades" or "planos" — it receives
already-decided data (which items to show, which is active, the
notification list, the user's display name) and emits events
(`onNavigate(item)`, `onLogout()`, `onNotificationClick(n)`, etc.) up
to its caller. This is what makes it usable by both nav models.

### `SidebarNavGroup` nesting extension

Add an optional `children?: SidebarNavItem[]` to each item (same shape,
one level only — no need for deeper nesting, nothing in either current
menu goes past one level). When a top-level item has `children`, it
renders as its own local expand/collapse toggle (mirroring
`EmpresaLayout`'s current `expandedMenus` behavior) instead of being a
direct link. `AdminLayout`'s flat menu simply never sets `children` and
is unaffected.

### Collapse behavior

- `isCollapsed: boolean` state in `AppShell`, initialized from
  `localStorage['nj_sidebar_collapsed']` (string `"true"`/`"false"`,
  matching the existing `nj_logged` key's convention), written back on
  toggle.
- Collapsed: sidebar width `~64px` (icon rail), item labels hidden,
  each icon wrapped in a shadcn `Tooltip` showing the label on hover.
  Items with `children` are not expandable while collapsed (matches
  the common retractable-sidebar pattern — expand the rail first to
  reach a submenu).
- Expanded (default): current `w-64` behavior, labels visible, nested
  items expand/collapse as they do today.
- Collapse only applies at the `lg:` breakpoint and up; mobile is
  unaffected (still the existing full-width overlay drawer, unchanged
  behavior, restyled to `.ds` for visual consistency with the new
  header/sidebar chrome).

### `NotificationsMenu` / `ProfileMenu`

Presentational components wrapping shadcn's `DropdownMenu` primitive
(`frontend/src/components/ui/dropdown-menu.tsx`, from phase 1).
`NotificationsMenu` receives `notifications`, `unreadCount`, `onMarkRead`,
`onMarkAllRead`, `onItemClick`, `onViewAll`. `ProfileMenu` receives
`userName`, `roleLabel`, `onProfileClick`, `onLogout`. Neither fetches
data or knows about tokens/API endpoints — that stays in each wrapper,
matching today's split (fetch logic differs per app; presentation does
not need to).

### `useSaasConfig()` shared hook

`frontend/src/hooks/useSaasConfig.ts` — encapsulates the `fetch(
'${API_URL}/configuracoes-saas')` call, returns `{ logoUrl, nomeSistema,
telefone, loading }`. Replaces the duplicated inline fetch in both
`EmpresaLayout` and `AdminLayout` (and is available for
`UnifiedLoginPage.tsx` to adopt later, though updating that file is not
in this phase's scope — it is not part of either shell).

## Testing / validation

No test framework exists in `frontend/` (unchanged from phase 1) —
verification is build success + manual checks:

- `npm run build` succeeds.
- Log in as `admin@sistema.com` and `empresa@teste.com` (seeded test
  users, per this session's earlier setup) and click through both
  apps: sidebar collapse/expand persists across a reload, nested menu
  items (Empresa) still expand/collapse and navigate correctly, the
  advogado-subtype menu (Admin) still shows its reduced item set,
  notifications bell and profile menu open/close and act correctly,
  the empresa switcher (Empresa only) still works, mobile drawer still
  opens/closes and is unaffected by desktop collapse state.
- Page content (`{children}`) must look exactly as it does on `main`
  today — only the chrome around it should look different.
- `console --errors` clean on both `/empresa` and `/admin` routes.

## Risks

- `AdminLayout`'s `activeTab` model has no URL/path per item for some
  entries — `AppShell`'s `onNavigate` contract must accept an opaque
  "item id" (not assume a path), with each wrapper deciding what that
  id means (a route push for Empresa, a state update for Admin).
- Preserving exact permission-filtering behavior while moving JSX
  ownership into a shared component is the main correctness risk in
  this phase — mitigate by keeping ALL filtering logic in the wrappers
  (unchanged) and only ever passing `AppShell` an already-filtered,
  already-decided item list.
