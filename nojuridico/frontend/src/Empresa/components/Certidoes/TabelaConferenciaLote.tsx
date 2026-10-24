import React, { useMemo } from 'react';
import { flexRender, getCoreRowModel, useReactTable, type ColumnDef } from '@tanstack/react-table';
import {
    AlertTriangle, CheckCircle2, CheckSquare, CircleAlert, Copy, Eye, FileWarning,
    History, Loader2, RefreshCw, Square, Tag, UserX, XCircle,
} from 'lucide-react';

import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../../components/ui/select';
import { Tooltip, TooltipContent, TooltipTrigger } from '../../../components/ui/tooltip';
import { cn } from '../../../lib/utils';
import { SeletorTitular } from './SeletorTitular';
import { chaveDuplicidadeLote, esferaSemResultado, itemPrecisaAtencao, type BatchItem, type Resultado, type TipoCertidao } from './types';
import { abreviarTipoCertidao } from './types';

const RESULTADO_OPCOES: { valor: Resultado; label: string }[] = [
    { valor: 'indeterminado', label: 'Indeterminado' },
    { valor: 'negativa', label: 'Negativa' },
    { valor: 'positiva', label: 'Positiva' },
    { valor: 'positiva_efeito_negativa', label: 'Positiva c/ efeito negativa' },
];

const formatDate = (date: string | null) => {
    if (!date) return '—';
    const d = new Date(date);
    d.setDate(d.getDate() + 1);
    return d.toLocaleDateString('pt-BR');
};

// Largura fixa por coluna (T3) — somadas cabem em ~1280px sem precisar de
// scroll horizontal; a primeira ("arquivo", que carrega seleção e status)
// fica fixa para quando o scroll for inevitável (telas menores).
const LARGURA_COLUNA: Record<string, string> = {
    arquivo: 'w-[270px] max-w-[270px]',
    tipo: 'w-[150px] max-w-[150px]',
    titular: 'w-[230px] max-w-[230px]',
    emissao: 'w-[112px] max-w-[112px]',
    validade: 'w-[128px] max-w-[128px]',
    resultado: 'w-[128px] max-w-[128px]',
    acoes: 'w-[40px] max-w-[40px]',
};

interface AlertaIcone {
    key: string;
    Icone: React.ComponentType<{ size?: number; className?: string }>;
    tone: string;
    tooltip: string;
    onClick?: () => void;
}

interface TabelaConferenciaLoteProps {
    items: BatchItem[];
    tipos: TipoCertidao[];
    selecionadas: Set<string>;
    onToggleSelecionada: (id: string) => void;
    onToggleTodas: () => void;
    onChange: (id: string, patch: Partial<BatchItem>) => void;
    onAbrirDetalhe: (id: string) => void;
    /** Abre o visualizador para a certidão já cadastrada (T3 — "já cadastrada · ver"). */
    onVerCertidao: (certidaoId: number, nome: string) => void;
    getToken: () => string | null;
    apiUrl: string;
}

/** Ícone pequeno com tooltip — status e alertas compactos, no lugar da antiga
 * coluna larga de "Alertas" (T3, revisão de layout). */
const IconeTooltip: React.FC<{ Icone: AlertaIcone['Icone']; tone: string; tooltip: string; onClick?: () => void }> = ({ Icone, tone, tooltip, onClick }) => (
    <Tooltip>
        <TooltipTrigger asChild>
            {onClick ? (
                <button type="button" onClick={onClick} className={cn('inline-flex shrink-0 rounded-sm', tone)}>
                    <Icone size={13} />
                </button>
            ) : (
                <span tabIndex={0} className={cn('inline-flex shrink-0 rounded-sm outline-none', tone)}>
                    <Icone size={13} />
                </span>
            )}
        </TooltipTrigger>
        <TooltipContent>{tooltip}</TooltipContent>
    </Tooltip>
);

/**
 * T3 — tabela única de conferência do lote (TanStack Table): um arquivo por
 * linha, edição inline de tipo/titular/datas/resultado. Seleção e status
 * vivem na própria coluna "Arquivo" (fixa ao rolar), e os alertas viram
 * ícones com tooltip ao lado do status — sem coluna larga dedicada — pra
 * tudo caber em ~1280px sem scroll horizontal. Clique no nome do arquivo
 * abre o painel lateral com o PDF e os campos restantes.
 */
