# Navigation Shell (Phase 2) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace `EmpresaLayout.tsx`'s and `AdminLayout.tsx`'s duplicated, mobile-only-drawer sidebar+header chrome with a single shared `AppShell` component (desktop collapse-to-icon-rail, shadcn `DropdownMenu`-based notification/profile menus, sober `.ds` palette) — with zero change to page content or to either app's permission/navigation logic.

**Architecture:** `AppShell` is a pure presentational component: it owns UI-only state (mobile drawer open/closed, desktop collapsed/expanded, persisted to `localStorage`) and renders from props (already-filtered nav items, notification data, user info) — it never fetches data, never imports `react-router` or an auth context, and never knows about "habilidades" or "planos". `EmpresaLayout` and `AdminLayout` keep 100% of their existing data-fetching and permission-filtering logic unchanged, and become thin wrappers that compute `AppShell` props and render `<AppShell>{children}</AppShell>`. A correctness point discovered while planning (not in the spec, verified against the actual current files): both layouts' content area currently depends on the legacy `.empresa-panel`/`.admin-panel` CSS classes (12px base font-size, card-border tweaks) cascading onto `{children}` — `AppShell` must keep applying that class to its content `<section>` (via a `contentClassName` prop) even though its own chrome is `.ds`-scoped and does not use it, or every one of the ~74 existing pages loses styling this phase explicitly promises not to touch.

**Tech Stack:** React 19, the phase-1 foundation (Tailwind v4, shadcn/ui primitives, `.ds` tokens), `sidebar-nav-group.tsx` and other components from phase 1, `lucide-react` (already installed).

**Spec:** `docs/superpowers/specs/2026-08-20-navigation-shell-design.md`

## Correction to the spec, made while planning

The spec's approach section says to "extend `sidebar-nav-group.tsx` to
support nested children." Having now read the actual file (built in
phase 1), this is unnecessary: `SidebarNavGroup` already renders
exactly one collapsible group whose `items` are always-visible-when-open
flat sub-items — which is precisely the shape needed for the handful of
menu entries that have children (e.g. "CERTIDÕES" → its two children).
What's actually missing is a component for the *majority* of entries,
which have **no** children and need to render as a single, non-toggling
link styled consistently with `SidebarNavGroup`'s trigger row. Task 2
below builds that (`SidebarNavLink`) instead of modifying
`sidebar-nav-group.tsx`, which is used unmodified. The end-user result
(collapsible parents + plain links, retractable rail) is unchanged from
what was approved — this is purely a component-boundary correction.

## Global Constraints

