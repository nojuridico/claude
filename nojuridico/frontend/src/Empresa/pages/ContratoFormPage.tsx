import React, { useState, useEffect } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { FileSignature, ArrowLeft, Loader2, CheckCircle, X, Users, FileText, Download, Settings, Eye, ChevronRight, Calendar, Bell, Plus, Trash2, Pencil, Check } from 'lucide-react';
import { useHabilidade } from '../hooks/useHabilidade';
import Select from 'react-select';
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
    tipo: 'texto' | 'numero' | 'moeda' | 'data' | 'textarea' | 'select' | 'assinatura';
    mascara: 'nenhuma' | 'cpf' | 'cnpj' | 'cep' | 'telefone' | 'celular' | 'moeda';
    tamanho: number;
    obrigatorio: boolean;
    origem: 'avulsa' | 'sistema';
    papel_parte: string | null;
}

interface Parte {
    id: number;
    tipo: string;
    nome_fantasia: string | null;
    razao_social: string | null;
    documento: string | null;
}

interface Contrato {
    id: number;
    nome: string;
    modelo: Modelo | null;
    partes: (Parte & { pivot?: { papel: string } })[];
    dados_preenchidos: Record<string, string>;
    arquivo_gerado: string | null;
    status: string;
    observacoes: string | null;
    created_at: string;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

// Assinatura/rúbrica sao ancoras de posicionamento, nao dado pra preencher.
// Checa pelo NOME da variavel (nao so pelo campo.tipo salvo) pra funcionar
// tambem em modelos antigos, cujos campos foram salvos antes desse tipo
// existir e continuam com tipo 'texto'.
const ehCampoAssinatura = (campo: Campo): boolean =>
    campo.tipo === 'assinatura' || /^(ASSINATURA|RUBRICA)_[A-Za-z0-9_]+$/i.test(campo.variavel);

const ContratoFormPage: React.FC = () => {
    const { id } = useParams();
    const navigate = useNavigate();
    const contratoId = id ? parseInt(id) : null;

    const [loading, setLoading] = useState(false);
    const [salvando, setSalvando] = useState(false);
    const [modelos, setModelos] = useState<Modelo[]>([]);
    const [partes, setPartes] = useState<Parte[]>([]);
    const [activeTab, setActiveTab] = useState<'modelo' | 'partes' | 'campos' | 'revisao'>('modelo');

    // Form state
    const [modeloSelecionado, setModeloSelecionado] = useState<Modelo | null>(null);
    const [nome, setNome] = useState('');
    const [partesSelecionadas, setPartesSelecionadas] = useState<{ parte_id: number; papel: string }[]>([]);
    const [dadosPreenchidos, setDadosPreenchidos] = useState<Record<string, string>>({});
    const [observacoes, setObservacoes] = useState('');

    // Campos de metadados do contrato
    const [valorContrato, setValorContrato] = useState('');
    const [prazoMeses, setPrazoMeses] = useState('');
    const [indiceReajuste, setIndiceReajuste] = useState('');
    const [tipoOperacao, setTipoOperacao] = useState('');

    // Contrato carregado (para visualização)
    const [contrato, setContrato] = useState<Contrato | null>(null);

    // Obrigações a serem criadas/editadas junto com o contrato
    const [obrigacoes, setObrigacoes] = useState<{ id?: number; descricao: string; data_validade: string; alerta_dias: number[] }[]>([]);
    const [novaObrigacao, setNovaObrigacao] = useState({ descricao: '', data_validade: '', alerta_dias: [30] as number[] });
    const [editandoObrigacaoIdx, setEditandoObrigacaoIdx] = useState<number | null>(null);
    const [customDiasObg, setCustomDiasObg] = useState('');

    const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
    const { podeAcessar } = useHabilidade(empresaAtiva?.id || null);

    const isEditing = !!contratoId;
    const podeCriar = podeAcessar('contratos', 'cadastrar');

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
                idx === editandoObrigacaoIdx
                    ? { ...obrigacao, ...novaObrigacao }
                    : obrigacao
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

    // Funções de formatação de máscaras
    const formatarMascara = (valor: string, mascara: string): string => {
        const numeros = valor.replace(/\D/g, '');

        switch (mascara) {
            case 'cpf':
                return numeros
                    .replace(/(\d{3})(\d)/, '$1.$2')
                    .replace(/(\d{3})(\d)/, '$1.$2')
                    .replace(/(\d{3})(\d{1,2})/, '$1-$2')
                    .replace(/(-\d{2})\d+?$/, '$1');

            case 'cnpj':
                return numeros
                    .replace(/(\d{2})(\d)/, '$1.$2')
                    .replace(/(\d{3})(\d)/, '$1.$2')
                    .replace(/(\d{3})(\d)/, '$1/$2')
                    .replace(/(\d{4})(\d)/, '$1-$2')
                    .replace(/(-\d{2})\d+?$/, '$1');

            case 'cep':
                return numeros
                    .replace(/(\d{5})(\d)/, '$1-$2')
                    .replace(/(-\d{3})\d+?$/, '$1');

            case 'telefone':
                return numeros
                    .replace(/(\d{2})(\d)/, '($1) $2')
                    .replace(/(\d{4})(\d)/, '$1-$2')
                    .replace(/(-\d{4})\d+?$/, '$1');

            case 'celular':
                return numeros
                    .replace(/(\d{2})(\d)/, '($1) $2')
                    .replace(/(\d{5})(\d)/, '$1-$2')
                    .replace(/(-\d{4})\d+?$/, '$1');

            case 'moeda':
                if (!numeros) return '';
                // Converter para centavos e formatar
                const centavos = parseInt(numeros, 10);
                const reais = (centavos / 100).toFixed(2);
                return reais.replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.');

            default:
                return valor;
        }
    };

    useEffect(() => {
        carregarModelos();
        carregarPartes();
        if (contratoId) {
            carregarContrato();
        }
    }, [contratoId]);

    const carregarModelos = async () => {
        try {
            const response = await fetch(`${API_URL}/empresa/modelos?empresa_id=${empresaAtiva.id}&ativo=true`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setModelos(data);
            }
        } catch (error) {
            console.error('Erro ao carregar modelos:', error);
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

    const carregarContrato = async () => {
        try {
            setLoading(true);
            const response = await fetch(`${API_URL}/empresa/contratos/${contratoId}?empresa_id=${empresaAtiva.id}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();

                // Bloquear edição se não for rascunho
                const isEditing = window.location.pathname.includes('/editar');
                if (isEditing && data.status !== 'rascunho') {
                    toast.error('Apenas contratos em rascunho podem ser editados');
                    navigate(`/contratos/${contratoId}`);
                    return;
                }

                setContrato(data);
                setNome(data.nome);

                // Carregar partes do contrato
                if (data.partes && Array.isArray(data.partes)) {
                    const partesFormatadas = data.partes.map((p: any, idx: number) => ({
                        parte_id: p.id,
                        papel: p.pivot?.papel || `PARTE_${idx + 1}`
                    }));
                    setPartesSelecionadas(partesFormatadas);
                }
                setDadosPreenchidos(data.dados_preenchidos || {});
                setObservacoes(data.observacoes || '');

                // Carregar modelo se estiver em modo de edição
                if (isEditing && data.modelo?.id) {
                    await selecionarModeloParaEdicao(data.modelo.id, data.partes || []);
                } else if (data.modelo) {
                    setModeloSelecionado(data.modelo);
                }

                // Carregar obrigações existentes
                if (contratoId) {
                    await carregarObrigacoes();
                }
            }
        } catch (error) {
            console.error('Erro ao carregar contrato:', error);
        } finally {
            setLoading(false);
        }
    };

    const carregarObrigacoes = async () => {
        try {
            const response = await fetch(`${API_URL}/empresa/contratos/${contratoId}/obrigacoes?empresa_id=${empresaAtiva.id}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                if (Array.isArray(data) && data.length > 0) {
                    const obrigacoesFormatadas = data.map((obg: any) => ({
                        id: obg.id,
                        descricao: obg.descricao,
                        data_validade: obg.data_validade?.split('T')[0] || obg.data_validade,
                        alerta_dias: obg.alerta_dias || [30]
                    }));
                    setObrigacoes(obrigacoesFormatadas);
                }
            }
        } catch (error) {
            console.error('Erro ao carregar obrigações:', error);
        }
    };

    // Versão especial de selecionarModelo para edição - não sobrescreve partes
    const selecionarModeloParaEdicao = async (modeloId: number, partesExistentes: any[]) => {
        try {
            const response = await fetch(`${API_URL}/empresa/modelos/${modeloId}?empresa_id=${empresaAtiva.id}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setModeloSelecionado(data);

                // Manter partes já carregadas, apenas ajustar slots faltantes
                if (data.campos && Array.isArray(data.campos)) {
                    const papeisNoModelo = new Set<string>();
                    data.campos.forEach((campo: Campo) => {
                        if (campo.papel_parte && campo.papel_parte.match(/^PARTE_\d+$/)) {
                            papeisNoModelo.add(campo.papel_parte);
                        }
                    });

                    // Mapear partes existentes por papel
                    const partesExistentesMap = new Map<string, number>();
                    partesExistentes.forEach((p: any) => {
                        const papel = p.pivot?.papel || '';
                        if (papel) {
                            partesExistentesMap.set(papel, p.id);
                        }
                    });

                    // Criar slots para todos os papéis do modelo
                    if (papeisNoModelo.size > 0) {
                        const slotsCompletos = Array.from(papeisNoModelo)
                            .sort()
                            .map(papel => ({
                                parte_id: partesExistentesMap.get(papel) || 0,
                                papel
                            }));
                        setPartesSelecionadas(slotsCompletos);
                    }
                }
            }
        } catch (error) {
            console.error('Erro ao carregar modelo para edição:', error);
        }
    };

    const selecionarModelo = async (modeloId: number) => {
        try {
            const response = await fetch(`${API_URL}/empresa/modelos/${modeloId}?empresa_id=${empresaAtiva.id}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setModeloSelecionado(data);
                if (!nome) {
                    setNome(`${data.nome} - ${new Date().toLocaleDateString('pt-BR')}`);
                }

                // Auto-popular slots de partes baseado nas variáveis PARTE_X do modelo
                if (data.campos && Array.isArray(data.campos)) {
                    const papeisNoModelo = new Set<string>();
                    data.campos.forEach((campo: Campo) => {
                        if (campo.papel_parte && campo.papel_parte.match(/^PARTE_\d+$/)) {
                            papeisNoModelo.add(campo.papel_parte);
                        }
                    });

                    // Criar slots vazios para cada papel encontrado
                    if (papeisNoModelo.size > 0 && partesSelecionadas.length === 0) {
                        const slotsIniciais = Array.from(papeisNoModelo)
                            .sort()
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

    const handleSave = async () => {
        if (!modeloSelecionado) {
            toast.error('Selecione um modelo de contrato');
            setActiveTab('modelo');
            return;
        }

        if (!nome.trim()) {
            toast.error('O nome do contrato é obrigatório');
            setActiveTab('modelo');
            return;
        }

        const camposAvulsos = modeloSelecionado.campos?.filter(c => c.origem === 'avulsa' && !ehCampoAssinatura(c)) || [];
        for (const campo of camposAvulsos) {
            if (campo.obrigatorio && !dadosPreenchidos[campo.variavel]?.trim()) {
                toast.error(`O campo "${campo.label}" é obrigatório`);
                setActiveTab('campos');
                return;
            }
        }

        try {
            setSalvando(true);

            const payload = {
                empresa_id: empresaAtiva.id,
                modelo_id: modeloSelecionado.id,
                nome,
                partes: partesSelecionadas.filter(p => p.parte_id > 0),
                dados_preenchidos: dadosPreenchidos,
                observacoes,
                valor_contrato: valorContrato || null,
                prazo_meses: prazoMeses ? parseInt(prazoMeses) : null,
                indice_reajuste: indiceReajuste || null,
                tipo_operacao: tipoOperacao || null,
            };

            // Detectar se está editando baseado na URL
            const isEditing = contratoId && window.location.pathname.includes('/editar');
            const url = isEditing
                ? `${API_URL}/empresa/contratos/${contratoId}`
                : `${API_URL}/empresa/contratos`;
            const method = isEditing ? 'PUT' : 'POST';

            const response = await fetch(url, {
                method,
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify(payload),
            });

            const data = await response.json();

            if (!response.ok) {
                toast.error(data.message || 'Erro ao salvar contrato');
                return;
            }

            // Criar/Atualizar obrigações se houver
            const contratoIdFinal = data.contrato?.id || data.id || contratoId;
            if (obrigacoes.length > 0 && contratoIdFinal) {
                for (const obg of obrigacoes) {
                    try {
                        if (obg.id) {
                            // Atualizar obrigação existente
                            await fetch(`${API_URL}/empresa/obrigacoes/${obg.id}?empresa_id=${empresaAtiva.id}`, {
                                method: 'PUT',
                                headers: {
                                    'Authorization': `Bearer ${getToken()}`,
                                    'Content-Type': 'application/json',
                                },
                                body: JSON.stringify({
                                    descricao: obg.descricao,
                                    data_validade: obg.data_validade || null,
                                    alerta_dias: obg.alerta_dias,
                                }),
                            });
                        } else {
                            // Criar nova obrigação
                            await fetch(`${API_URL}/empresa/contratos/${contratoIdFinal}/obrigacoes?empresa_id=${empresaAtiva.id}`, {
                                method: 'POST',
                                headers: {
                                    'Authorization': `Bearer ${getToken()}`,
                                    'Content-Type': 'application/json',
                                },
                                body: JSON.stringify(obg),
                            });
                        }
                    } catch (err) {
                        console.error('Erro ao salvar obrigação:', err);
                    }
                }
            }

            toast.success(isEditing ? 'Contrato atualizado com sucesso!' : 'Contrato gerado com sucesso!');
            setTimeout(() => navigate('/contratos'), 1500);
        } catch (error) {
            console.error('Erro ao salvar:', error);
            toast.error('Erro de conexão');
        } finally {
            setSalvando(false);
        }
    };

    // Options para selects
    const modelosOptions = modelos.map(m => ({
        value: m.id,
        label: m.nome,
        categoria: m.categoria
    }));

    const partesOptions = partes
        .filter(p => p.nome_fantasia || p.razao_social || p.documento)
        .map(p => ({
            value: p.id,
            label: `${p.nome_fantasia || p.razao_social || 'Sem nome'} - ${p.documento || 'Sem documento'}`
        }));

    const selectStyles = {
        control: (base: any, state: any) => ({
            ...base,
            borderRadius: '0.75rem',
            borderColor: state.isFocused ? '#6366f1' : '#e5e7eb',
            padding: '6px',
            boxShadow: state.isFocused ? '0 0 0 3px rgba(99, 102, 241, 0.1)' : 'none',
            '&:hover': { borderColor: '#6366f1' }
        }),
        option: (base: any, state: any) => ({
            ...base,
            backgroundColor: state.isSelected ? '#6366f1' : state.isFocused ? '#e0e7ff' : 'white',
            color: state.isSelected ? 'white' : '#1f2937',
            padding: '12px 16px'
        }),
        menu: (base: any) => ({
            ...base,
            borderRadius: '0.75rem',
            boxShadow: '0 10px 40px rgba(0,0,0,0.1)',
            overflow: 'hidden'
        })
    };

    // Verificar se pode ir para próxima tab
    const temPartes = modeloSelecionado?.campos?.some(c => c.papel_parte);
    const temCamposAvulsos = modeloSelecionado?.campos?.filter(c => c.origem === 'avulsa' && !ehCampoAssinatura(c)).length > 0;

    // Tabs config
    const tabs = [
        { id: 'modelo', label: '1. Modelo', icon: FileText, enabled: true },
        { id: 'partes', label: '2. Partes', icon: Users, enabled: !!modeloSelecionado && temPartes },
        { id: 'campos', label: '3. Dados', icon: Settings, enabled: !!modeloSelecionado && temCamposAvulsos },
        { id: 'revisao', label: '4. Revisão', icon: Eye, enabled: !!modeloSelecionado },
    ];

    const proximaTab = () => {
        const enabledTabs = tabs.filter(t => t.enabled);
        const currentIndex = enabledTabs.findIndex(t => t.id === activeTab);
        if (currentIndex < enabledTabs.length - 1) {
            setActiveTab(enabledTabs[currentIndex + 1].id as any);
        }
    };

    const tabAnterior = () => {
        const enabledTabs = tabs.filter(t => t.enabled);
        const currentIndex = enabledTabs.findIndex(t => t.id === activeTab);
        if (currentIndex > 0) {
            setActiveTab(enabledTabs[currentIndex - 1].id as any);
        }
    };

    if (loading) {
        return (
            <div className="flex items-center justify-center h-64">
                <Loader2 size={32} className="animate-spin text-primary" />
            </div>
        );
    }

    // Define se é modo de edição real (URL contém /editar)
    const isEditMode = window.location.pathname.includes('/editar');

    // Se é VISUALIZAÇÃO de contrato existente (não é edição)
    if (isEditing && contrato && !isEditMode) {
        return (
            <div className="space-y-6">
                <div className="flex items-center gap-4">
                    <button onClick={() => navigate('/contratos')} className="p-2 hover:bg-gray-100 rounded-xl transition-all">
                        <ArrowLeft size={20} className="text-gray-600" />
                    </button>
                    <div className="flex-1">
                        <h1 className="text-2xl font-black text-gray-800">{contrato.nome}</h1>
                        <p className="text-gray-500 text-sm">Modelo: {contrato.modelo?.nome}</p>
                    </div>
                    {contrato.arquivo_gerado && (
                        <div className="flex items-center gap-2">
                            {/* Botão Download Word */}
                            <button
                                onClick={async () => {
                                    try {
                                        const response = await fetch(`${API_URL}/empresa/contratos/${contrato.id}/download?empresa_id=${empresaAtiva.id}`, {
                                            headers: {
                                                'Authorization': `Bearer ${getToken()}`,
                                            },
                                        });
                                        if (response.ok) {
                                            const blob = await response.blob();
                                            const url = window.URL.createObjectURL(blob);
                                            const a = document.createElement('a');
                                            a.href = url;
                                            a.download = `${contrato.nome}.docx`;
                                            document.body.appendChild(a);
                                            a.click();
                                            window.URL.revokeObjectURL(url);
                                            a.remove();
                                        } else {
                                            const data = await response.json();
                                            toast.error(data.message || 'Erro ao baixar Word');
                                        }
                                    } catch (error) {
                                        console.error('Erro:', error);
                                        toast.error('Erro ao baixar Word');
                                    }
                                }}
                                className="flex items-center gap-2 px-4 py-2.5 bg-blue-600 text-white rounded-xl font-bold text-sm hover:bg-blue-700 transition-all shadow-lg"
                                title="Baixar arquivo Word (.docx)"
                            >
                                <Download size={16} />
                                Word
                            </button>
                            {/* Botão Download PDF */}
                            <button
                                onClick={async () => {
                                    try {
                                        toast.success('Convertendo para PDF...');
                                        const response = await fetch(`${API_URL}/empresa/contratos/${contrato.id}/download-pdf?empresa_id=${empresaAtiva.id}`, {
                                            headers: {
                                                'Authorization': `Bearer ${getToken()}`,
                                            },
                                        });
                                        if (response.ok) {
                                            const blob = await response.blob();
                                            const url = window.URL.createObjectURL(blob);
                                            const a = document.createElement('a');
                                            a.href = url;
                                            a.download = `${contrato.nome}.pdf`;
                                            document.body.appendChild(a);
                                            a.click();
                                            window.URL.revokeObjectURL(url);
                                            a.remove();
                                            toast.success('PDF baixado com sucesso!');
                                        } else {
                                            const data = await response.json();
                                            toast.error(data.message || 'Erro ao baixar PDF');
                                        }
                                    } catch (error) {
                                        console.error('Erro:', error);
                                        toast.error('Erro ao baixar PDF');
                                    }
                                }}
                                className="flex items-center gap-2 px-4 py-2.5 bg-red-600 text-white rounded-xl font-bold text-sm hover:bg-red-700 transition-all shadow-lg"
                                title="Baixar arquivo PDF"
                            >
                                <Download size={16} />
                                PDF
                            </button>
                        </div>
                    )}
                </div>

                <div className="bg-white rounded-2xl p-6 shadow-sm border border-gray-100">
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <div className="space-y-2 md:col-span-2">
                            <p className="text-xs font-bold text-gray-500 uppercase">Partes do Contrato</p>
                            {contrato.partes && contrato.partes.length > 0 ? (
                                <div className="flex flex-wrap gap-2">
                                    {contrato.partes.map((p: any, idx: number) => (
                                        <span key={idx} className="inline-flex items-center gap-1.5 px-3 py-1.5 bg-primary/10 text-primary rounded-lg text-sm font-medium">
                                            <Users size={14} />
                                            {p.pivot?.papel}: {(contrato.modelo as any)?.partes_labels?.[p.pivot?.papel] ? `(${(contrato.modelo as any).partes_labels[p.pivot.papel]})` : ''} {p.nome_fantasia || p.razao_social || p.documento || 'Sem nome'}
                                        </span>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-gray-500">Nenhuma parte associada</p>
                            )}
                        </div>
                        <div className="space-y-2">
                            <p className="text-xs font-bold text-gray-500 uppercase">Status</p>
                            <p className="text-gray-800 capitalize">{contrato.status}</p>
                        </div>
                        <div className="space-y-2">
                            <p className="text-xs font-bold text-gray-500 uppercase">Gerado em</p>
                            <p className="text-gray-800">{new Date(contrato.created_at).toLocaleDateString('pt-BR')}</p>
                        </div>
                    </div>
                </div>
            </div>
        );
    }

    // Formulário de geração com tabs
    return (
        <div className="space-y-6">
            {/* Header */}
            <div className="flex items-center gap-4">
                <button onClick={() => navigate('/contratos')} className="p-2 hover:bg-gray-100 rounded-xl transition-all">
                    <ArrowLeft size={20} className="text-gray-600" />
                </button>
                <div className="p-3 bg-primary/10 rounded-2xl">
                    <FileSignature className="text-primary" size={28} />
                </div>
                <div className="flex-1">
                    <h1 className="text-2xl font-black text-gray-800">
                        {isEditMode ? `Editar Documento #${contratoId}` : 'Gerar Documento'}
                    </h1>
                    <p className="text-gray-500 text-sm mt-0.5">
                        {isEditMode ? 'Edite os dados do documento em rascunho' : 'Siga os passos para gerar um novo documento'}
                    </p>
                </div>
            </div>

            {/* Tabs Navigation */}
            <div className="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
                <div className="flex border-b">
                    {tabs.map((tab, index) => {
                        const Icon = tab.icon;
                        const isActive = activeTab === tab.id;
                        const isDisabled = !tab.enabled;

                        return (
                            <button
                                key={tab.id}
                                onClick={() => tab.enabled && setActiveTab(tab.id as any)}
                                disabled={isDisabled}
                                className={`flex-1 flex items-center justify-center gap-2 py-4 px-4 text-sm font-bold transition-all relative ${isActive
                                    ? 'text-primary bg-primary/5'
                                    : isDisabled
                                        ? 'text-gray-300 cursor-not-allowed'
                                        : 'text-gray-500 hover:text-primary hover:bg-gray-50'
                                    }`}
                            >
                                <Icon size={18} />
                                <span className="hidden md:inline">{tab.label}</span>
                                {isActive && (
                                    <div className="absolute bottom-0 left-0 right-0 h-0.5 bg-primary" />
                                )}
                            </button>
                        );
                    })}
                </div>

                {/* Tab Content */}
                <div className="p-6">
                    {/* Tab 1: Modelo */}
                    {activeTab === 'modelo' && (
                        <div className="space-y-6">
                            <div className="bg-gradient-to-r from-primary/10 to-blue-50 p-4 rounded-xl">
                                <h3 className="font-bold text-gray-800 flex items-center gap-2">
                                    <FileText size={18} className="text-primary" />
                                    Selecione o Modelo de Documento
                                </h3>
                                <p className="text-sm text-gray-600 mt-1">
                                    Escolha um modelo para gerar seu documento
                                </p>
                            </div>

                            <div className="space-y-4">
                                <div className="space-y-2">
                                    <label className="block text-sm font-bold text-gray-700">
                                        Modelo <span className="text-red-500">*</span>
                                    </label>
                                    <Select
                                        value={modelosOptions.find(m => m.value === modeloSelecionado?.id) || null}
                                        onChange={(option) => option && selecionarModelo(option.value)}
                                        options={modelosOptions}
                                        placeholder="Digite para buscar um modelo..."
                                        isClearable
                                        isSearchable
                                        noOptionsMessage={() => "Nenhum modelo encontrado"}
                                        formatOptionLabel={(option: any) => (
                                            <div className="flex items-center justify-between">
                                                <span className="font-medium">{option.label}</span>
                                                {option.categoria && (
                                                    <span className="text-xs bg-gray-100 text-gray-600 px-2 py-0.5 rounded-full">
                                                        {option.categoria}
                                                    </span>
                                                )}
                                            </div>
                                        )}
                                        styles={selectStyles}
                                    />
                                </div>

                                {modeloSelecionado && (
                                    <div className="p-4 border border-green-200 bg-green-50 rounded-xl">
                                        <div className="flex items-start gap-3">
                                            <CheckCircle className="text-green-600 mt-0.5" size={20} />
                                            <div>
                                                <p className="font-bold text-green-800">{modeloSelecionado.nome}</p>
                                                {modeloSelecionado.descricao && (
                                                    <p className="text-sm text-green-700 mt-1">{modeloSelecionado.descricao}</p>
                                                )}
                                                <p className="text-xs text-green-600 mt-2">
                                                    {modeloSelecionado.campos?.length || 0} variáveis configuradas
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                )}

                                <div className="space-y-2">
                                    <label className="block text-sm font-bold text-gray-700">
                                        Nome do Documento <span className="text-red-500">*</span>
                                    </label>
                                    <input
                                        type="text"
                                        value={nome}
                                        onChange={e => setNome(e.target.value)}
                                        placeholder="Ex: Documento de Prestação de Serviços - João Silva"
                                        className="w-full px-4 py-3 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none"
                                    />
                                </div>
                            </div>
                        </div>
                    )}

                    {/* Tab 2: Partes */}
                    {activeTab === 'partes' && modeloSelecionado && (
                        <div className="space-y-6">
                            <div className="bg-gradient-to-r from-blue-600/10 to-indigo-50 p-4 rounded-xl">
                                <h3 className="font-bold text-gray-800 flex items-center gap-2">
                                    <Users size={18} className="text-blue-600" />
                                    Selecione as Partes
                                </h3>
                                <p className="text-sm text-gray-600 mt-1">
                                    Escolha as partes que farão parte deste contrato
                                </p>
                            </div>

                            <div className="space-y-4">
                                {/* Partes já adicionadas */}
                                {partesSelecionadas.map((ps, index) => {
                                    const parte = partes.find(p => p.id === ps.parte_id);
                                    const cores = [
                                        { bg: 'bg-blue-50', border: 'border-blue-100', text: 'text-blue-700' },
                                        { bg: 'bg-indigo-50', border: 'border-indigo-100', text: 'text-indigo-700' },
                                        { bg: 'bg-purple-50', border: 'border-purple-100', text: 'text-purple-700' },
                                        { bg: 'bg-pink-50', border: 'border-pink-100', text: 'text-pink-700' },
                                        { bg: 'bg-teal-50', border: 'border-teal-100', text: 'text-teal-700' },
                                        { bg: 'bg-orange-50', border: 'border-orange-100', text: 'text-orange-700' },
                                    ];
                                    const cor = cores[index % cores.length];

                                    return (
                                        <div key={index} className={`p-4 ${cor.bg} rounded-xl border ${cor.border} space-y-3`}>
                                            <div className="flex items-center justify-between">
                                                <label className={`block text-sm font-bold ${cor.text} flex items-center gap-2`}>
                                                    <Users size={16} />
                                                    {modeloSelecionado?.partes_labels?.[ps.papel] || ps.papel.replace('_', ' ')}
                                                </label>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setPartesSelecionadas(prev => prev.filter((_, i) => i !== index));
                                                    }}
                                                    className="text-red-500 hover:text-red-700 text-xs font-bold"
                                                >
                                                    Remover
                                                </button>
                                            </div>
                                            <Select
                                                value={partesOptions.find(p => p.value === ps.parte_id) || null}
                                                onChange={(option) => {
                                                    if (option) {
                                                        setPartesSelecionadas(prev => prev.map((item, i) =>
                                                            i === index ? { ...item, parte_id: option.value } : item
                                                        ));
                                                    }
                                                }}
                                                options={partesOptions}
                                                placeholder="Selecionar parte..."
                                                isSearchable
                                                noOptionsMessage={() => "Nenhuma parte encontrada"}
                                                styles={selectStyles}
                                            />
                                            <p className="text-xs text-gray-600">
                                                {parte?.tipo === 'pf' ? 'Pessoa Física' : 'Pessoa Jurídica'} - {parte?.documento || '-'}
                                            </p>
                                        </div>
                                    );
                                })}

                                {/* Botão para adicionar nova parte */}
                                {partesSelecionadas.length < 6 && (
                                    <button
                                        type="button"
                                        onClick={() => {
                                            const proxPapel = `PARTE_${partesSelecionadas.length + 1}`;
                                            setPartesSelecionadas(prev => [...prev, { parte_id: 0, papel: proxPapel }]);
                                        }}
                                        className="w-full py-4 border-2 border-dashed border-gray-300 rounded-xl text-gray-500 hover:border-primary hover:text-primary transition-colors flex items-center justify-center gap-2"
                                    >
                                        <Users size={18} />
                                        Adicionar Parte {partesSelecionadas.length + 1}
                                    </button>
                                )}

                                {partesSelecionadas.length === 0 && (
                                    <p className="text-center text-gray-500 py-8">
                                        Clique no botão acima para adicionar partes ao contrato
                                    </p>
                                )}
                            </div>
                        </div>
                    )}

                    {/* Tab 3: Campos */}
                    {activeTab === 'campos' && modeloSelecionado && (
                        <div className="space-y-6">
                            <div className="bg-gradient-to-r from-amber-500/10 to-orange-50 p-4 rounded-xl">
                                <h3 className="font-bold text-gray-800 flex items-center gap-2">
                                    <Settings size={18} className="text-amber-600" />
                                    Preencha os Dados do Contrato
                                </h3>
                                <p className="text-sm text-gray-600 mt-1">
                                    Complete as informações que serão inseridas no contrato
                                </p>
                            </div>

                            <div className="flex flex-wrap gap-4">
                                {modeloSelecionado.campos?.filter(c => c.origem === 'avulsa' && !ehCampoAssinatura(c)).map((campo, index) => {
                                    const widthStyle = { width: `calc(${campo.tamanho}% - 1rem)` };

                                    // Handler com máscara
                                    const handleChange = (valor: string) => {
                                        if (campo.mascara && campo.mascara !== 'nenhuma') {
                                            atualizarCampo(campo.variavel, formatarMascara(valor, campo.mascara));
                                        } else {
                                            atualizarCampo(campo.variavel, valor);
                                        }
                                    };

                                    // Placeholder baseado na máscara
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

                                    return (
                                        <div key={index} className="space-y-1" style={widthStyle}>
                                            <label className="block text-sm font-medium text-gray-700">
                                                {campo.label}
                                                {campo.obrigatorio && <span className="text-red-500 ml-1">*</span>}
                                                {campo.mascara && campo.mascara !== 'nenhuma' && (
                                                    <span className="text-xs text-gray-400 ml-2">({campo.mascara.toUpperCase()})</span>
                                                )}
                                            </label>
                                            {campo.tipo === 'textarea' ? (
                                                <textarea
                                                    value={dadosPreenchidos[campo.variavel] || ''}
                                                    onChange={e => handleChange(e.target.value)}
                                                    className="w-full px-3 py-2 border border-gray-200 rounded-lg text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none"
                                                    placeholder={`Digite ${campo.label.toLowerCase()}...`}
                                                    rows={3}
                                                />
                                            ) : campo.tipo === 'moeda' || campo.mascara === 'moeda' || campo.variavel.toLowerCase().includes('valor') ? (
                                                <div className="relative">
                                                    <span className="absolute left-3 top-1/2 -translate-y-1/2 text-gray-500 text-sm">R$</span>
                                                    <input
                                                        type="text"
                                                        value={dadosPreenchidos[campo.variavel] || ''}
                                                        onChange={e => {
                                                            const valor = e.target.value;
                                                            atualizarCampo(campo.variavel, formatarMascara(valor, 'moeda'));
                                                        }}
                                                        className="w-full pl-10 pr-3 py-2 border border-gray-200 rounded-lg text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none"
                                                        placeholder="0,00"
                                                    />
                                                </div>
                                            ) : campo.tipo === 'data' ? (
                                                <input
                                                    type="date"
                                                    value={dadosPreenchidos[campo.variavel] || ''}
                                                    onChange={e => atualizarCampo(campo.variavel, e.target.value)}
                                                    className="w-full px-3 py-2 border border-gray-200 rounded-lg text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none"
                                                />
                                            ) : (
                                                <input
                                                    type={campo.tipo === 'numero' ? 'number' : 'text'}
                                                    value={dadosPreenchidos[campo.variavel] || ''}
                                                    onChange={e => handleChange(e.target.value)}
                                                    className="w-full px-3 py-2 border border-gray-200 rounded-lg text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none"
                                                    placeholder={getPlaceholder()}
                                                />
                                            )}
                                        </div>
                                    );
                                })}
                            </div>

                            {/* Observações */}
                            <div className="space-y-2 pt-4 border-t">
                                <label className="block text-sm font-bold text-gray-700">Observações Internas</label>
                                <textarea
                                    value={observacoes}
                                    onChange={e => setObservacoes(e.target.value)}
                                    placeholder="Observações internas sobre este contrato (não aparece no documento)..."
                                    rows={2}
                                    className="w-full px-4 py-3 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none resize-none"
                                />
                            </div>
                        </div>
                    )}

                    {/* Tab 4: Revisão */}
                    {activeTab === 'revisao' && modeloSelecionado && (
                        <div className="space-y-6">
                            <div className="bg-gradient-to-r from-green-500/10 to-emerald-50 p-4 rounded-xl">
                                <h3 className="font-bold text-gray-800 flex items-center gap-2">
                                    <Eye size={18} className="text-green-600" />
                                    Revisão Final
                                </h3>
                                <p className="text-sm text-gray-600 mt-1">
                                    Confira os dados antes de gerar o contrato
                                </p>
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div className="p-4 bg-gray-50 rounded-xl">
                                    <p className="text-xs font-bold text-gray-500 uppercase mb-1">Modelo</p>
                                    <p className="text-gray-800 font-medium">{modeloSelecionado.nome}</p>
                                </div>
                                <div className="p-4 bg-gray-50 rounded-xl">
                                    <p className="text-xs font-bold text-gray-500 uppercase mb-1">Nome do Contrato</p>
                                    <p className="text-gray-800 font-medium">{nome || '-'}</p>
                                </div>
                                {partesSelecionadas.map((ps, index) => {
                                    const parte = partes.find(p => p.id === ps.parte_id);
                                    const cores = ['bg-blue-50', 'bg-indigo-50', 'bg-purple-50', 'bg-pink-50', 'bg-teal-50', 'bg-orange-50'];
                                    const textCores = ['text-blue-600', 'text-indigo-600', 'text-purple-600', 'text-pink-600', 'text-teal-600', 'text-orange-600'];
                                    return parte ? (
                                        <div key={index} className={`p-4 ${cores[index % cores.length]} rounded-xl`}>
                                            <p className={`text-xs font-bold ${textCores[index % textCores.length]} uppercase mb-1`}>
                                                {modeloSelecionado?.partes_labels?.[ps.papel]
                                                    ? `${ps.papel.replace('_', ' ')} - ${modeloSelecionado.partes_labels[ps.papel]}`
                                                    : ps.papel.replace('_', ' ')}
                                            </p>
                                            <p className="text-gray-800 font-medium">
                                                {parte.razao_social || parte.nome_fantasia || '-'}
                                            </p>
                                        </div>
                                    ) : null;
                                })}
                            </div>

                            {Object.keys(dadosPreenchidos).length > 0 && (
                                <div className="p-4 bg-amber-50 rounded-xl border border-amber-200">
                                    <p className="text-xs font-bold text-amber-700 uppercase mb-3 flex items-center gap-2">
                                        <Settings size={14} />
                                        Dados Preenchidos
                                    </p>
                                    <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
                                        {Object.entries(dadosPreenchidos).map(([key, value]) => (
                                            <div key={key} className="bg-white p-3 rounded-lg border border-amber-100">
                                                <p className="text-xs text-amber-600 font-medium mb-1 truncate" title={key}>
                                                    {key}
                                                </p>
                                                <p className="text-sm font-semibold text-gray-800 break-words">
                                                    {value || '-'}
                                                </p>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            )}

                            {/* Seção de Obrigações */}
                            <div className="p-4 bg-blue-50 rounded-xl border border-blue-200">
                                <div className="flex items-center justify-between mb-4">
                                    <div className="flex items-center gap-2">
                                        <Calendar size={18} className="text-blue-600" />
                                        <p className="text-sm font-bold text-blue-800">Obrigações e Alertas</p>
                                    </div>
                                    <span className="text-xs text-blue-600">(Opcional)</span>
                                </div>

                                {/* Lista de obrigações adicionadas */}
                                {obrigacoes.length > 0 && (
                                    <div className="space-y-2 mb-4">
                                        {obrigacoes.map((obg, idx) => (
                                            <div key={idx} className={`flex items-center justify-between bg-white p-3 rounded-lg border transition-colors ${editandoObrigacaoIdx === idx ? 'border-blue-400 ring-2 ring-blue-200' : 'border-blue-100'}`}>
                                                <div className="flex-1 min-w-0">
                                                    <p className="text-sm font-medium text-gray-800 truncate">{obg.descricao}</p>
                                                    <div className="flex items-center gap-2 text-xs text-gray-500 mt-1">
                                                        <span className="flex items-center gap-1">
                                                            <Calendar size={10} />
                                                            {obg.data_validade ? new Date(obg.data_validade + 'T00:00:00').toLocaleDateString('pt-BR') : 'Sem prazo'}
                                                        </span>
                                                        <span className="flex items-center gap-1">
                                                            <Bell size={10} />
                                                            {obg.alerta_dias.join(', ')}d antes
                                                        </span>
                                                    </div>
                                                </div>
                                                <div className="flex items-center gap-1">
                                                    <button
                                                        type="button"
                                                        onClick={() => editarObrigacao(idx)}
                                                        className="p-1.5 text-blue-500 hover:text-blue-700 hover:bg-blue-50 rounded transition-colors"
                                                        title="Editar obrigação"
                                                    >
                                                        <Pencil size={14} />
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => removerObrigacao(idx)}
                                                        className="p-1.5 text-red-400 hover:text-red-600 hover:bg-red-50 rounded transition-colors"
                                                        title="Excluir obrigação"
                                                    >
                                                        <Trash2 size={14} />
                                                    </button>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                )}

                                {/* Formulário para adicionar nova obrigação */}
                                <div className="space-y-3 p-3 bg-white rounded-lg border border-blue-100">
                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                                        <div>
                                            <label className="block text-xs font-medium text-gray-600 mb-1">Descrição</label>
                                            <input
                                                type="text"
                                                value={novaObrigacao.descricao}
                                                onChange={e => setNovaObrigacao({ ...novaObrigacao, descricao: e.target.value })}
                                                placeholder="Ex: Renovação anual"
                                                className="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg focus:ring-2 focus:ring-blue-200 focus:border-blue-400 outline-none"
                                            />
                                        </div>
                                        <div>
                                            <label className="block text-xs font-medium text-gray-600 mb-1">Data de Vencimento</label>
                                            <input
                                                type="date"
                                                value={novaObrigacao.data_validade}
                                                onChange={e => setNovaObrigacao({ ...novaObrigacao, data_validade: e.target.value })}
                                                className="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg focus:ring-2 focus:ring-blue-200 focus:border-blue-400 outline-none"
                                            />
                                        </div>
                                    </div>
                                    <div>
                                        <label className="block text-xs font-medium text-gray-600 mb-1.5">Alertar antes de</label>
                                        <div className="flex flex-wrap gap-1.5 items-center">
                                            {[1, 2, 3, 4, 5, 10, 15, 30, 60, 90].map(dias => (
                                                <button
                                                    key={dias}
                                                    type="button"
                                                    onClick={() => setNovaObrigacao({
                                                        ...novaObrigacao,
                                                        alerta_dias: novaObrigacao.alerta_dias.includes(dias)
                                                            ? novaObrigacao.alerta_dias.filter(d => d !== dias)
                                                            : [...novaObrigacao.alerta_dias, dias].sort((a, b) => a - b)
                                                    })}
                                                    className={`px-2.5 py-1 text-xs rounded-full transition-colors ${novaObrigacao.alerta_dias.includes(dias)
                                                        ? 'bg-blue-600 text-white'
                                                        : 'bg-gray-100 text-gray-600 hover:bg-gray-200'
                                                        }`}
                                                >
                                                    {dias}d
                                                </button>
                                            ))}
                                            {novaObrigacao.alerta_dias.filter((d: number) => ![1, 2, 3, 4, 5, 10, 15, 30, 60, 90].includes(d)).map((d: number) => (
                                                <button key={`custom-${d}`} type="button"
                                                    onClick={() => setNovaObrigacao({ ...novaObrigacao, alerta_dias: novaObrigacao.alerta_dias.filter((x: number) => x !== d) })}
                                                    className="px-2.5 py-1 text-xs rounded-full bg-blue-600 text-white flex items-center gap-1"
                                                    title="Remover">
                                                    {d}d <Trash2 size={10} />
                                                </button>
                                            ))}
                                            <div className="flex items-center gap-1 px-2 py-0.5 bg-white border border-gray-300 rounded-full">
                                                <input type="number" min={1} max={3650} value={customDiasObg}
                                                    onChange={e => setCustomDiasObg(e.target.value)}
                                                    onKeyDown={e => {
                                                        if (e.key === 'Enter') {
                                                            e.preventDefault();
                                                            const n = parseInt(customDiasObg, 10);
                                                            if (Number.isFinite(n) && n > 0 && n <= 3650 && !novaObrigacao.alerta_dias.includes(n)) {
                                                                setNovaObrigacao({ ...novaObrigacao, alerta_dias: [...novaObrigacao.alerta_dias, n].sort((a: number, b: number) => a - b) });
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
                                                            setNovaObrigacao({ ...novaObrigacao, alerta_dias: [...novaObrigacao.alerta_dias, n].sort((a: number, b: number) => a - b) });
                                                        }
                                                        setCustomDiasObg('');
                                                    }}
                                                    className="text-blue-600 disabled:opacity-30 hover:bg-gray-100 rounded p-0.5">
                                                    <Plus size={12} />
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={salvarObrigacao}
                                        disabled={!novaObrigacao.descricao}
                                        className="w-full flex items-center justify-center gap-1.5 py-2 text-sm font-medium text-blue-600 hover:bg-blue-50 rounded-lg transition-colors border border-dashed border-blue-300 disabled:opacity-40 disabled:cursor-not-allowed"
                                    >
                                        {editandoObrigacaoIdx !== null ? (
                                            <><Check size={16} /> Salvar alteração</>
                                        ) : (
                                            <><Plus size={16} /> Adicionar Obrigação</>
                                        )}
                                    </button>
                                    {editandoObrigacaoIdx !== null && (
                                        <button
                                            type="button"
                                            onClick={limparFormularioObrigacao}
                                            className="w-full flex items-center justify-center gap-1.5 py-2 text-sm font-medium text-gray-500 hover:bg-gray-50 rounded-lg transition-colors"
                                        >
                                            <X size={16} /> Cancelar edição
                                        </button>
                                    )}
                                </div>
                            </div>
                        </div>
                    )}
                </div>

                {/* Tab Navigation Buttons */}
                <div className="flex items-center justify-between p-4 border-t bg-gray-50">
                    <button
                        onClick={tabAnterior}
                        disabled={activeTab === 'modelo'}
                        className="px-4 py-2 text-gray-600 hover:text-gray-800 font-medium text-sm disabled:opacity-30 disabled:cursor-not-allowed"
                    >
                        ← Voltar
                    </button>

                    {activeTab === 'revisao' ? (
                        podeCriar && (
                            <button
                                onClick={handleSave}
                                disabled={salvando || !modeloSelecionado}
                                className="flex items-center gap-2 px-6 py-3 bg-ink text-white rounded-xl font-semibold text-[10px] uppercase tracking-wider hover:brightness-110 transition-all shadow-lg disabled:opacity-50"
                            >
                                {salvando ? <Loader2 size={18} className="animate-spin" /> : <FileSignature size={18} />}
                                {isEditMode ? 'Salvar Alterações' : 'Gerar Documento'}
                            </button>
                        )
                    ) : (
                        <button
                            onClick={proximaTab}
                            disabled={!modeloSelecionado}
                            className="flex items-center gap-2 px-6 py-3 bg-ink text-white rounded-xl font-semibold text-[10px] uppercase tracking-wider hover:brightness-110 transition-all disabled:opacity-50"
                        >
                            Continuar
                            <ChevronRight size={18} />
                        </button>
                    )}
                </div>
            </div>
        </div>
    );
};

export default ContratoFormPage;
