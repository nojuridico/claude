import React, { useState, useEffect, useCallback } from 'react';
import { toast } from 'sonner';
import { loadStripe, type Stripe } from '@stripe/stripe-js';
import { Elements, CardElement, useStripe, useElements } from '@stripe/react-stripe-js';
import {
    Bot,
    Wallet,
    CalendarClock,
    ShoppingBag,
    TrendingDown,
    RefreshCw,
    Loader2,
    Users,
    PackagePlus,
    ShieldAlert,
    Shield,
    AlertTriangle,
    Key,
} from 'lucide-react';
import { PageHeader } from '../../components/shell/PageHeader';
import { MetricCard } from '../../components/ui/metric-card';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription } from '../../components/ui/dialog';
import { useEmpresaAuth } from '../components/EmpresaAuthContext';
import useHabilidade from '../hooks/useHabilidade';
import { cn } from '../../lib/utils';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface ConsumoPorAcao {
    acao: string;
    chamadas: number;
    creditos: number;
    custo_centavos: number;
    rotulo: string;
}

interface ConsumoPorUsuario {
    user_id: number;
    nome: string;
    chamadas: number;
    creditos: number;
}

interface PacoteComprado {
    creditos: number;
    custo_centavos: number;
    comprado_em: string | null;
}

/**
 * Modelo hibrido: saldo, cota e pacotes so vem do backend quando a empresa
 * usa os creditos da NoJuridico (`ia_origem = 'plataforma'`). Com chave
 * propria essas chaves chegam AUSENTES, nao zeradas — dai serem opcionais
 * aqui: "saldo 0" para quem paga a propria OpenAI seria mentira.
 */
interface ConsumoEmpresa {
    ciclo_inicio: string;
    ia_origem: 'propria' | 'plataforma';
    chamadas: number;
    custo_centavos: number;
    por_acao: ConsumoPorAcao[];
    renova_em?: string;
    cota?: number;
    saldo?: number;
    saldo_cota?: number;
    saldo_comprado?: number;
    gasto?: number;
    pacotes_comprados?: PacoteComprado[];
    por_usuario?: ConsumoPorUsuario[];
}

interface ConsumoMeu {
    ciclo_inicio: string;
    ia_origem: 'propria' | 'plataforma';
    gasto: number;
    chamadas: number;
    custo_centavos: number;
    por_acao: ConsumoPorAcao[];
}

interface PacoteDisponivel {
    chave: string;
    nome: string;
    creditos: number;
    preco_centavos: number;
}

function formatDate(iso: string | null | undefined): string {
    if (!iso) return '—';
    const data = new Date(`${iso.slice(0, 10)}T00:00:00`);
    return data.toLocaleDateString('pt-BR');
}

function formatBRLFromCentavos(centavos: number): string {
    return (centavos / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
}

/* -------------------------------------------------- Confirmação de pagamento (Stripe Elements) ---------- */

const PacoteCheckoutForm: React.FC<{
    submitting: boolean;
    onPagar: (stripe: ReturnType<typeof useStripe>, elements: ReturnType<typeof useElements>) => Promise<void>;
}> = ({ submitting, onPagar }) => {
    const stripe = useStripe();
    const elements = useElements();

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                onPagar(stripe, elements);
            }}
            className="space-y-4"
        >
            <div className="rounded-xl border border-border bg-card px-4 py-3.5 focus-within:border-primary">
                <CardElement
                    options={{
                        hidePostalCode: true,
                        style: {
                            base: { fontSize: '14px', fontFamily: 'system-ui, sans-serif' },
                            invalid: { color: '#dc2626' },
                        },
                    }}
                />
            </div>
            <p className="text-[10px] text-muted-foreground">Pagamento processado com segurança via Stripe (PCI DSS).</p>
            <Button type="submit" disabled={submitting || !stripe} className="w-full">
                {submitting ? <Loader2 size={16} className="animate-spin" /> : null}
                {submitting ? 'Processando...' : 'Confirmar pagamento'}
            </Button>
        </form>
    );
};

/* -------------------------------------------------- Página ---------- */

