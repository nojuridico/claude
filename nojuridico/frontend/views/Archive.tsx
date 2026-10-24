
import React, { useState, useRef } from 'react';
import { 
  Search, 
  FolderPlus, 
  Upload, 
  Eye, 
  FileText, 
  Folder as FolderIcon, 
  Archive as ArchiveIcon, 
  X, 
  FileDown, 
  Move, 
  Calendar,
  History,
  TrendingUp,
  ExternalLink,
  ChevronRight,
  PlusCircle,
  Clock,
  ShieldAlert,
  AlertCircle
} from 'lucide-react';
import { Document, Folder, DocumentStatus } from '../types';
import * as XLSX from 'xlsx';

interface ArchiveProps {
  documents: Document[];
  folders: Folder[];
  onCreateFolder: (name: string) => void;
  onDeleteFolder: (id: string) => void;
  onMoveDocument: (docId: string, folderId: string | undefined) => void;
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

const Archive: React.FC<ArchiveProps> = ({ documents, folders, onCreateFolder, onDeleteFolder, onMoveDocument, onSaveDocument }) => {
  const [activeFolder, setActiveFolder] = useState<string | null>(null);
  const [searchTerm, setSearchTerm] = useState('');
  const [selectedDoc, setSelectedDoc] = useState<Document | null>(null);
  const [isAddingFolder, setIsAddingFolder] = useState(false);
  const [newFolderName, setNewFolderName] = useState('');
  const fileInputRef = useRef<HTMLInputElement>(null);

  const filteredDocs = documents.filter(doc => {
    const matchesSearch = doc.title.toLowerCase().includes(searchTerm.toLowerCase()) ||
                         (doc.templateName || "").toLowerCase().includes(searchTerm.toLowerCase());
    const matchesFolder = activeFolder === null ? true : doc.folder === activeFolder;
    return matchesSearch && matchesFolder;
  });

  const handleExportExcel = () => {
    if (documents.length === 0) return;
    const dataToExport = documents.map(d => ({
      Título: d.title,
      Status: statusConfig[d.status]?.label || d.status,
      Valor: d.contractValue || 0,
      Operação: d.operationType || 'N/A',
      Reajuste: d.adjustmentIndex || 'N/A',
      Prazo: d.termMonths ? `${d.termMonths} meses` : 'N/A',
      Vencimento: d.expiryDate || 'Indeterminado',
      Versão: d.version,
      'Cláusula Sensível': d.hasCriticalClause ? 'SIM' : 'NÃO',
      'Notas Cláusula': d.criticalClauseNotes || '',
      'Risco Declarado': d.warningActive ? 'SIM' : 'NÃO',
      Criado: d.createdAt
    }));

    const worksheet = XLSX.utils.json_to_sheet(dataToExport);
    const workbook = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(workbook, worksheet, "Gestao_Contratos");
    XLSX.writeFile(workbook, "Relatorio_Estrategico_Contratos.xlsx");
  };

  const handleUpdateStatus = (doc: Document, newStatus: DocumentStatus) => {
    const updatedHistory = [
      ...doc.history,
      { id: Date.now().toString(), action: `Status alterado para ${statusConfig[newStatus].label}`, userName: 'Usuário', timestamp: new Date().toLocaleString() }
    ];
    onSaveDocument({ ...doc, status: newStatus, history: updatedHistory });
    if (selectedDoc?.id === doc.id) setSelectedDoc({ ...doc, status: newStatus, history: updatedHistory });
  };

  const handleToggleCriticalClause = () => {
    if (!selectedDoc) return;
    const updatedDoc = {
      ...selectedDoc,
      hasCriticalClause: !selectedDoc.hasCriticalClause,
      history: [...selectedDoc.history, { id: Date.now().toString(), action: `Cláusula sensível ${selectedDoc.hasCriticalClause ? 'desmarcada' : 'marcada'}`, userName: 'Usuário', timestamp: new Date().toLocaleString() }]
    };
    onSaveDocument(updatedDoc);
    setSelectedDoc(updatedDoc);
  };

  const handleUpdateCriticalClauseNotes = (notes: string) => {
    if (!selectedDoc) return;
    const updatedDoc = {
      ...selectedDoc,
      criticalClauseNotes: notes,
    };
    onSaveDocument(updatedDoc);
    setSelectedDoc(updatedDoc);
  };

  const downloadFile = (doc: Document) => {
    if (doc.docxBuffer) {
      const binaryString = window.atob(doc.docxBuffer);
      const bytes = new Uint8Array(binaryString.length);
      for (let i = 0; i < binaryString.length; i++) bytes[i] = binaryString.charCodeAt(i);
      const blob = new Blob([bytes], { type: doc.fileType === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' });
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = `${doc.title}.${doc.fileType === 'pdf' ? 'pdf' : 'docx'}`;
      link.click();
      URL.revokeObjectURL(url);
    }
  };

  return (
    <div className="space-y-8 animate-fadeIn h-full flex flex-col relative">
      {/* CABEÇALHO */}
      <div className="flex flex-col lg:flex-row justify-between items-start lg:items-center gap-6">
        <div className="flex items-center gap-4">
          <div className="p-4 bg-primary/10 rounded-2xl text-primary shadow-sm">
            <ArchiveIcon size={32} />
          </div>
          <div>
            <h2 className="text-2xl font-black text-gray-800 uppercase tracking-tighter">Gestão de Carteira</h2>
            <p className="text-gray-400 font-medium text-sm">Controle completo do ciclo de vida e histórico contratual.</p>
          </div>
        </div>
        <div className="flex gap-3">
          <button onClick={handleExportExcel} className="bg-white text-primary border-2 border-primary/10 px-6 py-4 rounded-2xl font-black text-[10px] uppercase tracking-widest flex items-center gap-2 hover:bg-primary/5 transition-all shadow-sm">
            <FileDown size={18} /> Exportar Gestão
          </button>
          <button onClick={() => fileInputRef.current?.click()} className="bg-primary text-white px-8 py-4 rounded-2xl font-black text-xs uppercase tracking-widest flex items-center gap-3 hover:bg-blue-800 shadow-xl transition-all">
            <Upload size={18} /> Upload Contrato
          </button>
          <input type="file" ref={fileInputRef} className="hidden" accept=".pdf,.docx" />
        </div>
      </div>

      <div className="flex flex-col md:flex-row gap-8 flex-1 overflow-hidden">
        {/* SIDEBAR DE PASTAS */}
        <div className="w-full md:w-72 bg-white rounded-[2rem] border border-gray-100 shadow-xl overflow-hidden flex flex-col shrink-0">
          <div className="p-6 border-b border-gray-50 flex justify-between items-center bg-gray-50/50">
            <h3 className="font-black text-[10px] text-gray-400 uppercase tracking-widest flex items-center gap-2"><FolderIcon size={16} /> Pastas</h3>
            <button onClick={() => setIsAddingFolder(true)} className="text-primary hover:bg-primary/10 p-2 rounded-lg transition-all"><FolderPlus size={18} /></button>
          </div>
          <div className="flex-1 overflow-y-auto p-4 space-y-2 custom-scrollbar">
            <button onClick={() => setActiveFolder(null)} className={`w-full flex items-center gap-3 px-5 py-3.5 rounded-xl text-[10px] uppercase tracking-widest font-black transition-all ${activeFolder === null ? 'bg-primary text-white shadow-lg' : 'text-gray-400 hover:bg-gray-50'}`}>
              <ArchiveIcon size={16} /> Toda a Base
            </button>
            {folders.map(folder => (
              <button key={folder.id} onClick={() => setActiveFolder(folder.id)} className={`w-full flex items-center gap-3 px-5 py-3.5 rounded-xl text-[10px] uppercase tracking-widest font-black transition-all ${activeFolder === folder.id ? 'bg-primary text-white shadow-lg' : 'text-gray-400 hover:bg-gray-50'}`}>
                <FolderIcon size={16} /> <span className="truncate">{folder.name}</span>
              </button>
            ))}
          </div>
        </div>

        {/* LISTA DE CONTRATOS */}
        <div className="flex-1 flex flex-col space-y-6 min-w-0">
          <div className="relative">
            <Search className="absolute left-4 top-1/2 -translate-y-1/2 text-gray-300" size={20} />
            <input type="text" placeholder="Buscar por título, parte ou metadados..." className="w-full pl-12 pr-4 py-4 bg-white border border-gray-100 rounded-2xl outline-none shadow-sm font-medium" value={searchTerm} onChange={e => setSearchTerm(e.target.value)} />
          </div>

          <div className="bg-white rounded-[2.5rem] border border-gray-100 shadow-xl flex-1 overflow-hidden flex flex-col min-h-0">
            <div className="overflow-y-auto flex-1 custom-scrollbar">
              <table className="w-full text-left">
                <thead className="bg-gray-50/50 sticky top-0 text-gray-400 text-[10px] uppercase font-black tracking-widest border-b z-10">
                  <tr><th className="px-8 py-6">Contrato</th><th className="px-8 py-6">Lifecycle</th><th className="px-8 py-6">Valor / Operação</th><th className="px-8 py-6 text-right">Ações</th></tr>
                </thead>
                <tbody className="divide-y divide-gray-50">
                  {filteredDocs.map((doc) => (
                    <tr key={doc.id} className="hover:bg-gray-50/80 group transition-colors">
                      <td className="px-8 py-6">
                        <div className="flex items-center gap-4">
                          <div className={`p-3 rounded-xl ${doc.fileType === 'pdf' ? 'bg-red-50 text-red-500' : 'bg-primary/5 text-primary'}`}><FileText size={20} /></div>
                          <div>
                            <p className="font-black text-gray-800 text-sm leading-tight">{doc.title}</p>
                            <p className="text-[10px] text-gray-400 font-bold uppercase tracking-widest mt-0.5">Versão {doc.version} • {doc.createdAt}</p>
                          </div>
                        </div>
                      </td>
                      <td className="px-8 py-6">
                        <div className="flex flex-col gap-1">
                          <span className={`px-4 py-1.5 rounded-full text-[9px] font-black uppercase tracking-widest ${statusConfig[doc.status].bg} ${statusConfig[doc.status].color} border border-current/10`}>
                            {statusConfig[doc.status].label}
                          </span>
                          {doc.hasCriticalClause && (
                            <span className="px-3 py-1 bg-red-50 text-red-700 rounded-full text-[8px] font-black uppercase flex items-center gap-1">
                              <ShieldAlert size={12} /> Cláusula Sensível
                            </span>
                          )}
                          {doc.warningActive && (
                            <span className="px-3 py-1 bg-amber-50 text-amber-700 rounded-full text-[8px] font-black uppercase flex items-center gap-1">
                              <AlertCircle size={12} /> Risco Declarado
                            </span>
                          )}
                        </div>
                      </td>
                      <td className="px-8 py-6">
                        <div className="flex flex-col">
                          <span className="text-[11px] font-black text-gray-800">
                            {doc.contractValue ? new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(doc.contractValue) : 'Sob Consulta'}
                          </span>
                          <span className="text-[9px] font-bold text-gray-400 uppercase tracking-tighter">{doc.operationType || 'Documento Avulso'}</span>
                        </div>
                      </td>
                      <td className="px-8 py-6 text-right">
                        <button onClick={() => setSelectedDoc(doc)} className="p-3 text-primary bg-primary/5 hover:bg-primary hover:text-white rounded-xl transition-all shadow-sm"><Eye size={18} /></button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </div>

      {/* PAINEL DE DETALHES (OVERLAY) */}
      {selectedDoc && (
        <div className="absolute inset-0 bg-white z-50 flex flex-col animate-fadeIn">
          <div className="h-20 border-b flex items-center justify-between px-10 shrink-0">
             <div className="flex items-center gap-4">
                <button onClick={() => setSelectedDoc(null)} className="p-2 hover:bg-gray-100 rounded-xl transition-all"><X size={24} /></button>
                <h2 className="font-black text-lg text-gray-800 uppercase tracking-tighter">{selectedDoc.title}</h2>
             </div>
             <div className="flex items-center gap-4">
                <button className="bg-blue-50 text-primary px-6 py-3 rounded-xl font-black text-[10px] uppercase tracking-widest flex items-center gap-2 hover:bg-blue-100 transition-all"><PlusCircle size={18} /> Gerar Aditivo</button>
                <button onClick={() => downloadFile(selectedDoc)} className="bg-primary text-white px-8 py-3 rounded-xl font-black text-[10px] uppercase tracking-widest shadow-xl flex items-center gap-2"><FileDown size={18} /> Baixar Original</button>
             </div>
          </div>
          
          <div className="flex-1 overflow-y-auto p-10 grid grid-cols-1 lg:grid-cols-3 gap-10 bg-gray-50/30">
             {/* COLUNA ESQUERDA: METADADOS */}
             <div className="lg:col-span-2 space-y-8">
                <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
                   <div className="bg-white p-6 rounded-3xl border border-gray-100 shadow-sm">
                      <p className="text-[9px] font-black text-gray-400 uppercase tracking-widest mb-1">Valor do Contrato</p>
                      <h4 className="text-xl font-black text-gray-800">{new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(selectedDoc.contractValue || 0)}</h4>
                   </div>
                   <div className="bg-white p-6 rounded-3xl border border-gray-100 shadow-sm">
                      <p className="text-[9px] font-black text-gray-400 uppercase tracking-widest mb-1">Reajuste Anual</p>
                      <h4 className="text-xl font-black text-gray-800">{selectedDoc.adjustmentIndex || 'Não Definido'}</h4>
                   </div>
                   <div className="bg-white p-6 rounded-3xl border border-gray-100 shadow-sm">
                      <p className="text-[9px] font-black text-gray-400 uppercase tracking-widest mb-1">Vigência Total</p>
                      <h4 className="text-xl font-black text-gray-800">{selectedDoc.termMonths ? `${selectedDoc.termMonths} meses` : 'Indeterminado'}</h4>
                   </div>
                </div>

                {/* Seção de Cláusulas Sensíveis */}
                <div className="bg-white p-8 rounded-[2rem] border border-gray-100 shadow-sm space-y-4">
                  <div className="flex items-center justify-between">
                    <div className="flex items-center gap-3 text-red-600">
                      <ShieldAlert size={20} />
                      <h3 className="text-[10px] font-black uppercase tracking-widest">Cláusulas Sensíveis / Fragilidade</h3>
                    </div>
                    <button 
                      type="button"
                      onClick={handleToggleCriticalClause}
                      className={`w-12 h-6 rounded-full transition-all relative ${selectedDoc.hasCriticalClause ? 'bg-red-500' : 'bg-gray-200'}`}
                    >
                      <div className={`absolute top-1 w-4 h-4 bg-white rounded-full transition-all ${selectedDoc.hasCriticalClause ? 'left-7' : 'left-1'}`}></div>
                    </button>
                  </div>
                  {selectedDoc.hasCriticalClause && (
                    <div className="space-y-2 animate-fadeIn">
                      <label className="text-[9px] font-black text-gray-400 uppercase tracking-widest">Observações sobre a fragilidade</label>
                      <textarea 
                        className="w-full p-3 bg-gray-50 border-2 border-transparent focus:border-red-500 rounded-xl min-h-[80px] text-sm font-medium"
                        placeholder="Ex: Cláusula de exclusividade ambígua, ausência de penalidade por quebra de sigilo."
                        value={selectedDoc.criticalClauseNotes || ''}
                        onChange={e => handleUpdateCriticalClauseNotes(e.target.value)}
                        onBlur={() => onSaveDocument(selectedDoc)} // Salva ao perder o foco
                      />
                      <p className="text-[8px] text-gray-400 italic">Este contrato será considerado de risco no IRJ-NJ.</p>
                    </div>
                  )}
                </div>

                <div className="bg-white p-8 rounded-[2rem] border border-gray-100 shadow-sm">
                   <h3 className="text-[10px] font-black uppercase text-gray-400 tracking-[0.3em] mb-6 flex items-center gap-2"><History size={16} /> Linha do Tempo e Versionamento</h3>
                   <div className="space-y-6">
                      {selectedDoc.history.map((h, i) => (
                        <div key={h.id} className="relative pl-8 pb-6 border-l-2 border-gray-100 last:border-0 last:pb-0">
                           <div className="absolute -left-[9px] top-0 w-4 h-4 rounded-full bg-white border-2 border-primary"></div>
                           <p className="text-xs font-black text-gray-800">{h.action}</p>
                           <p className="text-[10px] text-gray-400 font-bold uppercase mt-1">{h.userName} • {h.timestamp}</p>
                        </div>
                      ))}
                   </div>
                </div>
             </div>

             {/* COLUNA DIREITA: AÇÕES RÁPIDAS */}
             <div className="space-y-6">
                <div className="bg-white p-8 rounded-[2rem] border border-gray-100 shadow-sm">
                   <h3 className="text-[10px] font-black uppercase text-gray-400 tracking-widest mb-6">Mudar Status (Lifecycle)</h3>
                   <div className="space-y-2">
                      {(Object.keys(statusConfig) as DocumentStatus[]).map(status => (
                        <button 
                          key={status}
                          onClick={() => handleUpdateStatus(selectedDoc, status)}
                          className={`w-full text-left px-5 py-3 rounded-xl text-[10px] font-black uppercase tracking-widest transition-all ${selectedDoc.status === status ? 'bg-primary text-white shadow-lg' : 'hover:bg-gray-50 text-gray-400'}`}
                        >
                          {statusConfig[status].label}
                        </button>
                      ))}
                   </div>
                </div>

                <div className="bg-primary rounded-[2rem] p-8 text-white shadow-xl">
                   <TrendingUp size={32} className="mb-4 opacity-40" />
                   <h4 className="text-lg font-black uppercase tracking-tighter mb-2">Relatório de Risco</h4>
                   <p className="text-xs font-medium opacity-80 leading-relaxed mb-6">Analise como este contrato afeta sua exposição financeira e compliance jurídico.</p>
                   <button className="w-full bg-white text-primary py-4 rounded-xl font-black text-[10px] uppercase tracking-widest shadow-lg hover:bg-blue-50 transition-all flex items-center justify-center gap-2"><ExternalLink size={16}/> Abrir Auditoria</button>
                </div>
             </div>
          </div>
        </div>
      )}
    </div>
  );
};

export default Archive;
