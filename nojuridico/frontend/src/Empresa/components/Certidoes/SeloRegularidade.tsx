import React from 'react';
import { AlertOctagon, AlertTriangle, CheckCircle2 } from 'lucide-react';
import { cn } from '../../../lib/utils';
import { REGULARIDADE_LABELS, REGULARIDADE_TONE, type Regularidade } from './types';

const ICONE: Record<Regularidade, React.ComponentType<{ className?: string }>> = {
    regular: CheckCircle2,
    atencao: AlertTriangle,
    irregular: AlertOctagon,
};

interface SeloRegularidadeProps {
    regularidade: Regularidade;
    /** `sm` para chips em listas/matriz; `lg` para o cabeçalho do dossiê. */
    size?: 'sm' | 'lg';
    className?: string;
}

/**
 * Selo de regularidade da empresa (C4) — sempre cor + ícone + texto, nunca só
 * cor, para não depender de percepção de cor (acessibilidade). Usado no
 * painel (linha da empresa), na matriz (não — lá é por célula/tipo) e no
 * cabeçalho do dossiê.
 */
export const SeloRegularidade: React.FC<SeloRegularidadeProps> = ({ regularidade, size = 'sm', className }) => {
    const Icone = ICONE[regularidade];
    return (
        <span
            className={cn(
                'inline-flex items-center gap-1.5 rounded-full border font-semibold',
                REGULARIDADE_TONE[regularidade],
                size === 'lg' ? 'px-3.5 py-1.5 text-sm' : 'px-2.5 py-1 text-xs',
                className
            )}
        >
            <Icone className={size === 'lg' ? 'size-4' : 'size-3.5'} />
            {REGULARIDADE_LABELS[regularidade]}
        </span>
    );
};

export default SeloRegularidade;
