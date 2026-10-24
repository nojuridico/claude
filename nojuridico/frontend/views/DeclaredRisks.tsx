
import React, { useState, useEffect } from 'react';
import { 
  ShieldAlert, 
  Search, 
  FileText, 
  X, 
  Save, 
  AlertTriangle, 
  Info,
  ChevronDown
} from 'lucide-react';
import { Document, DocumentStatus } from '../types';
import { dbService as db } from '../services/db';

interface DeclaredRisksProps {
  documents: Document[];
  onSaveDocument: (doc: Document) => void;
}

const statusConfig: Record<DocumentStatus, { label: string, color: string, bg: string }> = {
  rascunho: { label: 'Rascunho', color: 'text-gray-500', bg: 'bg-gray-100' },
  em_revisao: { label: 'Em Revisão', color: 'text-amber-600', bg: 'bg-amber-50' },
  enviado_assinatura: { label: 'Assinatura', color: 'text-blue-600', bg: 'bg-blue-50' },
  assinado: { label: 'Assinado', color: 'text-green-600', bg: 'bg-green-50' },
  em_execucao: { label: 'Em Execução', color: 'text-primary', bg: 'bg-primary/10' },
  finalizado: { label: 'Finalizado', color: 'text-slate-600', bg: 'bg-slate-100' },
  rescindido: { label: 'Rescindido', color: 'text-red-600', bg: 'bg-red-50' },
};

