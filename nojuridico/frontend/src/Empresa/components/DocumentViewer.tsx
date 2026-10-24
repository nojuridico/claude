import React, { useState, useEffect, useRef } from 'react';
import ReactDOM from 'react-dom';
import { X, Loader2, Download, ZoomIn, ZoomOut, Maximize2, Minimize2, FileText } from 'lucide-react';
import * as pdfjsLib from 'pdfjs-dist';
import { renderAsync } from 'docx-preview';

// Worker via CDN com versao casada — evita problemas de MIME type ao servir .mjs em producao
pdfjsLib.GlobalWorkerOptions.workerSrc = `https://cdn.jsdelivr.net/npm/pdfjs-dist@${pdfjsLib.version}/build/pdf.worker.min.mjs`;

interface Props {
    url?: string;
    buffer?: ArrayBuffer;
    htmlContent?: string;
    fileType: 'pdf' | 'docx' | 'html';
    title?: string;
    onClose: () => void;
    downloadUrl?: string;
    token?: string;
}

const DocumentViewer: React.FC<Props> = ({
    url, buffer, htmlContent, fileType, title = 'Visualizar Documento', onClose, downloadUrl, token
}) => {
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [renderedHtml, setRenderedHtml] = useState('');
    const [pdfPages, setPdfPages] = useState<string[]>([]);
    const [zoom, setZoom] = useState(1);
    const [isFullscreen, setIsFullscreen] = useState(false);
    const containerRef = useRef<HTMLDivElement>(null);
    const iframeRef = useRef<HTMLIFrameElement>(null);
    const docxBufferRef = useRef<ArrayBuffer | null>(null);

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape' && isFullscreen) {
                e.stopPropagation();
                setIsFullscreen(false);
            }
        };
        window.addEventListener('keydown', onKey, true);
        return () => window.removeEventListener('keydown', onKey, true);
    }, [isFullscreen]);

    useEffect(() => {
        if (htmlContent) {
            setRenderedHtml(htmlContent);
            setLoading(false);
            return;
        }
        loadDocument();
    }, [url, buffer, htmlContent, fileType]);

    const fetchBuffer = async (): Promise<ArrayBuffer> => {
        if (buffer) return buffer;
        if (!url) throw new Error('Nenhuma URL ou buffer fornecido');
        const headers: Record<string, string> = {};
        if (token) headers['Authorization'] = `Bearer ${token}`;
        const response = await fetch(url, { headers });
        if (!response.ok) throw new Error(`Erro ao carregar documento: ${response.status}`);
        return response.arrayBuffer();
    };

    const loadDocument = async () => {
        try {
            setLoading(true);
            setError(null);
            if (fileType === 'pdf') {
                await renderPdf();
            } else if (fileType === 'docx') {
                const data = await fetchBuffer();
                docxBufferRef.current = data;
            }
        } catch (err: any) {
            console.error('Erro ao carregar documento:', err);
            setError(err.message || 'Erro ao carregar documento');
        } finally {
            setLoading(false);
        }
    };

    // Render DOCX: use detached DOM containers (zero CSS interference from Tailwind),
    // then inject the resulting HTML as a self-contained blob into an iframe.
    useEffect(() => {
        if (loading || error || fileType !== 'docx' || !docxBufferRef.current) return;
        const iframe = iframeRef.current;
        if (!iframe) return;

        // Render into detached (off-DOM) containers — no parent CSS can interfere
        const tempStyleContainer = document.createElement('div');
        const tempBodyContainer = document.createElement('div');

        renderAsync(docxBufferRef.current, tempBodyContainer, tempStyleContainer, {
            className: 'docx',
            inWrapper: true,
            ignoreWidth: false,
            ignoreHeight: false,
            ignoreFonts: false,
            breakPages: true,
            ignoreLastRenderedPageBreak: false,
            trimXmlDeclaration: true,
            useBase64URL: true,
            renderHeaders: true,
            renderFooters: true,
            renderFootnotes: true,
            renderEndnotes: true,
        }).then(() => {
            // 1) Clean the generated CSS in style container — remove letter/word spacing
            tempStyleContainer.querySelectorAll('style').forEach(styleEl => {
                let css = styleEl.textContent || '';
                css = css.replace(/letter-spacing\s*:\s*[^;}]+;?/gi, '');
                css = css.replace(/word-spacing\s*:\s*[^;}]+;?/gi, '');
                css = css.replace(/text-align-last\s*:\s*justify[^;}]*;?/gi, '');
                css = css.replace(/text-justify\s*:\s*[^;}]+;?/gi, '');
                styleEl.textContent = css;
            });

            // 2) Clean inline styles in the body container
            tempBodyContainer.querySelectorAll('[style]').forEach(el => {
                const raw = el.getAttribute('style') || '';
                const cleaned = raw
                    .replace(/letter-spacing\s*:\s*[^;]+;?/gi, '')
                    .replace(/word-spacing\s*:\s*[^;]+;?/gi, '')
                    .replace(/text-align-last\s*:\s*justify[^;]*;?/gi, '')
                    .replace(/text-justify\s*:\s*[^;]+;?/gi, '');
                el.setAttribute('style', cleaned);
            });

            // Build final HTML
            let finalHtml = `<!DOCTYPE html>
<html><head>
<meta charset="UTF-8">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Roboto:ital,wght@0,100;0,300;0,400;0,500;0,700;0,900;1,100;1,300;1,400;1,500;1,700;1,900&family=Open+Sans:wght@300;400;600;700&display=swap" rel="stylesheet">
${tempStyleContainer.innerHTML}
<style>
html, body { margin: 0; padding: 0; background: #f3f4f6; }
.docx-wrapper {
    background: #fff !important;
    margin: 16px auto !important;
    padding: 0 !important;
    box-shadow: 0 1px 10px rgba(0,0,0,0.10) !important;
    border-radius: 2px;
}
.docx-wrapper > section.docx { box-sizing: border-box; }
.docx-wrapper table { border-collapse: collapse; }
.docx-wrapper img { max-width: 100%; }
.docx-wrapper span[style*="text-decoration"] { word-break: keep-all; white-space: nowrap; }
</style>
</head><body>${tempBodyContainer.innerHTML}</body></html>`;

            // 3) Final safety net: regex on the entire HTML string
            finalHtml = finalHtml
                .replace(/letter-spacing\s*:\s*[^;"}]+;?/gi, '')
                .replace(/word-spacing\s*:\s*[^;"}]+;?/gi, '')
                .replace(/text-align-last\s*:\s*justify[^;"}]*;?/gi, '')
                .replace(/text-justify\s*:\s*(distribute|inter-character)[^;"}]*;?/gi, '');

            const blob = new Blob([finalHtml], { type: 'text/html;charset=utf-8' });
            const blobUrl = URL.createObjectURL(blob);
            iframe.onload = () => URL.revokeObjectURL(blobUrl);
            iframe.src = blobUrl;
        }).catch(err => {
            console.error('Erro ao renderizar DOCX:', err);
            setError('Erro ao renderizar documento Word');
        });
    }, [loading, error, fileType]);

    const renderPdf = async () => {
        const data = await fetchBuffer();
        // Copy the ArrayBuffer so pdf.js worker transfer doesn't detach the original
        const dataCopy = data.slice(0);
        const pdf = await pdfjsLib.getDocument({ data: dataCopy }).promise;
        const pages: string[] = [];
        for (let i = 1; i <= pdf.numPages; i++) {
            const page = await pdf.getPage(i);
            const viewport = page.getViewport({ scale: 1.5 });
            const canvas = document.createElement('canvas');
            const context = canvas.getContext('2d')!;
            canvas.width = viewport.width;
            canvas.height = viewport.height;
            await page.render({ canvasContext: context, viewport }).promise;
            pages.push(canvas.toDataURL());
        }
        setPdfPages(pages);
    };

    const handleDownload = async () => {
        if (!downloadUrl) return;
        try {
            const headers: Record<string, string> = {};
            if (token) headers['Authorization'] = `Bearer ${token}`;
            const response = await fetch(downloadUrl, { headers });
            if (response.ok) {
                const blob = await response.blob();
                const blobUrl = window.URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = blobUrl;
                a.download = (title || 'documento') + (fileType === 'pdf' ? '.pdf' : '.docx');
                document.body.appendChild(a);
                a.click();
                window.URL.revokeObjectURL(blobUrl);
                a.remove();
            }
        } catch (err) {
            console.error('Erro ao baixar:', err);
        }
    };

    return ReactDOM.createPortal(
        <div
            style={{
                position: 'fixed',
                top: 0,
                left: 0,
                right: 0,
                bottom: 0,
                width: '100vw',
                height: '100vh',
                zIndex: 2147483646,
                // Fundo escuro é intencional aqui: é o tapume ao redor da "folha" do
                // documento (papel), não chrome do app — mantém o mesmo visual de
                // antes, só trocando o hex cru pelo token --color-ink já usado no
                // tema (globals.css) em vez de repetir o valor solto.
                background: 'var(--color-ink)',
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
            }}
            onClick={onClose}
        >
            <div
                className={`relative flex flex-col bg-card text-card-foreground shadow-2xl transition-all duration-200 ${
                    isFullscreen
                        ? 'rounded-none'
                        : 'rounded-2xl'
                }`}
                style={{
                    width: isFullscreen ? '100vw' : '95vw',
                    height: isFullscreen ? '100vh' : '92vh',
                    maxWidth: isFullscreen ? 'none' : '64rem',
                }}
                onClick={(e) => e.stopPropagation()}
            >
                {/* Header */}
                <div className={`flex items-center justify-between border-b bg-muted/40 px-6 py-4 ${isFullscreen ? '' : 'rounded-t-2xl'}`}>
                    <div className="flex items-center gap-3">
                        <FileText size={20} className="text-primary" />
                        <h2 className="max-w-md truncate text-base font-bold text-foreground">{title}</h2>
                    </div>
                    <div className="flex items-center gap-2">
                        <button onClick={() => setZoom(z => Math.max(0.5, z - 0.1))}
                            className="rounded-lg p-2 transition-colors hover:bg-accent" title="Diminuir zoom">
                            <ZoomOut size={18} className="text-muted-foreground" />
                        </button>
                        <span className="w-12 text-center font-mono text-xs text-muted-foreground">{Math.round(zoom * 100)}%</span>
                        <button onClick={() => setZoom(z => Math.min(2, z + 0.1))}
                            className="rounded-lg p-2 transition-colors hover:bg-accent" title="Aumentar zoom">
                            <ZoomIn size={18} className="text-muted-foreground" />
                        </button>
                        <button onClick={() => setIsFullscreen(f => !f)}
                            className="rounded-lg p-2 transition-colors hover:bg-accent"
                            title={isFullscreen ? 'Sair de tela cheia' : 'Tela cheia'}>
                            {isFullscreen
                                ? <Minimize2 size={18} className="text-muted-foreground" />
                                : <Maximize2 size={18} className="text-muted-foreground" />}
                        </button>
                        {downloadUrl && (
                            <button onClick={handleDownload}
                                className="flex items-center gap-1.5 rounded-lg bg-primary px-3 py-1.5 text-xs font-bold text-primary-foreground transition-colors hover:bg-primary/90">
                                <Download size={14} /> Baixar
                            </button>
                        )}
                        <button onClick={onClose}
                            className="rounded-lg p-2 text-muted-foreground transition-colors hover:bg-accent hover:text-accent-foreground">
                            <X size={20} />
                        </button>
                    </div>
                </div>

                {/* Content */}
                {/* DOCX preview disclaimer */}
                {fileType === 'docx' && !loading && !error && (
                    <div className="px-6 py-2 bg-amber-50 border-b border-amber-200 flex items-center gap-2 text-xs text-amber-700">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                        <span>A pré-visualização de documentos Word pode apresentar pequenas diferenças visuais (posição de imagens, fontes, espaçamentos) em relação ao arquivo original. Para visualização fiel, baixe o documento.</span>
                    </div>
                )}
                <div ref={containerRef} className="flex-1 overflow-auto bg-muted p-4">
                    {loading && (
                        <div className="flex flex-col items-center justify-center h-full gap-3">
                            <Loader2 size={32} className="animate-spin text-muted-foreground" />
                            <p className="text-sm text-muted-foreground">Carregando documento...</p>
                        </div>
                    )}

                    {error && (
                        <div className="flex flex-col items-center justify-center h-full gap-3">
                            <div className="text-center text-destructive">
                                <p className="font-bold">Erro ao carregar documento</p>
                                <p className="text-sm mt-1">{error}</p>
                            </div>
                        </div>
                    )}

                    {/* PDF — página renderizada como imagem: fundo branco é a própria
                        folha de papel do documento, não chrome do app, então fica fixo
                        em bg-white independente do tema (igual ao HTML abaixo e ao
                        iframe do DOCX). */}
                    {!loading && !error && fileType === 'pdf' && pdfPages.length > 0 && (
                        <div className="flex flex-col items-center gap-4">
                            {pdfPages.map((dataUrl, idx) => (
                                <div key={idx} className="bg-white shadow-lg rounded-lg overflow-hidden">
                                    <img src={dataUrl} alt={`Página ${idx + 1}`}
                                        style={{ transform: `scale(${zoom})`, transformOrigin: 'top center', transition: 'transform 0.2s' }}
                                        className="max-w-full" />
                                </div>
                            ))}
                        </div>
                    )}

                    {/* DOCX — rendered into isolated iframe via blob URL */}
                    {!loading && !error && fileType === 'docx' && (
                        <iframe
                            ref={iframeRef}
                            title="Pré-visualização DOCX"
                            style={{
                                width: '100%',
                                height: '100%',
                                border: 'none',
                                transform: `scale(${zoom})`,
                                transformOrigin: 'top center',
                                transition: 'transform 0.2s',
                            }}
                        />
                    )}

                    {/* HTML — mesma lógica do PDF acima: a "folha" renderizada (fundo
                        branco, texto cinza-escuro/preto) representa o papel da minuta,
                        não a UI do app, então fica fixa em preto-no-branco mesmo se o
                        app ganhar modo escuro no futuro — um contrato não deveria virar
                        "branco no preto" só porque o tema do app mudou. */}
                    {!loading && !error && fileType === 'html' && renderedHtml && (
                        <div className="flex justify-center">
                            <div className="bg-white shadow-lg rounded-lg max-w-4xl w-full"
                                style={{ transform: `scale(${zoom})`, transformOrigin: 'top center', transition: 'transform 0.2s' }}>
                                <div className="p-8 md:p-12 prose prose-sm max-w-none
                                    [&_h1]:text-2xl [&_h1]:font-bold [&_h1]:mb-4 [&_h1]:text-gray-900
                                    [&_h2]:text-xl [&_h2]:font-bold [&_h2]:mb-3 [&_h2]:text-gray-800
                                    [&_h3]:text-lg [&_h3]:font-semibold [&_h3]:mb-2 [&_h3]:text-gray-700
                                    [&_p]:mb-2 [&_p]:text-gray-700 [&_p]:leading-relaxed
                                    [&_table]:w-full [&_table]:border-collapse [&_table]:my-4
                                    [&_td]:border [&_td]:border-gray-300 [&_td]:px-3 [&_td]:py-2 [&_td]:text-sm
                                    [&_th]:border [&_th]:border-gray-300 [&_th]:px-3 [&_th]:py-2 [&_th]:bg-gray-50 [&_th]:font-semibold
                                    [&_ul]:list-disc [&_ul]:pl-6 [&_ul]:mb-3
                                    [&_ol]:list-decimal [&_ol]:pl-6 [&_ol]:mb-3
                                    [&_li]:mb-1 [&_li]:text-gray-700
                                    [&_strong]:font-bold [&_em]:italic"
                                    dangerouslySetInnerHTML={{ __html: renderedHtml }}
                                />
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </div>,
        document.body
    );
};

export default DocumentViewer;
