import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import {
    AlertTriangle, Building2, CalendarClock, Download, FileStack, FileText, History, Loader2,
    Pencil, Plus, ShieldCheck, Sparkles, Trash2, User, Users, XCircle,
} from 'lucide-react';
import { toast } from 'sonner';

import { PageHeader } from '../../../components/shell/PageHeader';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { Label } from '../../../components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '../../../components/ui/tabs';
import { Timeline, type TimelineItem } from '../../../components/ui/timeline';
import { Tooltip, TooltipContent, TooltipTrigger } from '../../../components/ui/tooltip';
import { cn } from '../../../lib/utils';
import AdministracaoForm from '../../components/Societario/AdministracaoForm';
import ObrigacaoForm from '../../components/Societario/ObrigacaoForm';
import RegrasForm from '../../components/Societario/RegrasForm';
import ParticipacaoForm from '../../components/Societario/ParticipacaoForm';
import SociedadeForm from '../../components/Societario/SociedadeForm';
import { useHabilidade } from '../../hooks/useHabilidade';
import {
    COR_DA_CRITICIDADE,
    CRITICIDADES,
    ErroApi,
    PAPEIS_DE_DOCUMENTO,
    STATUS_DA_OBRIGACAO,
    TIPOS_DE_OBRIGACAO,
    STATUS_DO_ATO,
    TIPOS_DE_ATO,
    TIPO_SOCIETARIO_CURTO,
    baixarDocumentoDoAto,
    empresaAtivaId,
    encerrarAdministracao,
    encerrarParticipacao,
    excluirAdministracao,
    excluirParticipacao,
    excluirSociedade,
    formatarCompetencia,
    formatarData,
    formatarDataHora,
    formatarExercicio,
    formatarMoeda,
    formatarPercentual,
    getAto,
    getFicha,
    hojeISO,
    listarAdministracoes,
    listarAtos,
    listarObrigacoesDaSociedade,
    listarParticipacoes,
    listarUsuariosDaEmpresa,
    listarVersoes,
    mascararDocumento,
    nomeDaParte,
    type Administracao,
    type Ato,
    type DocumentoDoAto,
    type Ficha,
    type ObrigacaoResumo,
    type Participacao,
    type UsuarioResumo,
    type VersaoDaSociedade,
} from '../../services/societarioApi';
import NovoAtoForm from '../../components/Societario/NovoAtoForm';

/** Um documento do ato, carregando o ato de onde veio (a aba agrupa por papel). */
interface DocumentoDaSociedade {
    documento: DocumentoDoAto;
    ato: Ato;
}

/** O que a linha "Encerrar" precisa saber, seja de sócio ou de administrador. */
interface AlvoDeEncerramento {
    tipo: 'participacao' | 'administracao';
    id: number;
    nome: string;
    dataInicio: string | null;
}

/**
 * O que a linha "Excluir" precisa saber. Excluir é diferente de Encerrar: um
 * lançamento errado (cadastro feito com a pessoa ou o percentual trocado)
 * some de vez, enquanto encerrar data o fim de um período real e mantém o
 * histórico. O backend só aceita excluir registro vigente e sem ato de
 * origem — a tela filtra isso antes de oferecer o botão (ver
 * `podeEditarOuExcluir`).
 */
interface AlvoDeExclusaoDeRegistro {
    tipo: 'participacao' | 'administracao';
    id: number;
    nome: string;
}

/**
 * Vigente e sem ato de origem: as duas condições que `barrarRegistroDeAto` e
 * `barrarEncerrado` cobram no backend para PUT/DELETE. Um registro que veio
 * de um ato só muda por ele — editar ou excluir por aqui devolveria 422
 * `registro_de_ato`; um registro encerrado é história e devolveria
 * `registro_encerrado`. A tela confere as duas ANTES de oferecer os botões
 * para não anunciar uma ação que o backend recusaria.
 */
const podeEditarOuExcluir = (registro: { status?: string; ato_origem_id?: number | null; ato_nomeacao_id?: number | null }): boolean =>
    registro.status !== 'encerrada' && !registro.ato_origem_id && !registro.ato_nomeacao_id;

const Vazio: React.FC<{ icone: React.ComponentType<{ className?: string }>; titulo: string; descricao?: string }> = ({ icone: Icone, titulo, descricao }) => (
    <div className="py-14 text-center">
        <Icone className="mx-auto mb-2 size-8 text-muted-foreground/30" />
        <p className="text-sm text-muted-foreground">{titulo}</p>
        {descricao && <p className="mt-1 text-xs text-muted-foreground/70">{descricao}</p>}
    </div>
);

const Dado: React.FC<{ rotulo: string; children: React.ReactNode }> = ({ rotulo, children }) => (
    <div>
        <p className="text-[11px] font-medium uppercase text-muted-foreground">{rotulo}</p>
        <p className="mt-0.5 text-sm text-foreground">{children}</p>
    </div>
);

/**
 * Ficha da sociedade — a tela que responde "como esta empresa está hoje".
 *
 * "Atos e Versões" mostra a linha do tempo V1..Vn e a lista de atos da
 * sociedade; "Documentos" agrupa por papel os documentos de todos os atos dela;
 * "Obrigações" é a agenda da sociedade e "Regras" (habilidade própria,
 * `societario.gerenciar`) configura o que o motor gera daqui para frente.
 */
