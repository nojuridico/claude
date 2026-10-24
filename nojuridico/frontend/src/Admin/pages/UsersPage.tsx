import React, { useState, useEffect } from 'react';
import { Plus, Edit2, Trash2, Users, Loader2, Search, Building2, ShieldCheck } from 'lucide-react';
import { userService } from '../services/api';
import ConfirmModal from '../components/ConfirmModal';
import { useToast } from '../components/ToastProvider';
import { Card } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface User {
    id: number;
    name: string;
    email: string;
    tipo: 'admin' | 'empresa';
    ativo: boolean;
    empresas: { id: number; razao_social: string }[];
}

interface UsersPageProps {
    onNewUser: () => void;
    onEditUser: (id: number) => void;
}

const UsersPage: React.FC<UsersPageProps> = ({ onNewUser, onEditUser }) => {
    const toast = useToast();
    const [users, setUsers] = useState<User[]>([]);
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
            const response = await userService.list();
            setUsers(response.data.data || response.data);
        } catch (error) {
            toast.error('Erro ao carregar', 'Não foi possível carregar os usuários');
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
            await userService.delete(deleteId);
            toast.success('Usuário excluído', 'O usuário foi removido com sucesso');
            loadData();
        } catch (error: any) {
            const msg = error.response?.data?.message || 'Não foi possível excluir o usuário';
            toast.error('Erro ao excluir', msg);
        } finally {
            setDeleting(false);
            setShowConfirmModal(false);
            setDeleteId(null);
        }
    };

    const filteredUsers = users.filter(u =>
        u.name.toLowerCase().includes(searchTerm.toLowerCase()) ||
        u.email.toLowerCase().includes(searchTerm.toLowerCase())
    );

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                title="Usuários"
                description="Gerencie os usuários do sistema."
                actions={
                    <Button onClick={onNewUser}>
                        <Plus className="mr-2 size-4" />
                        Novo Usuário
                    </Button>
                }
            />

            {/* Search */}
            <div className="flex min-w-[250px] max-w-md items-center gap-2 rounded-md border border-border bg-card px-3">
                <Search className="size-4 shrink-0 text-muted-foreground" />
                <input
                    type="text"
                    placeholder="Pesquisar por nome ou email..."
                    value={searchTerm}
                    onChange={(e) => setSearchTerm(e.target.value)}
                    className="h-11 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                />
            </div>

            {/* Table */}
            <Card className="shadow-none overflow-hidden py-0">
                {loading ? (
                    <div className="p-16 text-center">
                        <Loader2 size={32} className="mx-auto mb-4 animate-spin text-muted-foreground" />
                        <p className="text-sm text-muted-foreground">Carregando...</p>
                    </div>
                ) : (
                    <>
                        {/* Mobile Cards */}
                        <div className="divide-y divide-border lg:hidden">
                            {filteredUsers.map(user => (
                                <div key={user.id} className={cn('p-4', !user.ativo && 'opacity-60')}>
                                    <div className="mb-2 flex items-start justify-between">
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-semibold">{user.name}</p>
                                            <p className="truncate text-xs text-muted-foreground">{user.email}</p>
                                        </div>
                                        <div className="ml-2 flex shrink-0 gap-1">
                                            {user.tipo === 'admin' ? (
                                                <Badge variant="outline" className="gap-1 text-[9px] font-semibold border-primary/30 bg-primary/10 text-primary">
                                                    <ShieldCheck size={12} /> Admin
                                                </Badge>
                                            ) : (
                                                <Badge variant="outline" className="gap-1 text-[9px] font-semibold">
                                                    <Building2 size={12} /> Empresa
                                                </Badge>
                                            )}
                                        </div>
                                    </div>
                                    {user.empresas.length > 0 && (
                                        <div className="mb-2 flex flex-wrap gap-1">
                                            {user.empresas.slice(0, 2).map(e => (
                                                <span key={e.id} className="inline-flex items-center gap-1 rounded-md bg-primary/10 px-2 py-0.5 text-[10px] font-semibold text-primary">
                                                    <Building2 size={10} /> {e.razao_social}
                                                </span>
                                            ))}
                                            {user.empresas.length > 2 && (
                                                <span className="text-[10px] font-medium text-muted-foreground">
                                                    +{user.empresas.length - 2}
                                                </span>
                                            )}
                                        </div>
                                    )}
                                    <div className="flex items-center justify-between">
                                        <Badge variant="outline" className={cn('text-[9px] font-semibold', user.ativo ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-red-200 bg-red-50 text-red-700')}>
                                            {user.ativo ? 'Ativo' : 'Inativo'}
                                        </Badge>
                                        <div className="flex gap-1">
                                            <Button variant="ghost" size="icon" className="size-8 text-muted-foreground" onClick={() => onEditUser(user.id)}>
                                                <Edit2 size={16} />
                                            </Button>
                                            <Button variant="ghost" size="icon" className="size-8 text-muted-foreground hover:text-destructive" onClick={() => handleDeleteClick(user.id)}>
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
                                        <th className="px-4 py-3">Nome</th>
                                        <th className="px-4 py-3">Email</th>
                                        <th className="px-4 py-3">Tipo</th>
                                        <th className="px-4 py-3">Empresas</th>
                                        <th className="px-4 py-3">Status</th>
                                        <th className="px-4 py-3 text-right">Gestão</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border">
                                    {filteredUsers.map(user => (
                                        <tr key={user.id} className={cn('transition-colors hover:bg-muted/30', !user.ativo && 'opacity-60')}>
                                            <td className="px-4 py-3">
                                                <p className="text-sm font-semibold">{user.name}</p>
                                            </td>
                                            <td className="px-4 py-3">
                                                <p className="text-sm text-muted-foreground">{user.email}</p>
                                            </td>
                                            <td className="px-4 py-3">
                                                {user.tipo === 'admin' ? (
                                                    <Badge variant="outline" className="gap-1 text-[10px] font-semibold border-primary/30 bg-primary/10 text-primary">
                                                        <ShieldCheck size={12} /> Admin
                                                    </Badge>
                                                ) : (
                                                    <Badge variant="outline" className="gap-1 text-[10px] font-semibold">
                                                        <Building2 size={12} /> Empresa
                                                    </Badge>
                                                )}
                                            </td>
                                            <td className="px-4 py-3">
                                                <div className="flex flex-wrap gap-1">
                                                    {user.empresas.length === 0 ? (
                                                        <span className="text-xs text-muted-foreground">-</span>
                                                    ) : (
                                                        <>
                                                            {user.empresas.slice(0, 2).map(e => (
                                                                <span key={e.id} className="rounded-md bg-primary/10 px-2 py-0.5 text-[10px] font-semibold text-primary">
                                                                    {e.razao_social}
                                                                </span>
                                                            ))}
                                                            {user.empresas.length > 2 && (
                                                                <span className="text-[10px] font-medium text-muted-foreground">
                                                                    +{user.empresas.length - 2}
                                                                </span>
                                                            )}
                                                        </>
                                                    )}
                                                </div>
                                            </td>
                                            <td className="px-4 py-3">
                                                <Badge variant="outline" className={cn('text-[9px] font-semibold', user.ativo ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-red-200 bg-red-50 text-red-700')}>
                                                    {user.ativo ? 'Ativo' : 'Inativo'}
                                                </Badge>
                                            </td>
                                            <td className="px-4 py-3 text-right">
                                                <div className="flex justify-end gap-1">
                                                    <Button variant="ghost" size="icon" className="size-8 text-muted-foreground" onClick={() => onEditUser(user.id)}>
                                                        <Edit2 size={16} />
                                                    </Button>
                                                    <Button variant="ghost" size="icon" className="size-8 text-muted-foreground hover:text-destructive" onClick={() => handleDeleteClick(user.id)}>
                                                        <Trash2 size={16} />
                                                    </Button>
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        {filteredUsers.length === 0 && (
                            <div className="p-16 text-center">
                                <Users size={48} className="mx-auto mb-4 text-muted-foreground/40" />
                                <p className="font-medium text-foreground">Nenhum usuário encontrado</p>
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
                title="Excluir Usuário"
                message="Tem certeza que deseja excluir este usuário? Esta ação não pode ser desfeita."
                confirmText={deleting ? "Excluindo..." : "Excluir"}
                type="danger"
            />
        </div>
    );
};

export default UsersPage;
