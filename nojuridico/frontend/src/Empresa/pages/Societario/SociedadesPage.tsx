import React, { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Building2, ChevronLeft, ChevronRight, FileDown, Loader2, Plus, Search } from 'lucide-react';
import { toast } from 'sonner';
import * as XLSX from 'xlsx';

import { PageHeader } from '../../../components/shell/PageHeader';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent } from '../../../components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table';
import { cn } from '../../../lib/utils';
import SociedadeForm from '../../components/Societario/SociedadeForm';
import { useHabilidade } from '../../hooks/useHabilidade';
import {
    ErroApi,
    empresaAtivaId,
    TIPO_SOCIETARIO_CURTO,
    formatarData,
    formatarMoeda,
    listarSociedades,
    mascararDocumento,
    type Paginado,
    type SociedadeLinha,
    type StatusSociedade,
} from '../../services/societarioApi';

type FiltroPendencias = 'todas' | 'com' | 'sem';

/**
 * Listagem de sociedades (tabela §5 da spec).
 *
 * A busca do backend cobre razão social, nome fantasia, CNPJ e ainda os nomes
 * de sócios e administradores vigentes (critério 5) — por isso ela é enviada
 * para a API em vez de filtrar em memória.
 */
export const SociedadesPage: React.FC = () => {
    const navigate = useNavigate();
    const { temHabilidade } = useHabilidade(empresaAtivaId());
    const podeCadastrar = temHabilidade('societario.cadastrar');

    const [pagina, setPagina] = useState<Paginado<SociedadeLinha> | null>(null);
    const [carregando, setCarregando] = useState(true);
    const [busca, setBusca] = useState('');
    const [buscaAplicada, setBuscaAplicada] = useState('');
    const [status, setStatus] = useState<StatusSociedade | ''>('');
    // Pendências são obrigações/regras da fatia B: hoje o backend devolve 0 em
    // todas as linhas, então o filtro existe e não esconde nada indevidamente.
    const [pendencias, setPendencias] = useState<FiltroPendencias>('todas');
    const [numeroPagina, setNumeroPagina] = useState(1);
    const [formAberto, setFormAberto] = useState(false);

    // Debounce da busca — a rota consulta LIKE em três tabelas.
    useEffect(() => {
        const id = setTimeout(() => { setBuscaAplicada(busca.trim()); setNumeroPagina(1); }, 400);
        return () => clearTimeout(id);
    }, [busca]);

    const carregar = useCallback(async () => {
        setCarregando(true);
        try {
            setPagina(await listarSociedades({ busca: buscaAplicada || undefined, status: status || undefined, page: numeroPagina }));
        } catch (erro) {
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao carregar as sociedades.');
        } finally {
            setCarregando(false);
        }
    }, [buscaAplicada, status, numeroPagina]);

    useEffect(() => { carregar(); }, [carregar]);

    const linhas = (pagina?.data ?? []).filter((s) => {
        if (pendencias === 'com') return s.pendencias > 0;
        if (pendencias === 'sem') return s.pendencias === 0;
        return true;
    });

    const exportar = () => {
        if (linhas.length === 0) {
            toast.error('Nenhuma sociedade para exportar.');
            return;
        }
        const dados = linhas.map((s) => ({
            'Razão social': s.razao_social || '',
            'Nome fantasia': s.nome_fantasia || '',
            CNPJ: mascararDocumento(s.documento),
            Tipo: TIPO_SOCIETARIO_CURTO[s.tipo_societario] || s.tipo_societario,
            'Capital social': s.capital_social ? Number(s.capital_social) : '',
            Sócios: s.qtd_socios,
            Administradores: s.qtd_administradores,
            'Último ato': s.ultimo_ato ? `${s.ultimo_ato.numero} — ${s.ultimo_ato.titulo}` : 'Sem atos',
            Pendências: s.pendencias,
            Status: s.status === 'ativa' ? 'Ativa' : 'Inativa',
        }));
        const planilha = XLSX.utils.json_to_sheet(dados);
        const pasta = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(pasta, planilha, 'Sociedades');
        XLSX.writeFile(pasta, 'Sociedades.xlsx');
        toast.success('Planilha exportada.');
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Sociedades"
                description="Cadastro das sociedades da empresa — cada linha abre a ficha com quadro societário, administração e atos."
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

            <div className="flex flex-col gap-3 sm:flex-row">
                <div className="flex flex-1 items-center gap-2 rounded-md border border-border bg-card px-3">
                    <Search className="size-4 shrink-0 text-muted-foreground" />
                    <input
                        type="text"
                        value={busca}
                        onChange={(e) => setBusca(e.target.value)}
                        placeholder="Buscar por razão social, CNPJ, sócio ou administrador…"
                        className="h-10 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                    />
                </div>
                <select
                    className="h-10 rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    value={status}
                    onChange={(e) => { setStatus(e.target.value as StatusSociedade | ''); setNumeroPagina(1); }}
                >
                    <option value="">Todos os status</option>
                    <option value="ativa">Ativas</option>
                    <option value="inativa">Inativas</option>
                </select>
                <select
                    className="h-10 rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    value={pendencias}
                    onChange={(e) => setPendencias(e.target.value as FiltroPendencias)}
                    title="Obrigações e regras chegam na próxima entrega — hoje todas as sociedades têm 0 pendências."
                >
                    <option value="todas">Todas as pendências</option>
                    <option value="com">Com pendências</option>
                    <option value="sem">Sem pendências</option>
                </select>
            </div>

            <Card className="shadow-none">
                <CardContent className="p-0">
                    {carregando ? (
                        <div className="flex h-48 items-center justify-center">
                            <Loader2 className="size-7 animate-spin text-primary" />
                        </div>
                    ) : linhas.length === 0 ? (
                        <div className="py-16 text-center">
                            <Building2 className="mx-auto mb-2 size-8 text-muted-foreground/30" />
                            <p className="text-sm text-muted-foreground">
                                {buscaAplicada || status ? 'Nenhuma sociedade com esses filtros.' : 'Nenhuma sociedade cadastrada ainda.'}
                            </p>
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Sociedade</TableHead>
                                        <TableHead>Tipo</TableHead>
                                        <TableHead>Capital social</TableHead>
                                        <TableHead className="text-center">Sócios</TableHead>
                                        <TableHead className="text-center">Admins</TableHead>
                                        <TableHead>Último ato</TableHead>
                                        <TableHead className="text-center">Pendências</TableHead>
                                        <TableHead>Status</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {linhas.map((s) => (
                                        <TableRow key={s.id} className="cursor-pointer" onClick={() => navigate(`/societario/sociedades/${s.id}`)}>
                                            <TableCell>
                                                <p className="text-sm font-medium">{s.razao_social || s.nome_fantasia || 'Sem razão social'}</p>
                                                <p className="text-xs text-muted-foreground">{mascararDocumento(s.documento)}</p>
                                            </TableCell>
                                            <TableCell className="text-sm">{TIPO_SOCIETARIO_CURTO[s.tipo_societario] || s.tipo_societario}</TableCell>
                                            <TableCell className="whitespace-nowrap text-sm">{formatarMoeda(s.capital_social)}</TableCell>
                                            <TableCell className="text-center text-sm">{s.qtd_socios}</TableCell>
                                            <TableCell className="text-center text-sm">{s.qtd_administradores}</TableCell>
                                            <TableCell className="text-xs text-muted-foreground">
                                                {s.ultimo_ato ? (
                                                    <>
                                                        <span className="font-mono">{s.ultimo_ato.numero}</span>
                                                        <span className="ml-1">· {formatarData(s.ultimo_ato.data)}</span>
                                                    </>
                                                ) : 'Sem atos'}
                                            </TableCell>
                                            <TableCell className="text-center text-sm">
                                                {s.pendencias > 0 ? (
                                                    <Badge variant="outline" className="border-transparent bg-warning/10 text-[10px] font-bold text-warning">{s.pendencias}</Badge>
                                                ) : (
                                                    <span className="text-muted-foreground">0</span>
                                                )}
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

            {pagina && pagina.last_page > 1 && (
                <div className="flex items-center justify-between text-sm text-muted-foreground">
                    <span>{pagina.total} sociedade(s) · página {pagina.current_page} de {pagina.last_page}</span>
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

            <SociedadeForm
                aberto={formAberto}
                onFechar={() => setFormAberto(false)}
                onSalvo={(sociedade) => navigate(`/societario/sociedades/${sociedade.id}`)}
            />
        </div>
    );
};

export default SociedadesPage;
