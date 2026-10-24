import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Building2, CalendarClock, FileDown, FileStack, Loader2, Plus, ShieldAlert, ShieldCheck, Users } from 'lucide-react';
import { toast } from 'sonner';
import * as XLSX from 'xlsx';

import { PageHeader } from '../../../components/shell/PageHeader';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card';
import { MetricCard } from '../../../components/ui/metric-card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table';
import { Timeline, type TimelineItem } from '../../../components/ui/timeline';
import { cn } from '../../../lib/utils';
import SociedadeForm from '../../components/Societario/SociedadeForm';
import { useHabilidade } from '../../hooks/useHabilidade';
import {
    COR_DA_CRITICIDADE,
    CRITICIDADES,
    ErroApi,
    empresaAtivaId,
    STATUS_DO_ATO,
    TIPOS_DE_ATO,
    TIPOS_DE_OBRIGACAO,
    TIPO_SOCIETARIO_CURTO,
    formatarData,
    formatarMoeda,
    getVisaoGeral,
    mascararDocumento,
    prazoRelativo,
    type VisaoGeral,
} from '../../services/societarioApi';

/**
 * Visão Geral do módulo Societário (§4.1 da spec).
 *
 * Os dois cards de obrigação e o bloco "Próximas obrigações" leem campos
 * **opcionais** da resposta: quem os produz é outra tarefa da fatia B, e a
 * tela precisa continuar de pé enquanto o backend ainda não os manda. Ausentes,
 * os cards mostram "—" (e não zero, que seria uma afirmação falsa: "não há
 * pendências" é diferente de "ainda não sei") e o bloco simplesmente não
 * renderiza.
 */
