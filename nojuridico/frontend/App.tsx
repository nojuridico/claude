
import React, { useState, useEffect } from 'react';
import Sidebar from './components/Sidebar';
import Dashboard from './views/Dashboard';
import LawyerDashboard from './views/LawyerDashboard';
import Parties from './views/Parties';
import Templates from './views/Templates';
import Archive from './views/Archive';
import Users from './views/Users';
import Login from './views/Login';
import Compliance from './views/Compliance'; 
import Proxies from './views/Proxies';
import Tickets from './views/Tickets';
import GenerateWizard from './views/GenerateWizard';
import AIChat from './components/AIChat';
import DeclaredRisks from './views/DeclaredRisks'; // Novo: Importa o componente de Riscos Declarados
import { UserProfile, User, Party, Template, Document, Folder, Proxy, Certificate } from './types';
import { dbService } from './services/db';
import { mockParties, mockTemplates, mockDocuments, mockCertificates, mockFolders, mockUser } from './services/mockData';
import { Bell, Search, User as UserIcon, Loader2 } from 'lucide-react';

const App: React.FC = () => {
  const [isDbReady, setIsDbReady] = useState(false);
  const [isLoggedIn, setIsLoggedIn] = useState(() => localStorage.getItem('nj_logged') === 'true');
  const [activeTab, setActiveTab] = useState('dashboard');
  const [user, setUser] = useState<User | null>(null);

  const [parties, setParties] = useState<Party[]>([]);
  const [templates, setTemplates] = useState<Template[]>([]);
  const [documents, setDocuments] = useState<Document[]>([]);
  const [folders, setFolders] = useState<Folder[]>([]);
  const [users, setUsers] = useState<User[]>([]);
  const [proxies, setProxies] = useState<Proxy[]>([]);
  const [certificates, setCertificates] = useState<Certificate[]>([]);

  useEffect(() => {
    const init = async () => {
      await dbService.init();
      
      let p = await dbService.getAll<Party>('parties');
      let t = await dbService.getAll<Template>('templates');
      let d = await dbService.getAll<Document>('documents');
      let f = await dbService.getAll<Folder>('folders');
      let u = await dbService.getAll<User>('users');
      let certs = await dbService.getAll<Certificate>('certificates');
      let prx = await dbService.getAll<Proxy>('proxies');

      // Se o banco estiver vazio, semear dados de exemplo
      if (p.length === 0 || t.length === 0 || d.length === 0 || f.length === 0 || certs.length === 0) { // Verifica todas as stores
        // Limpar tudo para garantir um estado limpo
        await Promise.all([
            dbService.clearStore('parties'),
            dbService.clearStore('templates'),
            dbService.clearStore('documents'),
            dbService.clearStore('folders'),
            dbService.clearStore('certificates'),
            dbService.clearStore('proxies'),
            dbService.clearStore('users'),
        ]);

        for (const party of mockParties) await dbService.save('parties', party);
        for (const template of mockTemplates) await dbService.save('templates', template);
        for (const doc of mockDocuments) await dbService.save('documents', doc);
        for (const cert of mockCertificates) await dbService.save('certificates', cert);
        for (const folder of mockFolders) await dbService.save('folders', folder);
        await dbService.save('users', mockUser); // Garante que o usuário mock exista

        // Recarregar após semear
        p = await dbService.getAll<Party>('parties');
        t = await dbService.getAll<Template>('templates');
        d = await dbService.getAll<Document>('documents');
        f = await dbService.getAll<Folder>('folders');
        certs = await dbService.getAll<Certificate>('certificates');
        u = await dbService.getAll<User>('users');
        prx = await dbService.getAll<Proxy>('proxies');
      }

      setParties(p);
      setTemplates(t);
      setDocuments(d.sort((a,b) => b.id.localeCompare(a.id)));
      setFolders(f);
      setProxies(prx);
      setCertificates(certs);
      setUsers(u);
      
      const sessionEmail = localStorage.getItem('nj_user_email');
      const sessionProfile = localStorage.getItem('nj_user_profile') as UserProfile;
      const sessionSpecialties = localStorage.getItem('nj_user_specialties');
      
      if (sessionEmail && sessionProfile) {
        setUser({
          id: 'session-user',
          name: sessionProfile === UserProfile.ADMIN ? 'Usuário Gestor' : sessionProfile === UserProfile.LAWYER ? 'Advogado Parceiro' : 'Usuário Comum',
          email: sessionEmail,
          profile: sessionProfile,
          active: true,
          specialties: sessionSpecialties ? JSON.parse(sessionSpecialties) : undefined
        });
      }
      setIsDbReady(true);
    };
    init();
  }, [activeTab]);

  const handleLogin = (email: string, profile: UserProfile, specialties?: string[]) => {
    const userData: User = {
      id: Date.now().toString(),
      name: profile === UserProfile.ADMIN ? 'Usuário Gestor' : profile === UserProfile.LAWYER ? 'Advogado Parceiro' : 'Usuário Comum',
      email: email,
      profile: profile,
      active: true,
      specialties: specialties
    };
    setUser(userData);
    setIsLoggedIn(true);
    localStorage.setItem('nj_logged', 'true');
    localStorage.setItem('nj_user_email', email);
    localStorage.setItem('nj_user_profile', profile);
    if (specialties) localStorage.setItem('nj_user_specialties', JSON.stringify(specialties));
  };

  const handleLogout = () => {
    setIsLoggedIn(false);
    setUser(null);
    localStorage.removeItem('nj_logged');
    localStorage.removeItem('nj_user_email');
    localStorage.removeItem('nj_user_profile');
    localStorage.removeItem('nj_user_specialties');
  };

  const handleSaveDocument = async (doc: Document) => {
    const docWithMeta = { ...doc, createdBy: user?.name || 'Sistema' };
    await dbService.save('documents', docWithMeta);
    setDocuments(prev => {
      const exists = prev.find(d => d.id === doc.id);
      if (exists) return prev.map(d => d.id === doc.id ? docWithMeta : d);
      return [docWithMeta, ...prev];
    });
    // Não altera activeTab aqui para permitir o controle da navegação no wizard
  };

  const renderContent = () => {
    if (user?.profile === UserProfile.LAWYER) {
      switch (activeTab) {
        case 'dashboard': return <LawyerDashboard user={user} />;
        case 'lawyer_tickets': return <div className="p-10 text-center text-gray-400 font-black uppercase tracking-widest bg-white rounded-[2rem] border border-gray-100 shadow-xl">Área de Atendimentos em Implementação (Recebimento de Chamados)</div>;
        default: return <LawyerDashboard user={user} />;
      }
    }

    switch (activeTab) {
      case 'dashboard': return (
        <Dashboard 
          documents={documents} 
          partiesCount={parties.length} 
          proxies={proxies}
          certificates={certificates}
          onCreateNew={() => setActiveTab('generate')} 
        />
      );
      case 'parties': return <Parties parties={parties} onAddParty={async (p) => { await dbService.save('parties', p); setParties([...parties, p]); }} onUpdateParty={async (p) => { await dbService.save('parties', p); setParties(parties.map(it => it.id === p.id ? p : it)); }} onDeleteParty={async (id) => { await dbService.delete('parties', id); setParties(parties.filter(p => p.id !== id)); }} />;
      case 'proxies': return <Proxies parties={parties} />;
      case 'compliance': return <Compliance />; 
      case 'declared_risks': return <DeclaredRisks documents={documents} onSaveDocument={handleSaveDocument} />; // Novo: Rota para DeclaredRisks
      case 'tickets': return <Tickets />;
      case 'generate': return (
        <GenerateWizard 
          templates={templates}
          parties={parties}
          onComplete={handleSaveDocument}
          onCancel={() => setActiveTab('dashboard')}
        />
      );
      case 'templates': 
        return (user?.profile === UserProfile.ADMIN || user?.profile === UserProfile.USER)
          ? <Templates templates={templates} onSave={async (t) => { await dbService.save('templates', t); setTemplates(prev => prev.find(it => it.id === t.id) ? prev.map(it => it.id === t.id ? t : it) : [t, ...prev]); }} />
          : <Dashboard documents={documents} partiesCount={parties.length} proxies={proxies} certificates={certificates} onCreateNew={() => setActiveTab('generate')} />;
      case 'documents': return (
        <Archive 
          documents={documents} folders={folders} 
          onCreateFolder={() => {}} onDeleteFolder={() => {}} onMoveDocument={() => {}}
          onSaveDocument={handleSaveDocument}
        />
      );
      case 'users': 
        return user?.profile === UserProfile.ADMIN 
          ? <Users users={users} onAddUser={() => {}} onToggleStatus={() => {}} /> 
          : <Dashboard documents={documents} partiesCount={parties.length} proxies={proxies} certificates={certificates} onCreateNew={() => setActiveTab('generate')} />;
      default: return <Dashboard documents={documents} partiesCount={parties.length} proxies={proxies} certificates={certificates} onCreateNew={() => setActiveTab('generate')} />;
    }
  };

  if (!isDbReady) {
    return (
      <div className="h-screen flex items-center justify-center bg-primary text-white">
        <div className="text-center animate-pulse">
          <Loader2 className="animate-spin mx-auto mb-4" size={48} />
          <p className="font-black text-xs uppercase tracking-[0.4em]">Iniciando NOJURÍDICO...</p>
        </div>
      </div>
    );
  }

  if (!isLoggedIn) return <Login onLogin={handleLogin} />;

  return (
    <div className="flex min-h-screen bg-gray-50 relative">
      <Sidebar 
        activeTab={activeTab} 
        setActiveTab={setActiveTab} 
        userProfile={user?.profile || UserProfile.USER} 
      />
      <main className="flex-1 flex flex-col min-w-0 h-screen overflow-hidden">
        <header className="h-20 bg-white border-b border-gray-100 flex items-center justify-between px-10 sticky top-0 z-10 shadow-sm shrink-0 no-print">
          <div className="flex items-center gap-4 text-gray-400">
             <div className="relative group hidden md:block">
                <Search className="absolute left-4 top-1/2 -translate-y-1/2 group-focus-within:text-primary transition-colors" size={20} />
                <input type="text" placeholder="Pesquisar..." className="pl-12 pr-6 py-2.5 bg-gray-50 border-none rounded-2xl text-sm w-80 focus:ring-4 focus:ring-primary/5 outline-none transition-all font-medium" />
              </div>
          </div>
          <div className="flex items-center gap-8">
            <div className="flex items-center gap-3">
              <span className="hidden xl:block text-[10px] font-black text-primary uppercase tracking-[0.2em] cursor-pointer hover:underline">Ativar avisos aqui</span>
              <button className="text-gray-300 hover:text-primary transition-all relative group p-2">
                <Bell size={24} />
                <span className="absolute top-2 right-2 bg-red-500 w-2 h-2 rounded-full border-2 border-white"></span>
              </button>
            </div>
            <div className="flex items-center gap-4">
              <div className="text-right hidden sm:block">
                <p className="text-sm font-black text-gray-800 leading-none">{user?.name}</p>
                <p className="text-[10px] text-primary uppercase font-black tracking-widest mt-1.5">
                  {user?.profile === UserProfile.ADMIN ? 'Gestão' : user?.profile === UserProfile.LAWYER ? 'Advogado' : 'Operacional'}
                </p>
              </div>
              <button onClick={handleLogout} className="bg-primary/5 p-3 rounded-2xl text-primary border border-primary/5 hover:bg-primary hover:text-white transition-all">
                <UserIcon size={24} />
              </button>
            </div>
          </div>
        </header>
        <section className="flex-1 p-10 overflow-y-auto custom-scrollbar">
          {renderContent()}
        </section>
      </main>
      <div className="no-print"><AIChat /></div>
    </div>
  );
};

export default App;
