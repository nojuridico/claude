import React from 'react';
import { Handle, Position, type Node, type NodeProps } from '@xyflow/react';
import { CalendarClock, UserCog, Users } from 'lucide-react';

import { Badge } from '../../../components/ui/badge';
import { cn } from '../../../lib/utils';
import {
    ROTULO_DO_CARGO,
    formatarData,
    formatarMoeda,
    mascararDocumento,
    prazoRelativo,
    type NoDaSociedade,
    type VisaoOrganograma,
} from '../../services/societarioApi';

/** A largura fixa do card. O dagre precisa dela ANTES de o nó existir na tela. */
export const LARGURA_DO_CARD_SOCIEDADE = 264;

/** Quantos administradores cabem antes do "+N" — o card não vira lista. */
const ADMINISTRADORES_VISIVEIS = 4;

/**
 * Os dados que o canvas põe em cada nó de sociedade.
 *
 * Os dois callbacks moram aqui (e não num contexto) porque é assim que o React
 * Flow entrega qualquer coisa ao nó custom: ele só passa `data`. Quem os cria
 * usa `useCallback`, senão todo nó re-renderiza a cada digitação da tela.
 */
export interface DadosDoCardSociedade extends Record<string, unknown> {
    no: NoDaSociedade;
    visao: VisaoOrganograma;
    /** `false` quando a data de referência é passada — ver `AvisoDeDataPassada`. */
    dataEhHoje: boolean;
    onAbrirSociedade: (sociedadeId: number) => void;
    onAbrirObrigacao: (obrigacaoId: number) => void;
}

export type NoSociedadeDoFlow = Node<DadosDoCardSociedade, 'sociedade'>;

/**
 * A cor da badge de pendências, na mesma escala da criticidade do módulo:
 * crítica manda no vermelho, aberta sem crítica no âmbar, zero no verde.
 */
export const corDasPendencias = (total: number, criticas: number): string => {
    if (criticas > 0) return 'bg-destructive/10 text-destructive';
    if (total > 0) return 'bg-warning/10 text-warning';
    return 'bg-success/10 text-success';
};

/**
 * A altura estimada do card, por visão.
 *
 * O dagre distribui as fileiras a partir das medidas que recebe, e ele roda
 * antes de o React montar qualquer nó — não dá para medir o DOM. O erro de
 * alguns pixels aqui só afeta o espaço entre as fileiras, nunca a topologia.
 */
export const alturaDoCardSociedade = (
    no: NoDaSociedade,
    visao: VisaoOrganograma,
    dataEhHoje: boolean
): number => {
    const base = 92;

    if (visao === 'pendencias') return base + 52;

    if (visao === 'obrigacoes') return base + (dataEhHoje && no.proxima_obrigacao ? 46 : 28);

    if (visao === 'administracao') {
        if (no.administradores.length === 0) return base + 28;
        const linhas = Math.min(no.administradores.length, ADMINISTRADORES_VISIVEIS);
        const excedente = no.administradores.length > ADMINISTRADORES_VISIVEIS ? 14 : 0;
        return base + 18 + linhas * 17 + excedente;
    }

    // Estrutura e participações: a linha de administradores mais a faixa de
    // badges, que só existe quando as pendências existem (data = hoje).
    return base + 16 + (dataEhHoje && no.pendencias ? 24 : 0);
};

/** "Maria Souza · Administrador" — `cargo` chega no valor cru do enum. */
const linhaDoAdministrador = (nome: string, cargo: string): string =>
    `${nome} · ${ROTULO_DO_CARGO[cargo] || cargo}`;

/**
 * O card da sociedade (§10.2).
 *
 * A visão não troca o card por outro: ela decide **o que ganha destaque**. A
 * identificação (razão social, CNPJ, capital, sócios) está em todas, porque um
 * organograma sem o nome da empresa não é organograma; o resto do card é o que
 * a visão pede.
 *
 * O título é um `<button>` de verdade, não uma `div` com `onClick`: é o que faz
 * a ficha ser alcançável por teclado dentro de um canvas que captura setas e
 * Enter para navegar entre nós. A classe `nodrag` impede que clicar nele comece
 * um arraste.
 */
