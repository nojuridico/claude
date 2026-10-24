import React, { useState } from 'react';
import { AlertTriangle, FileSearch, Loader2, ScanSearch, ShieldAlert } from 'lucide-react';
import { toast } from 'sonner';

import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card';
import { cn } from '../../../lib/utils';
import {
    ErroApi,
    conferirAto,
    formatarDataHora,
    mensagemDeErro,
    type AtoConferencia,
    type DiferencaIgnorada,
    type DivergenciaEstruturada,
    type DivergenciaTexto,
} from '../../services/societarioApi';

interface ConferenciaPainelProps {
    atoId: number;
    conferencia: AtoConferencia | null;
    /** `societario.editar` — o mesmo gate de anexar o documento que torna a conferência possível. */
    podeConferir: boolean;
    /** A tela recarrega o ato inteiro depois de conferir, para `ultima_conferencia` vir atualizada. */
    onConferido: () => unknown;
}

/** Rótulo em pt-BR para os campos que o §14 lista — sobra qualquer outro nome que a IA use. */
const ROTULO_DO_CAMPO: Record<string, string> = {
    endereco: 'Endereço',
    capital: 'Capital social',
    socios: 'Sócios',
    quadro_societario: 'Quadro societário',
    administracao: 'Administração',
    objeto: 'Objeto social',
    objeto_social: 'Objeto social',
    razao_social: 'Razão social',
};

const rotuloDoCampo = (campo: string) => ROTULO_DO_CAMPO[campo] ?? campo.replace(/_/g, ' ');

/** Um par lado a lado: o que um documento diz vs. o que o outro diz. */
const DivergenciaLinha: React.FC<{
    titulo: React.ReactNode;
    rotuloEsquerda: string;
    esquerda: string;
    rotuloDireita: string;
    direita: string;
    comentario: string;
}> = ({ titulo, rotuloEsquerda, esquerda, rotuloDireita, direita, comentario }) => (
    <div className="rounded-md border border-warning/30 bg-warning/5 p-3">
        {titulo}
        <div className="mt-2 grid gap-2 sm:grid-cols-2">
            <div>
                <p className="text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">{rotuloEsquerda}</p>
                <p className="mt-0.5 whitespace-pre-wrap break-words text-xs text-foreground">{esquerda || '—'}</p>
            </div>
            <div>
                <p className="text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">{rotuloDireita}</p>
                <p className="mt-0.5 whitespace-pre-wrap break-words text-xs text-foreground">{direita || '—'}</p>
            </div>
        </div>
        {comentario && <p className="mt-2 text-xs text-muted-foreground">{comentario}</p>}
    </div>
);

/**
 * O painel de conferência do ato (C3, §14) — duas listas, texto e campos
 * estruturados, cada divergência mostrando o que o documento REGISTRADO diz
 * ao lado do que a MINUTA/base estruturada diz.
 *
 * O ponto que não pode se perder aqui: isto informa, não decide. Nada nesta
 * tela impede validar o ato — o aviso mora só no `ValidarAtoModal`, e mesmo
 * lá é aviso, não bloqueio. Uma divergência "some" só quando alguém decide
 * que ela não importa; este painel nunca decide isso por ninguém.
 */
