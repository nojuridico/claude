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
        "group relative flex w-full items-center gap-3 rounded-lg px-3 py-2.5 text-[13px] font-medium text-muted-foreground transition-colors hover:bg-accent hover:text-foreground",
        active && "bg-accent text-foreground",
        className
      )}
    >
      {active && (
        <span
          className="absolute left-0 top-1/2 h-4 w-0.5 -translate-y-1/2 rounded-full bg-primary"
          aria-hidden="true"
        />
      )}
      {Icon && (
        <Icon
          className={cn(
            "size-[18px] shrink-0 transition-colors",
            active ? "text-primary" : "text-muted-foreground group-hover:text-foreground"
          )}
          strokeWidth={1.75}
          aria-hidden="true"
        />
      )}
      <span className="truncate">{label}</span>
    </a>
  )
}

export default SidebarNavLink
