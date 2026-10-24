import React, { useEffect, useRef, useState } from 'react';
import { Check, ChevronDown, Loader2, Plus, Tag as TagIcon } from 'lucide-react';
import { cn } from '../../lib/utils';
import TagChip from './TagChip';
import type { Tag } from '../hooks/useTags';

// Paleta usada para sugerir a cor de uma tag criada rapidamente pelo
// seletor — sem isso toda tag nova nasceria na mesma cor padrão do backend
// (#6366F1), o que derrota o propósito de "tags coloridas" pedido pelo
// cliente. O catálogo (Configurações > Tags) permite trocar depois.
const PALETA_SUGESTAO = ['#6366F1', '#EC4899', '#F59E0B', '#10B981', '#3B82F6', '#EF4444', '#8B5CF6', '#14B8A6'];

interface TagsMultiSelectProps {
    /** Catálogo completo de tags da empresa (de `useTags`). */
    tags: Tag[];
    /** IDs das tags atualmente marcadas neste item/filtro. */
    selectedIds: number[];
    onChange: (ids: number[]) => void;
    /** Permite criar uma tag nova direto do seletor (padrão: true). Telas de filtro passam `false` — filtrar não deveria poder criar catálogo. */
    allowCreate?: boolean;
    /** Obrigatório quando `allowCreate` é true. */
    onCreateTag?: (nome: string, cor: string) => Promise<Tag | null>;
    placeholder?: string;
    disabled?: boolean;
    className?: string;
    /** Rótulo do botão de abrir quando nada está selecionado. */
    buttonLabel?: string;
}

/**
 * Componente reutilizável de SELEÇÃO de tags (multi-select com criação
 * rápida) — usado nos três módulos marcáveis (documentos, procurações,
 * notificações extrajudiciais) tanto para editar as tags de um item quanto
 * para montar o filtro "por tag" das listagens. Um componente só, para não
 * repetir a mesma lógica de dropdown três vezes.
 */
const TagsMultiSelect: React.FC<TagsMultiSelectProps> = ({
    tags,
    selectedIds,
    onChange,
    allowCreate = true,
    onCreateTag,
    placeholder = 'Selecionar tags...',
    disabled = false,
    className,
    buttonLabel,
}) => {
    const [aberto, setAberto] = useState(false);
    const [busca, setBusca] = useState('');
    const [criando, setCriando] = useState(false);
    const containerRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const aoClicarFora = (e: MouseEvent) => {
            if (containerRef.current && !containerRef.current.contains(e.target as Node)) {
                setAberto(false);
                setBusca('');
            }
        };
        document.addEventListener('mousedown', aoClicarFora);
        return () => document.removeEventListener('mousedown', aoClicarFora);
    }, []);

    const selecionadas = tags.filter(t => selectedIds.includes(t.id));
    const buscaNormalizada = busca.trim().toLowerCase();
    const tagsFiltradas = buscaNormalizada
        ? tags.filter(t => t.nome.toLowerCase().includes(buscaNormalizada))
        : tags;

    // Só oferece "criar" quando a busca não bate (case-insensitive) com
    // nenhuma tag já existente — mesmo critério usado no combobox de
    // categoria de operação, pra não sugerir criar "Fiscal" quando "fiscal"
    // já existe (o backend rejeitaria com 422 de nome duplicado).
    const existeExata = tags.some(t => t.nome.trim().toLowerCase() === buscaNormalizada);
    const podeCriar = allowCreate && !!onCreateTag && buscaNormalizada !== '' && !existeExata;

    const alternar = (id: number) => {
        onChange(selectedIds.includes(id) ? selectedIds.filter(x => x !== id) : [...selectedIds, id]);
    };

    const handleCriar = async () => {
        if (!onCreateTag || !busca.trim()) return;
        setCriando(true);
        try {
            const cor = PALETA_SUGESTAO[tags.length % PALETA_SUGESTAO.length];
            const nova = await onCreateTag(busca.trim(), cor);
            if (nova) {
                onChange([...selectedIds, nova.id]);
                setBusca('');
            }
        } finally {
            setCriando(false);
        }
    };

    return (
        <div ref={containerRef} className={cn('relative', className)}>
            <button
                type="button"
                disabled={disabled}
                onClick={() => setAberto(v => !v)}
                className={cn(
                    'flex min-h-9 w-full flex-wrap items-center gap-1.5 rounded-md border border-input bg-card px-2.5 py-1.5 text-left text-sm transition-all',
                    aberto ? 'border-ring ring-[3px] ring-ring/50' : 'hover:border-muted-foreground/40',
                    disabled && 'cursor-not-allowed opacity-50'
                )}
            >
                {selecionadas.length === 0 ? (
                    <span className="flex items-center gap-1.5 text-muted-foreground">
                        <TagIcon size={14} /> {buttonLabel || placeholder}
                    </span>
                ) : (
                    selecionadas.map(t => <TagChip key={t.id} nome={t.nome} cor={t.cor} size="sm" />)
                )}
                <ChevronDown size={14} className={cn('ml-auto shrink-0 text-muted-foreground transition-transform', aberto && 'rotate-180')} />
            </button>

            {aberto && !disabled && (
                <div className="absolute z-50 mt-1 w-72 max-w-[90vw] overflow-hidden rounded-lg border border-border bg-card shadow-lg">
                    <div className="border-b border-border p-2">
                        <input
                            type="text"
                            autoFocus
                            value={busca}
                            onChange={(e) => setBusca(e.target.value)}
                            placeholder="Buscar ou criar tag..."
                            className="w-full rounded-md border border-input bg-transparent px-2.5 py-1.5 text-sm outline-none focus:border-ring focus:ring-[3px] focus:ring-ring/50"
                        />
                    </div>
                    <div className="max-h-56 overflow-y-auto p-1">
                        {tagsFiltradas.length === 0 && !podeCriar && (
                            <p className="px-3 py-3 text-center text-xs text-muted-foreground">Nenhuma tag encontrada</p>
                        )}
                        {tagsFiltradas.map(tag => {
                            const marcada = selectedIds.includes(tag.id);
                            return (
                                <button
                                    key={tag.id}
                                    type="button"
                                    onClick={() => alternar(tag.id)}
                                    className={cn(
                                        'flex w-full items-center gap-2 rounded-md px-2.5 py-2 text-left text-sm transition-colors hover:bg-muted',
                                        marcada && 'bg-primary/5'
                                    )}
                                >
                                    <span className={cn('flex size-4 shrink-0 items-center justify-center rounded border', marcada ? 'border-primary bg-primary text-primary-foreground' : 'border-input')}>
                                        {marcada && <Check size={11} />}
                                    </span>
                                    <TagChip nome={tag.nome} cor={tag.cor} size="sm" />
                                </button>
                            );
                        })}
                        {podeCriar && (
                            <button
                                type="button"
                                onClick={handleCriar}
                                disabled={criando}
                                className="flex w-full items-center gap-2 rounded-md px-2.5 py-2 text-left text-sm text-primary transition-colors hover:bg-primary/5 disabled:opacity-60"
                            >
                                {criando ? <Loader2 size={14} className="animate-spin" /> : <Plus size={14} />}
                                Criar tag "{busca.trim()}"
                            </button>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
};

export default TagsMultiSelect;
