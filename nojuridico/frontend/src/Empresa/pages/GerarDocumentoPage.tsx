import React, { useState, useEffect, useRef } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import {
    FileSignature, Loader2, CheckCircle, X, Users, FileText, Settings, Eye,
    ChevronRight, Calendar, Bell, Plus, Trash2, ArrowLeft, Sparkles, Pencil, Check,
    Send, HelpCircle, Lock,
} from 'lucide-react';
import Select from 'react-select';
import DocumentViewer from '../components/DocumentViewer';
import { useEmpresaAuth } from '../components/EmpresaAuthContext';
import useHabilidade from '../hooks/useHabilidade';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Textarea } from '../../components/ui/textarea';
import { Badge } from '../../components/ui/badge';
import { Card, CardContent, CardFooter } from '../../components/ui/card';
import { Tabs, TabsList, TabsTrigger } from '../../components/ui/tabs';
import { cn } from '../../lib/utils';
import { ehAncoraDeAssinatura } from '../../lib/variaveisAssinatura';
import { validarServidorOnlyOffice } from '../../lib/onlyofficeGuard';
import { avaliarFormula, paraNumeroFormula, formatarNumeroBrFormula } from '../../lib/formulaCalculada';
import { toast } from 'sonner';

interface Modelo {
    id: number;
    nome: string;
    categoria: string | null;
    descricao: string | null;
    partes_labels: Record<string, string> | null;
    campos: Campo[];
}

interface Campo {
    variavel: string;
    label: string;
    texto_ajuda?: string | null;
    tipo: 'texto' | 'numero' | 'moeda' | 'data' | 'textarea' | 'select' | 'assinatura'
        | 'multiselect' | 'checkbox' | 'radio' | 'percentual' | 'calculado';
    mascara: 'nenhuma' | 'cpf' | 'cnpj' | 'cep' | 'telefone' | 'celular' | 'moeda';
    tamanho: number;
    obrigatorio: boolean;
    origem: 'avulsa' | 'sistema';
    papel_parte: string | null;
    opcoes?: string[] | null;
    formula?: string | null;
}

