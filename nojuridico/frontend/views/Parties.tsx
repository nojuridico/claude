
import React, { useState, useRef, useEffect } from 'react';
import { Search, UserPlus, Edit2, Trash2, Mail, Phone, X, Save, ShieldAlert, CheckCircle2, FileDown, Upload, HelpCircle, Users, Loader2, SearchCode, Paperclip, Building2, UserCircle, Download } from 'lucide-react';
import { Party, PartyType } from '../types';
import * as XLSX from 'xlsx';

interface PartiesProps {
  parties: Party[];
  onAddParty: (party: Party) => void;
  onUpdateParty: (party: Party) => void;
  onDeleteParty: (id: string) => void;
}

const Parties: React.FC<PartiesProps> = ({ parties, onAddParty, onUpdateParty, onDeleteParty }) => {
  const [searchTerm, setSearchTerm] = useState('');
  const [isFormOpen, setIsFormOpen] = useState(false);
  const [editingId, setEditingId] = useState<string | null>(null);
  const [error, setError] = useState('');
  const [isFetchingCNPJ, setIsFetchingCNPJ] = useState(false);
  const [isFetchingCEP, setIsFetchingCEP] = useState(false);
  const fileInputRef = useRef<HTMLInputElement>(null);

  const [formData, setFormData] = useState<Partial<Party>>({
    type: PartyType.PF,
    name: '',
    identifier: '',
    email: '',
    phone: '',
    zipCode: '',
    address: '',
    addressNumber: '',
    complement: '',
    neighborhood: '',
    city: '',
    state: '',
    representativeName: ''
  });

  const filteredParties = parties.filter(p => 
    p.name.toLowerCase().includes(searchTerm.toLowerCase()) || 
    p.identifier.includes(searchTerm)
  );

  const applyMask = (value: string, type: string) => {
    const digits = value.replace(/\D/g, '');
    if (type === 'PF') {
      return digits.slice(0, 11).replace(/(\d{3})(\d{3})(\d{3})(\d{2})/, "$1.$2.$3-$4");
    } else if (type === 'PJ') {
      return digits.slice(0, 14).replace(/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/, "$1.$2.$3/$4-$5");
    } else if (type === 'CEP') {
      return digits.slice(0, 8).replace(/(\d{5})(\d{3})/, "$1-$2");
    }
    return value;
  };

  const fetchCEPData = async (cep: string) => {
    const cleanCep = cep.replace(/\D/g, '');
    if (cleanCep.length !== 8) return;

    setIsFetchingCEP(true);
    try {
      const response = await fetch(`https://brasilapi.com.br/api/cep/v1/${cleanCep}`);
      if (response.ok) {
        const data = await response.json();
        setFormData(prev => ({
          ...prev,
          address: data.street,
          neighborhood: data.neighborhood,
          city: data.city,
          state: data.state
        }));
      }
    } catch (err) {
      console.error('Erro ao buscar CEP');
    } finally {
      setIsFetchingCEP(false);
    }
  };

  const handleFileUpload = (e: React.ChangeEvent<HTMLInputElement>, fieldPrefix: string) => {
    const file = e.target.files?.[0];
    if (!file) return;

    const reader = new FileReader();
    reader.onload = () => {
      const base64 = (reader.result as string).split(',')[1];
      setFormData(prev => ({
        ...prev,
        [`${fieldPrefix}Buffer`]: base64,
        [`${fieldPrefix}Name`]: file.name
      }));
    };
    reader.readAsDataURL(file);
  };

  const fetchCNPJData = async () => {
    const cnpj = formData.identifier?.replace(/\D/g, '');
    if (!cnpj || cnpj.length !== 14) {
      setError('Insira um CNPJ válido com 14 dígitos para buscar.');
      return;
    }

    setIsFetchingCNPJ(true);
    setError('');

    try {
      const response = await fetch(`https://brasilapi.com.br/api/cnpj/v1/${cnpj}`);
      if (!response.ok) throw new Error('CNPJ não encontrado ou erro na API');
      
      const data = await response.json();
      
      setFormData(prev => ({
        ...prev,
        name: data.razao_social || data.nome_fantasia || prev.name,
        email: data.email || prev.email,
        phone: data.ddd_telefone_1 ? `(${data.ddd_telefone_1.substring(0,2)}) ${data.ddd_telefone_1.substring(2)}` : prev.phone,
        zipCode: data.cep,
        address: data.logradouro,
        addressNumber: data.numero,
        complement: data.complemento,
        neighborhood: data.bairro,
        city: data.municipio,
        state: data.uf
      }));
    } catch (err) {
      setError('Não foi possível localizar os dados deste CNPJ.');
    } finally {
      setIsFetchingCNPJ(false);
    }
  };

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    setError('');

    if (!formData.name || !formData.identifier) {
      setError('Nome e CPF/CNPJ são obrigatórios.');
      return;
    }

    if (editingId) {
      onUpdateParty({ ...formData, id: editingId } as Party);
    } else {
      onAddParty({ ...formData, id: Date.now().toString() } as Party);
    }
    
    handleClose();
  };

  const handleEdit = (party: Party) => {
    setFormData(party);
    setEditingId(party.id);
    setIsFormOpen(true);
  };

  const handleClose = () => {
    setIsFormOpen(false);
    setEditingId(null);
    setError('');
    setFormData({ type: PartyType.PF, name: '', identifier: '', email: '', phone: '', zipCode: '', address: '', addressNumber: '', complement: '', neighborhood: '', city: '', state: '', representativeName: '' });
  };

  const downloadAttachment = (buffer?: string, name?: string) => {
    if (!buffer || !name) return;
    const link = document.createElement('a');
    link.href = `data:application/octet-stream;base64,${buffer}`;
    link.download = name;
    link.click();
  };

  return (
    <div className="space-y-6 animate-fadeIn">
      <div className="flex flex-col lg:flex-row justify-between items-start lg:items-center gap-6">
        <div className="flex items-center gap-4">
          <div className="p-4 bg-primary/10 rounded-2xl text-primary">
            <Users size={32} />
          </div>
          <div>
            <h2 className="text-2xl font-black text-gray-800 uppercase tracking-tighter">Banco de Partes</h2>
            <p className="text-gray-400 font-medium text-sm">Base centralizada de qualificações para contratos.</p>
          </div>
        </div>
        <div className="flex gap-3">
          {!isFormOpen && (
            <button 
              onClick={() => setIsFormOpen(true)}
              className="bg-primary text-white px-8 py-4 rounded-2xl font-black text-xs uppercase tracking-widest shadow-xl hover:bg-blue-800 transition-all flex items-center gap-2 active:scale-95 whitespace-nowrap"
            >
              <UserPlus size={18} /> Nova Parte
            </button>
          )}
        </div>
      </div>

      {isFormOpen && (
        <div className="bg-white p-10 rounded-[2.5rem] border-2 border-primary/5 shadow-2xl animate-fadeIn">
          <div className="flex justify-between items-center mb-8 border-b pb-4">
            <h3 className="font-black text-gray-800 text-lg uppercase tracking-widest flex items-center gap-3">
              {formData.type === PartyType.PJ ? <Building2 size={24} className="text-primary"/> : <UserCircle size={24} className="text-primary"/>}
              {editingId ? 'Editar Qualificação' : 'Cadastrar Qualificação'}
            </h3>
            <button onClick={handleClose} className="text-gray-400 hover:text-red-500"><X size={24} /></button>
          </div>

          <form onSubmit={handleSubmit} className="space-y-10">
            {error && (
              <div className="bg-red-50 text-red-600 p-4 rounded-xl text-xs font-bold flex items-center gap-3">
                <ShieldAlert size={18} /> {error}
              </div>
            )}
            
            <div className="grid grid-cols-1 md:grid-cols-3 gap-8">
              <div className="space-y-2">
                <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Personalidade Jurídica</label>
                <div className="flex gap-2">
                  <button type="button" onClick={() => setFormData({...formData, type: PartyType.PF})} className={`flex-1 py-3 rounded-xl border-2 font-black text-[9px] uppercase tracking-widest transition-all ${formData.type === PartyType.PF ? 'border-primary bg-blue-50 text-primary' : 'border-gray-100 text-gray-400'}`}>PF</button>
                  <button type="button" onClick={() => setFormData({...formData, type: PartyType.PJ})} className={`flex-1 py-3 rounded-xl border-2 font-black text-[9px] uppercase tracking-widest transition-all ${formData.type === PartyType.PJ ? 'border-primary bg-blue-50 text-primary' : 'border-gray-100 text-gray-400'}`}>PJ</button>
                </div>
              </div>

              <div className="space-y-2">
                <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">{formData.type === PartyType.PF ? 'CPF' : 'CNPJ'}</label>
                <div className="relative">
                  <input type="text" required className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-mono font-bold text-gray-700 pr-12" value={formData.identifier} onChange={e => setFormData({...formData, identifier: applyMask(e.target.value, formData.type || 'PF')})} />
                  {formData.type === PartyType.PJ && (
                    <button type="button" onClick={fetchCNPJData} className="absolute right-2 top-1/2 -translate-y-1/2 p-2 text-primary hover:bg-primary/5 rounded-lg">
                      {isFetchingCNPJ ? <Loader2 size={18} className="animate-spin" /> : <SearchCode size={18} />}
                    </button>
                  )}
                </div>
              </div>

              <div className="space-y-2">
                <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Nome / Razão Social</label>
                <input type="text" required className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold text-gray-700" value={formData.name} onChange={e => setFormData({...formData, name: e.target.value})} />
              </div>

              {formData.type === PartyType.PJ && (
                <div className="space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Representante Legal</label>
                  <input type="text" className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold text-gray-700" placeholder="Nome do representante..." value={formData.representativeName} onChange={e => setFormData({...formData, representativeName: e.target.value})} />
                </div>
              )}
            </div>

            <div className="space-y-4 border-t pt-8">
              <h4 className="text-[10px] font-black text-primary uppercase tracking-[0.2em] mb-4">Endereço e Contatos</h4>
              <div className="grid grid-cols-1 md:grid-cols-4 gap-6">
                <div className="space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">CEP</label>
                  <div className="relative">
                    <input type="text" className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold" value={formData.zipCode} onChange={e => {
                      const val = applyMask(e.target.value, 'CEP');
                      setFormData({...formData, zipCode: val});
                      if (val.replace(/\D/g, '').length === 8) fetchCEPData(val);
                    }} />
                    {isFetchingCEP && <Loader2 className="absolute right-4 top-1/2 -translate-y-1/2 animate-spin text-primary" size={18} />}
                  </div>
                </div>
                <div className="md:col-span-2 space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Logradouro (Rua/Av)</label>
                  <input type="text" className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold" value={formData.address} onChange={e => setFormData({...formData, address: e.target.value})} />
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Número</label>
                  <input type="text" className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold" value={formData.addressNumber} onChange={e => setFormData({...formData, addressNumber: e.target.value})} />
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Bairro</label>
                  <input type="text" className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold" value={formData.neighborhood} onChange={e => setFormData({...formData, neighborhood: e.target.value})} />
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Cidade</label>
                  <input type="text" className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold" value={formData.city} onChange={e => setFormData({...formData, city: e.target.value})} />
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">UF</label>
                  <input type="text" maxLength={2} className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold uppercase" value={formData.state} onChange={e => setFormData({...formData, state: e.target.value})} />
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Complemento</label>
                  <input type="text" className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold" value={formData.complement} onChange={e => setFormData({...formData, complement: e.target.value})} />
                </div>
                <div className="md:col-span-2 space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">E-mail</label>
                  <input type="email" className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold" value={formData.email} onChange={e => setFormData({...formData, email: e.target.value})} />
                </div>
                <div className="md:col-span-2 space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Telefone</label>
                  <input type="text" className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold" value={formData.phone} onChange={e => setFormData({...formData, phone: e.target.value})} />
                </div>
              </div>
            </div>

            <div className="space-y-4 border-t pt-8">
               <h4 className="text-[10px] font-black text-primary uppercase tracking-[0.2em] mb-4">Documentação Anexa</h4>
               <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
                 {formData.type === PartyType.PJ ? (
                   <>
                    <div className="space-y-2">
                       <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Cartão CNPJ</label>
                       <div className="relative">
                        <input type="file" className="hidden" id="cnpjCard" onChange={(e) => handleFileUpload(e, 'cnpjCard')} />
                        <label htmlFor="cnpjCard" className="flex items-center justify-center gap-3 p-4 bg-gray-50 border-2 border-dashed border-gray-200 rounded-xl cursor-pointer hover:border-primary transition-all">
                          <Paperclip size={18} className="text-gray-400" />
                          <span className="text-[9px] font-black uppercase text-gray-500 truncate">{formData.cnpjCardName || 'Anexar Cartão CNPJ'}</span>
                        </label>
                       </div>
                    </div>
                    <div className="space-y-2">
                       <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Contrato Social</label>
                       <div className="relative">
                        <input type="file" className="hidden" id="socialContract" onChange={(e) => handleFileUpload(e, 'socialContract')} />
                        <label htmlFor="socialContract" className="flex items-center justify-center gap-3 p-4 bg-gray-50 border-2 border-dashed border-gray-200 rounded-xl cursor-pointer hover:border-primary transition-all">
                          <Paperclip size={18} className="text-gray-400" />
                          <span className="text-[9px] font-black uppercase text-gray-500 truncate">{formData.socialContractName || 'Anexar Contrato Social'}</span>
                        </label>
                       </div>
                    </div>
                   </>
                 ) : (
                   <div className="space-y-2">
                      <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Identidade (RG/CNH)</label>
                      <div className="relative">
                        <input type="file" className="hidden" id="idDoc" onChange={(e) => handleFileUpload(e, 'idDoc')} />
                        <label htmlFor="idDoc" className="flex items-center justify-center gap-3 p-4 bg-gray-50 border-2 border-dashed border-gray-200 rounded-xl cursor-pointer hover:border-primary transition-all">
                          <Paperclip size={18} className="text-gray-400" />
                          <span className="text-[9px] font-black uppercase text-gray-500 truncate">{formData.idDocName || 'Anexar Documento ID'}</span>
                        </label>
                       </div>
                   </div>
                 )}
               </div>
            </div>

            <div className="flex justify-end gap-6 pt-6 border-t border-gray-50">
               <button type="button" onClick={handleClose} className="px-6 py-2 text-gray-400 font-black text-[10px] uppercase tracking-widest">Cancelar</button>
               <button type="submit" className="bg-primary text-white px-10 py-4 rounded-xl font-black text-[10px] uppercase tracking-widest flex items-center gap-3 hover:bg-blue-800 shadow-xl transition-all">
                 <Save size={18} /> {editingId ? 'Atualizar Dados' : 'Gravar no Banco'}
               </button>
            </div>
          </form>
        </div>
      )}

      <div className="bg-white rounded-[2.5rem] border border-gray-100 shadow-xl overflow-hidden">
        <div className="p-6 border-b border-gray-50 bg-gray-50/30">
          <div className="relative w-full max-w-md">
            <Search className="absolute left-4 top-1/2 -translate-y-1/2 text-gray-300" size={18} />
            <input 
              type="text"
              placeholder="Pesquisar por nome ou documento..."
              className="w-full pl-12 pr-4 py-3 bg-white border border-gray-200 rounded-2xl focus:ring-4 focus:ring-primary/5 outline-none transition-all text-sm font-medium"
              value={searchTerm}
              onChange={(e) => setSearchTerm(e.target.value)}
            />
          </div>
        </div>

        <div className="overflow-x-auto">
          <table className="w-full text-left">
            <thead className="bg-gray-50/50 text-gray-400 text-[10px] uppercase font-black tracking-[0.2em] border-b">
              <tr>
                <th className="px-8 py-5">Qualificação</th>
                <th className="px-8 py-5">Documento</th>
                <th className="px-8 py-5">Localidade</th>
                <th className="px-8 py-5">Anexos</th>
                <th className="px-8 py-5 text-right">Gestão</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-50">
              {filteredParties.map(party => (
                <tr key={party.id} className="hover:bg-gray-50/50 transition-colors group">
                  <td className="px-8 py-5">
                    <div className="flex items-center gap-3">
                      <div className={`w-10 h-10 rounded-xl flex items-center justify-center font-black text-xs ${party.type === PartyType.PF ? 'bg-blue-50 text-primary' : 'bg-orange-50 text-orange-600'}`}>
                        {party.type}
                      </div>
                      <div>
                        <p className="font-black text-gray-800 text-sm tracking-tight">{party.name}</p>
                        {party.representativeName && <p className="text-[9px] text-gray-400 font-bold uppercase">Rep: {party.representativeName}</p>}
                      </div>
                    </div>
                  </td>
                  <td className="px-8 py-5">
                    <span className="text-xs font-mono font-bold text-gray-500 bg-gray-100 px-3 py-1 rounded-lg">
                      {party.identifier}
                    </span>
                  </td>
                  <td className="px-8 py-5">
                    <p className="text-[11px] font-bold text-gray-600">{party.city || '—'}/{party.state || '—'}</p>
                    <p className="text-[9px] text-gray-400">{party.neighborhood || '—'}</p>
                  </td>
                  <td className="px-8 py-5">
                    <div className="flex gap-2">
                      {party.type === PartyType.PJ ? (
                        <>
                          {party.cnpjCardBuffer && <button onClick={() => downloadAttachment(party.cnpjCardBuffer, party.cnpjCardName)} className="p-1.5 bg-gray-50 rounded-lg text-primary hover:bg-primary hover:text-white transition-all" title="Baixar Cartão CNPJ"><Download size={12}/></button>}
                          {party.socialContractBuffer && <button onClick={() => downloadAttachment(party.socialContractBuffer, party.socialContractName)} className="p-1.5 bg-gray-50 rounded-lg text-primary hover:bg-primary hover:text-white transition-all" title="Baixar Contrato Social"><Download size={12}/></button>}
                        </>
                      ) : (
                        party.idDocBuffer && <button onClick={() => downloadAttachment(party.idDocBuffer, party.idDocName)} className="p-1.5 bg-gray-50 rounded-lg text-primary hover:bg-primary hover:text-white transition-all" title="Baixar Identidade"><Download size={12}/></button>
                      )}
                      {!party.cnpjCardBuffer && !party.socialContractBuffer && !party.idDocBuffer && <span className="text-[10px] text-gray-300 italic">Nenhum anexo</span>}
                    </div>
                  </td>
                  <td className="px-8 py-5 text-right">
                    <div className="flex justify-end gap-2">
                      <button onClick={() => handleEdit(party)} className="p-2.5 text-gray-400 hover:text-primary hover:bg-white hover:shadow-sm rounded-xl transition-all">
                        <Edit2 size={16} />
                      </button>
                      <button onClick={() => confirm('Excluir esta parte?') && onDeleteParty(party.id)} className="p-2.5 text-gray-400 hover:text-red-500 hover:bg-white hover:shadow-sm rounded-xl transition-all">
                        <Trash2 size={16} />
                      </button>
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          {filteredParties.length === 0 && (
            <div className="p-24 text-center">
              <Users size={48} className="mx-auto mb-4 text-gray-100" />
              <p className="text-gray-300 font-black uppercase tracking-widest text-[10px]">Nenhum registro encontrado</p>
            </div>
          )}
        </div>
      </div>
    </div>
  );
};

export default Parties;