const DeclaredRisks: React.FC<DeclaredRisksProps> = ({ documents, onSaveDocument }) => {
  const [searchTerm, setSearchTerm] = useState('');
  const [editingDoc, setEditingDoc] = useState<Document | null>(null);

  const filteredDocs = documents.filter(doc => 
    doc.warningActive &&
    (doc.title.toLowerCase().includes(searchTerm.toLowerCase()) || 
     (doc.criticalClauseNotes || '').toLowerCase().includes(searchTerm.toLowerCase()))
  );

  const handleToggleWarningActive = () => {
    if (!editingDoc) return;
    const updatedDoc = {
      ...editingDoc,
      warningActive: !editingDoc.warningActive,
      history: [...editingDoc.history, { id: Date.now().toString(), action: `Risco Declarado ${editingDoc.warningActive ? 'desativado' : 'ativado'}`, userName: 'Usuário', timestamp: new Date().toLocaleString() }]
    };
    onSaveDocument(updatedDoc);
    setEditingDoc(null); // Fecha o modal após a ação
  };

  const handleUpdateNotes = (notes: string) => {
    if (!editingDoc) return;
    setEditingDoc({ ...editingDoc, criticalClauseNotes: notes });
  };

  const handleSaveNotes = () => {
    if (editingDoc) {
      onSaveDocument(editingDoc);
      setEditingDoc(null);
    }
  };

  return (
    <div className="space-y-8 animate-fadeIn pb-20">
      <div className="flex flex-col lg:flex-row justify-between items-start lg:items-center gap-6 bg-transparent">
        <div className="flex items-center gap-4">
          <div className="p-4 bg-red-50/20 rounded-2xl text-red-600 shadow-sm">
            <ShieldAlert size={32} />
          </div>
          <div>
            <h2 className="text-2xl font-black text-gray-800 uppercase tracking-tighter">Gestão de Riscos</h2>
            <p className="text-gray-400 font-medium text-sm">Visão centralizada e gerenciamento de apontamentos ativos.</p>
          </div>
        </div>
      </div>

      <div className="flex flex-col md:flex-row gap-4 items-center">
        <div className="relative flex-1 w-full">
          <Search className="absolute left-4 top-1/2 -translate-y-1/2 text-gray-300" size={20} />
          <input 
            type="text" 
            placeholder="Pesquisar por título ou observação..."
            className="w-full pl-12 pr-4 py-4 bg-white border border-gray-100 rounded-2xl outline-none shadow-sm font-medium"
            value={searchTerm}
            onChange={e => setSearchTerm(e.target.value)}
          />
        </div>
      </div>

      <div className="bg-white rounded-[2.5rem] border border-gray-100 shadow-2xl overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-left">
            <thead className="bg-gray-50/50 text-gray-400 text-[10px] uppercase font-black tracking-widest border-b">
              <tr>
                <th className="px-8 py-6">Documento</th>
                <th className="px-8 py-6">Status Contratual</th>
                <th className="px-8 py-6">Observação do Risco</th>
                <th className="px-8 py-6 text-right">Ações</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-50">
              {filteredDocs.map((doc) => (
                <tr key={doc.id} className="hover:bg-gray-50/50 transition-colors group">
                  <td className="px-8 py-6">
                    <p className="font-black text-gray-800 text-sm">{doc.title}</p>
                    <p className="text-[10px] text-gray-400 font-bold uppercase tracking-tight mt-0.5">{doc.templateName || 'Documento Avulso'}</p>
                  </td>
                  <td className="px-8 py-6">
                    <span className={`px-3 py-1 rounded-lg text-[9px] font-black uppercase border ${
                      statusConfig[doc.status].bg} ${statusConfig[doc.status].color
                    }`}>
                      {statusConfig[doc.status].label}
                    </span>
                  </td>
                  <td className="px-8 py-6">
                    <p className="text-xs font-medium text-gray-700 max-w-md">{doc.criticalClauseNotes || 'Nenhuma observação detalhada.'}</p>
                  </td>
                  <td className="px-8 py-6 text-right">
                    <button onClick={() => setEditingDoc(doc)} className="p-2 text-primary bg-primary/5 rounded-xl hover:bg-primary hover:text-white transition-all"><FileText size={18} /></button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          {filteredDocs.length === 0 && (
            <div className="p-24 text-center">
              <ShieldAlert size={64} className="mx-auto mb-6 text-gray-100" />
              <p className="text-gray-300 font-black uppercase tracking-widest text-[10px]">Nenhum risco declarado encontrado.</p>
            </div>
          )}
        </div>
      </div>

      {/* MODAL DE EDIÇÃO DE RISCO DECLARADO */}
      {editingDoc && (
        <div className="fixed inset-0 z-[100] flex items-center justify-center bg-primary/20 backdrop-blur-sm p-6">
          <div className="bg-white rounded-[2.5rem] w-full max-w-2xl p-10 shadow-2xl animate-fadeIn overflow-y-auto max-h-[90vh] custom-scrollbar">
            <div className="flex justify-between items-center mb-8 border-b pb-6">
               <div>
                  <h3 className="font-black text-xl text-gray-800 uppercase tracking-tighter">Gerenciar Risco Declarado</h3>
                  <p className="text-xs text-primary font-bold uppercase tracking-widest">{editingDoc.title}</p>
               </div>
               <button onClick={() => setEditingDoc(null)} className="text-gray-300 hover:text-red-500"><X size={28}/></button>
            </div>

            <form className="space-y-8">
               <div className="flex items-center justify-between p-4 bg-gray-50 rounded-xl">
                 <div className="flex items-center gap-3">
                   <AlertTriangle size={20} className={editingDoc.warningActive ? "text-red-500" : "text-gray-300"} />
                   <span className="text-xs font-black text-gray-700 uppercase tracking-widest">Risco Declarado Ativo?</span>
                 </div>
                 <button 
                   type="button"
                   onClick={handleToggleWarningActive}
                   className={`w-12 h-6 rounded-full transition-all relative ${editingDoc.warningActive ? 'bg-red-500' : 'bg-gray-200'}`}
                 >
                   <div className={`absolute top-1 w-4 h-4 bg-white rounded-full transition-all ${editingDoc.warningActive ? 'left-7' : 'left-1'}`}></div>
                 </button>
               </div>

               <div className="space-y-2">
                 <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Observações Detalhadas do Risco</label>
                 <textarea 
                   className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl min-h-[100px] font-medium"
                   placeholder="Descreva o motivo do risco declarado ou a pendência específica..."
                   value={editingDoc.criticalClauseNotes || ''}
                   onChange={e => handleUpdateNotes(e.target.value)}
                 />
               </div>
               
               <div className="flex gap-4 pt-6 border-t">
                  <button type="button" onClick={() => setEditingDoc(null)} className="flex-1 py-4 text-[10px] font-black uppercase text-gray-400 tracking-widest">Cancelar</button>
                  <button type="button" onClick={handleSaveNotes} className="flex-2 bg-primary text-white px-10 py-4 rounded-xl font-black text-[10px] uppercase tracking-widest shadow-xl hover:bg-blue-800 transition-all flex items-center justify-center gap-2">
                    <Save size={18}/> Salvar Observações
                  </button>
               </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
};

export default DeclaredRisks;
