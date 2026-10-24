
import React, { useState } from 'react';
import {
  LayoutDashboard,
  Users,
  FileText,
  Archive,
  LogOut,
  UserCog,
  ShieldCheck,
  FileBadge,
  MessageSquare,
  ChevronDown,
  ChevronRight,
  PlusCircle,
  FolderOpen,
  Inbox,
  AlertTriangle,
  Shield
} from 'lucide-react';
import { UserProfile } from '../types';

interface SidebarProps {
  activeTab: string;
  setActiveTab: (tab: string) => void;
  userProfile: UserProfile;
  onLogout?: () => void;
  podeAcessar?: (modulo: string, acao?: string) => boolean;
  isOwner?: boolean;
}

const Sidebar: React.FC<SidebarProps> = ({ activeTab, setActiveTab, userProfile, onLogout, podeAcessar, isOwner }) => {
  const [isContractsOpen, setIsContractsOpen] = useState(true);

  const logoUrl = "https://i.ibb.co/QvJgfvzz/PNG023-5.png";
  const isSubItemActive = (ids: string[]) => ids.includes(activeTab);

  // Helper para verificar permissão - owners têm acesso total
  const temPermissao = (modulo: string): boolean => {
    if (isOwner) return true;
    if (!podeAcessar) return true; // Se não foi passada função, libera acesso (compatibilidade)
    return podeAcessar(modulo);
  };

  // Perfil Advogado: Dashboard e Atendimentos
  if (userProfile === UserProfile.LAWYER) {
    return (
      <aside className="w-64 bg-primary text-white flex flex-col h-screen sticky top-0 shadow-xl select-none no-print">
        <div className="p-8 pb-12 flex items-center justify-start">
          <div className="flex items-center cursor-pointer transition-transform active:scale-95 hover:opacity-90" onClick={() => setActiveTab('dashboard')}>
            <img src={logoUrl} alt="nojurídico" className="h-10 w-auto object-contain" />
          </div>
        </div>
        <nav className="flex-1 px-4 space-y-2">
          <div className="mb-4 px-5">
            <p className="text-[8px] font-black text-blue-300/50 tracking-[0.3em] uppercase">Módulo do Advogado</p>
          </div>
          <button
            onClick={() => setActiveTab('dashboard')}
            className={`w-full flex items-center gap-3 px-5 py-3.5 rounded-xl transition-all duration-200 tracking-[0.15em] text-[10px] font-black ${activeTab === 'dashboard' ? 'bg-white text-primary' : 'hover:bg-blue-800 text-blue-100 opacity-70'}`}
          >
            <LayoutDashboard size={16} /> <span>DASHBOARD</span>
          </button>
          <button
            onClick={() => setActiveTab('lawyer_tickets')}
            className={`w-full flex items-center gap-3 px-5 py-3.5 rounded-xl transition-all duration-200 tracking-[0.15em] text-[10px] font-black ${activeTab === 'lawyer_tickets' ? 'bg-white text-primary' : 'hover:bg-blue-800 text-blue-100 opacity-70'}`}
          >
            <Inbox size={16} /> <span>ATENDIMENTOS</span>
          </button>
        </nav>
        <div className="p-6 border-t border-blue-900/40">
          <div className="bg-blue-800/30 p-4 rounded-2xl mb-4">
            <p className="text-[8px] font-black text-blue-200 uppercase tracking-widest mb-1">Perfil Logado</p>
            <p className="text-[10px] font-black text-white uppercase tracking-tighter truncate">ADVOGADO</p>
          </div>
          <button onClick={onLogout} className="w-full flex items-center gap-3 px-5 py-3 text-blue-300 hover:text-white transition-all group rounded-xl hover:bg-white/5"><LogOut size={18} /><span className="text-[10px] font-black uppercase tracking-[0.2em]">Encerrar Sessão</span></button>
        </div>
      </aside>
    );
  }

  // Perfil Admin e Comum
  const menuItems = [
    { id: 'dashboard', label: 'DASHBOARD', icon: LayoutDashboard, modulo: null }, // Dashboard sempre visível
    { id: 'parties', label: 'PARTES', icon: Users, modulo: 'partes' },
    { id: 'proxies', label: 'PROCURAÇÕES', icon: FileBadge, modulo: 'procuracoes' },
    { id: 'compliance', label: 'CERTIDÕES', icon: ShieldCheck, modulo: 'certidoes' },
    { id: 'declared_risks', label: 'RISCOS', icon: AlertTriangle, modulo: 'riscos' },
    { id: 'grupos', label: 'GRUPOS', icon: Shield, modulo: 'grupos' },
  ];

  // Filtra menu items baseado nas permissões
  const menuItemsFiltrados = menuItems.filter(item =>
    item.modulo === null || temPermissao(item.modulo)
  );

  // Verifica se tem acesso a algum item do submenu Contratos
  const temAcessoContratos = temPermissao('contratos') || temPermissao('arquivos_digitais') || temPermissao('modelos');

  return (
    <aside className="w-64 bg-primary text-white flex flex-col h-screen sticky top-0 shadow-xl select-none no-print">
      <div className="p-8 pb-12 flex items-center justify-start">
        <div className="flex items-center cursor-pointer transition-transform active:scale-95 hover:opacity-90" onClick={() => setActiveTab('dashboard')}>
          <img src={logoUrl} alt="nojurídico" className="h-10 w-auto object-contain" />
        </div>
      </div>
      <nav className="flex-1 px-4 space-y-1 overflow-y-auto custom-scrollbar">
        <div className="mb-4 px-5"><p className="text-[8px] font-black text-blue-300/50 tracking-[0.3em] uppercase">Menu Principal</p></div>
        {menuItemsFiltrados.map((item) => (
          <button key={item.id} onClick={() => setActiveTab(item.id)} className={`w-full flex items-center gap-3 px-5 py-3.5 rounded-xl transition-all duration-200 tracking-[0.15em] text-[10px] font-black ${activeTab === item.id ? 'bg-white text-primary shadow-lg scale-[1.03]' : 'hover:bg-blue-800 text-blue-100 opacity-70 hover:opacity-100'}`}>
            <item.icon size={16} className={activeTab === item.id ? 'text-primary' : 'text-blue-300'} />
            <span>{item.label}</span>
          </button>
        ))}
        {temAcessoContratos && (
          <div className="pt-2">
            <button onClick={() => setIsContractsOpen(!isContractsOpen)} className={`w-full flex items-center justify-between px-5 py-3.5 rounded-xl transition-all duration-200 tracking-[0.15em] text-[10px] font-black ${isSubItemActive(['documents', 'generate', 'templates']) ? 'text-white' : 'text-blue-100 opacity-70 hover:opacity-100 hover:bg-blue-800'}`}>
              <div className="flex items-center gap-3"><Archive size={16} className="text-blue-300" /><span>CONTRATOS</span></div>
              {isContractsOpen ? <ChevronDown size={14} /> : <ChevronRight size={14} />}
            </button>
            {isContractsOpen && (
              <div className="mt-1 ml-4 space-y-1 animate-fadeIn">
                {temPermissao('contratos') && (
                  <button onClick={() => setActiveTab('generate')} className={`w-full flex items-center gap-3 px-5 py-3 rounded-xl transition-all text-[9px] font-black tracking-widest ${activeTab === 'generate' ? 'bg-white/10 text-white' : 'text-blue-200/60 hover:text-white hover:bg-white/5'}`}><PlusCircle size={14} /><span>GERAR NOVO</span></button>
                )}
                {temPermissao('arquivos_digitais') && (
                  <button onClick={() => setActiveTab('documents')} className={`w-full flex items-center gap-3 px-5 py-3 rounded-xl transition-all text-[9px] font-black tracking-widest ${activeTab === 'documents' ? 'bg-white/10 text-white' : 'text-blue-200/60 hover:text-white hover:bg-white/5'}`}><FolderOpen size={14} /><span>ARQUIVO DIGITAL</span></button>
                )}
                {temPermissao('modelos') && (
                  <button onClick={() => setActiveTab('templates')} className={`w-full flex items-center gap-3 px-5 py-3 rounded-xl transition-all text-[9px] font-black tracking-widest ${activeTab === 'templates' ? 'bg-white/10 text-white' : 'text-blue-200/60 hover:text-white hover:bg-white/5'}`}><FileText size={14} /><span>MODELOS</span></button>
                )}
              </div>
            )}
          </div>
        )}
        <button onClick={() => setActiveTab('tickets')} className={`w-full flex items-center gap-3 px-5 py-3.5 rounded-xl transition-all duration-200 tracking-[0.15em] text-[10px] font-black ${activeTab === 'tickets' ? 'bg-white text-primary shadow-lg scale-[1.03]' : 'hover:bg-blue-800 text-blue-100 opacity-70 hover:opacity-100'}`}>
          <MessageSquare size={16} className={activeTab === 'tickets' ? 'text-primary' : 'text-blue-300'} /><span>ATENDIMENTO</span>
        </button>
        {temPermissao('usuarios') && (
          <button onClick={() => setActiveTab('users')} className={`w-full flex items-center gap-3 px-5 py-3.5 rounded-xl transition-all duration-200 tracking-[0.15em] text-[10px] font-black ${activeTab === 'users' ? 'bg-white text-primary shadow-lg scale-[1.03]' : 'hover:bg-blue-800 text-blue-100 opacity-70 hover:opacity-100'}`}>
            <UserCog size={16} className={activeTab === 'users' ? 'text-primary' : 'text-blue-300'} /><span>USUÁRIOS</span>
          </button>
        )}
      </nav>
      <div className="p-6 border-t border-blue-900/40">
        <div className="bg-blue-800/30 p-4 rounded-2xl mb-4 border border-blue-700/30">
          <p className="text-[8px] font-black text-blue-200 uppercase tracking-widest mb-1">Perfil Logado</p>
          <p className="text-[10px] font-black text-white uppercase tracking-tighter truncate">{userProfile === UserProfile.ADMIN ? 'USUÁRIO GESTOR' : 'USUÁRIO COMUM'}</p>
        </div>
        <button onClick={onLogout} className="w-full flex items-center gap-3 px-5 py-3 text-blue-300 hover:text-white transition-all group rounded-xl hover:bg-white/5"><LogOut size={18} /><span className="text-[10px] font-black uppercase tracking-[0.2em]">Encerrar Sessão</span></button>
      </div>
    </aside>
  );
};

export default Sidebar;
