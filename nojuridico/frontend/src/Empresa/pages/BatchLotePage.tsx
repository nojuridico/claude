import React, { useEffect, useRef, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { toast } from 'sonner';
import { Bot, Building2, Check, ChevronRight, FileCheck2, Loader2, Upload, User, X } from 'lucide-react';
import { Button } from '../../components/ui/button';
import { Card, CardContent } from '../../components/ui/card';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';
import { avisarErroIa } from '../lib/iaErros';
import { TabelaConferenciaLote } from '../components/Certidoes/TabelaConferenciaLote';
import { DetalheLoteSheet } from '../components/Certidoes/DetalheLoteSheet';
import {
    chaveDeduplicacaoTitular,
    itemEntraNoSalvar,
    itemPrecisaAtencao,
    parteIdDaSelecao,
    titularSelecaoDeExtracao,
    type BatchItem,
    type Gravidade,
    type JaCadastrada,
    type Resultado,
    type Titular,
    type TipoCertidao,
    type TipoPessoa,
} from '../components/Certidoes/types';
import { VisualizadorCertidao } from '../components/Certidoes/VisualizadorCertidao';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';
const getToken = () => localStorage.getItem('empresa_token');
const empresaAtiva = () => {
    try { return JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}'); } catch { return {}; }
};

/** Quantos arquivos a análise de IA processa ao mesmo tempo (D7). */
const CONCORRENCIA_ANALISE = 3;

const criarItem = (file: File): BatchItem => ({
    id: `${Date.now()}-${Math.random()}`,
    file,
    previewUrl: URL.createObjectURL(file),
    nome: file.name.replace(/\.[^.]+$/, ''),
    tipoId: null,
    categoriaNome: '',
    orgaoEmissor: '',
    nomeEnvolvidosLido: '',
    outrosEnvolvidos: [],
    dataEmissao: '',
    dataVencimento: '',
    vencimentoEstimado: false,
    resultado: 'indeterminado',
    substituira: null,
    jaCadastrada: null,
    incluirMesmoAssim: true,
    possuiApontamentos: false,
    apontamentos: [],
    titular: null,
    titularCriterio: null,
    statusAnalise: 'pendente',
    statusSalvar: 'pendente',
});

type Passo = 'enviar' | 'conferir' | 'concluido';
const PASSOS: { id: Passo; label: string }[] = [
    { id: 'enviar', label: 'Enviar' },
    { id: 'conferir', label: 'Conferir' },
    { id: 'concluido', label: 'Concluído' },
];

interface ResumoEmpresa {
    chave: string;
    parteId: number | null;
    nome: string;
    quantidade: number;
}

/**
 * T3 — cadastro em lote reescrito em 3 passos com indicador: Enviar → Conferir
 * → Concluído. Conferir é uma tabela única (TanStack) com edição inline;
 * Concluído resume por empresa com link para cada dossiê.
 */
export const BatchLotePage: React.FC = () => {
    const navigate = useNavigate();
    const [searchParams] = useSearchParams();

    // Titular pré-definido ao abrir o lote de dentro de um dossiê/painel.
    const parteIdInicial = searchParams.get('parte_id');
    const pastaTitular: Titular | null = parteIdInicial ? {
        id: Number(parteIdInicial),
        nome: searchParams.get('nome') || '',
        documento: searchParams.get('documento') || null,
        tipo: (searchParams.get('tipo') === 'pf' ? 'pf' : 'pj') as TipoPessoa,
    } : null;

    const [passo, setPasso] = useState<Passo>('enviar');
    const [items, setItems] = useState<BatchItem[]>([]);
    const [tipos, setTipos] = useState<TipoCertidao[]>([]);
    const [dragOver, setDragOver] = useState(false);
    const [analisando, setAnalisando] = useState(false);
    const [salvando, setSalvando] = useState(false);
    const [selecionadas, setSelecionadas] = useState<Set<string>>(new Set());
    const [detalheId, setDetalheId] = useState<string | null>(null);
    const [aplicarPastaATodas, setAplicarPastaATodas] = useState(true);
    const [resumo, setResumo] = useState<ResumoEmpresa[]>([]);
    const [visualizandoLote, setVisualizandoLote] = useState<{ open: boolean; certidaoId: number | null; nome: string }>({ open: false, certidaoId: null, nome: '' });
    const inputRef = useRef<HTMLInputElement>(null);
    const itemsRef = useRef<BatchItem[]>(items);
    itemsRef.current = items;

    useEffect(() => () => { itemsRef.current.forEach(i => URL.revokeObjectURL(i.previewUrl)); }, []);

    useEffect(() => {
        (async () => {
            try {
                const ea = empresaAtiva();
                const resp = await fetch(`${API_URL}/empresa/certidoes/tipos?empresa_id=${ea.id}`, {
                    headers: { Authorization: `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
                });
                if (resp.ok) {
                    const data = await resp.json();
                    setTipos((Array.isArray(data) ? data : data.data || []).sort((a: TipoCertidao, b: TipoCertidao) => a.ordem - b.ordem));
                }
            } catch { /* select de tipo fica vazio — o usuário ainda digita manualmente na revisão */ }
        })();
    }, []);

    useEffect(() => {
        if (pastaTitular && aplicarPastaATodas) {
            setItems(prev => prev.map(f => ({ ...f, titular: { modo: 'parte', parte: pastaTitular } })));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [aplicarPastaATodas]);

    const addFiles = (files: FileList | null) => {
        if (!files || files.length === 0) return;
        const novos = Array.from(files).map(criarItem);
        if (pastaTitular && aplicarPastaATodas) novos.forEach(item => { item.titular = { modo: 'parte', parte: pastaTitular }; });
        setItems(prev => [...prev, ...novos]);
    };

    const removerItem = (id: string) => {
        setItems(prev => {
            const alvo = prev.find(i => i.id === id);
            if (alvo) URL.revokeObjectURL(alvo.previewUrl);
            return prev.filter(i => i.id !== id);
        });
    };

    const removerTodos = () => { items.forEach(i => URL.revokeObjectURL(i.previewUrl)); setItems([]); };

    const atualizarItem = (id: string, patch: Partial<BatchItem>) => setItems(prev => prev.map(f => (f.id === id ? { ...f, ...patch } : f)));

    const toggleSelecionada = (id: string) => setSelecionadas(prev => {
        const next = new Set(prev);
        next.has(id) ? next.delete(id) : next.add(id);
        return next;
    });
    const toggleTodas = () => setSelecionadas(prev => (prev.size === items.length ? new Set() : new Set(items.map(i => i.id))));

    const aplicarTitularASelecionadas = () => {
        const origem = items.find(i => selecionadas.has(i.id));
        if (!origem) return;
        setItems(prev => prev.map(f => (selecionadas.has(f.id) ? { ...f, titular: origem.titular } : f)));
        toast.success(`Titular aplicado a ${selecionadas.size} certidões.`);
    };

    const aplicarTipoASelecionadas = () => {
        const origem = items.find(i => selecionadas.has(i.id));
        if (!origem) return;
        setItems(prev => prev.map(f => (selecionadas.has(f.id) ? { ...f, tipoId: origem.tipoId, categoriaNome: origem.categoriaNome } : f)));
        toast.success(`Tipo aplicado a ${selecionadas.size} certidões.`);
    };

    // ── Análise com IA ──

    const analisarItem = async (item: BatchItem, token: string | null, ea: any) => {
        setItems(prev => prev.map(f => (f.id === item.id ? { ...f, statusAnalise: 'analisando' } : f)));
        try {
            const fd = new FormData();
            fd.append('arquivo', item.file);
            fd.append('empresa_id', String(ea?.id ?? ''));
            const res = await fetch(`${API_URL}/empresa/certidoes/analisar-arquivo-ia`, {
                method: 'POST', headers: { Authorization: `Bearer ${token}` }, body: fd,
            });
            if (res.status === 402) {
                const erroData = await res.json().catch(() => ({}));
                avisarErroIa(erroData, 'Créditos de IA esgotados');
                setItems(prev => prev.map(f => (f.id === item.id ? { ...f, statusAnalise: 'erro', erroAnalise: 'Créditos de IA esgotados' } : f)));
                return;
            }
            if (!res.ok) throw new Error((await res.json().catch(() => ({}))).message || 'Falha ao analisar o arquivo');
            const json = await res.json();
            if (!json.success || !json.dados) throw new Error(json.message || 'A IA não retornou dados para este arquivo');
            const d = json.dados;

            const tipoId: number | null = d.tipo_id ?? d.categoria_id ?? null;
            const tipoNome = tipoId ? tipos.find(t => t.id === tipoId)?.nome : undefined;
            // Já cadastrada (mesmo documento) — backend novo só; com backend
            // antigo o campo não vem e o comportamento continua o de sempre
            // (item entra em "para salvar" normalmente).
            const jaCadastrada: JaCadastrada | null = d.ja_cadastrada
                ? {
                    certidao_id: d.ja_cadastrada.certidao_id,
                    nome: d.ja_cadastrada.nome,
                    data_emissao: d.ja_cadastrada.data_emissao ?? null,
                    titular_nome: d.ja_cadastrada.titular_nome,
                }
                : null;
            const apontamentosIa = (d.apontamentos || []).map((a: any, i: number) => ({
                tempId: `ia-${Date.now()}-${i}`,
                nome: a.nome || a.descricao || 'Apontamento',
                descricao_apontamento: a.descricao_apontamento || '',
                gravidade: (a.gravidade || 'leve') as Gravidade,
            }));

            setItems(prev => prev.map(f => (f.id === item.id ? {
                ...f,
                nome: d.nome || f.nome,
                orgaoEmissor: d.orgao_emissor || '',
                nomeEnvolvidosLido: d.nome_envolvidos || '',
                outrosEnvolvidos: d.outros_envolvidos || [],
                dataEmissao: d.data_emissao || '',
                dataVencimento: d.data_vencimento || '',
                vencimentoEstimado: Boolean(d.vencimento_estimado),
                tipoId,
                categoriaNome: tipoNome || d.categoria_sugerida || '',
                resultado: (d.resultado as Resultado) || 'indeterminado',
                substituira: d.substituira ?? null,
                jaCadastrada,
                incluirMesmoAssim: !jaCadastrada,
                possuiApontamentos: d.possui_apontamentos ?? apontamentosIa.length > 0,
                apontamentos: apontamentosIa,
                titular: titularSelecaoDeExtracao(d.titular),
                titularCriterio: d.titular?.criterio ?? null,
                statusAnalise: 'ok',
            } : f)));
        } catch (e: any) {
            setItems(prev => prev.map(f => (f.id === item.id ? { ...f, statusAnalise: 'erro', erroAnalise: e.message || 'Erro ao analisar' } : f)));
        }
    };

    const analisarTudo = async () => {
        if (items.length === 0) return;
        setPasso('conferir');
        setAnalisando(true);
        const token = getToken();
        const ea = empresaAtiva();
        const fila = items.map(i => i.id);
        let ponteiro = 0;
        const worker = async () => {
            while (ponteiro < fila.length) {
                const id = fila[ponteiro++];
                const item = itemsRef.current.find(i => i.id === id);
                if (item) await analisarItem(item, token, ea);
            }
        };
        await Promise.all(Array.from({ length: Math.min(CONCORRENCIA_ANALISE, fila.length) }, worker));
        if (pastaTitular && aplicarPastaATodas) {
            setItems(prev => prev.map(f => ({ ...f, titular: { modo: 'parte', parte: pastaTitular } })));
        }
        setAnalisando(false);
    };

    // ── Salvar ──

    const salvarTudo = async () => {
        setSalvando(true);
        const token = getToken();
        const ea = empresaAtiva();

        const pendentes = new Map<string, { nome: string; tipo: TipoPessoa; documento: string | null }>();
        items.forEach(item => {
            if (item.statusSalvar === 'concluido') return;
            if (!itemEntraNoSalvar(item)) return;
            if (item.titular?.modo === 'novo') {
                const chave = chaveDeduplicacaoTitular(item.titular.nome, item.titular.documento);
                if (!pendentes.has(chave)) pendentes.set(chave, { nome: item.titular.nome, tipo: item.titular.tipo, documento: item.titular.documento });
            }
        });

        const resolvidos = new Map<string, Titular>();
        for (const [chave, dadosTitular] of pendentes) {
            try {
                const resp = await fetch(`${API_URL}/empresa/certidoes/titulares`, {
                    method: 'POST',
                    headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json', 'X-Empresa-Id': String(ea?.id ?? '') },
                    body: JSON.stringify(dadosTitular),
                });
                const data = await resp.json();
                if (resp.ok && data.parte) resolvidos.set(chave, data.parte);
            } catch { /* item correspondente fica sem parte_id, mas ainda salva */ }
        }

        const empresasResumo = new Map<string, ResumoEmpresa>();
        const registrarResumo = (parteId: number | null, nome: string) => {
            const chave = parteId ? `p:${parteId}` : 'sem_titular';
            const atual = empresasResumo.get(chave);
            if (atual) atual.quantidade += 1;
            else empresasResumo.set(chave, { chave, parteId, nome, quantidade: 1 });
        };

        for (const item of items) {
            if (item.statusSalvar === 'concluido') continue;
            // "Já cadastrada" e não marcada "incluir mesmo assim" — não salva
            // (evita duplicar), e não conta em "para salvar"/"substituem vigentes".
            if (!itemEntraNoSalvar(item)) continue;
            setItems(prev => prev.map(f => (f.id === item.id ? { ...f, statusSalvar: 'salvando' } : f)));
            try {
                let parteId = parteIdDaSelecao(item.titular);
                let nomeTitular = item.titular?.modo === 'parte' ? item.titular.parte.nome : item.titular?.nome || 'Sem titular';
                if (!parteId && item.titular?.modo === 'novo') {
                    const chave = chaveDeduplicacaoTitular(item.titular.nome, item.titular.documento);
                    const resolvido = resolvidos.get(chave);
                    parteId = resolvido?.id ?? null;
                    if (resolvido) nomeTitular = resolvido.nome;
                }

                const res = await fetch(`${API_URL}/empresa/certidoes`, {
                    method: 'POST',
                    headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json', 'X-Empresa-Id': String(ea?.id ?? '') },
                    body: JSON.stringify({
                        nome: item.nome || item.file.name,
                        categoria_id: item.tipoId,
                        categoria: item.categoriaNome || null,
                        orgao_emissor: item.orgaoEmissor || null,
                        nome_envolvidos: item.nomeEnvolvidosLido || null,
                        parte_id: parteId,
                        data_emissao: item.dataEmissao || null,
                        data_vencimento: item.dataVencimento || null,
                        resultado: item.resultado,
                        possui_apontamentos_pendencias: item.possuiApontamentos,
                        certidao_ativa_monitoramento: false,
                        ativa: true,
                        empresa_id: ea?.id,
                    }),
                });
                if (!res.ok) throw new Error((await res.json().catch(() => ({}))).message || 'Erro ao salvar');
                const certData = await res.json();
                const certId = certData.certidao?.id;
                if (certId) {
                    const fd = new FormData();
                    fd.append('arquivo', item.file);
                    await fetch(`${API_URL}/empresa/certidoes/${certId}/upload-anexo`, { method: 'POST', headers: { Authorization: `Bearer ${token}` }, body: fd });
                    for (const apt of item.apontamentos) {
                        try {
                            await fetch(`${API_URL}/empresa/certidoes/${certId}/apontamentos`, {
                                method: 'POST',
                                headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json', 'X-Empresa-Id': String(ea?.id ?? '') },
                                body: JSON.stringify({ nome: apt.nome, descricao_apontamento: apt.descricao_apontamento || null, gravidade: apt.gravidade }),
                            });
                        } catch { /* apontamento isolado não deve travar o resto do lote */ }
                    }
                }
                registrarResumo(parteId, nomeTitular);
                setItems(prev => prev.map(f => (f.id === item.id ? { ...f, statusSalvar: 'concluido' } : f)));
            } catch (e: any) {
                setItems(prev => prev.map(f => (f.id === item.id ? { ...f, statusSalvar: 'erro', erroSalvar: e.message } : f)));
            }
        }

        setResumo([...empresasResumo.values()].sort((a, b) => b.quantidade - a.quantidade));
        setSalvando(false);
        // Itens deixados de fora ("já cadastrada", sem "incluir mesmo assim")
        // ficam para sempre com statusSalvar "pendente" — contam como
        // concluídos pra fins de avançar o passo.
        if (itemsRef.current.every(i => i.statusSalvar === 'concluido' || i.statusSalvar === 'erro' || !itemEntraNoSalvar(i))) {
            setPasso('concluido');
        }
    };

    const emAtencao = items.filter(itemPrecisaAtencao).length;
    const itensParaSalvar = items.filter(itemEntraNoSalvar);
    const jaCadastradasExcluidas = items.length - itensParaSalvar.length;
    const concluidos = items.filter(i => i.statusSalvar === 'concluido').length;
    const comErroSalvar = items.filter(i => i.statusSalvar === 'erro').length;
    const substituindo = itensParaSalvar.filter(i => i.substituira).length;
    const itemDetalhe = items.find(i => i.id === detalheId) ?? null;
    const verCertidaoJaCadastrada = (certidaoId: number, nome: string) => setVisualizandoLote({ open: true, certidaoId, nome });

    const passoIndex = PASSOS.findIndex(p => p.id === passo);

    return (
        <div className="space-y-6">
            <PageHeader
                level="section"
                onBack={() => {
                    if (analisando || salvando) return;
                    if (passo === 'conferir') setPasso('enviar');
                    else navigate('/certidoes');
                }}
                title="Cadastro em lote"
                description="Envie várias certidões de uma vez — a IA extrai os dados e sugere titular, tipo e resultado."
            />

            {/* Indicador de passos */}
            <div className="flex items-center gap-2">
                {PASSOS.map((p, idx) => (
                    <React.Fragment key={p.id}>
                        <div className={cn('flex items-center gap-2 rounded-full border px-3 py-1.5 text-xs font-semibold',
                            idx === passoIndex ? 'border-primary bg-primary/10 text-primary' : idx < passoIndex ? 'border-success/30 bg-success/10 text-success' : 'border-border bg-muted text-muted-foreground')}>
                            {idx < passoIndex ? <Check size={13} /> : <span>{idx + 1}</span>}
                            {p.label}
                        </div>
                        {idx < PASSOS.length - 1 && <ChevronRight size={14} className="text-muted-foreground/50" />}
                    </React.Fragment>
                ))}
            </div>

            {pastaTitular && passo !== 'concluido' && (
                <button
                    type="button"
                    onClick={() => setAplicarPastaATodas(v => !v)}
                    disabled={analisando || salvando}
                    className="flex w-full items-center gap-2 rounded-md border border-primary/30 bg-primary/5 px-4 py-3 text-left text-sm disabled:opacity-70"
                >
                    {aplicarPastaATodas ? <Check size={16} className="shrink-0 text-primary" /> : <span className="size-4 shrink-0 rounded border border-muted-foreground" />}
                    <span>Aplicar titular <strong>{pastaTitular.nome}</strong> a todas as certidões deste lote</span>
                </button>
            )}

            {/* ── ENVIAR ── */}
            {passo === 'enviar' && (
                <>
                    <Card className="shadow-none">
                        <CardContent className="p-8">
                            <div
                                onDragOver={e => { e.preventDefault(); setDragOver(true); }}
                                onDragLeave={() => setDragOver(false)}
                                onDrop={e => { e.preventDefault(); setDragOver(false); addFiles(e.dataTransfer.files); }}
                                onClick={() => inputRef.current?.click()}
                                className={cn('cursor-pointer rounded-lg border-2 border-dashed p-12 text-center transition-colors', dragOver ? 'border-primary bg-primary/5' : 'border-border hover:border-primary/50 hover:bg-muted/40')}
                            >
                                <Upload className="mx-auto mb-3 text-muted-foreground" size={40} />
                                <p className="font-semibold">Arraste arquivos aqui ou clique para selecionar</p>
                                <p className="mt-1 text-sm text-muted-foreground">PDF, JPG ou PNG — múltiplos arquivos permitidos</p>
                                <input ref={inputRef} type="file" multiple accept=".pdf,image/*" className="hidden" onChange={e => addFiles(e.target.files)} />
                            </div>
                        </CardContent>
                    </Card>

                    {items.length > 0 && (
                        <Card className="shadow-none">
                            <div className="flex items-center justify-between border-b border-border px-6 py-4">
                                <h3 className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                    {items.length} arquivo{items.length !== 1 ? 's' : ''} selecionado{items.length !== 1 ? 's' : ''}
                                </h3>
                                <Button variant="ghost" size="sm" onClick={removerTodos} className="text-destructive hover:text-destructive">Remover todos</Button>
                            </div>
                            <div className="divide-y divide-border">
                                {items.map(item => (
                                    <div key={item.id} className="flex items-center gap-3 px-6 py-3">
                                        <Upload size={13} className="shrink-0 text-muted-foreground" />
                                        <span className="min-w-0 flex-1 truncate text-sm font-medium">{item.file.name}</span>
                                        <span className="shrink-0 text-xs text-muted-foreground">({(item.file.size / 1024).toFixed(0)} KB)</span>
                                        <Button variant="ghost" size="icon" className="size-7 shrink-0 text-muted-foreground hover:text-destructive" onClick={() => removerItem(item.id)}>
                                            <X size={14} />
                                        </Button>
                                    </div>
                                ))}
                            </div>
                        </Card>
                    )}

                    <Card className="shadow-none">
                        <CardContent className="flex items-center justify-between p-4">
                            <p className="text-sm text-muted-foreground">
                                {items.length === 0 ? 'Nenhum arquivo selecionado' : `${items.length} arquivo${items.length !== 1 ? 's' : ''} — a IA analisa até 3 por vez`}
                            </p>
                            <div className="flex gap-3">
                                <Button variant="outline" onClick={() => navigate('/certidoes')}>Cancelar</Button>
                                <Button onClick={analisarTudo} disabled={items.length === 0}>
                                    <Bot size={16} /> Analisar com IA ({items.length})
                                </Button>
                            </div>
                        </CardContent>
                    </Card>
                </>
            )}

            {/* ── CONFERIR ── */}
            {passo === 'conferir' && (
                <>
                    {analisando && (
                        <Card className="shadow-none">
                            <CardContent className="flex items-center gap-3 p-4">
                                <Loader2 size={18} className="shrink-0 animate-spin text-primary" />
                                <div className="flex-1">
                                    <p className="text-sm font-semibold">
                                        Analisando com IA ({CONCORRENCIA_ANALISE} por vez)... {items.filter(i => i.statusAnalise === 'ok' || i.statusAnalise === 'erro').length}/{items.length}
                                    </p>
                                    <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-muted">
                                        <div className="h-full rounded-full bg-primary transition-all" style={{ width: `${(items.filter(i => i.statusAnalise === 'ok' || i.statusAnalise === 'erro').length / items.length) * 100}%` }} />
                                    </div>
                                </div>
                            </CardContent>
                        </Card>
                    )}

                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <p className="text-sm text-muted-foreground">
                            {items.length} arquivo{items.length !== 1 ? 's' : ''}{emAtencao > 0 ? ` · ${emAtencao} precisa${emAtencao !== 1 ? 'm' : ''} de atenção` : ''}
                        </p>
                        {selecionadas.size > 0 && (
                            <div className="flex items-center gap-2 rounded-md border border-primary/30 bg-primary/5 px-3 py-1.5 text-xs">
                                <span className="font-medium text-primary">{selecionadas.size} selecionada{selecionadas.size !== 1 ? 's' : ''}</span>
                                <Button size="sm" variant="outline" className="h-7" onClick={aplicarTitularASelecionadas}>Aplicar titular</Button>
                                <Button size="sm" variant="outline" className="h-7" onClick={aplicarTipoASelecionadas}>Aplicar tipo</Button>
                                <Button size="sm" variant="ghost" className="h-7" onClick={() => setSelecionadas(new Set())}>Limpar</Button>
                            </div>
                        )}
                    </div>

                    <TabelaConferenciaLote
                        items={items}
                        tipos={tipos}
                        selecionadas={selecionadas}
                        onToggleSelecionada={toggleSelecionada}
                        onToggleTodas={toggleTodas}
                        onChange={atualizarItem}
                        onAbrirDetalhe={setDetalheId}
                        onVerCertidao={verCertidaoJaCadastrada}
                        getToken={getToken}
                        apiUrl={API_URL}
                    />

                    <Card className="sticky bottom-4 shadow-none">
                        <CardContent className="flex flex-wrap items-center justify-between gap-3 p-4">
                            <div className="text-sm text-muted-foreground">
                                {itensParaSalvar.length} {itensParaSalvar.length !== 1 ? 'certidões' : 'certidão'} para salvar
                                {substituindo > 0 ? ` · ${substituindo} substitui${substituindo !== 1 ? 'em' : ''} vigente${substituindo !== 1 ? 's' : ''}` : ''}
                                {jaCadastradasExcluidas > 0 ? ` · ${jaCadastradasExcluidas} já cadastrada${jaCadastradasExcluidas !== 1 ? 's' : ''}` : ''}
                                {comErroSalvar > 0 ? ` · ${comErroSalvar} com erro` : ''}
                                {itensParaSalvar.length === 0 && jaCadastradasExcluidas > 0 && (
                                    <span className="mt-0.5 block text-xs text-muted-foreground">
                                        Todas já estão cadastradas — marque "incluir mesmo assim" na linha para salvar de novo.
                                    </span>
                                )}
                            </div>
                            <div className="flex gap-3">
                                <Button variant="outline" onClick={() => setPasso('enviar')} disabled={salvando || analisando}>Voltar</Button>
                                <Button onClick={salvarTudo} disabled={salvando || analisando || itensParaSalvar.length === 0}>
                                    {salvando ? <><Loader2 size={16} className="animate-spin" /> Salvando...</> : (
                                        <>Salvar {itensParaSalvar.length} {itensParaSalvar.length !== 1 ? 'certidões' : 'certidão'}</>
                                    )}
                                </Button>
                            </div>
                        </CardContent>
                    </Card>
                </>
            )}

            {/* ── CONCLUÍDO ── */}
            {passo === 'concluido' && (
                <Card className="shadow-none">
                    <CardContent className="space-y-5 p-6">
                        <div className="flex items-center gap-3 text-success">
                            <FileCheck2 size={22} />
                            <p className="text-lg font-semibold">{concluidos} certidão{concluidos !== 1 ? 'ões' : ''} salva{concluidos !== 1 ? 's' : ''}{comErroSalvar > 0 ? ` · ${comErroSalvar} com erro` : ''}</p>
                        </div>
                        <div className="divide-y divide-border rounded-lg border border-border">
                            {resumo.map(r => (
                                <div key={r.chave} className="flex items-center justify-between gap-3 px-4 py-3">
                                    <div className="flex items-center gap-2">
                                        {r.parteId ? <Building2 size={15} className="text-muted-foreground" /> : <User size={15} className="text-muted-foreground" />}
                                        <span className="text-sm font-medium">{r.nome}</span>
                                        <span className="text-xs text-muted-foreground">{r.quantidade} certidão{r.quantidade !== 1 ? 'ões' : ''}</span>
                                    </div>
                                    {r.parteId ? (
                                        <Button size="sm" variant="outline" onClick={() => navigate(`/certidoes/empresa/${r.parteId}`)}>Ver dossiê</Button>
                                    ) : (
                                        <Button size="sm" variant="outline" onClick={() => navigate('/certidoes?tab=todas&titular=sem_titular')}>Ver certidões</Button>
                                    )}
                                </div>
                            ))}
                        </div>
                        <div className="flex justify-end gap-3">
                            <Button variant="outline" onClick={() => navigate('/certidoes')}>Voltar ao painel</Button>
                        </div>
                    </CardContent>
                </Card>
            )}

            <DetalheLoteSheet item={itemDetalhe} onOpenChange={(open) => !open && setDetalheId(null)} onChange={(patch) => detalheId && atualizarItem(detalheId, patch)} />

            <VisualizadorCertidao
                open={visualizandoLote.open}
                onOpenChange={(open) => setVisualizandoLote(v => ({ ...v, open }))}
                certidaoId={visualizandoLote.certidaoId}
                nome={visualizandoLote.nome}
                getToken={getToken}
                apiUrl={API_URL}
            />
        </div>
    );
};

export default BatchLotePage;
