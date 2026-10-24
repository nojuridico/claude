import React, { useState, useEffect, useCallback, useRef } from 'react';
import { Save, Loader2, FileText, Eye, EyeOff, ArrowLeft } from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import RichTextEditor from './RichTextEditor';
import { Button } from '../../components/ui/button';

interface Props {
    documentoId: number;
    titulo: string;
    token: string;
    onClose?: () => void;
    onSaved?: () => void;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const DocumentEditor: React.FC<Props> = ({ documentoId, titulo, token, onClose, onSaved }) => {
    const navigate = useNavigate();
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [hasChanges, setHasChanges] = useState(false);
    const [initialContent, setInitialContent] = useState('');
    const htmlRef = useRef('');

    // Preview state
    const [showPreview, setShowPreview] = useState(true);
    const [previewContent, setPreviewContent] = useState('');
    const previewTimeoutRef = useRef<ReturnType<typeof setTimeout> | null>(null);

    useEffect(() => {
        loadContent();
    }, [documentoId]);

    const loadContent = async () => {
        try {
            setLoading(true);
            setError(null);
            const res = await fetch(`${API_URL}/empresa/documentos/${documentoId}/conteudo?reconvert=1`, {
                headers: { 'Authorization': `Bearer ${token}`, 'Accept': 'application/json' },
            });
            if (!res.ok) throw new Error('Erro ao carregar conteúdo');
            const data = await res.json();
            setInitialContent(data.html || '');
            htmlRef.current = data.html || '';
        } catch (err: any) {
            setError(err.message || 'Erro ao carregar');
        } finally {
            setLoading(false);
        }
    };

    const updatePreview = useCallback(() => {
        setPreviewContent(htmlRef.current);
    }, []);

    const handleChange = useCallback((html: string) => {
        htmlRef.current = html;
        setHasChanges(true);
        // Debounced live preview update
        if (previewTimeoutRef.current) clearTimeout(previewTimeoutRef.current);
        previewTimeoutRef.current = setTimeout(() => {
            if (showPreview) updatePreview();
        }, 300);
    }, [updatePreview, showPreview]);

    const handleSave = useCallback(async () => {
        try {
            setSaving(true);
            const res = await fetch(`${API_URL}/empresa/documentos/${documentoId}/conteudo`, {
                method: 'PUT',
                headers: {
                    'Authorization': `Bearer ${token}`,
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                },
                body: JSON.stringify({ conteudo_html: htmlRef.current }),
            });
            if (!res.ok) {
                const data = await res.json().catch(() => ({}));
                throw new Error(data.message || 'Erro ao salvar');
            }
            setHasChanges(false);
            toast.success('Documento salvo com sucesso!');
            onSaved?.();
        } catch (err: any) {
            toast.error(err.message || 'Erro ao salvar');
        } finally {
            setSaving(false);
        }
    }, [documentoId, token, onSaved]);

    // Show preview when content loads or preview toggled on
    useEffect(() => {
        if (!loading && !error && showPreview) {
            updatePreview();
        }
    }, [loading, error, showPreview]);

    // Ctrl+S
    useEffect(() => {
        const handleKeyDown = (e: KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && e.key === 's') {
                e.preventDefault();
                handleSave();
            }
        };
        window.addEventListener('keydown', handleKeyDown);
        return () => window.removeEventListener('keydown', handleKeyDown);
    }, [handleSave]);

    const handleClose = () => {
        if (hasChanges && !window.confirm('Você tem alterações não salvas. Deseja sair?')) return;
        if (onClose) onClose();
        else navigate('/arquivos');
    };

