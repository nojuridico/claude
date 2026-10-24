// Adapted from 21st.dev "KPI Card" (id 6537, by nayan_radadiya6).
//
// Adaptation:
// - Import paths made real: `cn` from `@/lib/utils` (the source already used this alias
//   verbatim — this project resolves it via the same tsconfig/vite `@` path).
// - The original `tone` prop tinted the whole card background per-variant with hardcoded
//   Tailwind palette classes (`bg-blue-100/70 dark:bg-blue-900/30`, `bg-emerald-100/70`,
//   `bg-amber-100/70`, `bg-rose-100/70`, plus a matching hardcoded value text color per
//   tone). Dropped entirely — this design system's card convention is a single neutral
//   `bg-card`/`text-card-foreground` surface (see card.tsx); per-tone background tinting
//   isn't part of that vocabulary.
// - Card padding fixed at `p-4` (docs/design-system-guide.md: "Card padding
//   (compact/KPI tile) — 16px — p-4"), replacing the original's size-driven padding map
//   (`p-3`/`p-4`/`p-6`).
// - `label` -> `text-muted-foreground` (was hardcoded `text-zinc-700 dark:text-zinc-300`).
// - `value` -> inherits `text-card-foreground` from the card root (was a tone-dependent
//   hardcoded text color).
// - `caption` -> `text-muted-foreground` (was hardcoded `text-zinc-500 dark:text-zinc-400`).
// - Delta/trend indicator recolored onto semantic tokens instead of a fixed emerald/rose
//   pair: `trend="up"` -> `text-success`, `trend="down"` -> `text-destructive`,
//   `trend="flat"` -> `text-muted-foreground`.
// - Removed the decorative corner "pulse" circles and the bottom baseline bar (hardcoded
//   `bg-black/5 dark:bg-white/5` overlays and a `bg-current/40` bar) — pure decoration
//   unrelated to the token system, dropped rather than adapted.
// - `size` narrowed to only control the value's type scale (`text-xl`/`text-2xl`/`text-3xl`,
//   matching design-system-guide.md's typography table exactly), since padding is now fixed
//   regardless of size.
// - Dropped `compact` (was only used to toggle a min-height alongside the now-removed
//   decorative elements).
//
// Exports:
//   <KpiCard
//     label="Sessions"
//     value={6132}
//     delta={150}                              // number -> rendered as "+150%"/"150%", or a
//                                               // pre-formatted string used as-is
//     trend="up"                               // "up" | "down" | "flat", defaults to "flat"
//     caption="vs Previous 30 Days"            // optional
//     icon={<PieChart className="size-4" />}   // optional, any ReactNode
//     size="md"                                // "sm" | "md" | "lg", defaults to "md"
//     className                                // optional, merged onto the root
//   />

import * as React from "react"
import { TrendingUp, TrendingDown, Minus } from "lucide-react"

import { cn } from "@/lib/utils"

export type KpiCardTrend = "up" | "down" | "flat"
export type KpiCardSize = "sm" | "md" | "lg"

export interface KpiCardProps {
  /** Small label/title above the metric. */
  label: string
  /** Main metric. Numbers are formatted via `toLocaleString`; strings are used as-is. */
  value: string | number
  /** Delta shown next to the trend icon. A number renders as "+N%"/"N%"; a string is used as-is. */
  delta?: number | string
  /** Which way the metric moved. Drives the delta's color and icon. Defaults to "flat". */
  trend?: KpiCardTrend
  /** Secondary text under the value, e.g. "vs Previous 30 Days". */
  caption?: string
  /** Optional leading icon/content shown top-right. */
  icon?: React.ReactNode
  /** Overrides the icon's wrapper classes (default: a neutral muted circle). Pass a solid-color square (e.g. "rounded-lg bg-destructive text-destructive-foreground p-2.5") for the colored-icon-tile treatment. */
  iconClassName?: string
  /** Overrides the value's text color (e.g. "text-destructive") — for signaling severity without a filled background tile. */
  valueClassName?: string
  /** Controls the value's type scale. Defaults to "md". */
  size?: KpiCardSize
  className?: string
}

const valueSizeClass: Record<KpiCardSize, string> = {
  sm: "text-xl",
  md: "text-2xl",
  lg: "text-3xl",
}

export function KpiCard({
  label,
  value,
  delta,
  trend = "flat",
  caption,
  icon,
  iconClassName,
  valueClassName,
  size = "md",
  className,
}: KpiCardProps) {
  const deltaValue =
    typeof delta === "number" ? `${delta > 0 ? "+" : ""}${delta}%` : delta

  const isUp = trend === "up"
  const isDown = trend === "down"
  const DeltaIcon = isUp ? TrendingUp : isDown ? TrendingDown : Minus

  return (
    <div
      className={cn(
        "rounded-lg border border-border bg-card p-4 text-card-foreground shadow-sm",
        className
      )}
    >
      <div className="flex items-start justify-between gap-3">
        <div className="space-y-1">
          <div className="text-sm font-medium text-muted-foreground">{label}</div>
          <div className={cn("font-semibold tracking-tight", valueSizeClass[size], valueClassName)}>
            {typeof value === "number" ? value.toLocaleString() : value}
          </div>
          {caption ? (
            <div className="text-xs text-muted-foreground">{caption}</div>
          ) : null}
        </div>

        <div className="flex items-center gap-2">
          {typeof deltaValue !== "undefined" && (
            <div
              className={cn(
                "flex items-center gap-1 text-sm font-medium",
                isUp && "text-success",
                isDown && "text-destructive",
                !isUp && !isDown && "text-muted-foreground"
              )}
            >
              <DeltaIcon className="size-4" aria-hidden="true" />
              {deltaValue}
            </div>
          )}
          {icon ? (
            <div className={cn("rounded-full bg-muted p-1 text-muted-foreground", iconClassName)}>
              {icon}
            </div>
          ) : null}
        </div>
      </div>
    </div>
  )
}

export default KpiCard