export default function ConsumoIaPage() {
    const { empresaAtiva } = useEmpresaAuth();
    const { isOwner } = useHabilidade(empresaAtiva?.id || null);

    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [consumo, setConsumo] = useState<ConsumoEmpresa | null>(null);
    const [semPermissaoGeral, setSemPermissaoGeral] = useState(false);
    const [meu, setMeu] = useState<ConsumoMeu | null>(null);
    const [pacotes, setPacotes] = useState<PacoteDisponivel[]>([]);
    // Comeca desligado: so liga quando o backend confirmar (evita mostrar o
    // CTA de comprar por um instante antes da resposta de `ia/pacotes` chegar.
    const [vendaAtiva, setVendaAtiva] = useState(false);

    // Compra de pacote avulso (Stripe)
    const [stripePromise, setStripePromise] = useState<Promise<Stripe | null> | null>(null);
    const [dialogAberto, setDialogAberto] = useState(false);
    const [pacoteEmCompra, setPacoteEmCompra] = useState<PacoteDisponivel | null>(null);
    const [clientSecret, setClientSecret] = useState<string | null>(null);
    const [iniciandoCompra, setIniciandoCompra] = useState<string | null>(null);
    const [confirmandoPagamento, setConfirmandoPagamento] = useState(false);
    const [pagamentoConcluido, setPagamentoConcluido] = useState(false);
    const [erroPagamento, setErroPagamento] = useState('');

    const getAuthHeaders = useCallback((): Record<string, string> => {
        const token = localStorage.getItem('empresa_token');
        return {
            Authorization: `Bearer ${token}`,
            'Content-Type': 'application/json',
            ...(empresaAtiva?.id ? { 'X-Empresa-Id': String(empresaAtiva.id) } : {}),
        };
    }, [empresaAtiva?.id]);

    const carregar = useCallback(async () => {
        setRefreshing(true);
        try {
            const [consumoRes, meuRes, pacotesRes] = await Promise.all([
                fetch(`${API_URL}/empresa/ia/consumo`, { headers: getAuthHeaders() }),
                fetch(`${API_URL}/empresa/ia/consumo/meu`, { headers: getAuthHeaders() }),
                fetch(`${API_URL}/empresa/ia/pacotes`, { headers: getAuthHeaders() }),
            ]);

            if (consumoRes.ok) {
                setConsumo(await consumoRes.json());
                setSemPermissaoGeral(false);
            } else if (consumoRes.status === 403) {
                setConsumo(null);
                setSemPermissaoGeral(true);
            }

            if (meuRes.ok) {
                setMeu(await meuRes.json());
            }

            if (pacotesRes.ok) {
                const data = await pacotesRes.json();
                const catalogo: Record<string, { nome: string; creditos: number; preco_centavos: number }> = data.pacotes || {};
                setPacotes(Object.entries(catalogo).map(([chave, p]) => ({ chave, ...p })));
                // Venda de pacote pode estar desativada por configuração do
                // backend (ver docs/DEPLOY.md) — sem isso o usuário só
                // descobriria ao tentar comprar e receber um erro.
                setVendaAtiva(Boolean(data.venda_ativa));
            }
        } catch (error) {
            console.error('Erro ao carregar consumo de IA:', error);
            toast.error('Erro ao carregar o consumo de IA.');
        } finally {
            setLoading(false);
            setRefreshing(false);
        }
    }, [getAuthHeaders]);

    useEffect(() => {
        if (!empresaAtiva?.id) return;
        carregar();
    }, [empresaAtiva?.id, carregar]);

    // Chave publicável do Stripe — mesmo endpoint público usado no checkout de planos.
    useEffect(() => {
        fetch(`${API_URL}/checkout/public-keys`)
            .then((r) => r.json())
            .then((keys) => {
                if (keys.stripe_publishable_key) {
                    setStripePromise(loadStripe(keys.stripe_publishable_key));
                }
            })
            .catch(() => {});
    }, []);

    const abrirCompra = async (pacote: PacoteDisponivel) => {
        if (!vendaAtiva) {
            toast.error('A compra de pacotes de créditos está temporariamente indisponível.');
            return;
        }
        if (!isOwner) {
            toast.error('Apenas o responsável pela empresa pode comprar pacotes de créditos.');
            return;
        }

        setIniciandoCompra(pacote.chave);
        try {
            const res = await fetch(`${API_URL}/empresa/ia/pacotes/${pacote.chave}/comprar`, {
                method: 'POST',
                headers: getAuthHeaders(),
            });
            const data = await res.json().catch(() => ({}));

            if (!res.ok) {
                toast.error(data.message || 'Não foi possível iniciar a compra.');
                return;
            }

            setPacoteEmCompra(pacote);
            setClientSecret(data.client_secret);
            setPagamentoConcluido(false);
            setErroPagamento('');
            setDialogAberto(true);
        } catch (error) {
            toast.error('Erro de conexão ao iniciar a compra.');
        } finally {
            setIniciandoCompra(null);
        }
    };

    const pagar = async (stripe: ReturnType<typeof useStripe>, elements: ReturnType<typeof useElements>) => {
        setErroPagamento('');
        if (!stripe || !elements || !clientSecret) {
            setErroPagamento('Stripe ainda carregando. Aguarde.');
            return;
        }
        const card = elements.getElement(CardElement);
        if (!card) {
            setErroPagamento('Erro no formulário do cartão.');
            return;
        }

        setConfirmandoPagamento(true);
        try {
            const { error, paymentIntent } = await stripe.confirmCardPayment(clientSecret, {
                payment_method: { card },
            });

            if (error) {
                setErroPagamento(error.message || 'Erro ao processar o pagamento.');
                return;
            }

            if (paymentIntent?.status === 'succeeded') {
                setPagamentoConcluido(true);
                toast.success('Pagamento confirmado! O saldo será atualizado em instantes.');
                // O credito e lancado pelo webhook do Stripe, de forma assincrona —
                // uma nova busca imediata pode nao refletir o saldo ainda.
                setTimeout(() => { carregar(); }, 4000);
            } else {
                setErroPagamento('Pagamento não concluído. Tente novamente.');
            }
        } catch (e) {
            setErroPagamento('Erro de conexão ao confirmar o pagamento.');
        } finally {
            setConfirmandoPagamento(false);
        }
    };

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    const porAcaoParaExibir = consumo?.por_acao ?? meu?.por_acao ?? [];
    const gastoParaExibir = consumo?.gasto ?? meu?.gasto ?? 0;
    // Quem paga a propria OpenAI nao tem saldo, cota nem pacote: a pagina
    // vira um relatorio de uso e custo, sem nada de cobranca.
    const chavePropria = (consumo?.ia_origem ?? meu?.ia_origem) === 'propria';
    const custoParaExibir = consumo?.custo_centavos ?? meu?.custo_centavos ?? 0;

    return (
        <div className="space-y-6">
            <PageHeader
                title="Assistente de IA"
                description={chavePropria
                    ? 'Uso e custo do ciclo atual — sua empresa paga a OpenAI direto'
                    : 'Consumo de créditos do ciclo atual e pacotes comprados'}
                actions={
                    <Button variant="outline" size="sm" onClick={carregar} disabled={refreshing}>
                        <RefreshCw className={cn('mr-2 size-3.5', refreshing && 'animate-spin')} />
                        {refreshing ? 'Atualizando...' : 'Atualizar'}
                    </Button>
                }
            />

            {semPermissaoGeral && (
                <Alert className="border-warning/30 bg-warning/10 text-warning [&>svg]:text-warning">
                    <ShieldAlert size={16} />
                    <AlertDescription className="text-warning">
                        Você não tem permissão para ver o consumo de toda a empresa. Abaixo está apenas o seu próprio consumo.
                    </AlertDescription>
                </Alert>
            )}

            {chavePropria && (
                <Alert>
                    <Key size={16} />
                    <AlertDescription>
                        Sua empresa está usando a <strong>própria chave da OpenAI</strong>. A NoJurídico não cobra créditos
                        por essas ações — você paga direto à OpenAI. O uso e o custo estimado continuam medidos aqui.
                        Para voltar aos créditos da NoJurídico, vá em <strong>Configurações → IA</strong>.
                    </AlertDescription>
                </Alert>
            )}

            {consumo && !chavePropria && consumo.cota === 0 && (
                /* Ruling do M4 (revisao final): sem isso, o painel mostrava
                   cota 0 / saldo 0 sem dizer por que — so o 402 explicava. */
                <Alert className="border-warning/30 bg-warning/10 text-warning [&>svg]:text-warning">
                    <AlertTriangle size={16} />
                    <AlertDescription className="text-warning">
                        O plano atual da empresa não inclui créditos de IA. Fale com o responsável pela empresa para mudar de plano{vendaAtiva ? ' ou comprar um pacote de créditos' : ''}.
                    </AlertDescription>
                </Alert>
            )}

            {chavePropria && (
                <div className="grid grid-cols-2 gap-4 sm:grid-cols-2">
                    <MetricCard
                        icon={Bot}
                        label="Chamadas no ciclo"
                        value={consumo?.chamadas ?? meu?.chamadas ?? 0}
                        detail={`Desde ${formatDate(consumo?.ciclo_inicio ?? meu?.ciclo_inicio)}`}
                    />
                    <MetricCard
                        icon={TrendingDown}
                        label="Custo estimado"
                        value={formatBRLFromCentavos(custoParaExibir)}
                        detail="Cobrado pela OpenAI, não pela NoJurídico"
                    />
                </div>
            )}

            {consumo && !chavePropria && (
                <div className="grid grid-cols-2 gap-4 sm:grid-cols-4">
                    <MetricCard icon={Wallet} label="Saldo total" value={consumo.saldo ?? 0} detail="Cota + comprado" />
                    <MetricCard
                        icon={CalendarClock}
                        label="Saldo da cota"
                        value={consumo.saldo_cota ?? 0}
                        detail={`Renova em ${formatDate(consumo.renova_em)}`}
                    />
                    <MetricCard icon={ShoppingBag} label="Saldo comprado" value={consumo.saldo_comprado ?? 0} detail="Não expira" />
                    <MetricCard
                        icon={TrendingDown}
                        label="Gasto no ciclo"
                        value={consumo.gasto ?? 0}
                        detail={`Desde ${formatDate(consumo.ciclo_inicio)} · cota do plano: ${consumo.cota ?? 0}`}
                    />
                </div>
            )}

            {consumo && !chavePropria && (
                /* Ruling 30: o saldo comprado pode ficar temporariamente negativo
                   quando uma acao consome credito das duas contas (cota + comprado)
                   sem que nenhuma sozinha cubra o custo — o total continua certo, mas
                   o numero acima nao mente. Sem clamp, sem esconder. */
                <p className="text-xs text-muted-foreground">
                    O saldo comprado pode ficar temporariamente negativo quando uma ação consome das duas contas.
                </p>
            )}

            <div className="grid gap-4 lg:grid-cols-2">
                <Card className="shadow-none">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <Bot size={18} className="text-primary" />
                            {consumo ? 'Consumo por ação (empresa)' : 'Meu consumo no ciclo'}
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        {porAcaoParaExibir.length === 0 ? (
                            <p className="py-6 text-center text-sm text-muted-foreground">Nenhum uso registrado neste ciclo.</p>
                        ) : (
                            <ul className="divide-y divide-border">
                                {porAcaoParaExibir.map((item) => (
                                    <li key={item.acao} className="flex items-center justify-between py-2.5 text-sm">
                                        <div>
                                            <p className="font-medium capitalize">{item.rotulo}</p>
                                            <p className="text-xs text-muted-foreground">
                                                {item.chamadas} {item.chamadas === 1 ? 'chamada' : 'chamadas'}
                                            </p>
                                        </div>
                                        <span className="font-semibold">
                                            {chavePropria
                                                ? formatBRLFromCentavos(item.custo_centavos)
                                                : `${item.creditos} ${item.creditos === 1 ? 'crédito' : 'créditos'}`}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                        {!semPermissaoGeral && consumo && (
                            <p className="mt-3 border-t border-border pt-3 text-xs text-muted-foreground">
                                {chavePropria ? (
                                    <>Custo estimado no ciclo: <span className="font-medium text-foreground">{formatBRLFromCentavos(custoParaExibir)}</span></>
                                ) : (
                                    <>Total gasto no ciclo: <span className="font-medium text-foreground">{gastoParaExibir} créditos</span></>
                                )}
                            </p>
                        )}
                    </CardContent>
                </Card>

                {consumo?.por_usuario && (
                    <Card className="shadow-none">
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2 text-base">
                                <Users size={18} className="text-primary" />
                                Consumo por usuário
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            {consumo.por_usuario.length === 0 ? (
                                <p className="py-6 text-center text-sm text-muted-foreground">Nenhum uso registrado neste ciclo.</p>
                            ) : (
                                <ul className="divide-y divide-border">
                                    {consumo.por_usuario.map((item) => (
                                        <li key={item.user_id} className="flex items-center justify-between py-2.5 text-sm">
                                            <div>
                                                <p className="font-medium">{item.nome}</p>
                                                <p className="text-xs text-muted-foreground">
                                                    {item.chamadas} {item.chamadas === 1 ? 'chamada' : 'chamadas'}
                                                </p>
                                            </div>
                                            <span className="font-semibold">
                                                {chavePropria
                                                    ? `${item.chamadas} ${item.chamadas === 1 ? 'chamada' : 'chamadas'}`
                                                    : `${item.creditos} ${item.creditos === 1 ? 'crédito' : 'créditos'}`}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </CardContent>
                    </Card>
                )}
            </div>

            {consumo && !chavePropria && (consumo.pacotes_comprados?.length ?? 0) > 0 && (
                <Card className="shadow-none">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <ShoppingBag size={18} className="text-primary" />
                            Pacotes comprados
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <ul className="divide-y divide-border">
                            {(consumo.pacotes_comprados ?? []).map((item, i) => (
                                <li key={i} className="flex items-center justify-between py-2.5 text-sm">
                                    <div>
                                        <p className="font-medium">+{item.creditos} créditos</p>
                                        <p className="text-xs text-muted-foreground">{formatDate(item.comprado_em)}</p>
                                    </div>
                                    <span className="text-muted-foreground">{formatBRLFromCentavos(item.custo_centavos)}</span>
                                </li>
                            ))}
                        </ul>
                    </CardContent>
                </Card>
            )}

            {/* Pacote de credito so faz sentido para quem esta no plano da
                NoJuridico — quem usa a propria chave nao compra credito nosso. */}
            {!chavePropria && (
            <Card className="shadow-none">
                <CardHeader>
                    <CardTitle className="flex items-center gap-2 text-base">
                        <PackagePlus size={18} className="text-primary" />
                        Comprar créditos avulsos
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    {!vendaAtiva && (
                        <Alert className="mb-3 border-warning/30 bg-warning/10 text-warning [&>svg]:text-warning">
                            <AlertTriangle size={16} />
                            <AlertDescription className="text-warning">
                                A compra de pacotes de créditos está temporariamente indisponível. Assim que voltar, você poderá comprar por aqui normalmente.
                            </AlertDescription>
                        </Alert>
                    )}
                    {pacotes.length === 0 ? (
                        <p className="py-4 text-sm text-muted-foreground">Nenhum pacote disponível no momento.</p>
                    ) : (
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            {pacotes.map((pacote) => (
                                <div key={pacote.chave} className="flex flex-col justify-between rounded-xl border border-border p-4">
                                    <div>
                                        <p className="font-semibold">{pacote.nome}</p>
                                        <p className="text-sm text-muted-foreground">{pacote.creditos} créditos · não expiram</p>
                                        <p className="mt-1 text-lg font-semibold">{formatBRLFromCentavos(pacote.preco_centavos)}</p>
                                    </div>
                                    {vendaAtiva ? (
                                        <>
                                            <Button
                                                className="mt-3"
                                                size="sm"
                                                disabled={!isOwner || iniciandoCompra === pacote.chave || !stripePromise}
                                                onClick={() => abrirCompra(pacote)}
                                            >
                                                {iniciandoCompra === pacote.chave ? <Loader2 size={14} className="animate-spin" /> : null}
                                                Comprar
                                            </Button>
                                            {!isOwner && (
                                                <p className="mt-2 flex items-center gap-1 text-[11px] text-muted-foreground">
                                                    <Shield size={11} /> Só o responsável pela empresa pode comprar.
                                                </p>
                                            )}
                                        </>
                                    ) : (
                                        <p className="mt-3 flex items-center gap-1 text-[11px] text-muted-foreground">
                                            <AlertTriangle size={11} /> Compra indisponível no momento.
                                        </p>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}
                </CardContent>
            </Card>
            )}

            <Dialog open={dialogAberto} onOpenChange={(open) => { setDialogAberto(open); if (!open) setClientSecret(null); }}>
                <DialogContent className="ds sm:max-w-sm">
                    <DialogHeader>
                        <DialogTitle>Comprar {pacoteEmCompra?.nome}</DialogTitle>
                        <DialogDescription>
                            {pacoteEmCompra ? `${pacoteEmCompra.creditos} créditos por ${formatBRLFromCentavos(pacoteEmCompra.preco_centavos)}` : ''}
                        </DialogDescription>
                    </DialogHeader>

                    {pagamentoConcluido ? (
                        <div className="py-4 text-center text-sm">
                            <p className="font-medium text-foreground">Pagamento confirmado!</p>
                            <p className="mt-1 text-muted-foreground">O saldo será atualizado em instantes.</p>
                            <Button className="mt-4 w-full" variant="outline" onClick={() => setDialogAberto(false)}>Fechar</Button>
                        </div>
                    ) : stripePromise && clientSecret ? (
                        <Elements stripe={stripePromise}>
                            <PacoteCheckoutForm submitting={confirmandoPagamento} onPagar={pagar} />
                        </Elements>
                    ) : (
                        <p className="py-4 text-center text-sm text-muted-foreground">Carregando pagamento...</p>
                    )}

                    {erroPagamento && (
                        <div className="rounded-lg border border-destructive/30 bg-destructive/10 p-3 text-xs text-destructive">
                            {erroPagamento}
                        </div>
                    )}
                </DialogContent>
            </Dialog>
        </div>
    );
}
