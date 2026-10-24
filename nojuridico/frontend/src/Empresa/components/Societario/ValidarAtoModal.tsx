import React, { useMemo } from 'react';
import { AlertTriangle, Loader2, ShieldCheck } from 'lucide-react';

import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { cn } from '../../../lib/utils';
import {
    CARGOS,
    ROTULO_DA_ALTERACAO,
    formatarData,
    formatarMoeda,
    formatarPercentual,
    mascararDocumento,
    nomeDaParte,
    type Administracao,
    type Alteracao,
    type AtoCompleto,
    type AtoConferencia,
    type Participacao,
    type Sociedade,
} from '../../services/societarioApi';

interface ValidarAtoModalProps {
    aberto: boolean;
    onFechar: () => void;
    ato: AtoCompleto;
    alteracoes: Alteracao[];
    sociedade: Sociedade | null;
    /** Posição vigente hoje — o "antes" quando a alteração ainda não tem `dados_antes`. */
    participacoesVigentes: Participacao[];
    administracoesVigentes: Administracao[];
    /**
     * A última conferência do ato (C3, §14) — só para o aviso do critério 12.
     * **Nunca** desabilita o botão: a conferência informa, quem decide é
     * sempre a validação humana.
     */
    conferencia: AtoConferencia | null;
    onConfirmar: () => void;
    validando: boolean;
}

const rotuloDoCargo = (cargo: string) => CARGOS.find((c) => c.valor === cargo)?.rotulo ?? cargo;

const Linha: React.FC<{ rotulo: string; antes: React.ReactNode; depois: React.ReactNode }> = ({ rotulo, antes, depois }) => (
    <div className="grid grid-cols-[110px_1fr_1fr] items-start gap-2 border-t border-border py-1.5 text-xs first:border-t-0">
        <span className="text-muted-foreground">{rotulo}</span>
        <span className="break-words text-muted-foreground line-through decoration-muted-foreground/40">{antes}</span>
        <span className="break-words font-medium text-foreground">{depois}</span>
    </div>
);

/**
 * O modal do §15 — a única ação que muda a posição societária oficial.
 *
 * Mostra cada alteração como antes → depois. O "antes" vem de `dados_antes`
 * quando ele já existe (o backend fotografa no cadastro) e, quando não, da
 * posição vigente carregada na tela — que é exatamente o que a validação vai
 * fotografar no momento em que rodar.
 */
