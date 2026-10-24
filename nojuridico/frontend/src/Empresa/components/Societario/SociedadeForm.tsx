import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Building2, Check, Loader2, Search } from 'lucide-react';
import { toast } from 'sonner';

import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { Label } from '../../../components/ui/label';
import { Textarea } from '../../../components/ui/textarea';
import { cn } from '../../../lib/utils';
import {
    ErroApi,
    MESES,
    TIPOS_SOCIETARIOS,
    atualizarSociedade,
    buscarPartes,
    criarSociedade,
    mascararCnpj,
    mascararMoeda,
    moedaParaNumero,
    nomeDaParte,
    somenteDigitos,
    type NovaSociedade,
    type ParteDaEmpresa,
    type Sociedade,
    type StatusSociedade,
    type TipoSocietario,
} from '../../services/societarioApi';

interface SociedadeFormProps {
    aberto: boolean;
    onFechar: () => void;
    /** Presente = edição (PUT parcial, sem CNPJ). Ausente = cadastro. */
    sociedade?: Sociedade | null;
    onSalvo: (sociedade: Sociedade, parteCriada: boolean) => void;
}

// Fevereiro com 29: o dia do exercício social é um par mês/dia fixo do
// calendário contábil, não uma data de um ano específico.
const DIAS_NO_MES: Record<string, number> = {
    '01': 31, '02': 29, '03': 31, '04': 30, '05': 31, '06': 30,
    '07': 31, '08': 31, '09': 30, '10': 31, '11': 30, '12': 31,
};

const campoClasse = 'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

/** Seletor de exercício social — o backend guarda `MM-DD` e valida o dia dentro do mês. */
const ExercicioMMDD: React.FC<{ rotulo: string; valor: string; onChange: (v: string) => void }> = ({ rotulo, valor, onChange }) => {
    const [mes, dia] = (valor || '01-01').split('-');
    const diasDoMes = DIAS_NO_MES[mes] ?? 31;

    return (
        <div>
            <Label className="mb-1.5 block text-xs">{rotulo}</Label>
            <div className="flex gap-2">
                <select
                    className={campoClasse}
                    value={mes}
                    onChange={(e) => {
                        const novoMes = e.target.value;
                        // Trocar de março para fevereiro com dia 31 gravaria `02-31`,
                        // que o backend rejeita — o dia é aparado aqui.
                        const maximo = DIAS_NO_MES[novoMes] ?? 31;
                        const novoDia = Math.min(Number(dia), maximo);
                        onChange(`${novoMes}-${String(novoDia).padStart(2, '0')}`);
                    }}
                >
                    {MESES.map((m) => (
                        <option key={m.valor} value={m.valor}>{m.rotulo}</option>
                    ))}
                </select>
                <select
                    className={cn(campoClasse, 'w-24')}
                    value={dia}
                    onChange={(e) => onChange(`${mes}-${e.target.value}`)}
                >
                    {Array.from({ length: diasDoMes }, (_, i) => String(i + 1).padStart(2, '0')).map((d) => (
                        <option key={d} value={d}>{d}</option>
                    ))}
                </select>
            </div>
        </div>
    );
};

