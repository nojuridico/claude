// A compact month calendar — restyled after the "Agenda Jurídica" card in
// the Central Jurídica dashboard reference (filled circle for today, small
// bottom dot per marker severity, a legend explaining the dot colors). Pure
// Date math, no date-library dependency; built for this project rather than
// adapted from a component, since the reference itself hand-rolled this
// exact grid.

"use client"

import * as React from "react"
import { useState } from "react"
import { ChevronLeft, ChevronRight } from "lucide-react"

import { cn } from "@/lib/utils"

const WEEKDAY_LABELS = ["DOM", "SEG", "TER", "QUA", "QUI", "SEX", "SÁB"]
const MONTH_LABELS = [
  "Janeiro", "Fevereiro", "Março", "Abril", "Maio", "Junho",
  "Julho", "Agosto", "Setembro", "Outubro", "Novembro", "Dezembro",
]

export type CalendarMarkerTone = "overdue" | "today" | "week" | "later"

const DOT_CLASSNAME: Record<CalendarMarkerTone, string> = {
  overdue: "bg-red-500",
  today: "bg-primary",
  week: "bg-amber-400",
  later: "bg-muted-foreground/50",
}

const LEGEND: { tone: CalendarMarkerTone; label: string }[] = [
  { tone: "overdue", label: "Vencidas" },
  { tone: "today", label: "Vencem hoje" },
  { tone: "week", label: "Esta semana" },
  { tone: "later", label: "Mais tarde" },
]

export interface CalendarMarker {
  date: Date
  tone: CalendarMarkerTone
}

function toDateKey(date: Date): string {
  return `${date.getFullYear()}-${date.getMonth()}-${date.getDate()}`
}

function isSameDay(a: Date, b: Date): boolean {
  return a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate()
}

export interface MiniMonthCalendarProps {
  markers?: CalendarMarker[]
  className?: string
}

export function MiniMonthCalendar({ markers = [], className }: MiniMonthCalendarProps) {
  const today = new Date()
  const [cursor, setCursor] = useState(new Date(today.getFullYear(), today.getMonth(), 1))

  const markersByDay = React.useMemo(() => {
    const map = new Map<string, CalendarMarkerTone>()
    const priority: Record<CalendarMarkerTone, number> = { overdue: 3, today: 2, week: 1, later: 0 }
    for (const m of markers) {
      const key = toDateKey(m.date)
      const existing = map.get(key)
      if (!existing || priority[m.tone] > priority[existing]) map.set(key, m.tone)
    }
    return map
  }, [markers])

  const activeTones = React.useMemo(() => new Set(markersByDay.values()), [markersByDay])

  const year = cursor.getFullYear()
  const month = cursor.getMonth()
  const firstOfMonth = new Date(year, month, 1)
  const startWeekday = firstOfMonth.getDay()
  const daysInMonth = new Date(year, month + 1, 0).getDate()

  const cells: (Date | null)[] = [
    ...Array.from({ length: startWeekday }, () => null),
    ...Array.from({ length: daysInMonth }, (_, i) => new Date(year, month, i + 1)),
  ]

  return (
    <div className={cn("rounded-lg border border-border bg-card p-4", className)}>
      <div className="mb-3 flex items-center justify-between">
        <span className="text-sm font-semibold capitalize">
          {MONTH_LABELS[month]} {year}
        </span>
        <div className="flex items-center gap-1">
          <button
            type="button"
            onClick={() => setCursor(new Date(year, month - 1, 1))}
            className="rounded-md p-1 text-muted-foreground transition-colors hover:bg-accent hover:text-foreground"
            aria-label="Mês anterior"
          >
            <ChevronLeft size={16} />
          </button>
          <button
            type="button"
            onClick={() => setCursor(new Date(year, month + 1, 1))}
            className="rounded-md p-1 text-muted-foreground transition-colors hover:bg-accent hover:text-foreground"
            aria-label="Próximo mês"
          >
            <ChevronRight size={16} />
          </button>
        </div>
      </div>

      <div className="grid grid-cols-7 gap-y-1 text-center">
        {WEEKDAY_LABELS.map((label) => (
          <span key={label} className="text-[10px] font-medium text-muted-foreground">
            {label}
          </span>
        ))}
        {cells.map((date, i) => {
          if (!date) return <span key={i} />
          const isToday = isSameDay(date, today)
          const tone = markersByDay.get(toDateKey(date))
          return (
            <div key={i} className="flex flex-col items-center gap-0.5 py-0.5">
              <span
                className={cn(
                  "flex size-7 items-center justify-center rounded-full text-xs",
                  isToday ? "bg-primary font-semibold text-primary-foreground" : "text-foreground"
                )}
              >
                {date.getDate()}
              </span>
              <span className={cn("size-1 rounded-full", tone ? DOT_CLASSNAME[tone] : "bg-transparent")} />
            </div>
          )
        })}
      </div>

      {activeTones.size > 0 && (
        <div className="mt-4 flex flex-wrap gap-x-3 gap-y-1 border-t border-border pt-3 text-[9px] text-muted-foreground">
          {LEGEND.filter((l) => activeTones.has(l.tone)).map((l) => (
            <span key={l.tone} className="flex items-center gap-1">
              <i className={cn("inline-block size-1.5 rounded-full", DOT_CLASSNAME[l.tone])} />
              {l.label}
            </span>
          ))}
        </div>
      )}
    </div>
  )
}

export default MiniMonthCalendar
