import React, { useState, useEffect, useRef } from 'react';
import { Loader2, Shield, Eye, EyeOff, ChevronDown, RefreshCw } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface Grupo {
    id: number;
    nome: string;
}

interface UsuarioFormPageProps {
    usuarioId?: number | null;
    onVoltar: () => void;
    onSalvar: () => void;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const UsuarioFormPage: React.FC<UsuarioFormPageProps> = ({ usuarioId, onVoltar, onSalvar }) => {
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [grupos, setGrupos] = useState<Grupo[]>([]);

    // Form states
    const [formName, setFormName] = useState('');
    const [formEmail, setFormEmail] = useState('');
    const [formPassword, setFormPassword] = useState('');
    const [formGrupoId, setFormGrupoId] = useState<number | null>(null);
    const [formIsOwner, setFormIsOwner] = useState(false);
    const [formAtivo, setFormAtivo] = useState(true);
    const [showPassword, setShowPassword] = useState(false);

    // Grupo searchable select
    const [grupoSearch, setGrupoSearch] = useState('');
    const [showGrupoDropdown, setShowGrupoDropdown] = useState(false);
    const grupoDropdownRef = useRef<HTMLDivElement>(null);

    const getToken = () => localStorage.getItem('empresa_token');

    useEffect(() => {
        const init = async () => {
            await carregarGrupos();
            if (usuarioId) {
                await carregarUsuario();
            }
            setLoading(false);
        };
        init();
    }, [usuarioId]);

    // Fechar dropdown ao clicar fora
    useEffect(() => {
        const handleClickOutside = (event: MouseEvent) => {
            if (grupoDropdownRef.current && !grupoDropdownRef.current.contains(event.target as Node)) {
                setShowGrupoDropdown(false);
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    const carregarGrupos = async () => {
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/usuarios-grupos?empresa_id=${empresaAtiva.id}`, {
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
        }
    };

    const carregarUsuario = async () => {
        try {
            const response = await fetch(`${API_URL}/empresa/usuarios/${usuarioId}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setFormName(data.name);
                setFormEmail(data.email);
                setFormGrupoId(data.grupo_id);
                setFormIsOwner(data.is_owner);
                setFormAtivo(data.ativo);
            } else {
                toast.error('Erro ao carregar usuário');
            }
        } catch (error) {
            console.error('Erro ao carregar usuário:', error);
            toast.error('Erro ao carregar usuário');
        }
    };

    const handleSave = async () => {
        if (!formName.trim()) {
            toast.error('Nome é obrigatório');
            return;
        }
        if (!formEmail.trim()) {
            toast.error('Email é obrigatório');
            return;
        }
        if (!usuarioId && !formPassword) {
            toast.error('Senha é obrigatória para novos usuários');
            return;
        }

        setSaving(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const url = usuarioId
                ? `${API_URL}/empresa/usuarios/${usuarioId}`
                : `${API_URL}/empresa/usuarios`;

            const body: Record<string, unknown> = {
                name: formName,
                email: formEmail,
                grupo_id: formGrupoId,
                is_owner: formIsOwner,
                ativo: formAtivo,
                empresa_id: empresaAtiva.id,
            };

            if (formPassword) {
                body.password = formPassword;
            }

            const response = await fetch(url, {
                method: usuarioId ? 'PUT' : 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify(body),
            });

            const data = await response.json();

            if (response.ok) {
                toast.success(data.message || (usuarioId ? 'Usuário atualizado!' : 'Usuário criado!'));
                setTimeout(() => {
                    onSalvar();
                }, 1000);
            } else {
                toast.error(data.message || 'Erro ao salvar usuário');
            }
        } catch (error) {
            console.error('Erro ao salvar usuário:', error);
            toast.error('Erro de conexão');
        } finally {
            setSaving(false);
        }
    };

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                level="section"
                onBack={onVoltar}
                title={usuarioId ? 'Editar Usuário' : 'Novo Usuário'}
                description={usuarioId ? 'Atualize as informações do usuário' : 'Preencha as informações do novo usuário'}
            />

            {/* Form Card */}
            <Card className="shadow-none">
                <CardHeader>
                    <CardTitle className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Dados do Usuário</CardTitle>
                </CardHeader>
                <CardContent className="space-y-4">
                    <div className="grid gap-4 md:grid-cols-2">
                        <div className="space-y-2">
                            <Label htmlFor="usuario-nome">Nome *</Label>
                            <Input
                                id="usuario-nome"
                                type="text"
                                value={formName}
                                onChange={e => setFormName(e.target.value)}
                                placeholder="Nome completo"
                                className="h-11"
                            />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="usuario-email">Email *</Label>
                            <Input
                                id="usuario-email"
                                type="email"
                                value={formEmail}
                                onChange={e => setFormEmail(e.target.value)}
                                placeholder="email@exemplo.com"
                                className="h-11"
                            />
                        </div>
                    </div>

                    <div className="grid gap-4 md:grid-cols-2">
                        <div className="space-y-2">
                            <Label htmlFor="usuario-senha">
                                Senha {usuarioId ? '(deixe vazio para manter)' : '*'}
                            </Label>
                            <div className="relative">
                                <Input
                                    id="usuario-senha"
                                    type={showPassword ? 'text' : 'password'}
                                    value={formPassword}
                                    onChange={e => setFormPassword(e.target.value)}
                                    placeholder="••••••"
                                    className="h-11 pr-20"
                                />
                                <div className="absolute right-2 top-1/2 flex -translate-y-1/2 items-center gap-1">
                                    <button
                                        type="button"
                                        onClick={() => {
                                            const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789!@#$%&*';
                                            let pwd = '';
                                            for (let i = 0; i < 12; i++) pwd += chars.charAt(Math.floor(Math.random() * chars.length));
                                            setFormPassword(pwd);
                                            setShowPassword(true);
                                        }}
                                        className="rounded-md p-1.5 text-primary transition-colors hover:bg-primary/10"
                                        title="Gerar senha aleatória"
                                    >
                                        <RefreshCw size={16} />
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setShowPassword(!showPassword)}
                                        className="rounded-md p-1.5 text-muted-foreground hover:text-foreground"
                                    >
                                        {showPassword ? <EyeOff size={18} /> : <Eye size={18} />}
                                    </button>
                                </div>
                            </div>
                        </div>
                        <div ref={grupoDropdownRef} className="space-y-2">
                            <Label>Grupo de Permissões</Label>
                            <div className="relative">
                                <Shield className="absolute left-3 top-1/2 z-10 -translate-y-1/2 text-muted-foreground" size={16} />
                                <Input
                                    type="text"
                                    value={grupoSearch}
                                    onChange={e => {
                                        setGrupoSearch(e.target.value);
                                        setShowGrupoDropdown(true);
                                    }}
                                    onFocus={() => setShowGrupoDropdown(true)}
                                    placeholder={formGrupoId ? grupos.find(g => g.id === formGrupoId)?.nome : 'Pesquisar grupo...'}
                                    className="h-11 pl-9 pr-9"
                                />
                                <ChevronDown
                                    className={cn('absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground transition-transform', showGrupoDropdown && 'rotate-180')}
                                    size={16}
                                />

                                {showGrupoDropdown && (
                                    <div className="absolute left-0 right-0 top-full z-50 mt-1 max-h-48 overflow-y-auto rounded-lg border border-border bg-card shadow-lg">
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setFormGrupoId(null);
                                                setGrupoSearch('');
                                                setShowGrupoDropdown(false);
                                            }}
                                            className={cn(
                                                'w-full px-4 py-2.5 text-left text-sm transition-colors hover:bg-muted',
                                                formGrupoId === null ? 'font-semibold text-primary' : 'text-muted-foreground'
                                            )}
                                        >
                                            Sem grupo (acesso limitado)
                                        </button>
                                        {grupos
                                            .filter(g => g.nome.toLowerCase().includes(grupoSearch.toLowerCase()))
                                            .map(grupo => (
                                                <button
                                                    key={grupo.id}
                                                    type="button"
                                                    onClick={() => {
                                                        setFormGrupoId(grupo.id);
                                                        setGrupoSearch('');
                                                        setShowGrupoDropdown(false);
                                                    }}
                                                    className={cn(
                                                        'w-full px-4 py-2.5 text-left text-sm transition-colors hover:bg-muted',
                                                        formGrupoId === grupo.id ? 'font-semibold text-primary' : 'text-foreground'
                                                    )}
                                                >
                                                    {grupo.nome}
                                                </button>
                                            ))}
                                        {grupos.filter(g => g.nome.toLowerCase().includes(grupoSearch.toLowerCase())).length === 0 && grupoSearch && (
                                            <div className="px-4 py-2.5 text-sm text-muted-foreground">
                                                Nenhum grupo encontrado
                                            </div>
                                        )}
                                    </div>
                                )}
                            </div>
                            {formGrupoId && (
                                <p className="flex items-center gap-1 text-xs text-primary">
                                    <Shield size={12} />
                                    {grupos.find(g => g.id === formGrupoId)?.nome}
                                </p>
                            )}
                        </div>
                    </div>

