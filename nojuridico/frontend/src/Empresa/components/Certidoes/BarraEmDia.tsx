import React from 'react';
import { cn } from '../../../lib/utils';
import type { Regularidade } from './types';

interface BarraEmDiaProps {
    emDia: number;
    total: number;
    regularidade: Regularidade;
    className?: string;
}

const BARRA_TONE: Record<Regularidade, string> = {
    regular: 'bg-success',
    atencao: 'bg-warning',
    irregular: 'bg-destructive',
};

/**
 * Barra "X de Y em dia" (T1) — proporção de tipos exigidos válidos/vencendo
 * sobre o total exigido, colorida conforme a regularidade da empresa. O
 * texto sempre acompanha a barra (nunca só a cor comunica o número).
 */
export const BarraEmDia: React.FC<BarraEmDiaProps> = ({ emDia, total, regularidade, className }) => {
    const pct = total > 0 ? Math.round((emDia / total) * 100) : 0;
    return (
        <div className={cn('w-full min-w-[120px]', className)}>
            <div className="mb-1 flex items-center justify-between gap-2 text-xs">
                <span className="font-medium text-foreground">
                    {emDia} de {total} em dia
                </span>
                <span className="text-muted-foreground">{pct}%</span>
            </div>
            <div className="h-1.5 w-full overflow-hidden rounded-full bg-muted">
                <div className={cn('h-full rounded-full transition-all', BARRA_TONE[regularidade])} style={{ width: `${pct}%` }} />
            </div>
        </div>
    );
};

export default BarraEmDia;