- Repo root: `/Users/hyago/Documents/nojuridico/nojuridico`. All paths below are relative to this root unless stated otherwise. Work happens in an isolated git worktree (see Setup in the subagent-driven-development skill) branched from `main` — this branch already contains the phase-1 foundation, merged there in the previous session.
- Scope: `frontend/src/components/shell/**` (new), `frontend/src/components/ui/sidebar-nav-link.tsx` (new), `frontend/src/hooks/useSaasConfig.ts` (new), `frontend/src/Empresa/components/EmpresaLayout.tsx` (modified), `frontend/src/Admin/components/AdminLayout.tsx` (modified). Do not touch any file under `frontend/src/Empresa/pages/**`, `frontend/src/Admin/pages/**`, `site/`, `backend/`, or `sidebar-nav-group.tsx` itself (used as-is, not modified — see correction above).
- After every task, run `npm run build` (inside `frontend/`) and confirm it exits 0.
- No unit test framework exists in `frontend/` — verification is build success + manual dev-server checks (login as the seeded test users, click through both apps), matching phase 1's approach. Backend runs via `php artisan serve` on port 8000 (already set up in an earlier session); frontend dev server via `npm run dev` inside `frontend/`. Test credentials: `admin@sistema.com` / `123456` (redirects to `/admin`), `empresa@teste.com` / `123456` (redirects to `/empresa`, has an active subscription and a linked "Empresa Teste LTDA").
- Content styling preservation: any task touching `EmpresaLayout.tsx` or `AdminLayout.tsx` MUST keep passing `contentClassName="empresa-panel"` / `"admin-panel"` (respectively) into `AppShell`, exactly as detailed in Tasks 5 and 6 — removing it silently breaks font-size and card-border styling on every real page in that app.
- All new/modified `.tsx` files render inside `.ds` (via `AppShell`'s root) or consume tokens that only resolve correctly inside `.ds` — do not use bare `bg-primary`/`bg-accent`/etc. classes outside of what `AppShell` and its children already establish.

---

### Task 1: `useSaasConfig()` shared hook

**Files:**
- Create: `frontend/src/hooks/useSaasConfig.ts`

**Interfaces:**
- Produces: `useSaasConfig(): { logoUrl: string; nomeSistema: string; telefone: string | null; loading: boolean }` — Tasks 5 and 6 call this to replace their existing inline `/configuracoes-saas` fetch.

- [ ] **Step 1: Write the hook**

Create `frontend/src/hooks/useSaasConfig.ts`:

```ts
import { useEffect, useState } from 'react';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

export interface SaasConfig {
    logoUrl: string;
    nomeSistema: string;
    telefone: string | null;
    loading: boolean;
}

export function useSaasConfig(): SaasConfig {
    const [logoUrl, setLogoUrl] = useState('');
    const [nomeSistema, setNomeSistema] = useState('NoJurídico');
    const [telefone, setTelefone] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);

    useEffect(() => {
        let cancelled = false;
        const carregar = async () => {
            try {
                const response = await fetch(`${API_URL}/configuracoes-saas`);
                if (response.ok) {
                    const data = await response.json();
                    if (cancelled) return;
                    if (data.logo_url) setLogoUrl(data.logo_url);
                    if (data.nome_sistema) setNomeSistema(data.nome_sistema);
                    if (data.telefone) setTelefone(data.telefone);
                }
            } catch (error) {
                console.error('Erro ao carregar configurações:', error);
            } finally {
                if (!cancelled) setLoading(false);
            }
        };
        carregar();
        return () => {
            cancelled = true;
        };
    }, []);

    return { logoUrl, nomeSistema, telefone, loading };
}
```

This is a direct extraction of the fetch logic already duplicated
identically (down to the exact response field names) in both
`EmpresaLayout.tsx` (lines 97-119) and `AdminLayout.tsx` (lines 86-103)
— no new behavior, just deduplication. The `cancelled` guard is new
(the originals don't have it) — a correctness improvement for a hook
that may unmount before its fetch resolves, at negligible cost.

- [ ] **Step 2: Verify the build**

```bash
cd frontend
npm run build
```

Expected: exits 0 (the hook isn't wired into anything yet, but must be valid TypeScript).

- [ ] **Step 3: Commit**

```bash
git add frontend/src/hooks/useSaasConfig.ts
git commit -m "$(cat <<'EOF'
feat: extract useSaasConfig hook

Deduplicates the /configuracoes-saas fetch currently copy-pasted
identically in EmpresaLayout and AdminLayout. Not wired in yet —
Tasks 5 and 6 adopt it.
EOF
)"
```

---

### Task 2: `SidebarNavLink` component

**Files:**
- Create: `frontend/src/components/ui/sidebar-nav-link.tsx`

**Interfaces:**
- Consumes: `cn()` from `frontend/src/lib/utils.ts`.
- Produces: `SidebarNavLink` component. Task 4 (`AppShell`) imports it for every nav item that has no children.

- [ ] **Step 1: Write the component**

Create `frontend/src/components/ui/sidebar-nav-link.tsx`:

```tsx
"use client"

import * as React from "react"
import type { LucideIcon } from "lucide-react"

import { cn } from "@/lib/utils"

export interface SidebarNavLinkProps {
  /** Visible text. */
  label: string
  /** Optional leading icon. */
  icon?: LucideIcon
  /** Link target. Defaults to "#" when omitted (parent supplies onClick for routing). */
  href?: string
  /** Click handler — the parent is expected to call preventDefault() and handle routing. */
  onClick?: (event: React.MouseEvent<HTMLAnchorElement>) => void
  /** Marks this as the current page. */
  active?: boolean
  className?: string
}

export function SidebarNavLink({
  label,
  icon: Icon,
  href,
  onClick,
  active,
  className,
}: SidebarNavLinkProps) {
  return (
    <a
      href={href ?? "#"}
      onClick={onClick}
      aria-current={active ? "page" : undefined}
      className={cn(
        "flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-sm font-medium text-foreground hover:bg-accent hover:text-accent-foreground",
        active && "bg-accent text-primary",
        className
      )}
    >
      {Icon && (
        <Icon className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
      )}
      {label}
    </a>
  )
}

export default SidebarNavLink
```

This deliberately mirrors `sidebar-nav-group.tsx`'s trigger-row classes
exactly (`hover:bg-accent hover:text-accent-foreground`, same padding/
sizing) so a flat link and a group trigger look identical at rest —
only the active-state and chevron distinguish them.

- [ ] **Step 2: Verify the build**

```bash
cd frontend
npm run build
```

Expected: exits 0.

- [ ] **Step 3: Commit**

```bash
git add frontend/src/components/ui/sidebar-nav-link.tsx
git commit -m "feat: add SidebarNavLink for flat (non-expandable) sidebar items"
```

---

### Task 3: `NotificationsMenu` + `ProfileMenu`

**Files:**
- Create: `frontend/src/components/shell/NotificationsMenu.tsx`
- Create: `frontend/src/components/shell/ProfileMenu.tsx`

**Interfaces:**
- Consumes: `Button` (`@/components/ui/button`), `Avatar`/`AvatarFallback` (`@/components/ui/avatar`), `DropdownMenu`/`DropdownMenuContent`/`DropdownMenuItem`/`DropdownMenuSeparator`/`DropdownMenuTrigger` (`@/components/ui/dropdown-menu`), `cn()` (`@/lib/utils`) — all from phase 1, confirmed present with these exact export names.
- Produces: `NotificationsMenu` component + the `AppShellNotification` type it defines; `ProfileMenu` component. Task 4 imports both.

- [ ] **Step 1: Write `NotificationsMenu`**

Create `frontend/src/components/shell/NotificationsMenu.tsx`:

```tsx
"use client"

import * as React from "react"
import { Bell, Check } from "lucide-react"

import { cn } from "@/lib/utils"
import { Button } from "@/components/ui/button"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"

export interface AppShellNotification {
  id: number
  titulo: string
  mensagem: string
  lida: boolean
  created_at: string
}

export interface NotificationsMenuProps {
  notifications: AppShellNotification[]
  unreadCount: number
  onMarkRead: (id: number) => void
  onMarkAllRead: () => void
  onItemClick: (notification: AppShellNotification) => void
  onViewAll: () => void
}

export function NotificationsMenu({
  notifications,
  unreadCount,
  onMarkRead,
  onMarkAllRead,
  onItemClick,
  onViewAll,
}: NotificationsMenuProps) {
  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button variant="ghost" size="icon" className="relative" aria-label="Notificações">
          <Bell size={20} />
          {unreadCount > 0 && (
            <span className="absolute -top-0.5 -right-0.5 flex h-[18px] min-w-[18px] items-center justify-center rounded-full bg-accent px-1 text-[10px] font-bold text-accent-foreground">
              {unreadCount > 9 ? "9+" : unreadCount}
            </span>
          )}
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="w-80 p-0">
        <div className="flex items-center justify-between border-b border-border px-4 py-3">
          <span className="text-sm font-bold">Notificações</span>
          {unreadCount > 0 && (
            <button
              onClick={(event) => {
                event.stopPropagation()
                onMarkAllRead()
              }}
              className="flex items-center gap-1 text-[10px] font-bold text-primary hover:text-accent"
            >
              <Check size={12} />
              Marcar todas como lidas
            </button>
          )}
        </div>
        <div className="max-h-80 overflow-y-auto">
          {notifications.length === 0 ? (
            <div className="px-4 py-8 text-center">
              <Bell className="mx-auto mb-2 text-muted-foreground/40" size={32} />
              <p className="text-sm text-muted-foreground">Nenhuma notificação</p>
            </div>
          ) : (
            notifications.slice(0, 10).map((n) => (
              <div
                key={n.id}
                onClick={() => {
                  if (!n.lida) onMarkRead(n.id)
                  onItemClick(n)
                }}
                className={cn(
                  "cursor-pointer border-b border-border px-4 py-3 hover:bg-accent",
                  !n.lida && "bg-accent/5"
                )}
              >
                <div className="flex items-start gap-3">
                  <div
                    className={cn(
                      "mt-1.5 h-2 w-2 shrink-0 rounded-full",
                      n.lida ? "bg-muted-foreground/30" : "bg-accent"
                    )}
                  />
                  <div className="min-w-0 flex-1">
                    <p className="truncate text-xs font-bold">{n.titulo}</p>
                    <p className="line-clamp-2 text-[11px] text-muted-foreground">
                      {n.mensagem}
                    </p>
                    <p className="mt-1 text-[10px] text-muted-foreground/70">
                      {new Date(n.created_at).toLocaleString("pt-BR")}
                    </p>
                  </div>
                </div>
              </div>
            ))
          )}
        </div>
        <button
          onClick={onViewAll}
          className="w-full border-t border-border px-4 py-3 text-[12px] font-bold tracking-wider text-primary uppercase hover:bg-accent"
        >
          Ver todas as notificações
        </button>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

export default NotificationsMenu
```

- [ ] **Step 2: Write `ProfileMenu`**

Create `frontend/src/components/shell/ProfileMenu.tsx`:

```tsx
"use client"

import * as React from "react"
import { User as UserIcon, LogOut, ChevronDown } from "lucide-react"

import { Button } from "@/components/ui/button"
import { Avatar, AvatarFallback } from "@/components/ui/avatar"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"

export interface ProfileMenuProps {
  userName: string
  roleLabel: string
  onProfileClick: () => void
  onLogout: () => void
}

export function ProfileMenu({ userName, roleLabel, onProfileClick, onLogout }: ProfileMenuProps) {
  const initials = userName
    .split(" ")
    .slice(0, 2)
    .map((part) => part[0]?.toUpperCase() ?? "")
    .join("")

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button variant="ghost" className="h-auto gap-2.5 px-2 py-1.5">
          <Avatar size="lg">
            <AvatarFallback>{initials || <UserIcon size={16} />}</AvatarFallback>
          </Avatar>
          <div className="hidden text-left xl:block">
            <p className="text-[13px] leading-none font-bold">{userName}</p>
            <p className="mt-1 text-[9px] font-bold tracking-widest text-muted-foreground uppercase">
              {roleLabel}
            </p>
          </div>
          <ChevronDown size={14} className="text-muted-foreground" />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="w-52">
        <DropdownMenuItem onClick={onProfileClick}>
          <UserIcon size={16} />
          Meu Perfil
        </DropdownMenuItem>
        <DropdownMenuSeparator />
        <DropdownMenuItem variant="destructive" onClick={onLogout}>
          <LogOut size={16} />
          Sair
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

export default ProfileMenu
```

- [ ] **Step 3: Verify the build**

```bash
cd frontend
npm run build
```

Expected: exits 0.

- [ ] **Step 4: Commit**

```bash
git add frontend/src/components/shell/NotificationsMenu.tsx frontend/src/components/shell/ProfileMenu.tsx
git commit -m "feat: add NotificationsMenu and ProfileMenu (shadcn DropdownMenu-based)"
```

---

### Task 4: `AppShell`

**Files:**
- Create: `frontend/src/components/shell/AppShell.tsx`

**Interfaces:**
- Consumes: `SidebarNavGroup`/`SidebarNavItem` (`@/components/ui/sidebar-nav-group`, used unmodified — see the plan-level correction above), `SidebarNavLink` (Task 2), `NotificationsMenu`/`AppShellNotification` (Task 3), `ProfileMenu` (Task 3), `Tooltip`/`TooltipContent`/`TooltipProvider`/`TooltipTrigger` (`@/components/ui/tooltip`, from phase 1), `cn()`.
- Produces: `AppShell` component and the `AppShellNavItem`/`AppShellNavChild` types. Tasks 5 and 6 both import and render it.

- [ ] **Step 1: Write the component**

Create `frontend/src/components/shell/AppShell.tsx`:

```tsx
"use client"

import * as React from "react"
import { useEffect, useState } from "react"
import type { LucideIcon } from "lucide-react"
import { Menu, X, PanelLeftClose, PanelLeftOpen, LogOut } from "lucide-react"

import { cn } from "@/lib/utils"
import {
  Tooltip,
  TooltipContent,
  TooltipProvider,
  TooltipTrigger,
} from "@/components/ui/tooltip"
import { SidebarNavGroup, type SidebarNavItem } from "@/components/ui/sidebar-nav-group"
import { SidebarNavLink } from "@/components/ui/sidebar-nav-link"
import { NotificationsMenu, type AppShellNotification } from "@/components/shell/NotificationsMenu"
import { ProfileMenu } from "@/components/shell/ProfileMenu"

const COLLAPSE_STORAGE_KEY = "nj_sidebar_collapsed"

export interface AppShellNavChild {
  id: string
  label: string
  icon: LucideIcon
  href?: string
  active: boolean
}

export interface AppShellNavItem {
  id: string
  label: string
  icon: LucideIcon
  href?: string
  active: boolean
  children?: AppShellNavChild[]
}

export interface AppShellProps {
  logoUrl: string
  navItems: AppShellNavItem[]
  onNavigate: (target: { id: string; href?: string }) => void
  onLogout: () => void
  userName: string
  roleLabel: string
  onProfileClick: () => void
  notifications: AppShellNotification[]
  unreadCount: number
  onMarkRead: (id: number) => void
  onMarkAllRead: () => void
  onNotificationClick: (notification: AppShellNotification) => void
  onViewAllNotifications: () => void
  /** App-specific content rendered in the desktop header, left of the notification/profile icons (e.g. an empresa switcher). */
  headerLeft?: React.ReactNode
  /**
   * Legacy per-app CSS class ("empresa-panel" / "admin-panel") applied ONLY to the
   * content section, not to the shell chrome — content pages still depend on this
   * class's cascading font-size/border rules until phase 3 migrates them.
   */
  contentClassName?: string
  children: React.ReactNode
}

export function AppShell({
  logoUrl,
  navItems,
  onNavigate,
  onLogout,
  userName,
  roleLabel,
  onProfileClick,
  notifications,
  unreadCount,
  onMarkRead,
  onMarkAllRead,
  onNotificationClick,
  onViewAllNotifications,
  headerLeft,
  contentClassName,
  children,
}: AppShellProps) {
  const [isMobileOpen, setIsMobileOpen] = useState(false)
  const [isCollapsed, setIsCollapsed] = useState(() => {
    if (typeof window === "undefined") return false
    return window.localStorage.getItem(COLLAPSE_STORAGE_KEY) === "true"
  })

  useEffect(() => {
    window.localStorage.setItem(COLLAPSE_STORAGE_KEY, String(isCollapsed))
  }, [isCollapsed])

  const handleNavigate = (target: { id: string; href?: string }) => {
    onNavigate(target)
    setIsMobileOpen(false)
  }

  // Sub-items aren't reachable while the rail is collapsed — expand it first.
  const handleCollapsedParentClick = () => setIsCollapsed(false)

  return (
    <TooltipProvider delayDuration={200}>
      <div className="ds flex h-screen overflow-hidden bg-background text-foreground">
        {isMobileOpen && (
          <div
            className="fixed inset-0 z-40 bg-black/50 lg:hidden"
            onClick={() => setIsMobileOpen(false)}
          />
        )}

        <aside
          className={cn(
            "fixed top-0 z-50 flex h-screen w-64 select-none flex-col border-r border-border bg-card transition-transform duration-200 ease-in-out lg:sticky lg:transition-[width]",
            isCollapsed ? "lg:w-16" : "lg:w-64",
            isMobileOpen ? "translate-x-0" : "-translate-x-full lg:translate-x-0"
          )}
        >
          <div className="flex items-center justify-between px-4 pt-6 pb-3">
            <div className={cn("flex min-w-0 items-center", isCollapsed && "lg:hidden")}>
              {logoUrl ? (
                <img src={logoUrl} alt="Logo" className="h-8 w-auto object-contain" />
              ) : (
                <div className="h-8 w-32" />
              )}
            </div>
            <button
              onClick={() => setIsMobileOpen(false)}
              className="p-2 text-muted-foreground hover:text-foreground lg:hidden"
              aria-label="Fechar menu"
            >
              <X size={20} />
            </button>
            <button
              onClick={() => setIsCollapsed((v) => !v)}
              className="hidden rounded-md p-2 text-muted-foreground hover:bg-accent hover:text-accent-foreground lg:block"
              aria-label={isCollapsed ? "Expandir menu" : "Recolher menu"}
            >
              {isCollapsed ? <PanelLeftOpen size={18} /> : <PanelLeftClose size={18} />}
            </button>
          </div>

          <nav className="flex-1 space-y-1 overflow-y-auto px-2 pb-2">
            {navItems.map((item) => {
              const Icon = item.icon
              const hasChildren = !!item.children && item.children.length > 0

              if (isCollapsed) {
                return (
                  <Tooltip key={item.id}>
                    <TooltipTrigger asChild>
                      <button
                        onClick={() =>
                          hasChildren
                            ? handleCollapsedParentClick()
                            : handleNavigate({ id: item.id, href: item.href })
                        }
                        className={cn(
                          "flex w-full items-center justify-center rounded-md p-2 text-foreground hover:bg-accent hover:text-accent-foreground",
                          item.active && !hasChildren && "bg-accent text-primary"
                        )}
                      >
                        <Icon size={18} />
                      </button>
                    </TooltipTrigger>
                    <TooltipContent side="right">{item.label}</TooltipContent>
                  </Tooltip>
                )
              }

              if (hasChildren) {
                return (
                  <SidebarNavGroup
                    key={item.id}
                    label={item.label}
                    icon={Icon}
                    defaultOpen={item.active || item.children!.some((c) => c.active)}
                    items={item.children!.map<SidebarNavItem>((child) => ({
                      label: child.label,
                      href: child.href,
                      active: child.active,
                      onClick: (event) => {
                        event.preventDefault()
                        handleNavigate({ id: child.id, href: child.href })
                      },
                    }))}
                  />
                )
              }

              return (
                <SidebarNavLink
                  key={item.id}
                  label={item.label}
                  icon={Icon}
                  href={item.href}
                  active={item.active}
                  onClick={(event) => {
                    event.preventDefault()
                    handleNavigate({ id: item.id, href: item.href })
                  }}
                />
              )
            })}
          </nav>

          <div className="border-t border-border p-2">
            <button
              onClick={onLogout}
              className={cn(
                "flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-sm font-medium text-muted-foreground hover:bg-accent hover:text-accent-foreground",
                isCollapsed && "lg:justify-center"
              )}
            >
              <LogOut size={16} />
              <span className={cn(isCollapsed && "lg:hidden")}>Encerrar sessão</span>
            </button>
          </div>
        </aside>

        <div className="flex min-w-0 flex-1 flex-col overflow-hidden">
          <header className="sticky top-0 z-30 flex h-16 items-center justify-between border-b border-border bg-background px-4 lg:h-20 lg:px-8">
            <button
              onClick={() => setIsMobileOpen(true)}
              className="p-2 text-muted-foreground hover:text-foreground lg:hidden"
              aria-label="Abrir menu"
            >
              <Menu size={22} />
            </button>

            <div className="hidden min-w-0 items-center gap-3 lg:flex">{headerLeft}</div>

            <div className="ml-auto flex items-center gap-2">
              <NotificationsMenu
                notifications={notifications}
                unreadCount={unreadCount}
                onMarkRead={onMarkRead}
                onMarkAllRead={onMarkAllRead}
                onItemClick={onNotificationClick}
                onViewAll={onViewAllNotifications}
              />
              <ProfileMenu
                userName={userName}
                roleLabel={roleLabel}
                onProfileClick={onProfileClick}
                onLogout={onLogout}
              />
            </div>
          </header>

          <section className={cn("flex-1 overflow-y-auto p-4 lg:p-10", contentClassName)}>
            {children}
          </section>
        </div>
      </div>
    </TooltipProvider>
  )
}

export default AppShell
```

Note the content `<section>`'s padding is `p-4 lg:p-10` — matching
**both** original layouts' section padding exactly (verified: both
`EmpresaLayout.tsx` and `AdminLayout.tsx` used `p-4 lg:p-10` on their
content section), so existing page content's spacing does not shift.

- [ ] **Step 2: Verify the build**

```bash
cd frontend
npm run build
```

Expected: exits 0. `AppShell` isn't wired into either layout yet, so
this only proves it type-checks and compiles standalone.

- [ ] **Step 3: Commit**

```bash
git add frontend/src/components/shell/AppShell.tsx
git commit -m "$(cat <<'EOF'
feat: add AppShell (shared sidebar + header chrome)

Presentational component: desktop collapse-to-icon-rail (persisted to
localStorage), mobile drawer, DropdownMenu-based notifications/profile.
Not wired into EmpresaLayout or AdminLayout yet — Tasks 5 and 6 do
that. Preserves the legacy .empresa-panel/.admin-panel class on its
content section via contentClassName so existing pages don't lose
their current styling.
EOF
)"
```

---

### Task 5: Wire `EmpresaLayout` to `AppShell`

**Files:**
- Modify: `frontend/src/Empresa/components/EmpresaLayout.tsx`

**Interfaces:**
- Consumes: `AppShell`/`AppShellNavItem`/`AppShellNavChild` (Task 4), `useSaasConfig` (Task 1).

The current file is 677 lines. This task keeps essentially all of its
logic (lines 1-78, the `menuItems` data at 121-180, notification
fetch/mark-read at 182-244, `podeAcessarMenu`/`menusVisiveis` at
262-284, `getActiveTab`/`isMenuExpanded`/`toggleMenu` at 286-314)
**unchanged**, and replaces: the `logoUrl`/`configTelefone`/
`configNomeSistema` state + fetch effect (lines 91-119), the
mobile-drawer/dropdown UI state that `AppShell` now owns internally
(`isSidebarOpen` at line 79, `showNotificacoes`/`notifRef` at 84-85,
`showPerfilMenu`/`perfilRef` at 88-89, and the click-outside effect at
246-258 — all superseded, Radix's `DropdownMenu` and `AppShell`'s own
state manage this now), `expandedMenus`/`isMenuExpanded`/`toggleMenu`
(lines 80, 306-314 — superseded by `SidebarNavGroup`'s own internal
Radix Collapsible state, one per group, via `defaultOpen`),
`handleMenuClick`/`renderMenuItem` (316-374 — superseded by the
`appShellNavItems` mapping below), and the entire return JSX (376-676).

- [ ] **Step 1: Remove now-superseded state and effects**

Delete these lines (verify against the current file — line numbers
may have drifted slightly from edits in phase 1, match by content):

```tsx
const [isSidebarOpen, setIsSidebarOpen] = useState(false);
const [expandedMenus, setExpandedMenus] = useState<string[]>(['contratos']);
```
and
```tsx
const [showNotificacoes, setShowNotificacoes] = useState(false);
const notifRef = useRef<HTMLDivElement>(null);

// Dropdown Perfil
const [showPerfilMenu, setShowPerfilMenu] = useState(false);
const perfilRef = useRef<HTMLDivElement>(null);

// Logo e telefone dinâmicos
const [logoUrl, setLogoUrl] = useState("");
const [configTelefone, setConfigTelefone] = useState<string | null>(null);
const [configNomeSistema, setConfigNomeSistema] = useState("NoJurídico");
const getToken = () => localStorage.getItem('empresa_token');

// Carregar configurações SaaS (logo e telefone)
useEffect(() => {
    const carregarConfiguracoes = async () => {
        try {
            const response = await fetch(`${API_URL}/configuracoes-saas`);
            if (response.ok) {
                const data = await response.json();
                if (data.logo_url) {
                    setLogoUrl(data.logo_url);
                }
                if (data.telefone) {
                    setConfigTelefone(data.telefone);
                }
                if (data.nome_sistema) {
                    setConfigNomeSistema(data.nome_sistema);
                }
            }
        } catch (error) {
            console.error('Erro ao carregar configurações:', error);
        }
    };
    carregarConfiguracoes();
}, []);
```

and the click-outside effect:
```tsx
// Fechar dropdowns ao clicar fora
useEffect(() => {
    const handleClickOutside = (event: MouseEvent) => {
        if (notifRef.current && !notifRef.current.contains(event.target as Node)) {
            setShowNotificacoes(false);
        }
        if (perfilRef.current && !perfilRef.current.contains(event.target as Node)) {
            setShowPerfilMenu(false);
        }
    };
    document.addEventListener('click', handleClickOutside);
    return () => document.removeEventListener('click', handleClickOutside);
}, []);
```

and `getToken` — check whether `carregarNotificacoes`/`marcarComoLida`/
`marcarTodasComoLidas` (kept, see below) call `getToken()`; if so, keep
a `getToken` definition (it's used for the `Authorization` header, not
just the deleted config fetch) — re-add it as a plain function if this
step removed it as part of the block above:
```tsx
const getToken = () => localStorage.getItem('empresa_token');
```

- [ ] **Step 2: Add the `useSaasConfig` import and call**

Add to the imports:
```tsx
import { useSaasConfig } from '../../hooks/useSaasConfig';
import AppShell, { type AppShellNavItem } from '../../components/shell/AppShell';
```

Add near the top of the component body (replacing the deleted
logo/telefone state):
```tsx
const { logoUrl, nomeSistema: configNomeSistema, telefone: configTelefone } = useSaasConfig();
```

- [ ] **Step 3: Add notification routing + nav item mapping helpers**

Add these functions in the component body, near `carregarNotificacoes`
(which stays unchanged):

```tsx
const getNotificacaoRoute = (notif: Notificacao): string => {
    if (notif.deep_link) return notif.deep_link;
    if (notif.certidao_id) return '/certidoes';
    if (notif.procuracao_id) return '/procuracoes';
    if (notif.obrigacao_id) return '/arquivos';
    if (notif.ticket_id) return '/tickets';
    if (notif.tipo?.includes('certidao') || notif.tipo?.includes('certidão')) return '/certidoes';
    if (notif.tipo?.includes('procuracao') || notif.tipo?.includes('procuração')) return '/procuracoes';
    if (notif.tipo?.includes('obrigacao') || notif.tipo?.includes('obrigação')) return '/arquivos';
    if (notif.tipo?.includes('ticket')) return '/tickets';
    return '/dashboard';
};

const handleNotificationClick = (n: Notificacao) => {
    navigate(getNotificacaoRoute(n));
};
```

(This is `EmpresaLayout`'s existing inline `getNotificacaoRoute`
closure from inside the old notification dropdown JSX, lifted out
unchanged — same logic, same order of checks.)

Add the nav-item mapping, replacing `renderMenuItem`/`handleMenuClick`:

```tsx
const activeTab = getActiveTab();

const appShellNavItems: AppShellNavItem[] = menusVisiveis.map((item) => ({
    id: item.id,
    label: item.label,
    icon: item.icon,
    href: item.path,
    active: activeTab === item.id,
    children: item.children
        ?.filter((child) => {
            if (child.moduloPlano && !temModuloPlano(child.moduloPlano)) return false;
            return !child.modulo || podeAcessar(child.modulo);
        })
        .map((child) => ({
            id: child.id,
            label: child.label,
            icon: child.icon,
            href: child.path,
            active: activeTab === child.id,
        })),
}));

const handleNavigate = ({ href }: { id: string; href?: string }) => {
    if (href) navigate(href);
};
```

This preserves the exact same child-visibility filter the old
`renderMenuItem` applied (lines 356-359 of the original), just computed
once up front instead of inline during render.

- [ ] **Step 4: Build the `headerLeft` slot**

Add, still inside the component body, before the `return`:

```tsx
const headerLeft = (
    <div className="flex items-center gap-3">
        <div className="flex shrink-0 items-center gap-3 rounded-2xl border border-border bg-muted px-3 py-1.5">
            <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-foreground text-background">
                <Building2 size={16} />
            </div>
            <div className="flex shrink-0 flex-col">
                <span className="text-[14px] leading-tight font-bold">
                    {empresaAtiva?.nome_fantasia || empresaAtiva?.razao_social}
                </span>
                {empresaAtiva?.cnpj && (
                    <button
                        onClick={() => {
                            navigator.clipboard.writeText(empresaAtiva.cnpj || '');
                            const btn = document.getElementById('copy-cnpj-btn');
                            if (btn) {
                                btn.classList.add('text-success');
                                setTimeout(() => btn.classList.remove('text-success'), 1500);
                            }
                        }}
                        id="copy-cnpj-btn"
                        className="group mt-0.5 flex items-center gap-1.5 text-[11px] text-muted-foreground transition-colors hover:text-accent"
                        title="Clique para copiar o CNPJ"
                    >
                        <span>{empresaAtiva.cnpj}</span>
                        <Copy size={11} className="opacity-0 transition-opacity group-hover:opacity-100" />
                    </button>
                )}
            </div>
            {empresas.length > 1 && (
                <button
                    onClick={trocarEmpresa}
                    className="ml-1 rounded-xl p-2 text-muted-foreground transition-all hover:bg-accent hover:text-accent-foreground"
                    title="Trocar empresa"
                >
                    <RefreshCw size={15} />
                </button>
            )}
        </div>
        {sessionStorage.getItem('impersonate_mode') === 'true' && (
            <div className="flex items-center gap-2 rounded-xl border border-warning/25 bg-warning/10 px-3 py-1.5">
                <Shield size={14} className="text-warning" />
                <span className="text-[11px] font-bold text-warning">
                    Modo Admin ({sessionStorage.getItem('impersonate_admin') || 'Admin'})
                </span>
                <button
                    onClick={() => {
                        sessionStorage.removeItem('impersonate_mode');
                        sessionStorage.removeItem('impersonate_admin');
                        sessionStorage.removeItem('empresa_ativa');
                        localStorage.removeItem('empresa_token');
                        localStorage.removeItem('empresa_user');
                        localStorage.removeItem('empresa_empresas');
                        window.location.href = '/admin/empresas';
                    }}
                    className="ml-1 rounded-lg bg-warning px-2 py-0.5 text-[10px] font-bold text-warning-foreground uppercase transition-all hover:brightness-110"
                >
                    Sair
                </button>
            </div>
        )}
    </div>
);
```

This is the original desktop-header JSX (company pill, CNPJ copy,
empresa switcher, impersonate banner) with two deliberate, disclosed
changes: `--nj-*`/`bg-paper`/`text-ink`-family classes become their
token equivalents, and the impersonate banner switches from the brand
accent color to the `warning` semantic token (a caution state is what
`warning` is for — the original just reused the brand accent because
no semantic tokens existed yet).

- [ ] **Step 5: Replace the return JSX**

Replace the entire `return (...)` block (from `return (` through the
matching closing `);` — the whole `<div className="empresa-panel"
...>...</div>` and its trailing `<HelpFloatingButton ... />` sibling)
with:

```tsx
return (
    <>
        <AppShell
            logoUrl={logoUrl}
            navItems={appShellNavItems}
            onNavigate={handleNavigate}
            onLogout={logout}
            userName={user?.name || ''}
            roleLabel={userProfile === UserProfile.ADMIN ? 'Gestão' : 'Operacional'}
            onProfileClick={() => navigate('/perfil')}
            notifications={notificacoes}
            unreadCount={naoLidas}
            onMarkRead={marcarComoLida}
            onMarkAllRead={marcarTodasComoLidas}
            onNotificationClick={handleNotificationClick}
            onViewAllNotifications={() => navigate('/notificacoes')}
            headerLeft={headerLeft}
            contentClassName="empresa-panel"
        >
            {children}
        </AppShell>
        <HelpFloatingButton
            whatsappTelefone={configTelefone}
            showAiOption={location.pathname.startsWith('/modelos/') && temModuloPlano('ia')}
            nomeSistema={configNomeSistema}
        />
    </>
);
```

`HelpFloatingButton` stays a sibling of the shell (not nested inside
`{children}`), preserving its exact original DOM position relative to
the rest of the layout (it was a sibling of the old `.empresa-panel`
div, not nested inside the content section).

- [ ] **Step 6: Verify the build**

```bash
cd frontend
npm run build
```

Expected: exits 0. Fix any TypeScript errors from leftover unused
imports (e.g. `Menu`, `X`, `ChevronDown`, `Check` from `lucide-react`
may now be unused in this file if nothing else references them — check
with the compiler's unused-import warnings and remove what's no longer
referenced; keep any icon still used inside `menuItems`/`headerLeft`,
e.g. `Building2`, `RefreshCw`, `Shield`, `Copy`, `LayoutDashboard`,
etc.).

- [ ] **Step 7: Manual verification**

```bash
cd frontend
npm run dev
```

Log in as `empresa@teste.com` / `123456` at `/login`, land on
`/empresa`. Confirm:
- Sidebar renders with the new sober chrome; collapse toggle (desktop)
  shrinks it to an icon rail and back, and the state survives a page
  reload (check `localStorage.nj_sidebar_collapsed` in devtools).
- Clicking a flat item (e.g. Dashboard) navigates correctly and shows
  as active.
- Clicking "CERTIDÕES" expands to show "MINHAS CERTIDÕES"/"CATEGORIAS";
  clicking one of those navigates and marks the parent active.
- Notification bell opens the new dropdown, unread badge count matches,
  marking one/all as read works, clicking a notification navigates and
  closes the menu.
- Profile menu opens, "Meu Perfil" navigates to `/perfil`, "Sair" logs
  out.
- If this test user's company has more than one linked empresa, the
  switcher button appears and works (single-empresa users won't see
  it — that's correct, matches `empresas.length > 1` in the original).
- Resize below the `lg` breakpoint (or use devtools device mode):
  hamburger opens the mobile drawer, overlay click closes it, desktop
  collapse state does not affect mobile.
- Page content (e.g. the dashboard) renders with unchanged font-size/
  spacing/card borders — compare against `main` before this branch if
  unsure.
- `console --errors` clean.

- [ ] **Step 8: Commit**

```bash
git add frontend/src/Empresa/components/EmpresaLayout.tsx
git commit -m "$(cat <<'EOF'
refactor: wire EmpresaLayout to AppShell

Replaces the hand-rolled sidebar/header JSX with AppShell, adopting
useSaasConfig for the logo/telefone fetch. All permission filtering,
notification logic, and the empresa switcher are unchanged — only the
chrome rendering moved.
EOF
)"
```

---

### Task 6: Wire `AdminLayout` to `AppShell`

**Files:**
- Modify: `frontend/src/Admin/components/AdminLayout.tsx`

**Interfaces:**
- Consumes: `AppShell`/`AppShellNavItem` (Task 4), `useSaasConfig` (Task 1).

Same shape of change as Task 5, adapted for `AdminLayout`'s simpler,
flat, `activeTab`-driven menu (no nested children, no empresa switcher,
no `react-router` — `setActiveTab` IS the navigation).

- [ ] **Step 1: Remove now-superseded state and effects**

Delete:
```tsx
const [isSidebarOpen, setIsSidebarOpen] = useState(false);
```
```tsx
const [showNotificacoes, setShowNotificacoes] = useState(false);
const [loadingNotificacoes, setLoadingNotificacoes] = useState(false);
const [showPerfilMenu, setShowPerfilMenu] = useState(false);
const [logoUrl, setLogoUrl] = useState("");
const notifRef = useRef<HTMLDivElement>(null);
const perfilRef = useRef<HTMLDivElement>(null);
```
(keep `loadingNotificacoes` only if step 3 below still needs it — it
does not, since `NotificationsMenu` has no loading-state prop in this
plan; drop it. If you find call sites still reference it after removal,
stop and report rather than inventing a loading prop not in `AppShell`'s
contract.)

```tsx
// Carregar configurações SaaS (logo)
const carregarConfiguracoes = async () => {
    try {
        const response = await fetch(`${API_URL}/configuracoes-saas`);
        if (response.ok) {
            const data = await response.json();
            if (data.logo_url) {
                setLogoUrl(data.logo_url);
            }
        }
    } catch (error) {
        console.error('Erro ao carregar configurações:', error);
    }
};

useEffect(() => {
    carregarConfiguracoes();
}, []);
```

and both click-outside effects:
```tsx
// Fechar dropdown ao clicar fora
useEffect(() => {
    const handleClickOutside = (event: MouseEvent) => {
        if (notifRef.current && !notifRef.current.contains(event.target as Node)) {
            setShowNotificacoes(false);
        }
    };
    document.addEventListener('mousedown', handleClickOutside);
    return () => document.removeEventListener('mousedown', handleClickOutside);
}, []);

// Fechar dropdown perfil ao clicar fora
useEffect(() => {
    const handleClickOutside = (event: MouseEvent) => {
        if (perfilRef.current && !perfilRef.current.contains(event.target as Node)) {
            setShowPerfilMenu(false);
        }
    };
    document.addEventListener('mousedown', handleClickOutside);
    return () => document.removeEventListener('mousedown', handleClickOutside);
}, []);
```

- [ ] **Step 2: Add the `useSaasConfig` import and call**

```tsx
import { useSaasConfig } from '../../hooks/useSaasConfig';
import AppShell, { type AppShellNavItem } from '../../components/shell/AppShell';
```

```tsx
const { logoUrl } = useSaasConfig();
```

(`AdminLayout` only ever used `logoUrl` from this fetch — it never
read `telefone`/`nomeSistema` — so only destructure what's used.)

- [ ] **Step 3: Simplify notification loading + build the nav mapping**

`carregarNotificacoes` currently takes a `showLoading` param that
toggled the now-deleted `loadingNotificacoes` state. Simplify it to:

```tsx
const carregarNotificacoes = async () => {
    try {
        const response = await fetch(`${API_URL}/admin/notificacoes`, {
            headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
        });
        if (response.ok) {
            const data = await response.json();
            setNotificacoes(data.data || data || []);
        }
    } catch (error) {
        console.error('Erro ao carregar notificações:', error);
    }
};
```

(This drops the `showLoading`/`setLoadingNotificacoes` bookkeeping —
`NotificationsMenu` has no loading-spinner state in its contract, and
the 30-second poll interval already keeps data fresh without a manual
per-open reload; if you want to preserve "refetch on open" behavior,
that's fine to keep by calling `carregarNotificacoes()` from
`AppShell`'s notification-menu open event — but `AppShell`'s
`NotificationsMenu` doesn't expose an `onOpenChange` hook in this
plan, so don't add one speculatively; the 30s poll is sufficient.)

Add the nav mapping, replacing `handleMenuClick`:

```tsx
const appShellNavItems: AppShellNavItem[] = menuItems.map((item) => ({
    id: item.id,
    label: item.label,
    icon: item.icon,
    active: activeTab === item.id,
}));

const handleNavigate = ({ id }: { id: string; href?: string }) => {
    setActiveTab(id);
};
```

(No `href`/`children` — `AdminLayout`'s menu is flat and
state-driven, not route-driven; `AppShellNavItem.href`/`children` are
both optional, so simply omitting them is valid.)

- [ ] **Step 4: Replace the return JSX**

Replace the entire `return (...)` block with:

```tsx
return (
    <AppShell
        logoUrl={logoUrl}
        navItems={appShellNavItems}
        onNavigate={handleNavigate}
        onLogout={logout}
        userName={user?.name || ''}
        roleLabel="Administrador"
        onProfileClick={() => setActiveTab('perfil')}
        notifications={notificacoes}
        unreadCount={naoLidas}
        onMarkRead={marcarComoLida}
        onMarkAllRead={marcarTodasComoLidas}
        onNotificationClick={(n) => {
            if (!n.lida) marcarComoLida(n.id);
            setActiveTab('tickets');
        }}
        onViewAllNotifications={() => setActiveTab('tickets')}
        contentClassName="admin-panel"
    >
        {children}
    </AppShell>
);
```

`onNotificationClick` inlines the original inline handler from the old
notification dropdown JSX (`setActiveTab('tickets')` on click) rather
than a named helper, since it's a one-liner and `AdminLayout` has no
`getNotificacaoRoute`-equivalent (the original always routed
notification clicks to the tickets tab, unconditionally — verified
against the source, not assumed). `AdminLayout` has no company
switcher, so `headerLeft` is simply omitted (the prop is optional).

- [ ] **Step 5: Verify the build**

```bash
cd frontend
npm run build
```

Expected: exits 0. Same unused-import cleanup note as Task 5 Step 6 —
check for now-unused `lucide-react` imports (e.g. `Menu`, `X`,
`ChevronDown`, `Check`) and remove them; keep any still referenced by
`menuItems`/`allMenuItems`.

- [ ] **Step 6: Manual verification (both apps)**

```bash
cd frontend
npm run dev
```

Log in as `admin@sistema.com` / `123456`, land on `/admin`. Confirm:
- Sidebar renders in the new chrome, all flat menu items work
  (clicking sets the active tab and highlights it).
- Collapse toggle works and persists across reload — and since
  `localStorage.nj_sidebar_collapsed` is shared with `/empresa`
  (same key, by design — one user preference, not per-app), confirm
  toggling it on `/admin` and then loading `/empresa` in the same
  browser reflects the same collapsed/expanded state. This is expected
  and correct, not a bug.
- Notification bell and profile menu work; clicking a notification
  jumps to the Tickets tab.
- If logged in as a `subtipo === 'advogado'` user, the reduced 3-item
  menu (Timesheet/Relatório/Tickets) still shows instead of the full
  admin menu — check this by reading `AdminLayout.tsx`'s existing
  `menuItems` conditional (unchanged by this task) rather than
  necessarily creating such a test user, unless one is already seeded.
- Re-verify `/empresa` still works end to end (repeat Task 5 Step 7's
  checklist briefly) now that both layouts share `AppShell` — this is
  the first point where a regression in one could show up via the
  shared component.
- Page content on both apps renders with unchanged spacing/font-size
  (the `.admin-panel`/`.empresa-panel` classes are still doing their
  job via `contentClassName`).
- `console --errors` clean on both `/admin` and `/empresa`.

- [ ] **Step 7: Commit**

```bash
git add frontend/src/Admin/components/AdminLayout.tsx
git commit -m "$(cat <<'EOF'
refactor: wire AdminLayout to AppShell

Replaces the hand-rolled sidebar/header JSX with AppShell, adopting
useSaasConfig for the logo fetch. activeTab-based navigation and the
advogado-subtype menu filter are unchanged — only chrome rendering
moved. Both EmpresaLayout and AdminLayout now share one sidebar/header
implementation.
EOF
)"
```

## Self-review notes

- **Spec coverage:** shared `AppShell` (Task 4), desktop collapse
  (Task 4), shadcn `DropdownMenu`-based notification/profile menus
  (Task 3), nested-item support (handled by using `SidebarNavGroup`
  as-is + new `SidebarNavLink` for flat items — see the plan-level
  correction), `useSaasConfig` (Task 1), both wrappers rewired (Tasks
  5-6), content area left untouched (enforced via `contentClassName`,
  called out as a Global Constraint) — every spec goal has a task.
- **Type consistency:** `AppShellNavItem`/`AppShellNavChild` (Task 4)
  are consumed with matching field names in both Task 5's and Task 6's
  mapping code (`id`/`label`/`icon`/`href`/`active`/`children`).
  `AppShellNotification` (Task 3) matches the existing `Notificacao`
  interface's fields (`id`/`titulo`/`mensagem`/`lida`/`created_at`) in
  both layouts, verified against the current source. `onNavigate`'s
  `{id, href?}` contract is used consistently: Empresa reads `href`
  and calls `navigate()`, Admin reads `id` and calls `setActiveTab()`
  — each ignores the field it doesn't need, as designed.
- **New finding beyond the spec, disclosed at the top of this plan:**
  `sidebar-nav-group.tsx` needed no modification; a new `SidebarNavLink`
  was the missing piece instead. Also found and addressed during
  planning: the legacy `.empresa-panel`/`.admin-panel` content-styling
  dependency, which the spec didn't call out — `contentClassName`
  exists specifically to prevent this phase from silently regressing
  every page's content styling, which would have violated the phase's
  own non-goal.
