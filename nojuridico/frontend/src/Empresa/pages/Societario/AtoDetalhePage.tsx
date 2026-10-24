import React, { useCallback, useEffect, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { AlertTriangle, Building2, CheckCircle2, GitBranch, ListTree, Loader2, Pencil, Plus, Sparkles, Trash2 } from 'lucide-react';
import { toast } from 'sonner';

import { PageHeader } from '../../../components/shell/PageHeader';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Label } from '../../../components/ui/label';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '../../../components/ui/tabs';
import { Textarea } from '../../../components/ui/textarea';
import { Timeline, type TimelineItem } from '../../../components/ui/timeline';
import { cn } from '../../../lib/utils';
import AlteracaoForm from '../../components/Societario/AlteracaoForm';
import AtoDadosForm from '../../components/Societario/AtoDadosForm';
import AtoDocumentos from '../../components/Societario/AtoDocumentos';
import AtoWorkflowStepper from '../../components/Societario/AtoWorkflowStepper';
import ConferenciaPainel from '../../components/Societario/ConferenciaPainel';
import ValidarAtoModal from '../../components/Societario/ValidarAtoModal';
import { useHabilidade } from '../../hooks/useHabilidade';
import {
    ErroApi,
    ROTULO_DA_ALTERACAO,
    STATUS_DO_ATO,
    TIPOS_DE_ATO,
    TIPOS_DE_EVENTO,
    cancelarAto,
    empresaAtivaId,
    excluirAlteracao,
    formatarData,
    formatarDataHora,
    formatarPercentual,
    getAto,
    getSociedade,
    listarAdministracoes,
    listarParticipacoes,
    mensagemDeErro,
    nomeDaParte,
    transicaoDoAto,
    validarAto,
    type Administracao,
    type Alteracao,
    type AtoDetalhe,
    type Participacao,
    type Sociedade,
    type StatusAto,
} from '../../services/societarioApi';

const MOTIVO_MINIMO = 5;

const Dado: React.FC<{ rotulo: string; children: React.ReactNode }> = ({ rotulo, children }) => (
    <div>
        <p className="text-[11px] font-medium uppercase text-muted-foreground">{rotulo}</p>
        <p className="mt-0.5 text-sm text-foreground">{children}</p>
    </div>
);

/** Um resumo de uma linha do `dados_depois`, para a lista de alterações. */
const resumirAlteracao = (alteracao: Alteracao): string => {
    const dados = alteracao.dados_depois ?? {};
    if (alteracao.tipo === 'quadro_societario') {
        const linhas = (dados.participacoes as Record<string, unknown>[] | undefined) ?? [];
        const soma = linhas.reduce((total, l) => total + (Number(l.percentual) || 0), 0);
        return `${linhas.length} sócio(s) · soma ${formatarPercentual(soma)}`;
    }
    if (alteracao.tipo === 'administracao') {
        const linhas = (dados.administracoes as Record<string, unknown>[] | undefined) ?? [];
        return `${linhas.length} administrador(es)`;
    }
    if (alteracao.tipo === 'endereco') {
        return Object.entries(dados).map(([chave, valor]) => `${chave}: ${valor}`).join(' · ');
    }
    const valor = Object.values(dados)[0];
    return valor === undefined || valor === null ? '—' : String(valor);
};

/**
 * O detalhe do ato — a tela onde o ato anda, ganha documentos, recebe as
 * alterações estruturadas e, no fim, é validado.
 *
 * Nada de regra de workflow reimplementada aqui: `proximo_status`,
 * `status_anterior` e `pode_cancelar` vêm do backend, e todo 422 é mostrado
 * como veio (o backend escreve em pt-BR e diz o caminho certo). A única
 * mensagem que a tela acrescenta é a de `versao_base_desatualizada`, porque o
 * erro descreve o estado mas não a saída.
 */
