import React, { useEffect, useState } from 'react';
import { AlertTriangle, Loader2, Save, ShieldCheck } from 'lucide-react';
import { toast } from 'sonner';

import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert';
import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { Label } from '../../../components/ui/label';
import { Textarea } from '../../../components/ui/textarea';
import SeletorDeParte from './SeletorDeParte';
import {
    CARGOS,
    ErroApi,
    FORMAS_REPRESENTACAO,
    atualizarAdministracao,
    criarAdministracao,
    detalharErro,
    hojeISO,
    type Administracao,
    type Cargo,
    type FormaRepresentacao,
    type ParteDaEmpresa,
} from '../../services/societarioApi';

interface AdministracaoFormProps {
    aberto: boolean;
    onFechar: () => void;
    sociedadeId: number;
    /**
     * Presente => o formulário edita este registro (PUT) em vez de nomear um
     * novo (POST). Quem abre em modo de edição já filtrou os registros que o
     * backend aceita editar (vigente e sem `ato_nomeacao_id`).
     */
    administracao?: Administracao | null;
    onSalvo: () => void;
}

const campoClasse = 'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

/**
 * Nomeação e edição de administrador.
 *
 * Diferente da participação, aqui `data_fim` NÃO é imutável: ela é a data
 * PREVISTA do fim do mandato, e corrigir uma previsão errada não reescreve
 * história — por isso o backend deixa editá-la (e o toggle de mandato
 * indeterminado) mesmo em registro vigente. Quem já é imutável é
 * `data_inicio`, que aparece desabilitada em edição pelo mesmo motivo da
 * participação. Mandato por prazo indeterminado não aceita data de término.
 */
