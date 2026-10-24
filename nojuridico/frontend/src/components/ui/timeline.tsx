import * as React from "react"

import { cn } from "@/lib/utils"

// A linha do tempo vertical da casa — o visual nasceu na aba "Visão geral" de
// `DetalhesNotificacaoExtrajudicialPage` (bolinha + fio ligando os itens) e foi
// extraído para cá quando o módulo Societário passou a precisar do mesmo
// desenho na aba "Atos e Versões" (V1..Vn).
//
// Mantida deliberadamente burra: recebe itens já formatados (a data chega como
// string pronta para exibir) e não sabe de domínio nenhum. Quem chama decide o
// que é título, o que é subtítulo e como formata a data.

export type TimelineStatus = "ok" | "pendente" | "atual"

export interface TimelineItem {
  titulo: string
  subtitulo?: string
  /** Já formatada para exibição (ex.: "10/03/2024"). */
  data: string
  status?: TimelineStatus
  descricao?: string
}

export interface TimelineProps {
  itens: TimelineItem[]
  /** Texto do estado vazio. */
  vazio?: string
  className?: string
}

// Cores do marcador por status. "atual" é o item vigente (preenchido);
// "pendente" fica cinza; "ok" é o padrão (contorno na cor primária).
const MARCADOR: Record<TimelineStatus, string> = {
  ok: "border-primary bg-background",
  pendente: "border-muted-foreground/40 bg-background",
  atual: "border-primary bg-primary",
}

export function Timeline({ itens, vazio = "Nada por aqui ainda.", className }: TimelineProps) {
  if (itens.length === 0) {
    return <p className={cn("py-8 text-center text-sm text-muted-foreground", className)}>{vazio}</p>
  }

  return (
    <div className={cn("space-y-0", className)}>
      {itens.map((item, idx) => (
        <div key={`${item.titulo}-${idx}`} className="relative flex gap-3 pb-5 last:pb-0">
          {idx < itens.length - 1 && <div className="absolute left-[5px] top-3 h-full w-px bg-border" />}
          <div
            className={cn(
              "z-10 mt-1.5 size-[11px] shrink-0 rounded-full border-2",
              MARCADOR[item.status ?? "ok"]
            )}
          />
          <div className="min-w-0 flex-1">
            <p className="text-sm font-medium text-foreground">{item.titulo}</p>
            {item.subtitulo && <p className="mt-0.5 text-xs text-muted-foreground">{item.subtitulo}</p>}
            {item.descricao && <p className="mt-0.5 text-xs text-muted-foreground">{item.descricao}</p>}
            <p className="mt-0.5 text-[11px] text-muted-foreground/70">{item.data}</p>
          </div>
        </div>
      ))}
    </div>
  )
}

export default Timeline
