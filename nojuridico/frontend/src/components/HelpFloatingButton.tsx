import React, { useEffect, useState } from 'react';
import { HelpCircle, X, Sparkles, MessageCircle, Send, Minus } from 'lucide-react';

interface Props {
    whatsappTelefone?: string | null;
    showAiOption?: boolean;
    nomeSistema?: string;
}

const CHAVE_MINIMIZADO = 'nj:ajuda-minimizada';

const lerMinimizado = () => {
    try {
        return window.localStorage.getItem(CHAVE_MINIMIZADO) === '1';
    } catch {
        return false;
    }
};

const HelpFloatingButton: React.FC<Props> = ({ whatsappTelefone, showAiOption, nomeSistema = 'NoJuridico' }) => {
    const [menuOpen, setMenuOpen] = useState(false);
    const [whatsappChatOpen, setWhatsappChatOpen] = useState(false);
    const [whatsappMessage, setWhatsappMessage] = useState('');
    const [minimizado, setMinimizado] = useState(lerMinimizado);

    useEffect(() => {
        try {
            window.localStorage.setItem(CHAVE_MINIMIZADO, minimizado ? '1' : '0');
        } catch {
            /* localStorage indisponível: a preferência só não sobrevive ao reload */
        }
    }, [minimizado]);

    if (!whatsappTelefone && !showAiOption) return null;

    // Minimizado: some do caminho do conteúdo e vira um ponto discreto no canto.
    if (minimizado) {
        return (
            <button
                type="button"
                onClick={() => setMinimizado(false)}
                title="Mostrar ajuda"
                aria-label="Mostrar ajuda"
                className="ds no-print fixed bottom-4 right-4 z-40 flex size-7 items-center justify-center rounded-full bg-primary/40 text-primary-foreground opacity-50 shadow transition-all hover:opacity-100 hover:bg-primary"
            >
                <HelpCircle size={14} />
            </button>
        );
    }

    const enviarWhatsapp = () => {
        if (!whatsappTelefone || !whatsappMessage.trim()) return;
        const tel = whatsappTelefone.replace(/\D/g, '');
        const text = encodeURIComponent(whatsappMessage.trim());
        window.open(`https://wa.me/${tel}?text=${text}`, '_blank');
        setWhatsappMessage('');
        setWhatsappChatOpen(false);
    };

    const dispatchAi = () => {
        window.dispatchEvent(new CustomEvent('open-ai-chat'));
        setMenuOpen(false);
    };

    return (
        <>
            <div className="ds no-print fixed bottom-20 right-6 z-40 pointer-events-auto">
                {menuOpen && (
                    <div className="absolute bottom-14 right-0 w-64 overflow-hidden rounded-xl border border-border bg-card shadow-xl animate-fade-in">
                        {showAiOption && (
                            <button
                                type="button"
                                onClick={dispatchAi}
                                className="flex w-full items-center gap-3 px-4 py-3 text-left transition-colors hover:bg-accent"
                            >
                                <span className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
                                    <Sparkles size={16} />
                                </span>
                                <span className="flex flex-col">
                                    <span className="text-sm font-medium text-foreground">Assistente IA</span>
                                    <span className="text-xs text-muted-foreground">Gerar e melhorar modelos</span>
                                </span>
                            </button>
                        )}
                        {whatsappTelefone && (
                            <button
                                type="button"
                                onClick={() => { setWhatsappChatOpen(true); setMenuOpen(false); }}
                                className={`flex w-full items-center gap-3 px-4 py-3 text-left transition-colors hover:bg-accent ${showAiOption ? 'border-t border-border' : ''}`}
                            >
                                <span className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-[#25D366]/10 text-[#25D366]">
                                    <MessageCircle size={16} />
                                </span>
                                <span className="text-sm font-medium text-foreground">WhatsApp</span>
                            </button>
                        )}
                    </div>
                )}
                <div className="flex items-center gap-1.5">
                    <button
                        type="button"
                        onClick={() => { setMenuOpen(false); setWhatsappChatOpen(false); setMinimizado(true); }}
                        title="Minimizar ajuda"
                        aria-label="Minimizar ajuda"
                        className="flex size-7 items-center justify-center rounded-full border border-border bg-card text-muted-foreground opacity-70 shadow-sm transition-opacity hover:opacity-100 hover:text-foreground"
                    >
                        <Minus size={14} />
                    </button>
                    <button
                        type="button"
                        onClick={() => setMenuOpen(!menuOpen)}
                        title={menuOpen ? 'Fechar ajuda' : 'Ajuda'}
                        aria-label={menuOpen ? 'Fechar ajuda' : 'Ajuda'}
                        className={`flex size-10 items-center justify-center rounded-full shadow-lg transition-colors ${menuOpen ? 'bg-foreground text-background' : 'bg-primary text-primary-foreground hover:bg-primary/90'}`}
                    >
                        {menuOpen ? <X size={18} /> : <HelpCircle size={18} />}
                    </button>
                </div>
            </div>

            {whatsappChatOpen && whatsappTelefone && (
                <div className="ds fixed bottom-24 right-6 z-50 w-[min(22rem,calc(100vw-2rem))] overflow-hidden rounded-xl border border-border bg-card shadow-xl">
                    <div className="flex items-center justify-between bg-[#25D366] px-4 py-3">
                        <div className="flex items-center gap-2.5">
                            <div className="flex size-8 items-center justify-center rounded-full bg-white/20">
                                <MessageCircle size={16} className="text-white" />
                            </div>
                            <div>
                                <p className="text-sm font-semibold text-white">{nomeSistema}</p>
                                <p className="text-xs text-white/80">Suporte via WhatsApp</p>
                            </div>
                        </div>
                        <button
                            type="button"
                            onClick={() => setWhatsappChatOpen(false)}
                            className="text-white/80 transition-colors hover:text-white"
                        >
                            <X size={16} />
                        </button>
                    </div>
                    <div className="border-b border-border bg-muted/40 p-3">
                        <div className="rounded-lg border border-border bg-card p-3 text-sm text-muted-foreground shadow-sm">
                            Olá! Como podemos ajudar? Digite sua mensagem abaixo.
                        </div>
                    </div>
                    <div className="flex items-center gap-2 bg-card p-3">
                        <input
                            type="text"
                            value={whatsappMessage}
                            onChange={(e) => setWhatsappMessage(e.target.value)}
                            onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); enviarWhatsapp(); } }}
                            placeholder="Digite sua mensagem..."
                            className="flex-1 rounded-full bg-muted px-4 py-2.5 text-sm text-foreground outline-none transition-all focus:ring-2 focus:ring-[#25D366]"
                            autoFocus
                        />
                        <button
                            type="button"
                            onClick={enviarWhatsapp}
                            className="flex size-9 shrink-0 items-center justify-center rounded-full transition-all"
                            style={{ backgroundColor: '#25D366' }}
                            title="Enviar para WhatsApp"
                        >
                            <Send size={16} className="text-white" />
                        </button>
                    </div>
                </div>
            )}
        </>
    );
};

export default HelpFloatingButton;
