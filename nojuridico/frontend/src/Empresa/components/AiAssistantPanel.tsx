import React, { useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
    AlertTriangle,
    ArrowLeft,
    ArrowUp,
    Bot,
    Database,
    FileText,
    Languages,
    Loader2,
    MessageCircle,
    MessageSquarePlus,
    Plus,
    Sparkles,
    Wand2,
    Wrench,
    X,
} from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '../../components/ui/button';
import { cn } from '../../lib/utils';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const getToken = () => localStorage.getItem('empresa_token');

/**
 * Contexto opcional do documento sendo editado. Quando fornecido (ex.: pela
 * ModeloFormPage), o painel pode adicionar cláusulas e melhorar o conteúdo
 * atual, aplicando o resultado diretamente no editor via `onApplyHtml`.
 * Quando ausente (uso a partir de qualquer outra página), o painel só oferece
 * "Gerar Modelo" e nunca perde o conteúdo gerado — ele fica numa prévia com um
 * botão para criar um novo modelo a partir dele.
 */
export interface AiDocumentContext {
    conteudoHtml: string;
    campos: { variavel: string }[];
    formCategoria?: string;
    onApplyHtml: (html: string) => void;
    /**
     * Busca o conteúdo HTML ATUAL e atualizado do documento — diferente de
     * `conteudoHtml` (que fica desatualizado assim que o modelo vira .docx e
     * passa a ser editado direto no OnlyOffice). Cláusula/melhorar/resumir
     * usam isso pra nunca trabalhar em cima de um texto obsoleto.
     */
    obterConteudoAtual: () => Promise<string>;
}

interface AiChatMessage {
    role: 'user' | 'ai';
    text: string;
    type?: 'gerar' | 'clausula' | 'melhorar';
    /** Preenchido apenas quando um modelo é gerado sem contexto de documento — habilita o botão "Usar este modelo". */
    generatedHtml?: string;
    /** Preenchido para cláusula/melhoria COM contexto — aguarda confirmação em vez de aplicar direto. */
    pendingHtml?: string;
    /** Preenchido quando a ferramenta (gerar/cláusula/melhorar) leva 402: mesmo CTA do modo Conversar, ver CreditosEsgotadosBanner. */
    creditosEsgotados?: CreditosEsgotadosInfo;
}

interface AiAssistantPanelProps {
    context?: AiDocumentContext;
}

/** Uma conversa do modo "Conversar" — histórico é sempre do usuário logado, nunca da empresa toda. */
interface Conversa {
    id: number;
    titulo: string | null;
    created_at: string;
    updated_at: string;
}

interface MensagemConversa {
    id: number;
    conversa_id: number;
    papel: 'usuario' | 'assistente';
    conteudo: string;
    created_at: string;
    /**
     * Nomes das ferramentas de consulta (backend: App\Services\Ia\Ferramentas)
     * que a IA usou para montar esta resposta — null/ausente quando ela
     * respondeu sem consultar nada. Usado só para o rodapé discreto
     * "consultei: ..." abaixo da mensagem (ver `rotuloDaFonte`).
     */
    fontes?: string[] | null;
    /**
     * Documentos que buscar_em_documentos/ler_documento (busca dentro do
     * conteúdo dos documentos, ver IaChatController::enviarMensagem)
     * referenciaram para montar esta resposta — null/ausente quando a
     * resposta não veio de documento nenhum. Renderizados como links que
     * abrem o documento (`/arquivos?documento=<id>`, já suportado por
     * ArquivosPage).
     */
    fontes_documentos?: { id: number; titulo: string }[] | null;
}

/** Nome técnico da ferramenta -> palavra que o usuário reconhece no rodapé da mensagem. */
const rotuloDaFonte = (fonte: string): string => {
    switch (fonte) {
        case 'consultar_documentos':
            return 'documentos';
        case 'consultar_prazos':
            return 'prazos';
        case 'consultar_dados_societarios':
            return 'dados societários';
        case 'buscar_em_documentos':
            return 'busca em documentos';
        case 'ler_documento':
            return 'leitura de documento';
        default:
            return fonte;
    }
};

/** Corpo do 402 devolvido pelo IaExecutor quando os créditos acabam. */
interface CreditosEsgotadosInfo {
    message: string;
    codigo: string;
    saldo: number;
    custo_da_acao: number;
    renova_em: string | null;
}

const mensagemInicial = (hasContext: boolean): AiChatMessage => hasContext
    ? {
        role: 'ai',
        text: 'Olá! Sou seu assistente jurídico. Posso ajudar a:\n\n• **Gerar um modelo completo** de contrato ou documento\n• **Adicionar cláusulas** ao documento atual\n• **Melhorar o documento** existente\n\nO que deseja fazer?',
    }
    : {
        role: 'ai',
        text: 'Olá! Sou seu assistente jurídico. Descreva o contrato ou documento que você precisa e eu gero um modelo completo — depois é só revisar e usar.',
    };

/** Primeiro nome do usuário logado, pra personalizar a saudação — lido direto do
 * localStorage (mesma chave que EmpresaAuthContext usa) pra não exigir threading
 * de prop nos dois pontos de montagem (EmpresaLayout e ModeloFormPage). */
