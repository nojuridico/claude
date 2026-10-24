import React, { useState, useEffect, useRef } from 'react';
import { useNavigate, useParams, useLocation } from 'react-router-dom';
import { FileText, Save, Loader2, CheckCircle, X, Upload, Download, ChevronDown, ChevronUp, Info, Settings, Eye, Trash2, Users, GitCompare, Plus, Minus, RefreshCw, Code, FileCode, Sparkles, HelpCircle, MessageCircle, Send } from 'lucide-react';
import { toast } from 'sonner';
import { useHabilidade } from '../hooks/useHabilidade';
import JSZip from 'jszip';
import Select from 'react-select';
import DocumentViewer from '../components/DocumentViewer';
import AiAssistantPanel from '../components/AiAssistantPanel';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Textarea } from '../../components/ui/textarea';
import { Badge } from '../../components/ui/badge';
import { PageHeader } from '../../components/shell/PageHeader';
import { ehAncoraDeAssinatura } from '../../lib/variaveisAssinatura';
import { validarServidorOnlyOffice } from '../../lib/onlyofficeGuard';
import { cn } from '../../lib/utils';
import { avisarErroIa } from '../lib/iaErros';
import type { TipoCampoModelo } from '../../lib/modeloCampoTipos';
import {
    TIPOS_FIELD_MODELO,
    TIPOS_COM_OPCOES,
    validarOpcoesEFormula,
    camposReferenciaveis,
    aplicarResetAoTrocarTipo,
} from '../../lib/modeloCampoTipos';

interface Campo {
    variavel: string;
    label: string;
    texto_ajuda?: string | null;
    tipo: TipoCampoModelo;
    mascara: 'nenhuma' | 'cpf' | 'cnpj' | 'cep' | 'telefone' | 'celular' | 'moeda';
    tamanho: number; // Porcentagem: 25, 33, 50, 66, 75, 100
    obrigatorio: boolean;
    origem: 'avulsa' | 'sistema';
    tabela_origem: string | null;
    campo_origem: string | null;
    papel_parte: string | null;
    opcoes?: string[] | null;
    formula?: string | null;
    valor_padrao: string | null;
    ordem: number;
}

// Tipos cuja definicao nao depende de mascara de digitacao -- o formulario
// de geração (GerarDocumentoPage) renderiza esses tipos com um controle
// próprio (select/checkbox/radio/etc.) e ignora `mascara` para eles, então
// esconder o seletor de Máscara aqui evita um campo de configuração morto.
const TIPOS_SEM_MASCARA: TipoCampoModelo[] = ['select', 'multiselect', 'checkbox', 'radio', 'percentual', 'calculado'];

