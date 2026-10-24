import React, { useEffect, useState } from 'react';
import { AlertTriangle, Loader2, Save, UserPlus } from 'lucide-react';
import { toast } from 'sonner';

import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert';
import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { Label } from '../../../components/ui/label';
import { Textarea } from '../../../components/ui/textarea';
import SeletorDeParte from './SeletorDeParte';
import {
    ErroApi,
    atualizarParticipacao,
    criarParticipacao,
    detalharErro,
    hojeISO,
    mascararMoeda,
    moedaParaNumero,
    numeroParaCampoPercentual,
    numeroParaMascara,
    somenteDigitos,
    type ParteDaEmpresa,
    type Participacao,
} from '../../services/societarioApi';

interface ParticipacaoFormProps {
    aberto: boolean;
    onFechar: () => void;
    sociedadeId: number;
    /** A Parte da própria sociedade — bloqueada para não cair no 422 `autoparticipacao`. */
    parteDaSociedadeId?: number | null;
    /**
     * Presente => o formulário edita este registro (PUT) em vez de criar um
     * novo (POST). A tela decide isto por fora: quem abre o modal em modo de
     * edição já filtrou os registros que o backend aceita editar (vigente e
     * sem `ato_origem_id`).
     */
    participacao?: Participacao | null;
    onSalvo: () => void;
}

/**
 * Cadastro e edição manual de sócio no quadro.
 *
 * O cadastro manual não exige que o quadro feche em 100% (posições
 * intermediárias existem ao lançar histórico) — quem cobra os 100% é a
 * validação do ato, na fatia seguinte. Por isso a tela só avisa quando a soma
 * não fecha, nunca bloqueia o salvamento.
 *
 * Em edição, `data_inicio` é imutável no backend (é a âncora histórica da
 * linha) — o campo aparece desabilitado em vez de simplesmente sumir, para o
 * usuário entender que a data existe e por que não pode mexer nela. Quem quer
 * tirar o sócio do quadro usa "Encerrar"; quem quer apagar um lançamento
 * errado usa "Excluir" — os dois ficam fora deste formulário, na tela que o
 * abre.
 */
