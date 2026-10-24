import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { AlertTriangle, History, Network, Printer, RefreshCw } from 'lucide-react';
import { toast } from 'sonner';

import { PageHeader } from '../../../components/shell/PageHeader';
import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert';
import { Button } from '../../../components/ui/button';
import { Card, CardContent } from '../../../components/ui/card';
import { Input } from '../../../components/ui/input';
import { Label } from '../../../components/ui/label';
import { Skeleton } from '../../../components/ui/skeleton';
import { cn } from '../../../lib/utils';
import OrganogramaCanvas from '../../components/Societario/OrganogramaCanvas';
import {
    VISOES_DO_ORGANOGRAMA,
    formatarData,
    getOrganograma,
    hojeISO,
    listarSociedades,
    mensagemDeErro,
    type Organograma,
    type SociedadeLinha,
    type VisaoOrganograma,
} from '../../services/societarioApi';

const campoClasse =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50';

const VISOES_VALIDAS = VISOES_DO_ORGANOGRAMA.map((v) => v.valor);

/** `AAAA-MM-DD` — qualquer outra coisa na URL cai para hoje em vez de virar 422. */
const ehDataISO = (valor: string): boolean => /^\d{4}-\d{2}-\d{2}$/.test(valor);

/**
 * Organograma societário (§10).
 *
 * Três controles mandam no que se vê e os três moram na URL, como no resto do
 * módulo: a **visão** (o que os cards destacam), a **data de referência** (o
 * backend reconstrói a posição societária naquele dia) e a **raiz** (restringe
 * ao subgrafo que uma sociedade controla). Com isso o link que o usuário manda
 * para o contador abre exatamente a mesma tela.
 *
 * O que a tela NÃO faz: nenhum cálculo de participação. Direta e indireta vêm
 * prontas do `OrganogramaService` — repetir a conta aqui criaria uma segunda
 * verdade, e é justamente a conta que a auditoria confere.
 */
