// A KPI tile with a leading icon square, a large value, and a detail line —
// the metric-card pattern used throughout the "Central Jurídica" dashboard
// reference. Unlike `kpi-card.tsx` (icon top-right, no tone), this one leads
// with the icon and supports a soft-tinted tone for the icon square itself
// (border + light tint, e.g. "border-primary/30 bg-primary/5 text-primary"),
// matching the reference's literal-Tailwind-palette status colors.
//
// Not clickable on its own — wrap in a <button> (see DashboardPage) the same
// way KpiCard usages elsewhere in this app do, so the card stays a plain,
// unambiguous div and the caller controls the interactive semantics.

import * as React from "react"
import { ArrowRight } from "lucide-react"

import { cn } from "@/lib/utils"
import { Card, CardContent } from "@/components/ui/card"

export interface MetricCardProps {
  icon: React.ComponentType<{ className?: string }>
  label: string
  value: string | number
  detail: string
  /** Tint classes for the icon square, e.g. "border-primary/30 bg-primary/5 text-primary". Omit for the neutral bg-primary tile. */
  tone?: string
  /** Shows the trailing arrow — set when the caller wraps this card in a clickable element. */
  clickable?: boolean
  className?: string
}

export function MetricCard({ icon: Icon, label, value, detail, tone, clickable, className }: MetricCardProps) {
  return (
    <Card className={cn("min-w-0 border-border/70 shadow-none transition-shadow hover:shadow-sm", className)}>
      <CardContent className="flex items-center gap-4 p-4 sm:p-5">
        <div
          className={cn(
            "flex size-12 shrink-0 items-center justify-center rounded-xl",
            tone ? cn("border", tone) : "bg-primary text-primary-foreground"
          )}
        >
          <Icon className="size-5" />
        </div>
        <div className="min-w-0 flex-1 text-left">
          <p className="truncate text-[10px] font-semibold uppercase tracking-wider text-muted-foreground">{label}</p>
          <p className="mt-0.5 text-2xl font-semibold tracking-tight">{typeof value === "number" ? value.toLocaleString() : value}</p>
          {/* line-clamp (not truncate) so longer detail text wraps instead of getting
              cut off illegibly on the narrow 2-column mobile grid these cards sit in.
              min-h reserves the same 2-line space even for 1-line detail text, so
              cards in different grid rows (2-col mobile, 3-col tablet) stay the same
              height instead of each row sizing to its own tallest card. */}
          <p className="line-clamp-2 min-h-8 text-xs text-muted-foreground">{detail}</p>
        </div>
        {clickable && <ArrowRight className="size-4 shrink-0 text-muted-foreground" />}
      </CardContent>
    </Card>
  )
}

export default MetricCard