const getFirstName = (): string | null => {
    try {
        const raw = localStorage.getItem('empresa_user');
        if (!raw) return null;
        const nome = JSON.parse(raw)?.name as string | undefined;
        return nome ? nome.trim().split(/\s+/)[0] : null;
    } catch {
        return null;
    }
};

interface Suggestion {
    label: string;
    prompt: string;
    icon: typeof Wand2;
    iconClassName: string;
    contextOnly?: boolean;
}

const SUGGESTIONS: Suggestion[] = [
    { label: 'Gerar modelo', prompt: 'Gere um contrato de prestação de serviços completo', icon: Wand2, iconClassName: 'text-primary' },
    { label: 'Cláusula', prompt: 'Adicione uma cláusula de confidencialidade', icon: MessageSquarePlus, iconClassName: 'text-info', contextOnly: true },
    { label: 'Melhorar texto', prompt: 'Melhore a linguagem jurídica do documento', icon: Sparkles, iconClassName: 'text-warning', contextOnly: true },
    { label: 'Resumir', prompt: 'Resuma este documento nos pontos principais', icon: FileText, iconClassName: 'text-success', contextOnly: true },
    { label: 'Traduzir', prompt: 'Traduza este documento para o inglês', icon: Languages, iconClassName: 'text-destructive', contextOnly: true },
];

