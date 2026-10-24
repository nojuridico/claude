import React, { useState, useEffect } from 'react';
import { User, Mail, Lock, Save, Loader2, Eye, EyeOff, Bell } from 'lucide-react';
import { toast } from 'sonner';
import { useEmpresaAuth } from '../components/EmpresaAuthContext';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card';
import { PageHeader } from '../../components/shell/PageHeader';
import ExcluirContaCard from '../components/ExcluirContaCard';
import { cn } from '../../lib/utils';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const PerfilPage: React.FC = () => {
    const { user, updateUser } = useEmpresaAuth();
    const [saving, setSaving] = useState(false);

    const [formData, setFormData] = useState({
        name: '',
        email: '',
        current_password: '',
        new_password: '',
        new_password_confirmation: ''
    });

    const [showPasswords, setShowPasswords] = useState({
        current: false,
        new: false,
        confirm: false
    });

    const [temHabilidadeNotificacoes, setTemHabilidadeNotificacoes] = useState(false);
    const [notificacoesAtivas, setNotificacoesAtivas] = useState(true);
    const [carregandoPreferencia, setCarregandoPreferencia] = useState(true);
    const [salvandoPreferencia, setSalvandoPreferencia] = useState(false);

    const getToken = () => localStorage.getItem('empresa_token');

    const getEmpresaId = (): number | null => {
        const empresaAtivaStr = sessionStorage.getItem('empresa_ativa');
        const empresaAtiva = empresaAtivaStr ? JSON.parse(empresaAtivaStr) : null;
        return empresaAtiva?.id ?? null;
    };

    useEffect(() => {
        if (user) {
            setFormData(prev => ({
                ...prev,
                name: user.name || '',
                email: user.email || ''
            }));
        }
    }, [user]);

    useEffect(() => {
        const empresaId = getEmpresaId();
        if (!empresaId) {
            setCarregandoPreferencia(false);
            return;
        }
        fetch(`${API_URL}/empresa/preferencia-notificacoes?empresa_id=${empresaId}`, {
            headers: { 'Authorization': `Bearer ${getToken()}` },
        })
            .then(res => res.ok ? res.json() : null)
            .then(data => {
                if (data) {
                    setTemHabilidadeNotificacoes(!!data.tem_habilidade);
                    setNotificacoesAtivas(!!data.notificacoes_ativas);
                }
            })
            .catch(() => {})
            .finally(() => setCarregandoPreferencia(false));
    }, []);

    const alternarNotificacoes = async () => {
        const empresaId = getEmpresaId();
        if (!empresaId) return;

        const novoValor = !notificacoesAtivas;
        setSalvandoPreferencia(true);
        try {
            const response = await fetch(`${API_URL}/empresa/preferencia-notificacoes`, {
                method: 'PUT',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ empresa_id: empresaId, ativas: novoValor }),
            });
            const data = await response.json();
            if (response.ok) {
                setNotificacoesAtivas(novoValor);
                toast.success(data.message || 'Preferência atualizada');
            } else {
                toast.error(data.message || 'Erro ao atualizar preferência');
            }
        } catch (error) {
            toast.error('Erro de conexão');
        } finally {
            setSalvandoPreferencia(false);
        }
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();

        if (!formData.name.trim()) {
            toast.error('Nome é obrigatório');
            return;
        }

        if (!formData.email.trim()) {
            toast.error('Email é obrigatório');
            return;
        }

        // Se quer alterar senha, valida
        if (formData.new_password) {
            if (!formData.current_password) {
                toast.error('Digite a senha atual para alterar a senha');
                return;
            }
            if (formData.new_password.length < 6) {
                toast.error('Nova senha deve ter pelo menos 6 caracteres');
                return;
            }
            if (formData.new_password !== formData.new_password_confirmation) {
                toast.error('Confirmação de senha não confere');
                return;
            }
        }

        setSaving(true);
        try {
            const payload: Record<string, string> = {
                name: formData.name,
                email: formData.email
            };

            if (formData.new_password) {
                payload.current_password = formData.current_password;
                payload.new_password = formData.new_password;
                payload.new_password_confirmation = formData.new_password_confirmation;
            }

            const response = await fetch(`${API_URL}/empresa/perfil`, {
                method: 'PUT',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify(payload)
            });

            const data = await response.json();

            if (response.ok) {
                toast.success('Perfil atualizado com sucesso!');
                // Atualizar user no contexto e localStorage
                if (data.user) {
                    updateUser(data.user);
                }
            } else {
                toast.error(data.message || 'Erro ao atualizar perfil');
            }
        } catch (error) {
            toast.error('Erro de conexão');
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className="w-full space-y-6">
            {/* Header */}
            <PageHeader title="Meu Perfil" description="Atualize suas informações pessoais" />

            {/* Form */}
            <form onSubmit={handleSubmit}>
                <Card className="shadow-none">
                    <CardHeader>
                        <CardTitle className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Dados Pessoais</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                            {/* Nome */}
                            <div className="space-y-2">
                                <Label htmlFor="perfil-nome">Nome Completo</Label>
                                <div className="relative">
                                    <User size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                                    <Input
                                        id="perfil-nome"
                                        type="text"
                                        value={formData.name}
                                        onChange={e => setFormData({ ...formData, name: e.target.value })}
                                        placeholder="Seu nome"
                                        className="h-11 pl-9"
                                    />
                                </div>
                            </div>

                            {/* Email */}
                            <div className="space-y-2">
                                <Label htmlFor="perfil-email">Email</Label>
                                <div className="relative">
                                    <Mail size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                                    <Input
                                        id="perfil-email"
                                        type="email"
                                        value={formData.email}
                                        onChange={e => setFormData({ ...formData, email: e.target.value })}
                                        placeholder="seu@email.com"
                                        className="h-11 pl-9"
                                    />
                                </div>
                            </div>
                        </div>

                        {/* Divider */}
                        <div className="border-t border-border pt-6">
                            <h3 className="mb-1 text-sm font-semibold">Alterar Senha</h3>
                            <p className="mb-4 text-xs text-muted-foreground">Deixe em branco se não deseja alterar a senha</p>

                            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                                {/* Senha Atual */}
                                <div className="space-y-2">
                                    <Label htmlFor="perfil-senha-atual">Senha Atual</Label>
                                    <div className="relative">
                                        <Lock size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                                        <Input
                                            id="perfil-senha-atual"
                                            type={showPasswords.current ? 'text' : 'password'}
                                            value={formData.current_password}
                                            onChange={e => setFormData({ ...formData, current_password: e.target.value })}
                                            placeholder="••••••••"
                                            className="h-11 pl-9 pr-9"
                                        />
                                        <button
                                            type="button"
                                            onClick={() => setShowPasswords(p => ({ ...p, current: !p.current }))}
                                            className="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                                        >
                                            {showPasswords.current ? <EyeOff size={16} /> : <Eye size={16} />}
                                        </button>
                                    </div>
                                </div>

                                {/* Nova Senha */}
                                <div className="space-y-2">
                                    <Label htmlFor="perfil-senha-nova">Nova Senha</Label>
                                    <div className="relative">
                                        <Lock size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                                        <Input
                                            id="perfil-senha-nova"
                                            type={showPasswords.new ? 'text' : 'password'}
                                            value={formData.new_password}
                                            onChange={e => setFormData({ ...formData, new_password: e.target.value })}
                                            placeholder="••••••••"
                                            className="h-11 pl-9 pr-9"
                                        />
                                        <button
                                            type="button"
                                            onClick={() => setShowPasswords(p => ({ ...p, new: !p.new }))}
                                            className="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                                        >
                                            {showPasswords.new ? <EyeOff size={16} /> : <Eye size={16} />}
                                        </button>
                                    </div>
                                </div>

                                {/* Confirmar Nova Senha */}
                                <div className="space-y-2">
                                    <Label htmlFor="perfil-senha-confirma">Confirmar Senha</Label>
                                    <div className="relative">
                                        <Lock size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                                        <Input
                                            id="perfil-senha-confirma"
                                            type={showPasswords.confirm ? 'text' : 'password'}
                                            value={formData.new_password_confirmation}
                                            onChange={e => setFormData({ ...formData, new_password_confirmation: e.target.value })}
                                            placeholder="••••••••"
                                            className="h-11 pl-9 pr-9"
                                        />
                                        <button
                                            type="button"
                                            onClick={() => setShowPasswords(p => ({ ...p, confirm: !p.confirm }))}
                                            className="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                                        >
                                            {showPasswords.confirm ? <EyeOff size={16} /> : <Eye size={16} />}
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </CardContent>

                    {/* Footer */}
                    <div className="flex justify-end border-t border-border bg-muted/30 px-6 py-4">
                        <Button type="submit" disabled={saving}>
                            {saving ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                            Salvar Alterações
                        </Button>
                    </div>
                </Card>
            </form>

            {/* Preferência de notificações */}
            {!carregandoPreferencia && temHabilidadeNotificacoes && (
                <Card className="shadow-none">
                    <CardContent className="flex items-center justify-between gap-4 py-2">
                        <div className="flex items-center gap-4">
                            <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
                                <Bell size={18} />
                            </div>
                            <div>
                                <h3 className="text-sm font-semibold">Receber alertas e notificações</h3>
                                <p className="mt-0.5 text-xs text-muted-foreground">
                                    Controla se você recebe notificações no sino e por e-mail (obrigações, certidões, procurações, etc.)
                                </p>
                            </div>
                        </div>
                        <label className="relative inline-flex shrink-0 cursor-pointer items-center">
                            <input
                                type="checkbox"
                                checked={notificacoesAtivas}
                                onChange={alternarNotificacoes}
                                disabled={salvandoPreferencia}
                                className="peer sr-only"
                            />
                            <div className="peer h-6 w-11 rounded-full bg-muted transition-colors after:absolute after:start-[2px] after:top-[2px] after:size-5 after:rounded-full after:border after:border-border after:bg-white after:transition-all after:content-[''] peer-checked:bg-primary peer-checked:after:translate-x-full peer-checked:after:border-white peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-primary/20 peer-disabled:opacity-50" />
                        </label>
                    </CardContent>
                </Card>
            )}

            <ExcluirContaCard />
        </div>
    );
};

export default PerfilPage;