export const VisaoGeralPage: React.FC = () => {
    const navigate = useNavigate();
    const { temHabilidade } = useHabilidade(empresaAtivaId());
    const podeCadastrar = temHabilidade('societario.cadastrar');

    const [dados, setDados] = useState<VisaoGeral | null>(null);
    const [carregando, setCarregando] = useState(true);
    const [formAberto, setFormAberto] = useState(false);

    const carregar = useCallback(async () => {
        setCarregando(true);
        try {
            setDados(await getVisaoGeral());
        } catch (erro) {
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao carregar a visão geral.');
        } finally {
            setCarregando(false);
        }
    }, []);

    useEffect(() => { carregar(); }, [carregar]);

    const linhasDoTempo: TimelineItem[] = useMemo(
        () =>
            (dados?.ultimos_atos ?? []).map((ato) => ({
                titulo: `${ato.numero} · ${TIPOS_DE_ATO[ato.tipo_ato] || ato.tipo_ato}`,
                subtitulo: ato.sociedade_nome || undefined,
                descricao: ato.titulo,
                data: `${formatarData(ato.data)} · ${STATUS_DO_ATO[ato.status] || ato.status}`,
                status: ato.status === 'concluido' ? 'ok' : ato.status === 'cancelado' ? 'pendente' : 'atual',
            })),
        [dados]
    );

    // Export client-side no padrão de ArquivosPage: o que está na tela vira
    // planilha, sem rota de exportação no backend.
    const exportar = () => {
        if (!dados || dados.sociedades.length === 0) {
            toast.error('Nenhuma sociedade para exportar.');
            return;
        }
        const linhas = dados.sociedades.map((s) => ({
            'Razão social': s.razao_social || '',
            'Nome fantasia': s.nome_fantasia || '',
            CNPJ: mascararDocumento(s.documento),
            Tipo: TIPO_SOCIETARIO_CURTO[s.tipo_societario] || s.tipo_societario,
            'Capital social': s.capital_social ? Number(s.capital_social) : '',
            Sócios: s.qtd_socios,
            Administradores: s.qtd_administradores,
            'Último ato': s.ultimo_ato ? `${s.ultimo_ato.numero} — ${s.ultimo_ato.titulo}` : 'Sem atos',
            Status: s.status === 'ativa' ? 'Ativa' : 'Inativa',
        }));
        const planilha = XLSX.utils.json_to_sheet(linhas);
        const pasta = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(pasta, planilha, 'Societario');
        XLSX.writeFile(pasta, 'Visao_Geral_Societario.xlsx');
        toast.success('Planilha exportada.');
    };

    if (carregando) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 className="size-8 animate-spin text-primary" />
            </div>
        );
    }

    const indicadores = dados?.indicadores;

    return (
        <div className="space-y-6">
            <PageHeader
                title="Societário"
                description="A posição vigente de cada sociedade, sempre a partir do último ato registrado e validado."
                actions={
                    <>
                        <Button variant="outline" size="sm" onClick={exportar}>
                            <FileDown className="mr-2 size-4" /> Exportar
                        </Button>
                        {podeCadastrar && (
                            <Button size="sm" onClick={() => setFormAberto(true)}>
                                <Plus className="mr-2 size-4" /> Nova Sociedade
                            </Button>
                        )}
                    </>
                }
            />

            <section className="grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-6">
                <button onClick={() => navigate('/societario/sociedades')} className="text-left">
                    <MetricCard icon={Building2} label="Sociedades" value={indicadores?.sociedades ?? 0} detail="Ativas na empresa" clickable />
                </button>
                <MetricCard icon={Users} label="Sócios" value={indicadores?.socios ?? 0} detail="Pessoas distintas com participação vigente" tone="border-primary/30 bg-primary/5 text-primary" />
                <MetricCard icon={ShieldCheck} label="Administradores" value={indicadores?.administradores ?? 0} detail="Pessoas distintas em exercício" tone="border-primary/30 bg-primary/5 text-primary" />
                <MetricCard icon={FileStack} label="Atos em andamento" value={indicadores?.atos_em_andamento ?? 0} detail="Fora de concluído e cancelado" tone="border-border" />

                {/* Os dois cards de obrigação. `?? '—'` e não `?? 0`: enquanto o
                    backend não mandar o número, "não sei" não pode virar "zero". */}
                <button onClick={() => navigate('/societario/obrigacoes')} className="text-left">
                    <MetricCard
                        icon={CalendarClock}
                        label="Obrigações"
                        value={indicadores?.obrigacoes_pendentes ?? '—'}
                        detail="Pendentes e em andamento"
                        tone="border-border"
                        clickable
                    />
                </button>
                {/* O número é `vencida ∪ crítica` (o backend conta
                    `abertas() AND data_limite <= hoje + 5`), e o filtro
                    `criticidade` da listagem é de VALOR ÚNICO (`in:` no
                    `ObrigacaoRequest`) — não há como pedir as duas numa URL só.
                    Mandar `?criticidade=vencida` fazia a lista mostrar MENOS do
                    que o card contava, sem dizer isso a ninguém. Então o card
                    abre a lista inteira, que já vem ordenada por `data_limite`
                    asc: as vencidas e as críticas são exatamente as primeiras
                    linhas, com a badge de criticidade dizendo qual é qual. Um
                    `periodo_fim = hoje+5` chegaria mais perto hoje e pioraria com
                    o tempo — traria toda obrigação encerrada de data passada. */}
                <button
                    onClick={() => navigate('/societario/obrigacoes')}
                    className="text-left"
                    title="Abre a lista de obrigações por data limite crescente — as vencidas e as críticas encabeçam a lista. O filtro de criticidade aceita um valor por vez e não cobriria as duas."
                >
                    <MetricCard
                        icon={ShieldAlert}
                        label="Pendências críticas"
                        value={indicadores?.pendencias_criticas ?? '—'}
                        detail="Vencidas ou vencendo em até 5 dias"
                        tone={
                            (indicadores?.pendencias_criticas ?? 0) > 0
                                ? 'border-destructive/30 bg-destructive/5 text-destructive'
                                : 'border-border'
                        }
                        clickable
                    />
                </button>
            </section>

            <div className="grid gap-4 lg:grid-cols-3">
                <Card className="shadow-none lg:col-span-2">
                    <CardHeader className="border-b pb-3">
                        <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">Sociedades</CardTitle>
                    </CardHeader>
                    <CardContent className="p-0">
                        {(dados?.sociedades.length ?? 0) === 0 ? (
                            <div className="py-12 text-center">
                                <Building2 className="mx-auto mb-2 size-8 text-muted-foreground/30" />
                                <p className="text-sm text-muted-foreground">Nenhuma sociedade cadastrada ainda.</p>
                                {podeCadastrar && (
                                    <Button variant="outline" size="sm" className="mt-3" onClick={() => setFormAberto(true)}>
                                        <Plus className="mr-2 size-4" /> Cadastrar a primeira
                                    </Button>
                                )}
                            </div>
                        ) : (
                            <div className="overflow-x-auto">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>Sociedade</TableHead>
                                            <TableHead>Capital</TableHead>
                                            <TableHead className="text-center">Sócios</TableHead>
                                            <TableHead className="text-center">Admins</TableHead>
                                            <TableHead>Último ato</TableHead>
                                            <TableHead>Status</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {dados?.sociedades.map((s) => (
                                            <TableRow
                                                key={s.id}
                                                className="cursor-pointer"
                                                onClick={() => navigate(`/societario/sociedades/${s.id}`)}
                                            >
                                                <TableCell>
                                                    <p className="text-sm font-medium">{s.razao_social || s.nome_fantasia || 'Sem razão social'}</p>
                                                    <p className="text-xs text-muted-foreground">
                                                        {mascararDocumento(s.documento)} · {TIPO_SOCIETARIO_CURTO[s.tipo_societario] || s.tipo_societario}
                                                    </p>
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap text-sm">{formatarMoeda(s.capital_social)}</TableCell>
                                                <TableCell className="text-center text-sm">{s.qtd_socios}</TableCell>
                                                <TableCell className="text-center text-sm">{s.qtd_administradores}</TableCell>
                                                <TableCell className="text-xs text-muted-foreground">
                                                    {s.ultimo_ato ? `${s.ultimo_ato.numero} · ${formatarData(s.ultimo_ato.data)}` : 'Sem atos'}
                                                </TableCell>
                                                <TableCell>
                                                    <Badge
                                                        variant="outline"
                                                        className={cn(
                                                            'border-transparent text-[10px] font-bold uppercase',
                                                            s.status === 'ativa' ? 'bg-success/10 text-success' : 'bg-muted text-muted-foreground'
                                                        )}
                                                    >
                                                        {s.status}
                                                    </Badge>
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </div>
                        )}
                    </CardContent>
                </Card>

                <Card className="shadow-none">
                    <CardHeader className="border-b pb-3">
                        <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">Últimos atos</CardTitle>
                    </CardHeader>
                    <CardContent className="p-5">
                        {/* Atos entram na próxima tarefa: até lá a lista vem
                            vazia do backend e o estado vazio é o esperado. */}
                        <Timeline itens={linhasDoTempo} vazio="Nenhum ato registrado ainda." />
                    </CardContent>
                </Card>
            </div>

            {/* Bloco "Próximas obrigações": as 10 abertas com vencimento mais
                próximo. Só renderiza quando o backend manda a lista — um bloco
                vazio afirmaria que não há nada a fazer. */}
            {(dados?.proximas_obrigacoes?.length ?? 0) > 0 && (
                <Card className="shadow-none">
                    <CardHeader className="flex flex-row items-center justify-between border-b pb-3">
                        <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">Próximas obrigações</CardTitle>
                        <Button variant="ghost" size="sm" onClick={() => navigate('/societario/obrigacoes')}>
                            Ver todas
                        </Button>
                    </CardHeader>
                    <CardContent className="p-0">
                        <div className="overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Vencimento</TableHead>
                                        <TableHead>Sociedade</TableHead>
                                        <TableHead>Obrigação</TableHead>
                                        <TableHead>Responsável</TableHead>
                                        <TableHead>Criticidade</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {dados?.proximas_obrigacoes?.map((o) => (
                                        <TableRow
                                            key={o.id}
                                            className="cursor-pointer"
                                            onClick={() => navigate(`/societario/obrigacoes/${o.id}`)}
                                        >
                                            <TableCell className="whitespace-nowrap text-sm">
                                                <p className="font-medium">{formatarData(o.data_limite)}</p>
                                                <p
                                                    className={cn(
                                                        'text-[11px]',
                                                        o.criticidade === 'vencida' ? 'text-destructive' : 'text-muted-foreground'
                                                    )}
                                                >
                                                    {prazoRelativo(o.data_limite)}
                                                </p>
                                            </TableCell>
                                            <TableCell className="text-sm">
                                                {o.sociedade?.razao_social || (o.sociedade_id ? `#${o.sociedade_id}` : '—')}
                                            </TableCell>
                                            <TableCell className="text-sm">
                                                <p className="font-medium">{o.titulo}</p>
                                                {o.tipo && (
                                                    <p className="text-xs text-muted-foreground">{TIPOS_DE_OBRIGACAO[o.tipo] || o.tipo}</p>
                                                )}
                                            </TableCell>
                                            <TableCell className="text-sm">
                                                {o.responsavel?.nome || <span className="text-muted-foreground">Sem responsável</span>}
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
                    </CardContent>
                </Card>
            )}

            <SociedadeForm
                aberto={formAberto}
                onFechar={() => setFormAberto(false)}
                onSalvo={(sociedade) => navigate(`/societario/sociedades/${sociedade.id}`)}
            />
        </div>
    );
};

export default VisaoGeralPage;