    return (
        <div className="fixed inset-0 z-[100] bg-muted flex flex-col">
            {/* Header */}
            <div className="flex items-center justify-between px-4 py-2 bg-card border-b border-border shadow-sm shrink-0">
                <div className="flex items-center gap-3">
                    <Button onClick={handleClose} variant="secondary" size="sm" title="Voltar para Arquivos">
                        <ArrowLeft size={14} />
                        Voltar
                    </Button>
                    <div className="h-5 w-px bg-border" />
                    <FileText size={20} className="text-primary" />
                    <div>
                        <h2 className="text-sm font-bold text-foreground truncate max-w-md">Editar: {titulo}</h2>
                        <p className="text-[11px] text-muted-foreground">
                            {hasChanges ? 'Alterações não salvas' : 'Salvo'}
                            {' · '}Ctrl+S para salvar
                        </p>
                    </div>
                </div>
                <div className="flex items-center gap-2">
                    <Button onClick={() => setShowPreview(!showPreview)} variant={showPreview ? 'default' : 'secondary'} size="sm">
                        {showPreview ? <EyeOff size={14} /> : <Eye size={14} />}
                        {showPreview ? 'Ocultar Preview' : 'Mostrar Preview'}
                    </Button>
                    <Button onClick={handleSave} disabled={saving || !hasChanges} size="sm">
                        {saving ? <Loader2 size={14} className="animate-spin" /> : <Save size={14} />}
                        Salvar
                    </Button>
                </div>
            </div>

            {/* Content: Split View */}
            <div className="flex-1 flex overflow-hidden">
                {loading ? (
                    <div className="flex-1 flex flex-col items-center justify-center gap-3">
                        <Loader2 size={32} className="animate-spin text-primary" />
                        <p className="text-sm text-muted-foreground">Carregando conteúdo...</p>
                    </div>
                ) : error ? (
                    <div className="flex-1 flex flex-col items-center justify-center gap-3">
                        <div className="text-destructive text-center">
                            <p className="font-bold">Erro</p>
                            <p className="text-sm mt-1">{error}</p>
                        </div>
                    </div>
                ) : (
                    <>
                        {/* Editor Panel */}
                        <div className={`flex flex-col overflow-hidden ${showPreview ? 'w-1/2' : 'w-full'} transition-all`}>
                            <div className="px-3 py-1.5 bg-muted border-b border-border text-[11px] text-muted-foreground font-medium shrink-0">
                                Editor
                            </div>
                            <div className="flex-1 overflow-hidden">
                                <RichTextEditor
                                    content={initialContent}
                                    onChange={handleChange}
                                    showPageSettings={false}
                                    placeholder="Comece a editar o documento..."
                                />
                            </div>
                        </div>

                        {/* Preview Panel */}
                        {showPreview && (
                            <div className="w-1/2 flex flex-col border-l border-border bg-muted overflow-hidden">
                                <div className="px-3 py-1.5 bg-muted border-b border-border text-[11px] text-muted-foreground font-medium shrink-0">
                                    Preview
                                </div>
                                <div className="flex-1 overflow-auto" style={{ background: '#e5e7eb' }}>
                                    <div
                                        className="preview-word-page"
                                        dangerouslySetInnerHTML={{ __html: previewContent }}
                                    />
                                    <style>{`
                                        .preview-word-page {
                                            background: #fff !important;
                                            width: 21cm !important;
                                            min-height: 29.7cm !important;
                                            margin: 16px auto !important;
                                            padding: 2.5cm 3cm !important;
                                            box-shadow: 0 2px 12px rgba(0,0,0,0.10) !important;
                                            border-radius: 2px !important;
                                            box-sizing: border-box !important;
                                            font-family: Calibri, 'Segoe UI', Arial, sans-serif !important;
                                            font-size: 11pt !important;
                                            line-height: 1.5 !important;
                                            color: #222 !important;
                                            word-wrap: break-word !important;
                                            overflow-wrap: break-word !important;
                                        }
                                        .preview-word-page table { border-collapse: collapse !important; width: 100% !important; margin: 6pt 0 !important; }
                                        .preview-word-page td, .preview-word-page th { padding: 4px 8px !important; vertical-align: top !important; border: 1px solid #ccc !important; font-family: Calibri, 'Segoe UI', Arial, sans-serif !important; }
                                        .preview-word-page img { max-width: 100% !important; }
                                        .preview-word-page h1 { font-size: 18pt !important; margin: 14pt 0 6pt !important; font-weight: bold !important; font-family: Calibri, 'Segoe UI', Arial, sans-serif !important; }
                                        .preview-word-page h2 { font-size: 14pt !important; margin: 12pt 0 4pt !important; font-weight: bold !important; font-family: Calibri, 'Segoe UI', Arial, sans-serif !important; }
                                        .preview-word-page h3 { font-size: 12pt !important; margin: 10pt 0 4pt !important; font-weight: bold !important; font-family: Calibri, 'Segoe UI', Arial, sans-serif !important; }
                                        .preview-word-page p { margin: 4pt 0 !important; font-family: Calibri, 'Segoe UI', Arial, sans-serif !important; }
                                        .preview-word-page ul, .preview-word-page ol { margin: 4pt 0 !important; padding-left: 24pt !important; }
                                        .preview-word-page li { margin: 2pt 0 !important; }
                                        .preview-word-page strong, .preview-word-page b { font-weight: bold !important; }
                                        .preview-word-page em, .preview-word-page i { font-style: italic !important; }
                                        .preview-word-page u { text-decoration: underline !important; }
                                        .preview-word-page blockquote { border-left: 3px solid #ccc !important; margin: 8pt 0 !important; padding: 4pt 12pt !important; color: #555 !important; }
                                        .preview-word-page hr { border: none !important; border-top: 1px solid #ddd !important; margin: 12pt 0 !important; }
                                        .preview-word-page span { font-family: inherit !important; }
                                    `}</style>
                                </div>
                            </div>
                        )}
                    </>
                )}
            </div>
        </div>
    );
};

export default DocumentEditor;