interface Parte {
    id: number;
    tipo: string;
    nome_fantasia: string | null;
    razao_social: string | null;
    documento: string | null;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const ModeloFormPage: React.FC = () => {
    const { id } = useParams();
    const navigate = useNavigate();
    const location = useLocation();
    const fileInputRef = useRef<HTMLInputElement>(null);
    const modeloId = id ? parseInt(id) : null;

    // Variáveis reservadas para blocos condicionais — não devem virar campos
    const VARIAVEIS_CONDICIONAIS = new Set(['se_inicio', 'se_fim']);

    const [loading, setLoading] = useState(false);
    const [salvando, setSalvando] = useState(false);
    const [activeTab, setActiveTab] = useState<'dados' | 'partes' | 'campos' | 'preview'>('dados');

    // Form fields - Tab Dados
    const [formNome, setFormNome] = useState('');
    const [formCategoria, setFormCategoria] = useState('');
    const [formDescricao, setFormDescricao] = useState('');
    const [formVersao, setFormVersao] = useState('1.0');
    const [formAtivo, setFormAtivo] = useState(true);
    const [arquivoDocx, setArquivoDocx] = useState<string | null>(null);
    const [arquivoSelecionado, setArquivoSelecionado] = useState<File | null>(null);
    const [partesLabels, setPartesLabels] = useState<Record<string, string>>({});
    const [tipoTemplate, setTipoTemplate] = useState<'docx' | 'html'>('docx');
    const [conteudoHtml, setConteudoHtml] = useState('');

    // Tab Campos
    const [campos, setCampos] = useState<Campo[]>([]);
    const [variaveisExtraidas, setVariaveisExtraidas] = useState<string[]>([]);

    // IA — sugestão automática de funções das partes
    const [sugerindoPartes, setSugerindoPartes] = useState(false);

    // IA — análise de metadados do modelo a partir do upload
    const [showIaModeloPrompt, setShowIaModeloPrompt] = useState(false);
    const [iaModeloAnalisando, setIaModeloAnalisando] = useState(false);
    const [iaModeloPreenchido, setIaModeloPreenchido] = useState(false);

    // Comparação de variáveis
    const [showComparacao, setShowComparacao] = useState(false);
    const [comparacaoData, setComparacaoData] = useState<{
        mantidos: { variavel: string; label: string }[];
        novos: { variavel: string; label: string }[];
        removidos: { variavel: string; label: string }[];
        camposPendentes: Campo[];
    } | null>(null);

    // Tab Preview - Partes disponíveis
    const [partes, setPartes] = useState<Parte[]>([]);
    const [parteSelecionadaContratante, setParteSelecionadaContratante] = useState<number | null>(null);
    const [parteSelecionadaContratado, setParteSelecionadaContratado] = useState<number | null>(null);

    // Document preview
    const [showDocPreview, setShowDocPreview] = useState(false);
    const [docPreviewHtml, setDocPreviewHtml] = useState('');
    const [docPreviewBuffer, setDocPreviewBuffer] = useState<ArrayBuffer | null>(null);
    const [docPreviewType, setDocPreviewType] = useState<'html' | 'docx'>('html');
    const [docPreviewLoading, setDocPreviewLoading] = useState(false);

    // Help Menu (Ajuda)
    const [showHelpMenu, setShowHelpMenu] = useState(false);
    const [whatsappTelefone, setWhatsappTelefone] = useState<string | null>(null);
    const [showWhatsappChat, setShowWhatsappChat] = useState(false);
    const [whatsappMessage, setWhatsappMessage] = useState('');

    // Buscar telefone WhatsApp e ocultar widget global nesta página
    useEffect(() => {
        const fetchConfig = async () => {
            try {
                const res = await fetch(`${API_URL}/configuracoes-saas`);
                if (res.ok) {
                    const data = await res.json();
                    if (data.telefone) setWhatsappTelefone(data.telefone.replace(/\D/g, ''));
                }
            } catch {}
        };
        fetchConfig();
    }, []);

    // Hook de habilidades
    const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
    const { podeAcessar, temModuloPlano } = useHabilidade(empresaAtiva?.id || null);

    const isEditing = !!modeloId;

    const enviarMensagemWhatsApp = () => {
        if (!whatsappTelefone) return;
        const texto = encodeURIComponent(whatsappMessage.trim() || 'Ola! Preciso de ajuda com modelos.');
        window.open(`https://wa.me/${whatsappTelefone}?text=${texto}`, '_blank');
        setWhatsappMessage('');
        setShowWhatsappChat(false);
    };

    const getToken = () => localStorage.getItem('empresa_token');

    // ── Editor OnlyOffice embutido inline na aba "Criar no Editor" ──
    const ONLYOFFICE_CONTAINER_ID = 'onlyoffice-inline-modelo';
    const [onlyofficeLoading, setOnlyofficeLoading] = useState(false);
    const [onlyofficeError, setOnlyofficeError] = useState<string | null>(null);
    const [onlyofficeIniciado, setOnlyofficeIniciado] = useState(false);
    const onlyofficeInstanceRef = useRef<any>(null);
    const onlyofficeScriptRef = useRef<HTMLScriptElement | null>(null);

    const carregarScriptOnlyOffice = (src: string): Promise<void> => {
        return new Promise((resolve, reject) => {
            const existing = document.querySelector(`script[src="${src}"]`);
            if (existing) { resolve(); return; }
            const script = document.createElement('script');
            script.src = src;
            script.async = true;
            script.onload = () => resolve();
            script.onerror = () => reject(new Error(`Não foi possível carregar o OnlyOffice de: ${src}`));
            document.head.appendChild(script);
            onlyofficeScriptRef.current = script;
        });
    };

    const montarOnlyOfficeInline = async (idModelo: number) => {
        try {
            const res = await fetch(`${API_URL}/empresa/modelos/${idModelo}/onlyoffice-config`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'X-Empresa-Id': empresaAtiva?.id?.toString() || '',
                },
            });
            if (!res.ok) {
                const data = await res.json().catch(() => ({}));
                throw new Error(data.message || `Erro ao carregar configuração (HTTP ${res.status})`);
            }
            const { config, serverUrl } = await res.json();
            // S22: barra a URL do editor apontando pra própria origem do app
            // — é o que causa o iframe recursivo (SPA dentro do editor).
            const erroServidor = validarServidorOnlyOffice(serverUrl);
            if (erroServidor) throw new Error(erroServidor);
            await carregarScriptOnlyOffice(`${serverUrl}/web-apps/apps/api/documents/api.js`);
            if (!(window as any).DocsAPI) {
                throw new Error('OnlyOffice não disponível. Verifique se o servidor está rodando em: ' + serverUrl);
            }
            if (onlyofficeInstanceRef.current) {
                // Destruir e recriar na mesma hora, sem o DOM assentar, pode
                // corromper a árvore do React se algo (ex: um toast) disparar
                // um re-render nesse meio-tempo. Um pequeno delay evita a corrida.
                try { onlyofficeInstanceRef.current.destroyEditor(); } catch { /* ignora */ }
                onlyofficeInstanceRef.current = null;
                await new Promise(resolve => setTimeout(resolve, 150));
            }
            onlyofficeInstanceRef.current = new (window as any).DocsAPI.DocEditor(ONLYOFFICE_CONTAINER_ID, config);
            setOnlyofficeIniciado(true);
        } catch (err: any) {
            setOnlyofficeError(err.message || 'Erro ao inicializar editor');
        }
    };

    const iniciarEditorOnlyOffice = async (overrides?: { nome?: string; html?: string }) => {
        const nomeAlvo = overrides?.nome ?? formNome;
        const htmlAlvo = overrides?.html ?? conteudoHtml;
        if (!nomeAlvo.trim()) {
            toast.error('Preencha o nome do modelo antes de continuar');
            return;
        }
        if (overrides?.nome && overrides.nome !== formNome) setFormNome(overrides.nome);
        setOnlyofficeLoading(true);
        setOnlyofficeError(null);
        try {
            let idAlvo = modeloId;

            if (!idAlvo) {
                const formData = new FormData();
                formData.append('empresa_id', empresaAtiva.id.toString());
                formData.append('nome', nomeAlvo);
                if (formCategoria) formData.append('categoria', formCategoria);
                if (formDescricao) formData.append('descricao', formDescricao);
                formData.append('versao', formVersao);
                formData.append('ativo', formAtivo ? '1' : '0');
                formData.append('partes_labels', JSON.stringify(partesLabels));
                formData.append('tipo_template', 'html');
                formData.append('conteudo_html', htmlAlvo || '<p></p>');

                const createRes = await fetch(`${API_URL}/empresa/modelos`, {
                    method: 'POST',
                    headers: {
                        'Authorization': `Bearer ${getToken()}`,
                        'X-Empresa-Id': empresaAtiva?.id?.toString() || '',
                    },
                    body: formData,
                });
                const createData = await createRes.json();
                if (!createRes.ok) {
                    toast.error(createData.message || 'Erro ao criar modelo');
                    setOnlyofficeLoading(false);
                    return;
                }
                idAlvo = createData.modelo.id;
                navigate(`/modelos/${idAlvo}`, { replace: true });
            }

            if (!arquivoDocx && idAlvo) {
                const convertRes = await fetch(`${API_URL}/empresa/modelos/${idAlvo}/converter-para-docx`, {
                    method: 'POST',
                    headers: {
                        'Authorization': `Bearer ${getToken()}`,
                        'X-Empresa-Id': empresaAtiva?.id?.toString() || '',
                    },
                });
                const convertData = await convertRes.json();
                if (!convertRes.ok) {
                    toast.error(convertData.message || 'Erro ao preparar o documento');
                    setOnlyofficeLoading(false);
                    return;
                }
                setArquivoDocx(convertData.modelo.arquivo_docx);
                setTipoTemplate('docx');
            }

            if (idAlvo) {
                await montarOnlyOfficeInline(idAlvo);
            }
        } catch (error) {
            toast.error('Erro de conexão');
        } finally {
            setOnlyofficeLoading(false);
        }
    };

    useEffect(() => {
        return () => {
            onlyofficeInstanceRef.current?.destroyEditor?.();
            onlyofficeInstanceRef.current = null;
            if (onlyofficeScriptRef.current) {
                document.head.removeChild(onlyofficeScriptRef.current);
                onlyofficeScriptRef.current = null;
            }
        };
    }, []);

    // Modelo ja tem arquivo .docx (upload direto ou convertido) — abre o editor
    // automaticamente, sem precisar clicar em nada.
    useEffect(() => {
        if (arquivoDocx && modeloId && !onlyofficeIniciado && !onlyofficeLoading && !onlyofficeError) {
            setOnlyofficeLoading(true);
            montarOnlyOfficeInline(modeloId).finally(() => setOnlyofficeLoading(false));
        }
    }, [arquivoDocx, modeloId]);

    useEffect(() => {
        if (modeloId) {
            carregarModelo();
        }
        carregarPartes();
    }, [modeloId]);

    // Ao abrir a aba "Campos", confere se o arquivo .docx (editado no OnlyOffice
    // desde a última sincronização) ganhou alguma variável nova antes de mostrar
    // a lista -- só assim uma variável digitada direto no editor aparece aqui.
    useEffect(() => {
        if (activeTab === 'campos') {
            sincronizarCamposComArquivoAtual();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [activeTab]);

    // Modelo gerado pelo Assistente de IA em outra página (sem editor de destino) —
    // o painel manda o conteúdo via navigate(..., { state: { geradoPorIa } }) e aqui
    // pré-preenchemos o editor com ele, para nunca perder o que foi gerado.
    useEffect(() => {
        if (modeloId) return;
        const geradoPorIa = (location.state as { geradoPorIa?: { html: string } } | null)?.geradoPorIa;
        if (geradoPorIa?.html) {
            setTipoTemplate('html');
            setConteudoHtml(geradoPorIa.html);
            extractAndSetCampos(geradoPorIa.html);
            navigate(location.pathname, { replace: true, state: {} });

            const nomeAuto = `Modelo gerado por IA - ${new Date().toLocaleString('pt-BR')}`;
            iniciarEditorOnlyOffice({ nome: nomeAuto, html: geradoPorIa.html });
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [modeloId]);

    const carregarModelo = async () => {
        setLoading(true);
        try {
            const response = await fetch(`${API_URL}/empresa/modelos/${modeloId}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            if (response.ok) {
                const data = await response.json();
                setFormNome(data.nome || '');
                setFormCategoria(data.categoria || '');
                setFormDescricao(data.descricao || '');
                setFormVersao(data.versao || '1.0');
                setFormAtivo(data.ativo ?? true);
                setArquivoDocx(data.arquivo_docx || null);
                setCampos(data.campos || []);
                setPartesLabels(data.partes_labels || {});
                setTipoTemplate(data.tipo_template || 'docx');
                setConteudoHtml(data.conteudo_html || '');
            } else {
                const errorData = await response.json();
                toast.error(errorData.message || 'Erro ao carregar modelo');
            }
        } catch (error) {
            console.error('Erro ao carregar modelo:', error);
            toast.error('Erro de conexão');
        } finally {
            setLoading(false);
        }
    };

    const carregarPartes = async () => {
        try {
            const response = await fetch(`${API_URL}/empresa/partes?empresa_id=${empresaAtiva.id}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setPartes(data);
            }
        } catch (error) {
            console.error('Erro ao carregar partes:', error);
        }
    };

    const handleVoltar = () => {
        navigate('/modelos');
    };

    const handleFileSelect = async (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (file) {
            if (!file.name.toLowerCase().endsWith('.docx')) {
                toast.error('Selecione um arquivo .docx');
                return;
            }
            setArquivoSelecionado(file);
            setIaModeloPreenchido(false);

            // Extrair variáveis do arquivo
            await extrairVariaveisDoArquivo(file);

            // Se a empresa tem o modulo IA, oferece analise para preencher metadados
            if (temModuloPlano('ia')) {
                setShowIaModeloPrompt(true);
            }
        }
    };

    const analisarMetadadosComIa = async () => {
        if (!arquivoSelecionado) return;
        setShowIaModeloPrompt(false);
        setIaModeloAnalisando(true);
        try {
            const formData = new FormData();
            formData.append('arquivo', arquivoSelecionado);
            const response = await fetch(`${API_URL}/empresa/modelos/analisar-metadados-ia?empresa_id=${empresaAtiva.id}`, {
                method: 'POST',
                headers: { 'Authorization': `Bearer ${getToken()}` },
                body: formData,
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                avisarErroIa(data, 'Não foi possível analisar com IA');
                return;
            }
            const dados = data.dados || {};
            let preencheu = false;
            if (dados.nome && !formNome.trim()) { setFormNome(dados.nome); preencheu = true; }
            if (dados.categoria && !formCategoria.trim()) { setFormCategoria(dados.categoria); preencheu = true; }
            if (dados.descricao && !formDescricao.trim()) { setFormDescricao(dados.descricao); preencheu = true; }
            setIaModeloPreenchido(true);
            toast.success(preencheu
                ? 'IA preencheu os campos. Revise antes de salvar.'
                : 'Os campos já estavam preenchidos. Sem alterações.');
        } catch (err) {
            console.error('Erro ao analisar com IA:', err);
            toast.error('Erro ao analisar documento com IA');
        } finally {
            setIaModeloAnalisando(false);
        }
    };

    // `silencioso`: usado na re-sincronização automática (após editar no OnlyOffice) --
    // suprime os toasts de "nenhuma variável encontrada"/"erro" e só mostra o modal de
    // comparação quando há de fato algo novo (nova variável ou variável removida), pra
    // não incomodar o usuário toda vez que abre a aba "Campos" sem ter mudado nada.
    const extrairVariaveisDoArquivo = async (file: File, opcoes?: { silencioso?: boolean }) => {
        const silencioso = opcoes?.silencioso ?? false;
        try {
            // Ler arquivo DOCX como ZIP
            const zip = new JSZip();
            const content = await zip.loadAsync(file);

            // O conteúdo principal do documento está em word/document.xml
            const documentXml = await content.file('word/document.xml')?.async('string');

            if (!documentXml) {
                if (!silencioso) toast.error('Erro ao ler o documento DOCX');
                return;
            }

            // Extrair todas as variáveis {{...}} do XML
            // O Word pode quebrar o texto em múltiplas tags, então precisamos limpar o XML primeiro
            const textoLimpo = documentXml
                .replace(/<[^>]+>/g, '') // Remove tags XML
                .replace(/&lt;/g, '<')
                .replace(/&gt;/g, '>')
                .replace(/&amp;/g, '&');

            // Encontrar todas as variáveis {{...}}
            const regex = /\{\{([^}]+)\}\}/g;
            const matches = textoLimpo.matchAll(regex);
            const variaveisSet = new Set<string>();

            for (const match of matches) {
                const v = match[1].trim();
                if (!VARIAVEIS_CONDICIONAIS.has(v)) variaveisSet.add(v);
            }

            const variaveisEncontradas = Array.from(variaveisSet);

            if (variaveisEncontradas.length === 0) {
                if (!silencioso) toast.error('Nenhuma variável {{...}} encontrada no documento');
                return;
            }

            if (!silencioso) toast.success(`${variaveisEncontradas.length} variáveis extraídas! Configure os campos na aba "Campos"`);
            setVariaveisExtraidas(variaveisEncontradas.map(v => `{{${v}}}`));

            // Auto-gerar campos baseado nas variáveis, preservando configurações existentes
            const camposExistentes = new Map(campos.map(c => [c.variavel, c]));
            let mantidos = 0;
            let novos = 0;

            const novosCampos: Campo[] = variaveisEncontradas.map((variavel, index) => {
                // Se já existe um campo configurado para esta variável, preservar
                const existente = camposExistentes.get(variavel);
                if (existente) {
                    mantidos++;
                    return { ...existente, ordem: index };
                }

                novos++;

                // Detectar variáveis de parte no formato PARTE_X_campo
                const matchParte = variavel.match(/^PARTE_(\d+)_(.+)$/i);
                const isAssinatura = ehAncoraDeAssinatura(variavel);
                const isSistema = matchParte !== null;

                let campo_origem = null;
                let papel_parte = null;

                if (matchParte) {
                    const numeroParte = matchParte[1];
                    campo_origem = matchParte[2];
                    papel_parte = `PARTE_${numeroParte}`;
                }

                // Detectar tipo e máscara baseado no nome
                let tipo: Campo['tipo'] = 'texto';
                let mascara: Campo['mascara'] = 'nenhuma';
                let tamanho = 50; // Padrão: 50%
                const varLower = variavel.toLowerCase();

                // Assinatura/rúbrica são âncoras de posicionamento, não campo pra
                // preencher — nunca aparecem na etapa "Dados" do gerar documento
                if (isAssinatura) {
                    tipo = 'assinatura';
                } else if (varLower.includes('valor') || varLower.includes('preco') || varLower.includes('total')) {
                    tipo = 'moeda';
                    mascara = 'moeda';
                    tamanho = 25;
                } else if (varLower.includes('data')) {
                    tipo = 'data';
                    tamanho = 25;
                } else if (varLower.includes('cpf')) {
                    mascara = 'cpf';
                    tamanho = 25;
                } else if (varLower.includes('cnpj')) {
                    mascara = 'cnpj';
                    tamanho = 33;
                } else if (varLower.includes('cep')) {
                    mascara = 'cep';
                    tamanho = 25;
                } else if (varLower.includes('telefone') || varLower.includes('celular') || varLower.includes('fone')) {
                    mascara = varLower.includes('celular') ? 'celular' : 'telefone';
                    tamanho = 25;
                } else if (varLower.includes('descricao') || varLower.includes('objeto') || varLower.includes('clausula')) {
                    tipo = 'textarea';
                    tamanho = 100;
                } else if (varLower.includes('endereco') || varLower.includes('logradouro')) {
                    tamanho = 75;
                }

                return {
                    variavel: variavel,
                    label: formatarLabel(variavel),
                    tipo,
                    mascara,
                    tamanho,
                    obrigatorio: !isAssinatura,
                    origem: isSistema ? 'sistema' : 'avulsa',
                    tabela_origem: isSistema ? 'partes' : null,
                    campo_origem,
                    papel_parte,
                    valor_padrao: null,
                    ordem: index,
                };
            });

            const removidos = campos.length - mantidos;

            // Se estiver editando e já tem campos, mostrar modal de comparação
            if (isEditing && campos.length > 0) {
                const variaveisNovas = new Set(variaveisEncontradas);
                const camposRemovidos = campos.filter(c => !variaveisNovas.has(c.variavel));

                // No modo silencioso (re-sincronização automática), só interrompe o
                // usuário com o modal se realmente mudou algo -- senão nem aparece.
                if (silencioso && novos === 0 && camposRemovidos.length === 0) {
                    return;
                }

                setComparacaoData({
                    mantidos: novosCampos.filter((_, i) => {
                        const v = variaveisEncontradas[i];
                        return camposExistentes.has(v);
                    }).map(c => ({ variavel: c.variavel, label: c.label })),
                    novos: novosCampos.filter((_, i) => {
                        const v = variaveisEncontradas[i];
                        return !camposExistentes.has(v);
                    }).map(c => ({ variavel: c.variavel, label: c.label })),
                    removidos: camposRemovidos.map(c => ({ variavel: c.variavel, label: c.label })),
                    camposPendentes: novosCampos,
                });
                setShowComparacao(true);
            } else {
                // Modelo novo: aplicar direto
                setCampos(novosCampos);
                if (!silencioso) setActiveTab('campos');
            }
        } catch (error) {
            console.error('Erro ao extrair variáveis:', error);
            if (!silencioso) toast.error('Erro ao processar o arquivo DOCX');
        }
    };

    // Capitaliza apenas a 1ª letra de cada palavra; preserva o restante (incl. acentos).
    // Usar regex \b\w quebra com acentos (ex.: "Contrária" virava "ContráRia").
    const titleCasePalavras = (texto: string): string => texto
        .split(' ')
        .map(w => w.length > 0 ? w.charAt(0).toUpperCase() + w.slice(1) : w)
        .join(' ');

    const formatarLabel = (variavel: string): string => {
        // Formatar variáveis PARTE_X_campo para "Parte X - Campo"
        const matchParte = variavel.match(/^PARTE_(\d+)_(.+)$/i);
        if (matchParte) {
            const campo = titleCasePalavras(matchParte[2].replace(/_/g, ' '));
            return `Parte ${matchParte[1]} - ${campo}`;
        }
        return titleCasePalavras(variavel.replace(/_/g, ' '));
    };

    const atualizarCampo = (index: number, field: keyof Campo, value: string | boolean | number | string[] | null) => {
        const novosCampos = [...campos];

        // Trocar de tipo descarta configuracao que so fazia sentido no tipo
        // anterior (opcoes/formula) — mesma regra do ModeloCamposPage.
        if (field === 'tipo') {
            novosCampos[index] = aplicarResetAoTrocarTipo(novosCampos[index], value as TipoCampoModelo);
        } else {
            novosCampos[index] = { ...novosCampos[index], [field]: value };
        }

        setCampos(novosCampos);
    };

    const atualizarOpcaoCampo = (index: number, opcaoIndex: number, valor: string) => {
        const novosCampos = [...campos];
        const opcoes = [...(novosCampos[index].opcoes || [])];
        opcoes[opcaoIndex] = valor;
        novosCampos[index] = { ...novosCampos[index], opcoes };
        setCampos(novosCampos);
    };

    const adicionarOpcaoCampo = (index: number) => {
        const novosCampos = [...campos];
        novosCampos[index] = { ...novosCampos[index], opcoes: [...(novosCampos[index].opcoes || []), ''] };
        setCampos(novosCampos);
    };

    const removerOpcaoCampo = (index: number, opcaoIndex: number) => {
        const novosCampos = [...campos];
        novosCampos[index] = { ...novosCampos[index], opcoes: (novosCampos[index].opcoes || []).filter((_, i) => i !== opcaoIndex) };
        setCampos(novosCampos);
    };

    const removerCampo = (index: number) => {
        setCampos(campos.filter((_, i) => i !== index));
    };

    const handleDocPreview = async () => {
        setDocPreviewLoading(true);
        try {
            if (tipoTemplate === 'html') {
                if (!conteudoHtml.trim()) {
                    toast.error('O editor está vazio. Escreva o conteúdo do modelo primeiro.');
                    setDocPreviewLoading(false);
                    return;
                }
                setDocPreviewType('html');
                setDocPreviewHtml(conteudoHtml);
                setDocPreviewBuffer(null);
                setShowDocPreview(true);
            } else {
                // DOCX template — pass buffer directly for faithful Word rendering
                if (arquivoSelecionado) {
                    const arrayBuffer = await arquivoSelecionado.arrayBuffer();
                    setDocPreviewType('docx');
                    setDocPreviewBuffer(arrayBuffer);
                    setDocPreviewHtml('');
                    setShowDocPreview(true);
                } else if (arquivoDocx && modeloId) {
                    // Arquivo salvo no servidor — abre no OnlyOffice
                    navigate(`/modelos/${modeloId}/preview-onlyoffice?from=/modelos/${modeloId}`);
                } else {
                    toast.error('Selecione um arquivo DOCX primeiro na aba "Dados"');
                }
            }
        } catch (err) {
            console.error('Erro ao gerar preview do documento:', err);
            toast.error('Erro ao gerar pré-visualização do documento');
        } finally {
            setDocPreviewLoading(false);
        }
    };

    const handleSave = async () => {
        if (!formNome.trim()) {
            toast.error('O nome do modelo é obrigatório');
            setActiveTab('dados');
            return;
        }

        if (!isEditing && tipoTemplate === 'docx' && !arquivoSelecionado) {
            toast.error('Selecione um arquivo DOCX');
            setActiveTab('dados');
            return;
        }

        if (!isEditing && tipoTemplate === 'html' && !conteudoHtml.trim()) {
            toast.error('O conteúdo do modelo é obrigatório');
            setActiveTab('dados');
            return;
        }

        const erroOpcoesOuFormula = validarOpcoesEFormula(campos);
        if (erroOpcoesOuFormula) {
            toast.error(erroOpcoesOuFormula);
            setActiveTab('campos');
            return;
        }

        setSalvando(true);
        try {
            let modeloIdSalvo = modeloId;

            // 1. Salvar modelo (com arquivo se novo)
            if (isEditing) {
                const response = await fetch(`${API_URL}/empresa/modelos/${modeloId}`, {
                    method: 'PUT',
                    headers: {
                        'Authorization': `Bearer ${getToken()}`,
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({
                        empresa_id: empresaAtiva.id,
                        nome: formNome,
                        categoria: formCategoria || null,
                        descricao: formDescricao || null,
                        partes_labels: partesLabels,
                        versao: formVersao,
                        ativo: formAtivo,
                        tipo_template: tipoTemplate,
                        conteudo_html: tipoTemplate === 'html' ? conteudoHtml : null,
                    }),
                });

                if (!response.ok) {
                    const data = await response.json();
                    toast.error(data.message || 'Erro ao atualizar modelo');
                    return;
                }

                // Se selecionou novo arquivo, enviar separadamente
                if (arquivoSelecionado) {
                    console.log('📤 Enviando novo arquivo do modelo:', arquivoSelecionado.name, 'para modelo ID:', modeloId);
                    const fileFormData = new FormData();
                    fileFormData.append('arquivo', arquivoSelecionado);

                    const uploadResponse = await fetch(`${API_URL}/empresa/modelos/${modeloId}/upload-arquivo`, {
                        method: 'POST',
                        headers: {
                            'Authorization': `Bearer ${getToken()}`,
                        },
                        body: fileFormData,
                    });

                    const uploadData = await uploadResponse.json();
                    console.log('📤 Resposta upload:', uploadResponse.status, uploadData);

                    if (!uploadResponse.ok) {
                        toast.error(uploadData.message || 'Erro ao atualizar arquivo do modelo');
                        return;
                    }
                    toast.success('Arquivo do modelo atualizado!');
                }
            } else {
                const formData = new FormData();
                formData.append('empresa_id', empresaAtiva.id.toString());
                formData.append('nome', formNome);
                if (formCategoria) formData.append('categoria', formCategoria);
                if (formDescricao) formData.append('descricao', formDescricao);
                formData.append('versao', formVersao);
                formData.append('ativo', formAtivo ? '1' : '0');
                formData.append('partes_labels', JSON.stringify(partesLabels));
                formData.append('tipo_template', tipoTemplate);
                if (tipoTemplate === 'html') {
                    formData.append('conteudo_html', conteudoHtml);
                }
                if (arquivoSelecionado) {
                    formData.append('arquivo', arquivoSelecionado);
                }

                const response = await fetch(`${API_URL}/empresa/modelos`, {
                    method: 'POST',
                    headers: {
                        'Authorization': `Bearer ${getToken()}`,
                    },
                    body: formData,
                });

                const data = await response.json();

                if (!response.ok) {
                    toast.error(data.message || 'Erro ao criar modelo');
                    return;
                }

                modeloIdSalvo = data.modelo.id;
            }

            // 2. Salvar campos
            if (campos.length > 0 && modeloIdSalvo) {
                const response = await fetch(`${API_URL}/empresa/modelos/${modeloIdSalvo}/campos`, {
                    method: 'POST',
                    headers: {
                        'Authorization': `Bearer ${getToken()}`,
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({ campos }),
                });

                if (!response.ok) {
                    const data = await response.json();
                    toast.error(data.message || 'Erro ao salvar campos');
                    return;
                }
            }

            toast.success(isEditing ? 'Modelo atualizado!' : 'Modelo criado!');
            setTimeout(() => navigate('/modelos'), 1500);
        } catch (error) {
            console.error('Erro ao salvar:', error);
            toast.error('Erro de conexão');
        } finally {
            setSalvando(false);
        }
    };

    // Validação de permissões
    const podeEditar = podeAcessar('modelos', 'editar');
    const podeCriar = podeAcessar('modelos', 'criar');
    const podeSalvar = isEditing ? podeEditar : podeCriar;

    // Opções para selects — mesma lista de tipos usada no ModeloCamposPage
    // (o editor de campos dedicado), para que os dois lugares nunca fiquem
    // dessincronizados de novo.
    const tiposField = TIPOS_FIELD_MODELO;

    const mascarasField = [
        { value: 'nenhuma', label: 'Nenhuma' },
        { value: 'cpf', label: 'CPF' },
        { value: 'cnpj', label: 'CNPJ' },
        { value: 'cep', label: 'CEP' },
        { value: 'telefone', label: 'Telefone' },
        { value: 'celular', label: 'Celular' },
        { value: 'moeda', label: 'Moeda' },
    ];

    const tamanhosField = [
        { value: 25, label: '25%' },
        { value: 33, label: '33%' },
        { value: 50, label: '50%' },
        { value: 66, label: '66%' },
        { value: 75, label: '75%' },
        { value: 100, label: '100%' },
    ];

    if (loading) {
        return (
            <div className="flex items-center justify-center h-64">
                <Loader2 size={32} className="animate-spin text-primary" />
            </div>
        );
    }

    const sugerirFuncoesPartes = async () => {
        if (!conteudoHtml && !variaveisExtraidas.length) {
            toast.error('Adicione conteúdo ao modelo antes de usar a IA');
            return;
        }

        // Determina quais PARTE_X existem no modelo
        const partesPresentes = [...new Set(
            variaveisExtraidas
                .map(v => { const m = v.match(/^(PARTE_\d+)/i); return m ? m[1].toUpperCase() : null; })
                .filter(Boolean) as string[]
        )].sort((a, b) => {
            const na = parseInt(a.replace('PARTE_', ''), 10);
            const nb = parseInt(b.replace('PARTE_', ''), 10);
            return na - nb;
        });

        if (!partesPresentes.length) {
            toast.error('Nenhuma variável de parte encontrada no modelo (ex: {{PARTE_1_nome}})');
            return;
        }

        setSugerindoPartes(true);
        try {
            const res = await fetch(`${API_URL}/empresa/ai/sugerir-funcao-partes`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Authorization': `Bearer ${getToken()}`,
                    'X-Empresa-Id': empresaAtiva?.id?.toString() || '',
                },
                body: JSON.stringify({ conteudo: conteudoHtml, partes: partesPresentes }),
            });
            const data = await res.json();
            if (data.success && data.funcoes) {
                setPartesLabels(prev => ({ ...prev, ...data.funcoes }));
                toast.success('Funções das partes preenchidas pela IA!');
            } else {
                avisarErroIa(data, 'Erro ao sugerir funções');
            }
        } catch {
            toast.error('Erro ao conectar com a IA');
        } finally {
            setSugerindoPartes(false);
        }
    };

    const extractAndSetCampos = (html: string) => {
        const matches = html.match(/\{\{([^}]+)\}\}/g);
        if (matches) {
            const vars = [...new Set(matches.map((m: string) => m.replace(/\{\{|\}\}/g, '').trim()))]
                .filter(v => !VARIAVEIS_CONDICIONAIS.has(v));
            setVariaveisExtraidas(vars);
            const existingVars = new Set(campos.map(c => c.variavel));
            const newCampos = [...campos];
            let maxOrdem = campos.length > 0 ? Math.max(...campos.map(c => c.ordem)) : 0;
            let changed = false;
            for (const v of vars) {
                if (!existingVars.has(v) && !v.startsWith('PARTE_')) {
                    maxOrdem++;
                    const label = formatarLabel(v);
                    newCampos.push({
                        variavel: v, label, tipo: 'texto', mascara: 'nenhuma',
                        tamanho: 50, obrigatorio: false, origem: 'avulsa',
                        tabela_origem: null, campo_origem: null, papel_parte: null,
                        valor_padrao: null, ordem: maxOrdem,
                    });
                    changed = true;
                }
            }
            if (changed) setCampos(newCampos);
        }
    };

    // O editor OnlyOffice, uma vez aberto, e um arquivo .docx independente —
    // atualizar o estado do React (conteudoHtml) sozinho nao muda nada nele.
    // Quando o modelo ja existe (arquivo ja criado, editor ja aberto), regera
    // o .docx a partir do novo HTML e recarrega o editor com o conteudo novo.
    const regenerarDocxEAbrirEditor = async (idAlvo: number, html: string) => {
        setOnlyofficeLoading(true);
        setOnlyofficeError(null);
        try {
            const res = await fetch(`${API_URL}/empresa/modelos/${idAlvo}/regenerar-docx`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': empresaAtiva?.id?.toString() || '',
                },
                body: JSON.stringify({ conteudo_html: html }),
            });
            const data = await res.json();
            if (!res.ok) {
                toast.error(data.message || 'Erro ao atualizar o documento');
                setOnlyofficeLoading(false);
                return;
            }
            setArquivoDocx(data.modelo.arquivo_docx);
            setTipoTemplate('docx');
            await montarOnlyOfficeInline(idAlvo);
        } catch (error) {
            toast.error('Erro de conexão');
        } finally {
            setOnlyofficeLoading(false);
        }
    };

    // Busca o conteúdo HTML ATUAL do documento pra passar pra IA -- quando o
    // modelo é docx (editor OnlyOffice), `conteudoHtml` (estado do React) fica
    // obsoleto/vazio, então lê direto do arquivo .docx atual no backend.
    const obterConteudoAtual = async (): Promise<string> => {
        if (tipoTemplate === 'html' || !modeloId) {
            return conteudoHtml;
        }
        try {
            const res = await fetch(`${API_URL}/empresa/modelos/${modeloId}/conteudo-html-atual`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'X-Empresa-Id': empresaAtiva?.id?.toString() || '',
                },
            });
            const data = await res.json();
            return data.html || '';
        } catch {
            return conteudoHtml;
        }
    };

    // Re-sincroniza os "campos" com o conteúdo ATUAL do .docx -- necessário
    // porque uma variável {{X}} digitada direto no editor OnlyOffice (manual
    // ou colada de outro lugar) nunca passa pelo `extractAndSetCampos`, que só
    // roda pro modo HTML/Tiptap. Sem isso, essa variável nunca é identificada
    // como campo preenchível.
    const sincronizarCamposComArquivoAtual = async () => {
        if (!modeloId || tipoTemplate !== 'docx' || !arquivoDocx) return;
        try {
            const res = await fetch(`${API_URL}/empresa/modelos/${modeloId}/download`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'X-Empresa-Id': empresaAtiva?.id?.toString() || '',
                },
            });
            if (!res.ok) return;
            const blob = await res.blob();
            const arquivoAtual = new File([blob], 'modelo-atual.docx');
            await extrairVariaveisDoArquivo(arquivoAtual, { silencioso: true });
        } catch {
            // Falha ao baixar/analisar não deve travar o fluxo do usuário.
        }
    };

    // Aplica HTML vindo do assistente de IA (geração completa, cláusula ou melhoria)
    // no editor do modelo — repassado como `onApplyHtml` para o AiAssistantPanel.
    const aplicarHtmlGeradoPorIa = (html: string) => {
        extractAndSetCampos(html);

        if (modeloId) {
            // Modelo ja existe (editor OnlyOffice provavelmente ja aberto) --
            // regera o .docx com o conteudo novo e recarrega o editor. Nao
            // mexe em tipoTemplate/conteudoHtml aqui: o modelo continua em
            // modo "docx", so o arquivo por baixo muda.
            regenerarDocxEAbrirEditor(modeloId, html);
        } else if (!arquivoDocx) {
            // Modelo ainda nao existe (sem registro/arquivo) -- preenche um
            // nome padrao automaticamente e ja abre o editor OnlyOffice com o
            // conteudo gerado, sem exigir que o usuario digite o nome e
            // clique em "Iniciar Editor" na mao.
            setTipoTemplate('html');
            setConteudoHtml(html);
            const nomeAuto = formNome.trim() || `Modelo gerado por IA - ${new Date().toLocaleString('pt-BR')}`;
            iniciarEditorOnlyOffice({ nome: nomeAuto, html });
        }
    };

    const tabs = [
        { id: 'dados', label: 'Dados', icon: FileText },
        { id: 'partes', label: 'Partes', icon: Users },
        { id: 'campos', label: 'Campos', icon: Settings, count: campos.length },
        { id: 'preview', label: 'Preview', icon: Eye },
    ];

    return (
        <div className="space-y-6 pb-32">
            {/* Header */}
            <PageHeader
                level="section"
                onBack={handleVoltar}
                title={isEditing ? 'Editar Modelo' : 'Novo Modelo'}
                description={isEditing ? 'Atualize as informações do modelo' : 'Crie um novo modelo de contrato'}
            />

            {/* Tabs */}
            <div className="overflow-hidden rounded-lg border border-border bg-card shadow-none">
                <div className="flex border-b border-border">
                    {tabs.map(tab => (
                        <button
                            key={tab.id}
                            onClick={() => setActiveTab(tab.id as 'dados' | 'partes' | 'campos' | 'preview')}
                            className={cn(
                                'flex flex-1 items-center justify-center gap-2 px-6 py-4 text-sm font-medium transition-colors',
                                activeTab === tab.id
                                    ? 'border-b-2 border-primary bg-primary/5 text-primary'
                                    : 'text-muted-foreground hover:bg-muted hover:text-foreground'
                            )}
                        >
                            <tab.icon size={18} />
                            {tab.label}
                            {tab.count !== undefined && tab.count > 0 && (
                                <span className="px-2 py-0.5 bg-primary/10 text-primary text-xs rounded-full">{tab.count}</span>
                            )}
                        </button>
                    ))}
                </div>

                <div className="p-6">
                    {/* Tab Dados */}
                    {activeTab === 'dados' && (
                        <div className="space-y-6">
                            <div className="space-y-2">
                                <Label>
                                    Nome do Modelo <span className="text-destructive">*</span>
                                </Label>
                                <Input
                                    value={formNome}
                                    onChange={e => setFormNome(e.target.value)}
                                    placeholder="Ex: Contrato de Prestação de Serviços"
                                    className="h-11"
                                />
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div className="space-y-2">
                                    <Label>Categoria</Label>
                                    <Input
                                        value={formCategoria}
                                        onChange={e => setFormCategoria(e.target.value)}
                                        placeholder="Ex: Prestação de Serviços"
                                        className="h-11"
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label>Versão</Label>
                                    <Input
                                        value={formVersao}
                                        onChange={e => setFormVersao(e.target.value)}
                                        placeholder="1.0"
                                        className="h-11"
                                    />
                                </div>
                            </div>

                            <div className="space-y-2">
                                <Label>Descrição</Label>
                                <Textarea
                                    value={formDescricao}
                                    onChange={e => setFormDescricao(e.target.value)}
                                    placeholder="Descreva o objetivo e uso deste modelo..."
                                    rows={3}
                                />
                            </div>

                            <div className="space-y-4">
                                <Label>
                                    Método de Criação {!isEditing && <span className="text-destructive">*</span>}
                                </Label>

                                {/* Toggle between DOCX upload and HTML editor */}
                                <div className="flex gap-3">
                                    <button type="button" onClick={() => setTipoTemplate('docx')}
                                        className={cn('flex-1 flex items-center justify-center gap-3 p-4 rounded-lg border-2 transition-colors', tipoTemplate === 'docx' ? 'border-primary/50 bg-primary/5 text-primary' : 'border-border text-muted-foreground hover:border-primary/30')}>
                                        <Upload size={20} />
                                        <div className="text-left">
                                            <p className="text-sm font-semibold">Upload DOCX</p>
                                            <p className="text-xs opacity-70">Enviar arquivo Word</p>
                                        </div>
                                    </button>
                                    <button type="button" onClick={() => setTipoTemplate('html')}
                                        className={cn('flex-1 flex items-center justify-center gap-3 p-4 rounded-lg border-2 transition-colors', tipoTemplate === 'html' ? 'border-primary/50 bg-primary/5 text-primary' : 'border-border text-muted-foreground hover:border-primary/30')}>
                                        <FileCode size={20} />
                                        <div className="text-left">
                                            <p className="text-sm font-semibold">Criar no Editor</p>
                                            <p className="text-xs opacity-70">Editor visual integrado</p>
                                        </div>
                                    </button>
                                </div>

                                {/* DOCX Upload */}
                                {tipoTemplate === 'docx' && (
                                    <div className="space-y-3">
                                        {arquivoDocx && modeloId && (
                                            <div className="flex items-center gap-3 p-3 bg-blue-50 rounded-xl">
                                                <FileText size={20} className="text-blue-600" />
                                                <span className="flex-1 text-sm text-blue-800 font-medium">Arquivo atual</span>
                                                <button
                                                    type="button"
                                                    onClick={async () => {
                                                        try {
                                                            const response = await fetch(`${API_URL}/empresa/modelos/${modeloId}/download?t=${Date.now()}`, {
                                                                headers: { 'Authorization': `Bearer ${getToken()}` },
                                                            });
                                                            if (response.ok) {
                                                                const blob = await response.blob();
                                                                const url = window.URL.createObjectURL(blob);
                                                                const a = document.createElement('a');
                                                                a.href = url;
                                                                a.download = `${formNome || 'modelo'}.docx`;
                                                                document.body.appendChild(a);
                                                                a.click();
                                                                window.URL.revokeObjectURL(url);
                                                                a.remove();
                                                            } else {
                                                                toast.error('Erro ao baixar arquivo');
                                                            }
                                                        } catch (error) {
                                                            console.error('Erro ao baixar:', error);
                                                            toast.error('Erro ao baixar arquivo');
                                                        }
                                                    }}
                                                    className="flex items-center gap-1 px-3 py-1.5 bg-blue-600 text-white text-sm font-bold rounded-lg hover:bg-blue-700 transition-all"
                                                >
                                                    <Download size={14} /> Baixar
                                                </button>
                                            </div>
                                        )}

                                        <div className="flex items-center gap-3">
                                            <input ref={fileInputRef} type="file" accept=".docx" onChange={handleFileSelect} className="hidden" />
                                            <button
                                                type="button"
                                                onClick={() => fileInputRef.current?.click()}
                                                className="flex items-center gap-2 px-4 py-2.5 border-2 border-dashed border-border rounded-xl text-sm text-muted-foreground hover:border-primary hover:text-primary transition-all"
                                            >
                                                <Upload size={18} />
                                                {isEditing ? 'Selecionar novo arquivo' : 'Selecionar arquivo .docx'}
                                            </button>
                                            {arquivoSelecionado && (
                                                <div className="flex items-center gap-2">
                                                    <span className="text-sm text-green-600 font-medium">{arquivoSelecionado.name}</span>
                                                    <CheckCircle size={16} className="text-green-600" />
                                                </div>
                                            )}
                                            {temModuloPlano('ia') && arquivoSelecionado && !iaModeloAnalisando && !iaModeloPreenchido && (
                                                <button type="button"
                                                    onClick={() => setShowIaModeloPrompt(true)}
                                                    className="ml-2 inline-flex items-center gap-2 px-3 py-2 bg-primary text-white rounded-lg font-bold text-xs uppercase tracking-wider hover:bg-primary transition-colors shadow">
                                                    <Sparkles size={14} /> Analisar com IA
                                                </button>
                                            )}
                                        </div>
                                        {iaModeloAnalisando && (
                                            <div className="flex items-center gap-2 text-sm text-primary bg-primary/5 border border-primary/20 rounded-xl px-3 py-2">
                                                <Loader2 size={16} className="animate-spin" />
                                                <span>Analisando com IA... isso pode levar alguns segundos.</span>
                                            </div>
                                        )}
                                        {iaModeloPreenchido && !iaModeloAnalisando && (
                                            <div className="flex items-center gap-2 text-sm text-primary bg-primary/5 border border-primary/20 rounded-xl px-3 py-2">
                                                <Sparkles size={16} />
                                                <span>Campos preenchidos pela IA. Revise antes de salvar.</span>
                                            </div>
                                        )}
                                        <p className="text-xs text-muted-foreground">
                                            O sistema irá extrair automaticamente as variáveis {'{{nome_variavel}}'} do documento
                                        </p>
                                    </div>
                                )}

                                {/* Prompt inicial — so aparece se ainda nao existe arquivo (html tab, novo modelo) */}
                                {tipoTemplate === 'html' && !arquivoDocx && !onlyofficeLoading && !onlyofficeError && (
                                    <div className="flex flex-col items-center justify-center gap-3 p-10 bg-muted rounded-xl border-2 border-dashed border-border text-center">
                                        <FileCode size={32} className="text-primary" />
                                        <p className="text-sm font-bold text-foreground">Editor de documento Word (OnlyOffice)</p>
                                        <p className="text-xs text-muted-foreground max-w-md">
                                            Ao iniciar, o modelo passa a ser editado como um documento Word real, direto aqui na tela.
                                        </p>
                                        <button
                                            type="button"
                                            onClick={() => iniciarEditorOnlyOffice()}
                                            className="flex items-center gap-2 px-4 py-2.5 bg-primary text-white text-sm font-bold rounded-xl hover:bg-primary transition-all"
                                        >
                                            <Eye size={16} /> Iniciar Editor OnlyOffice
                                        </button>
                                    </div>
                                )}

                                {/* Editor OnlyOffice embutido — abre sozinho sempre que ja existe arquivo .docx */}
                                {(arquivoDocx || onlyofficeLoading || onlyofficeError) && (
                                    <div className="space-y-3">
                                        {onlyofficeError && (
                                            <div className="p-4 bg-red-50 border border-red-100 rounded-xl">
                                                <p className="text-sm font-bold text-red-700 mb-1">Erro ao carregar o editor</p>
                                                <p className="text-xs text-red-600 whitespace-pre-line mb-3">{onlyofficeError}</p>
                                                <button
                                                    type="button"
                                                    onClick={() => { setOnlyofficeError(null); if (modeloId) { setOnlyofficeLoading(true); montarOnlyOfficeInline(modeloId).finally(() => setOnlyofficeLoading(false)); } }}
                                                    className="px-3 py-1.5 bg-red-600 text-white text-xs font-bold rounded-lg hover:bg-red-700"
                                                >
                                                    Tentar novamente
                                                </button>
                                            </div>
                                        )}
                                        {!onlyofficeError && (
                                            <div className="relative" style={{ height: 700 }}>
                                                {onlyofficeLoading && (
                                                    <div className="absolute inset-0 z-10 flex flex-col items-center justify-center gap-3 bg-muted rounded-xl border border-border">
                                                        <Loader2 size={28} className="animate-spin text-primary" />
                                                        <p className="text-sm text-muted-foreground">Carregando editor OnlyOffice...</p>
                                                    </div>
                                                )}
                                                <div
                                                    id={ONLYOFFICE_CONTAINER_ID}
                                                    className="w-full h-full rounded-xl overflow-hidden border border-border"
                                                />
                                            </div>
                                        )}
                                    </div>
                                )}
                            </div>

                            <div className="flex items-center gap-3">
                                <label className="relative inline-flex items-center cursor-pointer">
                                    <input type="checkbox" checked={formAtivo} onChange={e => setFormAtivo(e.target.checked)} className="sr-only peer" />
                                    <div className="w-11 h-6 bg-muted peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-primary/20 rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:start-[2px] after:bg-white after:border-border after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-primary"></div>
                                </label>
                                <span className="text-sm font-medium text-foreground">Modelo ativo</span>
                            </div>

                            {/* Painel de Variáveis Disponíveis */}
                            <div className="mt-6 rounded-lg border border-border bg-muted/40 p-5">
                                <h3 className="mb-4 flex items-center gap-2 text-sm font-semibold">
                                    <Info size={16} className="text-primary" />
                                    Variáveis Disponíveis para o Word
                                </h3>
                                <p className="mb-4 text-xs text-muted-foreground">
                                    Copie e cole estas variáveis no seu documento Word. Elas serão substituídas automaticamente ao gerar o contrato.
                                </p>

                                {/* Assinatura/Rúbrica (DocuSign) */}
                                <div className="mb-4 rounded-lg border border-primary/30 bg-primary/5 p-3">
                                    <p className="mb-2 text-xs font-semibold text-primary">Assinatura e rúbrica (DocuSign):</p>
                                    <p className="mb-1 text-[10px] text-muted-foreground">
                                        <strong>Recomendado:</strong> use por parte — não depende da ordem dos signatários no envio, então não bagunça se um cônjuge for adicionado no meio da lista.
                                    </p>
                                    <div className="mb-3 grid grid-cols-2 gap-1.5 sm:grid-cols-4">
                                        {Array.from({ length: 4 }, (_, i) => i + 1).flatMap(num => ([
                                            { key: `assinatura-parte-${num}`, texto: `{{ASSINATURA_PARTE_${num}}}`, titulo: `Assinatura da parte ${num} - Clique para copiar` },
                                            { key: `assinatura-conjuge-parte-${num}`, texto: `{{ASSINATURA_CONJUGE_PARTE_${num}}}`, titulo: `Assinatura do cônjuge da parte ${num} - Clique para copiar` },
                                            { key: `rubrica-parte-${num}`, texto: `{{RUBRICA_PARTE_${num}}}`, titulo: `Rúbrica da parte ${num} - Clique para copiar` },
                                            { key: `rubrica-conjuge-parte-${num}`, texto: `{{RUBRICA_CONJUGE_PARTE_${num}}}`, titulo: `Rúbrica do cônjuge da parte ${num} - Clique para copiar` },
                                        ])).map(({ key, texto, titulo }) => (
                                            <code
                                                key={key}
                                                className="truncate rounded border border-primary/20 bg-card px-1.5 py-0.5 text-center font-mono text-[9px] text-primary transition-colors hover:bg-primary/10"
                                                onClick={() => navigator.clipboard.writeText(texto)}
                                                title={titulo}
                                            >
                                                {texto}
                                            </code>
                                        ))}
                                    </div>
                                    <p className="mb-2 text-[10px] text-muted-foreground">
                                        <strong>Compatibilidade:</strong> por posição — o número indica a ordem do signatário (1º, 2º...), só use se o signatário não estiver vinculado a uma parte.
                                    </p>
                                    <div className="grid grid-cols-3 gap-1.5 sm:grid-cols-6">
                                        {Array.from({ length: 6 }, (_, i) => i + 1).map(num => (
                                            <code
                                                key={`assinatura-${num}`}
                                                className="truncate rounded border border-primary/20 bg-card px-1.5 py-0.5 text-center font-mono text-[9px] text-primary transition-colors hover:bg-primary/10"
                                                onClick={() => navigator.clipboard.writeText(`{{ASSINATURA_${num}}}`)}
                                                title={`Assinatura do ${num}º signatário - Clique para copiar`}
                                            >
                                                {`{{ASSINATURA_${num}}}`}
                                            </code>
                                        ))}
                                        {Array.from({ length: 6 }, (_, i) => i + 1).map(num => (
                                            <code
                                                key={`rubrica-${num}`}
                                                className="truncate rounded border border-primary/20 bg-card px-1.5 py-0.5 text-center font-mono text-[9px] text-primary transition-colors hover:bg-primary/10"
                                                onClick={() => navigator.clipboard.writeText(`{{RUBRICA_${num}}}`)}
                                                title={`Rúbrica do ${num}º signatário - Clique para copiar`}
                                            >
                                                {`{{RUBRICA_${num}}}`}
                                            </code>
                                        ))}
                                    </div>
                                </div>

                                {/* Legenda PF/PJ */}
                                <div className="mb-4 rounded-lg border border-warning/30 bg-warning/10 p-3">
                                    <p className="mb-2 text-xs font-semibold text-warning">Compatibilidade PF/PJ:</p>
                                    <ul className="space-y-1 text-[10px] text-warning">
                                        <li><code className="rounded bg-card px-1 font-mono">nome_fantasia</code> → <strong>Para PF:</strong> Nome completo da pessoa física</li>
                                        <li><code className="rounded bg-card px-1 font-mono">razao_social</code> → <strong>Para PJ:</strong> Razão social da empresa</li>
                                        <li><code className="rounded bg-card px-1 font-mono font-bold text-success">_nome</code> → <strong>Automático:</strong> Usa nome_fantasia para PF e razao_social para PJ</li>
                                        <li><code className="rounded bg-card px-1 font-mono">estado_civil</code> e <code className="rounded bg-card px-1 font-mono">regime_casamento</code> → Dados pessoais da parte quando informados no cadastro</li>
                                        <li><code className="rounded bg-card px-1 font-mono">conjuge_*</code> → Dados do cônjuge; use com <code className="rounded bg-card px-1 font-mono">{'{{se_inicio}}'}</code> / <code className="rounded bg-card px-1 font-mono">{'{{se_fim}}'}</code> para esconder trechos vazios</li>
                                    </ul>
                                </div>

                                <div className="grid grid-cols-1 gap-3 md:grid-cols-2 lg:grid-cols-3">
                                    {Array.from({ length: 15 }, (_, i) => i + 1).map(num => {
                                        const variaveis = [
                                            { var: `{{PARTE_${num}_nome}}`, desc: '✨ Automático (PF/PJ)', highlight: true },
                                            { var: `{{PARTE_${num}_tipo}}`, desc: 'pf ou pj' },
                                            { var: `{{PARTE_${num}_documento}}`, desc: 'CPF ou CNPJ' },
                                            { var: `{{PARTE_${num}_nome_fantasia}}`, desc: 'Nome (PF) / Fantasia (PJ)' },
                                            { var: `{{PARTE_${num}_razao_social}}`, desc: 'Razão Social (PJ)' },
                                            { var: `{{PARTE_${num}_representante_legal_nome}}`, desc: 'Representante' },
                                            { var: `{{PARTE_${num}_documento_representante_legal}}`, desc: 'Doc. Representante' },
                                            { var: `{{PARTE_${num}_estado_civil}}`, desc: 'Estado civil' },
                                            { var: `{{PARTE_${num}_regime_casamento}}`, desc: 'Regime de casamento' },
                                            { var: `{{PARTE_${num}_profissao}}`, desc: 'Profissão' },
                                            { var: `{{PARTE_${num}_nacionalidade}}`, desc: 'Nacionalidade' },
                                            { var: `{{PARTE_${num}_email}}`, desc: 'E-mail' },
                                            { var: `{{PARTE_${num}_telefone}}`, desc: 'Telefone' },
                                            { var: `{{PARTE_${num}_cep}}`, desc: 'CEP' },
                                            { var: `{{PARTE_${num}_logradouro}}`, desc: 'Logradouro' },
                                            { var: `{{PARTE_${num}_numero}}`, desc: 'Número' },
                                            { var: `{{PARTE_${num}_complemento}}`, desc: 'Complemento' },
                                            { var: `{{PARTE_${num}_bairro}}`, desc: 'Bairro' },
                                            { var: `{{PARTE_${num}_cidade}}`, desc: 'Cidade' },
                                            { var: `{{PARTE_${num}_uf}}`, desc: 'UF' },
                                            { var: `{{PARTE_${num}_conjuge_nome}}`, desc: 'Cônjuge - nome' },
                                            { var: `{{PARTE_${num}_conjuge_documento}}`, desc: 'Cônjuge - CPF' },
                                            { var: `{{PARTE_${num}_conjuge_email}}`, desc: 'Cônjuge - e-mail' },
                                            { var: `{{PARTE_${num}_conjuge_telefone}}`, desc: 'Cônjuge - telefone' },
                                            { var: `{{PARTE_${num}_conjuge_nacionalidade}}`, desc: 'Cônjuge - nacionalidade' },
                                            { var: `{{PARTE_${num}_conjuge_profissao}}`, desc: 'Cônjuge - profissão' },
                                            { var: `{{PARTE_${num}_conjuge_cep}}`, desc: 'Cônjuge - CEP' },
                                            { var: `{{PARTE_${num}_conjuge_logradouro}}`, desc: 'Cônjuge - logradouro' },
                                            { var: `{{PARTE_${num}_conjuge_numero}}`, desc: 'Cônjuge - número' },
                                            { var: `{{PARTE_${num}_conjuge_complemento}}`, desc: 'Cônjuge - complemento' },
                                            { var: `{{PARTE_${num}_conjuge_bairro}}`, desc: 'Cônjuge - bairro' },
                                            { var: `{{PARTE_${num}_conjuge_cidade}}`, desc: 'Cônjuge - cidade' },
                                            { var: `{{PARTE_${num}_conjuge_uf}}`, desc: 'Cônjuge - UF' },
                                        ];
                                        return (
                                            <div key={num} className="rounded-lg border border-border bg-card p-3">
                                                <div className="mb-2 flex items-center gap-2">
                                                    <h4 className="flex items-center gap-1 text-xs font-semibold uppercase text-primary">
                                                        <Users size={14} />
                                                        PARTE {num}
                                                    </h4>
                                                    {partesLabels[`PARTE_${num}`] && (
                                                        <span className="text-[10px] font-medium italic text-muted-foreground">({partesLabels[`PARTE_${num}`]})</span>
                                                    )}
                                                </div>
                                                <div className="space-y-1 text-xs">
                                                    {variaveis.map(v => (
                                                        <div key={v.var} className="flex items-center gap-1">
                                                            <code
                                                                className={cn(
                                                                    'flex-1 truncate rounded border border-border px-1.5 py-0.5 font-mono text-[9px] transition-colors hover:bg-muted',
                                                                    v.highlight ? 'font-bold text-success' : 'text-muted-foreground'
                                                                )}
                                                                onClick={() => navigator.clipboard.writeText(v.var)}
                                                                title={`${v.desc} - Clique para copiar`}
                                                            >
                                                                {v.var}
                                                            </code>
                                                        </div>
                                                    ))}
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>

                                <p className="mt-3 text-center text-[10px] text-muted-foreground">
                                    Clique em qualquer variável para copiar para a área de transferência
                                </p>
                            </div>
                        </div>
                    )}

                    {/* Tab Partes */}
                    {activeTab === 'partes' && (
                        <div className="space-y-6">
                            <div className="flex items-center gap-3 mb-2">
                                <div className="p-2 bg-primary/10 rounded-xl">
                                    <Users className="text-primary" size={20} />
                                </div>
                                <div className="flex-1">
                                    <h3 className="text-base font-bold text-foreground">Funções das Partes</h3>
                                    <p className="text-xs text-muted-foreground">Defina a função de cada parte no contrato (Ex: Contratante, Contratado, Testemunha, Fiador...)</p>
                                </div>
                                <button
                                    onClick={sugerirFuncoesPartes}
                                    disabled={sugerindoPartes}
                                    className="flex items-center gap-2 px-4 py-2 bg-primary text-primary-foreground text-sm font-semibold rounded-md hover:bg-primary/90 transition-all disabled:opacity-60 shadow-sm"
                                    title="Usar IA para identificar automaticamente a função de cada parte"
                                >
                                    {sugerindoPartes
                                        ? <><Loader2 size={15} className="animate-spin" /> Analisando...</>
                                        : <><Sparkles size={15} /> Preencher com IA</>
                                    }
                                </button>
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                                {Array.from({ length: 15 }, (_, i) => i + 1).map(num => {
                                    const funcao = partesLabels[`PARTE_${num}`] || '';
                                    return (
                                        <div key={num} className="rounded-lg border border-border bg-card p-5 transition-shadow hover:shadow-sm">
                                            <div className="mb-4 flex items-center gap-3">
                                                <div className="flex size-10 items-center justify-center rounded-lg bg-primary/10">
                                                    <Users size={18} className="text-primary" />
                                                </div>
                                                <div>
                                                    <p className="text-xs font-semibold uppercase tracking-wide text-primary">PARTE {num}</p>
                                                    {funcao && <p className="text-[10px] font-medium text-muted-foreground">{funcao}</p>}
                                                </div>
                                            </div>
                                            <div className="space-y-2">
                                                <Label className="text-xs text-muted-foreground">Função</Label>
                                                <Input
                                                    value={funcao}
                                                    onChange={e => setPartesLabels(prev => ({ ...prev, [`PARTE_${num}`]: e.target.value }))}
                                                    placeholder="Ex: Contratante, Contratado, Testemunha..."
                                                />
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>

                            <div className="rounded-lg border border-warning/30 bg-warning/10 p-4">
                                <p className="mb-1 text-xs font-semibold text-warning">Dica</p>
                                <p className="text-xs text-warning">
                                    As funções definidas aqui serão exibidas na tela de geração de contratos para facilitar a identificação de cada parte.
                                    Você não precisa preencher todas — defina apenas as que o modelo utiliza.
                                </p>
                            </div>
                        </div>
                    )}

                    {/* Tab Campos */}
                    {activeTab === 'campos' && (
                        <div className="space-y-4">
                            {campos.length === 0 ? (
                                <div className="text-center py-12">
                                    <Settings className="mx-auto text-muted-foreground mb-4" size={48} />
                                    <p className="text-muted-foreground font-medium">Nenhum campo extraído</p>
                                    <p className="text-muted-foreground text-sm mt-1">Faça upload de um arquivo DOCX na aba "Dados" para extrair as variáveis</p>
                                </div>
                            ) : (
                                <>
                                    <div className="flex items-center justify-between mb-4">
                                        <p className="text-sm text-muted-foreground">
                                            <span className="font-bold">{campos.length}</span> variáveis encontradas no documento
                                        </p>
                                        <div className="flex gap-2">
                                            <span className="px-2 py-1 bg-primary/10 text-primary text-xs font-bold rounded">
                                                Sistema: {campos.filter(c => c.origem === 'sistema').length}
                                            </span>
                                            <span className="px-2 py-1 bg-muted text-foreground text-xs font-bold rounded">
                                                Avulsa: {campos.filter(c => c.origem === 'avulsa').length}
                                            </span>
                                        </div>
                                    </div>

                                    {campos.map((campo, index) => (
                                        <div key={index} className={`p-4 rounded-xl border ${campo.origem === 'sistema' ? 'bg-info/10 border-info/20' : 'bg-muted border-border'}`}>
                                            <div className="flex items-start gap-4">
                                                <div className="flex-1">
                                                    {/* Linha 1: Variável + Label */}
                                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4 mb-3">
                                                        <div>
                                                            <p className="text-[10px] font-bold text-muted-foreground uppercase mb-1">Variável</p>
                                                            <code className="text-sm font-mono bg-card px-2 py-1 rounded border border-border">{`{{${campo.variavel}}}`}</code>
                                                        </div>
                                                        <div>
                                                            <p className="text-[10px] font-bold text-muted-foreground uppercase mb-1">Label</p>
                                                            <input
                                                                type="text"
                                                                value={campo.label}
                                                                onChange={e => atualizarCampo(index, 'label', e.target.value)}
                                                                className="w-full px-3 py-1.5 border border-border rounded-lg text-sm"
                                                            />
                                                        </div>
                                                    </div>

                                                    {/* Texto de ajuda ("balão") — vira ícone de interrogação ao lado
                                                        do label no formulário de geração (GerarDocumentoPage). Vale
                                                        para campos de sistema e avulsos. */}
                                                    <div className="mb-3">
                                                        <p className="text-[10px] font-bold text-muted-foreground uppercase mb-1">Texto de ajuda (balão) — opcional</p>
                                                        <input
                                                            type="text"
                                                            value={campo.texto_ajuda || ''}
                                                            onChange={e => atualizarCampo(index, 'texto_ajuda', e.target.value || null)}
                                                            placeholder="Dica exibida ao passar o mouse sobre o ícone, ao lado do rótulo"
                                                            className="w-full px-3 py-1.5 border border-border rounded-lg text-sm"
                                                        />
                                                    </div>

                                                    {/* Linha 2: Configurações */}
                                                    {campo.origem === 'avulsa' ? (
                                                        <div className="grid grid-cols-2 md:grid-cols-4 gap-3 pt-3 border-t border-border">
                                                            <div>
                                                                <p className="text-[10px] font-bold text-muted-foreground uppercase mb-1">Tipo</p>
                                                                <Select
                                                                    value={tiposField.find(t => t.value === campo.tipo)}
                                                                    onChange={(option) => atualizarCampo(index, 'tipo', option?.value || 'texto')}
                                                                    options={tiposField}
                                                                    isSearchable
                                                                    placeholder="Tipo..."
                                                                    menuPortalTarget={document.body}
                                                                    menuPosition="fixed"
                                                                    styles={{
                                                                        control: (base, state) => ({
                                                                            ...base,
                                                                            borderRadius: '0.5rem',
                                                                            borderColor: state.isFocused ? 'var(--primary)' : 'var(--border)',
                                                                            backgroundColor: 'var(--card)',
                                                                            minHeight: '34px',
                                                                            boxShadow: 'none',
                                                                            fontSize: '0.875rem'
                                                                        }),
                                                                        option: (base, state) => ({
                                                                            ...base,
                                                                            fontSize: '0.875rem',
                                                                            backgroundColor: state.isSelected ? 'var(--primary)' : state.isFocused ? 'var(--accent)' : 'var(--card)',
                                                                            color: state.isSelected ? 'var(--primary-foreground)' : 'var(--foreground)'
                                                                        }),
                                                                        singleValue: (base) => ({ ...base, color: 'var(--foreground)' }),
                                                                        menu: (base) => ({ ...base, borderRadius: '0.5rem', zIndex: 9999, backgroundColor: 'var(--card)' }),
                                                                        menuPortal: (base) => ({ ...base, zIndex: 9999 })
                                                                    }}
                                                                />
                                                            </div>
                                                            {!TIPOS_SEM_MASCARA.includes(campo.tipo) && (
                                                                <div>
                                                                    <p className="text-[10px] font-bold text-muted-foreground uppercase mb-1">Máscara</p>
                                                                    <Select
                                                                        value={mascarasField.find(m => m.value === campo.mascara)}
                                                                        onChange={(option) => atualizarCampo(index, 'mascara', option?.value || 'nenhuma')}
                                                                        options={mascarasField}
                                                                        isSearchable
                                                                        placeholder="Máscara..."
                                                                        menuPortalTarget={document.body}
                                                                        menuPosition="fixed"
                                                                        styles={{
                                                                            control: (base, state) => ({
                                                                                ...base,
                                                                                borderRadius: '0.5rem',
                                                                                borderColor: state.isFocused ? 'var(--primary)' : 'var(--border)',
                                                                                backgroundColor: 'var(--card)',
                                                                                minHeight: '34px',
                                                                                boxShadow: 'none',
                                                                                fontSize: '0.875rem'
                                                                            }),
                                                                            option: (base, state) => ({
                                                                                ...base,
                                                                                fontSize: '0.875rem',
                                                                                backgroundColor: state.isSelected ? 'var(--primary)' : state.isFocused ? 'var(--accent)' : 'var(--card)',
                                                                                color: state.isSelected ? 'var(--primary-foreground)' : 'var(--foreground)'
                                                                            }),
                                                                            singleValue: (base) => ({ ...base, color: 'var(--foreground)' }),
                                                                            menu: (base) => ({ ...base, borderRadius: '0.5rem', zIndex: 9999, backgroundColor: 'var(--card)' }),
                                                                            menuPortal: (base) => ({ ...base, zIndex: 9999 })
                                                                        }}
                                                                    />
                                                                </div>
                                                            )}
                                                            <div>
                                                                <p className="text-[10px] font-bold text-muted-foreground uppercase mb-1">Largura</p>
                                                                <Select
                                                                    value={tamanhosField.find(t => t.value === campo.tamanho)}
                                                                    onChange={(option) => atualizarCampo(index, 'tamanho', option?.value || 50)}
                                                                    options={tamanhosField}
                                                                    isSearchable
                                                                    placeholder="Largura..."
                                                                    menuPortalTarget={document.body}
                                                                    menuPosition="fixed"
                                                                    styles={{
                                                                        control: (base, state) => ({
                                                                            ...base,
                                                                            borderRadius: '0.5rem',
                                                                            borderColor: state.isFocused ? 'var(--primary)' : 'var(--border)',
                                                                            backgroundColor: 'var(--card)',
                                                                            minHeight: '34px',
                                                                            boxShadow: 'none',
                                                                            fontSize: '0.875rem'
                                                                        }),
                                                                        option: (base, state) => ({
                                                                            ...base,
                                                                            fontSize: '0.875rem',
                                                                            backgroundColor: state.isSelected ? 'var(--primary)' : state.isFocused ? 'var(--accent)' : 'var(--card)',
                                                                            color: state.isSelected ? 'var(--primary-foreground)' : 'var(--foreground)'
                                                                        }),
                                                                        singleValue: (base) => ({ ...base, color: 'var(--foreground)' }),
                                                                        menu: (base) => ({ ...base, borderRadius: '0.5rem', zIndex: 9999, backgroundColor: 'var(--card)' }),
                                                                        menuPortal: (base) => ({ ...base, zIndex: 9999 })
                                                                    }}
                                                                />
                                                            </div>
                                                            <div className="flex items-center">
                                                                <label className="flex items-center gap-2 cursor-pointer mt-4">
                                                                    <input
                                                                        type="checkbox"
                                                                        checked={campo.obrigatorio}
                                                                        onChange={e => atualizarCampo(index, 'obrigatorio', e.target.checked)}
                                                                        className="w-4 h-4 text-primary border-border rounded focus:ring-primary"
                                                                    />
                                                                    <span className="text-sm text-foreground">Obrigatório</span>
                                                                </label>
                                                            </div>

                                                            {/* Opções — select (dropdown), multiselect e radio guardam a
                                                                mesma estrutura (array de strings). */}
                                                            {TIPOS_COM_OPCOES.includes(campo.tipo) && (
                                                                <div className="col-span-2 md:col-span-4 space-y-2 pt-2">
                                                                    <p className="text-[10px] font-bold text-muted-foreground uppercase mb-1">
                                                                        Opções (mínimo 2)
                                                                    </p>
                                                                    <div className="space-y-2">
                                                                        {(campo.opcoes || []).map((opcao, opcaoIndex) => (
                                                                            <div key={opcaoIndex} className="flex items-center gap-2">
                                                                                <input
                                                                                    type="text"
                                                                                    value={opcao}
                                                                                    onChange={e => atualizarOpcaoCampo(index, opcaoIndex, e.target.value)}
                                                                                    placeholder={`Opção ${opcaoIndex + 1}`}
                                                                                    className="w-full px-3 py-1.5 border border-border rounded-lg text-sm"
                                                                                />
                                                                                {(campo.opcoes || []).length > 2 && (
                                                                                    <button
                                                                                        type="button"
                                                                                        onClick={() => removerOpcaoCampo(index, opcaoIndex)}
                                                                                        className="shrink-0 p-1.5 text-muted-foreground hover:text-red-500 hover:bg-red-50 rounded-lg"
                                                                                        aria-label="Remover opção"
                                                                                    >
                                                                                        <Trash2 size={14} />
                                                                                    </button>
                                                                                )}
                                                                            </div>
                                                                        ))}
                                                                        <Button type="button" variant="outline" size="sm" onClick={() => adicionarOpcaoCampo(index)}>
                                                                            <Plus size={14} /> Adicionar opção
                                                                        </Button>
                                                                    </div>
                                                                </div>
                                                            )}

                                                            {/* Fórmula — só para campo calculado. Referencia outros
                                                                campos deste modelo como {variavel}; avaliada por
                                                                App\Services\FormulaCalculadaService no backend
                                                                (fonte da verdade) e por lib/formulaCalculada.ts no
                                                                front (feedback em tempo real). */}
                                                            {campo.tipo === 'calculado' && (
                                                                <div className="col-span-2 md:col-span-4 space-y-1.5 pt-2">
                                                                    <p className="text-[10px] font-bold text-muted-foreground uppercase mb-1">Fórmula</p>
                                                                    <input
                                                                        type="text"
                                                                        value={campo.formula || ''}
                                                                        onChange={e => atualizarCampo(index, 'formula', e.target.value)}
                                                                        placeholder="{valor_total} * {percentual_comissao} / 100"
                                                                        className="w-full px-3 py-1.5 border border-border rounded-lg text-sm font-mono"
                                                                    />
                                                                    <p className="text-xs text-muted-foreground">
                                                                        Use {'{variavel}'} para referenciar outro campo, números e os operadores + - * / ( ).
                                                                        {' '}
                                                                        {camposReferenciaveis(campos, index).length > 0
                                                                            ? `Campos disponíveis: ${camposReferenciaveis(campos, index).join(', ')}.`
                                                                            : 'Cadastre outros campos avulsos para referenciar aqui.'}
                                                                    </p>
                                                                </div>
                                                            )}
                                                        </div>
                                                    ) : (
                                                        <div className="pt-3 border-t border-info/20">
                                                            <p className="text-[10px] font-bold text-info uppercase mb-1">📋 Origem: Sistema</p>
                                                            <p className="text-sm text-info">
                                                                Partes → {campo.papel_parte} → {campo.campo_origem}
                                                            </p>
                                                        </div>
                                                    )}
                                                </div>
                                                <button onClick={() => removerCampo(index)} className="p-2 text-muted-foreground hover:text-red-500 hover:bg-red-50 rounded-lg">
                                                    <Trash2 size={16} />
                                                </button>
                                            </div>
                                        </div>
                                    ))}
                                </>
                            )}
                        </div>
                    )}

                    {/* Tab Preview */}
                    {activeTab === 'preview' && (
                        <div className="space-y-6">
                            {/* Document Preview Section */}
                            <div className="bg-primary/5 p-4 rounded-xl border border-primary/10">
                                <div className="flex items-center justify-between">
                                    <div>
                                        <h3 className="font-bold text-foreground flex items-center gap-2">
                                            <FileText size={18} className="text-primary" />
                                            Visualização do Documento
                                        </h3>
                                        <p className="text-sm text-muted-foreground mt-1">
                                            {tipoTemplate === 'html'
                                                ? 'Veja como o conteúdo do modelo ficará renderizado'
                                                : 'Veja o conteúdo do arquivo DOCX convertido para visualização'}
                                        </p>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={handleDocPreview}
                                        disabled={docPreviewLoading || (tipoTemplate === 'docx' && !arquivoSelecionado && !arquivoDocx) || (tipoTemplate === 'html' && !conteudoHtml.trim())}
                                        className="flex items-center gap-2 px-5 py-2.5 bg-primary text-white rounded-xl text-sm font-bold hover:bg-primary transition-all disabled:opacity-40 disabled:cursor-not-allowed shadow-lg"
                                    >
                                        {docPreviewLoading ? <Loader2 size={16} className="animate-spin" /> : <Eye size={16} />}
                                        Visualizar Modelo
                                    </button>
                                </div>

                                {!arquivoSelecionado && !arquivoDocx && tipoTemplate === 'docx' && (
                                    <p className="text-xs text-warning mt-3 bg-warning/10 px-3 py-2 rounded-lg border border-warning/20">
                                        ⚠️ Faça upload de um arquivo DOCX na aba "Dados" para visualizar o documento
                                    </p>
                                )}
                                {tipoTemplate === 'html' && !conteudoHtml.trim() && (
                                    <p className="text-xs text-warning mt-3 bg-warning/10 px-3 py-2 rounded-lg border border-warning/20">
                                        ⚠️ Escreva o conteúdo no editor na aba "Dados" para visualizar o documento
                                    </p>
                                )}
                            </div>

                            <div className="border-t pt-4">
                                <div className="bg-primary/5 p-4 rounded-xl">
                                    <h3 className="font-bold text-foreground flex items-center gap-2">
                                        <Settings size={18} className="text-primary" />
                                        Preview do Formulário de Geração
                                    </h3>
                                    <p className="text-sm text-muted-foreground mt-1">
                                        É assim que o formulário aparecerá quando alguém for gerar um contrato com este modelo
                                    </p>
                                </div>
                            </div>

                            {/* Selects de Partes */}
                            {campos.some(c => c.papel_parte === 'contratante') && (
                                <div className="space-y-2">
                                    <label className="block text-sm font-bold text-primary flex items-center gap-2">
                                        <Users size={16} />
                                        Selecione o Contratante
                                    </label>
                                    <Select
                                        value={partes.find(p => p.id === parteSelecionadaContratante) ? {
                                            value: parteSelecionadaContratante,
                                            label: `${partes.find(p => p.id === parteSelecionadaContratante)?.nome_fantasia || partes.find(p => p.id === parteSelecionadaContratante)?.razao_social} - ${partes.find(p => p.id === parteSelecionadaContratante)?.documento}`
                                        } : null}
                                        onChange={(option) => setParteSelecionadaContratante(option?.value || null)}
                                        options={partes.map(p => ({
                                            value: p.id,
                                            label: `${p.nome_fantasia || p.razao_social} - ${p.documento}`
                                        }))}
                                        placeholder="Digite para buscar..."
                                        isClearable
                                        isSearchable
                                        noOptionsMessage={() => "Nenhuma parte encontrada"}
                                        className="react-select-container"
                                        classNamePrefix="react-select"
                                        styles={{
                                            control: (base, state) => ({
                                                ...base,
                                                borderRadius: '0.75rem',
                                                borderColor: state.isFocused ? 'var(--primary)' : 'var(--border)',
                                                backgroundColor: 'var(--card)',
                                                padding: '4px',
                                                boxShadow: 'none',
                                                '&:hover': { borderColor: 'var(--primary)' }
                                            }),
                                            option: (base, state) => ({
                                                ...base,
                                                backgroundColor: state.isSelected ? 'var(--primary)' : state.isFocused ? 'var(--accent)' : 'var(--card)',
                                                color: state.isSelected ? 'var(--primary-foreground)' : 'var(--foreground)'
                                            }),
                                            singleValue: (base) => ({ ...base, color: 'var(--foreground)' }),
                                            menu: (base) => ({ ...base, backgroundColor: 'var(--card)' }),
                                        }}
                                    />
                                </div>
                            )}

                            {campos.some(c => c.papel_parte === 'contratado') && (
                                <div className="space-y-2">
                                    <label className="block text-sm font-bold text-primary flex items-center gap-2">
                                        <Users size={16} />
                                        Selecione o Contratado
                                    </label>
                                    <Select
                                        value={partes.find(p => p.id === parteSelecionadaContratado) ? {
                                            value: parteSelecionadaContratado,
                                            label: `${partes.find(p => p.id === parteSelecionadaContratado)?.nome_fantasia || partes.find(p => p.id === parteSelecionadaContratado)?.razao_social} - ${partes.find(p => p.id === parteSelecionadaContratado)?.documento}`
                                        } : null}
                                        onChange={(option) => setParteSelecionadaContratado(option?.value || null)}
                                        options={partes.map(p => ({
                                            value: p.id,
                                            label: `${p.nome_fantasia || p.razao_social} - ${p.documento}`
                                        }))}
                                        placeholder="Digite para buscar..."
                                        isClearable
                                        isSearchable
                                        noOptionsMessage={() => "Nenhuma parte encontrada"}
                                        className="react-select-container"
                                        classNamePrefix="react-select"
                                        styles={{
                                            control: (base, state) => ({
                                                ...base,
                                                borderRadius: '0.75rem',
                                                borderColor: state.isFocused ? 'var(--primary)' : 'var(--border)',
                                                backgroundColor: 'var(--card)',
                                                padding: '4px',
                                                boxShadow: 'none',
                                                '&:hover': { borderColor: 'var(--primary)' }
                                            }),
                                            option: (base, state) => ({
                                                ...base,
                                                backgroundColor: state.isSelected ? 'var(--primary)' : state.isFocused ? 'var(--accent)' : 'var(--card)',
                                                color: state.isSelected ? 'var(--primary-foreground)' : 'var(--foreground)'
                                            }),
                                            singleValue: (base) => ({ ...base, color: 'var(--foreground)' }),
                                            menu: (base) => ({ ...base, backgroundColor: 'var(--card)' }),
                                        }}
                                    />
                                </div>
                            )}

                            {/* Campos Avulsos */}
                            {campos.filter(c => c.origem === 'avulsa').length > 0 && (
                                <div className="border-t pt-4 mt-4">
                                    <p className="text-sm font-bold text-muted-foreground mb-4">Campos para Preenchimento:</p>
                                    <div className="flex flex-wrap gap-4">
                                        {campos.filter(c => c.origem === 'avulsa').map((campo, index) => {
                                            // Calcular a largura baseada no tamanho (porcentagem)
                                            const widthStyle = { width: `calc(${campo.tamanho}% - 1rem)` };

                                            return (
                                                <div key={index} className="space-y-1" style={widthStyle}>
                                                    <label className="flex items-center gap-1.5 text-sm font-medium text-foreground">
                                                        {campo.label}
                                                        {campo.obrigatorio && <span className="text-red-500 ml-1">*</span>}
                                                        <span className="text-xs text-muted-foreground ml-2">({campo.tamanho}%)</span>
                                                        {campo.texto_ajuda && (
                                                            <span title={campo.texto_ajuda} className="inline-flex cursor-help text-muted-foreground">
                                                                <HelpCircle size={14} aria-hidden="true" />
                                                            </span>
                                                        )}
                                                    </label>
                                                    {campo.tipo === 'textarea' ? (
                                                        <textarea
                                                            className="w-full px-3 py-2 border border-border rounded-lg text-sm"
                                                            placeholder={`Digite ${campo.label.toLowerCase()}...`}
                                                            rows={3}
                                                        />
                                                    ) : campo.tipo === 'moeda' ? (
                                                        <div className="relative">
                                                            <span className="absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground text-sm">R$</span>
                                                            <input
                                                                type="text"
                                                                className="w-full pl-10 pr-3 py-2 border border-border rounded-lg text-sm"
                                                                placeholder="0,00"
                                                            />
                                                        </div>
                                                    ) : campo.tipo === 'percentual' ? (
                                                        <div className="relative">
                                                            <input
                                                                type="text"
                                                                className="w-full pl-3 pr-8 py-2 border border-border rounded-lg text-sm"
                                                                placeholder="0 a 100"
                                                            />
                                                            <span className="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground text-sm">%</span>
                                                        </div>
                                                    ) : campo.tipo === 'data' ? (
                                                        <input
                                                            type="date"
                                                            className="w-full px-3 py-2 border border-border rounded-lg text-sm"
                                                        />
                                                    ) : campo.tipo === 'calculado' ? (
                                                        <input
                                                            type="text"
                                                            disabled
                                                            readOnly
                                                            placeholder="Calculado automaticamente"
                                                            className="w-full px-3 py-2 border border-border rounded-lg text-sm bg-muted text-muted-foreground cursor-not-allowed"
                                                        />
                                                    ) : campo.tipo === 'checkbox' ? (
                                                        <label className="flex items-center gap-2 py-2 text-sm text-muted-foreground">
                                                            <input type="checkbox" className="w-4 h-4 accent-primary" /> Sim / Não
                                                        </label>
                                                    ) : campo.tipo === 'select' ? (
                                                        <select className="h-9 w-full rounded-lg border border-border bg-transparent px-3 text-sm">
                                                            <option value="">Selecione...</option>
                                                            {(campo.opcoes || []).map(op => <option key={op} value={op}>{op}</option>)}
                                                        </select>
                                                    ) : campo.tipo === 'radio' ? (
                                                        <div className="flex flex-wrap gap-x-4 gap-y-1 py-1">
                                                            {(campo.opcoes || []).map(op => (
                                                                <label key={op} className="flex items-center gap-1.5 text-sm text-muted-foreground">
                                                                    <input type="radio" name={`preview-${index}`} className="accent-primary" /> {op}
                                                                </label>
                                                            ))}
                                                        </div>
                                                    ) : campo.tipo === 'multiselect' ? (
                                                        <div className="flex flex-wrap gap-x-4 gap-y-1 py-1">
                                                            {(campo.opcoes || []).map(op => (
                                                                <label key={op} className="flex items-center gap-1.5 text-sm text-muted-foreground">
                                                                    <input type="checkbox" className="accent-primary" /> {op}
                                                                </label>
                                                            ))}
                                                        </div>
                                                    ) : (
                                                        <input
                                                            type={campo.tipo === 'numero' ? 'number' : 'text'}
                                                            className="w-full px-3 py-2 border border-border rounded-lg text-sm"
                                                            placeholder={`Digite ${campo.label.toLowerCase()}...`}
                                                        />
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                </div>
                            )}

                            {campos.length === 0 && (
                                <div className="text-center py-12 text-muted-foreground">
                                    <Settings className="mx-auto text-muted-foreground mb-4" size={48} />
                                    <p>{tipoTemplate === 'docx' ? 'Faça upload de um DOCX' : 'Escreva o conteúdo no editor'} na aba "Dados" para configurar os campos</p>
                                </div>
                            )}

                            {/* Document Preview Modal */}
                            {showDocPreview && (
                                <DocumentViewer
                                    htmlContent={docPreviewType === 'html' ? docPreviewHtml : undefined}
                                    buffer={docPreviewType === 'docx' ? (docPreviewBuffer || undefined) : undefined}
                                    fileType={docPreviewType}
                                    title={`Preview: ${formNome || 'Modelo'}`}
                                    onClose={() => { setShowDocPreview(false); setDocPreviewBuffer(null); }}
                                />
                            )}
                        </div>
                    )}
                </div>
            </div>

            {/* Modal de Comparação de Variáveis */}
            {showComparacao && comparacaoData && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
                    <div className="bg-card rounded-lg shadow-lg w-full max-w-2xl max-h-[80vh] flex flex-col">
                        <div className="p-6 border-b border-border">
                            <div className="flex items-center gap-3">
                                <div className="p-2.5 bg-primary/10 rounded-xl">
                                    <GitCompare className="text-primary" size={22} />
                                </div>
                                <div>
                                    <h3 className="text-lg font-black text-foreground">Comparação de Variáveis</h3>
                                    <p className="text-xs text-muted-foreground">Novo arquivo vs. campos configurados</p>
                                </div>
                            </div>
                        </div>

                        <div className="p-6 overflow-y-auto space-y-5 flex-1">
                            {/* Resumo */}
                            <div className="grid grid-cols-3 gap-3">
                                <div className="bg-blue-50 rounded-xl p-3 text-center border border-blue-200">
                                    <p className="text-2xl font-black text-blue-700">{comparacaoData.mantidos.length}</p>
                                    <p className="text-xs font-bold text-blue-600">Mantidos</p>
                                </div>
                                <div className="bg-green-50 rounded-xl p-3 text-center border border-green-200">
                                    <p className="text-2xl font-black text-green-700">{comparacaoData.novos.length}</p>
                                    <p className="text-xs font-bold text-green-600">Novos</p>
                                </div>
                                <div className="bg-red-50 rounded-xl p-3 text-center border border-red-200">
                                    <p className="text-2xl font-black text-red-700">{comparacaoData.removidos.length}</p>
                                    <p className="text-xs font-bold text-red-600">Removidos</p>
                                </div>
                            </div>

                            {/* Mantidos */}
                            {comparacaoData.mantidos.length > 0 && (
                                <div>
                                    <h4 className="text-sm font-bold text-blue-700 mb-2 flex items-center gap-2">
                                        <RefreshCw size={14} /> Variáveis mantidas (configurações preservadas)
                                    </h4>
                                    <div className="space-y-1">
                                        {comparacaoData.mantidos.map(v => (
                                            <div key={v.variavel} className="flex items-center gap-2 px-3 py-1.5 bg-blue-50 rounded-lg border border-blue-100">
                                                <CheckCircle size={14} className="text-blue-500 shrink-0" />
                                                <code className="text-xs font-mono text-blue-800">{`{{${v.variavel}}}`}</code>
                                                <span className="text-xs text-muted-foreground">— {v.label}</span>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            )}

                            {/* Novos */}
                            {comparacaoData.novos.length > 0 && (
                                <div>
                                    <h4 className="text-sm font-bold text-green-700 mb-2 flex items-center gap-2">
                                        <Plus size={14} /> Variáveis novas (serão adicionadas)
                                    </h4>
                                    <div className="space-y-1">
                                        {comparacaoData.novos.map(v => (
                                            <div key={v.variavel} className="flex items-center gap-2 px-3 py-1.5 bg-green-50 rounded-lg border border-green-100">
                                                <Plus size={14} className="text-green-500 shrink-0" />
                                                <code className="text-xs font-mono text-green-800">{`{{${v.variavel}}}`}</code>
                                                <span className="text-xs text-muted-foreground">— {v.label}</span>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            )}

                            {/* Removidos */}
                            {comparacaoData.removidos.length > 0 && (
                                <div>
                                    <h4 className="text-sm font-bold text-red-700 mb-2 flex items-center gap-2">
                                        <Minus size={14} /> Variáveis removidas (não existem no novo arquivo)
                                    </h4>
                                    <div className="space-y-1">
                                        {comparacaoData.removidos.map(v => (
                                            <div key={v.variavel} className="flex items-center gap-2 px-3 py-1.5 bg-red-50 rounded-lg border border-red-100">
                                                <Minus size={14} className="text-red-500 shrink-0" />
                                                <code className="text-xs font-mono text-red-800 line-through">{`{{${v.variavel}}}`}</code>
                                                <span className="text-xs text-muted-foreground line-through">— {v.label}</span>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            )}
                        </div>

                        <div className="p-6 border-t border-border flex justify-end gap-3">
                            <Button
                                variant="outline"
                                onClick={() => {
                                    setShowComparacao(false);
                                    setComparacaoData(null);
                                    setArquivoSelecionado(null);
                                }}
                            >
                                Cancelar
                            </Button>
                            <Button
                                onClick={() => {
                                    if (comparacaoData.camposPendentes) {
                                        setCampos(comparacaoData.camposPendentes);
                                        setActiveTab('campos');
                                        toast.success('Campos atualizados! Configurações dos campos existentes foram preservadas.');
                                    }
                                    setShowComparacao(false);
                                    setComparacaoData(null);
                                }}
                            >
                                <CheckCircle size={16} />
                                Aplicar Alterações
                            </Button>
                        </div>
                    </div>
                </div>
            )}

            {/* Actions */}
            <div className="flex justify-end gap-3">
                <Button type="button" variant="outline" onClick={handleVoltar}>
                    Cancelar
                </Button>
                {podeSalvar && (
                    <Button type="button" onClick={handleSave} disabled={salvando}>
                        {salvando ? <Loader2 size={18} className="animate-spin" /> : <Save size={18} />}
                        {isEditing ? 'Salvar Alterações' : 'Criar Modelo'}
                    </Button>
                )}
            </div>

            {/* Assistente de IA — vinculado ao editor deste modelo (gera, adiciona cláusulas e melhora o documento atual) */}
            {temModuloPlano('ia') && (
                <AiAssistantPanel
                    context={{
                        conteudoHtml,
                        campos,
                        formCategoria,
                        onApplyHtml: aplicarHtmlGeradoPorIa,
                        obterConteudoAtual,
                    }}
                />
            )}

            {/* Modal: Analisar modelo com IA */}
            {showIaModeloPrompt && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4 pointer-events-none">
                    <div className="bg-card rounded-lg shadow-lg w-full max-w-md pointer-events-auto">
                        <div className="flex items-start justify-between p-5 border-b">
                            <div className="flex items-center gap-3">
                                <div className="p-2.5 bg-primary/10 rounded-xl">
                                    <Sparkles className="text-primary" size={22} />
                                </div>
                                <div>
                                    <h3 className="text-lg font-black text-foreground">Analisar com IA?</h3>
                                    <p className="text-xs text-muted-foreground mt-0.5">{arquivoSelecionado?.name}</p>
                                </div>
                            </div>
                            <button onClick={() => setShowIaModeloPrompt(false)} className="p-2 hover:bg-muted rounded-xl">
                                <X size={18} className="text-muted-foreground" />
                            </button>
                        </div>
                        <div className="p-5">
                            <p className="text-sm text-muted-foreground leading-relaxed">
                                A IA pode ler o documento e sugerir <strong>nome</strong>, <strong>categoria</strong> e <strong>descrição</strong> para este modelo.
                                Você poderá revisar antes de salvar.
                            </p>
                        </div>
                        <div className="flex justify-end gap-2 p-5 border-t bg-muted rounded-b-2xl">
                            <button onClick={() => setShowIaModeloPrompt(false)} className="px-4 py-2 text-muted-foreground hover:text-foreground font-medium text-sm">
                                Não, continuar manualmente
                            </button>
                            <button onClick={analisarMetadadosComIa} className="flex items-center gap-2 px-5 py-2.5 bg-primary text-white rounded-xl font-bold text-sm hover:bg-primary transition-colors shadow-lg">
                                <Sparkles size={16} /> Analisar
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
};

export default ModeloFormPage;
