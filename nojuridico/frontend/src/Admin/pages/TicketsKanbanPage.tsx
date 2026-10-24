import React, { useState, useEffect, useRef } from 'react';
import { Ticket, MessageSquare, Clock, AlertCircle, CheckCircle, Building2, User, Send, Loader2, X, ChevronRight, Wrench, Scale, Paperclip, FileText, Download, Smile, Copy, Pencil, Trash2, Check, ArrowLeft } from 'lucide-react';
import { useToast } from '../components/ToastProvider';
import { Button } from '../../components/ui/button';
import { Card, CardContent } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface Anexo {
    id: number;
    nome_original: string;
    caminho: string;
    tipo_mime: string | null;
    tamanho: number | null;
}

interface TicketItem {
    id: number;
    titulo: string;
    descricao: string;
    status: string;
    prioridade: string;
    tipo: string;
    setor_id: number;
    setor: { id: number; nome: string };
    empresa: { razao_social: string };
    user: { name: string };
    created_at: string;
    mensagens?: Array<{ id: number; mensagem: string; is_admin: boolean; user: { name: string }; created_at: string; anexos?: Anexo[] }>;
    anexos?: Anexo[];
}

interface Setor {
    id: number;
    nome: string;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';
const STORAGE_URL = import.meta.env.VITE_STORAGE_URL || API_URL.replace('/api', '/storage');

const TicketsKanbanPage: React.FC = () => {
    const toast = useToast();
    const [tickets, setTickets] = useState<TicketItem[]>([]);
    const [setores, setSetores] = useState<Setor[]>([]);
    const [loading, setLoading] = useState(true);
    const [selectedTicket, setSelectedTicket] = useState<TicketItem | null>(null);
    const [resposta, setResposta] = useState('');
    const [enviando, setEnviando] = useState(false);
    const [filtroTipo, setFiltroTipo] = useState('todos');
    const [arquivosAnexos, setArquivosAnexos] = useState<File[]>([]);
    const fileInputRef = useRef<HTMLInputElement>(null);
    const textareaRef = useRef<HTMLTextAreaElement>(null);
    const [showEmojiPicker, setShowEmojiPicker] = useState(false);
    const emojiPickerRef = useRef<HTMLDivElement>(null);
    const [editingMsgId, setEditingMsgId] = useState<number | null>(null);
    const [editingMsgText, setEditingMsgText] = useState('');
    const [savingEdit, setSavingEdit] = useState(false);
    const [copiedMsgId, setCopiedMsgId] = useState<number | null>(null);

    const emojis = ['😀', '😂', '😍', '🤔', '👍', '👎', '❤️', '🔥', '✅', '❌', '⚠️', '📎', '📸', '💡', '🎉', '😊', '😅', '🙏', '👏', '💪', '🚀', '📌', '✨', '🎯', '😢', '😤', '🤝', '📝', '🔧', '⏳'];

    const getToken = () => localStorage.getItem('admin_token');

    const columns = [
        { id: 'aberto', label: 'Abertos', dot: 'bg-blue-500' },
        { id: 'pendente', label: 'Pendentes', dot: 'bg-primary' },
        { id: 'em_andamento', label: 'Em Andamento', dot: 'bg-amber-500' },
        { id: 'aguardando_resposta', label: 'Aguardando', dot: 'bg-muted-foreground' },
        { id: 'resolvido', label: 'Resolvidos', dot: 'bg-success' },
    ];

    const prioridades = [
        { id: 'baixa', label: 'Baixa' },
        { id: 'media', label: 'Média' },
        { id: 'alta', label: 'Alta' },
        { id: 'urgente', label: 'Urgente' },
    ];

    useEffect(() => {
        carregarTickets();
        carregarSetores();
    }, []);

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

    const carregarTickets = async () => {
        setLoading(true);
        try {
            const response = await fetch(`${API_URL}/admin/tickets?per_page=100`, {
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            if (response.ok) {
                const data = await response.json();
                setTickets(data.data || []);
            }
        } catch (error) {
            console.error('Erro ao carregar tickets:', error);
        } finally {
            setLoading(false);
        }
    };

    const carregarSetores = async () => {
        try {
            const response = await fetch(`${API_URL}/admin/setores-lista`, {
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            if (response.ok) {
                const data = await response.json();
                setSetores(data);
            }
        } catch (error) {
            console.error('Erro ao carregar setores:', error);
        }
    };

    const abrirTicket = async (ticket: TicketItem) => {
        try {
            const response = await fetch(`${API_URL}/admin/tickets/${ticket.id}`, {
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            if (response.ok) {
                const data = await response.json();
                setSelectedTicket(data);
            }
        } catch (error) {
            console.error('Erro:', error);
        }
    };

    const responderTicket = async () => {
        if ((!resposta.trim() && arquivosAnexos.length === 0) || !selectedTicket) return;
        setEnviando(true);
        try {
            const formData = new FormData();
            formData.append('mensagem', resposta || '(Anexo)');

            arquivosAnexos.forEach((arquivo, index) => {
                formData.append(`anexos[${index}]`, arquivo);
            });

            const response = await fetch(`${API_URL}/admin/tickets/${selectedTicket.id}/responder`, {
                method: 'POST',
                headers: { 'Authorization': `Bearer ${getToken()}` },
                body: formData,
            });
            if (response.ok) {
                setResposta('');
                setArquivosAnexos([]);
                abrirTicket(selectedTicket);
                carregarTickets();
                toast.success('Enviado', 'Resposta enviada com sucesso');
            }
        } catch (error) {
            toast.error('Erro', 'Erro ao enviar resposta');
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
        setResposta(prev => prev + emoji);
        setShowEmojiPicker(false);
        textareaRef.current?.focus();
    };

    const copyMessage = (msg: { id: number; mensagem: string }) => {
        navigator.clipboard.writeText(msg.mensagem);
        setCopiedMsgId(msg.id);
        setTimeout(() => setCopiedMsgId(null), 2000);
    };

    const startEditMessage = (msg: { id: number; mensagem: string }) => {
        setEditingMsgId(msg.id);
        setEditingMsgText(msg.mensagem);
    };

    const saveEditMessage = async () => {
        if (!editingMsgId || !editingMsgText.trim() || savingEdit) return;
        setSavingEdit(true);
        try {
            const response = await fetch(`${API_URL}/admin/tickets/mensagens/${editingMsgId}`, {
                method: 'PUT',
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
                body: JSON.stringify({ mensagem: editingMsgText.trim() }),
            });
            if (response.ok) {
                setEditingMsgId(null);
                if (selectedTicket) abrirTicket(selectedTicket);
                toast.success('Editado', 'Mensagem editada com sucesso');
            } else {
                const data = await response.json();
                toast.error('Erro', data.message || 'Erro ao editar');
            }
        } catch {
            toast.error('Erro', 'Erro de conexão');
        } finally {
            setSavingEdit(false);
        }
    };

    const deleteMessage = async (msgId: number) => {
        if (!confirm('Tem certeza que deseja excluir esta mensagem?')) return;
        try {
            const response = await fetch(`${API_URL}/admin/tickets/mensagens/${msgId}`, {
                method: 'DELETE',
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            if (response.ok) {
                toast.success('Excluído', 'Mensagem excluída');
                if (selectedTicket) abrirTicket(selectedTicket);
            } else {
                const data = await response.json();
                toast.error('Erro', data.message || 'Erro ao excluir');
            }
        } catch {
            toast.error('Erro', 'Erro de conexão');
        }
    };

    const canDeleteMessage = (msg: { is_admin: boolean; created_at: string }) => {
        if (!msg.is_admin) return false;
        const hoursAgo = (Date.now() - new Date(msg.created_at).getTime()) / (1000 * 60 * 60);
        return hoursAgo <= 3;
    };

    const isImageFile = (tipoMime: string | null) => {
        return tipoMime?.startsWith('image/');
    };

    const renderAnexo = (anexo: Anexo, isAdmin: boolean) => {
        const url = `${STORAGE_URL}/${anexo.caminho}`;

        if (isImageFile(anexo.tipo_mime)) {
            return (
                <a href={url} target="_blank" rel="noopener noreferrer" className="mt-2 block">
                    <img src={url} alt={anexo.nome_original} className="max-h-[150px] max-w-[200px] rounded-lg border border-white/20" />
                </a>
            );
        }

        return (
            <a
                href={url}
                target="_blank"
                rel="noopener noreferrer"
                className={cn('mt-2 flex items-center gap-2 rounded-lg p-2 transition-colors', isAdmin ? 'bg-white/10 hover:bg-white/20' : 'bg-muted hover:bg-muted/70')}
            >
                <FileText size={16} className={isAdmin ? 'text-white/70' : 'text-muted-foreground'} />
                <span className={cn('max-w-[150px] truncate text-xs', isAdmin ? 'text-white' : 'text-foreground')}>
                    {anexo.nome_original}
                </span>
                <Download size={14} className={isAdmin ? 'text-white/60' : 'text-muted-foreground'} />
            </a>
        );
    };

    const atualizarTicket = async (ticketId: number, dados: { status?: string; setor_id?: number; prioridade?: string }) => {
        try {
            const response = await fetch(`${API_URL}/admin/tickets/${ticketId}/status`, {
                method: 'PUT',
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
                body: JSON.stringify(dados),
            });
            if (response.ok) {
                const ticketAtualizado = await response.json();
                carregarTickets();
                if (selectedTicket?.id === ticketId) {
                    setSelectedTicket({ ...selectedTicket, ...ticketAtualizado });
                }
                toast.success('Atualizado', 'Ticket atualizado com sucesso');
            }
        } catch (error) {
            toast.error('Erro', 'Erro ao atualizar ticket');
        }
    };

    const getPrioridadeConfig = (prioridade: string) => {
        const configs: Record<string, { label: string; className: string }> = {
            baixa: { label: 'Baixa', className: 'border-border bg-muted text-muted-foreground' },
            media: { label: 'Média', className: 'border-info/30 bg-info/10 text-info' },
            alta: { label: 'Alta', className: 'border-warning/30 bg-warning/10 text-warning' },
            urgente: { label: 'Urgente', className: 'border-destructive/30 bg-destructive/10 text-destructive' },
        };
        return configs[prioridade] || configs.media;
    };

    const getTipoConfig = (tipo: string) => {
        const configs: Record<string, { label: string }> = {
            suporte_tecnico: { label: 'Técnico' },
            suporte_juridico: { label: 'Jurídico' },
        };
        return configs[tipo] || configs.suporte_tecnico;
    };

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    if (selectedTicket) {
        return (
            <div className="flex h-[calc(100vh-100px)] flex-col">
                {/* Header */}
                <Card className="shadow-none rounded-b-none border-b p-0">
                    <CardContent className="p-6">
                        <div className="flex items-start justify-between gap-4">
                            <div className="flex min-w-0 flex-1 items-center gap-4">
                                <Button variant="ghost" size="icon" onClick={() => setSelectedTicket(null)}>
                                    <ArrowLeft size={20} className="text-muted-foreground" />
                                </Button>
                                <div className="min-w-0 flex-1">
                                    <div className="mb-1 flex flex-wrap items-center gap-2">
                                        <span className="flex items-center gap-1 text-[10px] text-muted-foreground">
                                            <Building2 size={10} />
                                            {selectedTicket.empresa?.razao_social}
                                        </span>
                                    </div>
                                    <h3 className="text-lg font-semibold">{selectedTicket.titulo}</h3>
                                </div>
                            </div>
                        </div>

                        {/* Edição de Setor e Prioridade */}
                        <div className="mt-4 grid grid-cols-2 gap-4 md:grid-cols-4">
                            <div>
                                <label className="mb-1 block text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Setor</label>
                                <select
                                    value={selectedTicket.setor_id || selectedTicket.setor?.id}
                                    onChange={(e) => atualizarTicket(selectedTicket.id, { setor_id: Number(e.target.value) })}
                                    className="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                >
                                    {setores.map(s => (
                                        <option key={s.id} value={s.id}>{s.nome}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="mb-1 block text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Prioridade</label>
                                <select
                                    value={selectedTicket.prioridade}
                                    onChange={(e) => atualizarTicket(selectedTicket.id, { prioridade: e.target.value })}
                                    className="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                >
                                    {prioridades.map(p => (
                                        <option key={p.id} value={p.id}>{p.label}</option>
                                    ))}
                                </select>
                            </div>
                            <div className="col-span-2">
                                <label className="mb-1 block text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Status</label>
                                <div className="flex flex-wrap gap-2">
                                    {columns.map(col => (
                                        <Badge
                                            key={col.id}
                                            variant="outline"
                                            onClick={() => atualizarTicket(selectedTicket.id, { status: col.id })}
                                            className={cn('cursor-pointer text-[10px] font-semibold uppercase', selectedTicket.status === col.id && 'border-transparent bg-primary text-primary-foreground')}
                                        >
                                            {col.label}
                                        </Badge>
                                    ))}
                                </div>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {/* Messages */}
                <div className="flex-1 space-y-4 overflow-y-auto bg-background p-6">
                    {selectedTicket.mensagens?.map((msg, index) => (
                        <div key={msg.id || index} className={cn('group flex', msg.is_admin ? 'justify-end' : 'justify-start')}>
                            {!msg.is_admin && (
                                <div className="mr-2 flex items-center gap-0.5 opacity-0 transition-opacity group-hover:opacity-100">
                                    <button onClick={() => copyMessage(msg)} className="rounded-lg p-1.5 text-muted-foreground hover:bg-accent hover:text-primary" title="Copiar">
                                        {copiedMsgId === msg.id ? <Check size={14} className="text-success" /> : <Copy size={14} />}
                                    </button>
                                </div>
                            )}
                            <div className={cn('max-w-[80%] rounded-2xl p-4', msg.is_admin ? 'bg-primary text-primary-foreground' : 'border border-border bg-card')}>
                                <div className="mb-1 flex items-center gap-2">
                                    <User size={12} className={msg.is_admin ? 'text-primary-foreground/70' : 'text-muted-foreground'} />
                                    <span className={cn('text-[10px] font-semibold', msg.is_admin ? 'text-primary-foreground/80' : 'text-muted-foreground')}>
                                        {msg.is_admin ? 'Você (Suporte)' : msg.user?.name}
                                    </span>
                                </div>
                                {editingMsgId === msg.id ? (
                                    <div className="space-y-2">
                                        <textarea
                                            value={editingMsgText}
                                            onChange={(e) => setEditingMsgText(e.target.value)}
                                            onKeyDown={(e) => { if (e.key === 'Escape') setEditingMsgId(null); }}
                                            className="w-full resize-none rounded-lg border border-white/30 bg-white/90 px-3 py-2 text-sm text-foreground outline-none focus:ring-2 focus:ring-ring"
                                            rows={3}
                                            autoFocus
                                        />
                                        <div className="flex justify-end gap-1.5">
                                            <button onClick={() => setEditingMsgId(null)} className="rounded-lg bg-white/20 px-3 py-1 text-xs font-semibold transition-colors hover:bg-white/30">Cancelar</button>
                                            <button onClick={saveEditMessage} disabled={savingEdit} className="flex items-center gap-1 rounded-lg bg-white px-3 py-1 text-xs font-semibold text-primary transition-colors hover:bg-white/90 disabled:opacity-50">
                                                {savingEdit ? <Loader2 size={12} className="animate-spin" /> : <Check size={12} />} Salvar
                                            </button>
                                        </div>
                                    </div>
                                ) : (
                                    <p className={cn('whitespace-pre-wrap text-sm', msg.is_admin ? 'text-primary-foreground' : 'text-foreground')}>{msg.mensagem}</p>
                                )}

                                {msg.anexos && msg.anexos.length > 0 && (
                                    <div className="mt-2 space-y-1">
                                        {msg.anexos.map(anexo => (
                                            <div key={anexo.id}>
                                                {renderAnexo(anexo, msg.is_admin)}
                                            </div>
                                        ))}
                                    </div>
                                )}

                                <p className={cn('mt-2 text-[10px]', msg.is_admin ? 'text-primary-foreground/60' : 'text-muted-foreground')}>
                                    {new Date(msg.created_at).toLocaleString('pt-BR')}
                                </p>
                            </div>
                            {msg.is_admin && (
                                <div className="ml-2 flex items-center gap-0.5 opacity-0 transition-opacity group-hover:opacity-100">
                                    <button onClick={() => copyMessage(msg)} className="rounded-lg p-1.5 text-muted-foreground hover:bg-accent hover:text-primary" title="Copiar">
                                        {copiedMsgId === msg.id ? <Check size={14} className="text-success" /> : <Copy size={14} />}
                                    </button>
                                    <button onClick={() => startEditMessage(msg)} className="rounded-lg p-1.5 text-muted-foreground hover:bg-accent hover:text-warning" title="Editar">
                                        <Pencil size={14} />
                                    </button>
                                    {canDeleteMessage(msg) && (
                                        <button onClick={() => deleteMessage(msg.id)} className="rounded-lg p-1.5 text-muted-foreground hover:bg-destructive/10 hover:text-destructive" title="Excluir (até 3h)">
                                            <Trash2 size={14} />
                                        </button>
                                    )}
                                </div>
                            )}
                        </div>
                    ))}
                </div>

                {/* Reply Input */}
                <Card className="shadow-none rounded-t-none border-t p-0">
                    <CardContent className="p-4">
                        {arquivosAnexos.length > 0 && (
                            <div className="mb-3 flex flex-wrap gap-2">
                                {arquivosAnexos.map((arquivo, index) => (
                                    <div key={index} className="group relative">
                                        {arquivo.type.startsWith('image/') ? (
                                            <div className="relative">
                                                <img
                                                    src={URL.createObjectURL(arquivo)}
                                                    alt={arquivo.name}
                                                    className="size-20 rounded-lg border border-border object-cover"
                                                />
                                                <button
                                                    onClick={() => removerArquivo(index)}
                                                    className="absolute -right-1.5 -top-1.5 rounded-full bg-destructive p-0.5 text-destructive-foreground opacity-0 shadow-md transition-opacity group-hover:opacity-100"
                                                >
                                                    <X size={12} />
                                                </button>
                                            </div>
                                        ) : (
                                            <div className="flex items-center gap-2 rounded-lg bg-muted px-3 py-1.5 text-sm">
                                                <Paperclip size={14} className="text-muted-foreground" />
                                                <span className="max-w-[150px] truncate">{arquivo.name}</span>
                                                <button onClick={() => removerArquivo(index)} className="text-muted-foreground hover:text-destructive">
                                                    <X size={14} />
                                                </button>
                                            </div>
                                        )}
                                    </div>
                                ))}
                            </div>
                        )}

                        <div className="flex items-end gap-3">
                            <input
                                ref={fileInputRef}
                                type="file"
                                multiple
                                onChange={handleFileSelect}
                                className="hidden"
                                accept=".pdf,.doc,.docx,.xls,.xlsx,.png,.jpg,.jpeg,.gif,.txt,.zip,.rar"
                            />
                            <Button variant="ghost" size="icon" onClick={() => fileInputRef.current?.click()} title="Anexar arquivo">
                                <Paperclip size={20} />
                            </Button>
                            <div className="relative" ref={emojiPickerRef}>
                                <Button variant="ghost" size="icon" onClick={() => setShowEmojiPicker(!showEmojiPicker)} title="Emojis">
                                    <Smile size={20} />
                                </Button>
                                {showEmojiPicker && (
                                    <div className="absolute bottom-14 left-0 z-50 w-[280px] rounded-xl border border-border bg-card p-3 shadow-2xl">
                                        <div className="grid grid-cols-6 gap-1">
                                            {emojis.map((emoji, i) => (
                                                <button key={i} onClick={() => insertEmoji(emoji)} className="rounded-lg p-1.5 text-xl transition-colors hover:bg-accent">
                                                    {emoji}
                                                </button>
                                            ))}
                                        </div>
                                    </div>
                                )}
                            </div>
                            <textarea
                                ref={textareaRef}
                                value={resposta}
                                onChange={e => setResposta(e.target.value)}
                                onPaste={handlePaste}
                                placeholder="Digite sua resposta... (Ctrl+V para colar print)"
                                className="flex-1 resize-none rounded-xl border border-input bg-transparent px-4 py-3 text-sm outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                rows={3}
                            />
                            <Button onClick={responderTicket} disabled={enviando || (!resposta.trim() && arquivosAnexos.length === 0)} size="icon" className="size-12 shrink-0 rounded-xl">
                                {enviando ? <Loader2 size={18} className="animate-spin" /> : <Send size={18} />}
                            </Button>
                        </div>
                    </CardContent>
                </Card>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader title="Tickets de Suporte" description="Gerencie os tickets das empresas" />

            {/* Filtro por Tipo */}
            <div className="flex gap-2">
                <Badge
                    variant="outline"
                    onClick={() => setFiltroTipo('todos')}
                    className={cn('cursor-pointer text-xs font-semibold', filtroTipo === 'todos' && 'border-transparent bg-primary text-primary-foreground')}
                >
                    Todos Tipos
                </Badge>
                <Badge
                    variant="outline"
                    onClick={() => setFiltroTipo('suporte_tecnico')}
                    className={cn('cursor-pointer gap-1 text-xs font-semibold', filtroTipo === 'suporte_tecnico' && 'border-transparent bg-primary text-primary-foreground')}
                >
                    <Wrench size={12} /> Técnico
                </Badge>
                <Badge
                    variant="outline"
                    onClick={() => setFiltroTipo('suporte_juridico')}
                    className={cn('cursor-pointer gap-1 text-xs font-semibold', filtroTipo === 'suporte_juridico' && 'border-transparent bg-primary text-primary-foreground')}
                >
                    <Scale size={12} /> Jurídico
                </Badge>
            </div>

            {/* Kanban Board */}
            <div className="grid min-h-[60vh] grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-5">
                {columns.map(column => {
                    const columnTickets = tickets.filter(t => t.status === column.id && (filtroTipo === 'todos' || t.tipo === filtroTipo));
                    return (
                        <Card key={column.id} className="shadow-none">
                            <CardContent className="p-4">
                                <div className="mb-4 flex items-center justify-between">
                                    <div className="flex items-center gap-2">
                                        <div className={cn('size-2.5 rounded-full', column.dot)} />
                                        <span className="text-sm font-semibold uppercase tracking-wide text-foreground">{column.label}</span>
                                    </div>
                                    <span className="rounded-md bg-muted px-2 py-1 text-xs font-semibold text-muted-foreground">{columnTickets.length}</span>
                                </div>

                                <div className="space-y-3">
                                    {columnTickets.map(ticket => {
                                        const prioConfig = getPrioridadeConfig(ticket.prioridade);
                                        const tipoConfig = getTipoConfig(ticket.tipo);
                                        return (
                                            <button
                                                key={ticket.id}
                                                onClick={() => abrirTicket(ticket)}
                                                className="group w-full rounded-xl border border-border bg-card p-4 text-left transition-all hover:border-primary/40 hover:shadow-sm"
                                            >
                                                <div className="mb-2 flex items-start justify-between gap-2">
                                                    <div className="flex flex-wrap gap-1">
                                                        <Badge variant="outline" className={cn('text-[9px] font-semibold', prioConfig.className)}>
                                                            {prioConfig.label}
                                                        </Badge>
                                                        <Badge variant="outline" className="gap-0.5 text-[9px] font-semibold">
                                                            {ticket.tipo === 'suporte_tecnico' ? <Wrench size={9} /> : <Scale size={9} />} {tipoConfig.label}
                                                        </Badge>
                                                    </div>
                                                    <ChevronRight size={14} className="shrink-0 text-muted-foreground transition-colors group-hover:text-primary" />
                                                </div>
                                                <h4 className="mb-2 line-clamp-2 text-sm font-semibold">{ticket.titulo}</h4>
                                                <div className="mb-1 flex items-center gap-1 text-[10px] text-muted-foreground">
                                                    <Building2 size={10} />
                                                    <span className="truncate">{ticket.empresa?.razao_social}</span>
                                                </div>
                                                <div className="flex items-center gap-1 text-[10px] text-muted-foreground">
                                                    <User size={10} />
                                                    <span className="truncate">{ticket.setor?.nome}</span>
                                                </div>
                                                <p className="mt-2 text-[10px] text-muted-foreground">
                                                    {new Date(ticket.created_at).toLocaleDateString('pt-BR')}
                                                </p>
                                            </button>
                                        );
                                    })}
                                    {columnTickets.length === 0 && (
                                        <div className="py-8 text-center text-muted-foreground">
                                            <Ticket size={24} className="mx-auto mb-2 opacity-30" />
                                            <p className="text-xs">Nenhum ticket</p>
                                        </div>
                                    )}
                                </div>
                            </CardContent>
                        </Card>
                    );
                })}
            </div>
        </div>
    );
};

export default TicketsKanbanPage;
