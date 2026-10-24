import React, { useState, useEffect } from 'react';
import { Plus, Edit2, Trash2, FileText, Loader2, Search, DollarSign } from 'lucide-react';
import { assinaturaService } from '../services/api';
import ConfirmModal from '../components/ConfirmModal';
import { useToast } from '../components/ToastProvider';
import { Card } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface Assinatura {
    id: number;
    plano_id: number;
    empresa_id: number;
    data_inicio: string;
    data_fim: string;
    ativo: boolean;
    valor_plano: number;
    empresa?: { id: number; razao_social: string };
    plano?: { id: number; nome: string };
}

interface AssinaturasPageProps {
    onNewAssinatura: () => void;
    onEditAssinatura: (id: number) => void;
}

const AssinaturasPage: React.FC<AssinaturasPageProps> = ({ onNewAssinatura, onEditAssinatura }) => {
    const toast = useToast();
    const [assinaturas, setAssinaturas] = useState<Assinatura[]>([]);
    const [loading, setLoading] = useState(true);
    const [searchTerm, setSearchTerm] = useState('');

    // Modal de confirmação
    const [deleteId, setDeleteId] = useState<number | null>(null);
    const [showConfirmModal, setShowConfirmModal] = useState(false);
    const [deleting, setDeleting] = useState(false);

    useEffect(() => {
        loadData();
    }, []);

    const loadData = async () => {
        try {
            const response = await assinaturaService.list();
            setAssinaturas(response.data.data || response.data);
        } catch (error) {
            toast.error('Erro ao carregar', 'Não foi possível carregar as assinaturas');
        } finally {
            setLoading(false);
        }
    };

    const handleDeleteClick = (id: number) => {
        setDeleteId(id);
        setShowConfirmModal(true);
    };

    const handleDeleteConfirm = async () => {
        if (!deleteId) return;
        setDeleting(true);
        try {
            await assinaturaService.delete(deleteId);
            toast.success('Assinatura excluída', 'A assinatura foi removida com sucesso');
            loadData();
        } catch (error) {
            toast.error('Erro ao excluir', 'Não foi possível excluir a assinatura');
        } finally {
            setDeleting(false);
            setShowConfirmModal(false);
            setDeleteId(null);
        }
    };

    const formatCurrency = (value: number) => {
        return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(value);
    };

    const formatDate = (dateStr: string) => {
        return new Date(dateStr).toLocaleDateString('pt-BR');
    };

    const filteredAssinaturas = assinaturas.filter(a =>
        a.empresa?.razao_social.toLowerCase().includes(searchTerm.toLowerCase()) ||
        a.plano?.nome.toLowerCase().includes(searchTerm.toLowerCase())
    );

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                title="Assinaturas"
                description="Gerencie as assinaturas das empresas"
                actions={
                    <Button onClick={onNewAssinatura}>
                        <Plus className="mr-2 size-4" />
                        Nova Assinatura
                    </Button>
                }
            />

            {/* Search */}
            <div className="flex min-w-[250px] max-w-md items-center gap-2 rounded-md border border-border bg-card px-3">
                <Search className="size-4 shrink-0 text-muted-foreground" />
                <input
                    type="text"
                    placeholder="Pesquisar por empresa ou plano..."
                    className="h-11 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                    value={searchTerm}
                    onChange={(e) => setSearchTerm(e.target.value)}
                />
            </div>

            {/* Table */}
            <Card className="shadow-none overflow-hidden py-0">
                {loading ? (
                    <div className="p-16 text-center">
                        <Loader2 size={32} className="mx-auto mb-4 animate-spin text-muted-foreground" />
                        <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Carregando...</p>
                    </div>
                ) : (
                    <>
                        {/* Mobile Cards */}
                        <div className="divide-y divide-border lg:hidden">
                            {filteredAssinaturas.map(assinatura => (
                                <div key={assinatura.id} className={cn('p-4', !assinatura.ativo && 'opacity-50')}>
                                    <div className="mb-3 flex items-start justify-between">
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-semibold">{assinatura.empresa?.razao_social || '-'}</p>
                                            <Badge variant="outline" className="mt-1 border-transparent bg-primary/10 text-primary">
                                                {assinatura.plano?.nome || '-'}
                                            </Badge>
                                        </div>
                                        <Badge
                                            variant="outline"
                                            className={cn('ml-2 shrink-0', assinatura.ativo ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-red-200 bg-red-50 text-red-700')}
                                        >
                                            {assinatura.ativo ? 'Ativa' : 'Inativa'}
                                        </Badge>
                                    </div>
                                    <div className="flex items-center justify-between">
                                        <div className="space-y-1 text-xs text-muted-foreground">
                                            <p className="flex items-center gap-1">
                                                <DollarSign size={12} />
                                                <span className="font-semibold text-foreground">{formatCurrency(assinatura.valor_plano)}</span>
                                            </p>
                                            <p>{formatDate(assinatura.data_inicio)} - {formatDate(assinatura.data_fim)}</p>
                                        </div>
                                        <div className="flex gap-1">
                                            <Button variant="ghost" size="icon" onClick={() => onEditAssinatura(assinatura.id)}>
                                                <Edit2 size={16} />
                                            </Button>
                                            <Button variant="ghost" size="icon" onClick={() => handleDeleteClick(assinatura.id)}>
                                                <Trash2 size={16} />
                                            </Button>
                                        </div>
                                    </div>
                                </div>
                            ))}
                        </div>

                        {/* Desktop Table */}
                        <div className="hidden overflow-x-auto lg:block">
                            <table className="w-full text-left">
                                <thead className="border-b bg-muted/30 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">
                                    <tr>
                                        <th className="px-4 py-3">Empresa</th>
                                        <th className="px-4 py-3">Plano</th>
                                        <th className="px-4 py-3">Período</th>
                                        <th className="px-4 py-3">Valor</th>
                                        <th className="px-4 py-3">Status</th>
                                        <th className="px-4 py-3 text-right">Ações</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border">
                                    {filteredAssinaturas.map(assinatura => (
                                        <tr key={assinatura.id} className={cn('transition-colors hover:bg-muted/30', !assinatura.ativo && 'opacity-50')}>
                                            <td className="px-4 py-3">
                                                <p className="text-sm font-semibold">{assinatura.empresa?.razao_social || '-'}</p>
                                            </td>
                                            <td className="px-4 py-3">
                                                <Badge variant="outline" className="border-transparent bg-primary/10 text-primary">
                                                    {assinatura.plano?.nome || '-'}
                                                </Badge>
                                            </td>
                                            <td className="px-4 py-3">
                                                <p className="text-sm text-muted-foreground">{formatDate(assinatura.data_inicio)} - {formatDate(assinatura.data_fim)}</p>
                                            </td>
                                            <td className="px-4 py-3">
                                                <p className="text-sm font-semibold">{formatCurrency(assinatura.valor_plano)}</p>
                                            </td>
                                            <td className="px-4 py-3">
                                                <Badge
                                                    variant="outline"
                                                    className={cn(assinatura.ativo ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-red-200 bg-red-50 text-red-700')}
                                                >
                                                    {assinatura.ativo ? 'Ativa' : 'Inativa'}
                                                </Badge>
                                            </td>
                                            <td className="px-4 py-3 text-right">
                                                <div className="flex justify-end gap-1">
                                                    <Button variant="ghost" size="icon" onClick={() => onEditAssinatura(assinatura.id)}>
                                                        <Edit2 size={16} />
                                                    </Button>
                                                    <Button variant="ghost" size="icon" onClick={() => handleDeleteClick(assinatura.id)}>
                                                        <Trash2 size={16} />
                                                    </Button>
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        {filteredAssinaturas.length === 0 && (
                            <div className="p-16 text-center">
                                <FileText size={48} className="mx-auto mb-4 text-muted-foreground/40" />
                                <p className="text-sm text-muted-foreground">Nenhuma assinatura encontrada</p>
                            </div>
                        )}
                    </>
                )}
            </Card>

            {/* Modal de Confirmação */}
            <ConfirmModal
                isOpen={showConfirmModal}
                onCancel={() => { setShowConfirmModal(false); setDeleteId(null); }}
                onConfirm={handleDeleteConfirm}
                title="Excluir Assinatura"
                message="Tem certeza que deseja excluir esta assinatura? Esta ação não pode ser desfeita."
                confirmText={deleting ? "Excluindo..." : "Excluir"}
                type="danger"
            />
        </div>
    );
};

export default AssinaturasPage;
