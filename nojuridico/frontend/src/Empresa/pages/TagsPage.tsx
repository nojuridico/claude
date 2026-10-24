import React, { useState } from 'react';
import { toast } from 'sonner';
import { Edit2, Loader2, Plus, Save, Search, Tag as TagIcon, Trash2 } from 'lucide-react';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogDescription } from '../../components/ui/dialog';
import { PageHeader } from '../../components/shell/PageHeader';
import { useEmpresaAuth } from '../components/EmpresaAuthContext';
import { useTags, type Tag } from '../hooks/useTags';
import TagChip from '../components/TagChip';

const COR_PADRAO = '#6366F1';

/**
 * Ajustes 09/26 (prioridade especial, slides 4/5/7 do pptx de comentários):
 * tela de gerenciamento do catálogo de tags, em Configurações — espelha
 * `OperacaoCategoriasPage`, mas com cor (o backend guarda hex) e com o aviso
 * de quantos itens usam a tag antes de excluir (`uso_total`, que soma os
 * três tipos marcáveis). Não mexe em "Categorias de Operação": é um
 * catálogo NOVO e transversal, em paralelo.
 */
const TagsPage: React.FC = () => {
    const { empresaAtiva } = useEmpresaAuth();
    const { tags, loading, criarTag, atualizarTag, excluirTag } = useTags(empresaAtiva?.id || null);
    const [searchTerm, setSearchTerm] = useState('');

    const [showModal, setShowModal] = useState(false);
    const [editando, setEditando] = useState<Tag | null>(null);
    const [formNome, setFormNome] = useState('');
    const [formCor, setFormCor] = useState(COR_PADRAO);
    const [salvando, setSalvando] = useState(false);

    const [deleteModal, setDeleteModal] = useState<{ open: boolean; tag: Tag | null }>({ open: false, tag: null });
    const [deletando, setDeletando] = useState(false);

    const handleNovaTag = () => {
        setEditando(null);
        setFormNome('');
        setFormCor(COR_PADRAO);
        setShowModal(true);
    };

    const handleEditar = (tag: Tag) => {
        setEditando(tag);
        setFormNome(tag.nome);
        setFormCor(tag.cor);
        setShowModal(true);
    };

    const handleSalvar = async () => {
        if (!formNome.trim()) {
            toast.error('Nome é obrigatório');
            return;
        }

        setSalvando(true);
        try {
            const resultado = editando
                ? await atualizarTag(editando.id, { nome: formNome.trim(), cor: formCor })
                : await criarTag(formNome.trim(), formCor);

            if (resultado.tag) {
                toast.success(editando ? 'Tag atualizada!' : 'Tag criada!');
                setShowModal(false);
            } else {
                toast.error(resultado.mensagemErro || 'Erro ao salvar');
            }
        } finally {
            setSalvando(false);
        }
    };

    const handleExcluir = async () => {
        if (!deleteModal.tag) return;

        setDeletando(true);
        try {
            const resultado = await excluirTag(deleteModal.tag.id);
            if (resultado.ok) {
                toast.success('Tag excluída!');
                setDeleteModal({ open: false, tag: null });
            } else {
                toast.error(resultado.mensagemErro || 'Erro ao excluir');
            }
        } finally {
            setDeletando(false);
        }
    };

    const tagsFiltradas = tags.filter(tag =>
        tag.nome.toLowerCase().includes(searchTerm.toLowerCase())
    );

    return (
        <div className="space-y-6">
            <PageHeader
                title="Tags"
                description="Crie tags personalizáveis para organizar documentos, procurações e notificações extrajudiciais"
                actions={
                    <Button onClick={handleNovaTag}>
                        <Plus className="mr-2 size-4" /> Nova Tag
                    </Button>
                }
            />

            <div className="flex max-w-md items-center gap-2 rounded-md border border-border bg-card px-3">
                <Search className="size-4 shrink-0 text-muted-foreground" />
                <input
                    type="text"
                    placeholder="Buscar tags..."
                    value={searchTerm}
                    onChange={(e) => setSearchTerm(e.target.value)}
                    className="h-11 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                />
            </div>

            {loading ? (
                <div className="flex items-center justify-center py-12">
                    <Loader2 className="size-8 animate-spin text-muted-foreground" />
                </div>
            ) : tagsFiltradas.length === 0 ? (
                <div className="py-12 text-center">
                    <TagIcon className="mx-auto mb-4 text-muted-foreground/30" size={48} />
                    <p className="text-muted-foreground">
                        {searchTerm ? 'Nenhuma tag encontrada' : 'Nenhuma tag cadastrada'}
                    </p>
                </div>
            ) : (
                <div className="max-w-3xl overflow-hidden rounded-lg border border-border bg-card">
                    <div className="flex items-center justify-between border-b border-border bg-muted/40 px-4 py-2 text-[11px] font-medium uppercase tracking-wide text-muted-foreground">
                        <span>{tagsFiltradas.length === 1 ? '1 tag' : `${tagsFiltradas.length} tags`}</span>
                        <span>Uso</span>
                    </div>
                    <ul className="divide-y divide-border">
                        {tagsFiltradas.map(tag => (
                            <li key={tag.id} className="group flex items-center gap-3 px-4 py-2 hover:bg-muted/40">
                                <TagChip nome={tag.nome} cor={tag.cor} />
                                <span className="ml-auto text-xs tabular-nums text-muted-foreground">
                                    {tag.uso_total === 1 ? '1 item' : `${tag.uso_total ?? 0} itens`}
                                </span>
                                <div className="flex items-center">
                                    <Button variant="ghost" size="icon" className="size-7" onClick={() => handleEditar(tag)} aria-label="Editar" title="Editar">
                                        <Edit2 className="size-3.5" />
                                    </Button>
                                    <Button variant="ghost" size="icon" className="size-7 text-red-600 hover:bg-red-50 hover:text-red-600" onClick={() => setDeleteModal({ open: true, tag })} aria-label="Excluir" title="Excluir">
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
                        <DialogTitle>{editando ? 'Editar Tag' : 'Nova Tag'}</DialogTitle>
                    </DialogHeader>
                    <div className="space-y-4">
                        <div className="space-y-2">
                            <Label htmlFor="nome-tag">Nome *</Label>
                            <Input
                                id="nome-tag"
                                type="text"
                                value={formNome}
                                onChange={(e) => setFormNome(e.target.value)}
                                placeholder="Ex: Urgente"
                                autoFocus
                            />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="cor-tag">Cor</Label>
                            <div className="flex items-center gap-3">
                                <input
                                    id="cor-tag"
                                    type="color"
                                    value={formCor}
                                    onChange={(e) => setFormCor(e.target.value)}
                                    className="size-11 shrink-0 cursor-pointer rounded-md border border-input bg-transparent p-1"
                                />
                                <Input
                                    type="text"
                                    value={formCor}
                                    onChange={(e) => setFormCor(e.target.value)}
                                    placeholder="#6366F1"
                                    maxLength={7}
                                    className="w-32 font-mono uppercase"
                                />
                                <TagChip nome={formNome.trim() || 'Pré-visualização'} cor={formCor} />
                            </div>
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

            <Dialog open={deleteModal.open} onOpenChange={(open) => !open && setDeleteModal({ open: false, tag: null })}>
                <DialogContent className="ds">
                    <DialogHeader>
                        <DialogTitle>Excluir tag?</DialogTitle>
                        <DialogDescription>
                            A tag <span className="font-semibold text-foreground">"{deleteModal.tag?.nome}"</span> será excluída
                            {deleteModal.tag?.uso_total ? (
                                <> e removida de <span className="font-semibold text-foreground">{deleteModal.tag.uso_total} {deleteModal.tag.uso_total === 1 ? 'item' : 'itens'}</span> que a utilizam.</>
                            ) : (
                                <>. Nenhum item está utilizando essa tag no momento.</>
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleteModal({ open: false, tag: null })}>Cancelar</Button>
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

export default TagsPage;
