import React, { useCallback, useEffect, useState } from 'react';
import { AlertTriangle, CalendarClock, Info, Loader2, Play, RefreshCw, Save } from 'lucide-react';
import { toast } from 'sonner';

import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card';
import { Input } from '../../../components/ui/input';
import { Label } from '../../../components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table';
import { cn } from '../../../lib/utils';
import ChipsDeDias from './ChipsDeDias';
import {
    PERIODICIDADES,
    TIPOS_DE_OBRIGACAO,
    diasAte,
    formatarCompetencia,
    formatarData,
    gerarObrigacoes,
    getPreviaDasRegras,
    getRegras,
    mensagemDeErro,
    salvarRegras,
    type CamposDaRegra,
    type ObrigacaoResumo,
    type Periodicidade,
    type RegraSocietaria,
    type RespostaDaPrevia,
} from '../../services/societarioApi';

interface RegrasFormProps {
    sociedadeId: number;
    /** `societario.gerenciar` — a leitura basta com `societario.visualizar`. */
    podeGerenciar: boolean;
    /** Chamado quando salvar ou gerar cria obrigações (a aba ao lado recarrega). */
    onGerou?: (criadas: ObrigacaoResumo[]) => void;
}

const campoClasse =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50';

const Interruptor: React.FC<{
    rotulo: string;
    ajuda?: string;
    marcado: boolean;
    desabilitado?: boolean;
    onChange: (valor: boolean) => void;
}> = ({ rotulo, ajuda, marcado, desabilitado, onChange }) => (
    <label className={cn('flex items-start gap-2 text-sm', desabilitado && 'opacity-60')}>
        <input
            type="checkbox"
            className="mt-0.5"
            checked={marcado}
            disabled={desabilitado}
            onChange={(e) => onChange(e.target.checked)}
        />
        <span>
            {rotulo}
            {ajuda && <span className="block text-xs text-muted-foreground">{ajuda}</span>}
        </span>
    </label>
);

/**
 * As regras societárias da sociedade (§9) e a prévia do que o motor faria.
 *
 * A **prévia** mostra o plano inteiro, inclusive o que já existe: é o único
 * jeito de a tela não parecer vazia logo depois de gerar, que é justamente
 * quando o usuário quer conferir. Itens com `data_limite` no passado são
 * marcados — a janela retroativa de 12 meses do motor traz competências já
 * vencidas de propósito (é dívida real), mas ninguém deveria descobrir isso
 * depois de clicar em "gerar".
 *
 * O formulário nunca precisa saber se está criando ou editando: sem linha no
 * banco o backend devolve os defaults com `existe: false`, e o PUT é upsert.
 */
