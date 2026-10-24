
import React, { useState, useEffect, useRef } from 'react';
import { 
  FileBadge, 
  Search, 
  Plus, 
  Trash2, 
  FileDown, 
  Upload, 
  Calendar, 
  User as UserIcon, 
  ShieldAlert, 
  CheckCircle2, 
  Clock, 
  X,
  FileText,
  AlertTriangle,
  ArrowRight,
  Info,
  ChevronDown,
  ChevronRight,
  FileCheck,
  Paperclip,
  Download
} from 'lucide-react';
import { Proxy, ProxyStatus, ProxyRisk, Party } from '../types';
import { dbService as db } from '../services/db';

interface ProxiesProps {
  parties: Party[];
}

const Proxies: React.FC<ProxiesProps> = ({ parties }) => {
  const [proxies, setProxies] = useState<Proxy[]>([]);
  const [searchTerm, setSearchTerm] = useState('');
  const [showAddModal, setShowAddModal] = useState(false);
  const [loading, setLoading] = useState(false);
  const [fileBase64, setFileBase64] = useState<string | undefined>(undefined);
  const [fileName, setFileName] = useState<string | undefined>(undefined);
  const fileInputRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    loadProxies();
  }, []);

  const loadProxies = async () => {
    setLoading(true);
    const all = await db.getAll<Proxy>('proxies');
    setProxies(all.sort((a,b) => b.id.localeCompare(a.id)));
    setLoading(false);
  };

  const handleFileUpload = (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;
    setFileName(file.name);
    const reader = new FileReader();
    reader.onload = () => {
      const base64 = (reader.result as string).split(',')[1];
      setFileBase64(base64);
    };
    reader.readAsDataURL(file);
  };

  const generateProxyCode = (existingProxies: Proxy[]) => {
    const year = new Date().getFullYear();
    const proxiesThisYear = existingProxies.filter(p => p.id.startsWith(`PROC-${year}`));
    const nextNumber = (proxiesThisYear.length + 1).toString().padStart(6, '0');
    return `PROC-${year}-${nextNumber}`;
  };

  const getStatus = (expiryDate?: string, revoked?: boolean): ProxyStatus => {
    if (revoked) return ProxyStatus.REVOKED;
    if (!expiryDate) return ProxyStatus.ACTIVE;
    
    const parts = expiryDate.split('/');
    if (parts.length !== 3) return ProxyStatus.ACTIVE;
    const [d, m, y] = parts.map(Number);
    const expiry = new Date(y, m - 1, d);
    const today = new Date();
    today.setHours(0,0,0,0);
    
    const diff = Math.ceil((expiry.getTime() - today.getTime()) / (1000 * 60 * 60 * 24));
    
    if (diff < 0) return ProxyStatus.EXPIRED;
    if (diff <= 30) return ProxyStatus.EXPIRING;
    return ProxyStatus.ACTIVE;
  };

  const handleSave = async (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    const f = new FormData(e.currentTarget);
    
    const grantorId = f.get('grantor') as string;
    const granteeId = f.get('grantee') as string;
    
    const grantorParty = parties.find(p => p.id === grantorId);
    const granteeParty = parties.find(p => p.id === granteeId);
    
    const expiryDateRaw = f.get('expiryDate') as string;
    const expiryDate = expiryDateRaw ? expiryDateRaw.split('-').reverse().join('/') : undefined;
    
    const newProxy: Proxy = {
      id: generateProxyCode(proxies),
      grantor: grantorParty?.name || 'Não identificado',
      grantee: granteeParty?.name || 'Não identificado',
      powers: f.get('powers') as string,
      issueDate: (f.get('issueDate') as string).split('-').reverse().join('/'),
      expiryDate: expiryDate,
      status: getStatus(expiryDate),
      risk: f.get('risk') as ProxyRisk,
      attachmentBuffer: fileBase64,
      attachmentName: fileName,
      createdAt: new Date().toLocaleDateString('pt-BR')
    };

    await db.save('proxies', newProxy);
    setShowAddModal(false);
    setFileBase64(undefined);
    setFileName(undefined);
    loadProxies();
  };

  const downloadProxy = (proxy: Proxy) => {
    if (proxy.attachmentBuffer) {
      const link = document.createElement('a');
      link.href = `data:application/octet-stream;base64,${proxy.attachmentBuffer}`;
      link.download = proxy.attachmentName || `procuracao_${proxy.id}.pdf`;
      link.click();
    } else {
      const content = `
INSTRUMENTO PARTICULAR DE PROCURAÇÃO

OUTORGANTE: ${proxy.grantor}
OUTORGADO: ${proxy.grantee}

Pelo presente instrumento particular de procuração, o OUTORGANTE nomeia e constitui o OUTORGADO como seu bastante procurador, para o fim especial de:
${proxy.powers}

Data de Emissão: ${proxy.issueDate}
Validade: ${proxy.expiryDate || 'Indeterminada'}

Brasília, ${new Date().toLocaleDateString('pt-BR')}.
_______________________________________
Assinatura do Outorgante
      `;
      const blob = new Blob([content], { type: 'text/plain' });
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = `procuracao_gerada_${proxy.id}.txt`;
      link.click();
      URL.revokeObjectURL(url);
    }
  };

  const handleDelete = async (id: string) => {
    if (window.confirm('Excluir este registro de procuração permanentemente?')) {
      await db.delete('proxies', id);
      loadProxies();
    }
  };

  const filtered = proxies.filter(p => 
    p.grantor.toLowerCase().includes(searchTerm.toLowerCase()) || 
    p.grantee.toLowerCase().includes(searchTerm.toLowerCase()) ||
    p.id.includes(searchTerm)
  );

  const stats = {
    total: proxies.length,
    active: proxies.filter(p => p.status === ProxyStatus.ACTIVE).length,
    expiring: proxies.filter(p => p.status === ProxyStatus.EXPIRING).length,
    expired: proxies.filter(p => p.status === ProxyStatus.EXPIRED).length,
  };

  return (
    <div className="space-y-8 animate-fadeIn">
      {/* CABEÇALHO TOTALMENTE TRANSPARENTE E LIMPO */}
      <div className="flex flex-col lg:flex-row justify-between items-start lg:items-center gap-6 bg-transparent">
        <div className="flex items-center gap-4">
          <div className="p-4 bg-primary/5 rounded-2xl text-primary">
            <FileBadge size={32} />
          </div>
          <div>
            <h2 className="text-2xl font-black text-gray-800 uppercase tracking-tighter">Controle de Procurações</h2>
            <p className="text-gray-400 font-medium text-sm">Gestão de mandatos, validades e alçadas de poderes.</p>
          </div>
        </div>
        <button 
          onClick={() => setShowAddModal(true)}
          className="bg-primary text-white px-8 py-4 rounded-2xl font-black text-xs uppercase tracking-widest shadow-xl hover:bg-blue-800 transition-all flex items-center gap-2 active:scale-95"
        >
          <Plus size={20} />
          Nova Procuração
        </button>
      </div>

      <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6">
        <div className="bg-white p-6 rounded-[2rem] border border-gray-100 shadow-lg flex items-center gap-4">
          <div className="bg-blue-50 p-4 rounded-2xl text-primary"><FileText size={24} /></div>
          <div>
            <p className="text-[9px] font-black uppercase text-gray-400 tracking-widest leading-none mb-1">Total Base</p>
            <h3 className="text-2xl font-black text-gray-800 tracking-tighter">{stats.total}</h3>
          </div>
        </div>
        <div className="bg-white p-6 rounded-[2rem] border border-gray-100 shadow-lg flex items-center gap-4">
          <div className="bg-green-50 p-4 rounded-2xl text-green-600"><CheckCircle2 size={24} /></div>
          <div>
            <p className="text-[9px] font-black uppercase text-gray-400 tracking-widest leading-none mb-1">Mandatos Ativos</p>
            <h3 className="text-2xl font-black text-gray-800 tracking-tighter">{stats.active}</h3>
          </div>
        </div>
        <div className="bg-white p-6 rounded-[2rem] border border-gray-100 shadow-lg flex items-center gap-4 border-l-4 border-l-amber-500">
          <div className="bg-amber-50 p-4 rounded-2xl text-amber-600"><Clock size={24} /></div>
          <div>
            <p className="text-[9px] font-black uppercase text-gray-400 tracking-widest leading-none mb-1">A Vencer (30d)</p>
            <h3 className="text-2xl font-black text-gray-800 tracking-tighter">{stats.expiring}</h3>
          </div>
        </div>
        <div className="bg-white p-6 rounded-[2rem] border border-gray-100 shadow-lg flex items-center gap-4 border-l-4 border-l-red-500">
          <div className="bg-red-50 p-4 rounded-2xl text-red-600"><AlertTriangle size={24} /></div>
          <div>
            <p className="text-[9px] font-black uppercase text-gray-400 tracking-widest leading-none mb-1">Expiradas</p>
            <h3 className="text-2xl font-black text-gray-800 tracking-tighter">{stats.expired}</h3>
          </div>
        </div>
      </div>

      <div className="space-y-6">
        <div className="relative">
          <Search className="absolute left-4 top-1/2 -translate-y-1/2 text-gray-300" size={20} />
          <input 
            type="text" 
            placeholder="Pesquisar por código, outorgante ou outorgado..."
            className="w-full pl-12 pr-4 py-4 bg-white border border-gray-100 rounded-2xl outline-none shadow-sm font-medium"
            value={searchTerm}
            onChange={e => setSearchTerm(e.target.value)}
          />
        </div>

        <div className="bg-white rounded-[2.5rem] border border-gray-100 shadow-2xl overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-left">
              <thead className="bg-gray-50/50 text-gray-400 text-[10px] uppercase font-black tracking-widest border-b">
                <tr>
                  <th className="px-8 py-6">Código / Validade</th>
                  <th className="px-8 py-6">Outorgante / Outorgado</th>
                  <th className="px-8 py-6">Poderes / Risco</th>
                  <th className="px-8 py-6 text-right">Ações</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-50">
                {filtered.map((proxy) => (
                  <tr key={proxy.id} className="hover:bg-gray-50/50 transition-colors group">
                    <td className="px-8 py-6">
                      <p className="font-black text-gray-800 text-xs tracking-widest">{proxy.id}</p>
                      <div className="flex items-center gap-2 mt-2">
                        <span className={`px-2 py-0.5 rounded-full text-[8px] font-black uppercase ${
                          proxy.status === ProxyStatus.ACTIVE ? 'bg-green-50 text-green-600' :
                          proxy.status === ProxyStatus.EXPIRING ? 'bg-amber-50 text-amber-600' :
                          'bg-red-50 text-red-600'
                        }`}>
                          {proxy.status}
                        </span>
                        <p className="text-[10px] text-gray-400 font-bold">{proxy.expiryDate || 'Indeterminado'}</p>
                      </div>
                    </td>
                    <td className="px-8 py-6">
                      <div className="space-y-1">
                        <p className="text-[10px] font-black text-gray-800 flex items-center gap-2">
                          <span className="text-primary/40 uppercase text-[8px]">De:</span> {proxy.grantor}
                        </p>
                        <p className="text-[10px] font-black text-gray-500 flex items-center gap-2">
                          <span className="text-primary/40 uppercase text-[8px]">Para:</span> {proxy.grantee}
                        </p>
                      </div>
                    </td>
                    <td className="px-8 py-6">
                      <div className="flex items-center gap-3 mb-2">
                        {proxy.attachmentBuffer ? (
                           <div className="flex items-center gap-1.5 px-2 py-1 bg-blue-50 rounded-lg text-[8px] font-black text-primary uppercase border border-primary/10">
                              <Paperclip size={10} /> Arquivo Externo
                           </div>
                        ) : (
                           <div className="flex items-center gap-1.5 px-2 py-1 bg-purple-50 rounded-lg text-[8px] font-black text-purple-700 uppercase border border-purple-100">
                              <FileCheck size={10} /> Gerado NJ
                           </div>
                        )}
                      </div>
                      <p className="text-[10px] text-gray-400 truncate max-w-[200px] mb-2">{proxy.powers}</p>
                      <span className={`px-3 py-1 rounded-lg text-[9px] font-black uppercase tracking-widest ${
                        proxy.risk === ProxyRisk.LOW ? 'bg-green-50 text-green-700' :
                        proxy.risk === ProxyRisk.MEDIUM ? 'bg-amber-50 text-amber-700' :
                        'bg-red-50 text-red-700'
                      }`}>
                        Risco {proxy.risk}
                      </span>
                    </td>
                    <td className="px-8 py-6 text-right">
                      <div className="flex justify-end gap-2">
                        <button onClick={() => downloadProxy(proxy)} className="p-2 text-primary hover:bg-primary/10 rounded-xl transition-all" title={proxy.attachmentBuffer ? "Baixar Anexo" : "Baixar Procuração NJ"}>
                          <Download size={18}/>
                        </button>
                        <button onClick={() => handleDelete(proxy.id)} className="p-2 text-gray-300 hover:text-red-500 transition-all"><Trash2 size={18}/></button>
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      </div>

      {showAddModal && (
        <div className="fixed inset-0 z-[100] flex items-center justify-center bg-primary/20 backdrop-blur-sm p-6">
          <div className="bg-white rounded-[2.5rem] w-full max-w-3xl p-10 shadow-2xl animate-fadeIn max-h-[90vh] overflow-y-auto custom-scrollbar">
            <div className="flex justify-between items-center mb-8 border-b border-gray-100 pb-6">
              <h3 className="font-black text-2xl text-gray-800 uppercase tracking-tighter">Nova Procuração</h3>
              <button onClick={() => setShowAddModal(false)} className="text-gray-300 hover:text-red-500 transition-colors"><X size={28} /></button>
            </div>
            <form onSubmit={handleSave} className="space-y-8">
              <div className="grid grid-cols-1 md:grid-cols-2 gap-8">
                <div className="space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Outorgante (Parte do Sistema)</label>
                  <select name="grantor" required className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold outline-none transition-all appearance-none">
                    <option value="">Selecione a parte...</option>
                    {parties.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
                  </select>
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Outorgado (Parte do Sistema)</label>
                  <select name="grantee" required className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold outline-none transition-all appearance-none">
                    <option value="">Selecione a parte...</option>
                    {parties.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
                  </select>
                </div>
              </div>

              <div className="space-y-2">
                <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Anexar Procuração Externa</label>
                <div 
                  onClick={() => fileInputRef.current?.click()}
                  className="w-full p-8 bg-blue-50/20 border-2 border-dashed border-primary/10 rounded-[2rem] flex flex-col items-center justify-center cursor-pointer hover:bg-blue-50 transition-all group"
                >
                  <Upload className="text-primary mb-2 opacity-50 group-hover:opacity-100" size={32} />
                  <p className="text-sm font-black text-primary uppercase tracking-widest">{fileName || 'Clique para selecionar arquivo'}</p>
                  <p className="text-[9px] text-gray-400 font-bold mt-1 uppercase">PDF ou Imagem (Procuração já assinada e digitalizada)</p>
                </div>
                <input type="file" ref={fileInputRef} className="hidden" accept=".pdf,image/*" onChange={handleFileUpload} />
              </div>
              
              <div className="space-y-2">
                <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Poderes Outorgados</label>
                <textarea name="powers" required className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl min-h-[120px] font-medium transition-all" placeholder="Especifique as alçadas e finalidades para o mandato..." />
              </div>

              <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
                <div className="space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Data de Emissão</label>
                  <input name="issueDate" type="date" required className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold" />
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Vigência (Validade)</label>
                  <input name="expiryDate" type="date" className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold" />
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Nível de Risco</label>
                  <select name="risk" className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold appearance-none">
                    <option value={ProxyRisk.LOW}>Risco Baixo</option>
                    <option value={ProxyRisk.MEDIUM}>Risco Médio</option>
                    <option value={ProxyRisk.HIGH}>Risco Alto</option>
                  </select>
                </div>
              </div>

              <div className="flex gap-4 pt-6">
                 <button type="button" onClick={() => setShowAddModal(false)} className="flex-1 py-5 text-[10px] font-black uppercase text-gray-300 tracking-widest hover:text-gray-500 transition-all">Descartar</button>
                 <button type="submit" className="flex-[2] bg-primary text-white py-5 rounded-2xl font-black uppercase tracking-widest shadow-xl hover:bg-blue-800 transition-all flex items-center justify-center gap-3">
                   <FileCheck size={20} /> Registrar Procuração
                 </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
};

export default Proxies;
