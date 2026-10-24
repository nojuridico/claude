import React, { useEffect, useState } from 'react';
import { Download, Loader2 } from 'lucide-react';

import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import DocumentViewer from '../DocumentViewer';
import { baixarDocumentoDoAto, cabecalhos, urlDeDownloadDoDocumento, type DocumentoDoAto } from '../../services/societarioApi';

interface VisualizarDocumentoDoAtoProps {
    /** `null` = nada para mostrar; o componente não renderiza. */
    documento: DocumentoDoAto | null;
    onFechar: () => void;
}

/** pdf/docx o `DocumentViewer` já sabe renderizar; imagem (jpg/png, também
 * aceitos como via registrada) ganha o visualizador simples logo abaixo,
 * porque o `DocumentViewer` não cobre esse tipo. O resto cai no aviso de
 * "baixe para conferir" — nunca num visualizador quebrado. */
type TipoDePreview = 'pdf' | 'docx' | 'imagem' | null;

const tipoDePreview = (documento: DocumentoDoAto): TipoDePreview => {
    const mime = (documento.mime || '').toLowerCase();
    if (mime === 'application/pdf' || mime === 'application/x-pdf') return 'pdf';
    if (mime === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document') return 'docx';
    if (mime.startsWith('image/')) return 'imagem';
    return null;
};

/**
 * A visualização rápida de um documento do ato — hoje usada para a via
 * REGISTRADA, mas serve qualquer papel: abre o conteúdo em cima da tela, sem
 * navegar e sem baixar. Reaproveita o `DocumentViewer` (PDF/DOCX) já usado em
 * Documentos, Modelos e Biblioteca, e a rota de download que já existe em
 * `AtoDocumentoController::download` — nada de visualizador novo.
 */
export const VisualizarDocumentoDoAto: React.FC<VisualizarDocumentoDoAtoProps> = ({ documento, onFechar }) => {
    if (!documento) return null;

    const tipo = tipoDePreview(documento);
    const url = urlDeDownloadDoDocumento(documento);
    const titulo = documento.nome_original || 'Documento';

    if (tipo === 'pdf' || tipo === 'docx') {
        return (
            <DocumentViewer
                fileType={tipo}
                url={url}
                downloadUrl={url}
                token={localStorage.getItem('empresa_token') || undefined}
                title={titulo}
                onClose={onFechar}
            />
        );
    }

    if (tipo === 'imagem') {
        return <VisualizadorDeImagem documento={documento} url={url} titulo={titulo} onFechar={onFechar} />;
    }

    return <PreviewIndisponivel documento={documento} titulo={titulo} onFechar={onFechar} />;
};

/**
 * Imagem (jpg/png) é um papel válido de upload no módulo (`AtoDocumentoRequest
 * ::EXTENSOES`), mas o `DocumentViewer` só cobre pdf/docx/html — daqui pra
 * frente é só buscar o blob autenticado e mostrar, sem reinventar zoom nem
 * paginação, que uma imagem não tem.
 */
const VisualizadorDeImagem: React.FC<{
    documento: DocumentoDoAto;
    url: string;
    titulo: string;
    onFechar: () => void;
}> = ({ documento, url, titulo, onFechar }) => {
    const [carregando, setCarregando] = useState(true);
    const [erro, setErro] = useState<string | null>(null);
    const [blobUrl, setBlobUrl] = useState<string | null>(null);

    useEffect(() => {
        let objectUrl: string | null = null;
        let cancelado = false;

        (async () => {
            try {
                const resposta = await fetch(url, { headers: cabecalhos() });
                if (!resposta.ok) throw new Error();
                const blob = await resposta.blob();
                objectUrl = URL.createObjectURL(blob);
                if (!cancelado) setBlobUrl(objectUrl);
            } catch {
                if (!cancelado) setErro('Não foi possível carregar a imagem.');
            } finally {
                if (!cancelado) setCarregando(false);
            }
        })();

        return () => {
            cancelado = true;
            if (objectUrl) URL.revokeObjectURL(objectUrl);
        };
    }, [url]);

    return (
        <Dialog open onOpenChange={(aberto) => !aberto && onFechar()}>
            <DialogContent className="sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle className="truncate">{titulo}</DialogTitle>
                    <DialogDescription>Visualização rápida — o arquivo original não é alterado aqui.</DialogDescription>
                </DialogHeader>

                <div className="flex min-h-[40vh] max-h-[70vh] items-center justify-center overflow-auto rounded-md bg-muted p-2">
                    {carregando && <Loader2 className="size-8 animate-spin text-muted-foreground" />}
                    {erro && <p className="p-6 text-sm text-destructive">{erro}</p>}
                    {blobUrl && !erro && (
                        // eslint-disable-next-line jsx-a11y/img-redundant-alt
                        <img src={blobUrl} alt={titulo} className="max-h-[65vh] w-auto rounded bg-white object-contain shadow" />
                    )}
                </div>

                <div className="flex justify-end">
                    <Button variant="outline" size="sm" onClick={() => baixarDocumentoDoAto(documento)}>
                        <Download className="mr-1.5 size-4" /> Baixar
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    );
};

/** Mime fora dos quatro aceitos no upload (defensivo — não deveria acontecer). */
const PreviewIndisponivel: React.FC<{ documento: DocumentoDoAto; titulo: string; onFechar: () => void }> = ({
    documento,
    titulo,
    onFechar,
}) => (
    <Dialog open onOpenChange={(aberto) => !aberto && onFechar()}>
        <DialogContent className="sm:max-w-md">
            <DialogHeader>
                <DialogTitle className="truncate">{titulo}</DialogTitle>
                <DialogDescription>
                    Não há pré-visualização para este tipo de arquivo. Baixe o documento para conferir o conteúdo.
                </DialogDescription>
            </DialogHeader>

            <div className="flex justify-end">
                <Button variant="outline" size="sm" onClick={() => baixarDocumentoDoAto(documento)}>
                    <Download className="mr-1.5 size-4" /> Baixar
                </Button>
            </div>
        </DialogContent>
    </Dialog>
);

export default VisualizarDocumentoDoAto;
