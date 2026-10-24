import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
    Background,
    BackgroundVariant,
    Controls,
    MarkerType,
    ReactFlow,
    ReactFlowProvider,
    useNodesInitialized,
    useNodesState,
    useReactFlow,
    type Edge,
    type Node,
    type NodeTypes,
    type OnSelectionChangeParams,
    getNodesBounds,
    getViewportForBounds,
} from '@xyflow/react';
import { Graph, layout as calcularDagre } from '@dagrejs/dagre';
import { MousePointerClick, Network } from 'lucide-react';

import '@xyflow/react/dist/style.css';

/** Área do grafo no papel: cabe em A4 e Carta em paisagem com margem de 10mm
 *  e o cabeçalho impresso. Deve bater com `print:w-[257mm] print:h-[160mm]`. */
const MM_EM_PX = 96 / 25.4;
const IMPRESSAO_LARGURA_PX = 257 * MM_EM_PX;
const IMPRESSAO_ALTURA_PX = 160 * MM_EM_PX;

import { useTheme } from '../../../hooks/useTheme';
import {
    formatarPercentual,
    formatarPercentualCurto,
    type NoDoOrganograma,
    type Organograma,
    type VisaoOrganograma,
} from '../../services/societarioApi';
import CardPessoaNode, {
    LARGURA_DO_CARD_PESSOA,
    alturaDoCardPessoa,
    type DadosDoCardPessoa,
} from './CardPessoaNode';
import CardSociedadeNode, {
    LARGURA_DO_CARD_SOCIEDADE,
    alturaDoCardSociedade,
    type DadosDoCardSociedade,
} from './CardSociedadeNode';

/**
 * O mapa de nós custom precisa ser a MESMA referência entre renderizações — o
 * React Flow remonta todos os nós quando ele muda, e um objeto literal no corpo
 * do componente muda a cada tecla digitada no seletor de data.
 */
const TIPOS_DE_NO: NodeTypes = {
    sociedade: CardSociedadeNode,
    pessoa: CardPessoaNode,
};

type NoDoFlow = Node<DadosDoCardSociedade, 'sociedade'> | Node<DadosDoCardPessoa, 'pessoa'>;

/**
 * `prefers-reduced-motion`. O canvas tem três fontes de movimento — o
 * enquadramento animado do `fitView`, o tracejado que corre nas arestas
 * destacadas e a transição do zoom — e as três desligam por aqui.
 */
const useMovimentoReduzido = (): boolean => {
    const [reduzido, setReduzido] = useState(
        () => typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches
    );

    useEffect(() => {
        const consulta = window.matchMedia('(prefers-reduced-motion: reduce)');
        const aoMudar = () => setReduzido(consulta.matches);
        consulta.addEventListener('change', aoMudar);
        return () => consulta.removeEventListener('change', aoMudar);
    }, []);

    return reduzido;
};

export interface OrganogramaCanvasProps {
    organograma: Organograma;
    visao: VisaoOrganograma;
    /** Pendências e próxima obrigação só existem quando a data é hoje. */
    dataEhHoje: boolean;
    /** "Todas as sociedades" ou o nome da raiz filtrada — vira o título do papel impresso. */
    tituloImpressao: string;
    /** A data de referência já formatada (`DD/MM/AAAA`) — mesma que está no filtro da tela. */
    dataReferenciaImpressao: string;
    onAbrirSociedade: (sociedadeId: number) => void;
    onAbrirPessoa: (parteId: number) => void;
    onAbrirObrigacao: (obrigacaoId: number) => void;
}

/** O nome de cada nó, para o painel escrever "A detém 56% de C". */
const nomesDosNos = (nos: NoDoOrganograma[]): Map<string, string> =>
    new Map(nos.map((no) => [no.id, no.nome || no.id]));

