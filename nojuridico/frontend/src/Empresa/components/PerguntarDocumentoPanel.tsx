import { useEffect, useRef, useState } from 'react';
import { AlertTriangle, Bot, HelpCircle, Loader2, Quote, Send, ShieldAlert, User as UserIcon } from 'lucide-react';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '../../components/ui/sheet';
import { Button } from '../../components/ui/button';
import { Textarea } from '../../components/ui/textarea';
import { Badge } from '../../components/ui/badge';
import { cn } from '../../lib/utils';
import { avisarErroIa } from '../lib/iaErros';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const getAuthHeaders = () => {
    const token = localStorage.getItem('empresa_token');
    const empresaAtivaStr = sessionStorage.getItem('empresa_ativa');
    const empresaAtivaObj = empresaAtivaStr ? JSON.parse(empresaAtivaStr) : null;
    return {
        Authorization: `Bearer ${token}`,
        'X-Empresa-Id': empresaAtivaObj?.id?.toString() || '',
        'Content-Type': 'application/json',
    };
};

/** Estado do texto extraído do documento (`documento_textos.status`, ver TextoDocumentoService). */
type StatusTexto = 'pendente' | 'pronto' | 'sem_texto' | 'falhou';

interface RespostaStatusTexto {
    status: StatusTexto;
    motivo: string | null;
    paginas: number | null;
    tokens_estimados: number | null;
}

interface Citacao {
    trecho: string;
    pagina: number | null;
    /** Conferida pelo backend contra o texto do documento -- ver VerificacaoCitacaoService. */
    verificada: boolean;
}

type Consta = 'sim' | 'nao' | 'parcial' | null;

interface MensagemChat {
    papel: 'usuario' | 'assistente';
    texto: string;
    citacoes?: Citacao[];
    consta?: Consta;
    /** Falha de comunicação (não confundir com `consta = 'nao'`, que é uma resposta válida). */
    erro?: boolean;
}

const SUGESTOES = [
    'Qual o prazo de vigência?',
    'Existe cláusula de multa?',
    'Quem são as partes?',
    'Resuma este documento em poucas linhas.',
];

/** Quantas trocas recentes vão no histórico mandado ao backend -- o servidor corta de novo, este limite é só para não crescer o payload indefinidamente numa sessão longa. */
const HISTORICO_MAX_TROCAS = 6;

interface PerguntarDocumentoPanelProps {
    documentoId: number;
    aberto: boolean;
    onOpenChange: (aberto: boolean) => void;
}

/**
 * Painel "Perguntar ao documento" -- Camada 1 da IA que lê e busca dentro
 * dos documentos (spec `2026-09-22-ia-busca-em-documentos.md`). Chama
 * `POST empresa/documentos/{id}/perguntar`, que manda o TEXTO INTEIRO do
 * documento para a IA (sem busca, sem trecho) e devolve cada citação já
 * conferida contra o documento de origem.
 *
 * Componente autocontido de propósito: `ArquivosPage.tsx` só monta isto e
 * cuida do botão que abre/fecha -- toda a lógica de chat, status do texto e
 * verificação de citação mora aqui.
 */
