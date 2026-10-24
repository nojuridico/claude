import React, { useCallback, useEffect, useState } from 'react';
import { useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { ArrowLeft, Loader2, Pencil, RefreshCw, ShieldAlert, ShieldCheck } from 'lucide-react';
import { toast } from 'sonner';

import { PageHeader } from '../../../components/shell/PageHeader';
import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent } from '../../../components/ui/card';
import InstrucaoIaForm from '../../components/Societario/InstrucaoIaForm';
import MinutaPreview from '../../components/Societario/MinutaPreview';
import RevisaoComparativa from '../../components/Societario/RevisaoComparativa';
import { useHabilidade } from '../../hooks/useHabilidade';
import {
    ErroApi,
    ROTULO_DA_BASE_DOCUMENTAL,
    aprovarGeracaoIa,
    empresaAtivaId,
    formatarDataHora,
    getAto,
    getCatalogoDocumentos,
    getFicha,
    gerarPropostaIa,
    mascararDocumento,
    mensagemDeErro,
    nomeDaParte,
    regenerarGeracaoIa,
    type AtoCompleto,
    type Ficha,
    type GeracaoIa,
    type ItemDoCatalogoDeDocumentos,
    type TipoDocumentoIa,
} from '../../services/societarioApi';

/**
 * "Nova Alteração com IA" (C1, C2) — instrução → revisão comparativa → ações.
 *
 * Nada é gravado nesta tela antes de "Aprovar": `store`/`regenerar` só
 * produzem uma proposta em `ato_geracoes_ia` para revisão humana (§22). Quem
 * escreve a posição societária de verdade é sempre `AlteracaoRequest`, do
 * lado do backend, no momento de aprovar — a mesma porta do cadastro manual.
 *
 * Dois pontos de entrada (mesma página, mesmo componente): a ficha da
 * sociedade, sem `ato_id` na URL — aprovar cria um ato novo em rascunho — e
 * o ato já em rascunho, com `?ato_id=`, quando alguém começou manualmente e
 * pede ajuda da IA no meio do caminho.
 */
