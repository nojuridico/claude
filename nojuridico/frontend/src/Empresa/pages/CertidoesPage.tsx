import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import {
    AlertTriangle, Building2, ChevronRight, Folder as FolderIcon, FolderX, Grid3x3, LayoutList, List as ListIcon,
    Plus, Search, Settings2, Upload, User, X,
} from 'lucide-react';

import { Card, CardContent } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
import { Skeleton } from '../../components/ui/skeleton';
import { PageHeader } from '../../components/shell/PageHeader';
import { Tooltip, TooltipContent, TooltipTrigger } from '../../components/ui/tooltip';
import { cn } from '../../lib/utils';
import { VisualizadorCertidao } from '../components/Certidoes/VisualizadorCertidao';
import { SeloRegularidade } from '../components/Certidoes/SeloRegularidade';
import { BarraEmDia } from '../components/Certidoes/BarraEmDia';
import { MatrizRegularidade } from '../components/Certidoes/MatrizRegularidade';
import { TodasCertidoesTab } from '../components/Certidoes/TodasCertidoesTab';
import { PastasTitulares } from '../components/Certidoes/PastasTitulares';
import {
    formatarDocumento, ordenarPorGravidade, type EmpresaPainel, type MatrizResponse, type PainelResponse, type Titular,
    type TitularOpcaoFiltro,
} from '../components/Certidoes/types';

/** Filtro disparado ao clicar num indicador do painel — cada valor recorta a
 * lista de empresas por um critério só (nunca combina dois de uma vez). */
type FiltroIndicador = 'regular' | 'atencao' | 'irregular' | 'vencendo' | 'vencidas' | 'faltando' | 'positivas';

const FILTRO_LABEL: Record<FiltroIndicador, string> = {
    regular: 'Regulares',
    atencao: 'Atenção',
    irregular: 'Irregulares',
    vencendo: 'Certidões vencendo',
    vencidas: 'Certidões vencidas',
    faltando: 'Certidões não apresentadas',
    positivas: 'Certidões positivas',
};

const aplicaFiltroIndicador = (empresas: EmpresaPainel[], filtro: FiltroIndicador | null): EmpresaPainel[] => {
    if (!filtro) return empresas;
    switch (filtro) {
        case 'regular': return empresas.filter(e => e.regularidade === 'regular');
        case 'atencao': return empresas.filter(e => e.regularidade === 'atencao');
        case 'irregular': return empresas.filter(e => e.regularidade === 'irregular');
        case 'vencendo': return empresas.filter(e => e.vencendo > 0);
        case 'vencidas': return empresas.filter(e => e.vencidas > 0);
        case 'faltando': return empresas.filter(e => e.faltando > 0);
        case 'positivas': return empresas.filter(e => e.positivas > 0);
        default: return empresas;
    }
};

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';
const getToken = () => localStorage.getItem('empresa_token');
const empresaAtiva = () => {
    try { return JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}'); } catch { return {}; }
};

type Aba = 'pastas' | 'painel' | 'matriz' | 'todas';

interface CertidoesPageProps {
    onNavigate?: (view: string, params?: Record<string, unknown>) => void;
}

/** 'YYYY-MM-DD' -> 'DD/MM/AAAA' sem passar por Date (evita o dia a menos do fuso). */
const fmtData = (iso: string | null) => {
    if (!iso) return null;
    const [a, m, d] = iso.slice(0, 10).split('-');
    return d && m && a ? `${d}/${m}/${a}` : iso;
};

const diasAte = (iso: string) => {
    const [a, m, d] = iso.slice(0, 10).split('-').map(Number);
    const hoje = new Date();
    const alvo = Date.UTC(a, m - 1, d);
    const base = Date.UTC(hoje.getFullYear(), hoje.getMonth(), hoje.getDate());
    return Math.round((alvo - base) / 86_400_000);
};

const ProximoVencimento: React.FC<{ iso: string | null; vencendo?: boolean }> = ({ iso, vencendo }) => {
    if (!iso) return <span className="text-xs text-muted-foreground">—</span>;
    const dias = diasAte(iso);
    const rel = dias < 0 ? `venceu há ${-dias} ${dias === -1 ? 'dia' : 'dias'}` : dias === 0 ? 'vence hoje' : `em ${dias} ${dias === 1 ? 'dia' : 'dias'}`;
    return (
        <div className="text-sm tabular-nums">
            <span className="text-foreground">{fmtData(iso)}</span>
            <span className={cn('block text-xs', (vencendo ?? dias <= 15) ? 'text-warning' : 'text-muted-foreground', dias < 0 && 'text-destructive')}>{rel}</span>
        </div>
    );
};

