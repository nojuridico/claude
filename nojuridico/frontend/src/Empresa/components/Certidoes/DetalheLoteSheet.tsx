import React, { useState } from 'react';
import { Plus, Trash2 } from 'lucide-react';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '../../../components/ui/sheet';
import { Input } from '../../../components/ui/input';
import { Label } from '../../../components/ui/label';
import { Textarea } from '../../../components/ui/textarea';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { cn } from '../../../lib/utils';
import type { BatchItem, Gravidade } from './types';

const gravidadeBadgeClass = (g: Gravidade) =>
    g === 'grave' ? 'border-destructive/30 bg-destructive/10 text-destructive'
        : g === 'medio' ? 'border-warning/30 bg-warning/10 text-warning'
            : 'border-info/30 bg-info/10 text-info';

interface DetalheLoteSheetProps {
    item: BatchItem | null;
    onOpenChange: (open: boolean) => void;
    onChange: (patch: Partial<BatchItem>) => void;
}

/**
 * T3 — painel lateral aberto ao clicar numa linha da tabela de conferência:
 * o PDF/imagem local do arquivo (blob, sem upload extra) e os campos que não
 * cabem na tabela — órgão emissor, apontamentos e o texto lido do documento.
 */
export const DetalheLoteSheet: React.FC<DetalheLoteSheetProps> = ({ item, onOpenChange, onChange }) => {
    const [novoNome, setNovoNome] = useState('');
    const [novoDescricao, setNovoDescricao] = useState('');
    const [novoGravidade, setNovoGravidade] = useState<Gravidade>('leve');

    if (!item) return <Sheet open={false} onOpenChange={onOpenChange}><SheetContent /></Sheet>;

    const bloqueado = item.statusSalvar === 'salvando' || item.statusSalvar === 'concluido';
    const ehImagem = item.file.type.startsWith('image/');
    const ehPdf = item.file.type.includes('pdf') || /\.pdf$/i.test(item.file.name);
    const textoLido = [item.nomeEnvolvidosLido, ...(item.outrosEnvolvidos || [])].filter(Boolean).join(' | ');

    const adicionar = () => {
        if (!novoNome.trim()) return;
        onChange({
            apontamentos: [...item.apontamentos, { tempId: `${Date.now()}-${Math.random()}`, nome: novoNome.trim(), descricao_apontamento: novoDescricao.trim(), gravidade: novoGravidade }],
            possuiApontamentos: true,
        });
        setNovoNome(''); setNovoDescricao(''); setNovoGravidade('leve');
    };

    const remover = (tempId: string) => onChange({ apontamentos: item.apontamentos.filter(a => a.tempId !== tempId) });

    return (
        <Sheet open={!!item} onOpenChange={onOpenChange}>
            <SheetContent side="right" className="w-full sm:max-w-3xl">
                <SheetHeader>
                    <SheetTitle className="truncate">{item.nome || item.file.name}</SheetTitle>
                    <SheetDescription>Documento local — órgão, apontamentos e texto lido. Tipo, titular e datas ficam na tabela.</SheetDescription>
                </SheetHeader>

                <div className="grid min-h-0 flex-1 gap-4 overflow-hidden px-4 pb-4 lg:grid-cols-2">
                    <div className="h-[320px] overflow-hidden rounded-lg border border-border bg-muted/30 lg:h-full">
                        {ehImagem ? (
                            <div className="flex h-full items-center justify-center overflow-auto p-2">
                                <img src={item.previewUrl} alt={item.file.name} className="max-h-full max-w-full object-contain" />
                            </div>
                        ) : ehPdf ? (
                            <iframe title={item.file.name} src={item.previewUrl} className="h-full w-full" />
                        ) : (
                            <div className="flex h-full flex-col items-center justify-center gap-2 p-6 text-center text-sm text-muted-foreground">
                                <p>Não é possível pré-visualizar este tipo de arquivo.</p>
                                <a href={item.previewUrl} download={item.file.name} className="font-medium text-primary hover:underline">Baixar {item.file.name}</a>
                            </div>
                        )}
                    </div>

                    <div className="space-y-4 overflow-y-auto pr-1">
                        <div className="space-y-1.5">
                            <Label className="text-xs">Órgão emissor</Label>
                            <Input value={item.orgaoEmissor} onChange={e => onChange({ orgaoEmissor: e.target.value })} disabled={bloqueado} placeholder="Ex: Receita Federal" />
                        </div>

                        <div className="rounded-lg border border-border">
                            <div className="border-b border-border px-3 py-2 text-xs font-medium text-muted-foreground">Texto lido do documento</div>
                            <div className="p-3">
                                <p className="text-xs text-muted-foreground">{textoLido || 'Nada lido do documento.'}</p>
                            </div>
                        </div>

                        <div className="rounded-lg border border-border p-3">
                            <label className="flex cursor-pointer items-center gap-2">
                                <input
                                    type="checkbox"
                                    checked={item.possuiApontamentos}
                                    onChange={e => onChange({ possuiApontamentos: e.target.checked })}
                                    disabled={bloqueado}
                                    className="size-4 rounded border-border text-warning focus:ring-warning"
                                />
                                <span className="text-sm font-semibold">Possui apontamentos/pendências</span>
                                {item.apontamentos.length > 0 && (
                                    <Badge variant="outline" className="border-warning/30 bg-warning/10 text-[9px] text-warning">{item.apontamentos.length}</Badge>
                                )}
                            </label>

                            {item.possuiApontamentos && (
                                <div className="mt-3 space-y-2">
                                    {item.apontamentos.map(apt => (
                                        <div key={apt.tempId} className="flex items-start gap-2 rounded-md border border-border bg-muted/30 px-3 py-2">
                                            <div className="min-w-0 flex-1">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <span className="text-sm font-medium">{apt.nome}</span>
                                                    <Badge variant="outline" className={cn('text-[9px]', gravidadeBadgeClass(apt.gravidade))}>{apt.gravidade}</Badge>
                                                </div>
                                                {apt.descricao_apontamento && <p className="mt-0.5 text-xs text-muted-foreground">{apt.descricao_apontamento}</p>}
                                            </div>
                                            {!bloqueado && (
                                                <Button variant="ghost" size="icon" className="size-6 shrink-0 text-muted-foreground hover:text-destructive" onClick={() => remover(apt.tempId)}>
                                                    <Trash2 size={13} />
                                                </Button>
                                            )}
                                        </div>
                                    ))}
                                    {!bloqueado && (
                                        <div className="space-y-2 rounded-md border border-border bg-card p-2">
                                            <Input value={novoNome} onChange={e => setNovoNome(e.target.value)} placeholder="Nome do apontamento" className="h-8 text-sm" />
                                            <Textarea value={novoDescricao} onChange={e => setNovoDescricao(e.target.value)} placeholder="Descrição (opcional)" rows={2} className="text-sm" />
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                {(['leve', 'medio', 'grave'] as Gravidade[]).map(g => (
                                                    <button key={g} type="button" onClick={() => setNovoGravidade(g)} className={cn('rounded-md border px-2 py-0.5 text-[11px] font-medium', novoGravidade === g ? gravidadeBadgeClass(g) : 'border-border text-muted-foreground')}>
                                                        {g}
                                                    </button>
                                                ))}
                                                <Button size="sm" className="ml-auto h-7" onClick={adicionar} disabled={!novoNome.trim()}>
                                                    <Plus size={12} /> Adicionar
                                                </Button>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            </SheetContent>
        </Sheet>
    );
};

export default DetalheLoteSheet;
