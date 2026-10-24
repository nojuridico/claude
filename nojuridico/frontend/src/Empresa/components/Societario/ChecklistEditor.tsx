import React, { useState } from 'react';
import { ArrowDown, ArrowUp, Check, ListChecks, Loader2, Pencil, Plus, Trash2, X } from 'lucide-react';
import { toast } from 'sonner';

import { Button } from '../../../components/ui/button';
import { Input } from '../../../components/ui/input';
import { cn } from '../../../lib/utils';
import {
    alternarItemDoChecklist,
    atualizarItemDoChecklist,
    criarItemDoChecklist,
    excluirItemDoChecklist,
    formatarDataHora,
    mensagemDeErro,
    reordenarChecklist,
    type ItemDoChecklist,
    type RespostaDoChecklist,
} from '../../services/societarioApi';

interface ChecklistEditorProps {
    obrigacaoId: number;
    itens: ItemDoChecklist[];
    /** `societario.editar` **e** obrigação aberta — encerrada barra tudo (422). */
    podeEditar: boolean;
    /** Toda rota devolve os itens E o resumo: o "X/Y" do cabeçalho muda junto. */
    onAtualizado: (resposta: RespostaDoChecklist) => void;
}

/**
 * O checklist da obrigação, editado no lugar.
 *
 * **Toggle otimista com rollback**: marcar um item é a ação mais repetida da
 * tela e a que menos tolera espera — a caixa muda na hora e o `override` local
 * é desfeito se o servidor recusar (obrigação encerrada por outra pessoa, por
 * exemplo). Nada de estado espelhado da lista inteira: o `override` vale para
 * UM item por vez e some assim que a resposta chega com a verdade.
 *
 * **Reordenar manda a lista COMPLETA de ids.** O backend aceita lista parcial,
 * mas então os itens não citados só "seguem depois" — mandar tudo faz a ordem
 * que o usuário vê ser exatamente a que o servidor grava. Um id de outra
 * obrigação é 422 `itens_invalidos` e nada é aplicado.
 */
