import React, { useState, useEffect, useRef } from 'react';
import { toast } from 'sonner';
import { Loader2, X, Upload, File, Trash2, Plus, AlertCircle, Edit2, Save, Search, ChevronDown, ChevronRight, Sparkles, Bot, Eye, Info } from 'lucide-react';
import { useHabilidade } from '../hooks/useHabilidade';
import { Button } from '../../components/ui/button';
import { Card, CardContent } from '../../components/ui/card';
import { PageHeader } from '../../components/shell/PageHeader';
import { Label } from '../../components/ui/label';
import { Input } from '../../components/ui/input';
import { Textarea } from '../../components/ui/textarea';
import { Badge } from '../../components/ui/badge';
import { Dialog, DialogContent } from '../../components/ui/dialog';
import { cn } from '../../lib/utils';
import { avisarErroIa } from '../lib/iaErros';
import { SeletorTitular } from '../components/Certidoes/SeletorTitular';
import { VisualizadorCertidao } from '../components/Certidoes/VisualizadorCertidao';
import {
    esferaSemResultado, parteIdDaSelecao, titularSelecaoDeExtracao, RESULTADO_LABELS,
    type Resultado, type Titular, type TitularSelecao, type TipoCertidao,
} from '../components/Certidoes/types';

const RESULTADO_TONE: Record<Resultado, { color: string; bg: string; border: string }> = {
    negativa: { color: 'text-success', bg: 'bg-success/10', border: 'border-success/30' },
    positiva: { color: 'text-info', bg: 'bg-info/10', border: 'border-info/30' },
    positiva_efeito_negativa: { color: 'text-info', bg: 'bg-info/10', border: 'border-info/30' },
    indeterminado: { color: 'text-muted-foreground', bg: 'bg-muted', border: 'border-border' },
};

type Gravidade = 'leve' | 'medio' | 'grave';

interface Apontamento {
    id: number;
    nome: string;
    descricao_apontamento: string | null;
    gravidade: Gravidade;
}

// Apontamento local (antes de salvar no servidor)
interface ApontamentoLocal {
    tempId: string;
    nome: string;
    descricao_apontamento: string | null;
    gravidade: Gravidade;
}

const GRAVIDADE_CONFIG: Record<Gravidade, { label: string; color: string; bg: string; border: string }> = {
    leve: { label: 'Leve', color: 'text-success', bg: 'bg-success/10', border: 'border-success/30' },
    medio: { label: 'Médio', color: 'text-warning', bg: 'bg-warning/10', border: 'border-warning/30' },
    grave: { label: 'Grave', color: 'text-destructive', bg: 'bg-destructive/10', border: 'border-destructive/30' },
};

