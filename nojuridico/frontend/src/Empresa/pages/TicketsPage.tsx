import React, { useState, useEffect, useRef } from 'react';
import { Ticket, Plus, Search, Loader2, MessageSquare, Clock, AlertCircle, CheckCircle, ChevronRight, Building2, ChevronDown, Wrench, Scale, Upload, Paperclip, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import { Card, CardContent } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Textarea } from '../../components/ui/textarea';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '../../components/ui/dialog';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface TicketItem {
    id: number;
    titulo: string;
    descricao: string;
    status: string;
    prioridade: string;
    tipo: string;
    setor: { id: number; nome: string };
    created_at: string;
    ultima_mensagem?: { mensagem: string; is_admin: boolean; created_at: string };
}

interface Setor {
    id: number;
    nome: string;
}

interface TicketsPageProps {
    onNavigate?: (view: string, params?: Record<string, unknown>) => void;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const TicketsPage: React.FC<TicketsPageProps> = ({ onNavigate }) => {
    const [tickets, setTickets] = useState<TicketItem[]>([]);
    const [setores, setSetores] = useState<Setor[]>([]);
    const [loading, setLoading] = useState(true);
    const [searchTerm, setSearchTerm] = useState('');
    const [filtroStatus, setFiltroStatus] = useState('todos');
    const [filtroTipo, setFiltroTipo] = useState('todos');
    const [showNovoModal, setShowNovoModal] = useState(false);
    const [criando, setCriando] = useState(false);
    const [novoTicket, setNovoTicket] = useState({ setor_id: '', titulo: '', descricao: '', prioridade: 'media', tipo: 'suporte_tecnico' });
    const [arquivosAnexos, setArquivosAnexos] = useState<File[]>([]);
    const [setorSearchTerm, setSetorSearchTerm] = useState('');
    const [showSetorDropdown, setShowSetorDropdown] = useState(false);
    const setorDropdownRef = useRef<HTMLDivElement>(null);
    const fileInputRef = useRef<HTMLInputElement>(null);

    // Estado para modal de exclusão
    const [showConfirmExcluir, setShowConfirmExcluir] = useState(false);
    const [ticketParaExcluir, setTicketParaExcluir] = useState<TicketItem | null>(null);
    const [loadingExcluir, setLoadingExcluir] = useState(false);

    const getToken = () => localStorage.getItem('empresa_token');

    const setoresFiltrados = setores.filter(s =>
        s.nome.toLowerCase().includes(setorSearchTerm.toLowerCase())
    );

    const setorSelecionado = setores.find(s => s.id.toString() === novoTicket.setor_id);

    useEffect(() => {
        carregarTickets();
        carregarSetores();
    }, []);

    // Fechar dropdown ao clicar fora
    useEffect(() => {
        const handleClickOutside = (event: MouseEvent) => {
            if (setorDropdownRef.current && !setorDropdownRef.current.contains(event.target as Node)) {
                setShowSetorDropdown(false);
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    const carregarTickets = async () => {
        setLoading(true);
        try {
            const response = await fetch(`${API_URL}/empresa/tickets`, {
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
            const response = await fetch(`${API_URL}/empresa/tickets/setores`, {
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

    const criarTicket = async () => {
        if (!novoTicket.setor_id || !novoTicket.titulo || !novoTicket.descricao) return;
        setCriando(true);
        try {
            const formData = new FormData();
            formData.append('setor_id', novoTicket.setor_id);
            formData.append('titulo', novoTicket.titulo);
            formData.append('descricao', novoTicket.descricao);
            formData.append('prioridade', novoTicket.prioridade);
            formData.append('tipo', novoTicket.tipo);

            // Adiciona múltiplos arquivos
            arquivosAnexos.forEach((arquivo, index) => {
                formData.append(`anexos[${index}]`, arquivo);
            });

            const response = await fetch(`${API_URL}/empresa/tickets`, {
                method: 'POST',
                headers: { 'Authorization': `Bearer ${getToken()}` },
                body: formData,
            });
            if (response.ok) {
                setShowNovoModal(false);
                setNovoTicket({ setor_id: '', titulo: '', descricao: '', prioridade: 'media', tipo: 'suporte_tecnico' });
                setArquivosAnexos([]);
                setSetorSearchTerm('');
                carregarTickets();
                toast.success('Ticket criado com sucesso!');
            } else {
                const data = await response.json();
                toast.error(data.message || 'Erro ao criar ticket');
            }
        } catch (error) {
            console.error('Erro ao criar ticket:', error);
            toast.error('Erro de conexão');
        } finally {
            setCriando(false);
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

    const abrirTicket = (ticketId: number) => {
        if (onNavigate) {
            onNavigate('ticket_chat', { ticketId });
        }
    };

    const excluirTicket = async (ticket: TicketItem, e: React.MouseEvent) => {
        e.stopPropagation();
        setTicketParaExcluir(ticket);
        setShowConfirmExcluir(true);
    };

    const confirmarExclusao = async () => {
        if (!ticketParaExcluir) return;
        setLoadingExcluir(true);
        try {
            const response = await fetch(`${API_URL}/empresa/tickets/${ticketParaExcluir.id}`, {
                method: 'DELETE',
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            if (response.ok) {
                toast.success('Ticket excluído com sucesso!');
                setShowConfirmExcluir(false);
                setTicketParaExcluir(null);
                carregarTickets();
            } else {
                const data = await response.json();
                toast.error(data.message || 'Erro ao excluir ticket');
            }
        } catch (error) {
            console.error('Erro ao excluir ticket:', error);
            toast.error('Erro de conexão');
        } finally {
            setLoadingExcluir(false);
        }
    };

    const getStatusConfig = (status: string) => {
        const configs: Record<string, { label: string; color: string; icon: React.ReactNode }> = {
            aberto: { label: 'Aberto', color: 'border-transparent bg-blue-100 text-blue-700', icon: <AlertCircle size={12} /> },
            pendente: { label: 'Pendente', color: 'border-transparent bg-primary/10 text-primary', icon: <Clock size={12} /> },
            em_andamento: { label: 'Em Andamento', color: 'border-transparent bg-amber-100 text-amber-700', icon: <Clock size={12} /> },
            aguardando_resposta: { label: 'Aguardando', color: 'border-transparent bg-violet-100 text-violet-700', icon: <MessageSquare size={12} /> },
            resolvido: { label: 'Resolvido', color: 'border-transparent bg-emerald-100 text-emerald-700', icon: <CheckCircle size={12} /> },
            fechado: { label: 'Fechado', color: 'border-transparent bg-muted text-muted-foreground', icon: <CheckCircle size={12} /> },
        };
        return configs[status] || configs.aberto;
    };

    const getPrioridadeConfig = (prioridade: string) => {
        const configs: Record<string, { label: string; color: string }> = {
            baixa: { label: 'Baixa', color: 'text-muted-foreground' },
            media: { label: 'Média', color: 'text-blue-600' },
            alta: { label: 'Alta', color: 'text-primary' },
            urgente: { label: 'Urgente', color: 'text-red-600' },
        };
        return configs[prioridade] || configs.media;
    };

    const getTipoConfig = (tipo: string) => {
        const configs: Record<string, { label: string; color: string }> = {
            suporte_tecnico: { label: 'Técnico', color: 'border-transparent bg-cyan-100 text-cyan-700' },
            suporte_juridico: { label: 'Jurídico', color: 'border-transparent bg-violet-100 text-violet-700' },
        };
        return configs[tipo] || configs.suporte_tecnico;
    };

    const ticketsFiltrados = tickets.filter(t => {
        const matchSearch = t.titulo.toLowerCase().includes(searchTerm.toLowerCase());
        const matchStatus = filtroStatus === 'todos' || t.status === filtroStatus;
        const matchTipo = filtroTipo === 'todos' || t.tipo === filtroTipo;
        return matchSearch && matchStatus && matchTipo;
    });

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Modal Confirmar Exclusão */}
            <Dialog open={showConfirmExcluir} onOpenChange={(open) => { if (!open && !loadingExcluir) { setShowConfirmExcluir(false); setTicketParaExcluir(null); } }}>
                <DialogContent className="ds">
                    {ticketParaExcluir && (
                        <div className="flex flex-col items-center text-center">
                            <div className="mb-4 flex size-14 items-center justify-center rounded-full bg-red-50 text-red-600">
                                <Trash2 size={26} />
                            </div>
                            <h3 className="text-lg font-semibold">Excluir Ticket</h3>
                            <p className="mt-1 text-sm text-muted-foreground">Tem certeza que deseja excluir o ticket:</p>
                            <p className="mt-1 text-sm font-semibold">"{ticketParaExcluir.titulo}"</p>
                            <p className="mt-4 flex items-center gap-1.5 rounded-lg bg-red-50 px-3 py-2 text-xs font-medium text-red-600">
                                <AlertCircle size={12} />
                                Esta ação não pode ser desfeita. Todas as mensagens e anexos serão removidos.
                            </p>
                            <div className="mt-6 flex w-full gap-3">
                                <Button variant="outline" className="flex-1" disabled={loadingExcluir} onClick={() => { setShowConfirmExcluir(false); setTicketParaExcluir(null); }}>
                                    Cancelar
                                </Button>
                                <Button className="flex-1 bg-red-600 text-white hover:bg-red-700" disabled={loadingExcluir} onClick={confirmarExclusao}>
                                    {loadingExcluir && <Loader2 size={16} className="animate-spin" />}
                                    {loadingExcluir ? 'Excluindo...' : 'Sim, Excluir'}
                                </Button>
                            </div>
                        </div>
                    )}
                </DialogContent>
            </Dialog>

            {/* Modal Novo Ticket */}
            <Dialog open={showNovoModal} onOpenChange={setShowNovoModal}>
                <DialogContent className="ds max-h-[90vh] max-w-2xl overflow-y-auto">
                    <DialogHeader>
                        <div className="flex items-center gap-3">
                            <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-muted text-foreground">
                                <Ticket size={20} />
                            </div>
                            <DialogTitle>Novo Ticket de Suporte</DialogTitle>
                        </div>
                    </DialogHeader>

                    <div className="space-y-4">
                        {/* Select Pesquisável de Setor */}
                        <div ref={setorDropdownRef} className="relative space-y-2">
                            <Label>Setor *</Label>
                            <button
                                type="button"
                                onClick={() => setShowSetorDropdown(!showSetorDropdown)}
                                className="flex w-full items-center justify-between rounded-md border border-input px-3 py-2 text-sm hover:border-ring"
                            >
                                <span className={setorSelecionado ? 'font-medium' : 'text-muted-foreground'}>
                                    {setorSelecionado ? setorSelecionado.nome : 'Selecione o setor...'}
                                </span>
                                <ChevronDown size={16} className={cn('text-muted-foreground transition-transform', showSetorDropdown && 'rotate-180')} />
                            </button>

                            {showSetorDropdown && (
                                <div className="absolute z-10 mt-1 w-full overflow-hidden rounded-lg border border-border bg-card shadow-xl">
                                    <div className="border-b border-border p-2">
                                        <div className="relative">
                                            <Search className="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                                            <Input
                                                type="text"
                                                value={setorSearchTerm}
                                                onChange={e => setSetorSearchTerm(e.target.value)}
                                                placeholder="Buscar setor..."
                                                className="h-9 pl-9"
                                                autoFocus
                                            />
                                        </div>
                                    </div>
                                    <div className="max-h-48 overflow-y-auto">
                                        {setoresFiltrados.length === 0 ? (
                                            <div className="px-4 py-3 text-center text-sm text-muted-foreground">Nenhum setor encontrado</div>
                                        ) : (
                                            setoresFiltrados.map(s => (
                                                <div
                                                    key={s.id}
                                                    onClick={() => {
                                                        setNovoTicket({ ...novoTicket, setor_id: s.id.toString() });
                                                        setShowSetorDropdown(false);
                                                        setSetorSearchTerm('');
                                                    }}
                                                    className={cn(
                                                        'cursor-pointer px-4 py-3 text-sm transition-colors hover:bg-accent',
                                                        novoTicket.setor_id === s.id.toString() && 'bg-accent font-medium text-primary'
                                                    )}
                                                >
                                                    {s.nome}
                                                </div>
                                            ))
                                        )}
                                    </div>
                                </div>
                            )}
                        </div>

                        <div className="space-y-2">
                            <Label>Prioridade</Label>
                            <div className="flex gap-2">
                                {['baixa', 'media', 'alta', 'urgente'].map(p => (
                                    <button
                                        key={p}
                                        type="button"
                                        onClick={() => setNovoTicket({ ...novoTicket, prioridade: p })}
                                        className={cn(
                                            'flex-1 rounded-md py-2 text-xs font-semibold capitalize transition-all',
                                            novoTicket.prioridade === p ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground hover:bg-accent'
                                        )}
                                    >
                                        {p === 'media' ? 'Média' : p}
                                    </button>
                                ))}
                            </div>
                        </div>

                        <div className="space-y-2">
                            <Label>Tipo de Suporte</Label>
                            <div className="flex gap-2">
                                <button
                                    type="button"
                                    onClick={() => setNovoTicket({ ...novoTicket, tipo: 'suporte_tecnico' })}
                                    className={cn(
                                        'flex flex-1 items-center justify-center gap-1.5 rounded-md py-2 text-xs font-semibold transition-all',
                                        novoTicket.tipo === 'suporte_tecnico' ? 'bg-cyan-600 text-white' : 'bg-cyan-100 text-cyan-700 hover:bg-cyan-200'
                                    )}
                                >
                                    <Wrench size={14} /> Técnico
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setNovoTicket({ ...novoTicket, tipo: 'suporte_juridico' })}
                                    className={cn(
                                        'flex flex-1 items-center justify-center gap-1.5 rounded-md py-2 text-xs font-semibold transition-all',
                                        novoTicket.tipo === 'suporte_juridico' ? 'bg-violet-600 text-white' : 'bg-violet-100 text-violet-700 hover:bg-violet-200'
                                    )}
                                >
                                    <Scale size={14} /> Jurídico
                                </button>
                            </div>
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="ticket-titulo">Título *</Label>
                            <Input
                                id="ticket-titulo"
                                type="text"
                                value={novoTicket.titulo}
                                onChange={e => setNovoTicket({ ...novoTicket, titulo: e.target.value })}
                                placeholder="Resumo do problema..."
                            />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="ticket-descricao">Descrição *</Label>
                            <Textarea
                                id="ticket-descricao"
                                value={novoTicket.descricao}
                                onChange={e => setNovoTicket({ ...novoTicket, descricao: e.target.value })}
                                onPaste={(e) => {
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
                                }}
                                className="resize-none"
                                rows={10}
                                placeholder="Descreva detalhadamente o problema... (Ctrl+V para colar print)"
                            />
                        </div>

                        {/* Upload de Arquivos */}
                        <div className="space-y-2">
                            <Label>Anexos</Label>
                            <input
                                ref={fileInputRef}
                                type="file"
                                multiple
                                onChange={handleFileSelect}
                                className="hidden"
                                accept=".pdf,.doc,.docx,.xls,.xlsx,.png,.jpg,.jpeg,.gif,.txt,.zip,.rar"
                            />
                            <button
                                type="button"
                                onClick={() => fileInputRef.current?.click()}
                                className="flex w-full items-center justify-center gap-2 rounded-md border-2 border-dashed border-border p-3 text-sm font-medium text-muted-foreground transition-all hover:border-primary hover:bg-primary/5 hover:text-primary"
                            >
                                <Upload size={16} />
                                Clique para anexar arquivos
                            </button>
                            {arquivosAnexos.length > 0 && (
                                <div className="space-y-2 pt-1">
                                    {arquivosAnexos.map((arquivo, index) => (
                                        <div key={index} className="flex items-center justify-between rounded-md bg-muted p-2">
                                            <div className="flex items-center gap-2 truncate">
                                                {arquivo.type.startsWith('image/') ? (
                                                    <img
                                                        src={URL.createObjectURL(arquivo)}
                                                        alt={arquivo.name}
                                                        className="size-12 shrink-0 rounded-md border border-border object-cover"
                                                    />
                                                ) : (
                                                    <Paperclip size={14} className="shrink-0 text-muted-foreground" />
                                                )}
                                                <span className="truncate text-sm">{arquivo.name}</span>
                                                <span className="text-xs text-muted-foreground">({(arquivo.size / 1024).toFixed(1)} KB)</span>
                                            </div>
                                            <button type="button" onClick={() => removerArquivo(index)} className="rounded p-1 text-red-500 hover:bg-red-50">
                                                <Trash2 size={14} />
                                            </button>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>

                    <div className="mt-2 flex gap-3">
                        <Button variant="outline" className="flex-1" onClick={() => setShowNovoModal(false)}>
                            Cancelar
                        </Button>
                        <Button
                            className="flex-1"
                            onClick={criarTicket}
                            disabled={criando || !novoTicket.setor_id || !novoTicket.titulo || !novoTicket.descricao}
                        >
                            {criando && <Loader2 size={16} className="animate-spin" />}
                            Criar Ticket
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>

            {/* Header */}
            <PageHeader
                title="Tickets de Suporte"
                description="Entre em contato com nossa equipe de suporte"
                actions={
                    <Button onClick={() => setShowNovoModal(true)}>
                        <Plus size={16} />
                        Novo Ticket
                    </Button>
                }
            />

            {/* Search and Filters */}
            <div className="flex flex-wrap gap-2">
                <div className="relative min-w-[250px] flex-1">
                    <Search className="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <Input
                        type="text"
                        placeholder="Buscar tickets..."
                        value={searchTerm}
                        onChange={e => setSearchTerm(e.target.value)}
                        className="h-10 pl-9"
                    />
                </div>
                <div className="flex flex-wrap gap-1.5">
                    {['todos', 'aberto', 'pendente', 'em_andamento', 'aguardando_resposta', 'resolvido'].map(status => (
                        <Badge
                            key={status}
                            variant="outline"
                            onClick={() => setFiltroStatus(status)}
                            className={cn(
                                'cursor-pointer whitespace-nowrap px-3 py-1.5 text-xs font-semibold',
                                filtroStatus === status && 'border-transparent bg-primary text-primary-foreground'
                            )}
                        >
                            {status === 'todos' ? 'Todos' : getStatusConfig(status).label}
                        </Badge>
                    ))}
                </div>
                <div className="flex gap-1.5">
                    <Badge
                        variant="outline"
                        onClick={() => setFiltroTipo('todos')}
                        className={cn('cursor-pointer px-3 py-1.5 text-xs font-semibold', filtroTipo === 'todos' && 'border-transparent bg-primary text-primary-foreground')}
                    >
                        Todos Tipos
                    </Badge>
                    <Badge
                        variant="outline"
                        onClick={() => setFiltroTipo('suporte_tecnico')}
                        className={cn(
                            'flex cursor-pointer items-center gap-1 px-3 py-1.5 text-xs font-semibold',
                            filtroTipo === 'suporte_tecnico' && 'border-transparent bg-primary text-primary-foreground'
                        )}
                    >
                        <Wrench size={12} /> Técnico
                    </Badge>
                    <Badge
                        variant="outline"
                        onClick={() => setFiltroTipo('suporte_juridico')}
                        className={cn(
                            'flex cursor-pointer items-center gap-1 px-3 py-1.5 text-xs font-semibold',
                            filtroTipo === 'suporte_juridico' && 'border-transparent bg-primary text-primary-foreground'
                        )}
                    >
                        <Scale size={12} /> Jurídico
                    </Badge>
                </div>
            </div>

            {/* Lista de Tickets */}
            <div className="space-y-3">
                {ticketsFiltrados.length === 0 ? (
                    <Card className="shadow-none">
                        <CardContent className="p-12 text-center">
                            <Ticket className="mx-auto mb-4 size-12 text-muted-foreground/40" />
                            <p className="font-medium text-muted-foreground">Nenhum ticket encontrado</p>
                            <p className="mt-1 text-sm text-muted-foreground">Crie um novo ticket para solicitar suporte</p>
                        </CardContent>
                    </Card>
                ) : (
                    ticketsFiltrados.map(ticket => {
                        const statusConfig = getStatusConfig(ticket.status);
                        const prioridadeConfig = getPrioridadeConfig(ticket.prioridade);
                        const tipoConfig = getTipoConfig(ticket.tipo);
                        return (
                            <Card
                                key={ticket.id}
                                onClick={() => abrirTicket(ticket.id)}
                                className="group cursor-pointer shadow-none transition-all hover:border-primary/30 hover:shadow-sm"
                            >
                                <CardContent className="flex items-start justify-between gap-4 p-4">
                                    <div className="min-w-0 flex-1">
                                        <div className="mb-1 flex flex-wrap items-center gap-2">
                                            <Badge variant="outline" className={cn('flex items-center gap-1 text-[10px] font-semibold', statusConfig.color)}>
                                                {statusConfig.icon}
                                                {statusConfig.label}
                                            </Badge>
                                            <Badge variant="outline" className={cn('flex items-center gap-1 text-[10px] font-semibold', tipoConfig.color)}>
                                                {ticket.tipo === 'suporte_tecnico' ? <Wrench size={10} /> : <Scale size={10} />} {tipoConfig.label}
                                            </Badge>
                                            <span className={cn('text-[10px] font-semibold', prioridadeConfig.color)}>{prioridadeConfig.label}</span>
                                            <span className="flex items-center gap-1 text-[10px] text-muted-foreground">
                                                <Building2 size={10} />
                                                {ticket.setor?.nome}
                                            </span>
                                        </div>
                                        <h3 className="truncate font-semibold">{ticket.titulo}</h3>
                                        <p className="mt-1 truncate text-sm text-muted-foreground">{ticket.descricao}</p>
                                        <p className="mt-2 text-[10px] text-muted-foreground">
                                            Criado em {new Date(ticket.created_at).toLocaleDateString('pt-BR')}
                                        </p>
                                    </div>
                                    <div className="flex shrink-0 items-center gap-1">
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            className="size-8 text-red-400 opacity-0 hover:bg-red-50 hover:text-red-600 group-hover:opacity-100"
                                            onClick={(e) => excluirTicket(ticket, e)}
                                            title="Excluir Ticket"
                                        >
                                            <Trash2 size={16} />
                                        </Button>
                                        <ChevronRight size={18} className="text-muted-foreground/50 transition-colors group-hover:text-primary" />
                                    </div>
                                </CardContent>
                            </Card>
                        );
                    })
                )}
            </div>
        </div>
    );
};

export default TicketsPage;