export const ValidarAtoModal: React.FC<ValidarAtoModalProps> = ({
    aberto,
    onFechar,
    ato,
    alteracoes,
    sociedade,
    participacoesVigentes,
    administracoesVigentes,
    conferencia,
    onConfirmar,
    validando,
}) => {
    const nomePorParte = useMemo(() => {
        const mapa: Record<number, string> = {};
        participacoesVigentes.forEach((p) => { if (p.parte) mapa[p.parte.id] = nomeDaParte(p.parte); });
        administracoesVigentes.forEach((a) => { if (a.parte) mapa[a.parte.id] = nomeDaParte(a.parte); });
        return mapa;
    }, [participacoesVigentes, administracoesVigentes]);

    const alteracaoDeQuadro = alteracoes.find((a) => a.tipo === 'quadro_societario');

    /** A soma do quadro RESULTANTE: o do ato, se ele mexe no quadro; senão o de hoje. */
    const somaResultante = useMemo(() => {
        if (alteracaoDeQuadro) {
            const linhas = (alteracaoDeQuadro.dados_depois?.participacoes as Record<string, unknown>[] | undefined) ?? [];
            return linhas.reduce((total, l) => total + (Number(l.percentual) || 0), 0);
        }
        return participacoesVigentes.reduce((total, p) => total + (Number(p.percentual) || 0), 0);
    }, [alteracaoDeQuadro, participacoesVigentes]);

    const temQuadro = !!alteracaoDeQuadro || participacoesVigentes.length > 0;
    const quadroFecha = Math.abs(somaResultante - 100) <= 0.01;

    const nomeDoId = (id: number) => nomePorParte[id] || `Parte #${id}`;

    const corpoDaAlteracao = (alteracao: Alteracao): React.ReactNode => {
        const antes = alteracao.dados_antes ?? {};
        const depois = alteracao.dados_depois ?? {};

        if (alteracao.tipo === 'quadro_societario') {
            const linhasDepois = (depois.participacoes as Record<string, unknown>[] | undefined) ?? [];
            const linhasAntes =
                (antes.participacoes as Record<string, unknown>[] | undefined) ??
                participacoesVigentes.map((p) => ({ socio_parte_id: p.parte?.id, percentual: p.percentual }));

            const ids = Array.from(
                new Set([...linhasAntes.map((l) => Number(l.socio_parte_id)), ...linhasDepois.map((l) => Number(l.socio_parte_id))])
            );

            return (
                <div>
                    {ids.map((id) => {
                        const de = linhasAntes.find((l) => Number(l.socio_parte_id) === id);
                        const para = linhasDepois.find((l) => Number(l.socio_parte_id) === id);
                        return (
                            <Linha
                                key={id}
                                rotulo={nomeDoId(id)}
                                antes={de ? formatarPercentual(Number(de.percentual)) : 'não era sócio'}
                                depois={para ? formatarPercentual(Number(para.percentual)) : 'sai do quadro'}
                            />
                        );
                    })}
                </div>
            );
        }

        if (alteracao.tipo === 'administracao') {
            const linhasDepois = (depois.administracoes as Record<string, unknown>[] | undefined) ?? [];
            const linhasAntes =
                (antes.administracoes as Record<string, unknown>[] | undefined) ??
                administracoesVigentes.map((a) => ({ pessoa_parte_id: a.parte?.id, cargo: a.cargo }));

            const ids = Array.from(
                new Set([...linhasAntes.map((l) => Number(l.pessoa_parte_id)), ...linhasDepois.map((l) => Number(l.pessoa_parte_id))])
            );

            return (
                <div>
                    {ids.map((id) => {
                        const de = linhasAntes.find((l) => Number(l.pessoa_parte_id) === id);
                        const para = linhasDepois.find((l) => Number(l.pessoa_parte_id) === id);
                        return (
                            <Linha
                                key={id}
                                rotulo={nomeDoId(id)}
                                antes={de ? rotuloDoCargo(String(de.cargo)) : 'não administrava'}
                                depois={para ? rotuloDoCargo(String(para.cargo)) : 'destituído'}
                            />
                        );
                    })}
                </div>
            );
        }

        if (alteracao.tipo === 'outro') {
            return <p className="py-1.5 text-xs text-muted-foreground">{String(depois.descricao ?? '')} — descritivo, nada é aplicado.</p>;
        }

        // Os tipos de campo: uma linha por chave presente em `dados_depois`.
        const monetarios = ['capital_social', 'capital_integralizado', 'valor_nominal'];
        const atual: Record<string, unknown> = {
            capital_social: sociedade?.capital_social,
            capital_integralizado: sociedade?.capital_integralizado,
            quantidade_quotas: sociedade?.quantidade_quotas,
            valor_nominal: sociedade?.valor_nominal,
            objeto_social: sociedade?.objeto_social,
            razao_social: sociedade?.parte?.razao_social,
            nome_fantasia: sociedade?.parte?.nome_fantasia,
            cep: sociedade?.parte?.cep,
            logradouro: sociedade?.parte?.logradouro,
            numero: sociedade?.parte?.numero,
            complemento: sociedade?.parte?.complemento,
            bairro: sociedade?.parte?.bairro,
            cidade: sociedade?.parte?.cidade,
            uf: sociedade?.parte?.uf,
        };

        return (
            <div>
                {Object.entries(depois).map(([chave, valor]) => {
                    const valorAntes = alteracao.dados_antes ? antes[chave] : atual[chave];
                    const formatar = (v: unknown) =>
                        v === null || v === undefined || v === '' ? '—' : monetarios.includes(chave) ? formatarMoeda(v as string) : String(v);
                    return <Linha key={chave} rotulo={chave.replace(/_/g, ' ')} antes={formatar(valorAntes)} depois={formatar(valor)} />;
                })}
            </div>
        );
    };

    return (
        <Dialog open={aberto} onOpenChange={(v) => !v && !validando && onFechar()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Validar registro</DialogTitle>
                    <DialogDescription>
                        {ato.numero} · registrado em {formatarData(ato.data_registro)}
                        {sociedade?.parte?.documento ? ` · ${mascararDocumento(sociedade.parte.documento)}` : ''}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    {alteracoes.length === 0 ? (
                        <p className="rounded-md border border-border bg-muted/40 p-3 text-xs text-muted-foreground">
                            Este ato não tem alterações estruturadas. Ele será concluído e registrado na trilha; uma nova
                            versão do contrato social só nasce nos tipos de ato que alteram o contrato.
                        </p>
                    ) : (
                        alteracoes.map((alteracao) => (
                            <div key={alteracao.id} className="rounded-md border border-border p-3">
                                <p className="mb-1.5 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                    {ROTULO_DA_ALTERACAO[alteracao.tipo] ?? alteracao.tipo}
                                </p>
                                {corpoDaAlteracao(alteracao)}
                            </div>
                        ))
                    )}

                    {temQuadro && (
                        <div
                            className={cn(
                                'flex items-center justify-between rounded-md border p-3',
                                quadroFecha ? 'border-success/30 bg-success/5' : 'border-warning/40 bg-warning/5'
                            )}
                        >
                            <div className="text-xs">
                                <p className="font-medium">Quadro societário resultante</p>
                                {!quadroFecha && (
                                    <p className="mt-0.5 text-muted-foreground">
                                        A validação recusa o ato enquanto o quadro não fechar em 100% (422 “quadro_nao_fecha”).
                                    </p>
                                )}
                            </div>
                            <Badge
                                variant="outline"
                                className={cn(
                                    'border-transparent text-[10px] font-bold',
                                    quadroFecha ? 'bg-success/10 text-success' : 'bg-warning/10 text-warning'
                                )}
                            >
                                {formatarPercentual(somaResultante)}
                            </Badge>
                        </div>
                    )}

                    {/* C3, critério 12: só um AVISO — nunca desabilita "Validar registro" logo
                        abaixo. A conferência informa; quem decide o que fazer com a divergência
                        (seguir, corrigir o documento, refazer o ato) é sempre esta validação humana. */}
                    {conferencia?.status === 'valida' && conferencia.tem_divergencia_estruturada && (
                        <div className="flex items-start gap-2 rounded-md border border-warning/40 bg-warning/5 p-3">
                            <AlertTriangle className="mt-0.5 size-4 shrink-0 text-warning" />
                            <div className="text-xs text-muted-foreground">
                                <p>
                                    <strong className="text-warning">
                                        A conferência com a minuta encontrou{' '}
                                        {conferencia.divergencias_estruturadas?.length ?? 0} divergência(s) em campos
                                        estruturados
                                    </strong>{' '}
                                    entre o documento registrado e a base da sociedade. Isto não impede validar — reveja
                                    a aba "Conferência" do ato antes de decidir.
                                </p>
                                {conferencia.resumo && <p className="mt-1">{conferencia.resumo}</p>}
                            </div>
                        </div>
                    )}

                    <div className="flex items-start gap-2 rounded-md border border-destructive/30 bg-destructive/5 p-3">
                        <AlertTriangle className="mt-0.5 size-4 shrink-0 text-destructive" />
                        <p className="text-xs text-muted-foreground">
                            <strong className="text-destructive">Isto tornará o ato a versão societária vigente e não pode ser desfeito.</strong>{' '}
                            Os registros vigentes são encerrados na data do registro, os novos nascem com origem neste ato e o
                            ato passa a <strong>concluído</strong>. Correções só por um novo ato registrado.
                        </p>
                    </div>
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={onFechar} disabled={validando}>Cancelar</Button>
                    <Button onClick={onConfirmar} disabled={validando}>
                        {validando ? <Loader2 className="mr-2 size-4 animate-spin" /> : <ShieldCheck className="mr-2 size-4" />}
                        Validar registro
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
};

export default ValidarAtoModal;
