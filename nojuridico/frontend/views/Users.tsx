
import React, { useState } from 'react';
import { UserPlus, Search, Edit2, Shield, User, X, Save, Power, UserCog, Check } from 'lucide-react';
import { User as UserType, UserProfile } from '../types';

interface UsersProps {
  users: UserType[];
  onAddUser: (user: UserType) => void;
  onToggleStatus: (id: string) => void;
}

const JURIDICAL_AREAS = [
  'Contratos', 'Trabalhista', 'Societário', 'Consumidor', 'Imobiliário', 'Tributário', 'Compliance / Riscos'
];

const Users: React.FC<UsersProps> = ({ users, onAddUser, onToggleStatus }) => {
  const [isAdding, setIsAdding] = useState(false);
  const [searchTerm, setSearchTerm] = useState('');
  const [selectedSpecialties, setSelectedSpecialties] = useState<string[]>([]);
  const [newUser, setNewUser] = useState<Partial<UserType>>({
    name: '',
    email: '',
    profile: UserProfile.USER,
    active: true
  });

  const filteredUsers = users.filter(u => 
    u.name.toLowerCase().includes(searchTerm.toLowerCase()) || 
    u.email.toLowerCase().includes(searchTerm.toLowerCase())
  );

  const toggleSpecialty = (area: string) => {
    setSelectedSpecialties(prev => 
      prev.includes(area) ? prev.filter(a => a !== area) : [...prev, area]
    );
  };

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (!newUser.name || !newUser.email) return;

    const user: UserType = {
      ...newUser as UserType,
      id: Date.now().toString(),
      specialties: newUser.profile === UserProfile.LAWYER ? selectedSpecialties : undefined
    };

    onAddUser(user);
    setIsAdding(false);
    setNewUser({ name: '', email: '', profile: UserProfile.USER, active: true });
    setSelectedSpecialties([]);
  };

  return (
    <div className="space-y-8 animate-fadeIn">
      {/* CABEÇALHO PADRONIZADO */}
      <div className="flex flex-col lg:flex-row justify-between items-start lg:items-center gap-6">
        <div className="flex items-center gap-4">
          <div className="p-4 bg-primary/10 rounded-2xl text-primary shadow-sm">
            <UserCog size={32} />
          </div>
          <div>
            <h2 className="text-2xl font-black text-gray-800 uppercase tracking-tighter">Gestão de Usuários</h2>
            <p className="text-gray-400 font-medium text-sm">Controle de acessos e perfis de equipe.</p>
          </div>
        </div>
        {!isAdding && (
          <button 
            onClick={() => setIsAdding(true)}
            className="bg-primary text-white px-8 py-4 rounded-2xl font-black text-xs uppercase tracking-widest shadow-xl hover:bg-blue-800 transition-all flex items-center gap-2 active:scale-95"
          >
            <UserPlus size={18} />
            Novo Usuário
          </button>
        )}
      </div>

      {isAdding && (
        <div className="bg-white p-10 rounded-[2.5rem] border-2 border-primary/10 shadow-2xl animate-fadeIn max-w-2xl mx-auto">
          <div className="flex justify-between items-center mb-8 border-b pb-4">
            <h3 className="font-black text-lg text-gray-800 uppercase tracking-tighter">Cadastrar Usuário</h3>
            <button onClick={() => setIsAdding(false)} className="text-gray-400 hover:text-red-500 transition-colors"><X size={24} /></button>
          </div>
          <form onSubmit={handleSubmit} className="space-y-6">
            <div className="space-y-2">
              <label className="text-[10px] font-black text-gray-400 uppercase tracking-[0.2em]">Nome Completo</label>
              <input 
                type="text" required
                className="w-full p-4 border-2 border-gray-100 rounded-xl outline-none focus:border-primary bg-gray-50 font-medium"
                placeholder="Ex: Dr. Pedro Almeida"
                value={newUser.name}
                onChange={e => setNewUser({...newUser, name: e.target.value})}
              />
            </div>
            <div className="space-y-2">
              <label className="text-[10px] font-black text-gray-400 uppercase tracking-[0.2em]">E-mail Corporativo</label>
              <input 
                type="email" required
                className="w-full p-4 border-2 border-gray-100 rounded-xl outline-none focus:border-primary bg-gray-50 font-medium"
                placeholder="pedro@escritorio.com"
                value={newUser.email}
                onChange={e => setNewUser({...newUser, email: e.target.value})}
              />
            </div>
            <div className="space-y-2">
              <label className="text-[10px] font-black text-gray-400 uppercase tracking-[0.2em]">Perfil de Acesso</label>
              <select 
                className="w-full p-4 border-2 border-gray-100 rounded-xl outline-none focus:border-primary bg-gray-50 font-bold text-gray-700"
                value={newUser.profile}
                onChange={e => setNewUser({...newUser, profile: e.target.value as UserProfile})}
              >
                <option value={UserProfile.USER}>Usuário Comum (OPERACIONAL)</option>
                <option value={UserProfile.ADMIN}>Gestor (ADMINISTRADOR)</option>
                <option value={UserProfile.LAWYER}>Advogado (PARCEIRO)</option>
              </select>
            </div>

            {newUser.profile === UserProfile.LAWYER && (
              <div className="space-y-3 animate-fadeIn p-6 bg-gray-50 rounded-2xl border border-gray-100">
                <label className="text-[10px] font-black text-primary uppercase tracking-widest block mb-2">Definir Áreas de Atuação (Exclusivo Advogado)</label>
                <div className="flex flex-wrap gap-2">
                  {JURIDICAL_AREAS.map(area => (
                    <button
                      key={area}
                      type="button"
                      onClick={() => toggleSpecialty(area)}
                      className={`px-3 py-1.5 rounded-full text-[9px] font-black uppercase tracking-widest border transition-all flex items-center gap-1.5 ${
                        selectedSpecialties.includes(area) ? 'bg-primary text-white border-primary' : 'bg-white text-gray-400 border-gray-100'
                      }`}
                    >
                      {selectedSpecialties.includes(area) && <Check size={10} />}
                      {area}
                    </button>
                  ))}
                </div>
              </div>
            )}

            <div className="flex justify-end gap-4 pt-6">
               <button type="button" onClick={() => setIsAdding(false)} className="px-6 py-2 text-gray-400 font-black uppercase tracking-widest text-[10px]">Cancelar</button>
               <button type="submit" className="bg-primary text-white px-10 py-4 rounded-xl font-black text-[10px] uppercase tracking-widest flex items-center gap-2 hover:bg-blue-800 shadow-xl transition-all">
                 <Save size={18} /> Criar Usuário
               </button>
            </div>
          </form>
        </div>
      )}

      <div className="bg-white rounded-[2.5rem] border border-gray-100 shadow-xl overflow-hidden">
        <div className="p-6 border-b border-gray-50 flex flex-col md:flex-row gap-4 items-center justify-between bg-gray-50/30">
          <div className="relative w-full max-w-md">
            <Search className="absolute left-4 top-1/2 -translate-y-1/2 text-gray-300" size={18} />
            <input 
              type="text"
              placeholder="Buscar por nome ou e-mail..."
              className="w-full pl-12 pr-4 py-3 bg-white border border-gray-200 rounded-2xl outline-none transition-all font-medium text-sm"
              value={searchTerm}
              onChange={(e) => setSearchTerm(e.target.value)}
            />
          </div>
        </div>

        <div className="overflow-x-auto">
          <table className="w-full text-left">
            <thead className="bg-gray-50/50 text-gray-400 text-[10px] uppercase font-black tracking-[0.2em] border-b">
              <tr>
                <th className="px-8 py-6">Nome</th>
                <th className="px-8 py-6">Perfil</th>
                <th className="px-8 py-6">Status</th>
                <th className="px-8 py-6 text-right">Ações</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-50">
              {filteredUsers.map(u => (
                <tr key={u.id} className="hover:bg-gray-50/50 transition-colors group">
                  <td className="px-8 py-6">
                    <div>
                      <p className="font-black text-gray-800 text-sm">{u.name}</p>
                      <p className="text-xs text-gray-400 font-bold">{u.email}</p>
                    </div>
                  </td>
                  <td className="px-8 py-6">
                    <span className={`px-3 py-1 rounded-full text-[9px] font-black uppercase tracking-widest border ${u.profile === UserProfile.ADMIN ? 'bg-blue-50 text-primary border-primary/20' : u.profile === UserProfile.LAWYER ? 'bg-indigo-50 text-indigo-600 border-indigo-100' : 'bg-gray-100 text-gray-400 border-gray-200'}`}>
                      {u.profile === UserProfile.LAWYER ? 'ADVOGADO' : u.profile}
                    </span>
                  </td>
                  <td className="px-8 py-6">
                    <span className={`text-[10px] font-black uppercase tracking-widest ${u.active ? 'text-green-500' : 'text-red-400'}`}>
                      {u.active ? 'ATIVO' : 'INATIVO'}
                    </span>
                  </td>
                  <td className="px-8 py-6 text-right">
                    <div className="flex justify-end gap-2">
                      <button 
                        onClick={() => onToggleStatus(u.id)}
                        className={`p-3 rounded-xl transition-all ${u.active ? 'text-gray-400 hover:text-red-500' : 'text-gray-400 hover:text-green-500'}`}
                        title={u.active ? "Desativar" : "Ativar"}
                      >
                        <Power size={18} />
                      </button>
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
};

export default Users;
