import React, { useEffect, useState } from 'react';
import { CalendarClock, Loader2 } from 'lucide-react';
import { toast } from 'sonner';

import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { Label } from '../../../components/ui/label';
import { Textarea } from '../../../components/ui/textarea';
import ChipsDeDias from './ChipsDeDias';
import {
    RECORRENCIAS,
    TIPOS_DE_OBRIGACAO,
    atualizarObrigacao,
    criarObrigacao,
    mensagemDeErro,
    type ObrigacaoResumo,
    type Recorrencia,
    type SociedadeLinha,
    type TipoObrigacao,
    type UsuarioResumo,
} from '../../services/societarioApi';

interface ObrigacaoFormProps {
    aberto: boolean;
    onFechar: () => void;
    /** Fixa a sociedade (ficha) — sem isto, o formulário mostra o seletor. */
    sociedadeId?: number | null;
    /** Opções do seletor quando a sociedade não vem fixa (tela de lista). */
    sociedades?: SociedadeLinha[];
    /** Presente = edição. A sociedade e o checklist não mudam na edição. */
    obrigacao?: ObrigacaoResumo | null;
    /** Usuários da empresa para o campo Responsável; vazio esconde o campo. */
    usuarios?: UsuarioResumo[];
    /**
     * A cascata de alertas já resolvida (`alertas_efetivos` do `GET
     * obrigacoes/{o}`), para os chips "herdados" mostrarem o que de fato vale.
     * Vem como prop à parte porque `ObrigacaoResumo` traz só o override cru —
     * quem tem a cascata é o detalhe, e é ele quem passa. Sem isto, uma regra
     * com `[45]` apareceria como `90/60/30/15/5` no formulário de edição,
     * contradizendo o texto de ajuda ao lado.
     */
    alertasSugeridos?: number[];
    onSalvo: (obrigacao: ObrigacaoResumo) => void;
}

const campoClasse =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const nomeDaSociedade = (s: SociedadeLinha): string =>
    s.razao_social || s.nome_fantasia || `Sociedade #${s.id}`;

/**
 * Nova obrigação / edição dos dados descritivos.
 *
 * O que a tela **não** manda: `competencia`, `origem`, `regra_origem_id` e
 * `administracao_id` — são a chave de idempotência e a procedência do motor de
 * geração, e o backend os descarta de qualquer jeito. `status` também não:
 * quem move a obrigação são as rotas de estado, que aplicam as guardas.
 *
 * O checklist não aparece aqui: a criação aplica o template do tipo (config do
 * servidor, que o front não conhece) e a edição do checklist mora no detalhe,
 * onde há um item por linha com autor e data.
 *
 * A data limite é OPCIONAL (NOJUR-1): obrigação de natureza contínua — manter o
 * livro de atas em dia, guardar o arquivo societário — é cobrada sem vencer, e
 * obrigar a escolher uma data só produzia prazo inventado (que depois vira
 * vermelho na tela e aviso no sino sobre um vencimento que nunca existiu).
 */
