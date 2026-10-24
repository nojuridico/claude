import React from 'react';
import { AlertTriangle, Ban, CircleAlert, CircleDashed, Plus } from 'lucide-react';
import { CheckCircle2 } from 'lucide-react';
import { Tooltip, TooltipContent, TooltipTrigger } from '../../../components/ui/tooltip';
import { cn } from '../../../lib/utils';
import { SITUACAO_LABELS, SITUACAO_TONE, type CelulaMatriz, type Resultado, type Situacao } from './types';

const ICONE: Record<Situacao, React.ComponentType<{ className?: string }>> = {
    valida: CheckCircle2,
    vencendo: AlertTriangle,
    vencida: Ban,
    faltando: CircleDashed,
};

/** Tom + ícone do marcador "Positiva" (prevalece sobre "Válida" — C4). */
const TOM_POSITIVA = 'border-destructive/30 bg-destructive/10 text-destructive';

interface MarcadorSituacaoProps {
    situacao: Situacao;
    /** Dias até vencer/desde que venceu — mostrado junto ao rótulo quando presente. */
    dias?: number | null;
    /**
     * Resultado desta certidão (C2). Uma "positiva" pura é sempre pendência —
     * prevalece sobre "válida" (vira o marcador destrutivo "Positiva") mesmo
     * com o prazo em dia; se já está vencendo/vencida, o marcador de prazo
     * continua no comando e a positiva só reforça o tooltip. "Positiva com
     * efeito de negativa" conta como válida (o efeito jurídico é de
     * negativa) — sem mudar o marcador, só o tooltip explica.
     */
    resultado?: Resultado | null;
    /** `full`: pílula com texto (checklist do dossiê). `dot`: só o marcador compacto (célula da matriz). */
    variant?: 'full' | 'dot';
    onClick?: () => void;
    className?: string;
    tooltip?: string;
}

/**
 * Marcador de situação de uma certidão vigente ou de um tipo faltando (C4) —
 * cor + ícone + texto sempre juntos. Usado na matriz (variant "dot", clicável)
 * e no checklist do dossiê (variant "full").
 */
export const MarcadorSituacao: React.FC<MarcadorSituacaoProps> = ({ situacao, dias, resultado, variant = 'full', onClick, className, tooltip }) => {
    // Positiva pura só assume o lugar do marcador quando a certidão está
    // "válida" pelo prazo — do contrário o alerta de prazo (vencendo/vencida)
    // já é o mais grave e continua no comando.
    const positivaPrevalece = resultado === 'positiva' && situacao === 'valida';

    const Icone = positivaPrevalece ? CircleAlert : ICONE[situacao];
    const tone = positivaPrevalece ? TOM_POSITIVA : SITUACAO_TONE[situacao];
    // Dias restantes/atrasados só fazem sentido perto do vencimento — o resto
    // (válida, faltando, positiva) já é auto-explicativo pelo ícone + cor.
    const mostrarDias = !positivaPrevalece && dias != null && (situacao === 'vencendo' || situacao === 'vencida');
    const rotuloBase = positivaPrevalece ? 'Positiva' : SITUACAO_LABELS[situacao];
    const rotulo = rotuloBase + (mostrarDias ? ` · ${Math.abs(dias as number)}d` : '');
    // "Faltando" clicável continua com o MESMO marcador da legenda (círculo
    // tracejado) — o "+" só aparece como dica no hover/foco, nunca substitui o
    // ícone (senão a célula vira um "+" nu, indistinguível de "adicionar em
    // qualquer coisa").
    const ofereceAdicionar = situacao === 'faltando' && !!onClick;

    const conteudo =
        variant === 'dot' ? (
            <span
                className={cn(
                    'group relative inline-flex h-7 items-center justify-center gap-0.5 rounded-md border px-1 text-[10px] font-semibold',
                    mostrarDias ? 'min-w-[32px]' : 'w-7',
                    tone,
                    onClick && 'cursor-pointer transition-transform hover:scale-105',
                    className
                )}
            >
                <Icone className={cn('size-3.5 shrink-0', ofereceAdicionar && 'transition-opacity group-hover:opacity-0 group-focus-visible:opacity-0')} />
                {mostrarDias && <span className="leading-none">{Math.abs(dias as number)}d</span>}
                {ofereceAdicionar && (
                    <Plus className="absolute size-3.5 opacity-0 transition-opacity group-hover:opacity-100 group-focus-visible:opacity-100" />
                )}
            </span>
        ) : (
            <span
                className={cn(
                    'inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium',
                    tone,
                    onClick && 'cursor-pointer hover:opacity-80',
                    className
                )}
            >
                <Icone className="size-3.5 shrink-0" />
                {rotulo}
            </span>
        );

    const elemento = onClick ? (
        <button type="button" onClick={onClick} aria-label={tooltip || rotulo} className="focus:outline-none focus-visible:ring-2 focus-visible:ring-ring rounded-md">
            {conteudo}
        </button>
    ) : conteudo;

    if (!tooltip) return elemento;

    return (
        <Tooltip>
            <TooltipTrigger asChild>{elemento}</TooltipTrigger>
            <TooltipContent>{tooltip}</TooltipContent>
        </Tooltip>
    );
};

/** Deriva o texto de tooltip padrão de uma célula da matriz. */
export const tooltipDaCelula = (nomeTipo: string, celula: CelulaMatriz | undefined): string => {
    if (!celula) return nomeTipo;
    if (celula.resultado === 'positiva' && celula.situacao === 'valida') {
        return `${nomeTipo} · Positiva — pendência mesmo com o prazo em dia`;
    }
    const partes = [nomeTipo, SITUACAO_LABELS[celula.situacao]];
    if (celula.data_vencimento) partes.push(new Date(celula.data_vencimento).toLocaleDateString('pt-BR'));
    if (celula.resultado === 'positiva') partes.push('positiva');
    if (celula.resultado === 'positiva_efeito_negativa') partes.push('positiva com efeito de negativa — conta como válida');
    return partes.join(' · ');
};

export default MarcadorSituacao;