interface CertidaoFormPageProps {
    certidaoId?: number | null;
    onVoltar: () => void;
    onSalvar: () => void;
    onCriar?: (certidaoId: number) => void;
    /**
     * Titular pré-selecionado ao criar uma certidão de dentro de uma pasta da
     * listagem (navegação por titular — pedido do cliente por áudio,
     * 24/09/2026). Só se aplica à criação (`!certidaoId`); ao editar, o
     * titular vem sempre do que já está salvo na certidão.
     */
    initialTitular?: Titular | null;
    /**
     * Tipo pré-selecionado ao criar a partir de "Adicionar"/"Renovar" no
     * dossiê ou na matriz (T1/T2) — só se aplica à criação.
     */
    initialTipo?: { id: number; nome: string } | null;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const CertidaoFormPage: React.FC<CertidaoFormPageProps> = ({ certidaoId, onVoltar, onSalvar, onCriar, initialTitular, initialTipo }) => {
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [uploadingAnexo, setUploadingAnexo] = useState(false);
    const [createdId, setCreatedId] = useState<number | null>(null);
    const effectiveId = certidaoId || createdId;

    // Form states
    const [formNome, setFormNome] = useState('');
    // Tipo (T5, era "Categoria") — vem do catálogo `certidoes/tipos` (C1).
    // `formTipoId` é a fonte de verdade enviada ao backend; `formCategoria`
    // guarda o nome só para exibição/compatibilidade com texto livre.
    const [formTipoId, setFormTipoId] = useState<number | null>(null);
    const [formCategoria, setFormCategoria] = useState('');
    const [formResultado, setFormResultado] = useState<Resultado>('indeterminado');
    const [avisoSubstituicao, setAvisoSubstituicao] = useState<{ dataEmissao: string | null } | null>(null);
    const [formOrgaoEmissor, setFormOrgaoEmissor] = useState('');
    const [formNomeEnvolvidos, setFormNomeEnvolvidos] = useState('');
    const [mostrarTextoLido, setMostrarTextoLido] = useState(false);
    // Titular (D1) — a Parte a quem a certidão se refere. Substitui o antigo
    // "nome dos envolvidos" como fonte de filtro/relatório; o texto lido do
    // documento continua guardado em `formNomeEnvolvidos`, só para auditoria.
    const [formTitular, setFormTitular] = useState<TitularSelecao>(null);
    const [formDataEmissao, setFormDataEmissao] = useState('');
    const [formDataVencimento, setFormDataVencimento] = useState('');
    // D4 — quando o usuário não informa vencimento, o backend calcula
    // emissão + 30 dias e marca `vencimento_estimado`. A tela só exibe o que
    // o servidor devolveu; não recalcula a data no cliente.
    const [vencimentoEstimado, setVencimentoEstimado] = useState(false);
    const [erroDataEmissao, setErroDataEmissao] = useState('');
    const [erroDataVencimento, setErroDataVencimento] = useState('');
    const [formMonitoramento, setFormMonitoramento] = useState(false);
    const [formPossuiApontamentos, setFormPossuiApontamentos] = useState(false);
    const [formAtiva, setFormAtiva] = useState(true);
    const [formAnexo, setFormAnexo] = useState('');
    const [visualizadorAberto, setVisualizadorAberto] = useState(false);

    // Apontamentos salvos (vindos do servidor)
    const [apontamentos, setApontamentos] = useState<Apontamento[]>([]);
    // Apontamentos locais (durante criação, antes de salvar)
    const [apontamentosLocais, setApontamentosLocais] = useState<ApontamentoLocal[]>([]);

    const [novoApontamentoNome, setNovoApontamentoNome] = useState('');
    const [novoApontamentoDescricao, setNovoApontamentoDescricao] = useState('');
    const [novoApontamentoGravidade, setNovoApontamentoGravidade] = useState<Gravidade>('leve');
    const [editingApontamento, setEditingApontamento] = useState<number | null>(null);
    const [editingApontamentoLocal, setEditingApontamentoLocal] = useState<string | null>(null);
    const [editNome, setEditNome] = useState('');
    const [editDescricao, setEditDescricao] = useState('');
    const [editGravidade, setEditGravidade] = useState<Gravidade>('leve');
    const [savingApontamento, setSavingApontamento] = useState(false);

    // Refs para inputs de data (para acessar validity API)
    const dataEmissaoRef = useRef<HTMLInputElement>(null);
    const dataVencimentoRef = useRef<HTMLInputElement>(null);

    // File input ref
    const fileInputRef = useRef<HTMLInputElement>(null);

    // Pending file (selected before saving)
    const [pendingFile, setPendingFile] = useState<File | null>(null);

    // Tipos (catálogo, T4/C1)
    const [categorias, setCategorias] = useState<TipoCertidao[]>([]);
    const [categoriasLoading, setCategoriasLoading] = useState(false);
    const [categoriaSearch, setCategoriaSearch] = useState('');
    const [categoriaDropdownOpen, setCategoriaDropdownOpen] = useState(false);
    const [creatingCategoria, setCreatingCategoria] = useState(false);
    const categoriaRef = useRef<HTMLDivElement>(null);

    // AI analysis
    const [showAiModal, setShowAiModal] = useState(false);
    const [aiAnalyzing, setAiAnalyzing] = useState(false);
    const [aiResult, setAiResult] = useState<any>(null);
    const [wantsAiAnalysis, setWantsAiAnalysis] = useState(false);

    // Module check
    const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
    const { temModuloPlano, loading: loadingPermissoes } = useHabilidade(empresaAtiva?.id || null);

    const getToken = () => localStorage.getItem('empresa_token');

    // Verifica se o ano é bissexto
    const isLeapYear = (year: number): boolean => {
        return (year % 4 === 0 && year % 100 !== 0) || (year % 400 === 0);
    };

    // Validação de data - verifica se a data é válida (incluindo ano bissexto)
    const isValidDate = (dateString: string): boolean => {
        if (!dateString) return true; // Vazio é válido (opcional)

        // Parse manual
        const parts = dateString.split('-');
        if (parts.length !== 3) return false;

        const year = parseInt(parts[0], 10);
        const month = parseInt(parts[1], 10);
        const day = parseInt(parts[2], 10);

        if (isNaN(year) || isNaN(month) || isNaN(day)) return false;
        if (month < 1 || month > 12) return false;
        if (day < 1) return false;

        // Dias por mês (considerando ano bissexto para fevereiro)
        const daysInMonth = [31, isLeapYear(year) ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

        return day <= daysInMonth[month - 1];
    };

    const handleDataEmissaoChange = (value: string) => {
        setFormDataEmissao(value);
        // Limpa o erro ao começar a digitar novamente
        setErroDataEmissao('');
    };

    const handleDataEmissaoBlur = () => {
        // Verifica validity API do browser para datas inválidas digitadas
        const inputInvalid = dataEmissaoRef.current && !dataEmissaoRef.current.validity.valid;
        const value = formDataEmissao;
        if (inputInvalid || (value && !isValidDate(value))) {
            setErroDataEmissao('Esta data não existe!');
        }
    };

    const handleDataVencimentoChange = (value: string) => {
        setFormDataVencimento(value);
        // Limpa o erro ao começar a digitar novamente
        setErroDataVencimento('');
        // D4: uma data informada à mão deixa de ser "estimada" — o selo some
        // até o servidor confirmar (se o campo ficar vazio de novo, ele volta
        // a estimar ao salvar).
        if (value) setVencimentoEstimado(false);
    };

    const handleDataVencimentoBlur = () => {
        // Verifica validity API do browser para datas inválidas digitadas
        const inputInvalid = dataVencimentoRef.current && !dataVencimentoRef.current.validity.valid;
        const value = formDataVencimento;
        if (inputInvalid || (value && !isValidDate(value))) {
            setErroDataVencimento('Esta data não existe!');
        }
    };

    // Carrega o catálogo de tipos (T4/C1) — substitui as antigas "categorias".
    const carregarCategorias = async () => {
        setCategoriasLoading(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/certidoes/tipos?empresa_id=${empresaAtiva.id}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setCategorias(Array.isArray(data) ? data : (data.data || []));
            }
        } catch (error) {
            console.error('Erro ao carregar tipos:', error);
        } finally {
            setCategoriasLoading(false);
        }
    };

    // Cria um tipo novo direto do form (atalho — a edição completa, com
    // esfera/exigida/validade, é na tela de catálogo).
    const criarCategoriaInline = async (nome: string) => {
        setCreatingCategoria(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/certidoes/tipos?empresa_id=${empresaAtiva.id}`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': String(empresaAtiva?.id ?? ''),
                },
                body: JSON.stringify({ nome, ativa: true, esfera: 'outra', exigida: false }),
            });
            if (response.ok) {
                const data = await response.json();
                const newCat = data.tipo || data.categoria || data;
                setCategorias(prev => [...prev, newCat]);
                setFormTipoId(newCat.id);
                setFormCategoria(newCat.nome);
                setCategoriaSearch('');
                setCategoriaDropdownOpen(false);
                toast.success(`Tipo "${nome}" criado!`);
            } else {
                toast.error('Erro ao criar tipo');
            }
        } catch (error) {
            console.error('Erro ao criar tipo:', error);
            toast.error('Erro de conexão');
        } finally {
            setCreatingCategoria(false);
        }
    };

    // Click outside handler
    useEffect(() => {
        const handleClickOutside = (event: MouseEvent) => {
            if (categoriaRef.current && !categoriaRef.current.contains(event.target as Node)) {
                setCategoriaDropdownOpen(false);
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    useEffect(() => {
        const init = async () => {
            await carregarCategorias();
            if (certidaoId) {
                await carregarCertidao();
            } else {
                // Certidão nova aberta de dentro de um dossiê/painel:
                // pré-seleciona titular e/ou tipo (o usuário ainda pode trocar).
                if (initialTitular) setFormTitular({ modo: 'parte', parte: initialTitular });
                if (initialTipo) { setFormTipoId(initialTipo.id); setFormCategoria(initialTipo.nome); }
            }
            setLoading(false);
        };
        init();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [certidaoId]);

    const carregarCertidao = async () => {
        try {
            const response = await fetch(`${API_URL}/empresa/certidoes/${certidaoId}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setFormNome(data.nome);
                setFormCategoria(data.categoria || data.tipo?.nome || '');
                setFormTipoId(data.tipo?.id ?? data.categoria_id ?? null);
                setFormResultado(data.resultado || 'indeterminado');
                setFormOrgaoEmissor(data.orgao_emissor || '');
                setFormNomeEnvolvidos(data.nome_envolvidos || '');
                setFormTitular(data.titular ? { modo: 'parte', parte: data.titular } : null);
                setFormDataEmissao(data.data_emissao ? data.data_emissao.split('T')[0] : '');
                setFormDataVencimento(data.data_vencimento ? data.data_vencimento.split('T')[0] : '');
                setVencimentoEstimado(Boolean(data.vencimento_estimado));
                setFormMonitoramento(data.certidao_ativa_monitoramento);
                setFormPossuiApontamentos(data.possui_apontamentos_pendencias);
                setFormAtiva(data.ativa);
                setFormAnexo(data.anexo || '');
                setApontamentos(data.apontamentos || []);
            } else {
                toast.error('Erro ao carregar certidão');
            }
        } catch (error) {
            console.error('Erro ao carregar certidão:', error);
            toast.error('Erro ao carregar certidão');
        }
    };

