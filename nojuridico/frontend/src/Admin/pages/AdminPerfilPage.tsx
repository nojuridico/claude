import React, { useState, useEffect } from 'react';
import { Save, User, Mail, Lock, Loader2, AlertCircle, Eye, EyeOff, Check } from 'lucide-react';
import { useToast } from '../components/ToastProvider';
import { useAuth } from '../components/AuthContext';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { PageHeader } from '../../components/shell/PageHeader';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface AdminPerfilPageProps {
    onBack: () => void;
}

const AdminPerfilPage: React.FC<AdminPerfilPageProps> = ({ onBack }) => {
    const toast = useToast();
    const { updateUser } = useAuth();
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [mostrarSenhas, setMostrarSenhas] = useState(false);
    const [error, setError] = useState('');

    const [formData, setFormData] = useState({
        name: '',
        email: '',
        subtipo: '',
        senha_atual: '',
        nova_senha: '',
        nova_senha_confirmation: '',
    });

    const getToken = () => localStorage.getItem('admin_token');

    useEffect(() => {
        carregarPerfil();
    }, []);

    const carregarPerfil = async () => {
        setLoading(true);
        try {
            const response = await fetch(`${API_URL}/admin/perfil`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            if (response.ok) {
                const data = await response.json();
                setFormData(prev => ({
                    ...prev,
                    name: data.name || '',
                    email: data.email || '',
                    subtipo: data.subtipo || '',
                }));
            }
        } catch (error) {
            toast.error('Erro', 'Não foi possível carregar os dados do perfil');
        } finally {
            setLoading(false);
        }
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError('');
        setSaving(true);

        try {
            const response = await fetch(`${API_URL}/admin/perfil`, {
                method: 'PUT',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify(formData),
            });

            const data = await response.json();

            if (response.ok) {
                // Atualizar dados da sessão
                updateUser({
                    name: data.user.name,
                    email: data.user.email,
                });

                toast.success('Sucesso', 'Perfil atualizado com sucesso');
                // Limpar campos de senha
                setFormData(prev => ({
                    ...prev,
                    senha_atual: '',
                    nova_senha: '',
                    nova_senha_confirmation: '',
                }));
            } else {
                setError(data.message || 'Erro ao atualizar perfil');
                toast.error('Erro', data.message || 'Erro ao atualizar perfil');
            }
        } catch (error) {
            setError('Erro de conexão');
            toast.error('Erro', 'Erro de conexão com o servidor');
        } finally {
            setSaving(false);
        }
    };

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <div className="text-center">
                    <Loader2 size={32} className="mx-auto mb-4 animate-spin text-muted-foreground" />
                    <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Carregando...</p>
                </div>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                level="section"
                onBack={onBack}
                title="Meu Perfil"
                description="Gerencie suas informações pessoais"
            />

            {/* Form */}
            <form onSubmit={handleSubmit}>
                <Card className="shadow-none">
                    <CardHeader>
                        <CardTitle className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Dados Pessoais</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        {error && (
                            <Alert variant="destructive">
                                <AlertCircle />
                                <AlertDescription>{error}</AlertDescription>
                            </Alert>
                        )}

                        <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="admin-perfil-nome">Nome *</Label>
                                <div className="relative">
                                    <User size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                                    <Input
                                        id="admin-perfil-nome"
                                        type="text"
                                        required
                                        placeholder="Seu nome completo"
                                        className="h-11 pl-9"
                                        value={formData.name}
                                        onChange={e => setFormData({ ...formData, name: e.target.value })}
                                    />
                                </div>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="admin-perfil-email">Email *</Label>
                                <div className="relative">
                                    <Mail size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                                    <Input
                                        id="admin-perfil-email"
                                        type="email"
                                        required
                                        placeholder="seu@email.com"
                                        className="h-11 pl-9"
                                        value={formData.email}
                                        onChange={e => setFormData({ ...formData, email: e.target.value })}
                                    />
                                </div>
                            </div>
                        </div>

                        {/* Alterar Senha */}
                        <div className="border-t border-border pt-6">
                            <div className="mb-1 flex items-center justify-between">
                                <h3 className="text-sm font-semibold">Alterar Senha</h3>
                                <button
                                    type="button"
                                    onClick={() => setMostrarSenhas(!mostrarSenhas)}
                                    className="flex items-center gap-1 text-xs font-medium text-muted-foreground hover:text-primary"
                                >
                                    {mostrarSenhas ? <EyeOff size={12} /> : <Eye size={12} />}
                                    {mostrarSenhas ? 'Ocultar' : 'Mostrar'}
                                </button>
                            </div>
                            <p className="mb-4 text-xs text-muted-foreground">Deixe em branco se não quiser alterar a senha</p>

                            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                                <div className="space-y-2">
                                    <Label htmlFor="admin-perfil-senha-atual">Senha Atual</Label>
                                    <div className="relative">
                                        <Lock size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                                        <Input
                                            id="admin-perfil-senha-atual"
                                            type={mostrarSenhas ? 'text' : 'password'}
                                            placeholder="••••••"
                                            className="h-11 pl-9"
                                            value={formData.senha_atual}
                                            onChange={e => setFormData({ ...formData, senha_atual: e.target.value })}
                                        />
                                    </div>
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="admin-perfil-senha-nova">Nova Senha</Label>
                                    <div className="relative">
                                        <Lock size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                                        <Input
                                            id="admin-perfil-senha-nova"
                                            type={mostrarSenhas ? 'text' : 'password'}
                                            placeholder="••••••"
                                            className="h-11 pl-9"
                                            value={formData.nova_senha}
                                            onChange={e => setFormData({ ...formData, nova_senha: e.target.value })}
                                        />
                                    </div>
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="admin-perfil-senha-confirma">Confirmar Senha</Label>
                                    <div className="relative">
                                        <Lock size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                                        <Input
                                            id="admin-perfil-senha-confirma"
                                            type={mostrarSenhas ? 'text' : 'password'}
                                            placeholder="••••••"
                                            className="h-11 pl-9"
                                            value={formData.nova_senha_confirmation}
                                            onChange={e => setFormData({ ...formData, nova_senha_confirmation: e.target.value })}
                                        />
                                    </div>
                                </div>
                            </div>

                            {formData.nova_senha && formData.nova_senha === formData.nova_senha_confirmation && (
                                <p className="mt-2 flex items-center gap-1 text-xs text-success">
                                    <Check size={14} /> Senhas conferem
                                </p>
                            )}
                            {formData.nova_senha && formData.nova_senha_confirmation && formData.nova_senha !== formData.nova_senha_confirmation && (
                                <p className="mt-2 text-xs text-destructive">As senhas não conferem</p>
                            )}
                        </div>
                    </CardContent>

                    <div className="flex justify-end gap-3 border-t border-border bg-muted/30 px-6 py-4">
                        <Button type="button" variant="outline" onClick={onBack}>
                            Voltar
                        </Button>
                        <Button type="submit" disabled={saving}>
                            {saving ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                            Salvar Alterações
                        </Button>
                    </div>
                </Card>
            </form>
        </div>
    );
};

export default AdminPerfilPage;
