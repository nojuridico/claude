import React, { useMemo } from 'react';
import { AlertTriangle, ChevronLeft, ChevronRight, Loader2 } from 'lucide-react';

import { Button } from '../../../components/ui/button';
import { cn } from '../../../lib/utils';
import {
    MESES,
    ORDEM_DA_CRITICIDADE,
    PONTO_DA_CRITICIDADE,
    hojeISO,
    type Criticidade,
    type ObrigacaoResumo,
} from '../../services/societarioApi';

interface CalendarioMensalProps {
    /** O mês mostrado, `AAAA-MM` — é o `?calendario` que a URL guarda. */
    mes: string;
    /** O `dias` da resposta: só os dias que têm obrigação, indexados por `AAAA-MM-DD`. */
    dias: Record<string, ObrigacaoResumo[]>;
    /** O dia clicado, que filtra a lista abaixo da grade. */
    diaSelecionado: string | null;
    onMudarMes: (mes: string) => void;
    onEscolherDia: (dia: string | null) => void;
    carregando?: boolean;
    /** O teto de 500 itens do backend foi atingido — a grade está incompleta. */
    truncado?: boolean;
}

const DIAS_DA_SEMANA = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];

/**
 * A cor do texto da célula. Escrita por extenso, e não derivada de
 * `PONTO_DA_CRITICIDADE` com um `replace('bg-', 'text-')`: o Tailwind gera CSS
 * a partir das classes que ENCONTRA no código-fonte, e uma classe montada em
 * tempo de execução simplesmente não existe na folha de estilo.
 */
const TEXTO_DA_CRITICIDADE: Record<Criticidade, string> = {
    vencida: 'text-destructive',
    critica: 'text-orange-600 dark:text-orange-400',
    atencao: 'text-warning',
    normal: 'text-muted-foreground',
    // Nunca chega aqui — sem data não há dia em que a obrigação caiba na grade
    // —, mas o mapa é total e um buraco nele seria erro de tipo no dia em que
    // alguém mudasse isso.
    sem_prazo: 'text-muted-foreground/70',
    nenhuma: 'text-muted-foreground/70',
};

/** Uma célula da grade: pode ser do mês vizinho (cinza, mas clicável). */
interface Celula {
    iso: string;
    diaDoMes: number;
    doMes: boolean;
}

/**
 * Soma meses a um `AAAA-MM` sem passar por `Date`: aritmética inteira não tem
 * fuso, e o mês é o único dado aqui.
 */
const somarMeses = (mes: string, passo: number): string => {
    const [ano, numero] = mes.split('-').map(Number);
    const total = ano * 12 + (numero - 1) + passo;
    return `${Math.floor(total / 12)}-${String((total % 12) + 1).padStart(2, '0')}`;
};

const rotuloDoMes = (mes: string): string => {
    const [ano, numero] = mes.split('-');
    return `${MESES.find((m) => m.valor === numero)?.rotulo ?? numero} de ${ano}`;
};

/**
 * A pior criticidade do dia — o ponto é um só e tem de mostrar a urgência
 * maior, não a primeira que apareceu na lista.
 */
const piorCriticidade = (obrigacoes: ObrigacaoResumo[]): Criticidade => {
    for (const nivel of ORDEM_DA_CRITICIDADE) {
        if (obrigacoes.some((o) => o.criticidade === nivel)) return nivel;
    }
    return 'nenhuma';
};

/**
 * A grade mensal 7×6 das obrigações — sem biblioteca de calendário, como a
 * spec pede.
 *
 * **Seis linhas fixas de propósito**: um mês ocupa entre 4 e 6 semanas, e uma
 * grade que muda de altura faz a lista abaixo pular de lugar toda vez que o
 * usuário troca de mês. As células dos meses vizinhos ficam apagadas mas
 * clicáveis — clicar nelas troca o mês e já seleciona o dia.
 *
 * Toda a aritmética de data é em UTC a partir das PARTES da string: o backend
 * manda `AAAA-MM-DD` sem hora, e `new Date('2026-09-01')` é meia-noite UTC —
 * num fuso a oeste (o nosso) isso é 31/08 em horário local, e o mês inteiro
 * andaria um dia para trás.
 */
