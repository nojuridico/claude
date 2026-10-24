import { useCallback, useEffect, useMemo, useState } from 'react';
import { Coins, Loader2, Package, Plus, RotateCcw, Save, Trash2, Undo2 } from 'lucide-react';
import { useToast } from '../components/ToastProvider';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../components/ui/table';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogDescription } from '../../components/ui/dialog';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface AcaoApi {
    acao: string;
    rotulo: string;
    creditos: number;
    padrao: number;
    personalizado: boolean;
}

interface PacoteApi {
    chave: string;
    nome: string;
    creditos: number;
    preco_centavos: number;
    personalizado: boolean;
}

interface CatalogoApi {
    credito_padrao: number;
    credito_padrao_default: number;
    credito_padrao_personalizado: boolean;
    acoes: AcaoApi[];
    pacotes: PacoteApi[];
}

interface AcaoRow {
    acao: string;
    rotulo: string;
    creditos: number;
    padrao: number;
}

interface PacoteRow {
    chave: string;
    nome: string;
    creditos: number;
    precoMask: string;
    /** Personalizado no servidor (na ultima carga/gravacao) — so pra exibir o badge. */
    personalizadoServidor: boolean;
    /** Marcado localmente pra remocao no proximo Salvar — desfazivel ate la. */
    removida: boolean;
    /** Adicionado nesta sessao, ainda nao salvo. */
    novo: boolean;
}

