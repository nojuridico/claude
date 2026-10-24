import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import {
    AlertTriangle, Building2, CheckCircle2, FileStack, FileText, Link2, Loader2, Pencil,
    Play, RotateCcw, Sparkles, Trash2, XCircle,
} from 'lucide-react';
import { toast } from 'sonner';

import { PageHeader } from '../../../components/shell/PageHeader';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { Label } from '../../../components/ui/label';
import { Textarea } from '../../../components/ui/textarea';
import { Timeline, type TimelineItem } from '../../../components/ui/timeline';
import { cn } from '../../../lib/utils';
import ChecklistEditor from '../../components/Societario/ChecklistEditor';
import GerarDocumentosModal from '../../components/Societario/GerarDocumentosModal';
import ObrigacaoForm from '../../components/Societario/ObrigacaoForm';
import { useHabilidade } from '../../hooks/useHabilidade';
import {
    COR_DA_CRITICIDADE,
    CRITICIDADES,
    ErroApi,
    MOTIVO_MINIMO,
    PAPEIS_DE_DOCUMENTO,
    RECORRENCIAS,
    STATUS_DA_OBRIGACAO,
    STATUS_DO_ATO,
    TIPOS_DE_EVENTO_DA_OBRIGACAO,
    TIPOS_DE_OBRIGACAO,
    atribuirResponsavel,
    buscarDocumentosDaEmpresa,
    cancelarObrigacao,
    concluirObrigacao,
    desvincularDocumentoDaObrigacao,
    empresaAtivaId,
    formatarCompetencia,
    formatarDataHora,
    formatarPrazo,
    getAto,
    getObrigacao,
    listarAtos,
    listarUsuariosDaEmpresa,
    mensagemDeErro,
    mudarStatusDaObrigacao,
    prazoRelativo,
    vincularDocumentoNaObrigacao,
    type Ato,
    type DocumentoDaEmpresa,
    type DocumentoDoAto,
    type ObrigacaoDetalhe,
    type PapelDocumento,
    type UsuarioResumo,
} from '../../services/societarioApi';

const campoClasse =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50';

const Dado: React.FC<{ rotulo: string; children: React.ReactNode }> = ({ rotulo, children }) => (
    <div>
        <p className="text-[11px] font-medium uppercase text-muted-foreground">{rotulo}</p>
        <div className="mt-0.5 text-sm text-foreground">{children}</div>
    </div>
);

const ROTULO_DO_PAPEL: Record<PapelDocumento, string> = PAPEIS_DE_DOCUMENTO.reduce(
    (mapa, item) => ({ ...mapa, [item.valor]: item.rotulo }),
    {} as Record<PapelDocumento, string>
);

/**
 * A ficha da obrigação: o que falta fazer, quem responde, o que comprova e o
 * que já aconteceu.
 *
 * Nenhuma guarda de domínio é reimplementada aqui: `pode_editar` vem do
 * backend (é `estaAberta()`), e todo 422 é mostrado com o texto que o servidor
 * mandou — ele escreve em pt-BR e aponta o caminho certo ("use concluir", "use
 * cancelar", "conclua os itens ou use concluir mesmo assim").
 *
 * Toda ação recarrega a obrigação **inclusive quando falha**: um 422 pode ser a
 * guarda de negócio (o servidor não mudou) ou uma corrida — outra pessoa
 * concluiu a obrigação entre o GET e este clique. No segundo caso, sem o reload
 * a tela continuaria oferecendo botões de um estado que não existe mais.
 */
