
import React, { useMemo } from 'react';
import { 
  FilePlus, 
  Clock, 
  FileText, 
  LayoutDashboard, 
  AlertCircle, 
  CheckCircle2, 
  CalendarClock,
  FileCheck,
  FileSignature,
  FolderOpen,
  PenLine,
  Eye,
  Send,
  Archive,
  XCircle
} from 'lucide-react';
import { PieChart, Pie, Cell, ResponsiveContainer, Tooltip, BarChart, Bar, XAxis, YAxis } from 'recharts';
import { Document, Proxy, Certificate } from '../types';

interface DashboardProps {
  onCreateNew: () => void;
  documents: Document[];
  partiesCount: number;
  proxies: Proxy[];
  certificates: Certificate[];
}

const STATUS_CONFIG: Record<string, { label: string; color: string; bg: string; icon: React.ReactNode }> = {
  rascunho: { label: 'Rascunho', color: 'text-gray-600', bg: 'bg-gray-100', icon: <PenLine size={14} /> },
  em_revisao: { label: 'Em Revisão', color: 'text-blue-600', bg: 'bg-blue-100', icon: <Eye size={14} /> },
  enviado_assinatura: { label: 'Aguardando Assinatura', color: 'text-amber-600', bg: 'bg-amber-100', icon: <Send size={14} /> },
  assinado: { label: 'Assinado', color: 'text-indigo-600', bg: 'bg-indigo-100', icon: <FileSignature size={14} /> },
  em_execucao: { label: 'Em Execução', color: 'text-primary', bg: 'bg-blue-50', icon: <FileCheck size={14} /> },
  finalizado: { label: 'Finalizado', color: 'text-green-600', bg: 'bg-green-100', icon: <CheckCircle2 size={14} /> },
  rescindido: { label: 'Rescindido', color: 'text-red-600', bg: 'bg-red-100', icon: <XCircle size={14} /> },
};

const CHART_COLORS = ['#6B7280', '#3B82F6', '#F59E0B', '#6366F1', '#0A05A1', '#10B981', '#EF4444'];

