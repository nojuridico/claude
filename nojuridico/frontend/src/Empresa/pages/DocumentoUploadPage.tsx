import { useState, useEffect, useCallback } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import {
    Upload, ShieldAlert, AlertCircle, Calendar, Trash2, Plus, Sparkles, Loader2, X, Pencil, Check,
} from 'lucide-react';
import Select from 'react-select';
import { useEmpresaAuth } from '../components/EmpresaAuthContext';
import useHabilidade from '../hooks/useHabilidade';
import { Button } from '../../components/ui/button';
import { Card, CardContent } from '../../components/ui/card';
import { Label } from '../../components/ui/label';
import { Input } from '../../components/ui/input';
import { Textarea } from '../../components/ui/textarea';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogDescription } from '../../components/ui/dialog';
import { PageHeader } from '../../components/shell/PageHeader';
import OperacaoCategoriaCombobox from '../components/OperacaoCategoriaCombobox';
import { cn } from '../../lib/utils';
import { toast } from 'sonner';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface Pasta {
    id: number;
    nome: string;
    cor: string | null;
    pasta_pai_id: number | null;
    documentos_count: number;
}

interface Obrigacao {
    descricao: string;
    data_validade: string;
    alerta_dias: number[];
}

const getAuthHeaders = () => {
    const token = localStorage.getItem('empresa_token');
    const empresaAtivaStr = sessionStorage.getItem('empresa_ativa');
    const empresaAtivaObj = empresaAtivaStr ? JSON.parse(empresaAtivaStr) : null;
    return {
        'Authorization': `Bearer ${token}`,
        'X-Empresa-Id': empresaAtivaObj?.id?.toString() || '',
    };
};