/**
 * As posições, pelo dagre, top-down.
 *
 * O dagre devolve o CENTRO de cada caixa e o React Flow quer o canto superior
 * esquerdo — daí a subtração de metade das medidas. As medidas são estimadas
 * (`alturaDoCard*`) porque o layout roda antes de o React montar qualquer nó;
 * um erro de alguns pixels muda o respiro entre as fileiras, nunca quem está
 * acima de quem.
 *
 * Arestas para nós que não estão na lista são descartadas: o backend não manda
 * nenhuma, mas uma seta solta no canvas é o tipo de defeito que só aparece em
 * produção.
 */
const montarNos = (
    organograma: Organograma,
    visao: VisaoOrganograma,
    dataEhHoje: boolean,
    callbacks: {
        onAbrirSociedade: (id: number) => void;
        onAbrirPessoa: (id: number) => void;
        onAbrirObrigacao: (id: number) => void;
    }
): NoDoFlow[] => {
    const grafo = new Graph();
    // Mais respiro entre fileiras (`ranksep`) e entre cards da mesma fileira
    // (`nodesep`) — com os valores antigos (96/40) os cards quase se tocavam
    // e, em grafos com vários ramos, as arestas cruzavam por cima dos nós
    // vizinhos em vez de contornar.
    grafo.setGraph({ rankdir: 'TB', ranksep: 140, nodesep: 64, marginx: 32, marginy: 32 });
    grafo.setDefaultEdgeLabel(() => ({}));

    const medidas = new Map<string, { largura: number; altura: number }>();

    organograma.nos.forEach((no) => {
        const largura = no.tipo === 'sociedade' ? LARGURA_DO_CARD_SOCIEDADE : LARGURA_DO_CARD_PESSOA;
        const altura = no.tipo === 'sociedade' ? alturaDoCardSociedade(no, visao, dataEhHoje) : alturaDoCardPessoa(no);
        medidas.set(no.id, { largura, altura });
        grafo.setNode(no.id, { width: largura, height: altura });
    });

    organograma.arestas.forEach((aresta) => {
        if (medidas.has(aresta.de) && medidas.has(aresta.para)) grafo.setEdge(aresta.de, aresta.para);
    });

    calcularDagre(grafo);

    return organograma.nos.map((no) => {
        const medida = medidas.get(no.id) ?? { largura: LARGURA_DO_CARD_PESSOA, altura: 66 };
        const posicionado = grafo.node(no.id) as { x?: number; y?: number } | undefined;
        const position = {
            x: (posicionado?.x ?? 0) - medida.largura / 2,
            y: (posicionado?.y ?? 0) - medida.altura / 2,
        };

        if (no.tipo === 'sociedade') {
            return {
                id: no.id,
                type: 'sociedade',
                position,
                data: {
                    no,
                    visao,
                    dataEhHoje,
                    onAbrirSociedade: callbacks.onAbrirSociedade,
                    onAbrirObrigacao: callbacks.onAbrirObrigacao,
                },
            } satisfies Node<DadosDoCardSociedade, 'sociedade'>;
        }

        return {
            id: no.id,
            type: 'pessoa',
            position,
            data: {
                no,
                visao,
                onAbrirPessoa: callbacks.onAbrirPessoa,
                onAbrirSociedade: callbacks.onAbrirSociedade,
            },
        } satisfies Node<DadosDoCardPessoa, 'pessoa'>;
    });
};

/**
 * As arestas. O rótulo é o percentual DIRETO — a indireta nunca vira linha,
 * porque ela não é uma participação existente e sim o efeito de um caminho.
 */
const montarArestas = (
    organograma: Organograma,
    selecionado: string | null,
    destacar: boolean,
    movimentoReduzido: boolean
): Edge[] =>
    organograma.arestas.map((aresta) => {
        const tocaOSelecionado = destacar && selecionado !== null && (aresta.de === selecionado || aresta.para === selecionado);
        const cor = tocaOSelecionado ? 'var(--primary)' : 'var(--muted-foreground)';

        return {
            id: `${aresta.de}->${aresta.para}`,
            source: aresta.de,
            target: aresta.para,
            type: 'smoothstep',
            animated: tocaOSelecionado && !movimentoReduzido,
            label: formatarPercentualCurto(aresta.percentual_direto),
            labelShowBg: true,
            // Badge maior e sólido (sem transparência): o percentual antigo
            // (11px, fundo 92% opaco) sumia por cima das linhas quando várias
            // arestas se cruzavam — o cliente reportou exatamente isso.
            labelBgPadding: [7, 4] as [number, number],
            labelBgBorderRadius: 5,
            labelStyle: { fill: 'var(--foreground)', fontSize: 13, fontWeight: 700 },
            labelBgStyle: { fill: 'var(--card)', fillOpacity: 1, stroke: 'var(--border)', strokeWidth: 1 },
            style: { stroke: cor, strokeWidth: tocaOSelecionado ? 2.2 : 1.4 },
            markerEnd: { type: MarkerType.ArrowClosed, width: 14, height: 14, color: cor },
        } satisfies Edge;
    });

