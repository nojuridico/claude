import React, { useState, useEffect } from 'react';
import { ChevronDown, ChevronUp, Plus, Calendar, AlertTriangle, Trash2, Edit2, Check, X, Bell, CheckCircle, RotateCcw, Link2 } from 'lucide-react';
import { toast } from 'sonner';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface Obrigacao {
    id: number;
    /** Nulo em obrigação de prazo indeterminado — natureza contínua, sem vencimento. */
    data_validade: string | null;
    descricao: string;
    data_validade_formatada: string | null;
    prazo_indeterminado: boolean;
    alerta_dias: number[];
    dias_restantes: number | null;
    vencida: boolean;
    proxima_vencimento: boolean;
    concluido: boolean;
    data_conclusao: string | null;
    /** Prazo vinculado: esta obrigação vence N dias após o vencimento de outra. */
    depende_de_obrigacao_id: number | null;
    prazo_relativo_dias: number | null;
    depende_de: { id: number; descricao: string; data_validade: string | null } | null;
}

interface ObrigacoesCardProps {
    tipo: 'contrato' | 'documento';
    entidadeId: number;
    empresaId: number;
}

const alertaOptions = [
    { value: 1, label: '1 dia antes' },
    { value: 2, label: '2 dias antes' },
    { value: 3, label: '3 dias antes' },
    { value: 4, label: '4 dias antes' },
    { value: 5, label: '5 dias antes' },
    { value: 10, label: '10 dias antes' },
    { value: 15, label: '15 dias antes' },
    { value: 30, label: '30 dias antes' },
    { value: 60, label: '60 dias antes' },
    { value: 90, label: '90 dias antes' },
];

