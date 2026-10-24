// Adapted from 21st.dev "Sidebar Nav Group" (id 24865, by felipemenezes098).
// The original demo was a fully static, prop-less component that hardcoded two
// example groups inline and imported a bespoke `Collapsible` wrapper from
// `@/components/ui/collapsible-05-utils/collapsible` (a non-standard variant that
// exposed a custom `data-panel-open` attribute for the chevron rotation).
//
// Adaptation:
// - Rebuilt as a reusable, data-driven component: `label`/`icon`/`items`/`defaultOpen`
//   are now props instead of a hardcoded array, since Task 6 needs to wire real data in.
// - Swapped the bespoke Collapsible wrapper for this project's existing convention of
//   importing Radix primitives from the unified `radix-ui` package (see separator.tsx,
//   tooltip.tsx, dialog.tsx), i.e. `Collapsible as CollapsiblePrimitive`. This uses the
//   standard Radix `data-state="open"|"closed"` attribute instead of `data-panel-open`,
//   so the chevron rotation selector is `group-data-[state=open]/nav:rotate-90`.
// - Replaced every hardcoded/implicit color with token-backed classes: `hover:bg-accent`,
//   `hover:text-accent-foreground`, `text-muted-foreground`, `border-border`, and
//   `text-primary` for the active sub-item indicator.
//
// Exports:
//   <SidebarNavGroup
//     label="Platform"
//     icon={LayoutDashboardIcon}       // optional, any lucide-react icon component
//     items={[
//       { label: "Overview", href: "/overview", active: true },
//       { label: "Projects", onClick: () => {...} },
//     ]}
//     defaultOpen                       // optional, default false
//     active                            // optional, highlights the group's own trigger row
//     className                         // optional, merged onto the root
//   />
//
// Renders a single collapsible group (header trigger + chevron + sub-item list). To
// build a full sidebar, render multiple `<SidebarNavGroup>` inside your own `<nav>`.

"use client"

import * as React from "react"
import { Collapsible as CollapsiblePrimitive } from "radix-ui"
import { ChevronRightIcon, type LucideIcon } from "lucide-react"

import { cn } from "@/lib/utils"

export interface SidebarNavItem {
  /** Visible text for the sub-item link. */
  label: string
  /** Link target. Defaults to "#" when omitted. */
  href?: string
  /** Optional click handler, e.g. for client-side routing. */
  onClick?: (event: React.MouseEvent<HTMLAnchorElement>) => void
  /** Marks this sub-item as the current page (styled with the primary token). */
  active?: boolean
}

export interface SidebarNavGroupProps {
  /** Group heading shown in the trigger row. */
  label: string
  /** Optional leading icon for the trigger row. */
  icon?: LucideIcon
  /** Sub-items rendered inside the collapsible panel. */
  items: SidebarNavItem[]
  /** Whether the group starts expanded. Defaults to false. */
  defaultOpen?: boolean
  /** Marks the group's own trigger row as the active "section" (independent of any individual sub-item's active state). */
  active?: boolean
  className?: string
}

export function SidebarNavGroup({
  label,
  icon: Icon,
  items,
  defaultOpen = false,
  active,
  className,
}: SidebarNavGroupProps) {
  return (
    <CollapsiblePrimitive.Root
      defaultOpen={defaultOpen}
      className={cn("w-full", className)}
    >
      <CollapsiblePrimitive.Trigger
        className={cn(
          "group/nav relative flex w-full items-center gap-3 rounded-lg px-3 py-2.5 text-[13px] font-medium text-muted-foreground transition-colors hover:bg-accent hover:text-foreground",
          active && "bg-accent text-foreground"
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
              active ? "text-primary" : "text-muted-foreground group-hover/nav:text-foreground"
            )}
            strokeWidth={1.75}
            aria-hidden="true"
          />
        )}
        <span className="truncate">{label}</span>
        <ChevronRightIcon
          className="ml-auto size-3.5 shrink-0 text-muted-foreground/70 transition-transform group-data-[state=open]/nav:rotate-90"
          aria-hidden="true"
        />
      </CollapsiblePrimitive.Trigger>
      <CollapsiblePrimitive.Content>
        <ul className="mt-0.5 ml-[26px] space-y-0.5 border-l border-border py-0.5 pl-4">
          {items.map((item) => (
            <li key={item.label}>
              <a
                href={item.href ?? "#"}
                onClick={item.onClick}
                aria-current={item.active ? "page" : undefined}
                className={cn(
                  "block truncate rounded-md px-2.5 py-2 text-[13px] text-muted-foreground transition-colors hover:bg-accent hover:text-foreground",
                  item.active && "bg-accent font-medium text-primary"
                )}
              >
                {item.label}
              </a>
            </li>
          ))}
        </ul>
      </CollapsiblePrimitive.Content>
    </CollapsiblePrimitive.Root>
  )
}

export default SidebarNavGroup
