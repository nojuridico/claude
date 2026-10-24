import React, { useCallback, useEffect, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { toast } from 'sonner';
import { AlertTriangle, Check, CircleAlert, CircleDashed, Clock, Copy, Download, Eye, FileText, Loader2, Plus, RefreshCw } from 'lucide-react';

import { PageHeader } from '../../components/shell/PageHeader';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { Card, CardContent } from '../../components/ui/card';
import { Skeleton } from '../../components/ui/skeleton';
import { cn } from '../../lib/utils';
import { SeloRegularidade } from '../components/Certidoes/SeloRegularidade';
import { ChecklistEsfera } from '../components/Certidoes/ChecklistEsfera';
import { VisualizadorCertidao } from '../components/Certidoes/VisualizadorCertidao';
import {
    diasAteIso, fmtDataIso, formatarDocumento, GRAVIDADE_LABELS, GRAVIDADE_TONE, ORDEM_ESFERAS,
    type CertidaoDossie, type DossieResponse,
} from '../components/Certidoes/types';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const getToken = () => localStorage.getItem('empresa_token');
const empresaAtiva = () => {
    try {
        return JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
    } catch {
        return {};
    }
};

/**
 * T2 — dossiê de regularidade de uma empresa/pessoa: a resposta que o
 * Gustavo hoje monta manualmente antes de mandar ao cliente. Cabeçalho com
 * selo + % em dia, checklist por esfera e as pendências das certidões
 * positivas em destaque.
 */
export const CertidaoDossiePage: React.FC = () => {
    const { parteId } = useParams();
    const id = Number(parteId);
    const navigate = useNavigate();

    const [dados, setDados] = useState<DossieResponse | null>(null);
    const [carregando, setCarregando] = useState(true);
    const [erro, setErro] = useState<string | null>(null);
    const [copiado, setCopiado] = useState(false);
    const [gerandoRelatorio, setGerandoRelatorio] = useState(false);
    const [baixandoPacote, setBaixandoPacote] = useState(false);
    const [visualizando, setVisualizando] = useState<{ open: boolean; certidaoId: number | null; nome: string }>({ open: false, certidaoId: null, nome: '' });

    const carregar = useCallback(async () => {
        if (!id) return;
        setCarregando(true);
        setErro(null);
        try {
            const ea = empresaAtiva();
            const resp = await fetch(`${API_URL}/empresa/certidoes/dossie/${id}?empresa_id=${ea?.id ?? ''}`, {
                headers: { Authorization: `Bearer ${getToken()}`, 'X-Empresa-Id': String(ea?.id ?? '') },
            });
            if (!resp.ok) {
                setErro(resp.status === 404 ? 'Empresa/pessoa não encontrada.' : 'Não foi possível carregar o dossiê.');
                return;
            }
            setDados(await resp.json());
        } catch {
            setErro('Erro de conexão ao carregar o dossiê.');
        } finally {
            setCarregando(false);
        }
    }, [id]);

    useEffect(() => { carregar(); }, [carregar]);

    const copiarDocumento = async () => {
        if (!dados?.parte.documento) return;
        try {
            await navigator.clipboard.writeText(dados.parte.documento);
            setCopiado(true);
            toast.success('Documento copiado!');
            setTimeout(() => setCopiado(false), 1500);
        } catch {
            toast.error('Não foi possível copiar.');
        }
    };

    const baixarArquivo = async (url: string, nomeArquivo: string, onDone: () => void) => {
        try {
            const ea = empresaAtiva();
            const resp = await fetch(url, { headers: { Authorization: `Bearer ${getToken()}`, 'X-Empresa-Id': String(ea?.id ?? '') } });
            if (!resp.ok) throw new Error();
            const blob = await resp.blob();
            const objUrl = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = objUrl;
            a.download = nomeArquivo;
            document.body.appendChild(a);
            a.click();
            a.remove();
            window.URL.revokeObjectURL(objUrl);
        } catch {
            toast.error('Erro ao gerar o arquivo. Tente novamente.');
        } finally {
            onDone();
        }
    };

    const handleGerarRelatorio = () => {
        setGerandoRelatorio(true);
        baixarArquivo(
            `${API_URL}/empresa/certidoes/dossie/${id}/relatorio?empresa_id=${empresaAtiva()?.id ?? ''}`,
            `relatorio_${(dados?.parte.nome || 'empresa').replace(/[^\w-]+/g, '_')}.pdf`,
            () => setGerandoRelatorio(false)
        );
    };

    const handleBaixarPacote = () => {
        setBaixandoPacote(true);
        baixarArquivo(
            `${API_URL}/empresa/certidoes/dossie/${id}/pacote?empresa_id=${empresaAtiva()?.id ?? ''}`,
            `dossie_${(dados?.parte.nome || 'empresa').replace(/[^\w-]+/g, '_')}.pdf`,
            () => setBaixandoPacote(false)
        );
    };

    const irParaLote = () => {
        if (!dados) return;
        const qs = new URLSearchParams({
            parte_id: String(dados.parte.id),
            nome: dados.parte.nome,
            documento: dados.parte.documento || '',
            tipo: dados.parte.tipo,
        });
        navigate(`/certidoes/lote?${qs.toString()}`);
    };

    const handleAdicionar = (tipoId: number, tipoNome: string) => {
        if (!dados) return;
        const qs = new URLSearchParams({
            parte_id: String(dados.parte.id),
            nome: dados.parte.nome,
            documento: dados.parte.documento || '',
            tipo: dados.parte.tipo,
            tipo_id: String(tipoId),
            tipo_nome: tipoNome,
        });
        navigate(`/certidoes/nova?${qs.toString()}`);
    };

    const handleRenovar = (tipoId: number, tipoNome: string) => handleAdicionar(tipoId, tipoNome);

    const handleVisualizar = (certidao: CertidaoDossie) => setVisualizando({ open: true, certidaoId: certidao.id, nome: certidao.nome });

    // Data da certidão vigente mais próxima de vencer (para o cabeçalho) —
    // derivado no cliente, o backend não precisa carregar isso à parte.
    const itemProximo = dados
        ? dados.esferas
            .flatMap(e => e.itens)
            .filter(i => !!i.certidao && !!i.certidao.data_vencimento)
            .sort((a, b) => (a.certidao!.data_vencimento! < b.certidao!.data_vencimento! ? -1 : 1))[0]
        : undefined;
    const proximoVencimento = itemProximo?.certidao?.data_vencimento ?? null;
    // A janela de "vencendo" é por tipo: a cor segue a situação do item, não um número fixo de dias.
    const proximoEstaVencendo = itemProximo?.situacao === 'vencendo';

    if (carregando) {
        return (
            <div className="space-y-6">
                <Skeleton className="h-16 w-full" />
                <Skeleton className="h-24 w-full" />
                <Skeleton className="h-64 w-full" />
            </div>
        );
    }

    if (erro || !dados) {
        return (
            <div className="space-y-6">
                <PageHeader level="section" onBack={() => navigate('/certidoes')} title="Dossiê" description="" />
                <Card className="shadow-none">
                    <CardContent className="flex flex-col items-center gap-3 p-12 text-center">
                        <AlertTriangle className="text-muted-foreground/40" size={32} />
                        <p className="text-sm text-muted-foreground">{erro || 'Dossiê indisponível.'}</p>
                        <Button variant="outline" size="sm" onClick={carregar}>Tentar de novo</Button>
                    </CardContent>
                </Card>
            </div>
        );
    }

    const { parte, regularidade, exigidas_total, exigidas_em_dia, esferas, pendencias } = dados;

    // Pontos de atenção — mesma leitura do relatório PDF: positivas, vencidas,
    // não apresentadas e vencendo, só entre os tipos exigidos (positivas
    // sempre aparecem).
    const itens = [...esferas]
        .sort((a, b) => ORDEM_ESFERAS.indexOf(a.esfera) - ORDEM_ESFERAS.indexOf(b.esfera))
        .flatMap(e => e.itens);
    const exigidos = itens.filter(i => i.tipo.exigida);
    const vencidas = exigidos.filter(i => i.situacao === 'vencida');
    const naoApresentadas = exigidos.filter(i => i.situacao === 'faltando');
    const vencendo = exigidos.filter(i => i.situacao === 'vencendo');
    const positivas = pendencias.filter(p => (p.resultado ?? 'positiva') === 'positiva');
    const efeitoNegativa = pendencias.filter(p => p.resultado === 'positiva_efeito_negativa');

    const plural = (n: number, um: string, varios: string) => `${n} ${n === 1 ? um : varios}`;
    const motivos = [
        positivas.length && plural(positivas.length, 'certidão positiva', 'certidões positivas'),
        vencidas.length && plural(vencidas.length, 'certidão exigida vencida', 'certidões exigidas vencidas'),
        naoApresentadas.length && plural(naoApresentadas.length, 'certidão exigida não apresentada', 'certidões exigidas não apresentadas'),
        vencendo.length && plural(vencendo.length, 'certidão vencendo em breve', 'certidões vencendo em breve'),
    ].filter(Boolean) as string[];
    const conclusao = regularidade === 'regular'
        ? 'Todas as certidões exigidas estão válidas e sem apontamentos.'
        : motivos.length === 0
            ? 'Há certidões que precisam de conferência.'
            : motivos.length === 1
                ? `${motivos[0][0].toUpperCase()}${motivos[0].slice(1)}.`
                : `${motivos.slice(0, -1).join(', ').replace(/^./, c => c.toUpperCase())} e ${motivos[motivos.length - 1]}.`;

    const pct = exigidas_total > 0 ? Math.round((exigidas_em_dia / exigidas_total) * 100) : 0;
    const diasProx = proximoVencimento ? diasAteIso(proximoVencimento) : null;
    const temPontos = positivas.length + vencidas.length + naoApresentadas.length + vencendo.length + efeitoNegativa.length > 0;

    return (
        <div className="space-y-5">
            <PageHeader
                level="section"
                onBack={() => navigate('/certidoes')}
                eyebrow="Dossiê de regularidade"
                title={parte.nome}
                actions={
                    <>
                        <Button variant="outline" size="sm" onClick={handleGerarRelatorio} disabled={gerandoRelatorio}>
                            {gerandoRelatorio ? <Loader2 size={14} className="animate-spin" /> : <FileText size={14} />}
                            Relatório PDF
                        </Button>
                        <Button variant="outline" size="sm" onClick={handleBaixarPacote} disabled={baixandoPacote} title="Relatório seguido de todas as certidões vigentes, em um PDF só">
                            {baixandoPacote ? <Loader2 size={14} className="animate-spin" /> : <Download size={14} />}
                            Relatório + certidões
                        </Button>
                        <Button size="sm" onClick={irParaLote}>
                            <Plus size={14} /> Adicionar certidões
                        </Button>
                    </>
                }
            />

            {/* Resumo: documento, situação com a conclusão, % em dia e próximo vencimento */}
            <Card className="gap-0 py-0 shadow-none">
                <CardContent className="grid gap-px overflow-hidden rounded-lg bg-border p-0 md:grid-cols-[minmax(0,1.8fr)_minmax(0,1fr)_minmax(0,1fr)]">
                    <div className="bg-card p-5">
                        <div className="flex flex-wrap items-center gap-3">
                            <SeloRegularidade regularidade={regularidade} size="lg" />
                            <button type="button" onClick={copiarDocumento} className="inline-flex items-center gap-1.5 text-sm tabular-nums text-muted-foreground hover:text-primary" title="Copiar documento">
                                {parte.tipo === 'pj' ? 'CNPJ' : 'CPF'} {formatarDocumento(parte.documento)}
                                {copiado ? <Check size={13} className="text-success" /> : <Copy size={13} />}
                            </button>
                        </div>
                        <p className="mt-3 text-sm text-foreground">{conclusao}</p>
                    </div>
                    <div className="bg-card p-5">
                        <p className="text-xs font-medium text-muted-foreground">Exigidas em dia</p>
                        <p className="mt-1 text-2xl font-semibold tabular-nums tracking-tight">
                            {exigidas_em_dia}<span className="text-base font-normal text-muted-foreground"> de {exigidas_total}</span>
                        </p>
                        <div className="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-muted">
                            <div className={cn('h-full rounded-full', regularidade === 'regular' ? 'bg-success' : regularidade === 'atencao' ? 'bg-warning' : 'bg-destructive')} style={{ width: `${pct}%` }} />
                        </div>
                    </div>
                    <div className="bg-card p-5">
                        <p className="text-xs font-medium text-muted-foreground">Próximo vencimento</p>
                        {proximoVencimento ? (
                            <>
                                <p className="mt-1 text-2xl font-semibold tabular-nums tracking-tight">{fmtDataIso(proximoVencimento)}</p>
                                <p className={cn('mt-1 text-xs', diasProx !== null && diasProx < 0 ? 'text-destructive' : proximoEstaVencendo || diasProx === 0 ? 'text-warning' : 'text-muted-foreground')}>
                                    {diasProx === null ? '' : diasProx < 0 ? `venceu há ${-diasProx} ${diasProx === -1 ? 'dia' : 'dias'}` : diasProx === 0 ? 'vence hoje' : `em ${diasProx} ${diasProx === 1 ? 'dia' : 'dias'}`}
                                </p>
                            </>
                        ) : (
                            <p className="mt-1 text-sm text-muted-foreground">Nenhuma certidão vigente</p>
                        )}
                    </div>
                </CardContent>
            </Card>

            {/* Pontos de atenção */}
            {temPontos && (
                <section className="space-y-2">
                    <h2 className="text-sm font-semibold text-foreground">Pontos de atenção</h2>
                    <Card className="gap-0 overflow-hidden py-0 shadow-none">
                        <CardContent className="divide-y divide-border p-0">
                            {positivas.map(p => (
                                <div key={p.certidao_id} className="flex gap-4 border-l-2 border-l-destructive px-5 py-4">
                                    <CircleAlert size={16} className="mt-0.5 shrink-0 text-destructive" />
                                    <div className="min-w-0 flex-1">
                                        <p className="text-sm">
                                            <span className="font-semibold text-destructive">Positiva</span>
                                            <span className="text-muted-foreground"> · </span>
                                            <span className="font-medium text-foreground">{p.tipo.nome}</span>
                                            {p.data_emissao && <span className="text-muted-foreground"> · emitida em {fmtDataIso(p.data_emissao)}</span>}
                                        </p>
                                        {p.apontamentos.length > 0 ? (
                                            <ul className="mt-2 space-y-1.5">
                                                {p.apontamentos.map(a => (
                                                    <li key={a.id} className="text-sm leading-snug">
                                                        <span className="font-medium text-foreground">{a.nome}</span>
                                                        {a.descricao_apontamento && <span className="text-muted-foreground"> — {a.descricao_apontamento}</span>}
                                                        <Badge variant="outline" className={cn('ml-2 align-middle text-[10px]', GRAVIDADE_TONE[a.gravidade])}>{GRAVIDADE_LABELS[a.gravidade]}</Badge>
                                                    </li>
                                                ))}
                                            </ul>
                                        ) : (
                                            <p className="mt-1 text-sm text-muted-foreground">Apontamentos não detalhados — confira a certidão.</p>
                                        )}
                                    </div>
                                    <Button size="sm" variant="ghost" className="h-8 shrink-0" onClick={() => setVisualizando({ open: true, certidaoId: p.certidao_id, nome: p.tipo.nome })}>
                                        <Eye size={14} /> Ver certidão
                                    </Button>
                                </div>
                            ))}

                            {vencidas.map(i => (
                                <div key={i.tipo.id} className="flex items-center gap-4 border-l-2 border-l-destructive px-5 py-3">
                                    <CircleAlert size={16} className="shrink-0 text-destructive" />
                                    <p className="min-w-0 flex-1 text-sm">
                                        <span className="font-semibold text-destructive">Vencida</span>
                                        <span className="text-muted-foreground"> · </span>
                                        <span className="font-medium">{i.tipo.nome}</span>
                                        <span className="text-muted-foreground"> · venceu em {fmtDataIso(i.certidao?.data_vencimento)}</span>
                                    </p>
                                    <Button size="sm" variant="outline" className="h-8 shrink-0" onClick={() => handleRenovar(i.tipo.id, i.tipo.nome)}>
                                        <RefreshCw size={14} /> Renovar
                                    </Button>
                                </div>
                            ))}

                            {naoApresentadas.length > 0 && (
                                <div className="flex gap-4 border-l-2 border-l-muted-foreground/40 px-5 py-3">
                                    <CircleDashed size={16} className="mt-0.5 shrink-0 text-muted-foreground" />
                                    <div className="min-w-0 flex-1">
                                        <p className="text-sm">
                                            <span className="font-semibold">{plural(naoApresentadas.length, 'certidão exigida não apresentada', 'certidões exigidas não apresentadas')}</span>
                                        </p>
                                        <div className="mt-2 flex flex-wrap gap-1.5">
                                            {naoApresentadas.map(i => (
                                                <button
                                                    key={i.tipo.id}
                                                    type="button"
                                                    onClick={() => handleAdicionar(i.tipo.id, i.tipo.nome)}
                                                    className="inline-flex items-center gap-1 rounded-md border border-dashed border-border px-2 py-1 text-xs text-foreground transition-colors hover:border-primary/50 hover:bg-primary/5 hover:text-primary"
                                                >
                                                    <Plus size={12} /> {i.tipo.nome}
                                                </button>
                                            ))}
                                        </div>
                                    </div>
                                </div>
                            )}

                            {vencendo.map(i => {
                                const d = i.certidao?.data_vencimento ? diasAteIso(i.certidao.data_vencimento) : 0;
                                return (
                                    <div key={i.tipo.id} className="flex items-center gap-4 border-l-2 border-l-warning px-5 py-3">
                                        <Clock size={16} className="shrink-0 text-warning" />
                                        <p className="min-w-0 flex-1 text-sm">
                                            <span className="font-semibold text-warning">{d <= 0 ? 'Vence hoje' : `Vence em ${d} ${d === 1 ? 'dia' : 'dias'}`}</span>
                                            <span className="text-muted-foreground"> · </span>
                                            <span className="font-medium">{i.tipo.nome}</span>
                                            <span className="text-muted-foreground"> · {fmtDataIso(i.certidao?.data_vencimento)}</span>
                                        </p>
                                        <Button size="sm" variant="outline" className="h-8 shrink-0" onClick={() => handleRenovar(i.tipo.id, i.tipo.nome)}>
                                            <RefreshCw size={14} /> Renovar
                                        </Button>
                                    </div>
                                );
                            })}

                            {efeitoNegativa.map(p => (
                                <div key={p.certidao_id} className="flex items-center gap-4 border-l-2 border-l-warning px-5 py-3">
                                    <AlertTriangle size={16} className="shrink-0 text-warning" />
                                    <p className="min-w-0 flex-1 text-sm">
                                        <span className="font-semibold text-warning">Positiva com efeito de negativa</span>
                                        <span className="text-muted-foreground"> · </span>
                                        <span className="font-medium">{p.tipo.nome}</span>
                                        <span className="text-muted-foreground"> · regular, com débitos de exigibilidade suspensa</span>
                                    </p>
                                    <Button size="sm" variant="ghost" className="h-8 shrink-0" onClick={() => setVisualizando({ open: true, certidaoId: p.certidao_id, nome: p.tipo.nome })}>
                                        <Eye size={14} /> Ver
                                    </Button>
                                </div>
                            ))}
                        </CardContent>
                    </Card>
                </section>
            )}

            <section className="space-y-2">
                <h2 className="text-sm font-semibold text-foreground">Certidões</h2>
                <ChecklistEsfera esferas={esferas} onVisualizar={handleVisualizar} onRenovar={handleRenovar} onAdicionar={handleAdicionar} />
            </section>

            <VisualizadorCertidao
                open={visualizando.open}
                onOpenChange={open => setVisualizando(v => ({ ...v, open }))}
                certidaoId={visualizando.certidaoId}
                nome={visualizando.nome}
                getToken={getToken}
                apiUrl={API_URL}
            />
        </div>
    );
};

export default CertidaoDossiePage;