export const ObrigacoesCard: React.FC<ObrigacoesCardProps> = ({ tipo, entidadeId, empresaId }) => {
    const [expanded, setExpanded] = useState(true);
    const [obrigacoes, setObrigacoes] = useState<Obrigacao[]>([]);
    const [loading, setLoading] = useState(false);
    const [showForm, setShowForm] = useState(false);
    const [editingId, setEditingId] = useState<number | null>(null);
    const [saving, setSaving] = useState(false);

    // Form state
    const [descricao, setDescricao] = useState('');
    const [dataValidade, setDataValidade] = useState('');
    const [alertaDias, setAlertaDias] = useState<number[]>([30]);
    const [customDias, setCustomDias] = useState('');
    // Prazo vinculado: a data desta obrigação passa a ser calculada a partir
    // do vencimento de outra obrigação do mesmo documento/contrato.
    const [modoPrazo, setModoPrazo] = useState<'fixa' | 'vinculado'>('fixa');
    const [dependeDeId, setDependeDeId] = useState<string>('');
    const [prazoRelativoDias, setPrazoRelativoDias] = useState('');
    // Quem ja recebe o aviso por ter a habilidade, e quem foi acrescentado a mao.
    const [avisadosAutomaticamente, setAvisadosAutomaticamente] = useState<{ nome: string; email: string }[]>([]);
    const [destinatariosExtras, setDestinatariosExtras] = useState<string[]>([]);
    const [novoDestinatario, setNovoDestinatario] = useState('');

    const getToken = () => localStorage.getItem('empresa_token');

    const fetchObrigacoes = async () => {
        if (!entidadeId) return;

        setLoading(true);
        try {
            const endpoint = tipo === 'contrato'
                ? `${API_URL}/empresa/contratos/${entidadeId}/obrigacoes`
                : `${API_URL}/empresa/documentos/${entidadeId}/obrigacoes`;

            console.log('[ObrigacoesCard] Fetching:', endpoint, 'empresaId:', empresaId);

            const response = await fetch(endpoint, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': empresaId?.toString() || '',
                },
            });

            console.log('[ObrigacoesCard] Response status:', response.status);

            if (response.ok) {
                const data = await response.json();
                console.log('[ObrigacoesCard] Data:', data);
                setObrigacoes(data);
            } else {
                const errorText = await response.text();
                console.error('[ObrigacoesCard] Error response:', errorText);
            }
        } catch (error) {
            console.error('[ObrigacoesCard] Erro ao carregar obrigações:', error);
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        if (expanded) {
            fetchObrigacoes();
        }
    }, [expanded, entidadeId, empresaId]);

    useEffect(() => {
        if (!showForm) return;
        let cancelado = false;
        (async () => {
            try {
                const res = await fetch(`${API_URL}/empresa/obrigacoes/destinatarios`, {
                    headers: {
                        'Authorization': `Bearer ${getToken()}`,
                        'X-Empresa-Id': empresaId?.toString() || '',
                    },
                });
                if (!res.ok || cancelado) return;
                setAvisadosAutomaticamente(await res.json());
            } catch {
                // Lista e informativa: se falhar, o formulario continua util.
            }
        })();
        return () => { cancelado = true; };
    }, [showForm, empresaId]);

    const adicionarDestinatario = () => {
        const email = novoDestinatario.trim().toLowerCase();
        if (!email || !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) return;
        if (destinatariosExtras.includes(email)) return;
        if (avisadosAutomaticamente.some((d) => d.email.toLowerCase() === email)) return;
        setDestinatariosExtras([...destinatariosExtras, email]);
        setNovoDestinatario('');
    };

    /**
     * Todas as obrigações que dependem de `id`, direta ou indiretamente —
     * usado só para tirar do seletor de base quem já depende (ou depende de
     * quem depende...) da obrigação em edição, senão o vínculo fecharia um
     * ciclo. O backend também recusa isso; aqui é só para não deixar a opção
     * nem aparecer.
     */
    const idsDescendentes = (id: number): Set<number> => {
        const resultado = new Set<number>();
        const fila = [id];
        while (fila.length > 0) {
            const atual = fila.pop()!;
            for (const o of obrigacoes) {
                if (o.depende_de_obrigacao_id === atual && !resultado.has(o.id)) {
                    resultado.add(o.id);
                    fila.push(o.id);
                }
            }
        }
        return resultado;
    };

    // Bases elegíveis para o vínculo: qualquer outra obrigação do mesmo
    // documento/contrato, exceto a própria (em edição) e quem já depende
    // dela — a lista já vem filtrada por documento/contrato porque
    // `obrigacoes` é sempre a listagem de UM documento ou contrato.
    const candidatasBase = editingId !== null
        ? obrigacoes.filter((o) => o.id !== editingId && !idsDescendentes(editingId).has(o.id))
        : obrigacoes;

    /** Extrai a mensagem de erro (422 de validação, ou message genérica) para o toast. */
    const mensagemDeErro = async (response: Response, padrao: string): Promise<string> => {
        try {
            const data = await response.json();
            return data?.message || padrao;
        } catch {
            return padrao;
        }
    };

    /** Campos de prazo do corpo da requisição, conforme o modo escolhido. */
    const corpoPrazo = () => {
        if (modoPrazo === 'vinculado' && dependeDeId !== '') {
            return {
                depende_de_obrigacao_id: Number(dependeDeId),
                prazo_relativo_dias: Number(prazoRelativoDias),
            };
        }

        return {
            depende_de_obrigacao_id: null,
            data_validade: dataValidade || null,
        };
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        // Sem data é prazo indeterminado, e não formulário incompleto.
        if (!descricao.trim()) return;
        if (modoPrazo === 'vinculado' && (dependeDeId === '' || !prazoRelativoDias)) {
            toast.error('Escolha a obrigação base e quantos dias após o vencimento dela.');
            return;
        }

        setSaving(true);
        try {
            const endpoint = tipo === 'contrato'
                ? `${API_URL}/empresa/contratos/${entidadeId}/obrigacoes`
                : `${API_URL}/empresa/documentos/${entidadeId}/obrigacoes`;

            const response = await fetch(endpoint, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': empresaId?.toString() || '',
                },
                body: JSON.stringify({
                    descricao,
                    alerta_dias: alertaDias,
                    destinatarios_extras: destinatariosExtras,
                    ...corpoPrazo(),
                }),
            });

            if (response.ok) {
                resetForm();
                fetchObrigacoes();
            } else {
                toast.error(await mensagemDeErro(response, 'Erro ao salvar obrigação'));
            }
        } catch (error) {
            console.error('Erro ao salvar obrigação:', error);
            toast.error('Erro de conexão ao salvar obrigação');
        } finally {
            setSaving(false);
        }
    };

    const handleUpdate = async (obrigacao: Obrigacao) => {
        if (modoPrazo === 'vinculado' && (dependeDeId === '' || !prazoRelativoDias)) {
            toast.error('Escolha a obrigação base e quantos dias após o vencimento dela.');
            return;
        }

        setSaving(true);
        try {
            const response = await fetch(`${API_URL}/empresa/obrigacoes/${obrigacao.id}`, {
                method: 'PUT',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': empresaId?.toString() || '',
                },
                body: JSON.stringify({
                    descricao,
                    alerta_dias: alertaDias,
                    destinatarios_extras: destinatariosExtras,
                    ...corpoPrazo(),
                }),
            });

            if (response.ok) {
                resetForm();
                setEditingId(null);
                fetchObrigacoes();
            } else {
                toast.error(await mensagemDeErro(response, 'Erro ao atualizar obrigação'));
            }
        } catch (error) {
            console.error('Erro ao atualizar obrigação:', error);
            toast.error('Erro de conexão ao atualizar obrigação');
        } finally {
            setSaving(false);
        }
    };

    const handleDelete = async (id: number) => {
        if (!confirm('Excluir esta obrigação?')) return;

        try {
            const response = await fetch(`${API_URL}/empresa/obrigacoes/${id}`, {
                method: 'DELETE',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': empresaId?.toString() || '',
                },
            });

            if (response.ok) {
                fetchObrigacoes();
            } else {
                toast.error(await mensagemDeErro(response, 'Erro ao excluir obrigação'));
            }
        } catch (error) {
            console.error('Erro ao excluir obrigação:', error);
            toast.error('Erro de conexão ao excluir obrigação');
        }
    };

    const handleConcluir = async (id: number) => {
        try {
            const response = await fetch(`${API_URL}/empresa/obrigacoes/${id}/concluir`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    'X-Empresa-Id': empresaId?.toString() || '',
                },
            });

            if (response.ok) {
                fetchObrigacoes();
            }
        } catch (error) {
            console.error('Erro ao concluir obrigação:', error);
        }
    };

    const startEdit = (obrigacao: Obrigacao) => {
        setEditingId(obrigacao.id);
        setDescricao(obrigacao.descricao);
        setDataValidade(obrigacao.data_validade ?? '');
        setAlertaDias(obrigacao.alerta_dias || [30]);
        setModoPrazo(obrigacao.depende_de_obrigacao_id !== null ? 'vinculado' : 'fixa');
        setDependeDeId(obrigacao.depende_de_obrigacao_id !== null ? String(obrigacao.depende_de_obrigacao_id) : '');
        setPrazoRelativoDias(obrigacao.prazo_relativo_dias !== null ? String(obrigacao.prazo_relativo_dias) : '');
        setShowForm(true);
    };

    const resetForm = () => {
        setDescricao('');
        setDataValidade('');
        setAlertaDias([30]);
        setDestinatariosExtras([]);
        setNovoDestinatario('');
        setModoPrazo('fixa');
        setDependeDeId('');
        setPrazoRelativoDias('');
        setShowForm(false);
        setEditingId(null);
    };

    const toggleAlerta = (dias: number) => {
        setAlertaDias(prev =>
            prev.includes(dias)
                ? prev.filter(d => d !== dias)
                : [...prev, dias].sort((a, b) => a - b)
        );
    };

    const adicionarCustomDias = () => {
        const n = parseInt(customDias, 10);
        if (!Number.isFinite(n) || n <= 0 || n > 3650) return;
        if (!alertaDias.includes(n)) {
            setAlertaDias(prev => [...prev, n].sort((a, b) => a - b));
        }
        setCustomDias('');
    };

    const obrigacoesVencidas = obrigacoes.filter(o => o.vencida).length;
    const obrigacoesProximas = obrigacoes.filter(o => o.proxima_vencimento && !o.vencida).length;

    return (
        <div className="mt-3 border-t border-gray-100 pt-3">
            <button
                onClick={() => setExpanded(!expanded)}
                className="w-full flex items-center justify-between text-sm text-gray-600 hover:text-primary transition-colors"
            >
                <div className="flex items-center gap-2">
                    <Calendar size={14} />
                    <span className="font-medium">Obrigações</span>
                    {obrigacoes.length > 0 && (
                        <span className="px-2 py-0.5 bg-gray-100 text-gray-600 text-xs rounded-full">
                            {obrigacoes.length}
                        </span>
                    )}
                    {obrigacoesVencidas > 0 && (
                        <span className="px-2 py-0.5 bg-red-100 text-red-600 text-xs rounded-full flex items-center gap-1">
                            <AlertTriangle size={10} />
                            {obrigacoesVencidas} vencida{obrigacoesVencidas > 1 ? 's' : ''}
                        </span>
                    )}
                    {obrigacoesProximas > 0 && (
                        <span className="px-2 py-0.5 bg-amber-100 text-amber-600 text-xs rounded-full">
                            {obrigacoesProximas} próxima{obrigacoesProximas > 1 ? 's' : ''}
                        </span>
                    )}
                </div>
                {expanded ? <ChevronUp size={16} /> : <ChevronDown size={16} />}
            </button>

            {expanded && (
                <div className="mt-3 space-y-3">
                    {loading ? (
                        <div className="text-center py-4 text-gray-400 text-sm">Carregando...</div>
                    ) : (
                        <>
                            {obrigacoes.length === 0 && !showForm ? (
                                <div className="text-center py-4 text-gray-400 text-sm">
                                    Nenhuma obrigação cadastrada
                                </div>
                            ) : (
                                <div className="space-y-2">
                                    {obrigacoes.map(obrigacao => (
                                        <div
                                            key={obrigacao.id}
                                            className={`p-3 rounded-lg border ${obrigacao.concluido
                                                ? 'bg-green-50 border-green-200 opacity-75'
                                                : obrigacao.vencida
                                                    ? 'bg-red-50 border-red-200'
                                                    : obrigacao.proxima_vencimento
                                                        ? 'bg-amber-50 border-amber-200'
                                                        : 'bg-gray-50 border-gray-200'
                                                }`}
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="flex-1 min-w-0">
                                                    <p className={`text-sm font-medium text-gray-800 break-words ${obrigacao.concluido ? 'line-through text-gray-500' : ''}`}>
                                                        {obrigacao.descricao}
                                                    </p>
                                                    <div className="flex items-center gap-3 mt-1.5 text-xs text-gray-500">
                                                        <span className="flex items-center gap-1">
                                                            <Calendar size={12} />
                                                            {obrigacao.data_validade_formatada ?? 'Sem prazo'}
                                                        </span>
                                                        {obrigacao.depende_de_obrigacao_id !== null && (
                                                            <span
                                                                className="flex items-center gap-1 text-primary/80"
                                                                title={`Vencimento calculado: ${obrigacao.prazo_relativo_dias} dia(s) após o vencimento de "${obrigacao.depende_de?.descricao ?? 'obrigação removida'}"`}
                                                            >
                                                                <Link2 size={10} />
                                                                {obrigacao.prazo_relativo_dias}d após "{obrigacao.depende_de?.descricao ?? 'obrigação removida'}"
                                                            </span>
                                                        )}
                                                        {obrigacao.concluido ? (
                                                            <span className="text-green-600 font-medium flex items-center gap-1">
                                                                <CheckCircle size={12} />
                                                                Concluída
                                                            </span>
                                                        ) : obrigacao.prazo_indeterminado ? (
                                                            <span>
                                                                {obrigacao.depende_de_obrigacao_id !== null
                                                                    ? `Aguardando a data de "${obrigacao.depende_de?.descricao ?? 'obrigação removida'}"`
                                                                    : 'Prazo indeterminado'}
                                                            </span>
                                                        ) : obrigacao.vencida ? (
                                                            <span className="text-red-600 font-medium">
                                                                Vencida há {Math.abs(obrigacao.dias_restantes ?? 0)} dias
                                                            </span>
                                                        ) : (
                                                            <span className={obrigacao.proxima_vencimento ? 'text-amber-600 font-medium' : ''}>
                                                                {obrigacao.dias_restantes} dias restantes
                                                            </span>
                                                        )}
                                                        {!obrigacao.concluido && obrigacao.alerta_dias?.length > 0 && (
                                                            <span className="flex items-center gap-1 text-gray-400">
                                                                <Bell size={10} />
                                                                {obrigacao.alerta_dias.join(', ')}d
                                                            </span>
                                                        )}
                                                    </div>
                                                </div>
                                                <div className="flex items-center gap-1">
                                                    <button
                                                        onClick={() => handleConcluir(obrigacao.id)}
                                                        className={`p-1.5 rounded transition-colors ${obrigacao.concluido
                                                                ? 'text-amber-500 hover:text-amber-600 hover:bg-white'
                                                                : 'text-green-500 hover:text-green-600 hover:bg-white'
                                                            }`}
                                                        title={obrigacao.concluido ? 'Reabrir' : 'Concluir'}
                                                    >
                                                        {obrigacao.concluido ? <RotateCcw size={14} /> : <CheckCircle size={14} />}
                                                    </button>
                                                    {!obrigacao.concluido && (
                                                        <button
                                                            onClick={() => startEdit(obrigacao)}
                                                            className="p-1.5 text-gray-400 hover:text-primary hover:bg-white rounded transition-colors"
                                                            title="Editar"
                                                        >
                                                            <Edit2 size={14} />
                                                        </button>
                                                    )}
                                                    <button
                                                        onClick={() => handleDelete(obrigacao.id)}
                                                        className="p-1.5 text-gray-400 hover:text-red-500 hover:bg-white rounded transition-colors"
                                                        title="Excluir"
                                                    >
                                                        <Trash2 size={14} />
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}

                            {showForm ? (
                                <form onSubmit={editingId ? (e) => { e.preventDefault(); handleUpdate(obrigacoes.find(o => o.id === editingId)!); } : handleSubmit} className="p-3 bg-blue-50 rounded-lg border border-blue-100 space-y-3">
                                    <div>
                                        <label className="block text-xs font-medium text-gray-700 mb-1">Descrição</label>
                                        <input
                                            type="text"
                                            value={descricao}
                                            onChange={e => setDescricao(e.target.value)}
                                            placeholder="Ex: Renovação anual do contrato"
                                            className="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none"
                                            required
                                        />
                                    </div>
                                    <div>
                                        <label className="block text-xs font-medium text-gray-700 mb-1">Prazo</label>

                                        {/* Sempre visivel: o cliente nao achava a opcao porque ela so
                                            aparecia com outra obrigacao ja cadastrada (Ajustes 09/26, slide 10). */}
                                        {(
                                            <div className="flex flex-wrap items-center gap-1.5 mb-2">
                                                <button
                                                    type="button"
                                                    onClick={() => setModoPrazo('fixa')}
                                                    className={`px-2.5 py-1 text-xs rounded-full transition-colors ${modoPrazo === 'fixa'
                                                        ? 'bg-primary text-white'
                                                        : 'bg-gray-100 text-gray-600 hover:bg-gray-200'
                                                        }`}
                                                >
                                                    Data fixa
                                                </button>
                                                <button
                                                    type="button"
                                                    disabled={candidatasBase.length === 0}
                                                    onClick={() => setModoPrazo('vinculado')}
                                                    title={candidatasBase.length === 0 ? 'Cadastre primeiro a obrigação de referência neste documento' : undefined}
                                                    className={`px-2.5 py-1 text-xs rounded-full flex items-center gap-1 transition-colors disabled:cursor-not-allowed disabled:opacity-50 ${modoPrazo === 'vinculado'
                                                        ? 'bg-primary text-white'
                                                        : 'bg-gray-100 text-gray-600 hover:bg-gray-200'
                                                        }`}
                                                >
                                                    <Link2 size={10} />
                                                    Após outra obrigação
                                                </button>
                                                {candidatasBase.length === 0 && (
                                                    <span className="text-[11px] text-gray-500">
                                                        Para vincular, cadastre antes a obrigação de referência (ex.: Parcela 1).
                                                    </span>
                                                )}
                                            </div>
                                        )}

                                        {modoPrazo === 'fixa' ? (
                                            <>
                                                <input
                                                    type="date"
                                                    value={dataValidade}
                                                    onChange={e => setDataValidade(e.target.value)}
                                                    className="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none"
                                                />
                                                {!dataValidade && (
                                                    <p className="mt-1 text-xs text-gray-500">
                                                        Sem data, a obrigação fica com prazo indeterminado: continua na lista, mas não vence nem gera alerta.
                                                    </p>
                                                )}
                                            </>
                                        ) : (
                                            <div className="space-y-2">
                                                <select
                                                    value={dependeDeId}
                                                    onChange={e => setDependeDeId(e.target.value)}
                                                    className="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none bg-white"
                                                >
                                                    <option value="">Selecione a obrigação base…</option>
                                                    {candidatasBase.map(o => (
                                                        <option key={o.id} value={o.id}>
                                                            {o.descricao} {o.data_validade_formatada ? `(${o.data_validade_formatada})` : '(sem prazo)'}
                                                        </option>
                                                    ))}
                                                </select>
                                                <div className="flex items-center gap-2">
                                                    <input
                                                        type="number"
                                                        min={1}
                                                        max={3650}
                                                        value={prazoRelativoDias}
                                                        onChange={e => setPrazoRelativoDias(e.target.value)}
                                                        placeholder="30"
                                                        className="w-20 px-2 py-1.5 text-sm border border-gray-200 rounded-lg focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none"
                                                    />
                                                    <span className="text-xs text-gray-600">dias após o vencimento dessa obrigação</span>
                                                </div>
                                                {dependeDeId !== '' && prazoRelativoDias && (() => {
                                                    const base = candidatasBase.find(o => String(o.id) === dependeDeId);
                                                    if (!base) return null;
                                                    if (!base.data_validade) {
                                                        return (
                                                            <p className="text-xs text-amber-600">
                                                                Aguardando a data de "{base.descricao}" — sem data na base, esta obrigação também fica sem data até lá.
                                                            </p>
                                                        );
                                                    }
                                                    const prevista = new Date(base.data_validade + 'T00:00:00');
                                                    prevista.setDate(prevista.getDate() + Number(prazoRelativoDias));
                                                    return (
                                                        <p className="text-xs text-gray-600">
                                                            Vence em <strong>{prevista.toLocaleDateString('pt-BR')}</strong> ({prazoRelativoDias} dia(s) após "{base.descricao}").
                                                        </p>
                                                    );
                                                })()}
                                            </div>
                                        )}
                                    </div>
                                    <div>
                                        <label className="block text-xs font-medium text-gray-700 mb-1">Alertar antes de</label>
                                        <div className="flex flex-wrap gap-1.5 items-center">
                                            {alertaOptions.map(opt => (
                                                <button
                                                    key={opt.value}
                                                    type="button"
                                                    onClick={() => toggleAlerta(opt.value)}
                                                    className={`px-2 py-1 text-xs rounded-full transition-colors ${alertaDias.includes(opt.value)
                                                        ? 'bg-primary text-white'
                                                        : 'bg-gray-100 text-gray-600 hover:bg-gray-200'
                                                        }`}
                                                >
                                                    {opt.label}
                                                </button>
                                            ))}
                                            {alertaDias.filter(d => !alertaOptions.some(o => o.value === d)).map(d => (
                                                <button key={`custom-${d}`} type="button" onClick={() => toggleAlerta(d)}
                                                    className="px-2 py-1 text-xs rounded-full bg-primary text-white flex items-center gap-1"
                                                    title="Remover">
                                                    {d} dias antes <X size={10} />
                                                </button>
                                            ))}
                                            <div className="flex items-center gap-1 px-2 py-0.5 bg-white border border-gray-300 rounded-full">
                                                <input type="number" min={1} max={3650} value={customDias}
                                                    onChange={e => setCustomDias(e.target.value)}
                                                    onKeyDown={e => { if (e.key === 'Enter') { e.preventDefault(); adicionarCustomDias(); } }}
                                                    placeholder="Outro"
                                                    className="w-14 text-xs outline-none bg-transparent" />
                                                <button type="button" onClick={adicionarCustomDias} disabled={!customDias}
                                                    className="text-primary disabled:opacity-30 hover:bg-gray-100 rounded p-0.5"
                                                    title="Adicionar dias customizado">
                                                    <Plus size={12} />
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                    <div className="pt-2 border-t border-border">
                                        <label className="block text-xs font-medium text-foreground mb-1">Quem será avisado</label>
                                        {avisadosAutomaticamente.length > 0 ? (
                                            <p className="text-[11px] text-muted-foreground mb-2">
                                                Já recebem por permissão:{' '}
                                                <span className="text-foreground">
                                                    {avisadosAutomaticamente.map((d) => d.nome).join(', ')}
                                                </span>
                                            </p>
                                        ) : (
                                            <p className="text-[11px] text-warning mb-2">
                                                Ninguém tem a permissão de receber aviso de obrigação. Sem acrescentar alguém abaixo, nenhum e-mail será enviado.
                                            </p>
                                        )}

                                        {destinatariosExtras.length > 0 && (
                                            <div className="flex flex-wrap gap-1 mb-2">
                                                {destinatariosExtras.map((email) => (
                                                    <span key={email} className="inline-flex items-center gap-1 rounded-md bg-muted px-2 py-0.5 text-[11px] text-foreground">
                                                        {email}
                                                        <button
                                                            type="button"
                                                            onClick={() => setDestinatariosExtras(destinatariosExtras.filter((e) => e !== email))}
                                                            className="text-muted-foreground hover:text-destructive"
                                                            aria-label={`Remover ${email}`}
                                                        >
                                                            ×
                                                        </button>
                                                    </span>
                                                ))}
                                            </div>
                                        )}

                                        <div className="flex items-center gap-1">
                                            <input
                                                type="email"
                                                value={novoDestinatario}
                                                onChange={(e) => setNovoDestinatario(e.target.value)}
                                                onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); adicionarDestinatario(); } }}
                                                placeholder="Avisar também (e-mail)"
                                                className="flex-1 rounded-lg border border-border bg-card px-2 py-1 text-xs text-foreground outline-none placeholder:text-muted-foreground"
                                            />
                                            <button
                                                type="button"
                                                onClick={adicionarDestinatario}
                                                disabled={!novoDestinatario.trim()}
                                                className="rounded-lg p-1 text-primary transition-colors hover:bg-muted disabled:opacity-30"
                                                title="Adicionar destinatário"
                                            >
                                                <Plus size={12} />
                                            </button>
                                        </div>
                                    </div>

                                    <div className="flex justify-end gap-2 pt-2">
                                        <button
                                            type="button"
                                            onClick={resetForm}
                                            className="px-3 py-1.5 text-xs text-gray-600 hover:bg-gray-100 rounded-lg transition-colors"
                                        >
                                            Cancelar
                                        </button>
                                        <button
                                            type="submit"
                                            disabled={saving}
                                            className="px-3 py-1.5 text-xs bg-primary text-white rounded-lg hover:bg-primary-dark transition-colors disabled:opacity-50 flex items-center gap-1"
                                        >
                                            {saving ? 'Salvando...' : editingId ? 'Atualizar' : 'Salvar'}
                                        </button>
                                    </div>
                                </form>
                            ) : (
                                <button
                                    onClick={() => setShowForm(true)}
                                    className="w-full flex items-center justify-center gap-1.5 py-2 text-xs text-primary hover:bg-primary/5 rounded-lg transition-colors border border-dashed border-primary/30"
                                >
                                    <Plus size={14} />
                                    Adicionar Obrigação
                                </button>
                            )}
                        </>
                    )}
                </div>
            )}
        </div>
    );
};

export default ObrigacoesCard;
