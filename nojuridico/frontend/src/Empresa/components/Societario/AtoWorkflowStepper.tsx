import React from 'react';
import { ArrowLeft, ArrowRight, Ban, Check, Loader2, ShieldCheck } from 'lucide-react';

import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { cn } from '../../../lib/utils';
import { FLUXO_DO_ATO, STATUS_DO_ATO, type AtoCompleto, type StatusAto } from '../../services/societarioApi';

interface AtoWorkflowStepperProps {
    ato: AtoCompleto;
    podeEditar: boolean;
    /** `societario.aprovar_minutas` — exigida só na entrada em `aguardando_assinatura`. */
    podeAprovarMinutas: boolean;
    /** `societario.validar_registros` — a habilidade do §15. */
    podeValidar: boolean;
    onTransicao: (para: StatusAto) => void;
    onCancelar: () => void;
    onValidar: () => void;
    ocupado?: boolean;
    /**
     * A posição vigente da sociedade (o "antes" do modal de validação) já
     * chegou. Enquanto for `false`, "Validar registro" espera: abrir o modal
     * sem ela mostraria todo sócio como "não era sócio".
     */
    contextoPronto?: boolean;
}

/**
 * O workflow do ato: os 8 estados na ordem e os botões que o backend admite.
 *
 * Quem decide o que é possível é o backend — `proximo_status` e
 * `status_anterior` vêm prontos do `GET atos/{id}` e `concluido` NUNCA aparece
 * como próximo passo (quem conclui é a validação do registro). A tela não
 * recalcula a regra: só desenha o que veio.
 *
 * `cancelado` não é um passo da régua — é um desvio. Um ato cancelado mostra a
 * régua congelada no ponto em que parou, com a tarja do cancelamento.
 */