export const NovaAlteracaoIaPage: React.FC = () => {
    const { id } = useParams();
    const sociedadeId = Number(id);
    const [searchParams] = useSearchParams();
    const atoIdParam = searchParams.get('ato_id');
    const atoId = atoIdParam ? Number(atoIdParam) : null;

    const navigate = useNavigate();
    const { temHabilidade, loading: carregandoHabilidades } = useHabilidade(empresaAtivaId());
    const podeGerar = temHabilidade('societario.gerar_documentos');

    const [ficha, setFicha] = useState<Ficha | null>(null);
    const [ato, setAto] = useState<AtoCompleto | null>(null);
    const [carregando, setCarregando] = useState(true);

    /** O catálogo (C5), pela rota — `InstrucaoIaForm` filtra as entradas que servem a esta tela. */
    const [catalogo, setCatalogo] = useState<ItemDoCatalogoDeDocumentos[]>([]);
    const [catalogoCarregando, setCatalogoCarregando] = useState(true);

    const [fase, setFase] = useState<'instrucao' | 'revisao'>('instrucao');
    /** Vazio até o catálogo carregar — `InstrucaoIaForm` converge isto para a primeira chave real (ver seu efeito de sincronização). */
    const [tipoDocumento, setTipoDocumento] = useState<TipoDocumentoIa>('');
    const [instrucao, setInstrucao] = useState('');
    const [deliberacao, setDeliberacao] = useState<Record<string, unknown>>({});

    /** A última proposta VÁLIDA — a única que a revisão mostra. */
    const [geracao, setGeracao] = useState<GeracaoIa | null>(null);
    /** O id a encadear no próximo `regenerar` — sobrevive a uma resposta inválida (a linha ficou gravada para auditoria). */
    const [ultimoGeracaoId, setUltimoGeracaoId] = useState<number | null>(null);

    const [enviando, setEnviando] = useState(false);
    const [regenerando, setRegenerando] = useState(false);
    const [aprovando, setAprovando] = useState(false);
    const [erro, setErro] = useState<ErroApi | null>(null);

    const carregar = useCallback(async () => {
        if (!sociedadeId) return;
        setCarregando(true);
        try {
            const dadosFicha = await getFicha(sociedadeId);
            setFicha(dadosFicha);
        } catch (e) {
            toast.error(mensagemDeErro(e, 'Não foi possível carregar a sociedade.'));
            if (e instanceof ErroApi && e.status === 404) navigate('/societario/sociedades');
        } finally {
            setCarregando(false);
        }

        if (atoId) {
            try {
                const dadosAto = await getAto(atoId);
                setAto(dadosAto.ato);
            } catch {
                // Segue sem o rótulo do ato — a aprovação confere de novo no
                // backend, e um id de outro ato/empresa vira 404 só ali.
            }
        }
    }, [sociedadeId, atoId, navigate]);

    useEffect(() => {
        carregar();
    }, [carregar]);

    // O catálogo (C5) não depende da sociedade — carrega uma vez só. Erro aqui
    // não veta a tela: `catalogo` fica `[]`, `InstrucaoIaForm` filtra um vazio
    // e mostra "não foi possível carregar" no lugar do seletor, em vez de um
    // <select> sem opção nenhuma parecendo quebrado.
    useEffect(() => {
        let cancelado = false;
        getCatalogoDocumentos()
            .then((resposta) => {
                if (!cancelado) setCatalogo(resposta.catalogo);
            })
            .catch(() => {
                // Sem toast: o vazio já vira mensagem clara dentro do formulário.
            })
            .finally(() => {
                if (!cancelado) setCatalogoCarregando(false);
            });
        return () => {
            cancelado = true;
        };
    }, []);

    const onDeliberacaoChange = (campo: string, valor: unknown) => {
        setDeliberacao((atual) => ({ ...atual, [campo]: valor }));
    };

    const registrarFalha = (e: unknown) => {
        if (e instanceof ErroApi) {
            setErro(e);
            const geracaoId = e.dados?.geracao_id;
            if (typeof geracaoId === 'number') setUltimoGeracaoId(geracaoId);
            if (e.codigo === 'sem_versao_vigente') {
                // A ficha foi carregada com uma versão vigente, mas deixou de
                // ter uma até este envio (outro ato foi cancelado, ou a versão
                // mudou, no meio do caminho) — o estado local ficou
                // desatualizado. Corrige aqui: `InstrucaoIaForm` decide o
                // bloqueio a partir de `ficha.versao_vigente`, então isto faz
                // o aviso "sem versão vigente" aparecer de verdade em vez de a
                // tela continuar oferecendo o formulário como se nada tivesse
                // mudado.
                setFicha((atual) => (atual ? { ...atual, versao_vigente: null } : atual));
            }
            return e;
        }
        toast.error('Erro de conexão com o servidor.');
        return null;
    };

    /** Envia (ou reenvia, se já existe uma geração anterior) a instrução do passo 1. */
    const submeterInstrucao = async () => {
        setEnviando(true);
        setErro(null);
        try {
            const resposta = ultimoGeracaoId
                ? await regenerarGeracaoIa(ultimoGeracaoId, { instrucao: instrucao.trim(), deliberacao })
                : await gerarPropostaIa(sociedadeId, {
                      tipo_documento: tipoDocumento,
                      instrucao: instrucao.trim(),
                      deliberacao,
                  });
            setGeracao(resposta.geracao);
            setUltimoGeracaoId(resposta.geracao.id);
            setInstrucao(resposta.geracao.instrucao);
            setDeliberacao(resposta.geracao.deliberacao ?? {});
            setFase('revisao');
            toast.success(resposta.message);
        } catch (e) {
            registrarFalha(e);
        } finally {
            setEnviando(false);
        }
    };

    /**
     * O botão "Regenerar" da revisão: uma chamada nova com a MESMA instrução
     * já aprovada no passo 1. Em caso de falha, a proposta atual em tela NÃO
     * é substituída (critério 6) — só um toast avisa e a próxima tentativa
     * encadeia a partir da linha que já ficou gravada.
     */
    const regenerarComAMesmaInstrucao = async () => {
        if (!geracao) return;
        setRegenerando(true);
        try {
            const resposta = await regenerarGeracaoIa(geracao.id, {
                instrucao: geracao.instrucao,
                deliberacao: geracao.deliberacao ?? undefined,
            });
            setGeracao(resposta.geracao);
            setUltimoGeracaoId(resposta.geracao.id);
            setInstrucao(resposta.geracao.instrucao);
            setDeliberacao(resposta.geracao.deliberacao ?? {});
            toast.success('Nova versão gerada — a anterior continua disponível para auditoria.');
        } catch (e) {
            const erroApi = registrarFalha(e);
            if (erroApi) toast.error(mensagemDeErro(erroApi, 'Não foi possível regenerar.'));
        } finally {
            setRegenerando(false);
        }
    };

    const editarInstrucoes = () => {
        setErro(null);
        setFase('instrucao');
    };

    const aprovar = async () => {
        if (!geracao) return;
        setAprovando(true);
        try {
            const resposta = await aprovarGeracaoIa(geracao.id, atoId ?? undefined);
            toast.success(resposta.message);
            navigate(`/societario/atos/${resposta.ato_id}`);
        } catch (e) {
            const erroApi = registrarFalha(e);
            if (erroApi) toast.error(mensagemDeErro(erroApi, 'Não foi possível aprovar a geração.'));
        } finally {
            setAprovando(false);
        }
    };

    // O spinner cobre as três cargas (ficha, habilidades e catálogo) juntas:
    // liberar a tela antes do catálogo chegar mostraria o seletor de tipo de
    // documento vazio por um instante, parecendo quebrado — o mesmo motivo
    // que já cobria habilidades antes de `podeGerar` resolver.
    if ((carregando && !ficha) || carregandoHabilidades || catalogoCarregando) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 className="size-8 animate-spin text-primary" />
            </div>
        );
    }

    if (!ficha) return null;

    if (!podeGerar) {
        return (
            <div className="space-y-6">
                <PageHeader
                    level="section"
                    title="Nova Alteração com IA"
                    onBack={() => navigate(`/societario/sociedades/${sociedadeId}`)}
                />
                <Alert variant="destructive">
                    <ShieldAlert className="size-4" />
                    <AlertTitle>Sem permissão para esta ação</AlertTitle>
                    <AlertDescription>
                        Gerar documentos com IA exige a habilidade "societario.gerar_documentos". Fale com quem
                        administra o grupo de acesso da empresa.
                    </AlertDescription>
                </Alert>
            </div>
        );
    }

    const { sociedade } = ficha;
    const nomeSociedade = sociedade.parte ? nomeDaParte(sociedade.parte) : `Sociedade #${sociedade.id}`;

    return (
        <div className="space-y-6">
            <PageHeader
                level="section"
                eyebrow={mascararDocumento(sociedade.parte?.documento)}
                title="Nova Alteração com IA"
                description={
                    ato
                        ? `${nomeSociedade} · aplicada ao ato ${ato.numero} (rascunho)`
                        : `${nomeSociedade} · cria um novo ato em rascunho`
                }
                onBack={() => navigate(ato ? `/societario/atos/${ato.id}` : `/societario/sociedades/${sociedadeId}`)}
                actions={
                    <Badge variant="outline" className="border-transparent bg-muted text-[10px] font-bold uppercase text-muted-foreground">
                        {fase === 'instrucao' ? '1. Instrução' : '2. Revisão'}
                    </Badge>
                }
            />

            {fase === 'instrucao' && (
                <InstrucaoIaForm
                    catalogo={catalogo}
                    tipoDocumento={tipoDocumento}
                    onTipoDocumentoChange={setTipoDocumento}
                    instrucao={instrucao}
                    onInstrucaoChange={setInstrucao}
                    deliberacao={deliberacao}
                    onDeliberacaoChange={onDeliberacaoChange}
                    versaoVigente={ficha.versao_vigente}
                    enviando={enviando}
                    erro={erro}
                    modoEdicao={ultimoGeracaoId !== null}
                    onSubmit={submeterInstrucao}
                    onIrParaAtos={() => navigate(`/societario/sociedades/${sociedadeId}`)}
                />
            )}

            {fase === 'revisao' && geracao && (
                <div className="space-y-4">
                    <Card className="border-border bg-muted/30 shadow-none">
                        <CardContent className="flex flex-wrap items-center justify-between gap-3 p-4 text-xs text-muted-foreground">
                            <span>
                                Base: <strong className="text-foreground">{ROTULO_DA_BASE_DOCUMENTAL[geracao.base_documental]}</strong>
                                {' · '}gerado {formatarDataHora(geracao.criado_em)}
                                {geracao.modelo ? ` · modelo ${geracao.modelo}` : ''}
                            </span>
                            {geracao.regenerada_de_id && (
                                <span className="flex items-center gap-1.5 text-info">
                                    <RefreshCw className="size-3.5" />
                                    Regenerada a partir da proposta #{geracao.regenerada_de_id} — nada foi apagado, ela
                                    continua disponível para auditoria.
                                </span>
                            )}
                        </CardContent>
                    </Card>

                    <RevisaoComparativa
                        alteracoes={geracao.alteracoes ?? []}
                        pendencias={geracao.pendencias ?? []}
                        sociedade={sociedade}
                        participacoesVigentes={ficha.socios}
                        administracoesVigentes={ficha.administradores}
                    />

                    <MinutaPreview
                        minutaHtml={geracao.minuta_html}
                        alteracoes={geracao.alteracoes ?? []}
                        participacoesVigentes={ficha.socios}
                        administracoesVigentes={ficha.administradores}
                    />

                    <div className="flex flex-wrap items-center justify-between gap-3 border-t border-border pt-4">
                        <div className="flex flex-wrap gap-2">
                            <Button
                                variant="outline"
                                onClick={() => navigate(ato ? `/societario/atos/${ato.id}` : `/societario/sociedades/${sociedadeId}`)}
                                disabled={aprovando}
                            >
                                <ArrowLeft className="mr-2 size-4" /> Voltar
                            </Button>
                            <Button variant="outline" onClick={editarInstrucoes} disabled={aprovando || regenerando}>
                                <Pencil className="mr-2 size-4" /> Editar instruções
                            </Button>
                            <Button
                                variant="outline"
                                onClick={regenerarComAMesmaInstrucao}
                                disabled={aprovando || regenerando}
                            >
                                {regenerando ? (
                                    <Loader2 className="mr-2 size-4 animate-spin" />
                                ) : (
                                    <RefreshCw className="mr-2 size-4" />
                                )}
                                Regenerar
                            </Button>
                        </div>
                        {/* O botão com consequência real: cria/usa o ato, grava as
                            alterações com origem IA e vincula a minuta em Word. Não
                            pode competir em peso visual com "Regenerar". */}
                        <Button onClick={aprovar} disabled={aprovando || regenerando} size="lg">
                            {aprovando ? (
                                <Loader2 className="mr-2 size-4 animate-spin" />
                            ) : (
                                <ShieldCheck className="mr-2 size-4" />
                            )}
                            Aprovar e gerar Word
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
};

export default NovaAlteracaoIaPage;