const Canvas: React.FC<OrganogramaCanvasProps> = ({
    organograma,
    visao,
    dataEhHoje,
    tituloImpressao,
    dataReferenciaImpressao,
    onAbrirSociedade,
    onAbrirPessoa,
    onAbrirObrigacao,
}) => {
    const movimentoReduzido = useMovimentoReduzido();
    const { isDark } = useTheme();
    const { fitView, getNodes, setViewport } = useReactFlow();
    const areaDoGrafo = useRef<HTMLDivElement>(null);
    const [selecionado, setSelecionado] = useState<string | null>(null);

    const nosCalculados = useMemo(
        () => montarNos(organograma, visao, dataEhHoje, { onAbrirSociedade, onAbrirPessoa, onAbrirObrigacao }),
        [organograma, visao, dataEhHoje, onAbrirSociedade, onAbrirPessoa, onAbrirObrigacao]
    );

    const [nos, setNos, aoMudarNos] = useNodesState<NoDoFlow>(nosCalculados);
    const [geracao, setGeracao] = useState(0);
    const nosMedidos = useNodesInitialized();

    /**
     * Recalcular o layout descarta o arraste do usuário — de propósito: a
     * posição não é persistida em lugar nenhum, e trocar de visão muda a altura
     * dos cards, o que deixaria as posições antigas sobrepostas.
     */
    useEffect(() => {
        setNos(nosCalculados);
        setGeracao((anterior) => anterior + 1);
    }, [nosCalculados, setNos]);

    /**
     * O reenquadramento espera a MEDIÇÃO dos nós, não o `setNos`: enquadrar
     * antes de o React Flow medir as caixas dá um zoom calculado sobre altura
     * zero. `useNodesInitialized` é exatamente esse sinal.
     */
    useEffect(() => {
        if (!nosMedidos) return;
        fitView({ padding: 0.2, duration: movimentoReduzido ? 0 : 300 });
    }, [nosMedidos, geracao, fitView, movimentoReduzido]);

    /**
     * Impressão: o `@media print` (globals.css) já trocou o container para o
     * tamanho da folha quando `beforeprint` dispara — é aí, e não antes, que
     * dá pra reenquadrar o grafo INTEIRO para a página, e não só para o
     * pedaço que cabia na tela. `afterprint` devolve o enquadramento de tela.
     *
     * `matchMedia('print')` entra como reforço: é a forma recomendada pela
     * MDN para o caso (raro, mas existente em navegadores mais antigos) de
     * `beforeprint`/`afterprint` não disparar ao imprimir pelo atalho do
     * navegador em vez do botão da tela.
     */
    useEffect(() => {
        // O enquadramento é calculado para o tamanho FIXO da área impressa
        // (IMPRESSAO_*_PX), e não para o que o React Flow mediu: quando
        // `beforeprint` dispara, o ResizeObserver dele ainda não viu a troca
        // para o layout de papel — `fitView` enquadraria para a tela e o grafo
        // sairia cortado (ou em branco, com a área ainda sem largura).
        const ajustarParaImpressao = () => {
            const nosAtuais = getNodes();
            if (nosAtuais.length === 0) return;
            const viewport = getViewportForBounds(getNodesBounds(nosAtuais), IMPRESSAO_LARGURA_PX, IMPRESSAO_ALTURA_PX, 0.05, 1.5, 0.05);
            setViewport(viewport, { duration: 0 });
            // O snapshot da impressão sai antes do próximo render do React:
            // grava a transformação direto no DOM para ela já estar no papel.
            const camada = areaDoGrafo.current?.querySelector<HTMLElement>('.react-flow__viewport');
            if (camada) camada.style.transform = `translate(${viewport.x}px, ${viewport.y}px) scale(${viewport.zoom})`;
        };
        const restaurarParaTela = () => requestAnimationFrame(() => fitView({ padding: 0.2, duration: 0 }));

        window.addEventListener('beforeprint', ajustarParaImpressao);
        window.addEventListener('afterprint', restaurarParaTela);

        const consultaDeImpressao = window.matchMedia('print');
        const aoMudarMeioDeImpressao = (evento: MediaQueryListEvent) =>
            evento.matches ? ajustarParaImpressao() : restaurarParaTela();
        consultaDeImpressao.addEventListener('change', aoMudarMeioDeImpressao);

        return () => {
            window.removeEventListener('beforeprint', ajustarParaImpressao);
            window.removeEventListener('afterprint', restaurarParaTela);
            consultaDeImpressao.removeEventListener('change', aoMudarMeioDeImpressao);
        };
    }, [fitView, getNodes, setViewport]);

    const arestas = useMemo(
        () => montarArestas(organograma, selecionado, visao === 'participacoes', movimentoReduzido),
        [organograma, selecionado, visao, movimentoReduzido]
    );

    const aoMudarSelecao = useCallback((parametros: OnSelectionChangeParams) => {
        setSelecionado(parametros.nodes[0]?.id ?? null);
    }, []);

    const nomes = useMemo(() => nomesDosNos(organograma.nos), [organograma.nos]);

    const indiretasDoSelecionado = useMemo(() => {
        if (!selecionado) return { detem: [], detidoPor: [] };
        return {
            detem: organograma.indiretas.filter((i) => i.de === selecionado),
            detidoPor: organograma.indiretas.filter((i) => i.para === selecionado),
        };
    }, [organograma.indiretas, selecionado]);

    return (
        // `organograma-para-impressao`: o escopo do CSS de impressão em
        // globals.css. Ele força os tokens de cor (--foreground, --card,
        // --border...) para valores claros dentro desta div — sem isso, uma
        // impressão disparada no modo escuro herdaria o texto quase branco do
        // tema e sumiria contra o fundo branco forçado no papel.
        <div className="organograma-para-impressao flex flex-col gap-4 lg:flex-row print:block">
            {/* Cabeçalho só do papel: quem recebe o organograma impresso (um
                órgão público, por exemplo) precisa saber de qual empresa e de
                qual data se trata sem depender dos filtros da tela, que não
                saem no papel. */}
            <div className="hidden print:mb-2 print:block print:w-full">
                <h1 className="text-base font-semibold text-foreground">{tituloImpressao}</h1>
                <p className="text-xs text-muted-foreground">Estrutura societária em {dataReferenciaImpressao}</p>
            </div>

            <div
                className="h-[68vh] min-h-[420px] flex-1 overflow-hidden rounded-[var(--radius)] border border-border bg-background print:h-[160mm] print:min-h-0 print:w-[257mm] print:flex-none print:rounded-none print:border-0"
                ref={areaDoGrafo}
                role="application"
                aria-label="Organograma societário — use Tab para percorrer os cards"
            >
                <ReactFlow
                    nodes={nos}
                    edges={arestas}
                    onNodesChange={aoMudarNos}
                    onSelectionChange={aoMudarSelecao}
                    nodeTypes={TIPOS_DE_NO}
                    colorMode={isDark ? 'dark' : 'light'}
                    fitView
                    fitViewOptions={{ padding: 0.2, duration: 0 }}
                    minZoom={0.2}
                    maxZoom={1.8}
                    nodesDraggable
                    nodesFocusable
                    edgesFocusable={false}
                    nodesConnectable={false}
                    /* Nada aqui é editável: sem estas duas guardas, Delete e
                       Backspace apagariam nós de um grafo que veio do servidor. */
                    deleteKeyCode={null}
                    multiSelectionKeyCode={null}
                    /* A roda do mouse rola a PÁGINA — o canvas mora dentro de uma
                       tela que rola, e sequestrar a roda para dar zoom é o
                       clássico jeito de prender o usuário. Zoom pelos controles
                       e pelo gesto de pinça. */
                    zoomOnScroll={false}
                    preventScrolling={false}
                    proOptions={{ hideAttribution: false }}
                >
                    <Background variant={BackgroundVariant.Dots} gap={18} size={1} color="var(--border)" className="no-print" />
                    <Controls showInteractive={false} className="no-print" />
                </ReactFlow>
            </div>

            {/* -------------------------------------- painel de participações
                Não vai para o papel: é um complemento interativo (depende de
                um card selecionado) e, escondido, deixa o organograma usar a
                página inteira na impressão. */}
            {visao === 'participacoes' && (
                <aside className="no-print w-full shrink-0 rounded-[var(--radius)] border border-border bg-card p-4 lg:w-80">
                    <h2 className="flex items-center gap-2 text-sm font-semibold">
                        <Network className="size-4 text-primary" /> Participações indiretas
                    </h2>

                    {!selecionado ? (
                        <p className="mt-3 flex items-start gap-2 text-xs text-muted-foreground">
                            <MousePointerClick className="mt-0.5 size-3.5 shrink-0" />
                            Selecione um card para ver por quais caminhos ele participa das outras sociedades.
                        </p>
                    ) : (
                        <div className="mt-3 space-y-4">
                            <p className="text-xs font-medium">{nomes.get(selecionado) || selecionado}</p>

                            <div>
                                <p className="mb-1 text-[10px] font-semibold uppercase text-muted-foreground">Detém</p>
                                {indiretasDoSelecionado.detem.length === 0 ? (
                                    <p className="text-xs text-muted-foreground">Nenhuma participação indireta.</p>
                                ) : (
                                    <ul className="space-y-1">
                                        {indiretasDoSelecionado.detem.map((i) => (
                                            <li key={`${i.de}-${i.para}`} className="text-xs leading-snug">
                                                {nomes.get(i.de) || i.de} detém{' '}
                                                <strong className="font-semibold">{formatarPercentual(i.percentual)}</strong> de{' '}
                                                {nomes.get(i.para) || i.para} <span className="text-muted-foreground">(indireta)</span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>

                            <div>
                                <p className="mb-1 text-[10px] font-semibold uppercase text-muted-foreground">É detido por</p>
                                {indiretasDoSelecionado.detidoPor.length === 0 ? (
                                    <p className="text-xs text-muted-foreground">Ninguém participa dele indiretamente.</p>
                                ) : (
                                    <ul className="space-y-1">
                                        {indiretasDoSelecionado.detidoPor.map((i) => (
                                            <li key={`${i.de}-${i.para}`} className="text-xs leading-snug">
                                                {nomes.get(i.de) || i.de} detém{' '}
                                                <strong className="font-semibold">{formatarPercentual(i.percentual)}</strong> de{' '}
                                                {nomes.get(i.para) || i.para} <span className="text-muted-foreground">(indireta)</span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        </div>
                    )}

                    {/* O backend manda a parcela indireta separada da direta de
                        propósito; dizer isso evita a leitura de que 56% é o total. */}
                    <p className="mt-4 border-t border-border pt-3 text-[11px] leading-snug text-muted-foreground">
                        A indireta é só a parcela que vem por outras sociedades. Onde também existe uma linha direta, a
                        participação total é a soma das duas.
                    </p>
                </aside>
            )}
        </div>
    );
};

/**
 * O organograma societário.
 *
 * O `ReactFlowProvider` existe porque o canvas chama `fitView` do
 * `useReactFlow` — sem ele o hook não acha a instância.
 */
export const OrganogramaCanvas: React.FC<OrganogramaCanvasProps> = (props) => (
    <ReactFlowProvider>
        <Canvas {...props} />
    </ReactFlowProvider>
);

export default OrganogramaCanvas;
