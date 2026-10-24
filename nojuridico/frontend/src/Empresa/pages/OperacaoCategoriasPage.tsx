import React, { useState, useEffect } from 'react';
import { toast } from 'sonner';
import { Briefcase, Plus, Edit2, Trash2, Save, Search, Loader2 } from 'lucide-react';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogDescription } from '../../components/ui/dialog';
import { PageHeader } from '../../components/shell/PageHeader';

interface Categoria {
    id: number;
    nome: string;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

/**
 * Tarefa 4 (Ajustes Finais, decisao 2): CRUD do catalogo de categorias de
 * operacao, em Configurações. Espelha `CertidaoCategoriasPage`, mas sem o
 * campo "ativa" (o catalogo aqui não tem esse conceito) — listar, criar,
 * renomear, excluir. Excluir NÃO apaga a operação já gravada nos
 * documentos existentes, só remove a opção do catálogo.
 *
 * Sem `onBack`/rota de retorno — mesmo padrão de AlertaConfigPage e
 * RiscoConfigPage, acessadas direto pelo menu de Configurações.
 */
const OperacaoCategoriasPage: React.FC = () => {
    const [categorias, setCategorias] = useState<Categoria[]>([]);
    const [loading, setLoading] = useState(true);
    const [searchTerm, setSearchTerm] = useState('');

    const [showModal, setShowModal] = useState(false);
    const [editando, setEditando] = useState<Categoria | null>(null);
    const [formNome, setFormNome] = useState('');
    const [salvando, setSalvando] = useState(false);

    const [deleteModal, setDeleteModal] = useState<{ open: boolean; categoria: Categoria | null }>({ open: false, categoria: null });
    const [deletando, setDeletando] = useState(false);

    const getToken = () => localStorage.getItem('empresa_token');

    const carregarCategorias = async () => {
        setLoading(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/operacao-categorias?empresa_id=${empresaAtiva.id}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setCategorias(data);
            }
        } catch (error) {
            console.error('Erro ao carregar categorias de operação:', error);
            toast.error('Erro ao carregar categorias');
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        carregarCategorias();
    }, []);

    const handleNovaCategoria = () => {
        setEditando(null);
        setFormNome('');
        setShowModal(true);
    };

    const handleEditar = (categoria: Categoria) => {
        setEditando(categoria);
        setFormNome(categoria.nome);
        setShowModal(true);
    };

    const handleSalvar = async () => {
        if (!formNome.trim()) {
            toast.error('Nome é obrigatório');
            return;
        }

        setSalvando(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const url = editando
                ? `${API_URL}/empresa/operacao-categorias/${editando.id}`
                : `${API_URL}/empresa/operacao-categorias`;

            const response = await fetch(url, {
                method: editando ? 'PUT' : 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({
                    empresa_id: empresaAtiva.id,
                    nome: formNome.trim(),
                }),
            });

            const data = await response.json();

            if (response.ok) {
                toast.success(editando ? 'Categoria atualizada!' : 'Categoria criada!');
                setShowModal(false);
                carregarCategorias();
            } else {
                toast.error(data.message || 'Erro ao salvar');
            }
        } catch (error) {
            console.error('Erro:', error);
            toast.error('Erro de conexão');
        } finally {
            setSalvando(false);
        }
    };

