import React from 'react';
import { Handle, Position, type Node, type NodeProps } from '@xyflow/react';
import { Building2, User } from 'lucide-react';

import { cn } from '../../../lib/utils';
import { mascararDocumento, type NoDaPessoa, type VisaoOrganograma } from '../../services/societarioApi';

export const LARGURA_DO_CARD_PESSOA = 210;

export interface DadosDoCardPessoa extends Record<string, unknown> {
    no: NoDaPessoa;
    visao: VisaoOrganograma;
    /** Papel implícito: no organograma um nó `p:` só existe porque é sócio. */
    onAbrirPessoa: (parteId: number) => void;
    onAbrirSociedade: (sociedadeId: number) => void;
}

export type NoPessoaDoFlow = Node<DadosDoCardPessoa, 'pessoa'>;

/** Duas linhas de texto mais a tarja do caso "fora da estrutura nesta data". */
export const alturaDoCardPessoa = (no: NoDaPessoa): number => (no.eh_sociedade_fora_do_grafo ? 84 : 66);

/**
 * O card compacto de quem participa: pessoa física, ou a sociedade que ficou
 * **fora** do grafo nesta data.
 *
 * O segundo caso não é uma pessoa e não pode ser desenhado como uma. O backend
 * o entrega no ramo `p:` de propósito (uma aresta apontando para um nó
 * inexistente deixaria uma seta solta no canvas), mas marcado com
 * `eh_sociedade_fora_do_grafo`; aqui ele ganha borda tracejada, tom neutro, o
 * ícone de prédio e o rótulo que explica por que está de fora. O link vai para
 * a ficha da sociedade (`sociedade_id`), não para a da Parte.
 *
 * A ramificação é por `tipo` e pela marca — nunca pelo tamanho do `documento`:
 * Partes importadas gravam CPF e CNPJ de forma inconsistente.
 */
export const CardPessoaNode: React.FC<NodeProps<NoPessoaDoFlow>> = ({ data, selected }) => {
    const { no, onAbrirPessoa, onAbrirSociedade } = data;
    const foraDoGrafo = Boolean(no.eh_sociedade_fora_do_grafo);
    const parteId = Number(no.id.slice(2));

    const abrir = () => {
        if (foraDoGrafo && no.sociedade_id) onAbrirSociedade(no.sociedade_id);
        else onAbrirPessoa(parteId);
    };

    return (
        <div
            className={cn(
                'rounded-[var(--radius)] border p-2.5 shadow-sm',
                foraDoGrafo
                    ? 'border-dashed border-muted-foreground/40 bg-muted/40 text-muted-foreground'
                    : 'border-border bg-card text-card-foreground',
                selected && 'border-primary ring-2 ring-primary/30'
            )}
            style={{ width: LARGURA_DO_CARD_PESSOA }}
        >
            <Handle type="target" position={Position.Top} className="size-1.5! border-0! bg-primary/50!" />

            <button
                type="button"
                className="nodrag flex w-full cursor-pointer items-start gap-1.5 text-left focus-visible:outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                onClick={abrir}
                title={foraDoGrafo ? 'Abrir a ficha da sociedade' : 'Abrir a ficha da pessoa'}
            >
                {foraDoGrafo ? (
                    <Building2 className="mt-0.5 size-3.5 shrink-0" />
                ) : (
                    <User className="mt-0.5 size-3.5 shrink-0 text-muted-foreground" />
                )}
                <span className="min-w-0">
                    <span className="block truncate text-[13px] font-medium leading-tight hover:text-primary hover:underline">
                        {no.nome || `Parte #${parteId}`}
                    </span>
                    <span className="block text-[11px] text-muted-foreground">{mascararDocumento(no.documento)}</span>
                </span>
            </button>

            {foraDoGrafo && (
                <p className="mt-1.5 border-t border-dashed border-muted-foreground/30 pt-1 text-[10px] uppercase tracking-wide">
                    Fora da estrutura nesta data
                </p>
            )}

            <Handle type="source" position={Position.Bottom} className="size-1.5! border-0! bg-primary/50!" />
        </div>
    );
};

export default CardPessoaNode;
