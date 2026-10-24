import React, { useState, useEffect } from 'react';
import { Plus, Pencil, Trash2, Search, Loader2, Folder, Save } from 'lucide-react';
import { modeloCategoriaService } from '../services/api';
import { useToast } from '../components/ToastProvider';
import { Card } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Textarea } from '../../components/ui/textarea';
import { PageHeader } from '../../components/shell/PageHeader';

interface Categoria {
    id: number;
    nome: string;
    descricao: string | null;
    ativa: boolean;
    modelos_count?: number;
}

const ModeloCategoriasPage: React.FC = () => {
    const toast = useToast();
    const [categorias, setCategorias] = useState<Categoria[]>([]);
    const [loading, setLoading] = useState(true);
    const [search, setSearch] = useState('');
    const [deleteId, setDeleteId] = useState<number | null>(null);

    const [editing, setEditing] = useState<Categoria | null>(null);
    const [showForm, setShowForm] = useState(false);
    const [form, setForm] = useState({ nome: '', descricao: '', ativa: true });
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        load();
    }, [search]);

    const load = async () => {
        try {
            const r = await modeloCategoriaService.list({ search });
            setCategorias(r.data);
        } catch (e) {
            toast.error('Erro', 'Não foi possível carregar as categorias');
        } finally {
            setLoading(false);
        }
    };

    const abrirNovo = () => {
        setEditing(null);
        setForm({ nome: '', descricao: '', ativa: true });
        setShowForm(true);
    };

    const abrirEdicao = (c: Categoria) => {
        setEditing(c);
        setForm({ nome: c.nome, descricao: c.descricao || '', ativa: c.ativa });
        setShowForm(true);
    };

    const fechar = () => {
        setShowForm(false);
        setEditing(null);
    };

    const salvar = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!form.nome.trim()) {
            toast.error('Erro', 'Nome é obrigatório');
            return;
        }
        setSaving(true);
        try {
            if (editing) {
                await modeloCategoriaService.update(editing.id, form);
                toast.success('Atualizada', 'Categoria atualizada');
            } else {
                await modeloCategoriaService.create(form);
                toast.success('Criada', 'Categoria criada');
            }
            fechar();
            load();
        } catch (error: any) {
            toast.error('Erro', error.response?.data?.message || 'Erro ao salvar categoria');
        } finally {
            setSaving(false);
        }
    };

    const handleDelete = async () => {
        if (!deleteId) return;
        try {
            await modeloCategoriaService.delete(deleteId);
            toast.success('Excluída', 'Categoria removida');
            load();
        } catch (error: any) {
            toast.error('Erro', error.response?.data?.message || 'Erro ao excluir categoria');
        }
        setDeleteId(null);
    };

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    if (showForm) {
        return (
            <div className="space-y-6">
                {/* Header do form */}
                <PageHeader
                    onBack={fechar}
                    title={editing ? 'Editar Categoria' : 'Nova Categoria'}
                    description="Categoria de modelo do admin"
                />

                {/* Form inline */}
                <Card className="max-w-2xl shadow-none">
                    <form onSubmit={salvar} className="space-y-6 p-6">
                        <div className="space-y-2">
                            <Label htmlFor="cat-nome">Nome *</Label>
                            <Input
                                id="cat-nome"
                                type="text"
                                value={form.nome}
                                onChange={(e) => setForm({ ...form, nome: e.target.value })}
                                placeholder="Ex: Trabalhista"
                                autoFocus
                            />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="cat-descricao">Descrição</Label>
                            <Textarea
                                id="cat-descricao"
                                value={form.descricao}
                                onChange={(e) => setForm({ ...form, descricao: e.target.value })}
                                rows={3}
                                placeholder="(opcional)"
                            />
                        </div>

                        <label className="flex items-center gap-3 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={form.ativa}
                                onChange={(e) => setForm({ ...form, ativa: e.target.checked })}
                                className="size-4 rounded border-border"
                            />
                            <span className="text-sm font-medium">Ativa</span>
                        </label>

                        <div className="flex justify-end gap-3 border-t border-border pt-6">
                            <Button type="button" variant="outline" onClick={fechar}>
                                Cancelar
                            </Button>
                            <Button type="submit" disabled={saving}>
                                {saving ? <Loader2 size={16} className="mr-2 animate-spin" /> : <Save size={16} className="mr-2" />}
                                {saving ? 'Salvando...' : 'Salvar'}
                            </Button>
                        </div>
                    </form>
                </Card>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                title="Categorias de Modelos"
                description="Padronize as categorias usadas nos modelos do admin"
                actions={
                    <Button onClick={abrirNovo}>
                        <Plus className="mr-2 size-4" />
                        Nova Categoria
                    </Button>
                }
            />

            {/* Search */}
            <div className="flex max-w-md items-center gap-2 rounded-md border border-border bg-card px-3">
                <Search className="size-4 shrink-0 text-muted-foreground" />
                <input
                    type="text"
                    placeholder="Pesquisar..."
                    className="h-11 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                />
            </div>

            {/* Lista */}
            <Card className="shadow-none overflow-hidden py-0">
                {categorias.length === 0 ? (
                    <div className="p-12 text-center">
                        <Folder size={48} className="mx-auto mb-4 text-muted-foreground/40" />
                        <p className="text-sm text-muted-foreground">Nenhuma categoria cadastrada</p>
                    </div>
                ) : (
                    <div className="divide-y divide-border">
                        {categorias.map((c) => (
                            <div key={c.id} className="p-4 transition-colors hover:bg-muted/30">
                                <div className="flex items-center justify-between gap-4">
                                    <div className="flex min-w-0 flex-1 items-center gap-4">
                                        <div className={cnFolderTone(c.ativa)}>
                                            <Folder size={20} />
                                        </div>
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <p className="truncate text-sm font-semibold">{c.nome}</p>
                                                <Badge variant="outline" className={c.ativa ? 'border-emerald-200 bg-emerald-50 text-[10px] text-emerald-700' : 'text-[10px]'}>
                                                    {c.ativa ? 'Ativa' : 'Inativa'}
                                                </Badge>
                                                {(c.modelos_count ?? 0) > 0 && (
                                                    <Badge variant="outline" className="border-amber-200 bg-amber-50 text-[10px] text-amber-700">
                                                        {c.modelos_count} modelo(s)
                                                    </Badge>
                                                )}
                                            </div>
                                            {c.descricao && (
                                                <p className="mt-1 truncate text-xs text-muted-foreground">{c.descricao}</p>
                                            )}
                                        </div>
                                    </div>
                                    <div className="flex items-center gap-1">
                                        <Button variant="ghost" size="icon" onClick={() => abrirEdicao(c)} title="Editar">
                                            <Pencil size={18} />
                                        </Button>
                                        <Button variant="ghost" size="icon" onClick={() => setDeleteId(c.id)} title="Excluir">
                                            <Trash2 size={18} />
                                        </Button>
                                    </div>
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </Card>

            {/* Modal Excluir (pequeno, centralizado) */}
            {deleteId && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/30 p-4 backdrop-blur-sm"
                    onClick={() => setDeleteId(null)}
                >
                    <Card className="w-full max-w-sm p-6 shadow-2xl" onClick={(e) => e.stopPropagation()}>
                        <h3 className="mb-2 text-lg font-semibold">Confirmar Exclusão</h3>
                        <p className="mb-6 text-sm text-muted-foreground">Tem certeza que deseja excluir esta categoria?</p>
                        <div className="flex gap-3">
                            <Button variant="outline" className="flex-1" onClick={() => setDeleteId(null)}>
                                Cancelar
                            </Button>
                            <Button variant="destructive" className="flex-1" onClick={handleDelete}>
                                Excluir
                            </Button>
                        </div>
                    </Card>
                </div>
            )}
        </div>
    );
};

function cnFolderTone(ativa: boolean) {
    return `flex size-11 shrink-0 items-center justify-center rounded-xl ${ativa ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground'}`;
}

export default ModeloCategoriasPage;
