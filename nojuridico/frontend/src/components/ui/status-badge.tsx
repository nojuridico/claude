// Adapted from 21st.dev "Status Badge" (id 521, by serafimcloud; "inspired by Tremor").
//
// Adaptation:
// - Import paths made real: `cn` from `@/lib/utils` (unchanged, already correct in source).
// - The original icon prop type came from `@remixicon/react` (`IconType`), a package not
//   installed in this project. Swapped to `LucideIcon` from `lucide-react`, which is
//   already a project dependency and this project's icon convention — no new registry
//   dependency needed.
// - The original only supported `status: "success" | "error" | "default"` and left the
//   pill background at `bg-background` regardless of status (only the left icon changed
//   color, hardcoded as `text-emerald-600 dark:text-emerald-500` / `text-red-600
//   dark:text-red-500`). Replaced with a full semantic status palette so the whole pill
//   communicates status via a token-backed fill:
//     success     -> bg-success / text-success-foreground
//     warning     -> bg-warning / text-warning-foreground
//     destructive -> bg-destructive / text-destructive-foreground
//     info        -> bg-info / text-info-foreground
//     default     -> bg-muted / text-muted-foreground (neutral, bordered)
// - `rightLabel`/`rightIcon` made optional (the source required both left and right
//   segments); a single-segment badge is a common case Task 6 may need.
//
// Exports:
//   <StatusBadge
//     status="success"                 // "success" | "warning" | "destructive" | "info" | "default", defaults to "default"
//     leftLabel="Protection"
//     leftIcon={ShieldCheckIcon}       // optional, any lucide-react icon component
//     rightLabel="SSO login"           // optional
//     rightIcon={ShieldAlertIcon}      // optional
//     className                        // optional, merged onto the root
//   />

import * as React from "react"
import { cva, type VariantProps } from "class-variance-authority"
import type { LucideIcon } from "lucide-react"

import { cn } from "@/lib/utils"

const statusBadgeVariants = cva(
  "inline-flex items-center gap-2.5 rounded-full border px-2.5 py-1.5 text-xs font-medium",
  {
    variants: {
      status: {
        success: "border-transparent bg-success text-success-foreground",
        warning: "border-transparent bg-warning text-warning-foreground",
        destructive: "border-transparent bg-destructive text-destructive-foreground",
        info: "border-transparent bg-info text-info-foreground",
        default: "border-border bg-muted text-muted-foreground",
      },
    },
    defaultVariants: {
      status: "default",
    },
  }
)

export interface StatusBadgeProps
  extends Omit<React.HTMLAttributes<HTMLSpanElement>, "children">,
    VariantProps<typeof statusBadgeVariants> {
  leftIcon?: LucideIcon
  rightIcon?: LucideIcon
  leftLabel: string
  rightLabel?: string
}

export function StatusBadge({
  className,
  status,
  leftIcon: LeftIcon,
  rightIcon: RightIcon,
  leftLabel,
  rightLabel,
  ...props
}: StatusBadgeProps) {
  return (
    <span className={cn(statusBadgeVariants({ status }), className)} {...props}>
      <span className="inline-flex items-center gap-1.5">
        {LeftIcon && (
          <LeftIcon className="-ml-0.5 size-3.5 shrink-0" aria-hidden="true" />
        )}
        {leftLabel}
      </span>
      {rightLabel && (
        <>
          <span className="h-3.5 w-px shrink-0 bg-current opacity-30" />
          <span className="inline-flex items-center gap-1.5 opacity-80">
            {RightIcon && (
              <RightIcon className="-ml-0.5 size-3.5 shrink-0" aria-hidden="true" />
            )}
            {rightLabel}
          </span>
        </>
      )}
    </span>
  )
}

export default StatusBadge
