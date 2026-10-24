import React, { useCallback, useEffect, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { Building2, FileStack, History, Landmark, Loader2, Users } from 'lucide-react';
import { toast } from 'sonner';

import { PageHeader } from '../../../components/shell/PageHeader';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '../../../components/ui/tabs';
import { cn } from '../../../lib/utils';
import {
    ErroApi,
    ROTULO_DO_PAPEL,
    STATUS_DO_ATO,
    TIPOS_DE_ATO,
    formatarData,
    formatarPercentual,
    getPessoa,
    mascararDocumento,
    type PessoaFicha,
} from '../../services/societarioApi';

const Vazio: React.FC<{ icone: React.ComponentType<{ className?: string }>; titulo: string; descricao?: string }> = ({ icone: Icone, titulo, descricao }) => (
    <div className="py-14 text-center">
        <Icone className="mx-auto mb-2 size-8 text-muted-foreground/30" />
        <p className="text-sm text-muted-foreground">{titulo}</p>
        {descricao && <p className="mt-1 text-xs text-muted-foreground/70">{descricao}</p>}
    </div>
);

const Dado: React.FC<{ rotulo: string; children: React.ReactNode }> = ({ rotulo, children }) => (
    <div>
        <p className="text-[11px] font-medium uppercase text-muted-foreground">{rotulo}</p>
        <p className="mt-0.5 text-sm text-foreground">{children}</p>
    </div>
);

const nomeDaSociedade = (s: { razao_social: string | null; nome_fantasia: string | null; id: number }) =>
    s.razao_social || s.nome_fantasia || `Sociedade #${s.id}`;

/**
 * Ficha da pessoa (§7) — uma leitura cruzada, não uma tabela.
 *
 * Sociedades são as **vigentes hoje**: a pessoa pode aparecer só com cargo
 * (saiu do quadro, continua na diretoria) ou só com participação. O
 * `data_fim` de um cargo vigente é a PREVISÃO do mandato — quem administra hoje
 * é quem está nesta lista, não quem tem data futura.
 */
export const PessoaFichaPage: React.FC = () => {
    const { parteId } = useParams();
    const id = Number(parteId);
    const navigate = useNavigate();

    const [ficha, setFicha] = useState<PessoaFicha | null>(null);
    const [carregando, setCarregando] = useState(true);

    const carregar = useCallback(async () => {
        setCarregando(true);
        try {
            setFicha(await getPessoa(id));
        } catch (erro) {
            toast.error(erro instanceof ErroApi ? erro.message : 'Erro ao carregar a pessoa.');
            if (erro instanceof ErroApi && erro.status === 404) navigate('/societario/pessoas');
        } finally {
            setCarregando(false);
        }
    }, [id, navigate]);

    useEffect(() => { if (id) carregar(); }, [id, carregar]);

    if (carregando) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 className="size-8 animate-spin text-primary" />
            </div>
        );
    }

    if (!ficha) return null;

    const { parte, papeis, sociedades, historico_participacoes: historico, atos_relacionados: atos } = ficha;
    const temEndereco = !!(parte.logradouro || parte.cidade || parte.cep);

    return (
        <div className="space-y-6">
            <PageHeader
                level="section"
                eyebrow={`${mascararDocumento(parte.documento)} · ${parte.tipo === 'pj' ? 'Pessoa jurídica' : 'Pessoa física'}`}
                title={parte.nome || parte.razao_social || parte.nome_fantasia || 'Sem nome'}
                onBack={() => navigate('/societario/pessoas')}
                actions={
                    <>
                        {papeis.map((papel) => (
                            <Badge key={papel} variant="outline" className="border-transparent bg-muted text-[10px] font-medium text-muted-foreground">
                                {ROTULO_DO_PAPEL[papel] || papel}
                            </Badge>
                        ))}
                        {ficha.eh_sociedade && ficha.sociedade_id && (
                            <Button variant="outline" size="sm" onClick={() => navigate(`/societario/sociedades/${ficha.sociedade_id}`)}>
                                <Landmark className="mr-2 size-4" /> Ficha da sociedade
                            </Button>
                        )}
                    </>
                }
            />

            <Tabs defaultValue="sociedades">
                <TabsList variant="line" className="w-full justify-start overflow-x-auto">
                    <TabsTrigger value="sociedades">Sociedades ({sociedades.length})</TabsTrigger>
                    <TabsTrigger value="historico">Histórico ({historico.length})</TabsTrigger>
                    <TabsTrigger value="atos">Atos ({atos.length})</TabsTrigger>
                    <TabsTrigger value="cadastro">Cadastro</TabsTrigger>
                </TabsList>

                {/* ------------------------------------------------- sociedades */}
                <TabsContent value="sociedades" className="mt-4 space-y-4">
                    {sociedades.length === 0 ? (
                        <Card className="shadow-none">
                            <CardContent className="p-0">
                                <Vazio
                                    icone={Users}
                                    titulo="Nenhuma sociedade vigente."
                                    descricao="A pessoa está cadastrada em Partes, mas não tem participação nem cargo vigente hoje."
                                />
                            </CardContent>
                        </Card>
                    ) : (
                        sociedades.map((item) => (
                            <Card key={item.sociedade.id} className="shadow-none">
                                <CardHeader className="flex flex-row items-center justify-between border-b pb-3">
                                    <div>
                                        <CardTitle className="text-sm">{nomeDaSociedade(item.sociedade)}</CardTitle>
                                        <p className="mt-0.5 text-xs text-muted-foreground">
                                            {mascararDocumento(item.sociedade.cnpj)}
                                            <span className={cn('ml-2 uppercase', item.sociedade.status === 'ativa' ? 'text-success' : 'text-muted-foreground')}>
                                                {item.sociedade.status}
                                            </span>
                                        </p>
                                    </div>
                                    <Button variant="outline" size="sm" onClick={() => navigate(`/societario/sociedades/${item.sociedade.id}`)}>
                                        <Building2 className="mr-2 size-4" /> Abrir ficha
                                    </Button>
                                </CardHeader>
                                <CardContent className="grid gap-4 p-5 sm:grid-cols-2">
                                    <div>
                                        <p className="text-[11px] font-medium uppercase text-muted-foreground">Participação vigente</p>
                                        {item.participacao_vigente ? (
                                            <p className="mt-0.5 text-sm">
                                                <span className="font-semibold">{formatarPercentual(item.participacao_vigente.percentual)}</span>
                                                {item.participacao_vigente.quotas
                                                    ? ` · ${item.participacao_vigente.quotas.toLocaleString('pt-BR')} quotas`
                                                    : ''}
                                                <span className="text-muted-foreground"> · desde {formatarData(item.participacao_vigente.data_inicio)}</span>
                                            </p>
                                        ) : (
                                            <p className="mt-0.5 text-sm text-muted-foreground">Não é sócia hoje.</p>
                                        )}
                                    </div>
                                    <div>
                                        <p className="text-[11px] font-medium uppercase text-muted-foreground">Cargos vigentes</p>
                                        {item.cargos_vigentes.length === 0 ? (
                                            <p className="mt-0.5 text-sm text-muted-foreground">Nenhum cargo.</p>
                                        ) : (
                                            <ul className="mt-0.5 space-y-1">
                                                {item.cargos_vigentes.map((cargo) => (
                                                    <li key={cargo.id} className="text-sm">
                                                        {cargo.cargo_descricao || cargo.cargo_rotulo}
                                                        <span className="text-muted-foreground">
                                                            {cargo.forma_representacao ? ` · ${cargo.forma_representacao}` : ''}
                                                            {` · desde ${formatarData(cargo.data_inicio)}`}
                                                            {cargo.data_fim ? ` · mandato até ${formatarData(cargo.data_fim)}` : ''}
                                                        </span>
                                                    </li>
                                                ))}
                                            </ul>
                                        )}
                                    </div>
                                </CardContent>
                            </Card>
                        ))
                    )}
                </TabsContent>

                {/* -------------------------------------------------- histórico */}
                <TabsContent value="historico" className="mt-4">
                    <Card className="shadow-none">
                        <CardContent className="p-0">
                            {historico.length === 0 ? (
                                <Vazio
                                    icone={History}
                                    titulo="Nenhuma participação encerrada."
                                    descricao="Cargos encerrados aparecem indiretamente na aba Atos."
                                />
                            ) : (
                                <div className="overflow-x-auto">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>Sociedade</TableHead>
                                                <TableHead>Percentual</TableHead>
                                                <TableHead>Período</TableHead>
                                                <TableHead>Encerrada por</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {historico.map((linha) => (
                                                <TableRow key={linha.id}>
                                                    <TableCell>
                                                        <button
                                                            type="button"
                                                            className="text-sm font-medium hover:underline"
                                                            onClick={() => navigate(`/societario/sociedades/${linha.sociedade.id}`)}
                                                        >
                                                            {nomeDaSociedade(linha.sociedade)}
                                                        </button>
                                                        <p className="text-xs text-muted-foreground">{mascararDocumento(linha.sociedade.cnpj)}</p>
                                                    </TableCell>
                                                    <TableCell className="text-sm">{formatarPercentual(linha.percentual)}</TableCell>
                                                    <TableCell className="whitespace-nowrap text-sm">
                                                        {formatarData(linha.data_inicio)} — {formatarData(linha.data_fim)}
                                                    </TableCell>
                                                    <TableCell className="text-xs">
                                                        {linha.ato_encerramento ? (
                                                            <button
                                                                type="button"
                                                                className="text-left hover:underline"
                                                                onClick={() => navigate(`/societario/atos/${linha.ato_encerramento!.id}`)}
                                                            >
                                                                <span className="font-mono">{linha.ato_encerramento.numero}</span>
                                                                <span className="ml-1 text-muted-foreground">
                                                                    {TIPOS_DE_ATO[linha.ato_encerramento.tipo_ato] || linha.ato_encerramento.tipo_ato}
                                                                </span>
                                                            </button>
                                                        ) : (
                                                            <span className="text-muted-foreground">Encerramento manual</span>
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </TabsContent>

                {/* ------------------------------------------------------- atos */}
                <TabsContent value="atos" className="mt-4">
                    <Card className="shadow-none">
                        <CardContent className="p-0">
                            {atos.length === 0 ? (
                                <Vazio
                                    icone={FileStack}
                                    titulo="Nenhum ato relacionado."
                                    descricao="Aparecem aqui os atos que deram origem ou fim a uma participação ou a um cargo desta pessoa."
                                />
                            ) : (
                                <div className="overflow-x-auto">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>Número</TableHead>
                                                <TableHead>Tipo</TableHead>
                                                <TableHead>Título</TableHead>
                                                <TableHead>Sociedade</TableHead>
                                                <TableHead>Data</TableHead>
                                                <TableHead>Status</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {atos.map((ato) => (
                                                <TableRow key={ato.id} className="cursor-pointer" onClick={() => navigate(`/societario/atos/${ato.id}`)}>
                                                    <TableCell className="whitespace-nowrap font-mono text-xs">{ato.numero}</TableCell>
                                                    <TableCell className="text-sm">{TIPOS_DE_ATO[ato.tipo_ato] || ato.tipo_ato}</TableCell>
                                                    <TableCell className="text-sm">{ato.titulo}</TableCell>
                                                    <TableCell className="text-sm">{ato.sociedade_nome || `#${ato.sociedade_id}`}</TableCell>
                                                    <TableCell className="whitespace-nowrap text-sm">{formatarData(ato.data)}</TableCell>
                                                    <TableCell>
                                                        <Badge variant="outline" className="whitespace-nowrap border-transparent bg-muted text-[10px] font-bold uppercase text-muted-foreground">
                                                            {STATUS_DO_ATO[ato.status] || ato.status}
                                                        </Badge>
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </TabsContent>

                {/* --------------------------------------------------- cadastro */}
                <TabsContent value="cadastro" className="mt-4">
                    <Card className="shadow-none">
                        <CardHeader className="border-b pb-3">
                            <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">Dados da Parte</CardTitle>
                        </CardHeader>
                        <CardContent className="grid gap-4 p-5 sm:grid-cols-3">
                            <Dado rotulo="Razão social">{parte.razao_social || '—'}</Dado>
                            <Dado rotulo="Nome fantasia">{parte.nome_fantasia || '—'}</Dado>
                            <Dado rotulo="Documento">{mascararDocumento(parte.documento)}</Dado>
                            <Dado rotulo="E-mail">{parte.email || '—'}</Dado>
                            <Dado rotulo="Telefone">{parte.telefone || '—'}</Dado>
                            <Dado rotulo="Situação">{parte.ativo ? 'Ativa' : 'Inativa'}</Dado>
                            {parte.tipo === 'pj' && (
                                <>
                                    <Dado rotulo="Representante legal">{parte.representante_legal_nome || '—'}</Dado>
                                    <Dado rotulo="Documento do representante">{mascararDocumento(parte.documento_representante_legal)}</Dado>
                                </>
                            )}
                            {temEndereco && (
                                <div className="sm:col-span-3">
                                    <p className="text-[11px] font-medium uppercase text-muted-foreground">Endereço</p>
                                    <p className="mt-0.5 text-sm">
                                        {[parte.logradouro, parte.numero, parte.complemento, parte.bairro, parte.cidade, parte.uf, parte.cep]
                                            .filter(Boolean)
                                            .join(', ')}
                                    </p>
                                </div>
                            )}
                            <p className="text-[11px] text-muted-foreground sm:col-span-3">
                                O cadastro é editado em Partes — aqui o societário só lê.
                            </p>
                        </CardContent>
                    </Card>
                </TabsContent>
            </Tabs>
        </div>
    );
};

export default PessoaFichaPage;
