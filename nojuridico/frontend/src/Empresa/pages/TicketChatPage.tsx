import React, { useState, useEffect, useRef } from 'react';
import { ArrowLeft, Send, Loader2, Clock, Building2, User, Paperclip, X, Download, FileText, Image as ImageIcon, Smile, Copy, Pencil, Trash2, Check } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '../../components/ui/button';

interface Anexo {
    id: number;
    nome_original: string;
    caminho: string;
    tipo_mime: string | null;
    tamanho: number | null;
}

interface Mensagem {
    id: number;
    mensagem: string;
    is_admin: boolean;
    created_at: string;
    user: { name: string };
    anexos?: Anexo[];
}

interface TicketData {
    id: number;
    titulo: string;
    descricao: string;
    status: string;
    prioridade: string;
    setor: { nome: string };
    created_at: string;
    mensagens: Mensagem[];
    anexos?: Anexo[];
}

interface TicketChatPageProps {
    ticketId: number;
    onBack: () => void;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';
const STORAGE_URL = import.meta.env.VITE_STORAGE_URL || API_URL.replace('/api', '/storage');

const TicketChatPage: React.FC<TicketChatPageProps> = ({ ticketId, onBack }) => {
    const [ticket, setTicket] = useState<TicketData | null>(null);
    const [loading, setLoading] = useState(true);
    const [mensagem, setMensagem] = useState('');
    const [enviando, setEnviando] = useState(false);
    const [arquivosAnexos, setArquivosAnexos] = useState<File[]>([]);
    const messagesEndRef = useRef<HTMLDivElement>(null);
    const fileInputRef = useRef<HTMLInputElement>(null);
    const textareaRef = useRef<HTMLTextAreaElement>(null);
    const [showEmojiPicker, setShowEmojiPicker] = useState(false);
    const emojiPickerRef = useRef<HTMLDivElement>(null);

    const emojis = ['😀', '😂', '😍', '🤔', '👍', '👎', '❤️', '🔥', '✅', '❌', '⚠️', '📎', '📸', '💡', '🎉', '😊', '😅', '🙏', '👏', '💪', '🚀', '📌', '✨', '🎯', '😢', '😤', '🤝', '📝', '🔧', '⏳'];

    // Message actions state
    const [editingMsgId, setEditingMsgId] = useState<number | null>(null);
    const [editingMsgText, setEditingMsgText] = useState('');
    const [savingEdit, setSavingEdit] = useState(false);
    const [copiedMsgId, setCopiedMsgId] = useState<number | null>(null);

    const getToken = () => localStorage.getItem('empresa_token');

    useEffect(() => {
        carregarTicket();
    }, [ticketId]);

    useEffect(() => {
        messagesEndRef.current?.scrollIntoView({ behavior: 'smooth' });
    }, [ticket?.mensagens]);

    // Fechar emoji picker ao clicar fora
    useEffect(() => {
        const handleClickOutside = (event: MouseEvent) => {
            if (emojiPickerRef.current && !emojiPickerRef.current.contains(event.target as Node)) {
                setShowEmojiPicker(false);
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    const carregarTicket = async () => {
        setLoading(true);
        try {
            const response = await fetch(`${API_URL}/empresa/tickets/${ticketId}`, {
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            if (response.ok) {
                const data = await response.json();
                setTicket(data);
            }
        } catch (error) {
            console.error('Erro ao carregar ticket:', error);
        } finally {
            setLoading(false);
        }
    };

    const enviarMensagem = async () => {
        if (!mensagem.trim() && arquivosAnexos.length === 0) return;
        setEnviando(true);
        try {
            const formData = new FormData();
            formData.append('mensagem', mensagem || '(Anexo)');

            arquivosAnexos.forEach((arquivo, index) => {
                formData.append(`anexos[${index}]`, arquivo);
            });

            const response = await fetch(`${API_URL}/empresa/tickets/${ticketId}/responder`, {
                method: 'POST',
                headers: { 'Authorization': `Bearer ${getToken()}` },
                body: formData,
            });
            if (response.ok) {
                setMensagem('');
                setArquivosAnexos([]);
                carregarTicket();
            }
        } catch (error) {
            console.error('Erro ao enviar mensagem:', error);
        } finally {
            setEnviando(false);
        }
    };

    const handleFileSelect = (e: React.ChangeEvent<HTMLInputElement>) => {
        const files = Array.from(e.target.files || []);
        setArquivosAnexos(prev => [...prev, ...files]);
        if (fileInputRef.current) {
            fileInputRef.current.value = '';
        }
    };

    const removerArquivo = (index: number) => {
        setArquivosAnexos(prev => prev.filter((_, i) => i !== index));
    };

    const handlePaste = (e: React.ClipboardEvent) => {
        const items = e.clipboardData?.items;
        if (items) {
            for (let i = 0; i < items.length; i++) {
                if (items[i].type.startsWith('image/')) {
                    const blob = items[i].getAsFile();
                    if (blob) {
                        const file = new File([blob], `screenshot_${Date.now()}.png`, { type: blob.type });
                        setArquivosAnexos(prev => [...prev, file]);
                    }
                }
            }
        }
    };

    const insertEmoji = (emoji: string) => {
        setMensagem(prev => prev + emoji);
        setShowEmojiPicker(false);
        textareaRef.current?.focus();
    };

    const copyMessage = (msg: Mensagem) => {
        navigator.clipboard.writeText(msg.mensagem);
        setCopiedMsgId(msg.id);
        setTimeout(() => setCopiedMsgId(null), 2000);
    };

    const startEditMessage = (msg: Mensagem) => {
        setEditingMsgId(msg.id);
        setEditingMsgText(msg.mensagem);
    };

    const saveEditMessage = async () => {
        if (!editingMsgId || !editingMsgText.trim() || savingEdit) return;
        setSavingEdit(true);
        try {
            const response = await fetch(`${API_URL}/empresa/tickets/mensagens/${editingMsgId}`, {
                method: 'PUT',
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
                body: JSON.stringify({ mensagem: editingMsgText.trim() }),
            });
            if (response.ok) {
                setEditingMsgId(null);
                carregarTicket();
            } else {
                const data = await response.json();
                toast.error(data.message || 'Erro ao editar');
            }
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setSavingEdit(false);
        }
    };

    const deleteMessage = async (msgId: number) => {
        if (!confirm('Tem certeza que deseja excluir esta mensagem?')) return;
        try {
            const response = await fetch(`${API_URL}/empresa/tickets/mensagens/${msgId}`, {
                method: 'DELETE',
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            if (response.ok) {
                toast.success('Mensagem excluída');
                carregarTicket();
            } else {
                const data = await response.json();
                toast.error(data.message || 'Erro ao excluir');
            }
        } catch {
            toast.error('Erro de conexão');
        }
    };

    const canDeleteMessage = (msg: Mensagem) => {
        if (msg.is_admin) return false;
        const hoursAgo = (Date.now() - new Date(msg.created_at).getTime()) / (1000 * 60 * 60);
        return hoursAgo <= 3;
    };

    const getStatusConfig = (status: string) => {
        const configs: Record<string, { label: string; color: string }> = {
            aberto: { label: 'Aberto', color: 'bg-blue-100 text-blue-700' },
            em_andamento: { label: 'Em Andamento', color: 'bg-yellow-100 text-yellow-700' },
            aguardando_resposta: { label: 'Aguardando Resposta', color: 'bg-purple-100 text-purple-700' },
            resolvido: { label: 'Resolvido', color: 'bg-green-100 text-green-700' },
            fechado: { label: 'Fechado', color: 'bg-muted text-muted-foreground' },
        };
        return configs[status] || configs.aberto;
    };

    const isImageFile = (tipoMime: string | null) => {
        return tipoMime?.startsWith('image/');
    };

    const renderAnexo = (anexo: Anexo, isAdmin: boolean) => {
        const url = `${STORAGE_URL}/${anexo.caminho}`;

        if (isImageFile(anexo.tipo_mime)) {
            return (
                <a href={url} target="_blank" rel="noopener noreferrer" className="block mt-2">
                    <img src={url} alt={anexo.nome_original} className="max-w-[200px] max-h-[150px] rounded-lg border border-white/20" />
                </a>
            );
        }

        return (
            <a
                href={url}
                target="_blank"
                rel="noopener noreferrer"
                className={`flex items-center gap-2 mt-2 p-2 rounded-lg ${isAdmin ? 'bg-muted hover:bg-muted/70' : 'bg-white/10 hover:bg-white/20'} transition-colors`}
            >
                <FileText size={16} className={isAdmin ? 'text-muted-foreground' : 'text-white/70'} />
                <span className={`text-xs truncate max-w-[150px] ${isAdmin ? 'text-foreground' : 'text-white'}`}>
                    {anexo.nome_original}
                </span>
                <Download size={14} className={isAdmin ? 'text-muted-foreground' : 'text-white/60'} />
            </a>
        );
    };

    if (loading) {
        return (
            <div className="flex items-center justify-center h-64">
                <Loader2 size={32} className="animate-spin text-primary" />
            </div>
        );
    }

    if (!ticket) {
        return (
            <div className="text-center py-12">
                <p className="text-muted-foreground">Ticket não encontrado</p>
                <Button variant="link" onClick={onBack} className="mt-4 font-bold">Voltar</Button>
            </div>
        );
    }

    const statusConfig = getStatusConfig(ticket.status);
    const isFechado = ticket.status === 'fechado' || ticket.status === 'resolvido';

    return (
        <div className="flex flex-col h-[calc(100vh-180px)] bg-muted rounded-2xl overflow-hidden border border-border">
            {/* Header */}
            <div className="bg-card border-b border-border p-4">
                <div className="flex items-start gap-4">
                    <Button variant="ghost" size="icon" onClick={onBack} className="flex-shrink-0 rounded-xl text-muted-foreground">
                        <ArrowLeft size={20} />
                    </Button>
                    <div className="flex-1 min-w-0">
                        <div className="flex items-center gap-2 mb-1 flex-wrap">
                            <span className={`inline-flex items-center gap-1 px-2 py-1 rounded-lg text-[10px] font-bold ${statusConfig.color}`}>
                                {statusConfig.label}
                            </span>
                            <span className="text-[10px] text-muted-foreground flex items-center gap-1">
                                <Building2 size={10} />
                                {ticket.setor?.nome}
                            </span>
                            <span className="text-[10px] text-muted-foreground flex items-center gap-1">
                                <Clock size={10} />
                                {new Date(ticket.created_at).toLocaleDateString('pt-BR')}
                            </span>
                        </div>
                        <h2 className="font-bold text-foreground truncate">{ticket.titulo}</h2>
                    </div>
                </div>
            </div>

            {/* Messages */}
            <div className="flex-1 overflow-y-auto p-4 space-y-4">
                {ticket.mensagens.map((msg, index) => (
                    <div key={msg.id || index} className={`flex ${msg.is_admin ? 'justify-start' : 'justify-end'} group`}>
                        {/* Ações (antes do balão para msgs do usuário) */}
                        {!msg.is_admin && (
                            <div className="flex items-center gap-0.5 mr-2 opacity-0 group-hover:opacity-100 transition-opacity">
                                <button onClick={() => copyMessage(msg)} className="p-1.5 text-muted-foreground hover:text-primary hover:bg-primary/10 rounded-lg transition-all" title="Copiar">
                                    {copiedMsgId === msg.id ? <Check size={14} className="text-green-500" /> : <Copy size={14} />}
                                </button>
                                <button onClick={() => startEditMessage(msg)} className="p-1.5 text-muted-foreground hover:text-amber-600 hover:bg-amber-50 rounded-lg transition-all" title="Editar">
                                    <Pencil size={14} />
                                </button>
                                {canDeleteMessage(msg) && (
                                    <button onClick={() => deleteMessage(msg.id)} className="p-1.5 text-muted-foreground hover:text-destructive hover:bg-destructive/10 rounded-lg transition-all" title="Excluir (até 3h)">
                                        <Trash2 size={14} />
                                    </button>
                                )}
                            </div>
                        )}
                        <div className={`max-w-[80%] rounded-2xl p-4 ${msg.is_admin ? 'bg-card border border-border' : 'bg-primary text-primary-foreground'}`}>
                            <div className="flex items-center gap-2 mb-1">
                                <User size={12} className={msg.is_admin ? 'text-muted-foreground' : 'text-white/70'} />
                                <span className={`text-[10px] font-bold ${msg.is_admin ? 'text-muted-foreground' : 'text-white/80'}`}>
                                    {msg.is_admin ? 'Suporte' : msg.user?.name || 'Você'}
                                </span>
                            </div>
                            {editingMsgId === msg.id ? (
                                <div className="space-y-2">
                                    <textarea
                                        value={editingMsgText}
                                        onChange={(e) => setEditingMsgText(e.target.value)}
                                        onKeyDown={(e) => { if (e.key === 'Escape') setEditingMsgId(null); }}
                                        className="w-full px-3 py-2 rounded-lg text-sm text-foreground border border-white/30 bg-white/90 focus:ring-2 focus:ring-primary outline-none resize-none"
                                        rows={3}
                                        autoFocus
                                    />
                                    <div className="flex gap-1.5 justify-end">
                                        <button onClick={() => setEditingMsgId(null)} className="px-3 py-1 text-xs font-bold rounded-lg bg-white/20 hover:bg-white/30 transition-colors">Cancelar</button>
                                        <button onClick={saveEditMessage} disabled={savingEdit} className="px-3 py-1 text-xs font-bold rounded-lg bg-white text-primary hover:bg-white/90 disabled:opacity-50 flex items-center gap-1 transition-colors">
                                            {savingEdit ? <Loader2 size={12} className="animate-spin" /> : <Check size={12} />} Salvar
                                        </button>
                                    </div>
                                </div>
                            ) : (
                                <p className={`text-sm whitespace-pre-wrap ${msg.is_admin ? 'text-foreground' : 'text-white'}`}>{msg.mensagem}</p>
                            )}

                            {/* Anexos da mensagem */}
                            {msg.anexos && msg.anexos.length > 0 && (
                                <div className="mt-2 space-y-1">
                                    {msg.anexos.map(anexo => (
                                        <div key={anexo.id}>
                                            {renderAnexo(anexo, msg.is_admin)}
                                        </div>
                                    ))}
                                </div>
                            )}

                            <p className={`text-[10px] mt-2 ${msg.is_admin ? 'text-muted-foreground' : 'text-white/60'}`}>
                                {new Date(msg.created_at).toLocaleString('pt-BR')}
                            </p>
                        </div>
                        {/* Ações (depois do balão para msgs do admin) */}
                        {msg.is_admin && (
                            <div className="flex items-center gap-0.5 ml-2 opacity-0 group-hover:opacity-100 transition-opacity">
                                <button onClick={() => copyMessage(msg)} className="p-1.5 text-muted-foreground hover:text-primary hover:bg-primary/10 rounded-lg transition-all" title="Copiar">
                                    {copiedMsgId === msg.id ? <Check size={14} className="text-green-500" /> : <Copy size={14} />}
                                </button>
                            </div>
                        )}
                    </div>
                ))}
                <div ref={messagesEndRef} />
            </div>

            {/* Input */}
            {!isFechado ? (
                <div className="bg-card border-t border-border p-4">
                    {/* Arquivos selecionados */}
                    {arquivosAnexos.length > 0 && (
                        <div className="flex flex-wrap gap-2 mb-3">
                            {arquivosAnexos.map((arquivo, index) => (
                                <div key={index} className="relative group">
                                    {arquivo.type.startsWith('image/') ? (
                                        <div className="relative">
                                            <img
                                                src={URL.createObjectURL(arquivo)}
                                                alt={arquivo.name}
                                                className="h-20 w-20 object-cover rounded-lg border border-border"
                                            />
                                            <button
                                                onClick={() => removerArquivo(index)}
                                                className="absolute -top-1.5 -right-1.5 bg-destructive text-white rounded-full p-0.5 shadow-md opacity-0 group-hover:opacity-100 transition-opacity"
                                            >
                                                <X size={12} />
                                            </button>
                                        </div>
                                    ) : (
                                        <div className="flex items-center gap-2 px-3 py-1.5 bg-muted rounded-lg text-sm">
                                            <Paperclip size={14} className="text-muted-foreground" />
                                            <span className="text-foreground truncate max-w-[150px]">{arquivo.name}</span>
                                            <button onClick={() => removerArquivo(index)} className="text-muted-foreground hover:text-destructive">
                                                <X size={14} />
                                            </button>
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}

                    <div className="flex gap-3 items-end">
                        <input
                            ref={fileInputRef}
                            type="file"
                            multiple
                            onChange={handleFileSelect}
                            className="hidden"
                            accept=".pdf,.doc,.docx,.xls,.xlsx,.png,.jpg,.jpeg,.gif,.txt,.zip,.rar"
                        />
                        <button
                            onClick={() => fileInputRef.current?.click()}
                            className="p-3 text-muted-foreground hover:text-primary hover:bg-accent rounded-xl transition-all flex-shrink-0"
                            title="Anexar arquivo"
                        >
                            <Paperclip size={20} />
                        </button>
                        <div className="relative" ref={emojiPickerRef}>
                            <button
                                onClick={() => setShowEmojiPicker(!showEmojiPicker)}
                                className="p-3 text-muted-foreground hover:text-primary hover:bg-accent rounded-xl transition-all flex-shrink-0"
                                title="Emojis"
                            >
                                <Smile size={20} />
                            </button>
                            {showEmojiPicker && (
                                <div className="absolute bottom-14 left-0 bg-card border border-border rounded-xl shadow-2xl p-3 w-[280px] z-50">
                                    <div className="grid grid-cols-6 gap-1">
                                        {emojis.map((emoji, i) => (
                                            <button
                                                key={i}
                                                onClick={() => insertEmoji(emoji)}
                                                className="text-xl p-1.5 hover:bg-accent rounded-lg transition-colors"
                                            >
                                                {emoji}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            )}
                        </div>
                        <textarea
                            ref={textareaRef}
                            value={mensagem}
                            onChange={e => setMensagem(e.target.value)}
                            onPaste={handlePaste}
                            placeholder="Digite sua mensagem... (Ctrl+V para colar print)"
                            className="flex-1 px-4 py-3 bg-muted border border-border rounded-xl focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none text-sm resize-none"
                            rows={3}
                        />
                        <Button
                            onClick={enviarMensagem}
                            disabled={enviando || (!mensagem.trim() && arquivosAnexos.length === 0)}
                            className="px-6 py-3 h-auto rounded-xl font-semibold text-[10px] uppercase tracking-wider flex-shrink-0"
                        >
                            {enviando ? <Loader2 size={18} className="animate-spin" /> : <Send size={18} />}
                        </Button>
                    </div>
                </div>
            ) : (
                <div className="bg-muted border-t border-border p-4 text-center">
                    <p className="text-sm text-muted-foreground font-medium">Este ticket foi {ticket.status === 'resolvido' ? 'resolvido' : 'fechado'}</p>
                </div>
            )}
        </div>
    );
};

export default TicketChatPage;
