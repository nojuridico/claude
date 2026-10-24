// A donut built from a single CSS conic-gradient (no charting library) —
// the exact technique used by the "Central Jurídica" dashboard reference.
// The gradient stops are computed from `segments` here rather than
// hand-authored per usage, so callers just pass real counts.

import { cn } from "@/lib/utils"

export interface DonutSegment {
  label: string
  value: number
  /** Any valid CSS color (hex, a Tailwind color via arbitrary value, or a `var(--token)`). */
  color: string
}

export function DonutChart({
  segments,
  centerLabel,
  centerCaption = "documentos",
  className,
}: {
  segments: DonutSegment[]
  centerLabel: string
  centerCaption?: string
  className?: string
}) {
  const total = segments.reduce((sum, s) => sum + s.value, 0)

  let acc = 0
  const stops = segments
    .filter((s) => s.value > 0)
    .map((s) => {
      const start = (acc / total) * 100
      acc += s.value
      const end = (acc / total) * 100
      return `${s.color} ${start}% ${end}%`
    })
    .join(", ")

  return (
    <div className={cn("flex min-w-0 items-center gap-4", className)}>
      <div className="relative size-28 shrink-0">
        <div
          className="size-full rounded-full"
          style={{ background: total > 0 ? `conic-gradient(${stops})` : "var(--muted)" }}
        />
        <div className="absolute inset-3 flex flex-col items-center justify-center rounded-full bg-card">
          <span className="text-xl font-semibold tracking-tight">{centerLabel}</span>
          <span className="text-[10px] text-muted-foreground">{centerCaption}</span>
        </div>
      </div>
      <div className="flex min-w-0 flex-1 flex-col gap-2 text-[10px] text-muted-foreground">
        {segments.map((s) => (
          <div className="flex items-center gap-2" key={s.label}>
            <i className="size-2 shrink-0 rounded-full" style={{ background: s.color }} />
            <span className="min-w-0 flex-1 truncate">{s.label}</span>
            <span className="font-medium text-foreground">
              {s.value} ({total > 0 ? Math.round((s.value / total) * 100) : 0}%)
            </span>
          </div>
        ))}
      </div>
    </div>
  )
}

export default DonutChart
