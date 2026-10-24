import React, { useState } from 'react';
import { User, Mail, Lock, Save, Loader2, Eye, EyeOff, ArrowLeft } from 'lucide-react';
import { authService } from '../services/api';
import { useToast } from '../components/ToastProvider';
import { useAuth } from '../components/AuthContext';

interface PerfilPageProps {
    onBack: () => void;
}

const PerfilPage: React.FC<PerfilPageProps> = ({ onBack }) => {
    const toast = useToast();
    const { user, refreshUser } = useAuth();
    const [saving, setSaving] = useState(false);
    const [showCurrentPassword, setShowCurrentPassword] = useState(false);
    const [showNewPassword, setShowNewPassword] = useState(false);

    const [form, setForm] = useState({
        name: user?.name || '',
        email: user?.email || '',
        current_password: '',
        new_password: '',
        new_password_confirmation: '',
    });

    const handleUpdateProfile = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!form.name.trim()) {
            toast.error('Erro', 'Nome é obrigatório');
            return;
        }

        setSaving(true);
        try {
            await authService.updateProfile({
                name: form.name,
                email: form.email,
            });
            toast.success('Sucesso', 'Perfil atualizado com sucesso');
            if (refreshUser) refreshUser();
        } catch (error: any) {
            toast.error('Erro', error.response?.data?.message || 'Erro ao atualizar perfil');
        } finally {
            setSaving(false);
        }
    };

    const handleUpdatePassword = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!form.current_password || !form.new_password) {
            toast.error('Erro', 'Preencha todos os campos de senha');
            return;
        }
        if (form.new_password !== form.new_password_confirmation) {
            toast.error('Erro', 'As senhas não coincidem');
            return;
        }
        if (form.new_password.length < 6) {
            toast.error('Erro', 'A nova senha deve ter no mínimo 6 caracteres');
            return;
        }

        setSaving(true);
        try {
            await authService.updatePassword({
                current_password: form.current_password,
                password: form.new_password,
                password_confirmation: form.new_password_confirmation,
            });
            toast.success('Sucesso', 'Senha alterada com sucesso');
            setForm({ ...form, current_password: '', new_password: '', new_password_confirmation: '' });
        } catch (error: any) {
            toast.error('Erro', error.response?.data?.message || 'Erro ao alterar senha');
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className="space-y-6 animate-fadeIn">
            {/* Header */}
            <div className="flex items-center gap-4">
                <button onClick={onBack} className="p-2 hover:bg-gray-100 rounded-xl transition-all">
                    <ArrowLeft size={24} className="text-gray-400" />
                </button>
                <div className="flex items-center gap-3">
                    <div className="p-3 bg-primary/10 rounded-xl text-primary">
                        <User size={24} />
                    </div>
                    <div>
                        <h2 className="nj-display text-3xl font-bold text-ink">Meu Perfil</h2>
                        <p className="text-[#666] text-sm mt-1">Gerencie suas informações pessoais</p>
                    </div>
                </div>
            </div>

            {/* Informações Pessoais */}
            <form onSubmit={handleUpdateProfile} className="bg-white rounded-[2rem] border border-gray-100 shadow-xl p-8 space-y-6">
                <h3 className="font-black text-gray-700 uppercase text-sm tracking-widest flex items-center gap-2">
                    <User size={18} className="text-primary" />
                    Informações Pessoais
                </h3>

                <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div>
                        <label className="block text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2">Nome</label>
                        <input
                            type="text"
                            value={form.name}
                            onChange={(e) => setForm({ ...form, name: e.target.value })}
                            className="w-full px-4 py-3 border-2 border-gray-100 rounded-xl focus:border-primary outline-none font-bold"
                            placeholder="Seu nome"
                        />
                    </div>

                    <div>
                        <label className="block text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2">E-mail</label>
                        <div className="relative">
                            <Mail size={18} className="absolute left-4 top-1/2 -translate-y-1/2 text-gray-400" />
                            <input
                                type="email"
                                value={form.email}
                                onChange={(e) => setForm({ ...form, email: e.target.value })}
                                className="w-full pl-11 pr-4 py-3 border-2 border-gray-100 rounded-xl focus:border-primary outline-none font-bold"
                                placeholder="email@exemplo.com"
                            />
                        </div>
                    </div>
                </div>

                <div className="flex justify-end pt-4 border-t border-gray-100">
                    <button
                        type="submit"
                        disabled={saving}
                        className="px-8 py-3 bg-primary text-primary-foreground font-black text-[10px] uppercase tracking-widest rounded-xl hover:bg-primary/90 shadow-lg transition-all disabled:opacity-50 flex items-center gap-2"
                    >
                        {saving ? <Loader2 size={18} className="animate-spin" /> : <Save size={18} />}
                        Salvar Alterações
                    </button>
                </div>
            </form>

            {/* Alterar Senha */}
            <form onSubmit={handleUpdatePassword} className="bg-white rounded-[2rem] border border-gray-100 shadow-xl p-8 space-y-6">
                <h3 className="font-black text-gray-700 uppercase text-sm tracking-widest flex items-center gap-2">
                    <Lock size={18} className="text-primary" />
                    Alterar Senha
                </h3>

                <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
                    <div>
                        <label className="block text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2">Senha Atual</label>
                        <div className="relative">
                            <input
                                type={showCurrentPassword ? 'text' : 'password'}
                                value={form.current_password}
                                onChange={(e) => setForm({ ...form, current_password: e.target.value })}
                                className="w-full px-4 py-3 pr-12 border-2 border-gray-100 rounded-xl focus:border-primary outline-none font-bold"
                                placeholder="••••••••"
                            />
                            <button
                                type="button"
                                onClick={() => setShowCurrentPassword(!showCurrentPassword)}
                                className="absolute right-4 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600"
                            >
                                {showCurrentPassword ? <EyeOff size={18} /> : <Eye size={18} />}
                            </button>
                        </div>
                    </div>

                    <div>
                        <label className="block text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2">Nova Senha</label>
                        <div className="relative">
                            <input
                                type={showNewPassword ? 'text' : 'password'}
                                value={form.new_password}
                                onChange={(e) => setForm({ ...form, new_password: e.target.value })}
                                className="w-full px-4 py-3 pr-12 border-2 border-gray-100 rounded-xl focus:border-primary outline-none font-bold"
                                placeholder="••••••••"
                            />
                            <button
                                type="button"
                                onClick={() => setShowNewPassword(!showNewPassword)}
                                className="absolute right-4 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600"
                            >
                                {showNewPassword ? <EyeOff size={18} /> : <Eye size={18} />}
                            </button>
                        </div>
                    </div>

                    <div>
                        <label className="block text-[10px] font-black text-gray-400 uppercase tracking-widest mb-2">Confirmar Nova Senha</label>
                        <input
                            type="password"
                            value={form.new_password_confirmation}
                            onChange={(e) => setForm({ ...form, new_password_confirmation: e.target.value })}
                            className="w-full px-4 py-3 border-2 border-gray-100 rounded-xl focus:border-primary outline-none font-bold"
                            placeholder="••••••••"
                        />
                    </div>
                </div>

                <div className="flex justify-end pt-4 border-t border-gray-100">
                    <button
                        type="submit"
                        disabled={saving}
                        className="px-8 py-3 bg-primary text-primary-foreground font-black text-[10px] uppercase tracking-widest rounded-xl hover:bg-primary/90 shadow-lg transition-all disabled:opacity-50 flex items-center gap-2"
                    >
                        {saving ? <Loader2 size={18} className="animate-spin" /> : <Lock size={18} />}
                        Alterar Senha
                    </button>
                </div>
            </form>
        </div>
    );
};

export default PerfilPage;
