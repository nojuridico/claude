import React, { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { AlertTriangle, FileWarning, Loader2, Sparkles } from 'lucide-react';
import { toast } from 'sonner';

import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert';
import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { CampoDeliberacaoInput } from './InstrucaoIaForm';
import {
    ErroApi,
    getDocumentosDisponiveisDaObrigacao,
    gerarDocumentosDaObrigacao,
    mensagemDeErro,
    type DocumentosDisponiveisDaObrigacao,
} from '../../services/societarioApi';

interface GerarDocumentosModalProps {
    aberto: boolean;
    onFechar: () => void;
    obrigacaoId: number;
}

/**
 * "Gerar documentos" a partir da obrigação (C4, §17, critério 13).
 *
 * O valor da tela é não recomeçar do zero: sociedade, sócios, percentuais,
 * capital, administradores e exercício o backend já sabe (o mesmo contexto
 * do C1) — aqui só se pedem os `campos_deliberacao` do documento que ESTA
 * obrigação produz, e eles vêm do catálogo pela rota
 * (`GET .../documentos-disponiveis`), nunca copiados à mão no front.
 *
 * Diferente de "Nova Alteração com IA" (C1/C2), aqui NÃO há revisão
 * comparativa antes de aprovar: o tipo já vem fixado pela obrigação (sem
 * instrução livre que possa propor uma alteração estrutural errada) e o
 * backend roda proposta + aprovação em sequência — `POST .../gerar-documentos`
 * já devolve o `ato_id` pronto, em rascunho. O trabalho desta tela termina em
 * navegar para ele; a revisão de verdade (minuta, workflow, validação)
 * continua acontecendo no detalhe do ato, como em qualquer outro.
 */
export const GerarDocumentosModal: React.FC<GerarDocumentosModalProps> = ({ aberto, onFechar, obrigacaoId }) => {
    const navigate = useNavigate();

    const [carregando, setCarregando] = useState(true);
    const [erroCarregar, setErroCarregar] = useState<string | null>(null);
    const [info, setInfo] = useState<DocumentosDisponiveisDaObrigacao | null>(null);
    const [deliberacao, setDeliberacao] = useState<Record<string, unknown>>({});

    const [gerando, setGerando] = useState(false);
    const [erroGerar, setErroGerar] = useState<string | null>(null);

    useEffect(() => {
        if (!aberto) return;
        let cancelado = false;
        setCarregando(true);
        setErroCarregar(null);
        setErroGerar(null);
        setDeliberacao({});
        setInfo(null);

        getDocumentosDisponiveisDaObrigacao(obrigacaoId)
            .then((resposta) => {
                if (!cancelado) setInfo(resposta);
            })
            .catch((e) => {
                if (!cancelado) {
                    setErroCarregar(mensagemDeErro(e, 'Não foi possível verificar o documento desta obrigação.'));
                }
            })
            .finally(() => {
                if (!cancelado) setCarregando(false);
            });

        return () => {
            cancelado = true;
        };
    }, [aberto, obrigacaoId]);

    const campos = info?.campos_deliberacao ?? [];

    const onDeliberacaoChange = (campo: string, valor: unknown) => {
        setDeliberacao((atual) => ({ ...atual, [campo]: valor }));
    };

    const camposObrigatoriosFaltando = campos.some(
        (campo) => campo.obrigatorio && !deliberacao[campo.nome] && deliberacao[campo.nome] !== false
    );

    const gerar = async () => {
        setGerando(true);
        setErroGerar(null);
        try {
            const resposta = await gerarDocumentosDaObrigacao(obrigacaoId, { deliberacao });
            toast.success(resposta.message);
            onFechar();
            navigate(`/societario/atos/${resposta.ato_id}`);
        } catch (e) {
            // `deliberacao_incompleta` já nomeia, na própria `message`, quais
            // campos faltam (ver `GeracaoIaException::deliberacaoIncompleta`)
            // — sem reescrita nem mapeamento local de código para rótulo.
            setErroGerar(mensagemDeErro(e, 'Não foi possível gerar os documentos.'));
            if (!(e instanceof ErroApi)) toast.error('Erro de conexão com o servidor.');
        } finally {
            setGerando(false);
        }
    };

    return (
        <Dialog open={aberto} onOpenChange={(v) => !v && !gerando && onFechar()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Gerar documentos</DialogTitle>
                    <DialogDescription>
                        Sociedade, sócios, capital, administração e exercício já vêm prontos — só faltam os dados da
                        deliberação.
                    </DialogDescription>
                </DialogHeader>

                {carregando ? (
                    <div className="flex h-32 items-center justify-center">
                        <Loader2 className="size-6 animate-spin text-primary" />
                    </div>
                ) : erroCarregar ? (
                    <Alert variant="destructive">
                        <AlertTriangle className="size-4" />
                        <AlertTitle>Não foi possível carregar</AlertTitle>
                        <AlertDescription>{erroCarregar}</AlertDescription>
                    </Alert>
                ) : !info?.disponivel ? (
                    <div className="py-6 text-center">
                        <FileWarning className="mx-auto mb-2 size-8 text-muted-foreground/30" />
                        <p className="text-sm text-muted-foreground">
                            {info?.message ?? 'Não há um tipo de documento configurado para esta obrigação.'}
                        </p>
                    </div>
                ) : (
                    <div className="space-y-4">
                        <p className="text-xs text-muted-foreground">
                            Documento: <strong className="text-foreground">{info.rotulo ?? info.tipo_documento}</strong>
                        </p>

                        {/* Item extra da revisão final: a geração sempre parte da versão
                            vigente (§22) -- se a sociedade ainda não tem uma, avisa AQUI,
                            antes do formulário de deliberação, em vez de deixar a pessoa
                            preencher tudo para só então receber o erro no envio. Mesmo
                            padrão visual do aviso de contexto do detalhe do ato. */}
                        {info.impedimento && (
                            <div className="flex items-start gap-2 rounded-md border border-warning/40 bg-warning/5 p-3">
                                <AlertTriangle className="mt-0.5 size-4 shrink-0 text-warning" />
                                <p className="text-xs text-muted-foreground">{info.impedimento.message}</p>
                            </div>
                        )}

                        {info.impedimento ? null : campos.length === 0 ? (
                            <p className="text-xs text-muted-foreground">
                                Este documento não pede nenhum dado adicional de deliberação.
                            </p>
                        ) : (
                            <div className="space-y-3">
                                <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                    Dados da deliberação
                                </p>
                                <div className="grid gap-3 sm:grid-cols-2">
                                    {campos.map((campo) => (
                                        <div key={campo.nome} className={campo.tipo === 'texto_longo' ? 'sm:col-span-2' : ''}>
                                            <CampoDeliberacaoInput
                                                campo={campo}
                                                valor={deliberacao[campo.nome]}
                                                onChange={(valor) => onDeliberacaoChange(campo.nome, valor)}
                                            />
                                        </div>
                                    ))}
                                </div>
                            </div>
                        )}

                        {erroGerar && (
                            <Alert variant="destructive">
                                <AlertTriangle className="size-4" />
                                <AlertTitle>Não foi possível gerar os documentos</AlertTitle>
                                <AlertDescription>{erroGerar}</AlertDescription>
                            </Alert>
                        )}
                    </div>
                )}

                <DialogFooter>
                    <Button variant="outline" onClick={onFechar} disabled={gerando}>Cancelar</Button>
                    <Button
                        onClick={gerar}
                        disabled={gerando || carregando || !info?.disponivel || !!info?.impedimento || camposObrigatoriosFaltando}
                    >
                        {gerando ? <Loader2 className="mr-2 size-4 animate-spin" /> : <Sparkles className="mr-2 size-4" />}
                        Gerar documentos
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
};

export default GerarDocumentosModal;