    const handleExcluir = async () => {
        if (!deleteModal.categoria) return;

        setDeletando(true);
        try {
            const response = await fetch(`${API_URL}/empresa/operacao-categorias/${deleteModal.categoria.id}`, {
                method: 'DELETE',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            const data = await response.json();

            if (response.ok) {
                toast.success('Categoria excluída!');
                setDeleteModal({ open: false, categoria: null });
                carregarCategorias();
            } else {
                toast.error(data.message || 'Erro ao excluir');
            }
        } catch (error) {
            console.error('Erro:', error);
            toast.error('Erro de conexão');
        } finally {
            setDeletando(false);
        }
    };

    const categoriasFiltradas = categorias.filter(cat =>
        cat.nome.toLowerCase().includes(searchTerm.toLowerCase())
    );

    return (
        <div className="space-y-6">
            <PageHeader
                title="Categorias de Operação"
                description="Cadastre as opções que aparecem no campo Operação dos documentos"
                actions={
                    <Button onClick={handleNovaCategoria}>
                        <Plus className="mr-2 size-4" /> Nova Categoria
                    </Button>
                }
            />

            <div className="flex max-w-md items-center gap-2 rounded-md border border-border bg-card px-3">
                <Search className="size-4 shrink-0 text-muted-foreground" />
                <input
                    type="text"
                    placeholder="Buscar categorias..."
                    value={searchTerm}
                    onChange={(e) => setSearchTerm(e.target.value)}
                    className="h-11 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                />
            </div>

            {loading ? (
                <div className="flex items-center justify-center py-12">
                    <Loader2 className="size-8 animate-spin text-muted-foreground" />
                </div>
            ) : categoriasFiltradas.length === 0 ? (
                <div className="py-12 text-center">
                    <Briefcase className="mx-auto mb-4 text-muted-foreground/30" size={48} />
                    <p className="text-muted-foreground">
                        {searchTerm ? 'Nenhuma categoria encontrada' : 'Nenhuma categoria cadastrada'}
                    </p>
                </div>
            ) : (
                <div className="max-w-3xl overflow-hidden rounded-lg border border-border bg-card">
                    <div className="border-b border-border bg-muted/40 px-4 py-2 text-[11px] font-medium uppercase tracking-wide text-muted-foreground">
                        {categoriasFiltradas.length === 1 ? '1 categoria' : `${categoriasFiltradas.length} categorias`}
                    </div>
                    <ul className="divide-y divide-border">
                        {categoriasFiltradas.map(categoria => (
                            <li key={categoria.id} className="flex items-center gap-3 px-4 py-2 hover:bg-muted/40">
                                <Briefcase size={14} className="shrink-0 text-muted-foreground" />
                                <span className="min-w-0 flex-1 truncate text-sm">{categoria.nome}</span>
                                <div className="flex items-center">
                                    <Button variant="ghost" size="icon" className="size-7" onClick={() => handleEditar(categoria)} aria-label="Editar" title="Editar">
                                        <Edit2 className="size-3.5" />
                                    </Button>
                                    <Button variant="ghost" size="icon" className="size-7 text-red-600 hover:bg-red-50 hover:text-red-600" onClick={() => setDeleteModal({ open: true, categoria })} aria-label="Excluir" title="Excluir">
                                        <Trash2 className="size-3.5" />
                                    </Button>
                                </div>
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            <Dialog open={showModal} onOpenChange={setShowModal}>
                <DialogContent className="ds">
                    <DialogHeader>
                        <DialogTitle>{editando ? 'Editar Categoria' : 'Nova Categoria'}</DialogTitle>
                    </DialogHeader>
                    <div className="space-y-4">
                        <div className="space-y-2">
                            <Label htmlFor="nome-categoria-operacao">Nome da Categoria *</Label>
                            <Input
                                id="nome-categoria-operacao"
                                type="text"
                                value={formNome}
                                onChange={(e) => setFormNome(e.target.value)}
                                placeholder="Ex: Prestação de Serviços"
                                autoFocus
                            />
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

            <Dialog open={deleteModal.open} onOpenChange={(open) => !open && setDeleteModal({ open: false, categoria: null })}>
                <DialogContent className="ds">
                    <DialogHeader>
                        <DialogTitle>Excluir categoria?</DialogTitle>
                        <DialogDescription>
                            A categoria <span className="font-semibold text-foreground">"{deleteModal.categoria?.nome}"</span> será excluída do catálogo.
                            Documentos que já usam essa operação não são alterados.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleteModal({ open: false, categoria: null })}>Cancelar</Button>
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

export default OperacaoCategoriasPage;
