import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import {
    CalendarDays,
    CalendarClock,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    ListChecks,
    Loader2,
    Plus,
    Repeat,
    SlidersHorizontal,
    X,
} from 'lucide-react';
import { toast } from 'sonner';

import { PageHeader } from '../../../components/shell/PageHeader';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent } from '../../../components/ui/card';
import { Input } from '../../../components/ui/input';
import { Label } from '../../../components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../../components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table';
import { cn } from '../../../lib/utils';
import CalendarioMensal from '../../components/Societario/CalendarioMensal';
import ObrigacaoForm from '../../components/Societario/ObrigacaoForm';
import { useHabilidade } from '../../hooks/useHabilidade';
import {
    COR_DA_CRITICIDADE,
    CRITICIDADES,
    STATUS_DA_OBRIGACAO,
    TIPOS_DE_OBRIGACAO,
    calendarioDeObrigacoes,
    empresaAtivaId,
    formatarCompetencia,
    formatarData,
    formatarPrazo,
    listarObrigacoes,
    listarSociedades,
    listarUsuariosDaEmpresa,
    mensagemDeErro,
    mesAtualISO,
    prazoRelativo,
    type CalendarioDeObrigacoes,
    type Criticidade,
    type FiltrosObrigacoes,
    type ObrigacaoResumo,
    type Paginado,
    type SociedadeLinha,
    type StatusObrigacao,
    type TipoObrigacao,
    type UsuarioResumo,
} from '../../services/societarioApi';

/** Sentinela do item "todos/todas" nos `<Select>` — o Radix não aceita `value=""` em `SelectItem`. */
const FILTRO_TODOS = '__todos__';

/**
 * A badge de criticidade. `nenhuma` (concluída/cancelada) e `null` (a guarda da
 * projeção parcial do backend) não viram badge: uma obrigação encerrada não tem
 * urgência, e inventar "normal" para ela seria mentira.
 *
 * `sem_prazo` VIRA badge, e neutra: a obrigação de natureza contínua está
 * aberta e é trabalho a fazer — o que ela não tem é vencimento.
 */
const BadgeCriticidade: React.FC<{ criticidade: Criticidade | null }> = ({ criticidade }) => {
    if (!criticidade || criticidade === 'nenhuma') return <span className="text-xs text-muted-foreground">—</span>;
    return (
        <Badge
            variant="outline"
            className={cn('whitespace-nowrap border-transparent text-[10px] font-bold uppercase', COR_DA_CRITICIDADE[criticidade])}
        >
            {CRITICIDADES[criticidade]}
        </Badge>
    );
};

const corDoStatus = (status: StatusObrigacao): string => {
    if (status === 'concluida') return 'bg-success/10 text-success';
    if (status === 'cancelada') return 'bg-destructive/10 text-destructive';
    if (status === 'em_andamento') return 'bg-primary/10 text-primary';
    return 'bg-muted text-muted-foreground';
};

