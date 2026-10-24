import React, { useState, useEffect } from 'react';
import { Plus, Edit2, Trash2, DollarSign, Loader2, Search, Calendar } from 'lucide-react';
import { pagamentoService } from '../services/api';
import ConfirmModal from '../components/ConfirmModal';
import { useToast } from '../components/ToastProvider';
import { Card } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { PageHeader } from '../../components/shell/PageHeader';

interface Pagamento {
    id: number;
    assinatura_id: number;
    plano_id: number;
    forma_pagamento: string;
    valor: number;
    desconto: number;
    valor_pago: number;
    data_pagamento: string | null;
    assinatura?: { id: number; empresa?: { razao_social: string } };
    plano?: { id: number; nome: string };
}

interface PagamentosPageProps {
    onNewPagamento: () => void;
    onEditPagamento: (id: number) => void;
}

const formasPagamento: Record<string, string> = {
    pix: 'PIX',
    boleto: 'Boleto',
    cartao_credito: 'Cartão de Crédito',
    cartao_debito: 'Cartão de Débito',
    transferencia: 'Transferência',
    dinheiro: 'Dinheiro',
};

const PagamentosPage: React.FC<PagamentosPageProps> = ({ onNewPagamento, onEditPagamento }) => {
    const toast = useToast();
    const [pagamentos, setPagamentos] = useState<Pagamento[]>([]);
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
            const response = await pagamentoService.list();
            setPagamentos(response.data.data || response.data);
        } catch (error) {
            toast.error('Erro ao carregar', 'Não foi possível carregar os pagamentos');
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
            await pagamentoService.delete(deleteId);
            toast.success('Pagamento excluído', 'O pagamento foi removido com sucesso');
            loadData();
        } catch (error) {
            toast.error('Erro ao excluir', 'Não foi possível excluir o pagamento');
        } finally {
            setDeleting(false);
            setShowConfirmModal(false);
            setDeleteId(null);
        }
    };

    const formatCurrency = (value: number) => {
        return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(value);
    };

    const formatDate = (dateStr: string | null) => {
        if (!dateStr) return '-';
        return new Date(dateStr).toLocaleDateString('pt-BR');
    };

    const getFormaPagamentoLabel = (value: string) => {
        return formasPagamento[value] || value;
    };

    const filteredPagamentos = pagamentos.filter(p =>
        p.assinatura?.empresa?.razao_social.toLowerCase().includes(searchTerm.toLowerCase()) ||
        p.plano?.nome.toLowerCase().includes(searchTerm.toLowerCase())
    );

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                title="Pagamentos"
                description="Registre e gerencie os pagamentos das assinaturas"
                actions={
                    <Button onClick={onNewPagamento}>
                        <Plus className="mr-2 size-4" />
                        Novo Pagamento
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
                            {filteredPagamentos.map(pagamento => (
                                <div key={pagamento.id} className="p-4">
                                    <div className="mb-3">
                                        <p className="truncate text-sm font-semibold">{pagamento.assinatura?.empresa?.razao_social || '-'}</p>
                                        <div className="mt-1 flex flex-wrap gap-1">
                                            <Badge variant="outline" className="border-transparent bg-primary/10 text-primary">
                                                {pagamento.plano?.nome || '-'}
                                            </Badge>
                                            <Badge variant="outline">
                                                {getFormaPagamentoLabel(pagamento.forma_pagamento)}
                                            </Badge>
                                        </div>
                                    </div>
                                    <div className="flex items-center justify-between">
                                        <div className="space-y-1 text-xs text-muted-foreground">
                                            <p className="flex items-center gap-1">
                                                <span>Valor:</span>
                                                <span className="font-semibold text-foreground">{formatCurrency(pagamento.valor)}</span>
                                                {pagamento.desconto > 0 && (
                                                    <span className="text-destructive">(-{formatCurrency(pagamento.desconto)})</span>
                                                )}
                                            </p>
                                            <p className="flex items-center gap-1">
                                                <span>Pago:</span>
                                                <span className="font-semibold text-success">{formatCurrency(pagamento.valor_pago)}</span>
                                            </p>
                                            <p className="flex items-center gap-1">
                                                <Calendar size={12} />
                                                {formatDate(pagamento.data_pagamento)}
                                            </p>
                                        </div>
                                        <div className="flex gap-1">
                                            <Button variant="ghost" size="icon" onClick={() => onEditPagamento(pagamento.id)}>
                                                <Edit2 size={16} />
                                            </Button>
                                            <Button variant="ghost" size="icon" onClick={() => handleDeleteClick(pagamento.id)}>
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
                                        <th className="px-4 py-3">Forma</th>
                                        <th className="px-4 py-3">Valor</th>
                                        <th className="px-4 py-3">Pago</th>
                                        <th className="px-4 py-3">Data</th>
                                        <th className="px-4 py-3 text-right">Ações</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border">
                                    {filteredPagamentos.map(pagamento => (
                                        <tr key={pagamento.id} className="transition-colors hover:bg-muted/30">
                                            <td className="px-4 py-3">
                                                <p className="text-sm font-semibold">{pagamento.assinatura?.empresa?.razao_social || '-'}</p>
                                            </td>
                                            <td className="px-4 py-3">
                                                <Badge variant="outline" className="border-transparent bg-primary/10 text-primary">
                                                    {pagamento.plano?.nome || '-'}
                                                </Badge>
                                            </td>
                                            <td className="px-4 py-3">
                                                <Badge variant="outline">
                                                    {getFormaPagamentoLabel(pagamento.forma_pagamento)}
                                                </Badge>
                                            </td>
                                            <td className="px-4 py-3">
                                                <p className="text-sm font-medium">{formatCurrency(pagamento.valor)}</p>
                                                {pagamento.desconto > 0 && (
                                                    <p className="text-xs font-medium text-destructive">-{formatCurrency(pagamento.desconto)}</p>
                                                )}
                                            </td>
                                            <td className="px-4 py-3">
                                                <p className="text-sm font-semibold text-success">{formatCurrency(pagamento.valor_pago)}</p>
                                            </td>
                                            <td className="px-4 py-3">
                                                <p className="text-sm text-muted-foreground">{formatDate(pagamento.data_pagamento)}</p>
                                            </td>
                                            <td className="px-4 py-3 text-right">
                                                <div className="flex justify-end gap-1">
                                                    <Button variant="ghost" size="icon" onClick={() => onEditPagamento(pagamento.id)}>
                                                        <Edit2 size={16} />
                                                    </Button>
                                                    <Button variant="ghost" size="icon" onClick={() => handleDeleteClick(pagamento.id)}>
                                                        <Trash2 size={16} />
                                                    </Button>
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        {filteredPagamentos.length === 0 && (
                            <div className="p-16 text-center">
                                <DollarSign size={48} className="mx-auto mb-4 text-muted-foreground/40" />
                                <p className="text-sm text-muted-foreground">Nenhum pagamento encontrado</p>
                            </div>
                        )}
                    </>
                )}
            </Card>

            {/* Modal de Confirmação */}
            <ConfirmModal
                isOpen={showConfirmModal}
                onClose={() => { setShowConfirmModal(false); setDeleteId(null); }}
                onConfirm={handleDeleteConfirm}
                title="Excluir Pagamento"
                message="Tem certeza que deseja excluir este pagamento? Esta ação não pode ser desfeita."
                confirmText={deleting ? "Excluindo..." : "Excluir"}
                type="danger"
            />
        </div>
    );
};

export default PagamentosPage;
