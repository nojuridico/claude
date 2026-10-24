import React, { useRef, useState } from 'react';
import { Building2, FileX2, User } from 'lucide-react';
import { Card } from '../../../components/ui/card';
import { cn } from '../../../lib/utils';
import { MarcadorSituacao, tooltipDaCelula } from './MarcadorSituacao';
import { abreviarTipoCertidao, formatarDocumento, SITUACAO_LABELS, type MatrizResponse, type Situacao } from './types';

interface MatrizRegularidadeProps {
    dados: MatrizResponse;
    onAbrirCertidao: (certidaoId: number) => void;
    onAdicionar: (parteId: number, tipoId: number) => void;
    onAbrirDossie: (parteId: number) => void;
}

/** Legenda dos marcadores da matriz — os MESMOS marcadores usados nas células
 * (T1), pra quem lê a matriz impressa/projetada entender sem precisar clicar. */
const LEGENDA: { situacao: Situacao }[] = [
    { situacao: 'valida' },
    { situacao: 'vencendo' },
    { situacao: 'vencida' },
    { situacao: 'faltando' },
];

/**
 * T1 — matriz empresas × tipos exigidos: a visão que o escritório imprime ou
 * mostra em reunião. Primeira coluna (empresa) fixa e com sombra ao rolar; o
 * resto rola na horizontal. Cada célula é um marcador de status acessível
 * (cor + ícone + tooltip) que abre a certidão ou, quando falta, oferece
 * "Adicionar". Linha e coluna sob o mouse ganham destaque, pra ler a matriz
 * como uma tabela mesmo com muitas colunas.
 */
