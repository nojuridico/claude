import React, { useCallback, useEffect, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { ChevronLeft, ChevronRight, Eye, FileStack, Loader2, Plus, Trash2 } from 'lucide-react';
import { toast } from 'sonner';

import { PageHeader } from '../../../components/shell/PageHeader';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent } from '../../../components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table';
import { cn } from '../../../lib/utils';
import NovoAtoForm from '../../components/Societario/NovoAtoForm';
import { VisualizarDocumentoDoAto } from '../../components/Societario/VisualizarDocumentoDoAto';
import { useHabilidade } from '../../hooks/useHabilidade';
import {
    ErroApi,
    STATUS_DO_ATO,
    TIPOS_DE_ATO,
    empresaAtivaId,
    formatarData,
    getAto,
    excluirAto,
    listarAtos,
    listarSociedades,
    type Ato,
    type DocumentoDoAto,
    type Paginado,
    type SociedadeLinha,
    type StatusAto,
} from '../../services/societarioApi';

/** A cor do status: concluído fecha, cancelado morre, o resto está em curso. */
const corDoStatus = (status: string): string => {
    if (status === 'concluido') return 'bg-success/10 text-success';
    if (status === 'cancelado') return 'bg-destructive/10 text-destructive';
    if (status === 'registrado') return 'bg-primary/10 text-primary';
    return 'bg-muted text-muted-foreground';
};

/**
 * Lista de atos.
 *
 * **Decisão:** a API não tem rota agregada de atos — `GET
 * sociedades/{s}/atos` é a única listagem, e ela é paginada por sociedade.
 * Agregar no cliente significaria uma chamada por sociedade e uma paginação
 * remontada à mão (com filtros e ordem que deixariam de ser os do servidor).
 * Então a tela é *por sociedade*, com um seletor no topo: a primeira sociedade
 * entra selecionada e a escolha vive na URL (`?sociedade=`), para o link ser
 * compartilhável e o "voltar" do detalhe cair no lugar certo. Uma rota
 * `GET societario/atos` do backend derruba o seletor sem mexer no resto.
 */