export const ParticipacaoForm: React.FC<ParticipacaoFormProps> = ({
    aberto,
    onFechar,
    sociedadeId,
    parteDaSociedadeId,
    participacao,
    onSalvo,
}) => {
    const emEdicao = !!participacao;

    const [parte, setParte] = useState<ParteDaEmpresa | null>(null);
    const [percentual, setPercentual] = useState('');
    const [quotas, setQuotas] = useState('');
    const [valor, setValor] = useState('');
    const [dataInicio, setDataInicio] = useState(hojeISO());
    const [observacoes, setObservacoes] = useState('');
    const [salvando, setSalvando] = useState(false);
    const [erroSalvar, setErroSalvar] = useState<ErroApi | null>(null);

    useEffect(() => {
        if (!aberto) return;
        setErroSalvar(null);
        if (participacao) {
            setParte(participacao.parte);
            setPercentual(numeroParaCampoPercentual(participacao.percentual));
            setQuotas(participacao.quantidade_quotas != null ? String(participacao.quantidade_quotas) : '');
            setValor(numeroParaMascara(participacao.valor_participacao));
            setDataInicio(participacao.data_inicio || hojeISO());
            setObservacoes(participacao.observacoes || '');
        } else {
            setParte(null);
            setPercentual('');
            setQuotas('');
            setValor('');
            setDataInicio(hojeISO());
            setObservacoes('');
        }
    }, [aberto, participacao]);

    const salvar = async () => {
        if (!parte) {
            toast.error('Escolha o sócio.');
            return;
        }
        const percentualNumero = Number(percentual.replace(',', '.'));
        if (!percentualNumero || percentualNumero <= 0 || percentualNumero > 100) {
            toast.error('O percentual deve ficar entre 0,0001 e 100.');
            return;
        }

        setSalvando(true);
        setErroSalvar(null);
        try {
            // Em edição o formulário mostra TODOS os campos editáveis, então um
            // campo esvaziado manda `null` (apaga de verdade) em vez de
            // `undefined` (que o PUT parcial simplesmente ignoraria, mantendo o
            // valor antigo gravado).
            const dadosEditaveis = {
                socio_parte_id: parte.id,
                percentual: percentualNumero,
                quantidade_quotas: quotas ? Number(quotas) : emEdicao ? null : undefined,
                valor_participacao: moedaParaNumero(valor) ?? (emEdicao ? null : undefined),
                observacoes: observacoes.trim() || (emEdicao ? null : undefined),
            };

            const resposta = emEdicao
                ? await atualizarParticipacao(participacao!.id, dadosEditaveis)
                : await criarParticipacao(sociedadeId, { ...dadosEditaveis, data_inicio: dataInicio });

            toast.success(resposta.message || (emEdicao ? 'Participação atualizada.' : 'Sócio adicionado ao quadro.'));
            if (!resposta.quadro_fecha) {
                toast.warning(`O quadro passou a somar ${resposta.soma_percentual}% — não fecha em 100%.`);
            }
            onSalvo();
            onFechar();
        } catch (erro) {
            // `autoparticipacao`, `socio_ja_vigente`, `registro_de_ato`,
            // `registro_encerrado`… — mostrado no corpo do modal, não como
            // toast que some sozinho, porque o usuário ainda está com o
            // formulário aberto para corrigir o que causou o erro.
            if (erro instanceof ErroApi) {
                setErroSalvar(erro);
            } else {
                toast.error('Erro ao salvar o sócio.');
            }
        } finally {
            setSalvando(false);
        }
    };

    return (
        <Dialog open={aberto} onOpenChange={(v) => !v && onFechar()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{emEdicao ? 'Editar sócio' : 'Adicionar sócio'}</DialogTitle>
                    <DialogDescription>
                        {emEdicao
                            ? 'A data de início não pode ser alterada aqui — ela é a âncora histórica da linha. Para tirar o sócio do quadro, use "Encerrar"; para apagar um lançamento errado, use "Excluir".'
                            : 'A participação nasce vigente a partir da data de início. Para tirar um sócio do quadro, use "Encerrar".'}
                    </DialogDescription>
                </DialogHeader>

                {erroSalvar && (
                    <Alert variant="destructive">
                        <AlertTriangle className="size-4" />
                        <AlertTitle>Não foi possível salvar</AlertTitle>
                        <AlertDescription>{detalharErro(erroSalvar)}</AlertDescription>
                    </Alert>
                )}

                <div className="space-y-4">
                    <SeletorDeParte
                        rotulo="Sócio *"
                        valor={parte}
                        onChange={setParte}
                        bloquear={parteDaSociedadeId ? [parteDaSociedadeId] : []}
                        motivoDoBloqueio={parteDaSociedadeId ? { [parteDaSociedadeId]: 'a própria sociedade' } : undefined}
                        ajuda="Pessoa física ou jurídica já cadastrada em Partes — inclusive outra sociedade."
                    />

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div>
                            <Label className="mb-1.5 block text-xs">Percentual (%) *</Label>
                            <Input
                                value={percentual}
                                onChange={(e) => setPercentual(e.target.value.replace(/[^0-9,.]/g, ''))}
                                placeholder="50"
                                inputMode="decimal"
                            />
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Data de início *</Label>
                            <Input type="date" value={dataInicio} disabled={emEdicao} onChange={(e) => setDataInicio(e.target.value)} />
                            {emEdicao && (
                                <p className="mt-1 text-[11px] text-muted-foreground">Não pode ser alterada depois do cadastro.</p>
                            )}
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Quotas/ações</Label>
                            <Input value={quotas} onChange={(e) => setQuotas(somenteDigitos(e.target.value))} inputMode="numeric" />
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Valor da participação (R$)</Label>
                            <Input value={valor} onChange={(e) => setValor(mascararMoeda(e.target.value))} inputMode="numeric" placeholder="0,00" />
                        </div>
                    </div>

                    <div>
                        <Label className="mb-1.5 block text-xs">Observações</Label>
                        <Textarea rows={2} value={observacoes} onChange={(e) => setObservacoes(e.target.value)} />
                    </div>
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={onFechar} disabled={salvando}>Cancelar</Button>
                    <Button onClick={salvar} disabled={salvando}>
                        {salvando ? (
                            <Loader2 className="mr-2 size-4 animate-spin" />
                        ) : emEdicao ? (
                            <Save className="mr-2 size-4" />
                        ) : (
                            <UserPlus className="mr-2 size-4" />
                        )}
                        {emEdicao ? 'Salvar' : 'Adicionar'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
};

export default ParticipacaoForm;
