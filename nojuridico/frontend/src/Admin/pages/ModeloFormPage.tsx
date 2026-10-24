import React, { useState, useEffect, useRef } from 'react';
import {
    Save, Loader2, FileText, Upload, Download, RefreshCw, Settings,
    FileCode, CheckCircle, Sparkles, Bot, Send, X, Info, Users, Eye, Trash2,
    GitCompare, Plus, Minus, HelpCircle,
} from 'lucide-react';
import Select from 'react-select';
import JSZip from 'jszip';
import { modeloAdminService, aiService } from '../services/api';
import { useToast } from '../components/ToastProvider';
import RichTextEditor from '../../Empresa/components/RichTextEditor';
import DocumentViewer from '../../Empresa/components/DocumentViewer';
import { Button } from '../../components/ui/button';
import { Card, CardContent } from '../../components/ui/card';
import { Label } from '../../components/ui/label';
import { Badge } from '../../components/ui/badge';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogFooter } from '../../components/ui/dialog';
import { PageHeader } from '../../components/shell/PageHeader';
import { ehAncoraDeAssinatura } from '../../lib/variaveisAssinatura';
import { cn } from '../../lib/utils';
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
    tamanho: number;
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
// de geração renderiza esses tipos com um controle próprio (select/checkbox/
// radio/etc.) e ignora `mascara` para eles.
const TIPOS_SEM_MASCARA: TipoCampoModelo[] = ['select', 'multiselect', 'checkbox', 'radio', 'percentual', 'calculado'];

interface ModeloFormPageProps {
    modeloId?: number | null;
    onBack: () => void;
    onSaved: () => void;
}

type AiIntent = 'gerar' | 'clausula' | 'melhorar' | 'avaliar' | 'duvida';
type TabId = 'dados' | 'partes' | 'campos' | 'preview';

const inputClassName = 'w-full rounded-xl border border-input bg-transparent px-4 py-3 text-sm outline-none focus:border-ring focus:ring-[3px] focus:ring-ring/50';

