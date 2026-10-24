import React, { useEffect, useState } from 'react';
import { FilePlus, Loader2 } from 'lucide-react';
import { toast } from 'sonner';

import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { Label } from '../../../components/ui/label';
import { Textarea } from '../../../components/ui/textarea';
import { ErroApi, TIPOS_DE_ATO, criarAto, type Ato } from '../../services/societarioApi';

interface NovoAtoFormProps {
    aberto: boolean;
    onFechar: () => void;
    sociedadeId: number;
    onCriado: (ato: Ato) => void;
}

/**
 * Abertura de um ato. Só o essencial: tipo, título e descrição.
 *
 * Datas, órgão e protocolo ficam para o detalhe — eles chegam quando o ato
 * anda, não quando ele nasce. O ato nasce em `rascunho`, amarrado à versão
 * vigente da sociedade (`versao_base_id`), e o número (`ATO-{ano}-{seq}`) é do
 * sistema.
 */
export const NovoAtoForm: React.FC<NovoAtoFormProps> = ({ aberto, onFechar, sociedadeId, onCriado }) => {
    const [tipo, setTipo] = useState('alteracao_contratual');
    const [titulo, setTitulo] = useState('');
    const [descricao, setDescricao] = useState('');
    const [salvando, setSalvando] = useState(false);

    useEffect(() => {
        if (!aberto) return;
        setTipo('alteracao_contratual');
        setTitulo('');
        setDescricao('');
    }, [aberto]);

    const salvar = async () => {
        if (!titulo.trim()) {
            toast.error('Informe o título do ato.');
            return;
        }
        setSalvando(true);
        try {
            const resposta = await criarAto(sociedadeId, {
                tipo_ato: tipo,
                titulo: titulo.trim(),
                descricao: descricao.trim() || undefined,
            });
            toast.success(resposta.message || 'Ato criado.');
            onCriado(resposta.ato);
            onFechar();
        } catch (erro) {
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao criar o ato.');
        } finally {
            setSalvando(false);
        }
    };

    return (
        <Dialog open={aberto} onOpenChange={(v) => !v && onFechar()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Novo ato</DialogTitle>
                    <DialogDescription>
                        O ato nasce em rascunho. O tipo só pode ser trocado enquanto ele estiver em rascunho.
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <div>
                        <Label className="mb-1.5 block text-xs">Tipo do ato *</Label>
                        <select
                            className="h-10 w-full rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            value={tipo}
                            onChange={(e) => setTipo(e.target.value)}
                        >
                            {Object.entries(TIPOS_DE_ATO).map(([valor, rotulo]) => (
                                <option key={valor} value={valor}>{rotulo}</option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <Label className="mb-1.5 block text-xs">Título *</Label>
                        <Input
                            value={titulo}
                            maxLength={200}
                            onChange={(e) => setTitulo(e.target.value)}
                            placeholder="Ex.: 3ª Alteração Contratual — cessão de quotas"
                        />
                    </div>
                    <div>
                        <Label className="mb-1.5 block text-xs">Descrição</Label>
                        <Textarea rows={3} value={descricao} onChange={(e) => setDescricao(e.target.value)} />
                    </div>
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={onFechar} disabled={salvando}>Cancelar</Button>
                    <Button onClick={salvar} disabled={salvando}>
                        {salvando ? <Loader2 className="mr-2 size-4 animate-spin" /> : <FilePlus className="mr-2 size-4" />}
                        Criar ato
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
};

export default NovoAtoForm;