export const MatrizRegularidade: React.FC<MatrizRegularidadeProps> = ({ dados, onAbrirCertidao, onAdicionar, onAbrirDossie }) => {
    const { tipos, linhas } = dados;
    const [rolado, setRolado] = useState(false);
    const [colunaEmFoco, setColunaEmFoco] = useState<number | null>(null);
    const scrollRef = useRef<HTMLDivElement>(null);

    if (linhas.length === 0) {
        return (
            <Card className="shadow-none">
                <div className="flex flex-col items-center gap-2 p-12 text-center">
                    <FileX2 className="text-muted-foreground/30" size={40} />
                    <p className="font-medium text-muted-foreground">Nenhuma empresa com certidões ainda</p>
                    <p className="text-sm text-muted-foreground">A matriz aparece aqui conforme certidões forem cadastradas com um titular.</p>
                </div>
            </Card>
        );
    }

    if (tipos.length === 0) {
        return (
            <Card className="shadow-none">
                <div className="p-12 text-center text-sm text-muted-foreground">
                    Nenhum tipo de certidão marcado como "exigida" no catálogo — a matriz mostra só os tipos exigidos.
                </div>
            </Card>
        );
    }

    return (
        <div className="space-y-3">
            {/* Legenda — mesmos marcadores das células. "Positiva" usa o
                marcador de destaque (não a cor de "válida") porque é
                pendência mesmo com o prazo em dia — nunca "parece regular". */}
            <div className="flex flex-wrap items-center gap-x-4 gap-y-1.5 px-1 text-xs text-muted-foreground">
                {LEGENDA.map(l => (
                    <span key={l.situacao} className="inline-flex items-center gap-1.5">
                        <MarcadorSituacao situacao={l.situacao} variant="dot" />
                        {SITUACAO_LABELS[l.situacao]}
                    </span>
                ))}
                <span className="inline-flex items-center gap-1.5">
                    <MarcadorSituacao situacao="valida" resultado="positiva" variant="dot" />
                    Positiva — pendência, mesmo em dia
                </span>
            </div>

            <Card className="shadow-none overflow-hidden py-0">
                <div
                    ref={scrollRef}
                    onScroll={(e) => setRolado(e.currentTarget.scrollLeft > 0)}
                    className="overflow-x-auto"
                >
                    <table className="w-full border-collapse text-sm">
                        <thead>
                            <tr className="border-b border-border bg-muted/30">
                                <th
                                    className={cn(
                                        'sticky left-0 z-10 w-[300px] min-w-[300px] max-w-[300px] border-r border-border bg-muted/30 px-4 py-2.5 text-left text-[10px] font-semibold uppercase tracking-wide text-muted-foreground transition-shadow',
                                        rolado && 'shadow-[4px_0_6px_-4px_rgba(0,0,0,0.18)]'
                                    )}
                                >
                                    Empresa
                                </th>
                                {tipos.map(tipo => (
                                    <th
                                        key={tipo.id}
                                        title={tipo.nome}
                                        onMouseEnter={() => setColunaEmFoco(tipo.id)}
                                        onMouseLeave={() => setColunaEmFoco(null)}
                                        className={cn(
                                            'w-[96px] min-w-[96px] px-1.5 py-2.5 text-center text-[10px] font-semibold leading-tight tracking-wide text-muted-foreground transition-colors',
                                            colunaEmFoco === tipo.id && 'bg-muted/60 text-foreground'
                                        )}
                                    >
                                        <span className="line-clamp-2">{abreviarTipoCertidao(tipo.nome)}</span>
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border">
                            {linhas.map((linha, idx) => (
                                <tr
                                    key={linha.parte.id}
                                    className={cn('group/row transition-colors hover:bg-muted/40', idx % 2 === 1 && 'bg-muted/15')}
                                >
                                    <td
                                        className={cn(
                                            'sticky left-0 z-10 w-[300px] min-w-[300px] max-w-[300px] border-r border-border bg-card px-4 py-2.5 transition-shadow group-hover/row:bg-muted/40',
                                            idx % 2 === 1 && 'bg-muted/15',
                                            rolado && 'shadow-[4px_0_6px_-4px_rgba(0,0,0,0.18)]'
                                        )}
                                    >
                                        <button
                                            type="button"
                                            onClick={() => onAbrirDossie(linha.parte.id)}
                                            className="flex w-full items-start gap-2 text-left hover:text-primary"
                                        >
                                            {linha.parte.tipo === 'pj' ? (
                                                <Building2 size={14} className="mt-0.5 shrink-0 text-muted-foreground" />
                                            ) : (
                                                <User size={14} className="mt-0.5 shrink-0 text-muted-foreground" />
                                            )}
                                            <span className="min-w-0">
                                                <span className="line-clamp-2 block text-sm font-semibold leading-tight" title={linha.parte.nome}>
                                                    {linha.parte.nome}
                                                </span>
                                                <span className="block truncate text-[11px] text-muted-foreground">{formatarDocumento(linha.parte.documento)}</span>
                                            </span>
                                        </button>
                                    </td>
                                    {tipos.map(tipo => {
                                        const celula = linha.celulas[tipo.id];
                                        return (
                                            <td
                                                key={tipo.id}
                                                onMouseEnter={() => setColunaEmFoco(tipo.id)}
                                                onMouseLeave={() => setColunaEmFoco(null)}
                                                className={cn('px-1.5 py-2 text-center transition-colors', colunaEmFoco === tipo.id && 'bg-muted/60')}
                                            >
                                                {celula ? (
                                                    <MarcadorSituacao
                                                        variant="dot"
                                                        situacao={celula.situacao}
                                                        dias={celula.dias}
                                                        resultado={celula.resultado}
                                                        tooltip={tooltipDaCelula(tipo.nome, celula)}
                                                        onClick={
                                                            celula.certidao_id
                                                                ? () => onAbrirCertidao(celula.certidao_id as number)
                                                                : () => onAdicionar(linha.parte.id, tipo.id)
                                                        }
                                                    />
                                                ) : (
                                                    <span className={cn('inline-flex size-7 items-center justify-center rounded-md border border-border bg-muted text-muted-foreground/50')}>
                                                        —
                                                    </span>
                                                )}
                                            </td>
                                        );
                                    })}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </Card>
        </div>
    );
};

export default MatrizRegularidade;
