import React, { useCallback, useEffect, useState } from 'react';
import { Loader2, Plus, Save, Trash2 } from 'lucide-react';
import { toast } from 'sonner';

import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { Label } from '../../../components/ui/label';
import { Textarea } from '../../../components/ui/textarea';
import { cn } from '../../../lib/utils';
import SeletorDeParte from './SeletorDeParte';
import {
    CARGOS,
    ErroApi,
    FORMAS_REPRESENTACAO,
    TIPOS_DE_ALTERACAO,
    atualizarAlteracao,
    criarAlteracao,
    formatarData,
    formatarPercentual,
    getPessoa,
    listarAdministracoes,
    listarParticipacoes,
    mascararMoeda,
    mensagemDeErro,
    moedaParaNumero,
    nomeDaParte,
    somenteDigitos,
    type Alteracao,
    type Cargo,
    type FormaRepresentacao,
    type ParteDaEmpresa,
    type Sociedade,
    type TipoAlteracao,
} from '../../services/societarioApi';

/** Uma linha do quadro no formulário — o nome viaja junto só para exibir. */
interface LinhaQuadro {
    chave: string;
    socio_parte_id: number | null;
    nome: string;
    percentual: string;
    quotas: string;
    valor: string;
}

interface LinhaAdmin {
    chave: string;
    pessoa_parte_id: number | null;
    nome: string;
    cargo: Cargo;
    cargo_descricao: string;
    data_nomeacao: string;
    mandato_indeterminado: boolean;
    data_fim: string;
    forma_representacao: FormaRepresentacao | '';
}

interface AlteracaoFormProps {
    aberto: boolean;
    onFechar: () => void;
    atoId: number;
    sociedadeId: number;
    /** Para pré-preencher endereço, capital, objeto e nomes com o que vale hoje. */
    sociedade: Sociedade | null;
    /** Em edição: a alteração existente (o tipo fica travado — 422 `tipo_imutavel`). */
    alteracao?: Alteracao | null;
    /** Tipos já cadastrados no ato — o backend recusa repetidos (menos `outro`). */
    tiposUsados: TipoAlteracao[];
    /**
     * A `data_registro` do ato. É a `data_inicio` de todo cargo que este ato
     * criar, e é contra ela que o backend confere a ordem das datas do mandato.
     */
    dataRegistroDoAto?: string | null;
    onSalvo: () => void;
}

const novaChave = () => Math.random().toString(36).slice(2);

const texto = (valor: unknown): string => (valor === null || valor === undefined ? '' : String(valor));

/**
 * Os erros de campo, indexados pela chave que o backend usa
 * (`dados_depois.administracoes.0.data_fim`) — a mesma forma para os erros que
 * a tela detecta antes de enviar e para os que voltam no 422, para a linha ser
 * destacada do mesmo jeito nos dois casos.
 */
type ErrosDeCampo = Record<string, string>;

const chaveDoErro = (lista: 'participacoes' | 'administracoes', indice: number, campo: string): string =>
    `dados_depois.${lista}.${indice}.${campo}`;

/** Há algum erro nesta linha, em qualquer campo? */
const linhaComErro = (erros: ErrosDeCampo, lista: 'participacoes' | 'administracoes', indice: number): boolean =>
    Object.keys(erros).some((chave) => chave.startsWith(`dados_depois.${lista}.${indice}.`));

/**
 * O formulário das alterações estruturadas — o que o ato muda, em forma de dados.
 *
 * Para `quadro_societario` e `administracao` o formulário edita a **lista
 * completa resultante**, não um delta: é o contrato que o aplicador do §15 lê
 * (ele encerra TODOS os vigentes e cria os da lista). Por isso a lista nasce
 * pré-preenchida com os registros vigentes da sociedade — quem faz uma cessão
 * de 10% mexe numa linha, em vez de redigitar o quadro inteiro e arriscar
 * apagar um sócio por esquecimento.
 *
 * A soma dos percentuais aparece ao vivo porque é ela que decide se a validação
 * do ato vai passar (422 `quadro_nao_fecha`) — descobrir isso aqui é muito mais
 * barato do que descobrir na hora de validar.
 */
