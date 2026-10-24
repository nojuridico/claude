import React, { useState } from 'react';
import { X, Send, Minus, MessageCircle } from 'lucide-react';

interface WhatsAppChatProps {
    telefone: string;
    nomeSistema: string;
}

const WhatsAppChat: React.FC<WhatsAppChatProps> = ({ telefone, nomeSistema }) => {
    const [isOpen, setIsOpen] = useState(false);
    const [isMinimized, setIsMinimized] = useState(false);
    const [message, setMessage] = useState('');

    const handleSend = () => {
        if (!message.trim()) return;

        const phoneNumber = telefone.replace(/\D/g, '');
        const encodedMessage = encodeURIComponent(message);
        window.open(`https://wa.me/${phoneNumber}?text=${encodedMessage}`, '_blank');
        setMessage('');
        setIsOpen(false);
    };

    const handleKeyPress = (e: React.KeyboardEvent) => {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            handleSend();
        }
    };

    // Quando minimizado, mostra apenas um pequeno botão para reabrir
    if (isMinimized) {
        return (
            <button
                onClick={() => setIsMinimized(false)}
                data-whatsapp-widget
                className="fixed bottom-4 right-4 z-50 w-10 h-10 rounded-full shadow-lg flex items-center justify-center transition-all hover:scale-110 bg-gray-700 hover:bg-gray-600"
                title="Abrir chat"
            >
                <MessageCircle size={18} className="text-white" />
            </button>
        );
    }

    return (
        <div data-whatsapp-widget className="no-print fixed bottom-4 right-4 z-50">
            {/* Chat Box */}
            {isOpen && (
            <div className="absolute bottom-20 right-0 w-80 bg-white rounded-2xl shadow-2xl border border-gray-200 overflow-hidden animate-fade-in">
                    {/* Header */}
                    <div className="bg-gradient-to-r from-green-500 to-green-600 px-4 py-3 flex items-center justify-between">
                        <div className="flex items-center gap-3">
                            <div className="w-10 h-10 bg-white/20 rounded-full flex items-center justify-center">
                                <svg className="w-6 h-6 text-white" fill="currentColor" viewBox="0 0 24 24">
                                    <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z" />
                                </svg>
                            </div>
                            <div>
                                <p className="text-white font-bold text-sm">{nomeSistema}</p>
                                <p className="text-green-100 text-xs">Suporte via WhatsApp</p>
                            </div>
                        </div>
                        <button
                            onClick={() => setIsOpen(false)}
                            className="text-white/80 hover:text-white transition-colors"
                        >
                            <X size={20} />
                        </button>
                    </div>

                    {/* Chat Area */}
                    <div className="bg-gray-50 p-4 min-h-[100px]">
                        <div className="bg-white rounded-lg p-3 shadow-sm border border-gray-100 text-sm text-gray-600">
                            👋 Olá! Como podemos ajudar? Digite sua mensagem abaixo.
                        </div>
                    </div>

                    {/* Input Area */}
                    <div className="p-3 bg-white border-t border-gray-100 flex items-center gap-2">
                        <input
                            type="text"
                            value={message}
                            onChange={(e) => setMessage(e.target.value)}
                            onKeyPress={handleKeyPress}
                            placeholder="Digite sua mensagem..."
                            className="flex-1 px-4 py-2.5 bg-gray-100 rounded-full text-sm outline-none focus:ring-2 focus:ring-green-500 transition-all"
                            autoFocus
                        />
                        <button
                            onClick={handleSend}
                            disabled={!message.trim()}
                            className="w-10 h-10 rounded-full flex items-center justify-center transition-all disabled:opacity-50 disabled:cursor-not-allowed"
                            style={{ backgroundColor: message.trim() ? '#25D366' : '#e5e7eb' }}
                        >
                            <Send size={18} className={message.trim() ? 'text-white' : 'text-gray-400'} />
                        </button>
                    </div>
                </div>
            )}

            {/* Floating Buttons Container */}
            <div className="flex items-center gap-2">
                {/* Minimize/Hide Button */}
                <button
                    onClick={() => setIsMinimized(true)}
                    className="w-8 h-8 rounded-full shadow-lg flex items-center justify-center transition-all hover:scale-110 bg-gray-600 hover:bg-gray-500"
                    title="Ocultar"
                >
                    <Minus size={14} className="text-white" />
                </button>

                {/* Main WhatsApp Button */}
                <button
                    onClick={() => setIsOpen(!isOpen)}
                    className="w-14 h-14 rounded-full shadow-2xl flex items-center justify-center transition-all hover:scale-110"
                    style={{ backgroundColor: '#25D366' }}
                    title="Fale conosco no WhatsApp"
                >
                    {isOpen ? (
                        <X size={24} className="text-white" />
                    ) : (
                        <svg className="w-7 h-7 text-white" fill="currentColor" viewBox="0 0 24 24">
                            <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z" />
                        </svg>
                    )}
                </button>
            </div>

            {/* Pulse animation when closed */}
            {!isOpen && (
                <span className="absolute top-0 right-0 w-14 h-14 rounded-full animate-ping opacity-30 pointer-events-none" style={{ backgroundColor: '#25D366' }}></span>
            )}
        </div>
    );
};

export default WhatsAppChat;