export const AtosPage: React.FC = () => {
    const navigate = useNavigate();
    const [parametros, setParametros] = useSearchParams();
    const { temHabilidade } = useHabilidade(empresaAtivaId());
    const podeEditar = temHabilidade('societario.editar');
    const podeExcluir = temHabilidade('societario.excluir');
    const [excluindo, setExcluindo] = useState<{ ato: Ato | null; enviando: boolean }>({ ato: null, enviando: false });

    const [sociedades, setSociedades] = useState<SociedadeLinha[]>([]);
    const [carregandoSociedades, setCarregandoSociedades] = useState(true);
    const [pagina, setPagina] = useState<Paginado<Ato> | null>(null);
    const [carregando, setCarregando] = useState(false);
    const [status, setStatus] = useState<StatusAto | ''>('');
    const [tipo, setTipo] = useState('');
    const [numeroPagina, setNumeroPagina] = useState(1);
    const [formAberto, setFormAberto] = useState(false);
    const [visualizando, setVisualizando] = useState<DocumentoDoAto | null>(null);
    const [carregandoPreviewId, setCarregandoPreviewId] = useState<number | null>(null);

    const sociedadeId = Number(parametros.get('sociedade')) || null;

    const escolherSociedade = (id: number | null) => {
        const proximos = new URLSearchParams(parametros);
        if (id) proximos.set('sociedade', String(id));
        else proximos.delete('sociedade');
        setParametros(proximos, { replace: true });
        setNumeroPagina(1);
    };

    useEffect(() => {
        (async () => {
            try {
                // `per_page` alto: o seletor precisa de todas as sociedades, e
                // uma empresa com mais de 100 sociedades não é o caso da casa.
                const resposta = await listarSociedades({ per_page: 100 });
                setSociedades(resposta.data);
                if (!sociedadeId && resposta.data.length > 0) escolherSociedade(resposta.data[0].id);
            } catch (erro) {
                toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao carregar as sociedades.');
            } finally {
                setCarregandoSociedades(false);
            }
        })();
        // Só na montagem: trocar de sociedade não recarrega o seletor.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const carregar = useCallback(async () => {
        if (!sociedadeId) { setPagina(null); return; }
        setCarregando(true);
        try {
            setPagina(await listarAtos(sociedadeId, { status: status || undefined, tipo_ato: tipo || undefined, page: numeroPagina }));
        } catch (erro) {
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao carregar os atos.');
        } finally {
            setCarregando(false);
        }
    }, [sociedadeId, status, tipo, numeroPagina]);

    useEffect(() => { carregar(); }, [carregar]);

    /**
     * A listagem só traz a CONTAGEM de documentos por papel
     * (`documentos_por_papel`), não o arquivo em si — não há rota agregada
     * para isso. Por isso o clique busca o detalhe do ato (mesma rota que a
     * tela de detalhe usa) só para pegar a via registrada vigente, sem
     * navegar para lá.
     */
    const abrirVisualizacaoRegistrado = async (evento: React.MouseEvent, ato: Ato) => {
        evento.stopPropagation();
        setCarregandoPreviewId(ato.id);
        try {
            const detalhe = await getAto(ato.id);
            const registrados = detalhe.documentos.registrado ?? [];
            const vigente = registrados.find((d) => d.ativo) ?? registrados[0] ?? null;
            if (!vigente) {
                toast.error('Nenhum documento registrado encontrado para este ato.');
                return;
            }
            setVisualizando(vigente);
        } catch (erro) {
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao carregar o documento registrado.');
        } finally {
            setCarregandoPreviewId(null);
        }
    };

    const sociedadeAtual = sociedades.find((s) => s.id === sociedadeId);
    const linhas = pagina?.data ?? [];

    return (
        <div className="space-y-6">
            <PageHeader
                title="Atos Societários"
                description="A unidade de mudança da sociedade: cada ato anda pelo workflow, ganha documentos e, validado, vira a versão vigente."
                actions={
                    podeEditar && sociedadeId ? (
                        <Button size="sm" onClick={() => setFormAberto(true)}>
                            <Plus className="mr-2 size-4" /> Novo ato
                        </Button>
                    ) : undefined
                }
            />

            <div className="flex flex-col gap-3 sm:flex-row">
                <select
                    className="h-10 min-w-0 flex-1 rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    value={sociedadeId ?? ''}
                    disabled={carregandoSociedades}
                    onChange={(e) => escolherSociedade(Number(e.target.value) || null)}
                    title="Os atos são listados por sociedade."
                >
                    <option value="">Escolha a sociedade…</option>
                    {sociedades.map((s) => (
                        <option key={s.id} value={s.id}>
                            {s.razao_social || s.nome_fantasia || `Sociedade #${s.id}`}
                        </option>
                    ))}
                </select>
                <select
                    className="h-10 rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    value={status}
                    onChange={(e) => { setStatus(e.target.value as StatusAto | ''); setNumeroPagina(1); }}
                >
                    <option value="">Todos os status</option>
                    {Object.entries(STATUS_DO_ATO).map(([valor, rotulo]) => (
                        <option key={valor} value={valor}>{rotulo}</option>
                    ))}
                </select>
                <select
                    className="h-10 rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    value={tipo}
                    onChange={(e) => { setTipo(e.target.value); setNumeroPagina(1); }}
                >
                    <option value="">Todos os tipos</option>
                    {Object.entries(TIPOS_DE_ATO).map(([valor, rotulo]) => (
                        <option key={valor} value={valor}>{rotulo}</option>
                    ))}
                </select>
            </div>

            <Card className="shadow-none">
                <CardContent className="p-0">
                    {carregandoSociedades || carregando ? (
                        <div className="flex h-48 items-center justify-center">
                            <Loader2 className="size-7 animate-spin text-primary" />
                        </div>
                    ) : !sociedadeId ? (
                        <div className="py-16 text-center">
                            <FileStack className="mx-auto mb-2 size-8 text-muted-foreground/30" />
                            <p className="text-sm text-muted-foreground">
                                {sociedades.length === 0
                                    ? 'Nenhuma sociedade cadastrada — os atos pertencem a uma sociedade.'
                                    : 'Escolha uma sociedade para ver os atos.'}
                            </p>
                        </div>
                    ) : linhas.length === 0 ? (
                        <div className="py-16 text-center">
                            <FileStack className="mx-auto mb-2 size-8 text-muted-foreground/30" />
                            <p className="text-sm text-muted-foreground">
                                {status || tipo ? 'Nenhum ato com esses filtros.' : 'Esta sociedade ainda não tem atos.'}
                            </p>
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Número</TableHead>
                                        <TableHead>Tipo</TableHead>
                                        <TableHead>Título</TableHead>
                                        <TableHead>Assinatura</TableHead>
                                        <TableHead>Registro</TableHead>
                                        <TableHead className="text-center">Docs</TableHead>
                                        <TableHead>Status</TableHead>
                                        {podeExcluir && <TableHead className="w-10"><span className="sr-only">Ações</span></TableHead>}
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {linhas.map((ato) => {
                                        const totalDocumentos = Object.values(ato.documentos_por_papel ?? {}).reduce((t, n) => t + n, 0);
                                        // Habilita o atalho só quando existe via registrada — nada de botão
                                        // morto (critério 3 do pedido do cliente).
                                        const temRegistrado = (ato.documentos_por_papel?.registrado ?? 0) > 0;
                                        return (
                                            <TableRow key={ato.id} className="cursor-pointer" onClick={() => navigate(`/societario/atos/${ato.id}`)}>
                                                <TableCell className="whitespace-nowrap font-mono text-xs">{ato.numero}</TableCell>
                                                <TableCell className="text-sm">{TIPOS_DE_ATO[ato.tipo_ato] || ato.tipo_ato}</TableCell>
                                                <TableCell className="text-sm">
                                                    <p className="font-medium">{ato.titulo}</p>
                                                    <p className="text-xs text-muted-foreground">{ato.ordem}º ato da sociedade</p>
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap text-sm">{formatarData(ato.data_assinatura)}</TableCell>
                                                <TableCell className="whitespace-nowrap text-sm">
                                                    <div className="flex items-center gap-1.5">
                                                        <span>{formatarData(ato.data_registro)}</span>
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            className="size-6"
                                                            disabled={!temRegistrado || carregandoPreviewId === ato.id}
                                                            title={
                                                                temRegistrado
                                                                    ? 'Visualização rápida do documento registrado'
                                                                    : 'Ainda não há via registrada para este ato'
                                                            }
                                                            onClick={(e) => abrirVisualizacaoRegistrado(e, ato)}
                                                        >
                                                            {carregandoPreviewId === ato.id ? (
                                                                <Loader2 className="size-3.5 animate-spin" />
                                                            ) : (
                                                                <Eye className="size-3.5" />
                                                            )}
                                                        </Button>
                                                    </div>
                                                </TableCell>
                                                <TableCell className="text-center text-sm">{totalDocumentos}</TableCell>
                                                <TableCell>
                                                    <Badge
                                                        variant="outline"
                                                        className={cn('whitespace-nowrap border-transparent text-[10px] font-bold uppercase', corDoStatus(ato.status))}
                                                    >
                                                        {STATUS_DO_ATO[ato.status] || ato.status}
                                                    </Badge>
                                                </TableCell>
                                                {podeExcluir && (
                                                    <TableCell onClick={e => e.stopPropagation()}>
                                                        {ato.status !== 'concluido' && (
                                                            <Button
                                                                variant="ghost"
                                                                size="icon"
                                                                className="size-8 text-muted-foreground hover:bg-destructive/10 hover:text-destructive"
                                                                aria-label={`Excluir ${ato.numero}`}
                                                                title="Excluir ato"
                                                                onClick={() => setExcluindo({ ato, enviando: false })}
                                                            >
                                                                <Trash2 size={15} />
                                                            </Button>
                                                        )}
                                                    </TableCell>
                                                )}
                                            </TableRow>
                                        );
                                    })}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                </CardContent>
            </Card>

            {pagina && pagina.last_page > 1 && (
                <div className="flex items-center justify-between text-sm text-muted-foreground">
                    <span>{pagina.total} ato(s) · página {pagina.current_page} de {pagina.last_page}</span>
                    <div className="flex gap-2">
                        <Button variant="outline" size="sm" disabled={pagina.current_page <= 1} onClick={() => setNumeroPagina((p) => p - 1)}>
                            <ChevronLeft className="size-4" /> Anterior
                        </Button>
                        <Button variant="outline" size="sm" disabled={pagina.current_page >= pagina.last_page} onClick={() => setNumeroPagina((p) => p + 1)}>
                            Próxima <ChevronRight className="size-4" />
                        </Button>
                    </div>
                </div>
            )}

            {sociedadeId && (
                <NovoAtoForm
                    aberto={formAberto}
                    onFechar={() => setFormAberto(false)}
                    sociedadeId={sociedadeId}
                    onCriado={(ato) => navigate(`/societario/atos/${ato.id}`)}
                />
            )}

            {sociedadeAtual && (
                <p className="text-xs text-muted-foreground">
                    Os atos são listados por sociedade — a API não tem listagem agregada nesta fatia.
                </p>
            )}

            <VisualizarDocumentoDoAto documento={visualizando} onFechar={() => setVisualizando(null)} />

            <Dialog open={!!excluindo.ato} onOpenChange={aberto => { if (!aberto) setExcluindo({ ato: null, enviando: false }); }}>
                <DialogContent className="ds">
                    <DialogHeader>
                        <DialogTitle>Excluir ato {excluindo.ato?.numero}?</DialogTitle>
                        <DialogDescription>
                            {excluindo.ato?.titulo ? <>“{excluindo.ato.titulo}” será excluído com seus documentos, eventos e alterações. </> : null}
                            Obrigações ligadas a ele continuam, sem o vínculo. Esta ação não pode ser desfeita.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setExcluindo({ ato: null, enviando: false })}>Cancelar</Button>
                        <Button
                            variant="destructive"
                            disabled={excluindo.enviando}
                            onClick={async () => {
                                if (!excluindo.ato) return;
                                setExcluindo(e => ({ ...e, enviando: true }));
                                try {
                                    await excluirAto(excluindo.ato.id);
                                    toast.success('Ato excluído.');
                                    setExcluindo({ ato: null, enviando: false });
                                    carregar();
                                } catch (erro) {
                                    toast.error(erro instanceof ErroApi ? erro.message : 'Não foi possível excluir o ato.');
                                    setExcluindo(e => ({ ...e, enviando: false }));
                                }
                            }}
                        >
                            {excluindo.enviando ? <Loader2 size={15} className="animate-spin" /> : <Trash2 size={15} />} Excluir
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
};

export default AtosPage;
