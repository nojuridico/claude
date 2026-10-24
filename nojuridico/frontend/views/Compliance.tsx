
import React, { useState, useEffect, useRef } from 'react';
import { 
  ShieldCheck, 
  AlertTriangle, 
  CheckCircle2, 
  Plus, 
  Upload, 
  Eye, 
  Trash2, 
  Search, 
  Calendar,
  Building2,
  FileText,
  X,
  Briefcase,
  ChevronDown,
  Info,
  ShieldAlert,
  SearchCheck,
  FileDown,
  Printer,
  Download,
  AlertCircle,
  Clock,
  Save,
  User as UserIcon
} from 'lucide-react';
import { Certificate, ComplianceStatus, Party, DependencyLevel } from '../types';
import { dbService as db } from '../services/db';
import * as XLSX from 'xlsx';

const INITIAL_CERTIFICATES: Partial<Certificate>[] = [
  { name: 'Certidão de Distribuição Cível - Estadual', category: 'Cível', issuer: 'Justiça Estadual', mandatory: true },
  { name: 'Certidão de Distribuição Cível - Federal', category: 'Cível', issuer: 'Justiça Federal', mandatory: true },
  { name: 'Certidão de Execuções Fiscais', category: 'Cível', issuer: 'Justiça Estadual', mandatory: true },
  { name: 'Certidão de Falência e Recuperação Judicial', category: 'Cível', issuer: 'Junta Comercial/Justiça', mandatory: true },
  { name: 'CND Federal (Receita/PGFN)', category: 'Fiscal Federal', issuer: 'Receita Federal', mandatory: true },
  { name: 'Certidão Previdenciária (INSS)', category: 'Fiscal Federal', issuer: 'Receita Federal', mandatory: true },
  { name: 'Certidão de Regularidade do FGTS', category: 'Fiscal Federal', issuer: 'Caixa Econômica', mandatory: true },
  { name: 'Certidão de Débitos ICMS', category: 'Fiscal Estadual', issuer: 'Sefaz Estadual', mandatory: true },
  { name: 'Certidão de Dívida Ativa Estadual', category: 'Fiscal Estadual', issuer: 'PGE', mandatory: true },
  { name: 'Certidão de Débitos ISS', category: 'Fiscal Municipal', issuer: 'Prefeitura', mandatory: true },
  { name: 'CNDT - Débitos Trabalhistas', category: 'Trabalhista', issuer: 'TST', mandatory: true },
  { name: 'Alvará de Funcionamento', category: 'Administrativa', issuer: 'Prefeitura', mandatory: true },
  { name: 'AVCB - Bombeiros', category: 'Administrativa', issuer: 'Corpo de Bombeiros', mandatory: true },
];