export default function PerguntarDocumentoPanel({ documentoId, aberto, onOpenChange }: PerguntarDocumentoPanelProps) {
    const [statusTexto, setStatusTexto] = useState<RespostaStatusTexto | null>(null);
    const [carregandoStatus, setCarregandoStatus] = useState(false);
    const [mensagens, setMensagens] = useState<MensagemChat[]>([]);
    const [pergunta, setPergunta] = useState('');
    const [enviando, setEnviando] = useState(false);
    const scrollRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!aberto) return;

        // Reseta a conversa a cada documento diferente que o painel abre --
        // nada de "vazar" pergunta/resposta de um contrato para outro.
        setMensagens([]);
        setPergunta('');
        setStatusTexto(null);
        setCarregandoStatus(true);

        (async () => {
            try {
                const response = await fetch(`${API_URL}/empresa/documentos/${documentoId}/texto-status`, {
                    headers: getAuthHeaders(),
                });
                const data = await response.json();
                if (response.ok) {
                    setStatusTexto(data);
                } else {
                    setStatusTexto({ status: 'falhou', motivo: data.message || null, paginas: null, tokens_estimados: null });
                }
            } catch {
                setStatusTexto({ status: 'falhou', motivo: 'Não foi possível verificar o texto deste documento.', paginas: null, tokens_estimados: null });
            } finally {
                setCarregandoStatus(false);
            }
        })();
    }, [aberto, documentoId]);

    useEffect(() => {
        scrollRef.current?.scrollTo({ top: scrollRef.current.scrollHeight, behavior: 'smooth' });
    }, [mensagens, enviando]);

    const perguntar = async (texto: string) => {
        const perguntaFinal = texto.trim();
        if (!perguntaFinal || enviando) return;

        const historico = mensagens
            .slice(-(HISTORICO_MAX_TROCAS * 2))
            .map(m => ({ papel: m.papel, texto: m.texto }));

        setMensagens(prev => [...prev, { papel: 'usuario', texto: perguntaFinal }]);
        setPergunta('');
        setEnviando(true);

        try {
            const response = await fetch(`${API_URL}/empresa/documentos/${documentoId}/perguntar`, {
                method: 'POST',
                headers: getAuthHeaders(),
                body: JSON.stringify({ pergunta: perguntaFinal, historico }),
            });
            const data = await response.json();

            if (response.status === 402) {
                avisarErroIa(data, 'Não foi possível perguntar ao documento.');
                // Devolve a pergunta pro campo -- nada foi debitado nem respondido.
                setMensagens(prev => prev.slice(0, -1));
                setPergunta(perguntaFinal);
                return;
            }

            if (response.status === 409) {
                setStatusTexto({ status: data.status_texto, motivo: data.message, paginas: null, tokens_estimados: null });
                setMensagens(prev => prev.slice(0, -1));
                return;
            }

            if (!response.ok) {
                setMensagens(prev => [...prev, {
                    papel: 'assistente',
                    texto: data.message || 'Não foi possível obter uma resposta. Tente novamente.',
                    erro: true,
                }]);
                return;
            }

            setMensagens(prev => [...prev, {
                papel: 'assistente',
                texto: data.resposta,
                citacoes: data.citacoes ?? [],
                consta: data.consta ?? null,
            }]);
        } catch {
            setMensagens(prev => [...prev, {
                papel: 'assistente',
                texto: 'Erro de comunicação com o assistente. Tente novamente.',
                erro: true,
            }]);
        } finally {
            setEnviando(false);
        }
    };

    const podePerguntar = statusTexto?.status === 'pronto' && !enviando;

    return (
        <Sheet open={aberto} onOpenChange={onOpenChange}>
            <SheetContent className="w-full sm:max-w-xl flex flex-col gap-0 p-0">
                <SheetHeader className="border-b border-border">
                    <SheetTitle className="flex items-center gap-2">
                        <Bot size={18} className="text-primary" /> Perguntar ao documento
                    </SheetTitle>
                    <SheetDescription>
                        A IA lê o documento inteiro e responde com citação literal e página. Quando algo não está no documento, ela diz isso claramente.
                    </SheetDescription>
                </SheetHeader>

                <div ref={scrollRef} className="flex-1 overflow-y-auto px-4 py-4 space-y-4">
                    {carregandoStatus && (
                        <div className="flex items-center gap-2 text-sm text-muted-foreground py-8 justify-center">
                            <Loader2 size={16} className="animate-spin" /> Verificando o texto do documento...
                        </div>
                    )}

                    {!carregandoStatus && statusTexto?.status === 'pendente' && (
                        <EstadoTexto
                            icone={<Loader2 size={16} className="animate-spin" />}
                            titulo="Texto ainda sendo processado"
                            descricao="A extração do texto deste documento roda automaticamente a poucos minutos. Volte a esta tela em breve."
                        />
                    )}

                    {!carregandoStatus && statusTexto?.status === 'sem_texto' && (
                        <EstadoTexto
                            icone={<AlertTriangle size={16} />}
                            titulo="Sem texto para ler"
                            descricao={statusTexto.motivo || 'Não foi possível extrair texto deste documento.'}
                        />
                    )}

                    {!carregandoStatus && statusTexto?.status === 'falhou' && (
                        <EstadoTexto
                            icone={<AlertTriangle size={16} />}
                            titulo="Falha ao processar o texto"
                            descricao={statusTexto.motivo || 'A extração de texto deste documento falhou.'}
                        />
                    )}

                    {!carregandoStatus && statusTexto?.status === 'pronto' && mensagens.length === 0 && (
                        <div className="space-y-3">
                            <p className="text-sm text-muted-foreground">Sugestões para começar:</p>
                            <div className="flex flex-col gap-2">
                                {SUGESTOES.map(s => (
                                    <button
                                        key={s}
                                        onClick={() => perguntar(s)}
                                        className="flex items-center gap-2 text-left text-sm px-3 py-2 rounded-lg border border-border bg-card hover:bg-muted/50 transition-colors text-foreground"
                                    >
                                        <HelpCircle size={14} className="text-muted-foreground shrink-0" /> {s}
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}

                    {mensagens.map((m, idx) => (
                        <MensagemBalao key={idx} mensagem={m} />
                    ))}

                    {enviando && (
                        <div className="flex items-center gap-2 text-sm text-muted-foreground">
                            <Loader2 size={14} className="animate-spin" /> Lendo o documento...
                        </div>
                    )}
                </div>

                <div className="border-t border-border p-3">
                    <div className="flex items-end gap-2">
                        <Textarea
                            value={pergunta}
                            onChange={e => setPergunta(e.target.value)}
                            onKeyDown={e => {
                                if (e.key === 'Enter' && !e.shiftKey) {
                                    e.preventDefault();
                                    perguntar(pergunta);
                                }
                            }}
                            placeholder={podePerguntar ? 'Pergunte algo sobre este documento...' : 'Aguarde o texto do documento estar disponível...'}
                            disabled={!podePerguntar}
                            className="min-h-10 max-h-32 resize-none"
                        />
                        <Button
                            size="icon"
                            onClick={() => perguntar(pergunta)}
                            disabled={!podePerguntar || !pergunta.trim()}
                            aria-label="Enviar pergunta"
                        >
                            {enviando ? <Loader2 size={16} className="animate-spin" /> : <Send size={16} />}
                        </Button>
                    </div>
                </div>
            </SheetContent>
        </Sheet>
    );
}

function EstadoTexto({ icone, titulo, descricao }: { icone: React.ReactNode; titulo: string; descricao: string }) {
    return (
        <div className="flex flex-col items-center text-center gap-2 py-10 px-4 text-muted-foreground">
            <div className="w-10 h-10 rounded-full bg-muted flex items-center justify-center text-foreground">{icone}</div>
            <p className="text-sm font-semibold text-foreground">{titulo}</p>
            <p className="text-xs max-w-sm">{descricao}</p>
        </div>
    );
}

const CONSTA_CONFIG: Record<Exclude<Consta, null>, { label: string; className: string }> = {
    sim: { label: 'Consta no documento', className: 'bg-success/10 text-success border-success/20' },
    nao: { label: 'Não consta no documento', className: 'bg-muted text-muted-foreground border-border' },
    parcial: { label: 'Documento é ambíguo sobre isso', className: 'bg-warning/10 text-warning border-warning/20' },
};

function MensagemBalao({ mensagem }: { mensagem: MensagemChat }) {
    const isUsuario = mensagem.papel === 'usuario';

    return (
        <div className={cn('flex gap-2', isUsuario && 'justify-end')}>
            {!isUsuario && (
                <div className="w-7 h-7 rounded-full bg-primary/10 flex items-center justify-center shrink-0">
                    <Bot size={14} className="text-primary" />
                </div>
            )}

            <div className={cn('max-w-[85%] space-y-2', isUsuario && 'flex flex-col items-end')}>
                <div
                    className={cn(
                        'rounded-xl px-3 py-2 text-sm',
                        isUsuario
                            ? 'bg-primary text-primary-foreground'
                            : mensagem.erro
                                ? 'bg-destructive/10 text-destructive border border-destructive/20'
                                : 'bg-card border border-border text-foreground'
                    )}
                >
                    {mensagem.texto}
                </div>

                {!isUsuario && mensagem.consta && (
                    <Badge variant="outline" className={cn('font-medium', CONSTA_CONFIG[mensagem.consta].className)}>
                        {CONSTA_CONFIG[mensagem.consta].label}
                    </Badge>
                )}

                {!isUsuario && mensagem.citacoes && mensagem.citacoes.length > 0 && (
                    <div className="space-y-1.5 w-full">
                        {mensagem.citacoes.map((c, i) => (
                            <div
                                key={i}
                                className={cn(
                                    'rounded-lg border-l-4 pl-3 pr-2 py-1.5 text-xs',
                                    c.verificada
                                        ? 'border-l-primary/50 bg-muted/50 text-muted-foreground'
                                        : 'border-l-destructive bg-destructive/5 text-destructive'
                                )}
                            >
                                <div className="flex items-center gap-1.5 mb-1">
                                    <Quote size={11} className="shrink-0" />
                                    <span className="font-semibold uppercase tracking-wide text-[10px]">
                                        {c.pagina ? `Página ${c.pagina}` : 'Página não informada'}
                                    </span>
                                    {!c.verificada && (
                                        <span className="flex items-center gap-1 font-semibold uppercase tracking-wide text-[10px]">
                                            <ShieldAlert size={11} /> Não verificada
                                        </span>
                                    )}
                                </div>
                                <p className="italic">&ldquo;{c.trecho}&rdquo;</p>
                                {!c.verificada && (
                                    <p className="mt-1 not-italic font-medium">
                                        Trecho não encontrado literalmente no documento -- pode ter sido reformulado ou inventado pela IA.
                                    </p>
                                )}
                            </div>
                        ))}
                    </div>
                )}
            </div>

            {isUsuario && (
                <div className="w-7 h-7 rounded-full bg-muted flex items-center justify-center shrink-0">
                    <UserIcon size={14} className="text-muted-foreground" />
                </div>
            )}
        </div>
    );
}