export const CalendarioMensal: React.FC<CalendarioMensalProps> = ({
    mes,
    dias,
    diaSelecionado,
    onMudarMes,
    onEscolherDia,
    carregando,
    truncado,
}) => {
    const celulas = useMemo<Celula[]>(() => {
        const [ano, numero] = mes.split('-').map(Number);
        if (!ano || !numero) return [];
        const primeiroDiaDaSemana = new Date(Date.UTC(ano, numero - 1, 1)).getUTCDay();

        return Array.from({ length: 42 }, (_, indice) => {
            const data = new Date(Date.UTC(ano, numero - 1, 1 + indice - primeiroDiaDaSemana));
            return {
                iso: data.toISOString().slice(0, 10),
                diaDoMes: data.getUTCDate(),
                doMes: data.getUTCMonth() === numero - 1 && data.getUTCFullYear() === ano,
            };
        });
    }, [mes]);

    const hoje = hojeISO();
    const total = Object.values(dias).reduce((soma, lista) => soma + lista.length, 0);

    return (
        <div className="space-y-3">
            <div className="flex items-center justify-between gap-2">
                <div className="flex items-center gap-1">
                    <Button variant="outline" size="sm" onClick={() => onMudarMes(somarMeses(mes, -1))} title="Mês anterior">
                        <ChevronLeft className="size-4" />
                    </Button>
                    <Button variant="outline" size="sm" onClick={() => onMudarMes(somarMeses(mes, 1))} title="Próximo mês">
                        <ChevronRight className="size-4" />
                    </Button>
                    <Button variant="ghost" size="sm" onClick={() => onMudarMes(hoje.slice(0, 7))}>
                        Hoje
                    </Button>
                </div>
                <p className="text-sm font-medium capitalize">{rotuloDoMes(mes)}</p>
                <p className="hidden text-xs text-muted-foreground sm:block">
                    {carregando ? 'carregando…' : `${total} obrigação(ões) no mês`}
                </p>
            </div>

            {truncado && (
                <div className="flex items-start gap-2 rounded-md border border-warning/40 bg-warning/5 p-3">
                    <AlertTriangle className="mt-0.5 size-4 shrink-0 text-warning" />
                    <p className="text-xs text-muted-foreground">
                        Este mês passou do teto de 500 obrigações que o calendário mostra — use os filtros para
                        estreitar a busca; a grade abaixo está incompleta.
                    </p>
                </div>
            )}

            <div className="relative rounded-md border border-border">
                {carregando && (
                    <div className="absolute inset-0 z-10 flex items-center justify-center bg-background/60">
                        <Loader2 className="size-6 animate-spin text-primary" />
                    </div>
                )}

                <div className="grid grid-cols-7 border-b border-border bg-muted/40">
                    {DIAS_DA_SEMANA.map((dia) => (
                        <div key={dia} className="px-2 py-1.5 text-center text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">
                            {dia}
                        </div>
                    ))}
                </div>

                <div className="grid grid-cols-7">
                    {celulas.map((celula) => {
                        const doDia = dias[celula.iso] ?? [];
                        const selecionado = diaSelecionado === celula.iso;
                        return (
                            <button
                                key={celula.iso}
                                type="button"
                                onClick={() => {
                                    // Clicar num dia do mês vizinho leva o calendário
                                    // até ele em vez de filtrar por um dia que a grade
                                    // não está mostrando.
                                    if (!celula.doMes) onMudarMes(celula.iso.slice(0, 7));
                                    onEscolherDia(selecionado ? null : celula.iso);
                                }}
                                className={cn(
                                    'flex h-20 flex-col items-start gap-1 border-b border-r border-border p-1.5 text-left transition-colors last:border-r-0 hover:bg-muted/60',
                                    !celula.doMes && 'bg-muted/20 text-muted-foreground/50',
                                    selecionado && 'bg-primary/10 ring-1 ring-inset ring-primary/40'
                                )}
                                title={
                                    doDia.length === 0
                                        ? undefined
                                        : doDia.map((o) => `${o.titulo}${o.sociedade?.razao_social ? ` · ${o.sociedade.razao_social}` : ''}`).join('\n')
                                }
                            >
                                <span
                                    className={cn(
                                        'flex size-5 items-center justify-center rounded-full text-[11px] font-medium',
                                        celula.iso === hoje && 'bg-primary text-primary-foreground'
                                    )}
                                >
                                    {celula.diaDoMes}
                                </span>

                                {doDia.length > 0 && (
                                    <span className="flex w-full flex-wrap items-center gap-1">
                                        {/* Um ponto por obrigação até 4; daí em diante
                                            um "+n" — 30 pontos numa célula de 80px não
                                            informam nada. */}
                                        {doDia.slice(0, 4).map((o) => (
                                            <span
                                                key={o.id}
                                                className={cn('size-2 rounded-full', PONTO_DA_CRITICIDADE[o.criticidade ?? 'nenhuma'])}
                                            />
                                        ))}
                                        {doDia.length > 4 && (
                                            <span className="text-[10px] text-muted-foreground">+{doDia.length - 4}</span>
                                        )}
                                    </span>
                                )}

                                {doDia.length > 0 && (
                                    <span
                                        className={cn(
                                            'mt-auto line-clamp-1 w-full text-[10px] leading-tight',
                                            TEXTO_DA_CRITICIDADE[piorCriticidade(doDia)]
                                        )}
                                    >
                                        {doDia.length === 1 ? doDia[0].titulo : `${doDia.length} obrigações`}
                                    </span>
                                )}
                            </button>
                        );
                    })}
                </div>
            </div>

            <div className="flex flex-wrap items-center gap-3 text-[11px] text-muted-foreground">
                {(['vencida', 'critica', 'atencao', 'normal'] as Criticidade[]).map((nivel) => (
                    <span key={nivel} className="flex items-center gap-1.5">
                        <span className={cn('size-2 rounded-full', PONTO_DA_CRITICIDADE[nivel])} />
                        {nivel === 'vencida' ? 'Vencida' : nivel === 'critica' ? 'Crítica (≤5 dias)' : nivel === 'atencao' ? 'Atenção (≤30 dias)' : 'Normal'}
                    </span>
                ))}
                {diaSelecionado && (
                    <Button variant="ghost" size="sm" className="h-6 px-2 text-[11px]" onClick={() => onEscolherDia(null)}>
                        Limpar o dia selecionado
                    </Button>
                )}
            </div>
        </div>
    );
};

export default CalendarioMensal;