/** A tabela — a mesma nas duas vistas (na do calendário ela é o "abaixo"). */
const TabelaDeObrigacoes: React.FC<{
    linhas: ObrigacaoResumo[];
    onAbrir: (id: number) => void;
    vazio: string;
}> = ({ linhas, onAbrir, vazio }) => {
    if (linhas.length === 0) {
        return (
            <div className="py-16 text-center">
                <CalendarClock className="mx-auto mb-2 size-8 text-muted-foreground/30" />
                <p className="text-sm text-muted-foreground">{vazio}</p>
            </div>
        );
    }

    return (
        <div className="overflow-x-auto">
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead className="px-3 py-2.5">Vencimento</TableHead>
                        <TableHead className="px-3 py-2.5">Obrigação</TableHead>
                        <TableHead className="px-3 py-2.5">Sociedade</TableHead>
                        <TableHead className="px-3 py-2.5">Responsável</TableHead>
                        <TableHead className="px-3 py-2.5 text-center">Checklist</TableHead>
                        <TableHead className="px-3 py-2.5">Status</TableHead>
                        <TableHead className="px-3 py-2.5">Criticidade</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {linhas.map((o) => (
                        <TableRow key={o.id} className="cursor-pointer" onClick={() => onAbrir(o.id)}>
                            <TableCell className="whitespace-nowrap px-3 py-2.5 text-sm tabular-nums">
                                <p className={cn('font-medium', !o.data_limite && 'text-muted-foreground')}>
                                    {formatarPrazo(o.data_limite)}
                                </p>
                                {/* O prazo relativo só faz sentido enquanto a
                                    obrigação está aberta: "vencida há 40 dias"
                                    numa concluída acusaria um atraso que não houve. */}
                                {(o.status === 'pendente' || o.status === 'em_andamento') && (
                                    <p className={cn('text-[11px]', o.criticidade === 'vencida' ? 'text-destructive' : 'text-muted-foreground')}>
                                        {prazoRelativo(o.data_limite)}
                                    </p>
                                )}
                            </TableCell>
                            <TableCell className="max-w-[320px] px-3 py-2.5 text-sm">
                                <p className="truncate font-medium" title={o.titulo}>{o.titulo}</p>
                                <p className="mt-0.5 flex items-center gap-1.5 text-xs text-muted-foreground">
                                    <span className="truncate">
                                        {TIPOS_DE_OBRIGACAO[o.tipo] || o.tipo}
                                        {o.competencia ? ` · ${formatarCompetencia(o.competencia)}` : ''}
                                    </span>
                                    {/* Origem é metadado, não parte do título — vira um selo
                                        discreto ao invés de mais um pedaço do mesmo texto corrido. */}
                                    {o.origem === 'regra' && (
                                        <span
                                            title="Gerada automaticamente pela regra da sociedade"
                                            className="inline-flex shrink-0 items-center gap-1 rounded-full bg-muted px-1.5 py-0.5 text-[9px] font-semibold uppercase tracking-wide text-muted-foreground"
                                        >
                                            <Repeat className="size-2.5" /> Regra
                                        </span>
                                    )}
                                </p>
                            </TableCell>
                            <TableCell className="max-w-[200px] px-3 py-2.5 text-sm">
                                <span className="block truncate" title={o.sociedade?.razao_social || `#${o.sociedade_id}`}>
                                    {o.sociedade?.razao_social || `#${o.sociedade_id}`}
                                </span>
                            </TableCell>
                            <TableCell className="px-3 py-2.5 text-sm">
                                {o.responsavel?.nome || <span className="text-muted-foreground/70">Sem responsável</span>}
                            </TableCell>
                            <TableCell className="whitespace-nowrap px-3 py-2.5 text-center text-sm tabular-nums">
                                {o.checklist.total === 0 ? (
                                    <span className="text-muted-foreground">—</span>
                                ) : (
                                    <span className={cn(o.checklist.concluidos === o.checklist.total && 'text-success')}>
                                        {o.checklist.concluidos}/{o.checklist.total}
                                    </span>
                                )}
                            </TableCell>
                            <TableCell className="px-3 py-2.5">
                                <Badge variant="outline" className={cn('whitespace-nowrap border-transparent text-[10px] font-bold uppercase', corDoStatus(o.status))}>
                                    {STATUS_DA_OBRIGACAO[o.status] || o.status}
                                </Badge>
                            </TableCell>
                            <TableCell className="px-3 py-2.5">
                                <BadgeCriticidade criticidade={o.criticidade} />
                            </TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </div>
    );
};

/**
 * Obrigações societárias da empresa inteira — lista e calendário.
 *
 * Diferente de `AtosPage`, aqui **existe** rota agregada (`GET obrigacoes`),
 * então a tela não precisa de um seletor de sociedade obrigatório: a sociedade
 * é só mais um filtro.
 *
 * Todo o estado de busca vive na URL (`?vista=`, `?sociedade=`, `?calendario=`,
 * `?dia=`…) — é o que faz o link ser compartilhável e o "voltar" do detalhe
 * cair exatamente no mês e no filtro de onde o usuário saiu.
 *
 * Na vista de calendário a lista de baixo sai do MESMO payload da grade (o
 * backend devolve o resumo completo em `dias`), não de uma segunda chamada:
 * clicar num dia é filtrar o que já está na memória.
 */
export const ObrigacoesPage: React.FC = () => {
    const navigate = useNavigate();
    const [parametros, setParametros] = useSearchParams();
    const { temHabilidade } = useHabilidade(empresaAtivaId());
    const podeEditar = temHabilidade('societario.editar');

    const vista = parametros.get('vista') === 'calendario' ? 'calendario' : 'lista';
    const mes = parametros.get('calendario') || mesAtualISO();
    const dia = parametros.get('dia');
    const sociedadeId = Number(parametros.get('sociedade')) || '';
    const tipo = (parametros.get('tipo') || '') as TipoObrigacao | '';
    const status = (parametros.get('status') || '') as StatusObrigacao | '';
    const criticidade = (parametros.get('criticidade') || '') as Criticidade | '';
    const responsavelId = Number(parametros.get('responsavel')) || '';
    const inicio = parametros.get('inicio') || '';
    const fim = parametros.get('fim') || '';

    const [sociedades, setSociedades] = useState<SociedadeLinha[]>([]);
    const [usuarios, setUsuarios] = useState<UsuarioResumo[]>([]);
    const [pagina, setPagina] = useState<Paginado<ObrigacaoResumo> | null>(null);
    const [calendario, setCalendario] = useState<CalendarioDeObrigacoes | null>(null);
    const [carregando, setCarregando] = useState(true);
    const [numeroPagina, setNumeroPagina] = useState(1);
    const [formAberto, setFormAberto] = useState(false);
    // Painel de filtros avançados (tipo, criticidade, responsável e período):
    // recolhido por padrão, mas já aberto se a URL chegou com algum deles —
    // senão o usuário que voltou de um link filtrado não veria o que está ativo.
    const [filtrosAvancadosAbertos, setFiltrosAvancadosAbertos] = useState(
        () => Boolean(parametros.get('tipo') || parametros.get('criticidade') || parametros.get('responsavel') || parametros.get('inicio') || parametros.get('fim'))
    );

    /**
     * Parâmetros da URL, preservando os outros. `''` e `null` removem a chave.
     *
     * Usa a forma FUNCIONAL de `setSearchParams` de propósito: o calendário
     * chama `definir` duas vezes no mesmo clique (trocar de mês e escolher o
     * dia, quando o dia é do mês vizinho), e partir de uma cópia do
     * `searchParams` desta renderização faria a segunda chamada desfazer a
     * primeira.
     */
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
            setNumeroPagina(1);
        },
        [setParametros]
    );

    const filtros: FiltrosObrigacoes = useMemo(
        () => ({
            sociedade_id: sociedadeId || undefined,
            tipo: tipo || undefined,
            status: status || undefined,
            criticidade: criticidade || undefined,
            responsavel_id: responsavelId || undefined,
            periodo_inicio: inicio || undefined,
            periodo_fim: fim || undefined,
        }),
        [sociedadeId, tipo, status, criticidade, responsavelId, inicio, fim]
    );

    useEffect(() => {
        (async () => {
            try {
                const resposta = await listarSociedades({ per_page: 100 });
                setSociedades(resposta.data);
            } catch (erro) {
                toast.error(mensagemDeErro(erro, 'Erro ao carregar as sociedades.'));
            }
            try {
                setUsuarios(await listarUsuariosDaEmpresa());
            } catch {
                // A lista de usuários exige `usuarios.visualizar`. Sem ela os
                // campos de responsável ficam desabilitados com a explicação —
                // o resto da tela funciona igual.
            }
        })();
    }, []);

    const carregar = useCallback(async () => {
        setCarregando(true);
        try {
            if (vista === 'calendario') {
                setCalendario(await calendarioDeObrigacoes(mes, filtros));
            } else {
                setPagina(await listarObrigacoes({ ...filtros, page: numeroPagina }));
            }
        } catch (erro) {
            toast.error(mensagemDeErro(erro, 'Erro ao carregar as obrigações.'));
        } finally {
            setCarregando(false);
        }
    }, [vista, mes, filtros, numeroPagina]);

    useEffect(() => { carregar(); }, [carregar]);

    /** O que a tabela mostra na vista de calendário: o mês, ou só o dia clicado. */
    const doCalendario = useMemo<ObrigacaoResumo[]>(() => {
        const dias = calendario?.dias ?? {};
        if (dia) return dias[dia] ?? [];
        return Object.keys(dias)
            .sort()
            .flatMap((chave) => dias[chave]);
    }, [calendario, dia]);

    const linhas = vista === 'calendario' ? doCalendario : (pagina?.data ?? []);
    const temFiltro = Boolean(sociedadeId || tipo || status || criticidade || responsavelId || inicio || fim);

    // Os quatro que ficam atrás de "Filtros avançados" — Sociedade e Status
    // são os únicos sempre visíveis, por serem os mais usados no dia a dia.
    const filtrosAvancadosAtivos = [tipo, criticidade, responsavelId, inicio, fim].filter(Boolean).length;

    /** Chips do que está filtrado agora, em todos os campos — pra limpar um de cada vez. */
    const chipsAtivos = useMemo(() => {
        const chips: { chave: string; rotulo: string }[] = [];
        if (sociedadeId) {
            const sociedade = sociedades.find((s) => s.id === sociedadeId);
            chips.push({
                chave: 'sociedade',
                rotulo: sociedade ? sociedade.razao_social || sociedade.nome_fantasia || `Sociedade #${sociedade.id}` : `Sociedade #${sociedadeId}`,
            });
        }
        if (status) chips.push({ chave: 'status', rotulo: STATUS_DA_OBRIGACAO[status] });
        if (tipo) chips.push({ chave: 'tipo', rotulo: TIPOS_DE_OBRIGACAO[tipo] });
        if (criticidade) chips.push({ chave: 'criticidade', rotulo: CRITICIDADES[criticidade] });
        if (responsavelId) {
            const usuario = usuarios.find((u) => u.id === responsavelId);
            chips.push({ chave: 'responsavel', rotulo: usuario ? usuario.nome : `Responsável #${responsavelId}` });
        }
        if (inicio) chips.push({ chave: 'inicio', rotulo: `De ${formatarData(inicio)}` });
        if (fim) chips.push({ chave: 'fim', rotulo: `Até ${formatarData(fim)}` });
        return chips;
    }, [sociedadeId, sociedades, status, tipo, criticidade, responsavelId, usuarios, inicio, fim]);

    return (
        <div className="space-y-6">
            <PageHeader
                title="Obrigações Societárias"
                description="O que a sociedade precisa cumprir e até quando: aprovação de contas, reuniões, mandatos e o que a regra da sociedade gerar."
                actions={
                    podeEditar && sociedades.length > 0 ? (
                        <Button size="sm" onClick={() => setFormAberto(true)}>
                            <Plus className="mr-2 size-4" /> Nova obrigação
                        </Button>
                    ) : undefined
                }
            />

            {/* ------------------------------------------------ alternador */}
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="inline-flex rounded-md border border-border p-0.5">
                    <Button
                        variant={vista === 'lista' ? 'default' : 'ghost'}
                        size="sm"
                        className="h-8"
                        onClick={() => definir({ vista: null, dia: null })}
                    >
                        <ListChecks className="mr-1.5 size-4" /> Lista
                    </Button>
                    <Button
                        variant={vista === 'calendario' ? 'default' : 'ghost'}
                        size="sm"
                        className="h-8"
                        onClick={() => definir({ vista: 'calendario', calendario: mes })}
                    >
                        <CalendarDays className="mr-1.5 size-4" /> Calendário
                    </Button>
                </div>
            </div>

            {/* --------------------------------------------------- filtros */}
            <div className="space-y-3">
                {/* Sempre visíveis: Sociedade e Status são os dois filtros que o
                    dia a dia realmente usa. O resto vive atrás de "Filtros
                    avançados" — o mesmo padrão de Certidões/Meus Documentos. */}
                <div className="flex flex-wrap items-center gap-2">
                    <Select
                        value={sociedadeId ? String(sociedadeId) : FILTRO_TODOS}
                        onValueChange={(valor) => definir({ sociedade: valor === FILTRO_TODOS ? null : valor })}
                    >
                        <SelectTrigger size="sm" className="h-8 w-full sm:w-56">
                            <SelectValue placeholder="Sociedade" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={FILTRO_TODOS}>Todas as sociedades</SelectItem>
                            {sociedades.map((s) => (
                                <SelectItem key={s.id} value={String(s.id)}>
                                    {s.razao_social || s.nome_fantasia || `Sociedade #${s.id}`}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    <div className="flex flex-wrap gap-1.5">
                        <Badge
                            variant="outline"
                            onClick={() => definir({ status: null })}
                            className={cn('cursor-pointer text-[10px] font-semibold uppercase', !status && 'border-transparent bg-primary text-primary-foreground')}
                        >
                            Todos
                        </Badge>
                        {Object.entries(STATUS_DA_OBRIGACAO).map(([valor, rotulo]) => (
                            <Badge
                                key={valor}
                                variant="outline"
                                onClick={() => definir({ status: status === valor ? null : valor })}
                                className={cn('cursor-pointer text-[10px] font-semibold uppercase', status === valor && 'border-transparent bg-primary text-primary-foreground')}
                            >
                                {rotulo}
                            </Badge>
                        ))}
                    </div>

                    <Button
                        variant="outline"
                        size="sm"
                        className={cn('ml-auto h-8 gap-1.5', filtrosAvancadosAtivos > 0 && 'border-primary/30 bg-primary/10 text-primary')}
                        onClick={() => setFiltrosAvancadosAbertos((v) => !v)}
                    >
                        <SlidersHorizontal className="size-3.5" />
                        Filtros avançados{filtrosAvancadosAtivos > 0 ? ` (${filtrosAvancadosAtivos})` : ''}
                        <ChevronDown className={cn('size-3.5 transition-transform', filtrosAvancadosAbertos && 'rotate-180')} />
                    </Button>
                </div>

                {filtrosAvancadosAbertos && (
                    <Card className="shadow-none">
                        <CardContent className="grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-4">
                            <div>
                                <Label className="mb-1.5 block text-[11px] uppercase text-muted-foreground">Tipo</Label>
                                <Select value={tipo || FILTRO_TODOS} onValueChange={(valor) => definir({ tipo: valor === FILTRO_TODOS ? null : valor })}>
                                    <SelectTrigger size="sm" className="h-8 w-full">
                                        <SelectValue placeholder="Todos" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={FILTRO_TODOS}>Todos</SelectItem>
                                        {Object.entries(TIPOS_DE_OBRIGACAO).map(([valor, rotulo]) => (
                                            <SelectItem key={valor} value={valor}>{rotulo}</SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div>
                                <Label className="mb-1.5 block text-[11px] uppercase text-muted-foreground">Criticidade</Label>
                                <Select value={criticidade || FILTRO_TODOS} onValueChange={(valor) => definir({ criticidade: valor === FILTRO_TODOS ? null : valor })}>
                                    <SelectTrigger size="sm" className="h-8 w-full">
                                        <SelectValue placeholder="Todas" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={FILTRO_TODOS}>Todas</SelectItem>
                                        {Object.entries(CRITICIDADES).map(([valor, rotulo]) => (
                                            <SelectItem key={valor} value={valor}>{rotulo}</SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div>
                                <Label className="mb-1.5 block text-[11px] uppercase text-muted-foreground">Responsável</Label>
                                <Select
                                    value={responsavelId ? String(responsavelId) : FILTRO_TODOS}
                                    disabled={usuarios.length === 0}
                                    onValueChange={(valor) => definir({ responsavel: valor === FILTRO_TODOS ? null : valor })}
                                >
                                    <SelectTrigger size="sm" className="h-8 w-full">
                                        <SelectValue placeholder="Todos" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={FILTRO_TODOS}>Todos</SelectItem>
                                        {usuarios.map((u) => (
                                            <SelectItem key={u.id} value={String(u.id)}>{u.nome}</SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="grid grid-cols-2 gap-2">
                                <div>
                                    <Label className="mb-1.5 block text-[11px] uppercase text-muted-foreground">Vence a partir de</Label>
                                    <Input type="date" className="h-8" value={inicio} onChange={(e) => definir({ inicio: e.target.value })} />
                                </div>
                                <div>
                                    <Label className="mb-1.5 block text-[11px] uppercase text-muted-foreground">Vence até</Label>
                                    <Input type="date" className="h-8" value={fim} onChange={(e) => definir({ fim: e.target.value })} />
                                </div>
                            </div>
                        </CardContent>
                    </Card>
                )}

                {chipsAtivos.length > 0 && (
                    <div className="flex flex-wrap items-center gap-1.5">
                        {chipsAtivos.map((chip) => (
                            <Badge key={chip.chave} variant="secondary" className="gap-1 py-1 pr-1 text-xs font-normal">
                                {chip.rotulo}
                                <button
                                    type="button"
                                    onClick={() => definir({ [chip.chave]: null })}
                                    aria-label={`Remover filtro ${chip.rotulo}`}
                                    className="rounded-full p-0.5 text-muted-foreground hover:bg-muted-foreground/20 hover:text-foreground"
                                >
                                    <X className="size-3" />
                                </button>
                            </Badge>
                        ))}
                        <Button
                            variant="link"
                            size="sm"
                            className="h-auto p-0 text-xs"
                            onClick={() =>
                                definir({ sociedade: null, tipo: null, status: null, criticidade: null, responsavel: null, inicio: null, fim: null })
                            }
                        >
                            Limpar filtros
                        </Button>
                    </div>
                )}
            </div>

            {/* ------------------------------------------------- calendário */}
            {vista === 'calendario' && (
                <Card className="shadow-none">
                    <CardContent className="p-4">
                        <CalendarioMensal
                            mes={mes}
                            dias={calendario?.dias ?? {}}
                            diaSelecionado={dia}
                            carregando={carregando}
                            truncado={calendario?.truncado}
                            onMudarMes={(novo) => definir({ calendario: novo, dia: null })}
                            onEscolherDia={(novo) => definir({ dia: novo })}
                        />
                    </CardContent>
                </Card>
            )}

            {/* ------------------------------------------------------ tabela */}
            <Card className="shadow-none">
                <CardContent className="p-0">
                    {carregando && vista === 'lista' ? (
                        <div className="flex h-48 items-center justify-center">
                            <Loader2 className="size-7 animate-spin text-primary" />
                        </div>
                    ) : (
                        <TabelaDeObrigacoes
                            linhas={linhas}
                            onAbrir={(id) => navigate(`/societario/obrigacoes/${id}`)}
                            vazio={
                                vista === 'calendario'
                                    ? dia
                                        ? `Nenhuma obrigação em ${formatarData(dia)}.`
                                        : 'Nenhuma obrigação neste mês.'
                                    : temFiltro
                                        ? 'Nenhuma obrigação com esses filtros.'
                                        : 'Nenhuma obrigação cadastrada — crie uma ou configure as regras da sociedade.'
                            }
                        />
                    )}
                </CardContent>
            </Card>

            {vista === 'calendario' && dia && linhas.length > 0 && (
                <p className="text-xs text-muted-foreground">
                    Mostrando as obrigações de {formatarData(dia)}. Clique no dia de novo para ver o mês inteiro.
                </p>
            )}

            {vista === 'lista' && pagina && pagina.last_page > 1 && (
                <div className="flex items-center justify-between text-sm text-muted-foreground">
                    <span>{pagina.total} obrigação(ões) · página {pagina.current_page} de {pagina.last_page}</span>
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

            <ObrigacaoForm
                aberto={formAberto}
                onFechar={() => setFormAberto(false)}
                sociedades={sociedades}
                sociedadeId={sociedadeId || null}
                usuarios={usuarios}
                onSalvo={(obrigacao) => navigate(`/societario/obrigacoes/${obrigacao.id}`)}
            />
        </div>
    );
};

export default ObrigacoesPage;
