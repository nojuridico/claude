import React, { useState, useEffect, useRef } from 'react';
import { FileText, Loader2, X, Upload, File, Trash2, User, Building2, Search, ChevronDown, Tag as TagIcon } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Textarea } from '../../components/ui/textarea';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';
import { useTags } from '../hooks/useTags';
import TagsMultiSelect from '../components/TagsMultiSelect';

interface Parte {
    id: number;
    tipo: 'pf' | 'pj';
    nome_fantasia: string | null;
    razao_social: string | null;
    documento: string | null;
}

interface SearchableSelectProps {
    label: string;
    placeholder: string;
    options: Parte[];
    value: number | '';
    onChange: (value: number | '') => void;
    disabledId?: number | '';
    getLabel: (parte: Parte) => string;
}

const SearchableSelect: React.FC<SearchableSelectProps> = ({
    label,
    placeholder,
    options,
    value,
    onChange,
    disabledId,
    getLabel
}) => {
    const [isOpen, setIsOpen] = useState(false);
    const [searchTerm, setSearchTerm] = useState('');
    const containerRef = useRef<HTMLDivElement>(null);
    const inputRef = useRef<HTMLInputElement>(null);

    const selectedOption = options.find(o => o.id === value);

    const filteredOptions = options.filter(parte => {
        const label = getLabel(parte).toLowerCase();
        const doc = parte.documento?.toLowerCase() || '';
        return label.includes(searchTerm.toLowerCase()) || doc.includes(searchTerm.toLowerCase());
    });

    useEffect(() => {
        const handleClickOutside = (event: MouseEvent) => {
            if (containerRef.current && !containerRef.current.contains(event.target as Node)) {
                setIsOpen(false);
                setSearchTerm('');
            }
        };

        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    const handleSelect = (parteId: number) => {
        onChange(parteId);
        setIsOpen(false);
        setSearchTerm('');
    };

    const handleClear = (e: React.MouseEvent) => {
        e.stopPropagation();
        onChange('');
        setSearchTerm('');
    };

    return (
        <div ref={containerRef} className="relative space-y-2">
            <Label>{label}</Label>
            <div
                onClick={() => {
                    setIsOpen(!isOpen);
                    if (!isOpen) {
                        setTimeout(() => inputRef.current?.focus(), 0);
                    }
                }}
                className={cn(
                    'flex h-11 w-full cursor-pointer items-center gap-2 rounded-md border bg-card px-3 text-sm transition-all',
                    isOpen ? 'border-ring ring-[3px] ring-ring/50' : 'border-input hover:border-muted-foreground/40'
                )}
            >
                {selectedOption ? (
                    <>
                        <span className="shrink-0 text-muted-foreground">
                            {selectedOption.tipo === 'pf' ? <User size={16} /> : <Building2 size={16} />}
                        </span>
                        <span className="flex-1 truncate">{getLabel(selectedOption)}</span>
                        <button onClick={handleClear} className="rounded-full p-1 hover:bg-muted">
                            <X size={14} className="text-muted-foreground" />
                        </button>
                    </>
                ) : (
                    <>
                        <Search size={16} className="text-muted-foreground" />
                        <span className="flex-1 text-muted-foreground">{placeholder}</span>
                        <ChevronDown size={16} className={cn('text-muted-foreground transition-transform', isOpen && 'rotate-180')} />
                    </>
                )}
            </div>

            {isOpen && (
                <div className="absolute z-50 mt-1 max-h-64 w-full overflow-hidden rounded-lg border border-border bg-card shadow-lg">
                    <div className="border-b border-border p-2">
                        <div className="relative">
                            <Search size={16} className="absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                            <input
                                ref={inputRef}
                                type="text"
                                value={searchTerm}
                                onChange={e => setSearchTerm(e.target.value)}
                                placeholder="Buscar por nome ou documento..."
                                className="w-full rounded-md border border-input bg-transparent py-2 pl-9 pr-3 text-sm outline-none focus:border-ring focus:ring-[3px] focus:ring-ring/50"
                            />
                        </div>
                    </div>
                    <div className="max-h-48 overflow-y-auto">
                        {filteredOptions.length === 0 ? (
                            <div className="p-4 text-center text-sm text-muted-foreground">
                                Nenhuma parte encontrada
                            </div>
                        ) : (
                            filteredOptions.map(parte => {
                                const isDisabled = parte.id === disabledId;
                                return (
                                    <button
                                        key={parte.id}
                                        onClick={() => !isDisabled && handleSelect(parte.id)}
                                        disabled={isDisabled}
                                        className={cn(
                                            'flex w-full items-center gap-3 px-4 py-3 text-left transition-colors',
                                            isDisabled
                                                ? 'cursor-not-allowed bg-muted/50 text-muted-foreground'
                                                : parte.id === value
                                                    ? 'bg-primary/10 text-primary'
                                                    : 'hover:bg-muted'
                                        )}
                                    >
                                        {parte.tipo === 'pf' ? (
                                            <User size={18} className={isDisabled ? 'text-muted-foreground/50' : 'text-muted-foreground'} />
                                        ) : (
                                            <Building2 size={18} className={isDisabled ? 'text-muted-foreground/50' : 'text-muted-foreground'} />
                                        )}
                                        <div className="min-w-0 flex-1">
                                            <p className={cn('truncate text-sm font-medium', isDisabled ? 'text-muted-foreground' : 'text-foreground')}>
                                                {parte.nome_fantasia || parte.razao_social}
                                            </p>
                                            {parte.documento && (
                                                <p className={cn('truncate text-xs', isDisabled ? 'text-muted-foreground/70' : 'text-muted-foreground')}>
                                                    {parte.documento}
                                                </p>
                                            )}
                                        </div>
                                        {isDisabled && (
                                            <span className="text-xs italic text-muted-foreground">Já selecionado</span>
                                        )}
                                    </button>
                                );
                            })
                        )}
                    </div>
                </div>
            )}
        </div>
    );
};

interface ProcuracaoFormPageProps {
    procuracaoId?: number | null;
    onVoltar: () => void;
    onSalvar: () => void;
    onCriar?: (procuracaoId: number) => void;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const ProcuracaoFormPage: React.FC<ProcuracaoFormPageProps> = ({ procuracaoId, onVoltar, onSalvar, onCriar }) => {
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [partes, setPartes] = useState<Parte[]>([]);
    const [uploadingAnexo, setUploadingAnexo] = useState(false);

    // Form states
    const [formOutorganteId, setFormOutorganteId] = useState<number | ''>('');
    const [formOutorgadoId, setFormOutorgadoId] = useState<number | ''>('');
    const [formPoderesOutorgados, setFormPoderesOutorgados] = useState('');
    const [formDataEmissao, setFormDataEmissao] = useState('');
    const [formDataValidade, setFormDataValidade] = useState('');
    const [formRisco, setFormRisco] = useState<'baixo' | 'medio' | 'alto'>('baixo');
    const [formAtivo, setFormAtivo] = useState(true);
    const [formAnexo, setFormAnexo] = useState('');
    const [formEmUso, setFormEmUso] = useState(false);
    const [formCodigoControle, setFormCodigoControle] = useState('');
    // Ajustes 09/26 (prioridade especial): tags da procuração. Só pode
    // vincular DEPOIS de salvar (o endpoint de vínculo exige um id
    // existente) — mesmo impedimento do anexo, "Salve a procuração primeiro".
    const [formTagIds, setFormTagIds] = useState<number[]>([]);
    const [salvandoTags, setSalvandoTags] = useState(false);

    // File input ref
    const fileInputRef = useRef<HTMLInputElement>(null);

    const empresaId: number | null = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}')?.id || null;
    const { tags: catalogoTags, criarTag: criarTagCatalogo, vincularTags } = useTags(empresaId);

    const getToken = () => localStorage.getItem('empresa_token');

    useEffect(() => {
        const init = async () => {
            await carregarPartes();
            if (procuracaoId) {
                await carregarProcuracao();
            }
            setLoading(false);
        };
        init();
    }, [procuracaoId]);

    const carregarPartes = async () => {
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/partes?empresa_id=${empresaAtiva.id}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setPartes(data.filter((p: Parte & { ativo: boolean }) => p.ativo));
            }
        } catch (error) {
            console.error('Erro ao carregar partes:', error);
        }
    };

    const carregarProcuracao = async () => {
        try {
            const response = await fetch(`${API_URL}/empresa/procuracoes/${procuracaoId}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setFormOutorganteId(data.parte_outorgante_id);
                setFormOutorgadoId(data.parte_outorgado_id);
                setFormPoderesOutorgados(data.poderes_outorgados || '');
                setFormDataEmissao(data.data_emissao ? data.data_emissao.split('T')[0] : '');
                setFormDataValidade(data.data_validade ? data.data_validade.split('T')[0] : '');
                setFormRisco(data.risco);
                setFormAtivo(data.ativo);
                setFormAnexo(data.anexo || '');
                setFormEmUso(data.em_uso || false);
                setFormCodigoControle(data.codigo_controle || '');
                setFormTagIds((data.tags || []).map((t: { id: number }) => t.id));
            } else {
                toast.error('Erro ao carregar procuração');
            }
        } catch (error) {
            console.error('Erro ao carregar procuração:', error);
            toast.error('Erro ao carregar procuração');
        }
    };

    const handleSave = async () => {
        if (!formOutorganteId || !formOutorgadoId) {
            toast.error('Selecione o outorgante e outorgado');
            return;
        }

        if (formOutorganteId === formOutorgadoId) {
            toast.error('Outorgante e outorgado devem ser diferentes');
            return;
        }

        setSaving(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const url = procuracaoId
                ? `${API_URL}/empresa/procuracoes/${procuracaoId}`
                : `${API_URL}/empresa/procuracoes`;

            const body = {
                parte_outorgante_id: formOutorganteId,
                parte_outorgado_id: formOutorgadoId,
                poderes_outorgados: formPoderesOutorgados || null,
                data_emissao: formDataEmissao || null,
                data_validade: formDataValidade || null,
                risco: formRisco,
                ativo: formAtivo,
                em_uso: formEmUso,
                empresa_id: empresaAtiva.id,
            };

            const response = await fetch(url, {
                method: procuracaoId ? 'PUT' : 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify(body),
            });

            const data = await response.json();

            if (response.ok) {
                toast.success(data.message || (procuracaoId ? 'Procuração atualizada!' : 'Procuração criada!'));
                setTimeout(() => {
                    if (!procuracaoId && data.procuracao?.id && onCriar) {
                        // Após criar, redirecionar para edição para poder anexar
                        onCriar(data.procuracao.id);
                    } else {
                        onSalvar();
                    }
                }, 1000);
            } else {
                toast.error(data.message || 'Erro ao salvar procuração');
            }
        } catch (error) {
            console.error('Erro ao salvar procuração:', error);
            toast.error('Erro de conexão');
        } finally {
            setSaving(false);
        }
    };

    const handleFileUpload = async (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file || !procuracaoId) {
            if (!procuracaoId) {
                toast.error('Salve a procuração antes de enviar o anexo');
            }
            return;
        }

        if (file.size > 100 * 1024 * 1024) {
            toast.error('Arquivo muito grande. Máximo: 100MB');
            return;
        }

        const allowedTypes = ['application/pdf', 'image/jpeg', 'image/png', 'image/jpg'];
        if (!allowedTypes.includes(file.type)) {
            toast.error('Tipo de arquivo inválido. Use PDF, JPG ou PNG');
            return;
        }

        setUploadingAnexo(true);

        try {
            const formData = new FormData();
            formData.append('arquivo', file);

            const response = await fetch(`${API_URL}/empresa/procuracoes/${procuracaoId}/upload-anexo`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                },
                body: formData,
            });

            const data = await response.json();

            if (response.ok) {
                setFormAnexo(data.url);
                toast.success('Anexo enviado com sucesso!');
            } else {
                toast.error(data.message || 'Erro ao enviar anexo');
            }
        } catch (error) {
            console.error('Erro ao enviar anexo:', error);
            toast.error('Erro ao enviar anexo');
        } finally {
            setUploadingAnexo(false);
            if (fileInputRef.current) {
                fileInputRef.current.value = '';
            }
        }
    };

    const handleRemoveAnexo = async () => {
        if (!procuracaoId) return;

        try {
            const response = await fetch(`${API_URL}/empresa/procuracoes/${procuracaoId}/remove-anexo`, {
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

    const handleDownloadAnexo = async () => {
        if (!procuracaoId || !formAnexo) return;

        try {
            const response = await fetch(`${API_URL}/empresa/procuracoes/${procuracaoId}/download-anexo`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                },
            });

            if (!response.ok) {
                const data = await response.json();
                toast.error(data.message || 'Erro ao baixar anexo');
                return;
            }

            const blob = await response.blob();
            const contentDisposition = response.headers.get('content-disposition');
            let filename = 'anexo_procuracao.pdf';
            if (contentDisposition) {
                const match = contentDisposition.match(/filename="?([^";\s]+)"?/);
                if (match) filename = match[1];
            }

            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = filename;
            document.body.appendChild(a);
            a.click();
            window.URL.revokeObjectURL(url);
            document.body.removeChild(a);
        } catch (error) {
            console.error('Erro ao baixar anexo:', error);
            toast.error('Erro ao baixar anexo');
        }
    };

    const getParteLabel = (parte: Parte) => {
        const nome = parte.nome_fantasia || parte.razao_social || '';
        const doc = parte.documento || '';
        return `${nome}${doc ? ` (${doc})` : ''}`;
    };

    // Ajustes 09/26 (prioridade especial): tags salvam na hora (igual ao
    // anexo, sem botão "Salvar" próprio) — só é possível depois que a
    // procuração já existe, por isso o campo fica desabilitado até lá.
    const handleChangeTags = async (ids: number[]) => {
        if (!procuracaoId) return;
        const anterior = formTagIds;
        setFormTagIds(ids);
        setSalvandoTags(true);
        try {
            const resultado = await vincularTags('procuracao', procuracaoId, ids);
            if (!resultado.tags) {
                toast.error(resultado.mensagemErro || 'Erro ao salvar tags');
                setFormTagIds(anterior);
            }
        } finally {
            setSalvandoTags(false);
        }
    };

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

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
                title={procuracaoId ? 'Editar Procuração' : 'Nova Procuração'}
                description={procuracaoId ? 'Atualize as informações' : 'Cadastre uma nova procuração'}
            />

            {/* Form */}
            <div className="overflow-hidden rounded-lg border border-border bg-card shadow-sm">
                <div className="space-y-6 p-6">
                    {/* Código de Controle */}
                    {procuracaoId && formCodigoControle && (
                        <div className="flex items-center gap-3 rounded-lg border border-primary/20 bg-primary/5 p-4">
                            <div className="rounded-lg bg-primary/15 p-2">
                                <FileText size={18} className="text-primary" />
                            </div>
                            <div>
                                <p className="text-xs font-medium text-muted-foreground">Código de Controle</p>
                                <p className="text-lg font-semibold tracking-wider text-primary">{formCodigoControle}</p>
                            </div>
                        </div>
                    )}
                    {/* Partes */}
                    <div className="grid gap-4 md:grid-cols-2">
                        <SearchableSelect
                            label="Outorgante (Quem dá a procuração) *"
                            placeholder="Buscar outorgante..."
                            options={partes}
                            value={formOutorganteId}
                            onChange={setFormOutorganteId}
                            disabledId={formOutorgadoId}
                            getLabel={getParteLabel}
                        />
                        <SearchableSelect
                            label="Outorgado (Quem recebe a procuração) *"
                            placeholder="Buscar outorgado..."
                            options={partes}
                            value={formOutorgadoId}
                            onChange={setFormOutorgadoId}
                            disabledId={formOutorganteId}
                            getLabel={getParteLabel}
                        />
                    </div>

                    {/* Datas e Risco */}
                    <div className="grid gap-4 md:grid-cols-3">
                        <div className="space-y-2">
                            <Label>Data de Emissão</Label>
                            <Input
                                type="date"
                                value={formDataEmissao}
                                onChange={e => setFormDataEmissao(e.target.value)}
                                className="h-11"
                            />
                        </div>
                        <div className="space-y-2">
                            <Label>Data de Validade</Label>
                            <Input
                                type="date"
                                value={formDataValidade}
                                onChange={e => setFormDataValidade(e.target.value)}
                                min={formDataEmissao}
                                className="h-11"
                            />
                        </div>
                        <div className="space-y-2">
                            <Label>Nível de Risco *</Label>
                            <div className="flex gap-2">
                                <button
                                    type="button"
                                    onClick={() => setFormRisco('baixo')}
                                    className={cn(
                                        'flex-1 rounded-md py-2.5 text-sm font-semibold transition-all',
                                        formRisco === 'baixo' ? 'bg-success text-success-foreground' : 'bg-muted text-muted-foreground hover:bg-muted/70'
                                    )}
                                >
                                    Baixo
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setFormRisco('medio')}
                                    className={cn(
                                        'flex-1 rounded-md py-2.5 text-sm font-semibold transition-all',
                                        formRisco === 'medio' ? 'bg-warning text-warning-foreground' : 'bg-muted text-muted-foreground hover:bg-muted/70'
                                    )}
                                >
                                    Médio
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setFormRisco('alto')}
                                    className={cn(
                                        'flex-1 rounded-md py-2.5 text-sm font-semibold transition-all',
                                        formRisco === 'alto' ? 'bg-destructive text-white' : 'bg-muted text-muted-foreground hover:bg-muted/70'
                                    )}
                                >
                                    Alto
                                </button>
                            </div>
                        </div>
                    </div>

                    {/* Poderes Outorgados */}
                    <div className="space-y-2">
                        <Label>Poderes Outorgados</Label>
                        <Textarea
                            value={formPoderesOutorgados}
                            onChange={e => setFormPoderesOutorgados(e.target.value)}
                            rows={5}
                            placeholder="Descreva os poderes concedidos na procuração..."
                        />
                    </div>

                    {/* Anexo */}
                    <div className="rounded-lg border border-border bg-muted/30 p-4">
                        <Label className="mb-3 block">Anexo da Procuração</Label>

                        {formAnexo ? (
                            <div className="flex items-center gap-3">
                                <div className="flex flex-1 items-center gap-2 rounded-md border border-border bg-card px-4 py-3">
                                    <File size={18} className="text-primary" />
                                    <span className="flex-1 truncate text-sm text-muted-foreground">Documento anexado</span>
                                    <button
                                        type="button"
                                        onClick={handleDownloadAnexo}
                                        className="flex items-center gap-1 text-sm font-medium text-primary hover:underline"
                                    >
                                        <Upload size={14} className="rotate-180" />
                                        Baixar
                                    </button>
                                </div>
                                <button
                                    type="button"
                                    onClick={handleRemoveAnexo}
                                    className="rounded-md p-2 text-destructive transition-colors hover:bg-destructive/10"
                                    title="Remover anexo"
                                >
                                    <Trash2 size={18} />
                                </button>
                            </div>
                        ) : (
                            <button
                                type="button"
                                onClick={() => fileInputRef.current?.click()}
                                disabled={!procuracaoId || uploadingAnexo}
                                className="flex w-full items-center justify-center gap-2 rounded-lg border-2 border-dashed border-border px-4 py-4 text-muted-foreground transition-all hover:border-primary hover:bg-primary/5 hover:text-primary disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                {uploadingAnexo ? (
                                    <Loader2 size={20} className="animate-spin" />
                                ) : (
                                    <Upload size={20} />
                                )}
                                <span className="text-sm font-medium">
                                    {!procuracaoId ? 'Salve a procuração primeiro' : 'Clique para enviar (PDF, JPG, PNG)'}
                                </span>
                            </button>
                        )}
                    </div>

                    {/* Tags (Ajustes 09/26, prioridade especial) */}
                    <div className="space-y-2">
                        <Label className="flex items-center gap-2">
                            <TagIcon size={14} />
                            Tags
                            {salvandoTags && <Loader2 size={12} className="animate-spin text-muted-foreground" />}
                        </Label>
                        {procuracaoId ? (
                            <TagsMultiSelect
                                tags={catalogoTags}
                                selectedIds={formTagIds}
                                onChange={handleChangeTags}
                                onCreateTag={async (nome, cor) => (await criarTagCatalogo(nome, cor)).tag}
                                placeholder="Nenhuma tag selecionada"
                            />
                        ) : (
                            <p className="rounded-lg border-2 border-dashed border-border px-4 py-3 text-sm text-muted-foreground">
                                Salve a procuração primeiro para adicionar tags
                            </p>
                        )}
                    </div>

                    {/* Ativo & Em Uso */}
                    <div className="flex items-center gap-8">
                        <label className="flex items-center gap-2.5 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={formAtivo}
                                onChange={e => setFormAtivo(e.target.checked)}
                                className="size-4 rounded border-input text-primary focus:ring-ring"
                            />
                            <span className="text-sm font-medium">Procuração ativa</span>
                        </label>
                        <label className="flex items-center gap-2.5 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={formEmUso}
                                onChange={e => setFormEmUso(e.target.checked)}
                                className="size-4 rounded border-input text-primary focus:ring-ring"
                            />
                            <div className="flex items-center gap-2">
                                <span className="text-sm font-medium">Em uso</span>
                                <span className="text-xs text-muted-foreground">(indica se a procuração está sendo utilizada ativamente)</span>
                            </div>
                        </label>
                    </div>
                </div>

                {/* Footer */}
                <div className="flex justify-end gap-3 border-t border-border bg-muted/30 px-6 py-4">
                    <Button variant="outline" onClick={onVoltar}>
                        Cancelar
                    </Button>
                    <Button onClick={handleSave} disabled={saving || !formOutorganteId || !formOutorgadoId}>
                        {saving && <Loader2 size={16} className="animate-spin" />}
                        {procuracaoId ? 'Salvar Alterações' : 'Criar Procuração'}
                    </Button>
                </div>
            </div>
        </div>
    );
};

export default ProcuracaoFormPage;
