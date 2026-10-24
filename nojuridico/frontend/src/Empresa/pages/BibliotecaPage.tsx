import React, { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { AlertTriangle, BookOpen, CheckCircle2, Eye, FileText, Loader2, Search } from 'lucide-react';
import { toast } from 'sonner';
import { useHabilidade } from '../hooks/useHabilidade';
import { Card, CardContent } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { PageHeader } from '../../components/shell/PageHeader';
import DocumentViewer from '../components/DocumentViewer';
import { cn } from '../../lib/utils';

interface ItemBiblioteca {
    id: number;
    nome: string;
    descricao: string | null;
    categoria: string | null;
    categoria_id: number | null;
    versao: string;
    ja_adotado: boolean;
    modelo_id: number | null;
}

interface CategoriaVista {
    id: number;
    nome: string;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const BibliotecaPage: React.FC = () => {
    const navigate = useNavigate();

    const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
    const { podeAcessar } = useHabilidade(empresaAtiva?.id || null);
    const podeAdotar = podeAcessar('modelos', 'cadastrar');

    const [itens, setItens] = useState<ItemBiblioteca[]>([]);
    const [loading, setLoading] = useState(true);
    const [searchTerm, setSearchTerm] = useState('');
    const [buscaAtiva, setBuscaAtiva] = useState('');
    const [filtroCategoriaId, setFiltroCategoriaId] = useState<number | null>(null);
    const [categoriasVistas, setCategoriasVistas] = useState<CategoriaVista[]>([]);

    const [paginaAtual, setPaginaAtual] = useState(1);
    const [ultimaPagina, setUltimaPagina] = useState(1);
    const [total, setTotal] = useState(0);

    const [adotandoId, setAdotandoId] = useState<number | null>(null);
    const [previewLoadingId, setPreviewLoadingId] = useState<number | null>(null);
    const [previewHtml, setPreviewHtml] = useState('');
    const [previewTitle, setPreviewTitle] = useState('');
    const [showPreview, setShowPreview] = useState(false);
    // Minutas em DOCX (a maioria da biblioteca) não têm conteudo_html: o texto
    // completo só existe no arquivo Word, que só é liberado para a empresa depois
    // de adotar o modelo (aba "Preview" em /modelos/{id}). Para esses casos, a
    // pré-visualização cai aqui em vez de não abrir nada.
    const [previewFallback, setPreviewFallback] = useState<{ nome: string; descricao: string | null } | null>(null);

    const getToken = () => localStorage.getItem('empresa_token');

    // Debounce da busca: só dispara a consulta ao servidor depois que o usuário
    // para de digitar, e sempre volta para a primeira página.
    useEffect(() => {
        const timer = setTimeout(() => {
            setBuscaAtiva(searchTerm);
            setPaginaAtual(1);
        }, 400);
        return () => clearTimeout(timer);
    }, [searchTerm]);

    useEffect(() => {
        carregarBiblioteca();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [buscaAtiva, filtroCategoriaId, paginaAtual]);

    const carregarBiblioteca = async () => {
        setLoading(true);
        try {
            const params = new URLSearchParams();
            params.set('empresa_id', String(empresaAtiva.id || ''));
            params.set('page', String(paginaAtual));
            if (buscaAtiva) params.set('busca', buscaAtiva);
            if (filtroCategoriaId) params.set('categoria_id', String(filtroCategoriaId));

            const response = await fetch(`${API_URL}/empresa/biblioteca?${params.toString()}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            if (response.ok) {
                const data = await response.json();
                const lista: ItemBiblioteca[] = data.data || [];
                setItens(lista);
                setUltimaPagina(data.last_page || 1);
                setTotal(data.total || 0);

                // Acumula categorias vistas para montar os chips — a biblioteca não
                // tem um endpoint próprio de categorias, então elas vão aparecendo
                // conforme as páginas/buscas trazem itens novos.
                setCategoriasVistas(prev => {
                    const mapa = new Map(prev.map(c => [c.id, c.nome]));
                    lista.forEach(item => {
                        if (item.categoria_id && item.categoria) {
                            mapa.set(item.categoria_id, item.categoria);
                        }
                    });
                    return Array.from(mapa.entries())
                        .map(([id, nome]) => ({ id, nome }))
                        .sort((a, b) => a.nome.localeCompare(b.nome));
                });
            } else {
                const errorData = await response.json();
                toast.error(errorData.message || 'Erro ao carregar a biblioteca de modelos');
            }
        } catch (error) {
            console.error('Erro ao carregar biblioteca:', error);
            toast.error('Erro de conexão');
        } finally {
            setLoading(false);
        }
    };

    const handleFiltrarCategoria = (categoriaId: number | null) => {
        setFiltroCategoriaId(categoriaId);
        setPaginaAtual(1);
    };

    const handlePreview = async (item: ItemBiblioteca) => {
        setPreviewLoadingId(item.id);
        try {
            const response = await fetch(`${API_URL}/empresa/biblioteca/${item.id}?empresa_id=${empresaAtiva.id}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            if (response.ok) {
                const data = await response.json();
                if (data.conteudo_html && data.conteudo_html.trim()) {
                    setPreviewHtml(data.conteudo_html);
                    setPreviewTitle(data.nome || item.nome);
                    setShowPreview(true);
                } else {
                    setPreviewFallback({ nome: data.nome || item.nome, descricao: data.descricao ?? item.descricao });
                }
            } else {
                const errorData = await response.json();
                toast.error(errorData.message || 'Erro ao carregar a pré-visualização');
            }
        } catch (error) {
            console.error('Erro ao pré-visualizar modelo:', error);
            toast.error('Erro de conexão');
        } finally {
            setPreviewLoadingId(null);
        }
    };

    const handleAdotar = async (item: ItemBiblioteca) => {
        setAdotandoId(item.id);
        try {
            const response = await fetch(`${API_URL}/empresa/biblioteca/${item.id}/adotar?empresa_id=${empresaAtiva.id}`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            const data = await response.json();

            if (response.ok) {
                // Já estava adotado (corrida entre abas, por exemplo): avisa, não comemora.
                if (data.ja_existia) {
                    toast.warning(data.message);
                } else {
                    toast.success(data.message);
                }
                setItens(prev => prev.map(i => (
                    i.id === item.id ? { ...i, ja_adotado: true, modelo_id: data.modelo?.id ?? i.modelo_id } : i
                )));
            } else {
                toast.error(data.message || 'Erro ao adotar modelo');
            }
        } catch (error) {
            console.error('Erro ao adotar modelo:', error);
            toast.error('Erro de conexão');
        } finally {
            setAdotandoId(null);
        }
    };

    const renderPaginacao = () => (
        <div className="flex items-center justify-end gap-3 px-1 py-2 text-xs text-muted-foreground">
            <span>Página {paginaAtual} de {ultimaPagina} · {total} modelo(s)</span>
            <div className="flex items-center gap-2">
                <Button
                    variant="outline"
                    size="sm"
                    onClick={() => setPaginaAtual(p => Math.max(1, p - 1))}
                    disabled={paginaAtual <= 1}
                >
                    Anterior
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    onClick={() => setPaginaAtual(p => Math.min(ultimaPagina, p + 1))}
                    disabled={paginaAtual >= ultimaPagina}
                >
                    Próxima
                </Button>
            </div>
        </div>
    );

    return (
        <div className="space-y-6">
            <PageHeader
                title="Biblioteca de Modelos"
                description="Minutas curadas pela equipe do NoJurídico, prontas para usar ou adaptar"
                level="section"
                onBack={() => navigate('/modelos')}
            />

            {/* Busca e chips de categoria */}
            <div className="space-y-3">
                <div className="flex min-w-[250px] flex-1 items-center gap-2 rounded-md border border-border bg-card px-3">
                    <Search className="size-4 shrink-0 text-muted-foreground" />
                    <input
                        type="text"
                        placeholder="Buscar por nome ou descrição..."
                        value={searchTerm}
                        onChange={e => setSearchTerm(e.target.value)}
                        className="h-11 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                    />
                </div>

                {categoriasVistas.length > 0 && (
                    <div className="flex flex-wrap items-center gap-2">
                        <Badge
                            variant="outline"
                            onClick={() => handleFiltrarCategoria(null)}
                            className={cn('cursor-pointer text-[10px] font-semibold uppercase', filtroCategoriaId === null && 'border-transparent bg-primary text-primary-foreground')}
                        >
                            Todas
                        </Badge>
                        {categoriasVistas.map(cat => (
                            <Badge
                                key={cat.id}
                                variant="outline"
                                onClick={() => handleFiltrarCategoria(cat.id)}
                                className={cn('cursor-pointer text-[10px] font-semibold uppercase', filtroCategoriaId === cat.id && 'border-transparent bg-primary text-primary-foreground')}
                            >
                                {cat.nome}
                            </Badge>
                        ))}
                    </div>
                )}
            </div>

            {loading ? (
                <div className="flex items-center justify-center h-64">
                    <Loader2 size={32} className="animate-spin text-muted-foreground" />
                </div>
            ) : itens.length === 0 ? (
                <Card className="shadow-none">
                    <CardContent className="p-12 text-center">
                        <BookOpen className="mx-auto mb-4 text-muted-foreground/40" size={48} />
                        <p className="font-medium text-foreground">Nenhum modelo encontrado</p>
                        <p className="mt-1 text-sm text-muted-foreground">Tente ajustar a busca ou a categoria selecionada</p>
                    </CardContent>
                </Card>
            ) : (
                <>
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                        {itens.map(item => (
                            <Card key={item.id} className="flex flex-col shadow-none">
                                <CardContent className="flex flex-1 flex-col gap-3 p-5">
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
                                            <FileText className="size-5" />
                                        </div>
                                        <Badge variant="outline" className="border-blue-200 bg-blue-50 text-[10px] font-semibold text-blue-700">
                                            v{item.versao}
                                        </Badge>
                                    </div>

                                    <div>
                                        <h3 className="text-base font-semibold leading-snug">{item.nome}</h3>
                                        {item.categoria && (
                                            <p className="mt-0.5 text-xs text-muted-foreground">{item.categoria}</p>
                                        )}
                                    </div>

                                    {item.descricao && (
                                        <p className="line-clamp-3 text-sm text-muted-foreground">{item.descricao}</p>
                                    )}

                                    <div className="mt-auto flex items-center gap-2 pt-2">
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            className="shrink-0 text-muted-foreground"
                                            onClick={() => handlePreview(item)}
                                            disabled={previewLoadingId === item.id}
                                        >
                                            {previewLoadingId === item.id ? (
                                                <Loader2 className="mr-1.5 size-3.5 animate-spin" />
                                            ) : (
                                                <Eye className="mr-1.5 size-3.5" />
                                            )}
                                            Pré-visualizar
                                        </Button>

                                        {/* Ocupa sempre o mesmo slot (min-w-0 + truncate) que o botão de
                                            adotar substitui, para o rótulo mais longo do badge não
                                            estourar a largura do card. */}
                                        <div className="ml-auto min-w-0 flex-1 flex justify-end">
                                            {item.ja_adotado ? (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    className="w-full min-w-0 justify-center border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100"
                                                    onClick={() => item.modelo_id && navigate(`/modelos/${item.modelo_id}`)}
                                                >
                                                    <CheckCircle2 className="mr-1.5 size-3.5 shrink-0" />
                                                    <span className="truncate">Já está nos seus modelos</span>
                                                </Button>
                                            ) : podeAdotar ? (
                                                <Button
                                                    size="sm"
                                                    className="w-full min-w-0 justify-center"
                                                    onClick={() => handleAdotar(item)}
                                                    disabled={adotandoId === item.id}
                                                >
                                                    {adotandoId === item.id && <Loader2 className="mr-1.5 size-3.5 shrink-0 animate-spin" />}
                                                    <span className="truncate">Usar este modelo</span>
                                                </Button>
                                            ) : null}
                                        </div>
                                    </div>
                                </CardContent>
                            </Card>
                        ))}
                    </div>

                    {ultimaPagina > 1 && renderPaginacao()}
                </>
            )}

            {showPreview && (
                <DocumentViewer
                    fileType="html"
                    htmlContent={previewHtml}
                    title={previewTitle}
                    onClose={() => setShowPreview(false)}
                />
            )}

            {previewFallback && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
                    <div className="absolute inset-0 bg-black/50" onClick={() => setPreviewFallback(null)} />
                    <Card className="relative w-full max-w-md p-6 shadow-lg">
                        <div className="mb-4 flex items-start gap-3">
                            <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
                                <FileText className="size-5" />
                            </div>
                            <h3 className="text-lg font-semibold leading-snug">{previewFallback.nome}</h3>
                        </div>

                        {previewFallback.descricao && (
                            <p className="mb-4 text-sm text-muted-foreground">{previewFallback.descricao}</p>
                        )}

                        <div className="mb-6 flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-700">
                            <AlertTriangle className="mt-0.5 size-3.5 shrink-0" />
                            <span>Pré-visualização disponível após adotar este modelo.</span>
                        </div>

                        <Button variant="outline" className="w-full" onClick={() => setPreviewFallback(null)}>
                            Fechar
                        </Button>
                    </Card>
                </div>
            )}
        </div>
    );
};

export default BibliotecaPage;
