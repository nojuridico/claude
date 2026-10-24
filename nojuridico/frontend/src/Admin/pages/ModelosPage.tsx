import React, { useState, useEffect, useRef } from 'react';
import { Plus, Pencil, Trash2, Search, Loader2, FileText, Send, Building2, X, Check, RefreshCw, Eye, AlertCircle } from 'lucide-react';
import { modeloAdminService, empresaService } from '../services/api';
import { useToast } from '../components/ToastProvider';
import DocumentViewer from '../../Empresa/components/DocumentViewer';
import { Card } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';
import { validarServidorOnlyOffice } from '../../lib/onlyofficeGuard';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

declare global {
    interface Window {
        DocsAPI?: any;
    }
}

interface Modelo {
    id: number;
    nome: string;
    categoria: string | null;
    descricao: string | null;
    versao: string;
    ativo: boolean;
    tipo_template: 'docx' | 'html';
    copias_count?: number;
    criado_por?: { name: string } | null;
    created_at: string;
}

interface Empresa {
    id: number;
    nome_fantasia?: string | null;
    razao_social?: string | null;
}

interface ModelosPageProps {
    onEdit: (id: number) => void;
    onNew: () => void;
}

const inputClassName = 'h-11 rounded-md border border-input bg-transparent px-3 text-sm outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const ModelosPage: React.FC<ModelosPageProps> = ({ onEdit, onNew }) => {
    const toast = useToast();
    const [modelos, setModelos] = useState<Modelo[]>([]);
    const [loading, setLoading] = useState(true);
    const [search, setSearch] = useState('');
    const [categoriaFiltro, setCategoriaFiltro] = useState('');
    const [categorias, setCategorias] = useState<string[]>([]);
    const [deleteId, setDeleteId] = useState<number | null>(null);

    // Preview (HTML)
    const [showPreview, setShowPreview] = useState(false);
    const [previewHtml, setPreviewHtml] = useState('');
    const [previewTitle, setPreviewTitle] = useState('');
    const [previewLoadingId, setPreviewLoadingId] = useState<number | null>(null);

    // Preview (DOCX) via OnlyOffice, somente leitura
    const [previewOnlyOfficeId, setPreviewOnlyOfficeId] = useState<number | null>(null);
    const [onlyofficeLoading, setOnlyofficeLoading] = useState(false);
    const [onlyofficeErro, setOnlyofficeErro] = useState<string | null>(null);
    // S22: incrementado pelo botão "Tentar novamente" do painel de erro,
    // pra forçar o efeito abaixo a rodar de novo.
    const [onlyofficeRetryKey, setOnlyofficeRetryKey] = useState(0);
    const [onlyofficeTitulo, setOnlyofficeTitulo] = useState('');
    const onlyofficeInstanceRef = useRef<any>(null);
    const onlyofficeScriptRef = useRef<HTMLScriptElement | null>(null);

    // Selecao em massa
    const [selectedIds, setSelectedIds] = useState<number[]>([]);

    // Modal envio (suporta envio unico ou em massa)
    const [enviarModelos, setEnviarModelos] = useState<Modelo[]>([]);
    const [empresas, setEmpresas] = useState<Empresa[]>([]);
    const [empresasJaTem, setEmpresasJaTem] = useState<number[]>([]);
    const [empresasSelecionadas, setEmpresasSelecionadas] = useState<number[]>([]);
    const [searchEmpresa, setSearchEmpresa] = useState('');
    const [enviando, setEnviando] = useState(false);
    const [carregandoEmpresas, setCarregandoEmpresas] = useState(false);

    const isBulk = enviarModelos.length > 1;

    useEffect(() => {
        loadModelos();
    }, [search, categoriaFiltro]);

    useEffect(() => {
        loadCategorias();
    }, []);

    const loadModelos = async () => {
        try {
            const params: Record<string, any> = {};
            if (search) params.search = search;
            if (categoriaFiltro) params.categoria = categoriaFiltro;
            const response = await modeloAdminService.list(params);
            setModelos(response.data);
        } catch (error) {
            toast.error('Erro ao carregar', 'Não foi possível carregar os modelos');
        } finally {
            setLoading(false);
        }
    };

    const loadCategorias = async () => {
        try {
            const response = await modeloAdminService.categorias();
            setCategorias(response.data || []);
        } catch (e) {
            // silencioso
        }
    };

    const handlePreview = async (m: Modelo) => {
        if (m.tipo_template !== 'html') {
            setOnlyofficeTitulo(m.nome);
            setPreviewOnlyOfficeId(m.id);
            return;
        }
        setPreviewLoadingId(m.id);
        try {
            const r = await modeloAdminService.get(m.id);
            const html = r.data?.conteudo_html || '';
            if (!html.trim()) {
                toast.error('Preview', 'Este modelo HTML nao tem conteudo cadastrado');
                return;
            }
            setPreviewHtml(html);
            setPreviewTitle(m.nome);
            setShowPreview(true);
        } catch (error: any) {
            toast.error('Preview', error.response?.data?.message || 'Nao foi possivel carregar o documento');
        } finally {
            setPreviewLoadingId(null);
        }
    };

    const fecharPreviewOnlyOffice = () => {
        setPreviewOnlyOfficeId(null);
        setOnlyofficeErro(null);
        onlyofficeInstanceRef.current?.destroyEditor?.();
        onlyofficeInstanceRef.current = null;
        if (onlyofficeScriptRef.current) {
            document.head.removeChild(onlyofficeScriptRef.current);
            onlyofficeScriptRef.current = null;
        }
    };

    const carregarScriptOnlyOffice = (src: string): Promise<void> => {
        return new Promise((resolve, reject) => {
            if (document.querySelector(`script[src="${src}"]`)) { resolve(); return; }
            const script = document.createElement('script');
            script.src = src;
            script.async = true;
            script.onload = () => resolve();
            script.onerror = () => reject(new Error(`Não foi possível carregar o OnlyOffice de: ${src}`));
            document.head.appendChild(script);
            onlyofficeScriptRef.current = script;
        });
    };

    useEffect(() => {
        if (!previewOnlyOfficeId) return;

        let cancelado = false;
        const init = async () => {
            setOnlyofficeLoading(true);
            setOnlyofficeErro(null);
            try {
                const res = await fetch(`${API_URL}/admin/modelos/${previewOnlyOfficeId}/onlyoffice-config`, {
                    headers: {
                        'Authorization': `Bearer ${localStorage.getItem('admin_token')}`,
                        'Accept': 'application/json',
                    },
                });
                if (!res.ok) {
                    const data = await res.json().catch(() => ({}));
                    throw new Error(data.message || `Erro ao carregar o preview (HTTP ${res.status})`);
                }
                const { config, serverUrl } = await res.json();
                if (cancelado) return;

                // S22: barra a URL do editor apontando pra própria origem do
                // app — é o que causa o iframe recursivo (SPA dentro do preview).
                const erroServidor = validarServidorOnlyOffice(serverUrl);
                if (erroServidor) throw new Error(erroServidor);

                await carregarScriptOnlyOffice(`${serverUrl}/web-apps/apps/api/documents/api.js`);
                if (cancelado) return;
                if (!window.DocsAPI) throw new Error('OnlyOffice não disponível em: ' + serverUrl);

                onlyofficeInstanceRef.current = new window.DocsAPI.DocEditor('admin-modelo-onlyoffice-preview', config);
                setOnlyofficeLoading(false);
            } catch (err: any) {
                if (!cancelado) {
                    setOnlyofficeErro(err.message || 'Erro ao inicializar o preview');
                    setOnlyofficeLoading(false);
                }
            }
        };
        init();

        return () => {
            cancelado = true;
            onlyofficeInstanceRef.current?.destroyEditor?.();
            onlyofficeInstanceRef.current = null;
            if (onlyofficeScriptRef.current) {
                document.head.removeChild(onlyofficeScriptRef.current);
                onlyofficeScriptRef.current = null;
            }
        };
    }, [previewOnlyOfficeId, onlyofficeRetryKey]);

    const handleDelete = async () => {
        if (!deleteId) return;
        try {
            await modeloAdminService.delete(deleteId);
            toast.success('Excluído', 'Modelo removido com sucesso');
            loadModelos();
        } catch (error: any) {
            toast.error('Erro', error.response?.data?.message || 'Erro ao excluir modelo');
        }
        setDeleteId(null);
    };

    const abrirEnvio = async (modelos: Modelo[]) => {
        if (modelos.length === 0) return;
        setEnviarModelos(modelos);
        setEmpresasSelecionadas([]);
        setSearchEmpresa('');
        setCarregandoEmpresas(true);
        try {
            const respEmpresas = await empresaService.list({ per_page: 1000 });
            const lista = respEmpresas.data.data || respEmpresas.data;
            setEmpresas(Array.isArray(lista) ? lista : []);

            // "Ja tem" so faz sentido pra envio unico (intersecao seria confusa em bulk)
            if (modelos.length === 1) {
                const respCopias = await modeloAdminService.copiasEmpresas(modelos[0].id);
                const idsJaTem = (respCopias.data || []).map((c: any) => c.empresa_id);
                setEmpresasJaTem(idsJaTem);
            } else {
                setEmpresasJaTem([]);
            }
        } catch (e) {
            toast.error('Erro', 'Não foi possível carregar empresas');
        } finally {
            setCarregandoEmpresas(false);
        }
    };

    const fecharEnvio = () => {
        setEnviarModelos([]);
        setEmpresas([]);
        setEmpresasJaTem([]);
        setEmpresasSelecionadas([]);
    };

    const enviar = async () => {
        if (enviarModelos.length === 0 || empresasSelecionadas.length === 0) return;
        setEnviando(true);
        try {
            const results = await Promise.allSettled(
                enviarModelos.map(m => modeloAdminService.enviarParaEmpresas(m.id, empresasSelecionadas))
            );
            const okCount = results.filter(r => r.status === 'fulfilled').length;
            const failCount = results.length - okCount;
            if (okCount > 0 && failCount === 0) {
                toast.success('Enviado', `${okCount} modelo(s) enviado(s) para ${empresasSelecionadas.length} empresa(s)`);
            } else if (okCount > 0) {
                toast.warning('Parcial', `${okCount} enviado(s), ${failCount} falharam`);
            } else {
                toast.error('Erro', 'Falha ao enviar modelos');
            }
            fecharEnvio();
            setSelectedIds([]);
            loadModelos();
        } catch (error: any) {
            toast.error('Erro', error.response?.data?.message || 'Erro ao enviar modelos');
        } finally {
            setEnviando(false);
        }
    };

    const propagar = async () => {
        if (enviarModelos.length !== 1) return;
        const modelo = enviarModelos[0];
        if (!confirm(`Atualizar todas as ${empresasJaTem.length} empresas que já usam este modelo? Os dados/arquivo das cópias serão sobrescritos.`)) return;
        setEnviando(true);
        try {
            const resp = await modeloAdminService.propagarAtualizacao(modelo.id);
            toast.success('Atualizado', resp.data.message || 'Cópias atualizadas');
            fecharEnvio();
            loadModelos();
        } catch (error: any) {
            toast.error('Erro', error.response?.data?.message || 'Erro ao propagar atualização');
        } finally {
            setEnviando(false);
        }
    };

    const toggleSelected = (id: number) => {
        setSelectedIds(prev => prev.includes(id) ? prev.filter(x => x !== id) : [...prev, id]);
    };

    const toggleSelecionarTodos = () => {
        if (selectedIds.length === modelos.length) {
            setSelectedIds([]);
        } else {
            setSelectedIds(modelos.map(m => m.id));
        }
    };

    const enviarSelecionados = () => {
        const sel = modelos.filter(m => selectedIds.includes(m.id));
        if (sel.length > 0) abrirEnvio(sel);
    };

    const empresasFiltradas = empresas.filter(e => {
        if (!searchEmpresa) return true;
        const s = searchEmpresa.toLowerCase();
        return (e.nome_fantasia || '').toLowerCase().includes(s) || (e.razao_social || '').toLowerCase().includes(s);
    });

    const toggleEmpresa = (id: number) => {
        if (empresasJaTem.includes(id)) return;
        setEmpresasSelecionadas(prev => prev.includes(id) ? prev.filter(x => x !== id) : [...prev, id]);
    };

    const selecionarTodasDisponiveis = () => {
        const disponiveis = empresasFiltradas
            .filter(e => !empresasJaTem.includes(e.id))
            .map(e => e.id);
        setEmpresasSelecionadas(disponiveis);
    };

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <div className="text-center">
                    <Loader2 size={32} className="mx-auto mb-4 animate-spin text-muted-foreground" />
                    <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Carregando...</p>
                </div>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                title="Modelos de Documentos"
                description="Cadastre modelos por categoria e distribua para empresas"
                actions={
                    <Button onClick={onNew}>
                        <Plus className="mr-2 size-4" />
                        Novo Modelo
                    </Button>
                }
            />

            {/* Filtros */}
            <Card className="shadow-none">
                <div className="grid gap-3 p-4 md:grid-cols-2">
                    <div className="flex items-center gap-2 rounded-md border border-input px-3">
                        <Search size={16} className="shrink-0 text-muted-foreground" />
                        <input
                            type="text"
                            placeholder="Pesquisar por nome, descrição ou categoria..."
                            className="h-11 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                        />
                    </div>
                    <select
                        value={categoriaFiltro}
                        onChange={e => setCategoriaFiltro(e.target.value)}
                        className={inputClassName}
                    >
                        <option value="">Todas as categorias</option>
                        {categorias.map(c => (
                            <option key={c} value={c}>{c}</option>
                        ))}
                    </select>
                </div>
            </Card>

            {/* Barra de selecao em massa */}
            {selectedIds.length > 0 && (
                <div className="sticky top-2 z-10 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-primary p-3 text-primary-foreground shadow-lg">
                    <div className="flex items-center gap-3">
                        <span className="text-sm font-semibold">{selectedIds.length} modelo(s) selecionado(s)</span>
                        <button
                            onClick={toggleSelecionarTodos}
                            className="text-[10px] font-bold uppercase tracking-widest text-primary-foreground/80 hover:text-primary-foreground"
                        >
                            {selectedIds.length === modelos.length ? 'Desmarcar todos' : 'Selecionar todos'}
                        </button>
                    </div>
                    <div className="flex items-center gap-2">
                        <button
                            onClick={() => setSelectedIds([])}
                            className="rounded-lg px-3 py-2 text-[10px] font-bold uppercase tracking-widest text-primary-foreground/80 hover:bg-white/10 hover:text-primary-foreground"
                        >
                            Cancelar
                        </button>
                        <Button size="sm" variant="secondary" onClick={enviarSelecionados}>
                            <Send size={14} className="mr-2" /> Enviar para empresas
                        </Button>
                    </div>
                </div>
            )}

            {/* Lista */}
            <Card className="shadow-none overflow-hidden py-0">
                {modelos.length === 0 ? (
                    <div className="p-12 text-center">
                        <FileText size={48} className="mx-auto mb-4 text-muted-foreground/40" />
                        <p className="text-sm text-muted-foreground">Nenhum modelo cadastrado</p>
                    </div>
                ) : (
                    <div className="divide-y divide-border">
                        {modelos.map((m) => (
                            <div key={m.id} className={cn('p-4 transition-colors hover:bg-muted/30', selectedIds.includes(m.id) && 'bg-primary/5')}>
                                <div className="flex items-center justify-between gap-4">
                                    <div className="flex min-w-0 flex-1 items-center gap-4">
                                        <button
                                            type="button"
                                            onClick={() => toggleSelected(m.id)}
                                            className={cn(
                                                'flex size-5 shrink-0 items-center justify-center rounded border-2 transition-colors',
                                                selectedIds.includes(m.id) ? 'border-primary bg-primary' : 'border-border hover:border-primary/50'
                                            )}
                                            title={selectedIds.includes(m.id) ? 'Desmarcar' : 'Marcar'}
                                        >
                                            {selectedIds.includes(m.id) && <Check size={14} className="text-primary-foreground" />}
                                        </button>
                                        <div className={cn('flex size-11 shrink-0 items-center justify-center rounded-xl', m.ativo ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground')}>
                                            <FileText size={20} />
                                        </div>
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <p className="truncate text-sm font-semibold">{m.nome}</p>
                                                {m.categoria && (
                                                    <Badge variant="outline" className="border-transparent bg-primary/10 text-[10px] text-primary">
                                                        {m.categoria}
                                                    </Badge>
                                                )}
                                                <Badge variant="outline" className={cn('text-[10px]', m.ativo ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : '')}>
                                                    {m.ativo ? 'Ativo' : 'Inativo'}
                                                </Badge>
                                                <Badge variant="outline" className="text-[10px]">v{m.versao}</Badge>
                                                {(m.copias_count ?? 0) > 0 && (
                                                    <Badge variant="outline" className="gap-1 border-amber-200 bg-amber-50 text-[10px] text-amber-700">
                                                        <Building2 size={10} /> {m.copias_count} empresa(s)
                                                    </Badge>
                                                )}
                                            </div>
                                            {m.descricao && (
                                                <p className="mt-1 line-clamp-2 text-xs text-muted-foreground">{m.descricao}</p>
                                            )}
                                        </div>
                                    </div>
                                    <div className="flex items-center gap-1">
                                        <Button variant="ghost" size="icon" onClick={() => handlePreview(m)} disabled={previewLoadingId === m.id} title="Visualizar">
                                            {previewLoadingId === m.id ? <Loader2 size={18} className="animate-spin" /> : <Eye size={18} />}
                                        </Button>
                                        <Button variant="ghost" size="icon" onClick={() => abrirEnvio([m])} title="Enviar para empresas">
                                            <Send size={18} />
                                        </Button>
                                        <Button variant="ghost" size="icon" onClick={() => onEdit(m.id)} title="Editar">
                                            <Pencil size={18} />
                                        </Button>
                                        <Button variant="ghost" size="icon" onClick={() => setDeleteId(m.id)} title="Excluir">
                                            <Trash2 size={18} />
                                        </Button>
                                    </div>
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </Card>

            {/* Modal Excluir */}
            {deleteId && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
                    <Card className="w-full max-w-sm p-6 shadow-lg">
                        <h3 className="mb-2 text-lg font-semibold">Confirmar Exclusão</h3>
                        <p className="mb-6 text-sm text-muted-foreground">
                            Tem certeza que deseja excluir este modelo? As cópias já enviadas para empresas <strong>não</strong> serão removidas.
                        </p>
                        <div className="flex gap-3">
                            <Button variant="outline" className="flex-1" onClick={() => setDeleteId(null)}>
                                Cancelar
                            </Button>
                            <Button variant="destructive" className="flex-1" onClick={handleDelete}>
                                Excluir
                            </Button>
                        </div>
                    </Card>
                </div>
            )}

            {/* Modal Enviar */}
            {enviarModelos.length > 0 && (
                <div className="pointer-events-none fixed inset-0 z-50 flex items-center justify-center p-4">
                    <Card className="pointer-events-auto flex max-h-[85vh] w-full max-w-2xl flex-col gap-0 p-0 shadow-2xl">
                        <div className="flex items-center justify-between border-b border-border p-6">
                            <div>
                                <h3 className="text-lg font-semibold">Enviar para Empresas</h3>
                                {isBulk ? (
                                    <p className="mt-1 text-sm text-muted-foreground"><strong className="text-foreground">{enviarModelos.length} modelos</strong> selecionados</p>
                                ) : (
                                    <p className="mt-1 text-sm text-muted-foreground">Modelo: <strong className="text-foreground">{enviarModelos[0].nome}</strong></p>
                                )}
                            </div>
                            <Button variant="ghost" size="icon" onClick={fecharEnvio}>
                                <X size={20} />
                            </Button>
                        </div>

                        <div className="flex-1 overflow-y-auto p-6">
                            {carregandoEmpresas ? (
                                <div className="flex items-center justify-center py-8">
                                    <Loader2 size={28} className="animate-spin text-muted-foreground" />
                                </div>
                            ) : (
                                <>
                                    {empresasJaTem.length > 0 && (
                                        <div className="mb-4 flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4">
                                            <RefreshCw size={18} className="mt-0.5 shrink-0 text-amber-600" />
                                            <div className="flex-1">
                                                <p className="text-sm font-semibold text-amber-900">
                                                    {empresasJaTem.length} empresa(s) já possuem este modelo.
                                                </p>
                                                <p className="mt-1 text-xs text-amber-700">
                                                    Você pode propagar a atualização atual para essas cópias (sobrescreve nome, categoria, descrição, arquivo e campos).
                                                </p>
                                                <Button size="sm" className="mt-2 bg-amber-600 text-white hover:bg-amber-700" onClick={propagar} disabled={enviando}>
                                                    <RefreshCw size={14} className="mr-2" /> Propagar atualização para todas
                                                </Button>
                                            </div>
                                        </div>
                                    )}

                                    <div className="mb-3 flex items-center gap-3">
                                        <div className="relative flex-1">
                                            <Search size={16} className="absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                                            <input
                                                type="text"
                                                placeholder="Buscar empresa..."
                                                value={searchEmpresa}
                                                onChange={e => setSearchEmpresa(e.target.value)}
                                                className="h-10 w-full rounded-lg border border-input bg-transparent pl-9 pr-3 text-sm outline-none placeholder:text-muted-foreground focus-visible:border-ring"
                                            />
                                        </div>
                                        <Button variant="outline" size="sm" onClick={selecionarTodasDisponiveis} className="whitespace-nowrap">
                                            Selecionar todas
                                        </Button>
                                    </div>

                                    <div className="max-h-80 divide-y divide-border overflow-y-auto rounded-xl border border-border">
                                        {empresasFiltradas.length === 0 ? (
                                            <div className="p-6 text-center text-sm text-muted-foreground">Nenhuma empresa encontrada</div>
                                        ) : empresasFiltradas.map(e => {
                                            const jaTem = empresasJaTem.includes(e.id);
                                            const selecionada = empresasSelecionadas.includes(e.id);
                                            return (
                                                <button
                                                    key={e.id}
                                                    type="button"
                                                    onClick={() => toggleEmpresa(e.id)}
                                                    disabled={jaTem}
                                                    className={cn('flex w-full items-center gap-3 p-3 text-left transition-colors', jaTem ? 'cursor-not-allowed bg-muted/50 opacity-50' : 'cursor-pointer hover:bg-muted/30')}
                                                >
                                                    <div className={cn(
                                                        'flex size-5 shrink-0 items-center justify-center rounded border-2',
                                                        selecionada ? 'border-primary bg-primary' : jaTem ? 'border-border bg-muted' : 'border-border'
                                                    )}>
                                                        {selecionada && <Check size={14} className="text-primary-foreground" />}
                                                        {jaTem && <Check size={14} className="text-muted-foreground" />}
                                                    </div>
                                                    <div className="min-w-0 flex-1">
                                                        <p className="truncate text-sm font-medium">
                                                            {e.nome_fantasia || e.razao_social || `Empresa #${e.id}`}
                                                        </p>
                                                        {e.razao_social && e.nome_fantasia && (
                                                            <p className="truncate text-xs text-muted-foreground">{e.razao_social}</p>
                                                        )}
                                                    </div>
                                                    {jaTem && (
                                                        <span className="text-[9px] font-bold uppercase tracking-widest text-muted-foreground">
                                                            já possui
                                                        </span>
                                                    )}
                                                </button>
                                            );
                                        })}
                                    </div>
                                </>
                            )}
                        </div>

                        <div className="flex justify-end gap-3 border-t border-border p-6">
                            <Button variant="outline" onClick={fecharEnvio} disabled={enviando}>
                                Cancelar
                            </Button>
                            <Button onClick={enviar} disabled={enviando || empresasSelecionadas.length === 0}>
                                {enviando ? <Loader2 size={14} className="mr-2 animate-spin" /> : <Send size={14} className="mr-2" />}
                                Enviar para {empresasSelecionadas.length} empresa(s)
                            </Button>
                        </div>
                    </Card>
                </div>
            )}

            {/* Document Viewer (preview de modelos HTML) */}
            {showPreview && (
                <DocumentViewer
                    fileType="html"
                    htmlContent={previewHtml}
                    title={previewTitle}
                    onClose={() => setShowPreview(false)}
                />
            )}

            {/* Preview OnlyOffice (modelos DOCX), somente leitura */}
            {previewOnlyOfficeId && (
                <div className="fixed inset-0 z-50 flex flex-col bg-black/60 p-4">
                    <div className="flex flex-1 flex-col overflow-hidden rounded-2xl bg-card shadow-2xl">
                        <div className="flex shrink-0 items-center justify-between border-b border-border px-5 py-3">
                            <div className="flex items-center gap-2 min-w-0">
                                <Eye size={16} className="shrink-0 text-muted-foreground" />
                                <span className="truncate text-sm font-semibold text-foreground">{onlyofficeTitulo}</span>
                                {!onlyofficeLoading && !onlyofficeErro && (
                                    <span className="shrink-0 rounded-full border border-border bg-muted px-2 py-0.5 text-[10px] font-medium text-muted-foreground">
                                        Somente leitura
                                    </span>
                                )}
                            </div>
                            <Button variant="ghost" size="icon" onClick={fecharPreviewOnlyOffice}>
                                <X size={18} />
                            </Button>
                        </div>
                        <div className="relative flex-1 overflow-hidden">
                            {onlyofficeLoading && (
                                <div className="absolute inset-0 z-10 flex flex-col items-center justify-center gap-3 bg-card">
                                    <Loader2 size={28} className="animate-spin text-primary" />
                                    <p className="text-sm text-muted-foreground">Carregando preview...</p>
                                </div>
                            )}
                            {onlyofficeErro && (
                                <div className="absolute inset-0 z-10 flex flex-col items-center justify-center gap-3 bg-card p-8 text-center">
                                    <AlertCircle size={28} className="text-destructive" />
                                    <p className="text-sm font-semibold text-foreground">Não foi possível carregar o preview</p>
                                    <p className="max-w-md text-xs text-muted-foreground">{onlyofficeErro}</p>
                                    <Button size="sm" variant="outline" onClick={() => setOnlyofficeRetryKey(k => k + 1)}>
                                        Tentar novamente
                                    </Button>
                                </div>
                            )}
                            <div
                                id="admin-modelo-onlyoffice-preview"
                                className="h-full w-full"
                                style={{ display: onlyofficeLoading || onlyofficeErro ? 'none' : 'block' }}
                            />
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
};

export default ModelosPage;