export const ConferenciaPainel: React.FC<ConferenciaPainelProps> = ({ atoId, conferencia, podeConferir, onConferido }) => {
    const [conferindo, setConferindo] = useState(false);
    const [erro, setErro] = useState<ErroApi | null>(null);

    const conferir = async () => {
        setConferindo(true);
        setErro(null);
        try {
            const resposta = await conferirAto(atoId);
            toast.success(resposta.message);
        } catch (e) {
            if (e instanceof ErroApi) {
                setErro(e);
                toast.error(mensagemDeErro(e, 'Não foi possível conferir o documento registrado.'));
            } else {
                toast.error('Erro de conexão com o servidor.');
            }
        } finally {
            await onConferido();
            setConferindo(false);
        }
    };

    const divergenciasTexto: DivergenciaTexto[] = conferencia?.divergencias_texto ?? [];
    const divergenciasEstruturadas: DivergenciaEstruturada[] = conferencia?.divergencias_estruturadas ?? [];
    const diferencasIgnoradas: DiferencaIgnorada[] = conferencia?.diferencas_ignoradas ?? [];

    return (
        <div className="space-y-4">
            <Card className="shadow-none">
                <CardHeader className="flex flex-row items-center justify-between border-b pb-3">
                    <div>
                        <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">
                            Conferência com a minuta
                        </CardTitle>
                        <p className="mt-1 text-xs text-muted-foreground">
                            Compara o documento registrado com a minuta aprovada e aponta o que muda no texto e nos
                            dados. Isto é um aviso — a decisão de validar continua sendo sua.
                        </p>
                    </div>
                    {podeConferir && (
                        <Button size="sm" onClick={conferir} disabled={conferindo}>
                            {conferindo ? <Loader2 className="mr-2 size-4 animate-spin" /> : <ScanSearch className="mr-2 size-4" />}
                            Conferir com a minuta
                        </Button>
                    )}
                </CardHeader>
                <CardContent className="space-y-4 p-5">
                    {erro && (
                        <Alert variant="destructive">
                            <AlertTriangle className="size-4" />
                            <AlertTitle>Não foi possível conferir</AlertTitle>
                            <AlertDescription>{mensagemDeErro(erro, 'Tente novamente.')}</AlertDescription>
                        </Alert>
                    )}

                    {!conferencia ? (
                        <div className="py-10 text-center">
                            <FileSearch className="mx-auto mb-2 size-8 text-muted-foreground/30" />
                            <p className="text-sm text-muted-foreground">Nenhuma conferência realizada ainda.</p>
                            <p className="mt-1 text-xs text-muted-foreground/70">
                                Anexe a minuta e o documento registrado nos documentos do ato e clique em "Conferir com
                                a minuta".
                            </p>
                        </div>
                    ) : (
                        <div className="space-y-4">
                            <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                <Badge
                                    variant="outline"
                                    className={cn(
                                        'border-transparent text-[10px] font-bold uppercase',
                                        conferencia.status === 'valida' ? 'bg-success/10 text-success' : 'bg-destructive/10 text-destructive'
                                    )}
                                >
                                    {conferencia.status === 'valida' ? 'Conferida' : 'Resposta inválida'}
                                </Badge>
                                <span>
                                    {conferencia.conferida_por_usuario ? `por ${conferencia.conferida_por_usuario.nome} · ` : ''}
                                    {formatarDataHora(conferencia.criado_em)}
                                    {conferencia.modelo ? ` · modelo ${conferencia.modelo}` : ''}
                                </span>
                            </div>

                            {conferencia.status === 'invalida' ? (
                                <Alert variant="destructive">
                                    <ShieldAlert className="size-4" />
                                    <AlertTitle>A resposta da IA não seguiu o formato esperado</AlertTitle>
                                    <AlertDescription>
                                        <p>Nenhuma divergência foi registrada nesta tentativa. Clique em "Conferir com a minuta" de novo.</p>
                                        {conferencia.erros && conferencia.erros.length > 0 && (
                                            <ul className="mt-1.5 list-disc pl-4">
                                                {conferencia.erros.map((e, i) => (
                                                    <li key={i}>{e}</li>
                                                ))}
                                            </ul>
                                        )}
                                    </AlertDescription>
                                </Alert>
                            ) : (
                                <>
                                    {conferencia.resumo && (
                                        <p className="rounded-md border border-border bg-muted/30 p-3 text-xs text-foreground">
                                            {conferencia.resumo}
                                        </p>
                                    )}

                                    {conferencia.tem_divergencia_estruturada && (
                                        <Alert className="border-warning/40 bg-warning/5">
                                            <AlertTriangle className="size-4 text-warning" />
                                            <AlertTitle>Há divergência em campos estruturados</AlertTitle>
                                            <AlertDescription>
                                                Confira a lista abaixo antes de validar o registro — a validação não é bloqueada por
                                                isto, mas o aviso também aparece lá.
                                            </AlertDescription>
                                        </Alert>
                                    )}

                                    <div>
                                        <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                            Divergências de campos estruturados ({divergenciasEstruturadas.length})
                                        </p>
                                        {divergenciasEstruturadas.length === 0 ? (
                                            <p className="text-xs text-muted-foreground">Nenhuma divergência de dados encontrada.</p>
                                        ) : (
                                            <div className="space-y-2">
                                                {divergenciasEstruturadas.map((d, i) => (
                                                    <DivergenciaLinha
                                                        key={i}
                                                        titulo={
                                                            <p className="text-xs font-semibold text-foreground">{rotuloDoCampo(d.campo)}</p>
                                                        }
                                                        rotuloEsquerda="O documento registrado diz"
                                                        esquerda={d.valor_registrado}
                                                        rotuloDireita="A base estruturada tem"
                                                        direita={d.valor_base}
                                                        comentario={d.comentario}
                                                    />
                                                ))}
                                            </div>
                                        )}
                                    </div>

                                    <div>
                                        <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                            Divergências de texto ({divergenciasTexto.length})
                                        </p>
                                        {divergenciasTexto.length === 0 ? (
                                            <p className="text-xs text-muted-foreground">Nenhuma divergência de texto encontrada.</p>
                                        ) : (
                                            <div className="space-y-2">
                                                {divergenciasTexto.map((d, i) => (
                                                    <DivergenciaLinha
                                                        key={i}
                                                        titulo={null}
                                                        rotuloEsquerda="O documento registrado diz"
                                                        esquerda={d.trecho_registrado}
                                                        rotuloDireita="A minuta aprovada diz"
                                                        direita={d.trecho_minuta}
                                                        comentario={d.comentario}
                                                    />
                                                ))}
                                            </div>
                                        )}
                                    </div>

                                    {diferencasIgnoradas.length > 0 && (
                                        <div className="rounded-md border border-dashed border-border bg-muted/20 p-3">
                                            <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                                Diferenças esperadas, não tratadas como divergência ({diferencasIgnoradas.length})
                                            </p>
                                            <p className="mt-1 text-[11px] text-muted-foreground/80">
                                                A IA apontou, a conferência não conta como erro do órgão de registro. Fica aqui para
                                                você ver o julgamento — nunca acende o aviso da validação.
                                            </p>
                                            <ul className="mt-2 space-y-2">
                                                {diferencasIgnoradas.map((d, i) => (
                                                    <li key={i} className="text-xs text-muted-foreground">
                                                        <span className="font-medium text-foreground">
                                                            {d.campo ? rotuloDoCampo(d.campo) : 'Trecho do texto'}
                                                        </span>
                                                        {' — '}
                                                        {d.motivo_descricao}
                                                    </li>
                                                ))}
                                            </ul>
                                        </div>
                                    )}
                                </>
                            )}
                        </div>
                    )}
                </CardContent>
            </Card>
        </div>
    );
};

export default ConferenciaPainel;
