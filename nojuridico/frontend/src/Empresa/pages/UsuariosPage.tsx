import React, { useState, useEffect } from 'react';
import { Users, Plus, Search, Trash2, Edit, Shield, Crown, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import { Card, CardContent } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface Usuario {
    id: number;
    user_id: number;
    name: string;
    email: string;
    grupo_id: number | null;
    grupo_nome: string;
    is_owner: boolean;
    ativo: boolean;
    created_at: string;
}

interface UsuariosPageProps {
    onNavigate?: (view: string, params?: Record<string, unknown>) => void;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const UsuariosPage: React.FC<UsuariosPageProps> = ({ onNavigate }) => {
    const [usuarios, setUsuarios] = useState<Usuario[]>([]);
    const [loading, setLoading] = useState(true);
    const [searchTerm, setSearchTerm] = useState('');

    useEffect(() => {
        carregarUsuarios();
    }, []);

    const getToken = () => localStorage.getItem('empresa_token');

    const carregarUsuarios = async () => {
        setLoading(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/usuarios?empresa_id=${empresaAtiva.id}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setUsuarios(data.usuarios || data || []);
            } else {
                const errorData = await response.json();
                toast.error(errorData.message || 'Erro ao carregar usuários');
            }
        } catch (error) {
            console.error('Erro ao carregar usuários:', error);
            toast.error('Erro de conexão');
        } finally {
            setLoading(false);
        }
    };

    const handleNovoUsuario = () => {
        if (onNavigate) {
            onNavigate('usuario_form', { usuarioId: null });
        }
    };

    const handleEditarUsuario = (usuarioId: number) => {
        if (onNavigate) {
            onNavigate('usuario_form', { usuarioId });
        }
    };

    const handleDelete = async (id: number) => {
        if (!confirm('Tem certeza que deseja remover este usuário?')) return;

        try {
            const response = await fetch(`${API_URL}/empresa/usuarios/${id}`, {
                method: 'DELETE',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            const data = await response.json();

            if (response.ok) {
                carregarUsuarios();
                toast.success('Usuário removido com sucesso!');
            } else {
                toast.error(data.message || 'Erro ao remover usuário');
            }
        } catch (error) {
            console.error('Erro ao excluir usuário:', error);
            toast.error('Erro de conexão');
        }
    };

    const usuariosFiltrados = usuarios.filter(u =>
        u.name.toLowerCase().includes(searchTerm.toLowerCase()) ||
        u.email.toLowerCase().includes(searchTerm.toLowerCase())
    );

    if (loading) {
        return (
            <div className="flex items-center justify-center h-64">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                title="Gerenciar Usuários"
                description="Gerencie os usuários da sua empresa"
                actions={
                    <Button onClick={handleNovoUsuario}>
                        <Plus className="mr-2 size-4" />
                        Novo Usuário
                    </Button>
                }
            />

            {/* Search */}
            <div className="flex items-center gap-2 rounded-md border border-border bg-card px-3">
                <Search className="size-4 shrink-0 text-muted-foreground" />
                <input
                    type="text"
                    placeholder="Buscar por nome ou email..."
                    value={searchTerm}
                    onChange={e => setSearchTerm(e.target.value)}
                    className="h-11 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                />
            </div>

            {/* Lista de Usuários */}
            <Card className="shadow-none overflow-hidden py-0">
                {usuariosFiltrados.length === 0 ? (
                    <div className="p-12 text-center">
                        <Users className="mx-auto mb-4 text-muted-foreground/40" size={48} />
                        <p className="font-medium text-foreground">Nenhum usuário encontrado</p>
                        <p className="mt-1 text-sm text-muted-foreground">Adicione um novo usuário para começar</p>
                    </div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left">
                            <thead className="border-b bg-muted/30 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">
                                <tr>
                                    <th className="px-4 py-3 whitespace-nowrap">Usuário</th>
                                    <th className="px-4 py-3 whitespace-nowrap">Grupo</th>
                                    <th className="px-4 py-3 whitespace-nowrap">Perfil</th>
                                    <th className="px-4 py-3 whitespace-nowrap">Status</th>
                                    <th className="px-4 py-3 text-right whitespace-nowrap">Ações</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border">
                                {usuariosFiltrados.map(usuario => (
                                    <tr key={usuario.id} className="hover:bg-muted/30 transition-colors">
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <div>
                                                <p className="text-sm font-semibold">{usuario.name}</p>
                                                <p className="text-xs text-muted-foreground">{usuario.email}</p>
                                            </div>
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <span className="flex items-center gap-2 text-sm text-muted-foreground">
                                                <Shield size={14} />
                                                {usuario.grupo_nome}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            {usuario.is_owner ? (
                                                <span className="flex items-center gap-1 text-xs font-semibold text-amber-600">
                                                    <Crown size={12} />
                                                    Proprietário
                                                </span>
                                            ) : (
                                                <span className="text-xs text-muted-foreground">Colaborador</span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <Badge
                                                variant="outline"
                                                className={cn(
                                                    'text-[9px] font-semibold uppercase',
                                                    usuario.ativo ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'text-muted-foreground'
                                                )}
                                            >
                                                {usuario.ativo ? 'Ativo' : 'Inativo'}
                                            </Badge>
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <div className="flex items-center justify-end gap-1">
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    className="size-8 text-muted-foreground"
                                                    onClick={() => handleEditarUsuario(usuario.id)}
                                                    aria-label="Editar usuário"
                                                >
                                                    <Edit size={16} />
                                                </Button>
                                                {!usuario.is_owner && (
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-8 text-muted-foreground hover:text-destructive"
                                                        onClick={() => handleDelete(usuario.id)}
                                                        aria-label="Remover usuário"
                                                    >
                                                        <Trash2 size={16} />
                                                    </Button>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </Card>
        </div>
    );
};

export default UsuariosPage;
