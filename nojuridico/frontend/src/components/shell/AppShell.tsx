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
import { Separator } from "@/components/ui/separator"
import { SidebarNavGroup, type SidebarNavItem } from "@/components/ui/sidebar-nav-group"
import { SidebarNavLink } from "@/components/ui/sidebar-nav-link"
import { NotificationsMenu, type AppShellNotification } from "@/components/shell/NotificationsMenu"
import { ProfileMenu } from "@/components/shell/ProfileMenu"
import { ThemeToggle } from "@/components/shell/ThemeToggle"

const COLLAPSE_STORAGE_KEY = "nj_sidebar_collapsed"

export interface AppShellNavChild {
  id: string
  label: string
  icon?: LucideIcon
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
  onLogoClick?: () => void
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
  onLogoClick,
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
    // Collapsed by default — only an explicit "false" (the user expanded it
    // before) opens it back up on load.
    if (typeof window === "undefined") return true
    return window.localStorage.getItem(COLLAPSE_STORAGE_KEY) !== "false"
  })
  const [isDesktop, setIsDesktop] = useState(() => {
    if (typeof window === "undefined") return true
    return window.matchMedia("(min-width: 1024px)").matches
  })

  useEffect(() => {
    window.localStorage.setItem(COLLAPSE_STORAGE_KEY, String(isCollapsed))
  }, [isCollapsed])

  useEffect(() => {
    const mql = window.matchMedia("(min-width: 1024px)")
    const handleChange = (event: MediaQueryListEvent) => setIsDesktop(event.matches)
    mql.addEventListener("change", handleChange)
    return () => mql.removeEventListener("change", handleChange)
  }, [])

  const railed = isCollapsed && isDesktop

  const handleNavigate = (target: { id: string; href?: string }) => {
    onNavigate(target)
    setIsMobileOpen(false)
  }

  // Sub-items aren't reachable while the rail is collapsed — expand it first.
  const handleCollapsedParentClick = () => setIsCollapsed(false)

  return (
    <TooltipProvider delayDuration={200}>
      {/* `print:h-auto print:overflow-visible` nas três camadas abaixo:
          `h-screen`/`overflow-hidden`/`overflow-y-auto` existem para o layout
          de tela (rolagem interna com menu/cabeçalho fixos), mas na
          impressão eles recortariam qualquer conteúdo mais alto que uma
          página — o organograma societário, por exemplo. */}
      <div className="ds flex h-screen overflow-hidden bg-background text-foreground print:h-auto print:overflow-visible">
        {isMobileOpen && (
          <div
            className="fixed inset-0 z-40 bg-black/50 lg:hidden"
            onClick={() => setIsMobileOpen(false)}
          />
        )}

        {/*
          The sidebar carries its own fixed dark palette, independent of the
          rest of the page (the same pattern Vercel/Linear/Notion use — chrome
          stays dark, content stays light). Adding `dark` here is enough: every
          token-backed class already used below (bg-background, text-foreground,
          hover:bg-accent, border-border, text-primary, ...) resolves through
          the `.dark` block already defined in globals.css, no new colors to
          hand-pick or maintain.
        */}
        <aside
          className={cn(
            "dark fixed top-0 z-50 flex h-screen w-64 select-none flex-col border-r border-border bg-background transition-transform duration-200 ease-in-out lg:sticky lg:transition-[width]",
            "no-print",
            isCollapsed ? "lg:w-16" : "lg:w-64",
            isMobileOpen ? "translate-x-0" : "-translate-x-full lg:translate-x-0"
          )}
        >
          <div className="flex items-center justify-between px-4 pt-6 pb-3">
            <div className={cn("flex min-w-0 items-center", isCollapsed && "lg:hidden")}>
              {onLogoClick ? (
                <button
                  onClick={onLogoClick}
                  className="flex items-center transition-transform hover:opacity-90 active:scale-95"
                  aria-label="Ir para o início"
                >
                  {logoUrl ? (
                    // Logos are uploaded by each customer for a light background — this
                    // sidebar is always dark, so force every logo to render as flat white
                    // regardless of its original colors (brightness-0 crushes it to black,
                    // invert flips that to white).
                    <img src={logoUrl} alt="Logo" className="h-8 w-auto object-contain brightness-0 invert" />
                  ) : (
                    <div className="h-8 w-32" />
                  )}
                </button>
              ) : logoUrl ? (
                <img src={logoUrl} alt="Logo" className="h-8 w-auto object-contain brightness-0 invert" />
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
              className="hidden rounded-lg p-2 text-muted-foreground transition-colors hover:bg-accent hover:text-foreground lg:block"
              aria-label={isCollapsed ? "Expandir menu" : "Recolher menu"}
            >
              {isCollapsed ? <PanelLeftOpen size={18} strokeWidth={1.75} /> : <PanelLeftClose size={18} strokeWidth={1.75} />}
            </button>
          </div>

          <nav className={cn("ds-scrollbar-minimal flex-1 space-y-1.5 overflow-y-auto pb-2", railed ? "px-2" : "px-3")}>
            {navItems.map((item) => {
              const Icon = item.icon
              const hasChildren = !!item.children && item.children.length > 0
              const sectionActive = item.active || !!item.children?.some((c) => c.active)

              if (railed) {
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
                          "flex w-full items-center justify-center rounded-lg py-2.5 text-muted-foreground transition-colors hover:bg-accent hover:text-foreground",
                          sectionActive && "bg-accent text-primary"
                        )}
                      >
                        <Icon size={18} strokeWidth={1.75} />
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
                    active={sectionActive}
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

          <div className="border-t border-border p-3">
            <button
              onClick={onLogout}
              className={cn(
                "flex w-full items-center gap-3 rounded-lg px-3 py-2.5 text-[13px] font-medium text-muted-foreground transition-colors hover:bg-accent hover:text-foreground",
                railed && "justify-center px-0"
              )}
            >
              <LogOut size={18} strokeWidth={1.75} className="shrink-0" />
              <span className={cn("truncate", isCollapsed && "lg:hidden")}>Encerrar sessão</span>
            </button>
          </div>
        </aside>

        <div className="flex min-w-0 flex-1 flex-col overflow-hidden print:overflow-visible">
          <header className="no-print sticky top-0 z-30 flex h-16 items-center justify-between border-b border-border bg-card px-4 sm:px-7">
            <div className="flex items-center gap-3">
              <button
                onClick={() => setIsMobileOpen(true)}
                className="p-2 text-muted-foreground hover:text-foreground lg:hidden"
                aria-label="Abrir menu"
              >
                <Menu size={20} />
              </button>
              <div className="hidden min-w-0 items-center gap-3 lg:flex">{headerLeft}</div>
            </div>

            <div className="flex flex-1 items-center justify-center lg:hidden">
              {logoUrl ? (
                <img src={logoUrl} alt="Logo" className="h-6 object-contain" />
              ) : (
                <div className="h-6 w-24" />
              )}
            </div>

            <div className="flex items-center gap-3 sm:gap-5">
              <ThemeToggle />
              <Separator orientation="vertical" className="hidden h-7! sm:block" />
              <NotificationsMenu
                notifications={notifications}
                unreadCount={unreadCount}
                onMarkRead={onMarkRead}
                onMarkAllRead={onMarkAllRead}
                onItemClick={onNotificationClick}
                onViewAll={onViewAllNotifications}
              />
              <Separator orientation="vertical" className="hidden h-7! sm:block" />
              <ProfileMenu
                userName={userName}
                roleLabel={roleLabel}
                onProfileClick={onProfileClick}
                onLogout={onLogout}
              />
            </div>
          </header>

          {/* pb-24 on mobile/tablet keeps content from disappearing under the fixed
              help/AI floating buttons (bottom-6 right-6) when scrolled to the end. */}
          <section className={cn("flex-1 overflow-y-auto p-4 pb-24 lg:p-10 print:overflow-visible print:p-0", contentClassName)}>
            {children}
          </section>
        </div>
      </div>
    </TooltipProvider>
  )
}

export default AppShell
