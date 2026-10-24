import React, { useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Download, ExternalLink, Eye, FileText, Link2, Loader2, Search, Trash2, Upload } from 'lucide-react';
import { toast } from 'sonner';

import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { cn } from '../../../lib/utils';
import {
    EXTENSOES_ACEITAS,
    ErroApi,
    PAPEIS_DE_DOCUMENTO,
    TAMANHO_MAXIMO_MB,
    baixarDocumentoDoAto,
    buscarDocumentosDaEmpresa,
    enviarDocumentoDoAto,
    excluirDocumentoDoAto,
    formatarDataHora,
    formatarTamanho,
    vincularMinuta,
    type AtoCompleto,
    type DocumentoDaEmpresa,
    type DocumentoDoAto,
    type DocumentosPorPapel,
    type PapelDocumento,
} from '../../services/societarioApi';
import { VisualizarDocumentoDoAto } from './VisualizarDocumentoDoAto';

interface AtoDocumentosProps {
    ato: AtoCompleto;
    documentos: DocumentosPorPapel;
    podeEditar: boolean;
    onMudou: () => void;
}

/**
 * Os documentos do ato, por papel.
 *
 * `assinado`, `registrado` e `anexo` só sobem por upload (com barra de
 * progresso). `minuta` tem os DOIS caminhos, de propósito — o cliente apontou
 * que a minuta nem sempre nasce dentro da plataforma: às vezes é só um Word
 * simples que vem do contador, do cartório ou de outro escritório.
 *
 * - **Vincular**: aponta para um Documento que já existe no módulo Documentos
 *   — ganha editor OnlyOffice, PDF e assinatura eletrônica.
 * - **Enviar arquivo**: sobe um arquivo pronto direto, sem passar pelo módulo
 *   Documentos — fica só leitura (baixar/visualizar), sem editor nem
 *   assinatura eletrônica pela casa, porque não existe um Documento por trás.
 *
 * Os dois convivem no mesmo papel: a versão "ativa" é sempre a de maior
 * versão, venha ela de vínculo ou de upload — reenviar nunca substitui, vira
 * `versão + 1`, e as anteriores ficam listadas como histórico.
 */
