import React, { useState } from 'react';
import { useEmpresaAuth } from '../components/EmpresaAuthContext';
import { Building2, LogIn, Loader2, AlertCircle, Mail, Lock, Eye, EyeOff } from 'lucide-react';

const EmpresaLoginPage: React.FC = () => {
    const { login } = useEmpresaAuth();
    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const [showPassword, setShowPassword] = useState(false);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');

    const logoUrl = "https://i.ibb.co/QvJgfvzz/PNG023-5.png";

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError('');
        setLoading(true);

        const result = await login(email, password);

        if (!result.success) {
            setError(result.message || 'Erro ao fazer login');
        }

        setLoading(false);
    };

    return (
        <div className="min-h-screen flex items-center justify-center bg-gradient-to-br from-primary via-blue-800 to-blue-900 p-4">
            <div className="w-full max-w-md">
                {/* Logo */}
                <div className="text-center mb-8">
                    <img src={logoUrl} alt="NOJURÍDICO" className="h-12 mx-auto mb-4" />
                    <h1 className="text-white font-black text-xl uppercase tracking-[0.2em]">Área da Empresa</h1>
                    <p className="text-blue-200/60 text-xs mt-2">Acesse sua conta para gerenciar documentos</p>
                </div>

                {/* Card de Login */}
                <div className="bg-white p-8 rounded-[2rem] shadow-2xl">
                    <div className="flex items-center gap-3 mb-8">
                        <div className="p-3 bg-primary/10 rounded-xl text-primary">
                            <Building2 size={24} />
                        </div>
                        <div>
                            <h2 className="font-black text-gray-800 uppercase tracking-tight">Login Empresa</h2>
                            <p className="text-xs text-gray-400">Entre com suas credenciais</p>
                        </div>
                    </div>

                    {error && (
                        <div className="mb-6 p-4 bg-red-50 border border-red-100 rounded-xl flex items-center gap-3 text-red-600">
                            <AlertCircle size={18} />
                            <span className="text-sm font-bold">{error}</span>
                        </div>
                    )}

                    <form onSubmit={handleSubmit} className="space-y-5">
                        <div className="space-y-2">
                            <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Email</label>
                            <div className="relative">
                                <Mail size={18} className="absolute left-4 top-1/2 -translate-y-1/2 text-gray-300" />
                                <input
                                    type="email"
                                    required
                                    placeholder="seu@email.com"
                                    className="w-full pl-12 pr-4 py-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold text-gray-700 text-sm outline-none transition-all"
                                    value={email}
                                    onChange={(e) => setEmail(e.target.value)}
                                />
                            </div>
                        </div>

                        <div className="space-y-2">
                            <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Senha</label>
                            <div className="relative">
                                <Lock size={18} className="absolute left-4 top-1/2 -translate-y-1/2 text-gray-300" />
                                <input
                                    type={showPassword ? 'text' : 'password'}
                                    required
                                    placeholder="••••••••"
                                    className="w-full pl-12 pr-12 py-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold text-gray-700 text-sm outline-none transition-all"
                                    value={password}
                                    onChange={(e) => setPassword(e.target.value)}
                                />
                                <button
                                    type="button"
                                    onClick={() => setShowPassword(!showPassword)}
                                    className="absolute right-4 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600"
                                >
                                    {showPassword ? <EyeOff size={18} /> : <Eye size={18} />}
                                </button>
                            </div>
                        </div>

                        <button
                            type="submit"
                            disabled={loading}
                            className="w-full bg-primary text-white py-4 rounded-xl font-black text-xs uppercase tracking-widest flex items-center justify-center gap-3 hover:bg-blue-800 shadow-xl transition-all disabled:opacity-50"
                        >
                            {loading ? <Loader2 size={18} className="animate-spin" /> : <LogIn size={18} />}
                            {loading ? 'Entrando...' : 'Entrar'}
                        </button>
                    </form>

                    <div className="mt-6 pt-6 border-t border-gray-100 text-center">
                        <a href="/admin" className="text-xs text-primary font-bold hover:underline">
                            Acessar painel administrativo →
                        </a>
                    </div>
                </div>

                <p className="text-center text-blue-200/40 text-[10px] mt-6 uppercase tracking-widest">
                    © 2026 NOJURÍDICO - Todos os direitos reservados
                </p>
            </div>
        </div>
    );
};

export default EmpresaLoginPage;