export const ChecklistEditor: React.FC<ChecklistEditorProps> = ({ obrigacaoId, itens, podeEditar, onAtualizado }) => {
    const [override, setOverride] = useState<Record<number, boolean>>({});
    const [ocupado, setOcupado] = useState<number | 'novo' | 'ordem' | null>(null);
    const [novo, setNovo] = useState('');
    const [emEdicao, setEmEdicao] = useState<number | null>(null);
    const [textoEmEdicao, setTextoEmEdicao] = useState('');

    const concluidos = itens.filter((i) => override[i.id] ?? i.concluido).length;

    const alternar = async (item: ItemDoChecklist) => {
        if (!podeEditar) return;
        const desejado = !(override[item.id] ?? item.concluido);
        setOverride((atual) => ({ ...atual, [item.id]: desejado }));
        try {
            onAtualizado(await alternarItemDoChecklist(obrigacaoId, item.id));
        } catch (erro) {
            toast.error(mensagemDeErro(erro, 'Erro ao marcar o item.'));
        } finally {
            // Some nos dois caminhos: no sucesso a lista nova já traz a verdade;
            // no erro o item volta ao que era, que é o rollback.
            setOverride((atual) => {
                const proximo = { ...atual };
                delete proximo[item.id];
                return proximo;
            });
        }
    };

    const acrescentar = async () => {
        const descricao = novo.trim();
        if (!descricao) return;
        setOcupado('novo');
        try {
            onAtualizado(await criarItemDoChecklist(obrigacaoId, descricao));
            setNovo('');
        } catch (erro) {
            toast.error(mensagemDeErro(erro, 'Erro ao acrescentar o item.'));
        } finally {
            setOcupado(null);
        }
    };

    const remover = async (item: ItemDoChecklist) => {
        if (!window.confirm(`Remover "${item.descricao}" do checklist?`)) return;
        setOcupado(item.id);
        try {
            onAtualizado(await excluirItemDoChecklist(obrigacaoId, item.id));
        } catch (erro) {
            toast.error(mensagemDeErro(erro, 'Erro ao remover o item.'));
        } finally {
            setOcupado(null);
        }
    };

    const salvarTexto = async (item: ItemDoChecklist) => {
        const descricao = textoEmEdicao.trim();
        if (!descricao || descricao === item.descricao) {
            setEmEdicao(null);
            return;
        }
        setOcupado(item.id);
        try {
            onAtualizado(await atualizarItemDoChecklist(obrigacaoId, item.id, descricao));
            setEmEdicao(null);
        } catch (erro) {
            toast.error(mensagemDeErro(erro, 'Erro ao renomear o item.'));
        } finally {
            setOcupado(null);
        }
    };

    const mover = async (indice: number, direcao: -1 | 1) => {
        const destino = indice + direcao;
        if (destino < 0 || destino >= itens.length) return;
        const ordem = itens.map((i) => i.id);
        [ordem[indice], ordem[destino]] = [ordem[destino], ordem[indice]];
        setOcupado('ordem');
        try {
            onAtualizado(await reordenarChecklist(obrigacaoId, ordem));
        } catch (erro) {
            toast.error(mensagemDeErro(erro, 'Erro ao reordenar o checklist.'));
        } finally {
            setOcupado(null);
        }
    };

    return (
        <div className="space-y-3">
            <div className="flex items-center justify-between">
                <p className="text-xs text-muted-foreground">
                    {itens.length === 0 ? 'Sem itens' : `${concluidos} de ${itens.length} concluído(s)`}
                </p>
                {ocupado === 'ordem' && <Loader2 className="size-4 animate-spin text-muted-foreground" />}
            </div>

            {itens.length === 0 ? (
                <div className="py-8 text-center">
                    <ListChecks className="mx-auto mb-2 size-7 text-muted-foreground/30" />
                    <p className="text-sm text-muted-foreground">
                        Este tipo de obrigação nasce sem checklist — acrescente os passos que fizerem sentido.
                    </p>
                </div>
            ) : (
                <ul className="divide-y divide-border rounded-md border border-border">
                    {itens.map((item, indice) => {
                        const concluido = override[item.id] ?? item.concluido;
                        const travado = ocupado === item.id || ocupado === 'ordem';
                        return (
                            <li key={item.id} className="flex items-start gap-3 px-3 py-2.5">
                                <input
                                    type="checkbox"
                                    className="mt-1 size-4 shrink-0 cursor-pointer disabled:cursor-not-allowed"
                                    checked={concluido}
                                    disabled={!podeEditar || travado}
                                    onChange={() => alternar(item)}
                                    title={podeEditar ? 'Marcar / desmarcar' : 'Somente leitura'}
                                />

                                <div className="min-w-0 flex-1">
                                    {emEdicao === item.id ? (
                                        <div className="flex items-center gap-2">
                                            <Input
                                                className="h-8"
                                                maxLength={200}
                                                autoFocus
                                                value={textoEmEdicao}
                                                onChange={(e) => setTextoEmEdicao(e.target.value)}
                                                onKeyDown={(e) => {
                                                    if (e.key === 'Enter') salvarTexto(item);
                                                    if (e.key === 'Escape') setEmEdicao(null);
                                                }}
                                            />
                                            <Button size="sm" variant="ghost" className="h-8 px-2" onClick={() => salvarTexto(item)}>
                                                <Check className="size-4" />
                                            </Button>
                                            <Button size="sm" variant="ghost" className="h-8 px-2" onClick={() => setEmEdicao(null)}>
                                                <X className="size-4" />
                                            </Button>
                                        </div>
                                    ) : (
                                        <>
                                            <p className={cn('text-sm', concluido && 'text-muted-foreground line-through')}>
                                                {item.descricao}
                                            </p>
                                            {item.concluido && item.concluido_por && (
                                                <p className="text-[11px] text-muted-foreground">
                                                    por {item.concluido_por.nome} · {formatarDataHora(item.concluido_em)}
                                                </p>
                                            )}
                                        </>
                                    )}
                                </div>

                                {podeEditar && emEdicao !== item.id && (
                                    <div className="flex shrink-0 items-center gap-0.5">
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            className="size-7 p-0"
                                            disabled={indice === 0 || travado}
                                            onClick={() => mover(indice, -1)}
                                            title="Subir"
                                        >
                                            <ArrowUp className="size-3.5" />
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            className="size-7 p-0"
                                            disabled={indice === itens.length - 1 || travado}
                                            onClick={() => mover(indice, 1)}
                                            title="Descer"
                                        >
                                            <ArrowDown className="size-3.5" />
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            className="size-7 p-0"
                                            disabled={travado}
                                            onClick={() => { setEmEdicao(item.id); setTextoEmEdicao(item.descricao); }}
                                            title="Renomear"
                                        >
                                            <Pencil className="size-3.5" />
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            className="size-7 p-0 text-destructive hover:text-destructive"
                                            disabled={travado}
                                            onClick={() => remover(item)}
                                            title="Remover"
                                        >
                                            <Trash2 className="size-3.5" />
                                        </Button>
                                    </div>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}

            {podeEditar && (
                <div className="flex items-center gap-2">
                    <Input
                        className="h-9"
                        maxLength={200}
                        placeholder="Novo item do checklist…"
                        value={novo}
                        onChange={(e) => setNovo(e.target.value)}
                        onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); acrescentar(); } }}
                    />
                    <Button size="sm" variant="outline" disabled={!novo.trim() || ocupado === 'novo'} onClick={acrescentar}>
                        {ocupado === 'novo' ? <Loader2 className="mr-1 size-3.5 animate-spin" /> : <Plus className="mr-1 size-3.5" />}
                        Acrescentar
                    </Button>
                </div>
            )}
        </div>
    );
};

export default ChecklistEditor;
