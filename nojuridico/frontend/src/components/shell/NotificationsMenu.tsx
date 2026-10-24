"use client"

import * as React from "react"
import { Bell, Check } from "lucide-react"

import { cn } from "@/lib/utils"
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
  const [open, setOpen] = React.useState(false)

  return (
    <DropdownMenu open={open} onOpenChange={setOpen}>
      <DropdownMenuTrigger asChild>
        <button className="relative rounded-md p-2 text-foreground hover:bg-muted" aria-label="Notificações">
          <Bell size={18} />
          {unreadCount > 0 && (
            <span className="absolute right-1 top-1 flex h-[15px] min-w-[15px] items-center justify-center rounded-full bg-primary px-1 text-[9px] font-bold text-white">
              {unreadCount > 9 ? "9+" : unreadCount}
            </span>
          )}
        </button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className={cn("ds", "w-80 p-0")}>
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
                  setOpen(false)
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
          onClick={() => {
            onViewAll()
            setOpen(false)
          }}
          className="w-full border-t border-border px-4 py-3 text-[12px] font-bold tracking-wider text-primary uppercase hover:bg-accent"
        >
          Ver todas as notificações
        </button>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

export default NotificationsMenu