export const CardSociedadeNode: React.FC<NodeProps<NoSociedadeDoFlow>> = ({ data, selected }) => {
    const { no, visao, dataEhHoje, onAbrirSociedade, onAbrirObrigacao } = data;
    const sociedadeId = Number(no.id.slice(2));
    const pendencias = no.pendencias;
    const proxima = no.proxima_obrigacao;

    return (
        <div
            className={cn(
                'rounded-[var(--radius)] border bg-card text-card-foreground shadow-sm',
                selected ? 'border-primary ring-2 ring-primary/30' : 'border-border'
            )}
            style={{ width: LARGURA_DO_CARD_SOCIEDADE }}
        >
            <Handle type="target" position={Position.Top} className="size-1.5! border-0! bg-primary/50!" />

            <div className="p-3">
                <button
                    type="button"
                    className="nodrag block w-full cursor-pointer text-left text-sm font-semibold leading-tight text-foreground hover:text-primary hover:underline focus-visible:outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    onClick={() => onAbrirSociedade(sociedadeId)}
                    title="Abrir a ficha da sociedade"
                >
                    {no.nome || `Sociedade #${sociedadeId}`}
                </button>

                <p className="mt-0.5 text-[11px] text-muted-foreground">{mascararDocumento(no.documento)}</p>

                <p className="mt-1 flex items-center gap-2 text-[11px] text-muted-foreground">
                    <span>{no.capital_social ? formatarMoeda(no.capital_social) : 'Capital não informado'}</span>
                    <span className="inline-flex items-center gap-1">
                        <Users className="size-3" />
                        {no.qtd_socios}
                    </span>
                </p>

                {/* ------------------------------------------- administração */}
                {visao === 'administracao' ? (
                    <div className="mt-2 border-t border-border pt-2">
                        <p className="mb-1 flex items-center gap-1 text-[10px] font-semibold uppercase text-muted-foreground">
                            <UserCog className="size-3" /> Administração
                        </p>
                        {no.administradores.length === 0 ? (
                            <p className="text-[11px] text-muted-foreground">Sem administrador registrado.</p>
                        ) : (
                            <>
                                {no.administradores.slice(0, ADMINISTRADORES_VISIVEIS).map((adm, indice) => (
                                    <p key={`${adm.nome}-${indice}`} className="truncate text-[11px] leading-[17px]">
                                        {linhaDoAdministrador(adm.nome, String(adm.cargo))}
                                    </p>
                                ))}
                                {no.administradores.length > ADMINISTRADORES_VISIVEIS && (
                                    <p className="text-[10px] text-muted-foreground">
                                        +{no.administradores.length - ADMINISTRADORES_VISIVEIS} na ficha
                                    </p>
                                )}
                            </>
                        )}
                    </div>
                ) : (
                    /* Fora da visão de administração o número basta — o card não
                       pode crescer em todas as visões ao mesmo tempo. */
                    visao !== 'pendencias' &&
                    visao !== 'obrigacoes' && (
                        <p className="mt-1 flex items-center gap-1 text-[11px] text-muted-foreground">
                            <UserCog className="size-3" />
                            {no.administradores.length === 0
                                ? 'Sem administrador'
                                : `${no.administradores.length} administrador(es)`}
                        </p>
                    )
                )}

                {/* --------------------------------------------- pendências */}
                {visao === 'pendencias' && (
                    <div className="mt-2 border-t border-border pt-2">
                        {!dataEhHoje || !pendencias ? (
                            <p className="text-[11px] text-muted-foreground">Não se aplica a datas passadas.</p>
                        ) : (
                            <div className="flex items-baseline gap-2">
                                <span
                                    className={cn(
                                        'text-2xl font-bold leading-none',
                                        pendencias.criticas > 0
                                            ? 'text-destructive'
                                            : pendencias.total > 0
                                                ? 'text-warning'
                                                : 'text-success'
                                    )}
                                >
                                    {pendencias.total}
                                </span>
                                <span className="text-[11px] text-muted-foreground">
                                    pendente(s)
                                    {pendencias.criticas > 0 && (
                                        <span className="ml-1 font-semibold text-destructive">
                                            · {pendencias.criticas} crítica(s)
                                        </span>
                                    )}
                                </span>
                            </div>
                        )}
                    </div>
                )}

                {/* ---------------------------------------------- obrigações */}
                {visao === 'obrigacoes' && (
                    <div className="mt-2 border-t border-border pt-2">
                        {!dataEhHoje ? (
                            <p className="text-[11px] text-muted-foreground">Não se aplica a datas passadas.</p>
                        ) : proxima ? (
                            <button
                                type="button"
                                className="nodrag block w-full cursor-pointer text-left focus-visible:outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                onClick={() => onAbrirObrigacao(proxima.id)}
                                title="Abrir a obrigação"
                            >
                                <p className="truncate text-[11px] font-medium hover:text-primary hover:underline">
                                    <CalendarClock className="mr-1 inline size-3" />
                                    {proxima.titulo}
                                </p>
                                <p className="text-[10px] text-muted-foreground">
                                    {formatarData(proxima.data_limite)}
                                    {prazoRelativo(proxima.data_limite) ? ` · ${prazoRelativo(proxima.data_limite)}` : ''}
                                </p>
                            </button>
                        ) : (
                            <p className="text-[11px] text-muted-foreground">Nenhuma obrigação em aberto.</p>
                        )}
                    </div>
                )}

                {/* A faixa compacta das visões que não destacam nada disso:
                    pendências viram uma badge e a próxima obrigação um link
                    curto — o card continua sendo o card §10.2 em todas elas. */}
                {(visao === 'estrutura' || visao === 'participacoes') && dataEhHoje && pendencias && (
                    <div className="mt-2 flex flex-wrap items-center gap-1.5">
                        <Badge
                            variant="outline"
                            className={cn(
                                'border-transparent text-[10px] font-bold uppercase',
                                corDasPendencias(pendencias.total, pendencias.criticas)
                            )}
                        >
                            {pendencias.total === 0
                                ? 'Em dia'
                                : `${pendencias.total} pendência(s)${pendencias.criticas > 0 ? ` · ${pendencias.criticas} crítica(s)` : ''}`}
                        </Badge>
                        {proxima && (
                            <button
                                type="button"
                                className="nodrag cursor-pointer truncate text-[10px] text-muted-foreground hover:text-primary hover:underline focus-visible:outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                onClick={() => onAbrirObrigacao(proxima.id)}
                                title={proxima.titulo}
                            >
                                {formatarData(proxima.data_limite)} · {proxima.titulo}
                            </button>
                        )}
                    </div>
                )}
            </div>

            <Handle type="source" position={Position.Bottom} className="size-1.5! border-0! bg-primary/50!" />
        </div>
    );
};

export default CardSociedadeNode;
