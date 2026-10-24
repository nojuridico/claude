import React, { useState, useEffect, useCallback, useRef } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import {
    Loader2, X, FileText, CheckCircle2, ShieldAlert,
    RotateCcw, Lock, AlertTriangle, Download, MoreVertical, FileDown, RefreshCw,
    Paperclip, Trash2, UserCog, Eye,
} from 'lucide-react';
import { toast } from 'sonner';
import { useEmpresaAuth } from '../components/EmpresaAuthContext';
import { useHabilidade } from '../hooks/useHabilidade';
import { PageHeader } from '../../components/shell/PageHeader';
import { Card, CardContent } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { cn } from '../../lib/utils';
import { prazoBadge } from '../lib/prazoNotificacaoExtrajudicial';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface ProximaAcao {
    tipo: 'retorno' | 'cumprimento' | 'reenviar';
    texto_curto: string;
    texto_longo: string;
    botao: string;
}

interface Evento {
    id: number;
    tipo_evento: string;
    descricao: string | null;
    user: { id: number; name: string } | null;
    created_at: string;
}

interface Anexo {
    id: number;
    tipo: string;
    titulo: string | null;
    nome_original: string;
    tamanho: number | null;
    uploaded_by: { id: number; name: string } | null;
    created_at: string | null;
}

interface Detalhe {
    id: number;
    referencia: string;
    tipo: string;
    documento: { id: number; titulo: string; tipo_arquivo: string } | null;
    ar_digital_envio_id: number | null;
    parte: { id: number; tipo: string; nome_fantasia: string | null; razao_social: string | null; documento: string | null } | null;
    destinatario_nome: string;
    destinatario_email: string;
    responsavel: { id: number; name: string; email: string } | null;
    equipe: { id: number; name: string; email: string }[];
    providencia_exigida: string;
    prazo_regra: string;
    prazo_dias: number | null;
    prazo_data_fixa: string | null;
    data_limite: string | null;
    // A janela do "vencendo em breve" configurada pela empresa (a mesma do
    // sino); 5 e so o padrao.
    limiar_vencendo_em_dias: number;
    status_tecnico: string;
    status_tecnico_atualizado_em: string | null;
    status_retorno: string;
    retorno_observacao: string | null;
    retorno_registrado_em: string | null;
    status_cumprimento: string;
    cumprimento_descricao: string | null;
    cumprimento_registrado_em: string | null;
    resultado: string;
    // null (e nao false) quando a pergunta nao cabe: sem prazo ou sem retorno.
    retorno_no_prazo: boolean | null;
    encerrada_em: string | null;
    observacoes: string | null;
    envio: {
        assunto: string | null;
        corpo: string | null;
        enviado_em: string | null;
        entregue_em: string | null;
        visualizado_em: string | null;
        laudo_url: string | null;
        erro: string | null;
    } | null;
    anexos: Anexo[];
    proxima_acao: ProximaAcao | null;
    eventos: Evento[];
}

const STATUS_TECNICO_LABEL: Record<string, string> = {
    gerada: 'Gerada', enviada: 'Enviada', entregue: 'Entregue', aberta: 'Aberta', com_erro: 'Com erro', reenviada: 'Reenviada',
};
const STATUS_TECNICO_BADGE: Record<string, string> = {
    gerada: 'bg-muted text-muted-foreground', enviada: 'bg-info/10 text-info', entregue: 'bg-info/10 text-info',
    aberta: 'bg-success/10 text-success', com_erro: 'bg-destructive/10 text-destructive', reenviada: 'bg-warning/10 text-warning',
};
const STATUS_RETORNO_LABEL: Record<string, string> = { nao_recebido: 'Não recebido', recebido: 'Recebido' };
const STATUS_CUMPRIMENTO_LABEL: Record<string, string> = {
    pendente: 'Pendente', parcial: 'Parcial', integral: 'Cumprida integralmente', nao_cumprida: 'Não cumprida',
};
const STATUS_CUMPRIMENTO_BADGE: Record<string, string> = {
    pendente: 'bg-muted text-muted-foreground', parcial: 'bg-warning/10 text-warning',
    integral: 'bg-success/10 text-success', nao_cumprida: 'bg-destructive/10 text-destructive',
};
// Resultado consolidado (tabela 6.3 da spec): a leitura unica que substitui
// o cruzamento mental de "status de retorno" com "status de cumprimento".
const RESULTADO_LABEL: Record<string, string> = {
    cumprida: 'Cumprida', cumprimento_parcial: 'Cumprimento parcial',
    providencia_necessaria: 'Providência necessária', retorno_em_analise: 'Retorno em análise',
    aguardando_retorno: 'Aguardando retorno',
};
const RESULTADO_BADGE: Record<string, string> = {
    cumprida: 'bg-success/10 text-success', cumprimento_parcial: 'bg-warning/10 text-warning',
    providencia_necessaria: 'bg-destructive/10 text-destructive', retorno_em_analise: 'bg-info/10 text-info',
    aguardando_retorno: 'bg-muted text-muted-foreground',
};
const EVENTO_LABEL: Record<string, string> = {
    gerada: 'Notificação gerada a partir do documento', enviada: 'Notificação enviada', entregue: 'Entrega confirmada',
    aberta: 'Notificação aberta', erro: 'Erro no envio', reenviada: 'Reenviada',
    retorno_registrado: 'Retorno registrado', cumprimento_registrado: 'Cumprimento registrado',
    responsavel_atribuido: 'Responsável atribuído',
    encerrada: 'Notificação encerrada', comentario: 'Comentário',
    anexo_adicionado: 'Anexo adicionado', anexo_removido: 'Anexo removido',
    // Gravados pelo NotificacaoExtrajudicialSyncService (sincronização GreenSign).
    entrega_confirmada: 'Entrega confirmada', abertura_confirmada: 'Notificação aberta',
    erro_envio: 'Erro no envio', prazo_iniciado: 'Prazo iniciado',
    laudo_disponibilizado: 'Laudo de entrega disponibilizado',
};
const ANEXO_TIPO_LABEL: Record<string, string> = {
    resposta_recebida: 'Resposta recebida', cronograma: 'Cronograma', evidencia_cumprimento: 'Cumprimento',
    comprovante: 'Comprovante', foto: 'Foto', outro: 'Anexo',
};
// A ordem e a nomenclatura seguem as constantes do model
// NotificacaoExtrajudicialAnexo -- o backend recusa qualquer outro valor.
const ANEXO_TIPOS = ['resposta_recebida', 'cronograma', 'evidencia_cumprimento', 'comprovante', 'foto', 'outro'] as const;
const ANEXO_EXTENSOES_ACEITAS = '.pdf,.jpg,.jpeg,.png,.webp,.docx,.xlsx';
const ANEXO_TAMANHO_MAXIMO_MB = 20;

const formatarTamanho = (bytes: number | null): string => {
    if (!bytes) return '';
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1048576) return `${(bytes / 1024).toFixed(0)} KB`;
    return `${(bytes / 1048576).toFixed(1)} MB`;
};

