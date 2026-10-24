import React, { useMemo, useState } from 'react';
import { AlertTriangle, ChevronDown, ChevronUp } from 'lucide-react';

import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table';
import { cn } from '../../../lib/utils';
import {
    ROTULO_DA_ALTERACAO,
    ROTULO_DO_CARGO,
    formatarMoeda,
    formatarPercentual,
    nomeDaParte,
    type AlteracaoProposta,
    type Administracao,
    type Participacao,
    type Sociedade,
} from '../../services/societarioApi';

interface RevisaoComparativaProps {
    alteracoes: AlteracaoProposta[];
    /** As pendências da geração — sempre renderizadas ACIMA da tabela, nunca como rodapé. */
    pendencias: string[];
    sociedade: Sociedade;
    participacoesVigentes: Participacao[];
    administracoesVigentes: Administracao[];
}

interface Linha {
    chave: string;
    rotulo: string;
    atual: string;
    proposto: string;
    mudou: boolean;
}

interface Grupo {
    tipo: string;
    rotulo: string;
    linhas: Linha[];
    mudancas: number;
}

const ROTULO_DO_CAMPO: Record<string, string> = {
    razao_social: 'Razão social',
    nome_fantasia: 'Nome fantasia',
    objeto_social: 'Objeto social',
    capital_social: 'Capital social',
    capital_integralizado: 'Capital integralizado',
    quantidade_quotas: 'Quantidade de quotas',
    valor_nominal: 'Valor nominal da quota',
    cep: 'CEP',
    logradouro: 'Logradouro',
    numero: 'Número',
    complemento: 'Complemento',
    bairro: 'Bairro',
    cidade: 'Cidade',
    uf: 'UF',
    descricao: 'Descrição',
};

const CAMPOS_MONETARIOS = new Set(['capital_social', 'capital_integralizado', 'valor_nominal', 'valor_participacao']);

const formatarCampo = (chave: string, valor: unknown): string => {
    if (valor === null || valor === undefined || valor === '') return '—';
    if (typeof valor === 'boolean') return valor ? 'Sim' : 'Não';
    if (CAMPOS_MONETARIOS.has(chave)) return formatarMoeda(valor as string | number);
    return String(valor);
};

const iguais = (a: string, b: string) => a.trim() === b.trim();

/**
 * A tabela Campo · Atual · Proposto do C2 — o coração da revisão.
 *
 * Monta as linhas comparando cada `alteracoes[].dados_depois` proposto contra
 * a posição vigente (a mesma fonte que `ValidarAtoModal` usa para o "antes",
 * já que a geração ainda não tem `dados_antes` gravado — ele só nasce quando
 * a `AlteracaoSocietaria` é criada, em `aprovar`).
 *
 * Campo que não mudou fica esmaecido e escondido atrás de um "mostrar sem
 * alteração" — quem revisa procura a diferença, não confirma duas colunas
 * inteiras. Campo que mudou fica em destaque (cor + peso), nunca ao lado do
 * que não mudou com o mesmo peso visual.
 */
