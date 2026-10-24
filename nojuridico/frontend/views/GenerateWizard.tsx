
import React, { useState, useRef, useEffect } from 'react';
import { 
  ChevronRight, 
  ChevronLeft, 
  Check, 
  Users, 
  Edit3, 
  Loader2, 
  FileText, 
  Bold, 
  Italic, 
  Type, 
  Plus, 
  Trash2,
  AlertCircle,
  TrendingUp,
  HandCoins,
  ShieldCheck,
  Clock,
  Send,
  Mail,
  Smartphone
} from 'lucide-react';
import { Template, Party, Document, FieldType, DocumentStatus } from '../types';
import { GoogleGenAI } from "@google/genai";
import PizZip from 'pizzip';
import Docxtemplater from 'docxtemplater';

interface GenerateWizardProps {
  templates: Template[];
  parties: Party[];
  onComplete: (doc: Document) => void;
  onCancel: () => void;
}

const GenerateWizard: React.FC<GenerateWizardProps> = ({ templates, parties, onComplete, onCancel }) => {
  const [step, setStep] = useState(1);
  const [selectedTemplate, setSelectedTemplate] = useState<Template | null>(null);
  const [partyRoles, setPartyRoles] = useState<string[]>(['Contratante', 'Contratado']);
  const [selectedParties, setSelectedParties] = useState<Record<string, string>>({});
  const [fieldValues, setFieldValues] = useState<Record<string, string>>({});
  const [documentTitle, setDocumentTitle] = useState('');
  
  const [contractValue, setContractValue] = useState<number>(0);
  const [adjustmentIndex, setAdjustmentIndex] = useState('IGP-M');
  const [termMonths, setTermMonths] = useState<number>(12);
  const [operationType, setOperationType] = useState('Venda/Serviço');

  const [isGenerating, setIsGenerating] = useState(false);
  const [generatedContent, setGeneratedContent] = useState<string>("");
  const [finalDocxBase64, setFinalDocxBase64] = useState<string | null>(null);
  const [error, setError] = useState('');
  const editorRef = useRef<HTMLDivElement>(null);

  // Estados da Assinatura
  const [signatureMethod, setSignatureMethod] = useState<'email' | 'whatsapp'>('email');
  const [signingEmails, setSigningEmails] = useState<Record<string, string>>({});

  useEffect(() => {
    if (selectedTemplate && !documentTitle) {
      setDocumentTitle(`${selectedTemplate.name} - ${new Date().toLocaleDateString('pt-BR')}`);
    }
  }, [selectedTemplate]);

  const handleGenerate = async () => {
    setIsGenerating(true);
    setError('');
    try {
      const data: Record<string, any> = { 
        ...fieldValues,
        valor_contrato: new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(contractValue),
        prazo_meses: termMonths,
        indice_reajuste: adjustmentIndex,
        tipo_operacao: operationType
      };
      
      const emailMap: Record<string, string> = {};
      Object.entries(selectedParties).forEach(([role, id]) => {
        const party = parties.find(p => p.id === id);
        if (party) {
          const slug = role.toLowerCase().normalize("NFD").replace(/[\u0300-\u036f]/g, "").replace(/\s+/g, "_");
          data[`${slug}_nome`] = party.name;
          data[`${slug}_identificador`] = party.identifier;
          data[`${slug}_email`] = party.email;
          data[`${slug}_endereco`] = party.address || 'Não informado';
          emailMap[role] = party.email;
        }
      });
      setSigningEmails(emailMap);

      if (selectedTemplate?.docxBuffer) {
        const binaryString = window.atob(selectedTemplate.docxBuffer);
        const bytes = new Uint8Array(binaryString.length);
        for (let i = 0; i < binaryString.length; i++) bytes[i] = binaryString.charCodeAt(i);
        const zip = new PizZip(bytes.buffer);
        // @ts-ignore
        const DocxConstructor = Docxtemplater.default || Docxtemplater;
        const doc = new DocxConstructor(zip, { paragraphLoop: true, linebreaks: true });
        doc.setData(data);
        doc.render();
        setFinalDocxBase64(doc.getZip().generate({ type: "base64" }));
      }

      const ai = new GoogleGenAI({ apiKey: process.env.API_KEY });
      const prompt = `Atue como um redator jurídico. Preencha o modelo HTML substituindo as tags {{variavel}} pelos valores correspondentes.
      DADOS: ${JSON.stringify(data)}
      MODELO: ${selectedTemplate?.contentTemplate}
      RETORNE APENAS O HTML FINAL PREENCHIDO.`;
      
      const response = await ai.models.generateContent({ 
        model: 'gemini-3-flash-preview', 
        contents: prompt,
        config: { temperature: 0.1 }
      });
      
      setGeneratedContent(response.text || "");
      setStep(4);
    } catch (error) {
      setError('Erro ao processar IA. Verifique os dados.');
    } finally {
      setIsGenerating(false);
    }
  };

  const handleFinish = () => {
    if (!selectedTemplate) return;
    onComplete({
      id: Date.now().toString(),
      templateId: selectedTemplate.id,
      templateName: selectedTemplate.name,
      title: documentTitle,
      status: 'enviado_assinatura',
      content: editorRef.current?.innerHTML || generatedContent,
      docxBuffer: finalDocxBase64 || undefined,
      parties: Object.entries(selectedParties).map(([role, partyId]) => ({ partyId, role })),
      values: fieldValues,
      contractValue,
      adjustmentIndex,
      termMonths,
      operationType,
      version: 1,
      history: [
        { id: Date.now().toString(), action: 'Documento Gerado', userName: 'Sistema', timestamp: new Date().toLocaleString() },
        { id: (Date.now() + 1).toString(), action: 'Enviado para Assinatura Digital', userName: 'Sistema', timestamp: new Date().toLocaleString() }
      ],
      createdAt: new Date().toLocaleDateString('pt-BR'),
      createdBy: 'Sistema'
    });
  };

  return (
    <div className="max-w-5xl mx-auto py-8">
      <div className="flex items-center justify-between mb-12 px-10">
        {[1, 2, 3, 4, 5].map((s) => (
          <div key={s} className={`flex items-center gap-3 ${step >= s ? 'text-primary' : 'text-gray-300'}`}>
            <div className={`w-10 h-10 rounded-full flex items-center justify-center border-2 font-black transition-all ${step >= s ? 'border-primary bg-primary text-white shadow-xl' : 'border-gray-200'}`}>{s}</div>
            <span className="text-[10px] font-black uppercase tracking-widest hidden md:block">{['Modelo', 'Partes', 'Metadados', 'Revisão', 'Assinatura'][s-1]}</span>
          </div>
        ))}
      </div>

      <div className="bg-white rounded-[2.5rem] shadow-2xl overflow-hidden border border-gray-100 flex flex-col min-h-[600px]">
        <div className="p-12 flex-1">
          {error && <div className="mb-6 bg-red-50 text-red-600 p-4 rounded-xl text-xs font-bold flex items-center gap-3"><AlertCircle size={18} /> {error}</div>}

          {step === 1 && (
            <div className="grid grid-cols-1 md:grid-cols-2 gap-8 animate-fadeIn">
              {templates.map(t => (
                <button key={t.id} onClick={() => setSelectedTemplate(t)} className={`p-10 border-2 rounded-[2rem] text-left transition-all ${selectedTemplate?.id === t.id ? 'border-primary bg-blue-50/50 shadow-xl' : 'border-gray-100 hover:border-primary/20 hover:bg-gray-50'}`}>
                  <FileText className={`mb-6 ${selectedTemplate?.id === t.id ? 'text-primary' : 'text-gray-300'}`} size={40} />
                  <p className="font-black text-gray-800 text-xl leading-tight mb-2">{t.name}</p>
                  <p className="text-[10px] text-gray-400 font-black uppercase tracking-widest">{t.category}</p>
                </button>
              ))}
            </div>
          )}

          {step === 2 && (
            <div className="space-y-10 max-w-2xl mx-auto animate-fadeIn">
              <div className="flex justify-between items-center border-b pb-6">
                <h3 className="font-black text-gray-800 uppercase text-xs tracking-widest">Partes Envolvidas</h3>
                <button onClick={() => setPartyRoles([...partyRoles, `Parte ${partyRoles.length + 1}`])} className="text-[10px] font-black uppercase text-primary bg-blue-50 px-4 py-2 rounded-xl">+ Add Papel</button>
              </div>
              <div className="space-y-8">
                {partyRoles.map((role, i) => (
                  <div key={i} className="space-y-3">
                    <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">{role}</label>
                    <select className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold" value={selectedParties[role] || ''} onChange={e => setSelectedParties({...selectedParties, [role]: e.target.value})}>
                      <option value="">Selecionar parte...</option>
                      {parties.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
                    </select>
                  </div>
                ))}
              </div>
            </div>
          )}

          {step === 3 && (
            <div className="space-y-12 animate-fadeIn">
              <div className="grid grid-cols-1 md:grid-cols-2 gap-8 bg-gray-50/50 p-10 rounded-[2.5rem] border border-gray-100 shadow-inner">
                 <div className="space-y-2">
                    <label className="text-[10px] font-black text-primary uppercase tracking-widest flex items-center gap-2"><HandCoins size={14} /> Valor Total (BRL)</label>
                    <input type="number" className="w-full p-4 bg-white border-2 border-transparent focus:border-primary rounded-xl font-black text-xl outline-none transition-all" value={contractValue} onChange={e => setContractValue(Number(e.target.value))} />
                 </div>
                 <div className="space-y-2">
                    <label className="text-[10px] font-black text-primary uppercase tracking-widest flex items-center gap-2"><TrendingUp size={14} /> Índice de Reajuste</label>
                    <select className="w-full p-4 bg-white border-2 border-transparent focus:border-primary rounded-xl font-bold outline-none" value={adjustmentIndex} onChange={e => setAdjustmentIndex(e.target.value)}>
                      <option>IGP-M</option><option>IPCA</option><option>SELIC</option><option>Pre-fixado</option>
                    </select>
                 </div>
                 <div className="space-y-2">
                    <label className="text-[10px] font-black text-primary uppercase tracking-widest flex items-center gap-2"><Clock size={14} /> Prazo (Meses)</label>
                    <input type="number" className="w-full p-4 bg-white border-2 border-transparent focus:border-primary rounded-xl font-bold" value={termMonths} onChange={e => setTermMonths(Number(e.target.value))} />
                 </div>
                 <div className="space-y-2">
                    <label className="text-[10px] font-black text-primary uppercase tracking-widest flex items-center gap-2"><ShieldCheck size={14} /> Tipo de Operação</label>
                    <select className="w-full p-4 bg-white border-2 border-transparent focus:border-primary rounded-xl font-bold outline-none" value={operationType} onChange={e => setOperationType(e.target.value)}>
                      <option>Venda/Serviço</option><option>Locação</option><option>Parceria</option><option>Trabalhista</option>
                    </select>
                 </div>
              </div>

              <div className="grid grid-cols-1 md:grid-cols-2 gap-8 px-4">
                <div className="md:col-span-2 space-y-2">
                   <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">Título do Documento</label>
                   <input type="text" className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold outline-none" value={documentTitle} onChange={e => setDocumentTitle(e.target.value)} />
                </div>
                {selectedTemplate?.fields.map(f => (
                  <div key={f.id} className="space-y-2">
                    <label className="text-[10px] font-black text-gray-500 uppercase tracking-widest">{f.label}</label>
                    <input type={f.type === FieldType.DATE ? 'date' : 'text'} className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl outline-none font-bold text-gray-700" value={fieldValues[f.variableName] || ''} onChange={e => setFieldValues({...fieldValues, [f.variableName]: e.target.value})} />
                  </div>
                ))}
              </div>
            </div>
          )}

          {step === 4 && (
            <div className="animate-fadeIn space-y-6 h-full">
              <div ref={editorRef} contentEditable className="juridico-font min-h-[500px] p-16 border border-gray-50 rounded-3xl outline-none shadow-inner text-justify leading-relaxed bg-white overflow-y-auto" style={{ fontFamily: 'Calibri, sans-serif', fontSize: '11pt' }} dangerouslySetInnerHTML={{ __html: generatedContent }} />
            </div>
          )}

          {step === 5 && (
            <div className="space-y-10 max-w-2xl mx-auto animate-fadeIn">
               <div className="text-center space-y-4 mb-10">
                  <div className="w-20 h-20 bg-primary/10 rounded-[2rem] flex items-center justify-center mx-auto text-primary">
                    <Send size={32} />
                  </div>
                  <h3 className="font-black text-2xl text-gray-800 uppercase tracking-tighter">Assinatura Digital</h3>
                  <p className="text-gray-400 text-sm font-medium">Configure como deseja que as partes assinem este contrato.</p>
               </div>

               <div className="grid grid-cols-2 gap-4 mb-8">
                  <button 
                    onClick={() => setSignatureMethod('email')}
                    className={`p-6 rounded-[2rem] border-2 flex flex-col items-center gap-3 transition-all ${signatureMethod === 'email' ? 'border-primary bg-blue-50 text-primary shadow-lg' : 'border-gray-100 text-gray-400'}`}
                  >
                    <Mail size={24} />
                    <span className="text-[10px] font-black uppercase tracking-widest">Via E-mail</span>
                  </button>
                  <button 
                    onClick={() => setSignatureMethod('whatsapp')}
                    className={`p-6 rounded-[2rem] border-2 flex flex-col items-center gap-3 transition-all ${signatureMethod === 'whatsapp' ? 'border-primary bg-blue-50 text-primary shadow-lg' : 'border-gray-100 text-gray-400'}`}
                  >
                    <Smartphone size={24} />
                    <span className="text-[10px] font-black uppercase tracking-widest">Via WhatsApp</span>
                  </button>
               </div>

               <div className="space-y-6">
                  {Object.keys(selectedParties).map(role => (
                    <div key={role} className="space-y-2">
                       <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest">{role}</label>
                       <input 
                        type="text" 
                        className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary rounded-xl font-bold" 
                        value={signingEmails[role] || ''} 
                        onChange={e => setSigningEmails({...signingEmails, [role]: e.target.value})}
                        placeholder={signatureMethod === 'email' ? 'E-mail para assinatura' : 'Telefone com DDD'}
                       />
                    </div>
                  ))}
               </div>
            </div>
          )}
        </div>

        <div className="px-12 py-10 bg-gray-50/50 border-t flex justify-between items-center">
          <button onClick={() => setStep(Math.max(1, step - 1))} className="text-[10px] font-black text-gray-400 uppercase tracking-[0.3em] hover:text-primary transition-all flex items-center gap-3"><ChevronLeft size={18} /> Voltar</button>
          <div className="flex gap-6">
            {step < 3 ? <button onClick={() => setStep(step + 1)} className="bg-primary text-white px-12 py-5 rounded-2xl font-black text-[10px] uppercase tracking-widest shadow-xl hover:bg-blue-800 transition-all">Continuar</button> :
             step === 3 ? <button onClick={handleGenerate} disabled={isGenerating} className="bg-primary text-white px-12 py-5 rounded-2xl font-black text-[10px] uppercase tracking-widest shadow-xl hover:bg-blue-800 transition-all disabled:opacity-70 flex items-center gap-3">{isGenerating ? <Loader2 className="animate-spin" size={20} /> : 'Gerar e Analisar'}</button> :
             step === 4 ? <button onClick={() => setStep(5)} className="bg-primary text-white px-12 py-5 rounded-2xl font-black text-[10px] uppercase tracking-widest shadow-xl hover:bg-blue-800 transition-all">Prosseguir para Assinatura</button> :
             <button onClick={handleFinish} className="bg-green-600 text-white px-16 py-5 rounded-2xl font-black text-[10px] uppercase tracking-widest shadow-xl hover:bg-green-700 transition-all flex items-center gap-3"><Check size={20} /> Finalizar e Enviar</button>}
          </div>
        </div>
      </div>
    </div>
  );
};

export default GenerateWizard;
