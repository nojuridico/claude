import React, { useState, useEffect } from 'react';
import { Plus, Pencil, Trash2, Search, Users, Loader2, Shield } from 'lucide-react';
import { grupoService } from '../services/api';
import { useToast } from '../components/ToastProvider';
import { Card } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface Habilidade { id: number; nome: string; descricao: string; }
interface Grupo { id: number; nome: string; ativo: boolean; habilidades: Habilidade[]; created_at: string; }

interface GruposPageProps {
    onEdit: (id: number) => void;
    onNew: () => void;
}

const GruposPage: React.FC<GruposPageProps> = ({ onEdit, onNew }) => {
    const toast = useToast();
    const [grupos, setGrupos] = useState<Grupo[]>([]);
    const [loading, setLoading] = useState(true);
    const [search, setSearch] = useState('');
    const [deleteId, setDeleteId] = useState<number | null>(null);

    useEffect(() => {
        loadGrupos();
    }, [search]);

    const loadGrupos = async () => {
        try {
            const response = await grupoService.list({ search });
            setGrupos(response.data.data || response.data);
        } catch (error) {
            toast.error('Erro ao carregar', 'Não foi possível carregar os grupos');
        } finally {
            setLoading(false);
        }
    };

    const handleDelete = async () => {
        if (!deleteId) return;
        try {
            await grupoService.delete(deleteId);
            toast.success('Excluído', 'Grupo removido com sucesso');
            loadGrupos();
        } catch (error: any) {
            toast.error('Erro', error.response?.data?.message || 'Erro ao excluir grupo');
        }
        setDeleteId(null);
    };

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <div className="text-center">
                    <Loader2 size={32} className="mx-auto mb-4 animate-spin text-muted-foreground" />
                    <p className="text-sm text-muted-foreground">Carregando...</p>
                </div>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                title="Grupos"
                description="Gerencie grupos de permissões"
                actions={
                    <Button onClick={onNew}>
                        <Plus className="mr-2 size-4" />
                        Novo Grupo
                    </Button>
                }
            />

            {/* Search */}
            <div className="flex min-w-[250px] max-w-md items-center gap-2 rounded-md border border-border bg-card px-3">
                <Search className="size-4 shrink-0 text-muted-foreground" />
                <input
                    type="text"
                    placeholder="Pesquisar grupos..."
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    className="h-11 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                />
            </div>

            {/* Lista */}
            <Card className="shadow-none overflow-hidden py-0">
                {grupos.length === 0 ? (
                    <div className="p-12 text-center">
                        <Shield size={48} className="mx-auto mb-4 text-muted-foreground/40" />
                        <p className="font-medium text-foreground">Nenhum grupo encontrado</p>
                    </div>
                ) : (
                    <div className="divide-y divide-border">
                        {grupos.map((grupo) => (
                            <div key={grupo.id} className="p-4 transition-colors hover:bg-muted/30">
                                <div className="flex items-center justify-between">
                                    <div className="flex min-w-0 flex-1 items-center gap-4">
                                        <div className={cn('flex size-11 shrink-0 items-center justify-center rounded-xl', grupo.ativo ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground')}>
                                            <Shield size={20} />
                                        </div>
                                        <div className="min-w-0 flex-1">
                                            <div className="flex items-center gap-2">
                                                <p className="truncate text-sm font-semibold">{grupo.nome}</p>
                                                <Badge variant="outline" className={cn('text-[9px] font-semibold', grupo.ativo ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-border bg-muted text-muted-foreground')}>
                                                    {grupo.ativo ? 'Ativo' : 'Inativo'}
                                                </Badge>
                                            </div>
                                            <p className="mt-1 truncate text-xs text-muted-foreground">
                                                {grupo.habilidades.length} habilidade(s)
                                            </p>
                                        </div>
                                    </div>
                                    <div className="flex items-center gap-1">
                                        <Button variant="ghost" size="icon" className="text-muted-foreground" onClick={() => onEdit(grupo.id)}>
                                            <Pencil size={18} />
                                        </Button>
                                        <Button variant="ghost" size="icon" className="text-muted-foreground hover:text-destructive" onClick={() => setDeleteId(grupo.id)}>
                                            <Trash2 size={18} />
                                        </Button>
                                    </div>
                                </div>
                                {/* Habilidades Preview */}
                                {grupo.habilidades.length > 0 && (
                                    <div className="mt-3 flex flex-wrap gap-1">
                                        {grupo.habilidades.slice(0, 6).map((h) => (
                                            <span key={h.id} className="rounded-md bg-muted px-2 py-1 text-[9px] font-medium text-muted-foreground">
                                                {h.nome}
                                            </span>
                                        ))}
                                        {grupo.habilidades.length > 6 && (
                                            <span className="px-2 py-1 text-[9px] font-medium text-muted-foreground/70">
                                                +{grupo.habilidades.length - 6} mais
                                            </span>
                                        )}
                                    </div>
                                )}
                            </div>
                        ))}
                    </div>
                )}
            </Card>

            {/* Delete Modal */}
            {deleteId && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
                    <div className="absolute inset-0 bg-black/50" onClick={() => setDeleteId(null)} />
                    <Card className="relative w-full max-w-sm p-6 shadow-lg">
                        <h3 className="mb-2 text-lg font-semibold">Confirmar Exclusão</h3>
                        <p className="mb-6 text-sm text-muted-foreground">Tem certeza que deseja excluir este grupo?</p>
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

export default GruposPage;