export const RevisaoComparativa: React.FC<RevisaoComparativaProps> = ({
    alteracoes,
    pendencias,
    sociedade,
    participacoesVigentes,
    administracoesVigentes,
}) => {
    const [mostrarSemMudanca, setMostrarSemMudanca] = useState(false);

    const nomePorSocio = useMemo(() => {
        const mapa: Record<number, string> = {};
        participacoesVigentes.forEach((p) => {
            if (p.parte) mapa[p.parte.id] = nomeDaParte(p.parte);
        });
        return mapa;
    }, [participacoesVigentes]);

    const nomePorAdmin = useMemo(() => {
        const mapa: Record<number, string> = {};
        administracoesVigentes.forEach((a) => {
            if (a.parte) mapa[a.parte.id] = nomeDaParte(a.parte);
        });
        return mapa;
    }, [administracoesVigentes]);

    const atualPorCampo: Record<string, unknown> = useMemo(
        () => ({
            razao_social: sociedade.parte?.razao_social,
            nome_fantasia: sociedade.parte?.nome_fantasia,
            objeto_social: sociedade.objeto_social,
            capital_social: sociedade.capital_social,
            capital_integralizado: sociedade.capital_integralizado,
            quantidade_quotas: sociedade.quantidade_quotas,
            valor_nominal: sociedade.valor_nominal,
            cep: sociedade.parte?.cep,
            logradouro: sociedade.parte?.logradouro,
            numero: sociedade.parte?.numero,
            complemento: sociedade.parte?.complemento,
            bairro: sociedade.parte?.bairro,
            cidade: sociedade.parte?.cidade,
            uf: sociedade.parte?.uf,
        }),
        [sociedade]
    );

    const grupos: Grupo[] = useMemo(
        () =>
            alteracoes.map((alteracao) => {
                const depois = alteracao.dados_depois || {};
                let linhas: Linha[] = [];

                if (alteracao.tipo === 'quadro_societario') {
                    const propostos = (depois.participacoes as Record<string, unknown>[] | undefined) ?? [];
                    const idsPropostos = propostos.map((l) => Number(l.socio_parte_id));
                    const idsAtuais = participacoesVigentes
                        .map((p) => p.parte?.id)
                        .filter((id): id is number => !!id);
                    const ids = Array.from(new Set([...idsAtuais, ...idsPropostos]));

                    linhas = ids.map((id) => {
                        const atual = participacoesVigentes.find((p) => p.parte?.id === id);
                        const proposto = propostos.find((l) => Number(l.socio_parte_id) === id);
                        const atualTxt = atual ? formatarPercentual(atual.percentual) : 'não era sócio';
                        const propostoTxt = proposto ? formatarPercentual(Number(proposto.percentual)) : 'sai do quadro';
                        return {
                            chave: `socio-${id}`,
                            rotulo: nomePorSocio[id] || `Sócio #${id}`,
                            atual: atualTxt,
                            proposto: propostoTxt,
                            mudou: !iguais(atualTxt, propostoTxt),
                        };
                    });
                } else if (alteracao.tipo === 'administracao') {
                    const propostos = (depois.administracoes as Record<string, unknown>[] | undefined) ?? [];
                    const idsPropostos = propostos.map((l) => Number(l.pessoa_parte_id));
                    const idsAtuais = administracoesVigentes
                        .map((a) => a.parte?.id)
                        .filter((id): id is number => !!id);
                    const ids = Array.from(new Set([...idsAtuais, ...idsPropostos]));

                    linhas = ids.map((id) => {
                        const atual = administracoesVigentes.find((a) => a.parte?.id === id);
                        const proposto = propostos.find((l) => Number(l.pessoa_parte_id) === id);
                        const atualTxt = atual ? ROTULO_DO_CARGO[atual.cargo] || atual.cargo : 'não administrava';
                        const propostoTxt = proposto
                            ? ROTULO_DO_CARGO[String(proposto.cargo)] || String(proposto.cargo)
                            : 'destituído';
                        return {
                            chave: `admin-${id}`,
                            rotulo: nomePorAdmin[id] || `Pessoa #${id}`,
                            atual: atualTxt,
                            proposto: propostoTxt,
                            mudou: !iguais(atualTxt, propostoTxt),
                        };
                    });
                } else if (alteracao.tipo === 'outro') {
                    // "outro" é o curinga descritivo do backend — sem contraparte
                    // estruturada para comparar (não há campo "atual" a buscar na
                    // `Sociedade`). `mudou: true` aqui não é uma comparação real,
                    // é intencional: é sempre texto novo, nunca "sem alteração".
                    linhas = [
                        {
                            chave: 'outro',
                            rotulo: 'Observação (descritiva)',
                            atual: '—',
                            proposto: String(depois.descricao ?? ''),
                            mudou: true,
                        },
                    ];
                } else {
                    linhas = Object.entries(depois).map(([chave, valor]) => {
                        const atual = formatarCampo(chave, atualPorCampo[chave]);
                        const proposto = formatarCampo(chave, valor);
                        return {
                            chave,
                            rotulo: ROTULO_DO_CAMPO[chave] || chave.replace(/_/g, ' '),
                            atual,
                            proposto,
                            mudou: !iguais(atual, proposto),
                        };
                    });
                }

                return {
                    tipo: alteracao.tipo,
                    rotulo: ROTULO_DA_ALTERACAO[alteracao.tipo] ?? alteracao.tipo,
                    linhas,
                    mudancas: linhas.filter((l) => l.mudou).length,
                };
            }),
        [alteracoes, participacoesVigentes, administracoesVigentes, nomePorSocio, nomePorAdmin, atualPorCampo]
    );

    const totalMudancas = grupos.reduce((total, g) => total + g.mudancas, 0);
    const totalSemMudanca = grupos.reduce((total, g) => total + (g.linhas.length - g.mudancas), 0);

    return (
        <div className="space-y-4">
            {/* As pendências competem em peso com a tabela — nunca uma notinha de
                rodapé. É a garantia central do módulo: a IA declara o que não soube
                preencher em vez de inventar. */}
            {pendencias.length > 0 && (
                <Card className="border-warning/40 bg-warning/5 shadow-none">
                    <CardHeader className="flex flex-row items-center gap-2 border-b border-warning/20 pb-3">
                        <AlertTriangle className="size-5 shrink-0 text-warning" />
                        <CardTitle className="text-sm font-semibold text-foreground">
                            {pendencias.length === 1 ? '1 pendência' : `${pendencias.length} pendências`} — a IA não teve
                            como preencher
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="p-4">
                        <p className="mb-2 text-xs text-muted-foreground">
                            Nada foi inventado: nenhum valor foi chutado no lugar. Complete manualmente depois de aprovar,
                            ou ajuste a instrução e regenere.
                        </p>
                        <ul className="space-y-1.5">
                            {pendencias.map((p, i) => (
                                <li key={i} className="flex items-start gap-2 text-sm text-foreground">
                                    <span className="mt-1.5 size-1.5 shrink-0 rounded-full bg-warning" />
                                    {p}
                                </li>
                            ))}
                        </ul>
                    </CardContent>
                </Card>
            )}

            <Card className="shadow-none">
                <CardHeader className="flex flex-row items-center justify-between border-b pb-3">
                    <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">
                        O que muda
                        {totalMudancas > 0 && (
                            <span className="ml-1 text-muted-foreground/60">
                                ({totalMudancas} {totalMudancas === 1 ? 'campo' : 'campos'})
                            </span>
                        )}
                    </CardTitle>
                    {totalSemMudanca > 0 && (
                        <Button variant="ghost" size="sm" onClick={() => setMostrarSemMudanca((v) => !v)}>
                            {mostrarSemMudanca ? (
                                <ChevronUp className="mr-1.5 size-3.5" />
                            ) : (
                                <ChevronDown className="mr-1.5 size-3.5" />
                            )}
                            {mostrarSemMudanca ? 'Ocultar' : 'Mostrar'} {totalSemMudanca} sem alteração
                        </Button>
                    )}
                </CardHeader>
                <CardContent className="p-0">
                    {grupos.length === 0 ? (
                        <div className="py-10 text-center text-sm text-muted-foreground">
                            Nenhuma alteração estruturada proposta — veja as pendências acima.
                        </div>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="w-[35%]">Campo</TableHead>
                                    <TableHead className="w-[30%]">Atual</TableHead>
                                    <TableHead className="w-[35%]">Proposto</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {grupos.map((grupo, indice) => (
                                    // A chave combina índice + tipo: o backend permite repetir só o
                                    // tipo "outro" na mesma resposta (AlteracaoRequest), e duas
                                    // entradas "outro" não podem colidir na key do React.
                                    <React.Fragment key={`${grupo.tipo}-${indice}`}>
                                        <TableRow className="bg-muted/40 hover:bg-muted/40">
                                            <TableCell
                                                colSpan={3}
                                                className="py-1.5 text-[11px] font-semibold uppercase tracking-wide text-muted-foreground"
                                            >
                                                {grupo.rotulo}
                                            </TableCell>
                                        </TableRow>
                                        {grupo.linhas.length === 0 && (
                                            <TableRow>
                                                <TableCell colSpan={3} className="py-3 text-xs text-muted-foreground">
                                                    Sem campos nesta alteração.
                                                </TableCell>
                                            </TableRow>
                                        )}
                                        {grupo.linhas
                                            .filter((linha) => linha.mudou || mostrarSemMudanca)
                                            .map((linha) => (
                                                <TableRow key={linha.chave} className={cn(!linha.mudou && 'opacity-50')}>
                                                    <TableCell className="text-sm font-medium capitalize">
                                                        {linha.rotulo}
                                                    </TableCell>
                                                    <TableCell
                                                        className={cn(
                                                            'text-sm',
                                                            linha.mudou
                                                                ? 'text-muted-foreground line-through decoration-muted-foreground/50'
                                                                : 'text-muted-foreground'
                                                        )}
                                                    >
                                                        {linha.atual}
                                                    </TableCell>
                                                    <TableCell
                                                        className={cn('text-sm', linha.mudou && 'font-semibold text-primary')}
                                                    >
                                                        {linha.proposto}
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                    </React.Fragment>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </CardContent>
            </Card>
        </div>
    );
};

export default RevisaoComparativa;