const Dashboard: React.FC<DashboardProps> = ({ onCreateNew, documents }) => {

  const isExpired = (dateStr?: string) => {
    if (!dateStr) return false;
    const [d, m, y] = dateStr.split('/').map(Number);
    const expiry = new Date(y, m - 1, d);
    return expiry < new Date();
  };

  const getUpcomingExpirations = (days: number) => {
    const today = new Date();
    const limit = new Date();
    limit.setDate(today.getDate() + days);
    return documents.filter(d => {
      if (!d.expiryDate) return false;
      const [day, month, year] = d.expiryDate.split('/').map(Number);
      const expiry = new Date(year, month - 1, day);
      return expiry > today && expiry <= limit;
    });
  };

  // --- ESTATÍSTICAS DE DOCUMENTOS ---
  const stats = useMemo(() => ({
    total: documents.length,
    rascunhos: documents.filter(d => d.status === 'rascunho').length,
    emRevisao: documents.filter(d => d.status === 'em_revisao').length,
    aguardandoAssinatura: documents.filter(d => d.status === 'enviado_assinatura').length,
    assinados: documents.filter(d => d.status === 'assinado').length,
    emExecucao: documents.filter(d => d.status === 'em_execucao').length,
    finalizados: documents.filter(d => d.status === 'finalizado').length,
    rescindidos: documents.filter(d => d.status === 'rescindido').length,
    vencendo30: getUpcomingExpirations(30).length,
    vencidos: documents.filter(d => isExpired(d.expiryDate)).length,
    externos: documents.filter(d => d.isExternal).length,
    internos: documents.filter(d => !d.isExternal).length,
  }), [documents]);

  // Distribuição por status para o gráfico
  const statusChartData = useMemo(() => [
    { name: 'Rascunho', value: stats.rascunhos },
    { name: 'Em Revisão', value: stats.emRevisao },
    { name: 'Aguard. Assinatura', value: stats.aguardandoAssinatura },
    { name: 'Assinado', value: stats.assinados },
    { name: 'Em Execução', value: stats.emExecucao },
    { name: 'Finalizado', value: stats.finalizados },
    { name: 'Rescindido', value: stats.rescindidos },
  ].filter(d => d.value > 0), [stats]);

  // Documentos recentes (últimos 8 por data de criação)
  const recentDocuments = useMemo(() => 
    [...documents].sort((a, b) => {
      const dateA = new Date(a.createdAt).getTime();
      const dateB = new Date(b.createdAt).getTime();
      return dateB - dateA;
    }).slice(0, 8)
  , [documents]);

  // Documentos que precisam de atenção (vencidos, vencendo em 15d, cláusula sensível, risco)
  const attentionDocuments = useMemo(() => 
    documents.filter(d => 
      isExpired(d.expiryDate) || 
      getUpcomingExpirations(15).includes(d) || 
      d.hasCriticalClause || 
      d.warningActive
    ).slice(0, 6)
  , [documents]);

  // Agrupamento por tipo de operação para o bar chart
  const operationData = useMemo(() => {
    const grouped: Record<string, number> = {};
    documents.forEach(d => {
      const key = d.operationType || 'Não definido';
      grouped[key] = (grouped[key] || 0) + 1;
    });
    return Object.entries(grouped)
      .map(([name, value]) => ({ name, value }))
      .sort((a, b) => b.value - a.value)
      .slice(0, 8);
  }, [documents]);

  // Pipeline: fluxo de documentos por etapa
  const pipelineSteps = [
    { key: 'rascunho', label: 'Rascunho', count: stats.rascunhos, icon: <PenLine size={18} />, color: 'bg-gray-500' },
    { key: 'em_revisao', label: 'Revisão', count: stats.emRevisao, icon: <Eye size={18} />, color: 'bg-blue-500' },
    { key: 'enviado_assinatura', label: 'Assinatura', count: stats.aguardandoAssinatura, icon: <Send size={18} />, color: 'bg-amber-500' },
    { key: 'em_execucao', label: 'Execução', count: stats.emExecucao, icon: <FileCheck size={18} />, color: 'bg-primary' },
    { key: 'finalizado', label: 'Finalizado', count: stats.finalizados, icon: <CheckCircle2 size={18} />, color: 'bg-green-500' },
  ];

  return (
    <div className="space-y-8 animate-fadeIn">
      {/* CABEÇALHO */}
      <div className="flex flex-col lg:flex-row justify-between items-start lg:items-center gap-6">
        <div className="flex items-center gap-4">
          <div className="p-4 bg-primary/10 rounded-2xl text-primary shadow-sm">
            <LayoutDashboard size={32} />
          </div>
          <div>
            <h2 className="text-2xl font-black text-gray-800 uppercase tracking-tighter">Central de Documentos</h2>
            <p className="text-gray-400 font-medium text-sm">Visão completa de todos os documentos da empresa.</p>
          </div>
        </div>
        <button 
          onClick={onCreateNew}
          className="bg-primary text-white px-8 py-4 rounded-2xl font-black text-xs uppercase tracking-widest shadow-xl hover:bg-blue-800 transition-all flex items-center gap-2 active:scale-95"
        >
          <FilePlus size={20} />
          Novo Documento
        </button>
      </div>

      {/* CARDS PRINCIPAIS */}
      <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-4">
        <div className="bg-white p-5 rounded-[2rem] border border-gray-100 shadow-xl flex flex-col items-center text-center group hover:border-primary/20 transition-all">
          <div className="bg-primary/10 p-3 rounded-2xl text-primary mb-3"><FileText size={24} /></div>
          <p className="text-[9px] font-black uppercase text-gray-400 tracking-widest mb-1">Total</p>
          <h3 className="text-3xl font-black text-gray-800 tracking-tighter">{stats.total}</h3>
        </div>
        <div className="bg-white p-5 rounded-[2rem] border border-gray-100 shadow-xl flex flex-col items-center text-center group hover:border-gray-400/20 transition-all">
          <div className="bg-gray-100 p-3 rounded-2xl text-gray-600 mb-3"><PenLine size={24} /></div>
          <p className="text-[9px] font-black uppercase text-gray-400 tracking-widest mb-1">Rascunhos</p>
          <h3 className="text-3xl font-black text-gray-800 tracking-tighter">{stats.rascunhos}</h3>
        </div>
        <div className="bg-white p-5 rounded-[2rem] border border-gray-100 shadow-xl flex flex-col items-center text-center group hover:border-amber-500/20 transition-all">
          <div className="bg-amber-50 p-3 rounded-2xl text-amber-600 mb-3"><Clock size={24} /></div>
          <p className="text-[9px] font-black uppercase text-gray-400 tracking-widest mb-1">Assinatura</p>
          <h3 className="text-3xl font-black text-gray-800 tracking-tighter">{stats.aguardandoAssinatura}</h3>
        </div>
        <div className="bg-white p-5 rounded-[2rem] border border-gray-100 shadow-xl flex flex-col items-center text-center group hover:border-blue-500/20 transition-all">
          <div className="bg-blue-50 p-3 rounded-2xl text-primary mb-3"><FileCheck size={24} /></div>
          <p className="text-[9px] font-black uppercase text-gray-400 tracking-widest mb-1">Em Execução</p>
          <h3 className="text-3xl font-black text-gray-800 tracking-tighter">{stats.emExecucao}</h3>
        </div>
        <div className="bg-white p-5 rounded-[2rem] border border-gray-100 shadow-xl flex flex-col items-center text-center group hover:border-green-500/20 transition-all">
          <div className="bg-green-50 p-3 rounded-2xl text-green-600 mb-3"><CheckCircle2 size={24} /></div>
          <p className="text-[9px] font-black uppercase text-gray-400 tracking-widest mb-1">Finalizados</p>
          <h3 className="text-3xl font-black text-gray-800 tracking-tighter">{stats.finalizados}</h3>
        </div>
        <div className="bg-white p-5 rounded-[2rem] border border-gray-100 shadow-xl flex flex-col items-center text-center group hover:border-red-500/20 transition-all">
          <div className="bg-red-50 p-3 rounded-2xl text-red-600 mb-3"><CalendarClock size={24} /></div>
          <p className="text-[9px] font-black uppercase text-gray-400 tracking-widest mb-1">Vencendo 30d</p>
          <h3 className="text-3xl font-black text-gray-800 tracking-tighter">{stats.vencendo30}</h3>
        </div>
      </div>

      {/* PIPELINE DE DOCUMENTOS */}
      <div className="bg-white p-8 rounded-[2.5rem] border border-gray-100 shadow-2xl">
        <h3 className="text-xs font-black text-gray-400 uppercase tracking-[0.3em] mb-8 border-l-4 border-primary pl-4">Pipeline de Documentos</h3>
        <div className="flex items-center justify-between gap-2">
          {pipelineSteps.map((step, i) => (
            <React.Fragment key={step.key}>
              <div className="flex-1 flex flex-col items-center text-center group">
                <div className={`${step.color} text-white p-4 rounded-2xl mb-3 shadow-lg group-hover:scale-110 transition-transform`}>
                  {step.icon}
                </div>
                <span className="text-3xl font-black text-gray-800 tracking-tighter">{step.count}</span>
                <span className="text-[9px] font-black uppercase text-gray-400 tracking-widest mt-1">{step.label}</span>
              </div>
              {i < pipelineSteps.length - 1 && (
                <div className="w-8 h-[2px] bg-gray-200 flex-shrink-0 mt-[-20px]"></div>
              )}
            </React.Fragment>
          ))}
        </div>
      </div>

      {/* GRÁFICOS */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-8">
        {/* Por tipo de operação */}
        <div className="bg-white p-8 rounded-[2.5rem] border border-gray-100 shadow-xl lg:col-span-2">
          <h3 className="text-xs font-black text-gray-400 uppercase tracking-[0.3em] mb-8 border-l-4 border-primary pl-4">Documentos por Tipo de Operação</h3>
          <div className="h-[300px]">
            {operationData.length > 0 ? (
              <ResponsiveContainer width="100%" height="100%">
                <BarChart data={operationData} layout="vertical">
                  <XAxis type="number" fontSize={10} />
                  <YAxis dataKey="name" type="category" fontSize={10} fontWeight="bold" width={120} />
                  <Tooltip />
                  <Bar dataKey="value" fill="#0A05A1" radius={[0, 10, 10, 0]} name="Documentos" />
                </BarChart>
              </ResponsiveContainer>
            ) : (
              <div className="h-full flex items-center justify-center">
                <p className="text-gray-300 uppercase font-black text-[10px] tracking-widest">Nenhum documento cadastrado.</p>
              </div>
            )}
          </div>
        </div>

        {/* Distribuição por status */}
        <div className="bg-white p-8 rounded-[2.5rem] border border-gray-100 shadow-xl">
          <h3 className="text-xs font-black text-gray-400 uppercase tracking-[0.3em] mb-8 border-l-4 border-primary pl-4">Distribuição por Status</h3>
          <div className="h-[220px]">
            {statusChartData.length > 0 ? (
              <ResponsiveContainer width="100%" height="100%">
                <PieChart>
                  <Pie data={statusChartData} innerRadius={55} outerRadius={75} paddingAngle={4} dataKey="value">
                    {statusChartData.map((_, index) => <Cell key={`cell-${index}`} fill={CHART_COLORS[index % CHART_COLORS.length]} />)}
                  </Pie>
                  <Tooltip />
                </PieChart>
              </ResponsiveContainer>
            ) : (
              <div className="h-full flex items-center justify-center">
                <p className="text-gray-300 uppercase font-black text-[10px] tracking-widest">Sem dados.</p>
              </div>
            )}
          </div>
          <div className="mt-4 space-y-2">
            {statusChartData.map((item, i) => (
              <div key={item.name} className="flex items-center justify-between text-[10px] font-black uppercase tracking-widest">
                <div className="flex items-center gap-2">
                  <div className="w-2 h-2 rounded-full" style={{ backgroundColor: CHART_COLORS[i % CHART_COLORS.length] }}></div>
                  <span className="text-gray-500">{item.name}</span>
                </div>
                <span className="text-gray-800">{item.value}</span>
              </div>
            ))}
          </div>
        </div>
      </div>

      {/* DOCUMENTOS RECENTES */}
      <div className="bg-white p-8 rounded-[2.5rem] border border-gray-100 shadow-xl">
        <div className="flex justify-between items-center mb-8">
          <h3 className="text-xs font-black text-gray-400 uppercase tracking-[0.3em] border-l-4 border-primary pl-4">Documentos Recentes</h3>
          <div className="flex items-center gap-4 text-[9px] font-black uppercase tracking-widest text-gray-400">
            <span className="flex items-center gap-1"><FolderOpen size={12} /> {stats.internos} internos</span>
            <span className="flex items-center gap-1"><Archive size={12} /> {stats.externos} externos</span>
          </div>
        </div>
        <div className="space-y-3">
          {recentDocuments.length > 0 ? recentDocuments.map(doc => {
            const cfg = STATUS_CONFIG[doc.status] || STATUS_CONFIG.rascunho;
            return (
              <div key={doc.id} className="flex items-center justify-between p-4 bg-gray-50/50 border border-gray-100 rounded-2xl hover:border-primary/10 transition-all group">
                <div className="flex items-center gap-4 flex-1 min-w-0">
                  <div className="bg-primary/5 p-3 rounded-xl text-primary flex-shrink-0">
                    <FileText size={18} />
                  </div>
                  <div className="min-w-0 flex-1">
                    <p className="font-black text-gray-800 text-sm leading-none mb-1 truncate">{doc.title}</p>
                    <div className="flex items-center gap-3 text-[10px] font-bold text-gray-400">
                      {doc.templateName && <span>{doc.templateName}</span>}
                      {doc.operationType && <span>• {doc.operationType}</span>}
                      <span>• {doc.createdAt}</span>
                      {doc.isExternal && <span className="text-indigo-500">• Externo</span>}
                    </div>
                  </div>
                </div>
                <div className="flex items-center gap-3 flex-shrink-0 ml-4">
                  {doc.expiryDate && (
                    <span className={`text-[9px] font-black px-2 py-1 rounded-lg ${isExpired(doc.expiryDate) ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-500'}`}>
                      {isExpired(doc.expiryDate) ? 'Vencido' : `Vence ${doc.expiryDate}`}
                    </span>
                  )}
                  <span className={`text-[9px] font-black px-3 py-1 rounded-full uppercase flex items-center gap-1 ${cfg.bg} ${cfg.color}`}>
                    {cfg.icon} {cfg.label}
                  </span>
                </div>
              </div>
            );
          }) : (
            <p className="text-center py-10 text-gray-300 uppercase font-black text-[10px] tracking-widest">Nenhum documento cadastrado.</p>
          )}
        </div>
      </div>

      {/* ATENÇÃO NECESSÁRIA */}
      <div className="bg-white p-8 rounded-[2.5rem] border border-gray-100 shadow-xl">
        <h3 className="text-xs font-black text-gray-400 uppercase tracking-[0.3em] mb-8 border-l-4 border-red-500 pl-4">Documentos que Precisam de Atenção</h3>
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          {attentionDocuments.length > 0 ? attentionDocuments.map(doc => {
            const expired = isExpired(doc.expiryDate);
            const reason = expired ? 'Vencido' : doc.hasCriticalClause ? 'Cláusula Sensível' : doc.warningActive ? 'Risco Declarado' : 'Vencendo em breve';
            const isUrgent = expired || doc.hasCriticalClause || doc.warningActive;
            return (
              <div key={doc.id} className="flex items-center justify-between p-5 bg-gray-50/50 border border-gray-100 rounded-3xl">
                <div className="flex items-center gap-4">
                  <div className={`p-3 rounded-xl ${isUrgent ? 'bg-red-50 text-red-500' : 'bg-amber-50 text-amber-500'}`}>
                    <AlertCircle size={20} />
                  </div>
                  <div>
                    <p className="font-black text-gray-800 text-sm leading-none mb-1">{doc.title}</p>
                    <p className="text-[10px] font-bold text-gray-400 uppercase tracking-widest">
                      {reason} {doc.expiryDate ? `• ${doc.expiryDate}` : ''}
                    </p>
                  </div>
                </div>
                <span className={`text-[9px] font-black px-3 py-1 rounded-full uppercase ${isUrgent ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-700'}`}>
                  {reason}
                </span>
              </div>
            );
          }) : (
            <p className="col-span-2 text-center py-10 text-gray-300 uppercase font-black text-[10px] tracking-widest">Nenhum documento requer atenção no momento.</p>
          )}
        </div>
      </div>

      {/* RESUMO RÁPIDO */}
      <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
        <div className="bg-gradient-to-br from-primary to-blue-800 p-8 rounded-[2.5rem] shadow-xl text-white">
          <h4 className="text-[10px] font-black uppercase tracking-widest opacity-70 mb-4">Documentos Vencidos</h4>
          <p className="text-5xl font-black tracking-tighter">{stats.vencidos}</p>
          <p className="text-[10px] font-bold opacity-60 mt-2">Documentos com data de validade expirada</p>
        </div>
        <div className="bg-gradient-to-br from-amber-500 to-orange-600 p-8 rounded-[2.5rem] shadow-xl text-white">
          <h4 className="text-[10px] font-black uppercase tracking-widest opacity-70 mb-4">Pendentes de Ação</h4>
          <p className="text-5xl font-black tracking-tighter">{stats.rascunhos + stats.emRevisao + stats.aguardandoAssinatura}</p>
          <p className="text-[10px] font-bold opacity-60 mt-2">Rascunhos + em revisão + aguardando assinatura</p>
        </div>
        <div className="bg-gradient-to-br from-green-500 to-emerald-600 p-8 rounded-[2.5rem] shadow-xl text-white">
          <h4 className="text-[10px] font-black uppercase tracking-widest opacity-70 mb-4">Concluídos</h4>
          <p className="text-5xl font-black tracking-tighter">{stats.finalizados + stats.assinados}</p>
          <p className="text-[10px] font-bold opacity-60 mt-2">Assinados + finalizados com sucesso</p>
        </div>
      </div>
    </div>
  );
};

export default Dashboard;
