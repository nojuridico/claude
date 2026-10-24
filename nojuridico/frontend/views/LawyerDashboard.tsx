
import React from 'react';
import { Briefcase, Inbox, Clock, CheckCircle2, LayoutDashboard, Star } from 'lucide-react';

const LawyerDashboard: React.FC<{ user: any }> = ({ user }) => {
  return (
    <div className="space-y-8 animate-fadeIn">
      <div className="flex items-center gap-4">
        <div className="p-4 bg-primary/10 rounded-2xl text-primary shadow-sm">
          <LayoutDashboard size={32} />
        </div>
        <div>
          <h2 className="text-2xl font-black text-gray-800 uppercase tracking-tighter">Portal do Advogado</h2>
          <p className="text-gray-400 font-medium text-sm">Bem-vindo, {user?.name}. Gerencie suas demandas e consultas.</p>
        </div>
      </div>

      <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
        <div className="bg-white p-6 rounded-[2rem] border border-gray-100 shadow-xl flex items-center gap-4">
          <div className="bg-blue-50 p-4 rounded-2xl text-primary"><Inbox size={28} /></div>
          <div>
            <p className="text-[10px] font-black uppercase text-gray-400 tracking-widest leading-none mb-1">Novas Demandas</p>
            <h3 className="text-3xl font-black text-gray-800 tracking-tighter">4</h3>
          </div>
        </div>
        <div className="bg-white p-6 rounded-[2rem] border border-gray-100 shadow-xl flex items-center gap-4">
          <div className="bg-amber-50 p-4 rounded-2xl text-amber-600"><Clock size={28} /></div>
          <div>
            <p className="text-[10px] font-black uppercase text-gray-400 tracking-widest leading-none mb-1">Em Análise</p>
            <h3 className="text-3xl font-black text-gray-800 tracking-tighter">2</h3>
          </div>
        </div>
        <div className="bg-white p-6 rounded-[2rem] border border-gray-100 shadow-xl flex items-center gap-4">
          <div className="bg-green-50 p-4 rounded-2xl text-green-600"><CheckCircle2 size={28} /></div>
          <div>
            <p className="text-[10px] font-black uppercase text-gray-400 tracking-widest leading-none mb-1">Resolvidos</p>
            <h3 className="text-3xl font-black text-gray-800 tracking-tighter">12</h3>
          </div>
        </div>
      </div>

      <div className="bg-white p-8 rounded-[2.5rem] border border-gray-100 shadow-xl">
        <h3 className="text-xs font-black text-gray-400 uppercase tracking-[0.3em] mb-8 border-l-4 border-primary pl-4">Suas Áreas de Atuação</h3>
        <div className="flex flex-wrap gap-4">
          {user?.specialties?.map((s: string) => (
            <div key={s} className="flex items-center gap-2 bg-blue-50 text-primary px-6 py-3 rounded-2xl font-black text-[10px] uppercase tracking-widest shadow-sm border border-blue-100">
              <Star size={14} className="fill-primary" /> {s}
            </div>
          ))}
        </div>
      </div>
    </div>
  );
};

export default LawyerDashboard;