const formatarData = (iso: string | null): string => iso ? new Date(iso).toLocaleString('pt-BR') : '—';
const formatarDataCurta = (data: string | null): string => data ? new Date(data + 'T00:00:00').toLocaleDateString('pt-BR') : '—';

const iniciais = (nome: string): string => nome.trim().split(/\s+/).slice(0, 2).map(p => p[0]).join('').toUpperCase();


const inputClass = 'w-full rounded-lg border border-border px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-primary';

type Aba = 'geral' | 'documentos' | 'laudo' | 'historico';

const DetalhesNotificacaoExtrajudicialPage: React.FC = () => {
    const navigate = useNavigate();
    const { id } = useParams<{ id: string }>();
    const { empresaAtiva } = useEmpresaAuth();
    const { temHabilidade, loading: loadingPermissoes } = useHabilidade(empresaAtiva?.id || null);
    const podeVisualizar = temHabilidade('notificacoes_extrajudiciais.visualizar');
    const podeEditar = temHabilidade('notificacoes_extrajudiciais.editar');
    const podeGerenciar = temHabilidade('notificacoes_extrajudiciais.gerenciar');
    const getToken = () => localStorage.getItem('empresa_token');
    const authHeaders = useCallback((): Record<string, string> => ({
        Authorization: `Bearer ${getToken()}`,
        'X-Empresa-Id': empresaAtiva?.id?.toString() || '',
        'Content-Type': 'application/json',
    }), [empresaAtiva?.id]);
    // Multipart: o browser precisa montar o `Content-Type` com o boundary --
    // fixar `application/json` aqui faria o upload chegar vazio no Laravel.
    const authHeadersUpload = useCallback((): Record<string, string> => ({
        Authorization: `Bearer ${getToken()}`,
        'X-Empresa-Id': empresaAtiva?.id?.toString() || '',
    }), [empresaAtiva?.id]);

    const [loading, setLoading] = useState(true);
    const [dados, setDados] = useState<Detalhe | null>(null);
    const [salvando, setSalvando] = useState(false);
    const [aba, setAba] = useState<Aba>('geral');

    const [showMaisAcoes, setShowMaisAcoes] = useState(false);
    const maisAcoesRef = useRef<HTMLDivElement>(null);

    const [showRetornoModal, setShowRetornoModal] = useState(false);
    const [retornoStatus, setRetornoStatus] = useState('recebido');
    const [retornoObs, setRetornoObs] = useState('');

    const [showCumprimentoModal, setShowCumprimentoModal] = useState(false);
    const [cumprimentoStatus, setCumprimentoStatus] = useState('integral');
    const [cumprimentoDesc, setCumprimentoDesc] = useState('');

    const [showEncerrarModal, setShowEncerrarModal] = useState(false);
    const [encerrarMotivo, setEncerrarMotivo] = useState('');

    const [showResponsavelModal, setShowResponsavelModal] = useState(false);
    const [usuariosEmpresa, setUsuariosEmpresa] = useState<{ id: number; name: string; email: string }[]>([]);
    const [carregandoUsuarios, setCarregandoUsuarios] = useState(false);
    const [responsavelSelecionado, setResponsavelSelecionado] = useState<string>('');

    const [showAnexoModal, setShowAnexoModal] = useState(false);
    const [anexoTipo, setAnexoTipo] = useState<string>('resposta_recebida');
    const [anexoTitulo, setAnexoTitulo] = useState('');
    const [anexoArquivo, setAnexoArquivo] = useState<File | null>(null);
    const [removendoAnexo, setRemovendoAnexo] = useState<number | null>(null);

    const carregar = useCallback(async () => {
        if (!empresaAtiva?.id || !id) return;
        setLoading(true);
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/${id}`, { headers: authHeaders() });
            if (res.ok) {
                setDados(await res.json());
            } else if (res.status === 404) {
                toast.error('Notificação não encontrada.');
                navigate('/notificacoes-extrajudiciais/controle');
            } else {
                toast.error('Erro ao carregar notificação.');
            }
        } catch {
            toast.error('Erro de conexão ao carregar notificação.');
        } finally {
            setLoading(false);
        }
    }, [empresaAtiva?.id, id, authHeaders, navigate]);

    useEffect(() => {
        if (loadingPermissoes) return;
        if (!podeVisualizar) { setLoading(false); return; }
        carregar();
    }, [carregar, loadingPermissoes, podeVisualizar]);

    useEffect(() => {
        const fechar = (e: MouseEvent) => {
            if (maisAcoesRef.current && !maisAcoesRef.current.contains(e.target as Node)) setShowMaisAcoes(false);
        };
        document.addEventListener('mousedown', fechar);
        return () => document.removeEventListener('mousedown', fechar);
    }, []);

    const baixarDocumento = async () => {
        if (!dados?.documento) return;
        try {
            const res = await fetch(`${API_URL}/empresa/documentos/${dados.documento.id}/download?t=${Date.now()}`, { headers: authHeaders() });
            if (!res.ok) { toast.error('Erro ao baixar documento.'); return; }
            const blob = await res.blob();
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `${dados.documento.titulo}.${dados.documento.tipo_arquivo}`;
            document.body.appendChild(a);
            a.click();
            window.URL.revokeObjectURL(url);
            a.remove();
        } catch {
            toast.error('Erro de conexão ao baixar documento.');
        }
    };

    // Rota do PROPRIO modulo: quem pode cuidar das notificacoes da empresa.
    // Antes isto lia `GET empresa/usuarios` (copiado do modal de envio de
    // ArquivosPage), que exige `usuarios.visualizar` -- quem tinha
    // `.gerenciar` e nao tinha a permissao do modulo de usuarios via a lista
    // vazia: conseguia remover o responsavel e nao conseguia atribuir.
    const carregarUsuariosEmpresa = async () => {
        if (usuariosEmpresa.length > 0 || carregandoUsuarios) return;
        setCarregandoUsuarios(true);
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/responsaveis`, { headers: authHeaders() });
            if (res.ok) {
                const data = await res.json();
                setUsuariosEmpresa(
                    (Array.isArray(data) ? data : []).map((u: any) => ({ id: u.user_id, name: u.nome, email: u.email }))
                );
            }
        } catch {
            // silencioso: o select fica vazio e o modal continua permitindo remover
        } finally {
            setCarregandoUsuarios(false);
        }
    };

    const abrirResponsavelModal = () => {
        setResponsavelSelecionado(dados?.responsavel ? String(dados.responsavel.id) : '');
        carregarUsuariosEmpresa();
        setShowResponsavelModal(true);
    };

    const salvarResponsavel = async () => {
        setSalvando(true);
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/${id}/responsavel`, {
                method: 'PUT', headers: authHeaders(),
                body: JSON.stringify({ responsavel_id: responsavelSelecionado ? Number(responsavelSelecionado) : null }),
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok) {
                toast.success(data.responsavel ? `Responsável: ${data.responsavel.name}.` : 'Responsável removido.');
                setShowResponsavelModal(false);
                carregar();
            } else {
                const primeiroErro = data.errors ? Object.values(data.errors as Record<string, string[]>)[0]?.[0] : null;
                toast.error(primeiroErro || data.message || 'Erro ao definir responsável.');
            }
        } catch {
            toast.error('Erro de conexão ao definir responsável.');
        } finally {
            setSalvando(false);
        }
    };

    const fecharAnexoModal = () => {
        setShowAnexoModal(false);
        setAnexoTipo('resposta_recebida');
        setAnexoTitulo('');
        setAnexoArquivo(null);
    };

    const enviarAnexo = async () => {
        if (!anexoArquivo) { toast.error('Selecione o arquivo.'); return; }
        if (!anexoTitulo.trim()) { toast.error('Informe um título para o anexo.'); return; }
        if (anexoArquivo.size > ANEXO_TAMANHO_MAXIMO_MB * 1024 * 1024) {
            toast.error(`O arquivo deve ter no máximo ${ANEXO_TAMANHO_MAXIMO_MB} MB.`);
            return;
        }

        const form = new FormData();
        form.append('tipo', anexoTipo);
        form.append('titulo', anexoTitulo.trim());
        form.append('arquivo', anexoArquivo);

        setSalvando(true);
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/${id}/anexos`, {
                method: 'POST', headers: authHeadersUpload(), body: form,
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok) {
                toast.success('Anexo adicionado.');
                fecharAnexoModal();
                carregar();
            } else {
                // 422 do Laravel: a primeira mensagem de validação diz mais que
                // o "The given data was invalid" genérico.
                const primeiroErro = data.errors ? Object.values(data.errors as Record<string, string[]>)[0]?.[0] : null;
                toast.error(primeiroErro || data.message || 'Erro ao anexar arquivo.');
            }
        } catch {
            toast.error('Erro de conexão ao anexar arquivo.');
        } finally {
            setSalvando(false);
        }
    };

    const baixarAnexo = async (anexo: Anexo) => {
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/${id}/anexos/${anexo.id}/download`, { headers: authHeaders() });
            if (!res.ok) { toast.error('Erro ao baixar anexo.'); return; }
            const blob = await res.blob();
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = anexo.nome_original || anexo.titulo || 'anexo';
            document.body.appendChild(a);
            a.click();
            window.URL.revokeObjectURL(url);
            a.remove();
        } catch {
            toast.error('Erro de conexão ao baixar anexo.');
        }
    };

    const removerAnexo = async (anexo: Anexo) => {
        if (!confirm(`Excluir o anexo "${anexo.titulo || anexo.nome_original}"? O arquivo é apagado, mas a remoção fica registrada no histórico.`)) return;
        setRemovendoAnexo(anexo.id);
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/${id}/anexos/${anexo.id}`, {
                method: 'DELETE', headers: authHeaders(),
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok) {
                toast.success('Anexo removido.');
                carregar();
            } else {
                toast.error(data.message || 'Erro ao remover anexo.');
            }
        } catch {
            toast.error('Erro de conexão ao remover anexo.');
        } finally {
            setRemovendoAnexo(null);
        }
    };

    const [atualizandoStatus, setAtualizandoStatus] = useState(false);

    const atualizarStatusGreenSign = async () => {
        if (!dados?.documento || !dados.ar_digital_envio_id) return;
        setAtualizandoStatus(true);
        try {
            const res = await fetch(`${API_URL}/empresa/greensign/documentos/${dados.documento.id}/ar-digital/${dados.ar_digital_envio_id}/atualizar`, {
                method: 'POST', headers: authHeaders(),
            });
            const data = await res.json();
            if (res.ok) {
                toast.success('Status atualizado junto à GreenSign.');
                carregar();
            } else {
                toast.error(data.message || 'Erro ao atualizar status.');
            }
        } catch {
            toast.error('Erro de conexão.');
        } finally {
            setAtualizandoStatus(false);
        }
    };

    const [consultandoLaudo, setConsultandoLaudo] = useState(false);

    // Endpoint dedicado (diferente do "Atualizar status" acima): consulta a
    // GreenSign de novo AGORA, sem esperar a proxima rodada do cron horario --
    // util quando o destinatario ja abriu a notificacao mas o laudo ainda nao
    // apareceu (a sincronizacao automatica tambem cobre esse caso, so que so
    // na proxima hora).
    const consultarLaudoAgora = async () => {
        if (!dados?.documento || !dados.ar_digital_envio_id) return;
        setConsultandoLaudo(true);
        try {
            const res = await fetch(`${API_URL}/empresa/greensign/documentos/${dados.documento.id}/ar-digital/${dados.ar_digital_envio_id}/laudo`, {
                method: 'POST', headers: authHeaders(),
                body: JSON.stringify({ email: dados.destinatario_email }),
            });
            const data = await res.json();
            if (data.sucesso) {
                toast.success('Laudo disponibilizado pela GreenSign.');
                carregar();
            } else {
                toast.info(data.message || 'A GreenSign ainda não disponibilizou o laudo deste destinatário.');
            }
        } catch {
            toast.error('Erro de conexão.');
        } finally {
            setConsultandoLaudo(false);
        }
    };

    const [baixandoLaudo, setBaixandoLaudo] = useState(false);

    // Abre o laudo no visualizador OnlyOffice (somente leitura) em vez de
    // baixar -- mesmo visualizador ja usado pra documentos/modelos.
    const visualizarLaudo = () => {
        if (!dados?.documento || !dados.ar_digital_envio_id) return;
        navigate(
            `/documentos/${dados.documento.id}/ar-digital/${dados.ar_digital_envio_id}/laudo-onlyoffice`
            + `?email=${encodeURIComponent(dados.destinatario_email)}&from=${encodeURIComponent(`/notificacoes-extrajudiciais/${dados.id}`)}`
        );
    };

    // Baixa o ARQUIVO do laudo de verdade (bytes autenticados pelo backend) --
    // a laudo_url crua é da API da GreenSign, não um link público; abrir ela
    // direto no navegador não funciona.
    const baixarLaudoArquivo = async () => {
        if (!dados?.documento || !dados.ar_digital_envio_id) return;
        setBaixandoLaudo(true);
        try {
            const res = await fetch(`${API_URL}/empresa/greensign/documentos/${dados.documento.id}/ar-digital/${dados.ar_digital_envio_id}/laudo/arquivo?email=${encodeURIComponent(dados.destinatario_email)}`, {
                headers: authHeaders(),
            });
            if (!res.ok) {
                const erro = await res.json().catch(() => ({}));
                toast.error(erro.message || 'Erro ao baixar o laudo.');
                return;
            }
            const blob = await res.blob();
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `${dados.documento.titulo}-laudo.pdf`;
            document.body.appendChild(a);
            a.click();
            window.URL.revokeObjectURL(url);
            a.remove();
        } catch {
            toast.error('Erro de conexão ao baixar o laudo.');
        } finally {
            setBaixandoLaudo(false);
        }
    };

    const enviarRetorno = async () => {
        setSalvando(true);
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/${id}/retorno`, {
                method: 'POST', headers: authHeaders(),
                body: JSON.stringify({ status_retorno: retornoStatus, retorno_observacao: retornoObs || null }),
            });
            const data = await res.json();
            if (res.ok) {
                toast.success('Retorno registrado.');
                setShowRetornoModal(false);
                setRetornoObs('');
                carregar();
            } else {
                toast.error(data.message || 'Erro ao registrar retorno.');
            }
        } catch {
            toast.error('Erro de conexão.');
        } finally {
            setSalvando(false);
        }
    };

    const enviarCumprimento = async () => {
        setSalvando(true);
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/${id}/cumprimento`, {
                method: 'POST', headers: authHeaders(),
                body: JSON.stringify({ status_cumprimento: cumprimentoStatus, cumprimento_descricao: cumprimentoDesc || null }),
            });
            const data = await res.json();
            if (res.ok) {
                toast.success('Cumprimento registrado.');
                setShowCumprimentoModal(false);
                setCumprimentoDesc('');
                carregar();
            } else {
                toast.error(data.message || 'Erro ao registrar cumprimento.');
            }
        } catch {
            toast.error('Erro de conexão.');
        } finally {
            setSalvando(false);
        }
    };

    const reenviar = async () => {
        setShowMaisAcoes(false);
        if (!confirm('Reenviar esta notificação para o mesmo destinatário via GreenSign?')) return;
        setSalvando(true);
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/${id}/reenviar`, {
                method: 'POST', headers: authHeaders(), body: JSON.stringify({}),
            });
            const data = await res.json();
            if (res.ok) {
                toast.success(data.mensagem || 'Reenviada com sucesso.');
            } else {
                toast.error(data.mensagem || data.message || 'Erro ao reenviar.');
            }
            carregar();
        } catch {
            toast.error('Erro de conexão.');
        } finally {
            setSalvando(false);
        }
    };

    const excluir = async () => {
        setShowMaisAcoes(false);
        if (!confirm(`Excluir definitivamente a notificação ${dados?.referencia}? Essa ação não pode ser desfeita.`)) return;
        setSalvando(true);
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/${id}`, {
                method: 'DELETE', headers: authHeaders(),
            });
            if (res.ok) {
                toast.success('Notificação excluída.');
                navigate('/notificacoes-extrajudiciais/controle');
            } else {
                const data = await res.json().catch(() => ({}));
                toast.error(data.message || 'Erro ao excluir.');
            }
        } catch {
            toast.error('Erro de conexão.');
        } finally {
            setSalvando(false);
        }
    };

    const encerrar = async () => {
        setSalvando(true);
        try {
            const res = await fetch(`${API_URL}/empresa/notificacoes-extrajudiciais/${id}/encerrar`, {
                method: 'POST', headers: authHeaders(),
                body: JSON.stringify({ motivo: encerrarMotivo || null }),
            });
            const data = await res.json();
            if (res.ok) {
                toast.success('Notificação encerrada.');
                setShowEncerrarModal(false);
                setEncerrarMotivo('');
                carregar();
            } else {
                toast.error(data.message || 'Erro ao encerrar.');
            }
        } catch {
            toast.error('Erro de conexão.');
        } finally {
            setSalvando(false);
        }
    };

    if (loadingPermissoes) {
        return (
            <div className="flex items-center justify-center py-24">
                <Loader2 className="animate-spin text-muted-foreground" size={32} />
            </div>
        );
    }

    if (!podeVisualizar) {
        return (
            <div className="flex items-center justify-center py-24">
                <p className="text-sm font-semibold text-muted-foreground">Você não tem permissão para acessar esta página.</p>
            </div>
        );
    }

    if (loading || !dados) {
        return (
            <div className="flex items-center justify-center py-24">
                <Loader2 className="animate-spin text-muted-foreground" size={32} />
            </div>
        );
    }

    const encerrada = !!dados.encerrada_em;
    const prazo = prazoBadge(dados.data_limite, {
        encerrada,
        // O `show` devolve o limiar da empresa -- o mesmo que o Dashboard e o
        // filtro do Controle usam.
        limiarEmDias: dados.limiar_vencendo_em_dias,
        rotuloEncerrada: 'Notificação encerrada',
        rotuloSemPrazo: 'Prazo não iniciado',
    });

    const documentosCount = (dados.documento ? 1 : 0) + dados.anexos.length;

    return (
        <div className="space-y-6">
            <PageHeader
                title={dados.referencia}
                description={`${dados.tipo} · ${dados.documento?.titulo || 'Documento não encontrado'}`}
                onBack={() => navigate('/notificacoes-extrajudiciais/controle')}
                actions={
                    <>
                        <Badge variant="outline" className={cn('border-transparent text-[10px] font-bold uppercase', STATUS_TECNICO_BADGE[dados.status_tecnico] || 'bg-muted text-muted-foreground')}>
                            {STATUS_TECNICO_LABEL[dados.status_tecnico] || dados.status_tecnico}
                        </Badge>
                        {dados.envio?.laudo_url && (
                            <Button variant="outline" onClick={baixarLaudoArquivo} disabled={baixandoLaudo}>
                                {baixandoLaudo ? <Loader2 size={14} className="mr-1.5 animate-spin" /> : <Download size={14} className="mr-1.5" />}
                                Baixar comprovante
                            </Button>
                        )}
                        {!encerrada && dados.ar_digital_envio_id && (
                            <Button variant="outline" onClick={atualizarStatusGreenSign} disabled={atualizandoStatus} title="Consultar status atualizado na GreenSign">
                                {atualizandoStatus ? <Loader2 size={14} className="mr-1.5 animate-spin" /> : <RefreshCw size={14} className="mr-1.5" />}
                                Atualizar status
                            </Button>
                        )}
                        {podeGerenciar && (
                            <div className="relative" ref={maisAcoesRef}>
                                <Button variant="outline" onClick={() => setShowMaisAcoes(v => !v)}>
                                    <MoreVertical size={14} className="mr-1.5" /> Mais ações
                                </Button>
                                {showMaisAcoes && (
                                    <div className="absolute right-0 top-10 z-20 w-48 rounded-lg border border-border bg-card py-1 shadow-lg">
                                        {!encerrada && (
                                            <>
                                                <button type="button" onClick={reenviar} className="flex w-full items-center gap-2 px-3 py-2 text-left text-xs text-foreground hover:bg-muted">
                                                    <RotateCcw size={13} /> Reenviar
                                                </button>
                                                <button type="button" onClick={() => { setShowMaisAcoes(false); setShowEncerrarModal(true); }} className="flex w-full items-center gap-2 px-3 py-2 text-left text-xs text-destructive hover:bg-destructive/5">
                                                    <Lock size={13} /> Encerrar
                                                </button>
                                            </>
                                        )}
                                        <button type="button" onClick={excluir} className="flex w-full items-center gap-2 px-3 py-2 text-left text-xs text-destructive hover:bg-destructive/5">
                                            <Trash2 size={13} /> Excluir
                                        </button>
                                    </div>
                                )}
                            </div>
                        )}
                        <Button onClick={() => navigate('/notificacoes-extrajudiciais/controle')}>Voltar à lista</Button>
                    </>
                }
            />

            {encerrada && (
                <Card className="border-muted-foreground/30 bg-muted/30 shadow-none">
                    <CardContent className="flex items-center gap-2 p-4 text-sm text-muted-foreground">
                        <Lock size={16} /> Notificação encerrada em {formatarData(dados.encerrada_em)}. Retorno, cumprimento e reenvio não podem mais ser alterados.
                    </CardContent>
                </Card>
            )}

            {/* Barra de info */}
            <Card className="shadow-none">
                <CardContent className="grid grid-cols-2 gap-4 p-5 md:grid-cols-4">
                    <div>
                        <p className="text-[11px] font-medium uppercase text-muted-foreground">Destinatário</p>
                        <p className="text-sm font-medium text-foreground">{dados.destinatario_nome}</p>
                        <p className="text-xs text-muted-foreground">{dados.destinatario_email}</p>
                    </div>
                    <div>
                        <p className="text-[11px] font-medium uppercase text-muted-foreground">Enviada em</p>
                        <p className="text-sm text-foreground">{formatarData(dados.envio?.enviado_em ?? null)}</p>
                    </div>
                    <div>
                        <p className="text-[11px] font-medium uppercase text-muted-foreground">Data limite</p>
                        <p className="text-sm text-foreground">{formatarDataCurta(dados.data_limite)}</p>
                        <Badge variant="outline" className={cn('mt-1 border-transparent text-[10px] font-bold uppercase', prazo.classe)}>{prazo.texto}</Badge>
                    </div>
                    <div>
                        <div className="mb-1 flex items-center gap-2">
                            <p className="text-[11px] font-medium uppercase text-muted-foreground">Responsável</p>
                            {/* Sem `.gerenciar` o botao nao aparece -- o backend
                                nega de qualquer forma, mas oferecer a acao para
                                depois recusar e so uma promessa quebrada. */}
                            {podeGerenciar && !encerrada && (
                                <button
                                    type="button"
                                    onClick={abrirResponsavelModal}
                                    className="flex items-center gap-1 text-[11px] font-semibold text-primary hover:underline"
                                >
                                    <UserCog size={12} /> {dados.responsavel ? 'Alterar' : 'Definir'}
                                </button>
                            )}
                        </div>
                        {dados.responsavel ? (
                            <div className="flex items-center gap-2">
                                <span className="flex size-7 shrink-0 items-center justify-center rounded-full bg-primary text-[10px] font-bold text-primary-foreground">
                                    {iniciais(dados.responsavel.name)}
                                </span>
                                <span className="text-sm text-foreground">{dados.responsavel.name}</span>
                            </div>
                        ) : (
                            <p className="text-sm text-muted-foreground">—</p>
                        )}
                    </div>
                </CardContent>
            </Card>

            {/* Tabs */}
            <div className="flex gap-1 border-b border-border">
                {([
                    { id: 'geral', label: 'Visão geral' },
                    { id: 'documentos', label: `Documentos (${documentosCount})` },
                    { id: 'laudo', label: 'Laudo' },
                    { id: 'historico', label: 'Histórico' },
                ] as { id: Aba; label: string }[]).map(t => (
                    <button
                        key={t.id}
                        type="button"
                        onClick={() => setAba(t.id)}
                        className={cn(
                            'border-b-2 px-4 py-2.5 text-sm font-medium transition-colors',
                            aba === t.id ? 'border-primary text-primary' : 'border-transparent text-muted-foreground hover:text-foreground'
                        )}
                    >
                        {t.label}
                    </button>
                ))}
            </div>

            {aba === 'geral' && (
                <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                    <div className="space-y-4 lg:col-span-2">
                        {/* Linha do tempo */}
                        <Card className="shadow-none">
                            <CardContent className="p-5">
                                <h3 className="mb-4 text-xs font-bold uppercase tracking-wide text-muted-foreground">Linha do tempo</h3>
                                <div className="space-y-0">
                                    {dados.eventos.map((e, idx) => (
                                        <div key={e.id} className="relative flex gap-3 pb-5 last:pb-0">
                                            {idx < dados.eventos.length - 1 && (
                                                <div className="absolute left-[5px] top-3 h-full w-px bg-border" />
                                            )}
                                            <div className="z-10 mt-1.5 size-[11px] shrink-0 rounded-full border-2 border-primary bg-background" />
                                            <div className="flex-1">
                                                <p className="text-sm font-medium text-foreground">{EVENTO_LABEL[e.tipo_evento] || e.tipo_evento}</p>
                                                {e.descricao && <p className="mt-0.5 text-xs text-muted-foreground">{e.descricao}</p>}
                                                <p className="mt-0.5 text-[11px] text-muted-foreground/70">
                                                    {formatarData(e.created_at)}{e.user ? ` · ${e.user.name}` : ''}
                                                </p>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </CardContent>
                        </Card>

                        {/* Providência exigida */}
                        <Card className="shadow-none">
                            <CardContent className="p-5">
                                <h3 className="mb-2 text-xs font-bold uppercase tracking-wide text-muted-foreground">Providência exigida</h3>
                                <p className="whitespace-pre-wrap text-sm text-foreground">{dados.providencia_exigida}</p>
                            </CardContent>
                        </Card>
                    </div>

                    <div className="space-y-4">
                        {/* Situação da notificação */}
                        <Card className="shadow-none">
                            <CardContent className="space-y-3 p-5">
                                <h3 className="text-xs font-bold uppercase tracking-wide text-muted-foreground">Situação da notificação</h3>
                                {/* Derivado dos dois status crus logo abaixo -- a
                                    resposta de "resolvida ou cobrando providência?"
                                    sem obrigar o leitor a cruzá-los. */}
                                <div className="flex items-center justify-between border-b border-border pb-3 text-sm">
                                    <span className="font-medium text-foreground">Resultado</span>
                                    <Badge variant="outline" className={cn('border-transparent text-[10px] font-bold uppercase', RESULTADO_BADGE[dados.resultado] || 'bg-muted text-muted-foreground')}>
                                        {RESULTADO_LABEL[dados.resultado] || dados.resultado}
                                    </Badge>
                                </div>
                                <div className="flex items-center justify-between text-sm">
                                    <span className="text-muted-foreground">Entrega</span>
                                    <Badge variant="outline" className={cn('border-transparent text-[10px] font-bold uppercase', dados.envio?.entregue_em ? 'bg-success/10 text-success' : 'bg-muted text-muted-foreground')}>
                                        {dados.envio?.entregue_em ? 'Confirmada' : 'Pendente'}
                                    </Badge>
                                </div>
                                <div className="flex items-center justify-between text-sm">
                                    <span className="text-muted-foreground">Abertura</span>
                                    <span className="text-xs text-foreground">
                                        {dados.envio?.visualizado_em ? `Aberta em ${formatarData(dados.envio.visualizado_em)}` : 'Não aberta'}
                                    </span>
                                </div>
                                <div className="flex items-center justify-between text-sm">
                                    <span className="text-muted-foreground">Retorno</span>
                                    <div className="flex items-center gap-1.5">
                                        {/* null nao vira texto: sem prazo ou sem retorno a pergunta nao cabe. */}
                                        {dados.retorno_no_prazo !== null && (
                                            <span className={cn('text-[10px] font-semibold uppercase', dados.retorno_no_prazo ? 'text-success' : 'text-destructive')}>
                                                {dados.retorno_no_prazo ? 'No prazo' : 'Fora do prazo'}
                                            </span>
                                        )}
                                        <Badge variant="outline" className={cn('border-transparent text-[10px] font-bold uppercase', dados.status_retorno === 'recebido' ? 'bg-success/10 text-success' : 'bg-muted text-muted-foreground')}>
                                            {STATUS_RETORNO_LABEL[dados.status_retorno] || dados.status_retorno}
                                        </Badge>
                                    </div>
                                </div>
                                <div className="flex items-center justify-between text-sm">
                                    <span className="text-muted-foreground">Cumprimento</span>
                                    <Badge variant="outline" className={cn('border-transparent text-[10px] font-bold uppercase', STATUS_CUMPRIMENTO_BADGE[dados.status_cumprimento] || 'bg-muted text-muted-foreground')}>
                                        {STATUS_CUMPRIMENTO_LABEL[dados.status_cumprimento] || dados.status_cumprimento}
                                    </Badge>
                                </div>
                                <div className="flex items-center justify-between text-sm">
                                    <span className="text-muted-foreground">Prazo</span>
                                    <Badge variant="outline" className={cn('border-transparent text-[10px] font-bold uppercase', prazo.classe)}>{prazo.texto}</Badge>
                                </div>
                            </CardContent>
                        </Card>

                        {/* Próxima ação */}
                        {!encerrada && dados.proxima_acao ? (
                            <Card className="border-primary/30 bg-primary/5 shadow-none">
                                <CardContent className="space-y-3 p-5">
                                    <h3 className="flex items-center gap-1.5 text-xs font-bold uppercase tracking-wide text-primary">
                                        <AlertTriangle size={13} /> Próxima ação
                                    </h3>
                                    <p className="text-sm text-foreground">{dados.proxima_acao.texto_longo}</p>
                                    {dados.responsavel && (
                                        <div className="flex items-center gap-2">
                                            <span className="flex size-6 shrink-0 items-center justify-center rounded-full bg-primary text-[9px] font-bold text-primary-foreground">
                                                {iniciais(dados.responsavel.name)}
                                            </span>
                                            <span className="text-xs text-muted-foreground">{dados.responsavel.name}</span>
                                        </div>
                                    )}
                                    <div className="flex flex-wrap gap-2 pt-1">
                                        {dados.proxima_acao.tipo === 'reenviar' ? (
                                            podeGerenciar && (
                                                <Button size="sm" onClick={reenviar} disabled={salvando}>
                                                    <RotateCcw size={13} className="mr-1.5" /> Reenviar
                                                </Button>
                                            )
                                        ) : (
                                            podeEditar && (
                                                <>
                                                    <Button
                                                        size="sm"
                                                        variant={dados.proxima_acao.tipo === 'retorno' ? 'default' : 'outline'}
                                                        onClick={() => { setRetornoStatus('recebido'); setRetornoObs(dados.retorno_observacao || ''); setShowRetornoModal(true); }}
                                                    >
                                                        Registrar retorno
                                                    </Button>
                                                    <Button
                                                        size="sm"
                                                        variant={dados.proxima_acao.tipo === 'cumprimento' ? 'default' : 'outline'}
                                                        onClick={() => { setCumprimentoStatus(dados.status_cumprimento === 'pendente' ? 'integral' : dados.status_cumprimento); setCumprimentoDesc(dados.cumprimento_descricao || ''); setShowCumprimentoModal(true); }}
                                                    >
                                                        Registrar cumprimento
                                                    </Button>
                                                </>
                                            )
                                        )}
                                    </div>
                                </CardContent>
                            </Card>
                        ) : !encerrada && (
                            <Card className="border-success/30 bg-success/5 shadow-none">
                                <CardContent className="flex items-center gap-2 p-5 text-sm text-success">
                                    <CheckCircle2 size={16} /> Nada pendente nesta notificação.
                                </CardContent>
                            </Card>
                        )}
                    </div>
                </div>
            )}

            {aba === 'documentos' && (
                <Card className="shadow-none overflow-hidden py-0">
                    {/* Encerrada nao recebe nem perde anexo -- o backend recusa
                        os dois (422), igual a retorno, cumprimento e reenvio. */}
                    {podeEditar && !encerrada && (
                        <div className="flex items-center justify-between gap-3 border-b border-border bg-muted/30 px-5 py-3">
                            <p className="text-xs text-muted-foreground">
                                Guarde aqui a resposta do destinatário: e-mail, carta digitalizada, comprovante de pagamento.
                            </p>
                            <Button size="sm" className="shrink-0" onClick={() => setShowAnexoModal(true)}>
                                <Paperclip size={14} className="mr-1.5" /> Anexar arquivo
                            </Button>
                        </div>
                    )}
                    <div className="divide-y divide-border">
                        {dados.documento && (
                            <div className="flex items-center justify-between px-5 py-4">
                                <div className="flex min-w-0 items-center gap-3">
                                    <FileText size={18} className="shrink-0 text-muted-foreground" />
                                    <div className="min-w-0">
                                        <p className="truncate text-sm font-medium text-foreground">{dados.documento.titulo}</p>
                                        <p className="text-[11px] text-muted-foreground uppercase">{dados.documento.tipo_arquivo}</p>
                                    </div>
                                </div>
                                <div className="flex shrink-0 items-center gap-2">
                                    <Badge variant="outline" className="border-transparent bg-info/10 text-[10px] font-bold uppercase text-info">Documento notificado</Badge>
                                    <Button size="sm" variant="ghost" className="size-8 p-0" onClick={baixarDocumento}><Download size={14} /></Button>
                                </div>
                            </div>
                        )}
                        {dados.anexos.map(a => (
                            <div key={a.id} className="flex items-center justify-between gap-3 px-5 py-4">
                                <div className="flex min-w-0 items-center gap-3">
                                    <Paperclip size={18} className="shrink-0 text-muted-foreground" />
                                    <div className="min-w-0">
                                        <p className="truncate text-sm font-medium text-foreground">{a.titulo || a.nome_original}</p>
                                        <p className="truncate text-[11px] text-muted-foreground">
                                            {[a.nome_original, formatarTamanho(a.tamanho), a.uploaded_by?.name, formatarData(a.created_at)].filter(Boolean).join(' · ')}
                                        </p>
                                    </div>
                                </div>
                                <div className="flex shrink-0 items-center gap-2">
                                    <Badge variant="outline" className="border-transparent bg-muted text-[10px] font-bold uppercase text-muted-foreground">
                                        {ANEXO_TIPO_LABEL[a.tipo] || a.tipo}
                                    </Badge>
                                    <Button size="sm" variant="ghost" className="size-8 p-0" title="Baixar anexo" onClick={() => baixarAnexo(a)}>
                                        <Download size={14} />
                                    </Button>
                                    {podeEditar && !encerrada && (
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            className="size-8 p-0 text-destructive hover:bg-destructive/5 hover:text-destructive"
                                            title="Excluir anexo"
                                            disabled={removendoAnexo === a.id}
                                            onClick={() => removerAnexo(a)}
                                        >
                                            {removendoAnexo === a.id ? <Loader2 size={14} className="animate-spin" /> : <Trash2 size={14} />}
                                        </Button>
                                    )}
                                </div>
                            </div>
                        ))}
                        {documentosCount === 0 && (
                            <div className="py-12 text-center">
                                <FileDown className="mx-auto mb-2 text-muted-foreground/30" size={32} />
                                <p className="text-sm text-muted-foreground">Nenhum documento disponível.</p>
                            </div>
                        )}
                    </div>
                </Card>
            )}

            {aba === 'laudo' && (
                <Card className="shadow-none">
                    <CardContent className="p-5">
                        {dados.envio?.laudo_url ? (
                            <div className="flex items-center justify-between gap-4">
                                <div className="flex min-w-0 items-center gap-3">
                                    <div className="flex size-11 shrink-0 items-center justify-center rounded-xl border border-success/30 bg-success/5 text-success">
                                        <FileText size={20} />
                                    </div>
                                    <div className="min-w-0">
                                        <p className="text-sm font-medium text-foreground">Laudo de entrega disponibilizado</p>
                                        <p className="text-xs text-muted-foreground">
                                            Comprovante técnico emitido pela GreenSign pra {dados.destinatario_nome}
                                            {dados.envio.visualizado_em ? ` · aberto em ${formatarData(dados.envio.visualizado_em)}` : ''}
                                        </p>
                                    </div>
                                </div>
                                <div className="flex shrink-0 gap-2">
                                    <Button size="sm" variant="outline" onClick={visualizarLaudo}>
                                        <Eye size={14} className="mr-1.5" />
                                        Visualizar
                                    </Button>
                                    <Button size="sm" onClick={baixarLaudoArquivo} disabled={baixandoLaudo}>
                                        {baixandoLaudo ? <Loader2 size={14} className="mr-1.5 animate-spin" /> : <Download size={14} className="mr-1.5" />}
                                        Baixar laudo
                                    </Button>
                                </div>
                            </div>
                        ) : (
                            <div className="flex flex-col items-center gap-3 py-8 text-center">
                                <div className="flex size-11 items-center justify-center rounded-xl border border-border bg-muted text-muted-foreground">
                                    <FileText size={20} />
                                </div>
                                <div>
                                    <p className="text-sm font-medium text-foreground">A GreenSign ainda não disponibilizou o laudo</p>
                                    <p className="mt-1 max-w-md text-xs text-muted-foreground">
                                        O laudo costuma sair depois que o destinatário abre a notificação, às vezes com atraso.
                                        A sincronização automática consulta a GreenSign de hora em hora até ele aparecer — mas
                                        você também pode forçar uma consulta agora.
                                    </p>
                                </div>
                                {!encerrada && dados.ar_digital_envio_id && (
                                    <Button size="sm" variant="outline" onClick={consultarLaudoAgora} disabled={consultandoLaudo}>
                                        {consultandoLaudo ? <Loader2 size={14} className="mr-1.5 animate-spin" /> : <RefreshCw size={14} className="mr-1.5" />}
                                        Consultar laudo agora
                                    </Button>
                                )}
                            </div>
                        )}
                    </CardContent>
                </Card>
            )}

            {aba === 'historico' && (
                <Card className="shadow-none overflow-hidden py-0">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b border-border text-left text-[10px] font-bold uppercase tracking-wide text-muted-foreground">
                                <th className="px-4 py-3">Evento</th>
                                <th className="px-4 py-3">Descrição</th>
                                <th className="px-4 py-3">Usuário</th>
                                <th className="px-4 py-3">Data/hora</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border">
                            {dados.eventos.map(e => (
                                <tr key={e.id}>
                                    <td className="whitespace-nowrap px-4 py-3 font-medium text-foreground">{EVENTO_LABEL[e.tipo_evento] || e.tipo_evento}</td>
                                    <td className="px-4 py-3 text-muted-foreground">{e.descricao || '—'}</td>
                                    <td className="whitespace-nowrap px-4 py-3 text-muted-foreground">{e.user?.name || 'Sistema (GreenSign)'}</td>
                                    <td className="whitespace-nowrap px-4 py-3 text-muted-foreground">{formatarData(e.created_at)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </Card>
            )}

            {/* Modal: responsável */}
            {showResponsavelModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
                    <Card className="w-full max-w-md gap-0 p-0 shadow-2xl">
                        <div className="flex items-center justify-between border-b border-border p-5">
                            <h3 className="text-base font-bold text-foreground">Responsável pela notificação</h3>
                            <Button variant="ghost" size="icon" onClick={() => setShowResponsavelModal(false)}><X size={18} /></Button>
                        </div>
                        <div className="space-y-4 p-5">
                            <p className="text-xs text-muted-foreground">
                                O novo responsável recebe um aviso com o link desta notificação. Sem responsável, ninguém é avisado do prazo em nome dela.
                            </p>
                            <select
                                className={inputClass}
                                value={responsavelSelecionado}
                                disabled={carregandoUsuarios}
                                onChange={e => setResponsavelSelecionado(e.target.value)}
                            >
                                <option value="">Sem responsável</option>
                                {/* O responsavel atual pode nao estar na lista
                                    (vinculo desativado, ou quem abriu a tela nao
                                    ve usuarios): sem esta opcao o select mostraria
                                    "Sem responsável" para quem tem responsavel. */}
                                {dados.responsavel && !usuariosEmpresa.some(u => u.id === dados.responsavel!.id) && (
                                    <option value={String(dados.responsavel.id)}>{dados.responsavel.name} (atual)</option>
                                )}
                                {usuariosEmpresa.map(u => (
                                    <option key={u.id} value={String(u.id)}>{u.name} — {u.email}</option>
                                ))}
                            </select>
                            {carregandoUsuarios && (
                                <p className="flex items-center gap-1.5 text-[11px] text-muted-foreground">
                                    <Loader2 size={12} className="animate-spin" /> Carregando usuários da empresa...
                                </p>
                            )}
                            {!carregandoUsuarios && usuariosEmpresa.length === 0 && (
                                <p className="text-[11px] text-muted-foreground">
                                    Nenhum usuário disponível para seleção.
                                </p>
                            )}
                        </div>
                        <div className="flex justify-end gap-2 border-t border-border p-5">
                            <Button variant="outline" onClick={() => setShowResponsavelModal(false)}>Cancelar</Button>
                            <Button onClick={salvarResponsavel} disabled={salvando}>
                                {salvando && <Loader2 size={14} className="mr-1.5 animate-spin" />} Salvar
                            </Button>
                        </div>
                    </Card>
                </div>
            )}

            {/* Modal: anexar arquivo */}
            {showAnexoModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
                    <Card className="w-full max-w-md gap-0 p-0 shadow-2xl">
                        <div className="flex items-center justify-between border-b border-border p-5">
                            <h3 className="text-base font-bold text-foreground">Anexar arquivo</h3>
                            <Button variant="ghost" size="icon" onClick={fecharAnexoModal}><X size={18} /></Button>
                        </div>
                        <div className="space-y-4 p-5">
                            <div>
                                <label className="mb-1 block text-[11px] font-medium uppercase text-muted-foreground">Tipo</label>
                                <select className={inputClass} value={anexoTipo} onChange={e => setAnexoTipo(e.target.value)}>
                                    {ANEXO_TIPOS.map(t => (
                                        <option key={t} value={t}>{ANEXO_TIPO_LABEL[t]}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="mb-1 block text-[11px] font-medium uppercase text-muted-foreground">Título</label>
                                <input
                                    type="text"
                                    className={inputClass}
                                    maxLength={150}
                                    placeholder="Ex.: Comprovante de pagamento da parcela 1"
                                    value={anexoTitulo}
                                    onChange={e => setAnexoTitulo(e.target.value)}
                                />
                            </div>
                            <div>
                                <label className="mb-1 block text-[11px] font-medium uppercase text-muted-foreground">Arquivo</label>
                                <input
                                    type="file"
                                    accept={ANEXO_EXTENSOES_ACEITAS}
                                    className={cn(inputClass, 'file:mr-3 file:rounded-md file:border-0 file:bg-muted file:px-3 file:py-1 file:text-xs file:font-medium file:text-foreground')}
                                    onChange={e => setAnexoArquivo(e.target.files?.[0] ?? null)}
                                />
                                <p className="mt-1 text-[11px] text-muted-foreground">
                                    PDF, imagens (JPG, PNG, WEBP), DOCX ou XLSX · até {ANEXO_TAMANHO_MAXIMO_MB} MB.
                                </p>
                            </div>
                        </div>
                        <div className="flex justify-end gap-2 border-t border-border p-5">
                            <Button variant="outline" onClick={fecharAnexoModal}>Cancelar</Button>
                            <Button onClick={enviarAnexo} disabled={salvando || !anexoArquivo || !anexoTitulo.trim()}>
                                {salvando && <Loader2 size={14} className="mr-1.5 animate-spin" />} Anexar
                            </Button>
                        </div>
                    </Card>
                </div>
            )}

            {/* Modal: registrar retorno */}
            {showRetornoModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
                    <Card className="w-full max-w-md gap-0 p-0 shadow-2xl">
                        <div className="flex items-center justify-between border-b border-border p-5">
                            <h3 className="text-base font-bold text-foreground">Registrar retorno</h3>
                            <Button variant="ghost" size="icon" onClick={() => setShowRetornoModal(false)}><X size={18} /></Button>
                        </div>
                        <div className="space-y-4 p-5">
                            <p className="text-xs text-muted-foreground">A GreenSign não informa se o destinatário respondeu — este registro é sempre manual.</p>
                            <select className={inputClass} value={retornoStatus} onChange={e => setRetornoStatus(e.target.value)}>
                                <option value="recebido">Recebido</option>
                                <option value="nao_recebido">Não recebido</option>
                            </select>
                            <textarea rows={3} placeholder="Observações (opcional)" value={retornoObs} onChange={e => setRetornoObs(e.target.value)} className={cn(inputClass, 'resize-none')} />
                        </div>
                        <div className="flex justify-end gap-2 border-t border-border p-5">
                            <Button variant="outline" onClick={() => setShowRetornoModal(false)}>Cancelar</Button>
                            <Button onClick={enviarRetorno} disabled={salvando}>{salvando && <Loader2 size={14} className="mr-1.5 animate-spin" />} Salvar</Button>
                        </div>
                    </Card>
                </div>
            )}

            {/* Modal: registrar cumprimento */}
            {showCumprimentoModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
                    <Card className="w-full max-w-md gap-0 p-0 shadow-2xl">
                        <div className="flex items-center justify-between border-b border-border p-5">
                            <h3 className="text-base font-bold text-foreground">Registrar cumprimento</h3>
                            <Button variant="ghost" size="icon" onClick={() => setShowCumprimentoModal(false)}><X size={18} /></Button>
                        </div>
                        <div className="space-y-4 p-5">
                            <p className="text-xs text-muted-foreground">Avalie o cumprimento da providência exigida — este registro é sempre manual.</p>
                            <select className={inputClass} value={cumprimentoStatus} onChange={e => setCumprimentoStatus(e.target.value)}>
                                <option value="integral">Cumprida integralmente</option>
                                <option value="parcial">Cumprida parcialmente</option>
                                <option value="nao_cumprida">Não cumprida</option>
                                <option value="pendente">Pendente</option>
                            </select>
                            <textarea rows={3} placeholder="Descrição / evidência (opcional)" value={cumprimentoDesc} onChange={e => setCumprimentoDesc(e.target.value)} className={cn(inputClass, 'resize-none')} />
                        </div>
                        <div className="flex justify-end gap-2 border-t border-border p-5">
                            <Button variant="outline" onClick={() => setShowCumprimentoModal(false)}>Cancelar</Button>
                            <Button onClick={enviarCumprimento} disabled={salvando}>{salvando && <Loader2 size={14} className="mr-1.5 animate-spin" />} Salvar</Button>
                        </div>
                    </Card>
                </div>
            )}

            {/* Modal: encerrar */}
            {showEncerrarModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
                    <Card className="w-full max-w-md gap-0 p-0 shadow-2xl">
                        <div className="flex items-center justify-between border-b border-border p-5">
                            <h3 className="flex items-center gap-2 text-base font-bold text-foreground"><ShieldAlert size={18} className="text-destructive" /> Encerrar notificação</h3>
                            <Button variant="ghost" size="icon" onClick={() => setShowEncerrarModal(false)}><X size={18} /></Button>
                        </div>
                        <div className="space-y-4 p-5">
                            <p className="text-xs text-muted-foreground">Depois de encerrada, o retorno, o cumprimento e o reenvio não podem mais ser alterados. O histórico continua disponível.</p>
                            <textarea rows={3} placeholder="Motivo do encerramento (opcional)" value={encerrarMotivo} onChange={e => setEncerrarMotivo(e.target.value)} className={cn(inputClass, 'resize-none')} />
                        </div>
                        <div className="flex justify-end gap-2 border-t border-border p-5">
                            <Button variant="outline" onClick={() => setShowEncerrarModal(false)}>Cancelar</Button>
                            <Button variant="destructive" onClick={encerrar} disabled={salvando}>{salvando && <Loader2 size={14} className="mr-1.5 animate-spin" />} Encerrar</Button>
                        </div>
                    </Card>
                </div>
            )}
        </div>
    );
};

export default DetalhesNotificacaoExtrajudicialPage;