export const AlteracaoForm: React.FC<AlteracaoFormProps> = ({
    aberto,
    onFechar,
    atoId,
    sociedadeId,
    sociedade,
    alteracao,
    tiposUsados,
    dataRegistroDoAto,
    onSalvo,
}) => {
    const editando = !!alteracao;
    const [tipo, setTipo] = useState<TipoAlteracao>('quadro_societario');
    const [carregando, setCarregando] = useState(false);
    const [salvando, setSalvando] = useState(false);
    const [erros, setErros] = useState<ErrosDeCampo>({});

    // Um estado por família de campos — mais legível que um objeto genérico.
    const [quadro, setQuadro] = useState<LinhaQuadro[]>([]);
    const [admins, setAdmins] = useState<LinhaAdmin[]>([]);
    const [endereco, setEndereco] = useState({ cep: '', logradouro: '', numero: '', complemento: '', bairro: '', cidade: '', uf: '' });
    const [capital, setCapital] = useState({ capital_social: '', capital_integralizado: '', quantidade_quotas: '', valor_nominal: '' });
    const [simples, setSimples] = useState('');

    /** Nomes das Partes citadas numa alteração já gravada (que só guarda ids). */
    const resolverNomes = useCallback(async (ids: number[]): Promise<Record<number, string>> => {
        const nomes: Record<number, string> = {};
        await Promise.all(
            ids.map(async (id) => {
                try {
                    const ficha = await getPessoa(id);
                    nomes[id] = nomeDaParte(ficha.parte);
                } catch {
                    nomes[id] = `Parte #${id}`;
                }
            })
        );
        return nomes;
    }, []);

    const preencherDoVigente = useCallback(
        async (destino: TipoAlteracao) => {
            const parte = sociedade?.parte;
            if (destino === 'endereco') {
                setEndereco({
                    cep: texto(parte?.cep as string | undefined),
                    logradouro: texto(parte?.logradouro as string | undefined),
                    numero: texto(parte?.numero as string | undefined),
                    complemento: texto(parte?.complemento as string | undefined),
                    bairro: texto(parte?.bairro as string | undefined),
                    cidade: texto(parte?.cidade),
                    uf: texto(parte?.uf),
                });
                return;
            }
            if (destino === 'capital') {
                setCapital({
                    capital_social: sociedade?.capital_social ? mascararMoeda(String(Math.round(Number(sociedade.capital_social) * 100))) : '',
                    capital_integralizado: sociedade?.capital_integralizado
                        ? mascararMoeda(String(Math.round(Number(sociedade.capital_integralizado) * 100)))
                        : '',
                    quantidade_quotas: texto(sociedade?.quantidade_quotas),
                    valor_nominal: sociedade?.valor_nominal ? mascararMoeda(String(Math.round(Number(sociedade.valor_nominal) * 100))) : '',
                });
                return;
            }
            if (destino === 'objeto_social') { setSimples(texto(sociedade?.objeto_social)); return; }
            if (destino === 'razao_social') { setSimples(texto(parte?.razao_social)); return; }
            if (destino === 'nome_fantasia') { setSimples(texto(parte?.nome_fantasia)); return; }
            if (destino === 'outro') { setSimples(''); return; }

            setCarregando(true);
            try {
                if (destino === 'quadro_societario') {
                    const resposta = await listarParticipacoes(sociedadeId);
                    setQuadro(
                        resposta.participacoes.map((p) => ({
                            chave: novaChave(),
                            socio_parte_id: p.parte?.id ?? null,
                            nome: nomeDaParte(p.parte),
                            percentual: String(Number(p.percentual)).replace('.', ','),
                            quotas: texto(p.quantidade_quotas),
                            valor: p.valor_participacao ? mascararMoeda(String(Math.round(Number(p.valor_participacao) * 100))) : '',
                        }))
                    );
                } else {
                    const resposta = await listarAdministracoes(sociedadeId);
                    setAdmins(
                        resposta.administracoes.map((a) => ({
                            chave: novaChave(),
                            pessoa_parte_id: a.parte?.id ?? null,
                            nome: nomeDaParte(a.parte),
                            cargo: a.cargo,
                            cargo_descricao: texto(a.cargo_descricao),
                            data_nomeacao: texto(a.data_nomeacao),
                            mandato_indeterminado: a.mandato_indeterminado,
                            data_fim: texto(a.data_fim),
                            forma_representacao: (a.forma_representacao ?? '') as FormaRepresentacao | '',
                        }))
                    );
                }
            } catch (erro) {
                toast.error(erro instanceof ErroApi ? erro.message : 'Não foi possível carregar a posição vigente.');
            } finally {
                setCarregando(false);
            }
        },
        [sociedade, sociedadeId]
    );

    const preencherDaAlteracao = useCallback(
        async (alt: Alteracao) => {
            const dados = alt.dados_depois || {};
            setTipo(alt.tipo);

            if (alt.tipo === 'quadro_societario') {
                const linhas = (dados.participacoes as Record<string, unknown>[] | undefined) ?? [];
                setCarregando(true);
                const nomes = await resolverNomes(linhas.map((l) => Number(l.socio_parte_id)));
                setQuadro(
                    linhas.map((l) => ({
                        chave: novaChave(),
                        socio_parte_id: Number(l.socio_parte_id),
                        nome: nomes[Number(l.socio_parte_id)] || `Parte #${l.socio_parte_id}`,
                        percentual: String(Number(l.percentual)).replace('.', ','),
                        quotas: texto(l.quantidade_quotas),
                        valor: l.valor_participacao ? mascararMoeda(String(Math.round(Number(l.valor_participacao) * 100))) : '',
                    }))
                );
                setCarregando(false);
                return;
            }
            if (alt.tipo === 'administracao') {
                const linhas = (dados.administracoes as Record<string, unknown>[] | undefined) ?? [];
                setCarregando(true);
                const nomes = await resolverNomes(linhas.map((l) => Number(l.pessoa_parte_id)));
                setAdmins(
                    linhas.map((l) => ({
                        chave: novaChave(),
                        pessoa_parte_id: Number(l.pessoa_parte_id),
                        nome: nomes[Number(l.pessoa_parte_id)] || `Parte #${l.pessoa_parte_id}`,
                        cargo: (l.cargo as Cargo) ?? 'administrador',
                        cargo_descricao: texto(l.cargo_descricao),
                        data_nomeacao: texto(l.data_nomeacao),
                        mandato_indeterminado: l.mandato_indeterminado !== false,
                        data_fim: texto(l.data_fim),
                        forma_representacao: (texto(l.forma_representacao) || '') as FormaRepresentacao | '',
                    }))
                );
                setCarregando(false);
                return;
            }
            if (alt.tipo === 'endereco') {
                setEndereco({
                    cep: texto(dados.cep), logradouro: texto(dados.logradouro), numero: texto(dados.numero),
                    complemento: texto(dados.complemento), bairro: texto(dados.bairro), cidade: texto(dados.cidade), uf: texto(dados.uf),
                });
                return;
            }
            if (alt.tipo === 'capital') {
                setCapital({
                    capital_social: dados.capital_social !== undefined ? mascararMoeda(String(Math.round(Number(dados.capital_social) * 100))) : '',
                    capital_integralizado: dados.capital_integralizado !== undefined ? mascararMoeda(String(Math.round(Number(dados.capital_integralizado) * 100))) : '',
                    quantidade_quotas: texto(dados.quantidade_quotas),
                    valor_nominal: dados.valor_nominal !== undefined ? mascararMoeda(String(Math.round(Number(dados.valor_nominal) * 100))) : '',
                });
                return;
            }
            if (alt.tipo === 'objeto_social') setSimples(texto(dados.objeto_social));
            if (alt.tipo === 'razao_social') setSimples(texto(dados.razao_social));
            if (alt.tipo === 'nome_fantasia') setSimples(texto(dados.nome_fantasia));
            if (alt.tipo === 'outro') setSimples(texto(dados.descricao));
        },
        [resolverNomes]
    );

    useEffect(() => {
        if (!aberto) return;
        setQuadro([]); setAdmins([]); setSimples(''); setErros({});
        setEndereco({ cep: '', logradouro: '', numero: '', complemento: '', bairro: '', cidade: '', uf: '' });
        setCapital({ capital_social: '', capital_integralizado: '', quantidade_quotas: '', valor_nominal: '' });

        if (alteracao) {
            preencherDaAlteracao(alteracao);
            return;
        }
        // No cadastro, o primeiro tipo livre vira o padrão — nunca um já usado,
        // que renderia 422 `alteracao_duplicada` no salvar.
        const livre = TIPOS_DE_ALTERACAO.find((t) => t.valor === 'outro' || !tiposUsados.includes(t.valor));
        const inicial = livre?.valor ?? 'outro';
        setTipo(inicial);
        preencherDoVigente(inicial);
        // `tiposUsados` muda de identidade a cada render do pai; a abertura do
        // modal é o gatilho certo.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [aberto, alteracao]);

    const trocarTipo = (destino: TipoAlteracao) => {
        setTipo(destino);
        preencherDoVigente(destino);
    };

    /**
     * O mandato termina antes de o cargo começar a valer.
     *
     * A `data_inicio` de um cargo criado por ato **é** a `data_registro` dele —
     * então um término anterior a ela descreve um mandato que acaba antes de
     * começar. É aviso, não bloqueio: quando o ato ainda não tem data de
     * registro não há o que comparar, e quando tem, quem recusa é o backend
     * (`CoerenciaMandato`), que é a autoridade sobre a regra.
     */
    const mandatoAntesDoRegistro = (linha: LinhaAdmin): boolean =>
        !linha.mandato_indeterminado && !!linha.data_fim && !!dataRegistroDoAto && linha.data_fim < dataRegistroDoAto;

    const somaQuadro = quadro.reduce((total, linha) => total + (Number(linha.percentual.replace(',', '.')) || 0), 0);
    const quadroFecha = Math.abs(somaQuadro - 100) <= 0.01;

    /** O `dados_depois` no formato exato do contrato — ou null com o motivo. */
    const montarDados = (): Record<string, unknown> | null => {
        if (tipo === 'quadro_societario') {
            if (quadro.length === 0) { toast.error('A lista de sócios não pode ficar vazia.'); return null; }
            if (quadro.some((l) => !l.socio_parte_id)) { toast.error('Escolha a Parte de cada linha do quadro.'); return null; }
            const participacoes = quadro.map((l) => {
                const percentual = Number(l.percentual.replace(',', '.'));
                return {
                    socio_parte_id: l.socio_parte_id,
                    percentual,
                    quantidade_quotas: l.quotas ? Number(l.quotas) : null,
                    valor_participacao: moedaParaNumero(l.valor) ?? null,
                };
            });
            if (participacoes.some((p) => !p.percentual || p.percentual <= 0 || p.percentual > 100)) {
                toast.error('Cada percentual deve ficar entre 0,0001 e 100.');
                return null;
            }
            return { participacoes };
        }

        if (tipo === 'administracao') {
            if (admins.length === 0) { toast.error('A lista de administradores não pode ficar vazia.'); return null; }
            if (admins.some((l) => !l.pessoa_parte_id)) { toast.error('Escolha a Parte de cada administrador.'); return null; }
            // As três regras de coerência do mandato, do lado de cá. O backend
            // as aplica no cadastro **e** na validação do ato (`CoerenciaMandato`),
            // e o caminho da validação é irreversível — descobrir um mandato a
            // prazo sem prazo depois de commitado seria tarde demais. Aqui elas
            // servem para marcar a LINHA antes de a requisição sair.
            const errosLocais: ErrosDeCampo = {};
            admins.forEach((l, indice) => {
                if (l.cargo === 'outro' && !l.cargo_descricao.trim()) {
                    errosLocais[chaveDoErro('administracoes', indice, 'cargo_descricao')] =
                        'Descreva o cargo quando ele for “outro”.';
                }
                if (!l.mandato_indeterminado && !l.data_fim) {
                    errosLocais[chaveDoErro('administracoes', indice, 'data_fim')] =
                        'Mandato com prazo determinado exige a data de término prevista.';
                }
            });
            if (Object.keys(errosLocais).length > 0) {
                setErros(errosLocais);
                toast.error('Confira os cargos destacados.');
                return null;
            }
            // A mesma pessoa PODE ocupar dois cargos (diretora e conselheira, por
            // exemplo) — o backend não proíbe, e por isso o seletor não bloqueia
            // quem já está na lista, como faz no quadro. O que não faz sentido é
            // a mesma pessoa no MESMO cargo duas vezes.
            const pares = admins.map((l) => `${l.pessoa_parte_id}:${l.cargo}:${l.cargo_descricao.trim()}`);
            if (new Set(pares).size !== pares.length) {
                toast.error('A mesma pessoa aparece duas vezes no mesmo cargo.');
                return null;
            }
            return {
                administracoes: admins.map((l) => ({
                    pessoa_parte_id: l.pessoa_parte_id,
                    cargo: l.cargo,
                    cargo_descricao: l.cargo_descricao.trim() || null,
                    data_nomeacao: l.data_nomeacao || null,
                    mandato_indeterminado: l.mandato_indeterminado,
                    data_fim: l.mandato_indeterminado ? null : l.data_fim || null,
                    forma_representacao: l.forma_representacao || null,
                })),
            };
        }

        if (tipo === 'endereco') {
            // Só as chaves preenchidas: o aplicador não apaga o que não vem, e
            // o backend recusa um `dados_depois` sem nenhum campo do contrato.
            const dados: Record<string, unknown> = {};
            Object.entries(endereco).forEach(([chave, valor]) => {
                if (valor.trim()) dados[chave] = valor.trim();
            });
            if (Object.keys(dados).length === 0) { toast.error('Preencha ao menos um campo do endereço.'); return null; }
            return dados;
        }

        if (tipo === 'capital') {
            const capitalSocial = moedaParaNumero(capital.capital_social);
            if (capitalSocial === undefined) { toast.error('Informe o capital social.'); return null; }
            const dados: Record<string, unknown> = { capital_social: capitalSocial };
            const integralizado = moedaParaNumero(capital.capital_integralizado);
            if (integralizado !== undefined) dados.capital_integralizado = integralizado;
            if (capital.quantidade_quotas) dados.quantidade_quotas = Number(capital.quantidade_quotas);
            const nominal = moedaParaNumero(capital.valor_nominal);
            if (nominal !== undefined) dados.valor_nominal = nominal;
            return dados;
        }

        const valor = simples.trim();
        if (!valor) { toast.error('Preencha o campo antes de salvar.'); return null; }
        if (tipo === 'objeto_social') return { objeto_social: valor };
        if (tipo === 'razao_social') return { razao_social: valor };
        if (tipo === 'nome_fantasia') return { nome_fantasia: valor };
        return { descricao: valor };
    };

    const salvar = async () => {
        setErros({});
        const dados = montarDados();
        if (!dados) return;

        setSalvando(true);
        try {
            const resposta = alteracao
                ? await atualizarAlteracao(alteracao.id, dados)
                : await criarAlteracao(atoId, tipo, dados);
            toast.success(resposta.message || 'Alteração salva.');
            onSalvo();
            onFechar();
        } catch (erro) {
            // `alteracao_duplicada`, `socio_duplicado`, `autoparticipacao`,
            // `alteracao_aplicada`, `tipo_imutavel` — mensagem do backend.
            toast.error(mensagemDeErro(erro, 'Erro ao salvar a alteração.'));
            // Os erros de conteúdo vêm com o caminho real do campo
            // (`dados_depois.administracoes.0.data_fim`); guardá-los como vieram
            // é o que permite destacar a linha exata em vez de um toast solto.
            if (erro instanceof ErroApi && erro.errors) {
                setErros(
                    Object.fromEntries(
                        Object.entries(erro.errors).map(([chave, mensagens]) => [chave, mensagens[0]])
                    )
                );
            }
        } finally {
            setSalvando(false);
        }
    };

    const definicao = TIPOS_DE_ALTERACAO.find((t) => t.valor === tipo);

    return (
        <Dialog open={aberto} onOpenChange={(v) => !v && onFechar()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>{editando ? 'Editar alteração' : 'Nova alteração'}</DialogTitle>
                    <DialogDescription>
                        {definicao?.descricao ?? 'O que este ato muda na sociedade, em forma de dados.'}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <div>
                        <Label className="mb-1.5 block text-xs">Tipo *</Label>
                        <select
                            className="h-10 w-full rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:opacity-60"
                            value={tipo}
                            disabled={editando}
                            onChange={(e) => trocarTipo(e.target.value as TipoAlteracao)}
                        >
                            {TIPOS_DE_ALTERACAO.map((item) => (
                                <option
                                    key={item.valor}
                                    value={item.valor}
                                    disabled={!editando && item.valor !== 'outro' && tiposUsados.includes(item.valor)}
                                >
                                    {item.rotulo}
                                    {!editando && item.valor !== 'outro' && tiposUsados.includes(item.valor) ? ' (já cadastrada)' : ''}
                                </option>
                            ))}
                        </select>
                        {editando && (
                            <p className="mt-1 text-[11px] text-muted-foreground">
                                O tipo não muda depois de cadastrado — exclua e cadastre outra alteração.
                            </p>
                        )}
                    </div>

                    {carregando && (
                        <div className="flex items-center gap-2 text-sm text-muted-foreground">
                            <Loader2 className="size-4 animate-spin" /> Carregando a posição vigente…
                        </div>
                    )}

                    {/* --------------------------------------- quadro societário */}
                    {tipo === 'quadro_societario' && !carregando && (
                        <div className="space-y-3">
                            <div className="flex items-center justify-between">
                                <p className="text-xs text-muted-foreground">
                                    A lista <strong>completa</strong> de sócios depois do ato — quem não estiver aqui sai do quadro.
                                </p>
                                <Badge
                                    variant="outline"
                                    className={cn(
                                        'border-transparent text-[10px] font-bold',
                                        quadroFecha ? 'bg-success/10 text-success' : 'bg-warning/10 text-warning'
                                    )}
                                >
                                    SOMA {formatarPercentual(somaQuadro)}
                                </Badge>
                            </div>

                            {quadro.map((linha, idx) => (
                                <div
                                    key={linha.chave}
                                    className={cn(
                                        'rounded-md border p-3',
                                        linhaComErro(erros, 'participacoes', idx) ? 'border-destructive' : 'border-border'
                                    )}
                                >
                                    <div className="mb-2 flex items-center justify-between gap-2">
                                        {linha.socio_parte_id ? (
                                            <p className="truncate text-sm font-medium">{linha.nome}</p>
                                        ) : (
                                            <div className="flex-1">
                                                <SeletorDeParte
                                                    rotulo="Sócio *"
                                                    valor={null}
                                                    onChange={(parte: ParteDaEmpresa | null) =>
                                                        parte &&
                                                        setQuadro((atual) =>
                                                            atual.map((l, i) =>
                                                                i === idx ? { ...l, socio_parte_id: parte.id, nome: nomeDaParte(parte) } : l
                                                            )
                                                        )
                                                    }
                                                    // A própria sociedade (422 `autoparticipacao`) e quem
                                                    // já ocupa outra linha (422 `socio_duplicado`): os
                                                    // dois erros o backend cobra no salvar, e barrar na
                                                    // escolha evita preencher a linha inteira à toa.
                                                    bloquear={[
                                                        ...(sociedade ? [sociedade.parte_id] : []),
                                                        ...quadro.map((l) => l.socio_parte_id).filter((id): id is number => !!id),
                                                    ]}
                                                    motivoDoBloqueio={{
                                                        ...Object.fromEntries(
                                                            quadro
                                                                .map((l) => l.socio_parte_id)
                                                                .filter((id): id is number => !!id)
                                                                .map((id) => [id, 'já está no quadro'])
                                                        ),
                                                        ...(sociedade ? { [sociedade.parte_id]: 'a própria sociedade' } : {}),
                                                    }}
                                                />
                                            </div>
                                        )}
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            className="text-destructive"
                                            onClick={() => setQuadro((atual) => atual.filter((_, i) => i !== idx))}
                                        >
                                            <Trash2 className="size-4" />
                                        </Button>
                                    </div>
                                    <div className="grid gap-3 sm:grid-cols-3">
                                        <div>
                                            <Label className="mb-1.5 block text-xs">Percentual (%) *</Label>
                                            <Input
                                                value={linha.percentual}
                                                inputMode="decimal"
                                                aria-invalid={!!erros[chaveDoErro('participacoes', idx, 'percentual')]}
                                                onChange={(e) =>
                                                    setQuadro((atual) =>
                                                        atual.map((l, i) =>
                                                            i === idx ? { ...l, percentual: e.target.value.replace(/[^0-9,.]/g, '') } : l
                                                        )
                                                    )
                                                }
                                            />
                                            {erros[chaveDoErro('participacoes', idx, 'percentual')] && (
                                                <p className="mt-1 text-[11px] text-destructive">
                                                    {erros[chaveDoErro('participacoes', idx, 'percentual')]}
                                                </p>
                                            )}
                                        </div>
                                        <div>
                                            <Label className="mb-1.5 block text-xs">Quotas/ações</Label>
                                            <Input
                                                value={linha.quotas}
                                                inputMode="numeric"
                                                onChange={(e) =>
                                                    setQuadro((atual) =>
                                                        atual.map((l, i) => (i === idx ? { ...l, quotas: somenteDigitos(e.target.value) } : l))
                                                    )
                                                }
                                            />
                                        </div>
                                        <div>
                                            <Label className="mb-1.5 block text-xs">Valor (R$)</Label>
                                            <Input
                                                value={linha.valor}
                                                inputMode="numeric"
                                                placeholder="0,00"
                                                onChange={(e) =>
                                                    setQuadro((atual) =>
                                                        atual.map((l, i) => (i === idx ? { ...l, valor: mascararMoeda(e.target.value) } : l))
                                                    )
                                                }
                                            />
                                        </div>
                                    </div>
                                </div>
                            ))}

                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    setQuadro((atual) => [
                                        ...atual,
                                        { chave: novaChave(), socio_parte_id: null, nome: '', percentual: '', quotas: '', valor: '' },
                                    ])
                                }
                            >
                                <Plus className="mr-1.5 size-4" /> Adicionar sócio
                            </Button>

                            {!quadroFecha && quadro.length > 0 && (
                                <p className="text-xs text-warning">
                                    A soma precisa fechar em 100% — a validação do registro recusa o ato ({formatarPercentual(somaQuadro)}) com 422.
                                </p>
                            )}
                        </div>
                    )}

                    {/* ------------------------------------------- administração */}
                    {tipo === 'administracao' && !carregando && (
                        <div className="space-y-3">
                            <p className="text-xs text-muted-foreground">
                                A lista <strong>completa</strong> de administradores depois do ato — quem não estiver aqui é destituído.
                            </p>

                            {admins.map((linha, idx) => (
                                <div
                                    key={linha.chave}
                                    className={cn(
                                        'rounded-md border p-3',
                                        linhaComErro(erros, 'administracoes', idx) ? 'border-destructive' : 'border-border'
                                    )}
                                >
                                    <div className="mb-2 flex items-center justify-between gap-2">
                                        {linha.pessoa_parte_id ? (
                                            <p className="truncate text-sm font-medium">{linha.nome}</p>
                                        ) : (
                                            <div className="flex-1">
                                                <SeletorDeParte
                                                    rotulo="Administrador *"
                                                    valor={null}
                                                    onChange={(parte: ParteDaEmpresa | null) =>
                                                        parte &&
                                                        setAdmins((atual) =>
                                                            atual.map((l, i) =>
                                                                i === idx ? { ...l, pessoa_parte_id: parte.id, nome: nomeDaParte(parte) } : l
                                                            )
                                                        )
                                                    }
                                                />
                                            </div>
                                        )}
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            className="text-destructive"
                                            onClick={() => setAdmins((atual) => atual.filter((_, i) => i !== idx))}
                                        >
                                            <Trash2 className="size-4" />
                                        </Button>
                                    </div>
                                    <div className="grid gap-3 sm:grid-cols-2">
                                        <div>
                                            <Label className="mb-1.5 block text-xs">Cargo *</Label>
                                            <select
                                                className="h-10 w-full rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                                value={linha.cargo}
                                                onChange={(e) =>
                                                    setAdmins((atual) =>
                                                        atual.map((l, i) => (i === idx ? { ...l, cargo: e.target.value as Cargo } : l))
                                                    )
                                                }
                                            >
                                                {CARGOS.map((c) => (
                                                    <option key={c.valor} value={c.valor}>{c.rotulo}</option>
                                                ))}
                                            </select>
                                        </div>
                                        {linha.cargo === 'outro' && (
                                            <div>
                                                <Label className="mb-1.5 block text-xs">Descrição do cargo *</Label>
                                                <Input
                                                    value={linha.cargo_descricao}
                                                    aria-invalid={!!erros[chaveDoErro('administracoes', idx, 'cargo_descricao')]}
                                                    onChange={(e) =>
                                                        setAdmins((atual) =>
                                                            atual.map((l, i) => (i === idx ? { ...l, cargo_descricao: e.target.value } : l))
                                                        )
                                                    }
                                                />
                                                {erros[chaveDoErro('administracoes', idx, 'cargo_descricao')] && (
                                                    <p className="mt-1 text-[11px] text-destructive">
                                                        {erros[chaveDoErro('administracoes', idx, 'cargo_descricao')]}
                                                    </p>
                                                )}
                                            </div>
                                        )}
                                        <div>
                                            <Label className="mb-1.5 block text-xs">Data de nomeação</Label>
                                            <Input
                                                type="date"
                                                value={linha.data_nomeacao}
                                                onChange={(e) =>
                                                    setAdmins((atual) =>
                                                        atual.map((l, i) => (i === idx ? { ...l, data_nomeacao: e.target.value } : l))
                                                    )
                                                }
                                            />
                                            <p className="mt-1 text-[11px] text-muted-foreground">Em branco = a data do registro do ato.</p>
                                        </div>
                                        <div>
                                            <Label className="mb-1.5 block text-xs">Forma de representação</Label>
                                            <select
                                                className="h-10 w-full rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                                value={linha.forma_representacao}
                                                onChange={(e) =>
                                                    setAdmins((atual) =>
                                                        atual.map((l, i) =>
                                                            i === idx ? { ...l, forma_representacao: e.target.value as FormaRepresentacao | '' } : l
                                                        )
                                                    )
                                                }
                                            >
                                                <option value="">Não informada</option>
                                                {FORMAS_REPRESENTACAO.map((f) => (
                                                    <option key={f.valor} value={f.valor}>{f.rotulo}</option>
                                                ))}
                                            </select>
                                        </div>
                                        <label className="flex items-center gap-2 text-sm">
                                            <input
                                                type="checkbox"
                                                checked={linha.mandato_indeterminado}
                                                onChange={(e) =>
                                                    setAdmins((atual) =>
                                                        atual.map((l, i) => (i === idx ? { ...l, mandato_indeterminado: e.target.checked } : l))
                                                    )
                                                }
                                            />
                                            Mandato por prazo indeterminado
                                        </label>
                                        {!linha.mandato_indeterminado && (
                                            <div>
                                                <Label className="mb-1.5 block text-xs">Fim do mandato *</Label>
                                                <Input
                                                    type="date"
                                                    value={linha.data_fim}
                                                    aria-invalid={!!erros[chaveDoErro('administracoes', idx, 'data_fim')]}
                                                    onChange={(e) =>
                                                        setAdmins((atual) =>
                                                            atual.map((l, i) => (i === idx ? { ...l, data_fim: e.target.value } : l))
                                                        )
                                                    }
                                                />
                                                {erros[chaveDoErro('administracoes', idx, 'data_fim')] ? (
                                                    <p className="mt-1 text-[11px] text-destructive">
                                                        {erros[chaveDoErro('administracoes', idx, 'data_fim')]}
                                                    </p>
                                                ) : mandatoAntesDoRegistro(linha) ? (
                                                    // Aviso, nao bloqueio: a vigencia do cargo comeca na
                                                    // data de registro do ato, entao um termino anterior a
                                                    // ela seria um mandato que acaba antes de comecar. Com
                                                    // a data ja definida, quem recusa e o backend.
                                                    <p className="mt-1 text-[11px] text-warning">
                                                        O mandato termina antes de {formatarData(dataRegistroDoAto)}, a data de
                                                        registro do ato — a vigência do cargo começa na data do registro.
                                                    </p>
                                                ) : (
                                                    <p className="mt-1 text-[11px] text-muted-foreground">
                                                        Mandato com prazo exige a data de término prevista.
                                                    </p>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                </div>
                            ))}

                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    setAdmins((atual) => [
                                        ...atual,
                                        {
                                            chave: novaChave(), pessoa_parte_id: null, nome: '', cargo: 'administrador',
                                            cargo_descricao: '', data_nomeacao: '', mandato_indeterminado: true, data_fim: '',
                                            forma_representacao: '',
                                        },
                                    ])
                                }
                            >
                                <Plus className="mr-1.5 size-4" /> Adicionar administrador
                            </Button>
                        </div>
                    )}

                    {/* ------------------------------------------------ endereço */}
                    {tipo === 'endereco' && (
                        <div className="grid gap-3 sm:grid-cols-3">
                            <div><Label className="mb-1.5 block text-xs">CEP</Label><Input value={endereco.cep} onChange={(e) => setEndereco({ ...endereco, cep: e.target.value })} /></div>
                            <div className="sm:col-span-2"><Label className="mb-1.5 block text-xs">Logradouro</Label><Input value={endereco.logradouro} onChange={(e) => setEndereco({ ...endereco, logradouro: e.target.value })} /></div>
                            <div><Label className="mb-1.5 block text-xs">Número</Label><Input value={endereco.numero} onChange={(e) => setEndereco({ ...endereco, numero: e.target.value })} /></div>
                            <div><Label className="mb-1.5 block text-xs">Complemento</Label><Input value={endereco.complemento} onChange={(e) => setEndereco({ ...endereco, complemento: e.target.value })} /></div>
                            <div><Label className="mb-1.5 block text-xs">Bairro</Label><Input value={endereco.bairro} onChange={(e) => setEndereco({ ...endereco, bairro: e.target.value })} /></div>
                            <div className="sm:col-span-2"><Label className="mb-1.5 block text-xs">Cidade</Label><Input value={endereco.cidade} onChange={(e) => setEndereco({ ...endereco, cidade: e.target.value })} /></div>
                            <div><Label className="mb-1.5 block text-xs">UF</Label><Input maxLength={2} value={endereco.uf} onChange={(e) => setEndereco({ ...endereco, uf: e.target.value.toUpperCase() })} /></div>
                            <p className="text-[11px] text-muted-foreground sm:col-span-3">
                                Campos em branco não são apagados na sociedade — só o que estiver preenchido é aplicado.
                            </p>
                        </div>
                    )}

                    {/* ------------------------------------------------- capital */}
                    {tipo === 'capital' && (
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div><Label className="mb-1.5 block text-xs">Capital social (R$) *</Label><Input value={capital.capital_social} inputMode="numeric" placeholder="0,00" onChange={(e) => setCapital({ ...capital, capital_social: mascararMoeda(e.target.value) })} /></div>
                            <div><Label className="mb-1.5 block text-xs">Integralizado (R$)</Label><Input value={capital.capital_integralizado} inputMode="numeric" placeholder="0,00" onChange={(e) => setCapital({ ...capital, capital_integralizado: mascararMoeda(e.target.value) })} /></div>
                            <div><Label className="mb-1.5 block text-xs">Quotas/ações</Label><Input value={capital.quantidade_quotas} inputMode="numeric" onChange={(e) => setCapital({ ...capital, quantidade_quotas: somenteDigitos(e.target.value) })} /></div>
                            <div><Label className="mb-1.5 block text-xs">Valor nominal (R$)</Label><Input value={capital.valor_nominal} inputMode="numeric" placeholder="0,00" onChange={(e) => setCapital({ ...capital, valor_nominal: mascararMoeda(e.target.value) })} /></div>
                        </div>
                    )}

                    {/* -------------------------------------- campos de uma linha */}
                    {(tipo === 'razao_social' || tipo === 'nome_fantasia') && (
                        <div>
                            <Label className="mb-1.5 block text-xs">{tipo === 'razao_social' ? 'Nova razão social *' : 'Novo nome fantasia *'}</Label>
                            <Input value={simples} maxLength={255} onChange={(e) => setSimples(e.target.value)} />
                        </div>
                    )}

                    {(tipo === 'objeto_social' || tipo === 'outro') && (
                        <div>
                            <Label className="mb-1.5 block text-xs">{tipo === 'objeto_social' ? 'Novo objeto social *' : 'Descrição *'}</Label>
                            <Textarea rows={5} value={simples} onChange={(e) => setSimples(e.target.value)} />
                            {tipo === 'outro' && (
                                <p className="mt-1 text-[11px] text-muted-foreground">
                                    Descritivo: a validação registra o ato, mas não aplica nada automaticamente.
                                </p>
                            )}
                        </div>
                    )}
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={onFechar} disabled={salvando}>Cancelar</Button>
                    <Button onClick={salvar} disabled={salvando || carregando}>
                        {salvando ? <Loader2 className="mr-2 size-4 animate-spin" /> : <Save className="mr-2 size-4" />}
                        Salvar alteração
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
};

export default AlteracaoForm;
