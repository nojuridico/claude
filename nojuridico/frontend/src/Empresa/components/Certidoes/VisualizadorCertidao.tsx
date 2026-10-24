import React, { useEffect, useRef, useState } from 'react';
import { AlertCircle, Download, Loader2, RotateCcw } from 'lucide-react';

import { Button } from '../../../components/ui/button';
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetDescription } from '../../../components/ui/sheet';

interface VisualizadorCertidaoProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    certidaoId: number | null;
    /** Nome exibido no título do painel e usado para o download. */
    nome?: string | null;
    getToken: () => string | null;
    apiUrl: string;
}

/**
 * D6 — painel lateral que mostra a certidão dentro do sistema, sem depender
 * de abrir o link de download numa aba nova. Busca `GET certidoes/{id}/arquivo`
 * com o token (a rota exige auth, então não dá para simplesmente apontar um
 * `<iframe src>` para ela) e monta um blob local para o `<iframe>`/`<img>`.
 */
export const VisualizadorCertidao: React.FC<VisualizadorCertidaoProps> = ({ open, onOpenChange, certidaoId, nome, getToken, apiUrl }) => {
    const [carregando, setCarregando] = useState(false);
    const [erro, setErro] = useState<string | null>(null);
    const [blobUrl, setBlobUrl] = useState<string | null>(null);
    const [tipoConteudo, setTipoConteudo] = useState<string>('');
    const blobUrlRef = useRef<string | null>(null);

    const empresaAtiva = () => {
        try {
            return JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
        } catch {
            return {};
        }
    };

    const limparBlob = () => {
        if (blobUrlRef.current) {
            URL.revokeObjectURL(blobUrlRef.current);
            blobUrlRef.current = null;
        }
        setBlobUrl(null);
    };

    const carregar = async () => {
        if (!certidaoId) return;
        setCarregando(true);
        setErro(null);
        limparBlob();
        try {
            const ea = empresaAtiva();
            const resp = await fetch(`${apiUrl}/empresa/certidoes/${certidaoId}/arquivo`, {
                headers: {
                    Authorization: `Bearer ${getToken()}`,
                    'X-Empresa-Id': String(ea?.id ?? ''),
                },
            });
            if (!resp.ok) {
                setErro(resp.status === 404 ? 'Esta certidão não tem um arquivo anexado.' : 'Não foi possível carregar o arquivo.');
                return;
            }
            const blob = await resp.blob();
            const url = URL.createObjectURL(blob);
            blobUrlRef.current = url;
            setBlobUrl(url);
            setTipoConteudo(resp.headers.get('content-type') || blob.type || '');
        } catch {
            setErro('Erro de conexão ao carregar o arquivo.');
        } finally {
            setCarregando(false);
        }
    };

    useEffect(() => {
        if (open && certidaoId) {
            carregar();
        }
        if (!open) {
            limparBlob();
            setErro(null);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, certidaoId]);

    // Revoga o blob também quando o componente desmontar com o painel aberto.
    useEffect(() => () => limparBlob(), []);

    const ehImagem = tipoConteudo.startsWith('image/');
    const ehPdf = tipoConteudo.includes('pdf');

    const handleDownload = () => {
        if (!blobUrl) return;
        const a = document.createElement('a');
        a.href = blobUrl;
        const extensao = ehImagem ? (tipoConteudo.split('/')[1] || 'jpg') : 'pdf';
        a.download = `${(nome || 'certidao').replace(/[^\w\-. ]/g, '_')}.${extensao}`;
        document.body.appendChild(a);
        a.click();
        a.remove();
    };

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent side="right" className="w-full sm:max-w-2xl">
                <SheetHeader>
                    <SheetTitle className="truncate">{nome || 'Visualizar certidão'}</SheetTitle>
                    <SheetDescription>Visualização do arquivo anexado — o download continua disponível abaixo.</SheetDescription>
                </SheetHeader>

                <div className="flex min-h-0 flex-1 flex-col gap-3 overflow-hidden px-4 pb-4">
                    <div className="flex items-center justify-end gap-2">
                        <Button variant="outline" size="sm" onClick={handleDownload} disabled={!blobUrl}>
                            <Download size={14} /> Baixar
                        </Button>
                    </div>

                    <div className="relative flex-1 overflow-hidden rounded-md border border-border bg-muted/30">
                        {carregando && (
                            <div className="absolute inset-0 flex flex-col items-center justify-center gap-2">
                                <Loader2 size={28} className="animate-spin text-muted-foreground" />
                                <p className="text-sm text-muted-foreground">Carregando arquivo…</p>
                            </div>
                        )}

                        {!carregando && erro && (
                            <div className="absolute inset-0 flex flex-col items-center justify-center gap-3 p-6 text-center">
                                <AlertCircle size={28} className="text-destructive" />
                                <p className="text-sm text-muted-foreground">{erro}</p>
                                <Button variant="outline" size="sm" onClick={carregar}>
                                    <RotateCcw size={14} /> Tentar de novo
                                </Button>
                            </div>
                        )}

                        {!carregando && !erro && blobUrl && (
                            ehImagem ? (
                                <div className="flex h-full items-center justify-center overflow-auto p-2">
                                    <img src={blobUrl} alt={nome || 'Certidão'} className="max-h-full max-w-full object-contain" />
                                </div>
                            ) : (
                                <iframe title={nome || 'Certidão'} src={blobUrl} className="h-full w-full" />
                            )
                        )}

                        {!carregando && !erro && !blobUrl && !ehPdf && (
                            <div className="absolute inset-0 flex items-center justify-center p-6 text-center text-sm text-muted-foreground">
                                Nenhum arquivo para exibir.
                            </div>
                        )}
                    </div>
                </div>
            </SheetContent>
        </Sheet>
    );
};

export default VisualizadorCertidao;