export const AtoDocumentos: React.FC<AtoDocumentosProps> = ({ ato, documentos, podeEditar, onMudou }) => {
    const navigate = useNavigate();
    const [enviando, setEnviando] = useState<PapelDocumento | null>(null);
    const [progresso, setProgresso] = useState(0);
    const [vinculando, setVinculando] = useState(false);
    const [modalMinuta, setModalMinuta] = useState(false);
    const [visualizando, setVisualizando] = useState<DocumentoDoAto | null>(null);
    const inputs = useRef<Partial<Record<PapelDocumento, HTMLInputElement | null>>>({});

    const atoEncerrado = ato.status === 'concluido' || ato.status === 'cancelado';

    const enviar = async (papel: PapelDocumento, arquivo: File) => {
        if (arquivo.size > TAMANHO_MAXIMO_MB * 1024 * 1024) {
            toast.error(`O arquivo deve ter no máximo ${TAMANHO_MAXIMO_MB} MB.`);
            return;
        }
        setEnviando(papel);
        setProgresso(0);
        try {
            const resposta = await enviarDocumentoDoAto(ato.id, papel, arquivo, setProgresso);
            toast.success(resposta.message || 'Documento anexado.');
            onMudou();
        } catch (erro) {
            // `ato_concluido`, `ato_cancelado`, mimes, tamanho — mensagem do backend.
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao enviar o arquivo.');
        } finally {
            setEnviando(null);
            setProgresso(0);
        }
    };

    const baixar = async (documento: DocumentoDoAto) => {
        try {
            await baixarDocumentoDoAto(documento);
        } catch (erro) {
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao baixar o documento.');
        }
    };

    const excluir = async (documento: DocumentoDoAto) => {
        if (!window.confirm('Remover este anexo? A ação não pode ser desfeita.')) return;
        try {
            const resposta = await excluirDocumentoDoAto(ato.id, documento.id);
            toast.success(resposta.message || 'Anexo removido.');
            onMudou();
        } catch (erro) {
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao remover o anexo.');
        }
    };

    return (
        <>
            <div className="grid gap-4 lg:grid-cols-2">
                {PAPEIS_DE_DOCUMENTO.map(({ valor: papel, rotulo, ajuda }) => {
                    const lista = documentos[papel] ?? [];
                    const ehMinuta = papel === 'minuta';

                    return (
                        <Card key={papel} className="shadow-none">
                            <CardHeader className="border-b pb-3">
                                <div className="flex items-start justify-between gap-2">
                                    <div>
                                        <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">
                                            {rotulo}
                                            {lista.length > 0 && (
                                                <span className="ml-1.5 text-muted-foreground/60">({lista.length})</span>
                                            )}
                                        </CardTitle>
                                        <p className="mt-1 text-[11px] text-muted-foreground/80">{ajuda}</p>
                                    </div>
                                    {podeEditar && !atoEncerrado && (
                                        <div className="flex shrink-0 items-center gap-1.5">
                                            {ehMinuta && (
                                                <Button variant="outline" size="sm" onClick={() => setModalMinuta(true)}>
                                                    <Link2 className="mr-1.5 size-4" /> Vincular
                                                </Button>
                                            )}
                                            <input
                                                ref={(el) => { inputs.current[papel] = el; }}
                                                type="file"
                                                className="hidden"
                                                accept={EXTENSOES_ACEITAS}
                                                onChange={(e) => {
                                                    const arquivo = e.target.files?.[0];
                                                    e.target.value = '';
                                                    if (arquivo) enviar(papel, arquivo);
                                                }}
                                            />
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                disabled={enviando !== null}
                                                onClick={() => inputs.current[papel]?.click()}
                                            >
                                                {enviando === papel ? (
                                                    <Loader2 className="mr-1.5 size-4 animate-spin" />
                                                ) : (
                                                    <Upload className="mr-1.5 size-4" />
                                                )}
                                                {/* Arquivo externo: sem Documento por trás, fica só leitura —
                                                    ver o comentário do componente para o porquê dos dois caminhos. */}
                                                {ehMinuta ? 'Enviar arquivo' : 'Enviar'}
                                            </Button>
                                        </div>
                                    )}
                                </div>
                            </CardHeader>

                            <CardContent className="p-0">
                                {enviando === papel && (
                                    <div className="px-5 py-3">
                                        <div className="h-1.5 w-full overflow-hidden rounded-full bg-muted">
                                            <div className="h-full rounded-full bg-primary transition-all" style={{ width: `${progresso}%` }} />
                                        </div>
                                        <p className="mt-1 text-[11px] text-muted-foreground">Enviando… {progresso}%</p>
                                    </div>
                                )}

                                {lista.length === 0 ? (
                                    <p className="px-5 py-6 text-center text-xs text-muted-foreground">
                                        {ehMinuta
                                            ? 'Nenhuma minuta ainda. Vincule um Documento do módulo Documentos ou envie um arquivo externo pronto.'
                                            : 'Nenhum documento neste papel.'}
                                    </p>
                                ) : (
                                    <div className="divide-y divide-border">
                                        {lista.map((documento) => (
                                            <div key={documento.id} className={cn('flex items-center gap-3 px-5 py-3', !documento.ativo && 'opacity-60')}>
                                                <FileText className="size-4 shrink-0 text-muted-foreground" />
                                                <div className="min-w-0 flex-1">
                                                    <p className="truncate text-sm">
                                                        {documento.nome_original || `Documento #${documento.documento_id ?? documento.id}`}
                                                    </p>
                                                    <p className="truncate text-[11px] text-muted-foreground">
                                                        v{documento.versao}
                                                        {documento.tamanho ? ` · ${formatarTamanho(documento.tamanho)}` : ''}
                                                        {documento.uploaded_by ? ` · ${documento.uploaded_by.nome}` : ''}
                                                        {` · ${formatarDataHora(documento.criado_em)}`}
                                                    </p>
                                                </div>
                                                {/* Só a minuta tem os dois caminhos — o rótulo diz de cara qual é
                                                    este: vinculado (editável/assinável) ou arquivo externo (só
                                                    leitura), pra ninguém clicar em "abrir no editor" torcendo pra
                                                    funcionar num arquivo que não tem Documento por trás. */}
                                                {ehMinuta && (
                                                    documento.documento_id ? (
                                                        <Badge variant="outline" className="border-transparent bg-primary/10 text-[10px] font-bold text-primary" title="Documento interno — editável no OnlyOffice e assinável">
                                                            VINCULADO
                                                        </Badge>
                                                    ) : (
                                                        <Badge variant="outline" className="border-transparent bg-muted text-[10px] font-bold text-muted-foreground" title="Arquivo enviado de fora da plataforma — só leitura, sem editor nem assinatura eletrônica pela casa">
                                                            ARQUIVO EXTERNO
                                                        </Badge>
                                                    )
                                                )}
                                                {documento.ativo ? (
                                                    <Badge variant="outline" className="border-transparent bg-success/10 text-[10px] font-bold text-success">
                                                        ATUAL
                                                    </Badge>
                                                ) : (
                                                    <Badge variant="outline" className="border-transparent bg-muted text-[10px] font-bold text-muted-foreground">
                                                        HISTÓRICO
                                                    </Badge>
                                                )}
                                                {ehMinuta && documento.documento_id && (
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        title="Abrir no editor do módulo Documentos"
                                                        onClick={() => navigate(`/documentos/${documento.documento_id}/editar-onlyoffice`)}
                                                    >
                                                        <ExternalLink className="size-4" />
                                                    </Button>
                                                )}
                                                {/* Só a via registrada ganha o atalho de leitura — é o item que o
                                                    cliente pediu: conferir sem baixar o que vale perante o órgão. */}
                                                {papel === 'registrado' && (
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        title="Visualização rápida"
                                                        onClick={() => setVisualizando(documento)}
                                                    >
                                                        <Eye className="size-4" />
                                                    </Button>
                                                )}
                                                <Button variant="ghost" size="sm" title="Baixar" onClick={() => baixar(documento)}>
                                                    <Download className="size-4" />
                                                </Button>
                                                {papel === 'anexo' && podeEditar && !atoEncerrado && (
                                                    <Button variant="ghost" size="sm" className="text-destructive" title="Remover anexo" onClick={() => excluir(documento)}>
                                                        <Trash2 className="size-4" />
                                                    </Button>
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </CardContent>
                        </Card>
                    );
                })}
            </div>

            <VincularMinutaModal
                aberto={modalMinuta}
                onFechar={() => setModalMinuta(false)}
                ocupado={vinculando}
                onEscolher={async (documento) => {
                    setVinculando(true);
                    try {
                        const resposta = await vincularMinuta(ato.id, documento.id);
                        toast.success(resposta.message || 'Minuta vinculada.');
                        setModalMinuta(false);
                        onMudou();
                    } catch (erro) {
                        toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao vincular a minuta.');
                    } finally {
                        setVinculando(false);
                    }
                }}
            />

            <VisualizarDocumentoDoAto documento={visualizando} onFechar={() => setVisualizando(null)} />
        </>
    );
};

interface VincularMinutaModalProps {
    aberto: boolean;
    onFechar: () => void;
    ocupado: boolean;
    onEscolher: (documento: DocumentoDaEmpresa) => void;
}

/**
 * Busca na listagem de Documentos da empresa. A rota é do módulo Documentos e
 * exige `arquivos.visualizar` — quem não a tem recebe a explicação em vez de
 * uma lista vazia que parece "não há documentos".
 */
const VincularMinutaModal: React.FC<VincularMinutaModalProps> = ({ aberto, onFechar, ocupado, onEscolher }) => {
    const [termo, setTermo] = useState('');
    const [resultados, setResultados] = useState<DocumentoDaEmpresa[]>([]);
    const [buscando, setBuscando] = useState(false);
    const [erro, setErro] = useState<string | null>(null);

    useEffect(() => {
        if (!aberto) { setTermo(''); setResultados([]); setErro(null); return; }
        const id = setTimeout(async () => {
            setBuscando(true);
            setErro(null);
            try {
                setResultados(await buscarDocumentosDaEmpresa(termo.trim()));
            } catch (e) {
                setErro(e instanceof ErroApi ? e.message : 'Erro ao buscar os documentos.');
                setResultados([]);
            } finally {
                setBuscando(false);
            }
        }, 350);
        return () => clearTimeout(id);
    }, [aberto, termo]);

    return (
        <Dialog open={aberto} onOpenChange={(v) => !v && onFechar()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Vincular minuta</DialogTitle>
                    <DialogDescription>
                        Escolha um Documento que já existe no módulo Documentos — ele ganha editor OnlyOffice, PDF e
                        assinatura. Para criar um novo, gere-o em Documentos e volte aqui. Se a minuta é um arquivo
                        pronto vindo de fora da plataforma, feche esta janela e use "Enviar arquivo" em vez de vincular.
                    </DialogDescription>
                </DialogHeader>

                <div className="relative">
                    <Search className="absolute left-2.5 top-2.5 size-4 text-muted-foreground" />
                    <Input value={termo} onChange={(e) => setTermo(e.target.value)} placeholder="Buscar por título…" className="pl-8" />
                    {buscando && <Loader2 className="absolute right-2.5 top-2.5 size-4 animate-spin text-muted-foreground" />}
                </div>

                {erro ? (
                    <p className="rounded-md border border-warning/40 bg-warning/5 p-3 text-xs text-muted-foreground">{erro}</p>
                ) : (
                    <div className="max-h-72 divide-y divide-border overflow-y-auto rounded-md border border-border">
                        {resultados.length === 0 && !buscando ? (
                            <p className="p-4 text-center text-xs text-muted-foreground">Nenhum documento encontrado.</p>
                        ) : (
                            resultados.map((documento) => (
                                <button
                                    key={documento.id}
                                    type="button"
                                    disabled={ocupado}
                                    onClick={() => onEscolher(documento)}
                                    className="flex w-full items-center gap-2 px-3 py-2 text-left hover:bg-muted disabled:opacity-50"
                                >
                                    <FileText className="size-4 shrink-0 text-muted-foreground" />
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm">{documento.titulo}</p>
                                        <p className="truncate text-[11px] text-muted-foreground">
                                            {documento.tipo_arquivo || '—'}
                                            {documento.status ? ` · ${documento.status}` : ''}
                                        </p>
                                    </div>
                                </button>
                            ))
                        )}
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
};

export default AtoDocumentos;