const AiAssistantPanel: React.FC<AiAssistantPanelProps> = ({ context }) => {
    const navigate = useNavigate();
    const hasContext = !!context;
    const firstName = getFirstName();
    const suggestions = SUGGESTIONS.filter(s => hasContext || !s.contextOnly);

    const [open, setOpen] = useState(false);
    const [messages, setMessages] = useState<AiChatMessage[]>(() => [mensagemInicial(hasContext)]);
    const [input, setInput] = useState('');
    const [loading, setLoading] = useState(false);
    const chatEndRef = useRef<HTMLDivElement>(null);

    // Modo "Conversar": chat com histórico persistido, separado das ferramentas
    // acima (gerar/cláusula/melhorar), que não guardam histórico nenhum.
    // Fora de um editor, o painel e so o chat: as "Ferramentas" (gerador
    // antigo) so fazem sentido dentro do editor de modelo, onde aplicam o
    // HTML direto no texto (Ajustes 09/26, slide 8).
    const [modo, setModo] = useState<'ferramentas' | 'conversar'>(hasContext ? 'ferramentas' : 'conversar');
    const [conversas, setConversas] = useState<Conversa[] | null>(null);
    const [conversasCarregando, setConversasCarregando] = useState(false);
    const [conversaAtual, setConversaAtual] = useState<Conversa | null>(null);
    const [mensagensConversa, setMensagensConversa] = useState<MensagemConversa[]>([]);
    const [mensagensCarregando, setMensagensCarregando] = useState(false);
    const [conversaInput, setConversaInput] = useState('');
    const [enviandoMensagem, setEnviandoMensagem] = useState(false);
    const [saldoIa, setSaldoIa] = useState<number | null>(null);
    const [erroCreditos, setErroCreditos] = useState<CreditosEsgotadosInfo | null>(null);
    const conversaEndRef = useRef<HTMLDivElement>(null);

    // Aberto pelo item "Assistente IA" do HelpFloatingButton, em qualquer página.
    useEffect(() => {
        const onOpenAi = () => setOpen(true);
        window.addEventListener('open-ai-chat', onOpenAi);
        return () => window.removeEventListener('open-ai-chat', onOpenAi);
    }, []);

    useEffect(() => {
        chatEndRef.current?.scrollIntoView({ behavior: 'smooth' });
    }, [messages, loading]);

    useEffect(() => {
        conversaEndRef.current?.scrollIntoView({ behavior: 'smooth' });
    }, [mensagensConversa, enviandoMensagem]);

    const carregarConversas = async () => {
        setConversasCarregando(true);
        try {
            const response = await fetch(`${API_URL}/empresa/ia/conversas`, {
                headers: { Authorization: `Bearer ${getToken()}` },
            });
            const data = await response.json();
            setConversas(response.ok ? (data.conversas ?? []) : []);
        } catch (error) {
            console.error('Erro ao carregar conversas:', error);
            setConversas([]);
        } finally {
            setConversasCarregando(false);
        }
    };

    // Ao entrar no modo "Conversar" pela 1a vez, busca a lista do usuário logado.
    useEffect(() => {
        if (modo === 'conversar' && conversas === null) {
            carregarConversas();
        }
    }, [modo, conversas]);

    const abrirConversa = async (conversa: Conversa) => {
        setConversaAtual(conversa);
        setErroCreditos(null);
        setMensagensCarregando(true);
        try {
            const response = await fetch(`${API_URL}/empresa/ia/conversas/${conversa.id}/mensagens`, {
                headers: { Authorization: `Bearer ${getToken()}` },
            });
            const data = await response.json();
            setMensagensConversa(response.ok ? (data.mensagens ?? []) : []);
        } catch (error) {
            console.error('Erro ao carregar mensagens:', error);
            setMensagensConversa([]);
        } finally {
            setMensagensCarregando(false);
        }
    };

    const novaConversa = async () => {
        setErroCreditos(null);
        try {
            const response = await fetch(`${API_URL}/empresa/ia/conversas`, {
                method: 'POST',
                headers: {
                    Authorization: `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            const data = await response.json();
            if (!response.ok || !data.conversa) {
                toast.error('Não foi possível iniciar uma nova conversa.');
                return;
            }
            setConversas(prev => [data.conversa, ...(prev ?? [])]);
            setConversaAtual(data.conversa);
            setMensagensConversa([]);
        } catch (error) {
            console.error('Erro ao criar conversa:', error);
            toast.error('Não foi possível iniciar uma nova conversa.');
        }
    };

    const voltarParaLista = () => {
        setConversaAtual(null);
        setMensagensConversa([]);
        setErroCreditos(null);
        carregarConversas();
    };

    const enviarMensagemConversa = async () => {
        const texto = conversaInput.trim();
        if (!texto || enviandoMensagem || !conversaAtual) return;

        setConversaInput('');
        setEnviandoMensagem(true);
        setErroCreditos(null);

        try {
            const response = await fetch(`${API_URL}/empresa/ia/conversas/${conversaAtual.id}/mensagens`, {
                method: 'POST',
                headers: {
                    Authorization: `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ conteudo: texto }),
            });
            const data = await response.json();

            if (response.status === 402) {
                // Sem saldo: o backend não grava nada, nem a mensagem do usuário —
                // devolve o texto pro campo pra o usuário não perder o que escreveu.
                setErroCreditos({
                    message: data.message,
                    codigo: data.codigo,
                    saldo: data.saldo,
                    custo_da_acao: data.custo_da_acao,
                    renova_em: data.renova_em ?? null,
                });
                setConversaInput(texto);
                return;
            }

            if (!response.ok || !data.mensagem_usuario || !data.mensagem_assistente) {
                toast.error(data.message || 'Erro ao enviar mensagem.');
                setConversaInput(texto);
                return;
            }

            setMensagensConversa(prev => [...prev, data.mensagem_usuario, data.mensagem_assistente]);
            setSaldoIa(data.saldo);
            setConversas(prev => (prev ?? []).map(c => (
                c.id === conversaAtual.id && !c.titulo
                    ? { ...c, titulo: texto.slice(0, 60) }
                    : c
            )));
        } catch (error) {
            console.error('Erro ao enviar mensagem:', error);
            toast.error('Erro ao comunicar com o assistente. Tente novamente.');
            setConversaInput(texto);
        } finally {
            setEnviandoMensagem(false);
        }
    };

    const detectIntent = (msg: string): 'gerar' | 'clausula' | 'melhorar' => {
        const lower = msg.toLowerCase();
        const melhorarWords = ['melhore', 'melhorar', 'corrija', 'corrigir', 'ajuste', 'ajustar', 'reescreva', 'reescrever', 'altere', 'alterar', 'modifique', 'modificar', 'traduza', 'traduzir', 'numere', 'numerar', 'formalize', 'formalizar', 'resuma', 'resumir', 'resumo'];
        const clausulaWords = ['cláusula', 'clausula', 'adicione uma', 'adicionar uma', 'insira uma', 'inserir uma', 'inclua uma', 'incluir uma', 'acrescente', 'acrescentar'];
        const conteudoAtual = context?.conteudoHtml.trim();
        if (conteudoAtual && melhorarWords.some(w => lower.includes(w))) return 'melhorar';
        if (conteudoAtual && clausulaWords.some(w => lower.includes(w))) return 'clausula';
        return 'gerar';
    };

    const sendMessage = async () => {
        const msg = input.trim();
        if (!msg || loading) return;

        setMessages(prev => [...prev, { role: 'user', text: msg }]);
        setInput('');
        setLoading(true);

        const intent = detectIntent(msg);

        try {
            let endpoint = '';
            let body: Record<string, unknown> = {};
            const variaveisExistentes = context?.campos.map(c => c.variavel) ?? [];

            // Busca o conteudo ATUAL (nao o estado, que fica obsoleto assim que
            // o modelo vira .docx e passa a ser editado direto no OnlyOffice) —
            // sem isso, adicionar clausula/melhorar/resumir apagava o resto do
            // documento por trabalhar em cima de um texto vazio/desatualizado.
            const conteudoAtual = (intent === 'clausula' || intent === 'melhorar')
                ? await (context?.obterConteudoAtual() ?? Promise.resolve(''))
                : '';

            if (intent === 'gerar') {
                endpoint = `${API_URL}/empresa/ai/gerar-modelo`;
                body = { descricao: msg, categoria: context?.formCategoria || undefined, variaveis: variaveisExistentes.length ? variaveisExistentes : undefined };
            } else if (intent === 'clausula') {
                endpoint = `${API_URL}/empresa/ai/sugerir-clausula`;
                body = { descricao: msg, contexto: conteudoAtual || undefined, variaveis: variaveisExistentes.length ? variaveisExistentes : undefined };
            } else {
                endpoint = `${API_URL}/empresa/ai/melhorar`;
                body = { html: conteudoAtual, instrucao: msg, variaveis: variaveisExistentes.length ? variaveisExistentes : undefined };
            }

            const response = await fetch(endpoint, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify(body),
            });

            const data = await response.json();

            if (response.status === 402) {
                // Mesmo contrato do modo Conversar (saldo/custo_da_acao/renova_em) —
                // mesmo banner com CTA para /ia/consumo, ver CreditosEsgotadosBanner.
                setMessages(prev => [...prev, {
                    role: 'ai',
                    text: '',
                    creditosEsgotados: {
                        message: data.message,
                        codigo: data.codigo,
                        saldo: data.saldo,
                        custo_da_acao: data.custo_da_acao,
                        renova_em: data.renova_em ?? null,
                    },
                }]);
                return;
            }

            if (data.success && data.html) {
                if (intent === 'gerar') {
                    if (context) {
                        context.onApplyHtml(data.html);
                        setMessages(prev => [...prev, { role: 'ai', text: 'Modelo gerado com sucesso! O conteúdo foi inserido no editor. Revise e ajuste conforme necessário.\n\nDeseja que eu adicione alguma cláusula ou faça melhorias?', type: 'gerar' }]);
                    } else {
                        setMessages(prev => [...prev, { role: 'ai', text: 'Modelo gerado com sucesso! Veja a prévia abaixo — quando estiver pronto, clique em "Usar este modelo" para criar um novo modelo com este conteúdo.', type: 'gerar', generatedHtml: data.html }]);
                    }
                    toast.success('Modelo gerado!');
                } else if (intent === 'clausula' && context) {
                    const newHtml = conteudoAtual + data.html;
                    setMessages(prev => [...prev, { role: 'ai', text: 'Cláusula pronta! Confira a prévia abaixo antes de incluir no documento.', type: 'clausula', pendingHtml: newHtml }]);
                } else if (context) {
                    setMessages(prev => [...prev, { role: 'ai', text: 'Pronto! Confira a prévia abaixo antes de aplicar no documento.', type: 'melhorar', pendingHtml: data.html }]);
                }
            } else {
                setMessages(prev => [...prev, { role: 'ai', text: `Desculpe, ocorreu um erro: ${data.message || data.error || 'Erro desconhecido'}. Tente novamente.` }]);
            }
        } catch (error) {
            console.error('Erro AI:', error);
            setMessages(prev => [...prev, { role: 'ai', text: 'Erro ao comunicar com o serviço de IA. Verifique sua conexão e tente novamente.' }]);
        } finally {
            setLoading(false);
        }
    };

    const usarModeloGerado = (html: string) => {
        setOpen(false);
        navigate('/modelos/novo', { state: { geradoPorIa: { html } } });
    };

    const incluirAlteracao = (html: string, tipo: 'clausula' | 'melhorar') => {
        context?.onApplyHtml(html);
        toast.success(tipo === 'clausula' ? 'Cláusula incluída!' : 'Alteração aplicada!');
    };

    // Tela de boas-vindas (estilo "empty state") só enquanto a conversa não começou —
    // assim que o usuário manda a primeira mensagem, vira a lista de bolhas normal.
    const isEmptyState = messages.length <= 1 && !loading;

    return (
        <div
            className={cn(
                'ds fixed top-4 right-4 bottom-4 z-50 flex w-[400px] max-w-[calc(100vw-2rem)] flex-col overflow-hidden rounded-xl border border-border bg-card shadow-lg transition-transform duration-300 ease-in-out',
                open ? 'translate-x-0' : 'translate-x-[calc(100%+2rem)]'
            )}
        >
            {/* Header */}
            <div className="flex shrink-0 items-center justify-between px-3 py-2.5">
                <div className="flex items-center gap-2">
                    <div className="flex size-7 items-center justify-center rounded-lg bg-gradient-to-br from-primary to-primary/70 shadow-sm">
                        <Sparkles size={14} className="text-primary-foreground" />
                    </div>
                    <div>
                        <h2 className="text-xs font-semibold text-foreground">Assistente IA</h2>
                        {modo === 'ferramentas' && hasContext && (
                            <p className="text-[10px] text-muted-foreground">Vinculado a este documento</p>
                        )}
                        {modo === 'conversar' && saldoIa !== null && (
                            <p className="text-[10px] text-muted-foreground">{saldoIa} {saldoIa === 1 ? 'crédito' : 'créditos'} restantes</p>
                        )}
                    </div>
                </div>
                <Button variant="ghost" size="icon" className="size-7" onClick={() => setOpen(false)}>
                    <X size={15} className="text-muted-foreground" />
                </Button>
            </div>

            {/* Alterna entre "Ferramentas" (gerar/cláusula/melhorar, sem histórico)
                e "Conversar" (chat com histórico, visível só pra quem conversou). */}
            {hasContext && <div className="flex shrink-0 gap-1 border-b border-border px-3 pb-2.5">
                <button
                    type="button"
                    onClick={() => setModo('ferramentas')}
                    className={cn(
                        'inline-flex h-6 items-center gap-1.5 rounded-md px-2 text-[11px] font-medium transition-colors',
                        modo === 'ferramentas' ? 'bg-primary/10 text-primary' : 'text-muted-foreground hover:bg-accent hover:text-accent-foreground'
                    )}
                >
                    <Wrench size={12} />
                    Ferramentas
                </button>
                <button
                    type="button"
                    onClick={() => setModo('conversar')}
                    className={cn(
                        'inline-flex h-6 items-center gap-1.5 rounded-md px-2 text-[11px] font-medium transition-colors',
                        modo === 'conversar' ? 'bg-primary/10 text-primary' : 'text-muted-foreground hover:bg-accent hover:text-accent-foreground'
                    )}
                >
                    <MessageCircle size={12} />
                    Conversar
                </button>
            </div>}

            {modo === 'conversar' ? (
                <ConversarModo
                    conversas={conversas}
                    conversasCarregando={conversasCarregando}
                    conversaAtual={conversaAtual}
                    mensagens={mensagensConversa}
                    mensagensCarregando={mensagensCarregando}
                    input={conversaInput}
                    setInput={setConversaInput}
                    enviando={enviandoMensagem}
                    erroCreditos={erroCreditos}
                    onAbrirConversa={abrirConversa}
                    onNovaConversa={novaConversa}
                    onVoltar={voltarParaLista}
                    onEnviar={enviarMensagemConversa}
                    onIrParaPacotes={() => { setOpen(false); navigate('/ia/consumo'); }}
                    onAbrirDocumento={(documentoId) => { setOpen(false); navigate(`/arquivos?documento=${documentoId}`); }}
                    endRef={conversaEndRef}
                />
            ) : isEmptyState ? (
                /* Estado inicial: saudação + sugestões, no lugar de uma lista de bolhas vazia */
                <div className="flex flex-1 flex-col items-center justify-center gap-6 overflow-y-auto px-6 py-6 text-center">
                    <div className="flex size-12 items-center justify-center rounded-2xl bg-gradient-to-br from-primary to-primary/60 shadow-md">
                        <Bot size={22} className="text-primary-foreground" />
                    </div>
                    <div className="space-y-1.5">
                        <h3 className="text-base font-medium text-foreground">
                            {firstName ? `Olá, ${firstName}!` : 'Olá!'}
                        </h3>
                        <p className="text-sm text-muted-foreground">
                            {hasContext
                                ? 'Posso gerar um modelo completo, adicionar cláusulas ou melhorar este documento.'
                                : 'Descreva o contrato ou documento que você precisa e eu gero um modelo completo.'}
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center justify-center gap-1.5">
                        {suggestions.map((s) => (
                            <button
                                key={s.label}
                                type="button"
                                onClick={() => setInput(s.prompt)}
                                className="inline-flex h-7 items-center gap-1.5 rounded-md border border-border bg-secondary px-2.5 text-xs font-medium text-secondary-foreground transition-colors hover:bg-accent hover:text-accent-foreground"
                            >
                                <s.icon size={13} className={s.iconClassName} />
                                {s.label}
                            </button>
                        ))}
                    </div>
                </div>
            ) : (
            <div className="flex-1 space-y-3 overflow-y-auto px-4 py-3">
                {messages.map((msg, i) => (
                    <div key={i} className={`flex ${msg.role === 'user' ? 'justify-end' : 'justify-start'}`}>
                        {msg.creditosEsgotados ? (
                            /* 402 fora do modo Conversar: mesmo banner/CTA para /ia/consumo,
                               ver CreditosEsgotadosBanner — spec, seção (e). */
                            <div className="w-full max-w-[92%]">
                                <div className="mb-1 flex items-center gap-1.5 px-1">
                                    <Bot size={12} className="text-primary" />
                                    <span className="text-[10px] font-bold text-primary">IA</span>
                                </div>
                                <CreditosEsgotadosBanner
                                    info={msg.creditosEsgotados}
                                    onIrParaPacotes={() => { setOpen(false); navigate('/ia/consumo'); }}
                                />
                            </div>
                        ) : (
                        <div
                            className={cn(
                                'max-w-[85%] rounded-2xl px-3.5 py-2.5 text-sm leading-relaxed',
                                msg.role === 'user'
                                    ? 'rounded-br-md bg-primary text-primary-foreground'
                                    : 'rounded-bl-md bg-muted text-foreground'
                            )}
                        >
                            {msg.role === 'ai' && (
                                <div className="mb-1 flex items-center gap-1.5">
                                    <Bot size={12} className="text-primary" />
                                    <span className="text-[10px] font-bold text-primary">IA</span>
                                    {msg.type && (
                                        <span
                                            className={cn(
                                                'rounded-full px-1.5 py-0.5 text-[9px] font-medium',
                                                msg.type === 'gerar' ? 'bg-primary/10 text-primary' :
                                                    msg.type === 'clausula' ? 'bg-info/10 text-info' :
                                                        'bg-warning/10 text-warning'
                                            )}
                                        >
                                            {msg.type === 'gerar' ? 'modelo' : msg.type === 'clausula' ? 'cláusula' : 'melhoria'}
                                        </span>
                                    )}
                                </div>
                            )}
                            <div
                                className="whitespace-pre-wrap text-[13px]"
                                dangerouslySetInnerHTML={{
                                    __html: msg.text
                                        .replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>')
                                        .replace(/\n/g, '<br/>'),
                                }}
                            />
                            {msg.generatedHtml && (
                                <div className="mt-3 space-y-2 rounded-xl border border-border bg-card p-2.5">
                                    <p className="text-[10px] font-bold text-muted-foreground uppercase">Prévia do modelo gerado</p>
                                    <div
                                        className="max-h-32 overflow-y-auto rounded-lg bg-muted/50 p-2 text-[11px] text-foreground"
                                        dangerouslySetInnerHTML={{ __html: msg.generatedHtml }}
                                    />
                                    <Button
                                        type="button"
                                        size="sm"
                                        className="w-full"
                                        onClick={() => usarModeloGerado(msg.generatedHtml!)}
                                    >
                                        <Sparkles size={14} />
                                        Usar este modelo
                                    </Button>
                                </div>
                            )}
                            {msg.pendingHtml && (
                                <div className="mt-3 space-y-2 rounded-xl border border-border bg-card p-2.5">
                                    <p className="text-[10px] font-bold text-muted-foreground uppercase">
                                        {msg.type === 'clausula' ? 'Prévia da cláusula' : 'Prévia da alteração'}
                                    </p>
                                    <div
                                        className="max-h-32 overflow-y-auto rounded-lg bg-muted/50 p-2 text-[11px] text-foreground"
                                        dangerouslySetInnerHTML={{ __html: msg.pendingHtml }}
                                    />
                                    <Button
                                        type="button"
                                        size="sm"
                                        className="w-full"
                                        onClick={() => incluirAlteracao(msg.pendingHtml!, msg.type === 'clausula' ? 'clausula' : 'melhorar')}
                                    >
                                        <Sparkles size={14} />
                                        {msg.type === 'clausula' ? 'Incluir cláusula' : 'Aplicar alteração'}
                                    </Button>
                                </div>
                            )}
                        </div>
                        )}
                    </div>
                ))}

                {loading && (
                    <div className="flex justify-start">
                        <div className="rounded-2xl rounded-bl-md bg-muted px-4 py-3">
                            <div className="flex items-center gap-2">
                                <Loader2 size={14} className="animate-spin text-primary" />
                                <span className="text-xs text-muted-foreground">Pensando...</span>
                            </div>
                        </div>
                    </div>
                )}

                <div ref={chatEndRef} />
            </div>
            )}

            {/* Sugestões rápidas acima do input, uma vez que a conversa já começou —
                na tela de boas-vindas elas já aparecem centralizadas, então evitamos duplicar.
                Só no modo Ferramentas: Conversar tem seu próprio rodapé de input. */}
            {modo === 'ferramentas' && !isEmptyState && (
                <div className="flex shrink-0 gap-1.5 overflow-x-auto border-t border-border px-3 pt-2.5">
                    {suggestions.map((s) => (
                        <button
                            key={s.label}
                            type="button"
                            onClick={() => setInput(s.prompt)}
                            className="inline-flex h-6 shrink-0 items-center gap-1 rounded-md border border-border bg-secondary px-2 text-[10px] font-medium text-secondary-foreground transition-colors hover:bg-accent hover:text-accent-foreground"
                        >
                            <s.icon size={11} className={s.iconClassName} />
                            {s.label}
                        </button>
                    ))}
                </div>
            )}

            {/* Input (modo Ferramentas) */}
            {modo === 'ferramentas' && (
            <div className={cn('shrink-0 p-3', isEmptyState && 'border-t border-border')}>
                <div className="relative rounded-xl ring-1 ring-border focus-within:ring-2 focus-within:ring-primary/30">
                    <textarea
                        value={input}
                        onChange={e => setInput(e.target.value)}
                        onKeyDown={e => {
                            if (e.key === 'Enter' && !e.shiftKey) {
                                e.preventDefault();
                                sendMessage();
                            }
                        }}
                        placeholder="Descreva o que deseja..."
                        rows={2}
                        className="max-h-32 min-h-[64px] w-full resize-none rounded-xl bg-transparent py-2.5 pl-3 pr-11 text-sm text-foreground outline-none placeholder:text-muted-foreground"
                    />
                    <button
                        type="button"
                        onClick={sendMessage}
                        disabled={loading || !input.trim()}
                        className="absolute bottom-2 right-2 flex size-7 items-center justify-center rounded-lg bg-primary text-primary-foreground transition-all hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-40"
                    >
                        {loading ? <Loader2 size={14} className="animate-spin" /> : <ArrowUp size={14} />}
                    </button>
                </div>
                <p className="mt-1.5 text-center text-[10px] text-muted-foreground">
                    Enter para enviar · Shift+Enter para nova linha
                </p>
            </div>
            )}
        </div>
    );
};

