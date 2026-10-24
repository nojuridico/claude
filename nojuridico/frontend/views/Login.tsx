
import React, { useState } from 'react';
import { Lock, Mail, Loader2, AlertCircle, ShieldCheck, User as UserIcon, Check, Briefcase } from 'lucide-react';
import { UserProfile } from '../types';

interface LoginProps {
  onLogin: (email: string, profile: UserProfile, specialties?: string[]) => void;
}

const Login: React.FC<LoginProps> = ({ onLogin }) => {
  const [email, setEmail] = useState('');
  const [pass, setPass] = useState('');
  const [profile, setProfile] = useState<UserProfile>(UserProfile.USER);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');

  const logoUrl = "https://i.ibb.co/Mx61P9pB/PNG022-2.png";

  const handleLogin = (e: React.FormEvent) => {
    e.preventDefault();
    setLoading(true);
    setError('');
    
    setTimeout(() => {
      if (email.includes('@') && pass.length >= 4) {
        // As áreas de atuação agora são definidas pelo gestor no cadastro do usuário
        // Para fins de demonstração neste mock, passamos um array vazio ou pré-definido
        onLogin(email, profile, profile === UserProfile.LAWYER ? ['Contratos', 'Societário'] : undefined);
      } else {
        setError('Credenciais inválidas. Verifique seu e-mail e senha.');
        setLoading(false);
      }
    }, 1200);
  };

  return (
    <div className="min-h-screen flex flex-col items-center justify-center bg-gray-50 p-6">
      <div className="w-full max-w-2xl text-center">
        <div className="mb-6">
          <img 
            src={logoUrl} 
            alt="nojurídico" 
            className="h-16 w-auto mx-auto object-contain transition-all hover:scale-105" 
          />
        </div>
        <p className="text-gray-400 font-black text-[10px] tracking-[0.4em] uppercase mb-10">
          SISTEMA DE GESTÃO JURÍDICO
        </p>

        <div className="bg-white p-12 rounded-[3rem] shadow-2xl border border-gray-100 w-full animate-fadeIn">
          <h2 className="text-3xl font-black text-gray-800 mb-2 text-center tracking-tight uppercase">Acesse sua conta</h2>
          <p className="text-gray-400 text-xs font-bold mb-10 uppercase tracking-widest">Selecione seu perfil de acesso</p>
          
          <form onSubmit={handleLogin} className="space-y-8">
            <div className="grid grid-cols-3 gap-4 mb-6">
              <button 
                type="button"
                onClick={() => setProfile(UserProfile.ADMIN)}
                className={`relative flex flex-col items-center p-6 rounded-[2rem] border-2 transition-all group ${
                  profile === UserProfile.ADMIN ? 'border-primary bg-blue-50/50 shadow-lg' : 'border-gray-100 bg-white'
                }`}
              >
                {profile === UserProfile.ADMIN && <div className="absolute top-3 right-3 bg-primary text-white p-1 rounded-full"><Check size={10} /></div>}
                <ShieldCheck size={24} className={profile === UserProfile.ADMIN ? 'text-primary' : 'text-gray-300'} />
                <span className={`text-[9px] font-black uppercase tracking-widest mt-3 ${profile === UserProfile.ADMIN ? 'text-primary' : 'text-gray-400'}`}>GESTOR</span>
              </button>

              <button 
                type="button"
                onClick={() => setProfile(UserProfile.LAWYER)}
                className={`relative flex flex-col items-center p-6 rounded-[2rem] border-2 transition-all group ${
                  profile === UserProfile.LAWYER ? 'border-primary bg-blue-50/50 shadow-lg' : 'border-gray-100 bg-white'
                }`}
              >
                {profile === UserProfile.LAWYER && <div className="absolute top-3 right-3 bg-primary text-white p-1 rounded-full"><Check size={10} /></div>}
                <Briefcase size={24} className={profile === UserProfile.LAWYER ? 'text-primary' : 'text-gray-300'} />
                <span className={`text-[9px] font-black uppercase tracking-widest mt-3 ${profile === UserProfile.LAWYER ? 'text-primary' : 'text-gray-400'}`}>ADVOGADO</span>
              </button>

              <button 
                type="button"
                onClick={() => setProfile(UserProfile.USER)}
                className={`relative flex flex-col items-center p-6 rounded-[2rem] border-2 transition-all group ${
                  profile === UserProfile.USER ? 'border-primary bg-blue-50/50 shadow-lg' : 'border-gray-100 bg-white'
                }`}
              >
                {profile === UserProfile.USER && <div className="absolute top-3 right-3 bg-primary text-white p-1 rounded-full"><Check size={10} /></div>}
                <UserIcon size={24} className={profile === UserProfile.USER ? 'text-primary' : 'text-gray-300'} />
                <span className={`text-[9px] font-black uppercase tracking-widest mt-3 ${profile === UserProfile.USER ? 'text-primary' : 'text-gray-400'}`}>COMUM</span>
              </button>
            </div>

            {error && (
              <div className="bg-red-50 text-red-600 p-4 rounded-xl text-[11px] font-bold flex items-center gap-3 animate-fadeIn">
                <AlertCircle size={18} /> {error}
              </div>
            )}

            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
              <div className="text-left space-y-2">
                <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest px-1">E-Mail</label>
                <input 
                  type="email" required
                  className="w-full px-6 py-4 bg-gray-50 border-2 border-transparent focus:border-primary focus:bg-white rounded-2xl outline-none transition-all font-bold text-gray-700 text-sm"
                  value={email} onChange={e => setEmail(e.target.value)}
                />
              </div>
              <div className="text-left space-y-2">
                <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest px-1">Senha</label>
                <input 
                  type="password" required
                  className="w-full px-6 py-4 bg-gray-50 border-2 border-transparent focus:border-primary focus:bg-white rounded-2xl outline-none transition-all font-bold text-gray-700 text-sm"
                  value={pass} onChange={e => setPass(e.target.value)}
                />
              </div>
            </div>

            <button 
              type="submit" disabled={loading}
              className="w-full bg-primary text-white py-5 rounded-2xl font-black text-[11px] uppercase tracking-[0.25em] shadow-xl hover:bg-blue-800 transition-all flex items-center justify-center gap-3 active:scale-95 disabled:opacity-70 mt-4"
            >
              {loading ? <Loader2 className="animate-spin" size={20} /> : 'Acessar Plataforma'}
            </button>
          </form>
        </div>
      </div>
    </div>
  );
};

export default Login;
