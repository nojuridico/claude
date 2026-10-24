import React, { useState, useEffect } from 'react';
import { Shield, Plus, Search, Trash2, Edit, Users, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import { Card, CardContent } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface Habilidade {
    id: number;
    nome: string;
    slug: string;
    modulo: string;
}

interface Grupo {
    id: number;
    nome: string;
    descricao?: string;
    ativo: boolean;
    habilidades: Habilidade[];
    users_count?: number;
}

interface GruposPageProps {
    onNavigate?: (view: string, params?: Record<string, unknown>) => void;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const GruposPage: React.FC<GruposPageProps> = ({ onNavigate }) => {
    const [grupos, setGrupos] = useState<Grupo[]>([]);
    const [loading, setLoading] = useState(true);
    const [searchTerm, setSearchTerm] = useState('');

    useEffect(() => {
        carregarGrupos();
    }, []);

    const getToken = () => localStorage.getItem('empresa_token');

    const carregarGrupos = async () => {
        setLoading(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/grupos?empresa_id=${empresaAtiva.id}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setGrupos(data);
            }
        } catch (error) {
            console.error('Erro ao carregar grupos:', error);
            toast.error('Erro ao carregar grupos');
        } finally {
            setLoading(false);
        }
    };

    const handleNovoGrupo = () => {
        if (onNavigate) {
            onNavigate('grupo_form', { grupoId: null });
        }
    };

    const handleEditarGrupo = (grupoId: number) => {
        if (onNavigate) {
            onNavigate('grupo_form', { grupoId });
        }
    };

    const handleDelete = async (id: number) => {
        if (!confirm('Tem certeza que deseja excluir este grupo?')) return;

        try {
            const response = await fetch(`${API_URL}/empresa/grupos/${id}`, {
                method: 'DELETE',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            const data = await response.json();

            if (response.ok) {
                carregarGrupos();
                toast.success('Grupo excluído com sucesso!');
            } else {
                toast.error(data.message || 'Erro ao excluir grupo');
            }
        } catch (error) {
            console.error('Erro ao excluir grupo:', error);
            toast.error('Erro de conexão ao excluir grupo');
        }
    };

    const gruposFiltrados = grupos.filter(g =>
        g.nome.toLowerCase().includes(searchTerm.toLowerCase())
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
                title="Gerenciar Grupos"
                description="Gerencie os grupos de permissões da sua empresa"
                actions={
                    <Button onClick={handleNovoGrupo}>
                        <Plus className="mr-2 size-4" />
                        Novo Grupo
                    </Button>
                }
            />

            {/* Search */}
            <div className="flex items-center gap-2 rounded-md border border-border bg-card px-3">
                <Search className="size-4 shrink-0 text-muted-foreground" />
                <input
                    type="text"
                    placeholder="Buscar grupos..."
                    value={searchTerm}
                    onChange={e => setSearchTerm(e.target.value)}
                    className="h-11 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                />
            </div>

            {/* Lista de Grupos */}
            <div className="grid gap-3">
                {gruposFiltrados.length === 0 ? (
                    <Card className="shadow-none">
                        <CardContent className="p-12 text-center">
                            <Shield className="mx-auto mb-4 text-muted-foreground/40" size={48} />
                            <p className="font-medium text-foreground">Nenhum grupo encontrado</p>
                            <p className="mt-1 text-sm text-muted-foreground">Crie um novo grupo para começar</p>
                        </CardContent>
                    </Card>
                ) : (
                    gruposFiltrados.map(grupo => (
                        <Card key={grupo.id} className="shadow-none transition-shadow hover:shadow-sm">
                            <CardContent className="flex items-start justify-between p-5">
                                <div className="flex-1">
                                    <div className="flex items-center gap-3">
                                        <h3 className="text-base font-semibold">{grupo.nome}</h3>
                                        <Badge
                                            variant="outline"
                                            className={cn(
                                                'text-[9px] font-semibold uppercase',
                                                grupo.ativo ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'text-muted-foreground'
                                            )}
                                        >
                                            {grupo.ativo ? 'Ativo' : 'Inativo'}
                                        </Badge>
                                    </div>
                                    {grupo.descricao && (
                                        <p className="mt-1 text-sm text-muted-foreground">{grupo.descricao}</p>
                                    )}
                                    <div className="mt-3 flex items-center gap-4">
                                        <span className="flex items-center gap-1 text-xs text-muted-foreground">
                                            <Users size={14} />
                                            {grupo.users_count || 0} usuários
                                        </span>
                                        <span className="text-xs text-muted-foreground">
                                            {grupo.habilidades?.length || 0} permissões
                                        </span>
                                    </div>
                                </div>
                                <div className="flex items-center gap-1">
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="size-8 text-muted-foreground"
                                        onClick={() => handleEditarGrupo(grupo.id)}
                                        aria-label="Editar grupo"
                                    >
                                        <Edit size={16} />
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="size-8 text-muted-foreground hover:text-destructive"
                                        onClick={() => handleDelete(grupo.id)}
                                        aria-label="Excluir grupo"
                                    >
                                        <Trash2 size={16} />
                                    </Button>
                                </div>
                            </CardContent>
                        </Card>
                    ))
                )}
            </div>
        </div>
    );
};

export default GruposPage;
