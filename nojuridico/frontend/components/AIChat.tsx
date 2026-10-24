
import React, { useState, useRef, useEffect } from 'react';
import { Send, Bot, User, Loader2, X, Minimize2, Maximize2, Sparkles, HelpCircle } from 'lucide-react';
import { GoogleGenAI } from "@google/genai";
import { ChatMessage } from '../types';

const AIChat: React.FC = () => {
  const [isOpen, setIsOpen] = useState(false);
  const [isMinimized, setIsMinimized] = useState(false);
  const [input, setInput] = useState('');
  const [messages, setMessages] = useState<ChatMessage[]>([
    {
      id: '1',
      role: 'model',
      text: 'Olá! Sou seu assistente NOJURÍDICO. Como posso ajudar com seus contratos, análises de risco ou importação de planilhas hoje?',
      timestamp: new Date()
    }
  ]);
  const [isLoading, setIsLoading] = useState(false);
  const messagesEndRef = useRef<HTMLDivElement>(null);

  const scrollToBottom = () => {
    messagesEndRef.current?.scrollIntoView({ behavior: 'smooth' });
  };

  useEffect(() => {
    scrollToBottom();
  }, [messages]);

  const handleSend = async (e?: React.FormEvent) => {
    if (e) e.preventDefault();
    if (!input.trim() || isLoading) return;

    const userMessage: ChatMessage = {
      id: Date.now().toString(),
      role: 'user',
      text: input,
      timestamp: new Date()
    };

    setMessages(prev => [...prev, userMessage]);
    setInput('');
    setIsLoading(true);

    try {
      const ai = new GoogleGenAI({ apiKey: process.env.API_KEY });
      const history = messages.map(m => ({
        role: m.role === 'user' ? 'user' : 'model',
        parts: [{ text: m.text }]
      }));

      const response = await ai.models.generateContent({
        model: 'gemini-3-flash-preview',
        contents: [...history, { role: 'user', parts: [{ text: input }] }],
        config: {
          systemInstruction: `Você é o assistente virtual do NOJURÍDICO, uma plataforma de automação jurídica.
          Seu objetivo é ajudar advogados e gestores a:
          1. Criar e revisar contratos.
          2. Entender como preencher os modelos de importação Excel para o sistema.
          3. Analisar riscos de compliance e certidões.
          4. Responder dúvidas técnicas sobre o uso da plataforma.
          Seja profissional, conciso e use terminologia jurídica correta em português.
          Sobre a importação Excel:
          - Para Partes: Colunas são Nome, Tipo (PF/PJ), Identificador (CPF/CNPJ), Email, Telefone, Endereço, Notas.
          - Para Riscos: Colunas são Certidão Monitorada, Categoria, Órgão Emissor, Data de Emissão, Data de Vencimento, Apontamentos/Dependência (SIM/NÃO), Análise Jurídica.`,
          temperature: 0.2,
        }
      });

      const modelMessage: ChatMessage = {
        id: (Date.now() + 1).toString(),
        role: 'model',
        text: response.text || 'Desculpe, não consegui processar sua solicitação.',
        timestamp: new Date()
      };

      setMessages(prev => [...prev, modelMessage]);
    } catch (error) {
      setMessages(prev => [...prev, {
        id: 'err',
        role: 'model',
        text: 'Houve um erro na conexão com a inteligência artificial. Verifique sua conexão.',
        timestamp: new Date()
      }]);
    } finally {
      setIsLoading(false);
    }
  };

  if (!isOpen) {
    return (
      <button 
        onClick={() => setIsOpen(true)}
        className="fixed bottom-8 right-8 bg-primary text-white p-4 rounded-full shadow-2xl hover:scale-110 transition-all z-50 flex items-center gap-2 group"
      >
        <Sparkles size={24} className="group-hover:rotate-12 transition-transform" />
        <span className="font-black text-[10px] uppercase tracking-widest pr-2 hidden md:block">Assistente Jurídico</span>
      </button>
    );
  }

  return (
    <div className={`fixed bottom-8 right-8 w-full max-w-[400px] bg-white rounded-[2rem] shadow-2xl z-50 border border-gray-100 flex flex-col transition-all overflow-hidden ${isMinimized ? 'h-20' : 'h-[600px]'}`}>
      <div className="bg-primary p-6 text-white flex items-center justify-between shrink-0">
        <div className="flex items-center gap-3">
          <div className="bg-white/10 p-2 rounded-xl">
            <Bot size={20} />
          </div>
          <div>
            <h3 className="font-black text-[10px] uppercase tracking-widest">IA NOJURÍDICO</h3>
            <p className="text-[8px] opacity-60 uppercase tracking-tighter">Online agora</p>
          </div>
        </div>
        <div className="flex items-center gap-2">
          <button onClick={() => setIsMinimized(!isMinimized)} className="p-2 hover:bg-white/10 rounded-lg transition-all">
            {isMinimized ? <Maximize2 size={16} /> : <Minimize2 size={16} />}
          </button>
          <button onClick={() => setIsOpen(false)} className="p-2 hover:bg-white/10 rounded-lg transition-all">
            <X size={16} />
          </button>
        </div>
      </div>

      {!isMinimized && (
        <>
          <div className="flex-1 overflow-y-auto p-6 space-y-6 custom-scrollbar bg-gray-50/50">
            {messages.map((msg) => (
              <div key={msg.id} className={`flex ${msg.role === 'user' ? 'justify-end' : 'justify-start'} animate-fadeIn`}>
                <div className={`max-w-[85%] flex gap-3 ${msg.role === 'user' ? 'flex-row-reverse' : 'flex-row'}`}>
                  <div className={`shrink-0 w-8 h-8 rounded-xl flex items-center justify-center ${msg.role === 'user' ? 'bg-primary text-white' : 'bg-white border text-primary shadow-sm'}`}>
                    {msg.role === 'user' ? <User size={16} /> : <Bot size={16} />}
                  </div>
                  <div className={`p-4 rounded-2xl text-xs font-medium leading-relaxed shadow-sm ${
                    msg.role === 'user' 
                      ? 'bg-primary text-white rounded-tr-none' 
                      : 'bg-white text-gray-700 border border-gray-100 rounded-tl-none'
                  }`}>
                    {msg.text}
                  </div>
                </div>
              </div>
            ))}
            {isLoading && (
              <div className="flex justify-start animate-pulse">
                <div className="bg-white border p-4 rounded-2xl flex items-center gap-3 text-[10px] font-black uppercase text-primary/40 tracking-widest">
                  <Loader2 className="animate-spin" size={14} /> Pensando...
                </div>
              </div>
            )}
            <div ref={messagesEndRef} />
          </div>

          <form onSubmit={handleSend} className="p-6 bg-white border-t shrink-0">
            <div className="relative">
              <input 
                type="text"
                placeholder="Pergunte algo ou peça ajuda com o Excel..."
                className="w-full pl-6 pr-14 py-4 bg-gray-50 border-2 border-transparent focus:border-primary focus:bg-white rounded-2xl outline-none transition-all font-medium text-gray-700 text-sm"
                value={input}
                onChange={e => setInput(e.target.value)}
              />
              <button 
                type="submit"
                disabled={!input.trim() || isLoading}
                className="absolute right-2 top-1/2 -translate-y-1/2 p-3 bg-primary text-white rounded-xl shadow-lg hover:bg-blue-800 disabled:opacity-30 transition-all"
              >
                <Send size={18} />
              </button>
            </div>
          </form>
        </>
      )}
    </div>
  );
};

export default AIChat;