    // C3 — avisa quando salvar vai substituir a certidão vigente do mesmo
    // titular + tipo (a mais recente por emissão vira a vigente; a atual é
    // arquivada em `substituida_por_id`, nada é apagado).
    useEffect(() => {
        const parteId = parteIdDaSelecao(formTitular);
        if (!parteId || !formTipoId) { setAvisoSubstituicao(null); return; }
        let cancelado = false;
        (async () => {
            try {
                const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
                const params = new URLSearchParams({ empresa_id: String(empresaAtiva.id ?? ''), parte_id: String(parteId), vigentes: '1' });
                const resp = await fetch(`${API_URL}/empresa/certidoes?${params.toString()}`, {
                    headers: { Authorization: `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
                });
                if (!resp.ok || cancelado) return;
                const data = await resp.json();
                const lista = data.data || data || [];
                const vigente = lista.find((c: any) => (c.tipo?.id ?? c.categoria_id) === formTipoId && c.id !== effectiveId);
                if (!cancelado) setAvisoSubstituicao(vigente ? { dataEmissao: vigente.data_emissao } : null);
            } catch {
                if (!cancelado) setAvisoSubstituicao(null);
            }
        })();
        return () => { cancelado = true; };
    }, [formTitular, formTipoId, effectiveId]);

    // Salvar apontamentos locais no servidor após criar certidão
    const salvarApontamentosLocais = async (novaCertidaoId: number) => {
        for (const apontamento of apontamentosLocais) {
            try {
                await fetch(`${API_URL}/empresa/certidoes/${novaCertidaoId}/apontamentos`, {
                    method: 'POST',
                    headers: {
                        'Authorization': `Bearer ${getToken()}`,
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({
                        nome: apontamento.nome,
                        descricao_apontamento: apontamento.descricao_apontamento,
                        gravidade: apontamento.gravidade,
                    }),
                });
            } catch (error) {
                console.error('Erro ao salvar apontamento:', error);
            }
        }
    };

    const handleSave = async () => {
        if (!formNome.trim()) {
            toast.error('Nome da certidão é obrigatório');
            return;
        }

        // Validar datas antes de salvar (validity API + validação manual para ano bissexto)
        const emissaoInvalid = dataEmissaoRef.current && !dataEmissaoRef.current.validity.valid;
        const vencimentoInvalid = dataVencimentoRef.current && !dataVencimentoRef.current.validity.valid;

        if (emissaoInvalid || (formDataEmissao && !isValidDate(formDataEmissao))) {
            setErroDataEmissao('Esta data não existe!');
            toast.error('Data de emissão inválida! Verifique o dia/mês.');
            return;
        }
        if (vencimentoInvalid || (formDataVencimento && !isValidDate(formDataVencimento))) {
            setErroDataVencimento('Esta data não existe!');
            toast.error('Data de vencimento inválida! Verifique o dia/mês.');
            return;
        }

        setSaving(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const url = certidaoId
                ? `${API_URL}/empresa/certidoes/${certidaoId}`
                : `${API_URL}/empresa/certidoes`;

            const body = {
                nome: formNome,
                categoria_id: formTipoId,
                categoria: formCategoria || null,
                resultado: formResultado,
                orgao_emissor: formOrgaoEmissor || null,
                nome_envolvidos: formNomeEnvolvidos || null,
                parte_id: parteIdDaSelecao(formTitular),
                data_emissao: formDataEmissao || null,
                data_vencimento: formDataVencimento || null,
                certidao_ativa_monitoramento: formMonitoramento,
                possui_apontamentos_pendencias: formPossuiApontamentos || apontamentosLocais.length > 0,
                ativa: formAtiva,
                empresa_id: empresaAtiva.id,
            };

            const response = await fetch(url, {
                method: certidaoId ? 'PUT' : 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify(body),
            });

            const data = await response.json();

            if (response.ok) {
                const newId = data.certidao?.id;
                if (newId) setCreatedId(newId);
                if (data.certidao && typeof data.certidao.vencimento_estimado !== 'undefined') {
                    setVencimentoEstimado(Boolean(data.certidao.vencimento_estimado));
                    if (data.certidao.data_vencimento) setFormDataVencimento(data.certidao.data_vencimento.split('T')[0]);
                }

                // Se criando e tem apontamentos locais, salvar no servidor
                if (!certidaoId && newId && apontamentosLocais.length > 0) {
                    await salvarApontamentosLocais(newId);
                }

                // Se criando e tem arquivo pendente, fazer upload
                if (!certidaoId && newId && pendingFile) {
                    await uploadFileToServer(pendingFile, newId);
                }

                toast.success(data.message || (certidaoId ? 'Certidão atualizada!' : 'Certidão criada!'));
                setTimeout(() => {
                    if (!certidaoId && newId && onCriar) {
                        onCriar(newId);
                    } else {
                        onSalvar();
                    }
                }, 1000);
            } else {
                toast.error(data.message || 'Erro ao salvar certidão');
            }
        } catch (error) {
            console.error('Erro ao salvar certidão:', error);
            toast.error('Erro de conexão');
        } finally {
            setSaving(false);
        }
    };

    const uploadFileToServer = async (file: File, targetCertidaoId: number) => {
        setUploadingAnexo(true);
        try {
            const formData = new FormData();
            formData.append('arquivo', file);

            const response = await fetch(`${API_URL}/empresa/certidoes/${targetCertidaoId}/upload-anexo`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                },
                body: formData,
            });

            const data = await response.json();

            if (response.ok) {
                setFormAnexo(data.url);
                setPendingFile(null);
                toast.success('Anexo enviado com sucesso!');
            } else {
                toast.error(data.message || 'Erro ao enviar anexo');
            }
        } catch (error) {
            console.error('Erro ao enviar anexo:', error);
            toast.error('Erro ao enviar anexo');
        } finally {
            setUploadingAnexo(false);
        }
    };

    const handleFileUpload = async (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file) return;

        if (file.size > 100 * 1024 * 1024) {
            toast.error('Arquivo muito grande. Máximo: 100MB');
            if (fileInputRef.current) fileInputRef.current.value = '';
            return;
        }

        const allowedTypes = ['application/pdf', 'image/jpeg', 'image/png', 'image/jpg'];
        if (!allowedTypes.includes(file.type)) {
            toast.error('Tipo de arquivo inválido. Use PDF, JPG ou PNG');
            if (fileInputRef.current) fileInputRef.current.value = '';
            return;
        }

        if (!certidaoId && !createdId) {
            // Store file locally, upload after save
            setPendingFile(file);
            toast.success('Arquivo selecionado! Será enviado ao salvar.');
            if (fileInputRef.current) fileInputRef.current.value = '';
            // Show AI modal immediately
            setShowAiModal(true);
            return;
        }

        await uploadFileToServer(file, (certidaoId || createdId)!);
        if (fileInputRef.current) fileInputRef.current.value = '';
    };

    const handleRemoveAnexo = async () => {
        if (!certidaoId) return;

        try {
            const response = await fetch(`${API_URL}/empresa/certidoes/${certidaoId}/remove-anexo`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            const data = await response.json();

            if (response.ok) {
                setFormAnexo('');
                toast.success('Anexo removido com sucesso!');
            } else {
                toast.error(data.message || 'Erro ao remover anexo');
            }
        } catch (error) {
            console.error('Erro ao remover anexo:', error);
            toast.error('Erro de conexão');
        }
    };

    // ========== ANÁLISE COM IA ==========

    /**
     * `titularSelecaoDeExtracao` devolve `null` tanto para "sem titular" quanto
     * é o valor inicial do form — então, ao contrário do lote (que sempre
     * aplica o resultado), aqui só sobrescrevemos o titular já escolhido
     * quando a IA de fato leu um nome.
     */
    const titularSelecaoDaIa = (d: any): TitularSelecao | undefined =>
        d?.titular?.nome ? titularSelecaoDeExtracao(d.titular) : undefined;

    const handleAiAnalyzeForId = async (targetId: number) => {
        setAiAnalyzing(true);
        setShowAiModal(false);

        try {
            const response = await fetch(`${API_URL}/empresa/certidoes/${targetId}/analisar-ia`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            const data = await response.json();

            if (data.success && data.dados) {
                const d = data.dados;
                if (d.nome) setFormNome(d.nome);
                if (d.orgao_emissor) setFormOrgaoEmissor(d.orgao_emissor);
                if (d.nome_envolvidos) setFormNomeEnvolvidos(d.nome_envolvidos);
                const titularIa = titularSelecaoDaIa(d);
                if (titularIa !== undefined) setFormTitular(titularIa);
                if (d.data_emissao) setFormDataEmissao(d.data_emissao);
                if (d.data_vencimento) setFormDataVencimento(d.data_vencimento);
                if (d.vencimento_estimado !== undefined) setVencimentoEstimado(Boolean(d.vencimento_estimado));
                if (d.possui_apontamentos !== undefined) setFormPossuiApontamentos(d.possui_apontamentos);
                const tipoIdIa = d.tipo_id ?? d.categoria_id ?? null;
                if (tipoIdIa) { setFormTipoId(tipoIdIa); setFormCategoria(categorias.find(c => c.id === tipoIdIa)?.nome || d.categoria_sugerida || ''); }
                else if (d.categoria_sugerida) setFormCategoria(d.categoria_sugerida);
                if (d.resultado) setFormResultado(d.resultado as Resultado);

                // Add apontamentos
                if (d.apontamentos && d.apontamentos.length > 0) {
                    // Save directly to server
                    for (const apt of d.apontamentos) {
                        try {
                            await fetch(`${API_URL}/empresa/certidoes/${targetId}/apontamentos`, {
                                method: 'POST',
                                headers: {
                                    'Authorization': `Bearer ${getToken()}`,
                                    'Content-Type': 'application/json',
                                },
                                body: JSON.stringify({
                                    nome: apt.nome,
                                    descricao_apontamento: apt.descricao_apontamento || null,
                                    gravidade: apt.gravidade || 'leve',
                                }),
                            });
                        } catch (err) {
                            console.error('Erro ao salvar apontamento da IA:', err);
                        }
                    }
                    // Reload apontamentos
                    const aptResp = await fetch(`${API_URL}/empresa/certidoes/${targetId}/apontamentos`, {
                        headers: { 'Authorization': `Bearer ${getToken()}` },
                    });
                    if (aptResp.ok) {
                        const aptData = await aptResp.json();
                        setApontamentos(aptData.data || aptData || []);
                    }
                }

                setAiResult(d);
                toast.success('Campos preenchidos pela IA! Revise as informações.');
            } else {
                avisarErroIa(data, 'Erro ao analisar documento');
            }
        } catch (error) {
            console.error('Erro AI:', error);
            toast.error('Erro ao comunicar com o serviço de IA');
        } finally {
            setAiAnalyzing(false);
        }
    };

    const handleAiAnalyze = async () => {
        if (!effectiveId) return;
        await handleAiAnalyzeForId(effectiveId);
    };

    const handleAiAnalyzeFile = async () => {
        if (!pendingFile) return;
        setAiAnalyzing(true);
        setShowAiModal(false);

        try {
            const formData = new FormData();
            formData.append('arquivo', pendingFile);

            const response = await fetch(`${API_URL}/empresa/certidoes/analisar-arquivo-ia`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                },
                body: formData,
            });

            const data = await response.json();

            if (data.success && data.dados) {
                const d = data.dados;
                if (d.nome) setFormNome(d.nome);
                if (d.orgao_emissor) setFormOrgaoEmissor(d.orgao_emissor);
                if (d.nome_envolvidos) setFormNomeEnvolvidos(d.nome_envolvidos);
                const titularIaArquivo = titularSelecaoDaIa(d);
                if (titularIaArquivo !== undefined) setFormTitular(titularIaArquivo);
                if (d.data_emissao) setFormDataEmissao(d.data_emissao);
                if (d.data_vencimento) setFormDataVencimento(d.data_vencimento);
                if (d.vencimento_estimado !== undefined) setVencimentoEstimado(Boolean(d.vencimento_estimado));
                if (d.possui_apontamentos !== undefined) setFormPossuiApontamentos(d.possui_apontamentos);
                const tipoIdIaArquivo = d.tipo_id ?? d.categoria_id ?? null;
                if (tipoIdIaArquivo) { setFormTipoId(tipoIdIaArquivo); setFormCategoria(categorias.find(c => c.id === tipoIdIaArquivo)?.nome || d.categoria_sugerida || ''); }
                else if (d.categoria_sugerida) setFormCategoria(d.categoria_sugerida);
                if (d.resultado) setFormResultado(d.resultado as Resultado);

                if (d.apontamentos && d.apontamentos.length > 0) {
                    const novos: ApontamentoLocal[] = d.apontamentos.map((apt: any, i: number) => ({
                        tempId: `ai_${Date.now()}_${i}`,
                        nome: apt.nome,
                        descricao_apontamento: apt.descricao_apontamento || null,
                        gravidade: apt.gravidade || 'leve',
                    }));
                    setApontamentosLocais(prev => [...prev, ...novos]);
                }

                toast.success('Campos preenchidos pela IA! Revise e salve.');
            } else {
                avisarErroIa(data, 'Erro ao analisar documento');
            }
        } catch (error) {
            console.error('Erro AI:', error);
            toast.error('Erro ao comunicar com o serviço de IA');
        } finally {
            setAiAnalyzing(false);
        }
    };

    // Navigate away after creation (used when AI modal is shown post-create)
    const navigateAfterCreate = () => {
        if (createdId && !certidaoId) {
            if (onCriar) {
                onCriar(createdId);
            } else {
                onSalvar();
            }
        }
    };

    // ========== APONTAMENTOS ==========

    const handleAddApontamento = async () => {
        if (!novoApontamentoNome.trim()) {
            toast.error('Nome do apontamento é obrigatório');
            return;
        }

        // Se ainda não tem certidaoId, adicionar localmente
        if (!certidaoId) {
            const novoLocal: ApontamentoLocal = {
                tempId: `temp_${Date.now()}`,
                nome: novoApontamentoNome,
                descricao_apontamento: novoApontamentoDescricao || null,
                gravidade: novoApontamentoGravidade,
            };
            setApontamentosLocais([...apontamentosLocais, novoLocal]);
            setNovoApontamentoNome('');
            setNovoApontamentoDescricao('');
            setNovoApontamentoGravidade('leve');
            toast.success('Apontamento adicionado! Será salvo junto com a certidão.');
            return;
        }

        // Se tem certidaoId, salvar direto no servidor
        setSavingApontamento(true);
        try {
            const response = await fetch(`${API_URL}/empresa/certidoes/${certidaoId}/apontamentos`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({
                    nome: novoApontamentoNome,
                    descricao_apontamento: novoApontamentoDescricao || null,
                    gravidade: novoApontamentoGravidade,
                }),
            });

            const data = await response.json();

            if (response.ok) {
                setApontamentos([...apontamentos, data.apontamento]);
                setNovoApontamentoNome('');
                setNovoApontamentoDescricao('');
                setNovoApontamentoGravidade('leve');
                toast.success('Apontamento adicionado!');
            } else {
                toast.error(data.message || 'Erro ao adicionar apontamento');
            }
        } catch (error) {
            console.error('Erro ao adicionar apontamento:', error);
            toast.error('Erro de conexão');
        } finally {
            setSavingApontamento(false);
        }
    };

    // Editar apontamento local
    const handleEditApontamentoLocal = (apontamento: ApontamentoLocal) => {
        setEditingApontamentoLocal(apontamento.tempId);
        setEditNome(apontamento.nome);
        setEditDescricao(apontamento.descricao_apontamento || '');
        setEditGravidade(apontamento.gravidade || 'leve');
    };

    const handleSaveEditApontamentoLocal = (tempId: string) => {
        if (!editNome.trim()) {
            toast.error('Nome do apontamento é obrigatório');
            return;
        }
        setApontamentosLocais(apontamentosLocais.map(a =>
            a.tempId === tempId ? { ...a, nome: editNome, descricao_apontamento: editDescricao || null, gravidade: editGravidade } : a
        ));
        setEditingApontamentoLocal(null);
        toast.success('Apontamento atualizado!');
    };

    const handleDeleteApontamentoLocal = (tempId: string) => {
        setApontamentosLocais(apontamentosLocais.filter(a => a.tempId !== tempId));
        toast.success('Apontamento removido!');
    };

    const handleEditApontamento = (apontamento: Apontamento) => {
        setEditingApontamento(apontamento.id);
        setEditNome(apontamento.nome);
        setEditDescricao(apontamento.descricao_apontamento || '');
        setEditGravidade(apontamento.gravidade || 'leve');
    };

    const handleSaveEditApontamento = async (apontamentoId: number) => {
        if (!editNome.trim()) {
            toast.error('Nome do apontamento é obrigatório');
            return;
        }

        setSavingApontamento(true);
        try {
            const response = await fetch(`${API_URL}/empresa/certidoes/${certidaoId}/apontamentos/${apontamentoId}`, {
                method: 'PUT',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({
                    nome: editNome,
                    descricao_apontamento: editDescricao || null,
                    gravidade: editGravidade,
                }),
            });

            const data = await response.json();

            if (response.ok) {
                setApontamentos(apontamentos.map(a =>
                    a.id === apontamentoId ? { ...a, nome: editNome, descricao_apontamento: editDescricao || null } : a
                ));
                setEditingApontamento(null);
                toast.success('Apontamento atualizado!');
            } else {
                toast.error(data.message || 'Erro ao atualizar apontamento');
            }
        } catch (error) {
            console.error('Erro ao atualizar apontamento:', error);
            toast.error('Erro de conexão');
        } finally {
            setSavingApontamento(false);
        }
    };

    const handleDeleteApontamento = async (apontamentoId: number) => {
        if (!confirm('Tem certeza que deseja excluir este apontamento?')) return;

        try {
            const response = await fetch(`${API_URL}/empresa/certidoes/${certidaoId}/apontamentos/${apontamentoId}`, {
                method: 'DELETE',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            const data = await response.json();

            if (response.ok) {
                setApontamentos(apontamentos.filter(a => a.id !== apontamentoId));
                toast.success('Apontamento excluído!');
            } else {
                toast.error(data.message || 'Erro ao excluir apontamento');
            }
        } catch (error) {
            console.error('Erro ao excluir apontamento:', error);
            toast.error('Erro de conexão');
        }
    };

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-primary" />
            </div>
        );
    }

    // C1/C2 — tipos cadastrais (Comprovante CNPJ, Simplificada, Específica da
    // Junta) não têm negativa/positiva: esconde o seletor de resultado em vez
    // de deixar o usuário escolher algo que não existe pra esse tipo.
    const tipoSelecionado = categorias.find(c => c.id === formTipoId);
    const ocultarResultado = esferaSemResultado(tipoSelecionado?.esfera);

    const gravidadePicker = (current: Gravidade, onPick: (g: Gravidade) => void) => (
        <div className="flex gap-2">
            {(['leve', 'medio', 'grave'] as Gravidade[]).map(g => (
                <button
                    key={g}
                    type="button"
                    onClick={() => onPick(g)}
                    className={cn(
                        'rounded-lg border px-3 py-1.5 text-xs font-semibold transition-all',
                        current === g
                            ? `${GRAVIDADE_CONFIG[g].bg} ${GRAVIDADE_CONFIG[g].color} ${GRAVIDADE_CONFIG[g].border} ring-2 ring-offset-1 ring-current`
                            : 'border-border bg-muted text-muted-foreground hover:bg-muted/70'
                    )}
                >
                    {GRAVIDADE_CONFIG[g].label}
                </button>
            ))}
        </div>
    );

    return (
        <div className="space-y-6">
            {/* Hidden file input */}
            <input
                ref={fileInputRef}
                type="file"
                accept=".pdf,.jpg,.jpeg,.png"
                onChange={handleFileUpload}
                className="hidden"
            />

            {/* Header */}
            <PageHeader
                level="section"
                onBack={onVoltar}
                title={certidaoId ? 'Editar Certidão' : 'Nova Certidão'}
                description={certidaoId ? 'Atualize as informações' : 'Cadastre uma nova certidão'}
            />

            {/* Form */}
            <Card className="shadow-none">
                <CardContent className="space-y-6 p-6">
                    {/* Nome e Categoria */}
                    <div className="grid gap-4 md:grid-cols-2">
                        <div className="space-y-2">
                            <Label>Nome da Certidão *</Label>
                            <Input
                                type="text"
                                value={formNome}
                                onChange={e => setFormNome(e.target.value)}
                                placeholder="Ex: Certidão Negativa de Débitos"
                                className="h-11"
                            />
                        </div>
                        <div ref={categoriaRef} className="relative space-y-2">
                            <Label>Tipo</Label>
                            <div
                                className={cn(
                                    'flex h-11 w-full cursor-pointer items-center gap-2 rounded-md border px-3 text-sm transition-all',
                                    categoriaDropdownOpen ? 'border-primary ring-[3px] ring-primary/20' : 'border-input hover:border-foreground/30'
                                )}
                                onClick={() => setCategoriaDropdownOpen(!categoriaDropdownOpen)}
                            >
                                <span className={cn('flex-1', formCategoria ? '' : 'text-muted-foreground')}>
                                    {formCategoria || 'Selecione um tipo...'}
                                </span>
                                {formCategoria && (
                                    <button
                                        type="button"
                                        onClick={(e) => { e.stopPropagation(); setFormCategoria(''); setFormTipoId(null); }}
                                        className="rounded-full p-0.5 transition-colors hover:bg-muted"
                                    >
                                        <X size={14} className="text-muted-foreground" />
                                    </button>
                                )}
                                <ChevronDown size={16} className={cn('text-muted-foreground transition-transform', categoriaDropdownOpen && 'rotate-180')} />
                            </div>

                            {categoriaDropdownOpen && (
                                <div className="absolute top-full left-0 right-0 z-50 mt-1 overflow-hidden rounded-lg border border-border bg-card shadow-xl">
                                    <div className="border-b border-border p-2">
                                        <div className="flex items-center gap-2 rounded-lg bg-muted px-3 py-2">
                                            <Search size={14} className="text-muted-foreground" />
                                            <input
                                                type="text"
                                                value={categoriaSearch}
                                                onChange={e => setCategoriaSearch(e.target.value)}
                                                className="flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                                                placeholder="Buscar tipo..."
                                                autoFocus
                                                onClick={e => e.stopPropagation()}
                                            />
                                        </div>
                                    </div>
                                    <div className="max-h-48 overflow-y-auto">
                                        {categoriasLoading ? (
                                            <div className="flex items-center justify-center py-4">
                                                <Loader2 size={16} className="animate-spin text-muted-foreground" />
                                            </div>
                                        ) : (
                                            <>
                                                {categorias
                                                    .filter(c => c.nome.toLowerCase().includes(categoriaSearch.toLowerCase()))
                                                    .map(cat => (
                                                        <button
                                                            key={cat.id}
                                                            type="button"
                                                            onClick={() => {
                                                                setFormCategoria(cat.nome);
                                                                setFormTipoId(cat.id);
                                                                setCategoriaSearch('');
                                                                setCategoriaDropdownOpen(false);
                                                            }}
                                                            className={cn(
                                                                'w-full px-4 py-2.5 text-left text-sm transition-colors',
                                                                formCategoria === cat.nome ? 'bg-primary/10 font-semibold text-primary' : 'text-foreground hover:bg-muted'
                                                            )}
                                                        >
                                                            {cat.nome}
                                                        </button>
                                                    ))}
                                                {categorias.filter(c => c.nome.toLowerCase().includes(categoriaSearch.toLowerCase())).length === 0 && !categoriaSearch && (
                                                    <div className="px-4 py-3 text-center text-sm text-muted-foreground">Nenhum tipo cadastrado</div>
                                                )}
                                                {categoriaSearch && categorias.filter(c => c.nome.toLowerCase().includes(categoriaSearch.toLowerCase())).length === 0 && (
                                                    <div className="px-4 py-2 text-center text-sm text-muted-foreground">Nenhum resultado</div>
                                                )}
                                            </>
                                        )}
                                    </div>
                                    {categoriaSearch.trim() && !categorias.some(c => c.nome.toLowerCase() === categoriaSearch.toLowerCase()) && (
                                        <div className="border-t border-border p-2">
                                            <button
                                                type="button"
                                                onClick={() => criarCategoriaInline(categoriaSearch.trim())}
                                                disabled={creatingCategoria}
                                                className="flex w-full items-center gap-2 rounded-lg px-4 py-2.5 text-sm font-semibold text-primary transition-colors hover:bg-primary/5 disabled:opacity-50"
                                            >
                                                {creatingCategoria ? <Loader2 size={14} className="animate-spin" /> : <Plus size={14} />}
                                                Criar "{categoriaSearch.trim()}"
                                            </button>
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>
                    </div>

                    {/* C3 — aviso de que salvar vai substituir a certidão vigente */}
                    {avisoSubstituicao && (
                        <div className="flex items-start gap-2 rounded-lg border border-info/30 bg-info/10 px-3 py-2.5 text-xs text-info">
                            <Info size={14} className="mt-0.5 shrink-0" />
                            <span>
                                Já existe uma certidão vigente deste tipo para este titular
                                {avisoSubstituicao.dataEmissao ? ` (emitida em ${new Date(avisoSubstituicao.dataEmissao).toLocaleDateString('pt-BR')})` : ''}.
                                Ao salvar, ela será arquivada e esta passa a ser a vigente — nada é apagado.
                            </span>
                        </div>
                    )}

                    {/* C2 — resultado da certidão (positiva conta como pendência, mesmo com todas as datas em dia).
                        Tipos cadastrais não têm negativa/positiva — o seletor some, em vez de oferecer uma escolha sem sentido. */}
                    {!ocultarResultado && (
                        <div className="space-y-2">
                            <Label>Resultado</Label>
                            <div className="flex flex-wrap gap-2">
                                {(Object.keys(RESULTADO_LABELS) as Resultado[]).map(r => (
                                    <button
                                        key={r}
                                        type="button"
                                        onClick={() => setFormResultado(r)}
                                        className={cn(
                                            'rounded-lg border px-3 py-1.5 text-xs font-semibold transition-all',
                                            formResultado === r
                                                ? `${RESULTADO_TONE[r].bg} ${RESULTADO_TONE[r].color} ${RESULTADO_TONE[r].border} ring-2 ring-offset-1 ring-current`
                                                : 'border-border bg-muted text-muted-foreground hover:bg-muted/70'
                                        )}
                                    >
                                        {RESULTADO_LABELS[r]}
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}

                    {/* Órgão Emissor e Titular */}
                    <div className="grid gap-4 md:grid-cols-2">
                        <div className="space-y-2">
                            <Label>Órgão Emissor</Label>
                            <Input
                                type="text"
                                value={formOrgaoEmissor}
                                onChange={e => setFormOrgaoEmissor(e.target.value)}
                                placeholder="Ex: Receita Federal, Prefeitura Municipal..."
                                className="h-11"
                            />
                        </div>
                        {/* Titular (D1): a quem a certidão se refere — uma Parte
                            da empresa, nunca texto livre. É o que o filtro e o
                            relatório por empresa passam a usar. */}
                        <SeletorTitular
                            valor={formTitular}
                            onChange={setFormTitular}
                            getToken={getToken}
                            apiUrl={API_URL}
                            criarNaHora
                            ajuda="Pessoa ou empresa a quem a certidão se refere. Preenchido pela IA quando possível."
                        />
                    </div>

                    {/* Texto lido do documento (D1/D3): nome_envolvidos bruto,
                        só leitura — usado para auditoria, nunca mais para
                        filtrar. Colapsado por padrão para não competir com o
                        campo Titular, que é o que importa no dia a dia. */}
                    <div className="rounded-lg border border-border">
                        <button
                            type="button"
                            onClick={() => setMostrarTextoLido(v => !v)}
                            className="flex w-full items-center justify-between gap-2 px-4 py-2.5 text-left text-sm font-medium text-muted-foreground hover:bg-muted/50"
                        >
                            <span className="flex items-center gap-2">
                                {mostrarTextoLido ? <ChevronDown size={14} /> : <ChevronRight size={14} />}
                                Texto lido do documento
                                <span className="text-[10px] font-normal uppercase tracking-wide text-muted-foreground/70">só leitura · auditoria</span>
                            </span>
                        </button>
                        {mostrarTextoLido && (
                            <div className="space-y-2 border-t border-border p-4">
                                <Textarea
                                    value={formNomeEnvolvidos}
                                    readOnly
                                    rows={2}
                                    className="cursor-text bg-muted/30"
                                    placeholder="Nada lido do documento ainda."
                                />
                                <p className="flex items-start gap-1.5 text-[10px] text-muted-foreground">
                                    <Info size={12} className="mt-0.5 shrink-0" />
                                    Registro bruto extraído pela IA (titular + outros envolvidos). Não é usado em filtros ou relatórios — use o campo Titular acima.
                                </p>
                            </div>
                        )}
                    </div>

                    {/* Datas */}
                    <div className="grid gap-4 md:grid-cols-2">
                        <div className="space-y-2">
                            <Label>Data de Emissão</Label>
                            <input
                                ref={dataEmissaoRef}
                                type="date"
                                value={formDataEmissao}
                                onChange={e => handleDataEmissaoChange(e.target.value)}
                                onBlur={handleDataEmissaoBlur}
                                className={cn(
                                    'h-11 w-full rounded-md border bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50',
                                    erroDataEmissao ? 'border-destructive bg-destructive/5' : 'border-input focus-visible:border-ring'
                                )}
                            />
                            {erroDataEmissao && (
                                <p className="flex items-center gap-1 text-xs font-medium text-destructive">
                                    ⚠️ {erroDataEmissao}
                                </p>
                            )}
                        </div>
                        <div className="space-y-2">
                            <Label className="flex items-center gap-2">
                                Data de Vencimento
                                {vencimentoEstimado && formDataVencimento && (
                                    <Badge variant="outline" className="border-border bg-muted text-[9px] font-semibold uppercase text-muted-foreground">
                                        estimado
                                    </Badge>
                                )}
                            </Label>
                            <input
                                ref={dataVencimentoRef}
                                type="date"
                                value={formDataVencimento}
                                onChange={e => handleDataVencimentoChange(e.target.value)}
                                onBlur={handleDataVencimentoBlur}
                                min={formDataEmissao}
                                className={cn(
                                    'h-11 w-full rounded-md border bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50',
                                    erroDataVencimento ? 'border-destructive bg-destructive/5' : 'border-input focus-visible:border-ring'
                                )}
                            />
                            {erroDataVencimento && (
                                <p className="flex items-center gap-1 text-xs font-medium text-destructive">
                                    ⚠️ {erroDataVencimento}
                                </p>
                            )}
                            {!erroDataVencimento && !formDataVencimento && (
                                <p className="flex items-start gap-1 text-[10px] text-muted-foreground">
                                    <Info size={12} className="mt-0.5 shrink-0" />
                                    Se ficar em branco, vence 30 dias após a emissão.
                                </p>
                            )}
                        </div>
                    </div>

                    {/* Flags */}
                    <label className="flex cursor-pointer items-center gap-3 rounded-lg border border-border p-3 transition-colors hover:bg-muted">
                        <input
                            type="checkbox"
                            checked={formAtiva}
                            onChange={e => setFormAtiva(e.target.checked)}
                            className="size-4 rounded border-border text-primary focus:ring-primary"
                        />
                        <div>
                            <span className="text-sm font-semibold">Ativa</span>
                            <p className="text-xs text-muted-foreground">Certidão ativa</p>
                        </div>
                    </label>

                    {/* Anexo */}
                    <div className="rounded-lg border border-border bg-muted/30 p-4">
                        <Label className="mb-3 block">Anexo da Certidão</Label>

                        {formAnexo ? (
                            <div className="flex items-center gap-3">
                                <div className="flex flex-1 items-center gap-2 rounded-lg border border-border bg-card px-4 py-3">
                                    <File size={18} className="text-primary" />
                                    <span className="flex-1 truncate text-sm text-muted-foreground">Documento anexado</span>
                                    <button
                                        type="button"
                                        onClick={() => setVisualizadorAberto(true)}
                                        className="flex items-center gap-1 text-sm font-medium text-primary hover:underline"
                                    >
                                        <Eye size={14} />
                                        Visualizar
                                    </button>
                                    <a href={formAnexo} download className="flex items-center gap-1 text-sm font-medium text-primary hover:underline">
                                        <Upload size={14} className="rotate-180" />
                                        Baixar
                                    </a>
                                </div>
                                <Button variant="ghost" size="icon" onClick={handleRemoveAnexo} className="text-destructive" aria-label="Remover anexo">
                                    <Trash2 size={16} />
                                </Button>
                            </div>
                        ) : pendingFile ? (
                            <div className="flex w-full items-center justify-between rounded-lg border-2 border-dashed border-success/40 bg-success/10 px-4 py-3">
                                <div className="flex min-w-0 items-center gap-2">
                                    <File size={18} className="shrink-0 text-success" />
                                    <span className="truncate text-sm font-medium text-success">{pendingFile.name}</span>
                                    <span className="shrink-0 text-xs text-success/80">({(pendingFile.size / 1024).toFixed(0)} KB)</span>
                                </div>
                                <Button variant="ghost" size="icon" onClick={() => setPendingFile(null)} className="size-8 shrink-0 text-destructive" aria-label="Remover arquivo">
                                    <Trash2 size={16} />
                                </Button>
                            </div>
                        ) : (
                            <button
                                type="button"
                                onClick={() => fileInputRef.current?.click()}
                                disabled={uploadingAnexo}
                                className="flex w-full items-center justify-center gap-2 rounded-lg border-2 border-dashed border-border px-4 py-4 text-muted-foreground transition-all hover:border-primary hover:bg-primary/5 hover:text-primary disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                {uploadingAnexo ? <Loader2 size={20} className="animate-spin" /> : <Upload size={20} />}
                                <span className="text-sm font-medium">Clique para enviar (PDF, JPG, PNG)</span>
                            </button>
                        )}
                    </div>

                    {/* Seção Apontamentos / Pendências */}
                    <div className="mt-6 border-t border-border pt-6">
                        <div className="mb-4 flex items-center justify-between">
                            <div className="flex items-center gap-2">
                                <AlertCircle size={18} className="text-warning" />
                                <h3 className="text-base font-semibold">Apontamentos / Pendências</h3>
                            </div>
                            <label className="flex cursor-pointer items-center gap-2 rounded-lg p-2 transition-colors hover:bg-warning/10">
                                <input
                                    type="checkbox"
                                    checked={formPossuiApontamentos || apontamentosLocais.length > 0 || apontamentos.length > 0}
                                    onChange={e => setFormPossuiApontamentos(e.target.checked)}
                                    className="size-4 rounded border-border text-warning focus:ring-warning"
                                />
                                <span className="text-sm font-semibold text-warning">Possui apontamentos</span>
                            </label>
                        </div>

                        {/* Só mostra lista e formulário se checkbox marcado */}
                        {(formPossuiApontamentos || apontamentosLocais.length > 0 || apontamentos.length > 0) && (
                            <div className="mt-4 space-y-4">
                                {/* Lista de apontamentos locais (durante criação) */}
                                {!certidaoId && apontamentosLocais.length > 0 && (
                                    <div className="space-y-3">
                                        {apontamentosLocais.map(apontamento => (
                                            <div key={apontamento.tempId} className="rounded-lg border border-warning/30 bg-warning/5 p-4">
                                                {editingApontamentoLocal === apontamento.tempId ? (
                                                    <div className="space-y-3">
                                                        <Input
                                                            type="text"
                                                            value={editNome}
                                                            onChange={e => setEditNome(e.target.value)}
                                                            placeholder="Nome do apontamento"
                                                        />
                                                        <Textarea
                                                            value={editDescricao}
                                                            onChange={e => setEditDescricao(e.target.value)}
                                                            placeholder="Descrição (opcional)"
                                                            rows={2}
                                                        />
                                                        <div className="space-y-1">
                                                            <Label className="text-xs">Gravidade</Label>
                                                            {gravidadePicker(editGravidade, setEditGravidade)}
                                                        </div>
                                                        <div className="flex gap-2">
                                                            <Button size="sm" onClick={() => handleSaveEditApontamentoLocal(apontamento.tempId)}>
                                                                <Save size={14} /> Salvar
                                                            </Button>
                                                            <Button size="sm" variant="ghost" onClick={() => setEditingApontamentoLocal(null)}>
                                                                Cancelar
                                                            </Button>
                                                        </div>
                                                    </div>
                                                ) : (
                                                    <div className="flex items-start justify-between">
                                                        <div>
                                                            <div className="flex items-center gap-2">
                                                                <p className="font-semibold">{apontamento.nome}</p>
                                                                <span className={cn('rounded border px-2 py-0.5 text-[10px] font-semibold', GRAVIDADE_CONFIG[apontamento.gravidade || 'leve'].bg, GRAVIDADE_CONFIG[apontamento.gravidade || 'leve'].color, GRAVIDADE_CONFIG[apontamento.gravidade || 'leve'].border)}>
                                                                    {GRAVIDADE_CONFIG[apontamento.gravidade || 'leve'].label}
                                                                </span>
                                                                <span className="rounded bg-warning/15 px-2 py-0.5 text-[10px] font-semibold text-warning">PENDENTE</span>
                                                            </div>
                                                            {apontamento.descricao_apontamento && (
                                                                <p className="mt-1 text-sm text-muted-foreground">{apontamento.descricao_apontamento}</p>
                                                            )}
                                                        </div>
                                                        <div className="flex gap-1">
                                                            <Button variant="ghost" size="icon" className="size-7 text-muted-foreground hover:text-primary" onClick={() => handleEditApontamentoLocal(apontamento)} aria-label="Editar">
                                                                <Edit2 size={14} />
                                                            </Button>
                                                            <Button variant="ghost" size="icon" className="size-7 text-muted-foreground hover:text-destructive" onClick={() => handleDeleteApontamentoLocal(apontamento.tempId)} aria-label="Excluir">
                                                                <Trash2 size={14} />
                                                            </Button>
                                                        </div>
                                                    </div>
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                )}

                                {/* Lista de apontamentos salvos (edição) */}
                                {certidaoId && apontamentos.length > 0 && (
                                    <div className="space-y-3">
                                        {apontamentos.map(apontamento => (
                                            <div key={apontamento.id} className="rounded-lg border border-warning/30 bg-warning/5 p-4">
                                                {editingApontamento === apontamento.id ? (
                                                    <div className="space-y-3">
                                                        <Input
                                                            type="text"
                                                            value={editNome}
                                                            onChange={e => setEditNome(e.target.value)}
                                                            placeholder="Nome do apontamento"
                                                        />
                                                        <Textarea
                                                            value={editDescricao}
                                                            onChange={e => setEditDescricao(e.target.value)}
                                                            placeholder="Descrição (opcional)"
                                                            rows={2}
                                                        />
                                                        <div className="space-y-1">
                                                            <Label className="text-xs">Gravidade</Label>
                                                            {gravidadePicker(editGravidade, setEditGravidade)}
                                                        </div>
                                                        <div className="flex gap-2">
                                                            <Button size="sm" disabled={savingApontamento} onClick={() => handleSaveEditApontamento(apontamento.id)}>
                                                                {savingApontamento ? <Loader2 size={14} className="animate-spin" /> : <Save size={14} />} Salvar
                                                            </Button>
                                                            <Button size="sm" variant="ghost" onClick={() => setEditingApontamento(null)}>
                                                                Cancelar
                                                            </Button>
                                                        </div>
                                                    </div>
                                                ) : (
                                                    <div className="flex items-start justify-between">
                                                        <div>
                                                            <div className="flex items-center gap-2">
                                                                <p className="font-semibold">{apontamento.nome}</p>
                                                                <span className={cn('rounded border px-2 py-0.5 text-[10px] font-semibold', GRAVIDADE_CONFIG[apontamento.gravidade || 'leve'].bg, GRAVIDADE_CONFIG[apontamento.gravidade || 'leve'].color, GRAVIDADE_CONFIG[apontamento.gravidade || 'leve'].border)}>
                                                                    {GRAVIDADE_CONFIG[apontamento.gravidade || 'leve'].label}
                                                                </span>
                                                            </div>
                                                            {apontamento.descricao_apontamento && (
                                                                <p className="mt-1 text-sm text-muted-foreground">{apontamento.descricao_apontamento}</p>
                                                            )}
                                                        </div>
                                                        <div className="flex gap-1">
                                                            <Button variant="ghost" size="icon" className="size-7 text-muted-foreground hover:text-primary" onClick={() => handleEditApontamento(apontamento)} aria-label="Editar">
                                                                <Edit2 size={14} />
                                                            </Button>
                                                            <Button variant="ghost" size="icon" className="size-7 text-muted-foreground hover:text-destructive" onClick={() => handleDeleteApontamento(apontamento.id)} aria-label="Excluir">
                                                                <Trash2 size={14} />
                                                            </Button>
                                                        </div>
                                                    </div>
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                )}

                                {/* Formulário para novo apontamento */}
                                <div className="space-y-3 rounded-lg border border-border bg-muted/30 p-4">
                                    <p className="text-sm font-semibold">Adicionar Apontamento</p>
                                    <Input
                                        type="text"
                                        value={novoApontamentoNome}
                                        onChange={e => setNovoApontamentoNome(e.target.value)}
                                        placeholder="Nome do apontamento *"
                                        className="bg-card"
                                    />
                                    <Textarea
                                        value={novoApontamentoDescricao}
                                        onChange={e => setNovoApontamentoDescricao(e.target.value)}
                                        placeholder="Descrição (opcional)"
                                        rows={2}
                                        className="bg-card"
                                    />
                                    <div className="space-y-1">
                                        <Label className="text-xs">Gravidade</Label>
                                        {gravidadePicker(novoApontamentoGravidade, setNovoApontamentoGravidade)}
                                    </div>
                                    <Button onClick={handleAddApontamento} disabled={savingApontamento || !novoApontamentoNome.trim()}>
                                        {savingApontamento ? <Loader2 size={16} className="animate-spin" /> : <Plus size={16} />}
                                        Adicionar Apontamento
                                    </Button>
                                </div>
                            </div>
                        )}
                    </div>
                </CardContent>

                {/* Footer */}
                <div className="flex justify-end gap-3 border-t border-border bg-muted/30 p-6">
                    <Button variant="ghost" onClick={onVoltar}>
                        Cancelar
                    </Button>
                    <Button onClick={handleSave} disabled={saving || !formNome.trim()}>
                        {saving && <Loader2 size={16} className="animate-spin" />}
                        {certidaoId ? 'Salvar Alterações' : 'Criar Certidão'}
                    </Button>
                </div>
            </Card>

            {/* AI Analysis Modal */}
            <Dialog open={showAiModal} onOpenChange={(open) => { if (!open) { setShowAiModal(false); setWantsAiAnalysis(false); } }}>
                <DialogContent className="ds max-w-md text-center">
                    <div className="mx-auto flex size-14 items-center justify-center rounded-2xl bg-primary/10">
                        <Sparkles size={28} className="text-primary" />
                    </div>
                    <h3 className="text-lg font-semibold">Analisar com IA?</h3>
                    <p className="text-sm text-muted-foreground">
                        Deseja que a Inteligência Artificial analise o documento e preencha automaticamente as informações da certidão?
                    </p>
                    <div className="flex gap-3">
                        <Button variant="outline" className="flex-1" onClick={() => { setShowAiModal(false); setWantsAiAnalysis(false); }}>
                            Não, obrigado
                        </Button>
                        <Button
                            className="flex-1"
                            onClick={() => {
                                if (effectiveId) {
                                    handleAiAnalyze();
                                } else if (pendingFile) {
                                    handleAiAnalyzeFile();
                                }
                            }}
                        >
                            <Bot size={16} />
                            Sim, analisar
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>

            {/* AI Analyzing Overlay */}
            {aiAnalyzing && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40">
                    <div className="mx-4 max-w-sm rounded-2xl border border-border bg-card p-8 text-center shadow-2xl">
                        <Loader2 size={40} className="mx-auto mb-4 animate-spin text-primary" />
                        <h3 className="mb-1 text-lg font-semibold">Analisando documento...</h3>
                        <p className="text-sm text-muted-foreground">A IA está lendo e extraindo as informações da certidão</p>
                    </div>
                </div>
            )}

            {/* Painel de visualização do arquivo (D6) */}
            <VisualizadorCertidao
                open={visualizadorAberto}
                onOpenChange={setVisualizadorAberto}
                certidaoId={effectiveId}
                nome={formNome}
                getToken={getToken}
                apiUrl={API_URL}
            />
        </div>
    );
};

export default CertidaoFormPage;
