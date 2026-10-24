import React, { useEffect, useRef, useState } from 'react';
import { useParams, useNavigate, useSearchParams } from 'react-router-dom';
import { ArrowLeft, Loader2, AlertCircle, Eye } from 'lucide-react';
import { Button } from '../../components/ui/button';
import { validarServidorOnlyOffice } from '../../lib/onlyofficeGuard';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

declare global {
    interface Window {
        DocsAPI?: any;
    }
}

const OnlyOfficePreviewTempPage: React.FC = () => {
    const { token } = useParams<{ token: string }>();
    const navigate = useNavigate();
    const [searchParams] = useSearchParams();
    const authToken = localStorage.getItem('empresa_token') || '';
    const empresaAtiva = (() => {
        try { return JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}'); } catch { return {}; }
    })();

    const fromUrl = searchParams.get('from') || '/arquivos/gerar';

    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const editorRef = useRef<HTMLDivElement>(null);
    const editorInstanceRef = useRef<any>(null);
    const scriptRef = useRef<HTMLScriptElement | null>(null);

    useEffect(() => {
        if (!token) return;

        const init = async () => {
            try {
                const res = await fetch(
                    `${API_URL}/empresa/documentos/preview-temp/${token}/onlyoffice-config`,
                    {
                        headers: {
                            'Authorization': `Bearer ${authToken}`,
                            'X-Empresa-Id': empresaAtiva?.id?.toString() || '',
                            'Accept': 'application/json',
                        },
                    }
                );

                if (!res.ok) {
                    const data = await res.json().catch(() => ({}));
                    throw new Error(data.message || `Erro ao carregar pré-visualização (HTTP ${res.status})`);
                }

                const { config, serverUrl } = await res.json();

                // S22: barra a URL do editor apontando pra própria origem do
                // app (causa do iframe recursivo — SPA dentro da pré-visualização).
                const erroServidor = validarServidorOnlyOffice(serverUrl);
                if (erroServidor) throw new Error(erroServidor);

                await carregarScript(`${serverUrl}/web-apps/apps/api/documents/api.js`);

                if (!window.DocsAPI) {
                    throw new Error('OnlyOffice não disponível. Verifique se o servidor está rodando em: ' + serverUrl);
                }

                editorInstanceRef.current?.destroyEditor?.();

                editorInstanceRef.current = new window.DocsAPI.DocEditor('onlyoffice-preview-temp-placeholder', {
                    ...config,
                    events: {
                        onError: (event: any) => console.error('OnlyOffice erro:', event.data),
                    },
                });

                setLoading(false);
            } catch (err: any) {
                setError(err.message || 'Erro ao inicializar pré-visualização');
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
    }, [token]);

    const carregarScript = (src: string): Promise<void> =>
        new Promise((resolve, reject) => {
            if (document.querySelector(`script[src="${src}"]`)) { resolve(); return; }
            const script = document.createElement('script');
            script.src = src;
            script.async = true;
            script.onload = () => resolve();
            script.onerror = () => reject(new Error(`Não foi possível carregar o OnlyOffice de: ${src}`));
            document.head.appendChild(script);
            scriptRef.current = script;
        });

    return (
        <div className="fixed inset-0 z-[100] bg-muted flex flex-col">
            <header className="h-12 bg-card border-b border-border flex items-center gap-3 px-4 shadow-sm shrink-0">
                <button
                    onClick={() => navigate(fromUrl)}
                    className="p-1.5 text-muted-foreground hover:text-foreground hover:bg-muted rounded-lg transition-all"
                    title="Voltar"
                >
                    <ArrowLeft size={18} />
                </button>
                <div className="h-5 w-px bg-border" />
                <Eye size={15} className="text-muted-foreground" />
                <span className="text-sm font-semibold text-foreground">Pré-visualização do documento</span>
                {!loading && !error && (
                    <span className="text-xs bg-muted text-muted-foreground border border-border rounded-full px-2 py-0.5 font-medium">
                        Somente leitura
                    </span>
                )}
            </header>

            <div className="flex-1 overflow-hidden relative">
                {loading && (
                    <div className="absolute inset-0 z-10 bg-muted flex flex-col items-center justify-center gap-3">
                        <Loader2 size={32} className="animate-spin text-primary" />
                        <p className="text-sm text-muted-foreground">Gerando pré-visualização...</p>
                    </div>
                )}

                {error && (
                    <div className="absolute inset-0 z-10 bg-muted flex flex-col items-center justify-center gap-4 p-8">
                        <div className="max-w-lg w-full bg-card rounded-2xl shadow-sm border border-destructive/20 p-6 text-center">
                            <div className="w-12 h-12 rounded-full bg-destructive/10 flex items-center justify-center mx-auto mb-3">
                                <AlertCircle size={22} className="text-destructive" />
                            </div>
                            <p className="text-sm font-bold text-foreground mb-2">Erro ao carregar pré-visualização</p>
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
                        </div>
                    </div>
                )}

                <div
                    id="onlyoffice-preview-temp-placeholder"
                    ref={editorRef}
                    className="w-full h-full"
                    style={{ display: loading || error ? 'none' : 'block' }}
                />
            </div>
        </div>
    );
};

export default OnlyOfficePreviewTempPage;
