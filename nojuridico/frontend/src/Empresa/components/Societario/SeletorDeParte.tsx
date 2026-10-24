import React, { useEffect, useRef, useState } from 'react';
import { Building2, Loader2, Search, User, X } from 'lucide-react';

import { Input } from '../../../components/ui/input';
import { Label } from '../../../components/ui/label';
import { cn } from '../../../lib/utils';
import { buscarPartes, mascararDocumento, nomeDaParte, type ParteDaEmpresa } from '../../services/societarioApi';

interface SeletorDeParteProps {
    rotulo: string;
    /** A parte escolhida (o pai guarda o objeto para exibir o nome depois de salvar). */
    valor: ParteDaEmpresa | null;
    onChange: (parte: ParteDaEmpresa | null) => void;
    /** Ids que não podem ser escolhidos — ex.: a Parte da própria sociedade (autoparticipação). */
    bloquear?: number[];
    /**
     * Por que cada id está bloqueado, para a linha dizer o motivo certo. Uma
     * lista pode bloquear por mais de uma razão ao mesmo tempo (a própria
     * sociedade **e** quem já ocupa outra linha do quadro).
     */
    motivoDoBloqueio?: Record<number, string>;
    ajuda?: string;
}

/**
 * Busca de Parte por nome ou documento — a base de pessoas do societário é o
 * cadastro de Partes (decisão 2 da spec), então sócios e administradores são
 * escolhidos aqui, nunca digitados.
 *
 * Não filtra por tipo: sócio pode ser PF ou PJ (inclusive a Parte de outra
 * sociedade, critério 4), e administrador é normalmente PF mas o backend não
 * proíbe PJ.
 */
export const SeletorDeParte: React.FC<SeletorDeParteProps> = ({ rotulo, valor, onChange, bloquear = [], motivoDoBloqueio, ajuda }) => {
    const [termo, setTermo] = useState('');
    const [resultados, setResultados] = useState<ParteDaEmpresa[]>([]);
    const [buscando, setBuscando] = useState(false);
    const [aberto, setAberto] = useState(false);
    const containerRef = useRef<HTMLDivElement>(null);

    // Debounce simples: a rota de partes devolve a lista inteira da empresa e
    // não há por que consultá-la a cada tecla.
    useEffect(() => {
        if (termo.trim().length < 2) {
            setResultados([]);
            return;
        }
        const id = setTimeout(async () => {
            setBuscando(true);
            try {
                const partes = await buscarPartes(termo.trim());
                setResultados(partes.slice(0, 20));
                setAberto(true);
            } catch {
                setResultados([]);
            } finally {
                setBuscando(false);
            }
        }, 350);
        return () => clearTimeout(id);
    }, [termo]);

    useEffect(() => {
        if (!aberto) return;
        const fora = (e: MouseEvent) => {
            if (containerRef.current && !containerRef.current.contains(e.target as Node)) setAberto(false);
        };
        document.addEventListener('mousedown', fora);
        return () => document.removeEventListener('mousedown', fora);
    }, [aberto]);

    if (valor) {
        return (
            <div>
                <Label className="mb-1.5 block text-xs">{rotulo}</Label>
                <div className="flex items-center gap-2 rounded-md border border-border bg-muted/40 px-3 py-2">
                    {valor.tipo === 'pj' ? <Building2 className="size-4 shrink-0 text-muted-foreground" /> : <User className="size-4 shrink-0 text-muted-foreground" />}
                    <div className="min-w-0 flex-1">
                        <p className="truncate text-sm font-medium">{nomeDaParte(valor)}</p>
                        <p className="truncate text-xs text-muted-foreground">{mascararDocumento(valor.documento)}</p>
                    </div>
                    <button type="button" onClick={() => { onChange(null); setTermo(''); }} className="rounded p-1 text-muted-foreground hover:bg-muted" aria-label="Trocar parte">
                        <X className="size-4" />
                    </button>
                </div>
            </div>
        );
    }

    return (
        <div ref={containerRef} className="relative">
            <Label className="mb-1.5 block text-xs">{rotulo}</Label>
            <div className="relative">
                <Search className="absolute left-2.5 top-2.5 size-4 text-muted-foreground" />
                <Input
                    value={termo}
                    onChange={(e) => setTermo(e.target.value)}
                    onFocus={() => resultados.length > 0 && setAberto(true)}
                    placeholder="Buscar por nome ou documento…"
                    className="pl-8"
                />
                {buscando && <Loader2 className="absolute right-2.5 top-2.5 size-4 animate-spin text-muted-foreground" />}
            </div>
            {ajuda && <p className="mt-1 text-[11px] text-muted-foreground">{ajuda}</p>}

            {aberto && resultados.length > 0 && (
                <div className="absolute z-50 mt-1 max-h-60 w-full overflow-y-auto rounded-md border border-border bg-popover shadow-md">
                    {resultados.map((parte) => {
                        const bloqueada = bloquear.includes(parte.id);
                        return (
                            <button
                                key={parte.id}
                                type="button"
                                disabled={bloqueada}
                                onClick={() => { onChange(parte); setAberto(false); setTermo(''); }}
                                className={cn(
                                    'flex w-full items-center gap-2 px-3 py-2 text-left hover:bg-muted',
                                    bloqueada && 'cursor-not-allowed opacity-50 hover:bg-transparent'
                                )}
                            >
                                {parte.tipo === 'pj' ? <Building2 className="size-4 shrink-0 text-muted-foreground" /> : <User className="size-4 shrink-0 text-muted-foreground" />}
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-sm">{nomeDaParte(parte)}</p>
                                    <p className="truncate text-xs text-muted-foreground">
                                        {mascararDocumento(parte.documento)}
                                        {bloqueada ? ` · ${motivoDoBloqueio?.[parte.id] ?? 'indisponível'}` : ''}
                                    </p>
                                </div>
                            </button>
                        );
                    })}
                </div>
            )}
            {aberto && !buscando && termo.trim().length >= 2 && resultados.length === 0 && (
                <div className="absolute z-50 mt-1 w-full rounded-md border border-border bg-popover p-3 text-xs text-muted-foreground shadow-md">
                    Nenhuma parte encontrada. Cadastre-a em Partes antes de vinculá-la.
                </div>
            )}
        </div>
    );
};

export default SeletorDeParte;
