import React, { useState } from 'react';
import { Lock, Mail, Loader2, AlertCircle, Building2 } from 'lucide-react';
import { useAuth } from '../components/AuthContext';

const LoginPage: React.FC = () => {
  const { login } = useAuth();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);

  const logoUrl = "https://i.ibb.co/Mx61P9pB/PNG022-2.png";

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    setLoading(true);

    const result = await login(email, password);

    if (result.success && result.redirectTo) {
      window.location.href = result.redirectTo;
    } else {
      setError(result.error || 'Erro ao fazer login');
      setLoading(false);
    }
  };

  return (
    <div className="min-h-screen flex flex-col items-center justify-center bg-gray-50 p-6">
      <div className="w-full max-w-lg text-center">
        <div className="mb-6">
          <img
            src={logoUrl}
            alt="SaaS Advogados"
            className="h-16 w-auto mx-auto object-contain transition-all hover:scale-105"
          />
        </div>
        <p className="text-gray-400 font-black text-[10px] tracking-[0.4em] uppercase mb-10">
          SISTEMA DE GESTÃO PARA ADVOGADOS
        </p>

        <div className="bg-white p-12 rounded-[3rem] shadow-2xl border border-gray-100 w-full animate-fadeIn">
          <div className="flex justify-center mb-6">
            <div className="p-4 bg-primary/10 rounded-2xl text-primary">
              <Building2 size={32} />
            </div>
          </div>
          <h2 className="text-2xl font-black text-gray-800 mb-2 text-center tracking-tight uppercase">Acesse sua conta</h2>
          <p className="text-gray-400 text-xs font-bold mb-10 uppercase tracking-widest">Painel Administrativo</p>

          <form onSubmit={handleSubmit} className="space-y-6">
            {error && (
              <div className="bg-red-50 text-red-600 p-4 rounded-xl text-[11px] font-bold flex items-center gap-3 animate-fadeIn">
                <AlertCircle size={18} /> {error}
              </div>
            )}

            <div className="text-left space-y-2">
              <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest px-1 flex items-center gap-2">
                <Mail size={12} /> E-Mail
              </label>
              <input
                type="email"
                required
                className="w-full px-6 py-4 bg-gray-50 border-2 border-transparent focus:border-primary focus:bg-white rounded-2xl outline-none transition-all font-bold text-gray-700 text-sm"
                placeholder="seu@email.com"
                value={email}
                onChange={e => setEmail(e.target.value)}
              />
            </div>

            <div className="text-left space-y-2">
              <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest px-1 flex items-center gap-2">
                <Lock size={12} /> Senha
              </label>
              <input
                type="password"
                required
                className="w-full px-6 py-4 bg-gray-50 border-2 border-transparent focus:border-primary focus:bg-white rounded-2xl outline-none transition-all font-bold text-gray-700 text-sm"
                placeholder="••••••••"
                value={password}
                onChange={e => setPassword(e.target.value)}
              />
            </div>

            <button
              type="submit"
              disabled={loading}
              className="w-full bg-primary text-white py-5 rounded-2xl font-black text-[11px] uppercase tracking-[0.25em] shadow-xl hover:bg-blue-800 transition-all flex items-center justify-center gap-3 active:scale-95 disabled:opacity-70"
            >
              {loading ? <Loader2 className="animate-spin" size={20} /> : 'Acessar Plataforma'}
            </button>
          </form>

          <div className="mt-8 pt-6 border-t border-gray-100">
            <p className="text-[10px] text-gray-400 font-bold">
              <span className="text-gray-300">Admin:</span> admin@sistema.com / 123456
            </p>
          </div>
        </div>
      </div>
    </div>
  );
};

export default LoginPage;
