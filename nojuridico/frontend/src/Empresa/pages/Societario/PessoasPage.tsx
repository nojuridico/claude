import React, { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Building2, ChevronLeft, ChevronRight, Loader2, Search, User, Users } from 'lucide-react';
import { toast } from 'sonner';

import { PageHeader } from '../../../components/shell/PageHeader';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent } from '../../../components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table';
import {
    ErroApi,
    PAPEIS_DA_PESSOA,
    ROTULO_DO_PAPEL,
    listarPessoas,
    mascararDocumento,
    nomeDaParte,
    type Paginado,
    type PapelDaPessoa,
    type PessoaLinha,
} from '../../services/societarioApi';

/**
 * Pessoas — a base única do societário, que **é** o cadastro de Partes
 * (decisão 2 da spec). Não há tabela paralela: os papéis são derivados das
 * relações vigentes, e uma Parte sem nenhum vínculo aparece aqui sem chip,
 * porque ela é candidata a sócia ou administradora.
 *
 * `qtd_sociedades` conta só o que vale hoje — quem já foi sócio de cinco
 * empresas e saiu de todas aparece com 0. A coluna diz "vigentes" para o número
 * não ser lido como histórico.
 */
export const PessoasPage: React.FC = () => {
    // Tela só de leitura: nenhuma ação de escrita para esconder por habilidade
    // — `societario.visualizar` já é cobrada pela rota e pelo `ProtectedRoute`.
    const navigate = useNavigate();

    const [pagina, setPagina] = useState<Paginado<PessoaLinha> | null>(null);
    const [carregando, setCarregando] = useState(true);
    const [busca, setBusca] = useState('');
    const [buscaAplicada, setBuscaAplicada] = useState('');
    const [papel, setPapel] = useState<PapelDaPessoa | ''>('');
    const [tipo, setTipo] = useState<'pf' | 'pj' | ''>('');
    // Padrao: so quem tem vinculo societario (Ajustes 09/26, slide 6).
    const [incluirSemVinculo, setIncluirSemVinculo] = useState(false);
    const [numeroPagina, setNumeroPagina] = useState(1);

    useEffect(() => {
        const id = setTimeout(() => { setBuscaAplicada(busca.trim()); setNumeroPagina(1); }, 400);
        return () => clearTimeout(id);
    }, [busca]);

    const carregar = useCallback(async () => {
        setCarregando(true);
        try {
            setPagina(await listarPessoas({
                busca: buscaAplicada || undefined,
                papel: papel || undefined,
                tipo: tipo || undefined,
                vinculo: incluirSemVinculo ? 'todos' : undefined,
                page: numeroPagina,
            }));
        } catch (erro) {
            // `papel_invalido` (422) só acontece se o select sair do contrato.
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao carregar as pessoas.');
        } finally {
            setCarregando(false);
        }
    }, [buscaAplicada, papel, tipo, incluirSemVinculo, numeroPagina]);

    useEffect(() => { carregar(); }, [carregar]);

    const linhas = pagina?.data ?? [];

    return (
        <div className="space-y-6">
            <PageHeader
                title="Pessoas"
                description="Sócios, administradores, conselheiros, representantes e procuradores — os papéis vêm das relações vigentes, não de um cadastro à parte."
            />

            <div className="flex flex-col gap-3 sm:flex-row">
                <div className="flex flex-1 items-center gap-2 rounded-md border border-border bg-card px-3">
                    <Search className="size-4 shrink-0 text-muted-foreground" />
                    <input
                        type="text"
                        value={busca}
                        onChange={(e) => setBusca(e.target.value)}
                        placeholder="Buscar por nome, razão social ou documento…"
                        className="h-10 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                    />
                </div>
                <select
                    className="h-10 rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    value={papel}
                    onChange={(e) => { setPapel(e.target.value as PapelDaPessoa | ''); setNumeroPagina(1); }}
                >
                    <option value="">Todos os papéis</option>
                    {PAPEIS_DA_PESSOA.map((p) => (
                        <option key={p.valor} value={p.valor}>{p.rotulo}</option>
                    ))}
                </select>
                <select
                    className="h-10 rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    value={tipo}
                    onChange={(e) => { setTipo(e.target.value as 'pf' | 'pj' | ''); setNumeroPagina(1); }}
                >
                    <option value="">PF e PJ</option>
                    <option value="pf">Pessoa física</option>
                    <option value="pj">Pessoa jurídica</option>
                </select>
                <label className="inline-flex h-10 cursor-pointer items-center gap-2 text-sm text-muted-foreground">
                    <input
                        type="checkbox"
                        checked={incluirSemVinculo}
                        onChange={(e) => { setIncluirSemVinculo(e.target.checked); setNumeroPagina(1); }}
                        className="size-4 rounded border-input accent-primary"
                    />
                    Incluir pessoas sem vínculo societário
                </label>
            </div>

            <Card className="shadow-none">
                <CardContent className="p-0">
                    {carregando ? (
                        <div className="flex h-48 items-center justify-center">
                            <Loader2 className="size-7 animate-spin text-primary" />
                        </div>
                    ) : linhas.length === 0 ? (
                        <div className="py-16 text-center">
                            <Users className="mx-auto mb-2 size-8 text-muted-foreground/30" />
                            <p className="text-sm text-muted-foreground">
                                {buscaAplicada || papel || tipo ? 'Nenhuma pessoa com esses filtros.' : incluirSemVinculo ? 'Nenhuma pessoa cadastrada em Partes.' : 'Nenhuma pessoa com vínculo societário ainda — sócios e administradores aparecem aqui conforme o quadro das sociedades é cadastrado.'}
                            </p>
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Pessoa</TableHead>
                                        <TableHead>Papéis</TableHead>
                                        <TableHead className="text-center">Sociedades vigentes</TableHead>
                                        <TableHead>Tipo</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {linhas.map((pessoa) => (
                                        <TableRow
                                            key={pessoa.id}
                                            className="cursor-pointer"
                                            onClick={() => navigate(`/societario/pessoas/${pessoa.id}`)}
                                        >
                                            <TableCell>
                                                <div className="flex items-center gap-2">
                                                    {pessoa.tipo === 'pj' ? (
                                                        <Building2 className="size-4 shrink-0 text-muted-foreground" />
                                                    ) : (
                                                        <User className="size-4 shrink-0 text-muted-foreground" />
                                                    )}
                                                    <div className="min-w-0">
                                                        <p className="truncate text-sm font-medium">{nomeDaParte(pessoa)}</p>
                                                        <p className="truncate text-xs text-muted-foreground">
                                                            {mascararDocumento(pessoa.documento)}
                                                        </p>
                                                    </div>
                                                    {/* O atalho da lista de Pessoas para a Ficha da Sociedade:
                                                        uma PJ que é sociedade tem as duas telas. */}
                                                    {pessoa.eh_sociedade && pessoa.sociedade_id && (
                                                        <Badge
                                                            variant="outline"
                                                            className="ml-1 cursor-pointer border-transparent bg-primary/10 text-[10px] font-bold text-primary"
                                                            onClick={(e) => {
                                                                e.stopPropagation();
                                                                navigate(`/societario/sociedades/${pessoa.sociedade_id}`);
                                                            }}
                                                            title="Abrir a ficha da sociedade"
                                                        >
                                                            SOCIEDADE
                                                        </Badge>
                                                    )}
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                {pessoa.papeis.length === 0 ? (
                                                    <span className="text-xs text-muted-foreground">Sem vínculo societário</span>
                                                ) : (
                                                    <div className="flex flex-wrap gap-1">
                                                        {pessoa.papeis.map((p) => (
                                                            <Badge
                                                                key={p}
                                                                variant="outline"
                                                                className="border-transparent bg-muted text-[10px] font-medium text-muted-foreground"
                                                            >
                                                                {ROTULO_DO_PAPEL[p] || p}
                                                            </Badge>
                                                        ))}
                                                    </div>
                                                )}
                                            </TableCell>
                                            <TableCell className="text-center text-sm">{pessoa.qtd_sociedades}</TableCell>
                                            <TableCell className="text-sm uppercase text-muted-foreground">{pessoa.tipo}</TableCell>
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
                    <span>{pagina.total} pessoa(s) · página {pagina.current_page} de {pagina.last_page}</span>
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
        </div>
    );
};

export default PessoasPage;