function maskCurrency(value: string): string {
    const digits = value.replace(/\D/g, '');
    const num = parseInt(digits || '0', 10);
    return (num / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function maskToCentavos(mask: string): number {
    const digits = mask.replace(/\D/g, '');
    return parseInt(digits || '0', 10);
}

function centavosToMask(centavos: number): string {
    return (centavos / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

const CHAVE_REGEX = /^[a-z0-9_]{1,20}$/;

export default function IaCatalogoPage() {
    const toast = useToast();
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [confirmando, setConfirmando] = useState(false);

    const [acoes, setAcoes] = useState<AcaoRow[]>([]);
    const [creditoPadrao, setCreditoPadrao] = useState(1);
    const [creditoPadraoDefault, setCreditoPadraoDefault] = useState(1);
    const [pacotes, setPacotes] = useState<PacoteRow[]>([]);

    const [novaChave, setNovaChave] = useState('');
    const [mostrarNovoPacote, setMostrarNovoPacote] = useState(false);

    const getAuthHeaders = (): Record<string, string> => {
        const token = localStorage.getItem('admin_token');
        return {
            Authorization: `Bearer ${token}`,
            'Content-Type': 'application/json',
        };
    };

    const aplicarEstado = useCallback((data: CatalogoApi) => {
        setAcoes(data.acoes.map((a) => ({ acao: a.acao, rotulo: a.rotulo, creditos: a.creditos, padrao: a.padrao })));
        setCreditoPadrao(data.credito_padrao);
        setCreditoPadraoDefault(data.credito_padrao_default);
        setPacotes(data.pacotes.map((p) => ({
            chave: p.chave,
            nome: p.nome,
            creditos: p.creditos,
            precoMask: centavosToMask(p.preco_centavos),
            personalizadoServidor: p.personalizado,
            removida: false,
            novo: false,
        })));
    }, []);

    const carregar = useCallback(async () => {
        try {
            const res = await fetch(`${API_URL}/admin/ia/catalogo`, { headers: getAuthHeaders() });
            if (!res.ok) {
                toast.error('Erro', 'Não foi possível carregar o catálogo de créditos de IA.');
                return;
            }
            aplicarEstado(await res.json());
        } catch {
            toast.error('Erro', 'Erro de conexão ao carregar o catálogo de créditos de IA.');
        } finally {
            setLoading(false);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [aplicarEstado]);

    useEffect(() => { carregar(); }, [carregar]);

    const atualizarCreditosAcao = (acao: string, valor: number) => {
        setAcoes((prev) => prev.map((a) => (a.acao === acao ? { ...a, creditos: valor } : a)));
    };

    const restaurarAcao = (acao: string) => {
        setAcoes((prev) => prev.map((a) => (a.acao === acao ? { ...a, creditos: a.padrao } : a)));
    };

    const atualizarPacote = (chave: string, patch: Partial<PacoteRow>) => {
        setPacotes((prev) => prev.map((p) => (p.chave === chave ? { ...p, ...patch } : p)));
    };

    const alternarRemocaoPacote = (chave: string) => {
        setPacotes((prev) => prev.map((p) => (p.chave === chave ? { ...p, removida: !p.removida } : p)));
    };

    const removerPacoteNovo = (chave: string) => {
        setPacotes((prev) => prev.filter((p) => p.chave !== chave));
    };

    const adicionarPacote = () => {
        const chave = novaChave.trim().toLowerCase();
        if (!CHAVE_REGEX.test(chave)) {
            toast.error('Chave inválida', 'Use só letras minúsculas, números e "_", até 20 caracteres.');
            return;
        }
        if (pacotes.some((p) => p.chave === chave)) {
            toast.error('Chave em uso', `Já existe um pacote com a chave "${chave}".`);
            return;
        }
        setPacotes((prev) => [...prev, {
            chave, nome: '', creditos: 0, precoMask: '0,00',
            personalizadoServidor: true, removida: false, novo: true,
        }]);
        setNovaChave('');
        setMostrarNovoPacote(false);
    };

    const erroValidacao = useMemo(() => {
        if (creditoPadrao < 1 || creditoPadrao > 100) return 'Crédito padrão precisa estar entre 1 e 100.';
        for (const a of acoes) {
            if (a.creditos < 0 || a.creditos > 100) return `"${a.rotulo}": créditos precisam estar entre 0 e 100.`;
        }
        const ativos = pacotes.filter((p) => !p.removida);
        if (ativos.length === 0) return 'É preciso manter pelo menos um pacote no catálogo.';
        for (const p of ativos) {
            if (!CHAVE_REGEX.test(p.chave)) return `Chave de pacote inválida: "${p.chave}".`;
            if (!p.nome.trim()) return `Pacote "${p.chave}": informe um nome.`;
            if (p.creditos < 1 || p.creditos > 10000) return `Pacote "${p.chave}": créditos precisam estar entre 1 e 10000.`;
            const centavos = maskToCentavos(p.precoMask);
            if (centavos < 100) return `Pacote "${p.chave}": preço mínimo é R$ 1,00.`;
            if (centavos > 10000000) return `Pacote "${p.chave}": preço acima do limite permitido.`;
        }
        return null;
    }, [acoes, creditoPadrao, pacotes]);

    const salvar = async () => {
        setConfirmando(false);
        setSaving(true);
        try {
            const payload = {
                creditos_por_acao: Object.fromEntries(acoes.map((a) => [a.acao, a.creditos])),
                credito_padrao: creditoPadrao,
                pacotes: Object.fromEntries(
                    pacotes.filter((p) => !p.removida).map((p) => [p.chave, {
                        nome: p.nome.trim(),
                        creditos: p.creditos,
                        preco_centavos: maskToCentavos(p.precoMask),
                    }])
                ),
            };

            const res = await fetch(`${API_URL}/admin/ia/catalogo`, {
                method: 'PUT',
                headers: getAuthHeaders(),
                body: JSON.stringify(payload),
            });

            if (!res.ok) {
                const body = await res.json().catch(() => null);
                toast.error('Não foi possível salvar', body?.message || 'Confira os valores e tente novamente.');
                return;
            }

            aplicarEstado(await res.json());
            toast.success('Catálogo atualizado', 'Os novos preços já valem para todas as empresas.');
        } catch {
            toast.error('Erro', 'Erro de conexão ao salvar o catálogo.');
        } finally {
            setSaving(false);
        }
    };

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    return (
        <div className="space-y-6">
            <PageHeader
                title="Créditos de IA"
                description="Preço por ação e pacotes avulsos de créditos de IA — editável sem deploy. A cota mensal por plano continua em Planos."
                actions={
                    <Button size="sm" onClick={() => setConfirmando(true)} disabled={saving || !!erroValidacao}>
                        {saving ? <Loader2 className="mr-2 size-3.5 animate-spin" /> : <Save className="mr-2 size-3.5" />}
                        Salvar
                    </Button>
                }
            />

            {erroValidacao && (
                <div className="rounded-md border border-destructive/30 bg-destructive/10 px-4 py-2 text-sm text-destructive">
                    {erroValidacao}
                </div>
            )}

            <Card className="shadow-none">
                <CardHeader>
                    <CardTitle className="flex items-center gap-2 text-base">
                        <Coins className="size-4 text-muted-foreground" /> Preço por ação
                    </CardTitle>
                </CardHeader>
                <CardContent className="space-y-4">
                    <div className="flex flex-wrap items-end gap-3 rounded-md border border-border bg-muted/30 px-4 py-3">
                        <div>
                            <Label htmlFor="credito-padrao" className="text-xs text-muted-foreground">
                                Crédito padrão (ação nova sem preço definido)
                            </Label>
                            <Input
                                id="credito-padrao"
                                type="number"
                                min={1}
                                max={100}
                                className="mt-1 w-28"
                                value={creditoPadrao}
                                onChange={(e) => setCreditoPadrao(parseInt(e.target.value || '0', 10))}
                            />
                        </div>
                        {creditoPadrao !== creditoPadraoDefault && (
                            <Button variant="ghost" size="sm" onClick={() => setCreditoPadrao(creditoPadraoDefault)}>
                                <RotateCcw className="mr-1.5 size-3.5" /> Restaurar padrão ({creditoPadraoDefault})
                            </Button>
                        )}
                    </div>

                    <div className="overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Ação</TableHead>
                                    <TableHead className="w-32 text-right">Créditos</TableHead>
                                    <TableHead className="w-44" />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {acoes.map((a) => {
                                    const alterado = a.creditos !== a.padrao;
                                    return (
                                        <TableRow key={a.acao}>
                                            <TableCell className="font-medium">
                                                {a.rotulo}
                                                {alterado && <Badge variant="outline" className="ml-2 border-primary/30 bg-primary/10 text-primary">Alterado</Badge>}
                                            </TableCell>
                                            <TableCell className="text-right">
                                                <Input
                                                    type="number"
                                                    min={0}
                                                    max={100}
                                                    className={cn('ml-auto w-24 text-right', alterado && 'border-primary/50')}
                                                    value={a.creditos}
                                                    onChange={(e) => atualizarCreditosAcao(a.acao, parseInt(e.target.value || '0', 10))}
                                                />
                                            </TableCell>
                                            <TableCell>
                                                {alterado && (
                                                    <Button variant="ghost" size="sm" onClick={() => restaurarAcao(a.acao)}>
                                                        <RotateCcw className="mr-1.5 size-3.5" /> Restaurar padrão ({a.padrao})
                                                    </Button>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </div>
                </CardContent>
            </Card>

            <Card className="shadow-none">
                <CardHeader className="flex flex-row items-center justify-between space-y-0">
                    <CardTitle className="flex items-center gap-2 text-base">
                        <Package className="size-4 text-muted-foreground" /> Pacotes avulsos
                    </CardTitle>
                    <Button variant="outline" size="sm" onClick={() => setMostrarNovoPacote((v) => !v)}>
                        <Plus className="mr-1.5 size-3.5" /> Adicionar pacote
                    </Button>
                </CardHeader>
                <CardContent className="space-y-4">
                    {mostrarNovoPacote && (
                        <div className="flex flex-wrap items-end gap-2 rounded-md border border-dashed border-border px-4 py-3">
                            <div>
                                <Label className="text-xs text-muted-foreground">Chave (ex.: p10)</Label>
                                <Input
                                    className="mt-1 w-32"
                                    value={novaChave}
                                    onChange={(e) => setNovaChave(e.target.value.toLowerCase())}
                                    placeholder="p10"
                                />
                            </div>
                            <Button size="sm" onClick={adicionarPacote}>Adicionar</Button>
                            <Button variant="ghost" size="sm" onClick={() => { setMostrarNovoPacote(false); setNovaChave(''); }}>Cancelar</Button>
                        </div>
                    )}

                    <div className="overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Chave</TableHead>
                                    <TableHead>Nome</TableHead>
                                    <TableHead className="w-28 text-right">Créditos</TableHead>
                                    <TableHead className="w-36 text-right">Preço (R$)</TableHead>
                                    <TableHead className="w-28" />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {pacotes.map((p) => (
                                    <TableRow key={p.chave} className={cn(p.removida && 'opacity-40')}>
                                        <TableCell className="font-mono text-xs">
                                            {p.chave}
                                            {p.novo && <Badge variant="outline" className="ml-2 border-primary/30 bg-primary/10 text-primary">Novo</Badge>}
                                            {!p.novo && p.personalizadoServidor && (
                                                <Badge variant="outline" className="ml-2 border-primary/30 bg-primary/10 text-primary">Alterado</Badge>
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            <Input
                                                value={p.nome}
                                                disabled={p.removida}
                                                onChange={(e) => atualizarPacote(p.chave, { nome: e.target.value })}
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Input
                                                type="number"
                                                min={1}
                                                max={10000}
                                                disabled={p.removida}
                                                className="ml-auto w-24 text-right"
                                                value={p.creditos}
                                                onChange={(e) => atualizarPacote(p.chave, { creditos: parseInt(e.target.value || '0', 10) })}
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Input
                                                disabled={p.removida}
                                                className="ml-auto w-28 text-right"
                                                value={p.precoMask}
                                                onChange={(e) => atualizarPacote(p.chave, { precoMask: maskCurrency(e.target.value) })}
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {p.novo ? (
                                                <Button variant="ghost" size="sm" onClick={() => removerPacoteNovo(p.chave)}>
                                                    <Trash2 className="size-3.5 text-destructive" />
                                                </Button>
                                            ) : p.removida ? (
                                                <Button variant="ghost" size="sm" onClick={() => alternarRemocaoPacote(p.chave)}>
                                                    <Undo2 className="mr-1.5 size-3.5" /> Desfazer
                                                </Button>
                                            ) : (
                                                <Button variant="ghost" size="sm" onClick={() => alternarRemocaoPacote(p.chave)}>
                                                    <Trash2 className="size-3.5 text-destructive" />
                                                </Button>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                    <p className="text-xs text-muted-foreground">
                        Um pacote com compra registrada nos últimos 90 dias não pode ser removido — o Salvar recusa e explica qual.
                    </p>
                </CardContent>
            </Card>

            <Dialog open={confirmando} onOpenChange={setConfirmando}>
                <DialogContent className="ds sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Confirmar alteração do catálogo</DialogTitle>
                        <DialogDescription>
                            Os novos preços valem imediatamente para todas as empresas. Deseja continuar?
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setConfirmando(false)}>Cancelar</Button>
                        <Button onClick={salvar} disabled={saving}>
                            {saving ? <Loader2 className="mr-2 size-3.5 animate-spin" /> : <Save className="mr-2 size-3.5" />}
                            Confirmar e salvar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