// Grade de colunas fixas (Empresa | Situação | Em dia | Pendências | Próx.
// venc. | Ações) — todas as linhas alinham entre si mesmo com chips de
// larguras variáveis (a 2ª linha de uma empresa não empurra mais os botões
// pra baixo, cada coluna tem seu próprio espaço). Abaixo de 1100px empilha
// em uma coluna só, cada campo já autoexplicado pelo próprio conteúdo.
const GRID_EMPRESA = cn(
    'grid grid-cols-[minmax(0,2.2fr)_120px_190px_minmax(0,1fr)_150px_64px] items-center gap-4 px-5 py-3.5',
    'max-[1100px]:grid-cols-1 max-[1100px]:items-stretch max-[1100px]:gap-2.5'
);

/**
 * T1 — nova home do módulo: painel de regularidade do grupo, com alternador
 * Painel | Matriz | Todas as certidões. Substitui a antiga grade de pastas —
 * o painel já responde "está regular / o que falta / o que renovar" por
 * empresa, sem abrir cada pasta.
 */
export const CertidoesPage: React.FC<CertidoesPageProps> = ({ onNavigate }) => {
    const navigate = useNavigate();
    const [searchParams, setSearchParams] = useSearchParams();
    const abaInicial = (searchParams.get('tab') as Aba) || 'pastas';
    const [aba, setAbaState] = useState<Aba>(['pastas', 'painel', 'matriz', 'todas'].includes(abaInicial) ? abaInicial : 'pastas');

    const setAba = (novaAba: Aba) => {
        setAbaState(novaAba);
        const next = new URLSearchParams(searchParams);
        next.set('tab', novaAba);
        next.delete('pasta');
        setSearchParams(next, { replace: true });
    };

    // Pasta aberta (aba Pastas) — na URL (?pasta=<id|sem_titular>) para o
    // voltar do navegador e para mandar o link direto de uma pasta.
    const pastaDaUrl = searchParams.get('pasta');
    const pastaAberta: number | 'sem_titular' | null = pastaDaUrl === 'sem_titular'
        ? 'sem_titular'
        : pastaDaUrl && Number(pastaDaUrl) > 0 ? Number(pastaDaUrl) : null;
    const abrirPasta = (id: number | 'sem_titular') => {
        const next = new URLSearchParams(searchParams);
        next.set('tab', 'pastas');
        next.set('pasta', String(id));
        setSearchParams(next);
    };
    const fecharPasta = () => {
        const next = new URLSearchParams(searchParams);
        next.delete('pasta');
        setSearchParams(next);
    };

    const [titularesPastas, setTitularesPastas] = useState<TitularOpcaoFiltro[]>([]);
    const [semTitularPastas, setSemTitularPastas] = useState(0);
    const [carregandoPastas, setCarregandoPastas] = useState(true);

    const [painel, setPainel] = useState<PainelResponse | null>(null);
    const [carregandoPainel, setCarregandoPainel] = useState(true);
    const [erroPainel, setErroPainel] = useState<string | null>(null);
    const [busca, setBusca] = useState('');
    const [filtroIndicador, setFiltroIndicador] = useState<FiltroIndicador | null>(null);
    const alternarFiltro = (f: FiltroIndicador) => setFiltroIndicador(atual => (atual === f ? null : f));

    const [matriz, setMatriz] = useState<MatrizResponse | null>(null);
    const [carregandoMatriz, setCarregandoMatriz] = useState(false);
    const [erroMatriz, setErroMatriz] = useState<string | null>(null);

    const [visualizando, setVisualizando] = useState<{ open: boolean; certidaoId: number | null; nome: string }>({ open: false, certidaoId: null, nome: '' });

    const carregarPainel = useCallback(async () => {
        setCarregandoPainel(true);
        setErroPainel(null);
        try {
            const ea = empresaAtiva();
            const resp = await fetch(`${API_URL}/empresa/certidoes/painel?empresa_id=${ea?.id ?? ''}`, {
                headers: { Authorization: `Bearer ${getToken()}`, 'X-Empresa-Id': String(ea?.id ?? '') },
            });
            if (!resp.ok) { setErroPainel('Não foi possível carregar o painel.'); return; }
            setPainel(await resp.json());
        } catch {
            setErroPainel('Erro de conexão ao carregar o painel.');
        } finally {
            setCarregandoPainel(false);
        }
    }, []);

    const carregarMatriz = useCallback(async () => {
        setCarregandoMatriz(true);
        setErroMatriz(null);
        try {
            const ea = empresaAtiva();
            const resp = await fetch(`${API_URL}/empresa/certidoes/matriz?empresa_id=${ea?.id ?? ''}`, {
                headers: { Authorization: `Bearer ${getToken()}`, 'X-Empresa-Id': String(ea?.id ?? '') },
            });
            if (!resp.ok) { setErroMatriz('Não foi possível carregar a matriz.'); return; }
            setMatriz(await resp.json());
        } catch {
            setErroMatriz('Erro de conexão ao carregar a matriz.');
        } finally {
            setCarregandoMatriz(false);
        }
    }, []);

    useEffect(() => { carregarPainel(); }, [carregarPainel]);

    useEffect(() => {
        (async () => {
            try {
                const ea = empresaAtiva();
                const resp = await fetch(`${API_URL}/empresa/certidoes/titulares?empresa_id=${ea?.id ?? ''}`, {
                    headers: { Authorization: `Bearer ${getToken()}`, 'X-Empresa-Id': String(ea?.id ?? '') },
                });
                if (resp.ok) {
                    const data = await resp.json();
                    setTitularesPastas(data.titulares || []);
                    setSemTitularPastas(data.sem_titular || 0);
                }
            } finally {
                setCarregandoPastas(false);
            }
        })();
    }, []);

    const situacaoPorParte = useMemo(() => new Map((painel?.empresas ?? []).map(e => [e.parte.id, e])), [painel]);
    const titularDaPasta: Titular | null = typeof pastaAberta === 'number'
        ? (titularesPastas.find(t => t.id === pastaAberta) ?? null)
        : null;
    useEffect(() => { if (aba === 'matriz' && !matriz) carregarMatriz(); }, [aba, matriz, carregarMatriz]);

    const irParaTodasSemTitular = () => {
        setAbaState('todas');
        const next = new URLSearchParams(searchParams);
        next.set('tab', 'todas');
        next.set('titular', 'sem_titular');
        setSearchParams(next, { replace: true });
    };

    const abrirDossie = (parteId: number) => navigate(`/certidoes/empresa/${parteId}`);

    const irParaLote = (titular?: Titular | null) => {
        if (titular) {
            const qs = new URLSearchParams({ parte_id: String(titular.id), nome: titular.nome, documento: titular.documento || '', tipo: titular.tipo });
            navigate(`/certidoes/lote?${qs.toString()}`);
        } else {
            navigate('/certidoes/lote');
        }
    };

    const handleNovaCertidao = (titularInicial?: Titular | null) => {
        if (!onNavigate) return;
        onNavigate('certidao_form', { certidaoId: null, ...(titularInicial ? { parteInicial: titularInicial } : {}) });
    };

    const handleEditarCertidao = (certidaoId: number) => {
        onNavigate?.('certidao_form', { certidaoId });
    };

    const handleAdicionarNaMatriz = (parteId: number, tipoId: number) => {
        const linha = matriz?.linhas.find(l => l.parte.id === parteId);
        const tipo = matriz?.tipos.find(t => t.id === tipoId);
        if (!linha || !tipo) return;
        const qs = new URLSearchParams({
            parte_id: String(linha.parte.id), nome: linha.parte.nome, documento: linha.parte.documento || '', tipo: linha.parte.tipo,
            tipo_id: String(tipo.id), tipo_nome: tipo.nome,
        });
        navigate(`/certidoes/nova?${qs.toString()}`);
    };

    const empresasOrdenadas = painel ? ordenarPorGravidade(painel.empresas) : [];
    const empresasComFiltroIndicador = useMemo(() => aplicaFiltroIndicador(empresasOrdenadas, filtroIndicador), [empresasOrdenadas, filtroIndicador]);
    const empresasFiltradas = busca.trim()
        ? empresasComFiltroIndicador.filter(e => e.parte.nome.toLowerCase().includes(busca.trim().toLowerCase()) || (e.parte.documento || '').includes(busca.trim()))
        : empresasComFiltroIndicador;

    const ind = painel?.indicadores;
    const totalEmpresas = painel?.empresas.length ?? 0;

    return (
        <div className="space-y-5">
            <PageHeader
                title="Certidões"
                description="Regularidade fiscal, trabalhista e judicial das empresas acompanhadas"
                actions={
                    <>
                        <Button variant="ghost" size="sm" onClick={() => navigate('/certidoes/tipos')} className="text-muted-foreground">
                            <Settings2 size={15} /> Tipos de certidão
                        </Button>
                        <Button variant="outline" size="sm" onClick={() => handleNovaCertidao(aba === 'pastas' ? titularDaPasta : null)}>
                            <Plus size={15} /> Nova certidão
                        </Button>
                        <Button size="sm" onClick={() => irParaLote(aba === 'pastas' ? titularDaPasta : null)}>
                            <Upload size={15} /> Cadastro em lote
                        </Button>
                    </>
                }
            />

            {/* Visões + busca na mesma faixa */}
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border">
                <nav className="-mb-px flex gap-5" aria-label="Visões de certidões">
                    {([
                        ['pastas', 'Pastas', FolderIcon],
                        ['painel', 'Por empresa', LayoutList],
                        ['matriz', 'Matriz', Grid3x3],
                        ['todas', 'Todas as certidões', ListIcon],
                    ] as const).map(([valor, rotulo, Icone]) => (
                        <button
                            key={valor}
                            type="button"
                            onClick={() => setAba(valor)}
                            aria-current={aba === valor ? 'page' : undefined}
                            className={cn(
                                'inline-flex items-center gap-1.5 border-b-2 px-0.5 pb-2.5 pt-1 text-sm font-medium transition-colors',
                                aba === valor ? 'border-primary text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground'
                            )}
                        >
                            <Icone size={14} /> {rotulo}
                        </button>
                    ))}
                </nav>
                {aba === 'painel' && (
                    <div className="mb-2 flex w-full max-w-xs items-center gap-2 rounded-md border border-border bg-card px-2.5">
                        <Search className="size-3.5 shrink-0 text-muted-foreground" />
                        <input
                            type="text"
                            value={busca}
                            onChange={e => setBusca(e.target.value)}
                            placeholder="Buscar empresa ou CNPJ"
                            className="h-8 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                        />
                    </div>
                )}
            </div>

            {/* ── PASTAS ── */}
            {aba === 'pastas' && (
                pastaAberta === null ? (
                    <PastasTitulares
                        titulares={titularesPastas}
                        semTitularTotal={semTitularPastas}
                        situacaoPorParte={situacaoPorParte}
                        loading={carregandoPastas}
                        onAbrir={abrirPasta}
                    />
                ) : (
                    <div className="space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <nav aria-label="Trilha" className="flex min-w-0 items-center gap-1.5 text-sm">
                                <button type="button" onClick={fecharPasta} className="inline-flex items-center gap-1.5 text-muted-foreground hover:text-foreground">
                                    <FolderIcon size={15} /> Pastas
                                </button>
                                <ChevronRight size={14} className="shrink-0 text-muted-foreground/60" />
                                <span className="min-w-0 font-medium text-foreground">
                                    {pastaAberta === 'sem_titular' ? 'Sem titular' : titularDaPasta?.nome ?? 'Empresa'}
                                </span>
                                {titularDaPasta && (
                                    <span className="hidden text-xs tabular-nums text-muted-foreground sm:inline">· {formatarDocumento(titularDaPasta.documento)}</span>
                                )}
                            </nav>
                            <div className="flex items-center gap-2">
                                {typeof pastaAberta === 'number' && situacaoPorParte.get(pastaAberta) && (
                                    <SeloRegularidade regularidade={situacaoPorParte.get(pastaAberta)!.regularidade} />
                                )}
                                {typeof pastaAberta === 'number' && (
                                    <Button size="sm" variant="outline" onClick={() => abrirDossie(pastaAberta)}>
                                        Ver dossiê <ChevronRight size={14} />
                                    </Button>
                                )}
                            </div>
                        </div>
                        <TodasCertidoesTab
                            key={String(pastaAberta)}
                            parteFixa={pastaAberta}
                            onNovaCertidao={handleNovaCertidao}
                            onEditarCertidao={handleEditarCertidao}
                            onAbrirLote={() => irParaLote(titularDaPasta)}
                            getToken={getToken}
                            apiUrl={API_URL}
                        />
                    </div>
                )
            )}

            {/* ── PAINEL ── */}
            {aba === 'painel' && (
                carregandoPainel ? (
                    <div className="space-y-4">
                        <Skeleton className="h-28 w-full" />
                        <Skeleton className="h-72 w-full" />
                    </div>
                ) : erroPainel || !painel || !ind ? (
                    <Card className="shadow-none">
                        <CardContent className="flex flex-col items-center gap-3 p-12 text-center">
                            <AlertTriangle className="text-muted-foreground/40" size={32} />
                            <p className="text-sm text-muted-foreground">{erroPainel || 'Painel indisponível.'}</p>
                            <Button variant="outline" size="sm" onClick={carregarPainel}>Tentar de novo</Button>
                        </CardContent>
                    </Card>
                ) : (
                    <>
                        {/* Resumo do grupo: situação das empresas + o que exige ação */}
                        <Card className="gap-0 py-0 shadow-none">
                            <CardContent className="grid gap-6 p-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.35fr)]">
                                <div>
                                    <div className="flex items-baseline justify-between">
                                        <p className="text-xs font-medium text-muted-foreground">Situação das empresas</p>
                                        <p className="text-xs text-muted-foreground">{totalEmpresas} {totalEmpresas === 1 ? 'empresa' : 'empresas'}</p>
                                    </div>
                                    <div className="mt-3 flex h-2 w-full overflow-hidden rounded-full bg-muted">
                                        {totalEmpresas > 0 && (
                                            <>
                                                <div className="bg-success" style={{ width: `${(ind.empresas_regulares / totalEmpresas) * 100}%` }} />
                                                <div className="bg-warning" style={{ width: `${(ind.empresas_atencao / totalEmpresas) * 100}%` }} />
                                                <div className="bg-destructive" style={{ width: `${(ind.empresas_irregulares / totalEmpresas) * 100}%` }} />
                                            </>
                                        )}
                                    </div>
                                    <div className="mt-3 flex flex-wrap gap-x-5 gap-y-1.5">
                                        {([
                                            ['regular', 'Regulares', ind.empresas_regulares, 'bg-success'],
                                            ['atencao', 'Atenção', ind.empresas_atencao, 'bg-warning'],
                                            ['irregular', 'Irregulares', ind.empresas_irregulares, 'bg-destructive'],
                                        ] as const).map(([filtro, rotulo, valor, cor]) => (
                                            <button
                                                key={filtro}
                                                type="button"
                                                onClick={() => alternarFiltro(filtro)}
                                                aria-pressed={filtroIndicador === filtro}
                                                className={cn(
                                                    'inline-flex items-center gap-1.5 rounded text-sm transition-colors hover:text-foreground',
                                                    filtroIndicador === filtro ? 'font-semibold text-foreground underline underline-offset-4' : 'text-muted-foreground'
                                                )}
                                            >
                                                <span className={cn('size-2 rounded-full', cor)} />
                                                <span className="font-semibold tabular-nums text-foreground">{valor}</span> {rotulo}
                                            </button>
                                        ))}
                                    </div>
                                </div>

                                <div className="grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-border bg-border sm:grid-cols-4">
                                    {([
                                        ['positivas', 'Positivas', ind.positivas, 'text-destructive', 'Certidões com apontamento — pendência mesmo dentro da validade'],
                                        ['vencidas', 'Vencidas', ind.vencidas, 'text-destructive', 'Certidões exigidas que já venceram'],
                                        ['faltando', 'Não apresentadas', ind.faltando, 'text-foreground', 'Tipos exigidos sem nenhuma certidão cadastrada'],
                                        ['vencendo', 'Vencendo', ind.vencendo, 'text-warning', 'Certidões vigentes dentro do prazo de aviso do tipo (padrão: 15 dias antes do vencimento)'],
                                    ] as const).map(([filtro, rotulo, valor, cor, dica]) => (
                                        <Tooltip key={filtro}>
                                            <TooltipTrigger asChild>
                                                <button
                                                    type="button"
                                                    onClick={() => alternarFiltro(filtro)}
                                                    aria-pressed={filtroIndicador === filtro}
                                                    className={cn(
                                                        'bg-card px-4 py-3 text-left transition-colors hover:bg-muted/50',
                                                        filtroIndicador === filtro && 'bg-primary/5 shadow-[inset_0_-2px_0_var(--primary)]'
                                                    )}
                                                >
                                                    <span className={cn('block text-2xl font-semibold tabular-nums tracking-tight', valor > 0 ? cor : 'text-muted-foreground/50')}>{valor}</span>
                                                    <span className="mt-0.5 block text-xs text-muted-foreground">{rotulo}</span>
                                                </button>
                                            </TooltipTrigger>
                                            <TooltipContent>{dica}</TooltipContent>
                                        </Tooltip>
                                    ))}
                                </div>
                            </CardContent>
                        </Card>

                        {(filtroIndicador || painel.sem_titular > 0) && (
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                {filtroIndicador ? (
                                    <div className="flex items-center gap-2 text-sm text-muted-foreground">
                                        <span>
                                            Mostrando empresas com <strong className="font-semibold text-foreground">{FILTRO_LABEL[filtroIndicador].toLowerCase()}</strong>
                                            {' '}({empresasComFiltroIndicador.length})
                                        </span>
                                        <button type="button" onClick={() => setFiltroIndicador(null)} className="inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline">
                                            <X size={12} /> Limpar filtro
                                        </button>
                                    </div>
                                ) : <span />}
                                {painel.sem_titular > 0 && (
                                    <button type="button" onClick={irParaTodasSemTitular} className="inline-flex items-center gap-1.5 text-sm text-muted-foreground hover:text-foreground">
                                        <FolderX size={14} />
                                        {painel.sem_titular} {painel.sem_titular === 1 ? 'certidão sem empresa identificada' : 'certidões sem empresa identificada'}
                                        <span className="font-medium text-primary">Organizar →</span>
                                    </button>
                                )}
                            </div>
                        )}

                        {empresasFiltradas.length === 0 ? (
                            <Card className="shadow-none">
                                <CardContent className="flex flex-col items-center gap-2 p-12 text-center">
                                    <Building2 className="text-muted-foreground/30" size={36} />
                                    <p className="font-medium text-muted-foreground">
                                        {busca
                                            ? `Nenhuma empresa encontrada para "${busca}".`
                                            : filtroIndicador
                                                ? 'Nenhuma empresa nesta situação.'
                                                : 'Nenhuma certidão cadastrada ainda.'}
                                    </p>
                                    {!busca && !filtroIndicador && (
                                        <Button size="sm" className="mt-2" onClick={() => irParaLote(null)}><Upload size={15} /> Enviar certidões</Button>
                                    )}
                                </CardContent>
                            </Card>
                        ) : (
                            <Card className="gap-0 overflow-hidden py-0 shadow-none">
                                <div className={cn(GRID_EMPRESA, 'border-b border-border bg-muted/40 py-2.5 text-[11px] font-medium uppercase tracking-wide text-muted-foreground max-[1100px]:hidden')}>
                                    <span>Empresa</span>
                                    <span>Situação</span>
                                    <span>Exigidas em dia</span>
                                    <span>Pendências</span>
                                    <span>Próximo vencimento</span>
                                    <span className="sr-only">Ações</span>
                                </div>
                                <ul className="divide-y divide-border">
                                    {empresasFiltradas.map(e => (
                                        <li key={e.parte.id}>
                                            <div
                                                role="link"
                                                tabIndex={0}
                                                onClick={() => abrirDossie(e.parte.id)}
                                                onKeyDown={ev => { if (ev.key === 'Enter') abrirDossie(e.parte.id); }}
                                                className={cn(GRID_EMPRESA, 'group cursor-pointer transition-colors hover:bg-muted/40 focus-visible:bg-muted/40 focus-visible:outline-none')}
                                            >
                                                <div className="flex min-w-0 items-start gap-3">
                                                    <span className="mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground">
                                                        {e.parte.tipo === 'pj' ? <Building2 size={15} /> : <User size={15} />}
                                                    </span>
                                                    <div className="min-w-0">
                                                        <p className="text-sm font-medium leading-snug text-foreground group-hover:text-primary">{e.parte.nome}</p>
                                                        <p className="mt-0.5 text-xs tabular-nums text-muted-foreground">{formatarDocumento(e.parte.documento)}</p>
                                                    </div>
                                                </div>

                                                <div><SeloRegularidade regularidade={e.regularidade} /></div>

                                                <BarraEmDia emDia={e.exigidas_em_dia} total={e.exigidas_total} regularidade={e.regularidade} className="max-w-[180px] max-[1100px]:max-w-none" />

                                                <ul className="space-y-0.5 text-xs">
                                                    {e.positivas > 0 && <li className="font-medium text-destructive">{e.positivas} {e.positivas === 1 ? 'positiva' : 'positivas'}</li>}
                                                    {e.vencidas > 0 && <li className="font-medium text-destructive">{e.vencidas} {e.vencidas === 1 ? 'vencida' : 'vencidas'}</li>}
                                                    {e.faltando > 0 && <li className="text-foreground">{e.faltando} {e.faltando === 1 ? 'não apresentada' : 'não apresentadas'}</li>}
                                                    {e.vencendo > 0 && <li className="text-warning">{e.vencendo} {e.vencendo === 1 ? 'vencendo' : 'vencendo'}</li>}
                                                    {e.vencendo + e.vencidas + e.faltando + e.positivas === 0 && <li className="text-muted-foreground">Nenhuma</li>}
                                                </ul>

                                                <ProximoVencimento iso={e.proximo_vencimento} vencendo={e.proximo_vencimento_vencendo} />

                                                <div className="flex items-center justify-end gap-1" onClick={ev => ev.stopPropagation()}>
                                                    <Tooltip>
                                                        <TooltipTrigger asChild>
                                                            <Button size="icon" variant="ghost" className="size-8 text-muted-foreground" aria-label="Adicionar certidões desta empresa" onClick={() => irParaLote(e.parte)}>
                                                                <Plus size={16} />
                                                            </Button>
                                                        </TooltipTrigger>
                                                        <TooltipContent>Adicionar certidões desta empresa</TooltipContent>
                                                    </Tooltip>
                                                    <ChevronRight size={16} className="text-muted-foreground/60 transition-transform group-hover:translate-x-0.5 group-hover:text-primary max-[1100px]:hidden" />
                                                </div>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            </Card>
                        )}
                    </>
                )
            )}

            {/* ── MATRIZ ── */}
            {aba === 'matriz' && (
                carregandoMatriz ? (
                    <Skeleton className="h-96 w-full" />
                ) : erroMatriz || !matriz ? (
                    <Card className="shadow-none">
                        <CardContent className="flex flex-col items-center gap-3 p-12 text-center">
                            <AlertTriangle className="text-muted-foreground/40" size={32} />
                            <p className="text-sm text-muted-foreground">{erroMatriz || 'Matriz indisponível.'}</p>
                            <Button variant="outline" size="sm" onClick={carregarMatriz}>Tentar de novo</Button>
                        </CardContent>
                    </Card>
                ) : (
                    <MatrizRegularidade
                        dados={matriz}
                        onAbrirCertidao={(certidaoId) => setVisualizando({ open: true, certidaoId, nome: 'Certidão' })}
                        onAdicionar={handleAdicionarNaMatriz}
                        onAbrirDossie={abrirDossie}
                    />
                )
            )}

            {/* ── TODAS AS CERTIDÕES ── */}
            {aba === 'todas' && (
                <TodasCertidoesTab
                    onNovaCertidao={handleNovaCertidao}
                    onEditarCertidao={handleEditarCertidao}
                    onAbrirLote={() => irParaLote(null)}
                    getToken={getToken}
                    apiUrl={API_URL}
                />
            )}

            <VisualizadorCertidao
                open={visualizando.open}
                onOpenChange={(open) => setVisualizando(v => ({ ...v, open }))}
                certidaoId={visualizando.certidaoId}
                nome={visualizando.nome}
                getToken={getToken}
                apiUrl={API_URL}
            />
        </div>
    );
};

export default CertidoesPage;
