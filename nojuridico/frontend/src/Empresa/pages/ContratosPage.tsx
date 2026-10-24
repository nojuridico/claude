import React, { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { FileText, Plus, Search, Eye, Download, Trash2, Loader2, CheckCircle, X, Filter, FileSignature, Users, Pencil, Calendar, Save } from 'lucide-react';
import { useHabilidade } from '../hooks/useHabilidade';
import { ObrigacoesCard } from '../components/ObrigacoesCard';
import Select from 'react-select';
import { toast } from 'sonner';

interface Contrato {
    id: number;
    nome: string;
    modelo: { id: number; nome: string } | null;
    partes: { id: number; nome_fantasia: string | null; razao_social: string | null; documento: string | null; pivot?: { papel: string }; papel?: string }[];
    status: 'rascunho' | 'finalizado' | 'assinado' | 'cancelado';
    arquivo_gerado: string | null;
    created_at: string;
    criado_por: { name: string } | null;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const ContratosPage: React.FC = () => {
    const navigate = useNavigate();
    const [contratos, setContratos] = useState<Contrato[]>([]);
    const [loading, setLoading] = useState(true);
    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState('');
    // Estados para modal de exclusão
    const [showConfirmExcluirModal, setShowConfirmExcluirModal] = useState(false);
    const [contratoParaExcluir, setContratoParaExcluir] = useState<Contrato | null>(null);
    const [loadingExcluir, setLoadingExcluir] = useState(false);

    // Estados para modal de finalização
    const [showConfirmFinalizarModal, setShowConfirmFinalizarModal] = useState(false);
    const [contratoParaFinalizar, setContratoParaFinalizar] = useState<number | null>(null);
    const [loadingFinalizar, setLoadingFinalizar] = useState(false);

    // Estados para filtros avançados
    const [dataInicio, setDataInicio] = useState('');
    const [dataFim, setDataFim] = useState('');
    const [parteFilter, setParteFilter] = useState<number | null>(null);
    const [partes, setPartes] = useState<{ id: number; nome: string }[]>([]);

    const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
    const isOwner = empresaAtiva?.pivot?.is_owner === true || empresaAtiva?.pivot?.is_owner === 1;
    const { podeAcessar } = useHabilidade(empresaAtiva?.id || null);

    const podeCriar = podeAcessar('contratos', 'cadastrar');
    const podeExcluir = podeAcessar('contratos', 'excluir') || isOwner;
    const podeEditar = podeAcessar('contratos', 'editar') || isOwner;

    // Estado para renomear inline
    const [editingId, setEditingId] = useState<number | null>(null);
    const [editingNome, setEditingNome] = useState('');
    const [savingRename, setSavingRename] = useState(false);

    const getToken = () => localStorage.getItem('empresa_token');

    const handleRenomear = async (id: number) => {
        if (!editingNome.trim()) return;
        setSavingRename(true);
        try {
            const response = await fetch(`${API_URL}/empresa/contratos/${id}?empresa_id=${empresaAtiva.id}`, {
                method: 'PUT',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ nome: editingNome.trim() }),
            });
            if (response.ok) {
                toast.success('Nome atualizado! Sincronizado com Arquivos Digitais.');
                setEditingId(null);
                carregarContratos();
            } else {
                const data = await response.json();
                toast.error(data.message || 'Erro ao renomear');
            }
        } catch {
            toast.error('Erro de conexão');
        } finally {
            setSavingRename(false);
        }
    };

    const carregarContratos = async () => {
        try {
            setLoading(true);
            const params = new URLSearchParams({ empresa_id: empresaAtiva.id });
            if (search) params.append('search', search);
            if (statusFilter) params.append('status', statusFilter);
            if (dataInicio) params.append('data_inicio', dataInicio);
            if (dataFim) params.append('data_fim', dataFim);
            if (parteFilter) params.append('parte_id', parteFilter.toString());

            const response = await fetch(`${API_URL}/empresa/contratos?${params}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            if (response.ok) {
                const data = await response.json();
                setContratos(data);
            } else {
                toast.error('Erro ao carregar contratos');
            }
        } catch (error) {
            console.error('Erro:', error);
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
                const partesFormatadas = data.map((p: any) => ({
                    id: p.id,
                    nome: p.nome_fantasia || p.razao_social || p.documento || 'Parte'
                }));
                setPartes(partesFormatadas);
            }
        } catch (error) {
            console.error('Erro ao carregar partes:', error);
        }
    };

    // Efeito para carregar partes uma vez
    useEffect(() => {
        if (empresaAtiva.id) {
            carregarPartes();
        }
    }, [empresaAtiva.id]);

    // Efeito para carregar contratos quando filtros mudam
    useEffect(() => {
        if (empresaAtiva.id) {
            carregarContratos();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [empresaAtiva.id, search, statusFilter, dataInicio, dataFim, parteFilter]);

    const handleExcluir = (contrato: Contrato) => {
        if (!podeExcluir) {
            toast.error('Você não tem permissão para excluir contratos');
            return;
        }
        setContratoParaExcluir(contrato);
        setShowConfirmExcluirModal(true);
    };

    const confirmarExcluirContrato = async () => {
        if (!contratoParaExcluir) return;

        setLoadingExcluir(true);
        try {
            const response = await fetch(`${API_URL}/empresa/contratos/${contratoParaExcluir.id}?empresa_id=${empresaAtiva.id}`, {
                method: 'DELETE',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            if (response.ok) {
                toast.success('Documento excluído!');
                carregarContratos();
            } else {
                const data = await response.json();
                toast.error(data.message || 'Erro ao excluir');
            }
        } catch (error) {
            toast.error('Erro de conexão');
        } finally {
            setLoadingExcluir(false);
            setShowConfirmExcluirModal(false);
            setContratoParaExcluir(null);
        }
    };

    const handleFinalizar = (id: number) => {
        setContratoParaFinalizar(id);
        setShowConfirmFinalizarModal(true);
    };

    const confirmarFinalizar = async () => {
        if (!contratoParaFinalizar) return;

        setLoadingFinalizar(true);
        try {
            toast.success('Finalizando documento...');
            const response = await fetch(`${API_URL}/empresa/contratos/${contratoParaFinalizar}/finalizar?empresa_id=${empresaAtiva.id}`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            const data = await response.json();

            if (response.ok) {
                toast.success('Documento finalizado! Arquivo gerado.');
                carregarContratos();
            } else {
                toast.error(data.message || 'Erro ao finalizar');
            }
        } catch (error) {
            toast.error('Erro de conexão');
        } finally {
            setLoadingFinalizar(false);
            setShowConfirmFinalizarModal(false);
            setContratoParaFinalizar(null);
        }
    };

    const getStatusBadge = (status: string) => {
        const badges: Record<string, { bg: string; text: string; label: string }> = {
            rascunho: { bg: 'bg-gray-100', text: 'text-gray-700', label: 'Rascunho' },
            finalizado: { bg: 'bg-green-100', text: 'text-green-700', label: 'Finalizado' },
            assinado: { bg: 'bg-blue-100', text: 'text-blue-700', label: 'Assinado' },
            cancelado: { bg: 'bg-red-100', text: 'text-red-700', label: 'Cancelado' },
        };
        const badge = badges[status] || badges.rascunho;
        return (
            <span className={`px-2 py-1 rounded-full text-xs font-bold ${badge.bg} ${badge.text}`}>
                {badge.label}
            </span>
        );
    };

    const getPartesResumo = (partes: Contrato['partes']) => {
        if (!partes || partes.length === 0) return 'Nenhuma parte';
        return partes.map(p => {
            const nome = p.nome_fantasia || p.razao_social || p.documento || 'Parte';
            const papel = p.pivot?.papel || p.papel || '';
            return papel ? `${nome} (${papel})` : nome;
        }).join(', ');
    };

    return (
        <div className="space-y-6">

            {/* Header */}
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-4">
                    <div className="p-3 bg-primary/10 rounded-2xl">
                        <FileText className="text-primary" size={28} />
                    </div>
                    <div>
                        <h1 className="text-2xl font-black text-gray-800">Documentos</h1>
                        <p className="text-gray-500 text-sm mt-0.5">Documentos gerados a partir dos modelos</p>
                    </div>
                </div>
                {podeCriar && (
                    <button
                        onClick={() => navigate('/contratos/novo')}
                        className="flex items-center gap-2 px-5 py-3 bg-ink text-white rounded-xl font-semibold text-[10px] uppercase tracking-wider hover:brightness-110 transition-all shadow-lg"
                    >
                        <Plus size={18} />
                        Gerar Documento
                    </button>
                )}
            </div>

            {/* Filtros */}
            <div className="bg-white rounded-2xl p-4 shadow-sm border border-gray-100">
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-3">
                    {/* Busca */}
                    <div className="sm:col-span-2 lg:col-span-1">
                        <div className="relative">
                            <Search size={18} className="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                            <input
                                type="text"
                                placeholder="Buscar documentos..."
                                value={search}
                                onChange={e => setSearch(e.target.value)}
                                className="w-full pl-10 pr-4 py-2.5 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none"
                            />
                        </div>
                    </div>

                    {/* Status - Select Pesquisável */}
                    <div>
                        <Select
                            value={statusFilter ? { value: statusFilter, label: { rascunho: 'Rascunho', finalizado: 'Finalizado', assinado: 'Assinado', cancelado: 'Cancelado' }[statusFilter] || statusFilter } : null}
                            onChange={(option) => setStatusFilter(option?.value || '')}
                            options={[
                                { value: 'rascunho', label: 'Rascunho' },
                                { value: 'finalizado', label: 'Finalizado' },
                                { value: 'assinado', label: 'Assinado' },
                                { value: 'cancelado', label: 'Cancelado' },
                            ]}
                            placeholder={<span className="flex items-center gap-2 text-gray-400"><Filter size={14} /> Status</span>}
                            isClearable
                            isSearchable
                            noOptionsMessage={() => "Nenhum status"}
                            styles={{
                                control: (base) => ({ ...base, borderRadius: '0.75rem', borderColor: '#e5e7eb', minHeight: '42px' }),
                                placeholder: (base) => ({ ...base, fontSize: '0.875rem' }),
                                singleValue: (base) => ({ ...base, fontSize: '0.875rem' }),
                            }}
                        />
                    </div>

                    {/* Parte - Select Pesquisável */}
                    <div>
                        <Select
                            value={parteFilter ? partes.find(p => p.id === parteFilter) ? { value: parteFilter, label: partes.find(p => p.id === parteFilter)?.nome } : null : null}
                            onChange={(option) => setParteFilter(option?.value || null)}
                            options={partes.map(p => ({ value: p.id, label: p.nome }))}
                            placeholder={<span className="flex items-center gap-2 text-gray-400"><Users size={14} /> Parte</span>}
                            isClearable
                            isSearchable
                            noOptionsMessage={() => "Nenhuma parte"}
                            styles={{
                                control: (base) => ({ ...base, borderRadius: '0.75rem', borderColor: '#e5e7eb', minHeight: '42px' }),
                                placeholder: (base) => ({ ...base, fontSize: '0.875rem' }),
                                singleValue: (base) => ({ ...base, fontSize: '0.875rem' }),
                            }}
                        />
                    </div>

                    {/* Data Início */}
                    <div>
                        <div className="relative">
                            <Calendar size={16} className="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                            <input
                                type="date"
                                value={dataInicio}
                                onChange={e => setDataInicio(e.target.value)}
                                className="w-full pl-10 pr-3 py-2.5 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none"
                                title="Data inicial"
                            />
                        </div>
                    </div>

                    {/* Data Fim */}
                    <div>
                        <div className="relative">
                            <Calendar size={16} className="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                            <input
                                type="date"
                                value={dataFim}
                                onChange={e => setDataFim(e.target.value)}
                                className="w-full pl-10 pr-3 py-2.5 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none"
                                title="Data final"
                            />
                        </div>
                    </div>
                </div>
            </div>

            {/* Lista */}
            {loading ? (
                <div className="flex items-center justify-center h-64">
                    <Loader2 size={32} className="animate-spin text-primary" />
                </div>
            ) : contratos.length === 0 ? (
                <div className="bg-white rounded-2xl p-12 text-center shadow-sm border border-gray-100">
                    <FileSignature className="mx-auto text-gray-300 mb-4" size={64} />
                    <h3 className="text-lg font-bold text-gray-700 mb-2">Nenhum documento encontrado</h3>
                    <p className="text-gray-500 text-sm mb-6">Gere seu primeiro documento a partir de um modelo</p>
                    {podeCriar && (
                        <button
                            onClick={() => navigate('/contratos/novo')}
                            className="inline-flex items-center gap-2 px-5 py-3 bg-ink text-white rounded-xl font-semibold text-[10px] uppercase tracking-wider hover:brightness-110 transition-all"
                        >
                            <Plus size={18} />
                            Gerar Documento
                        </button>
                    )}
                </div>
            ) : (
                <div className="grid gap-4">
                    {contratos.map(contrato => (
                        <div key={contrato.id} className="bg-white rounded-2xl shadow-sm border border-gray-100 hover:shadow-md transition-all overflow-hidden">
                            {/* Header do Card */}
                            <div className="p-4 md:p-5">
                                <div className="flex flex-col lg:flex-row lg:items-start gap-4">
                                    {/* Ícone + Info Principal */}
                                    <div className="flex items-start gap-3 flex-1 min-w-0">
                                        <div className="p-2.5 bg-gradient-to-br from-primary/10 to-blue-50 rounded-xl shrink-0">
                                            <FileSignature size={20} className="text-primary" />
                                        </div>
                                        <div className="flex-1 min-w-0">
                                            <div className="flex flex-wrap items-start justify-between gap-2">
                                                <div className="min-w-0 flex-1">
                                                    {editingId === contrato.id ? (
                                                        <div className="flex items-center gap-2">
                                                            <input
                                                                type="text"
                                                                value={editingNome}
                                                                onChange={(e) => setEditingNome(e.target.value)}
                                                                onKeyDown={(e) => { if (e.key === 'Enter') handleRenomear(contrato.id); if (e.key === 'Escape') setEditingId(null); }}
                                                                className="flex-1 px-2 py-1 border border-primary/40 rounded-lg text-sm font-bold text-gray-800 focus:ring-2 focus:ring-primary outline-none"
                                                                autoFocus
                                                            />
                                                            <button
                                                                onClick={() => handleRenomear(contrato.id)}
                                                                disabled={savingRename}
                                                                className="p-1 text-emerald-600 hover:bg-emerald-50 rounded-lg transition-all disabled:opacity-50"
                                                                title="Salvar"
                                                            >
                                                                {savingRename ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                                                            </button>
                                                            <button
                                                                onClick={() => setEditingId(null)}
                                                                className="p-1 text-gray-400 hover:bg-gray-100 rounded-lg transition-all"
                                                                title="Cancelar"
                                                            >
                                                                <X size={16} />
                                                            </button>
                                                        </div>
                                                    ) : (
                                                        <div className="flex items-center gap-1.5 group">
                                                            <h3 className="font-bold text-gray-800 text-sm md:text-base truncate">{contrato.nome}</h3>
                                                            {podeEditar && (
                                                                <button
                                                                    onClick={() => { setEditingId(contrato.id); setEditingNome(contrato.nome); }}
                                                                    className="p-1 text-gray-300 hover:text-primary hover:bg-primary/5 rounded-lg transition-all opacity-0 group-hover:opacity-100"
                                                                    title="Renomear"
                                                                >
                                                                    <Pencil size={13} />
                                                                </button>
                                                            )}
                                                        </div>
                                                    )}
                                                    <p className="text-xs text-gray-500 mt-0.5 truncate">
                                                        Modelo: {contrato.modelo?.nome || '-'}
                                                    </p>
                                                </div>
                                                <div className="shrink-0">
                                                    {getStatusBadge(contrato.status)}
                                                </div>
                                            </div>

                                            {/* Partes */}
                                            <div className="mt-2 text-sm">
                                                <div className="flex items-start gap-1.5 text-primary">
                                                    <Users size={13} className="mt-0.5 shrink-0" />
                                                    <span className="text-gray-600 break-words text-xs md:text-sm">
                                                        {getPartesResumo(contrato.partes)}
                                                    </span>
                                                </div>
                                            </div>

                                            {/* Data e Criador */}
                                            <div className="mt-2">
                                                <span className="text-xs text-gray-400">
                                                    Gerado em {new Date(contrato.created_at).toLocaleDateString('pt-BR')}
                                                    {contrato.criado_por && ` por ${contrato.criado_por.name}`}
                                                </span>
                                            </div>
                                        </div>
                                    </div>

                                    {/* Ações */}
                                    <div className="flex items-center gap-1 shrink-0 lg:ml-4 justify-end lg:justify-start flex-wrap">
                                        {contrato.arquivo_gerado && (
                                            <>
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
                                                    className="p-2 text-blue-600 hover:bg-blue-50 rounded-lg transition-all"
                                                    title="Baixar Word (.docx)"
                                                >
                                                    <Download size={18} />
                                                </button>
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
                                                                toast.success('PDF baixado!');
                                                            } else {
                                                                const data = await response.json();
                                                                toast.error(data.message || 'Erro ao baixar PDF');
                                                            }
                                                        } catch (error) {
                                                            console.error('Erro:', error);
                                                            toast.error('Erro ao baixar PDF');
                                                        }
                                                    }}
                                                    className="p-2 text-red-600 hover:bg-red-50 rounded-lg transition-all"
                                                    title="Baixar PDF"
                                                >
                                                    <FileText size={18} />
                                                </button>
                                            </>
                                        )}
                                        {contrato.status === 'rascunho' && (
                                            <>
                                                <button
                                                    onClick={() => handleFinalizar(contrato.id)}
                                                    className="p-2 text-green-600 hover:bg-green-50 rounded-lg transition-all"
                                                    title="Finalizar e Gerar Documento"
                                                >
                                                    <CheckCircle size={18} />
                                                </button>
                                                <button
                                                    onClick={() => navigate(`/contratos/${contrato.id}/editar`)}
                                                    className="p-2 text-amber-600 hover:bg-amber-50 rounded-lg transition-all"
                                                    title="Editar"
                                                >
                                                    <Pencil size={18} />
                                                </button>
                                            </>
                                        )}
                                        <button
                                            onClick={() => navigate(`/contratos/${contrato.id}`)}
                                            className="p-2 text-primary hover:bg-primary/10 rounded-lg transition-all"
                                            title="Visualizar"
                                        >
                                            <Eye size={18} />
                                        </button>
                                        {podeExcluir && (
                                            <button
                                                onClick={() => handleExcluir(contrato)}
                                                className="p-2 text-red-500 hover:bg-red-50 rounded-lg transition-all"
                                                title="Excluir"
                                            >
                                                <Trash2 size={18} />
                                            </button>
                                        )}
                                    </div>
                                </div>
                            </div>

                            {/* Seção de Obrigações */}
                            <div className="px-4 md:px-5 pb-4 md:pb-5">
                                <ObrigacoesCard
                                    tipo="contrato"
                                    entidadeId={contrato.id}
                                    empresaId={empresaAtiva.id}
                                />
                            </div>
                        </div>
                    ))}
                </div>
            )}

            {/* MODAL CONFIRMAÇÃO DE EXCLUSÃO */}
            {showConfirmExcluirModal && contratoParaExcluir && (
                <div className="fixed inset-0 flex items-center justify-center z-[100]">
                    <div className="bg-white rounded-2xl shadow-2xl w-full max-w-md p-6 animate-fadeIn border border-gray-200">
                        <div className="flex items-center gap-4 mb-4">
                            <div className="p-3 bg-red-100 rounded-full">
                                <Trash2 size={28} className="text-red-600" />
                            </div>
                            <div>
                                <h3 className="text-lg font-bold text-gray-800">Excluir Documento</h3>
                                <p className="text-sm text-gray-500">Esta ação é irreversível</p>
                            </div>
                        </div>

                        <div className="bg-red-50 border border-red-100 rounded-xl p-4 mb-6">
                            <p className="text-sm text-gray-700 mb-2">
                                Tem certeza que deseja excluir o documento:
                            </p>
                            <p className="text-sm font-bold text-gray-900">
                                "{contratoParaExcluir.nome}"
                            </p>
                            <p className="text-xs text-red-600 mt-2">
                                O documento será removido permanentemente.
                            </p>
                        </div>

                        <div className="flex justify-end gap-3">
                            <button
                                onClick={() => { setShowConfirmExcluirModal(false); setContratoParaExcluir(null); }}
                                className="px-5 py-2.5 text-gray-600 hover:bg-gray-100 rounded-xl font-bold text-sm uppercase tracking-wide transition-all"
                            >
                                Cancelar
                            </button>
                            <button
                                onClick={confirmarExcluirContrato}
                                disabled={loadingExcluir}
                                className="px-5 py-2.5 bg-red-600 text-white rounded-xl font-bold text-sm uppercase tracking-wide shadow-lg hover:bg-red-700 transition-all disabled:opacity-50 flex items-center gap-2"
                            >
                                {loadingExcluir ? (
                                    <Loader2 size={16} className="animate-spin" />
                                ) : (
                                    <Trash2 size={16} />
                                )}
                                {loadingExcluir ? 'Excluindo...' : 'Sim, Excluir'}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* MODAL CONFIRMAÇÃO DE FINALIZAÇÃO */}
            {showConfirmFinalizarModal && (
                <div className="fixed inset-0 flex items-center justify-center z-[100]">
                    <div className="bg-white rounded-2xl shadow-2xl w-full max-w-md p-6 animate-fadeIn border border-gray-200">
                        <div className="flex items-center gap-4 mb-4">
                            <div className="p-3 bg-green-100 rounded-full">
                                <CheckCircle size={28} className="text-green-600" />
                            </div>
                            <div>
                                <h3 className="text-lg font-bold text-gray-800">Finalizar Documento</h3>
                                <p className="text-sm text-gray-500">Gerar arquivo definitivo</p>
                            </div>
                        </div>

                        <div className="bg-amber-50 border border-amber-200 rounded-xl p-4 mb-6">
                            <p className="text-sm text-gray-700 mb-2">
                                Ao finalizar este documento:
                            </p>
                            <ul className="text-sm text-gray-600 list-disc list-inside space-y-1">
                                <li>O arquivo final será gerado automaticamente</li>
                                <li>O status mudará para <span className="font-bold text-green-700">Finalizado</span></li>
                                <li>O documento não poderá mais ser editado</li>
                            </ul>
                        </div>

                        <div className="flex justify-end gap-3">
                            <button
                                onClick={() => { setShowConfirmFinalizarModal(false); setContratoParaFinalizar(null); }}
                                className="px-5 py-2.5 text-gray-600 hover:bg-gray-100 rounded-xl font-bold text-sm uppercase tracking-wide transition-all"
                            >
                                Cancelar
                            </button>
                            <button
                                onClick={confirmarFinalizar}
                                disabled={loadingFinalizar}
                                className="px-5 py-2.5 bg-green-600 text-white rounded-xl font-bold text-sm uppercase tracking-wide shadow-lg hover:bg-green-700 transition-all disabled:opacity-50 flex items-center gap-2"
                            >
                                {loadingFinalizar ? (
                                    <Loader2 size={16} className="animate-spin" />
                                ) : (
                                    <CheckCircle size={16} />
                                )}
                                {loadingFinalizar ? 'Finalizando...' : 'Sim, Finalizar'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
};

export default ContratosPage;


