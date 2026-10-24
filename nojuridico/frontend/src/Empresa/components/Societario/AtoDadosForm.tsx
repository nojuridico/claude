import React, { useEffect, useState } from 'react';
import { Loader2, Save } from 'lucide-react';
import { toast } from 'sonner';

import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { Label } from '../../../components/ui/label';
import { Textarea } from '../../../components/ui/textarea';
import {
    ErroApi,
    TIPOS_DE_ATO,
    atualizarAto,
    formatarData,
    hojeISO,
    mensagemDeErro,
    type AtoCompleto,
} from '../../services/societarioApi';

interface AtoDadosFormProps {
    aberto: boolean;
    onFechar: () => void;
    ato: AtoCompleto;
    onSalvo: () => void;
}

/**
 * Os campos descritivos do ato — os únicos que o PUT alcança. `numero`,
 * `ordem` e `status` são do sistema, e o `tipo_ato` congela quando o ato sai de
 * rascunho (já há minuta escrita para aquele tipo).
 *
 * `data_registro` mora aqui e não numa etapa do workflow porque é um dado do
 * ato, não um efeito da transição — mas é ela que a guarda de `registrado`
 * cobra (422 `data_registro_ausente`).
 */
export const AtoDadosForm: React.FC<AtoDadosFormProps> = ({ aberto, onFechar, ato, onSalvo }) => {
    const [tipo, setTipo] = useState(ato.tipo_ato);
    const [titulo, setTitulo] = useState(ato.titulo);
    const [descricao, setDescricao] = useState(ato.descricao ?? '');
    const [dataAssinatura, setDataAssinatura] = useState(ato.data_assinatura ?? '');
    const [dataRegistro, setDataRegistro] = useState(ato.data_registro ?? '');
    const [orgao, setOrgao] = useState(ato.orgao_registro ?? '');
    const [protocolo, setProtocolo] = useState(ato.protocolo ?? '');
    const [salvando, setSalvando] = useState(false);
    // O erro de campo do backend (hoje: `data_registro` futura) fica ao lado do
    // campo, e não só no toast — é ali que o usuário vai corrigir.
    const [erroDaData, setErroDaData] = useState<string | null>(null);

    const emRascunho = ato.status === 'rascunho';

    useEffect(() => {
        if (!aberto) return;
        setTipo(ato.tipo_ato);
        setTitulo(ato.titulo);
        setDescricao(ato.descricao ?? '');
        setDataAssinatura(ato.data_assinatura ?? '');
        setDataRegistro(ato.data_registro ?? '');
        setOrgao(ato.orgao_registro ?? '');
        setProtocolo(ato.protocolo ?? '');
        setErroDaData(null);
    }, [aberto, ato]);

    const salvar = async () => {
        if (!titulo.trim()) {
            toast.error('Informe o título do ato.');
            return;
        }
        setSalvando(true);
        setErroDaData(null);
        try {
            const resposta = await atualizarAto(ato.id, {
                // O tipo só viaja em rascunho — depois disso o backend recusa
                // com 422 `tipo_ato_imutavel`, e mandá-lo igual seria ruído.
                ...(emRascunho && tipo !== ato.tipo_ato ? { tipo_ato: tipo } : {}),
                titulo: titulo.trim(),
                descricao: descricao.trim() || null,
                data_assinatura: dataAssinatura || null,
                data_registro: dataRegistro || null,
                orgao_registro: orgao.trim() || null,
                protocolo: protocolo.trim() || null,
            });
            toast.success(resposta.message || 'Ato atualizado.');
            onSalvo();
            onFechar();
        } catch (erro) {
            toast.error(mensagemDeErro(erro, 'Erro ao salvar o ato.'));
            // `data_registro` no futuro (`before_or_equal:today`) volta como erro
            // de campo; o `codigo` `data_registro_futura` é o mesmo caso vindo da
            // guarda da validação.
            if (erro instanceof ErroApi) {
                const doCampo = erro.errors?.data_registro?.[0];
                if (doCampo || erro.codigo === 'data_registro_futura') {
                    setErroDaData(doCampo || erro.message);
                }
            }
        } finally {
            setSalvando(false);
        }
    };

    return (
        <Dialog open={aberto} onOpenChange={(v) => !v && onFechar()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Editar ato</DialogTitle>
                    <DialogDescription>
                        {ato.numero} · a data de registro e o documento registrado são exigidos para o ato chegar a
                        “registrado”.
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <div>
                        <Label className="mb-1.5 block text-xs">Tipo do ato</Label>
                        <select
                            className="h-10 w-full rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:opacity-60"
                            value={tipo}
                            disabled={!emRascunho}
                            onChange={(e) => setTipo(e.target.value)}
                        >
                            {Object.entries(TIPOS_DE_ATO).map(([valor, rotulo]) => (
                                <option key={valor} value={valor}>{rotulo}</option>
                            ))}
                        </select>
                        {!emRascunho && (
                            <p className="mt-1 text-[11px] text-muted-foreground">O tipo só muda enquanto o ato está em rascunho.</p>
                        )}
                    </div>
                    <div>
                        <Label className="mb-1.5 block text-xs">Título *</Label>
                        <Input value={titulo} maxLength={200} onChange={(e) => setTitulo(e.target.value)} />
                    </div>
                    <div>
                        <Label className="mb-1.5 block text-xs">Descrição</Label>
                        <Textarea rows={3} value={descricao} onChange={(e) => setDescricao(e.target.value)} />
                    </div>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div>
                            <Label className="mb-1.5 block text-xs">Data de assinatura</Label>
                            <Input type="date" value={dataAssinatura} onChange={(e) => setDataAssinatura(e.target.value)} />
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Data de registro</Label>
                            <Input
                                type="date"
                                value={dataRegistro}
                                // O registro é um fato consumado: uma data futura
                                // dataria a posição societária num dia que ainda
                                // não chegou. O backend recusa; o `max` evita a
                                // viagem.
                                max={hojeISO()}
                                aria-invalid={!!erroDaData}
                                onChange={(e) => { setDataRegistro(e.target.value); setErroDaData(null); }}
                            />
                            {erroDaData ? (
                                <p className="mt-1 text-[11px] text-destructive">{erroDaData}</p>
                            ) : (
                                <p className="mt-1 text-[11px] text-muted-foreground">
                                    Não pode ser futura (hoje: {formatarData(hojeISO())}).
                                </p>
                            )}
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Órgão de registro</Label>
                            <Input value={orgao} maxLength={120} onChange={(e) => setOrgao(e.target.value)} placeholder="Junta Comercial…" />
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Protocolo</Label>
                            <Input value={protocolo} maxLength={80} onChange={(e) => setProtocolo(e.target.value)} />
                        </div>
                    </div>
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={onFechar} disabled={salvando}>Cancelar</Button>
                    <Button onClick={salvar} disabled={salvando}>
                        {salvando ? <Loader2 className="mr-2 size-4 animate-spin" /> : <Save className="mr-2 size-4" />}
                        Salvar
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
};

export default AtoDadosForm;