export const AtoWorkflowStepper: React.FC<AtoWorkflowStepperProps> = ({
    ato,
    podeEditar,
    podeAprovarMinutas,
    podeValidar,
    onTransicao,
    onCancelar,
    onValidar,
    ocupado = false,
    contextoPronto = true,
}) => {
    // O backend manda o fluxo junto; a constante local é só a rede de segurança.
    const fluxo = ato.status_fluxo?.length ? ato.status_fluxo : FLUXO_DO_ATO;
    const cancelado = ato.status === 'cancelado';
    const indiceAtual = cancelado
        ? // Onde o ato parou: o evento de cancelamento guarda o "de", mas o
          // resumo não — então a régua fica sem destaque e a tarja explica.
          -1
        : fluxo.indexOf(ato.status);

    // "Aprovar minuta" é o nome do passo que entra em `aguardando_assinatura`:
    // é a decisão de que o texto está pronto para assinar, e tem habilidade
    // própria. Nos demais passos o botão é só "Avançar".
    const proximo = ato.proximo_status;
    const proximoEhAprovacao = proximo === 'aguardando_assinatura';
    const podeAvancar = !!proximo && podeEditar && (!proximoEhAprovacao || podeAprovarMinutas);

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center gap-1.5">
                {fluxo.map((status, idx) => {
                    const concluido = indiceAtual >= 0 && idx < indiceAtual;
                    const atual = idx === indiceAtual;
                    return (
                        <React.Fragment key={status}>
                            {idx > 0 && (
                                <span
                                    className={cn(
                                        'hidden h-px w-4 sm:block',
                                        concluido || atual ? 'bg-primary/40' : 'bg-border'
                                    )}
                                />
                            )}
                            <span
                                className={cn(
                                    'inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-[11px] font-medium transition-colors',
                                    atual && 'border-primary bg-primary text-primary-foreground',
                                    concluido && 'border-primary/30 bg-primary/10 text-primary',
                                    !atual && !concluido && 'border-border bg-muted/40 text-muted-foreground',
                                    cancelado && 'opacity-60'
                                )}
                                title={STATUS_DO_ATO[status] || status}
                            >
                                {concluido ? (
                                    <Check className="size-3" />
                                ) : (
                                    <span
                                        className={cn(
                                            'grid size-3.5 place-items-center rounded-full text-[9px] font-bold',
                                            atual ? 'bg-primary-foreground text-primary' : 'bg-muted-foreground/20'
                                        )}
                                    >
                                        {idx + 1}
                                    </span>
                                )}
                                {STATUS_DO_ATO[status] || status}
                            </span>
                        </React.Fragment>
                    );
                })}
            </div>

            {cancelado && (
                <div className="flex items-start gap-2 rounded-md border border-destructive/30 bg-destructive/5 px-3 py-2">
                    <Ban className="mt-0.5 size-4 shrink-0 text-destructive" />
                    <div className="text-xs">
                        <p className="font-medium text-destructive">Ato cancelado</p>
                        {ato.motivo_cancelamento && (
                            <p className="mt-0.5 text-muted-foreground">{ato.motivo_cancelamento}</p>
                        )}
                    </div>
                </div>
            )}

            {ato.status === 'concluido' && (
                <div className="flex items-start gap-2 rounded-md border border-success/30 bg-success/5 px-3 py-2">
                    <ShieldCheck className="mt-0.5 size-4 shrink-0 text-success" />
                    <p className="text-xs text-muted-foreground">
                        Registro validado. Este ato é a fonte da posição societária vigente e não pode ser
                        desfeito nem cancelado.
                    </p>
                </div>
            )}

            <div className="flex flex-wrap items-center gap-2">
                {podeEditar && ato.status_anterior && (
                    <Button variant="outline" size="sm" disabled={ocupado} onClick={() => onTransicao(ato.status_anterior!)}>
                        <ArrowLeft className="mr-1.5 size-4" />
                        Voltar para {STATUS_DO_ATO[ato.status_anterior] || ato.status_anterior}
                    </Button>
                )}

                {proximo && podeAvancar && (
                    <Button size="sm" disabled={ocupado} onClick={() => onTransicao(proximo)}>
                        {ocupado ? <Loader2 className="mr-1.5 size-4 animate-spin" /> : <ArrowRight className="mr-1.5 size-4" />}
                        {proximoEhAprovacao ? 'Aprovar minuta' : `Avançar para ${STATUS_DO_ATO[proximo] || proximo}`}
                    </Button>
                )}

                {/* Sem a habilidade, o passo aparece explicado em vez de sumir:
                    o usuário precisa saber por que o ato parou aqui. */}
                {proximo && proximoEhAprovacao && podeEditar && !podeAprovarMinutas && (
                    <Badge variant="outline" className="border-transparent bg-warning/10 text-[10px] font-medium text-warning">
                        Aprovar a minuta exige a habilidade “societario.aprovar_minutas”.
                    </Badge>
                )}

                {ato.status === 'registrado' && podeValidar && (
                    <Button
                        size="sm"
                        variant="default"
                        disabled={ocupado || !contextoPronto}
                        onClick={onValidar}
                        title={contextoPronto ? undefined : 'Carregando a posição vigente da sociedade…'}
                    >
                        {contextoPronto ? (
                            <ShieldCheck className="mr-1.5 size-4" />
                        ) : (
                            <Loader2 className="mr-1.5 size-4 animate-spin" />
                        )}
                        Validar registro
                    </Button>
                )}
                {ato.status === 'registrado' && !podeValidar && (
                    <Badge variant="outline" className="border-transparent bg-warning/10 text-[10px] font-medium text-warning">
                        Validar o registro exige a habilidade “societario.validar_registros”.
                    </Badge>
                )}

                {ato.pode_cancelar && podeEditar && (
                    <Button variant="ghost" size="sm" className="text-destructive" disabled={ocupado} onClick={onCancelar}>
                        <Ban className="mr-1.5 size-4" /> Cancelar ato
                    </Button>
                )}
            </div>
        </div>
    );
};

export default AtoWorkflowStepper;
