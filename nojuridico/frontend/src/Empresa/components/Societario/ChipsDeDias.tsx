import React, { useState } from 'react';
import { Plus, X } from 'lucide-react';

import { Button } from '../../../components/ui/button';
import { Input } from '../../../components/ui/input';
import { cn } from '../../../lib/utils';

/**
 * O teto que os dois `Request` do backend validam (`RegraRequest::MAX_ALERTAS`,
 * reusado por `ObrigacaoRequest`). Espelhado aqui pelo mesmo motivo que a faixa
 * e a ausência de repetidos já eram: descobrir o limite no 422 do salvamento é
 * descobrir tarde.
 */
const MAXIMO_DE_CHIPS = 10;

interface ChipsDeDiasProps {
    /** `null` = sem override; a tela mostra os `sugeridos` apagados. */
    valor: number[] | null;
    onChange: (valor: number[] | null) => void;
    /** A cascata resolvida do backend — o que vale enquanto não há override. */
    sugeridos: number[];
    minimo: number;
    maximo: number;
    /** Sem isto, o campo só exibe. */
    editavel?: boolean;
    ajuda?: string;
}

/**
 * Os limiares de alerta como chips: cada número é "avise N dias antes".
 *
 * A lista **vazia é recusada pelo backend** (422) porque `[]` parece desligar
 * os alertas e não desliga — quem quer voltar ao padrão manda `null`. Por isso
 * remover o último chip aqui não deixa uma lista vazia: volta a `null`, que é
 * o que o usuário quis dizer.
 *
 * As faixas continuam sendo parâmetro (o componente não deve saber de qual
 * formulário veio), mas hoje os dois chamadores passam a MESMA faixa: a Tarefa 4
 * unificou `ObrigacaoRequest` nas constantes de `RegraRequest` (1..365, no
 * máximo 10 limiares). Quem mudar um dos lados tem de mudar os dois `Request` e
 * as duas chamadas daqui.
 */
export const ChipsDeDias: React.FC<ChipsDeDiasProps> = ({
    valor,
    onChange,
    sugeridos,
    minimo,
    maximo,
    editavel = true,
    ajuda,
}) => {
    const [novo, setNovo] = useState('');
    const [erro, setErro] = useState<string | null>(null);

    const lista = valor ?? [];
    const usandoPadrao = valor === null;
    const mostrados = usandoPadrao ? sugeridos : lista;

    const acrescentar = () => {
        const numero = Number(novo);
        if (!novo.trim() || !Number.isInteger(numero)) {
            setErro('Informe um número inteiro de dias.');
            return;
        }
        if (numero < minimo || numero > maximo) {
            setErro(`O valor precisa estar entre ${minimo} e ${maximo} dias.`);
            return;
        }
        if (lista.includes(numero)) {
            setErro('Esse limiar já está na lista.');
            return;
        }
        if (lista.length >= MAXIMO_DE_CHIPS) {
            setErro(`No máximo ${MAXIMO_DE_CHIPS} limiares — remova um para acrescentar outro.`);
            return;
        }
        // Decrescente: é a ordem em que os avisos acontecem (90 antes de 5), e
        // é a mesma que o backend grava ao normalizar.
        onChange([...lista, numero].sort((a, b) => b - a));
        setNovo('');
        setErro(null);
    };

    const remover = (dia: number) => {
        const restante = lista.filter((d) => d !== dia);
        // Lista vazia volta a `null` — ver o comentário do topo.
        onChange(restante.length === 0 ? null : restante);
    };

    return (
        <div className="space-y-2">
            <div className="flex flex-wrap items-center gap-1.5">
                {mostrados.length === 0 ? (
                    <span className="text-xs text-muted-foreground">Nenhum limiar.</span>
                ) : (
                    mostrados.map((dia) => (
                        <span
                            key={dia}
                            className={cn(
                                'inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-xs',
                                usandoPadrao
                                    ? 'border-dashed border-border text-muted-foreground'
                                    : 'border-primary/30 bg-primary/5 text-primary'
                            )}
                        >
                            {dia} {dia === 1 ? 'dia' : 'dias'}
                            {editavel && !usandoPadrao && (
                                <button type="button" onClick={() => remover(dia)} title={`Remover ${dia} dias`}>
                                    <X className="size-3" />
                                </button>
                            )}
                        </span>
                    ))
                )}
                {usandoPadrao && <span className="text-[11px] text-muted-foreground">(padrão herdado)</span>}
            </div>

            {editavel && (
                <div className="flex items-center gap-2">
                    <Input
                        type="number"
                        className="h-8 w-28"
                        min={minimo}
                        max={maximo}
                        placeholder="dias"
                        disabled={lista.length >= MAXIMO_DE_CHIPS}
                        value={novo}
                        onChange={(e) => { setNovo(e.target.value); setErro(null); }}
                        onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); acrescentar(); } }}
                    />
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={lista.length >= MAXIMO_DE_CHIPS}
                        onClick={acrescentar}
                        title={lista.length >= MAXIMO_DE_CHIPS ? `Máximo de ${MAXIMO_DE_CHIPS} limiares.` : undefined}
                    >
                        <Plus className="mr-1 size-3.5" /> Acrescentar
                    </Button>
                    {!usandoPadrao && (
                        <Button type="button" variant="ghost" size="sm" onClick={() => { onChange(null); setErro(null); }}>
                            Voltar ao padrão
                        </Button>
                    )}
                </div>
            )}

            {erro && <p className="text-[11px] text-destructive">{erro}</p>}
            {ajuda && !erro && <p className="text-[11px] text-muted-foreground">{ajuda}</p>}
        </div>
    );
};

export default ChipsDeDias;
