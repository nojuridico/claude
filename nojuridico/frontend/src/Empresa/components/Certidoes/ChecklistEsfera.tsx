import React, { useState } from 'react';
import { ChevronDown, ChevronRight, Eye, Plus, RefreshCw } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Tooltip, TooltipContent, TooltipTrigger } from '../../../components/ui/tooltip';
import { cn } from '../../../lib/utils';
import { MarcadorSituacao } from './MarcadorSituacao';
import {
    ESFERA_LABELS, ORDEM_ESFERAS, fmtDataIso, resultadoParaExibicao,
    type CertidaoDossie, type EsferaDossie, type ItemDossie,
} from './types';

interface Acoes {
    onVisualizar: (certidao: CertidaoDossie) => void;
    onRenovar: (tipoId: number, tipoNome: string, certidaoVigente: CertidaoDossie | null) => void;
    onAdicionar: (tipoId: number, tipoNome: string) => void;
}

// Mesma grade no cabeçalho e em todas as linhas de todas as esferas.
const GRADE = 'grid grid-cols-[minmax(0,1fr)_150px_96px_128px_140px_84px] items-center gap-4 px-5';

const Linha: React.FC<{ item: ItemDossie } & Acoes> = ({ item, onVisualizar, onRenovar, onAdicionar }) => {
    const [historicoAberto, setHistoricoAberto] = useState(false);
    const { tipo, certidao, situacao, historico } = item;
    const resultado = resultadoParaExibicao(certidao?.resultado ?? null, tipo.esfera);
    const faltando = !certidao;

    return (
        <li className={cn('group', faltando && 'bg-muted/25')}>
            <div
                className={cn(GRADE, 'py-3', certidao && 'cursor-pointer hover:bg-muted/40')}
                onClick={() => certidao && onVisualizar(certidao)}
            >
                <div className="min-w-0">
                    <p className={cn('text-sm font-medium leading-snug', faltando ? 'text-muted-foreground' : 'text-foreground')}>
                        {tipo.nome}
                        {!tipo.exigida && <span className="ml-1.5 text-xs font-normal text-muted-foreground">· não exigida</span>}
                    </p>
                    {certidao?.orgao_emissor && <p className="mt-0.5 truncate text-xs text-muted-foreground">{certidao.orgao_emissor}</p>}
                    {historico.length > 0 && (
                        <button
                            type="button"
                            onClick={e => { e.stopPropagation(); setHistoricoAberto(v => !v); }}
                            className="mt-1 inline-flex items-center gap-1 text-[11px] font-medium text-muted-foreground hover:text-primary"
                        >
                            {historicoAberto ? <ChevronDown size={12} /> : <ChevronRight size={12} />}
                            {historico.length === 1 ? '1 certidão anterior' : `${historico.length} certidões anteriores`}
                        </button>
                    )}
                </div>

                <div><MarcadorSituacao situacao={situacao} resultado={certidao?.resultado ?? null} /></div>

                <div className="text-sm tabular-nums text-muted-foreground">{fmtDataIso(certidao?.data_emissao) ?? '—'}</div>

                <div className="text-sm tabular-nums text-muted-foreground">
                    {fmtDataIso(certidao?.data_vencimento) ?? '—'}
                    {certidao?.vencimento_estimado && (
                        <Tooltip>
                            <TooltipTrigger asChild>
                                <span className="ml-1 cursor-help text-xs text-muted-foreground/70">estimada</span>
                            </TooltipTrigger>
                            <TooltipContent>A certidão não informa validade; usado o prazo padrão do tipo a partir da emissão.</TooltipContent>
                        </Tooltip>
                    )}
                </div>

                <div className={cn(
                    'text-sm',
                    certidao?.resultado === 'positiva' ? 'font-medium text-destructive'
                        : resultado.variante === 'a_confirmar' ? 'text-warning'
                            : resultado.variante === 'nao_se_aplica' || faltando ? 'text-muted-foreground/60' : 'text-foreground'
                )}>
                    {faltando ? '—' : resultado.texto}
                </div>

                <div className="flex items-center justify-end gap-0.5" onClick={e => e.stopPropagation()}>
                    {certidao ? (
                        <>
                            <Tooltip>
                                <TooltipTrigger asChild>
                                    <Button variant="ghost" size="icon" className="size-8 text-muted-foreground" aria-label="Visualizar certidão" onClick={() => onVisualizar(certidao)}>
                                        <Eye className="size-4" />
                                    </Button>
                                </TooltipTrigger>
                                <TooltipContent>Visualizar</TooltipContent>
                            </Tooltip>
                            <Tooltip>
                                <TooltipTrigger asChild>
                                    <Button variant="ghost" size="icon" className="size-8 text-muted-foreground" aria-label="Renovar certidão" onClick={() => onRenovar(tipo.id, tipo.nome, certidao)}>
                                        <RefreshCw className="size-4" />
                                    </Button>
                                </TooltipTrigger>
                                <TooltipContent>Renovar — enviar certidão nova</TooltipContent>
                            </Tooltip>
                        </>
                    ) : (
                        <Button size="sm" variant="outline" className="h-8" onClick={() => onAdicionar(tipo.id, tipo.nome)}>
                            <Plus size={14} /> Adicionar
                        </Button>
                    )}
                </div>
            </div>

            {historicoAberto && (
                <ul className="mx-5 mb-3 divide-y divide-border rounded-md border border-border bg-muted/20">
                    {historico.map(h => (
                        <li key={h.id}>
                            <button
                                type="button"
                                onClick={() => onVisualizar(h)}
                                className="flex w-full items-center justify-between gap-2 px-3 py-2 text-left text-xs text-muted-foreground hover:bg-muted hover:text-foreground"
                            >
                                <span>Emitida em {fmtDataIso(h.data_emissao) ?? '—'} · validade {fmtDataIso(h.data_vencimento) ?? '—'} · substituída</span>
                                <Eye size={13} className="shrink-0" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </li>
    );
};

/**
 * Checklist do dossiê: uma tabela só, com as esferas como grupos, na ordem
 * de peso para a regularidade (federal → cadastral). Tipos exigidos sem
 * certidão aparecem como "Não apresentada" com a ação de adicionar na linha.
 */
export const ChecklistEsfera: React.FC<{ esferas: EsferaDossie[] } & Acoes> = ({ esferas, ...acoes }) => {
    const ordenadas = [...esferas]
        .filter(e => e.itens.length > 0)
        .sort((a, b) => ORDEM_ESFERAS.indexOf(a.esfera) - ORDEM_ESFERAS.indexOf(b.esfera));

    if (ordenadas.length === 0) {
        return (
            <div className="rounded-lg border border-dashed border-border p-10 text-center text-sm text-muted-foreground">
                Nenhum tipo de certidão no catálogo ainda.
            </div>
        );
    }

    return (
        <div className="overflow-x-auto rounded-lg border border-border bg-card">
            <div className="min-w-[820px]">
                <div className={cn(GRADE, 'border-b border-border py-2.5 text-[11px] font-medium uppercase tracking-wide text-muted-foreground')}>
                    <span>Certidão</span>
                    <span>Situação</span>
                    <span>Emissão</span>
                    <span>Validade</span>
                    <span>Resultado</span>
                    <span className="sr-only">Ações</span>
                </div>
                {ordenadas.map(esfera => (
                    <section key={esfera.esfera}>
                        <h3 className="border-b border-border bg-muted/40 px-5 py-2 text-[11px] font-semibold uppercase tracking-wide text-muted-foreground">
                            {ESFERA_LABELS[esfera.esfera]}
                        </h3>
                        <ul className="divide-y divide-border border-b border-border last:border-b-0">
                            {esfera.itens.map(item => <Linha key={item.tipo.id} item={item} {...acoes} />)}
                        </ul>
                    </section>
                ))}
            </div>
        </div>
    );
};

export default ChecklistEsfera;
