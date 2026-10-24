import React, { useState, useEffect } from 'react';
import { Plus, Edit2, Trash2, CreditCard, Loader2, Check } from 'lucide-react';
import { planoService } from '../services/api';
import ConfirmModal from '../components/ConfirmModal';
import { useToast } from '../components/ToastProvider';
import { Card } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface Plano {
    id: number;
    nome: string;
    valor: number;
    duracao: number;
    ativo: boolean;
    itens?: { id: number; descricao: string }[];
}

interface PlanosPageProps {
    onNewPlano: () => void;
    onEditPlano: (id: number) => void;
}

const PlanosPage: React.FC<PlanosPageProps> = ({ onNewPlano, onEditPlano }) => {
    const toast = useToast();
    const [planos, setPlanos] = useState<Plano[]>([]);
    const [loading, setLoading] = useState(true);
    const [deleting, setDeleting] = useState(false);

    // Modal state
    const [deleteModal, setDeleteModal] = useState<{ open: boolean; plano: Plano | null }>({
        open: false,
        plano: null,
    });

    useEffect(() => {
        loadPlanos();
    }, []);

    const loadPlanos = async () => {
        try {
            const response = await planoService.list();
            setPlanos(response.data.data || response.data);
        } catch (error) {
            toast.error('Erro ao carregar', 'Não foi possível carregar a lista de planos');
        } finally {
            setLoading(false);
        }
    };

    const openDeleteModal = (plano: Plano) => {
        setDeleteModal({ open: true, plano });
    };

    const closeDeleteModal = () => {
        setDeleteModal({ open: false, plano: null });
    };

    const handleDelete = async () => {
        if (!deleteModal.plano) return;

        setDeleting(true);
        try {
            await planoService.delete(deleteModal.plano.id);
            toast.success('Plano excluído', `"${deleteModal.plano.nome}" foi removido com sucesso`);
            closeDeleteModal();
            loadPlanos();
        } catch (error: any) {
            toast.error('Erro ao excluir', error.response?.data?.message || 'Não foi possível excluir o plano');
            closeDeleteModal();
        } finally {
            setDeleting(false);
        }
    };

    const formatCurrency = (value: number) => {
        return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(value);
    };

    return (
        <>
            <div className="space-y-6">
                {/* Header */}
                <PageHeader
                    title="Planos"
                    description="Gerencie os planos de assinatura"
                    actions={
                        <Button onClick={onNewPlano}>
                            <Plus className="mr-2 size-4" />
                            Novo Plano
                        </Button>
                    }
                />

                {/* List */}
                {loading ? (
                    <div className="p-16 text-center">
                        <Loader2 size={32} className="mx-auto mb-4 animate-spin text-muted-foreground" />
                        <p className="text-sm text-muted-foreground">Carregando...</p>
                    </div>
                ) : planos.length === 0 ? (
                    <Card className="shadow-none p-16 text-center">
                        <CreditCard size={48} className="mx-auto mb-4 text-muted-foreground/40" />
                        <p className="font-medium text-foreground">Nenhum plano cadastrado</p>
                    </Card>
                ) : (
                    <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                        {planos.map(plano => (
                            <Card key={plano.id} className={cn('shadow-none transition-shadow hover:shadow-sm', !plano.ativo && 'opacity-60')}>
                                <div className="p-6">
                                    {/* Header */}
                                    <div className="mb-4 flex items-start justify-between">
                                        <div>
                                            <h3 className="text-lg font-semibold tracking-tight">{plano.nome}</h3>
                                            <Badge variant="outline" className={cn('mt-1 text-[9px] font-semibold', plano.ativo ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-red-200 bg-red-50 text-red-700')}>
                                                {plano.ativo ? 'Ativo' : 'Inativo'}
                                            </Badge>
                                        </div>
                                        <div className="flex gap-1">
                                            <Button variant="ghost" size="icon" className="size-8 text-muted-foreground" onClick={() => onEditPlano(plano.id)}>
                                                <Edit2 size={16} />
                                            </Button>
                                            <Button variant="ghost" size="icon" className="size-8 text-muted-foreground hover:text-destructive" onClick={() => openDeleteModal(plano)}>
                                                <Trash2 size={16} />
                                            </Button>
                                        </div>
                                    </div>

                                    {/* Preço */}
                                    <div className="mb-4">
                                        <p className="text-3xl font-semibold tracking-tight text-primary">
                                            {formatCurrency(plano.valor)}
                                        </p>
                                        <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">
                                            por {plano.duracao} dias
                                        </p>
                                    </div>

                                    {/* Itens */}
                                    {plano.itens && plano.itens.length > 0 && (
                                        <div className="space-y-2 border-t border-border pt-4">
                                            {plano.itens.slice(0, 4).map((item, idx) => (
                                                <div key={idx} className="flex items-center gap-2 text-sm">
                                                    <Check size={14} className="shrink-0 text-success" />
                                                    <span className="truncate text-xs font-medium text-muted-foreground">{item.descricao}</span>
                                                </div>
                                            ))}
                                            {plano.itens.length > 4 && (
                                                <p className="text-[10px] font-medium text-muted-foreground">
                                                    +{plano.itens.length - 4} recursos
                                                </p>
                                            )}
                                        </div>
                                    )}

                                    {/* Botão Editar */}
                                    <Button variant="outline" className="mt-4 w-full" onClick={() => onEditPlano(plano.id)}>
                                        Configurar Plano
                                    </Button>
                                </div>
                            </Card>
                        ))}
                    </div>
                )}
            </div>

            {/* Delete Confirmation Modal */}
            <ConfirmModal
                isOpen={deleteModal.open}
                title="Excluir Plano"
                message={`Tem certeza que deseja excluir o plano "${deleteModal.plano?.nome}"? Empresas com este plano poderão ser afetadas.`}
                confirmText={deleting ? "Excluindo..." : "Excluir"}
                cancelText="Cancelar"
                type="danger"
                onConfirm={handleDelete}
                onCancel={closeDeleteModal}
            />
        </>
    );
};

export default PlanosPage;
