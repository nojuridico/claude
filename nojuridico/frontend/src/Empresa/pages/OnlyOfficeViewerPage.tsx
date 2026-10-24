import React, { useEffect, useRef, useState } from 'react';
import { useParams, useNavigate, useSearchParams, useLocation } from 'react-router-dom';
import { ArrowLeft, Loader2, AlertCircle, Eye } from 'lucide-react';
import { Button } from '../../components/ui/button';
import { validarServidorOnlyOffice } from '../../lib/onlyofficeGuard';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

declare global {
    interface Window {
        DocsAPI?: any;
    }
}

const OnlyOfficeViewerPage: React.FC = () => {
    const { id, envioId } = useParams<{ id: string; envioId?: string }>();
    const navigate = useNavigate();
    const location = useLocation();
    const [searchParams] = useSearchParams();
    const token = localStorage.getItem('empresa_token') || '';
    const empresaAtiva = (() => {
        try { return JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}'); } catch { return {}; }
    })();

    const isModelo = location.pathname.includes('/modelos/');
    const isLaudo = location.pathname.includes('/laudo-onlyoffice');
    const tipoLabel = isLaudo ? 'Laudo' : isModelo ? 'Modelo' : 'Documento';
    const configEndpoint = isLaudo
        ? `${API_URL}/empresa/greensign/documentos/${id}/ar-digital/${envioId}/laudo/onlyoffice-config?email=${encodeURIComponent(searchParams.get('email') || '')}`
        : isModelo
            ? `${API_URL}/empresa/modelos/${id}/onlyoffice-config?modo=view`
            : `${API_URL}/empresa/documentos/${id}/onlyoffice-config?modo=view`;

    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [titulo, setTitulo] = useState('');
    const editorRef = useRef<HTMLDivElement>(null);
    const editorInstanceRef = useRef<any>(null);
    const scriptRef = useRef<HTMLScriptElement | null>(null);

    const defaultFrom = isModelo ? '/modelos' : `/arquivos?documento=${id}`;
    const fromUrl = searchParams.get('from') || defaultFrom;

    useEffect(() => {
        if (!id) return;

        const init = async () => {
            try {
                const res = await fetch(configEndpoint, {
                    headers: {
                        'Authorization': `Bearer ${token}`,
                        'X-Empresa-Id': empresaAtiva?.id?.toString() || '',
                        'Accept': 'application/json',
                    },
                });

                if (!res.ok) {
                    const data = await res.json().catch(() => ({}));
                    throw new Error(data.message || `Erro ao carregar visualização (HTTP ${res.status})`);
                }

                const { config, serverUrl } = await res.json();
                setTitulo(config.document?.title || `${tipoLabel} #${id}`);

                // S22: barra a URL do editor apontando pra própria origem do
                // app (causa do iframe recursivo — SPA dentro do visualizador).
                const erroServidor = validarServidorOnlyOffice(serverUrl);
                if (erroServidor) throw new Error(erroServidor);

                await carregarScript(`${serverUrl}/web-apps/apps/api/documents/api.js`);

                if (!window.DocsAPI) {
                    throw new Error('OnlyOffice não disponível. Verifique se o servidor está rodando em: ' + serverUrl);
                }

                if (editorInstanceRef.current) {
                    editorInstanceRef.current.destroyEditor();
                }

                editorInstanceRef.current = new window.DocsAPI.DocEditor('onlyoffice-viewer-placeholder', {
                    ...config,
                    events: {
                        onError: (event: any) => {
                            console.error('OnlyOffice erro:', event.data);
                        },
                    },
                });

                setLoading(false);
            } catch (err: any) {
                setError(err.message || 'Erro ao inicializar visualizador');
                setLoading(false);
            }
        };

        init();

        return () => {
            editorInstanceRef.current?.destroyEditor?.();
            editorInstanceRef.current = null;
            if (scriptRef.current) {
                document.head.removeChild(scriptRef.current);
                scriptRef.current = null;
            }
        };
    }, [id]);

    const carregarScript = (src: string): Promise<void> => {
        return new Promise((resolve, reject) => {
            const existing = document.querySelector(`script[src="${src}"]`);
            if (existing) { resolve(); return; }

            const script = document.createElement('script');
            script.src = src;
            script.async = true;
            script.onload = () => resolve();
            script.onerror = () => reject(new Error(`Não foi possível carregar o OnlyOffice de: ${src}\nVerifique se o servidor OnlyOffice está rodando.`));
            document.head.appendChild(script);
            scriptRef.current = script;
        });
    };

    return (
        <div className="fixed inset-0 z-[100] bg-muted flex flex-col">
            {/* Header */}
            <header className="h-12 bg-card border-b border-border flex items-center justify-between px-4 shadow-sm shrink-0">
                <div className="flex items-center gap-3 min-w-0">
                    <button
                        onClick={() => navigate(fromUrl)}
                        className="p-1.5 text-muted-foreground hover:text-foreground hover:bg-muted rounded-lg transition-all shrink-0"
                        title="Voltar"
                    >
                        <ArrowLeft size={18} />
                    </button>
                    <div className="h-5 w-px bg-border" />
                    <Eye size={15} className="text-muted-foreground shrink-0" />
                    <span className="text-sm font-semibold text-foreground truncate max-w-md">{titulo || `${tipoLabel} #${id}`}</span>
                    {!loading && !error && (
                        <span className="text-xs bg-muted text-muted-foreground border border-border rounded-full px-2 py-0.5 font-medium">
                            Somente leitura
                        </span>
                    )}
                </div>
            </header>

            {/* Conteúdo */}
            <div className="flex-1 overflow-hidden relative">
                {loading && (
                    <div className="absolute inset-0 z-10 bg-muted flex flex-col items-center justify-center gap-3">
                        <Loader2 size={32} className="animate-spin text-primary" />
                        <p className="text-sm text-muted-foreground">Carregando visualizador...</p>
                    </div>
                )}

                {error && (
                    <div className="absolute inset-0 z-10 bg-muted flex flex-col items-center justify-center gap-4 p-8">
                        <div className="max-w-lg w-full bg-card rounded-2xl shadow-sm border border-destructive/20 p-6 text-center">
                            <div className="w-12 h-12 rounded-full bg-destructive/10 flex items-center justify-center mx-auto mb-3">
                                <AlertCircle size={22} className="text-destructive" />
                            </div>
                            <p className="text-sm font-bold text-foreground mb-2">Erro ao carregar o documento</p>
                            <p className="text-xs text-muted-foreground mb-4 whitespace-pre-line">{error}</p>
                            <div className="flex gap-2 justify-center">
                                <Button
                                    onClick={() => navigate(fromUrl)}
                                    variant="outline"
                                    className="rounded-xl"
                                >
                                    Voltar
                                </Button>
                                <Button
                                    onClick={() => window.location.reload()}
                                    variant="default"
                                    className="rounded-xl"
                                >
                                    Tentar novamente
                                </Button>
                            </div>
                            <p className="text-[11px] text-muted-foreground mt-4">
                                O OnlyOffice Document Server precisa estar rodando.<br />
                                Suba com: <code className="bg-muted px-1 rounded">docker run -p 8080:80 onlyoffice/documentserver</code>
                            </p>
                        </div>
                    </div>
                )}

                <div
                    id="onlyoffice-viewer-placeholder"
                    ref={editorRef}
                    className="w-full h-full"
                    style={{ display: loading || error ? 'none' : 'block' }}
                />
            </div>
        </div>
    );
};

export default OnlyOfficeViewerPage;
