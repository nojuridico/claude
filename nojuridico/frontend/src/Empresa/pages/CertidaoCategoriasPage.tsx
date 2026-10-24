import React, { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { ArrowDown, ArrowUp, Loader2, Pencil, Plus, Save, Search, Tag, Trash2, X } from 'lucide-react';
import { Card, CardContent } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Textarea } from '../../components/ui/textarea';
import { Skeleton } from '../../components/ui/skeleton';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogDescription } from '../../components/ui/dialog';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../components/ui/select';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';
import { ESFERAS, ESFERA_LABELS, type Esfera, type TipoCertidao } from '../components/Certidoes/types';

interface CertidaoCategoriasPageProps {
    onNavigate?: (page: string, params?: Record<string, unknown>) => void;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';
const getToken = () => localStorage.getItem('empresa_token');
const empresaAtiva = () => {
    try { return JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}'); } catch { return {}; }
};

/** O backend guarda palavras-chave em GRUPOS (todos os termos do grupo precisam
 * aparecer no nome); na tela cada grupo vira um texto "TERMO A + TERMO B". */
const grupoParaTexto = (g: unknown): string => (Array.isArray(g) ? g.join(' + ') : String(g));
const textoParaGrupo = (t: string): string[] => t.split('+').map(x => x.trim().toUpperCase()).filter(Boolean);

interface FormState {
    nome: string;
    esfera: Esfera;
    exigida: boolean;
    validade_padrao_dias: string;
    aviso_vencimento_dias: string;
    palavras_chave: string[];
    descricao: string;
    ativa: boolean;
}

const FORM_VAZIO: FormState = { nome: '', esfera: 'federal', exigida: true, validade_padrao_dias: '', aviso_vencimento_dias: '', palavras_chave: [], descricao: '', ativa: true };

/**
 * T4 — "Tipos de certidão" (era "Categorias de certidões"): o catálogo que
 * alimenta o painel/matriz/dossiê (C1). Mesma entrada de menu/rota da tela
 * anterior, agora com esfera, exigida, validade padrão, ordem e palavras-chave.
 */
const CertidaoCategoriasPage: React.FC<CertidaoCategoriasPageProps> = ({ onNavigate }) => {
    const [tipos, setTipos] = useState<TipoCertidao[]>([]);
    const [loading, setLoading] = useState(true);
    const [searchTerm, setSearchTerm] = useState('');
    const [reordenando, setReordenando] = useState(false);

    const [showModal, setShowModal] = useState(false);
    const [editando, setEditando] = useState<TipoCertidao | null>(null);
    const [form, setForm] = useState<FormState>(FORM_VAZIO);
    const [novaPalavra, setNovaPalavra] = useState('');
    const [salvando, setSalvando] = useState(false);

    const [deleteModal, setDeleteModal] = useState<{ open: boolean; tipo: TipoCertidao | null }>({ open: false, tipo: null });
    const [deletando, setDeletando] = useState(false);

    const carregarTipos = async () => {
        setLoading(true);
        try {
            const ea = empresaAtiva();
            const resp = await fetch(`${API_URL}/empresa/certidoes/tipos?empresa_id=${ea.id}`, {
                headers: { Authorization: `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            if (resp.ok) {
                const data = await resp.json();
                const lista: TipoCertidao[] = Array.isArray(data) ? data : (data.data || []);
                setTipos([...lista].sort((a, b) => a.ordem - b.ordem));
            } else {
                toast.error('Erro ao carregar os tipos de certidão');
            }
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => { carregarTipos(); }, []);

    const abrirNovo = () => { setEditando(null); setForm(FORM_VAZIO); setNovaPalavra(''); setShowModal(true); };
    const abrirEditar = (tipo: TipoCertidao) => {
        setEditando(tipo);
        setForm({
            nome: tipo.nome,
            esfera: tipo.esfera,
            exigida: tipo.exigida,
            validade_padrao_dias: tipo.validade_padrao_dias != null ? String(tipo.validade_padrao_dias) : '',
            aviso_vencimento_dias: tipo.aviso_vencimento_dias != null ? String(tipo.aviso_vencimento_dias) : '',
            palavras_chave: (tipo.palavras_chave || []).map(grupoParaTexto),
            descricao: tipo.descricao || '',
            ativa: tipo.ativa ?? true,
        });
        setNovaPalavra('');
        setShowModal(true);
    };

    const adicionarPalavra = () => {
        const p = novaPalavra.trim();
        if (!p || form.palavras_chave.includes(p)) { setNovaPalavra(''); return; }
        setForm(f => ({ ...f, palavras_chave: [...f.palavras_chave, p] }));
        setNovaPalavra('');
    };

    const removerPalavra = (p: string) => setForm(f => ({ ...f, palavras_chave: f.palavras_chave.filter(x => x !== p) }));

    const handleSalvar = async () => {
        if (!form.nome.trim()) { toast.error('Nome é obrigatório'); return; }
        setSalvando(true);
        try {
            const ea = empresaAtiva();
            const url = editando ? `${API_URL}/empresa/certidoes/tipos/${editando.id}` : `${API_URL}/empresa/certidoes/tipos`;
            const resp = await fetch(url, {
                method: editando ? 'PUT' : 'POST',
                headers: { Authorization: `Bearer ${getToken()}`, 'Content-Type': 'application/json', 'X-Empresa-Id': String(ea?.id ?? '') },
                body: JSON.stringify({
                    empresa_id: ea.id,
                    nome: form.nome.trim(),
                    esfera: form.esfera,
                    exigida: form.exigida,
                    validade_padrao_dias: form.validade_padrao_dias.trim() ? Number(form.validade_padrao_dias) : null,
                    aviso_vencimento_dias: form.aviso_vencimento_dias.trim() ? Number(form.aviso_vencimento_dias) : null,
                    palavras_chave: form.palavras_chave.map(textoParaGrupo).filter(g => g.length > 0),
                    descricao: form.descricao.trim() || null,
                    ativa: form.ativa,
                    ...(editando ? {} : { ordem: tipos.length }),
                }),
            });
            const data = await resp.json();
            if (resp.ok) {
                toast.success(editando ? 'Tipo atualizado!' : 'Tipo criado!');
                setShowModal(false);
                carregarTipos();
            } else {
                toast.error(data.message || 'Erro ao salvar');
            }
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setSalvando(false);
        }
    };

    const handleExcluir = async () => {
        if (!deleteModal.tipo) return;
        setDeletando(true);
        try {
            const resp = await fetch(`${API_URL}/empresa/certidoes/tipos/${deleteModal.tipo.id}`, {
                method: 'DELETE',
                headers: { Authorization: `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            const data = await resp.json();
            if (resp.ok) {
                toast.success('Tipo excluído!');
                setDeleteModal({ open: false, tipo: null });
                carregarTipos();
            } else {
                toast.error(data.message || 'Erro ao excluir');
            }
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setDeletando(false);
        }
    };

    /** Troca a ordem com o vizinho e salva os dois — arrastar seria mais bonito,
     * mas duas setas cobrem o caso de uso (poucas dezenas de tipos) sem
     * depender de mais uma biblioteca de drag-and-drop. */
    const mover = async (tipo: TipoCertidao, direcao: -1 | 1) => {
        const idx = tipos.findIndex(t => t.id === tipo.id);
        const vizinho = tipos[idx + direcao];
        if (!vizinho) return;
        setReordenando(true);
        const listaAnterior = tipos;
        const novaLista = [...tipos];
        [novaLista[idx], novaLista[idx + direcao]] = [novaLista[idx + direcao], novaLista[idx]];
        setTipos(novaLista);
        try {
            const ea = empresaAtiva();
            await Promise.all([
                fetch(`${API_URL}/empresa/certidoes/tipos/${tipo.id}`, {
                    method: 'PUT',
                    headers: { Authorization: `Bearer ${getToken()}`, 'Content-Type': 'application/json', 'X-Empresa-Id': String(ea?.id ?? '') },
                    body: JSON.stringify({ ordem: vizinho.ordem }),
                }),
                fetch(`${API_URL}/empresa/certidoes/tipos/${vizinho.id}`, {
                    method: 'PUT',
                    headers: { Authorization: `Bearer ${getToken()}`, 'Content-Type': 'application/json', 'X-Empresa-Id': String(ea?.id ?? '') },
                    body: JSON.stringify({ ordem: tipo.ordem }),
                }),
            ]);
        } catch {
            setTipos(listaAnterior);
            toast.error('Não foi possível reordenar. Tente novamente.');
        } finally {
            setReordenando(false);
        }
    };

    const tiposFiltrados = tipos.filter(t => t.nome.toLowerCase().includes(searchTerm.toLowerCase()));

    return (
        <div className="space-y-6">
            <PageHeader
                onBack={() => onNavigate?.('certidoes')}
                title="Tipos de certidão"
                description="Catálogo usado no painel, na matriz e no dossiê de cada empresa"
                actions={<Button onClick={abrirNovo}><Plus className="mr-1 size-4" /> Novo tipo</Button>}
            />

            <div className="flex max-w-md items-center gap-2 rounded-md border border-border bg-card px-3">
                <Search className="size-4 shrink-0 text-muted-foreground" />
                <input
                    type="text"
                    placeholder="Buscar tipos..."
                    value={searchTerm}
                    onChange={(e) => setSearchTerm(e.target.value)}
                    className="h-11 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                />
            </div>

            {loading ? (
                <div className="space-y-3"><Skeleton className="h-20 w-full" /><Skeleton className="h-20 w-full" /><Skeleton className="h-20 w-full" /></div>
            ) : tiposFiltrados.length === 0 ? (
                <Card className="shadow-none">
                    <CardContent className="p-12 text-center">
                        <Tag className="mx-auto mb-4 text-muted-foreground/30" size={48} />
                        <p className="text-muted-foreground">{searchTerm ? 'Nenhum tipo encontrado' : 'Nenhum tipo de certidão cadastrado'}</p>
                    </CardContent>
                </Card>
            ) : (
                <Card className="gap-0 divide-y divide-border overflow-hidden py-0 shadow-none">
                    {tiposFiltrados.map((tipo, idx) => (
                        <div key={tipo.id}>
                            <div className="flex flex-wrap items-center gap-4 px-4 py-3.5">
                                <div className="flex shrink-0 flex-col">
                                    <button type="button" disabled={reordenando || idx === 0} onClick={() => mover(tipo, -1)} className="rounded p-0.5 text-muted-foreground hover:bg-muted hover:text-foreground disabled:opacity-30" aria-label="Mover para cima">
                                        <ArrowUp size={14} />
                                    </button>
                                    <button type="button" disabled={reordenando || idx === tiposFiltrados.length - 1} onClick={() => mover(tipo, 1)} className="rounded p-0.5 text-muted-foreground hover:bg-muted hover:text-foreground disabled:opacity-30" aria-label="Mover para baixo">
                                        <ArrowDown size={14} />
                                    </button>
                                </div>

                                <div className="min-w-[220px] flex-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <h3 className="text-sm font-semibold">{tipo.nome}</h3>
                                        <Badge variant="outline" className="text-[9px] uppercase">{ESFERA_LABELS[tipo.esfera]}</Badge>
                                        {tipo.exigida ? (
                                            <Badge variant="outline" className="border-primary/30 bg-primary/5 text-[9px] text-primary">Exigida</Badge>
                                        ) : (
                                            <Badge variant="outline" className="border-border bg-muted text-[9px] text-muted-foreground">Opcional</Badge>
                                        )}
                                        {tipo.ativa === false && <Badge variant="outline" className="border-border bg-muted text-[9px] text-muted-foreground">Inativa</Badge>}
                                    </div>
                                    {tipo.descricao && <p className="mt-1 text-xs text-muted-foreground">{tipo.descricao}</p>}
                                    {tipo.palavras_chave?.length > 0 && (
                                        <div className="mt-1.5 flex flex-wrap gap-1">
                                            {tipo.palavras_chave.map(grupoParaTexto).map(p => <span key={p} className="rounded bg-muted px-1.5 py-0.5 text-[10px] text-muted-foreground">{p}</span>)}
                                        </div>
                                    )}
                                </div>

                                <div className="shrink-0 text-xs text-muted-foreground">
                                    Validade padrão<br />
                                    <span className="font-medium text-foreground">{tipo.validade_padrao_dias ?? 30} dias</span>
                                </div>
                                <div className="shrink-0 text-xs text-muted-foreground">
                                    Vencendo a partir de<br />
                                    <span className="font-medium text-foreground">
                                        {(tipo.aviso_vencimento_dias ?? 15) === 0 ? 'no dia' : `${tipo.aviso_vencimento_dias ?? 15} dias antes`}
                                    </span>
                                </div>
                                {tipo.certidoes_count !== undefined && (
                                    <span className="shrink-0 text-xs text-muted-foreground">
                                        {tipo.certidoes_count} {tipo.certidoes_count === 1 ? 'certidão' : 'certidões'}
                                    </span>
                                )}

                                <div className="ml-auto flex shrink-0 items-center gap-1">
                                    <Button variant="ghost" size="icon" onClick={() => abrirEditar(tipo)} aria-label="Editar" title="Editar">
                                        <Pencil className="size-4" />
                                    </Button>
                                    <Button variant="ghost" size="icon" className="text-destructive hover:bg-destructive/10 hover:text-destructive" onClick={() => setDeleteModal({ open: true, tipo })} aria-label="Excluir" title="Excluir">
                                        <Trash2 className="size-4" />
                                    </Button>
                                </div>
                            </div>
                        </div>
                    ))}
                </Card>
            )}

            {/* Modal Form */}
            <Dialog open={showModal} onOpenChange={setShowModal}>
                <DialogContent className="ds max-w-lg">
                    <DialogHeader>
                        <DialogTitle>{editando ? 'Editar tipo de certidão' : 'Novo tipo de certidão'}</DialogTitle>
                    </DialogHeader>
                    <div className="space-y-4">
                        <div className="space-y-2">
                            <Label htmlFor="nome-tipo">Nome *</Label>
                            <Input id="nome-tipo" value={form.nome} onChange={(e) => setForm(f => ({ ...f, nome: e.target.value }))} placeholder="Ex: CND Federal (Receita Federal/PGFN)" autoFocus />
                        </div>

                        <div className="grid grid-cols-2 gap-4">
                            <div className="space-y-2">
                                <Label>Esfera</Label>
                                <Select value={form.esfera} onValueChange={(v) => setForm(f => ({ ...f, esfera: v as Esfera }))}>
                                    <SelectTrigger className="w-full"><SelectValue /></SelectTrigger>
                                    <SelectContent>
                                        {ESFERAS.map(e => <SelectItem key={e} value={e}>{ESFERA_LABELS[e]}</SelectItem>)}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="validade-tipo">Validade padrão (dias)</Label>
                                <Input id="validade-tipo" type="number" min={1} value={form.validade_padrao_dias} onChange={(e) => setForm(f => ({ ...f, validade_padrao_dias: e.target.value }))} placeholder="30 (padrão do escritório)" />
                            </div>
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="aviso-tipo">Considerar "vencendo" a partir de quantos dias antes</Label>
                            <Input id="aviso-tipo" type="number" min={0} max={365} value={form.aviso_vencimento_dias} onChange={(e) => setForm(f => ({ ...f, aviso_vencimento_dias: e.target.value }))} placeholder="15 (padrão)" className="w-40" />
                            <p className="text-xs text-muted-foreground">
                                Antes disso a certidão conta como válida. Use um prazo menor para certidões de validade curta, como a do FGTS. Deixe em branco para usar 15 dias.
                            </p>
                        </div>

                        <label className="flex cursor-pointer items-center gap-3 rounded-lg border border-border p-3 transition-colors hover:bg-muted">
                            <input type="checkbox" checked={form.exigida} onChange={(e) => setForm(f => ({ ...f, exigida: e.target.checked }))} className="size-4 rounded border-border text-primary focus:ring-primary" />
                            <div>
                                <span className="text-sm font-semibold">Exigida</span>
                                <p className="text-xs text-muted-foreground">Entra no dossiê como obrigatória — conta na regularidade da empresa.</p>
                            </div>
                        </label>

                        <div className="space-y-2">
                            <Label>Palavras-chave</Label>
                            <p className="text-xs text-muted-foreground">Usadas para classificar certidões pelo nome, sem depender da IA.</p>
                            <div className="flex flex-wrap gap-1.5 rounded-md border border-border p-2">
                                {form.palavras_chave.map(p => (
                                    <Badge key={p} variant="outline" className="gap-1 text-[11px]">
                                        {p}
                                        <button type="button" onClick={() => removerPalavra(p)} aria-label={`Remover ${p}`}><X size={10} /></button>
                                    </Badge>
                                ))}
                                <input
                                    value={novaPalavra}
                                    onChange={(e) => setNovaPalavra(e.target.value)}
                                    onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); adicionarPalavra(); } }}
                                    placeholder="Digite e pressione Enter"
                                    className="min-w-[140px] flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                                />
                            </div>
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="descricao-tipo">Descrição</Label>
                            <Textarea id="descricao-tipo" value={form.descricao} onChange={(e) => setForm(f => ({ ...f, descricao: e.target.value }))} placeholder="Observação curta (opcional)" rows={2} />
                        </div>

                        <div className="flex items-center gap-2">
                            <input type="checkbox" id="ativa-tipo" checked={form.ativa} onChange={(e) => setForm(f => ({ ...f, ativa: e.target.checked }))} className="size-4 rounded border-border accent-primary" />
                            <Label htmlFor="ativa-tipo" className="font-normal">Tipo ativo</Label>
                        </div>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setShowModal(false)}>Cancelar</Button>
                        <Button onClick={handleSalvar} disabled={salvando}>
                            {salvando ? <Loader2 className="size-4 animate-spin" /> : <Save className="size-4" />}
                            Salvar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Modal Delete */}
            <Dialog open={deleteModal.open} onOpenChange={(open) => !open && setDeleteModal({ open: false, tipo: null })}>
                <DialogContent className="ds">
                    <DialogHeader>
                        <DialogTitle>Excluir tipo de certidão?</DialogTitle>
                        <DialogDescription>
                            O tipo <span className="font-semibold text-foreground">"{deleteModal.tipo?.nome}"</span> será excluído permanentemente.
                            {deleteModal.tipo?.certidoes_count
                                ? ` ${deleteModal.tipo.certidoes_count} ${deleteModal.tipo.certidoes_count === 1 ? 'certidão já cadastrada fica' : 'certidões já cadastradas ficam'} sem tipo.`
                                : ''}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleteModal({ open: false, tipo: null })}>Cancelar</Button>
                        <Button variant="destructive" onClick={handleExcluir} disabled={deletando}>
                            {deletando ? <Loader2 className="size-4 animate-spin" /> : <Trash2 className="size-4" />}
                            Excluir
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
};

export default CertidaoCategoriasPage;