export const AdministracaoForm: React.FC<AdministracaoFormProps> = ({ aberto, onFechar, sociedadeId, administracao, onSalvo }) => {
    const emEdicao = !!administracao;

    const [parte, setParte] = useState<ParteDaEmpresa | null>(null);
    const [cargo, setCargo] = useState<Cargo>('administrador');
    const [cargoDescricao, setCargoDescricao] = useState('');
    const [dataNomeacao, setDataNomeacao] = useState('');
    const [dataInicio, setDataInicio] = useState(hojeISO());
    const [indeterminado, setIndeterminado] = useState(true);
    const [dataFim, setDataFim] = useState('');
    const [formaRepresentacao, setFormaRepresentacao] = useState<FormaRepresentacao | ''>('');
    const [poderes, setPoderes] = useState('');
    const [restricoes, setRestricoes] = useState('');
    const [salvando, setSalvando] = useState(false);
    const [erroSalvar, setErroSalvar] = useState<ErroApi | null>(null);

    useEffect(() => {
        if (!aberto) return;
        setErroSalvar(null);
        if (administracao) {
            setParte(administracao.parte);
            setCargo(administracao.cargo);
            setCargoDescricao(administracao.cargo_descricao || '');
            setDataNomeacao(administracao.data_nomeacao || '');
            setDataInicio(administracao.data_inicio || hojeISO());
            setIndeterminado(administracao.mandato_indeterminado);
            setDataFim(administracao.data_fim || '');
            setFormaRepresentacao(administracao.forma_representacao || '');
            setPoderes(administracao.poderes || '');
            setRestricoes(administracao.restricoes || '');
        } else {
            setParte(null);
            setCargo('administrador');
            setCargoDescricao('');
            setDataNomeacao('');
            setDataInicio(hojeISO());
            setIndeterminado(true);
            setDataFim('');
            setFormaRepresentacao('');
            setPoderes('');
            setRestricoes('');
        }
    }, [aberto, administracao]);

    const salvar = async () => {
        if (!parte) {
            toast.error('Escolha a pessoa.');
            return;
        }
        if (cargo === 'outro' && !cargoDescricao.trim()) {
            toast.error('Descreva o cargo quando ele for “outro”.');
            return;
        }
        if (!indeterminado && !dataFim) {
            toast.error('Mandato com prazo determinado exige a data de término prevista.');
            return;
        }

        setSalvando(true);
        setErroSalvar(null);
        try {
            // Em edição o formulário mostra TODOS os campos editáveis, então um
            // campo esvaziado (ex.: trocar "outro" por um cargo da lista, ou
            // virar indeterminado) manda `null` — apaga de verdade — em vez de
            // `undefined`, que o PUT parcial ignoraria e manteria o valor
            // antigo gravado, incoerente com o que a tela está mostrando.
            const dadosEditaveis = {
                pessoa_parte_id: parte.id,
                cargo,
                cargo_descricao: cargo === 'outro' ? cargoDescricao.trim() : emEdicao ? null : undefined,
                data_nomeacao: dataNomeacao || (emEdicao ? null : undefined),
                // Indeterminado nunca manda `data_fim`: o backend rejeita a
                // combinação (o campo é a previsão de término do mandato).
                data_fim: indeterminado ? (emEdicao ? null : undefined) : dataFim,
                mandato_indeterminado: indeterminado,
                forma_representacao: formaRepresentacao || (emEdicao ? null : undefined),
                poderes: poderes.trim() || (emEdicao ? null : undefined),
                restricoes: restricoes.trim() || (emEdicao ? null : undefined),
            };

            const resposta = emEdicao
                ? await atualizarAdministracao(administracao!.id, dadosEditaveis)
                : await criarAdministracao(sociedadeId, { ...dadosEditaveis, data_inicio: dataInicio });

            toast.success(resposta.message || (emEdicao ? 'Administração atualizada.' : 'Administrador nomeado.'));
            onSalvo();
            onFechar();
        } catch (erro) {
            // `registro_de_ato`, `registro_encerrado`, e as incoerências de
            // mandato (`data_fim` exigida/indevida) — mostrado no corpo do
            // modal, não como toast que some sozinho, para o usuário corrigir
            // sem perder o que já preencheu.
            if (erro instanceof ErroApi) {
                setErroSalvar(erro);
            } else {
                toast.error('Erro ao salvar a administração.');
            }
        } finally {
            setSalvando(false);
        }
    };

    return (
        <Dialog open={aberto} onOpenChange={(v) => !v && onFechar()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{emEdicao ? 'Editar administração' : 'Nomear administrador'}</DialogTitle>
                    <DialogDescription>
                        {emEdicao
                            ? 'A data de início do mandato não pode ser alterada aqui. Para encerrar o mandato de fato, use "Encerrar"; para apagar um lançamento errado, use "Excluir".'
                            : 'A mesma pessoa pode ocupar mais de um cargo vigente (diretor e conselheiro, por exemplo).'}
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
                    <SeletorDeParte rotulo="Pessoa *" valor={parte} onChange={setParte} ajuda="Cadastro de Partes da empresa." />

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div>
                            <Label className="mb-1.5 block text-xs">Cargo *</Label>
                            <select className={campoClasse} value={cargo} onChange={(e) => setCargo(e.target.value as Cargo)}>
                                {CARGOS.map((c) => (
                                    <option key={c.valor} value={c.valor}>{c.rotulo}</option>
                                ))}
                            </select>
                        </div>
                        {cargo === 'outro' && (
                            <div>
                                <Label className="mb-1.5 block text-xs">Descrição do cargo *</Label>
                                <Input value={cargoDescricao} onChange={(e) => setCargoDescricao(e.target.value)} />
                            </div>
                        )}
                        <div>
                            <Label className="mb-1.5 block text-xs">Data de nomeação</Label>
                            <Input type="date" value={dataNomeacao} onChange={(e) => setDataNomeacao(e.target.value)} />
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Início do mandato *</Label>
                            <Input type="date" value={dataInicio} disabled={emEdicao} onChange={(e) => setDataInicio(e.target.value)} />
                            {emEdicao && (
                                <p className="mt-1 text-[11px] text-muted-foreground">Não pode ser alterada depois do cadastro.</p>
                            )}
                        </div>
                    </div>

                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={indeterminado} onChange={(e) => { setIndeterminado(e.target.checked); if (e.target.checked) setDataFim(''); }} />
                        Mandato por prazo indeterminado
                    </label>

                    {!indeterminado && (
                        <div>
                            <Label className="mb-1.5 block text-xs">Término previsto *</Label>
                            <Input type="date" value={dataFim} onChange={(e) => setDataFim(e.target.value)} />
                            <p className="mt-1 text-[11px] text-muted-foreground">
                                É uma previsão: o mandato segue vigente até ser encerrado.
                            </p>
                        </div>
                    )}

                    <div>
                        <Label className="mb-1.5 block text-xs">Forma de representação</Label>
                        <select className={campoClasse} value={formaRepresentacao} onChange={(e) => setFormaRepresentacao(e.target.value as FormaRepresentacao | '')}>
                            <option value="">Não informada</option>
                            {FORMAS_REPRESENTACAO.map((f) => (
                                <option key={f.valor} value={f.valor}>{f.rotulo}</option>
                            ))}
                        </select>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div>
                            <Label className="mb-1.5 block text-xs">Poderes</Label>
                            <Textarea rows={2} value={poderes} onChange={(e) => setPoderes(e.target.value)} />
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Restrições</Label>
                            <Textarea rows={2} value={restricoes} onChange={(e) => setRestricoes(e.target.value)} />
                        </div>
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
                            <ShieldCheck className="mr-2 size-4" />
                        )}
                        {emEdicao ? 'Salvar' : 'Nomear'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
};

export default AdministracaoForm;