export const SociedadeFichaPage: React.FC = () => {
    const { id } = useParams();
    const sociedadeId = Number(id);
    const navigate = useNavigate();
    const { temHabilidade } = useHabilidade(empresaAtivaId());
    const podeEditar = temHabilidade('societario.editar');
    const podeExcluir = temHabilidade('societario.excluir');
    // Regras têm habilidade própria (`societario.gerenciar`, criada na fatia B):
    // quem edita a sociedade não necessariamente decide o que o motor gera.
    const podeGerenciar = temHabilidade('societario.gerenciar');
    // "Nova Alteração com IA" (C1) tem gate próprio — gerar documentos é uma
    // ação mais sensível do que editar a ficha manualmente.
    const podeGerarComIa = temHabilidade('societario.gerar_documentos');

    const [ficha, setFicha] = useState<Ficha | null>(null);
    const [carregando, setCarregando] = useState(true);

    // Sócios e administração são carregados por rota própria porque a ficha só
    // traz os vigentes — o toggle "mostrar histórico" precisa de `?historico=1`.
    const [socios, setSocios] = useState<Participacao[]>([]);
    const [administracoes, setAdministracoes] = useState<Administracao[]>([]);
    const [historicoSocios, setHistoricoSocios] = useState(false);
    const [historicoAdmins, setHistoricoAdmins] = useState(false);
    const [somaQuadro, setSomaQuadro] = useState<string | null>(null);
    const [quadroFecha, setQuadroFecha] = useState<boolean | null>(null);

    const [formSociedade, setFormSociedade] = useState(false);
    const [formSocio, setFormSocio] = useState(false);
    const [formAdmin, setFormAdmin] = useState(false);
    // Presente => o modal de sócio/administração abre em modo de edição
    // (PUT) para este registro, em vez de cadastro (POST). Ver `abrirEdicaoSocio`.
    const [socioEmEdicao, setSocioEmEdicao] = useState<Participacao | null>(null);
    const [adminEmEdicao, setAdminEmEdicao] = useState<Administracao | null>(null);
    const [alvo, setAlvo] = useState<AlvoDeEncerramento | null>(null);
    const [dataFim, setDataFim] = useState(hojeISO());
    const [encerrando, setEncerrando] = useState(false);
    const [confirmarExclusao, setConfirmarExclusao] = useState(false);
    const [excluindo, setExcluindo] = useState(false);
    // Exclusão de sócio/administração (diferente da exclusão da sociedade acima).
    const [alvoExclusaoRegistro, setAlvoExclusaoRegistro] = useState<AlvoDeExclusaoDeRegistro | null>(null);
    const [excluindoRegistro, setExcluindoRegistro] = useState(false);

    // Atos, versões e documentos da aba "Atos e Versões" / "Documentos".
    const [atos, setAtos] = useState<Ato[]>([]);
    const [versoes, setVersoes] = useState<VersaoDaSociedade[]>([]);
    const [documentos, setDocumentos] = useState<DocumentoDaSociedade[]>([]);
    const [carregandoAtos, setCarregandoAtos] = useState(true);
    const [carregandoDocumentos, setCarregandoDocumentos] = useState(true);
    const [formAto, setFormAto] = useState(false);

    // Obrigações da sociedade (aba própria). `per_page` alto porque a aba
    // mostra a agenda inteira da sociedade, não uma página dela.
    const [obrigacoes, setObrigacoes] = useState<ObrigacaoResumo[]>([]);
    const [carregandoObrigacoes, setCarregandoObrigacoes] = useState(true);
    const [formObrigacao, setFormObrigacao] = useState(false);
    const [usuarios, setUsuarios] = useState<UsuarioResumo[]>([]);

    const carregarFicha = useCallback(async () => {
        setCarregando(true);
        try {
            const dados = await getFicha(sociedadeId);
            setFicha(dados);
            setSomaQuadro(dados.soma_percentual.toLocaleString('pt-BR', { maximumFractionDigits: 4 }));
            setQuadroFecha(dados.quadro_fecha);
        } catch (erro) {
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao carregar a ficha.');
            if (erro instanceof ErroApi && erro.status === 404) navigate('/societario/sociedades');
        } finally {
            setCarregando(false);
        }
    }, [sociedadeId, navigate]);

    const carregarSocios = useCallback(async () => {
        try {
            const resposta = await listarParticipacoes(sociedadeId, historicoSocios);
            setSocios(resposta.participacoes);
            // A soma é sempre a dos vigentes, mesmo na listagem com histórico.
            setSomaQuadro(Number(resposta.soma_percentual).toLocaleString('pt-BR', { maximumFractionDigits: 4 }));
            setQuadroFecha(resposta.quadro_fecha);
        } catch (erro) {
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao carregar o quadro societário.');
        }
    }, [sociedadeId, historicoSocios]);

    const carregarAdministracoes = useCallback(async () => {
        try {
            const resposta = await listarAdministracoes(sociedadeId, historicoAdmins);
            setAdministracoes(resposta.administracoes);
        } catch (erro) {
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao carregar a administração.');
        }
    }, [sociedadeId, historicoAdmins]);

    /**
     * Atos e versões da sociedade. A listagem de atos traz `documentos_por_papel`
     * só com CONTAGENS — os documentos em si estão no detalhe de cada ato. Por
     * isso a aba "Documentos" busca o detalhe **apenas** dos atos cuja contagem
     * é maior que zero: quem não tem documento não gera chamada, e a aba fica
     * correta sem uma rota nova. Se um dia isso pesar (dezenas de atos com
     * documentos), o lugar certo é um `GET sociedades/{id}/documentos`.
     */
    const carregarAtosEVersoes = useCallback(async () => {
        setCarregandoAtos(true);
        setCarregandoDocumentos(true);
        try {
            const [respostaAtos, respostaVersoes] = await Promise.all([
                listarAtos(sociedadeId, { per_page: 100 }),
                listarVersoes(sociedadeId),
            ]);
            setAtos(respostaAtos.data);
            setVersoes(respostaVersoes.versoes);
            setCarregandoAtos(false);

            const comDocumentos = respostaAtos.data.filter(
                (ato) => Object.values(ato.documentos_por_papel ?? {}).reduce((t, n) => t + n, 0) > 0
            );
            const detalhes = await Promise.all(
                comDocumentos.map(async (ato) => {
                    try {
                        const detalhe = await getAto(ato.id);
                        return (Object.values(detalhe.documentos).flat() as DocumentoDoAto[]).map((documento) => ({ documento, ato }));
                    } catch {
                        return [];
                    }
                })
            );
            setDocumentos(detalhes.flat());
        } catch (erro) {
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao carregar os atos da sociedade.');
            setCarregandoAtos(false);
        } finally {
            setCarregandoDocumentos(false);
        }
    }, [sociedadeId]);

    const carregarObrigacoes = useCallback(async () => {
        setCarregandoObrigacoes(true);
        try {
            const resposta = await listarObrigacoesDaSociedade(sociedadeId, { per_page: 100 });
            setObrigacoes(resposta.data);
        } catch (erro) {
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao carregar as obrigações.');
        } finally {
            setCarregandoObrigacoes(false);
        }
    }, [sociedadeId]);

    useEffect(() => { if (sociedadeId) carregarObrigacoes(); }, [sociedadeId, carregarObrigacoes]);

    useEffect(() => {
        (async () => {
            try {
                setUsuarios(await listarUsuariosDaEmpresa());
            } catch {
                // Exige `usuarios.visualizar`; sem ela o campo de responsável
                // fica desabilitado com a explicação.
            }
        })();
    }, []);

    useEffect(() => { if (sociedadeId) carregarFicha(); }, [sociedadeId, carregarFicha]);
    useEffect(() => { if (sociedadeId) carregarAtosEVersoes(); }, [sociedadeId, carregarAtosEVersoes]);
    useEffect(() => { if (sociedadeId) carregarSocios(); }, [sociedadeId, carregarSocios]);
    useEffect(() => { if (sociedadeId) carregarAdministracoes(); }, [sociedadeId, carregarAdministracoes]);

    const confirmarEncerramento = async () => {
        if (!alvo) return;
        setEncerrando(true);
        try {
            const resposta = alvo.tipo === 'participacao'
                ? await encerrarParticipacao(alvo.id, dataFim)
                : await encerrarAdministracao(alvo.id, dataFim);
            toast.success(resposta.message || 'Registro encerrado.');
            setAlvo(null);
            if (alvo.tipo === 'participacao') {
                await carregarSocios();
                if (!resposta.quadro_fecha) {
                    toast.warning(`O quadro passou a somar ${resposta.soma_percentual}% — não fecha em 100%.`);
                }
            } else {
                await carregarAdministracoes();
            }
            carregarFicha();
        } catch (erro) {
            // `registro_encerrado`, `data_fim_anterior`… — mensagem do backend.
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao encerrar o registro.');
        } finally {
            setEncerrando(false);
        }
    };

    const excluir = async () => {
        setExcluindo(true);
        try {
            const resposta = await excluirSociedade(sociedadeId);
            toast.success(resposta.message || 'Sociedade excluída.');
            navigate('/societario/sociedades');
        } catch (erro) {
            // 422 `possui_atos` diz para inativar em vez de excluir.
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao excluir a sociedade.');
            setConfirmarExclusao(false);
        } finally {
            setExcluindo(false);
        }
    };

    const abrirEdicaoSocio = (s: Participacao) => { setSocioEmEdicao(s); setFormSocio(true); };
    const abrirNovoSocio = () => { setSocioEmEdicao(null); setFormSocio(true); };
    const abrirEdicaoAdmin = (a: Administracao) => { setAdminEmEdicao(a); setFormAdmin(true); };
    const abrirNovoAdmin = () => { setAdminEmEdicao(null); setFormAdmin(true); };

    /**
     * Excluir apaga a linha (lançamento errado); Encerrar data o fim de um
     * período real e mantém o histórico — a distinção que o comentário do
     * `ParticipacaoController::destroy` documenta. Por isso o backend só
     * aceita excluir registro vigente e sem ato de origem, e a confirmação
     * abaixo reforça a diferença antes de apagar.
     */
    const confirmarExclusaoDeRegistro = async () => {
        if (!alvoExclusaoRegistro) return;
        setExcluindoRegistro(true);
        try {
            const resposta = alvoExclusaoRegistro.tipo === 'participacao'
                ? await excluirParticipacao(alvoExclusaoRegistro.id)
                : await excluirAdministracao(alvoExclusaoRegistro.id);
            toast.success(resposta.message || 'Registro excluído.');
            setAlvoExclusaoRegistro(null);
            if (alvoExclusaoRegistro.tipo === 'participacao') {
                await carregarSocios();
            } else {
                await carregarAdministracoes();
            }
            carregarFicha();
        } catch (erro) {
            // `registro_de_ato`, `registro_encerrado`… — mensagem do backend.
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao excluir o registro.');
        } finally {
            setExcluindoRegistro(false);
        }
    };

    /**
     * V1..Vn na ordem em que aconteceram — é uma história, e história se lê do
     * começo (a rota devolve crescente por `numero`). A vigente é o item
     * `atual`; as históricas mostram até quando valeram.
     */
    const versoesNaLinha: TimelineItem[] = useMemo(
        () =>
            versoes.map((v) => ({
                titulo: v.rotulo || `V${v.numero}`,
                subtitulo: v.ato ? `${v.ato.numero} · ${TIPOS_DE_ATO[v.ato.tipo_ato] || v.ato.tipo_ato}` : undefined,
                descricao: v.validada_por_nome ? `Validada por ${v.validada_por_nome}` : undefined,
                data:
                    v.situacao === 'vigente'
                        ? `Vigente desde ${formatarData(v.vigente_desde)}`
                        : `${formatarData(v.vigente_desde)} — ${formatarData(v.vigente_ate)}`,
                status: v.situacao === 'vigente' ? 'atual' : 'ok',
            })),
        [versoes]
    );

    if (carregando) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 className="size-8 animate-spin text-primary" />
            </div>
        );
    }

    if (!ficha) return null;

    const { sociedade } = ficha;
    const nome = sociedade.parte?.razao_social || sociedade.parte?.nome_fantasia || 'Sociedade';

    return (
        <div className="space-y-6">
            <PageHeader
                level="section"
                eyebrow={`${mascararDocumento(sociedade.parte?.documento)} · ${TIPO_SOCIETARIO_CURTO[sociedade.tipo_societario] || sociedade.tipo_societario}`}
                title={nome}
                description={sociedade.nire ? `NIRE ${sociedade.nire}` : undefined}
                onBack={() => navigate('/societario/sociedades')}
                actions={
                    <>
                        <Badge
                            variant="outline"
                            className={cn(
                                'border-transparent text-[10px] font-bold uppercase',
                                sociedade.status === 'ativa' ? 'bg-success/10 text-success' : 'bg-muted text-muted-foreground'
                            )}
                        >
                            {sociedade.status}
                        </Badge>
                        {/* O badge da soma do quadro: verde quando fecha em 100%,
                            âmbar quando não — a informação que decide se um ato
                            pode ser validado (fatia seguinte). */}
                        {somaQuadro !== null && (
                            <Badge
                                variant="outline"
                                className={cn(
                                    'border-transparent text-[10px] font-bold',
                                    quadroFecha ? 'bg-success/10 text-success' : 'bg-warning/10 text-warning'
                                )}
                                title={quadroFecha ? 'O quadro societário fecha em 100%.' : 'O quadro societário não fecha em 100%.'}
                            >
                                QUADRO {somaQuadro}%
                            </Badge>
                        )}
                        {podeEditar && (
                            <Button variant="outline" size="sm" onClick={() => setFormSociedade(true)}>
                                <Pencil className="mr-2 size-4" /> Editar
                            </Button>
                        )}
                        {podeExcluir && (
                            <Button variant="outline" size="sm" onClick={() => setConfirmarExclusao(true)}>
                                <Trash2 className="mr-2 size-4" /> Excluir
                            </Button>
                        )}
                    </>
                }
            />

            <Tabs defaultValue="geral">
                <TabsList variant="line" className="w-full justify-start overflow-x-auto">
                    <TabsTrigger value="geral">Visão geral</TabsTrigger>
                    <TabsTrigger value="socios">Sócios</TabsTrigger>
                    <TabsTrigger value="administracao">Administração</TabsTrigger>
                    <TabsTrigger value="atos">Atos e Versões</TabsTrigger>
                    <TabsTrigger value="documentos">Documentos</TabsTrigger>
                    <TabsTrigger value="obrigacoes">
                        Obrigações{obrigacoes.length > 0 && ` (${obrigacoes.length})`}
                    </TabsTrigger>
                    <TabsTrigger value="regras">Regras</TabsTrigger>
                </TabsList>

                {/* ------------------------------------------------ visão geral */}
                <TabsContent value="geral" className="mt-4 space-y-4">
                    <div className="grid gap-4 lg:grid-cols-3">
                        <Card className="shadow-none lg:col-span-2">
                            <CardHeader className="border-b pb-3">
                                <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">Identificação</CardTitle>
                            </CardHeader>
                            <CardContent className="grid gap-4 p-5 sm:grid-cols-3">
                                <Dado rotulo="Razão social">{nome}</Dado>
                                <Dado rotulo="Nome fantasia">{sociedade.parte?.nome_fantasia || '—'}</Dado>
                                <Dado rotulo="CNPJ">{mascararDocumento(sociedade.parte?.documento)}</Dado>
                                <Dado rotulo="NIRE">{sociedade.nire || '—'}</Dado>
                                <Dado rotulo="Tipo societário">{TIPO_SOCIETARIO_CURTO[sociedade.tipo_societario] || sociedade.tipo_societario}</Dado>
                                <Dado rotulo="Natureza jurídica">{sociedade.natureza_juridica || '—'}</Dado>
                                <Dado rotulo="Constituição">{formatarData(sociedade.data_constituicao)}</Dado>
                                <Dado rotulo="Órgão de registro">{sociedade.orgao_registro || '—'}</Dado>
                                <Dado rotulo="Exercício social">
                                    {formatarExercicio(sociedade.exercicio_inicio)} a {formatarExercicio(sociedade.exercicio_fim)}
                                </Dado>
                                {sociedade.objeto_social && (
                                    <div className="sm:col-span-3">
                                        <p className="text-[11px] font-medium uppercase text-muted-foreground">Objeto social</p>
                                        <p className="mt-0.5 whitespace-pre-wrap text-sm">{sociedade.objeto_social}</p>
                                    </div>
                                )}
                            </CardContent>
                        </Card>

                        <div className="space-y-4">
                            <Card className="shadow-none">
                                <CardHeader className="border-b pb-3">
                                    <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">Capital</CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-3 p-5">
                                    <Dado rotulo="Capital social">{formatarMoeda(sociedade.capital_social)}</Dado>
                                    <Dado rotulo="Integralizado">{formatarMoeda(sociedade.capital_integralizado)}</Dado>
                                    <Dado rotulo="A integralizar">{formatarMoeda(sociedade.capital_a_integralizar)}</Dado>
                                    <Dado rotulo="Quotas/ações">{sociedade.quantidade_quotas?.toLocaleString('pt-BR') || '—'}</Dado>
                                </CardContent>
                            </Card>

                            <Card className="shadow-none">
                                <CardHeader className="border-b pb-3">
                                    <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">Posição oficial</CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-3 p-5">
                                    <Dado rotulo="Versão vigente">
                                        {ficha.versao_vigente
                                            ? `${ficha.versao_vigente.rotulo} · desde ${formatarData(ficha.versao_vigente.vigente_desde)}`
                                            : 'Nenhuma — nenhum ato validado.'}
                                    </Dado>
                                    <Dado rotulo="Último ato">
                                        {ficha.ultimo_ato
                                            ? `${ficha.ultimo_ato.numero} · ${STATUS_DO_ATO[ficha.ultimo_ato.status] || ficha.ultimo_ato.status}`
                                            : 'Sem atos registrados.'}
                                    </Dado>
                                </CardContent>
                            </Card>
                        </div>
                    </div>

                    <div className="grid gap-4 lg:grid-cols-2">
                        <Card className="shadow-none">
                            <CardHeader className="border-b pb-3">
                                <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">Sócios vigentes</CardTitle>
                            </CardHeader>
                            <CardContent className="p-0">
                                {ficha.socios.length === 0 ? (
                                    <Vazio icone={Users} titulo="Nenhum sócio no quadro." />
                                ) : (
                                    <div className="divide-y divide-border">
                                        {ficha.socios.map((s) => (
                                            <div key={s.id} className="flex items-center justify-between gap-3 px-5 py-3">
                                                <div className="min-w-0">
                                                    <p className="truncate text-sm font-medium">{nomeDaParte(s.parte)}</p>
                                                    <p className="truncate text-xs text-muted-foreground">{mascararDocumento(s.parte?.documento)}</p>
                                                </div>
                                                <span className="shrink-0 text-sm font-semibold">{formatarPercentual(s.percentual)}</span>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </CardContent>
                        </Card>

                        <Card className="shadow-none">
                            <CardHeader className="border-b pb-3">
                                <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">Administração vigente</CardTitle>
                            </CardHeader>
                            <CardContent className="p-0">
                                {ficha.administradores.length === 0 ? (
                                    <Vazio icone={ShieldCheck} titulo="Nenhum administrador em exercício." />
                                ) : (
                                    <div className="divide-y divide-border">
                                        {ficha.administradores.map((a) => (
                                            <div key={a.id} className="flex items-center justify-between gap-3 px-5 py-3">
                                                <div className="min-w-0">
                                                    <p className="truncate text-sm font-medium">{nomeDaParte(a.parte)}</p>
                                                    <p className="truncate text-xs text-muted-foreground">
                                                        desde {formatarData(a.data_inicio)}
                                                    </p>
                                                </div>
                                                <Badge variant="outline" className="shrink-0 text-[10px]">{a.cargo_descricao || a.cargo_rotulo}</Badge>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </CardContent>
                        </Card>
                    </div>
                </TabsContent>

                {/* ---------------------------------------------------- sócios */}
                <TabsContent value="socios" className="mt-4 space-y-3">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div className="flex items-center gap-3">
                            <label className="flex items-center gap-2 text-sm text-muted-foreground">
                                <input type="checkbox" checked={historicoSocios} onChange={(e) => setHistoricoSocios(e.target.checked)} />
                                <History className="size-4" /> Mostrar histórico
                            </label>
                            {somaQuadro !== null && (
                                <Badge
                                    variant="outline"
                                    className={cn('border-transparent text-[10px] font-bold', quadroFecha ? 'bg-success/10 text-success' : 'bg-warning/10 text-warning')}
                                >
                                    SOMA {somaQuadro}% {quadroFecha ? '· fecha' : '· não fecha'}
                                </Badge>
                            )}
                        </div>
                        {podeEditar && (
                            <Button size="sm" onClick={abrirNovoSocio}>
                                <Plus className="mr-2 size-4" /> Adicionar sócio
                            </Button>
                        )}
                    </div>

                    <Card className="shadow-none">
                        <CardContent className="p-0">
                            {socios.length === 0 ? (
                                <Vazio icone={Users} titulo="Nenhum sócio cadastrado." descricao="Adicione os sócios ou registre o ato de constituição." />
                            ) : (
                                <div className="overflow-x-auto">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>Sócio</TableHead>
                                                <TableHead className="text-right">Participação</TableHead>
                                                <TableHead className="text-right">Quotas</TableHead>
                                                <TableHead>Início</TableHead>
                                                <TableHead>Fim</TableHead>
                                                <TableHead>Origem</TableHead>
                                                <TableHead className="text-right">Ações</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {socios.map((s) => {
                                                const encerrada = s.status === 'encerrada';
                                                const editavel = podeEditarOuExcluir(s);
                                                return (
                                                    <TableRow key={s.id} className={cn(encerrada && 'opacity-60')}>
                                                        <TableCell>
                                                            <div className="flex items-center gap-2">
                                                                {s.parte?.tipo === 'pj' ? <Building2 className="size-4 text-muted-foreground" /> : <User className="size-4 text-muted-foreground" />}
                                                                <div className="min-w-0">
                                                                    <p className="truncate text-sm font-medium">{nomeDaParte(s.parte)}</p>
                                                                    <p className="truncate text-xs text-muted-foreground">{mascararDocumento(s.parte?.documento)}</p>
                                                                </div>
                                                            </div>
                                                        </TableCell>
                                                        <TableCell className="text-right text-sm font-semibold">{formatarPercentual(s.percentual)}</TableCell>
                                                        <TableCell className="text-right text-sm">{s.quantidade_quotas?.toLocaleString('pt-BR') || '—'}</TableCell>
                                                        <TableCell className="whitespace-nowrap text-sm">{formatarData(s.data_inicio)}</TableCell>
                                                        <TableCell className="whitespace-nowrap text-sm">{formatarData(s.data_fim)}</TableCell>
                                                        <TableCell className="text-xs text-muted-foreground">
                                                            {s.ato_origem_id ? `Ato #${s.ato_origem_id}` : 'Cadastro manual'}
                                                        </TableCell>
                                                        <TableCell className="text-right">
                                                            {encerrada ? (
                                                                <Badge variant="outline" className="border-transparent bg-muted text-[10px] font-bold uppercase text-muted-foreground">encerrada</Badge>
                                                            ) : podeEditar ? (
                                                                <div className="flex items-center justify-end gap-1">
                                                                    {editavel ? (
                                                                        <Button variant="ghost" size="sm" onClick={() => abrirEdicaoSocio(s)}>
                                                                            <Pencil className="mr-1.5 size-4" /> Editar
                                                                        </Button>
                                                                    ) : (
                                                                        <Tooltip>
                                                                            <TooltipTrigger asChild>
                                                                                <span>
                                                                                    <Button variant="ghost" size="sm" disabled>
                                                                                        <Pencil className="mr-1.5 size-4" /> Editar
                                                                                    </Button>
                                                                                </span>
                                                                            </TooltipTrigger>
                                                                            <TooltipContent>
                                                                                Este registro veio de um ato societário e só pode ser alterado pelo ato.
                                                                            </TooltipContent>
                                                                        </Tooltip>
                                                                    )}
                                                                    <Button
                                                                        variant="ghost"
                                                                        size="sm"
                                                                        onClick={() => { setAlvo({ tipo: 'participacao', id: s.id, nome: nomeDaParte(s.parte), dataInicio: s.data_inicio }); setDataFim(hojeISO()); }}
                                                                    >
                                                                        <XCircle className="mr-1.5 size-4" /> Encerrar
                                                                    </Button>
                                                                    {podeExcluir && (editavel ? (
                                                                        <Button
                                                                            variant="ghost"
                                                                            size="sm"
                                                                            className="text-destructive hover:text-destructive"
                                                                            onClick={() => setAlvoExclusaoRegistro({ tipo: 'participacao', id: s.id, nome: nomeDaParte(s.parte) })}
                                                                        >
                                                                            <Trash2 className="mr-1.5 size-4" /> Excluir
                                                                        </Button>
                                                                    ) : (
                                                                        <Tooltip>
                                                                            <TooltipTrigger asChild>
                                                                                <span>
                                                                                    <Button variant="ghost" size="sm" disabled className="text-destructive/50">
                                                                                        <Trash2 className="mr-1.5 size-4" /> Excluir
                                                                                    </Button>
                                                                                </span>
                                                                            </TooltipTrigger>
                                                                            <TooltipContent>
                                                                                Registro de um ato societário — só pode ser excluído desfazendo o ato.
                                                                            </TooltipContent>
                                                                        </Tooltip>
                                                                    ))}
                                                                </div>
                                                            ) : null}
                                                        </TableCell>
                                                    </TableRow>
                                                );
                                            })}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </TabsContent>

                {/* ---------------------------------------------- administração */}
                <TabsContent value="administracao" className="mt-4 space-y-3">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <label className="flex items-center gap-2 text-sm text-muted-foreground">
                            <input type="checkbox" checked={historicoAdmins} onChange={(e) => setHistoricoAdmins(e.target.checked)} />
                            <History className="size-4" /> Mostrar histórico
                        </label>
                        {podeEditar && (
                            <Button size="sm" onClick={abrirNovoAdmin}>
                                <Plus className="mr-2 size-4" /> Nomear administrador
                            </Button>
                        )}
                    </div>

                    <Card className="shadow-none">
                        <CardContent className="p-0">
                            {administracoes.length === 0 ? (
                                <Vazio icone={ShieldCheck} titulo="Nenhum administrador cadastrado." />
                            ) : (
                                <div className="overflow-x-auto">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>Pessoa</TableHead>
                                                <TableHead>Cargo</TableHead>
                                                <TableHead>Mandato</TableHead>
                                                <TableHead>Início</TableHead>
                                                <TableHead>Término</TableHead>
                                                <TableHead>Representação</TableHead>
                                                <TableHead className="text-right">Ações</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {administracoes.map((a) => {
                                                const encerrada = a.status === 'encerrada';
                                                const editavel = podeEditarOuExcluir(a);
                                                return (
                                                    <TableRow key={a.id} className={cn(encerrada && 'opacity-60')}>
                                                        <TableCell>
                                                            <p className="text-sm font-medium">{nomeDaParte(a.parte)}</p>
                                                            <p className="text-xs text-muted-foreground">{mascararDocumento(a.parte?.documento)}</p>
                                                        </TableCell>
                                                        <TableCell className="text-sm">{a.cargo_descricao || a.cargo_rotulo}</TableCell>
                                                        <TableCell className="text-sm">{a.mandato_indeterminado ? 'Indeterminado' : 'Com prazo'}</TableCell>
                                                        <TableCell className="whitespace-nowrap text-sm">{formatarData(a.data_inicio)}</TableCell>
                                                        <TableCell className="whitespace-nowrap text-sm">{formatarData(a.data_fim)}</TableCell>
                                                        <TableCell className="text-sm">{a.forma_representacao || '—'}</TableCell>
                                                        <TableCell className="text-right">
                                                            {encerrada ? (
                                                                <Badge variant="outline" className="border-transparent bg-muted text-[10px] font-bold uppercase text-muted-foreground">encerrada</Badge>
                                                            ) : podeEditar ? (
                                                                <div className="flex items-center justify-end gap-1">
                                                                    {editavel ? (
                                                                        <Button variant="ghost" size="sm" onClick={() => abrirEdicaoAdmin(a)}>
                                                                            <Pencil className="mr-1.5 size-4" /> Editar
                                                                        </Button>
                                                                    ) : (
                                                                        <Tooltip>
                                                                            <TooltipTrigger asChild>
                                                                                <span>
                                                                                    <Button variant="ghost" size="sm" disabled>
                                                                                        <Pencil className="mr-1.5 size-4" /> Editar
                                                                                    </Button>
                                                                                </span>
                                                                            </TooltipTrigger>
                                                                            <TooltipContent>
                                                                                Este registro veio de um ato societário e só pode ser alterado pelo ato.
                                                                            </TooltipContent>
                                                                        </Tooltip>
                                                                    )}
                                                                    <Button
                                                                        variant="ghost"
                                                                        size="sm"
                                                                        onClick={() => { setAlvo({ tipo: 'administracao', id: a.id, nome: nomeDaParte(a.parte), dataInicio: a.data_inicio }); setDataFim(hojeISO()); }}
                                                                    >
                                                                        <XCircle className="mr-1.5 size-4" /> Encerrar
                                                                    </Button>
                                                                    {podeExcluir && (editavel ? (
                                                                        <Button
                                                                            variant="ghost"
                                                                            size="sm"
                                                                            className="text-destructive hover:text-destructive"
                                                                            onClick={() => setAlvoExclusaoRegistro({ tipo: 'administracao', id: a.id, nome: nomeDaParte(a.parte) })}
                                                                        >
                                                                            <Trash2 className="mr-1.5 size-4" /> Excluir
                                                                        </Button>
                                                                    ) : (
                                                                        <Tooltip>
                                                                            <TooltipTrigger asChild>
                                                                                <span>
                                                                                    <Button variant="ghost" size="sm" disabled className="text-destructive/50">
                                                                                        <Trash2 className="mr-1.5 size-4" /> Excluir
                                                                                    </Button>
                                                                                </span>
                                                                            </TooltipTrigger>
                                                                            <TooltipContent>
                                                                                Registro de um ato societário — só pode ser excluído desfazendo o ato.
                                                                            </TooltipContent>
                                                                        </Tooltip>
                                                                    ))}
                                                                </div>
                                                            ) : null}
                                                        </TableCell>
                                                    </TableRow>
                                                );
                                            })}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </TabsContent>

                {/* --------------------------------------------- atos e versões */}
                <TabsContent value="atos" className="mt-4">
                    <div className="grid gap-4 lg:grid-cols-2">
                        <Card className="shadow-none">
                            <CardHeader className="border-b pb-3">
                                <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">Versões do contrato social</CardTitle>
                            </CardHeader>
                            <CardContent className="p-5">
                                {carregandoAtos ? (
                                    <div className="flex h-24 items-center justify-center">
                                        <Loader2 className="size-6 animate-spin text-primary" />
                                    </div>
                                ) : (
                                    <Timeline
                                        itens={versoesNaLinha}
                                        vazio="Nenhuma versão — a V1 nasce quando o ato de constituição é validado."
                                    />
                                )}
                            </CardContent>
                        </Card>

                        <Card className="shadow-none">
                            <CardHeader className="flex flex-row items-center justify-between border-b pb-3">
                                <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">
                                    Atos {atos.length > 0 && <span className="text-muted-foreground/60">({atos.length})</span>}
                                </CardTitle>
                                <div className="flex gap-2">
                                    {podeGerarComIa && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => navigate(`/societario/sociedades/${sociedadeId}/nova-alteracao-ia`)}
                                        >
                                            <Sparkles className="mr-1.5 size-4" /> Nova Alteração com IA
                                        </Button>
                                    )}
                                    {podeEditar && (
                                        <Button size="sm" onClick={() => setFormAto(true)}>
                                            <Plus className="mr-1.5 size-4" /> Novo ato
                                        </Button>
                                    )}
                                </div>
                            </CardHeader>
                            <CardContent className="p-0">
                                {carregandoAtos ? (
                                    <div className="flex h-32 items-center justify-center">
                                        <Loader2 className="size-6 animate-spin text-primary" />
                                    </div>
                                ) : atos.length === 0 ? (
                                    <Vazio
                                        icone={FileStack}
                                        titulo="Nenhum ato nesta sociedade."
                                        descricao="O ato é a unidade de mudança: minuta, assinatura, registro e validação."
                                    />
                                ) : (
                                    <div className="divide-y divide-border">
                                        {atos.map((ato) => (
                                            <button
                                                key={ato.id}
                                                type="button"
                                                className="flex w-full items-center gap-3 px-5 py-3 text-left hover:bg-muted/50"
                                                onClick={() => navigate(`/societario/atos/${ato.id}`)}
                                            >
                                                <div className="min-w-0 flex-1">
                                                    <p className="truncate text-sm font-medium">
                                                        <span className="font-mono">{ato.numero}</span> · {TIPOS_DE_ATO[ato.tipo_ato] || ato.tipo_ato}
                                                    </p>
                                                    <p className="truncate text-xs text-muted-foreground">
                                                        {ato.titulo} · {formatarData(ato.data_registro || ato.data_assinatura)}
                                                    </p>
                                                </div>
                                                <Badge
                                                    variant="outline"
                                                    className={cn(
                                                        'shrink-0 whitespace-nowrap border-transparent text-[10px] font-bold uppercase',
                                                        ato.status === 'concluido' && 'bg-success/10 text-success',
                                                        ato.status === 'cancelado' && 'bg-destructive/10 text-destructive',
                                                        ato.status !== 'concluido' && ato.status !== 'cancelado' && 'bg-muted text-muted-foreground'
                                                    )}
                                                >
                                                    {STATUS_DO_ATO[ato.status] || ato.status}
                                                </Badge>
                                            </button>
                                        ))}
                                    </div>
                                )}
                            </CardContent>
                        </Card>
                    </div>
                </TabsContent>

                {/* ------------------------------------------------ documentos */}
                <TabsContent value="documentos" className="mt-4">
                    {carregandoDocumentos ? (
                        <Card className="shadow-none">
                            <CardContent className="flex h-40 items-center justify-center p-0">
                                <Loader2 className="size-6 animate-spin text-primary" />
                            </CardContent>
                        </Card>
                    ) : documentos.length === 0 ? (
                        <Card className="shadow-none">
                            <CardContent className="p-0">
                                <Vazio
                                    icone={FileText}
                                    titulo="Nenhum documento societário."
                                    descricao="Minutas, documentos assinados e registrados aparecem aqui conforme os atos avançam."
                                />
                            </CardContent>
                        </Card>
                    ) : (
                        <div className="grid gap-4 lg:grid-cols-2">
                            {PAPEIS_DE_DOCUMENTO.map(({ valor: papel, rotulo }) => {
                                const doPapel = documentos.filter((item) => item.documento.papel === papel);
                                if (doPapel.length === 0) return null;
                                return (
                                    <Card key={papel} className="shadow-none">
                                        <CardHeader className="border-b pb-3">
                                            <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">
                                                {rotulo} <span className="text-muted-foreground/60">({doPapel.length})</span>
                                            </CardTitle>
                                        </CardHeader>
                                        <CardContent className="p-0">
                                            <div className="divide-y divide-border">
                                                {doPapel.map(({ documento, ato }) => (
                                                    <div key={documento.id} className={cn('flex items-center gap-3 px-5 py-3', !documento.ativo && 'opacity-60')}>
                                                        <FileText className="size-4 shrink-0 text-muted-foreground" />
                                                        <div className="min-w-0 flex-1">
                                                            <p className="truncate text-sm">
                                                                {documento.nome_original || `Documento #${documento.documento_id ?? documento.id}`}
                                                            </p>
                                                            <button
                                                                type="button"
                                                                className="truncate text-[11px] text-muted-foreground hover:underline"
                                                                onClick={() => navigate(`/societario/atos/${ato.id}`)}
                                                            >
                                                                <span className="font-mono">{ato.numero}</span> · v{documento.versao} · {formatarDataHora(documento.criado_em)}
                                                            </button>
                                                        </div>
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            title="Baixar"
                                                            onClick={async () => {
                                                                try {
                                                                    await baixarDocumentoDoAto(documento);
                                                                } catch (erro) {
                                                                    toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao baixar o documento.');
                                                                }
                                                            }}
                                                        >
                                                            <Download className="size-4" />
                                                        </Button>
                                                    </div>
                                                ))}
                                            </div>
                                        </CardContent>
                                    </Card>
                                );
                            })}
                        </div>
                    )}
                </TabsContent>

                {/* ------------------------------------------------ obrigações */}
                <TabsContent value="obrigacoes" className="mt-4">
                    <Card className="shadow-none">
                        <CardHeader className="flex flex-row items-center justify-between border-b pb-3">
                            <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">
                                Obrigações da sociedade
                            </CardTitle>
                            {podeEditar && (
                                <Button size="sm" onClick={() => setFormObrigacao(true)}>
                                    <Plus className="mr-1.5 size-4" /> Nova obrigação
                                </Button>
                            )}
                        </CardHeader>
                        <CardContent className="p-0">
                            {carregandoObrigacoes ? (
                                <div className="flex h-32 items-center justify-center">
                                    <Loader2 className="size-6 animate-spin text-primary" />
                                </div>
                            ) : obrigacoes.length === 0 ? (
                                <Vazio
                                    icone={CalendarClock}
                                    titulo="Nenhuma obrigação nesta sociedade."
                                    descricao="Crie uma à mão ou configure as regras na aba ao lado para o motor gerar a agenda."
                                />
                            ) : (
                                <div className="overflow-x-auto">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>Vencimento</TableHead>
                                                <TableHead>Obrigação</TableHead>
                                                <TableHead>Responsável</TableHead>
                                                <TableHead className="text-center">Checklist</TableHead>
                                                <TableHead>Status</TableHead>
                                                <TableHead>Criticidade</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {obrigacoes.map((o) => (
                                                <TableRow
                                                    key={o.id}
                                                    className="cursor-pointer"
                                                    onClick={() => navigate(`/societario/obrigacoes/${o.id}`)}
                                                >
                                                    <TableCell className="whitespace-nowrap text-sm">{formatarData(o.data_limite)}</TableCell>
                                                    <TableCell className="text-sm">
                                                        <p className="font-medium">{o.titulo}</p>
                                                        <p className="text-xs text-muted-foreground">
                                                            {TIPOS_DE_OBRIGACAO[o.tipo] || o.tipo}
                                                            {o.competencia ? ` · ${formatarCompetencia(o.competencia)}` : ''}
                                                            {o.origem === 'regra' ? ' · gerada por regra' : ''}
                                                        </p>
                                                    </TableCell>
                                                    <TableCell className="text-sm">
                                                        {o.responsavel?.nome || <span className="text-muted-foreground">—</span>}
                                                    </TableCell>
                                                    <TableCell className="whitespace-nowrap text-center text-sm">
                                                        {o.checklist.total === 0 ? '—' : `${o.checklist.concluidos}/${o.checklist.total}`}
                                                    </TableCell>
                                                    <TableCell>
                                                        <Badge
                                                            variant="outline"
                                                            className={cn(
                                                                'whitespace-nowrap border-transparent text-[10px] font-bold uppercase',
                                                                o.status === 'concluida' && 'bg-success/10 text-success',
                                                                o.status === 'cancelada' && 'bg-destructive/10 text-destructive',
                                                                (o.status === 'pendente' || o.status === 'em_andamento') && 'bg-muted text-muted-foreground'
                                                            )}
                                                        >
                                                            {STATUS_DA_OBRIGACAO[o.status] || o.status}
                                                        </Badge>
                                                    </TableCell>
                                                    <TableCell>
                                                        {o.criticidade && o.criticidade !== 'nenhuma' ? (
                                                            <Badge
                                                                variant="outline"
                                                                className={cn(
                                                                    'whitespace-nowrap border-transparent text-[10px] font-bold uppercase',
                                                                    COR_DA_CRITICIDADE[o.criticidade]
                                                                )}
                                                            >
                                                                {CRITICIDADES[o.criticidade]}
                                                            </Badge>
                                                        ) : (
                                                            <span className="text-xs text-muted-foreground">—</span>
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </TabsContent>

                {/* ---------------------------------------------------- regras */}
                <TabsContent value="regras" className="mt-4">
                    <RegrasForm
                        sociedadeId={sociedadeId}
                        podeGerenciar={podeGerenciar}
                        // Salvar ou gerar cria obrigações na hora: a aba ao lado
                        // recarrega sem o usuário precisar sair e voltar.
                        onGerou={() => carregarObrigacoes()}
                    />
                </TabsContent>
            </Tabs>

            {/* ------------------------------------------------------- modais */}
            <ObrigacaoForm
                aberto={formObrigacao}
                onFechar={() => setFormObrigacao(false)}
                sociedadeId={sociedadeId}
                usuarios={usuarios}
                onSalvo={() => carregarObrigacoes()}
            />
            <SociedadeForm
                aberto={formSociedade}
                onFechar={() => setFormSociedade(false)}
                sociedade={sociedade}
                onSalvo={() => carregarFicha()}
            />
            <ParticipacaoForm
                aberto={formSocio}
                onFechar={() => { setFormSocio(false); setSocioEmEdicao(null); }}
                sociedadeId={sociedadeId}
                parteDaSociedadeId={sociedade.parte_id}
                participacao={socioEmEdicao}
                onSalvo={() => { carregarSocios(); carregarFicha(); }}
            />
            <AdministracaoForm
                aberto={formAdmin}
                onFechar={() => { setFormAdmin(false); setAdminEmEdicao(null); }}
                sociedadeId={sociedadeId}
                administracao={adminEmEdicao}
                onSalvo={() => { carregarAdministracoes(); carregarFicha(); }}
            />
            <NovoAtoForm
                aberto={formAto}
                onFechar={() => setFormAto(false)}
                sociedadeId={sociedadeId}
                onCriado={(ato) => navigate(`/societario/atos/${ato.id}`)}
            />

            <Dialog open={!!alvo} onOpenChange={(v) => !v && setAlvo(null)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Encerrar registro</DialogTitle>
                        <DialogDescription>
                            {alvo?.tipo === 'participacao'
                                ? `A participação de ${alvo?.nome} deixa de ser vigente na data informada e continua no histórico.`
                                : `O mandato de ${alvo?.nome} deixa de ser vigente na data informada e continua no histórico.`}
                        </DialogDescription>
                    </DialogHeader>
                    <div>
                        <Label className="mb-1.5 block text-xs">Data de encerramento *</Label>
                        <Input type="date" value={dataFim} onChange={(e) => setDataFim(e.target.value)} />
                        {alvo?.dataInicio && (
                            <p className="mt-1 text-[11px] text-muted-foreground">
                                Não pode ser anterior ao início ({formatarData(alvo.dataInicio)}).
                            </p>
                        )}
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setAlvo(null)} disabled={encerrando}>Cancelar</Button>
                        <Button onClick={confirmarEncerramento} disabled={encerrando}>
                            {encerrando ? <Loader2 className="mr-2 size-4 animate-spin" /> : <CalendarClock className="mr-2 size-4" />}
                            Encerrar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!alvoExclusaoRegistro} onOpenChange={(v) => !v && setAlvoExclusaoRegistro(null)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <AlertTriangle className="size-5 text-destructive" /> Excluir registro
                        </DialogTitle>
                        <DialogDescription>
                            {alvoExclusaoRegistro?.tipo === 'participacao'
                                ? `A participação de ${alvoExclusaoRegistro?.nome} será apagada — não fica no histórico. Use isto só para corrigir um lançamento errado; se ${alvoExclusaoRegistro?.nome} de fato saiu da sociedade, cancele e use "Encerrar" em vez de excluir.`
                                : `O registro de administração de ${alvoExclusaoRegistro?.nome} será apagado — não fica no histórico. Use isto só para corrigir um lançamento errado; se o mandato de fato terminou, cancele e use "Encerrar" em vez de excluir.`}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setAlvoExclusaoRegistro(null)} disabled={excluindoRegistro}>Cancelar</Button>
                        <Button variant="destructive" onClick={confirmarExclusaoDeRegistro} disabled={excluindoRegistro}>
                            {excluindoRegistro ? <Loader2 className="mr-2 size-4 animate-spin" /> : <Trash2 className="mr-2 size-4" />}
                            Excluir
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={confirmarExclusao} onOpenChange={setConfirmarExclusao}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <AlertTriangle className="size-5 text-destructive" /> Excluir sociedade
                        </DialogTitle>
                        <DialogDescription>
                            A parte vinculada não é excluída. Sociedades com atos registrados não podem ser excluídas — inative-as.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setConfirmarExclusao(false)} disabled={excluindo}>Cancelar</Button>
                        <Button variant="destructive" onClick={excluir} disabled={excluindo}>
                            {excluindo ? <Loader2 className="mr-2 size-4 animate-spin" /> : <Trash2 className="mr-2 size-4" />}
                            Excluir
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
};

export default SociedadeFichaPage;