/** Props do modo "Conversar" — separado do componente principal só por tamanho de arquivo. */
interface ConversarModoProps {
    conversas: Conversa[] | null;
    conversasCarregando: boolean;
    conversaAtual: Conversa | null;
    mensagens: MensagemConversa[];
    mensagensCarregando: boolean;
    input: string;
    setInput: (v: string) => void;
    enviando: boolean;
    erroCreditos: CreditosEsgotadosInfo | null;
    onAbrirConversa: (c: Conversa) => void;
    onNovaConversa: () => void;
    onVoltar: () => void;
    onEnviar: () => void;
    onIrParaPacotes: () => void;
    /** Abre o documento citado na resposta (ver `MensagemConversa.fontes_documentos`). */
    onAbrirDocumento: (documentoId: number) => void;
    endRef: React.RefObject<HTMLDivElement>;
}

const formatarDataConversa = (iso: string): string => {
    try {
        return new Date(iso).toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit', year: '2-digit' });
    } catch {
        return '';
    }
};

const formatarRenovacao = (iso: string | null): string => {
    if (!iso) return '';
    try {
        return new Date(iso).toLocaleDateString('pt-BR', { day: '2-digit', month: 'long' });
    } catch {
        return iso;
    }
};

/**
 * Banner do 402 (créditos esgotados): mesmo texto, saldo/custo/renovação e
 * link para `/ia/consumo`, em qualquer lugar do painel que trate o erro —
 * hoje o modo Conversar e as ferramentas (gerar modelo, cláusula, melhorar).
 * Único ponto de manutenção do CTA "comprar pacote ou subir de plano" (spec,
 * seção e); sem isso cada superfície reinventava o próprio texto de erro.
 */
