import * as React from "react"
import { ArrowLeft } from "lucide-react"

import { cn } from "@/lib/utils"
import { Button } from "@/components/ui/button"

export interface PageHeaderProps {
  /** Small uppercase label above the title (e.g. a date, or a category like "Integração"). */
  eyebrow?: string
  title: string
  description?: string
  /** Renders a ghost back-arrow button before the title — for pages one level below a list (forms, sub-pages). */
  onBack?: () => void
  /** Right-aligned button group (e.g. "Novo", "Atualizar dados"). */
  actions?: React.ReactNode
  /**
   * 'page' (default) is for top-level list/dashboard pages (text-3xl).
   * 'section' is for a page nested one level under a list — forms, detail views (text-2xl).
   */
  level?: "page" | "section"
  className?: string
}

// The one header every migrated page should use — title + optional description,
// optional back arrow, optional right-aligned actions. Standardizes what used to
// be a different ad-hoc header (icon squares on some pages but not others,
// different wrapper padding/spacing) on every single page.
export function PageHeader({ eyebrow, title, description, onBack, actions, level = "page", className }: PageHeaderProps) {
  return (
    // `flex-wrap` (not a breakpoint-gated `sm:flex-row`) so a long title never
    // squeezes the action buttons — once the title needs the whole row to
    // wrap onto two lines, the actions flow to their own line below, on any
    // viewport width, not just on narrow screens.
    <div className={cn("flex flex-wrap items-start justify-between gap-x-4 gap-y-3", className)}>
      <div className="flex min-w-0 flex-1 items-start gap-3">
        {onBack && (
          <Button variant="ghost" size="icon" onClick={onBack} aria-label="Voltar" className="mt-0.5 shrink-0">
            <ArrowLeft className="size-4" />
          </Button>
        )}
        <div className="min-w-0">
          {eyebrow && <p className="mb-1 text-xs font-medium text-muted-foreground">{eyebrow}</p>}
          <h1 className={cn("break-words", level === "section" ? "text-2xl font-semibold tracking-tight" : "text-3xl font-semibold tracking-tight")}>
            {title}
          </h1>
          {description && <p className="mt-1 text-sm text-muted-foreground">{description}</p>}
        </div>
      </div>
      {actions && <div className="flex shrink-0 flex-wrap items-center gap-2">{actions}</div>}
    </div>
  )
}

export default PageHeader