                    <div className="flex flex-wrap gap-6 pt-2">
                        <label className="flex items-center gap-2.5 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={formIsOwner}
                                onChange={e => setFormIsOwner(e.target.checked)}
                                className="size-4 rounded border-input text-primary focus:ring-ring"
                            />
                            <span className="text-sm font-medium">Proprietário (acesso total)</span>
                        </label>
                        <label className="flex items-center gap-2.5 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={formAtivo}
                                onChange={e => setFormAtivo(e.target.checked)}
                                className="size-4 rounded border-input text-primary focus:ring-ring"
                            />
                            <span className="text-sm font-medium">Usuário ativo</span>
                        </label>
                    </div>
                </CardContent>

                {/* Footer */}
                <div className="flex justify-end gap-3 border-t border-border bg-muted/30 px-6 py-4">
                    <Button variant="outline" onClick={onVoltar}>
                        Cancelar
                    </Button>
                    <Button
                        onClick={handleSave}
                        disabled={saving || !formName.trim() || !formEmail.trim()}
                    >
                        {saving && <Loader2 size={16} className="animate-spin" />}
                        {usuarioId ? 'Salvar Alterações' : 'Criar Usuário'}
                    </Button>
                </div>
            </Card>
        </div>
    );
};

export default UsuarioFormPage;
