import React, { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { Building2, Loader2, Plus, Search, User, UserPlus, X } from 'lucide-react';

import { Input } from '../../../components/ui/input';
import { Label } from '../../../components/ui/label';
import { Button } from '../../../components/ui/button';
import { cn } from '../../../lib/utils';
import { formatarDocumento, type TipoPessoa, type Titular, type TitularSelecao } from './types';

interface SeletorTitularProps {
    valor: TitularSelecao;
    onChange: (valor: TitularSelecao) => void;
    getToken: () => string | null;
    apiUrl: string;
    /**
     * `true` (padrão, uso no formulário de uma certidão): a ação "Criar parte"
     * chama `POST certidoes/titulares` na hora e resolve para `{modo:'parte'}`.
     * `false` (uso no lote): só marca `{modo:'novo', ...}` — quem chama decide
     * quando criar (o lote deduplica por documento/nome antes de criar).
     */
    criarNaHora?: boolean;
    label?: string;
    ajuda?: string;
    disabled?: boolean;
}

/**
 * Titular = uma Parte da empresa (D1 da spec). Busca por nome/documento em
 * `GET /empresa/partes` (mesmo endpoint que a tela de Partes usa) e, quando
 * nada casa, oferece criar uma parte nova via `POST /empresa/certidoes/titulares`
 * (endpoint dedicado do titular, reaproveita parte existente pelo documento).
 */
export const SeletorTitular: React.FC<SeletorTitularProps> = ({
    valor,
    onChange,
    getToken,
    apiUrl,
    criarNaHora = true,
    label = 'Titular',
    ajuda,
    disabled,
}) => {
    const [termo, setTermo] = useState('');
    const [resultados, setResultados] = useState<Titular[]>([]);
    const [buscando, setBuscando] = useState(false);
    const [aberto, setAberto] = useState(false);
    const [modoCriacao, setModoCriacao] = useState(false);
    const [criarNome, setCriarNome] = useState('');
    const [criarTipo, setCriarTipo] = useState<TipoPessoa>('pj');
    const [criarDocumento, setCriarDocumento] = useState('');
    const [criando, setCriando] = useState(false);
    const containerRef = useRef<HTMLDivElement>(null);

    const empresaAtiva = () => {
        try {
            return JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
        } catch {
            return {};
        }
    };

    useEffect(() => {
        if (termo.trim().length < 2) {
            setResultados([]);
            return;
        }
        const id = setTimeout(async () => {
            setBuscando(true);
            try {
                const ea = empresaAtiva();
                const params = new URLSearchParams({ search: termo.trim(), empresa_id: String(ea?.id ?? '') });
                const resp = await fetch(`${apiUrl}/empresa/partes?${params.toString()}`, {
                    headers: {
                        Authorization: `Bearer ${getToken()}`,
                        'Content-Type': 'application/json',
                    },
                });
                if (resp.ok) {
                    const data = await resp.json();
                    const lista = Array.isArray(data) ? data : (data.data || []);
                    // `Parte` não expõe um campo `nome` pronto — só
                    // `razao_social`/`nome_fantasia`, com prioridade conforme
                    // o tipo (mesma regra usada no módulo Societário).
                    const mapeado: Titular[] = lista.map((p: any) => ({
                        id: p.id,
                        nome: p.nome || (p.tipo === 'pf' ? (p.nome_fantasia || p.razao_social) : (p.razao_social || p.nome_fantasia)) || 'Sem nome',
                        documento: p.documento || null,
                        tipo: p.tipo || 'pj',
                    }));
                    setResultados(mapeado.slice(0, 20));
                } else {
                    setResultados([]);
                }
            } catch {
                setResultados([]);
            } finally {
                setBuscando(false);
            }
            setAberto(true);
            // eslint-disable-next-line react-hooks/exhaustive-deps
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

    const abrirCriacao = (nomeInicial = '', tipoInicial: TipoPessoa = 'pj', documentoInicial = '') => {
        setCriarNome(nomeInicial);
        setCriarTipo(tipoInicial);
        setCriarDocumento(documentoInicial);
        setModoCriacao(true);
        setAberto(false);
    };

    const confirmarCriacao = async () => {
        if (!criarNome.trim()) {
            toast.error('Informe o nome do titular');
            return;
        }
        if (!criarNaHora) {
            onChange({ modo: 'novo', nome: criarNome.trim(), tipo: criarTipo, documento: criarDocumento.trim() || null });
            setModoCriacao(false);
            setTermo('');
            return;
        }

        setCriando(true);
        try {
            const ea = empresaAtiva();
            const resp = await fetch(`${apiUrl}/empresa/certidoes/titulares?empresa_id=${ea?.id ?? ''}`, {
                method: 'POST',
                headers: {
                    Authorization: `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': String(ea?.id ?? ''),
                },
                body: JSON.stringify({
                    nome: criarNome.trim(),
                    tipo: criarTipo,
                    documento: criarDocumento.trim() || null,
                }),
            });
            const data = await resp.json();
            if (resp.ok && data.parte) {
                onChange({ modo: 'parte', parte: data.parte });
                setModoCriacao(false);
                setTermo('');
                toast.success(data.criada ? 'Parte criada e vinculada!' : 'Parte existente vinculada!');
            } else {
                toast.error(data.message || 'Erro ao criar parte');
            }
        } catch {
            toast.error('Erro de conexão ao criar parte');
        } finally {
            setCriando(false);
        }
    };

    // ── Titular já resolvido para uma Parte ──
    if (valor?.modo === 'parte') {
        const parte = valor.parte;
        return (
            <div>
                {label && <Label className="mb-1.5 block text-xs">{label}</Label>}
                <div className="flex items-center gap-2 rounded-md border border-border bg-muted/40 px-3 py-2">
                    {parte.tipo === 'pj' ? <Building2 className="size-4 shrink-0 text-muted-foreground" /> : <User className="size-4 shrink-0 text-muted-foreground" />}
                    <div className="min-w-0 flex-1">
                        <p className="line-clamp-3 text-[13px] font-medium leading-snug" title={parte.nome}>{parte.nome}</p>
                        <p className="truncate text-xs text-muted-foreground" title={formatarDocumento(parte.documento)}>{formatarDocumento(parte.documento)}</p>
                    </div>
                    {!disabled && (
                        <button type="button" onClick={() => { onChange(null); setTermo(''); }} className="rounded p-1 text-muted-foreground hover:bg-muted" aria-label="Trocar titular">
                            <X className="size-4" />
                        </button>
                    )}
                </div>
                {ajuda && <p className="mt-1 text-[11px] text-muted-foreground">{ajuda}</p>}
            </div>
        );
    }

    // ── Criação pendente ("Criar parte: NOME (documento)") ──
    if (valor?.modo === 'novo' && !modoCriacao) {
        return (
            <div>
                {label && <Label className="mb-1.5 block text-xs">{label}</Label>}
                <div className="flex items-center gap-2 rounded-md border border-dashed border-primary/40 bg-primary/5 px-3 py-2">
                    <UserPlus className="size-4 shrink-0 text-primary" />
                    <div className="min-w-0 flex-1">
                        <p className="line-clamp-2 text-sm font-medium leading-snug text-primary">Criar parte: {valor.nome}</p>
                        <p className="truncate text-xs text-muted-foreground">{formatarDocumento(valor.documento)} · {valor.tipo === 'pj' ? 'Pessoa jurídica' : 'Pessoa física'}</p>
                    </div>
                    {!disabled && (
                        <div className="flex shrink-0 items-center gap-1">
                            <button type="button" onClick={() => abrirCriacao(valor.nome, valor.tipo, valor.documento || '')} className="rounded p-1 text-xs font-medium text-primary hover:bg-primary/10" aria-label="Editar dados">
                                Editar
                            </button>
                            <button type="button" onClick={() => { onChange(null); setTermo(''); }} className="rounded p-1 text-muted-foreground hover:bg-muted" aria-label="Remover">
                                <X className="size-4" />
                            </button>
                        </div>
                    )}
                </div>
                {!disabled && (
                    <button
                        type="button"
                        onClick={() => { onChange(null); setTermo(''); setAberto(false); }}
                        className="mt-1 text-[11px] font-medium text-muted-foreground underline-offset-2 hover:text-primary hover:underline"
                    >
                        Buscar parte existente em vez disso
                    </button>
                )}
                {ajuda && <p className="mt-1 text-[11px] text-muted-foreground">{ajuda}</p>}
            </div>
        );
    }

    // ── Mini formulário de criação ──
    if (modoCriacao) {
        return (
            <div>
                {label && <Label className="mb-1.5 block text-xs">{label}</Label>}
                <div className="space-y-2 rounded-md border border-border bg-muted/30 p-3">
                    <Input value={criarNome} onChange={e => setCriarNome(e.target.value)} placeholder="Nome / razão social *" autoFocus />
                    <div className="flex items-center gap-2">
                        {(['pj', 'pf'] as TipoPessoa[]).map(t => (
                            <button
                                key={t}
                                type="button"
                                onClick={() => setCriarTipo(t)}
                                className={cn(
                                    'rounded-md border px-3 py-1 text-xs font-semibold transition-colors',
                                    criarTipo === t ? 'border-primary bg-primary/10 text-primary' : 'border-border text-muted-foreground hover:bg-muted'
                                )}
                            >
                                {t === 'pj' ? 'Pessoa jurídica' : 'Pessoa física'}
                            </button>
                        ))}
                    </div>
                    <Input value={criarDocumento} onChange={e => setCriarDocumento(e.target.value)} placeholder={criarTipo === 'pj' ? 'CNPJ (opcional)' : 'CPF (opcional)'} />
                    <div className="flex gap-2">
                        <Button size="sm" onClick={confirmarCriacao} disabled={criando || !criarNome.trim()}>
                            {criando ? <Loader2 size={14} className="animate-spin" /> : <Plus size={14} />}
                            {criarNaHora ? 'Criar parte' : 'Usar este titular'}
                        </Button>
                        <Button size="sm" variant="ghost" onClick={() => setModoCriacao(false)} disabled={criando}>
                            Cancelar
                        </Button>
                    </div>
                </div>
            </div>
        );
    }

    // ── Busca ──
    return (
        <div ref={containerRef} className="relative">
            {label && <Label className="mb-1.5 block text-xs">{label}</Label>}
            <div className="relative">
                <Search className="absolute left-2.5 top-2.5 size-4 text-muted-foreground" />
                <Input
                    value={termo}
                    onChange={e => setTermo(e.target.value)}
                    onFocus={() => resultados.length > 0 && setAberto(true)}
                    placeholder="Buscar por nome ou documento…"
                    className="pl-8"
                    disabled={disabled}
                />
                {buscando && <Loader2 className="absolute right-2.5 top-2.5 size-4 animate-spin text-muted-foreground" />}
            </div>
            {ajuda && <p className="mt-1 text-[11px] text-muted-foreground">{ajuda}</p>}

            {aberto && resultados.length > 0 && (
                <div className="absolute z-50 mt-1 max-h-60 w-full overflow-y-auto rounded-md border border-border bg-popover shadow-md">
                    {resultados.map(parte => (
                        <button
                            key={parte.id}
                            type="button"
                            onClick={() => { onChange({ modo: 'parte', parte }); setAberto(false); setTermo(''); }}
                            className="flex w-full items-center gap-2 px-3 py-2 text-left hover:bg-muted"
                        >
                            {parte.tipo === 'pj' ? <Building2 className="size-4 shrink-0 text-muted-foreground" /> : <User className="size-4 shrink-0 text-muted-foreground" />}
                            <div className="min-w-0 flex-1">
                                <p className="truncate text-sm">{parte.nome}</p>
                                <p className="truncate text-xs text-muted-foreground">{formatarDocumento(parte.documento)}</p>
                            </div>
                        </button>
                    ))}
                </div>
            )}
            {aberto && !buscando && termo.trim().length >= 2 && resultados.length === 0 && (
                <div className="absolute z-50 mt-1 w-full rounded-md border border-border bg-popover p-3 text-xs text-muted-foreground shadow-md">
                    Nenhuma parte encontrada.
                </div>
            )}
            {!disabled && (
                <button
                    type="button"
                    onClick={() => abrirCriacao(termo.trim())}
                    className="mt-1.5 flex items-center gap-1 text-xs font-medium text-primary hover:underline"
                >
                    <Plus size={12} /> Criar parte
                </button>
            )}
        </div>
    );
};

export default SeletorTitular;