const CreditosEsgotadosBanner: React.FC<{
    info: CreditosEsgotadosInfo;
    onIrParaPacotes: () => void;
    className?: string;
}> = ({ info, onIrParaPacotes, className }) => (
    <div className={cn('rounded-xl border border-destructive/30 bg-destructive/5 p-3', className)}>
        <div className="flex items-start gap-2">
            <AlertTriangle size={15} className="mt-0.5 shrink-0 text-destructive" />
            <div className="space-y-1">
                <p className="text-xs font-medium text-foreground">{info.message}</p>
                <p className="text-[11px] text-muted-foreground">
                    Saldo: {info.saldo} {info.saldo === 1 ? 'crédito' : 'créditos'} · Custo desta ação: {info.custo_da_acao}
                    {info.renova_em && <> · Renova em {formatarRenovacao(info.renova_em)}</>}
                </p>
                <button
                    type="button"
                    onClick={onIrParaPacotes}
                    className="text-[11px] font-medium text-primary underline underline-offset-2 hover:text-primary/80"
                >
                    Ver planos e pacotes de créditos
                </button>
            </div>
        </div>
    </div>
);

/**
 * Modo "Conversar": lista de conversas do usuário logado (nunca da empresa
 * inteira — o histórico é por `user_id`) + thread de mensagens com envio.
 * Sem saldo, o backend devolve 402 com `saldo`/`custo_da_acao`/`renova_em` e
 * NADA é gravado — nem a mensagem do usuário — por isso o banner de erro
 * mostra esses três dados e um link para os pacotes de créditos, e o campo
 * de texto recupera o que foi digitado.
 */