const ModeloFormPage: React.FC<ModeloFormPageProps> = ({ modeloId, onBack, onSaved }) => {
    const toast = useToast();
    const isEditing = !!modeloId;

    const [loading, setLoading] = useState(!!modeloId);
    const [saving, setSaving] = useState(false);
    const [propagando, setPropagando] = useState(false);
    const [activeTab, setActiveTab] = useState<TabId>('dados');

    // Form (Tab Dados)
    const [formNome, setFormNome] = useState('');
    const [formCategoria, setFormCategoria] = useState('');
    const [formDescricao, setFormDescricao] = useState('');
    const [formVersao, setFormVersao] = useState('1.0');
    const [formAtivo, setFormAtivo] = useState(true);
    const [tipoTemplate, setTipoTemplate] = useState<'docx' | 'html'>('docx');
    const [conteudoHtml, setConteudoHtml] = useState('');
    const [arquivoAtual, setArquivoAtual] = useState<string | null>(null);
    const [arquivoSelecionado, setArquivoSelecionado] = useState<File | null>(null);
    const [categorias, setCategorias] = useState<string[]>([]);
    const [copiasCount, setCopiasCount] = useState(0);

    const fileRef = useRef<HTMLInputElement>(null);

    // Tab Partes
    const [partesLabels, setPartesLabels] = useState<Record<string, string>>({});

    // Tab Campos
    const [campos, setCampos] = useState<Campo[]>([]);
    // eslint-disable-next-line @typescript-eslint/no-unused-vars
    const [variaveisExtraidas, setVariaveisExtraidas] = useState<string[]>([]);

    // IA — análise de metadados (upload)
    const [showIaModeloPrompt, setShowIaModeloPrompt] = useState(false);
    const [iaAnalisando, setIaAnalisando] = useState(false);
    const [iaPreenchido, setIaPreenchido] = useState(false);

    // Comparação de variáveis (re-upload em edição)
    const [showComparacao, setShowComparacao] = useState(false);
    const [comparacaoData, setComparacaoData] = useState<{
        mantidos: { variavel: string; label: string }[];
        novos: { variavel: string; label: string }[];
        removidos: { variavel: string; label: string }[];
        camposPendentes: Campo[];
    } | null>(null);

    // Preview de documento
    const [showDocPreview, setShowDocPreview] = useState(false);
    const [docPreviewHtml, setDocPreviewHtml] = useState('');
    const [docPreviewBuffer, setDocPreviewBuffer] = useState<ArrayBuffer | null>(null);
    const [docPreviewType, setDocPreviewType] = useState<'html' | 'docx'>('html');
    const [docPreviewLoading, setDocPreviewLoading] = useState(false);

    // AI Chat
    const [showAiChat, setShowAiChat] = useState(false);
    const [aiMessages, setAiMessages] = useState<{ role: 'user' | 'ai'; text: string }[]>([
        { role: 'ai', text: 'Olá! Sou seu assistente jurídico. Posso ajudar a:\n\n• **Gerar um modelo completo** (já preencho título, categoria e descrição)\n• **Adicionar cláusulas** ao documento\n• **Melhorar o texto** existente\n• **Avaliar o documento** (riscos, sugestões, cláusulas faltantes)\n• **Tirar dúvidas** sobre cláusulas e termos jurídicos\n\nUse os botões abaixo ou descreva o que precisa.' },
    ]);
    const [aiInput, setAiInput] = useState('');
    const [aiLoading, setAiLoading] = useState(false);
    const aiChatEndRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        loadCategorias();
        if (modeloId) {
            loadModelo();
        } else {
            setLoading(false);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [modeloId]);

    useEffect(() => {
        if (showAiChat && aiChatEndRef.current) {
            aiChatEndRef.current.scrollIntoView({ behavior: 'smooth' });
        }
    }, [aiMessages, showAiChat, aiLoading]);

    const loadCategorias = async () => {
        try {
            const r = await modeloAdminService.categorias();
            setCategorias(r.data || []);
        } catch { /* silencioso */ }
    };

    const loadModelo = async () => {
        setLoading(true);
        try {
            const r = await modeloAdminService.get(modeloId!);
            const m = r.data;
            setFormNome(m.nome || '');
            setFormCategoria(m.categoria || '');
            setFormDescricao(m.descricao || '');
            setFormVersao(m.versao || '1.0');
            setFormAtivo(m.ativo ?? true);
            setTipoTemplate(m.tipo_template || 'docx');
            setConteudoHtml(m.conteudo_html || '');
            setArquivoAtual(m.arquivo_docx || null);
            setCampos(m.campos || []);
            setPartesLabels(m.partes_labels || {});
            setCopiasCount(m.copias_count || 0);

            // Auto-extrair variáveis do arquivo salvo se ainda não há campos
            const tipo = m.tipo_template || 'docx';
            const camposSalvos = (m.campos || []) as Campo[];
            if (tipo === 'docx' && m.arquivo_docx && camposSalvos.length === 0) {
                autoExtrairDoArquivoSalvo();
            } else if (tipo === 'html' && (m.conteudo_html || '').trim() && camposSalvos.length === 0) {
                const matches = (m.conteudo_html as string).match(/\{\{([^}]+)\}\}/g) || [];
                const vars = Array.from(new Set(matches.map((v: string) => v.replace(/[{}]/g, '').trim())));
                if (vars.length > 0) {
                    setVariaveisExtraidas(vars.map(v => `{{${v}}}`));
                    setCampos(vars.map((v, i) => inferirCampo(v, i)));
                    toast.success('Variáveis', `${vars.length} variáveis extraídas. Revise e salve.`);
                }
            }
        } catch {
            toast.error('Erro', 'Não foi possível carregar o modelo');
            onBack();
        } finally {
            setLoading(false);
        }
    };

    const autoExtrairDoArquivoSalvo = async () => {
        try {
            const r = await modeloAdminService.download(modeloId!);
            const blob = r.data as Blob;
            const zip = new JSZip();
            const content = await zip.loadAsync(blob);
            const documentXml = await content.file('word/document.xml')?.async('string');
            if (!documentXml) return;
            const textoLimpo = documentXml
                .replace(/<[^>]+>/g, '')
                .replace(/&lt;/g, '<')
                .replace(/&gt;/g, '>')
                .replace(/&amp;/g, '&');
            const regex = /\{\{([^}]+)\}\}/g;
            const variaveisSet = new Set<string>();
            for (const match of textoLimpo.matchAll(regex)) {
                variaveisSet.add(match[1].trim());
            }
            const variaveis = Array.from(variaveisSet);
            if (variaveis.length === 0) return;
            const novosCampos: Campo[] = variaveis.map((v, i) => inferirCampo(v, i));
            setVariaveisExtraidas(variaveis.map(v => `{{${v}}}`));
            setCampos(novosCampos);
            toast.success('Variáveis', `${variaveis.length} variáveis extraídas do arquivo. Revise e salve.`);
        } catch (e) {
            console.error('Falha ao auto-extrair variáveis do arquivo salvo:', e);
        }
    };

    // ----- Helpers de variáveis -----

    const titleCasePalavras = (texto: string): string => texto
        .split(' ')
        .map(w => w.length > 0 ? w.charAt(0).toUpperCase() + w.slice(1) : w)
        .join(' ');

    const formatarLabel = (variavel: string): string => {
        const matchParte = variavel.match(/^PARTE_(\d+)_(.+)$/i);
        if (matchParte) {
            const campo = titleCasePalavras(matchParte[2].replace(/_/g, ' '));
            return `Parte ${matchParte[1]} - ${campo}`;
        }
        return titleCasePalavras(variavel.replace(/_/g, ' '));
    };

    const inferirCampo = (variavel: string, ordem: number): Campo => {
        const matchParte = variavel.match(/^PARTE_(\d+)_(.+)$/i);
        const isSistema = matchParte !== null;
        const isAssinatura = ehAncoraDeAssinatura(variavel);

        let campo_origem: string | null = null;
        let papel_parte: string | null = null;
        if (matchParte) {
            campo_origem = matchParte[2];
            papel_parte = `PARTE_${matchParte[1]}`;
        }

        let tipo: Campo['tipo'] = 'texto';
        let mascara: Campo['mascara'] = 'nenhuma';
        let tamanho = 50;
        const v = variavel.toLowerCase();

        // Assinatura/rúbrica são âncoras de posicionamento, não campo pra
        // preencher — nunca aparecem na etapa "Dados" do gerar documento
        if (isAssinatura) {
            tipo = 'assinatura';
        } else if (v.includes('valor') || v.includes('preco') || v.includes('total')) {
            tipo = 'moeda'; mascara = 'moeda'; tamanho = 25;
        } else if (v.includes('data')) {
            tipo = 'data'; tamanho = 25;
        } else if (v.includes('cpf')) {
            mascara = 'cpf'; tamanho = 25;
        } else if (v.includes('cnpj')) {
            mascara = 'cnpj'; tamanho = 33;
        } else if (v.includes('cep')) {
            mascara = 'cep'; tamanho = 25;
        } else if (v.includes('telefone') || v.includes('celular') || v.includes('fone')) {
            mascara = v.includes('celular') ? 'celular' : 'telefone'; tamanho = 25;
        } else if (v.includes('descricao') || v.includes('objeto') || v.includes('clausula')) {
            tipo = 'textarea'; tamanho = 100;
        } else if (v.includes('endereco') || v.includes('logradouro')) {
            tamanho = 75;
        }

        return {
            variavel,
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
            ordem,
        };
    };

    const extrairVariaveisDoArquivo = async (file: File) => {
        try {
            const zip = new JSZip();
            const content = await zip.loadAsync(file);
            const documentXml = await content.file('word/document.xml')?.async('string');
            if (!documentXml) {
                toast.error('Erro', 'Não foi possível ler o documento DOCX');
                return;
            }

            const textoLimpo = documentXml
                .replace(/<[^>]+>/g, '')
                .replace(/&lt;/g, '<')
                .replace(/&gt;/g, '>')
                .replace(/&amp;/g, '&');

            const regex = /\{\{([^}]+)\}\}/g;
            const variaveisSet = new Set<string>();
            for (const match of textoLimpo.matchAll(regex)) {
                variaveisSet.add(match[1].trim());
            }
            const variaveisEncontradas = Array.from(variaveisSet);

            if (variaveisEncontradas.length === 0) {
                toast.warning('Variáveis', 'Nenhuma variável {{...}} encontrada no documento');
                return;
            }

            setVariaveisExtraidas(variaveisEncontradas.map(v => `{{${v}}}`));

            const camposExistentes = new Map(campos.map(c => [c.variavel, c]));
            const novosCampos: Campo[] = variaveisEncontradas.map((variavel, index) => {
                const existente = camposExistentes.get(variavel);
                if (existente) return { ...existente, ordem: index };
                return inferirCampo(variavel, index);
            });

            if (isEditing && campos.length > 0) {
                const variaveisNovas = new Set(variaveisEncontradas);
                const camposRemovidos = campos.filter(c => !variaveisNovas.has(c.variavel));

                setComparacaoData({
                    mantidos: variaveisEncontradas
                        .filter(v => camposExistentes.has(v))
                        .map(v => ({ variavel: v, label: formatarLabel(v) })),
                    novos: variaveisEncontradas
                        .filter(v => !camposExistentes.has(v))
                        .map(v => ({ variavel: v, label: formatarLabel(v) })),
                    removidos: camposRemovidos.map(c => ({ variavel: c.variavel, label: c.label })),
                    camposPendentes: novosCampos,
                });
                setShowComparacao(true);
            } else {
                setCampos(novosCampos);
                toast.success('Variáveis', `${variaveisEncontradas.length} variáveis extraídas. Configure na aba "Campos".`);
                setActiveTab('campos');
            }
        } catch (e) {
            console.error('Erro ao extrair variáveis:', e);
            toast.error('Erro', 'Falha ao processar o arquivo DOCX');
        }
    };

    const handleArquivoChange = async (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file) return;
        if (!file.name.toLowerCase().endsWith('.docx')) {
            toast.error('Erro', 'Selecione um arquivo .docx');
            return;
        }
        setArquivoSelecionado(file);
        setIaPreenchido(false);
        await extrairVariaveisDoArquivo(file);
        // Sempre oferece IA — Admin não tem checagem de plano
        setShowIaModeloPrompt(true);
    };

    const analisarComIa = async (file?: File) => {
        const f = file || arquivoSelecionado;
        if (!f) return;
        setShowIaModeloPrompt(false);
        setIaAnalisando(true);
        setIaPreenchido(false);
        try {
            const r = await aiService.analisarMetadadosModelo(f);
            if (r.data?.success && r.data?.dados) {
                const d = r.data.dados;
                let preencheu = false;
                if (d.nome && !formNome.trim()) { setFormNome(d.nome); preencheu = true; }
                if (d.categoria && !formCategoria.trim()) { setFormCategoria(d.categoria); preencheu = true; }
                if (d.descricao && !formDescricao.trim()) { setFormDescricao(d.descricao); preencheu = true; }
                setIaPreenchido(true);
                toast.success('IA', preencheu
                    ? 'Metadados preenchidos pela IA. Revise antes de salvar.'
                    : 'Os campos já estavam preenchidos. Sem alterações.');
            } else {
                toast.error('IA', r.data?.message || 'Não foi possível analisar o arquivo');
            }
        } catch (e: unknown) {
            const err = e as { response?: { data?: { message?: string } } };
            toast.error('IA', err.response?.data?.message || 'Erro ao analisar com IA');
        } finally {
            setIaAnalisando(false);
        }
    };

    // ----- Campos -----

    const atualizarCampo = (index: number, field: keyof Campo, value: string | boolean | number | string[] | null) => {
        const novos = [...campos];

        // Trocar de tipo descarta configuracao que so fazia sentido no tipo
        // anterior (opcoes/formula) — mesma regra do ModeloCamposPage.
        if (field === 'tipo') {
            novos[index] = aplicarResetAoTrocarTipo(novos[index], value as TipoCampoModelo);
        } else {
            novos[index] = { ...novos[index], [field]: value } as Campo;
        }

        setCampos(novos);
    };

    const atualizarOpcaoCampo = (index: number, opcaoIndex: number, valor: string) => {
        const novos = [...campos];
        const opcoes = [...(novos[index].opcoes || [])];
        opcoes[opcaoIndex] = valor;
        novos[index] = { ...novos[index], opcoes };
        setCampos(novos);
    };

    const adicionarOpcaoCampo = (index: number) => {
        const novos = [...campos];
        novos[index] = { ...novos[index], opcoes: [...(novos[index].opcoes || []), ''] };
        setCampos(novos);
    };

    const removerOpcaoCampo = (index: number, opcaoIndex: number) => {
        const novos = [...campos];
        novos[index] = { ...novos[index], opcoes: (novos[index].opcoes || []).filter((_, i) => i !== opcaoIndex) };
        setCampos(novos);
    };

    const removerCampo = (index: number) => {
        setCampos(campos.filter((_, i) => i !== index));
    };

    // ----- Salvar -----

    const handleSave = async () => {
        if (!formNome.trim()) {
            toast.error('Erro', 'O nome do modelo é obrigatório');
            setActiveTab('dados');
            return;
        }
        if (!isEditing && tipoTemplate === 'docx' && !arquivoSelecionado) {
            toast.error('Erro', 'Selecione um arquivo DOCX');
            setActiveTab('dados');
            return;
        }
        if (!isEditing && tipoTemplate === 'html' && !conteudoHtml.trim()) {
            toast.error('Erro', 'O conteúdo do modelo é obrigatório');
            setActiveTab('dados');
            return;
        }

        const erroOpcoesOuFormula = validarOpcoesEFormula(campos);
        if (erroOpcoesOuFormula) {
            toast.error('Erro', erroOpcoesOuFormula);
            setActiveTab('campos');
            return;
        }

        setSaving(true);
        try {
            let modeloIdSalvo = modeloId ?? null;

            const fd = new FormData();
            fd.append('nome', formNome);
            if (formCategoria) fd.append('categoria', formCategoria);
            if (formDescricao) fd.append('descricao', formDescricao);
            fd.append('versao', formVersao);
            fd.append('ativo', formAtivo ? '1' : '0');
            fd.append('tipo_template', tipoTemplate);
            fd.append('partes_labels', JSON.stringify(partesLabels));
            if (tipoTemplate === 'html') {
                fd.append('conteudo_html', conteudoHtml);
            }
            if (tipoTemplate === 'docx' && arquivoSelecionado) {
                fd.append('arquivo', arquivoSelecionado);
            }

            if (isEditing) {
                const resp = await modeloAdminService.update(modeloId!, fd);
                modeloIdSalvo = modeloId!;
                const novoCount = resp.data?.copias_count ?? copiasCount;
                setCopiasCount(novoCount);
            } else {
                const resp = await modeloAdminService.create(fd);
                modeloIdSalvo = resp.data?.modelo?.id ?? resp.data?.id ?? null;
            }

            if (modeloIdSalvo && campos.length > 0) {
                await modeloAdminService.salvarCampos(modeloIdSalvo, campos);
            }

            const novoCount = isEditing ? copiasCount : 0;
            if (isEditing && novoCount > 0) {
                if (confirm(`Este modelo está em uso por ${novoCount} empresa(s). Deseja propagar essas alterações para essas cópias? (sobrescreve nome, categoria, descrição, arquivo e campos)`)) {
                    await propagarAgora();
                    return;
                }
            }

            toast.success(isEditing ? 'Atualizado' : 'Criado', isEditing ? 'Modelo atualizado com sucesso' : 'Modelo criado com sucesso');
            onSaved();
        } catch (e: unknown) {
            const err = e as { response?: { data?: { message?: string } } };
            toast.error('Erro', err.response?.data?.message || 'Erro ao salvar modelo');
        } finally {
            setSaving(false);
        }
    };

    const propagarAgora = async () => {
        if (!modeloId) return;
        setPropagando(true);
        try {
            const r = await modeloAdminService.propagarAtualizacao(modeloId);
            toast.success('Propagado', r.data?.message || 'Cópias atualizadas');
            onSaved();
        } catch (e: unknown) {
            const err = e as { response?: { data?: { message?: string } } };
            toast.error('Erro', err.response?.data?.message || 'Erro ao propagar atualização');
        } finally {
            setPropagando(false);
        }
    };

    // ----- Preview do documento -----

    const handleDocPreview = async () => {
        setDocPreviewLoading(true);
        try {
            if (tipoTemplate === 'html') {
                if (!conteudoHtml.trim()) {
                    toast.error('Preview', 'O editor está vazio. Escreva o conteúdo primeiro.');
                    return;
                }
                setDocPreviewType('html');
                setDocPreviewHtml(conteudoHtml);
                setDocPreviewBuffer(null);
                setShowDocPreview(true);
            } else {
                if (arquivoSelecionado) {
                    const ab = await arquivoSelecionado.arrayBuffer();
                    setDocPreviewType('docx');
                    setDocPreviewBuffer(ab);
                    setDocPreviewHtml('');
                    setShowDocPreview(true);
                } else if (arquivoAtual && modeloId) {
                    const r = await modeloAdminService.download(modeloId);
                    const ab = await (r.data as Blob).arrayBuffer();
                    setDocPreviewType('docx');
                    setDocPreviewBuffer(ab);
                    setDocPreviewHtml('');
                    setShowDocPreview(true);
                } else {
                    toast.error('Preview', 'Selecione um arquivo DOCX primeiro na aba "Dados"');
                }
            }
        } catch (e) {
            console.error('Erro preview:', e);
            toast.error('Preview', 'Erro ao gerar pré-visualização');
        } finally {
            setDocPreviewLoading(false);
        }
    };

    const baixarArquivo = async () => {
        if (!modeloId) return;
        try {
            const r = await modeloAdminService.download(modeloId);
            const url = URL.createObjectURL(r.data);
            const a = document.createElement('a');
            a.href = url;
            a.download = `${formNome || 'modelo'}.docx`;
            a.click();
            URL.revokeObjectURL(url);
        } catch {
            toast.error('Erro', 'Não foi possível baixar o arquivo');
        }
    };

    // ----- AI Chat (mantido) -----

    const detectAiIntent = (msg: string): AiIntent => {
        const m = msg.toLowerCase();
        const hasContent = !!conteudoHtml.trim();
        if (/^(o que [eé]|o q [eé]|o q\?|explique|explica|como funciona|para que serve|d[uú]vida|quando usar)/.test(m)) return 'duvida';
        if (hasContent && /(avali|revise|analise|checagem|review|critique|aponte falhas|pontos fracos|riscos)/.test(m)) return 'avaliar';
        if (hasContent && /(melhor|corrij|ajust|aprimor|otimiz|reescrev)/.test(m)) return 'melhorar';
        if (hasContent && /(cl[aá]usula|adicione|inserir|incluir uma|acrescent)/.test(m)) return 'clausula';
        return 'gerar';
    };

    const extractVariaveis = (html: string): string[] => {
        const matches = html.match(/\{\{([^}]+)\}\}/g) || [];
        return Array.from(new Set(matches.map(v => v.replace(/[{}]/g, '').trim())));
    };

    const extractAndSetCampos = (html: string) => {
        const matches = html.match(/\{\{([^}]+)\}\}/g);
        if (!matches) return;
        const vars = Array.from(new Set(matches.map(m => m.replace(/\{\{|\}\}/g, '').trim())));
        setVariaveisExtraidas(vars);
        const existing = new Set(campos.map(c => c.variavel));
        let maxOrdem = campos.length > 0 ? Math.max(...campos.map(c => c.ordem)) : -1;
        const novos = [...campos];
        let changed = false;
        for (const v of vars) {
            if (!existing.has(v) && !v.startsWith('PARTE_')) {
                maxOrdem++;
                novos.push(inferirCampo(v, maxOrdem));
                changed = true;
            }
        }
        if (changed) setCampos(novos);
    };

    const sendAiMessage = async (forcedIntent?: AiIntent, customMsg?: string) => {
        const userMsg = (customMsg ?? aiInput).trim();
        if (!userMsg || aiLoading) return;
        setAiMessages(prev => [...prev, { role: 'user', text: userMsg }]);
        if (!customMsg) setAiInput('');
        setAiLoading(true);

        const intent: AiIntent = forcedIntent || detectAiIntent(userMsg);
        const variaveisExistentes = extractVariaveis(conteudoHtml);

        try {
            if (intent === 'gerar') {
                const r = await aiService.gerarModelo({
                    descricao: userMsg,
                    categoria: formCategoria || undefined,
                    variaveis: variaveisExistentes,
                });
                if (r.data?.success && r.data.html) {
                    const meta = r.data.metadados || {};
                    setTipoTemplate('html');
                    setConteudoHtml(r.data.html);
                    if (!formNome.trim() && meta.nome) setFormNome(meta.nome);
                    if (!formCategoria.trim() && meta.categoria) setFormCategoria(meta.categoria);
                    if (!formDescricao.trim() && meta.descricao) setFormDescricao(meta.descricao);
                    extractAndSetCampos(r.data.html);
                    let resposta = 'Pronto! Gerei o modelo no editor.';
                    if (meta.nome || meta.categoria) {
                        resposta += '\n\nSugeri:';
                        if (meta.nome) resposta += `\n• **Título:** ${meta.nome}`;
                        if (meta.categoria) resposta += `\n• **Categoria:** ${meta.categoria}`;
                        resposta += '\n\nRevise e ajuste antes de salvar.';
                    }
                    setAiMessages(prev => [...prev, { role: 'ai', text: resposta }]);
                } else {
                    setAiMessages(prev => [...prev, { role: 'ai', text: r.data?.message || 'Não consegui gerar agora.' }]);
                }
            } else if (intent === 'clausula') {
                const r = await aiService.sugerirClausula({
                    descricao: userMsg,
                    contexto: conteudoHtml,
                    variaveis: variaveisExistentes,
                });
                if (r.data?.success && r.data.html) {
                    setTipoTemplate('html');
                    const novoHtml = (conteudoHtml || '') + '\n' + r.data.html;
                    setConteudoHtml(novoHtml);
                    extractAndSetCampos(novoHtml);
                    setAiMessages(prev => [...prev, { role: 'ai', text: 'Cláusula adicionada ao final do documento.' }]);
                } else {
                    setAiMessages(prev => [...prev, { role: 'ai', text: r.data?.message || 'Não consegui gerar a cláusula.' }]);
                }
            } else if (intent === 'melhorar') {
                if (!conteudoHtml.trim()) {
                    setAiMessages(prev => [...prev, { role: 'ai', text: 'Para melhorar, preciso de um conteúdo no editor. Gere um modelo ou troque para o modo "Criar no Editor" primeiro.' }]);
                } else {
                    const r = await aiService.melhorar({
                        html: conteudoHtml,
                        instrucao: userMsg,
                        variaveis: variaveisExistentes,
                    });
                    if (r.data?.success && r.data.html) {
                        setConteudoHtml(r.data.html);
                        extractAndSetCampos(r.data.html);
                        setAiMessages(prev => [...prev, { role: 'ai', text: 'Documento atualizado com as melhorias.' }]);
                    } else {
                        setAiMessages(prev => [...prev, { role: 'ai', text: r.data?.message || 'Não consegui melhorar.' }]);
                    }
                }
            } else if (intent === 'avaliar') {
                if (!conteudoHtml.trim()) {
                    setAiMessages(prev => [...prev, { role: 'ai', text: 'Para avaliar, preciso de um conteúdo no editor. Gere um modelo primeiro ou cole o texto no modo "Criar no Editor".' }]);
                } else {
                    const r = await aiService.avaliar({
                        html: conteudoHtml,
                        foco: customMsg ? undefined : userMsg,
                    });
                    if (r.data?.success && r.data.texto) {
                        setAiMessages(prev => [...prev, { role: 'ai', text: r.data.texto }]);
                    } else {
                        setAiMessages(prev => [...prev, { role: 'ai', text: r.data?.message || 'Não consegui avaliar.' }]);
                    }
                }
            } else {
                const r = await aiService.tirarDuvida({
                    pergunta: userMsg,
                    contexto: conteudoHtml || undefined,
                });
                if (r.data?.success && r.data.texto) {
                    setAiMessages(prev => [...prev, { role: 'ai', text: r.data.texto }]);
                } else {
                    setAiMessages(prev => [...prev, { role: 'ai', text: r.data?.message || 'Não consegui responder.' }]);
                }
            }
        } catch (e: unknown) {
            const err = e as { response?: { data?: { message?: string } } };
            setAiMessages(prev => [...prev, { role: 'ai', text: err.response?.data?.message || 'Erro ao chamar a IA. Verifique a configuração de IA.' }]);
        } finally {
            setAiLoading(false);
        }
    };

    const acoesRapidas: { label: string; intent: AiIntent; prompt?: string; ask?: string }[] = [
        { label: 'Gerar modelo', intent: 'gerar', ask: 'Que tipo de documento você quer gerar? Ex: contrato de aluguel residencial, NDA, prestação de serviços...' },
        { label: 'Adicionar cláusula', intent: 'clausula', ask: 'Qual cláusula você quer adicionar? Ex: cláusula de multa por atraso, foro de eleição, confidencialidade...' },
        { label: 'Melhorar texto', intent: 'melhorar', ask: 'Como devo melhorar o documento? Ex: deixar mais formal, adicionar proteções para o contratante, simplificar...' },
        { label: 'Avaliar documento', intent: 'avaliar', prompt: 'Avalie o documento atual e aponte pontos fortes, riscos e cláusulas que podem estar faltando.' },
        { label: 'Tirar dúvida', intent: 'duvida', ask: 'Qual sua dúvida? Ex: o que é cláusula penal? Quando usar foro de eleição?' },
    ];

    const acaoRapida = (a: typeof acoesRapidas[0]) => {
        if (a.prompt) {
            sendAiMessage(a.intent, a.prompt);
        } else if (a.ask) {
            setAiMessages(prev => [...prev, { role: 'ai', text: a.ask! }]);
            setAiInput('');
        }
    };

    // ----- Selects (campos tab) -----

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

    const selectStyles = {
        control: (base: Record<string, unknown>, state: { isFocused: boolean }) => ({
            ...base,
            borderRadius: '0.5rem',
            borderColor: state.isFocused ? 'var(--ring)' : 'var(--border)',
            minHeight: '34px',
            boxShadow: 'none',
            fontSize: '0.875rem',
        }),
        option: (base: Record<string, unknown>, state: { isSelected: boolean; isFocused: boolean }) => ({
            ...base,
            fontSize: '0.875rem',
            backgroundColor: state.isSelected ? 'var(--primary)' : state.isFocused ? 'var(--accent)' : 'var(--card)',
            color: state.isSelected ? 'var(--primary-foreground)' : 'var(--foreground)',
        }),
        menu: (base: Record<string, unknown>) => ({ ...base, borderRadius: '0.5rem', zIndex: 9999 }),
        menuPortal: (base: Record<string, unknown>) => ({ ...base, zIndex: 9999 }),
    };

    if (loading) {
        return (
            <div className="flex items-center justify-center h-64">
                <Loader2 size={32} className="animate-spin text-primary" />
            </div>
        );
    }

    const tabs: { id: TabId; label: string; icon: React.ComponentType<{ size?: number }>; count?: number }[] = [
        { id: 'dados', label: 'Dados', icon: FileText },
        { id: 'partes', label: 'Partes', icon: Users },
        { id: 'campos', label: 'Campos', icon: Settings, count: campos.length },
        { id: 'preview', label: 'Preview', icon: Eye },
    ];

    return (
        <div className="space-y-6 pb-24">
            {/* Header */}
            <PageHeader
                level="section"
                onBack={onBack}
                title={isEditing ? 'Editar Modelo' : 'Novo Modelo'}
                description={isEditing ? 'Atualize o modelo. Você pode propagar as alterações para as empresas que já possuem cópia.' : 'Cadastre um novo modelo de documento'}
                actions={
                    <Button type="button" variant="outline" onClick={() => setShowAiChat(true)} className="whitespace-nowrap">
                        <Sparkles size={16} /> Assistente IA
                    </Button>
                }
            />

            {isEditing && copiasCount > 0 && (
                <Alert className="border-warning/30 bg-warning/10 text-warning [&>svg]:text-warning">
                    <RefreshCw />
                    <AlertDescription className="flex flex-wrap items-center justify-between gap-3 text-warning">
                        <div>
                            <p className="font-semibold">Este modelo está em uso por {copiasCount} empresa(s).</p>
                            <p className="mt-1 text-xs opacity-90">
                                Ao salvar mudanças, você poderá optar por propagá-las para essas cópias.
                            </p>
                        </div>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            className="border-warning/40 text-warning hover:bg-warning/10"
                            onClick={() => {
                                if (confirm(`Atualizar agora as ${copiasCount} cópia(s) com o estado atual deste modelo?`)) propagarAgora();
                            }}
                            disabled={propagando}
                        >
                            {propagando ? <Loader2 size={14} className="animate-spin" /> : <RefreshCw size={14} />}
                            Propagar agora
                        </Button>
                    </AlertDescription>
                </Alert>
            )}

            {/* Tabs */}
            <Card className="shadow-none">
                <div className="flex border-b border-border">
                    {tabs.map(tab => {
                        const Icon = tab.icon;
                        const active = activeTab === tab.id;
                        return (
                            <button
                                key={tab.id}
                                onClick={() => setActiveTab(tab.id)}
                                className={cn(
                                    'flex flex-1 items-center justify-center gap-2 px-6 py-4 text-sm font-medium transition-all',
                                    active ? 'border-b-2 border-primary bg-primary/5 text-primary' : 'text-muted-foreground hover:bg-muted hover:text-foreground'
                                )}
                            >
                                <Icon size={18} />
                                {tab.label}
                                {tab.count !== undefined && tab.count > 0 && (
                                    <Badge variant="outline" className="border-transparent bg-primary/10 text-primary">{tab.count}</Badge>
                                )}
                            </button>
                        );
                    })}
                </div>

                <CardContent className="p-6">
                    {/* Tab Dados */}
                    {activeTab === 'dados' && (
                        <div className="space-y-6">
                            <div className="space-y-2">
                                <Label>
                                    Nome do Modelo <span className="text-destructive">*</span>
                                </Label>
                                <input
                                    type="text"
                                    value={formNome}
                                    onChange={e => setFormNome(e.target.value)}
                                    placeholder="Ex: Contrato de Prestação de Serviços"
                                    className={inputClassName}
                                />
                            </div>

                            <div className="grid grid-cols-1 gap-6 md:grid-cols-2">
                                <div className="space-y-2">
                                    <Label>Categoria</Label>
                                    <Select
                                        isClearable
                                        isSearchable
                                        placeholder="Selecione ou digite..."
                                        value={formCategoria ? { value: formCategoria, label: formCategoria } : null}
                                        onChange={(opt) => setFormCategoria(opt?.value || '')}
                                        options={categorias.map(c => ({ value: c, label: c }))}
                                        noOptionsMessage={() => 'Nenhuma categoria. Cadastre em "Cat. Modelos".'}
                                        styles={{
                                            control: (base, state) => ({
                                                ...base,
                                                minHeight: '46px',
                                                borderColor: state.isFocused ? 'var(--ring)' : 'var(--border)',
                                                borderRadius: '0.75rem',
                                                boxShadow: 'none',
                                            }),
                                            menu: (base) => ({ ...base, borderRadius: '0.75rem', zIndex: 30 }),
                                            option: (base, state) => ({
                                                ...base,
                                                backgroundColor: state.isSelected ? 'var(--primary)' : state.isFocused ? 'var(--accent)' : 'var(--card)',
                                                color: state.isSelected ? 'var(--primary-foreground)' : 'var(--foreground)',
                                            }),
                                        }}
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label>Versão</Label>
                                    <input
                                        type="text"
                                        value={formVersao}
                                        onChange={e => setFormVersao(e.target.value)}
                                        placeholder="1.0"
                                        className={inputClassName}
                                    />
                                </div>
                            </div>

                            <div className="space-y-2">
                                <Label>Descrição</Label>
                                <textarea
                                    value={formDescricao}
                                    onChange={e => setFormDescricao(e.target.value)}
                                    placeholder="Descreva o objetivo e uso deste modelo..."
                                    rows={3}
                                    className={cn(inputClassName, 'resize-none')}
                                />
                            </div>

                            <div className="space-y-4">
                                <Label>
                                    Método de Criação {!isEditing && <span className="text-destructive">*</span>}
                                </Label>

                                <div className="flex gap-3">
                                    <button type="button" onClick={() => setTipoTemplate('docx')}
                                        className={cn(
                                            'flex flex-1 items-center justify-center gap-3 rounded-xl border-2 p-4 transition-all',
                                            tipoTemplate === 'docx' ? 'border-primary bg-primary/5 text-primary' : 'border-border text-muted-foreground hover:border-foreground/20'
                                        )}>
                                        <Upload size={20} />
                                        <div className="text-left">
                                            <p className="text-sm font-semibold">Upload DOCX</p>
                                            <p className="text-xs opacity-70">Enviar arquivo Word</p>
                                        </div>
                                    </button>
                                    <button type="button" onClick={() => setTipoTemplate('html')}
                                        className={cn(
                                            'flex flex-1 items-center justify-center gap-3 rounded-xl border-2 p-4 transition-all',
                                            tipoTemplate === 'html' ? 'border-primary bg-primary/5 text-primary' : 'border-border text-muted-foreground hover:border-foreground/20'
                                        )}>
                                        <FileCode size={20} />
                                        <div className="text-left">
                                            <p className="text-sm font-semibold">Criar no Editor</p>
                                            <p className="text-xs opacity-70">Editor visual integrado</p>
                                        </div>
                                    </button>
                                </div>

                                {tipoTemplate === 'docx' && (
                                    <div className="space-y-3">
                                        {arquivoAtual && modeloId && (
                                            <div className="flex items-center gap-3 rounded-xl bg-muted p-3">
                                                <FileText size={20} className="text-muted-foreground" />
                                                <span className="flex-1 text-sm font-medium">Arquivo atual</span>
                                                <Button type="button" size="sm" onClick={baixarArquivo}>
                                                    <Download size={14} /> Baixar
                                                </Button>
                                            </div>
                                        )}

                                        <div className="flex flex-wrap items-center gap-3">
                                            <input
                                                ref={fileRef}
                                                type="file"
                                                accept=".docx"
                                                onChange={handleArquivoChange}
                                                className="hidden"
                                            />
                                            <Button type="button" variant="outline" onClick={() => fileRef.current?.click()}
                                                className="border-dashed">
                                                <Upload size={18} />
                                                {isEditing ? 'Selecionar novo arquivo' : 'Selecionar arquivo .docx'}
                                            </Button>
                                            {arquivoSelecionado && (
                                                <div className="flex items-center gap-2">
                                                    <span className="text-sm font-medium text-success">{arquivoSelecionado.name}</span>
                                                    <CheckCircle size={16} className="text-success" />
                                                </div>
                                            )}
                                            {arquivoSelecionado && !iaAnalisando && !iaPreenchido && (
                                                <Button type="button" size="sm" variant="outline" onClick={() => setShowIaModeloPrompt(true)}>
                                                    <Sparkles size={14} /> Analisar com IA
                                                </Button>
                                            )}
                                        </div>

                                        {iaAnalisando && (
                                            <div className="flex items-center gap-2 rounded-xl border border-primary/20 bg-primary/5 px-3 py-2 text-sm text-primary">
                                                <Loader2 size={16} className="animate-spin" />
                                                <span>Analisando com IA... isso pode levar alguns segundos.</span>
                                            </div>
                                        )}
                                        {iaPreenchido && !iaAnalisando && (
                                            <div className="flex items-center gap-2 rounded-xl border border-primary/20 bg-primary/5 px-3 py-2 text-sm text-primary">
                                                <Sparkles size={16} />
                                                <span>Campos preenchidos pela IA. Revise antes de salvar.</span>
                                            </div>
                                        )}
                                        <p className="text-xs text-muted-foreground">
                                            O sistema irá extrair automaticamente as variáveis {'{{nome_variavel}}'} do documento.
                                        </p>
                                    </div>
                                )}

                                {tipoTemplate === 'html' && (
                                    <div className="space-y-3">
                                        <div className="h-[600px]">
                                            <RichTextEditor
                                                content={conteudoHtml}
                                                showVariables={true}
                                                showPageSettings={true}
                                                onChange={(html: string) => {
                                                    setConteudoHtml(html);
                                                    extractAndSetCampos(html);
                                                }}
                                                placeholder="Comece a escrever seu modelo aqui... Use o botão 'Inserir Variável' na barra de ferramentas para adicionar campos dinâmicos."
                                            />
                                        </div>
                                        <p className="text-xs text-muted-foreground">
                                            Use o botão "Inserir Variável" na barra de ferramentas para adicionar campos dinâmicos como {'{{PARTE_1_nome}}'} ou variáveis personalizadas.
                                        </p>
                                    </div>
                                )}
                            </div>

                            <div className="flex items-center gap-3">
                                <label className="relative inline-flex items-center cursor-pointer">
                                    <input type="checkbox" checked={formAtivo} onChange={e => setFormAtivo(e.target.checked)} className="sr-only peer" />
                                    <div className="peer h-6 w-11 rounded-full bg-muted transition-all after:absolute after:top-[2px] after:start-[2px] after:size-5 after:rounded-full after:border after:border-border after:bg-background after:transition-all after:content-[''] peer-checked:bg-primary peer-checked:after:translate-x-full peer-checked:after:border-white peer-focus:outline-none peer-focus:ring-[3px] peer-focus:ring-ring/30"></div>
                                </label>
                                <span className="text-sm font-medium">Modelo ativo</span>
                            </div>

                            {/* Painel de Variáveis Disponíveis */}
                            <Card className="mt-6 shadow-none">
                                <CardContent className="p-5">
                                    <h3 className="mb-4 flex items-center gap-2 text-sm font-semibold">
                                        <Info size={16} className="text-primary" />
                                        Variáveis Disponíveis para o Word
                                    </h3>
                                    <p className="mb-4 text-xs text-muted-foreground">
                                        Copie e cole estas variáveis no seu documento Word. Elas serão substituídas automaticamente ao gerar o contrato na empresa.
                                    </p>

                                    {/* Assinatura/Rúbrica (DocuSign) */}
                                    <div className="mb-4 rounded-xl border border-primary/30 bg-primary/5 p-3">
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
                                                    className="truncate rounded border border-primary/20 px-1.5 py-0.5 text-center font-mono text-[9px] text-primary transition-colors hover:bg-primary/10"
                                                    onClick={() => { navigator.clipboard.writeText(texto); toast.success('Copiado', `${texto} copiada`); }}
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
                                                    className="truncate rounded border border-primary/20 px-1.5 py-0.5 text-center font-mono text-[9px] text-primary transition-colors hover:bg-primary/10"
                                                    onClick={() => { navigator.clipboard.writeText(`{{ASSINATURA_${num}}}`); toast.success('Copiado', `{{ASSINATURA_${num}}} copiada`); }}
                                                    title={`Assinatura do ${num}º signatário - Clique para copiar`}
                                                >
                                                    {`{{ASSINATURA_${num}}}`}
                                                </code>
                                            ))}
                                            {Array.from({ length: 6 }, (_, i) => i + 1).map(num => (
                                                <code
                                                    key={`rubrica-${num}`}
                                                    className="truncate rounded border border-primary/20 px-1.5 py-0.5 text-center font-mono text-[9px] text-primary transition-colors hover:bg-primary/10"
                                                    onClick={() => { navigator.clipboard.writeText(`{{RUBRICA_${num}}}`); toast.success('Copiado', `{{RUBRICA_${num}}} copiada`); }}
                                                    title={`Rúbrica do ${num}º signatário - Clique para copiar`}
                                                >
                                                    {`{{RUBRICA_${num}}}`}
                                                </code>
                                            ))}
                                        </div>
                                    </div>

                                    <div className="mb-4 rounded-xl border border-warning/30 bg-warning/10 p-3">
                                        <p className="mb-2 text-xs font-semibold text-warning">Compatibilidade PF/PJ:</p>
                                        <ul className="space-y-1 text-[10px] text-warning">
                                            <li><code className="rounded bg-warning/15 px-1 font-mono">nome_fantasia</code> - <strong>Para PF:</strong> Nome completo da pessoa física</li>
                                            <li><code className="rounded bg-warning/15 px-1 font-mono">razao_social</code> - <strong>Para PJ:</strong> Razão social da empresa</li>
                                            <li><code className="rounded bg-warning/15 px-1 font-mono font-bold text-success">_nome</code> - <strong>Automático:</strong> Usa nome_fantasia para PF e razao_social para PJ</li>
                                            <li><code className="rounded bg-warning/15 px-1 font-mono">estado_civil</code> e <code className="rounded bg-warning/15 px-1 font-mono">regime_casamento</code> - Dados pessoais da parte quando informados no cadastro</li>
                                            <li><code className="rounded bg-warning/15 px-1 font-mono">conjuge_*</code> - Dados do cônjuge; use com <code className="rounded bg-warning/15 px-1 font-mono">{'{{se_inicio}}'}</code> / <code className="rounded bg-warning/15 px-1 font-mono">{'{{se_fim}}'}</code> para esconder trechos vazios</li>
                                        </ul>
                                    </div>

                                    <div className="grid grid-cols-1 gap-3 md:grid-cols-2 lg:grid-cols-3">
                                        {Array.from({ length: 15 }, (_, i) => i + 1).map(num => {
                                            const variaveis = [
                                                { v: `{{PARTE_${num}_nome}}`, desc: 'Automático (PF/PJ)', highlight: true },
                                                { v: `{{PARTE_${num}_tipo}}`, desc: 'pf ou pj' },
                                                { v: `{{PARTE_${num}_documento}}`, desc: 'CPF ou CNPJ' },
                                                { v: `{{PARTE_${num}_nome_fantasia}}`, desc: 'Nome (PF) / Fantasia (PJ)' },
                                                { v: `{{PARTE_${num}_razao_social}}`, desc: 'Razão Social (PJ)' },
                                                { v: `{{PARTE_${num}_representante_legal_nome}}`, desc: 'Representante' },
                                                { v: `{{PARTE_${num}_documento_representante_legal}}`, desc: 'Doc. Representante' },
                                                { v: `{{PARTE_${num}_estado_civil}}`, desc: 'Estado civil' },
                                                { v: `{{PARTE_${num}_regime_casamento}}`, desc: 'Regime de casamento' },
                                                { v: `{{PARTE_${num}_profissao}}`, desc: 'Profissão' },
                                                { v: `{{PARTE_${num}_nacionalidade}}`, desc: 'Nacionalidade' },
                                                { v: `{{PARTE_${num}_email}}`, desc: 'E-mail' },
                                                { v: `{{PARTE_${num}_telefone}}`, desc: 'Telefone' },
                                                { v: `{{PARTE_${num}_cep}}`, desc: 'CEP' },
                                                { v: `{{PARTE_${num}_logradouro}}`, desc: 'Logradouro' },
                                                { v: `{{PARTE_${num}_numero}}`, desc: 'Número' },
                                                { v: `{{PARTE_${num}_complemento}}`, desc: 'Complemento' },
                                                { v: `{{PARTE_${num}_bairro}}`, desc: 'Bairro' },
                                                { v: `{{PARTE_${num}_cidade}}`, desc: 'Cidade' },
                                                { v: `{{PARTE_${num}_uf}}`, desc: 'UF' },
                                                { v: `{{PARTE_${num}_conjuge_nome}}`, desc: 'Cônjuge - nome' },
                                                { v: `{{PARTE_${num}_conjuge_documento}}`, desc: 'Cônjuge - CPF' },
                                                { v: `{{PARTE_${num}_conjuge_email}}`, desc: 'Cônjuge - e-mail' },
                                                { v: `{{PARTE_${num}_conjuge_telefone}}`, desc: 'Cônjuge - telefone' },
                                                { v: `{{PARTE_${num}_conjuge_nacionalidade}}`, desc: 'Cônjuge - nacionalidade' },
                                                { v: `{{PARTE_${num}_conjuge_profissao}}`, desc: 'Cônjuge - profissão' },
                                                { v: `{{PARTE_${num}_conjuge_cep}}`, desc: 'Cônjuge - CEP' },
                                                { v: `{{PARTE_${num}_conjuge_logradouro}}`, desc: 'Cônjuge - logradouro' },
                                                { v: `{{PARTE_${num}_conjuge_numero}}`, desc: 'Cônjuge - número' },
                                                { v: `{{PARTE_${num}_conjuge_complemento}}`, desc: 'Cônjuge - complemento' },
                                                { v: `{{PARTE_${num}_conjuge_bairro}}`, desc: 'Cônjuge - bairro' },
                                                { v: `{{PARTE_${num}_conjuge_cidade}}`, desc: 'Cônjuge - cidade' },
                                                { v: `{{PARTE_${num}_conjuge_uf}}`, desc: 'Cônjuge - UF' },
                                            ];
                                            return (
                                                <div key={num} className="rounded-xl border border-border p-3">
                                                    <div className="mb-2 flex items-center gap-2">
                                                        <h4 className="flex items-center gap-1 text-xs font-semibold uppercase text-primary">
                                                            <Users size={14} /> PARTE {num}
                                                        </h4>
                                                        {partesLabels[`PARTE_${num}`] && (
                                                            <span className="text-[10px] font-medium italic text-muted-foreground">({partesLabels[`PARTE_${num}`]})</span>
                                                        )}
                                                    </div>
                                                    <div className="space-y-1 text-xs">
                                                        {variaveis.map(item => (
                                                            <code
                                                                key={item.v}
                                                                className={cn(
                                                                    'block truncate rounded border border-border px-1.5 py-0.5 font-mono text-[9px] transition-colors hover:bg-muted',
                                                                    item.highlight ? 'font-bold text-success' : 'text-muted-foreground'
                                                                )}
                                                                onClick={() => { navigator.clipboard.writeText(item.v); toast.success('Copiado', `${item.v} copiada`); }}
                                                                title={`${item.desc} - Clique para copiar`}
                                                            >
                                                                {item.v}
                                                            </code>
                                                        ))}
                                                    </div>
                                                </div>
                                            );
                                        })}
                                    </div>

                                    <p className="mt-3 text-center text-[10px] text-muted-foreground">
                                        Clique em qualquer variável para copiar para a área de transferência
                                    </p>
                                </CardContent>
                            </Card>
                        </div>
                    )}

                    {/* Tab Partes */}
                    {activeTab === 'partes' && (
                        <div className="space-y-6">
                            <div className="mb-2 flex items-center gap-3">
                                <div className="flex size-9 items-center justify-center rounded-xl bg-primary/10">
                                    <Users className="text-primary" size={18} />
                                </div>
                                <div>
                                    <h3 className="text-base font-semibold">Funções das Partes</h3>
                                    <p className="text-xs text-muted-foreground">Defina a função de cada parte no contrato (Ex: Contratante, Contratado, Testemunha, Fiador...)</p>
                                </div>
                            </div>

                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                                {Array.from({ length: 15 }, (_, i) => i + 1).map(num => {
                                    const funcao = partesLabels[`PARTE_${num}`] || '';
                                    return (
                                        <Card key={num} className="shadow-none">
                                            <CardContent className="p-5">
                                                <div className="mb-4 flex items-center gap-3">
                                                    <div className="flex size-10 items-center justify-center rounded-xl bg-primary/10">
                                                        <Users size={18} className="text-primary" />
                                                    </div>
                                                    <div>
                                                        <p className="text-xs font-semibold uppercase tracking-wide text-primary">PARTE {num}</p>
                                                        {funcao && <p className="text-[10px] font-medium text-muted-foreground">{funcao}</p>}
                                                    </div>
                                                </div>
                                                <div className="space-y-2">
                                                    <Label className="text-xs">Função</Label>
                                                    <input
                                                        type="text"
                                                        value={funcao}
                                                        onChange={e => setPartesLabels(prev => ({ ...prev, [`PARTE_${num}`]: e.target.value }))}
                                                        placeholder="Ex: Contratante, Contratado, Testemunha..."
                                                        className={inputClassName}
                                                    />
                                                </div>
                                            </CardContent>
                                        </Card>
                                    );
                                })}
                            </div>

                            <Alert className="border-warning/30 bg-warning/10 text-warning [&>svg]:text-warning">
                                <Info />
                                <AlertDescription className="text-warning">
                                    <p className="font-semibold">Dica</p>
                                    <p className="text-xs">
                                        As funções definidas aqui serão exibidas na tela de geração de contratos para facilitar a identificação de cada parte.
                                        Você não precisa preencher todas — defina apenas as que o modelo utiliza.
                                    </p>
                                </AlertDescription>
                            </Alert>
                        </div>
                    )}

                    {/* Tab Campos */}
                    {activeTab === 'campos' && (
                        <div className="space-y-4">
                            {campos.length === 0 ? (
                                <div className="py-12 text-center">
                                    <Settings className="mx-auto mb-4 text-muted-foreground/40" size={48} />
                                    <p className="font-medium text-muted-foreground">Nenhum campo extraído</p>
                                    <p className="mt-1 text-sm text-muted-foreground">Faça upload de um arquivo DOCX na aba "Dados" para extrair as variáveis</p>
                                </div>
                            ) : (
                                <>
                                    <div className="mb-4 flex items-center justify-between">
                                        <p className="text-sm text-muted-foreground">
                                            <span className="font-semibold text-foreground">{campos.length}</span> variáveis encontradas
                                        </p>
                                        <div className="flex gap-2">
                                            <Badge variant="outline" className="border-transparent bg-primary/10 text-primary">
                                                Sistema: {campos.filter(c => c.origem === 'sistema').length}
                                            </Badge>
                                            <Badge variant="outline">
                                                Avulsa: {campos.filter(c => c.origem === 'avulsa').length}
                                            </Badge>
                                        </div>
                                    </div>

                                    {campos.map((campo, index) => (
                                        <Card key={index} className={cn('shadow-none', campo.origem === 'sistema' && 'border-primary/30 bg-primary/5')}>
                                            <CardContent className="p-4">
                                                <div className="flex items-start gap-4">
                                                    <div className="flex-1">
                                                        <div className="mb-3 grid grid-cols-1 gap-4 md:grid-cols-2">
                                                            <div>
                                                                <p className="mb-1 text-[10px] font-semibold uppercase text-muted-foreground">Variável</p>
                                                                <code className="rounded border border-border bg-card px-2 py-1 font-mono text-sm">{`{{${campo.variavel}}}`}</code>
                                                            </div>
                                                            <div>
                                                                <p className="mb-1 text-[10px] font-semibold uppercase text-muted-foreground">Label</p>
                                                                <input
                                                                    type="text"
                                                                    value={campo.label}
                                                                    onChange={e => atualizarCampo(index, 'label', e.target.value)}
                                                                    className="w-full rounded-lg border border-input bg-transparent px-3 py-1.5 text-sm outline-none focus:border-ring focus:ring-[3px] focus:ring-ring/50"
                                                                />
                                                            </div>
                                                        </div>

                                                        {/* Texto de ajuda ("balão") — vira ícone de interrogação ao
                                                            lado do label no formulário de geração. Vale para campos
                                                            de sistema e avulsos. */}
                                                        <div className="mb-3">
                                                            <p className="mb-1 text-[10px] font-semibold uppercase text-muted-foreground">Texto de ajuda (balão) — opcional</p>
                                                            <input
                                                                type="text"
                                                                value={campo.texto_ajuda || ''}
                                                                onChange={e => atualizarCampo(index, 'texto_ajuda', e.target.value || null)}
                                                                placeholder="Dica exibida ao passar o mouse sobre o ícone, ao lado do rótulo"
                                                                className="w-full rounded-lg border border-input bg-transparent px-3 py-1.5 text-sm outline-none focus:border-ring focus:ring-[3px] focus:ring-ring/50"
                                                            />
                                                        </div>

                                                        {campo.origem === 'avulsa' ? (
                                                            <div className="grid grid-cols-2 gap-3 border-t border-border pt-3 md:grid-cols-4">
                                                                <div>
                                                                    <p className="mb-1 text-[10px] font-semibold uppercase text-muted-foreground">Tipo</p>
                                                                    <Select
                                                                        value={tiposField.find(t => t.value === campo.tipo)}
                                                                        onChange={(opt) => atualizarCampo(index, 'tipo', opt?.value || 'texto')}
                                                                        options={tiposField}
                                                                        isSearchable
                                                                        placeholder="Tipo..."
                                                                        menuPortalTarget={document.body}
                                                                        menuPosition="fixed"
                                                                        styles={selectStyles}
                                                                    />
                                                                </div>
                                                                {!TIPOS_SEM_MASCARA.includes(campo.tipo) && (
                                                                    <div>
                                                                        <p className="mb-1 text-[10px] font-semibold uppercase text-muted-foreground">Máscara</p>
                                                                        <Select
                                                                            value={mascarasField.find(m => m.value === campo.mascara)}
                                                                            onChange={(opt) => atualizarCampo(index, 'mascara', opt?.value || 'nenhuma')}
                                                                            options={mascarasField}
                                                                            isSearchable
                                                                            placeholder="Máscara..."
                                                                            menuPortalTarget={document.body}
                                                                            menuPosition="fixed"
                                                                            styles={selectStyles}
                                                                        />
                                                                    </div>
                                                                )}
                                                                <div>
                                                                    <p className="mb-1 text-[10px] font-semibold uppercase text-muted-foreground">Largura</p>
                                                                    <Select
                                                                        value={tamanhosField.find(t => t.value === campo.tamanho)}
                                                                        onChange={(opt) => atualizarCampo(index, 'tamanho', opt?.value || 50)}
                                                                        options={tamanhosField}
                                                                        isSearchable
                                                                        placeholder="Largura..."
                                                                        menuPortalTarget={document.body}
                                                                        menuPosition="fixed"
                                                                        styles={selectStyles}
                                                                    />
                                                                </div>
                                                                <div className="flex items-center">
                                                                    <label className="mt-4 flex items-center gap-2 cursor-pointer">
                                                                        <input
                                                                            type="checkbox"
                                                                            checked={campo.obrigatorio}
                                                                            onChange={e => atualizarCampo(index, 'obrigatorio', e.target.checked)}
                                                                            className="size-4 rounded border-border text-primary focus:ring-ring"
                                                                        />
                                                                        <span className="text-sm">Obrigatório</span>
                                                                    </label>
                                                                </div>

                                                                {/* Opções — select (dropdown), multiselect e radio
                                                                    guardam a mesma estrutura (array de strings). */}
                                                                {TIPOS_COM_OPCOES.includes(campo.tipo) && (
                                                                    <div className="col-span-2 space-y-2 pt-2 md:col-span-4">
                                                                        <p className="mb-1 text-[10px] font-semibold uppercase text-muted-foreground">Opções (mínimo 2)</p>
                                                                        <div className="space-y-2">
                                                                            {(campo.opcoes || []).map((opcao, opcaoIndex) => (
                                                                                <div key={opcaoIndex} className="flex items-center gap-2">
                                                                                    <input
                                                                                        type="text"
                                                                                        value={opcao}
                                                                                        onChange={e => atualizarOpcaoCampo(index, opcaoIndex, e.target.value)}
                                                                                        placeholder={`Opção ${opcaoIndex + 1}`}
                                                                                        className="w-full rounded-lg border border-input bg-transparent px-3 py-1.5 text-sm outline-none focus:border-ring focus:ring-[3px] focus:ring-ring/50"
                                                                                    />
                                                                                    {(campo.opcoes || []).length > 2 && (
                                                                                        <button
                                                                                            type="button"
                                                                                            onClick={() => removerOpcaoCampo(index, opcaoIndex)}
                                                                                            className="shrink-0 p-1.5 text-muted-foreground hover:text-destructive"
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

                                                                {/* Fórmula — só para campo calculado. */}
                                                                {campo.tipo === 'calculado' && (
                                                                    <div className="col-span-2 space-y-1.5 pt-2 md:col-span-4">
                                                                        <p className="mb-1 text-[10px] font-semibold uppercase text-muted-foreground">Fórmula</p>
                                                                        <input
                                                                            type="text"
                                                                            value={campo.formula || ''}
                                                                            onChange={e => atualizarCampo(index, 'formula', e.target.value)}
                                                                            placeholder="{valor_total} * {percentual_comissao} / 100"
                                                                            className="w-full rounded-lg border border-input bg-transparent px-3 py-1.5 text-sm font-mono outline-none focus:border-ring focus:ring-[3px] focus:ring-ring/50"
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
                                                            <div className="border-t border-primary/20 pt-3">
                                                                <p className="mb-1 text-[10px] font-semibold uppercase text-primary">Origem: Sistema</p>
                                                                <p className="text-sm text-primary">
                                                                    Partes - {campo.papel_parte} - {campo.campo_origem}
                                                                </p>
                                                            </div>
                                                        )}
                                                    </div>
                                                    <Button variant="ghost" size="icon" onClick={() => removerCampo(index)} className="text-muted-foreground hover:text-destructive" aria-label="Remover campo">
                                                        <Trash2 size={16} />
                                                    </Button>
                                                </div>
                                            </CardContent>
                                        </Card>
                                    ))}
                                </>
                            )}
                        </div>
                    )}

                    {/* Tab Preview */}
                    {activeTab === 'preview' && (
                        <div className="space-y-6">
                            <Card className="shadow-none">
                                <CardContent className="p-4">
                                    <div className="flex items-center justify-between">
                                        <div>
                                            <h3 className="flex items-center gap-2 font-semibold">
                                                <FileText size={18} className="text-primary" />
                                                Visualização do Documento
                                            </h3>
                                            <p className="mt-1 text-sm text-muted-foreground">
                                                {tipoTemplate === 'html'
                                                    ? 'Veja como o conteúdo do modelo ficará renderizado'
                                                    : 'Veja o conteúdo do arquivo DOCX convertido para visualização'}
                                            </p>
                                        </div>
                                        <Button
                                            type="button"
                                            onClick={handleDocPreview}
                                            disabled={docPreviewLoading || (tipoTemplate === 'docx' && !arquivoSelecionado && !arquivoAtual) || (tipoTemplate === 'html' && !conteudoHtml.trim())}
                                        >
                                            {docPreviewLoading ? <Loader2 size={16} className="animate-spin" /> : <Eye size={16} />}
                                            Visualizar Modelo
                                        </Button>
                                    </div>

                                    {!arquivoSelecionado && !arquivoAtual && tipoTemplate === 'docx' && (
                                        <p className="mt-3 rounded-lg border border-warning/30 bg-warning/10 px-3 py-2 text-xs text-warning">
                                            Faça upload de um arquivo DOCX na aba "Dados" para visualizar o documento.
                                        </p>
                                    )}
                                    {tipoTemplate === 'html' && !conteudoHtml.trim() && (
                                        <p className="mt-3 rounded-lg border border-warning/30 bg-warning/10 px-3 py-2 text-xs text-warning">
                                            Escreva o conteúdo no editor na aba "Dados" para visualizar o documento.
                                        </p>
                                    )}
                                </CardContent>
                            </Card>

                            {campos.filter(c => c.origem === 'avulsa').length > 0 && (
                                <div className="border-t border-border pt-4">
                                    <div className="mb-4 rounded-xl bg-muted p-4">
                                        <h3 className="flex items-center gap-2 font-semibold">
                                            <Settings size={18} className="text-primary" />
                                            Preview do Formulário de Geração
                                        </h3>
                                        <p className="mt-1 text-sm text-muted-foreground">
                                            É assim que os campos avulsos aparecerão no formulário de geração na empresa
                                        </p>
                                    </div>

                                    <div className="flex flex-wrap gap-4">
                                        {campos.filter(c => c.origem === 'avulsa').map((campo, index) => {
                                            const widthStyle = { width: `calc(${campo.tamanho}% - 1rem)` };
                                            return (
                                                <div key={index} className="space-y-1" style={widthStyle}>
                                                    <label className="flex items-center gap-1.5 text-sm font-medium">
                                                        {campo.label}
                                                        {campo.obrigatorio && <span className="ml-1 text-destructive">*</span>}
                                                        <span className="ml-2 text-xs text-muted-foreground">({campo.tamanho}%)</span>
                                                        {campo.texto_ajuda && (
                                                            <span title={campo.texto_ajuda} className="inline-flex cursor-help text-muted-foreground">
                                                                <HelpCircle size={14} aria-hidden="true" />
                                                            </span>
                                                        )}
                                                    </label>
                                                    {campo.tipo === 'textarea' ? (
                                                        <textarea
                                                            disabled
                                                            className="w-full rounded-lg border border-border bg-muted px-3 py-2 text-sm"
                                                            placeholder={`Digite ${campo.label.toLowerCase()}...`}
                                                            rows={3}
                                                        />
                                                    ) : campo.tipo === 'moeda' || campo.mascara === 'moeda' ? (
                                                        <div className="relative">
                                                            <span className="absolute left-3 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">R$</span>
                                                            <input
                                                                type="text"
                                                                disabled
                                                                className="w-full rounded-lg border border-border bg-muted py-2 pl-10 pr-3 text-sm"
                                                                placeholder="0,00"
                                                            />
                                                        </div>
                                                    ) : campo.tipo === 'percentual' ? (
                                                        <div className="relative">
                                                            <input
                                                                type="text"
                                                                disabled
                                                                className="w-full rounded-lg border border-border bg-muted py-2 pl-3 pr-8 text-sm"
                                                                placeholder="0 a 100"
                                                            />
                                                            <span className="absolute right-3 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">%</span>
                                                        </div>
                                                    ) : campo.tipo === 'data' ? (
                                                        <input
                                                            type="date"
                                                            disabled
                                                            className="w-full rounded-lg border border-border bg-muted px-3 py-2 text-sm"
                                                        />
                                                    ) : campo.tipo === 'calculado' ? (
                                                        <input
                                                            type="text"
                                                            disabled
                                                            placeholder="Calculado automaticamente"
                                                            className="w-full rounded-lg border border-border bg-muted px-3 py-2 text-sm text-muted-foreground"
                                                        />
                                                    ) : campo.tipo === 'checkbox' ? (
                                                        <label className="flex items-center gap-2 py-2 text-sm text-muted-foreground">
                                                            <input type="checkbox" disabled className="size-4 accent-primary" /> Sim / Não
                                                        </label>
                                                    ) : campo.tipo === 'select' ? (
                                                        <select disabled className="h-9 w-full rounded-lg border border-border bg-muted px-3 text-sm">
                                                            <option value="">Selecione...</option>
                                                            {(campo.opcoes || []).map(op => <option key={op} value={op}>{op}</option>)}
                                                        </select>
                                                    ) : campo.tipo === 'radio' ? (
                                                        <div className="flex flex-wrap gap-x-4 gap-y-1 py-1">
                                                            {(campo.opcoes || []).map(op => (
                                                                <label key={op} className="flex items-center gap-1.5 text-sm text-muted-foreground">
                                                                    <input type="radio" disabled name={`preview-${index}`} className="accent-primary" /> {op}
                                                                </label>
                                                            ))}
                                                        </div>
                                                    ) : campo.tipo === 'multiselect' ? (
                                                        <div className="flex flex-wrap gap-x-4 gap-y-1 py-1">
                                                            {(campo.opcoes || []).map(op => (
                                                                <label key={op} className="flex items-center gap-1.5 text-sm text-muted-foreground">
                                                                    <input type="checkbox" disabled className="accent-primary" /> {op}
                                                                </label>
                                                            ))}
                                                        </div>
                                                    ) : (
                                                        <input
                                                            type={campo.tipo === 'numero' ? 'number' : 'text'}
                                                            disabled
                                                            className="w-full rounded-lg border border-border bg-muted px-3 py-2 text-sm"
                                                            placeholder={
                                                                campo.mascara === 'cpf' ? '000.000.000-00' :
                                                                campo.mascara === 'cnpj' ? '00.000.000/0000-00' :
                                                                campo.mascara === 'cep' ? '00000-000' :
                                                                campo.mascara === 'telefone' ? '(00) 0000-0000' :
                                                                campo.mascara === 'celular' ? '(00) 00000-0000' :
                                                                `Digite ${campo.label.toLowerCase()}...`
                                                            }
                                                        />
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                </div>
                            )}

                            {campos.length === 0 && (
                                <div className="py-12 text-center text-muted-foreground">
                                    <Settings className="mx-auto mb-4 text-muted-foreground/40" size={48} />
                                    <p>{tipoTemplate === 'docx' ? 'Faça upload de um DOCX' : 'Escreva o conteúdo no editor'} na aba "Dados" para configurar os campos</p>
                                </div>
                            )}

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
                </CardContent>
            </Card>

            {/* Modal de comparação de variáveis */}
            <Dialog open={showComparacao && !!comparacaoData} onOpenChange={(open) => { if (!open) { setShowComparacao(false); setComparacaoData(null); } }}>
                <DialogContent className="max-h-[80vh] overflow-y-auto sm:max-w-2xl">
                    {comparacaoData && (
                        <>
                            <DialogHeader>
                                <div className="flex items-center gap-3">
                                    <div className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-primary/10">
                                        <GitCompare className="text-primary" size={20} />
                                    </div>
                                    <div>
                                        <DialogTitle>Comparação de Variáveis</DialogTitle>
                                        <p className="text-xs text-muted-foreground">Novo arquivo vs. campos configurados</p>
                                    </div>
                                </div>
                            </DialogHeader>

                            <div className="space-y-5">
                                <div className="grid grid-cols-3 gap-3">
                                    <div className="rounded-xl border border-info/30 bg-info/10 p-3 text-center">
                                        <p className="text-2xl font-semibold text-info">{comparacaoData.mantidos.length}</p>
                                        <p className="text-xs font-medium text-info">Mantidos</p>
                                    </div>
                                    <div className="rounded-xl border border-success/30 bg-success/10 p-3 text-center">
                                        <p className="text-2xl font-semibold text-success">{comparacaoData.novos.length}</p>
                                        <p className="text-xs font-medium text-success">Novos</p>
                                    </div>
                                    <div className="rounded-xl border border-destructive/30 bg-destructive/10 p-3 text-center">
                                        <p className="text-2xl font-semibold text-destructive">{comparacaoData.removidos.length}</p>
                                        <p className="text-xs font-medium text-destructive">Removidos</p>
                                    </div>
                                </div>

                                {comparacaoData.mantidos.length > 0 && (
                                    <div>
                                        <h4 className="mb-2 flex items-center gap-2 text-sm font-semibold text-info">
                                            <RefreshCw size={14} /> Variáveis mantidas (configurações preservadas)
                                        </h4>
                                        <div className="space-y-1">
                                            {comparacaoData.mantidos.map(v => (
                                                <div key={v.variavel} className="flex items-center gap-2 rounded-lg border border-info/20 bg-info/5 px-3 py-1.5">
                                                    <CheckCircle size={14} className="shrink-0 text-info" />
                                                    <code className="font-mono text-xs text-info">{`{{${v.variavel}}}`}</code>
                                                    <span className="text-xs text-muted-foreground">- {v.label}</span>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}

                                {comparacaoData.novos.length > 0 && (
                                    <div>
                                        <h4 className="mb-2 flex items-center gap-2 text-sm font-semibold text-success">
                                            <Plus size={14} /> Variáveis novas (serão adicionadas)
                                        </h4>
                                        <div className="space-y-1">
                                            {comparacaoData.novos.map(v => (
                                                <div key={v.variavel} className="flex items-center gap-2 rounded-lg border border-success/20 bg-success/5 px-3 py-1.5">
                                                    <Plus size={14} className="shrink-0 text-success" />
                                                    <code className="font-mono text-xs text-success">{`{{${v.variavel}}}`}</code>
                                                    <span className="text-xs text-muted-foreground">- {v.label}</span>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}

                                {comparacaoData.removidos.length > 0 && (
                                    <div>
                                        <h4 className="mb-2 flex items-center gap-2 text-sm font-semibold text-destructive">
                                            <Minus size={14} /> Variáveis removidas (não existem no novo arquivo)
                                        </h4>
                                        <div className="space-y-1">
                                            {comparacaoData.removidos.map(v => (
                                                <div key={v.variavel} className="flex items-center gap-2 rounded-lg border border-destructive/20 bg-destructive/5 px-3 py-1.5">
                                                    <Minus size={14} className="shrink-0 text-destructive" />
                                                    <code className="font-mono text-xs text-destructive line-through">{`{{${v.variavel}}}`}</code>
                                                    <span className="text-xs text-muted-foreground line-through">- {v.label}</span>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}
                            </div>

                            <DialogFooter>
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
                                            toast.success('Campos atualizados', 'Configurações dos campos existentes foram preservadas');
                                        }
                                        setShowComparacao(false);
                                        setComparacaoData(null);
                                    }}
                                >
                                    <CheckCircle size={16} /> Aplicar Alterações
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </DialogContent>
            </Dialog>

            {/* Modal: Analisar com IA */}
            <Dialog open={showIaModeloPrompt && !!arquivoSelecionado} onOpenChange={(open) => { if (!open) setShowIaModeloPrompt(false); }}>
                <DialogContent>
                    <DialogHeader>
                        <div className="flex items-center gap-3">
                            <div className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-primary/10">
                                <Sparkles className="text-primary" size={20} />
                            </div>
                            <div>
                                <DialogTitle>Analisar com IA?</DialogTitle>
                                <p className="text-xs text-muted-foreground">{arquivoSelecionado?.name}</p>
                            </div>
                        </div>
                    </DialogHeader>
                    <p className="text-sm leading-relaxed text-muted-foreground">
                        A IA pode ler o documento e sugerir <strong>nome</strong>, <strong>categoria</strong> e <strong>descrição</strong> para este modelo.
                        Você poderá revisar antes de salvar.
                    </p>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setShowIaModeloPrompt(false)}>
                            Não, continuar manualmente
                        </Button>
                        <Button onClick={() => analisarComIa()}>
                            <Sparkles size={16} /> Analisar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Actions */}
            <div className="flex justify-end gap-3">
                <Button type="button" variant="outline" onClick={onBack}>
                    Cancelar
                </Button>
                <Button type="button" onClick={handleSave} disabled={saving}>
                    {saving ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                    {saving ? 'Salvando...' : (isEditing ? 'Salvar Alterações' : 'Criar Modelo')}
                </Button>
            </div>

            {/* AI Chat Drawer */}
            <div className={cn(
                'fixed top-4 right-4 bottom-4 z-50 flex w-[400px] max-w-[calc(100vw-2rem)] flex-col overflow-hidden rounded-2xl border border-border bg-card shadow-2xl transition-transform duration-300 ease-in-out',
                showAiChat ? 'translate-x-0' : 'translate-x-[calc(100%+2rem)]'
            )}>
                <div className="flex shrink-0 items-center justify-between bg-primary px-4 py-3 text-primary-foreground">
                    <div className="flex items-center gap-3">
                        <div className="rounded-lg bg-primary-foreground/15 p-1.5">
                            <Bot size={18} />
                        </div>
                        <div>
                            <h2 className="text-sm font-semibold">Assistente IA</h2>
                            <p className="text-[10px] opacity-80">Gerar, melhorar, avaliar e tirar dúvidas</p>
                        </div>
                    </div>
                    <button
                        onClick={() => setShowAiChat(false)}
                        className="rounded-lg p-1.5 opacity-70 transition-all hover:bg-primary-foreground/15 hover:opacity-100"
                    >
                        <X size={18} />
                    </button>
                </div>

                <div className="flex shrink-0 flex-wrap gap-2 border-b border-border px-3 py-2">
                    {acoesRapidas.map(a => (
                        <button
                            key={a.label}
                            type="button"
                            onClick={() => acaoRapida(a)}
                            disabled={aiLoading}
                            className="shrink-0 rounded-lg border border-border bg-muted px-3 py-1.5 text-[10px] font-semibold transition-all hover:bg-accent disabled:opacity-50"
                        >
                            {a.label}
                        </button>
                    ))}
                </div>

                <div className="flex-1 space-y-3 overflow-y-auto px-4 py-3">
                    {aiMessages.map((m, i) => (
                        <div key={i} className={cn('flex', m.role === 'user' ? 'justify-end' : 'justify-start')}>
                            <div className={cn(
                                'max-w-[85%] rounded-2xl px-3.5 py-2.5 text-sm leading-relaxed',
                                m.role === 'user' ? 'rounded-br-md bg-primary text-primary-foreground' : 'rounded-bl-md bg-muted text-foreground'
                            )}>
                                {m.role === 'ai' && (
                                    <div className="mb-1 flex items-center gap-1.5">
                                        <Bot size={12} className="text-primary" />
                                        <span className="text-[10px] font-semibold text-primary">IA</span>
                                    </div>
                                )}
                                <div
                                    className="whitespace-pre-wrap text-[13px]"
                                    dangerouslySetInnerHTML={{
                                        __html: m.text
                                            .replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>')
                                            .replace(/\n/g, '<br/>'),
                                    }}
                                />
                            </div>
                        </div>
                    ))}

                    {aiLoading && (
                        <div className="flex justify-start">
                            <div className="rounded-2xl rounded-bl-md bg-muted px-4 py-3">
                                <div className="flex items-center gap-2">
                                    <Loader2 size={14} className="animate-spin text-primary" />
                                    <span className="text-xs text-muted-foreground">Pensando...</span>
                                </div>
                            </div>
                        </div>
                    )}

                    <div ref={aiChatEndRef} />
                </div>

                <div className="shrink-0 border-t border-border bg-muted p-3">
                    <div className="flex gap-2">
                        <textarea
                            value={aiInput}
                            onChange={e => setAiInput(e.target.value)}
                            onKeyDown={e => {
                                if (e.key === 'Enter' && !e.shiftKey) {
                                    e.preventDefault();
                                    sendAiMessage();
                                }
                            }}
                            placeholder="Descreva o que deseja..."
                            rows={2}
                            className="flex-1 resize-none rounded-xl border border-input bg-card px-3 py-2 text-sm outline-none focus:border-ring focus:ring-[3px] focus:ring-ring/50"
                        />
                        <Button
                            type="button"
                            size="icon"
                            onClick={() => sendAiMessage()}
                            disabled={aiLoading || !aiInput.trim()}
                            className="self-end"
                        >
                            {aiLoading ? <Loader2 size={18} className="animate-spin" /> : <Send size={18} />}
                        </Button>
                    </div>
                    <p className="mt-1.5 text-center text-[10px] text-muted-foreground">
                        Enter para enviar - Shift+Enter para nova linha
                    </p>
                </div>
            </div>
        </div>
    );
};

export default ModeloFormPage;