interface Parte {
    id: number;
    tipo: string;
    nome_fantasia: string | null;
    razao_social: string | null;
    documento: string | null;
    email?: string | null;
    telefone?: string | null;
    representante_legal_nome?: string | null;
    email_representante?: string | null;
    telefone_representante?: string | null;
    conjuge?: boolean;
    conjuge_nome?: string | null;
    conjuge_email?: string | null;
    conjuge_telefone?: string | null;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

// Assinatura/rúbrica sao ancoras de posicionamento, nao dado pra preencher.
// Checa pelo NOME da variavel (nao so pelo campo.tipo salvo) pra funcionar
// tambem em modelos antigos, cujos campos foram salvos antes desse tipo
// existir e continuam com tipo 'texto'.
const ehCampoAssinatura = (campo: Campo): boolean =>
    campo.tipo === 'assinatura' || ehAncoraDeAssinatura(campo.variavel);

const formatCpfCnpj = (value: string, tipo: 'pf' | 'pj') => {
    const numbers = value.replace(/\D/g, '').slice(0, tipo === 'pf' ? 11 : 14);
    if (tipo === 'pf') {
        return numbers
            .replace(/(\d{3})(\d)/, '$1.$2')
            .replace(/(\d{3})(\d)/, '$1.$2')
            .replace(/(\d{3})(\d{1,2})$/, '$1-$2');
    }
    return numbers
        .replace(/(\d{2})(\d)/, '$1.$2')
        .replace(/(\d{3})(\d)/, '$1.$2')
        .replace(/(\d{3})(\d)/, '$1/$2')
        .replace(/(\d{4})(\d{1,2})$/, '$1-$2');
};

const formatTelefone = (value: string) => {
    const numbers = value.replace(/\D/g, '').slice(0, 11);
    if (numbers.length <= 10) {
        return numbers
            .replace(/(\d{2})(\d)/, '($1) $2')
            .replace(/(\d{4})(\d)/, '$1-$2');
    }
    return numbers
        .replace(/(\d{2})(\d)/, '($1) $2')
        .replace(/(\d{5})(\d)/, '$1-$2');
};

export default function GerarDocumentoPage() {
    const navigate = useNavigate();
    const [searchParams] = useSearchParams();
    const pastaParam = searchParams.get('pasta');
    const pastaId = pastaParam ? Number(pastaParam) : null;

    // Pasta de destino, escolhida na Revisao (Ajustes 09/26, slide 2): antes o
    // documento so nascia numa pasta se a geracao comecasse dentro dela, e os
    // de pasta sigilosa acabavam gerados fora -- visiveis para toda a equipe.
    const [pastaDestino, setPastaDestino] = useState<number | null>(pastaId);
    const [pastasDestino, setPastasDestino] = useState<{ id: number; nome: string; caminho: string; sigilosa: boolean }[]>([]);
    useEffect(() => {
        (async () => {
            try {
                const ea = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
                const resp = await fetch(`${API_URL}/empresa/pastas`, {
                    headers: { Authorization: `Bearer ${localStorage.getItem('empresa_token')}`, 'X-Empresa-Id': String(ea?.id || '') },
                });
                if (!resp.ok) return;
                const data = await resp.json();
                const todas: { id: number; nome: string; pasta_pai_id: number | null; sigilosa?: boolean }[] = data.todas || data;
                const porId = new Map(todas.map(p => [p.id, p]));
                const cadeia = (p: typeof todas[number]) => {
                    const nomes: string[] = [];
                    let sigilosa = false;
                    let atual: typeof p | undefined = p;
                    for (let guarda = 0; atual && guarda < 20; guarda++) {
                        nomes.unshift(atual.nome);
                        sigilosa = sigilosa || !!atual.sigilosa;
                        atual = atual.pasta_pai_id ? porId.get(atual.pasta_pai_id) : undefined;
                    }
                    return { caminho: nomes.join(' / '), sigilosa };
                };
                setPastasDestino(
                    todas.map(p => ({ id: p.id, nome: p.nome, ...cadeia(p) }))
                        .sort((a, b) => a.caminho.localeCompare(b.caminho, 'pt-BR'))
                );
            } catch { /* sem a lista, o documento vai para a pasta de origem (ou nenhuma) */ }
        })();
    }, []);
    const pastaDestinoInfo = pastasDestino.find(p => p.id === pastaDestino) ?? null;

    const { empresaAtiva: empresaCtx } = useEmpresaAuth();
    const { temModuloPlano } = useHabilidade(empresaCtx?.id || null);
    const temIa = temModuloPlano('ia');

    const [salvando, setSalvando] = useState(false);
    const [iaAnalisando, setIaAnalisando] = useState(false);
    const [iaPreenchido, setIaPreenchido] = useState(false);
    const [modelos, setModelos] = useState<Modelo[]>([]);
    const [partes, setPartes] = useState<Parte[]>([]);
    const [activeTab, setActiveTab] = useState<'modelo' | 'partes' | 'campos' | 'revisao' | 'editor' | 'assinatura'>('modelo');

    // Etapa 5 (Editor OnlyOffice) — abre embutida no proprio wizard assim que
    // o documento existe, reaproveitando o editor/callback ja usados em Arquivos
    const editorInstanceRef = useRef<any>(null);
    const editorScriptRef = useRef<HTMLScriptElement | null>(null);
    const [editorCarregando, setEditorCarregando] = useState(false);
    const [editorErro, setEditorErro] = useState<string | null>(null);
    // S22: incrementado pelo botão "Tentar novamente" do painel de erro do
    // editor, pra forçar o efeito abaixo a rodar de novo sem duplicar lógica.
    const [editorRetryKey, setEditorRetryKey] = useState(0);
    // Muda a cada tentativa de inicializar o editor -- vira o `key` da div do
    // OnlyOffice pra forcar o React a desmontar/remontar um DOM node NOVO em
    // vez de reaproveitar o antigo. Sem isso, entrar/sair da aba Editor mais
    // de uma vez (ex: ida e volta pra Revisão) as vezes fazia o DocEditor
    // tentar se anexar num node que o React já tinha descartado, e o
    // resultado era a área do editor ficar em branco silenciosamente (sem
    // cair no estado de erro, porque o DocsAPI não lança exceção nesse caso).
    const [editorSessao, setEditorSessao] = useState(0);

    // Etapa 6 (Assinatura) — só aparece se a empresa tiver pelo menos uma
    // integração de assinatura digital configurada e ativa. Se tiver mais de
    // uma, deixa escolher qual usar nesse envio.
    type ProviderAssinatura = 'clicksign' | 'zapsign' | 'docusign';
    // label: mesmo padrao do modal "Enviar para Assinatura Digital" de Arquivos —
    // mostra a qual parte/papel esse signatario esta vinculado (ex: "Contratante",
    // "Cônjuge de Contratante"), so pra exibicao, nao vai no envio.
    // papel: identificador de MAQUINA ("PARTE_1", "CONJUGE_PARTE_1") usado pelo
    // DocuSign pra achar a ancora {{ASSINATURA_PARTE_1}}/{{ASSINATURA_CONJUGE_PARTE_1}}
    // no documento -- ao contrario do numero sequencial (posicao na lista), nao
    // quebra quando um conjuge e inserido no meio dos signatarios. So preenchido
    // quando o signatario veio de uma parte selecionada nesta etapa do wizard.
    type SignatarioAssinatura = { id: string; nome: string; email: string; telefone: string; label?: string; papel?: string };
    const [providersConfigurados, setProvidersConfigurados] = useState<ProviderAssinatura[]>([]);
    const [providerSelecionado, setProviderSelecionado] = useState<ProviderAssinatura | null>(null);
    const [documentoGeradoId, setDocumentoGeradoId] = useState<number | null>(null);
    const [signatariosAssinatura, setSignatariosAssinatura] = useState<SignatarioAssinatura[]>([
        { id: 'sig-1', nome: '', email: '', telefone: '' },
    ]);
    const [enviandoAssinatura, setEnviandoAssinatura] = useState(false);

    const [modeloSelecionado, setModeloSelecionado] = useState<Modelo | null>(null);
    const [nome, setNome] = useState('');
    const [partesSelecionadas, setPartesSelecionadas] = useState<{ parte_id: number; papel: string }[]>([]);
    const [dadosPreenchidos, setDadosPreenchidos] = useState<Record<string, string>>({});
    const [observacoes, setObservacoes] = useState('');
    // Campos de risco/clausula sensivel — preenchidos pela IA ou manualmente
    const [riscoAtivo, setRiscoAtivo] = useState(false);
    const [riscoTexto, setRiscoTexto] = useState('');
    const [possuiClausulaSensivel, setPossuiClausulaSensivel] = useState(false);
    const [notasClausulaSensivel, setNotasClausulaSensivel] = useState('');

    const [obrigacoes, setObrigacoes] = useState<{ descricao: string; data_validade: string; alerta_dias: number[] }[]>([]);
    const [novaObrigacao, setNovaObrigacao] = useState({ descricao: '', data_validade: '', alerta_dias: [30] as number[] });
    const [editandoObrigacaoIdx, setEditandoObrigacaoIdx] = useState<number | null>(null);
    const [customDiasObg, setCustomDiasObg] = useState('');

    const [showPreview, setShowPreview] = useState(false);
    const [previewHtml, setPreviewHtml] = useState<string>('');
    const [previewBuffer, setPreviewBuffer] = useState<ArrayBuffer | null>(null);
    const [previewType, setPreviewType] = useState<'html' | 'docx'>('html');
    const [previewLoading, setPreviewLoading] = useState(false);

    // Quick-create parte
    const [showNovaParte, setShowNovaParte] = useState(false);
    const [slotNovaParte, setSlotNovaParte] = useState<number | null>(null);
    const [novaParteSaving, setNovaParteSaving] = useState(false);
    const [buscandoCepNova, setBuscandoCepNova] = useState(false);
    const [buscandoCnpjNova, setBuscandoCnpjNova] = useState(false);
    const novaParteFormInicial = {
        tipo: 'pf' as 'pf' | 'pj',
        documento: '',
        nome_fantasia: '',
        razao_social: '',
        email: '',
        telefone: '',
        ativo: true,
        cep: '',
        logradouro: '',
        numero: '',
        bairro: '',
        cidade: '',
        uf: '',
        complemento: '',
        representante_legal_nome: '',
        documento_representante_legal: '',
        email_representante: '',
        telefone_representante: '',
    };
    const [novaParteForm, setNovaParteForm] = useState(novaParteFormInicial);

    const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
    const getToken = () => localStorage.getItem('empresa_token');


    const limparFormularioObrigacao = () => {
        setNovaObrigacao({ descricao: '', data_validade: '', alerta_dias: [30] });
        setEditandoObrigacaoIdx(null);
        setCustomDiasObg('');
    };

    const editarObrigacao = (idx: number) => {
        const obrigacao = obrigacoes[idx];
        if (!obrigacao) return;
        setNovaObrigacao({
            descricao: obrigacao.descricao,
            data_validade: obrigacao.data_validade,
            alerta_dias: [...obrigacao.alerta_dias],
        });
        setEditandoObrigacaoIdx(idx);
    };

    const salvarObrigacao = () => {
        if (!novaObrigacao.descricao) return;

        if (editandoObrigacaoIdx !== null) {
            setObrigacoes(obrigacoes.map((obrigacao, idx) => (
                idx === editandoObrigacaoIdx ? { ...novaObrigacao } : obrigacao
            )));
        } else {
            setObrigacoes([...obrigacoes, { ...novaObrigacao }]);
        }

        limparFormularioObrigacao();
    };

    const removerObrigacao = (idx: number) => {
        if (editandoObrigacaoIdx === idx) {
            limparFormularioObrigacao();
        } else if (editandoObrigacaoIdx !== null && idx < editandoObrigacaoIdx) {
            setEditandoObrigacaoIdx(editandoObrigacaoIdx - 1);
        }
        setObrigacoes(obrigacoes.filter((_, i) => i !== idx));
    };

    const formatarMascara = (valor: string, mascara: string): string => {
        const numeros = valor.replace(/\D/g, '');
        switch (mascara) {
            case 'cpf':
                return numeros.replace(/(\d{3})(\d)/, '$1.$2').replace(/(\d{3})(\d)/, '$1.$2').replace(/(\d{3})(\d{1,2})/, '$1-$2').replace(/(-\d{2})\d+?$/, '$1');
            case 'cnpj':
                return numeros.replace(/(\d{2})(\d)/, '$1.$2').replace(/(\d{3})(\d)/, '$1.$2').replace(/(\d{3})(\d)/, '$1/$2').replace(/(\d{4})(\d)/, '$1-$2').replace(/(-\d{2})\d+?$/, '$1');
            case 'cep':
                return numeros.replace(/(\d{5})(\d)/, '$1-$2').replace(/(-\d{3})\d+?$/, '$1');
            case 'telefone':
                return numeros.replace(/(\d{2})(\d)/, '($1) $2').replace(/(\d{4})(\d)/, '$1-$2').replace(/(-\d{4})\d+?$/, '$1');
            case 'celular':
                return numeros.replace(/(\d{2})(\d)/, '($1) $2').replace(/(\d{5})(\d)/, '$1-$2').replace(/(-\d{4})\d+?$/, '$1');
            case 'moeda':
                if (!numeros) return '';
                const centavos = parseInt(numeros, 10);
                const reais = (centavos / 100).toFixed(2);
                return reais.replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.');
            default:
                return valor;
        }
    };

    const DRAFT_KEY = 'gerar_documento_draft';

    const salvarDraft = () => {
        sessionStorage.setItem(DRAFT_KEY, JSON.stringify({
            modeloSelecionado,
            nome,
            partesSelecionadas,
            dadosPreenchidos,
            observacoes,
            activeTab,
            obrigacoes,
            riscoAtivo,
            riscoTexto,
            possuiClausulaSensivel,
            notasClausulaSensivel,
        }));
    };

    const restaurarDraft = () => {
        const raw = sessionStorage.getItem(DRAFT_KEY);
        if (!raw) return false;
        try {
            const d = JSON.parse(raw);
            sessionStorage.removeItem(DRAFT_KEY);
            if (d.modeloSelecionado) setModeloSelecionado(d.modeloSelecionado);
            if (d.nome !== undefined) setNome(d.nome);
            if (d.partesSelecionadas) setPartesSelecionadas(d.partesSelecionadas);
            if (d.dadosPreenchidos) setDadosPreenchidos(d.dadosPreenchidos);
            if (d.observacoes !== undefined) setObservacoes(d.observacoes);
            if (d.activeTab) setActiveTab(d.activeTab);
            if (d.obrigacoes) setObrigacoes(d.obrigacoes);
            if (d.riscoAtivo !== undefined) setRiscoAtivo(d.riscoAtivo);
            if (d.riscoTexto !== undefined) setRiscoTexto(d.riscoTexto);
            if (d.possuiClausulaSensivel !== undefined) setPossuiClausulaSensivel(d.possuiClausulaSensivel);
            if (d.notasClausulaSensivel !== undefined) setNotasClausulaSensivel(d.notasClausulaSensivel);
            return true;
        } catch {
            return false;
        }
    };

    useEffect(() => {
        const restored = restaurarDraft();
        carregarModelos();
        carregarPartes();
        carregarProvidersAssinatura();
        if (restored) { /* dados restaurados — toast opcional */ }
    }, []);

    const carregarProvidersAssinatura = async () => {
        const endpoints: { provider: ProviderAssinatura; url: string }[] = [
            { provider: 'clicksign', url: `${API_URL}/empresa/clicksign/config?empresa_id=${empresaAtiva.id}` },
            { provider: 'zapsign', url: `${API_URL}/empresa/zapsign/config?empresa_id=${empresaAtiva.id}` },
            { provider: 'docusign', url: `${API_URL}/empresa/docusign/config?empresa_id=${empresaAtiva.id}` },
        ];
        try {
            const resultados = await Promise.all(endpoints.map(async ({ provider, url }) => {
                try {
                    const response = await fetch(url, {
                        headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
                    });
                    if (!response.ok) return null;
                    const data = await response.json();
                    return (data.configurado && data.ativo) ? provider : null;
                } catch {
                    return null;
                }
            }));
            const disponiveis = resultados.filter((p): p is ProviderAssinatura => p !== null);
            setProvidersConfigurados(disponiveis);
            if (disponiveis.length > 0) setProviderSelecionado(disponiveis[0]);
        } catch (error) {
            console.error('Erro ao verificar integrações de assinatura:', error);
        }
    };

    // ===== Etapa 5: Editor OnlyOffice embutido no wizard =====

    const carregarScriptOnlyOffice = (src: string): Promise<void> => {
        return new Promise((resolve, reject) => {
            if (window.DocsAPI || document.querySelector(`script[src="${src}"]`)) { resolve(); return; }
            const script = document.createElement('script');
            script.src = src;
            script.async = true;
            script.onload = () => resolve();
            script.onerror = () => reject(new Error('Não foi possível carregar o OnlyOffice. Verifique se o servidor está rodando.'));
            document.head.appendChild(script);
            editorScriptRef.current = script;
        });
    };

    useEffect(() => {
        if (activeTab !== 'editor' || !documentoGeradoId) return;

        let cancelado = false;

        // Limpa a instância anterior (se houver) já de cara e força um DOM
        // node novo pro DocEditor de agora se anexar -- ver comentário na
        // declaração de editorSessao. Não depende mais de timeout algum: o
        // `key` novo garante que, quando o DocEditor for construído lá
        // embaixo, ele sempre encontra uma div recém-criada, nunca uma que o
        // React possa ter descartado nessa mesma leva de re-render.
        try { editorInstanceRef.current?.destroyEditor?.(); } catch { /* ignora */ }
        editorInstanceRef.current = null;
        setEditorSessao(s => s + 1);

        const init = async () => {
            try {
                setEditorCarregando(true);
                setEditorErro(null);

                const res = await fetch(`${API_URL}/empresa/documentos/${documentoGeradoId}/onlyoffice-config`, {
                    headers: { 'Authorization': `Bearer ${getToken()}`, 'X-Empresa-Id': String(empresaAtiva?.id || ''), 'Accept': 'application/json' },
                });
                if (!res.ok) {
                    const data = await res.json().catch(() => ({}));
                    throw new Error(data.message || `Erro ao carregar o editor (HTTP ${res.status})`);
                }
                const { config, serverUrl } = await res.json();

                // S22: barra a URL do editor apontando pra própria origem do
                // app — é o que causa o iframe recursivo (SPA dentro do
                // passo 5/Editor). Ver onlyofficeGuard.ts.
                const erroServidor = validarServidorOnlyOffice(serverUrl);
                if (erroServidor) throw new Error(erroServidor);

                await carregarScriptOnlyOffice(`${serverUrl}/web-apps/apps/api/documents/api.js`);
                if (cancelado) return;
                if (!window.DocsAPI) throw new Error('OnlyOffice não disponível em: ' + serverUrl);

                editorInstanceRef.current = new window.DocsAPI.DocEditor('gerar-documento-onlyoffice', config);
                setEditorCarregando(false);
            } catch (err: any) {
                if (!cancelado) {
                    setEditorErro(err.message || 'Erro ao inicializar o editor');
                    setEditorCarregando(false);
                }
            }
        };
        init();

        return () => {
            cancelado = true;
            editorInstanceRef.current?.destroyEditor?.();
            editorInstanceRef.current = null;
        };
    }, [activeTab, documentoGeradoId, editorRetryKey]);

    const irParaProximaAposEditor = async () => {
        // Se o usuário digitou uma variável nova ({{X}}) direto no editor
        // OnlyOffice, ela nunca é substituída (a substituição já rodou antes
        // de abrir o editor) — avisa antes de avançar, em vez de deixar
        // "{{X}}" literal sobrar no documento final/assinado.
        if (documentoGeradoId) {
            try {
                const res = await fetch(`${API_URL}/empresa/documentos/${documentoGeradoId}/variaveis-pendentes`, {
                    headers: { 'Authorization': `Bearer ${getToken()}`, 'X-Empresa-Id': String(empresaAtiva?.id || '') },
                });
                if (res.ok) {
                    const data = await res.json();
                    if (data.variaveis && data.variaveis.length > 0) {
                        toast.error(`O documento ainda tem variável(is) não preenchida(s): ${data.variaveis.map((v: string) => `{{${v}}}`).join(', ')}. Edite o texto antes de continuar.`);
                        return;
                    }
                }
            } catch {
                // Falha ao verificar não deve travar o fluxo -- segue em frente.
            }
        }

        if (providersConfigurados.length > 0) {
            setActiveTab('assinatura');
        } else {
            navigate('/arquivos');
        }
    };

    const carregarModelos = async () => {
        try {
            const response = await fetch(`${API_URL}/empresa/modelos?empresa_id=${empresaAtiva.id}&ativo=true`, {
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            if (response.ok) setModelos(await response.json());
        } catch (error) {
            console.error('Erro ao carregar modelos:', error);
        }
    };

    const carregarPartes = async (selecionarRecemId?: number, slotIndex?: number | null) => {
        try {
            const response = await fetch(`${API_URL}/empresa/partes?empresa_id=${empresaAtiva.id}`, {
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            if (response.ok) {
                const data = await response.json();
                setPartes(data);
                if (selecionarRecemId && slotIndex !== null && slotIndex !== undefined) {
                    setPartesSelecionadas(prev => prev.map((item, i) =>
                        i === slotIndex ? { ...item, parte_id: selecionarRecemId } : item,
                    ));
                }
            }
        } catch (error) {
            console.error('Erro ao carregar partes:', error);
        }
    };

    const selecionarModelo = async (modeloId: number) => {
        try {
            const response = await fetch(`${API_URL}/empresa/modelos/${modeloId}?empresa_id=${empresaAtiva.id}`, {
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            if (response.ok) {
                const data = await response.json();
                setModeloSelecionado(data);
                if (!nome) setNome(`${data.nome} - ${new Date().toLocaleDateString('pt-BR')}`);

                if (data.campos && Array.isArray(data.campos)) {
                    const papeisNoModelo = new Set<string>();
                    data.campos.forEach((campo: Campo) => {
                        if (campo.papel_parte && campo.papel_parte.match(/^PARTE_\d+$/)) {
                            papeisNoModelo.add(campo.papel_parte);
                        }
                    });
                    if (papeisNoModelo.size > 0 && partesSelecionadas.length === 0) {
                        const slotsIniciais = Array.from(papeisNoModelo)
                            .sort((a, b) => {
                                const mA = a.match(/^PARTE_(\d+)$/);
                                const mB = b.match(/^PARTE_(\d+)$/);
                                if (mA && mB) return parseInt(mA[1], 10) - parseInt(mB[1], 10);
                                if (mA) return 1;  // letras antes de números
                                if (mB) return -1;
                                return a.localeCompare(b, 'pt-BR');
                            })
                            .map(papel => ({ parte_id: 0, papel }));
                        setPartesSelecionadas(slotsIniciais);
                    }
                }
            }
        } catch (error) {
            console.error('Erro ao carregar modelo:', error);
        }
    };

    const atualizarCampo = (variavel: string, valor: string) => {
        setDadosPreenchidos(prev => ({ ...prev, [variavel]: valor }));
    };

    // Monta o "ambiente" numerico usado pelas formulas de campo calculado:
    // variavel -> valor numerico (ou null se ainda nao preenchido / nao
    // numerico). Espelha DocumentoController::resolverCamposEspeciais no
    // back, so que aqui e so pra dar feedback em tempo real — quem decide o
    // valor que vai pro documento e sempre o backend (ver handleSave).
    const calcularValoresNumericosCampos = (dados: Record<string, string>): Record<string, number | null> => {
        const mapa: Record<string, number | null> = {};
        const campos = modeloSelecionado?.campos || [];
        for (const c of campos) {
            if (c.tipo === 'checkbox') {
                mapa[c.variavel] = dados[c.variavel] === 'true' ? 1 : 0;
            } else if (c.tipo !== 'calculado') {
                mapa[c.variavel] = paraNumeroFormula(dados[c.variavel]);
            }
        }
        // Segunda passada pros calculados, com o ambiente ja povoado pelos
        // demais campos. Nao suporta um calculado referenciar outro
        // calculado (mesma limitacao documentada no backend).
        for (const c of campos) {
            if (c.tipo === 'calculado' && c.formula) {
                try {
                    mapa[c.variavel] = avaliarFormula(c.formula, mapa);
                } catch {
                    mapa[c.variavel] = null;
                }
            }
        }
        return mapa;
    };

    /**
     * Recalcula todo campo `calculado` do modelo a partir da formula (nunca
     * do valor ja presente em `dados`) e devolve uma copia de `dados` com
     * esses valores atualizados, formatados igual ao backend. Chamada antes
     * de qualquer envio pro servidor (salvar, preview, analise de IA) — o
     * backend recalcula de novo por conta propria, mas mandar o valor certo
     * evita que o painel de "Revisão"/IA mostre um numero desatualizado.
     */
    const resolverCamposCalculados = (dados: Record<string, string>): Record<string, string> => {
        const campos = modeloSelecionado?.campos || [];
        const calculados = campos.filter(c => c.tipo === 'calculado');
        if (calculados.length === 0) return dados;

        const valores = calcularValoresNumericosCampos(dados);
        const resultado = { ...dados };
        for (const c of calculados) {
            if (!c.formula) continue;
            try {
                resultado[c.variavel] = formatarNumeroBrFormula(avaliarFormula(c.formula, valores));
            } catch {
                // Formula invalida/campo referenciado sem valor: deixa como
                // estava — o backend vai recusar com 422 e a mensagem
                // especifica na hora de salvar/gerar.
            }
        }
        return resultado;
    };

    const abrirNovaParte = (slotIndex: number) => {
        setSlotNovaParte(slotIndex);
        setNovaParteForm(novaParteFormInicial);
        setShowNovaParte(true);
    };

    const buscarCepNovaParte = async (cep: string) => {
        const num = cep.replace(/\D/g, '');
        if (num.length !== 8) return;
        setBuscandoCepNova(true);
        try {
            const response = await fetch(`${API_URL}/proxy/cep/${num}`, {
                headers: { 'Authorization': `Bearer ${getToken()}` },
            });
            const data = await response.json();
            if (response.ok && !data.erro) {
                setNovaParteForm(prev => ({
                    ...prev,
                    logradouro: data.logradouro || prev.logradouro,
                    bairro: data.bairro || prev.bairro,
                    cidade: data.localidade || prev.cidade,
                    uf: data.uf || prev.uf,
                }));
            }
        } catch (err) {
            console.error('Erro ao buscar CEP:', err);
        } finally {
            setBuscandoCepNova(false);
        }
    };

    const buscarCnpjNovaParte = async (cnpj: string) => {
        const num = cnpj.replace(/\D/g, '');
        if (num.length !== 14) return;
        setBuscandoCnpjNova(true);
        try {
            const response = await fetch(`${API_URL}/proxy/cnpj/${num}`, {
                headers: { 'Authorization': `Bearer ${getToken()}` },
            });
            const data = await response.json();
            if (response.ok && data.cnpj) {
                setNovaParteForm(prev => ({
                    ...prev,
                    razao_social: data.razao_social || prev.razao_social,
                    nome_fantasia: data.nome_fantasia || prev.nome_fantasia,
                    email: data.email || prev.email,
                    telefone: data.ddd_telefone_1 ? formatTelefone(data.ddd_telefone_1) : prev.telefone,
                    cep: data.cep ? data.cep.replace(/(\d{5})(\d{3})/, '$1-$2') : prev.cep,
                    logradouro: data.descricao_tipo_de_logradouro
                        ? `${data.descricao_tipo_de_logradouro} ${data.logradouro || ''}`.trim()
                        : (data.logradouro || prev.logradouro),
                    numero: data.numero || prev.numero,
                    bairro: data.bairro || prev.bairro,
                    cidade: data.municipio || prev.cidade,
                    uf: data.uf || prev.uf,
                    complemento: data.complemento || prev.complemento,
                }));
                toast.success('Dados do CNPJ preenchidos!');
            }
        } catch (err) {
            console.error('Erro ao buscar CNPJ:', err);
        } finally {
            setBuscandoCnpjNova(false);
        }
    };

    const salvarNovaParte = async () => {
        if (!novaParteForm.nome_fantasia && !novaParteForm.razao_social) {
            toast.error('Informe o Nome Fantasia ou Razão Social');
            return;
        }
        setNovaParteSaving(true);
        try {
            const body = {
                tipo: novaParteForm.tipo,
                documento: novaParteForm.documento.replace(/\D/g, '') || null,
                nome_fantasia: novaParteForm.nome_fantasia || null,
                razao_social: novaParteForm.razao_social || null,
                email: novaParteForm.email || null,
                telefone: novaParteForm.telefone.replace(/\D/g, '') || null,
                ativo: novaParteForm.ativo,
                cep: novaParteForm.cep.replace(/\D/g, '') || null,
                logradouro: novaParteForm.logradouro || null,
                numero: novaParteForm.numero || null,
                bairro: novaParteForm.bairro || null,
                cidade: novaParteForm.cidade || null,
                uf: novaParteForm.uf || null,
                complemento: novaParteForm.complemento || null,
                representante_legal_nome: novaParteForm.representante_legal_nome || null,
                documento_representante_legal: novaParteForm.documento_representante_legal.replace(/\D/g, '') || null,
                email_representante: novaParteForm.email_representante || null,
                telefone_representante: novaParteForm.telefone_representante.replace(/\D/g, '') || null,
                empresa_id: empresaAtiva.id,
            };
            const response = await fetch(`${API_URL}/empresa/partes`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    ...(empresaAtiva.id ? { 'X-Empresa-Id': String(empresaAtiva.id) } : {}),
                },
                body: JSON.stringify(body),
            });
            const data = await response.json();
            if (response.ok) {
                toast.success('Parte criada!');
                const novaId = data?.parte?.id || data?.id;
                if (novaId) {
                    await carregarPartes(novaId, slotNovaParte);
                } else {
                    await carregarPartes();
                }
                setShowNovaParte(false);
                setSlotNovaParte(null);
            } else {
                toast.error(data.message || 'Erro ao criar parte');
            }
        } catch (error) {
            console.error('Erro ao criar parte:', error);
            toast.error('Erro de conexão');
        } finally {
            setNovaParteSaving(false);
        }
    };

    const analisarComIa = async () => {
        if (!modeloSelecionado) {
            toast.error('Selecione um modelo primeiro');
            setActiveTab('modelo');
            return;
        }
        setIaAnalisando(true);
        try {
            const payload = {
                empresa_id: empresaAtiva.id,
                modelo_id: modeloSelecionado.id,
                partes: partesSelecionadas.filter(p => p.parte_id > 0),
                dados_preenchidos: resolverCamposCalculados(dadosPreenchidos),
            };
            const response = await fetch(`${API_URL}/empresa/documentos/sugerir-obrigacoes-ia?empresa_id=${empresaAtiva.id}`, {
                method: 'POST',
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
                body: JSON.stringify(payload),
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                toast.error(data.message || 'Não foi possível analisar com IA');
                return;
            }
            const dados = data.dados || {};
            let algumaCoisa = false;
            if (Array.isArray(dados.obrigacoes) && dados.obrigacoes.length > 0) {
                const novas = dados.obrigacoes
                    .filter((o: any) => o?.descricao)
                    .map((o: any) => ({
                        descricao: String(o.descricao),
                        data_validade: o?.data_validade ? String(o.data_validade) : '',
                        alerta_dias: Array.isArray(o.alerta_dias) && o.alerta_dias.length > 0 ? o.alerta_dias.map((n: any) => Number(n)) : [30],
                    }));
                if (novas.length > 0) {
                    setObrigacoes(prev => [...prev, ...novas]);
                    algumaCoisa = true;
                }
            }
            if (dados.risco_ativo) {
                setRiscoAtivo(true);
                if (dados.risco_texto) setRiscoTexto(String(dados.risco_texto));
                algumaCoisa = true;
            }
            if (dados.possui_clausula_sensivel) {
                setPossuiClausulaSensivel(true);
                if (dados.notas_clausula_sensivel) setNotasClausulaSensivel(String(dados.notas_clausula_sensivel));
                algumaCoisa = true;
            }
            setIaPreenchido(true);
            toast.success(algumaCoisa ? 'IA analisou o documento. Revise as sugestões.' : 'IA não identificou obrigações ou riscos relevantes.');
        } catch (err) {
            console.error('Erro ao analisar com IA:', err);
            toast.error('Erro ao analisar com IA');
        } finally {
            setIaAnalisando(false);
        }
    };

    const handleSave = async () => {
        if (!modeloSelecionado) { toast.error('Selecione um modelo'); setActiveTab('modelo'); return; }
        if (!nome.trim()) { toast.error('O nome é obrigatório'); setActiveTab('modelo'); return; }

        const camposAvulsos = modeloSelecionado.campos?.filter(c => c.origem === 'avulsa' && !ehCampoAssinatura(c)) || [];
        for (const campo of camposAvulsos) {
            if (campo.obrigatorio && !dadosPreenchidos[campo.variavel]?.trim()) {
                toast.error(`O campo "${campo.label}" é obrigatório`);
                setActiveTab('campos');
                return;
            }
            // Feedback imediato pro usuario — a validacao que vale de verdade
            // e sempre a do backend (resolverCamposEspeciais), que roda de
            // novo no submit.
            if (campo.tipo === 'percentual') {
                const bruto = dadosPreenchidos[campo.variavel];
                if (bruto && bruto.trim() !== '') {
                    const numero = paraNumeroFormula(bruto);
                    if (numero === null || numero < 0 || numero > 100) {
                        toast.error(`O campo "${campo.label}" deve ser um percentual entre 0 e 100`);
                        setActiveTab('campos');
                        return;
                    }
                }
            }
        }

        try {
            setSalvando(true);
            const payload = {
                empresa_id: empresaAtiva.id,
                modelo_id: modeloSelecionado.id,
                titulo: nome,
                partes: partesSelecionadas.filter(p => p.parte_id > 0),
                dados_preenchidos: resolverCamposCalculados(dadosPreenchidos),
                descricao: observacoes || null,
                pasta_id: pastaDestino || null,
                risco_ativo: riscoAtivo,
                risco_texto: riscoAtivo ? (riscoTexto.trim() || null) : null,
                possui_clausula_sensivel: possuiClausulaSensivel,
                notas_clausula_sensivel: possuiClausulaSensivel ? (notasClausulaSensivel.trim() || null) : null,
            };

            const response = await fetch(`${API_URL}/empresa/documentos/gerar`, {
                method: 'POST',
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
                body: JSON.stringify(payload),
            });

            const data = await response.json();
            if (!response.ok) { toast.error(data.message || 'Erro ao criar documento'); return; }

            const documentoId = data.documento?.id;

            if (documentoId) {
                const finResponse = await fetch(`${API_URL}/empresa/documentos/${documentoId}/finalizar?empresa_id=${empresaAtiva.id}`, {
                    method: 'POST',
                    headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
                    body: JSON.stringify({}),
                });
                const finData = await finResponse.json();
                if (!finResponse.ok) {
                    toast.error(finData.message || 'Erro ao finalizar documento');
                    return;
                }
                for (const obg of obrigacoes) {
                    try {
                        await fetch(`${API_URL}/empresa/documentos/${documentoId}/obrigacoes?empresa_id=${empresaAtiva.id}`, {
                            method: 'POST',
                            headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
                            body: JSON.stringify(obg),
                        });
                    } catch (err) {
                        console.error('Erro ao salvar obrigação:', err);
                    }
                }
            }

            toast.success('Documento gerado com sucesso!');

            if (documentoId) {
                // Em vez de sair, abre a etapa de editor (revisar/ajustar o
                // documento de verdade no OnlyOffice) embutida no proprio wizard
                if (providersConfigurados.length > 0) {
                    const signatariosDasPartes = await montarSignatariosDasPartes(documentoId);
                    if (signatariosDasPartes.length > 0) {
                        setSignatariosAssinatura(signatariosDasPartes);
                    }
                }
                setDocumentoGeradoId(documentoId);
                setActiveTab('editor');
                return;
            }

            setTimeout(() => navigate('/arquivos'), 1000);
        } catch (error) {
            console.error('Erro ao salvar:', error);
            toast.error('Erro de conexão');
        } finally {
            setSalvando(false);
        }
    };

    // ===== Etapa 5: Assinatura via DocuSign =====

    // Extrai dados de signatário (nome/email/telefone) de uma Parte cadastrada.
    // PJ: usa o representante legal (a empresa em si nao assina). PF: usa os
    // dados da própria parte. Mesma regra do modal de Arquivos.
    const dadosSignatarioDeParte = (parte: Parte) => {
        if (parte.tipo === 'pj') {
            return {
                nome: parte.representante_legal_nome || parte.nome_fantasia || parte.razao_social || '',
                email: parte.email_representante || parte.email || '',
                telefone: parte.telefone_representante || parte.telefone || '',
            };
        }
        return {
            nome: parte.nome_fantasia || parte.razao_social || '',
            email: parte.email || '',
            telefone: parte.telefone || '',
        };
    };

    // Pre-preenche os signatarios com a lista sugerida pelo backend pro
    // documento recem-gerado -- mesmo endpoint (signatarios-sugeridos ->
    // SignatarioAssinaturaService) que o modal "Enviar para Assinatura
    // Digital" de Arquivos usa, que ja decide se o cônjuge entra sozinho
    // checando a âncora {{ASSINATURA_CONJUGE_PARTE_N}}/
    // {{RUBRICA_CONJUGE_PARTE_N}} no modelo -- evita reimplementar essa
    // regra aqui (e ter as duas telas divergindo com o tempo). Se a
    // requisição falhar, cai num fallback local mais simples (parte +
    // cônjuge sempre que cadastrado, sem checar âncora).
    const montarSignatariosDasPartes = async (documentoId: number): Promise<SignatarioAssinatura[]> => {
        try {
            const res = await fetch(`${API_URL}/empresa/documentos/${documentoId}/signatarios-sugeridos`, {
                headers: { 'Authorization': `Bearer ${getToken()}`, 'X-Empresa-Id': String(empresaAtiva?.id || '') },
            });
            if (!res.ok) throw new Error('Falha ao buscar signatários sugeridos');
            const data = await res.json();
            const sugeridos = (data.signatarios || []) as Array<{ papel: string; label: string; nome: string; email: string; telefone: string; pendente?: boolean }>;
            return sugeridos.map((s, idx) => ({
                id: `sig-${idx + 1}`,
                nome: s.nome,
                email: s.email,
                telefone: s.telefone,
                label: s.label,
                papel: s.papel,
            }));
        } catch {
            const lista: SignatarioAssinatura[] = [];
            let contador = 0;
            partesSelecionadas.forEach((ps, index) => {
                const parte = partes.find(p => p.id === ps.parte_id);
                if (!parte) return;
                const papel = resolverNomeParte(ps.papel, index + 1);
                const papelMaquina = `PARTE_${index + 1}`;

                const dados = dadosSignatarioDeParte(parte);
                if (!dados.nome) return;

                contador++;
                lista.push({ id: `sig-${contador}`, nome: dados.nome, email: dados.email, telefone: dados.telefone, label: papel, papel: papelMaquina });

                if (parte.conjuge && (parte.conjuge_nome || parte.conjuge_email)) {
                    contador++;
                    lista.push({
                        id: `sig-${contador}`,
                        nome: parte.conjuge_nome || '',
                        email: parte.conjuge_email || '',
                        telefone: parte.conjuge_telefone || '',
                        label: `Cônjuge de ${papel}`,
                        papel: `CONJUGE_${papelMaquina}`,
                    });
                }
            });
            return lista;
        }
    };

    const dadosSignatarioDeConjuge = (parte: Parte) => ({
        nome: parte.conjuge_nome || '',
        email: parte.conjuge_email || '',
        telefone: parte.conjuge_telefone || '',
    });

    // Opções do seletor "Adicionar de uma parte cadastrada" -- mesmo padrão do
    // modal "Enviar para Assinatura Digital" em Arquivos: uma opção por parte
    // (usando representante legal se PJ) e mais uma pro cônjuge, quando houver.
    type OpcaoSignatarioGerar = { value: string; label: string; email: string; parte: Parte; origem: 'parte' | 'conjuge' };

    const opcoesSignatariosDeTodasPartes = (): OpcaoSignatarioGerar[] => {
        const opcoes: OpcaoSignatarioGerar[] = [];
        partes.forEach(parte => {
            const dados = dadosSignatarioDeParte(parte);
            const nomeExibicao = parte.nome_fantasia || parte.razao_social || dados.nome || `Parte #${parte.id}`;
            opcoes.push({ value: `parte-${parte.id}`, label: nomeExibicao, email: dados.email || '', parte, origem: 'parte' });
            if (parte.conjuge && (parte.conjuge_nome || parte.conjuge_email)) {
                opcoes.push({
                    value: `conjuge-${parte.id}`,
                    label: `Cônjuge de ${nomeExibicao}`,
                    email: parte.conjuge_email || '',
                    parte,
                    origem: 'conjuge',
                });
            }
        });
        return opcoes;
    };

    const filtrarOpcaoSignatarioGerar = (option: { data: OpcaoSignatarioGerar }, raw: string): boolean => {
        const termo = raw.toLowerCase();
        const { parte, origem } = option.data;
        const campos = origem === 'conjuge'
            ? [parte.conjuge_nome, parte.conjuge_email]
            : [parte.nome_fantasia, parte.razao_social, parte.documento, parte.email, parte.representante_legal_nome];
        return campos.some(c => (c || '').toLowerCase().includes(termo));
    };

    const adicionarSignatarioDeParte = (parte: Parte, origem: 'parte' | 'conjuge') => {
        const dados = origem === 'conjuge' ? dadosSignatarioDeConjuge(parte) : dadosSignatarioDeParte(parte);
        if (!dados.email.trim()) {
            toast.error('Essa parte não tem e-mail cadastrado.');
            return;
        }
        const nomeExibicao = parte.nome_fantasia || parte.razao_social || `Parte #${parte.id}`;
        const label = origem === 'conjuge' ? `Cônjuge de ${nomeExibicao}` : nomeExibicao;

        setSignatariosAssinatura(prev => {
            // Reaproveita uma linha em branco (ex: a criada por "Adicionar
            // signatário") em vez de empilhar uma nova.
            const idxVazio = prev.findIndex(s => !s.nome.trim() && !s.email.trim());
            const novoSig: SignatarioAssinatura = { id: `sig-${Date.now()}`, ...dados, label };
            if (idxVazio >= 0) {
                const novaLista = [...prev];
                novaLista[idxVazio] = { ...novoSig, id: prev[idxVazio].id };
                return novaLista;
            }
            return [...prev, novoSig];
        });
    };

    const adicionarSignatarioAssinatura = () => {
        setSignatariosAssinatura(prev => [...prev, { id: `sig-${Date.now()}`, nome: '', email: '', telefone: '' }]);
    };

    const removerSignatarioAssinatura = (id: string) => {
        if (signatariosAssinatura.length <= 1) return;
        setSignatariosAssinatura(prev => prev.filter(s => s.id !== id));
    };

    const atualizarSignatarioAssinatura = (id: string, campo: 'nome' | 'email' | 'telefone', valor: string) => {
        setSignatariosAssinatura(prev => prev.map(s => (s.id === id ? { ...s, [campo]: valor } : s)));
    };

    const NOME_PROVIDER: Record<ProviderAssinatura, string> = {
        clicksign: 'ClickSign',
        zapsign: 'ZapSign',
        docusign: 'DocuSign',
    };

    const handleEnviarParaAssinatura = async () => {
        if (!providerSelecionado) {
            toast.error('Selecione uma integração de assinatura');
            return;
        }
        const validos = signatariosAssinatura.filter(s => s.nome.trim() && s.email.trim());
        if (validos.length === 0) {
            toast.error('Adicione pelo menos um signatário com nome e e-mail');
            return;
        }
        if (!documentoGeradoId) return;

        try {
            setEnviandoAssinatura(true);
            const response = await fetch(`${API_URL}/empresa/documentos/enviar-assinatura-multi`, {
                method: 'POST',
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    provider: providerSelecionado,
                    documento_ids: [documentoGeradoId],
                    signatarios: validos.map(s => ({ nome: s.nome, email: s.email, telefone: s.telefone || '', papel: s.papel || undefined })),
                }),
            });
            const data = await response.json();
            if (!response.ok) {
                toast.error(data.message || `Falha ao enviar para o ${NOME_PROVIDER[providerSelecionado]}`);
                return;
            }
            toast.success(`Documento enviado para assinatura no ${NOME_PROVIDER[providerSelecionado]}!`);
            setTimeout(() => navigate('/arquivos'), 1000);
        } catch (error) {
            console.error('Erro ao enviar para assinatura:', error);
            toast.error('Erro de conexão');
        } finally {
            setEnviandoAssinatura(false);
        }
    };

    const handlePularAssinatura = () => {
        navigate('/arquivos');
    };

    const handlePreview = async () => {
        if (!modeloSelecionado) return;
        try {
            setPreviewLoading(true);
            const payload = {
                modelo_id: modeloSelecionado.id,
                partes: partesSelecionadas.filter(p => p.parte_id > 0),
                dados_preenchidos: resolverCamposCalculados(dadosPreenchidos),
            };

            // Para modelos DOCX: gera temp e abre no OnlyOffice
            const res = await fetch(`${API_URL}/empresa/documentos/preview-temp?empresa_id=${empresaAtiva.id}`, {
                method: 'POST',
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
                body: JSON.stringify(payload),
            });

            if (!res.ok) {
                const errData = await res.json().catch(() => null);
                toast.error(errData?.message || 'Erro ao gerar pré-visualização');
                return;
            }

            const data = await res.json();

            if (data.tipo === 'html') {
                // Modelo HTML: usa preview antigo para obter HTML e mostrar no DocumentViewer
                const htmlRes = await fetch(`${API_URL}/empresa/documentos/preview?empresa_id=${empresaAtiva.id}`, {
                    method: 'POST',
                    headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json', 'Accept': '*/*' },
                    body: JSON.stringify(payload),
                });
                if (!htmlRes.ok) {
                    toast.error('Erro ao gerar pré-visualização');
                    return;
                }
                const html = await htmlRes.text();
                setPreviewType('html');
                setPreviewHtml(html);
                setPreviewBuffer(null);
                setShowPreview(true);
            } else if (data.token) {
                // Modelo DOCX: salva draft e navega para o visualizador OnlyOffice
                salvarDraft();
                navigate(`/documentos/preview-temp/${data.token}?from=/arquivos/gerar`);
            }
        } catch (err) {
            console.error('Erro ao gerar preview:', err);
            toast.error('Erro ao gerar pré-visualização');
        } finally {
            setPreviewLoading(false);
        }
    };

    const modelosOptions = modelos.map(m => ({ value: m.id, label: m.nome, categoria: m.categoria }));
    const partesOptions = partes.filter(p => p.nome_fantasia || p.razao_social || p.documento).map(p => ({
        value: p.id,
        label: `${p.nome_fantasia || p.razao_social || 'Sem nome'} - ${p.documento || 'Sem documento'}`,
    }));

    const selectStyles = {
        control: (base: any, state: any) => ({
            ...base, borderRadius: '0.75rem',
            borderColor: state.isFocused ? 'var(--primary)' : 'var(--border)',
            padding: '6px',
            backgroundColor: 'var(--background)',
            boxShadow: state.isFocused ? '0 0 0 3px color-mix(in srgb, var(--primary) 15%, transparent)' : 'none',
            '&:hover': { borderColor: 'var(--primary)' },
        }),
        option: (base: any, state: any) => ({
            ...base,
            backgroundColor: state.isSelected ? 'var(--primary)' : state.isFocused ? 'var(--accent)' : 'var(--card)',
            color: state.isSelected ? 'var(--primary-foreground)' : 'var(--foreground)',
            padding: '12px 16px',
        }),
        menu: (base: any) => ({ ...base, borderRadius: '0.75rem', boxShadow: '0 10px 40px rgba(0,0,0,0.15)', overflow: 'hidden', backgroundColor: 'var(--card)' }),
        singleValue: (base: any) => ({ ...base, color: 'var(--foreground)' }),
    };

    const temPartes = modeloSelecionado?.campos?.some(c => c.papel_parte);
    const temCamposAvulsos = (modeloSelecionado?.campos?.filter(c => c.origem === 'avulsa' && !ehCampoAssinatura(c)).length ?? 0) > 0;

    const resolverNomeParte = (papel: string, fallbackIndex?: number) => {
        const funcao = modeloSelecionado?.partes_labels?.[papel]?.trim();
        if (funcao) return funcao;
        const numero = papel.startsWith('PARTE_') ? papel.replace('PARTE_', '') : (fallbackIndex !== undefined ? String(fallbackIndex) : papel);
        return `Parte ${numero}`;
    };

    const tabs = [
        { id: 'modelo', label: '1. Modelo', icon: FileText, enabled: true },
        { id: 'partes', label: '2. Partes', icon: Users, enabled: !!modeloSelecionado && temPartes },
        { id: 'campos', label: '3. Dados', icon: Settings, enabled: !!modeloSelecionado && temCamposAvulsos },
        { id: 'revisao', label: '4. Revisão', icon: Eye, enabled: !!modeloSelecionado },
        { id: 'editor', label: '5. Editor', icon: Pencil, enabled: !!documentoGeradoId },
        { id: 'assinatura', label: '6. Assinatura', icon: FileSignature, enabled: providersConfigurados.length > 0 && !!documentoGeradoId },
    ];

    const proximaTab = () => {
        const enabledTabs = tabs.filter(t => t.enabled);
        const currentIndex = enabledTabs.findIndex(t => t.id === activeTab);
        if (currentIndex < enabledTabs.length - 1) setActiveTab(enabledTabs[currentIndex + 1].id as any);
    };

    const tabAnterior = () => {
        const enabledTabs = tabs.filter(t => t.enabled);
        const currentIndex = enabledTabs.findIndex(t => t.id === activeTab);
        if (currentIndex > 0) setActiveTab(enabledTabs[currentIndex - 1].id as any);
    };

    return (
        <div className="min-h-screen p-6">

            <div className="w-full">
                {/* HEADER */}
                <div className="flex items-center gap-4 mb-6">
                    <Button variant="outline" size="icon" onClick={() => navigate('/arquivos')} title="Voltar">
                        <ArrowLeft size={20} />
                    </Button>
                    <div>
                        <h2 className="text-2xl font-black text-foreground tracking-tight">Gerar Documento a partir de Modelo</h2>
                        <p className="text-muted-foreground text-sm">Siga os passos para gerar um novo documento</p>
                    </div>
                </div>

                {/* Step progress indicator */}
                <div className="flex items-center gap-2 mb-4 px-1">
                    {tabs.map((tab, index) => {
                        const activeIndex = tabs.findIndex(t => t.id === activeTab);
                        const isCompleted = index < activeIndex;
                        const isActive = tab.id === activeTab;
                        return (
                            <React.Fragment key={tab.id}>
                                <div className="flex items-center gap-2 shrink-0">
                                    <div className={cn(
                                        'flex size-7 items-center justify-center rounded-full text-xs font-bold shrink-0 transition-colors',
                                        isCompleted ? 'bg-primary text-primary-foreground' :
                                            isActive ? 'bg-primary/10 text-primary border-2 border-primary' :
                                                'bg-muted text-muted-foreground',
                                    )}>
                                        {isCompleted ? <Check size={14} /> : index + 1}
                                    </div>
                                    <span className={cn(
                                        'text-xs font-semibold hidden sm:inline',
                                        isActive ? 'text-primary' : isCompleted ? 'text-foreground' : 'text-muted-foreground',
                                    )}>
                                        {tab.label.replace(/^\d+\.\s*/, '')}
                                    </span>
                                </div>
                                {index < tabs.length - 1 && (
                                    <div className={cn('h-0.5 flex-1 rounded-full', isCompleted ? 'bg-primary' : 'bg-border')} />
                                )}
                            </React.Fragment>
                        );
                    })}
                </div>

                <div className="bg-card rounded-2xl shadow-sm border border-border">
                    {/* Tabs */}
                    <Tabs value={activeTab} onValueChange={(v) => setActiveTab(v as any)}>
                        <TabsList variant="line" className="flex w-full border-b rounded-none h-auto p-0 bg-transparent">
                            {tabs.map((tab) => {
                                const Icon = tab.icon;
                                return (
                                    <TabsTrigger
                                        key={tab.id}
                                        value={tab.id}
                                        disabled={!tab.enabled}
                                        className="flex-1 flex items-center justify-center gap-2 py-3 px-4 text-sm font-bold rounded-none data-[state=active]:bg-primary/5 data-[state=active]:text-primary data-[state=active]:shadow-none"
                                    >
                                        <Icon size={16} />
                                        <span className="hidden md:inline">{tab.label}</span>
                                    </TabsTrigger>
                                );
                            })}
                        </TabsList>
                    </Tabs>

                    {/* Tab Content */}
                    <div className="p-6">
                        {activeTab === 'modelo' && (
                            <div className="space-y-5">
                                <div className="space-y-2">
                                    <Label>Modelo <span className="text-destructive">*</span></Label>
                                    <Select
                                        value={modelosOptions.find(m => m.value === modeloSelecionado?.id) || null}
                                        onChange={(option) => option && selecionarModelo(option.value)}
                                        options={modelosOptions}
                                        placeholder="Buscar modelo..."
                                        isClearable isSearchable
                                        noOptionsMessage={() => 'Nenhum modelo encontrado'}
                                        formatOptionLabel={(option: any) => (
                                            <div className="flex items-center justify-between">
                                                <span className="font-medium">{option.label}</span>
                                                {option.categoria && <span className="text-xs bg-muted text-muted-foreground px-2 py-0.5 rounded-full">{option.categoria}</span>}
                                            </div>
                                        )}
                                        styles={selectStyles}
                                    />
                                </div>
                                {modeloSelecionado && (
                                    <div className="p-4 border border-success/20 bg-success/10 rounded-xl">
                                        <div className="flex items-start gap-3">
                                            <CheckCircle className="text-success mt-0.5" size={20} />
                                            <div>
                                                <p className="font-bold text-success">{modeloSelecionado.nome}</p>
                                                {modeloSelecionado.descricao && <p className="text-sm text-success/90 mt-1">{modeloSelecionado.descricao}</p>}
                                                <p className="text-xs text-success/80 mt-2">{modeloSelecionado.campos?.length || 0} variáveis configuradas</p>
                                            </div>
                                        </div>
                                    </div>
                                )}
                                <div className="space-y-2">
                                    <Label>Nome do Documento <span className="text-destructive">*</span></Label>
                                    <Input
                                        value={nome}
                                        onChange={e => setNome(e.target.value)}
                                        placeholder="Ex: Contrato de Prestação de Serviços - João Silva"
                                        className="h-11"
                                    />
                                </div>
                            </div>
                        )}

                        {activeTab === 'partes' && modeloSelecionado && (
                            <div className="grid gap-4 sm:grid-cols-2">
                                {partesSelecionadas.map((ps, index) => {
                                    return (
                                        <Card key={index} className="gap-3 py-4">
                                            <CardContent className="space-y-3">
                                                <div className="flex items-center justify-between">
                                                    <Badge variant="secondary" className="gap-1.5 py-1 px-2.5">
                                                        <Users size={12} />
                                                        {resolverNomeParte(ps.papel, index + 1)}
                                                    </Badge>
                                                </div>
                                                <Select
                                                    value={partesOptions.find(p => p.value === ps.parte_id) || null}
                                                    onChange={(option) => option && setPartesSelecionadas(prev => prev.map((item, i) => i === index ? { ...item, parte_id: option.value } : item))}
                                                    options={partesOptions} placeholder="Selecionar parte..." isSearchable
                                                    noOptionsMessage={() => 'Nenhuma parte encontrada'} styles={selectStyles}
                                                />
                                            </CardContent>
                                            <CardFooter className="justify-end gap-2 pt-1">
                                                <Button type="button" variant="ghost" size="sm" onClick={() => abrirNovaParte(index)}
                                                    className="text-primary hover:text-primary">
                                                    <Plus size={14} /> Cadastrar nova parte
                                                </Button>
                                                <Button type="button" variant="ghost" size="sm"
                                                    onClick={() => setPartesSelecionadas(prev => prev.filter((_, i) => i !== index))}
                                                    className="text-destructive hover:text-destructive">
                                                    Remover
                                                </Button>
                                            </CardFooter>
                                        </Card>
                                    );
                                })}
                                {partesSelecionadas.length < 6 && (() => {
                                    const proximoPapel = `PARTE_${partesSelecionadas.length + 1}`;
                                    const proximoNome = resolverNomeParte(proximoPapel, partesSelecionadas.length + 1);
                                    return (
                                        <Card
                                            onClick={() => setPartesSelecionadas(prev => [...prev, { parte_id: 0, papel: proximoPapel }])}
                                            className="border-2 border-dashed border-border shadow-none bg-transparent items-center justify-center py-8 cursor-pointer text-muted-foreground hover:border-primary/50 hover:text-primary transition-colors"
                                        >
                                            <CardContent className="flex items-center justify-center gap-2">
                                                <Users size={18} /> Adicionar {proximoNome}
                                            </CardContent>
                                        </Card>
                                    );
                                })()}
                            </div>
                        )}

                        {activeTab === 'campos' && modeloSelecionado && (
                            <div className="space-y-4">
                                {/* Banner de analise IA - preenche risco/sensivel antes de salvar */}
                                {temIa && (
                                    <div className="flex flex-col items-start gap-3 px-4 py-3 bg-primary/5 border border-primary/20 rounded-xl sm:flex-row sm:items-center sm:justify-between">
                                        <div className="flex items-start gap-2 text-sm text-primary sm:items-center">
                                            <Sparkles size={16} className="mt-0.5 shrink-0 sm:mt-0" />
                                            <span>
                                                {iaPreenchido
                                                    ? 'IA analisou o preview. Revise as sugestões abaixo.'
                                                    : 'A IA pode analisar o preview do documento e sugerir riscos, cláusulas sensíveis e obrigações.'}
                                            </span>
                                        </div>
                                        <Button
                                            type="button"
                                            size="sm"
                                            onClick={analisarComIa}
                                            disabled={iaAnalisando}
                                            className="w-full shrink-0 font-bold text-xs uppercase tracking-wider sm:w-auto"
                                        >
                                            {iaAnalisando ? <Loader2 size={14} className="animate-spin" /> : <Sparkles size={14} />}
                                            {iaAnalisando ? 'Analisando...' : iaPreenchido ? 'Reanalisar' : 'Analisar com IA'}
                                        </Button>
                                    </div>
                                )}
                                <div className="grid grid-cols-12 gap-4">
                                    {modeloSelecionado.campos?.filter(c => c.origem === 'avulsa' && !ehCampoAssinatura(c)).map((campo, index) => {
                                        const colSpanClass = campo.tamanho >= 100 ? 'col-span-12'
                                            : campo.tamanho >= 66 ? 'col-span-12 sm:col-span-8'
                                            : campo.tamanho >= 50 ? 'col-span-12 sm:col-span-6'
                                            : campo.tamanho >= 33 ? 'col-span-12 sm:col-span-4'
                                            : 'col-span-12 sm:col-span-3';
                                        const handleChange = (valor: string) => {
                                            if (campo.mascara && campo.mascara !== 'nenhuma') atualizarCampo(campo.variavel, formatarMascara(valor, campo.mascara));
                                            else atualizarCampo(campo.variavel, valor);
                                        };
                                        const getPlaceholder = () => {
                                            switch (campo.mascara) {
                                                case 'cpf': return '000.000.000-00';
                                                case 'cnpj': return '00.000.000/0000-00';
                                                case 'cep': return '00000-000';
                                                case 'telefone': return '(00) 0000-0000';
                                                case 'celular': return '(00) 00000-0000';
                                                case 'moeda': return '0,00';
                                                default: return `Digite ${campo.label.toLowerCase()}...`;
                                            }
                                        };
                                        const opcoes = campo.opcoes || [];
                                        // Multiselect grava como texto puro (as opcoes escolhidas, separadas
                                        // por ", ") — e assim que o backend substitui no documento, sem
                                        // tratamento especial (ver DocumentoController::resolverCamposEspeciais).
                                        const selecionadasMulti = (dadosPreenchidos[campo.variavel] || '')
                                            .split(',').map(v => v.trim()).filter(Boolean);
                                        const toggleMulti = (opcao: string) => {
                                            const novas = selecionadasMulti.includes(opcao)
                                                ? selecionadasMulti.filter(v => v !== opcao)
                                                : [...selecionadasMulti, opcao];
                                            atualizarCampo(campo.variavel, novas.join(', '));
                                        };

                                        let calculadoValor = '';
                                        let calculadoErro: string | null = null;
                                        if (campo.tipo === 'calculado') {
                                            if (!campo.formula) {
                                                calculadoErro = 'Campo calculado sem fórmula configurada.';
                                            } else {
                                                try {
                                                    const valores = calcularValoresNumericosCampos(dadosPreenchidos);
                                                    calculadoValor = formatarNumeroBrFormula(avaliarFormula(campo.formula, valores));
                                                } catch (e) {
                                                    calculadoErro = e instanceof Error ? e.message : 'Não foi possível calcular este campo.';
                                                }
                                            }
                                        }

                                        return (
                                            <div key={index} className={cn('space-y-1', colSpanClass)}>
                                                <label className="flex items-center gap-1.5 text-sm font-medium text-foreground">
                                                    {campo.label}
                                                    {campo.obrigatorio && <span className="text-destructive ml-0.5">*</span>}
                                                    {campo.texto_ajuda && (
                                                        <span title={campo.texto_ajuda} className="inline-flex cursor-help text-muted-foreground">
                                                            <HelpCircle size={14} aria-hidden="true" />
                                                        </span>
                                                    )}
                                                </label>
                                                {campo.tipo === 'textarea' ? (
                                                    <textarea value={dadosPreenchidos[campo.variavel] || ''} onChange={e => handleChange(e.target.value)}
                                                        className="w-full px-3 py-2 border border-border rounded-lg text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none"
                                                        placeholder={`Digite ${campo.label.toLowerCase()}...`} rows={3} />
                                                ) : campo.tipo === 'moeda' || campo.mascara === 'moeda' || campo.variavel.toLowerCase().includes('valor') ? (
                                                    <div className="relative">
                                                        <span className="absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground text-sm">R$</span>
                                                        <input type="text" value={dadosPreenchidos[campo.variavel] || ''}
                                                            onChange={e => atualizarCampo(campo.variavel, formatarMascara(e.target.value, 'moeda'))}
                                                            className="w-full pl-10 pr-3 py-2 border border-border rounded-lg text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" placeholder="0,00" />
                                                    </div>
                                                ) : campo.tipo === 'data' ? (
                                                    <input type="date" value={dadosPreenchidos[campo.variavel] || ''} onChange={e => atualizarCampo(campo.variavel, e.target.value)}
                                                        className="w-full px-3 py-2 border border-border rounded-lg text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" />
                                                ) : campo.tipo === 'percentual' ? (
                                                    <div className="relative">
                                                        <input type="text" inputMode="decimal" value={dadosPreenchidos[campo.variavel] || ''}
                                                            onChange={e => atualizarCampo(campo.variavel, e.target.value)}
                                                            className="w-full pl-3 pr-8 py-2 border border-border rounded-lg text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none"
                                                            placeholder="0 a 100" />
                                                        <span className="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground text-sm">%</span>
                                                    </div>
                                                ) : campo.tipo === 'calculado' ? (
                                                    <div>
                                                        <input type="text" disabled readOnly value={calculadoErro ? '—' : calculadoValor}
                                                            className="w-full px-3 py-2 border border-border rounded-lg text-sm bg-muted text-muted-foreground cursor-not-allowed" />
                                                        <p className={cn('mt-1 text-xs', calculadoErro ? 'text-destructive' : 'text-muted-foreground')}>
                                                            {calculadoErro ?? 'Calculado automaticamente a partir de outros campos.'}
                                                        </p>
                                                    </div>
                                                ) : campo.tipo === 'checkbox' ? (
                                                    <label className="flex items-center gap-2 cursor-pointer select-none py-2">
                                                        <input type="checkbox" checked={dadosPreenchidos[campo.variavel] === 'true'}
                                                            onChange={e => atualizarCampo(campo.variavel, e.target.checked ? 'true' : 'false')}
                                                            className="w-4 h-4 accent-primary" />
                                                        <span className="text-sm text-muted-foreground">
                                                            {dadosPreenchidos[campo.variavel] === 'true' ? 'Sim' : 'Não'}
                                                        </span>
                                                    </label>
                                                ) : campo.tipo === 'select' ? (
                                                    <select value={dadosPreenchidos[campo.variavel] || ''} onChange={e => atualizarCampo(campo.variavel, e.target.value)}
                                                        className="h-9 w-full rounded-lg border border-border bg-transparent px-3 text-sm outline-none focus:ring-2 focus:ring-primary/20 focus:border-primary/50">
                                                        <option value="">Selecione...</option>
                                                        {opcoes.map(op => <option key={op} value={op}>{op}</option>)}
                                                    </select>
                                                ) : campo.tipo === 'radio' ? (
                                                    <div className="flex flex-wrap gap-x-4 gap-y-2 py-1">
                                                        {opcoes.map(op => (
                                                            <label key={op} className="flex items-center gap-1.5 text-sm cursor-pointer select-none">
                                                                <input type="radio" name={`radio-${campo.variavel}`} value={op}
                                                                    checked={dadosPreenchidos[campo.variavel] === op}
                                                                    onChange={() => atualizarCampo(campo.variavel, op)}
                                                                    className="accent-primary" />
                                                                {op}
                                                            </label>
                                                        ))}
                                                    </div>
                                                ) : campo.tipo === 'multiselect' ? (
                                                    <div className="flex flex-wrap gap-x-4 gap-y-2 py-1">
                                                        {opcoes.map(op => (
                                                            <label key={op} className="flex items-center gap-1.5 text-sm cursor-pointer select-none">
                                                                <input type="checkbox" checked={selecionadasMulti.includes(op)}
                                                                    onChange={() => toggleMulti(op)}
                                                                    className="accent-primary" />
                                                                {op}
                                                            </label>
                                                        ))}
                                                    </div>
                                                ) : (
                                                    <input type={campo.tipo === 'numero' ? 'number' : 'text'} value={dadosPreenchidos[campo.variavel] || ''} onChange={e => handleChange(e.target.value)}
                                                        className="w-full px-3 py-2 border border-border rounded-lg text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" placeholder={getPlaceholder()} />
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                                <div className="space-y-2 pt-4 border-t">
                                    <label className="block text-sm font-bold text-foreground">Observações Internas</label>
                                    <textarea value={observacoes} onChange={e => setObservacoes(e.target.value)}
                                        placeholder="Observações internas (não aparece no documento)..." rows={2}
                                        className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none resize-none" />
                                </div>

                                {/* Risco declarado */}
                                <div className="pt-4 border-t space-y-2">
                                    <label className="flex items-center gap-2 cursor-pointer select-none">
                                        <input
                                            type="checkbox"
                                            checked={riscoAtivo}
                                            onChange={e => setRiscoAtivo(e.target.checked)}
                                            className="w-4 h-4 accent-destructive"
                                        />
                                        <span className="text-sm font-bold text-foreground">Risco declarado</span>
                                        <span className="text-xs text-muted-foreground font-normal">Sinalize riscos jurídicos relevantes</span>
                                    </label>
                                    {riscoAtivo && (
                                        <textarea
                                            value={riscoTexto}
                                            onChange={e => setRiscoTexto(e.target.value)}
                                            placeholder="Descreva o risco identificado..."
                                            rows={2}
                                            className="w-full px-4 py-3 border border-destructive/20 bg-destructive/5 rounded-xl text-sm focus:ring-2 focus:ring-destructive/20 focus:border-destructive/50 outline-none resize-none"
                                        />
                                    )}
                                </div>

                                {/* Clausula sensivel */}
                                <div className="space-y-2">
                                    <label className="flex items-center gap-2 cursor-pointer select-none">
                                        <input
                                            type="checkbox"
                                            checked={possuiClausulaSensivel}
                                            onChange={e => setPossuiClausulaSensivel(e.target.checked)}
                                            className="w-4 h-4 accent-warning"
                                        />
                                        <span className="text-sm font-bold text-foreground">Cláusula sensível</span>
                                        <span className="text-xs text-muted-foreground font-normal">Confidencialidade, exclusividade, multas etc.</span>
                                    </label>
                                    {possuiClausulaSensivel && (
                                        <textarea
                                            value={notasClausulaSensivel}
                                            onChange={e => setNotasClausulaSensivel(e.target.value)}
                                            placeholder="Descreva a cláusula sensível..."
                                            rows={2}
                                            className="w-full px-4 py-3 border border-warning/20 bg-warning/5 rounded-xl text-sm focus:ring-2 focus:ring-warning/20 focus:border-warning/50 outline-none resize-none"
                                        />
                                    )}
                                </div>
                            </div>
                        )}

                        {activeTab === 'editor' && documentoGeradoId && (
                            <div className="space-y-3 -m-6 md:-m-0">
                                <div className="hidden md:flex items-center gap-2 px-1 text-xs text-muted-foreground">
                                    <Pencil size={14} className="text-primary" />
                                    Edite o documento diretamente aqui — as alterações são salvas de verdade.
                                </div>
                                <div className="relative w-full h-[70vh] bg-muted rounded-xl overflow-hidden border border-border">
                                    {editorCarregando && (
                                        <div className="absolute inset-0 z-10 bg-muted flex flex-col items-center justify-center gap-3">
                                            <Loader2 size={28} className="animate-spin text-primary" />
                                            <p className="text-sm text-muted-foreground">Carregando editor...</p>
                                        </div>
                                    )}
                                    {editorErro && (
                                        <div className="absolute inset-0 z-10 bg-muted flex flex-col items-center justify-center gap-3 p-6 text-center">
                                            <p className="text-sm font-bold text-destructive">Não foi possível carregar o editor</p>
                                            <p className="text-xs text-muted-foreground whitespace-pre-line max-w-md">{editorErro}</p>
                                            <Button size="sm" variant="outline" onClick={() => setEditorRetryKey(k => k + 1)} className="mt-1">
                                                Tentar novamente
                                            </Button>
                                        </div>
                                    )}
                                    <div key={editorSessao} id="gerar-documento-onlyoffice" className="w-full h-full" style={{ display: editorCarregando || editorErro ? 'none' : 'block' }} />
                                </div>
                            </div>
                        )}

                        {activeTab === 'assinatura' && documentoGeradoId && (
                            <div className="space-y-5">
                                <div className="flex items-start gap-3 p-4 bg-success/10 border border-success/20 rounded-xl">
                                    <CheckCircle size={20} className="text-success shrink-0 mt-0.5" />
                                    <div>
                                        <p className="font-bold text-foreground text-sm">Documento gerado com sucesso</p>
                                        <p className="text-xs text-muted-foreground mt-0.5">
                                            Adicione os signatários e envie.
                                            {providerSelecionado === 'docusign' && (
                                                <> Se o modelo tiver os marcadores {`{{ASSINATURA_N}}`}/{`{{RUBRICA_N}}`} (N = ordem do signatário), o DocuSign posiciona os campos automaticamente nesses pontos do texto.</>
                                            )}
                                        </p>
                                    </div>
                                </div>

                                {providersConfigurados.length > 1 && (
                                    <div className="space-y-2">
                                        <Label>Integração de assinatura</Label>
                                        <div className="flex gap-2 flex-wrap">
                                            {providersConfigurados.map(p => (
                                                <button
                                                    key={p}
                                                    type="button"
                                                    onClick={() => setProviderSelecionado(p)}
                                                    className={cn(
                                                        'px-4 py-2 rounded-xl border-2 text-sm font-bold transition-all',
                                                        providerSelecionado === p
                                                            ? 'border-primary bg-primary/10 text-primary'
                                                            : 'border-border text-muted-foreground hover:border-primary/40'
                                                    )}
                                                >
                                                    {NOME_PROVIDER[p]}
                                                </button>
                                            ))}
                                        </div>
                                    </div>
                                )}

                                <div className="space-y-3">
                                    <Label>Signatários</Label>
                                    {signatariosAssinatura.map((sig, idx) => (
                                        <div key={sig.id} className="p-3 border border-border rounded-xl space-y-2">
                                            <div className="flex items-center justify-between">
                                                <span className="text-[10px] font-bold text-primary uppercase">{sig.label || `Signatário ${idx + 1}`}</span>
                                                {signatariosAssinatura.length > 1 && (
                                                    <Button variant="ghost" size="icon" onClick={() => removerSignatarioAssinatura(sig.id)} className="text-destructive h-6 w-6">
                                                        <Trash2 size={14} />
                                                    </Button>
                                                )}
                                            </div>
                                            <div className="grid grid-cols-1 md:grid-cols-3 gap-2">
                                                <Input placeholder="Nome completo" value={sig.nome}
                                                    onChange={e => atualizarSignatarioAssinatura(sig.id, 'nome', e.target.value)} />
                                                <Input type="email" placeholder="E-mail" value={sig.email}
                                                    onChange={e => atualizarSignatarioAssinatura(sig.id, 'email', e.target.value)} />
                                                <Input placeholder="Telefone (opcional)" value={sig.telefone}
                                                    onChange={e => atualizarSignatarioAssinatura(sig.id, 'telefone', e.target.value)} />
                                            </div>
                                        </div>
                                    ))}
                                    {partes.length > 0 && (
                                        <Select
                                            placeholder="Adicionar de uma parte cadastrada..."
                                            noOptionsMessage={() => 'Nenhuma parte encontrada'}
                                            options={opcoesSignatariosDeTodasPartes()}
                                            filterOption={(option, raw) => filtrarOpcaoSignatarioGerar(option as { data: OpcaoSignatarioGerar }, raw)}
                                            value={null}
                                            formatOptionLabel={(opt: any) => (
                                                <span className="flex min-w-0 items-baseline justify-between gap-3">
                                                    <span className="truncate">{opt.label}</span>
                                                    {opt.email
                                                        ? <span className="shrink-0 text-xs text-muted-foreground">{opt.email}</span>
                                                        : <span className="shrink-0 text-xs text-warning">sem e-mail</span>}
                                                </span>
                                            )}
                                            onChange={(opt: any) => {
                                                if (opt?.parte) adicionarSignatarioDeParte(opt.parte, opt.origem);
                                            }}
                                            styles={{
                                                control: (base) => ({ ...base, borderRadius: 12, fontSize: 13, minHeight: 38 }),
                                                menu: (base) => ({ ...base, zIndex: 70 }),
                                            }}
                                        />
                                    )}
                                    <Button variant="outline" onClick={adicionarSignatarioAssinatura} className="font-bold">
                                        <Plus size={16} /> Adicionar signatário manual
                                    </Button>
                                </div>
                            </div>
                        )}

                        {activeTab === 'revisao' && modeloSelecionado && (
                            <div className="space-y-5">
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                                    <div className="p-3 bg-muted rounded-xl">
                                        <p className="text-xs font-bold text-muted-foreground uppercase mb-1">Modelo</p>
                                        <p className="text-foreground font-medium">{modeloSelecionado.nome}</p>
                                    </div>
                                    <div className="p-3 bg-muted rounded-xl">
                                        <p className="text-xs font-bold text-muted-foreground uppercase mb-1">Nome</p>
                                        <p className="text-foreground font-medium">{nome || '-'}</p>
                                    </div>
                                    <div className="md:col-span-2 rounded-xl border border-border p-3">
                                        <label htmlFor="pasta-destino" className="mb-1 block text-xs font-bold uppercase text-muted-foreground">Salvar na pasta</label>
                                        <select
                                            id="pasta-destino"
                                            value={pastaDestino ?? ''}
                                            onChange={e => setPastaDestino(e.target.value ? Number(e.target.value) : null)}
                                            className="w-full rounded-lg border border-border bg-background px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-ring"
                                        >
                                            <option value="">Sem pasta (visível para toda a equipe)</option>
                                            {pastasDestino.map(p => (
                                                <option key={p.id} value={p.id}>{p.sigilosa ? '🔒 ' : ''}{p.caminho}</option>
                                            ))}
                                        </select>
                                        <p className={`mt-1.5 flex items-center gap-1.5 text-xs ${pastaDestinoInfo?.sigilosa ? 'text-primary' : pastaDestino ? 'text-muted-foreground' : 'text-warning'}`}>
                                            {pastaDestinoInfo?.sigilosa
                                                ? <><Lock size={12} /> Pasta sigilosa: só quem tem acesso a ela verá o documento.</>
                                                : pastaDestino
                                                    ? 'O documento será criado nesta pasta.'
                                                    : 'Sem pasta, o documento fica visível para toda a equipe. Documentos sigilosos devem ir para uma pasta sigilosa.'}
                                        </p>
                                    </div>
                                    {partesSelecionadas.map((ps, index) => {
                                        const parte = partes.find(p => p.id === ps.parte_id);
                                        return parte ? (
                                            <div key={index} className="p-3 bg-primary/5 rounded-xl">
                                                <p className="text-xs font-bold text-primary uppercase mb-1">
                                                    {resolverNomeParte(ps.papel, index + 1)}
                                                </p>
                                                <p className="text-foreground font-medium">{parte.razao_social || parte.nome_fantasia || '-'}</p>
                                            </div>
                                        ) : null;
                                    })}
                                </div>

                                {Object.keys(dadosPreenchidos).length > 0 && (
                                    <div className="p-4 bg-warning/10 rounded-xl border border-warning/20">
                                        <p className="text-xs font-bold text-warning uppercase mb-3 flex items-center gap-2"><Settings size={14} /> Dados Preenchidos</p>
                                        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-2">
                                            {Object.entries(dadosPreenchidos).map(([key, value]) => (
                                                <div key={key} className="bg-card p-2 rounded-lg border border-warning/20">
                                                    <p className="text-xs text-warning font-medium mb-0.5 truncate" title={key}>{key}</p>
                                                    <p className="text-sm font-semibold text-foreground break-words">{value || '-'}</p>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}

                                <div className="p-4 bg-info/10 rounded-xl border border-info/20">
                                    <div className="flex items-center justify-between mb-3">
                                        <div className="flex items-center gap-2">
                                            <Calendar size={16} className="text-info" />
                                            <p className="text-sm font-bold text-info">Obrigações e Alertas</p>
                                        </div>
                                        <span className="text-xs text-info">(Opcional)</span>
                                    </div>
                                    {obrigacoes.length > 0 && (
                                        <div className="space-y-2 mb-3">
                                            {obrigacoes.map((obg, idx) => (
                                                <div key={idx} className={`flex items-center justify-between bg-card p-3 rounded-lg border transition-colors ${editandoObrigacaoIdx === idx ? 'border-info ring-2 ring-info/20' : 'border-info/20'}`}>
                                                    <div className="flex-1 min-w-0">
                                                        <p className="text-sm font-medium text-foreground truncate">{obg.descricao}</p>
                                                        <div className="flex items-center gap-2 text-xs text-muted-foreground mt-1">
                                                            <span className="flex items-center gap-1"><Calendar size={10} />{obg.data_validade ? new Date(obg.data_validade + 'T00:00:00').toLocaleDateString('pt-BR') : 'Sem prazo'}</span>
                                                            <span className="flex items-center gap-1"><Bell size={10} />{obg.alerta_dias.join(', ')}d antes</span>
                                                        </div>
                                                    </div>
                                                    <div className="flex items-center gap-1">
                                                        <button type="button" onClick={() => editarObrigacao(idx)}
                                                            className="p-1.5 text-info hover:text-info/80 hover:bg-info/10 rounded transition-colors"
                                                            title="Editar obrigação">
                                                            <Pencil size={14} />
                                                        </button>
                                                        <button type="button" onClick={() => removerObrigacao(idx)}
                                                            className="p-1.5 text-destructive/80 hover:text-destructive hover:bg-destructive/10 rounded transition-colors"
                                                            title="Excluir obrigação">
                                                            <Trash2 size={14} />
                                                        </button>
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                    <div className="space-y-3 p-3 bg-card rounded-lg border border-info/20">
                                        <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                                            <div>
                                                <label className="block text-xs font-medium text-muted-foreground mb-1">Descrição</label>
                                                <input type="text" value={novaObrigacao.descricao} onChange={e => setNovaObrigacao({ ...novaObrigacao, descricao: e.target.value })}
                                                    placeholder="Ex: Renovação anual" className="w-full px-3 py-2 text-sm border border-border rounded-lg focus:ring-2 focus:ring-info/20 focus:border-info outline-none" />
                                            </div>
                                            <div>
                                                <label className="block text-xs font-medium text-muted-foreground mb-1">Data de Vencimento</label>
                                                <input type="date" value={novaObrigacao.data_validade} onChange={e => setNovaObrigacao({ ...novaObrigacao, data_validade: e.target.value })}
                                                    className="w-full px-3 py-2 text-sm border border-border rounded-lg focus:ring-2 focus:ring-info/20 focus:border-info outline-none" />
                                            </div>
                                        </div>
                                        <div>
                                            <label className="block text-xs font-medium text-muted-foreground mb-1.5">Alertar antes de</label>
                                            <div className="flex flex-wrap gap-1.5 items-center">
                                                {[1, 2, 3, 4, 5, 10, 15, 30, 60, 90].map(dias => (
                                                    <button key={dias} type="button"
                                                        onClick={() => setNovaObrigacao({
                                                            ...novaObrigacao,
                                                            alerta_dias: novaObrigacao.alerta_dias.includes(dias) ? novaObrigacao.alerta_dias.filter(d => d !== dias) : [...novaObrigacao.alerta_dias, dias].sort((a, b) => a - b),
                                                        })}
                                                        className={`px-2.5 py-1 text-xs rounded-full transition-colors ${novaObrigacao.alerta_dias.includes(dias) ? 'bg-info text-white' : 'bg-muted text-muted-foreground hover:bg-muted'}`}>
                                                        {dias}d
                                                    </button>
                                                ))}
                                                {novaObrigacao.alerta_dias.filter(d => ![1, 2, 3, 4, 5, 10, 15, 30, 60, 90].includes(d)).map(d => (
                                                    <button key={`custom-${d}`} type="button"
                                                        onClick={() => setNovaObrigacao({ ...novaObrigacao, alerta_dias: novaObrigacao.alerta_dias.filter(x => x !== d) })}
                                                        className="px-2.5 py-1 text-xs rounded-full bg-info text-white flex items-center gap-1"
                                                        title="Remover">
                                                        {d}d <Trash2 size={10} />
                                                    </button>
                                                ))}
                                                <div className="flex items-center gap-1 px-2 py-0.5 bg-card border border-border rounded-full">
                                                    <input type="number" min={1} max={3650} value={customDiasObg}
                                                        onChange={e => setCustomDiasObg(e.target.value)}
                                                        onKeyDown={e => {
                                                            if (e.key === 'Enter') {
                                                                e.preventDefault();
                                                                const n = parseInt(customDiasObg, 10);
                                                                if (Number.isFinite(n) && n > 0 && n <= 3650 && !novaObrigacao.alerta_dias.includes(n)) {
                                                                    setNovaObrigacao({ ...novaObrigacao, alerta_dias: [...novaObrigacao.alerta_dias, n].sort((a, b) => a - b) });
                                                                }
                                                                setCustomDiasObg('');
                                                            }
                                                        }}
                                                        placeholder="Outro"
                                                        className="w-12 text-xs outline-none bg-transparent" />
                                                    <button type="button" disabled={!customDiasObg}
                                                        onClick={() => {
                                                            const n = parseInt(customDiasObg, 10);
                                                            if (Number.isFinite(n) && n > 0 && n <= 3650 && !novaObrigacao.alerta_dias.includes(n)) {
                                                                setNovaObrigacao({ ...novaObrigacao, alerta_dias: [...novaObrigacao.alerta_dias, n].sort((a, b) => a - b) });
                                                            }
                                                            setCustomDiasObg('');
                                                        }}
                                                        className="text-info disabled:opacity-30 hover:bg-muted rounded p-0.5">
                                                        <Plus size={12} />
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                        <Button type="button" variant="outline" disabled={!novaObrigacao.descricao}
                                            onClick={salvarObrigacao}
                                            className="w-full text-info hover:text-info border-dashed border-info/40 hover:bg-info/10">
                                            {editandoObrigacaoIdx !== null ? (
                                                <><Check size={16} /> Salvar alteração</>
                                            ) : (
                                                <><Plus size={16} /> Adicionar Obrigação</>
                                            )}
                                        </Button>
                                        {editandoObrigacaoIdx !== null && (
                                            <Button type="button" variant="ghost" onClick={limparFormularioObrigacao}
                                                className="w-full text-muted-foreground">
                                                <X size={16} /> Cancelar edição
                                            </Button>
                                        )}
                                    </div>
                                </div>
                            </div>
                        )}
                    </div>

                    {/* Banner IA preenchido */}
                    {iaPreenchido && activeTab === 'revisao' && (
                        <div className="mx-6 mb-2 mt-2 flex items-center gap-2 text-sm text-primary bg-primary/5 border border-primary/20 rounded-xl px-3 py-2">
                            <Sparkles size={16} />
                            <span>Sugestões da IA aplicadas. Revise as obrigações antes de gerar.</span>
                        </div>
                    )}

                    {/* Footer */}
                    <div className="flex items-center justify-between p-4 border-t bg-muted rounded-b-2xl">
                        {activeTab === 'assinatura' ? (
                            <Button variant="ghost" onClick={handlePularAssinatura}>
                                Pular, enviar depois
                            </Button>
                        ) : activeTab === 'editor' ? (
                            <Button variant="ghost" onClick={() => navigate('/arquivos')}>
                                Sair pra Arquivos
                            </Button>
                        ) : (
                            <Button variant="ghost" onClick={activeTab === 'modelo' ? () => navigate('/arquivos') : tabAnterior}>
                                {activeTab === 'modelo' ? 'Cancelar' : '← Voltar'}
                            </Button>
                        )}
                        {activeTab === 'assinatura' ? (
                            <Button onClick={handleEnviarParaAssinatura} disabled={enviandoAssinatura || !providerSelecionado} size="lg" className="font-bold shadow-lg">
                                {enviandoAssinatura ? <Loader2 size={18} className="animate-spin" /> : <Send size={18} />}
                                {enviandoAssinatura ? 'Enviando...' : 'Enviar para assinatura'}
                            </Button>
                        ) : activeTab === 'editor' ? (
                            <Button onClick={irParaProximaAposEditor} size="lg" className="font-bold shadow-lg">
                                Continuar <ChevronRight size={18} />
                            </Button>
                        ) : activeTab === 'revisao' ? (
                            <div className="flex items-center gap-3 flex-wrap justify-end">
                                {temIa && (
                                    <Button variant="outline" onClick={analisarComIa} disabled={iaAnalisando || !modeloSelecionado} size="lg" className="font-bold">
                                        {iaAnalisando ? <Loader2 size={18} className="animate-spin" /> : <Sparkles size={18} />}
                                        {iaAnalisando ? 'Analisando...' : 'Analisar com IA'}
                                    </Button>
                                )}
                                <Button variant="outline" onClick={handlePreview} disabled={previewLoading || !modeloSelecionado} size="lg" className="font-bold">
                                    {previewLoading ? <Loader2 size={18} className="animate-spin" /> : <Eye size={18} />}
                                    Pré-visualizar
                                </Button>
                                <Button onClick={handleSave} disabled={salvando || !modeloSelecionado} size="lg" className="font-bold shadow-lg">
                                    {salvando ? <Loader2 size={18} className="animate-spin" /> : <FileSignature size={18} />}
                                    Gerar Documento
                                </Button>
                            </div>
                        ) : (
                            <Button onClick={proximaTab} disabled={!modeloSelecionado} size="lg" className="font-bold">
                                Continuar <ChevronRight size={18} />
                            </Button>
                        )}
                    </div>
                </div>
            </div>

            {/* Quick-create Parte modal */}
            {showNovaParte && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" onClick={() => !novaParteSaving && setShowNovaParte(false)}>
                    <div className="bg-card rounded-2xl shadow-2xl w-full max-w-4xl max-h-[92vh] flex flex-col" onClick={e => e.stopPropagation()}>
                        <div className="flex items-center justify-between p-5 border-b shrink-0">
                            <h3 className="text-lg font-black text-foreground flex items-center gap-2">
                                <Plus className="text-primary" size={20} /> Nova Parte
                            </h3>
                            <Button variant="ghost" size="icon" onClick={() => setShowNovaParte(false)} disabled={novaParteSaving}>
                                <X size={18} className="text-muted-foreground" />
                            </Button>
                        </div>

                        <div className="p-6 space-y-6 overflow-y-auto">
                            {/* Tipo */}
                            <div className="grid grid-cols-2 gap-2 bg-muted p-1 rounded-xl">
                                <Button type="button" variant={novaParteForm.tipo === 'pf' ? 'default' : 'ghost'}
                                    onClick={() => setNovaParteForm({ ...novaParteForm, tipo: 'pf', documento: '' })}
                                    className="font-bold">
                                    Pessoa Física
                                </Button>
                                <Button type="button" variant={novaParteForm.tipo === 'pj' ? 'default' : 'ghost'}
                                    onClick={() => setNovaParteForm({ ...novaParteForm, tipo: 'pj', documento: '' })}
                                    className="font-bold">
                                    Pessoa Jurídica
                                </Button>
                            </div>

                            {/* Dados */}
                            <section className="space-y-4">
                                <h4 className="text-[10px] font-black text-muted-foreground uppercase tracking-[0.2em] flex items-center gap-2">
                                    <div className="w-1 h-3 bg-primary/50 rounded-full"></div>
                                    Dados Cadastrais
                                </h4>

                                {novaParteForm.tipo === 'pf' ? (
                                    <div>
                                        <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Nome Completo *</label>
                                        <input type="text" value={novaParteForm.nome_fantasia}
                                            onChange={e => setNovaParteForm({ ...novaParteForm, nome_fantasia: e.target.value })}
                                            placeholder="Nome da pessoa"
                                            className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" />
                                    </div>
                                ) : (
                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                                        <div>
                                            <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Razão Social *</label>
                                            <input type="text" value={novaParteForm.razao_social}
                                                onChange={e => setNovaParteForm({ ...novaParteForm, razao_social: e.target.value })}
                                                placeholder="Razão social da empresa"
                                                className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" />
                                        </div>
                                        <div>
                                            <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Nome Fantasia</label>
                                            <input type="text" value={novaParteForm.nome_fantasia}
                                                onChange={e => setNovaParteForm({ ...novaParteForm, nome_fantasia: e.target.value })}
                                                placeholder="Nome fantasia"
                                                className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" />
                                        </div>
                                    </div>
                                )}

                                <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                                    <div>
                                        <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">{novaParteForm.tipo === 'pf' ? 'CPF' : 'CNPJ'}</label>
                                        <div className="relative">
                                            <input type="text" value={novaParteForm.documento}
                                                onChange={e => {
                                                    const formatted = formatCpfCnpj(e.target.value, novaParteForm.tipo);
                                                    setNovaParteForm({ ...novaParteForm, documento: formatted });
                                                    if (novaParteForm.tipo === 'pj' && formatted.replace(/\D/g, '').length === 14) {
                                                        buscarCnpjNovaParte(formatted);
                                                    }
                                                }}
                                                placeholder={novaParteForm.tipo === 'pf' ? '000.000.000-00' : '00.000.000/0000-00'}
                                                className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none pr-10" />
                                            {buscandoCnpjNova && <Loader2 size={16} className="absolute right-3 top-1/2 -translate-y-1/2 animate-spin text-primary" />}
                                        </div>
                                        {novaParteForm.tipo === 'pj' && <p className="text-[10px] text-muted-foreground mt-1">Digite o CNPJ completo para buscar automaticamente</p>}
                                    </div>
                                    <div>
                                        <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Telefone</label>
                                        <input type="text" value={novaParteForm.telefone}
                                            onChange={e => setNovaParteForm({ ...novaParteForm, telefone: formatTelefone(e.target.value) })}
                                            placeholder="(00) 00000-0000"
                                            className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" />
                                    </div>
                                </div>

                                <div>
                                    <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">E-mail</label>
                                    <input type="email" value={novaParteForm.email}
                                        onChange={e => setNovaParteForm({ ...novaParteForm, email: e.target.value })}
                                        placeholder="email@exemplo.com"
                                        className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" />
                                </div>
                            </section>

                            {/* Endereço */}
                            <section className="space-y-4">
                                <h4 className="text-[10px] font-black text-muted-foreground uppercase tracking-[0.2em] flex items-center gap-2">
                                    <div className="w-1 h-3 bg-primary/50 rounded-full"></div>
                                    Endereço
                                </h4>

                                <div className="grid grid-cols-1 md:grid-cols-12 gap-3">
                                    <div className="md:col-span-3">
                                        <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">CEP</label>
                                        <div className="relative">
                                            <input type="text" value={novaParteForm.cep}
                                                onChange={e => {
                                                    const cepFmt = e.target.value.replace(/\D/g, '').slice(0, 8).replace(/(\d{5})(\d)/, '$1-$2');
                                                    setNovaParteForm({ ...novaParteForm, cep: cepFmt });
                                                    if (cepFmt.replace(/\D/g, '').length === 8) buscarCepNovaParte(cepFmt);
                                                }}
                                                placeholder="00000-000"
                                                className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none pr-10" />
                                            {buscandoCepNova && <Loader2 size={16} className="absolute right-3 top-1/2 -translate-y-1/2 animate-spin text-primary" />}
                                        </div>
                                    </div>
                                    <div className="md:col-span-7">
                                        <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Logradouro</label>
                                        <input type="text" value={novaParteForm.logradouro}
                                            onChange={e => setNovaParteForm({ ...novaParteForm, logradouro: e.target.value })}
                                            placeholder="Rua, avenida..."
                                            className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" />
                                    </div>
                                    <div className="md:col-span-2">
                                        <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Número</label>
                                        <input type="text" value={novaParteForm.numero}
                                            onChange={e => setNovaParteForm({ ...novaParteForm, numero: e.target.value })}
                                            placeholder="123"
                                            className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" />
                                    </div>
                                </div>

                                <div className="grid grid-cols-1 md:grid-cols-12 gap-3">
                                    <div className="md:col-span-4">
                                        <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Bairro</label>
                                        <input type="text" value={novaParteForm.bairro}
                                            onChange={e => setNovaParteForm({ ...novaParteForm, bairro: e.target.value })}
                                            className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" />
                                    </div>
                                    <div className="md:col-span-4">
                                        <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Cidade</label>
                                        <input type="text" value={novaParteForm.cidade}
                                            onChange={e => setNovaParteForm({ ...novaParteForm, cidade: e.target.value })}
                                            className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" />
                                    </div>
                                    <div className="md:col-span-1">
                                        <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">UF</label>
                                        <input type="text" value={novaParteForm.uf} maxLength={2}
                                            onChange={e => setNovaParteForm({ ...novaParteForm, uf: e.target.value.toUpperCase() })}
                                            className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none uppercase" />
                                    </div>
                                    <div className="md:col-span-3">
                                        <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Complemento</label>
                                        <input type="text" value={novaParteForm.complemento}
                                            onChange={e => setNovaParteForm({ ...novaParteForm, complemento: e.target.value })}
                                            placeholder="Sala, andar..."
                                            className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" />
                                    </div>
                                </div>
                            </section>

                            {/* Representante Legal (apenas PJ) */}
                            {novaParteForm.tipo === 'pj' && (
                                <section className="space-y-4">
                                    <h4 className="text-[10px] font-black text-muted-foreground uppercase tracking-[0.2em] flex items-center gap-2">
                                        <div className="w-1 h-3 bg-primary/50 rounded-full"></div>
                                        Representante Legal
                                    </h4>

                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                                        <div>
                                            <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Nome do Representante</label>
                                            <input type="text" value={novaParteForm.representante_legal_nome}
                                                onChange={e => setNovaParteForm({ ...novaParteForm, representante_legal_nome: e.target.value })}
                                                className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" />
                                        </div>
                                        <div>
                                            <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">CPF do Representante</label>
                                            <input type="text" value={novaParteForm.documento_representante_legal}
                                                onChange={e => setNovaParteForm({ ...novaParteForm, documento_representante_legal: formatCpfCnpj(e.target.value, 'pf') })}
                                                placeholder="000.000.000-00"
                                                className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" />
                                        </div>
                                    </div>

                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                                        <div>
                                            <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">E-mail do Representante</label>
                                            <input type="email" value={novaParteForm.email_representante}
                                                onChange={e => setNovaParteForm({ ...novaParteForm, email_representante: e.target.value })}
                                                className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" />
                                        </div>
                                        <div>
                                            <label className="block text-xs font-bold text-muted-foreground uppercase mb-1">Telefone do Representante</label>
                                            <input type="text" value={novaParteForm.telefone_representante}
                                                onChange={e => setNovaParteForm({ ...novaParteForm, telefone_representante: formatTelefone(e.target.value) })}
                                                placeholder="(00) 00000-0000"
                                                className="w-full px-4 py-3 border border-border rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary/50 outline-none" />
                                        </div>
                                    </div>
                                </section>
                            )}

                            <p className="text-xs text-muted-foreground">
                                Para anexar documentos (RG/CNH, contrato social, etc.) edite a parte na tela de Partes após criar.
                            </p>
                        </div>

                        <div className="flex justify-end gap-2 p-5 border-t bg-muted rounded-b-2xl shrink-0">
                            <Button variant="ghost" onClick={() => setShowNovaParte(false)} disabled={novaParteSaving}>Cancelar</Button>
                            <Button onClick={salvarNovaParte} disabled={novaParteSaving} className="font-bold">
                                {novaParteSaving ? <Loader2 size={16} className="animate-spin" /> : <Plus size={16} />}
                                {novaParteSaving ? 'Salvando...' : 'Criar Parte'}
                            </Button>
                        </div>
                    </div>
                </div>
            )}

            {/* Preview Modal */}
            {showPreview && (
                <DocumentViewer
                    htmlContent={previewType === 'html' ? previewHtml : undefined}
                    buffer={previewType === 'docx' ? (previewBuffer || undefined) : undefined}
                    fileType={previewType}
                    title={`Pré-visualização: ${nome || modeloSelecionado?.nome || 'Documento'}`}
                    onClose={() => { setShowPreview(false); setPreviewBuffer(null); }}
                />
            )}
        </div>
    );
}