export const ObrigacaoForm: React.FC<ObrigacaoFormProps> = ({
    aberto,
    onFechar,
    sociedadeId,
    sociedades = [],
    obrigacao,
    usuarios = [],
    alertasSugeridos,
    onSalvo,
}) => {
    const edicao = !!obrigacao;
    const [sociedade, setSociedade] = useState<number | ''>(sociedadeId ?? '');
    const [tipo, setTipo] = useState<TipoObrigacao>('aprovacao_contas');
    const [titulo, setTitulo] = useState('');
    // Vazio = sem prazo definido. O padrão NÃO é hoje: pré-preencher uma data
    // faz a tela escolher um prazo pelo usuário, e era justamente o prazo
    // inventado que o chamado pediu para acabar.
    const [dataLimite, setDataLimite] = useState('');
    const [descricao, setDescricao] = useState('');
    const [recorrencia, setRecorrencia] = useState<Recorrencia>('nenhuma');
    const [responsavel, setResponsavel] = useState<number | ''>('');
    const [alertas, setAlertas] = useState<number[] | null>(null);
    const [salvando, setSalvando] = useState(false);

    useEffect(() => {
        if (!aberto) return;
        setSociedade(obrigacao?.sociedade_id ?? sociedadeId ?? (sociedades[0]?.id ?? ''));
        setTipo(obrigacao?.tipo ?? 'aprovacao_contas');
        setTitulo(obrigacao?.titulo ?? '');
        setDataLimite(obrigacao?.data_limite ?? '');
        setDescricao(obrigacao?.descricao ?? '');
        setRecorrencia(obrigacao?.recorrencia ?? 'nenhuma');
        setResponsavel(obrigacao?.responsavel?.id ?? '');
        setAlertas(obrigacao?.alertas_dias ?? null);
        setSalvando(false);
        // `sociedades` muda de identidade a cada carga da lista; só o que
        // define o estado inicial entra aqui.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [aberto, obrigacao, sociedadeId]);

    // O tipo gerado por regra é imutável (422 `tipo_imutavel`): a chave
    // `(sociedade, tipo, competencia)` é do motor, e trocar o tipo faria o
    // próximo passe recriar a original.
    const tipoTravado = edicao && obrigacao?.origem === 'regra';

    const salvar = async () => {
        if (!titulo.trim()) {
            toast.error('Informe o título da obrigação.');
            return;
        }
        if (!edicao && !sociedade) {
            toast.error('Escolha a sociedade — a obrigação pertence a uma sociedade.');
            return;
        }

        setSalvando(true);
        try {
            const comuns = {
                titulo: titulo.trim(),
                // Campo vazio vira `null`, não string vazia: no PUT é isto
                // que TIRA o prazo de uma obrigação que já tinha data.
                data_limite: dataLimite || null,
                descricao: descricao.trim() || null,
                recorrencia,
                responsavel_id: responsavel === '' ? null : Number(responsavel),
                alertas_dias: alertas,
            };

            if (edicao && obrigacao) {
                const resposta = await atualizarObrigacao(obrigacao.id, {
                    ...comuns,
                    ...(tipoTravado ? {} : { tipo }),
                });
                toast.success(resposta.message || 'Obrigação atualizada.');
                onSalvo(resposta.obrigacao);
            } else {
                const resposta = await criarObrigacao(Number(sociedade), { ...comuns, tipo });
                toast.success(resposta.message || 'Obrigação criada.');
                onSalvo(resposta.obrigacao);
            }
            onFechar();
        } catch (erro) {
            // `responsavel_invalido`, `tipo_imutavel`, `obrigacao_encerrada` —
            // texto do backend, que escreve em pt-BR e diz o caminho certo.
            toast.error(mensagemDeErro(erro, 'Erro ao salvar a obrigação.'));
        } finally {
            setSalvando(false);
        }
    };

    return (
        <Dialog open={aberto} onOpenChange={(v) => !v && onFechar()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{edicao ? 'Editar obrigação' : 'Nova obrigação'}</DialogTitle>
                    <DialogDescription>
                        {edicao
                            ? 'O checklist, o status e os documentos são editados na ficha da obrigação.'
                            : 'O checklist do tipo escolhido é aplicado automaticamente e pode ser ajustado depois.'}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    {!edicao && !sociedadeId && (
                        <div>
                            <Label className="mb-1.5 block text-xs">Sociedade *</Label>
                            <select
                                className={campoClasse}
                                value={sociedade}
                                onChange={(e) => setSociedade(Number(e.target.value) || '')}
                            >
                                <option value="">Escolha a sociedade…</option>
                                {sociedades.map((s) => (
                                    <option key={s.id} value={s.id}>{nomeDaSociedade(s)}</option>
                                ))}
                            </select>
                        </div>
                    )}

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div>
                            <Label className="mb-1.5 block text-xs">Tipo *</Label>
                            <select
                                className={campoClasse}
                                value={tipo}
                                disabled={tipoTravado}
                                onChange={(e) => setTipo(e.target.value as TipoObrigacao)}
                            >
                                {Object.entries(TIPOS_DE_OBRIGACAO).map(([valor, rotulo]) => (
                                    <option key={valor} value={valor}>{rotulo}</option>
                                ))}
                            </select>
                            {tipoTravado && (
                                <p className="mt-1 text-[11px] text-muted-foreground">
                                    Gerada por regra: o tipo é a chave que impede o motor de recriá-la.
                                </p>
                            )}
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Data limite</Label>
                            <Input type="date" value={dataLimite} onChange={(e) => setDataLimite(e.target.value)} />
                            <p className="mt-1 text-[11px] text-muted-foreground">
                                {dataLimite
                                    ? 'Deixe em branco se o prazo for indeterminado.'
                                    : 'Sem prazo definido: a obrigação aparece na lista, fora dos filtros de prazo e sem alerta de vencimento.'}
                            </p>
                        </div>
                    </div>

                    <div>
                        <Label className="mb-1.5 block text-xs">Título *</Label>
                        <Input
                            maxLength={200}
                            value={titulo}
                            onChange={(e) => setTitulo(e.target.value)}
                            placeholder="Ex.: Aprovação de Contas do Exercício 2026"
                        />
                    </div>

                    <div>
                        <Label className="mb-1.5 block text-xs">Descrição</Label>
                        <Textarea rows={3} value={descricao} onChange={(e) => setDescricao(e.target.value)} />
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div>
                            <Label className="mb-1.5 block text-xs">Recorrência</Label>
                            <select
                                className={campoClasse}
                                value={recorrencia}
                                onChange={(e) => setRecorrencia(e.target.value as Recorrencia)}
                            >
                                {Object.entries(RECORRENCIAS).map(([valor, rotulo]) => (
                                    <option key={valor} value={valor}>{rotulo}</option>
                                ))}
                            </select>
                            <p className="mt-1 text-[11px] text-muted-foreground">
                                Informativo: quem gera a próxima competência é o motor de regras, não este campo.
                            </p>
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Responsável</Label>
                            <select
                                className={campoClasse}
                                value={responsavel}
                                disabled={usuarios.length === 0}
                                onChange={(e) => setResponsavel(Number(e.target.value) || '')}
                            >
                                <option value="">Sem responsável</option>
                                {usuarios.map((u) => (
                                    <option key={u.id} value={u.id}>{u.nome}</option>
                                ))}
                            </select>
                            {usuarios.length === 0 && (
                                <p className="mt-1 text-[11px] text-muted-foreground">
                                    A lista de usuários exige a habilidade do módulo Usuários.
                                </p>
                            )}
                        </div>
                    </div>

                    <div>
                        <Label className="mb-1.5 block text-xs">Alertas (dias antes do vencimento)</Label>
                        <ChipsDeDias
                            valor={alertas}
                            onChange={setAlertas}
                            // Sem a cascata (criação, ou lista sem o detalhe
                            // carregado), o padrão da plataforma é o melhor
                            // palpite honesto — e o rótulo diz "herdado".
                            sugeridos={alertasSugeridos ?? [90, 60, 30, 15, 5]}
                            // A mesma faixa da regra: a Tarefa 4 unificou
                            // `ObrigacaoRequest` nas constantes de `RegraRequest`
                            // (1..365, no máximo 10). Validar 0..3650 aqui seria
                            // aceitar na tela o que o servidor recusa.
                            minimo={1}
                            maximo={365}
                            ajuda="Sem chips próprios, valem os da regra da sociedade (ou o padrão da plataforma). Entre 1 e 365 dias."
                        />
                    </div>
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={onFechar} disabled={salvando}>Cancelar</Button>
                    <Button onClick={salvar} disabled={salvando}>
                        {salvando ? <Loader2 className="mr-2 size-4 animate-spin" /> : <CalendarClock className="mr-2 size-4" />}
                        {edicao ? 'Salvar' : 'Criar obrigação'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
};

export default ObrigacaoForm;
