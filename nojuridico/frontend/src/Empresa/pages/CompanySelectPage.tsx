import React, { useEffect, useMemo, useRef, useState } from 'react';
import { useEmpresaAuth } from '../components/EmpresaAuthContext';
import { Building2, ChevronRight, LogOut, Lock, Search, CornerDownLeft, ArrowUpDown } from 'lucide-react';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface Empresa {
    id: number;
    razao_social: string;
    nome_fantasia?: string;
    cnpj?: string;
    ativo: boolean;
    tem_assinatura_ativa?: boolean;
    bloqueada?: boolean;
    motivo_bloqueio?: string;
}

/** Sufixos societarios e conectivos nao ajudam a distinguir uma unidade da outra. */
const RUIDO = new Set([
    'LTDA', 'S/A', 'SA', 'ME', 'EPP', 'EIRELI', 'SPE', 'MEI', 'S.A.',
    'DE', 'DA', 'DO', 'DAS', 'DOS', 'E',
]);

/**
 * Monograma da unidade. O desenho antigo repetia o mesmo icone de predio em
 * todas as linhas, o que nao ajudava a diferenciar nada — as iniciais dao
 * uma ancora visual real para bater o olho e achar a unidade certa.
 */
function monograma(nome: string): string {
    const partes = nome
        .toUpperCase()
        .replace(/[^\p{L}\p{N}\s]/gu, ' ')
        .split(/\s+/)
        .filter((w) => w && !RUIDO.has(w));
    if (partes.length === 0) return nome.slice(0, 2).toUpperCase();
    if (partes.length === 1) return partes[0].slice(0, 2);
    return (partes[0][0] + partes[1][0]);
}

const soDigitos = (v: string) => v.replace(/\D/g, '');