export const OrganogramaPage: React.FC = () => {
    const navigate = useNavigate();
    const [parametros, setParametros] = useSearchParams();

    const visaoDaUrl = parametros.get('visao') as VisaoOrganograma | null;
    const visao: VisaoOrganograma = visaoDaUrl && VISOES_VALIDAS.includes(visaoDaUrl) ? visaoDaUrl : 'estrutura';

    const hoje = hojeISO();
    const dataDaUrl = parametros.get('data') || '';
    const data = ehDataISO(dataDaUrl) ? dataDaUrl : hoje;
    const dataEhHoje = data === hoje;

    const raizDaUrl = Number(parametros.get('raiz'));
    const raiz = Number.isFinite(raizDaUrl) && raizDaUrl > 0 ? raizDaUrl : '';

    const [sociedades, setSociedades] = useState<SociedadeLinha[]>([]);
    const [organograma, setOrganograma] = useState<Organograma | null>(null);
    const [carregando, setCarregando] = useState(true);
    const [erro, setErro] = useState<string | null>(null);

    const definir = useCallback(
        (mudancas: Record<string, string | number | null>) => {
            setParametros(
                (atuais) => {
                    const proximos = new URLSearchParams(atuais);
                    Object.entries(mudancas).forEach(([chave, valor]) => {
                        if (valor === null || valor === '') proximos.delete(chave);
                        else proximos.set(chave, String(valor));
                    });
                    return proximos;
                },
                { replace: true }
            );
        },
        [setParametros]
    );

    useEffect(() => {
        (async () => {
            try {
                const resposta = await listarSociedades({ per_page: 100 });
                setSociedades(resposta.data);
            } catch (erroDaLista) {
                // O seletor de raiz é conveniência; o grafo inteiro continua
                // carregando sem ele.
                toast.error(mensagemDeErro(erroDaLista, 'Erro ao carregar as sociedades.'));
            }
        })();
    }, []);

    const carregar = useCallback(async () => {
        setCarregando(true);
        setErro(null);
        try {
            setOrganograma(await getOrganograma({ data, raiz }));
        } catch (erroDaBusca) {
            setOrganograma(null);
            setErro(mensagemDeErro(erroDaBusca, 'Erro ao carregar o organograma.'));
        } finally {
            setCarregando(false);
        }
    }, [data, raiz]);

    useEffect(() => {
        carregar();
    }, [carregar]);

    const abrirSociedade = useCallback((id: number) => navigate(`/societario/sociedades/${id}`), [navigate]);
    const abrirPessoa = useCallback((parteId: number) => navigate(`/societario/pessoas/${parteId}`), [navigate]);
    const abrirObrigacao = useCallback((id: number) => navigate(`/societario/obrigacoes/${id}`), [navigate]);

    const ajudaDaVisao = useMemo(
        () => VISOES_DO_ORGANOGRAMA.find((v) => v.valor === visao)?.ajuda ?? '',
        [visao]
    );

    /** O título que vai no cabeçalho impresso — a mesma raiz do filtro da tela. */
    const tituloImpressao = useMemo(() => {
        if (!raiz) return 'Organograma societário — todas as sociedades';
        const sociedade = sociedades.find((s) => s.id === raiz);
        const nome = sociedade?.razao_social || sociedade?.nome_fantasia || `Sociedade #${raiz}`;
        return `Organograma societário — ${nome}`;
    }, [raiz, sociedades]);

    /**
     * Para onde o estado vazio manda o usuário: a ficha da raiz escolhida, a da
     * única sociedade cadastrada, ou a lista. É lá que se cadastra participação.
     */
    const destinoDoVazio = useMemo(() => {
        if (raiz) return `/societario/sociedades/${raiz}`;
        if (sociedades.length === 1) return `/societario/sociedades/${sociedades[0].id}`;
        return '/societario/sociedades';
    }, [raiz, sociedades]);

    const vazio = !carregando && !erro && organograma !== null && organograma.nos.length === 0;

    return (
        <div className="space-y-6">
            {/* `no-print`: cabeçalho, filtros e botões são chrome da tela — no
                papel entram no lugar deles o título e a data de referência
                que o próprio `OrganogramaCanvas` escreve antes do canvas. */}
            <PageHeader
                className="no-print"
                title="Organograma societário"
                description="Quem participa de quem, com o percentual de cada participação. A data de referência reconstrói a estrutura como ela era naquele dia."
                actions={
                    <>
                        <Button variant="outline" size="sm" onClick={carregar} disabled={carregando}>
                            <RefreshCw className={cn('mr-2 size-4', carregando && 'animate-spin')} /> Atualizar
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => window.print()}
                            disabled={carregando || !organograma || organograma.nos.length === 0}
                        >
                            <Printer className="mr-2 size-4" /> Imprimir
                        </Button>
                    </>
                }
            />

            {/* --------------------------------------------------- controles */}
            <Card className="no-print shadow-none">
                <CardContent className="space-y-3 p-4">
                    <div className="flex flex-wrap items-end gap-3">
                        <div className="min-w-[9rem] flex-1">
                            <Label className="mb-1.5 block text-[11px] uppercase text-muted-foreground" htmlFor="organograma-data">
                                Data de referência
                            </Label>
                            <Input
                                id="organograma-data"
                                type="date"
                                className="h-9"
                                value={data}
                                onChange={(evento) => definir({ data: evento.target.value === hoje ? null : evento.target.value })}
                            />
                        </div>
                        <div className="min-w-[12rem] flex-[2]">
                            <Label className="mb-1.5 block text-[11px] uppercase text-muted-foreground" htmlFor="organograma-raiz">
                                Raiz
                            </Label>
                            <select
                                id="organograma-raiz"
                                className={campoClasse}
                                value={raiz}
                                onChange={(evento) => definir({ raiz: evento.target.value })}
                            >
                                <option value="">Todas as sociedades</option>
                                {sociedades.map((sociedade) => (
                                    <option key={sociedade.id} value={sociedade.id}>
                                        {sociedade.razao_social || sociedade.nome_fantasia || `Sociedade #${sociedade.id}`}
                                    </option>
                                ))}
                            </select>
                        </div>
                        {(!dataEhHoje || raiz) && (
                            <Button variant="ghost" size="sm" className="h-9" onClick={() => definir({ data: null, raiz: null })}>
                                Limpar
                            </Button>
                        )}
                    </div>

                    <div>
                        <Label className="mb-1.5 block text-[11px] uppercase text-muted-foreground">Visão</Label>
                        <div className="inline-flex flex-wrap rounded-md border border-border p-0.5">
                            {VISOES_DO_ORGANOGRAMA.map((opcao) => (
                                <Button
                                    key={opcao.valor}
                                    variant={visao === opcao.valor ? 'default' : 'ghost'}
                                    size="sm"
                                    className="h-8"
                                    onClick={() => definir({ visao: opcao.valor === 'estrutura' ? null : opcao.valor })}
                                >
                                    {opcao.rotulo}
                                </Button>
                            ))}
                        </div>
                        <p className="mt-1.5 text-xs text-muted-foreground">{ajudaDaVisao}</p>
                    </div>
                </CardContent>
            </Card>

            {/* A data passada não é um erro, mas duas colunas do card ficam sem
                resposta: o backend manda `null` em vez de `0` porque o histórico
                de obrigações não é reconstruível. Dizer isso na tela evita a
                leitura de que naquele dia estava tudo em dia. */}
            {!dataEhHoje && (
                <Alert>
                    <History className="size-4" />
                    <AlertTitle>Estrutura em {formatarData(data)}</AlertTitle>
                    <AlertDescription>
                        Pendências e próxima obrigação não se aplicam a datas passadas — só a estrutura societária é
                        reconstruída.
                    </AlertDescription>
                </Alert>
            )}

            {/* ------------------------------------------------------- estados */}
            {erro && (
                <Alert variant="destructive">
                    <AlertTriangle className="size-4" />
                    <AlertTitle>Não foi possível montar o organograma</AlertTitle>
                    <AlertDescription>
                        <p>{erro}</p>
                        <Button variant="outline" size="sm" className="mt-2" onClick={carregar}>
                            Tentar de novo
                        </Button>
                    </AlertDescription>
                </Alert>
            )}

            {carregando && (
                <div className="space-y-3">
                    <Skeleton className="h-[68vh] min-h-[420px] w-full rounded-[var(--radius)]" />
                    <p className="text-xs text-muted-foreground">Montando o organograma…</p>
                </div>
            )}

            {vazio && (
                <Card className="shadow-none">
                    <CardContent className="py-16 text-center">
                        <Network className="mx-auto mb-3 size-8 text-muted-foreground/30" />
                        <p className="text-sm text-muted-foreground">Cadastre participações para ver o organograma.</p>
                        <p className="mx-auto mt-1 max-w-md text-xs text-muted-foreground">
                            {dataEhHoje
                                ? 'O grafo nasce do quadro societário: cada sócio vira um card e cada participação, uma linha.'
                                : `Nenhuma sociedade estava ativa em ${formatarData(data)}.`}
                        </p>
                        <Button variant="outline" size="sm" className="mt-4" onClick={() => navigate(destinoDoVazio)}>
                            Abrir a ficha da sociedade
                        </Button>
                    </CardContent>
                </Card>
            )}

            {/* Cards sem nenhuma linha: as sociedades existem, o quadro
                societário é que está vazio na data. Não é o estado vazio (há o
                que mostrar), mas sem esta frase o usuário lê "o organograma
                quebrou" onde a resposta certa é "cadastre participações". */}
            {!carregando && !erro && organograma !== null && organograma.nos.length > 0 && organograma.arestas.length === 0 && (
                <p className="text-xs text-muted-foreground">
                    Nenhuma participação vigente em {formatarData(data)} — cadastre participações na ficha da sociedade
                    para ver as ligações.
                </p>
            )}

            {!carregando && !erro && organograma !== null && organograma.nos.length > 0 && (
                <OrganogramaCanvas
                    organograma={organograma}
                    visao={visao}
                    dataEhHoje={dataEhHoje}
                    tituloImpressao={tituloImpressao}
                    dataReferenciaImpressao={formatarData(data)}
                    onAbrirSociedade={abrirSociedade}
                    onAbrirPessoa={abrirPessoa}
                    onAbrirObrigacao={abrirObrigacao}
                />
            )}
        </div>
    );
};

export default OrganogramaPage;