export const SociedadeForm: React.FC<SociedadeFormProps> = ({ aberto, onFechar, sociedade, onSalvo }) => {
    const editando = !!sociedade;

    const [documento, setDocumento] = useState('');
    const [buscandoParte, setBuscandoParte] = useState(false);
    const [parteVinculada, setParteVinculada] = useState<ParteDaEmpresa | null>(null);
    const [cnpjConsultado, setCnpjConsultado] = useState('');

    const [razaoSocial, setRazaoSocial] = useState('');
    const [nomeFantasia, setNomeFantasia] = useState('');
    const [tipoSocietario, setTipoSocietario] = useState<TipoSocietario>('ltda');
    const [nire, setNire] = useState('');
    const [naturezaJuridica, setNaturezaJuridica] = useState('');
    const [dataConstituicao, setDataConstituicao] = useState('');
    const [orgaoRegistro, setOrgaoRegistro] = useState('');
    const [capitalSocial, setCapitalSocial] = useState('');
    const [capitalIntegralizado, setCapitalIntegralizado] = useState('');
    const [quantidadeQuotas, setQuantidadeQuotas] = useState('');
    const [valorNominal, setValorNominal] = useState('');
    const [exercicioInicio, setExercicioInicio] = useState('01-01');
    const [exercicioFim, setExercicioFim] = useState('12-31');
    const [objetoSocial, setObjetoSocial] = useState('');
    const [observacoes, setObservacoes] = useState('');
    const [status, setStatus] = useState<StatusSociedade>('ativa');
    const [salvando, setSalvando] = useState(false);

    // Reidrata o formulário sempre que ele abre (evita carregar o rascunho do
    // cadastro anterior, e traz os dados da sociedade no modo edição).
    useEffect(() => {
        if (!aberto) return;
        setDocumento(sociedade?.parte?.documento ? mascararCnpj(sociedade.parte.documento) : '');
        setParteVinculada(null);
        setCnpjConsultado('');
        setRazaoSocial(sociedade?.parte?.razao_social || '');
        setNomeFantasia(sociedade?.parte?.nome_fantasia || '');
        setTipoSocietario(sociedade?.tipo_societario || 'ltda');
        setNire(sociedade?.nire || '');
        setNaturezaJuridica(sociedade?.natureza_juridica || '');
        setDataConstituicao(sociedade?.data_constituicao?.split('T')[0] || '');
        setOrgaoRegistro(sociedade?.orgao_registro || '');
        setCapitalSocial(sociedade?.capital_social ? mascararMoeda(String(Math.round(Number(sociedade.capital_social) * 100))) : '');
        setCapitalIntegralizado(
            sociedade?.capital_integralizado ? mascararMoeda(String(Math.round(Number(sociedade.capital_integralizado) * 100))) : ''
        );
        setQuantidadeQuotas(sociedade?.quantidade_quotas ? String(sociedade.quantidade_quotas) : '');
        setValorNominal(sociedade?.valor_nominal ? mascararMoeda(String(Math.round(Number(sociedade.valor_nominal) * 100))) : '');
        setExercicioInicio(sociedade?.exercicio_inicio || '01-01');
        setExercicioFim(sociedade?.exercicio_fim || '12-31');
        setObjetoSocial(sociedade?.objeto_social || '');
        setObservacoes(sociedade?.observacoes || '');
        setStatus(sociedade?.status || 'ativa');
    }, [aberto, sociedade]);

    const digitos = useMemo(() => somenteDigitos(documento), [documento]);

    /**
     * Ao sair do campo do CNPJ, procura uma Parte PJ da empresa com aquele
     * documento. O backend resolve isso de novo no POST (é ele quem decide
     * vincular ou criar) — aqui a busca serve só para a tela dizer, antes de
     * salvar, se vai vincular a um cadastro existente ou pedir razão social.
     *
     * A consulta vai nas duas formas do documento porque a base tem CNPJ com
     * máscara (Partes antigas) e só dígitos (Partes criadas pelo módulo).
     */
    const procurarParte = useCallback(async () => {
        if (editando || digitos.length !== 14 || digitos === cnpjConsultado) return;

        setBuscandoParte(true);
        setCnpjConsultado(digitos);
        try {
            const [porDigitos, porMascara] = await Promise.all([
                buscarPartes(digitos, 'pj').catch(() => [] as ParteDaEmpresa[]),
                buscarPartes(mascararCnpj(digitos), 'pj').catch(() => [] as ParteDaEmpresa[]),
            ]);
            const achada = [...porDigitos, ...porMascara].find((p) => somenteDigitos(p.documento || '') === digitos) || null;
            setParteVinculada(achada);
            if (achada) {
                setRazaoSocial(achada.razao_social || '');
                setNomeFantasia(achada.nome_fantasia || '');
            }
        } finally {
            setBuscandoParte(false);
        }
    }, [digitos, cnpjConsultado, editando]);

    const salvar = async () => {
        if (!editando && digitos.length !== 14) {
            toast.error('Informe um CNPJ com 14 dígitos.');
            return;
        }
        if (!editando && !parteVinculada && !razaoSocial.trim()) {
            toast.error('Informe a razão social — não há parte cadastrada com esse CNPJ.');
            return;
        }

        // O que é da sociedade vai sempre; o que é da Parte só no cadastro de
        // uma Parte nova (o backend nunca sobrescreve Parte existente, e no PUT
        // esses campos nem são aceitos).
        const societario = {
            tipo_societario: tipoSocietario,
            nire: nire.trim() || undefined,
            natureza_juridica: naturezaJuridica.trim() || undefined,
            data_constituicao: dataConstituicao || undefined,
            orgao_registro: orgaoRegistro.trim() || undefined,
            objeto_social: objetoSocial.trim() || undefined,
            capital_social: moedaParaNumero(capitalSocial),
            capital_integralizado: moedaParaNumero(capitalIntegralizado),
            quantidade_quotas: quantidadeQuotas ? Number(quantidadeQuotas) : undefined,
            valor_nominal: moedaParaNumero(valorNominal),
            exercicio_inicio: exercicioInicio,
            exercicio_fim: exercicioFim,
            status,
            observacoes: observacoes.trim() || undefined,
        };

        setSalvando(true);
        try {
            if (editando && sociedade) {
                const resposta = await atualizarSociedade(sociedade.id, societario);
                toast.success(resposta.message || 'Sociedade atualizada.');
                onSalvo(resposta.sociedade, false);
            } else {
                const payload: NovaSociedade = {
                    documento: digitos,
                    ...societario,
                    ...(parteVinculada
                        ? {}
                        : { razao_social: razaoSocial.trim(), nome_fantasia: nomeFantasia.trim() || undefined }),
                };
                const resposta = await criarSociedade(payload);
                toast.success(resposta.message || 'Sociedade cadastrada.');
                if (resposta.parte_criada) {
                    toast.info('A parte PJ foi criada junto — complete o cadastro dela em Partes.');
                }
                onSalvo(resposta.sociedade, resposta.parte_criada);
            }
            onFechar();
        } catch (erro) {
            // A mensagem vem do backend (`cnpj_ja_cadastrado`,
            // `razao_social_obrigatoria`, capital integralizado > social…).
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao salvar a sociedade.');
        } finally {
            setSalvando(false);
        }
    };

    return (
        <Dialog open={aberto} onOpenChange={(v) => !v && onFechar()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{editando ? 'Editar sociedade' : 'Nova sociedade'}</DialogTitle>
                    <DialogDescription>
                        {editando
                            ? 'Identidade e endereço são editados no cadastro da parte; aqui ficam os dados societários.'
                            : 'Informe o CNPJ: se já houver uma parte PJ com ele, a sociedade é vinculada a ela.'}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div>
                            <Label className="mb-1.5 block text-xs">CNPJ *</Label>
                            <div className="relative">
                                <Input
                                    value={documento}
                                    onChange={(e) => { setDocumento(mascararCnpj(e.target.value)); setParteVinculada(null); }}
                                    onBlur={procurarParte}
                                    placeholder="00.000.000/0000-00"
                                    disabled={editando}
                                    inputMode="numeric"
                                />
                                {buscandoParte && (
                                    <Loader2 className="absolute right-2 top-2.5 size-4 animate-spin text-muted-foreground" />
                                )}
                            </div>
                            {!editando && cnpjConsultado === digitos && !buscandoParte && (
                                parteVinculada ? (
                                    <p className="mt-1.5 flex items-center gap-1.5 text-xs text-success">
                                        <Check className="size-3.5" />
                                        Vincular à parte <strong>{nomeDaParte(parteVinculada)}</strong> (#{parteVinculada.id})
                                    </p>
                                ) : (
                                    <p className="mt-1.5 flex items-center gap-1.5 text-xs text-muted-foreground">
                                        <Search className="size-3.5" />
                                        Nenhuma parte com esse CNPJ — ela será criada com a razão social abaixo.
                                    </p>
                                )
                            )}
                        </div>

                        <div>
                            <Label className="mb-1.5 block text-xs">Tipo societário *</Label>
                            <select className={campoClasse} value={tipoSocietario} onChange={(e) => setTipoSocietario(e.target.value as TipoSocietario)}>
                                {TIPOS_SOCIETARIOS.map((t) => (
                                    <option key={t.valor} value={t.valor}>{t.rotulo}</option>
                                ))}
                            </select>
                        </div>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div>
                            <Label className="mb-1.5 block text-xs">
                                Razão social {!editando && !parteVinculada ? '*' : ''}
                            </Label>
                            <Input
                                value={razaoSocial}
                                onChange={(e) => setRazaoSocial(e.target.value)}
                                disabled={editando || !!parteVinculada}
                                placeholder="Alfa Participações Ltda"
                            />
                            {(editando || parteVinculada) && (
                                <p className="mt-1 text-[11px] text-muted-foreground">Editável no cadastro da parte.</p>
                            )}
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Nome fantasia</Label>
                            <Input
                                value={nomeFantasia}
                                onChange={(e) => setNomeFantasia(e.target.value)}
                                disabled={editando || !!parteVinculada}
                            />
                        </div>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-3">
                        <div>
                            <Label className="mb-1.5 block text-xs">NIRE</Label>
                            <Input value={nire} onChange={(e) => setNire(e.target.value)} />
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Data de constituição</Label>
                            <Input type="date" value={dataConstituicao} onChange={(e) => setDataConstituicao(e.target.value)} />
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Órgão de registro</Label>
                            <Input value={orgaoRegistro} onChange={(e) => setOrgaoRegistro(e.target.value)} placeholder="JUCESP" />
                        </div>
                    </div>

                    <div>
                        <Label className="mb-1.5 block text-xs">Natureza jurídica</Label>
                        <Input value={naturezaJuridica} onChange={(e) => setNaturezaJuridica(e.target.value)} placeholder="206-2 — Sociedade Empresária Limitada" />
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div>
                            <Label className="mb-1.5 block text-xs">Capital social (R$)</Label>
                            <Input value={capitalSocial} onChange={(e) => setCapitalSocial(mascararMoeda(e.target.value))} inputMode="numeric" placeholder="0,00" />
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Capital integralizado (R$)</Label>
                            <Input value={capitalIntegralizado} onChange={(e) => setCapitalIntegralizado(mascararMoeda(e.target.value))} inputMode="numeric" placeholder="0,00" />
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Quantidade de quotas/ações</Label>
                            <Input value={quantidadeQuotas} onChange={(e) => setQuantidadeQuotas(somenteDigitos(e.target.value))} inputMode="numeric" />
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Valor nominal (R$)</Label>
                            <Input value={valorNominal} onChange={(e) => setValorNominal(mascararMoeda(e.target.value))} inputMode="numeric" placeholder="0,00" />
                        </div>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <ExercicioMMDD rotulo="Início do exercício social" valor={exercicioInicio} onChange={setExercicioInicio} />
                        <ExercicioMMDD rotulo="Fim do exercício social" valor={exercicioFim} onChange={setExercicioFim} />
                    </div>

                    <div>
                        <Label className="mb-1.5 block text-xs">Objeto social</Label>
                        <Textarea rows={3} value={objetoSocial} onChange={(e) => setObjetoSocial(e.target.value)} />
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div>
                            <Label className="mb-1.5 block text-xs">Status</Label>
                            <select className={campoClasse} value={status} onChange={(e) => setStatus(e.target.value as StatusSociedade)}>
                                <option value="ativa">Ativa</option>
                                <option value="inativa">Inativa</option>
                            </select>
                        </div>
                        <div>
                            <Label className="mb-1.5 block text-xs">Observações</Label>
                            <Input value={observacoes} onChange={(e) => setObservacoes(e.target.value)} />
                        </div>
                    </div>
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={onFechar} disabled={salvando}>Cancelar</Button>
                    <Button onClick={salvar} disabled={salvando}>
                        {salvando ? <Loader2 className="mr-2 size-4 animate-spin" /> : <Building2 className="mr-2 size-4" />}
                        {editando ? 'Salvar alterações' : 'Cadastrar sociedade'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
};

export default SociedadeForm;