const Compliance: React.FC = () => {
  const [selectedPartyId, setSelectedPartyId] = useState<string>('');
  const [partiesList, setPartiesList] = useState<Party[]>([]);
  const [certificates, setCertificates] = useState<Certificate[]>([]);
  const [loading, setLoading] = useState(false);
  const [searchTerm, setSearchTerm] = useState('');
  
  // Estados para Modal de Edição
  const [editingCert, setEditingCert] = useState<Certificate | null>(null);
  const fileInputRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    loadParties();
  }, []);

  useEffect(() => {
    if (selectedPartyId) {
      loadCertificates();
    } else {
      setCertificates([]);
    }
  }, [selectedPartyId]);

  const loadParties = async () => {
    const all = await db.getAll<Party>('parties');
    setPartiesList(all);
  };

  const loadCertificates = async () => {
    setLoading(true);
    const allCerts = await db.getAll<Certificate>('certificates');
    const partyCerts = allCerts.filter(c => c.partyId === selectedPartyId);
    
    if (partyCerts.length === 0 && selectedPartyId) {
      const initial = INITIAL_CERTIFICATES.map((c, i) => ({
        ...c,
        id: `cert-${selectedPartyId}-${i}`,
        partyId: selectedPartyId,
        status: 'pendente' as ComplianceStatus,
        isActive: true,
        hasDependency: false,
        dependencyLevel: 'baixo', // Default para novas certidões
        observations: '',
        updatedAt: new Date().toLocaleDateString('pt-BR')
      } as Certificate));
      
      for (const item of initial) await db.save('certificates', item);
      setCertificates(initial);
    } else {
      setCertificates(partyCerts);
    }
    setLoading(false);
  };

  const calculateStatus = (expiryDate?: string): ComplianceStatus => {
    if (!expiryDate) return 'pendente';
    const [d, m, y] = expiryDate.split('/').map(Number);
    const expiry = new Date(y, m - 1, d);
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    
    if (expiry < today) return 'vencida';
    
    const diffTime = expiry.getTime() - today.getTime();
    const diffDays = Math.ceil(diffTime / (1000 * 60 * 60 * 24));
    
    if (diffDays <= 5) return 'a_vencer';
    return 'valida';
  };

  const handleUpdateCert = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!editingCert) return;

    const updated = {
      ...editingCert,
      status: calculateStatus(editingCert.expiryDate),
      updatedAt: new Date().toLocaleDateString('pt-BR')
    };

    await db.save('certificates', updated);
    setEditingCert(null);
    loadCertificates();
  };

  const handleFileUpload = (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file || !editingCert) return;

    const reader = new FileReader();
    reader.onload = () => {
      const base64 = (reader.result as string).split(',')[1];
      setEditingCert({
        ...editingCert,
        fileBuffer: base64,
        fileName: file.name
      });
    };
    reader.readAsDataURL(file);
  };

  const downloadFile = (cert: Certificate) => {
    if (!cert.fileBuffer) return;
    const link = document.createElement('a');
    link.href = `data:application/octet-stream;base64,${cert.fileBuffer}`;
    link.download = cert.fileName || `certidao_${cert.id}.pdf`;
    link.click();
  };

  const viewFile = (cert: Certificate) => {
    if (!cert.fileBuffer) return;
    const blob = new Blob([Uint8Array.from(atob(cert.fileBuffer), c => c.charCodeAt(0))], { type: 'application/pdf' });
    const url = URL.createObjectURL(blob);
    window.open(url, '_blank');
  };

  const filtered = certificates.filter(c => c.name.toLowerCase().includes(searchTerm.toLowerCase()));
  const selectedParty = partiesList.find(c => c.id === selectedPartyId);

  return (
    <div className="space-y-8 animate-fadeIn pb-20">
      {/* HEADER */}
      <div className="no-print flex flex-col lg:flex-row justify-between items-start lg:items-center gap-6 bg-transparent">
        <div className="flex items-center gap-4">
          <div className="p-4 bg-primary/10 rounded-2xl text-primary shadow-sm">
            <ShieldCheck size={32} />
          </div>
          <div>
            <h2 className="text-2xl font-black text-gray-800 uppercase tracking-tighter">Controle de Certidões (PF/PJ)</h2>
            <p className="text-gray-400 font-medium text-sm">Monitoramento de regularidade documental para pessoas e empresas.</p>
          </div>
        </div>

        <div className="flex flex-col md:flex-row items-center gap-4 w-full md:w-auto">
          <div className="relative w-full md:w-80">
            <UserIcon className="absolute left-4 top-1/2 -translate-y-1/2 text-primary" size={20} />
            <select 
              className="w-full pl-12 pr-10 py-4 bg-white border-2 border-primary/10 rounded-2xl appearance-none font-bold text-gray-700 outline-none focus:border-primary transition-all shadow-sm"
              value={selectedPartyId}
              onChange={(e) => setSelectedPartyId(e.target.value)}
            >
              <option value="">Selecione Parte (Física ou Jurídica)...</option>
              {partiesList.map(p => (
                <option key={p.id} value={p.id}>{p.type === 'PJ' ? '🏢' : '👤'} {p.name}</option>
              ))}
            </select>
            <ChevronDown className="absolute right-4 top-1/2 -translate-y-1/2 text-gray-300 pointer-events-none" size={18} />
          </div>
        </div>
      </div>

      {!selectedPartyId ? (
        <div className="no-print bg-white rounded-[3rem] p-24 text-center border border-gray-100 shadow-2xl space-y-6">
          <div className="bg-blue-50 w-24 h-24 rounded-[2rem] flex items-center justify-center mx-auto text-primary animate-bounce">
            <SearchCheck size={48} />
          </div>
          <div className="max-w-md mx-auto text-center">
            <h3 className="text-2xl font-black text-gray-800 uppercase tracking-tighter">Seleção de Parte</h3>
            <p className="text-gray-400 font-medium mt-2">Escolha uma Pessoa Física ou Jurídica cadastrada para visualizar o status de certidões negativas e riscos iminentes.</p>
          </div>
        </div>
      ) : (
        <>
          <div className="no-print flex flex-col md:flex-row gap-4 items-center">
            <div className="relative flex-1 w-full">
              <Search className="absolute left-4 top-1/2 -translate-y-1/2 text-gray-300" size={20} />
              <input 
                type="text" 
                placeholder="Pesquisar certidão monitorada..."
                className="w-full pl-12 pr-4 py-4 bg-white border border-gray-100 rounded-2xl outline-none shadow-sm font-medium"
                value={searchTerm}
                onChange={e => setSearchTerm(e.target.value)}
              />
            </div>
            <div className="flex gap-3 w-full md:w-auto overflow-x-auto">
              <button onClick={() => window.print()} className="bg-white text-primary border-2 border-primary/10 px-6 py-4 rounded-2xl font-black text-[10px] uppercase flex items-center gap-2 hover:bg-primary/5 transition-all whitespace-nowrap"><Printer size={18} /> Emitir Relatório</button>
            </div>
          </div>

          <div className="no-print bg-white rounded-[2.5rem] border border-gray-100 shadow-2xl overflow-hidden">
             <div className="overflow-x-auto">
                <table className="w-full text-left">
                  <thead className="bg-gray-50/50 text-gray-400 text-[10px] uppercase font-black tracking-widest border-b">
                    <tr>
                      <th className="px-8 py-6">Certidão Monitorada</th>
                      <th className="px-8 py-6">Vencimento</th>
                      <th className="px-8 py-6">Status</th>
                      <th className="px-8 py-6">Alertas</th>
                      <th className="px-8 py-6 text-right">Auditoria</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-gray-50">
                    {filtered.map((cert) => (
                      <tr key={cert.id} className="hover:bg-gray-50/50 transition-colors group">
                        <td className="px-8 py-6">
                          <div>
                            <p className="font-black text-gray-800 text-sm">{cert.name}</p>
                            <p className="text-[10px] text-primary/50 uppercase font-bold tracking-tight">{cert.issuer}</p>
                          </div>
                        </td>
                        <td className="px-8 py-6 text-xs font-bold text-gray-500">
                          {cert.expiryDate || <span className="text-gray-300 italic">Não definida</span>}
                        </td>
                        <td className="px-8 py-6">
                           <span className={`px-3 py-1 rounded-lg text-[9px] font-black uppercase border ${
                             cert.status === 'valida' ? 'bg-green-50 text-green-700 border-green-100' :
                             cert.status === 'vencida' ? 'bg-red-50 text-red-700 border-red-100' :
                             cert.status === 'a_vencer' ? 'bg-amber-50 text-amber-700 border-amber-100' :
                             'bg-gray-50 text-gray-400 border-gray-100'
                           }`}>
                             {cert.status.replace('_', ' ')}
                           </span>
                        </td>
                        <td className="px-8 py-6">
                          <div className="flex gap-2">
                            {cert.status === 'vencida' && <ShieldAlert size={18} className="text-red-500 animate-pulse" title="Certidão Vencida" />}
                            {cert.status === 'a_vencer' && <AlertCircle size={18} className="text-amber-500" title="Vence em menos de 5 dias" />}
                            {cert.hasDependency && <AlertTriangle size={18} className="text-red-600" title={`Pendência: ${cert.dependencyLevel ? cert.dependencyLevel.toUpperCase() : 'N/A'}`} />}
                          </div>
                        </td>
                        <td className="px-8 py-6 text-right">
                          <div className="flex justify-end gap-2">
                             {cert.fileBuffer && (
                               <>
                                 <button onClick={() => viewFile(cert)} className="p-2 text-gray-400 hover:text-primary transition-all"><Eye size={18} /></button>
                                 <button onClick={() => downloadFile(cert)} className="p-2 text-gray-400 hover:text-primary transition-all"><Download size={18} /></button>
                               </>
                             )}
                             <button onClick={() => setEditingCert(cert)} className="p-2 text-primary bg-primary/5 rounded-xl hover:bg-primary hover:text-white transition-all"><FileText size={18} /></button>
                          </div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
             </div>
          </div>
        </>
      )}

      {/* MODAL DE AUDITORIA DE CERTIDÃO */}
      {editingCert && (
        <div className="fixed inset-0 z-[100] flex items-center justify-center bg-primary/20 backdrop-blur-sm p-6">
          <div className="bg-white rounded-[2.5rem] w-full max-w-2xl p-10 shadow-2xl animate-fadeIn overflow-y-auto max-h-[90vh] custom-scrollbar">
            <div className="flex justify-between items-center mb-8 border-b pb-6">
               <div>
                  <h3 className="font-black text-xl text-gray-800 uppercase tracking-tighter">Auditoria de Certidão</h3>
                  <p className="text-xs text-primary font-bold uppercase tracking-widest">{editingCert.name}</p>
               </div>
               <button onClick={() => setEditingCert(null)} className="text-gray-300 hover:text-red-500"><X size={28}/></button>
            </div>

            <form onSubmit={handleUpdateCert} className="space-y-8">
               <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                  <div className="space-y-2">
                    <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Data de Emissão</label>
                    <input 
                      type="date" 
                      className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold"
                      value={editingCert.issueDate ? editingCert.issueDate.split('/').reverse().join('-') : ''}
                      onChange={e => setEditingCert({...editingCert, issueDate: e.target.value.split('-').reverse().join('/')})}
                    />
                  </div>
                  <div className="space-y-2">
                    <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Data de Vencimento</label>
                    <input 
                      type="date" 
                      className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold"
                      value={editingCert.expiryDate ? editingCert.expiryDate.split('/').reverse().join('-') : ''}
                      onChange={e => setEditingCert({...editingCert, expiryDate: e.target.value.split('-').reverse().join('/')})}
                    />
                  </div>
               </div>

               <div className="space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Anexar Documento (PDF/JPG)</label>
                  <div 
                    onClick={() => fileInputRef.current?.click()}
                    className="w-full p-10 bg-blue-50/20 border-2 border-dashed border-primary/10 rounded-2xl flex flex-col items-center justify-center cursor-pointer hover:bg-blue-50 transition-all group"
                  >
                    <Upload className="text-primary mb-2 opacity-50 group-hover:opacity-100" size={32} />
                    <p className="text-sm font-black text-primary uppercase tracking-widest">{editingCert.fileName || 'Clique para carregar certidão'}</p>
                  </div>
                  <input type="file" ref={fileInputRef} className="hidden" accept=".pdf,image/*" onChange={handleFileUpload} />
               </div>

               <div className="space-y-4">
                  <div className="flex items-center justify-between p-4 bg-gray-50 rounded-xl">
                    <div className="flex items-center gap-3">
                      <ShieldAlert size={20} className={editingCert.hasDependency ? "text-red-500" : "text-gray-300"} />
                      <span className="text-xs font-black text-gray-700 uppercase tracking-widest">Possui Apontamentos/Pendências?</span>
                    </div>
                    <button 
                      type="button"
                      onClick={() => setEditingCert({...editingCert, hasDependency: !editingCert.hasDependency})}
                      className={`w-12 h-6 rounded-full transition-all relative ${editingCert.hasDependency ? 'bg-red-500' : 'bg-gray-200'}`}
                    >
                      <div className={`absolute top-1 w-4 h-4 bg-white rounded-full transition-all ${editingCert.hasDependency ? 'left-7' : 'left-1'}`}></div>
                    </button>
                  </div>

                  {editingCert.hasDependency && (
                    <div className="space-y-2 animate-fadeIn">
                       <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Nível de Impacto da Pendência</label>
                       <select 
                         className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold text-gray-700"
                         value={editingCert.dependencyLevel || 'baixo'}
                         onChange={e => setEditingCert({...editingCert, dependencyLevel: e.target.value as DependencyLevel})}
                       >
                         <option value="baixo">Baixo</option>
                         <option value="médio">Médio</option>
                         <option value="alto">Alto</option>
                       </select>
                    </div>
                  )}

                  <div className="space-y-2">
                    <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Observações de Auditoria</label>
                    <textarea 
                      className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl min-h-[100px] font-medium"
                      placeholder="Descreva pendências ou notas importantes sobre esta certidão..."
                      value={editingCert.observations || ''}
                      onChange={e => setEditingCert({...editingCert, observations: e.target.value})}
                    />
                  </div>
               </div>

               <div className="flex gap-4 pt-6 border-t">
                  <button type="button" onClick={() => setEditingCert(null)} className="flex-1 py-4 text-[10px] font-black uppercase text-gray-400 tracking-widest">Cancelar</button>
                  <button type="submit" className="flex-2 bg-primary text-white px-10 py-4 rounded-xl font-black text-[10px] uppercase tracking-widest shadow-xl hover:bg-blue-800 transition-all flex items-center justify-center gap-2">
                    <Save size={18}/> Salvar Análise
                  </button>
               </div>
            </form>
          </div>
        </div>
      )}

      {/* PRINT VIEW (Relatório) */}
      <div className="hidden print-only p-12 max-w-5xl mx-auto">
        <div className="flex justify-between items-center border-b-4 border-primary pb-8 mb-10">
          <div className="flex items-center gap-4">
            <img src="https://i.ibb.co/QvJgfvzz/PNG023-5.png" className="h-16" alt="logo" />
            <div>
              <h1 className="text-3xl font-black text-primary tracking-tighter uppercase">Relatório de Auditoria Documental</h1>
              <p className="text-xs font-bold text-gray-400 uppercase tracking-widest">Monitoramento de Certidões Negativas</p>
            </div>
          </div>
          <div className="text-right">
            <p className="text-xs font-black text-gray-800 uppercase tracking-widest">Emissão: {new Date().toLocaleDateString('pt-BR')}</p>
          </div>
        </div>
        <div className="p-8 bg-gray-50 rounded-3xl border border-gray-100 mb-8">
            <p className="text-[10px] font-black uppercase text-gray-400 mb-2">Parte Auditada</p>
            <h3 className="text-xl font-black text-gray-800">{selectedParty?.name}</h3>
            <p className="text-sm font-bold text-primary">CPF/CNPJ: {selectedParty?.identifier}</p>
        </div>
        <div className="space-y-6">
          {certificates.map(c => (
            <div key={c.id} className="bg-white border border-gray-200 rounded-2xl p-6 shadow-sm flex flex-col gap-4 page-break-inside-avoid">
              <div className="flex justify-between items-start">
                <div>
                  <h5 className="font-black text-gray-800 text-sm mb-1 uppercase tracking-tight">{c.name}</h5>
                  <p className="text-[10px] text-gray-400 font-bold uppercase tracking-widest">{c.issuer}</p>
                </div>
                <div className={`px-4 py-1.5 rounded-full text-[9px] font-black uppercase border ${
                  c.status === 'valida' ? 'bg-green-50 text-green-700 border-green-100' :
                  c.status === 'vencida' ? 'bg-red-50 text-red-700 border-red-100' :
                  'bg-gray-50 text-gray-400 border-gray-200'
                }`}>
                  {c.status.replace('_', ' ')}
                </div>
              </div>
              <div className="grid grid-cols-3 gap-4 text-[10px]">
                <div><p className="font-black text-gray-400 uppercase mb-1">Emissão</p><p className="font-bold text-gray-700">{c.issueDate || '—'}</p></div>
                <div><p className="font-black text-gray-400 uppercase mb-1">Vencimento</p><p className="font-bold text-gray-700">{c.expiryDate || '—'}</p></div>
                <div><p className="font-black text-gray-400 uppercase mb-1">Apontamentos</p><p className="font-bold text-gray-700">{c.hasDependency ? 'SIM' : 'NÃO'}</p></div>
              </div>
              {c.observations && (
                <div className="mt-2 p-3 bg-gray-50 rounded-xl border border-gray-100">
                  <p className="text-[9px] font-black text-gray-400 uppercase mb-1">Notas de Auditoria:</p>
                  <p className="text-xs text-gray-600 font-medium italic">{c.observations}</p>
                </div>
              )}
            </div>
          ))}
        </div>
      </div>
    </div>
  );
};

export default Compliance;