export const ObrigacaoDetalhePage: React.FC = () => {
    const { id } = useParams();
    const obrigacaoId = Number(id);
    const navigate = useNavigate();
    const { temHabilidade } = useHabilidade(empresaAtivaId());
    const podeEditar = temHabilidade('societario.editar');
    const podeGerarDocumentos = temHabilidade('societario.gerar_documentos');

    const [detalhe, setDetalhe] = useState<ObrigacaoDetalhe | null>(null);
    const [carregando, setCarregando] = useState(true);
    const [ocupado, setOcupado] = useState(false);
    const [usuarios, setUsuarios] = useState<UsuarioResumo[]>([]);
    const [formAberto, setFormAberto] = useState(false);
    const [modalGerarDocumentos, setModalGerarDocumentos] = useState(false);

    // Concluir
    const [modalConcluir, setModalConcluir] = useState(false);
    const [forcar, setForcar] = useState(false);
    const [motivoConclusao, setMotivoConclusao] = useState('');
    const [atoEscolhido, setAtoEscolhido] = useState<number | ''>('');
    const [atos, setAtos] = useState<Ato[]>([]);

    // Cancelar
    const [modalCancelar, setModalCancelar] = useState(false);
    const [motivoCancelamento, setMotivoCancelamento] = useState('');

    // Vincular documento
    const [modalDocumento, setModalDocumento] = useState(false);

    const carregar = useCallback(async () => {
        try {
            setDetalhe(await getObrigacao(obrigacaoId));
        } catch (erro) {
            toast.error(mensagemDeErro(erro, 'Erro ao carregar a obrigação.'));
            if (erro instanceof ErroApi && erro.status === 404) navigate('/societario/obrigacoes');
        } finally {
            setCarregando(false);
        }
    }, [obrigacaoId, navigate]);

    useEffect(() => { if (obrigacaoId) carregar(); }, [obrigacaoId, carregar]);

    useEffect(() => {
        (async () => {
            try {
                setUsuarios(await listarUsuariosDaEmpresa());
            } catch {
                // Exige `usuarios.visualizar`: sem isso o campo de responsável
                // fica desabilitado com a explicação, e o resto funciona.
            }
        })();
    }, []);

    const obrigacao = detalhe?.obrigacao;
    const sociedadeId = obrigacao?.sociedade_id;

    // Os atos da sociedade alimentam o "ato que cumpriu" do modal de conclusão.
    // O backend recusa ato de outra sociedade (422 `ato_de_outra_sociedade`),
    // então a lista já vem escopada — o erro fica reservado a uma corrida.
    useEffect(() => {
        if (!sociedadeId) return;
        (async () => {
            try {
                const resposta = await listarAtos(sociedadeId, { per_page: 100 });
                setAtos(resposta.data);
            } catch {
                // Sem a lista, o campo de ato some do modal; concluir sem ato
                // continua sendo o caminho normal.
            }
        })();
    }, [sociedadeId]);

    const executar = async (acao: () => Promise<{ message?: string }>, padrao: string) => {
        setOcupado(true);
        try {
            const resposta = await acao();
            toast.success(resposta.message || padrao);
            return true;
        } catch (erro) {
            toast.error(mensagemDeErro(erro, padrao));
            return false;
        } finally {
            await carregar();
            setOcupado(false);
        }
    };

    const trilha: TimelineItem[] = useMemo(
        () =>
            (detalhe?.eventos ?? []).map((evento) => {
                // As transições não têm colunas próprias: `de`/`para` moram em
                // `dados`. A descrição que o backend escreveu vem primeiro.
                const dados = (evento.dados ?? {}) as { de?: string; para?: string };
                const transicao =
                    dados.de || dados.para
                        ? `${STATUS_DA_OBRIGACAO[dados.de as keyof typeof STATUS_DA_OBRIGACAO] || dados.de || '—'} → ${
                              STATUS_DA_OBRIGACAO[dados.para as keyof typeof STATUS_DA_OBRIGACAO] || dados.para || '—'
                          }`
                        : null;
                return {
                    titulo: TIPOS_DE_EVENTO_DA_OBRIGACAO[evento.tipo_evento] || evento.tipo_evento,
                    subtitulo: evento.descricao || undefined,
                    descricao: [transicao, evento.user ? `por ${evento.user.nome}` : null].filter(Boolean).join(' · ') || undefined,
                    data: formatarDataHora(evento.criado_em),
                    status: evento.tipo_evento === 'cancelada' ? 'pendente' : 'ok',
                };
            }),
        [detalhe]
    );

    if (carregando && !detalhe) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 className="size-8 animate-spin text-primary" />
            </div>
        );
    }

    if (!detalhe || !obrigacao) return null;

    const aberta = obrigacao.pode_editar;
    const podeMexer = podeEditar && aberta;
    const pendentes = (detalhe.checklist ?? []).filter((i) => !i.concluido);
    const criticidade = obrigacao.criticidade;

    return (
        <div className="space-y-6">
            <PageHeader
                level="section"
                eyebrow={[
                    obrigacao.sociedade?.razao_social || `Sociedade #${obrigacao.sociedade_id}`,
                    TIPOS_DE_OBRIGACAO[obrigacao.tipo] || obrigacao.tipo,
                    obrigacao.competencia ? `competência ${formatarCompetencia(obrigacao.competencia)}` : null,
                ].filter(Boolean).join(' · ')}
                title={obrigacao.titulo}
                description={obrigacao.descricao || undefined}
                onBack={() => navigate('/societario/obrigacoes')}
                actions={
                    <>
                        <Badge
                            variant="outline"
                            className={cn(
                                'border-transparent text-[10px] font-bold uppercase',
                                obrigacao.status === 'concluida' && 'bg-success/10 text-success',
                                obrigacao.status === 'cancelada' && 'bg-destructive/10 text-destructive',
                                aberta && 'bg-primary/10 text-primary'
                            )}
                        >
                            {STATUS_DA_OBRIGACAO[obrigacao.status] || obrigacao.status}
                        </Badge>
                        {criticidade && criticidade !== 'nenhuma' && (
                            <Badge variant="outline" className={cn('border-transparent text-[10px] font-bold uppercase', COR_DA_CRITICIDADE[criticidade])}>
                                {CRITICIDADES[criticidade]}
                            </Badge>
                        )}
                        <Button variant="outline" size="sm" onClick={() => navigate(`/societario/sociedades/${obrigacao.sociedade_id}`)}>
                            <Building2 className="mr-2 size-4" />
                            {obrigacao.sociedade?.razao_social || 'Sociedade'}
                        </Button>
                        {podeGerarDocumentos && aberta && (
                            <Button variant="outline" size="sm" onClick={() => setModalGerarDocumentos(true)}>
                                <Sparkles className="mr-2 size-4" /> Gerar documentos
                            </Button>
                        )}
                        {podeMexer && (
                            <Button variant="outline" size="sm" onClick={() => setFormAberto(true)}>
                                <Pencil className="mr-2 size-4" /> Editar
                            </Button>
                        )}
                    </>
                }
            />

            {/* ------------------------------------------------------- dados */}
            <Card className="shadow-none">
                <CardContent className="grid gap-5 p-5 sm:grid-cols-2 lg:grid-cols-4">
                    <Dado rotulo="Data limite">
                        <p className={cn('font-medium', !obrigacao.data_limite && 'text-muted-foreground')}>
                            {formatarPrazo(obrigacao.data_limite)}
                        </p>
                        {aberta && (
                            <p className={cn('text-xs', criticidade === 'vencida' ? 'text-destructive' : 'text-muted-foreground')}>
                                {prazoRelativo(obrigacao.data_limite)}
                            </p>
                        )}
                    </Dado>

                    <Dado rotulo="Responsável">
                        {podeEditar ? (
                            // Continua disponível na obrigação encerrada: o
                            // backend abre essa exceção de propósito (quem
                            // responde por um arquivo pode mudar depois do fim).
                            <select
                                className={campoClasse}
                                value={obrigacao.responsavel?.id ?? ''}
                                disabled={ocupado || usuarios.length === 0}
                                onChange={(e) =>
                                    executar(
                                        () => atribuirResponsavel(obrigacaoId, Number(e.target.value) || null),
                                        'Responsável atualizado.'
                                    )
                                }
                            >
                                <option value="">Sem responsável</option>
                                {usuarios.map((u) => (
                                    <option key={u.id} value={u.id}>{u.nome}</option>
                                ))}
                            </select>
                        ) : (
                            obrigacao.responsavel?.nome || <span className="text-muted-foreground">Sem responsável</span>
                        )}
                        {podeEditar && usuarios.length === 0 && (
                            <p className="mt-1 text-[11px] text-muted-foreground">
                                {obrigacao.responsavel?.nome
                                    ? `Atual: ${obrigacao.responsavel.nome}. `
                                    : ''}
                                Trocar exige a habilidade do módulo Usuários.
                            </p>
                        )}
                    </Dado>

                    <Dado rotulo="Origem">
                        {obrigacao.origem === 'regra' ? 'Gerada pela regra da sociedade' : 'Criada manualmente'}
                        <p className="text-xs text-muted-foreground">
                            Recorrência: {RECORRENCIAS[obrigacao.recorrencia] || obrigacao.recorrencia}
                        </p>
                    </Dado>

                    <Dado rotulo="Alertas (dias antes)">
                        {(obrigacao.alertas_efetivos ?? []).length === 0
                            ? '—'
                            : obrigacao.alertas_efetivos.join(' · ')}
                        <p className="text-xs text-muted-foreground">
                            {obrigacao.alertas_dias ? 'Override desta obrigação' : 'Herdados da regra / do padrão'}
                        </p>
                    </Dado>

                    {obrigacao.ato && (
                        <Dado rotulo="Ato que cumpriu">
                            <button
                                type="button"
                                className="text-left text-primary hover:underline"
                                onClick={() => navigate(`/societario/atos/${obrigacao.ato?.id}`)}
                            >
                                {obrigacao.ato.numero} · {obrigacao.ato.titulo}
                            </button>
                            <p className="text-xs text-muted-foreground">{STATUS_DO_ATO[obrigacao.ato.status] || obrigacao.ato.status}</p>
                        </Dado>
                    )}

                    {obrigacao.concluida_em && (
                        <Dado rotulo="Concluída">
                            {formatarDataHora(obrigacao.concluida_em)}
                            {obrigacao.concluida_por_usuario && (
                                <p className="text-xs text-muted-foreground">por {obrigacao.concluida_por_usuario.nome}</p>
                            )}
                        </Dado>
                    )}

                    {obrigacao.cancelada_em && (
                        <Dado rotulo="Cancelada">
                            {formatarDataHora(obrigacao.cancelada_em)}
                            {obrigacao.cancelada_por_usuario && (
                                <p className="text-xs text-muted-foreground">por {obrigacao.cancelada_por_usuario.nome}</p>
                            )}
                            {obrigacao.motivo_cancelamento && (
                                <p className="mt-1 text-xs text-muted-foreground">“{obrigacao.motivo_cancelamento}”</p>
                            )}
                        </Dado>
                    )}
                </CardContent>
            </Card>

            {/* ------------------------------------------------------- ações */}
            {podeMexer && (
                <div className="flex flex-wrap gap-2">
                    {obrigacao.status === 'pendente' ? (
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={ocupado}
                            onClick={() => executar(() => mudarStatusDaObrigacao(obrigacaoId, 'em_andamento'), 'Obrigação iniciada.')}
                        >
                            <Play className="mr-2 size-4" /> Iniciar
                        </Button>
                    ) : (
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={ocupado}
                            onClick={() => executar(() => mudarStatusDaObrigacao(obrigacaoId, 'pendente'), 'Obrigação voltou para pendente.')}
                        >
                            <RotateCcw className="mr-2 size-4" /> Voltar para pendente
                        </Button>
                    )}
                    <Button
                        size="sm"
                        disabled={ocupado}
                        onClick={() => { setForcar(false); setMotivoConclusao(''); setAtoEscolhido(''); setModalConcluir(true); }}
                    >
                        <CheckCircle2 className="mr-2 size-4" /> Concluir
                    </Button>
                    <Button size="sm" variant="outline" disabled={ocupado} onClick={() => { setMotivoCancelamento(''); setModalCancelar(true); }}>
                        <XCircle className="mr-2 size-4" /> Cancelar
                    </Button>
                </div>
            )}

            {!aberta && (
                <div className="flex items-start gap-2 rounded-md border border-border bg-muted/40 p-3">
                    <AlertTriangle className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                    <p className="text-xs text-muted-foreground">
                        Obrigação {obrigacao.status === 'concluida' ? 'concluída' : 'cancelada'}: o checklist e os dados
                        ficam como estavam. Só o responsável e os documentos vinculados ainda podem mudar — a via
                        registrada costuma voltar da Junta depois do fim.
                    </p>
                </div>
            )}

            <div className="grid gap-4 lg:grid-cols-3">
                {/* -------------------------------------------------- checklist */}
                <Card className="shadow-none lg:col-span-2">
                    <CardHeader className="border-b pb-3">
                        <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">
                            Checklist ({obrigacao.checklist.concluidos}/{obrigacao.checklist.total})
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="p-5">
                        <ChecklistEditor
                            obrigacaoId={obrigacaoId}
                            itens={detalhe.checklist ?? []}
                            podeEditar={podeMexer}
                            onAtualizado={(resposta) =>
                                setDetalhe((atual) =>
                                    atual
                                        ? {
                                              ...atual,
                                              checklist: resposta.itens,
                                              // O resumo volta em toda resposta do
                                              // checklist: o "X/Y" do cabeçalho anda
                                              // junto sem um GET a mais.
                                              obrigacao: { ...atual.obrigacao, ...resposta.obrigacao },
                                          }
                                        : atual
                                )
                            }
                        />
                    </CardContent>
                </Card>

                {/* ----------------------------------------------------- trilha */}
                <Card className="shadow-none">
                    <CardHeader className="border-b pb-3">
                        <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">Trilha</CardTitle>
                    </CardHeader>
                    <CardContent className="max-h-[520px] overflow-y-auto p-5">
                        <Timeline itens={trilha} vazio="Nenhum evento registrado." />
                    </CardContent>
                </Card>
            </div>

            {/* --------------------------------------------------- documentos */}
            <Card className="shadow-none">
                <CardHeader className="flex flex-row items-center justify-between border-b pb-3">
                    <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">
                        Documentos vinculados ({(detalhe.documentos ?? []).length})
                    </CardTitle>
                    {podeEditar && (
                        <Button size="sm" variant="outline" onClick={() => setModalDocumento(true)}>
                            <Link2 className="mr-1.5 size-4" /> Vincular documento
                        </Button>
                    )}
                </CardHeader>
                <CardContent className="p-0">
                    {(detalhe.documentos ?? []).length === 0 ? (
                        <div className="py-12 text-center">
                            <FileText className="mx-auto mb-2 size-8 text-muted-foreground/30" />
                            <p className="text-sm text-muted-foreground">Nenhum documento vinculado.</p>
                            <p className="mt-1 text-xs text-muted-foreground/70">
                                Aqui se aponta o que comprova a obrigação — o arquivo em si mora no ato ou no módulo Documentos.
                            </p>
                        </div>
                    ) : (
                        <ul className="divide-y divide-border">
                            {detalhe.documentos.map((documento) => (
                                <li key={documento.id} className="flex items-center gap-3 px-5 py-3">
                                    <FileText className="size-4 shrink-0 text-muted-foreground" />
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm font-medium">{documento.titulo || documento.nome || 'Documento'}</p>
                                        <p className="truncate text-xs text-muted-foreground">
                                            {documento.origem === 'ato_documento'
                                                ? `Documento do ato #${documento.ato_id}${documento.papel ? ` · ${ROTULO_DO_PAPEL[documento.papel] || documento.papel}` : ''}`
                                                : 'Documento da empresa'}
                                            {' · '}
                                            {formatarDataHora(documento.criado_em)}
                                        </p>
                                    </div>
                                    {documento.origem === 'ato_documento' && documento.ato_id && (
                                        <Button size="sm" variant="ghost" onClick={() => navigate(`/societario/atos/${documento.ato_id}`)}>
                                            <FileStack className="size-4" />
                                        </Button>
                                    )}
                                    {podeEditar && (
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            className="text-destructive hover:text-destructive"
                                            disabled={ocupado}
                                            onClick={() => {
                                                if (!window.confirm('Desvincular este documento da obrigação? O arquivo não é excluído.')) return;
                                                executar(
                                                    () => desvincularDocumentoDaObrigacao(obrigacaoId, documento.id),
                                                    'Documento desvinculado.'
                                                );
                                            }}
                                        >
                                            <Trash2 className="size-4" />
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </CardContent>
            </Card>

            {/* ------------------------------------------------ modal concluir */}
            <Dialog open={modalConcluir} onOpenChange={(v) => !v && setModalConcluir(false)}>
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Concluir a obrigação</DialogTitle>
                        <DialogDescription>
                            A conclusão é um ponto final datado: depois dela o checklist e os dados não mudam mais.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="space-y-4">
                        {pendentes.length > 0 && (
                            <div className="rounded-md border border-warning/40 bg-warning/5 p-3">
                                <p className="flex items-center gap-2 text-sm font-medium text-warning">
                                    <AlertTriangle className="size-4" />
                                    {pendentes.length} item(ns) do checklist em aberto
                                </p>
                                <ul className="mt-2 list-disc space-y-0.5 pl-5 text-xs text-muted-foreground">
                                    {pendentes.map((item) => (
                                        <li key={item.id}>{item.descricao}</li>
                                    ))}
                                </ul>
                            </div>
                        )}

                        <label className="flex items-start gap-2 text-sm">
                            <input
                                type="checkbox"
                                className="mt-0.5"
                                checked={forcar}
                                onChange={(e) => setForcar(e.target.checked)}
                            />
                            <span>
                                Concluir mesmo assim
                                <span className="block text-xs text-muted-foreground">
                                    Exige um motivo — mesmo com o checklist completo. A declaração fica na trilha.
                                </span>
                            </span>
                        </label>

                        {forcar && (
                            <div>
                                <Label className="mb-1.5 block text-xs">Motivo *</Label>
                                <Textarea
                                    rows={3}
                                    value={motivoConclusao}
                                    onChange={(e) => setMotivoConclusao(e.target.value)}
                                    placeholder={`Pelo menos ${MOTIVO_MINIMO} caracteres.`}
                                />
                            </div>
                        )}

                        {atos.length > 0 && (
                            <div>
                                <Label className="mb-1.5 block text-xs">Ato que cumpriu (opcional)</Label>
                                <select className={campoClasse} value={atoEscolhido} onChange={(e) => setAtoEscolhido(Number(e.target.value) || '')}>
                                    <option value="">Nenhum</option>
                                    {atos.map((ato) => (
                                        <option key={ato.id} value={ato.id}>
                                            {ato.numero} · {ato.titulo}
                                        </option>
                                    ))}
                                </select>
                                <p className="mt-1 text-[11px] text-muted-foreground">
                                    Só atos desta sociedade — o backend recusa os de outra.
                                </p>
                            </div>
                        )}
                    </div>

                    <DialogFooter>
                        <Button variant="outline" onClick={() => setModalConcluir(false)} disabled={ocupado}>Voltar</Button>
                        <Button
                            disabled={ocupado || (forcar && motivoConclusao.trim().length < MOTIVO_MINIMO)}
                            onClick={async () => {
                                const ok = await executar(
                                    () =>
                                        concluirObrigacao(obrigacaoId, {
                                            ato_id: atoEscolhido === '' ? null : Number(atoEscolhido),
                                            forcar: forcar || undefined,
                                            motivo: forcar ? motivoConclusao.trim() : undefined,
                                        }),
                                    'Obrigação concluída.'
                                );
                                if (ok) setModalConcluir(false);
                            }}
                        >
                            {ocupado ? <Loader2 className="mr-2 size-4 animate-spin" /> : <CheckCircle2 className="mr-2 size-4" />}
                            Concluir
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* ------------------------------------------------ modal cancelar */}
            <Dialog open={modalCancelar} onOpenChange={(v) => !v && setModalCancelar(false)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Cancelar a obrigação</DialogTitle>
                        <DialogDescription>
                            O motivo fica na trilha e no cabeçalho da obrigação. Cancelada não volta atrás.
                        </DialogDescription>
                    </DialogHeader>
                    <div>
                        <Label className="mb-1.5 block text-xs">Motivo *</Label>
                        <Textarea
                            rows={3}
                            value={motivoCancelamento}
                            onChange={(e) => setMotivoCancelamento(e.target.value)}
                            placeholder={`Pelo menos ${MOTIVO_MINIMO} caracteres.`}
                        />
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setModalCancelar(false)} disabled={ocupado}>Voltar</Button>
                        <Button
                            variant="destructive"
                            disabled={ocupado || motivoCancelamento.trim().length < MOTIVO_MINIMO}
                            onClick={async () => {
                                const ok = await executar(
                                    () => cancelarObrigacao(obrigacaoId, motivoCancelamento.trim()),
                                    'Obrigação cancelada.'
                                );
                                if (ok) setModalCancelar(false);
                            }}
                        >
                            {ocupado ? <Loader2 className="mr-2 size-4 animate-spin" /> : <XCircle className="mr-2 size-4" />}
                            Cancelar a obrigação
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <VincularDocumentoModal
                aberto={modalDocumento}
                onFechar={() => setModalDocumento(false)}
                obrigacaoId={obrigacaoId}
                atos={atos}
                onVinculado={carregar}
            />

            <ObrigacaoForm
                aberto={formAberto}
                onFechar={() => setFormAberto(false)}
                sociedadeId={obrigacao.sociedade_id}
                obrigacao={obrigacao}
                usuarios={usuarios}
                alertasSugeridos={obrigacao.alertas_efetivos ?? undefined}
                onSalvo={carregar}
            />

            <GerarDocumentosModal
                aberto={modalGerarDocumentos}
                onFechar={() => setModalGerarDocumentos(false)}
                obrigacaoId={obrigacaoId}
            />
        </div>
    );
};

// ------------------------------------------------------- vincular documento

interface VincularDocumentoModalProps {
    aberto: boolean;
    onFechar: () => void;
    obrigacaoId: number;
    atos: Ato[];
    onVinculado: () => void;
}

/**
 * O vínculo aponta para UM documento: o do módulo Documentos **ou** o de um ato
 * da sociedade. O XOR é regra do backend (422 `vinculo_invalido` quando vêm as
 * duas ou nenhuma), e aqui ele vira a própria forma da tela — a origem é um
 * par de rádios, então não existe estado em que o usuário preencha os dois.
 */
const VincularDocumentoModal: React.FC<VincularDocumentoModalProps> = ({
    aberto,
    onFechar,
    obrigacaoId,
    atos,
    onVinculado,
}) => {
    const [origem, setOrigem] = useState<'documento' | 'ato_documento'>('documento');
    const [termo, setTermo] = useState('');
    const [buscando, setBuscando] = useState(false);
    const [documentos, setDocumentos] = useState<DocumentoDaEmpresa[]>([]);
    const [erroBusca, setErroBusca] = useState<string | null>(null);
    const [documentoId, setDocumentoId] = useState<number | ''>('');

    const [atoId, setAtoId] = useState<number | ''>('');
    const [documentosDoAto, setDocumentosDoAto] = useState<DocumentoDoAto[]>([]);
    const [atoDocumentoId, setAtoDocumentoId] = useState<number | ''>('');

    const [titulo, setTitulo] = useState('');
    const [salvando, setSalvando] = useState(false);

    useEffect(() => {
        if (!aberto) return;
        setOrigem('documento');
        setTermo('');
        setDocumentos([]);
        setErroBusca(null);
        setDocumentoId('');
        setAtoId('');
        setDocumentosDoAto([]);
        setAtoDocumentoId('');
        setTitulo('');
        setSalvando(false);
    }, [aberto]);

    const buscar = async () => {
        setBuscando(true);
        setErroBusca(null);
        try {
            setDocumentos(await buscarDocumentosDaEmpresa(termo.trim()));
        } catch (erro) {
            setDocumentos([]);
            setErroBusca(mensagemDeErro(erro, 'Não foi possível buscar os documentos.'));
        } finally {
            setBuscando(false);
        }
    };

    const escolherAto = async (id: number | '') => {
        setAtoId(id);
        setAtoDocumentoId('');
        setDocumentosDoAto([]);
        if (!id) return;
        try {
            const detalhe = await getAto(Number(id));
            // `documentos` vem agrupado por papel; a lista plana é o que o
            // seletor precisa, com o papel virando rótulo da opção.
            setDocumentosDoAto(Object.values(detalhe.documentos ?? {}).flat());
        } catch (erro) {
            toast.error(mensagemDeErro(erro, 'Erro ao carregar os documentos do ato.'));
        }
    };

    const vincular = async () => {
        const escolhido = origem === 'documento' ? documentoId : atoDocumentoId;
        if (!escolhido) {
            toast.error('Escolha o documento a vincular.');
            return;
        }
        setSalvando(true);
        try {
            const resposta = await vincularDocumentoNaObrigacao(obrigacaoId, {
                documento_id: origem === 'documento' ? Number(escolhido) : null,
                ato_documento_id: origem === 'ato_documento' ? Number(escolhido) : null,
                titulo: titulo.trim() || null,
            });
            toast.success(resposta.message || 'Documento vinculado.');
            onVinculado();
            onFechar();
        } catch (erro) {
            // `vinculo_invalido`, `documento_ja_vinculado` — como vieram.
            toast.error(mensagemDeErro(erro, 'Erro ao vincular o documento.'));
        } finally {
            setSalvando(false);
        }
    };

    return (
        <Dialog open={aberto} onOpenChange={(v) => !v && onFechar()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Vincular documento</DialogTitle>
                    <DialogDescription>
                        Vínculo, não upload: o arquivo continua onde está (no ato ou no módulo Documentos).
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <div className="flex flex-wrap gap-4 text-sm">
                        <label className="flex items-center gap-2">
                            <input
                                type="radio"
                                checked={origem === 'documento'}
                                onChange={() => setOrigem('documento')}
                            />
                            Documento da empresa
                        </label>
                        <label className="flex items-center gap-2">
                            <input
                                type="radio"
                                checked={origem === 'ato_documento'}
                                onChange={() => setOrigem('ato_documento')}
                            />
                            Documento de um ato da sociedade
                        </label>
                    </div>

                    {origem === 'documento' ? (
                        <div className="space-y-2">
                            <Label className="text-xs">Buscar no módulo Documentos</Label>
                            <div className="flex gap-2">
                                <Input
                                    value={termo}
                                    onChange={(e) => setTermo(e.target.value)}
                                    onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); buscar(); } }}
                                    placeholder="Título do documento…"
                                />
                                <Button variant="outline" onClick={buscar} disabled={buscando}>
                                    {buscando ? <Loader2 className="size-4 animate-spin" /> : 'Buscar'}
                                </Button>
                            </div>
                            {erroBusca && <p className="text-xs text-destructive">{erroBusca}</p>}
                            {documentos.length > 0 && (
                                <select
                                    className={campoClasse}
                                    value={documentoId}
                                    onChange={(e) => setDocumentoId(Number(e.target.value) || '')}
                                >
                                    <option value="">Escolha o documento…</option>
                                    {documentos.map((d) => (
                                        <option key={d.id} value={d.id}>{d.titulo}</option>
                                    ))}
                                </select>
                            )}
                        </div>
                    ) : (
                        <div className="space-y-3">
                            <div>
                                <Label className="mb-1.5 block text-xs">Ato</Label>
                                <select className={campoClasse} value={atoId} onChange={(e) => escolherAto(Number(e.target.value) || '')}>
                                    <option value="">Escolha o ato…</option>
                                    {atos.map((ato) => (
                                        <option key={ato.id} value={ato.id}>{ato.numero} · {ato.titulo}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <Label className="mb-1.5 block text-xs">Documento do ato</Label>
                                <select
                                    className={campoClasse}
                                    value={atoDocumentoId}
                                    disabled={!atoId || documentosDoAto.length === 0}
                                    onChange={(e) => setAtoDocumentoId(Number(e.target.value) || '')}
                                >
                                    <option value="">
                                        {atoId && documentosDoAto.length === 0 ? 'Este ato não tem documentos.' : 'Escolha o documento…'}
                                    </option>
                                    {documentosDoAto.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {ROTULO_DO_PAPEL[d.papel] || d.papel} · v{d.versao} · {d.nome_original || `#${d.id}`}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>
                    )}

                    <div>
                        <Label className="mb-1.5 block text-xs">Rótulo do vínculo (opcional)</Label>
                        <Input
                            maxLength={200}
                            value={titulo}
                            onChange={(e) => setTitulo(e.target.value)}
                            placeholder="Ex.: Ata registrada na Junta"
                        />
                    </div>
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={onFechar} disabled={salvando}>Cancelar</Button>
                    <Button onClick={vincular} disabled={salvando}>
                        {salvando ? <Loader2 className="mr-2 size-4 animate-spin" /> : <Link2 className="mr-2 size-4" />}
                        Vincular
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
};

export default ObrigacaoDetalhePage;