export const RegrasForm: React.FC<RegrasFormProps> = ({ sociedadeId, podeGerenciar, onGerou }) => {
    const [regra, setRegra] = useState<RegraSocietaria | null>(null);
    const [existe, setExiste] = useState(false);
    const [periodicidades, setPeriodicidades] = useState<Periodicidade[]>([]);
    const [alertasPadrao, setAlertasPadrao] = useState<number[]>([]);
    const [carregando, setCarregando] = useState(true);
    const [salvando, setSalvando] = useState(false);
    const [gerando, setGerando] = useState(false);

    const [previa, setPrevia] = useState<RespostaDaPrevia | null>(null);
    const [carregandoPrevia, setCarregandoPrevia] = useState(true);

    const carregar = useCallback(async () => {
        setCarregando(true);
        try {
            const resposta = await getRegras(sociedadeId);
            setRegra(resposta.regra);
            setExiste(resposta.existe);
            setPeriodicidades(resposta.opcoes.periodicidades);
            setAlertasPadrao(resposta.opcoes.alertas_padrao);
        } catch (erro) {
            toast.error(mensagemDeErro(erro, 'Erro ao carregar as regras.'));
        } finally {
            setCarregando(false);
        }
    }, [sociedadeId]);

    const carregarPrevia = useCallback(async () => {
        setCarregandoPrevia(true);
        try {
            setPrevia(await getPreviaDasRegras(sociedadeId));
        } catch (erro) {
            toast.error(mensagemDeErro(erro, 'Erro ao carregar a prévia.'));
        } finally {
            setCarregandoPrevia(false);
        }
    }, [sociedadeId]);

    useEffect(() => { carregar(); carregarPrevia(); }, [carregar, carregarPrevia]);

    const mudar = (campos: CamposDaRegra) => setRegra((atual) => (atual ? { ...atual, ...campos } as RegraSocietaria : atual));

    const salvar = async () => {
        if (!regra) return;
        if (regra.possui_conselho && !regra.periodicidade_conselho) {
            toast.error('Escolha a periodicidade das reuniões do conselho.');
            return;
        }
        setSalvando(true);
        try {
            const resposta = await salvarRegras(sociedadeId, {
                aprovacao_contas_obrigatoria: regra.aprovacao_contas_obrigatoria,
                prazo_aprovacao_contas_meses: regra.prazo_aprovacao_contas_meses,
                possui_conselho: regra.possui_conselho,
                periodicidade_conselho: regra.periodicidade_conselho,
                mandato_administradores_anos: regra.mandato_administradores_anos,
                gerar_demonstracoes_financeiras: regra.gerar_demonstracoes_financeiras,
                horizonte_meses: regra.horizonte_meses,
                alertas_dias: regra.alertas_dias,
            });
            setRegra(resposta.regra);
            setExiste(resposta.existe);
            toast.success(
                resposta.criadas.length > 0
                    ? `${resposta.message} ${resposta.criadas.length} obrigação(ões) gerada(s) agora.`
                    : resposta.message || 'Regras salvas.'
            );
            if (resposta.criadas.length > 0) onGerou?.(resposta.criadas);
            carregarPrevia();
        } catch (erro) {
            // `periodicidade_obrigatoria` e as sete faixas de validação — texto
            // do backend, que é quem conhece os limites.
            toast.error(mensagemDeErro(erro, 'Erro ao salvar as regras.'));
        } finally {
            setSalvando(false);
        }
    };

    const gerar = async () => {
        setGerando(true);
        try {
            const resposta = await gerarObrigacoes(sociedadeId);
            toast.success(resposta.message || 'Motor executado.');
            if (resposta.criadas.length > 0) onGerou?.(resposta.criadas);
            carregarPrevia();
        } catch (erro) {
            // `regra_inexistente`: salvar as regras é o pré-requisito.
            toast.error(mensagemDeErro(erro, 'Erro ao gerar as obrigações.'));
        } finally {
            setGerando(false);
        }
    };

    if (carregando || !regra) {
        return (
            <div className="flex h-40 items-center justify-center">
                <Loader2 className="size-7 animate-spin text-primary" />
            </div>
        );
    }

    const vencidasNaPrevia = (previa?.previa ?? []).filter((i) => !i.ja_existe && (diasAte(i.data_limite) ?? 0) < 0).length;

    return (
        <div className="space-y-4">
            {/* O aviso que a coordenação exige: o motor NUNCA desfaz nada. */}
            <div className="flex items-start gap-2 rounded-md border border-warning/40 bg-warning/5 p-3">
                <AlertTriangle className="mt-0.5 size-4 shrink-0 text-warning" />
                <p className="text-xs text-muted-foreground">
                    Alterar estas regras não cancela obrigações já geradas — apenas muda o que será criado daqui
                    para frente. Desmarcar o conselho, por exemplo, não apaga as reuniões que já estão na agenda:
                    cancele-as uma a uma se for o caso.
                </p>
            </div>

            {!existe && (
                <div className="flex items-start gap-2 rounded-md border border-border bg-muted/40 p-3">
                    <Info className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                    <p className="text-xs text-muted-foreground">
                        Esta sociedade ainda não tem regra salva — os valores abaixo são os padrões da plataforma.
                        Salvar cria a regra e roda o motor na hora.
                    </p>
                </div>
            )}

            <div className="grid gap-4 lg:grid-cols-2">
                {/* ------------------------------------------------ formulário */}
                <Card className="shadow-none">
                    <CardHeader className="border-b pb-3">
                        <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">Regras da sociedade</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-5 p-5">
                        <div className="space-y-3">
                            <Interruptor
                                rotulo="Aprovação de contas obrigatória"
                                ajuda="Gera uma obrigação por exercício encerrado."
                                marcado={regra.aprovacao_contas_obrigatoria}
                                desabilitado={!podeGerenciar}
                                onChange={(v) => mudar({ aprovacao_contas_obrigatoria: v })}
                            />
                            <div className="max-w-[220px]">
                                <Label className="mb-1.5 block text-xs">Prazo após o fim do exercício (meses)</Label>
                                <Input
                                    type="number"
                                    min={1}
                                    max={12}
                                    className="h-9"
                                    disabled={!podeGerenciar}
                                    value={regra.prazo_aprovacao_contas_meses}
                                    onChange={(e) => mudar({ prazo_aprovacao_contas_meses: Number(e.target.value) })}
                                />
                                <p className="mt-1 text-[11px] text-muted-foreground">Entre 1 e 12. É a data limite da aprovação.</p>
                            </div>
                        </div>

                        <Interruptor
                            rotulo="Gerar demonstrações financeiras"
                            ajuda="Mesma competência da aprovação, com data limite 30 dias antes."
                            marcado={regra.gerar_demonstracoes_financeiras}
                            desabilitado={!podeGerenciar}
                            onChange={(v) => mudar({ gerar_demonstracoes_financeiras: v })}
                        />

                        <div className="space-y-3 border-t border-border pt-4">
                            <Interruptor
                                rotulo="A sociedade possui conselho"
                                ajuda="As reuniões correm a partir do início do exercício social, não de janeiro."
                                marcado={regra.possui_conselho}
                                desabilitado={!podeGerenciar}
                                onChange={(v) =>
                                    mudar({
                                        possui_conselho: v,
                                        // Ligar o conselho sem periodicidade é 422
                                        // no controller; o padrão evita o erro.
                                        periodicidade_conselho: v ? (regra.periodicidade_conselho ?? 'trimestral') : regra.periodicidade_conselho,
                                    })
                                }
                            />
                            {regra.possui_conselho && (
                                <div className="max-w-[220px]">
                                    <Label className="mb-1.5 block text-xs">Periodicidade das reuniões *</Label>
                                    <select
                                        className={campoClasse}
                                        disabled={!podeGerenciar}
                                        value={regra.periodicidade_conselho ?? ''}
                                        onChange={(e) => mudar({ periodicidade_conselho: (e.target.value || null) as Periodicidade | null })}
                                    >
                                        <option value="">Escolha…</option>
                                        {(periodicidades.length > 0 ? periodicidades : (Object.keys(PERIODICIDADES) as Periodicidade[])).map((p) => (
                                            <option key={p} value={p}>{PERIODICIDADES[p] || p}</option>
                                        ))}
                                    </select>
                                </div>
                            )}
                        </div>

                        <div className="grid gap-4 border-t border-border pt-4 sm:grid-cols-2">
                            <div>
                                <Label className="mb-1.5 block text-xs">Mandato dos administradores (anos)</Label>
                                <Input
                                    type="number"
                                    min={1}
                                    max={10}
                                    className="h-9"
                                    disabled={!podeGerenciar}
                                    placeholder="Indeterminado"
                                    value={regra.mandato_administradores_anos ?? ''}
                                    onChange={(e) =>
                                        mudar({ mandato_administradores_anos: e.target.value === '' ? null : Number(e.target.value) })
                                    }
                                />
                                <p className="mt-1 text-[11px] text-muted-foreground">
                                    Em branco = prazo indeterminado. Entre 1 e 10.
                                </p>
                            </div>
                            <div>
                                <Label className="mb-1.5 block text-xs">Horizonte de geração (meses)</Label>
                                <Input
                                    type="number"
                                    min={3}
                                    max={24}
                                    className="h-9"
                                    disabled={!podeGerenciar}
                                    value={regra.horizonte_meses}
                                    onChange={(e) => mudar({ horizonte_meses: Number(e.target.value) })}
                                />
                                <p className="mt-1 text-[11px] text-muted-foreground">
                                    Quanto o motor olha para a frente. Entre 3 e 24.
                                </p>
                            </div>
                        </div>

                        <div className="border-t border-border pt-4">
                            <Label className="mb-1.5 block text-xs">Alertas (dias antes do vencimento)</Label>
                            <ChipsDeDias
                                valor={regra.alertas_dias}
                                onChange={(valor) => mudar({ alertas_dias: valor })}
                                sugeridos={regra.alertas_efetivos.length > 0 ? regra.alertas_efetivos : alertasPadrao}
                                minimo={1}
                                maximo={365}
                                editavel={podeGerenciar}
                                ajuda="Até 10 limiares, entre 1 e 365 dias. Cada obrigação pode ter os seus próprios."
                            />
                        </div>

                        {podeGerenciar ? (
                            <div className="flex flex-wrap gap-2 border-t border-border pt-4">
                                <Button size="sm" onClick={salvar} disabled={salvando || gerando}>
                                    {salvando ? <Loader2 className="mr-2 size-4 animate-spin" /> : <Save className="mr-2 size-4" />}
                                    Salvar regras
                                </Button>
                                <Button size="sm" variant="outline" onClick={gerar} disabled={salvando || gerando || !existe}>
                                    {gerando ? <Loader2 className="mr-2 size-4 animate-spin" /> : <Play className="mr-2 size-4" />}
                                    Gerar obrigações agora
                                </Button>
                                {!existe && (
                                    <p className="w-full text-[11px] text-muted-foreground">
                                        Gerar exige regra salva — salvar já roda o motor de qualquer forma.
                                    </p>
                                )}
                            </div>
                        ) : (
                            <p className="border-t border-border pt-4 text-xs text-muted-foreground">
                                Alterar as regras exige a habilidade <code>societario.gerenciar</code>.
                            </p>
                        )}
                    </CardContent>
                </Card>

                {/* ---------------------------------------------------- prévia */}
                <Card className="shadow-none">
                    <CardHeader className="flex flex-row items-center justify-between border-b pb-3">
                        <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">
                            Prévia das competências
                            {previa && <span className="ml-1 text-muted-foreground/60">({previa.novas} nova(s) de {previa.total})</span>}
                        </CardTitle>
                        <Button size="sm" variant="ghost" onClick={carregarPrevia} disabled={carregandoPrevia}>
                            <RefreshCw className={cn('size-4', carregandoPrevia && 'animate-spin')} />
                        </Button>
                    </CardHeader>
                    <CardContent className="p-0">
                        {carregandoPrevia ? (
                            <div className="flex h-40 items-center justify-center">
                                <Loader2 className="size-6 animate-spin text-primary" />
                            </div>
                        ) : (previa?.previa.length ?? 0) === 0 ? (
                            <div className="py-12 text-center">
                                <CalendarClock className="mx-auto mb-2 size-8 text-muted-foreground/30" />
                                <p className="text-sm text-muted-foreground">
                                    Nada a gerar com estas regras no horizonte atual.
                                </p>
                            </div>
                        ) : (
                            <>
                                {vencidasNaPrevia > 0 && (
                                    <div className="flex items-start gap-2 border-b border-border bg-warning/5 p-3">
                                        <AlertTriangle className="mt-0.5 size-4 shrink-0 text-warning" />
                                        <p className="text-xs text-muted-foreground">
                                            {vencidasNaPrevia} competência(s) nova(s) já nascem vencidas: o motor olha 12
                                            meses para trás, e exercício encerrado que ninguém aprovou é dívida real.
                                        </p>
                                    </div>
                                )}
                                <div className="max-h-[420px] overflow-auto">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>Competência</TableHead>
                                                <TableHead>Tipo</TableHead>
                                                <TableHead>Data limite</TableHead>
                                                <TableHead>Situação</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {previa?.previa.map((item) => {
                                                const vencida = !item.ja_existe && (diasAte(item.data_limite) ?? 0) < 0;
                                                return (
                                                    <TableRow key={`${item.tipo}-${item.competencia}-${item.administracao_id ?? ''}`}>
                                                        <TableCell className="whitespace-nowrap font-mono text-xs">{formatarCompetencia(item.competencia)}</TableCell>
                                                        <TableCell className="text-sm">
                                                            <p>{TIPOS_DE_OBRIGACAO[item.tipo] || item.tipo}</p>
                                                            <p className="text-xs text-muted-foreground">{item.titulo}</p>
                                                        </TableCell>
                                                        <TableCell className={cn('whitespace-nowrap text-sm', vencida && 'text-destructive')}>
                                                            {formatarData(item.data_limite)}
                                                        </TableCell>
                                                        <TableCell>
                                                            <Badge
                                                                variant="outline"
                                                                className={cn(
                                                                    'whitespace-nowrap border-transparent text-[10px] font-bold uppercase',
                                                                    item.ja_existe ? 'bg-muted text-muted-foreground' : 'bg-primary/10 text-primary'
                                                                )}
                                                                title={
                                                                    item.ja_existe
                                                                        ? 'Já existe uma obrigação desta sociedade com este tipo e esta competência (inclusive concluída ou cancelada) — o motor não recria nem altera.'
                                                                        : 'Será criada no próximo passe do motor.'
                                                                }
                                                            >
                                                                {item.ja_existe ? 'Já existe' : 'Nova'}
                                                            </Badge>
                                                        </TableCell>
                                                    </TableRow>
                                                );
                                            })}
                                        </TableBody>
                                    </Table>
                                </div>
                                <p className="border-t border-border p-3 text-[11px] text-muted-foreground">
                                    “Já existe” significa que a sociedade já tem uma obrigação com este tipo e esta
                                    competência — inclusive concluída ou cancelada. O motor nunca recria nem altera o
                                    que existe.
                                </p>
                            </>
                        )}
                    </CardContent>
                </Card>
            </div>
        </div>
    );
};

export default RegrasForm;
