import React, { useState } from 'react';
import { Folder as FolderIcon, FolderX, Search } from 'lucide-react';
import { Skeleton } from '../../../components/ui/skeleton';
import { cn } from '../../../lib/utils';
import { SeloRegularidade } from './SeloRegularidade';
import { formatarDocumento, type EmpresaPainel, type TitularOpcaoFiltro } from './types';

interface PastasTitularesProps {
    titulares: TitularOpcaoFiltro[];
    semTitularTotal: number;
    /** Situação de cada empresa (vem do painel) — mostrada no rodapé da pasta. */
    situacaoPorParte: Map<number, EmpresaPainel>;
    loading: boolean;
    onAbrir: (parteId: number | 'sem_titular') => void;
}

const plural = (n: number, um: string, varios: string) => `${n} ${n === 1 ? um : varios}`;

/**
 * Uma pasta por empresa titular, no padrão de Meus Documentos — pedido do
 * cliente (24/09) para separar as certidões por empresa. Cada pasta traz o
 * total de certidões e a situação da empresa, para a grade já servir de
 * visão geral antes de entrar em qualquer uma.
 */
export const PastasTitulares: React.FC<PastasTitularesProps> = ({ titulares, semTitularTotal, situacaoPorParte, loading, onAbrir }) => {
    const [busca, setBusca] = useState('');

    const termo = busca.trim().toLowerCase();
    const filtrados = termo
        ? titulares.filter(t => t.nome.toLowerCase().includes(termo) || (t.documento || '').replace(/\D/g, '').includes(termo.replace(/\D/g, '') || '\u0000'))
        : titulares;
    const ordenados = [...filtrados].sort((a, b) => a.nome.localeCompare(b.nome, 'pt-BR'));
    const mostrarSemTitular = semTitularTotal > 0 && !termo;

    if (loading) {
        return (
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                {Array.from({ length: 4 }).map((_, i) => <Skeleton key={i} className="h-40 w-full rounded-xl" />)}
            </div>
        );
    }

    if (titulares.length === 0 && semTitularTotal === 0) {
        return (
            <div className="rounded-xl border border-dashed border-border p-12 text-center">
                <FolderIcon className="mx-auto mb-3 text-muted-foreground/30" size={44} />
                <p className="font-medium text-muted-foreground">Nenhuma pasta ainda</p>
                <p className="mt-1 text-sm text-muted-foreground">As pastas aparecem conforme as certidões forem cadastradas com uma empresa titular.</p>
            </div>
        );
    }

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-sm text-muted-foreground">
                    {plural(titulares.length, 'pasta', 'pastas')}{semTitularTotal > 0 ? ' + sem titular' : ''}
                </p>
                <div className="flex w-full max-w-xs items-center gap-2 rounded-md border border-border bg-card px-2.5">
                    <Search className="size-3.5 shrink-0 text-muted-foreground" />
                    <input
                        type="text"
                        value={busca}
                        onChange={e => setBusca(e.target.value)}
                        placeholder="Buscar empresa ou CNPJ"
                        className="h-8 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                    />
                </div>
            </div>

            {ordenados.length === 0 && !mostrarSemTitular ? (
                <p className="py-10 text-center text-sm text-muted-foreground">Nenhuma pasta encontrada para "{busca}".</p>
            ) : (
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                    {ordenados.map(t => {
                        const situacao = situacaoPorParte.get(t.id);
                        return (
                            <button
                                key={t.id}
                                type="button"
                                onClick={() => onAbrir(t.id)}
                                className="group flex flex-col rounded-xl border border-border bg-card text-left transition-all hover:border-primary/40 hover:shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            >
                                <div className="flex flex-1 flex-col gap-3 p-4">
                                    <FolderIcon className="size-8 shrink-0 fill-primary/10 text-primary/70 transition-colors group-hover:fill-primary/15 group-hover:text-primary" strokeWidth={1.6} />
                                    <div className="min-w-0">
                                        <p className="text-sm font-semibold leading-snug text-foreground" title={t.nome}>{t.nome}</p>
                                        <p className="mt-1 text-xs tabular-nums text-muted-foreground">{formatarDocumento(t.documento)}</p>
                                    </div>
                                </div>
                                <div className="flex items-center justify-between gap-2 border-t border-border px-4 py-2.5">
                                    <span className="text-xs text-muted-foreground">{plural(t.total, 'certidão', 'certidões')}</span>
                                    {situacao && (
                                        <span className="flex items-center gap-2">
                                            <span className="text-xs tabular-nums text-muted-foreground">{situacao.exigidas_em_dia}/{situacao.exigidas_total}</span>
                                            <SeloRegularidade regularidade={situacao.regularidade} className="px-2 py-0.5 text-[11px]" />
                                        </span>
                                    )}
                                </div>
                            </button>
                        );
                    })}

                    {mostrarSemTitular && (
                        <button
                            type="button"
                            onClick={() => onAbrir('sem_titular')}
                            className="group flex flex-col rounded-xl border border-dashed border-border bg-muted/20 text-left transition-colors hover:border-primary/40 hover:bg-primary/5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        >
                            <div className="flex flex-1 flex-col gap-3 p-4">
                                <FolderX className="size-8 shrink-0 text-muted-foreground transition-colors group-hover:text-primary" strokeWidth={1.6} />
                                <div>
                                    <p className="text-sm font-semibold text-muted-foreground">Sem titular</p>
                                    <p className="mt-1 text-xs text-muted-foreground">Certidões sem empresa identificada — abra para organizar</p>
                                </div>
                            </div>
                            <div className="border-t border-dashed border-border px-4 py-2.5 text-xs text-muted-foreground">
                                {plural(semTitularTotal, 'certidão', 'certidões')}
                            </div>
                        </button>
                    )}
                </div>
            )}
        </div>
    );
};

export default PastasTitulares;