export const AtoDetalhePage: React.FC = () => {
    const { id } = useParams();
    const atoId = Number(id);
    const navigate = useNavigate();
    const { temHabilidade } = useHabilidade(empresaAtivaId());
    const podeEditar = temHabilidade('societario.editar');
    const podeAprovarMinutas = temHabilidade('societario.aprovar_minutas');
    const podeValidar = temHabilidade('societario.validar_registros');
    const podeGerarComIa = temHabilidade('societario.gerar_documentos');

    const [detalhe, setDetalhe] = useState<AtoDetalhe | null>(null);
    const [sociedade, setSociedade] = useState<Sociedade | null>(null);
    const [participacoes, setParticipacoes] = useState<Participacao[]>([]);
    const [administracoes, setAdministracoes] = useState<Administracao[]>([]);
    const [contextoPronto, setContextoPronto] = useState(false);
    const [carregando, setCarregando] = useState(true);
    const [ocupado, setOcupado] = useState(false);
    // A aba é controlada e o spinner de tela cheia só aparece na primeira
    // carga: toda ação (transição, upload, alteração) recarrega o ato, e um
    // remount aqui devolveria o usuário à primeira aba no meio do trabalho.
    const [aba, setAba] = useState('geral');

    const [formDados, setFormDados] = useState(false);
    const [formAlteracao, setFormAlteracao] = useState(false);
    const [alteracaoEmEdicao, setAlteracaoEmEdicao] = useState<Alteracao | null>(null);
    const [modalCancelar, setModalCancelar] = useState(false);
    const [motivo, setMotivo] = useState('');
    const [modalValidar, setModalValidar] = useState(false);
    const [validando, setValidando] = useState(false);
    const [avisoBase, setAvisoBase] = useState<string | null>(null);
    /** C4, critério 14 — só um convite após validar; concluir continua sendo clique humano à parte. */
    const [obrigacaoParaConcluir, setObrigacaoParaConcluir] = useState<{ id: number; titulo: string } | null>(null);

    const carregar = useCallback(async () => {
        try {
            const dados = await getAto(atoId);
            setDetalhe(dados);
            return dados;
        } catch (erro) {
            toast.error(mensagemDeErro(erro, 'Erro ao carregar o ato.'));
            if (erro instanceof ErroApi && erro.status === 404) navigate('/societario/atos');
            return null;
        } finally {
            setCarregando(false);
        }
    }, [atoId, navigate]);

    useEffect(() => { if (atoId) carregar(); }, [atoId, carregar]);

    // A sociedade e a posição vigente alimentam o pré-preenchimento das
    // alterações e o "antes" do modal de validação. Uma vez só, por ato.
    //
    // `contextoPronto` existe porque o modal de validação DEPENDE disto: uma
    // alteração ainda sem `dados_antes` usa a posição vigente como "antes", e
    // abrir o modal antes da resposta mostraria todo mundo como "não era
    // sócio". O botão espera; o resto da tela, não.
    const sociedadeId = detalhe?.ato.sociedade_id;

    const carregarContexto = useCallback(async () => {
        if (!sociedadeId) return;
        setContextoPronto(false);
        try {
            const [resSociedade, resParticipacoes, resAdministracoes] = await Promise.all([
                getSociedade(sociedadeId),
                listarParticipacoes(sociedadeId),
                listarAdministracoes(sociedadeId),
            ]);
            setSociedade(resSociedade.sociedade);
            setParticipacoes(resParticipacoes.participacoes);
            setAdministracoes(resAdministracoes.administracoes);
        } catch {
            // Sem isto a tela ainda funciona (perde o pré-preenchimento e o
            // "antes" cai em `dados_antes`), mas o botão de validar não pode
            // ficar travado para sempre por causa de uma consulta auxiliar.
        } finally {
            setContextoPronto(true);
        }
    }, [sociedadeId]);

    useEffect(() => { carregarContexto(); }, [carregarContexto]);

    /**
     * As três ações que mexem no status recarregam o ato **também quando
     * falham**. Um 422 aqui tem duas origens possíveis: a guarda de negócio (o
     * servidor não mudou, e o reload confirma o que a tela já mostrava) ou uma
     * corrida — outro usuário concluiu, cancelou ou validou o ato entre o GET
     * inicial e este clique. No segundo caso, sem o reload o stepper continuaria
     * oferecendo botões de um status que não existe mais.
     */
    const transicionar = async (para: StatusAto) => {
        setOcupado(true);
        try {
            const resposta = await transicaoDoAto(atoId, para);
            toast.success(resposta.message || 'Status atualizado.');
        } catch (erro) {
            // `transicao_invalida`, `data_registro_ausente`,
            // `documento_registrado_ausente` — texto do backend, sem reescrita.
            toast.error(mensagemDeErro(erro, 'Erro ao mudar o status do ato.'));
        } finally {
            await carregar();
            setOcupado(false);
        }
    };

    const cancelar = async () => {
        if (motivo.trim().length < MOTIVO_MINIMO) {
            toast.error(`Explique o motivo em pelo menos ${MOTIVO_MINIMO} caracteres.`);
            return;
        }
        setOcupado(true);
        try {
            const resposta = await cancelarAto(atoId, motivo.trim());
            toast.success(resposta.message || 'Ato cancelado.');
            setModalCancelar(false);
            setMotivo('');
        } catch (erro) {
            // `ato_concluido`, `ato_cancelado` — quem já fechou não cancela.
            toast.error(mensagemDeErro(erro, 'Erro ao cancelar o ato.'));
        } finally {
            await carregar();
            setOcupado(false);
        }
    };

    const validar = async () => {
        setValidando(true);
        setAvisoBase(null);
        try {
            const resposta = await validarAto(atoId);
            toast.success(resposta.message || 'Registro validado.');
            setModalValidar(false);
            // A validação só OFERECE — nunca conclui a obrigação sozinha
            // (critério 14). `pode_concluir` já vem `false` quando ela foi
            // concluída ou cancelada por outro caminho nesse meio-tempo.
            setObrigacaoParaConcluir(
                resposta.obrigacao_vinculada?.pode_concluir
                    ? { id: resposta.obrigacao_vinculada.id, titulo: resposta.obrigacao_vinculada.titulo }
                    : null
            );
        } catch (erro) {
            // `mensagemDeErro` acrescenta o dado que a frase do backend não
            // repete: a soma real do `quadro_nao_fecha`, a versão que passou na
            // frente, a data a partir da qual o registro é aceito.
            toast.error(mensagemDeErro(erro, 'Erro ao validar o registro.'));
            if (erro instanceof ErroApi && erro.codigo === 'versao_base_desatualizada') {
                // O 422 diz o que houve, não o que fazer. A saída é uma só.
                setAvisoBase('Outro ato foi validado depois que este foi criado; recrie as alterações num ato novo.');
                setModalValidar(false);
            }
        } finally {
            // O quadro e a administração também: uma validação recusada pode
            // ter sido recusada porque a posição mudou embaixo da tela, e o
            // modal continua aberto mostrando o "antes".
            await Promise.all([carregar(), carregarContexto()]);
            setValidando(false);
        }
    };

    const removerAlteracao = async (alteracao: Alteracao) => {
        if (!window.confirm('Excluir esta alteração?')) return;
        try {
            const resposta = await excluirAlteracao(alteracao.id);
            toast.success(resposta.message || 'Alteração excluída.');
        } catch (erro) {
            // `alteracao_aplicada`, `ato_concluido`, `ato_cancelado`.
            toast.error(mensagemDeErro(erro, 'Erro ao excluir a alteração.'));
        } finally {
            await carregar();
        }
    };

    if (carregando && !detalhe) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 className="size-8 animate-spin text-primary" />
            </div>
        );
    }

    if (!detalhe) return null;

    const { ato, documentos, eventos, alteracoes, versao_base: versaoBase, ultima_conferencia: ultimaConferencia } = detalhe;
    const atoAberto = ato.status !== 'concluido' && ato.status !== 'cancelado';
    const nomeDaSociedade = sociedade?.parte ? nomeDaParte(sociedade.parte) : `Sociedade #${ato.sociedade_id}`;

    // C4: quem chega num ato gerado por "Gerar documentos" na obrigação não
    // viu proposta nem revisão antes de chegar aqui (diferente do C1) — sem
    // isto, o ato (e a minuta já anexada) aparecem sem explicação. O sinal
    // vem do próprio evento que `GeracaoDocumentoIaService::paraObrigacao`
    // já grava na trilha (`dados.obrigacao_id`); nenhuma chamada nova.
    const eventoDeOrigemNaObrigacao = eventos.find(
        (e) => e.tipo_evento === 'comentario' && typeof e.dados?.obrigacao_id === 'number'
    );
    const obrigacaoDeOrigemId = eventoDeOrigemNaObrigacao ? (eventoDeOrigemNaObrigacao.dados?.obrigacao_id as number) : null;

    // I3 da revisão final: no caminho "Gerar documentos" da obrigação, a IA às
    // vezes propõe alteração estruturada (ex.: administração, na renovação de
    // mandato) que o backend descarta de propósito -- esse caminho não para
    // para revisão. A proposta some da tela se ninguém avisar; o aviso é o
    // próprio evento que `GeracaoDocumentoIaService::aprovar` já grava
    // (`dados.alteracoes_descartadas`), nenhuma chamada nova.
    const eventoDeAlteracoesDescartadas = eventos.find(
        (e) => e.tipo_evento === 'comentario' && Array.isArray(e.dados?.alteracoes_descartadas)
            && (e.dados?.alteracoes_descartadas as unknown[]).length > 0
    );

    const trilha: TimelineItem[] = eventos.map((evento) => ({
        titulo: TIPOS_DE_EVENTO[evento.tipo_evento] || evento.tipo_evento,
        subtitulo: evento.descricao || undefined,
        descricao: [
            evento.de || evento.para
                ? `${STATUS_DO_ATO[evento.de ?? ''] || evento.de || '—'} → ${STATUS_DO_ATO[evento.para ?? ''] || evento.para || '—'}`
                : null,
            evento.user ? `por ${evento.user.nome}` : null,
        ].filter(Boolean).join(' · ') || undefined,
        data: formatarDataHora(evento.criado_em),
        status: evento.tipo_evento === 'cancelado' ? 'pendente' : 'ok',
    }));

    return (
        <div className="space-y-6">
            <PageHeader
                level="section"
                eyebrow={`${ato.numero} · ${TIPOS_DE_ATO[ato.tipo_ato] || ato.tipo_ato} · ${ato.ordem}º ato da sociedade`}
                title={ato.titulo}
                description={ato.descricao || undefined}
                onBack={() => navigate('/societario/atos')}
                actions={
                    <>
                        <Badge
                            variant="outline"
                            className={cn(
                                'border-transparent text-[10px] font-bold uppercase',
                                ato.status === 'concluido' && 'bg-success/10 text-success',
                                ato.status === 'cancelado' && 'bg-destructive/10 text-destructive',
                                atoAberto && 'bg-primary/10 text-primary'
                            )}
                        >
                            {STATUS_DO_ATO[ato.status] || ato.status}
                        </Badge>
                        <Button variant="outline" size="sm" onClick={() => navigate(`/societario/sociedades/${ato.sociedade_id}`)}>
                            <Building2 className="mr-2 size-4" /> {nomeDaSociedade}
                        </Button>
                        {podeEditar && atoAberto && (
                            <Button variant="outline" size="sm" onClick={() => setFormDados(true)}>
                                <Pencil className="mr-2 size-4" /> Editar
                            </Button>
                        )}
                    </>
                }
            />

            {/* C4: contexto proativo para quem chega aqui vindo de "Gerar
                documentos" na obrigação — sem passar por revisão antes, como no
                C1, a pessoa precisa saber o que é isto e o que fazer agora. */}
            {eventoDeOrigemNaObrigacao && (
                <div className="flex flex-wrap items-start justify-between gap-3 rounded-md border border-info/40 bg-info/5 p-3">
                    <div className="flex items-start gap-2">
                        <Sparkles className="mt-0.5 size-4 shrink-0 text-info" />
                        <p className="text-xs text-muted-foreground">
                            {eventoDeOrigemNaObrigacao.descricao} A minuta já foi gerada e está anexada a este ato — revise-a
                            antes de seguir o fluxo normal (assinatura, registro, validação).
                        </p>
                    </div>
                    <div className="flex shrink-0 gap-2">
                        <Button variant="outline" size="sm" onClick={() => setAba('documentos')}>
                            Ver minuta
                        </Button>
                        {obrigacaoDeOrigemId && (
                            <Button variant="outline" size="sm" onClick={() => navigate(`/societario/obrigacoes/${obrigacaoDeOrigemId}`)}>
                                Ver obrigação
                            </Button>
                        )}
                    </div>
                </div>
            )}

            {/* I3: alteração estruturada que a IA propôs e o backend descartou de
                propósito neste caminho -- não é erro, é decisão que muda o que a
                pessoa faz a seguir, então usa o mesmo peso visual de `avisoBase`. */}
            {eventoDeAlteracoesDescartadas && (
                <div className="flex flex-wrap items-start justify-between gap-3 rounded-md border border-warning/40 bg-warning/5 p-3">
                    <div className="flex items-start gap-2">
                        <AlertTriangle className="mt-0.5 size-4 shrink-0 text-warning" />
                        <p className="text-xs text-muted-foreground">{eventoDeAlteracoesDescartadas.descricao}</p>
                    </div>
                    <Button variant="outline" size="sm" onClick={() => setAba('alteracoes')}>
                        Ver alterações
                    </Button>
                </div>
            )}

            {avisoBase && (
                <div className="flex items-start gap-2 rounded-md border border-warning/40 bg-warning/5 p-3">
                    <AlertTriangle className="mt-0.5 size-4 shrink-0 text-warning" />
                    <p className="text-xs text-muted-foreground">{avisoBase}</p>
                </div>
            )}

            {/* C4, critério 14: registro validado oferece concluir a obrigação que
                este ato cumpre — um convite, nunca uma conclusão automática. */}
            {obrigacaoParaConcluir && (
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-md border border-success/30 bg-success/5 p-3">
                    <div className="flex items-start gap-2">
                        <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-success" />
                        <p className="text-xs text-muted-foreground">
                            Este ato cumpre a obrigação <strong className="text-foreground">{obrigacaoParaConcluir.titulo}</strong>.
                            Ela já pode ser concluída.
                        </p>
                    </div>
                    <div className="flex gap-2">
                        <Button variant="ghost" size="sm" onClick={() => setObrigacaoParaConcluir(null)}>Depois</Button>
                        <Button
                            size="sm"
                            onClick={() => navigate(`/societario/obrigacoes/${obrigacaoParaConcluir.id}`)}
                        >
                            Ir concluir a obrigação
                        </Button>
                    </div>
                </div>
            )}

            <Card className="shadow-none">
                <CardContent className="p-5">
                    <AtoWorkflowStepper
                        ato={ato}
                        podeEditar={podeEditar}
                        podeAprovarMinutas={podeAprovarMinutas}
                        podeValidar={podeValidar}
                        onTransicao={transicionar}
                        onCancelar={() => { setMotivo(''); setModalCancelar(true); }}
                        onValidar={() => setModalValidar(true)}
                        ocupado={ocupado}
                        contextoPronto={contextoPronto}
                    />
                </CardContent>
            </Card>

            <Tabs value={aba} onValueChange={setAba}>
                <TabsList variant="line" className="w-full justify-start overflow-x-auto">
                    <TabsTrigger value="geral">Visão geral</TabsTrigger>
                    <TabsTrigger value="alteracoes">Alterações ({alteracoes.length})</TabsTrigger>
                    <TabsTrigger value="documentos">Documentos</TabsTrigger>
                    <TabsTrigger value="conferencia">
                        Conferência
                        {ultimaConferencia?.tem_divergencia_estruturada && (
                            <span className="ml-1.5 inline-block size-1.5 rounded-full bg-warning" aria-hidden="true" />
                        )}
                    </TabsTrigger>
                    <TabsTrigger value="trilha">Trilha</TabsTrigger>
                </TabsList>

                {/* ------------------------------------------------ visão geral */}
                <TabsContent value="geral" className="mt-4">
                    <div className="grid gap-4 lg:grid-cols-3">
                        <Card className="shadow-none lg:col-span-2">
                            <CardHeader className="border-b pb-3">
                                <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">Dados do ato</CardTitle>
                            </CardHeader>
                            <CardContent className="grid gap-4 p-5 sm:grid-cols-3">
                                <Dado rotulo="Número">{ato.numero}</Dado>
                                <Dado rotulo="Tipo">{TIPOS_DE_ATO[ato.tipo_ato] || ato.tipo_ato}</Dado>
                                <Dado rotulo="Status">{STATUS_DO_ATO[ato.status] || ato.status}</Dado>
                                <Dado rotulo="Assinatura">{formatarData(ato.data_assinatura)}</Dado>
                                <Dado rotulo="Registro">{formatarData(ato.data_registro)}</Dado>
                                <Dado rotulo="Órgão de registro">{ato.orgao_registro || '—'}</Dado>
                                <Dado rotulo="Protocolo">{ato.protocolo || '—'}</Dado>
                                <Dado rotulo="Criado por">{ato.criador?.nome || ato.criado_por_nome || '—'}</Dado>
                                <Dado rotulo="Criado em">{formatarDataHora(ato.criado_em)}</Dado>
                                {ato.validado_em && (
                                    <>
                                        <Dado rotulo="Validado por">{ato.validador?.nome || '—'}</Dado>
                                        <Dado rotulo="Validado em">{formatarDataHora(ato.validado_em)}</Dado>
                                    </>
                                )}
                                {ato.cancelado_em && (
                                    <>
                                        <Dado rotulo="Cancelado por">{ato.cancelado_por_usuario?.nome || '—'}</Dado>
                                        <Dado rotulo="Cancelado em">{formatarDataHora(ato.cancelado_em)}</Dado>
                                        <div className="sm:col-span-3">
                                            <p className="text-[11px] font-medium uppercase text-muted-foreground">Motivo</p>
                                            <p className="mt-0.5 whitespace-pre-wrap text-sm">{ato.motivo_cancelamento}</p>
                                        </div>
                                    </>
                                )}
                            </CardContent>
                        </Card>

                        <Card className="shadow-none">
                            <CardHeader className="border-b pb-3">
                                <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">Versões</CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-3 p-5">
                                <Dado rotulo="Versão base">
                                    {versaoBase
                                        ? `${versaoBase.rotulo} · desde ${formatarData(versaoBase.vigente_desde)}`
                                        : 'Nenhuma — este ato antecede a primeira versão.'}
                                </Dado>
                                <Dado rotulo="Versão resultante">
                                    {ato.versao_resultante_id ? `#${ato.versao_resultante_id}` : 'Nasce quando o registro é validado.'}
                                </Dado>
                                <p className="flex items-start gap-2 text-[11px] text-muted-foreground">
                                    <GitBranch className="mt-0.5 size-3.5 shrink-0" />
                                    A versão base é a que valia quando o ato nasceu. Se outro ato for validado antes deste,
                                    a validação recusa e o caminho é recriar as alterações num ato novo.
                                </p>
                            </CardContent>
                        </Card>
                    </div>
                </TabsContent>

                {/* ------------------------------------------------- alterações */}
                <TabsContent value="alteracoes" className="mt-4">
                    <Card className="shadow-none">
                        <CardHeader className="flex flex-row items-center justify-between border-b pb-3">
                            <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">
                                O que este ato muda
                            </CardTitle>
                            <div className="flex gap-2">
                                {podeGerarComIa && ato.status === 'rascunho' && (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => navigate(`/societario/sociedades/${ato.sociedade_id}/nova-alteracao-ia?ato_id=${ato.id}`)}
                                    >
                                        <Sparkles className="mr-1.5 size-4" /> Gerar com IA
                                    </Button>
                                )}
                                {podeEditar && atoAberto && (
                                    <Button size="sm" onClick={() => { setAlteracaoEmEdicao(null); setFormAlteracao(true); }}>
                                        <Plus className="mr-1.5 size-4" /> Nova alteração
                                    </Button>
                                )}
                            </div>
                        </CardHeader>
                        <CardContent className="p-0">
                            {alteracoes.length === 0 ? (
                                <div className="py-14 text-center">
                                    <ListTree className="mx-auto mb-2 size-8 text-muted-foreground/30" />
                                    <p className="text-sm text-muted-foreground">Nenhuma alteração estruturada.</p>
                                    <p className="mt-1 text-xs text-muted-foreground/70">
                                        Um ato sem alterações (uma ata de aprovação de contas, por exemplo) valida do mesmo
                                        jeito — só não cria versão nova.
                                    </p>
                                </div>
                            ) : (
                                <div className="divide-y divide-border">
                                    {alteracoes.map((alteracao) => (
                                        <div key={alteracao.id} className="flex items-start gap-3 px-5 py-3">
                                            <div className="min-w-0 flex-1">
                                                <p className="text-sm font-medium">
                                                    {ROTULO_DA_ALTERACAO[alteracao.tipo] ?? alteracao.tipo}
                                                    {alteracao.aplicada_em && (
                                                        <Badge variant="outline" className="ml-2 border-transparent bg-success/10 text-[10px] font-bold text-success">
                                                            APLICADA
                                                        </Badge>
                                                    )}
                                                    {alteracao.origem === 'ia' && (
                                                        <Badge variant="outline" className="ml-2 border-transparent bg-primary/10 text-[10px] font-bold text-primary">
                                                            IA
                                                        </Badge>
                                                    )}
                                                </p>
                                                <p className="mt-0.5 break-words text-xs text-muted-foreground">{resumirAlteracao(alteracao)}</p>
                                            </div>
                                            {podeEditar && atoAberto && !alteracao.aplicada_em && (
                                                <div className="flex shrink-0 gap-1">
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() => { setAlteracaoEmEdicao(alteracao); setFormAlteracao(true); }}
                                                    >
                                                        <Pencil className="size-4" />
                                                    </Button>
                                                    <Button variant="ghost" size="sm" className="text-destructive" onClick={() => removerAlteracao(alteracao)}>
                                                        <Trash2 className="size-4" />
                                                    </Button>
                                                </div>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </TabsContent>

                {/* ------------------------------------------------- documentos */}
                <TabsContent value="documentos" className="mt-4">
                    <AtoDocumentos ato={ato} documentos={documentos} podeEditar={podeEditar} onMudou={carregar} />
                </TabsContent>

                {/* ----------------------------------------------- conferência */}
                <TabsContent value="conferencia" className="mt-4">
                    <ConferenciaPainel
                        atoId={ato.id}
                        conferencia={ultimaConferencia}
                        podeConferir={podeEditar}
                        onConferido={carregar}
                    />
                </TabsContent>

                {/* ----------------------------------------------------- trilha */}
                <TabsContent value="trilha" className="mt-4">
                    <Card className="shadow-none">
                        <CardContent className="p-5">
                            <Timeline itens={trilha} vazio="Sem eventos registrados." />
                        </CardContent>
                    </Card>
                </TabsContent>
            </Tabs>

            {/* ------------------------------------------------------- modais */}
            <AtoDadosForm aberto={formDados} onFechar={() => setFormDados(false)} ato={ato} onSalvo={carregar} />

            <AlteracaoForm
                aberto={formAlteracao}
                onFechar={() => { setFormAlteracao(false); setAlteracaoEmEdicao(null); }}
                atoId={ato.id}
                sociedadeId={ato.sociedade_id}
                sociedade={sociedade}
                alteracao={alteracaoEmEdicao}
                tiposUsados={alteracoes.map((a) => a.tipo)}
                dataRegistroDoAto={ato.data_registro}
                onSalvo={carregar}
            />

            <ValidarAtoModal
                aberto={modalValidar}
                onFechar={() => setModalValidar(false)}
                ato={ato}
                alteracoes={alteracoes}
                sociedade={sociedade}
                participacoesVigentes={participacoes}
                administracoesVigentes={administracoes}
                conferencia={ultimaConferencia}
                onConfirmar={validar}
                validando={validando}
            />

            <Dialog open={modalCancelar} onOpenChange={(v) => !v && setModalCancelar(false)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Cancelar ato</DialogTitle>
                        <DialogDescription>
                            O ato para de vez: não aceita mais transições nem novos documentos. O motivo entra na trilha.
                        </DialogDescription>
                    </DialogHeader>
                    <div>
                        <Label className="mb-1.5 block text-xs">Motivo *</Label>
                        <Textarea rows={3} value={motivo} onChange={(e) => setMotivo(e.target.value)} placeholder="Pelo menos 5 caracteres." />
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setModalCancelar(false)} disabled={ocupado}>Voltar</Button>
                        <Button variant="destructive" onClick={cancelar} disabled={ocupado || motivo.trim().length < MOTIVO_MINIMO}>
                            {ocupado && <Loader2 className="mr-2 size-4 animate-spin" />}
                            Cancelar ato
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
};

export default AtoDetalhePage;