export const TabelaConferenciaLote: React.FC<TabelaConferenciaLoteProps> = ({
    items, tipos, selecionadas, onToggleSelecionada, onToggleTodas, onChange, onAbrirDetalhe, onVerCertidao, getToken, apiUrl,
}) => {
    // Duplicidade dentro do lote (mesmo titular + mesmo tipo em mais de um item).
    const chavesDuplicadas = useMemo(() => {
        const contagem = new Map<string, number>();
        items.forEach(item => {
            const chave = chaveDuplicidadeLote(item);
            if (chave) contagem.set(chave, (contagem.get(chave) || 0) + 1);
        });
        return new Set([...contagem.entries()].filter(([, n]) => n > 1).map(([k]) => k));
    }, [items]);

    const alertasDoItem = (item: BatchItem): AlertaIcone[] => {
        const alertas: AlertaIcone[] = [];
        if (!item.titular) alertas.push({ key: 'sem-titular', Icone: UserX, tone: 'text-warning', tooltip: 'Sem titular identificado' });
        if (!item.tipoId) alertas.push({ key: 'sem-tipo', Icone: Tag, tone: 'text-warning', tooltip: 'Sem tipo identificado' });
        if (item.substituira) {
            alertas.push({
                key: 'substitui',
                Icone: RefreshCw,
                tone: 'text-warning',
                tooltip: `Vai substituir a vigente emitida em ${formatDate(item.substituira.data_emissao)}`,
            });
        }
        const chave = chaveDuplicidadeLote(item);
        if (chave && chavesDuplicadas.has(chave)) {
            alertas.push({ key: 'duplicada', Icone: Copy, tone: 'text-warning', tooltip: 'Duplicada no lote — mesmo titular e tipo em outro arquivo' });
        }
        // "Positiva com efeito de negativa" conta como regular (C2/C4) — só a
        // positiva pura é pendência e ganha o alerta destrutivo, coerente com
        // o marcador da matriz/dossiê.
        if (item.resultado === 'positiva') {
            alertas.push({ key: 'positiva', Icone: CircleAlert, tone: 'text-destructive', tooltip: 'Positiva — pendência a resolver' });
        }
        if (item.jaCadastrada) {
            const jc = item.jaCadastrada;
            alertas.push({
                key: 'ja-cadastrada',
                Icone: History,
                tone: 'text-info',
                tooltip: `Já cadastrada em ${formatDate(jc.data_emissao)} — ver certidão`,
                onClick: () => onVerCertidao(jc.certidao_id, jc.nome),
            });
        }
        return alertas;
    };

    const IconeStatus: React.FC<{ item: BatchItem }> = ({ item }) => {
        if (item.statusSalvar === 'concluido') return <CheckCircle2 size={14} className="shrink-0 text-success" />;
        if (item.statusSalvar === 'erro') return <XCircle size={14} className="shrink-0 text-destructive" />;
        if (item.statusAnalise === 'analisando') return <Loader2 size={14} className="shrink-0 animate-spin text-primary" />;
        if (item.statusAnalise === 'erro') return <FileWarning size={14} className="shrink-0 text-destructive" />;
        if (itemPrecisaAtencao(item)) return <AlertTriangle size={14} className="shrink-0 text-warning" />;
        return <CheckCircle2 size={14} className="shrink-0 text-success" />;
    };

    const columns = useMemo<ColumnDef<BatchItem>[]>(() => [
        {
            id: 'arquivo',
            header: () => (
                <div className="flex items-center gap-2">
                    <button type="button" onClick={onToggleTodas} className="shrink-0 text-muted-foreground hover:text-primary" aria-label="Selecionar todas">
                        {items.length > 0 && items.every(i => selecionadas.has(i.id)) ? <CheckSquare size={14} className="text-primary" /> : <Square size={14} />}
                    </button>
                    <span>Arquivo</span>
                </div>
            ),
            cell: ({ row }) => {
                const item = row.original;
                const alertas = alertasDoItem(item);
                return (
                    <div className="flex min-w-0 flex-col gap-1 py-0.5">
                        <div className="flex min-w-0 items-start gap-1.5">
                            <button type="button" onClick={() => onToggleSelecionada(item.id)} className="mt-0.5 shrink-0 text-muted-foreground hover:text-primary" aria-label="Selecionar">
                                {selecionadas.has(item.id) ? <CheckSquare size={14} className="text-primary" /> : <Square size={14} />}
                            </button>
                            <span className="mt-0.5 flex shrink-0 items-center gap-1">
                                <IconeStatus item={item} />
                                {alertas.map(a => <IconeTooltip key={a.key} Icone={a.Icone} tone={a.tone} tooltip={a.tooltip} onClick={a.onClick} />)}
                            </span>
                            <button type="button" onClick={() => onAbrirDetalhe(item.id)} className="min-w-0 flex-1 text-left hover:text-primary">
                                <span className="line-clamp-2 block text-sm font-medium leading-snug" title={item.nome || item.file.name}>
                                    {item.nome || item.file.name}
                                </span>
                            </button>
                        </div>
                        {item.jaCadastrada && (
                            <div className="flex flex-wrap items-center gap-x-2 gap-y-0.5 pl-[38px] text-[11px]">
                                <button
                                    type="button"
                                    onClick={() => onVerCertidao(item.jaCadastrada!.certidao_id, item.jaCadastrada!.nome)}
                                    className="font-medium text-info underline-offset-2 hover:underline"
                                >
                                    Já cadastrada em {formatDate(item.jaCadastrada.data_emissao)} · ver
                                </button>
                                <label className="flex items-center gap-1 text-muted-foreground">
                                    <input
                                        type="checkbox"
                                        checked={item.incluirMesmoAssim}
                                        onChange={e => onChange(item.id, { incluirMesmoAssim: e.target.checked })}
                                        disabled={item.statusSalvar === 'salvando' || item.statusSalvar === 'concluido'}
                                        className="size-3"
                                    />
                                    incluir mesmo assim
                                </label>
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            id: 'tipo',
            header: 'Tipo',
            cell: ({ row }) => {
                const item = row.original;
                const bloqueado = item.statusSalvar === 'salvando' || item.statusSalvar === 'concluido';
                const tipoAtual = tipos.find(t => t.id === item.tipoId);
                return (
                    <Select
                        value={item.tipoId ? String(item.tipoId) : ''}
                        onValueChange={(v) => {
                            const tipo = tipos.find(t => t.id === Number(v));
                            onChange(item.id, { tipoId: tipo?.id ?? null, categoriaNome: tipo?.nome ?? '' });
                        }}
                        disabled={bloqueado}
                    >
                        <SelectTrigger size="sm" className="h-8 w-full text-xs" title={tipoAtual?.nome}>
                            <SelectValue placeholder="Sem tipo">{tipoAtual ? abreviarTipoCertidao(tipoAtual.nome) : undefined}</SelectValue>
                        </SelectTrigger>
                        <SelectContent>
                            {tipos.map(t => <SelectItem key={t.id} value={String(t.id)}>{t.nome}</SelectItem>)}
                        </SelectContent>
                    </Select>
                );
            },
        },
        {
            id: 'titular',
            header: 'Titular',
            cell: ({ row }) => {
                const item = row.original;
                const bloqueado = item.statusSalvar === 'salvando' || item.statusSalvar === 'concluido';
                return (
                    <SeletorTitular
                        valor={item.titular}
                        onChange={v => onChange(item.id, { titular: v })}
                        getToken={getToken}
                        apiUrl={apiUrl}
                        criarNaHora={false}
                        label=""
                        disabled={bloqueado}
                    />
                );
            },
        },
        {
            id: 'emissao',
            header: 'Emissão',
            cell: ({ row }) => {
                const item = row.original;
                const bloqueado = item.statusSalvar === 'salvando' || item.statusSalvar === 'concluido';
                return (
                    <input
                        type="date"
                        value={item.dataEmissao}
                        onChange={e => onChange(item.id, { dataEmissao: e.target.value })}
                        disabled={bloqueado}
                        className="h-8 w-full min-w-0 rounded-md border border-input bg-transparent px-1.5 text-xs outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    />
                );
            },
        },
        {
            id: 'validade',
            header: 'Validade',
            cell: ({ row }) => {
                const item = row.original;
                const bloqueado = item.statusSalvar === 'salvando' || item.statusSalvar === 'concluido';
                return (
                    <div className="flex min-w-0 items-center gap-1">
                        <input
                            type="date"
                            value={item.dataVencimento}
                            onChange={e => onChange(item.id, { dataVencimento: e.target.value, vencimentoEstimado: false })}
                            disabled={bloqueado}
                            className="h-8 w-full min-w-0 rounded-md border border-input bg-transparent px-1.5 text-xs outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        />
                        {item.vencimentoEstimado && item.dataVencimento && (
                            <Badge variant="outline" className="shrink-0 border-border bg-muted px-1 text-[9px] text-muted-foreground">est.</Badge>
                        )}
                    </div>
                );
            },
        },
        {
            id: 'resultado',
            header: 'Resultado',
            cell: ({ row }) => {
                const item = row.original;
                const bloqueado = item.statusSalvar === 'salvando' || item.statusSalvar === 'concluido';
                const tipo = tipos.find(t => t.id === item.tipoId);
                // Tipos cadastrais (Comprovante CNPJ, Simplificada, Específica) não
                // têm negativa/positiva — nem faz sentido oferecer o seletor.
                if (tipo && esferaSemResultado(tipo.esfera)) {
                    return <span className="text-xs text-muted-foreground/60">Não se aplica</span>;
                }
                return (
                    <Select value={item.resultado} onValueChange={(v) => onChange(item.id, { resultado: v as Resultado })} disabled={bloqueado}>
                        <SelectTrigger size="sm" className="h-8 w-full text-xs">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {RESULTADO_OPCOES.map(o => <SelectItem key={o.valor} value={o.valor}>{o.label}</SelectItem>)}
                        </SelectContent>
                    </Select>
                );
            },
        },
        {
            id: 'acoes',
            header: '',
            cell: ({ row }) => (
                <Button variant="ghost" size="icon" className="size-7" title="Ver detalhes e PDF" onClick={() => onAbrirDetalhe(row.original.id)}>
                    <Eye size={14} />
                </Button>
            ),
        },
        // eslint-disable-next-line react-hooks/exhaustive-deps
    ], [items, selecionadas, tipos, chavesDuplicadas]);

    const table = useReactTable({
        data: items,
        columns,
        getCoreRowModel: getCoreRowModel(),
    });

    if (items.length === 0) {
        return <div className="p-8 text-center text-sm text-muted-foreground">Nenhum arquivo no lote.</div>;
    }

    return (
        <div className="overflow-x-auto rounded-lg border border-border">
            <table className="w-full table-fixed text-sm">
                <thead className="border-b border-border bg-muted/30">
                    {table.getHeaderGroups().map(hg => (
                        <tr key={hg.id}>
                            {hg.headers.map(h => (
                                <th
                                    key={h.id}
                                    className={cn(
                                        'whitespace-nowrap px-3 py-2.5 text-left text-[10px] font-semibold uppercase tracking-wide text-muted-foreground',
                                        LARGURA_COLUNA[h.column.id],
                                        h.column.id === 'arquivo' && 'sticky left-0 z-10 border-r border-border bg-muted/30'
                                    )}
                                >
                                    {flexRender(h.column.columnDef.header, h.getContext())}
                                </th>
                            ))}
                        </tr>
                    ))}
                </thead>
                <tbody className="divide-y divide-border">
                    {table.getRowModel().rows.map(row => (
                        <tr key={row.id} className={cn('transition-colors', selecionadas.has(row.original.id) && 'bg-primary/5')}>
                            {row.getVisibleCells().map(cell => (
                                <td
                                    key={cell.id}
                                    className={cn(
                                        'px-3 py-2 align-top',
                                        LARGURA_COLUNA[cell.column.id],
                                        cell.column.id === 'arquivo' && cn('sticky left-0 z-10 border-r border-border bg-card', selecionadas.has(row.original.id) && 'bg-primary/5')
                                    )}
                                >
                                    {flexRender(cell.column.columnDef.cell, cell.getContext())}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
};

export default TabelaConferenciaLote;
