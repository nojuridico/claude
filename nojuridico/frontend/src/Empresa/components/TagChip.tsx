import React from 'react';
import { X } from 'lucide-react';
import { cn } from '../../lib/utils';

/**
 * Luminância relativa (fórmula do WCAG 2.0) a partir de um hex `#RRGGBB`.
 * Decide se o texto do chip vai em branco ou em quase-preto — sem isso uma
 * tag amarela (`#F4D03F`) com texto branco fixo fica ilegível.
 */
function luminanciaRelativa(hex: string): number {
    const normalizado = hex.replace('#', '');
    const valido = /^[0-9a-fA-F]{6}$/.test(normalizado) ? normalizado : '6366F1';
    const [r, g, b] = [0, 2, 4].map((offset) => {
        const canal = parseInt(valido.slice(offset, offset + 2), 16) / 255;
        return canal <= 0.03928 ? canal / 12.92 : Math.pow((canal + 0.055) / 1.055, 2.4);
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/** Branco sobre cores escuras, quase-preto sobre cores claras — limiar padrão do WCAG (~0.179 de contraste 4.5:1 aproximado por luminância). */
export function corDeTextoParaContraste(corFundo: string): string {
    return luminanciaRelativa(corFundo) > 0.45 ? '#1F2937' : '#FFFFFF';
}

interface TagChipProps {
    nome: string;
    cor: string;
    /** Tamanho do chip — `sm` para dentro de linhas de tabela densas, `md` (padrão) para o resto. */
    size?: 'sm' | 'md';
    /** Quando informado, mostra um "x" que chama esta função (usado no seletor, não na exibição pura). */
    onRemover?: () => void;
    className?: string;
}

/**
 * Chip colorido de exibição de uma tag — o componente de EXIBIÇÃO citado no
 * pedido do cliente ("tags personalizáveis"). Usado tanto sozinho (linha de
 * documento/procuração/notificação) quanto dentro do TagsMultiSelect (com o
 * "x" de remoção).
 */
const TagChip: React.FC<TagChipProps> = ({ nome, cor, size = 'md', onRemover, className }) => {
    const corTexto = corDeTextoParaContraste(cor);

    return (
        <span
            className={cn(
                'inline-flex max-w-full items-center gap-1 rounded-full font-semibold leading-none',
                size === 'sm' ? 'px-2 py-1 text-[10px]' : 'px-2.5 py-1 text-xs',
                className
            )}
            style={{ backgroundColor: cor, color: corTexto }}
            title={nome}
        >
            <span className="truncate">{nome}</span>
            {onRemover && (
                <button
                    type="button"
                    onClick={(e) => { e.stopPropagation(); onRemover(); }}
                    className="shrink-0 rounded-full opacity-80 hover:opacity-100"
                    style={{ color: corTexto }}
                    aria-label={`Remover tag ${nome}`}
                >
                    <X size={size === 'sm' ? 10 : 12} />
                </button>
            )}
        </span>
    );
};

export default TagChip;