const CompanySelectPage: React.FC = () => {
    const { empresas, selecionarEmpresa, logout, user } = useEmpresaAuth();

    const [logoUrl, setLogoUrl] = useState<string | null>(null);
    const [nomeSistema, setNomeSistema] = useState<string>('NoJurídico');
    const [busca, setBusca] = useState('');
    const [ativo, setAtivo] = useState(0);

    const buscaRef = useRef<HTMLInputElement>(null);
    const itemRefs = useRef<Array<HTMLButtonElement | null>>([]);

    useEffect(() => {
        let cancelled = false;
        (async () => {
            try {
                const response = await fetch(`${API_URL}/configuracoes-saas`);
                if (!response.ok) return;
                const data = await response.json();
                if (cancelled) return;
                if (data.logo_url) setLogoUrl(data.logo_url);
                if (data.nome_sistema) setNomeSistema(data.nome_sistema);
            } catch (error) {
                console.error('Erro ao carregar configuracoes SaaS:', error);
            }
        })();
        return () => { cancelled = true; };
    }, []);

    const lista: Empresa[] = useMemo(() => empresas || [], [empresas]);

    const filtradas = useMemo(() => {
        const q = busca.trim().toLowerCase();
        if (!q) return lista;
        const qDigitos = soDigitos(q);
        return lista.filter((e) => {
            const alvo = `${e.nome_fantasia || ''} ${e.razao_social || ''}`.toLowerCase();
            const cnpjOk = qDigitos.length > 0 && soDigitos(e.cnpj || '').includes(qDigitos);
            return alvo.includes(q) || cnpjOk;
        });
    }, [lista, busca]);

    // Indices selecionaveis: unidade bloqueada nao entra na navegacao por teclado.
    const selecionaveis = useMemo(
        () => filtradas.map((e, i) => (e.bloqueada ? -1 : i)).filter((i) => i >= 0),
        [filtradas],
    );

    useEffect(() => {
        setAtivo(selecionaveis[0] ?? -1);
    }, [busca, filtradas.length]);

    useEffect(() => {
        buscaRef.current?.focus();
    }, []);

    const mover = (passo: number) => {
        if (selecionaveis.length === 0) return;
        const pos = selecionaveis.indexOf(ativo);
        const proximo = selecionaveis[(pos + passo + selecionaveis.length) % selecionaveis.length];
        setAtivo(proximo);
        itemRefs.current[proximo]?.scrollIntoView({ block: 'nearest' });
    };

    const onKeyDown = (e: React.KeyboardEvent) => {
        if (e.key === 'ArrowDown') { e.preventDefault(); mover(1); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); mover(-1); }
        else if (e.key === 'Enter') {
            const alvo = filtradas[ativo];
            if (alvo && !alvo.bloqueada) { e.preventDefault(); selecionarEmpresa(alvo); }
        } else if (e.key === 'Escape' && busca) { e.preventDefault(); setBusca(''); }
    };

    const disponiveis = lista.filter((e) => !e.bloqueada).length;
    const primeiroNome = user?.name?.split(' ')[0] || '';

    return (
        <div className="ds relative flex min-h-screen items-center justify-center overflow-hidden bg-background px-4 py-10">
            <div
                aria-hidden
                className="pointer-events-none absolute inset-x-0 top-0 h-[420px]"
                style={{ background: 'radial-gradient(60% 100% at 50% 0%, rgba(10,5,161,0.10), transparent 70%)' }}
            />

            <div className="relative w-full max-w-lg">
                <div className="mb-7 text-center">
                    {logoUrl ? (
                        <img src={logoUrl} alt={nomeSistema} className="mx-auto mb-6 h-8 object-contain" />
                    ) : (
                        <p className="mb-6 text-lg font-semibold tracking-tight text-foreground">{nomeSistema}</p>
                    )}
                    <h1 className="text-2xl font-semibold tracking-tight text-foreground sm:text-3xl">
                        {primeiroNome ? <>Olá, {primeiroNome}</> : 'Escolha uma unidade'}
                    </h1>
                    <p className="mt-2 text-sm text-muted-foreground">
                        Tudo que você fizer a seguir fica dentro da unidade escolhida.
                    </p>
                </div>

                <div className="overflow-hidden rounded-2xl border border-border bg-card shadow-xl shadow-foreground/5">
                    <div className="flex items-center gap-3 border-b border-border px-4">
                        <Search size={16} className="shrink-0 text-muted-foreground" aria-hidden />
                        <input
                            ref={buscaRef}
                            value={busca}
                            onChange={(e) => setBusca(e.target.value)}
                            onKeyDown={onKeyDown}
                            placeholder="Buscar por nome ou CNPJ"
                            aria-label="Buscar unidade"
                            className="h-14 w-full bg-transparent text-sm text-foreground outline-none placeholder:text-muted-foreground"
                        />
                        {busca && (
                            <button
                                type="button"
                                onClick={() => { setBusca(''); buscaRef.current?.focus(); }}
                                className="shrink-0 rounded-md px-2 py-1 text-xs text-muted-foreground transition-colors hover:text-foreground"
                            >
                                Limpar
                            </button>
                        )}
                    </div>

                    {lista.length === 0 ? (
                        <div className="px-6 py-14 text-center">
                            <div className="mx-auto mb-4 flex size-11 items-center justify-center rounded-xl bg-muted text-muted-foreground">
                                <Building2 size={20} />
                            </div>
                            <p className="text-sm font-medium text-foreground">Nenhuma unidade vinculada</p>
                            <p className="mt-1 text-sm text-muted-foreground">Fale com o administrador da sua conta.</p>
                        </div>
                    ) : filtradas.length === 0 ? (
                        <div className="px-6 py-14 text-center">
                            <p className="text-sm font-medium text-foreground">Nada encontrado</p>
                            <p className="mt-1 text-sm text-muted-foreground">
                                Nenhuma unidade corresponde a “{busca}”.
                            </p>
                        </div>
                    ) : (
                        <ul className="max-h-[min(52vh,420px)] overflow-y-auto p-2">
                            {filtradas.map((empresa, i) => {
                                const nome = empresa.nome_fantasia || empresa.razao_social;
                                const destacado = i === ativo;

                                if (empresa.bloqueada) {
                                    return (
                                        <li key={empresa.id}>
                                            <div className="flex items-center gap-3 rounded-xl px-3 py-3 opacity-60">
                                                <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-muted text-muted-foreground">
                                                    <Lock size={16} />
                                                </div>
                                                <div className="min-w-0 flex-1">
                                                    <p className="truncate text-sm font-medium text-muted-foreground">{nome}</p>
                                                    <p className="mt-0.5 truncate text-xs text-destructive">
                                                        {empresa.motivo_bloqueio || 'Acesso bloqueado'}
                                                    </p>
                                                </div>
                                            </div>
                                        </li>
                                    );
                                }

                                return (
                                    <li key={empresa.id}>
                                        <button
                                            ref={(el) => { itemRefs.current[i] = el; }}
                                            type="button"
                                            onClick={() => selecionarEmpresa(empresa)}
                                            onMouseEnter={() => setAtivo(i)}
                                            onKeyDown={onKeyDown}
                                            aria-current={destacado || undefined}
                                            className={`group flex w-full items-center gap-3 rounded-xl px-3 py-3 text-left transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-ring ${
                                                destacado ? 'bg-muted' : 'hover:bg-muted'
                                            }`}
                                        >
                                            <div
                                                className={`flex size-10 shrink-0 items-center justify-center rounded-lg text-xs font-semibold tracking-wide transition-colors ${
                                                    destacado
                                                        ? 'bg-primary text-primary-foreground'
                                                        : 'bg-muted text-foreground group-hover:bg-primary group-hover:text-primary-foreground'
                                                }`}
                                                aria-hidden
                                            >
                                                {monograma(nome)}
                                            </div>
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate text-sm font-medium text-foreground">{nome}</p>
                                                {empresa.cnpj && (
                                                    <p className="mt-0.5 truncate font-mono text-xs tabular-nums text-muted-foreground">
                                                        {empresa.cnpj}
                                                    </p>
                                                )}
                                            </div>
                                            <ChevronRight
                                                size={16}
                                                className={`shrink-0 transition-colors ${destacado ? 'text-primary' : 'text-muted-foreground'}`}
                                                aria-hidden
                                            />
                                        </button>
                                    </li>
                                );
                            })}
                        </ul>
                    )}

                    <div className="flex flex-wrap items-center justify-between gap-3 border-t border-border bg-muted/30 px-4 py-3">
                        <p className="text-xs text-muted-foreground">
                            {disponiveis} de {lista.length} {lista.length === 1 ? 'unidade' : 'unidades'} disponíveis
                        </p>
                        <div className="hidden items-center gap-3 text-xs text-muted-foreground sm:flex">
                            <span className="flex items-center gap-1.5">
                                <ArrowUpDown size={12} aria-hidden /> navegar
                            </span>
                            <span className="flex items-center gap-1.5">
                                <CornerDownLeft size={12} aria-hidden /> abrir
                            </span>
                        </div>
                    </div>
                </div>

                <div className="mt-6 text-center">
                    <button
                        onClick={logout}
                        className="inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm text-muted-foreground transition-colors hover:text-foreground"
                    >
                        <LogOut size={14} aria-hidden /> Sair da conta
                    </button>
                    <p className="mt-4 text-xs text-muted-foreground/70">
                        © {new Date().getFullYear()} {nomeSistema}
                    </p>
                </div>
            </div>
        </div>
    );
};

export default CompanySelectPage;