const ConversarModo: React.FC<ConversarModoProps> = ({
    conversas, conversasCarregando, conversaAtual, mensagens, mensagensCarregando,
    input, setInput, enviando, erroCreditos, onAbrirConversa, onNovaConversa,
    onVoltar, onEnviar, onIrParaPacotes, onAbrirDocumento, endRef,
}) => {
    if (!conversaAtual) {
        return (
            <>
                <div className="flex-1 overflow-y-auto px-3 py-3">
                    <Button
                        type="button"
                        size="sm"
                        className="mb-3 w-full"
                        onClick={onNovaConversa}
                    >
                        <Plus size={14} />
                        Nova conversa
                    </Button>

                    {conversasCarregando ? (
                        <div className="flex items-center justify-center gap-2 py-8 text-xs text-muted-foreground">
                            <Loader2 size={14} className="animate-spin" />
                            Carregando conversas...
                        </div>
                    ) : !conversas || conversas.length === 0 ? (
                        <div className="flex flex-col items-center gap-2 py-10 text-center">
                            <MessageCircle size={22} className="text-muted-foreground" />
                            <p className="text-xs text-muted-foreground">
                                Você ainda não tem nenhuma conversa.<br />Comece uma nova acima.
                            </p>
                        </div>
                    ) : (
                        <div className="space-y-1.5">
                            {conversas.map((c) => (
                                <button
                                    key={c.id}
                                    type="button"
                                    onClick={() => onAbrirConversa(c)}
                                    className="flex w-full flex-col items-start gap-0.5 rounded-lg border border-border bg-secondary/40 px-3 py-2 text-left transition-colors hover:bg-accent"
                                >
                                    <span className="line-clamp-1 text-xs font-medium text-foreground">
                                        {c.titulo || 'Nova conversa'}
                                    </span>
                                    <span className="text-[10px] text-muted-foreground">
                                        {formatarDataConversa(c.updated_at)}
                                    </span>
                                </button>
                            ))}
                        </div>
                    )}
                </div>
            </>
        );
    }

    return (
        <>
            <div className="flex shrink-0 items-center gap-1.5 border-b border-border px-3 py-2">
                <button
                    type="button"
                    onClick={onVoltar}
                    className="flex size-6 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-accent hover:text-accent-foreground"
                >
                    <ArrowLeft size={14} />
                </button>
                <span className="line-clamp-1 text-xs font-medium text-foreground">
                    {conversaAtual.titulo || 'Nova conversa'}
                </span>
            </div>

            <div className="flex-1 space-y-3 overflow-y-auto px-4 py-3">
                {mensagensCarregando ? (
                    <div className="flex items-center justify-center gap-2 py-8 text-xs text-muted-foreground">
                        <Loader2 size={14} className="animate-spin" />
                        Carregando mensagens...
                    </div>
                ) : mensagens.length === 0 ? (
                    <div className="flex flex-col items-center gap-2 py-10 text-center">
                        <Bot size={22} className="text-primary" />
                        <p className="text-xs text-muted-foreground">
                            Mande uma mensagem para começar a conversar.
                        </p>
                    </div>
                ) : (
                    mensagens.map((m) => (
                        <div key={m.id} className={`flex ${m.papel === 'usuario' ? 'justify-end' : 'justify-start'}`}>
                            <div
                                className={cn(
                                    'max-w-[85%] whitespace-pre-wrap rounded-2xl px-3.5 py-2.5 text-[13px] leading-relaxed',
                                    m.papel === 'usuario'
                                        ? 'rounded-br-md bg-primary text-primary-foreground'
                                        : 'rounded-bl-md bg-muted text-foreground'
                                )}
                            >
                                {m.papel === 'assistente' && (
                                    <div className="mb-1 flex items-center gap-1.5">
                                        <Bot size={12} className="text-primary" />
                                        <span className="text-[10px] font-bold text-primary">IA</span>
                                    </div>
                                )}
                                {m.conteudo}
                                {/* Rodapé discreto: só aparece quando a IA de fato consultou
                                    dado real da plataforma para montar esta resposta (ver
                                    IaChatController::enviarMensagem / fontesConsultadas). */}
                                {m.papel === 'assistente' && m.fontes && m.fontes.length > 0 && (
                                    <div className="mt-1.5 flex items-center gap-1 text-[10px] text-muted-foreground/80">
                                        <Database size={10} />
                                        <span>Consultei: {m.fontes.map(rotuloDaFonte).join(', ')}</span>
                                    </div>
                                )}
                                {/* Documentos citados na resposta (busca/leitura de conteúdo, ver
                                    fontes_documentos) — link direto pro documento, além do rodapé
                                    discreto acima. */}
                                {m.papel === 'assistente' && m.fontes_documentos && m.fontes_documentos.length > 0 && (
                                    <div className="mt-1.5 flex flex-wrap items-center gap-1.5">
                                        {m.fontes_documentos.map((doc) => (
                                            <button
                                                key={doc.id}
                                                type="button"
                                                onClick={() => onAbrirDocumento(doc.id)}
                                                className="inline-flex items-center gap-1 rounded-md border border-border/60 bg-background/60 px-1.5 py-0.5 text-[10px] font-medium text-primary transition-colors hover:bg-accent hover:underline"
                                            >
                                                <FileText size={10} />
                                                <span className="max-w-[180px] truncate">{doc.titulo || `Documento #${doc.id}`}</span>
                                            </button>
                                        ))}
                                    </div>
                                )}
                            </div>
                        </div>
                    ))
                )}

                {enviando && (
                    <div className="flex justify-start">
                        <div className="rounded-2xl rounded-bl-md bg-muted px-4 py-3">
                            <div className="flex items-center gap-2">
                                <Loader2 size={14} className="animate-spin text-primary" />
                                <span className="text-xs text-muted-foreground">Pensando...</span>
                            </div>
                        </div>
                    </div>
                )}

                <div ref={endRef} />
            </div>

            {/* 402: sem créditos. O backend não grava nada — mostramos exatamente
                o que a spec pede (saldo, custo da ação, renovação) e um link para
                comprar mais créditos. */}
            {erroCreditos && (
                <CreditosEsgotadosBanner
                    info={erroCreditos}
                    onIrParaPacotes={onIrParaPacotes}
                    className="mx-3 mb-2 shrink-0"
                />
            )}

            <div className="shrink-0 border-t border-border p-3">
                <div className="relative rounded-xl ring-1 ring-border focus-within:ring-2 focus-within:ring-primary/30">
                    <textarea
                        value={input}
                        onChange={e => setInput(e.target.value)}
                        onKeyDown={e => {
                            if (e.key === 'Enter' && !e.shiftKey) {
                                e.preventDefault();
                                onEnviar();
                            }
                        }}
                        placeholder="Digite sua mensagem..."
                        rows={2}
                        className="max-h-32 min-h-[64px] w-full resize-none rounded-xl bg-transparent py-2.5 pl-3 pr-11 text-sm text-foreground outline-none placeholder:text-muted-foreground"
                    />
                    <button
                        type="button"
                        onClick={onEnviar}
                        disabled={enviando || !input.trim()}
                        className="absolute bottom-2 right-2 flex size-7 items-center justify-center rounded-lg bg-primary text-primary-foreground transition-all hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-40"
                    >
                        {enviando ? <Loader2 size={14} className="animate-spin" /> : <ArrowUp size={14} />}
                    </button>
                </div>
                <p className="mt-1.5 text-center text-[10px] text-muted-foreground">
                    Enter para enviar · Shift+Enter para nova linha
                </p>
            </div>
        </>
    );
};

export default AiAssistantPanel;