export default function DocumentoUploadPage() {
    const navigate = useNavigate();
    const [searchParams] = useSearchParams();
    const pastaParam = searchParams.get('pasta');

    const { empresaAtiva } = useEmpresaAuth();
    const { temModuloPlano } = useHabilidade(empresaAtiva?.id || null);
    const temIa = temModuloPlano('ia');

    const [pastas, setPastas] = useState<Pasta[]>([]);
    const [titulo, setTitulo] = useState('');
    const [descricao, setDescricao] = useState('');
    const [tipoOperacao, setTipoOperacao] = useState('');
    const [arquivo, setArquivo] = useState<File | null>(null);
    const [pastaId, setPastaId] = useState<number | null>(pastaParam ? Number(pastaParam) : null);
    const [riscoAtivo, setRiscoAtivo] = useState(false);
    const [riscoTexto, setRiscoTexto] = useState('');
    const [riscoSugestaoIa, setRiscoSugestaoIa] = useState<string | null>(null);
    const [clausulaSensivel, setClausulaSensivel] = useState(false);
    const [notasClausula, setNotasClausula] = useState('');
    const [obrigacoes, setObrigacoes] = useState<Obrigacao[]>([]);
    const [novaObrigacao, setNovaObrigacao] = useState<Obrigacao>({ descricao: '', data_validade: '', alerta_dias: [30] });
    const [customDiasObg, setCustomDiasObg] = useState('');
    const [editandoObrigacaoIdx, setEditandoObrigacaoIdx] = useState<number | null>(null);
    const [saving, setSaving] = useState(false);

    // IA
    const [showIaPrompt, setShowIaPrompt] = useState(false);
    const [iaAnalyzing, setIaAnalyzing] = useState(false);
    const [iaPreenchido, setIaPreenchido] = useState(false);
    const [iaPromptDismissed, setIaPromptDismissed] = useState(false);


    const fetchPastas = useCallback(async () => {
        try {
            const response = await fetch(`${API_URL}/empresa/pastas`, { headers: getAuthHeaders() });
            if (response.ok) {
                const data = await response.json();
                setPastas(data.todas || data);
            }
        } catch (error) {
            console.error('Erro ao buscar pastas:', error);
        }
    }, []);

    useEffect(() => {
        fetchPastas();
    }, [fetchPastas]);

    const handleArquivoChange = (file: File | null) => {
        setArquivo(file);
        setIaPreenchido(false);
        setIaPromptDismissed(false);
        setShowIaPrompt(false);
        setRiscoSugestaoIa(null);
    };

    const aceitarRiscoSugerido = () => {
        if (!riscoSugestaoIa) return;
        setRiscoAtivo(true);
        setRiscoTexto(riscoSugestaoIa);
        setRiscoSugestaoIa(null);
    };

    // Mostra o modal quando o arquivo e o módulo IA estiverem disponíveis
    // (resolve race condition: usuário pode escolher arquivo antes das permissões carregarem).
    useEffect(() => {
        if (!arquivo || !temIa || iaPromptDismissed || iaPreenchido || iaAnalyzing) return;
        const isAnalisavel = /\.(pdf|jpg|jpeg|png|doc|docx)$/i.test(arquivo.name)
            || arquivo.type.startsWith('image/')
            || arquivo.type === 'application/pdf'
            || arquivo.type === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
            || arquivo.type === 'application/msword';
        if (isAnalisavel) setShowIaPrompt(true);
    }, [arquivo, temIa, iaPromptDismissed, iaPreenchido, iaAnalyzing]);

    const analisarComIa = async () => {
        if (!arquivo) return;
        setShowIaPrompt(false);
        setIaAnalyzing(true);
        try {
            const formData = new FormData();
            formData.append('arquivo', arquivo);
            const response = await fetch(`${API_URL}/empresa/documentos/analisar-upload-ia`, {
                method: 'POST',
                headers: getAuthHeaders(),
                body: formData,
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                toast.error(data.message || 'Não foi possível analisar com IA');
                return;
            }
            const dados = data.dados || {};
            if (dados.titulo && !titulo) setTitulo(dados.titulo);
            if (dados.descricao) setDescricao(String(dados.descricao));
            if (dados.tipo_operacao) setTipoOperacao(String(dados.tipo_operacao));
            if (dados.risco_ativo) {
                setRiscoSugestaoIa(dados.risco_texto ? String(dados.risco_texto) : 'A IA identificou um possível risco neste documento.');
            }
            if (dados.possui_clausula_sensivel) {
                setClausulaSensivel(true);
                if (dados.notas_clausula_sensivel) setNotasClausula(dados.notas_clausula_sensivel);
            }
            if (Array.isArray(dados.obrigacoes) && dados.obrigacoes.length > 0) {
                const novas: Obrigacao[] = dados.obrigacoes
                    .filter((o: any) => o?.descricao)
                    .map((o: any) => ({
                        descricao: String(o.descricao),
                        data_validade: o?.data_validade ? String(o.data_validade) : '',
                        alerta_dias: Array.isArray(o.alerta_dias) && o.alerta_dias.length > 0 ? o.alerta_dias.map((n: any) => Number(n)) : [30],
                    }));
                if (novas.length > 0) setObrigacoes(prev => [...prev, ...novas]);
            }
            setIaPreenchido(true);
            toast.success('IA preencheu os campos. Revise e ajuste se necessário.');
        } catch (err) {
            console.error('Erro ao analisar com IA:', err);
            toast.error('Erro ao analisar documento com IA');
        } finally {
            setIaAnalyzing(false);
        }
    };

    const handleSubmit = async () => {
        if (!titulo || !arquivo) return;
        setSaving(true);
        try {
            const formData = new FormData();
            formData.append('titulo', titulo);
            formData.append('arquivo', arquivo);
            if (descricao) formData.append('descricao', descricao);
            if (tipoOperacao) formData.append('tipo_operacao', tipoOperacao);
            if (pastaId) formData.append('pasta_id', pastaId.toString());
            if (riscoAtivo) formData.append('risco_ativo', '1');
            if (riscoTexto) formData.append('risco_texto', riscoTexto);
            if (clausulaSensivel) formData.append('possui_clausula_sensivel', '1');
            if (notasClausula) formData.append('notas_clausula_sensivel', notasClausula);
            if (obrigacoes.length > 0) formData.append('obrigacoes', JSON.stringify(obrigacoes));

            const response = await fetch(`${API_URL}/empresa/documentos`, {
                method: 'POST',
                headers: getAuthHeaders(),
                body: formData,
                redirect: 'error',
            });

            if (response.ok) {
                navigate('/arquivos', { state: { uploadSucesso: true } });
            } else {
                const error = await response.json();
                toast.error(error.message || 'Erro ao fazer upload');
            }
        } catch (error: any) {
            console.error('Erro ao fazer upload:', error);
            if (error.message?.includes('redirect')) {
                toast.error('Sessão expirada. Faça login novamente.');
            } else {
                toast.error('Erro de conexão ao fazer upload');
            }
        } finally {
            setSaving(false);
        }
    };

    const adicionarObrigacao = () => {
        if (!novaObrigacao.descricao) return;
        if (editandoObrigacaoIdx !== null) {
            setObrigacoes(obrigacoes.map((o, i) => i === editandoObrigacaoIdx ? { ...novaObrigacao } : o));
            setEditandoObrigacaoIdx(null);
        } else {
            setObrigacoes([...obrigacoes, { ...novaObrigacao }]);
        }
        setNovaObrigacao({ descricao: '', data_validade: '', alerta_dias: [30] });
        setCustomDiasObg('');
    };

    const editarObrigacao = (idx: number) => {
        const o = obrigacoes[idx];
        if (!o) return;
        setNovaObrigacao({ descricao: o.descricao, data_validade: o.data_validade, alerta_dias: [...o.alerta_dias] });
        setEditandoObrigacaoIdx(idx);
    };

    const cancelarEdicaoObrigacao = () => {
        setEditandoObrigacaoIdx(null);
        setNovaObrigacao({ descricao: '', data_validade: '', alerta_dias: [30] });
        setCustomDiasObg('');
    };

    return (
        <div className="space-y-6">

            {/* HEADER */}
            <PageHeader
                level="section"
                onBack={() => navigate('/arquivos')}
                title="Upload de Documento"
                description="Envie um arquivo PDF ou Word para a base"
            />

            {/* FORM */}
            <Card className="shadow-none">
                <CardContent className="space-y-5 p-8">
                    <div className="space-y-2">
                        <Label htmlFor="titulo">Título *</Label>
                        <Input
                            id="titulo"
                            type="text"
                            value={titulo}
                            onChange={(e) => setTitulo(e.target.value)}
                            placeholder="Nome do documento"
                            autoFocus
                            className="h-11"
                        />
                    </div>

                    <div className="space-y-2">
                        <Label htmlFor="descricao">Descrição</Label>
                        <Textarea
                            id="descricao"
                            value={descricao}
                            onChange={(e) => setDescricao(e.target.value)}
                            placeholder="Resumo do documento"
                            rows={3}
                        />
                    </div>

                    <div className="space-y-2">
                        <Label htmlFor="tipoOperacao">Tipo de operação</Label>
                        <OperacaoCategoriaCombobox
                            id="tipoOperacao"
                            empresaId={empresaAtiva?.id || null}
                            value={tipoOperacao}
                            onChange={setTipoOperacao}
                            selectClassName="flex h-11 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            inputClassName="flex h-11 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            placeholder="Ex: prestação de serviços, locação, compra e venda"
                        />
                    </div>

                    <div className="space-y-2">
                        <Label htmlFor="arquivo">Arquivo *</Label>
                        <input
                            id="arquivo"
                            type="file"
                            accept=".pdf,.doc,.docx"
                            onChange={(e) => handleArquivoChange(e.target.files?.[0] || null)}
                            className="w-full text-sm text-muted-foreground file:mr-4 file:rounded-md file:border-0 file:bg-primary file:px-4 file:py-2 file:text-primary-foreground file:hover:bg-primary/90"
                        />
                        {iaAnalyzing && (
                            <div className="mt-3 flex items-center gap-2 rounded-lg border border-primary/20 bg-primary/5 px-3 py-2 text-sm text-primary">
                                <Loader2 size={16} className="animate-spin" />
                                <span>Analisando com IA... isso pode levar alguns segundos.</span>
                            </div>
                        )}
                        {iaPreenchido && !iaAnalyzing && (
                            <div className="mt-3 flex items-center gap-2 rounded-lg border border-primary/20 bg-primary/5 px-3 py-2 text-sm text-primary">
                                <Sparkles size={16} />
                                <span>Campos preenchidos pela IA. Revise antes de enviar.</span>
                            </div>
                        )}
                        {temIa && arquivo && !iaAnalyzing && !iaPreenchido && (
                            <Button type="button" variant="outline" size="sm" onClick={() => { setIaPromptDismissed(false); setShowIaPrompt(true); }} className="mt-3">
                                <Sparkles size={14} /> Analisar com IA
                            </Button>
                        )}
                    </div>

                    <div className="space-y-2">
                        <Label>Pasta</Label>
                        <Select
                            options={[
                                { value: null, label: 'Sem pasta' },
                                ...pastas.map(p => ({ value: p.id, label: p.nome })),
                            ]}
                            value={pastaId
                                ? { value: pastaId, label: pastas.find(p => p.id === pastaId)?.nome || '' }
                                : { value: null, label: 'Sem pasta' }}
                            onChange={(option) => setPastaId(option?.value || null)}
                            placeholder="Selecione uma pasta..."
                            isClearable
                            classNamePrefix="react-select"
                            styles={{
                                control: (base) => ({
                                    ...base,
                                    borderRadius: '0.5rem',
                                    borderColor: 'var(--border)',
                                    minHeight: '44px',
                                    '&:hover': { borderColor: 'var(--primary)' },
                                }),
                                option: (base, state) => ({
                                    ...base,
                                    backgroundColor: state.isSelected ? 'var(--primary)' : state.isFocused ? 'var(--accent)' : 'var(--card)',
                                    color: state.isSelected ? 'var(--primary-foreground)' : 'var(--foreground)',
                                }),
                            }}
                        />
                    </div>

                    {/* Sugestão de risco pela IA — precisa ser aceita para virar Risco Declarado */}
                    {riscoSugestaoIa && (
                        <div className="flex items-start gap-3 rounded-lg border border-destructive/30 bg-destructive/5 p-4">
                            <ShieldAlert size={18} className="mt-0.5 shrink-0 text-destructive" />
                            <div className="flex-1">
                                <p className="text-sm font-semibold text-destructive">IA identificou um possível risco</p>
                                <p className="mt-0.5 text-xs text-destructive/90">{riscoSugestaoIa}</p>
                            </div>
                            <div className="flex shrink-0 gap-2">
                                <Button type="button" size="sm" variant="destructive" onClick={aceitarRiscoSugerido}>
                                    Aceitar
                                </Button>
                                <Button type="button" size="sm" variant="outline" onClick={() => setRiscoSugestaoIa(null)}>
                                    Ignorar
                                </Button>
                            </div>
                        </div>
                    )}

                    {/* Risco / Atenção Necessária */}
                    <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <label className="flex cursor-pointer items-center gap-3 rounded-lg border border-destructive/30 bg-destructive/5 p-4 transition-colors hover:bg-destructive/10">
                            <input
                                type="checkbox"
                                checked={riscoAtivo}
                                onChange={(e) => setRiscoAtivo(e.target.checked)}
                                className="size-4 rounded border-border text-destructive focus:ring-destructive"
                            />
                            <div>
                                <span className="flex items-center gap-2 text-sm font-semibold text-destructive">
                                    <ShieldAlert size={16} /> Risco Declarado
                                </span>
                                <p className="mt-0.5 text-xs text-destructive/90">Documento com cláusulas de risco</p>
                            </div>
                        </label>
                        <label className="flex cursor-pointer items-center gap-3 rounded-lg border border-warning/30 bg-warning/10 p-4 transition-colors hover:bg-warning/15">
                            <input
                                type="checkbox"
                                checked={clausulaSensivel}
                                onChange={(e) => setClausulaSensivel(e.target.checked)}
                                className="size-4 rounded border-border text-warning focus:ring-warning"
                            />
                            <div>
                                <span className="flex items-center gap-2 text-sm font-semibold text-warning">
                                    <AlertCircle size={16} /> Atenção Necessária
                                </span>
                                <p className="mt-0.5 text-xs text-warning/90">Contém pontos que merecem atenção</p>
                            </div>
                        </label>
                    </div>

                    {riscoAtivo && (
                        <div className="space-y-2">
                            <Label htmlFor="riscoTexto">Descrição do Risco</Label>
                            <Textarea
                                id="riscoTexto"
                                value={riscoTexto}
                                onChange={(e) => setRiscoTexto(e.target.value)}
                                placeholder="Descreva os riscos identificados neste documento..."
                                rows={3}
                            />
                        </div>
                    )}

                    {clausulaSensivel && (
                        <div className="space-y-2">
                            <Label htmlFor="notasClausula">Notas sobre Cláusula Sensível</Label>
                            <Textarea
                                id="notasClausula"
                                value={notasClausula}
                                onChange={(e) => setNotasClausula(e.target.value)}
                                placeholder="Descreva as cláusulas sensíveis..."
                                rows={3}
                            />
                        </div>
                    )}

                    {/* Obrigações */}
                    <div className="rounded-lg border border-border bg-muted/30 p-4">
                        <div className="mb-3 flex items-center justify-between">
                            <span className="flex items-center gap-2 text-sm font-semibold">
                                <Calendar size={16} /> Obrigações e Alertas
                            </span>
                            <span className="text-xs text-muted-foreground">(Opcional)</span>
                        </div>

                        {obrigacoes.length > 0 && (
                            <div className="mb-3 space-y-2">
                                {obrigacoes.map((obg, idx) => (
                                    <div key={idx} className={cn(
                                        'flex items-center justify-between rounded-lg border bg-card p-2 transition-colors',
                                        editandoObrigacaoIdx === idx ? 'border-primary ring-2 ring-primary/20' : 'border-border'
                                    )}>
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-medium">{obg.descricao}</p>
                                            <p className="text-xs text-muted-foreground">
                                                {obg.data_validade ? `Vence: ${new Date(obg.data_validade + 'T00:00:00').toLocaleDateString('pt-BR')}` : 'Sem prazo'} | Alertar: {obg.alerta_dias.join(', ')}d antes
                                            </p>
                                        </div>
                                        <div className="flex items-center gap-1">
                                            <Button type="button" variant="ghost" size="icon" onClick={() => editarObrigacao(idx)} className="size-7 text-primary" aria-label="Editar">
                                                <Pencil size={14} />
                                            </Button>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                className="size-7 text-destructive"
                                                aria-label="Excluir"
                                                onClick={() => {
                                                    if (editandoObrigacaoIdx === idx) cancelarEdicaoObrigacao();
                                                    setObrigacoes(obrigacoes.filter((_, i) => i !== idx));
                                                }}
                                            >
                                                <Trash2 size={14} />
                                            </Button>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}

                        <div className="space-y-2 rounded-lg border border-border bg-card p-3">
                            <div className="grid grid-cols-1 gap-2 md:grid-cols-2">
                                <Input
                                    type="text"
                                    value={novaObrigacao.descricao}
                                    onChange={e => setNovaObrigacao({ ...novaObrigacao, descricao: e.target.value })}
                                    placeholder="Descrição da obrigação"
                                    className="h-9 text-sm"
                                />
                                <Input
                                    type="date"
                                    value={novaObrigacao.data_validade}
                                    onChange={e => setNovaObrigacao({ ...novaObrigacao, data_validade: e.target.value })}
                                    className="h-9 text-sm"
                                />
                            </div>
                            <div className="flex flex-wrap items-center gap-1">
                                {[1, 2, 3, 4, 5, 10, 15, 30, 60, 90].map(dias => (
                                    <button
                                        key={dias}
                                        type="button"
                                        onClick={() => setNovaObrigacao({
                                            ...novaObrigacao,
                                            alerta_dias: novaObrigacao.alerta_dias.includes(dias)
                                                ? novaObrigacao.alerta_dias.filter(d => d !== dias)
                                                : [...novaObrigacao.alerta_dias, dias].sort((a, b) => a - b),
                                        })}
                                        className={cn(
                                            'rounded-full px-2 py-1 text-xs transition-colors',
                                            novaObrigacao.alerta_dias.includes(dias) ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground hover:bg-muted/70'
                                        )}
                                    >
                                        {dias}d
                                    </button>
                                ))}
                                {novaObrigacao.alerta_dias.filter(d => ![1, 2, 3, 4, 5, 10, 15, 30, 60, 90].includes(d)).map(d => (
                                    <button key={`custom-${d}`} type="button"
                                        onClick={() => setNovaObrigacao({ ...novaObrigacao, alerta_dias: novaObrigacao.alerta_dias.filter(x => x !== d) })}
                                        className="flex items-center gap-1 rounded-full bg-primary px-2 py-1 text-xs text-primary-foreground"
                                        title="Remover">
                                        {d}d <Trash2 size={10} />
                                    </button>
                                ))}
                                <div className="flex items-center gap-1 rounded-full border border-border bg-card px-2 py-0.5">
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
                                        className="w-12 bg-transparent text-xs outline-none" />
                                    <button type="button" disabled={!customDiasObg}
                                        onClick={() => {
                                            const n = parseInt(customDiasObg, 10);
                                            if (Number.isFinite(n) && n > 0 && n <= 3650 && !novaObrigacao.alerta_dias.includes(n)) {
                                                setNovaObrigacao({ ...novaObrigacao, alerta_dias: [...novaObrigacao.alerta_dias, n].sort((a, b) => a - b) });
                                            }
                                            setCustomDiasObg('');
                                        }}
                                        className="rounded p-0.5 text-primary hover:bg-muted disabled:opacity-30">
                                        <Plus size={12} />
                                    </button>
                                </div>
                            </div>
                            <div className="flex gap-2">
                                <button
                                    type="button"
                                    onClick={adicionarObrigacao}
                                    disabled={!novaObrigacao.descricao}
                                    className={cn(
                                        'flex flex-1 items-center justify-center gap-1 rounded-lg border border-dashed py-1.5 text-xs font-medium transition-colors disabled:opacity-40',
                                        editandoObrigacaoIdx !== null
                                            ? 'border-primary bg-primary text-primary-foreground hover:bg-primary/90'
                                            : 'border-primary/40 text-primary hover:bg-primary/5'
                                    )}
                                >
                                    {editandoObrigacaoIdx !== null ? (
                                        <><Check size={14} /> Salvar alteração</>
                                    ) : (
                                        <><Plus size={14} /> Adicionar</>
                                    )}
                                </button>
                                {editandoObrigacaoIdx !== null && (
                                    <button
                                        type="button"
                                        onClick={cancelarEdicaoObrigacao}
                                        className="rounded-lg border border-border px-3 py-1.5 text-xs font-medium text-muted-foreground hover:bg-muted"
                                    >
                                        Cancelar
                                    </button>
                                )}
                            </div>
                        </div>
                    </div>
                </CardContent>
            </Card>

            {/* FOOTER */}
            <div className="flex justify-end gap-3">
                <Button variant="ghost" onClick={() => navigate('/arquivos')}>
                    Cancelar
                </Button>
                <Button onClick={handleSubmit} disabled={saving || !titulo || !arquivo}>
                    {saving ? <Loader2 size={16} className="animate-spin" /> : <Upload size={16} />}
                    {saving ? 'Enviando...' : 'Enviar'}
                </Button>
            </div>

            {/* Modal: deseja analisar com IA? */}
            <Dialog open={showIaPrompt} onOpenChange={(open) => { if (!open) { setShowIaPrompt(false); setIaPromptDismissed(true); } }}>
                <DialogContent className="ds">
                    <DialogHeader>
                        <div className="flex items-center gap-3">
                            <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
                                <Sparkles size={20} />
                            </div>
                            <div>
                                <DialogTitle>Analisar com IA?</DialogTitle>
                                <DialogDescription>{arquivo?.name}</DialogDescription>
                            </div>
                        </div>
                    </DialogHeader>
                    <p className="text-sm leading-relaxed text-muted-foreground">
                        A IA pode ler o documento e preencher automaticamente o <strong>título</strong>,
                        <strong> descrição</strong>, <strong>tipo de operação</strong>, marcar
                        <strong> risco declarado</strong> se identificar cláusulas arriscadas e sugerir
                        <strong> obrigações</strong> com prazos. Você poderá revisar tudo antes de enviar.
                    </p>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => { setShowIaPrompt(false); setIaPromptDismissed(true); }}>
                            Não, continuar manualmente
                        </Button>
                        <Button onClick={analisarComIa}>
                            <Sparkles size={16} /> Analisar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
