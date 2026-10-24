
import React, { useState } from 'react';
import { 
  MessageSquare, 
  Send, 
  Paperclip, 
  Mic, 
  AlertCircle, 
  CheckCircle2, 
  X, 
  Phone, 
  Clock, 
  Search,
  ChevronRight,
  ShieldAlert,
  FileText,
  HelpCircle
} from 'lucide-react';

const JURIDICAL_AREAS = [
  'Contratos',
  'Trabalhista',
  'Societário',
  'Consumidor',
  'Imobiliário',
  'Tributário',
  'Compliance / Riscos',
  'Outro'
];

const Tickets: React.FC = () => {
  const [step, setStep] = useState<'form' | 'success'>('form');
  const [loading, setLoading] = useState(false);
  const [protocol, setProtocol] = useState('');
  const [formData, setFormData] = useState({
    title: '',
    area: '',
    description: '',
    priority: 'Média'
  });

  const generateProtocol = () => {
    const date = new Date();
    const year = date.getFullYear();
    const random = Math.floor(Math.random() * 10000).toString().padStart(4, '0');
    return `AT-${year}-${random}`;
  };

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    setLoading(true);
    
    // Simulação de processamento da solicitação
    setTimeout(() => {
      const newProtocol = generateProtocol();
      setProtocol(newProtocol);
      setLoading(false);
      setStep('success');
    }, 1500);
  };

  const handleWhatsApp = () => {
    const text = encodeURIComponent(
      `Olá! Gostaria de falar sobre o atendimento jurídico: *${protocol || 'Novo'}*\n` +
      `*Assunto:* ${formData.title}\n` +
      `*Área:* ${formData.area}\n` +
      `*Prioridade:* ${formData.priority}\n\n` +
      `Já registrei os detalhes no sistema NOJURÍDICO e aguardo retorno.`
    );
    window.open(`https://wa.me/5500000000000?text=${text}`, '_blank');
  };

  if (step === 'success') {
    return (
      <div className="h-full flex items-center justify-center animate-fadeIn p-6">
        <div className="bg-white rounded-[3rem] shadow-2xl border border-gray-100 p-16 max-w-2xl text-center space-y-8">
          <div className="bg-green-50 w-24 h-24 rounded-[2rem] flex items-center justify-center mx-auto text-green-500 animate-bounce">
            <CheckCircle2 size={48} />
          </div>
          <div className="space-y-4">
            <h2 className="text-3xl font-black text-gray-800 uppercase tracking-tighter">Atendimento Iniciado!</h2>
            <p className="text-gray-400 font-medium">Sua solicitação foi registrada com sucesso em nossa central.</p>
          </div>
          
          <div className="bg-gray-50 p-8 rounded-3xl border border-gray-100 inline-block">
            <p className="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-1">Seu Protocolo de Atendimento</p>
            <h3 className="text-2xl font-black text-primary tracking-[0.2em]">{protocol}</h3>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <button 
              onClick={() => { setStep('form'); setFormData({title: '', area: '', description: '', priority: 'Média'}); }}
              className="px-8 py-5 rounded-2xl font-black text-[10px] uppercase tracking-widest border-2 border-gray-100 text-gray-400 hover:bg-gray-50 transition-all"
            >
              Novo Atendimento
            </button>
            <button 
              onClick={handleWhatsApp}
              className="bg-green-500 text-white px-8 py-5 rounded-2xl font-black text-[10px] uppercase tracking-widest shadow-xl hover:bg-green-600 transition-all flex items-center justify-center gap-2"
            >
              <Phone size={18} /> Falar no WhatsApp
            </button>
          </div>
        </div>
      </div>
    );
  }

  return (
    <div className="max-w-6xl mx-auto space-y-8 animate-fadeIn pb-20">
      <div className="flex items-center gap-4">
        <div className="p-4 bg-primary/10 rounded-2xl text-primary shadow-sm">
          <MessageSquare size={32} />
        </div>
        <div>
          <h2 className="text-2xl font-black text-gray-800 uppercase tracking-tighter">Atendimento Jurídico</h2>
          <p className="text-gray-400 font-medium text-sm">Explique sua dúvida de forma simples. Nossa equipe analisará e responderá em breve.</p>
        </div>
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-8">
        {/* Formulário Principal */}
        <div className="lg:col-span-2 space-y-6">
          <form onSubmit={handleSubmit} className="bg-white rounded-[2.5rem] shadow-xl border border-gray-100 overflow-hidden">
            <div className="p-12 space-y-8">
              <div className="grid grid-cols-1 md:grid-cols-2 gap-8">
                <div className="space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest px-1">Título da Dúvida</label>
                  <input 
                    required
                    type="text" 
                    placeholder="Ex: Dúvida sobre contrato de aluguel"
                    className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary focus:bg-white rounded-xl outline-none font-bold text-gray-700 transition-all"
                    value={formData.title}
                    onChange={e => setFormData({...formData, title: e.target.value})}
                  />
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest px-1">Área Jurídica</label>
                  <select 
                    required
                    className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary focus:bg-white rounded-xl outline-none font-bold text-gray-700 transition-all appearance-none"
                    value={formData.area}
                    onChange={e => setFormData({...formData, area: e.target.value})}
                  >
                    <option value="">Selecione a área...</option>
                    {JURIDICAL_AREAS.map(area => <option key={area} value={area}>{area}</option>)}
                  </select>
                </div>
              </div>

              <div className="space-y-2">
                <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest px-1">O que está acontecendo? (Relato)</label>
                <textarea 
                  required
                  placeholder="Conte o que aconteceu, quando e quem são os envolvidos para que possamos entender o contexto."
                  className="w-full p-6 bg-gray-50 border-2 border-transparent focus:border-primary focus:bg-white rounded-2xl outline-none font-medium text-gray-700 transition-all min-h-[200px]"
                  value={formData.description}
                  onChange={e => setFormData({...formData, description: e.target.value})}
                />
              </div>

              <div className="flex flex-col md:flex-row gap-6 items-end">
                <div className="flex-1 space-y-2 w-full">
                  <label className="text-[10px] font-black text-gray-400 uppercase tracking-widest px-1">Nível de Urgência</label>
                  <div className="grid grid-cols-3 gap-4">
                    {['Baixa', 'Média', 'Alta'].map(p => (
                      <button 
                        key={p}
                        type="button"
                        onClick={() => setFormData({...formData, priority: p})}
                        className={`py-4 rounded-xl font-black text-[10px] uppercase tracking-widest border-2 transition-all ${
                          formData.priority === p 
                            ? 'border-primary bg-blue-50 text-primary shadow-md' 
                            : 'border-gray-50 text-gray-300 hover:border-primary/10'
                        }`}
                      >
                        {p}
                      </button>
                    ))}
                  </div>
                </div>
                
                <div className="flex gap-2 shrink-0">
                  <button type="button" className="p-4 bg-gray-50 text-gray-400 rounded-xl hover:text-primary transition-all" title="Anexar Arquivos">
                    <Paperclip size={24} />
                  </button>
                  <button type="button" className="p-4 bg-gray-50 text-gray-400 rounded-xl hover:text-primary transition-all" title="Gravar Áudio">
                    <Mic size={24} />
                  </button>
                </div>
              </div>
            </div>

            <div className="bg-gray-50/50 p-10 border-t flex justify-between items-center">
              <p className="text-[10px] font-black text-gray-300 uppercase tracking-widest flex items-center gap-2">
                <ShieldAlert size={14} /> Seus dados estão seguros
              </p>
              <button 
                type="submit" 
                disabled={loading}
                className="bg-primary text-white px-12 py-5 rounded-2xl font-black text-[10px] uppercase tracking-[0.25em] shadow-xl hover:bg-blue-800 transition-all flex items-center gap-3 disabled:opacity-70"
              >
                {loading ? <Clock className="animate-spin" size={20} /> : <Send size={20} />}
                Solicitar Atendimento
              </button>
            </div>
          </form>
        </div>

        {/* Sidebar Informativa */}
        <div className="space-y-6">
          <div className="bg-primary rounded-[2.5rem] p-10 text-white shadow-2xl relative overflow-hidden group">
            <div className="absolute -top-10 -right-10 bg-white/5 w-40 h-40 rounded-full group-hover:scale-150 transition-transform duration-700"></div>
            <HelpCircle className="mb-6 opacity-20" size={48} />
            <h3 className="text-xl font-black uppercase tracking-tighter mb-4">Apoio em Tempo Real</h3>
            <p className="text-sm font-medium opacity-80 leading-relaxed mb-8">
              Precisa de ajuda imediata? Fale com nosso plantão jurídico via WhatsApp para orientações rápidas sobre este atendimento.
            </p>
            <button 
              onClick={handleWhatsApp}
              className="w-full bg-white text-primary py-5 rounded-2xl font-black text-[10px] uppercase tracking-widest flex items-center justify-center gap-2 hover:bg-blue-50 transition-all shadow-lg active:scale-95"
            >
              <Phone size={18} /> Canal WhatsApp
            </button>
          </div>

          <div className="bg-white rounded-[2.5rem] p-10 border border-gray-100 shadow-xl space-y-6">
            <h4 className="text-[10px] font-black text-gray-400 uppercase tracking-widest border-l-4 border-primary pl-4">Dicas de Abertura</h4>
            <div className="space-y-4">
              <div className="flex gap-4">
                <div className="bg-blue-50 text-primary p-2 h-fit rounded-lg"><ChevronRight size={14} /></div>
                <p className="text-xs font-bold text-gray-500 leading-relaxed">Seja específico sobre datas e prazos fatais.</p>
              </div>
              <div className="flex gap-4">
                <div className="bg-blue-50 text-primary p-2 h-fit rounded-lg"><ChevronRight size={14} /></div>
                <p className="text-xs font-bold text-gray-500 leading-relaxed">Anexe comprovantes ou notificações, se houver.</p>
              </div>
              <div className="flex gap-4">
                <div className="bg-blue-50 text-primary p-2 h-fit rounded-lg"><ChevronRight size={14} /></div>
                <p className="text-xs font-bold text-gray-500 leading-relaxed">Use o gravador de áudio para problemas complexos.</p>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
};

export default Tickets;
