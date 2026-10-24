import React, { useState, useEffect, useRef } from 'react';
import {
    Check, CreditCard, QrCode, ArrowLeft, Loader2, Shield,
    Copy, CheckCircle2, AlertCircle,
} from 'lucide-react';
import { loadStripe, Stripe } from '@stripe/stripe-js';
import { Elements, CardElement, useStripe, useElements } from '@stripe/react-stripe-js';
import { Button } from './components/ui/button';
import { Card, CardContent } from './components/ui/card';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface Plano {
    id: number;
    nome: string;
    valor: string;
    duracao: number;
    recursos: string[];
}

const maskDoc = (raw: string): string => {
    const d = raw.replace(/\D/g, '').slice(0, 14);
    if (d.length <= 11) {
        return d
            .replace(/(\d{3})(\d)/, '$1.$2')
            .replace(/(\d{3})(\d)/, '$1.$2')
            .replace(/(\d{3})(\d)/, '$1-$2');
    }
    return d
        .replace(/(\d{2})(\d)/, '$1.$2')
        .replace(/(\d{3})(\d)/, '$1.$2')
        .replace(/(\d{3})(\d)/, '$1/$2')
        .replace(/(\d{4})(\d)/, '$1-$2');
};

const formatBRL = (n: number | string) => {
    const v = typeof n === 'string' ? parseFloat(n) : n;
    return v.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
};

/* ---------------------------------------------------------- Card form (Stripe Elements) ---------- */

interface StripeCardFormProps {
    submitting: boolean;
    onSubmit: (paymentMethodId: string) => Promise<void>;
}

const StripeCardForm: React.FC<StripeCardFormProps> = ({ submitting, onSubmit }) => {
    const stripe = useStripe();
    const elements = useElements();
    const [errLocal, setErrLocal] = useState('');

    const handle = async (e: React.FormEvent) => {
        e.preventDefault();
        setErrLocal('');
        if (!stripe || !elements) {
            setErrLocal('Stripe ainda carregando. Aguarde.');
            return;
        }
        const card = elements.getElement(CardElement);
        if (!card) {
            setErrLocal('Erro no formulário do cartão.');
            return;
        }
        const { error, paymentMethod } = await stripe.createPaymentMethod({
            type: 'card',
            card,
        });
        if (error) {
            setErrLocal(error.message || 'Erro ao validar cartão.');
            return;
        }
        if (!paymentMethod?.id) {
            setErrLocal('Não foi possível obter o método de pagamento.');
            return;
        }
        await onSubmit(paymentMethod.id);
    };

    return (
        <form onSubmit={handle} className="space-y-4">
            <div>
                <label className="text-[10px] font-bold text-muted-foreground uppercase tracking-wider mb-2 block">
                    Dados do Cartão
                </label>
                <div className="px-4 py-3.5 border border-border rounded-xl bg-card focus-within:border-primary transition-colors">
                    <CardElement
                        options={{
                            hidePostalCode: true,
                            style: {
                                base: { fontSize: '14px', color: '#18130f', fontFamily: 'system-ui, sans-serif', '::placeholder': { color: '#b8aea4' } },
                                invalid: { color: '#dc2626' },
                            },
                        }}
                    />
                </div>
                <p className="text-[10px] text-muted-foreground mt-2">Pagamento processado com segurança via Stripe (PCI DSS).</p>
            </div>
            {errLocal && (
                <div className="bg-destructive/10 border border-destructive/30 text-destructive p-3 rounded-xl text-xs">
                    {errLocal}
                </div>
            )}
            <Button
                type="submit"
                disabled={submitting || !stripe}
                size="lg"
                className="w-full h-auto py-4 rounded-xl font-bold text-sm uppercase tracking-[0.1em] shadow-[var(--nj-shadow)]"
            >
                {submitting ? <><Loader2 className="w-5 h-5 animate-spin" /> Processando...</> : <><Shield className="w-5 h-5" /> Pagar com Cartão</>}
            </Button>
        </form>
    );
};

/* ---------------------------------------------------------- Main ---------- */

const CheckoutPage: React.FC = () => {
    const params = new URLSearchParams(window.location.search);
    const planoIdQuery = params.get('plano');
    const modo = params.get('modo');
    const empresaIdParam = params.get('empresa_id');
    const empresaToken = localStorage.getItem('empresa_token');
    const isRenovacao = modo === 'renovacao' && !!empresaIdParam && !!empresaToken;

    const [stripePromise, setStripePromise] = useState<Promise<Stripe | null> | null>(null);
    const [planos, setPlanos] = useState<Plano[]>([]);
    const [planoSelecionado, setPlanoSelecionado] = useState<Plano | null>(null);
    const [loading, setLoading] = useState(true);
    const [logoUrl, setLogoUrl] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState('');
    const [formaPagamento, setFormaPagamento] = useState<'cartao' | 'pix'>('cartao');
    const [documento, setDocumento] = useState('');
    const [pixData, setPixData] = useState<{ qr_code: string; qr_code_base64: string } | null>(null);
    const [copiado, setCopiado] = useState(false);
    const [success, setSuccess] = useState(false);
    const [, setReferencia] = useState<string | null>(null);
    const pollingRef = useRef<ReturnType<typeof setInterval> | null>(null);

    // 1) Carrega chaves publicas + planos + logo
    useEffect(() => {
        (async () => {
            try {
                const [keysRes, planosRes, configRes] = await Promise.all([
                    fetch(`${API_URL}/checkout/public-keys`),
                    fetch(`${API_URL}/planos`),
                    fetch(`${API_URL}/configuracoes-saas`),
                ]);
                const keys = await keysRes.json();
                if (keys.stripe_publishable_key) {
                    setStripePromise(loadStripe(keys.stripe_publishable_key));
                }
                const planosData = await planosRes.json();
                const arr = Array.isArray(planosData) ? planosData : (planosData.planos || planosData.data || []);
                setPlanos(arr);
                if (planoIdQuery) {
                    const p = arr.find((x: Plano) => String(x.id) === planoIdQuery);
                    if (p) setPlanoSelecionado(p);
                } else {
                    const onbId = localStorage.getItem('onboarding_plano_id');
                    if (onbId) {
                        const p = arr.find((x: Plano) => String(x.id) === onbId);
                        if (p) setPlanoSelecionado(p);
                    }
                }
                const cfg = await configRes.json();
                if (cfg.logo_url) setLogoUrl(cfg.logo_url);
            } catch (e) {
                console.error(e);
            } finally {
                setLoading(false);
            }
        })();

        return () => { if (pollingRef.current) clearInterval(pollingRef.current); };
    }, []);

    const iniciarPolling = (ref: string) => {
        if (pollingRef.current) clearInterval(pollingRef.current);
        pollingRef.current = setInterval(async () => {
            try {
                const r = await fetch(`${API_URL}/checkout/status/${ref}`);
                const d = await r.json();
                if (d.status === 'aprovado') {
                    if (pollingRef.current) clearInterval(pollingRef.current);
                    setSuccess(true);
                    setTimeout(() => { window.location.href = '/checkout/sucesso?referencia=' + ref; }, 1500);
                }
            } catch { /* ignore */ }
        }, 4000);
    };

    const headers = (): Record<string, string> => {
        const t = localStorage.getItem('empresa_token');
        return {
            'Content-Type': 'application/json',
            ...(t ? { Authorization: `Bearer ${t}` } : {}),
        };
    };

    const validarDocumento = (): string | null => {
        const d = documento.replace(/\D/g, '');
        if (d.length !== 11 && d.length !== 14) {
            return 'Documento inválido. Informe CPF (11 dígitos) ou CNPJ (14 dígitos).';
        }
        return null;
    };

    const planoEhFree = planoSelecionado ? parseFloat(planoSelecionado.valor) <= 0 : false;

    const ativarPlanoFree = async () => {
        if (!planoSelecionado) return;
        if (!isRenovacao) {
            const e = validarDocumento();
            if (e) { setError(e); return; }
        }
        if (!localStorage.getItem('empresa_token')) {
            window.location.href = '/login?redirect=/checkout';
            return;
        }
        setError('');
        setSubmitting(true);
        try {
            const url = isRenovacao ? `${API_URL}/checkout/renovar` : `${API_URL}/checkout`;
            const body: any = {
                plano_id: planoSelecionado.id,
                forma_pagamento: 'pix', // valor ignorado pra plano free
            };
            if (isRenovacao) {
                body.empresa_id = parseInt(empresaIdParam!, 10);
            } else {
                body.documento = documento;
            }
            const res = await fetch(url, { method: 'POST', headers: headers(), body: JSON.stringify(body) });
            const data = await res.json();
            if (!res.ok) {
                setError(data.message || 'Erro ao ativar plano gratuito.');
                return;
            }
            setSuccess(true);
            setTimeout(() => { window.location.href = '/empresa'; }, 1500);
        } catch {
            setError('Erro de conexão.');
        } finally {
            setSubmitting(false);
        }
    };

    const enviarPix = async () => {
        if (!planoSelecionado) { setError('Selecione um plano.'); return; }
        if (!isRenovacao) {
            const e = validarDocumento();
            if (e) { setError(e); return; }
        }
        if (!localStorage.getItem('empresa_token')) {
            window.location.href = '/login?redirect=/checkout';
            return;
        }
        setError('');
        setSubmitting(true);
        try {
            const url = isRenovacao ? `${API_URL}/checkout/renovar` : `${API_URL}/checkout`;
            const body: any = {
                plano_id: planoSelecionado.id,
                forma_pagamento: 'pix',
            };
            if (isRenovacao) {
                body.empresa_id = parseInt(empresaIdParam!, 10);
            } else {
                body.documento = documento;
            }
            const res = await fetch(url, { method: 'POST', headers: headers(), body: JSON.stringify(body) });
            const data = await res.json();
            if (!res.ok) {
                setError(data.message || 'Erro ao gerar PIX.');
                return;
            }
            setPixData({ qr_code: data.qr_code, qr_code_base64: data.qr_code_base64 });
            setReferencia(data.referencia);
            iniciarPolling(data.referencia);
        } catch {
            setError('Erro de conexão.');
        } finally {
            setSubmitting(false);
        }
    };

    const enviarCartao = async (paymentMethodId: string) => {
        if (!planoSelecionado) { setError('Selecione um plano.'); return; }
        if (!isRenovacao) {
            const e = validarDocumento();
            if (e) { setError(e); return; }
        }
        if (!localStorage.getItem('empresa_token')) {
            window.location.href = '/login?redirect=/checkout';
            return;
        }
        setError('');
        setSubmitting(true);
        try {
            const url = isRenovacao ? `${API_URL}/checkout/renovar` : `${API_URL}/checkout`;
            const body: any = {
                plano_id: planoSelecionado.id,
                forma_pagamento: 'cartao',
                stripe_payment_method: paymentMethodId,
            };
            if (isRenovacao) {
                body.empresa_id = parseInt(empresaIdParam!, 10);
            } else {
                body.documento = documento;
            }
            const res = await fetch(url, { method: 'POST', headers: headers(), body: JSON.stringify(body) });
            const data = await res.json();
            if (!res.ok) {
                setError(data.message || 'Pagamento recusado.');
                return;
            }
            if (data.stripe_status === 'succeeded' || data.status === 'aprovado') {
                setSuccess(true);
                setReferencia(data.referencia);
                setTimeout(() => { window.location.href = '/checkout/sucesso?referencia=' + data.referencia; }, 1500);
            } else if (data.stripe_status === 'requires_action') {
                setError('O cartão exige autenticação 3D Secure. Tente novamente ou use outro cartão.');
            } else {
                setError('Pagamento ainda não foi aprovado. Tente outro cartão.');
            }
        } catch {
            setError('Erro de conexão.');
        } finally {
            setSubmitting(false);
        }
    };

    const copiarPix = () => {
        if (!pixData) return;
        navigator.clipboard.writeText(pixData.qr_code);
        setCopiado(true);
        setTimeout(() => setCopiado(false), 2000);
    };

    if (loading) {
        return (
            <div className="ds min-h-screen bg-background flex items-center justify-center">
                <Loader2 className="w-10 h-10 animate-spin text-primary" />
            </div>
        );
    }

    if (success) {
        return (
            <div className="ds min-h-screen bg-background text-foreground flex items-center justify-center p-4">
                <div className="bg-card rounded-3xl shadow-[var(--nj-shadow-lg)] border border-border p-10 max-w-lg w-full text-center">
                    <div className="w-16 h-16 bg-success/10 rounded-full flex items-center justify-center mx-auto mb-5">
                        <CheckCircle2 className="w-9 h-9 text-success" />
                    </div>
                    <p className="nj-eyebrow mb-2">Pagamento aprovado</p>
                    <h2 className="nj-display text-2xl font-bold text-foreground">
                        Tudo certo! <span className="text-primary">Bem-vindo.</span>
                    </h2>
                    <p className="text-muted-foreground text-sm mt-3">Redirecionando...</p>
                </div>
            </div>
        );
    }

    return (
        <div className="ds min-h-screen bg-background text-foreground">
            <header className="bg-background/80 backdrop-blur border-b border-border">
                <div className="max-w-[1200px] mx-auto px-4 md:px-8 grid grid-cols-[1fr_auto_1fr] items-center gap-2 h-16">
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() => (window.location.href = '/')}
                        className="gap-2 justify-self-start text-muted-foreground hover:text-foreground text-sm font-semibold"
                    >
                        <ArrowLeft className="w-4 h-4" /> Voltar
                    </Button>
                    {logoUrl ? <img src={logoUrl} alt="Logo" className="h-6 justify-self-center sm:h-7" /> : <div className="h-7 w-28 justify-self-center" />}
                    <span className="nj-eyebrow hidden justify-self-end text-right sm:inline" style={{ fontSize: 10 }}>Etapa 2 de 2 — Pagamento</span>
                </div>
            </header>

            <div className="max-w-[1100px] mx-auto px-4 md:px-8 py-10 md:py-14">
                <div className="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
                    {/* Coluna esquerda — formulário */}
                    <div className="lg:col-span-7 bg-card rounded-3xl shadow-[var(--nj-shadow)] border border-border p-7 md:p-10">
                        <p className="nj-eyebrow">Pagamento</p>
                        <h1 className="nj-display text-3xl lg:text-4xl font-bold text-foreground mt-1">
                            Finalizar <span className="text-primary">assinatura.</span>
                        </h1>
                        <p className="text-muted-foreground text-sm mt-3 mb-7">
                            {isRenovacao ? 'Renovação da assinatura.' : 'Informe o documento (CPF ou CNPJ) e escolha como pagar.'}
                        </p>

                        {/* Documento — só pra cadastro novo */}
                        {!isRenovacao && (
                            <div className="mb-6">
                                <label className="text-[11px] font-bold text-foreground uppercase tracking-[0.1em] block mb-2">CPF ou CNPJ *</label>
                                <input
                                    required
                                    placeholder="000.000.000-00 ou 00.000.000/0000-00"
                                    value={documento}
                                    onChange={(e) => setDocumento(maskDoc(e.target.value))}
                                    className="w-full px-4 py-3.5 bg-card border border-border focus:border-primary rounded-xl text-sm text-foreground outline-none transition-colors font-mono placeholder:text-muted-foreground/60"
                                />
                                <p className="text-[10px] text-muted-foreground mt-2">Detectamos PJ ou PF automaticamente pelo número.</p>
                            </div>
                        )}

                        {/* Plano FREE — sem pagamento, ativacao direta */}
                        {planoEhFree && (
                            <>
                                <div className="bg-success/10 border border-success/30 rounded-2xl p-5 mb-5">
                                    <p className="nj-eyebrow text-success mb-2">Plano gratuito</p>
                                    <p className="text-sm text-success font-bold">
                                        Sem cobrança — pode usar por <strong>{planoSelecionado?.duracao} dias</strong>.
                                    </p>
                                    <p className="text-xs text-success/80 mt-1">
                                        ⚠️ Plano gratuito pode ser usado <strong>uma única vez</strong> por empresa.
                                    </p>
                                </div>

                                {error && (
                                    <div className="bg-destructive/10 border border-destructive/30 text-destructive p-4 rounded-xl text-sm font-medium mb-5 flex items-start gap-2">
                                        <AlertCircle className="w-5 h-5 flex-shrink-0 mt-0.5" />
                                        <span>{error}</span>
                                    </div>
                                )}

                                <Button
                                    type="button"
                                    onClick={ativarPlanoFree}
                                    disabled={submitting}
                                    size="lg"
                                    className="w-full h-auto py-4 bg-success text-success-foreground hover:bg-success/90 rounded-xl font-bold text-sm uppercase tracking-[0.1em] shadow-[var(--nj-shadow)]"
                                >
                                    {submitting ? <><Loader2 className="w-5 h-5 animate-spin" /> Ativando...</> : <><CheckCircle2 className="w-5 h-5" /> Ativar Plano Grátis</>}
                                </Button>
                            </>
                        )}

                        {/* Plano PAGO — seletor de forma de pagamento */}
                        {!planoEhFree && (
                            <>
                                <div className="flex gap-3 mb-7">
                                    <Button
                                        type="button"
                                        variant={formaPagamento === 'cartao' ? 'default' : 'outline'}
                                        onClick={() => setFormaPagamento('cartao')}
                                        className={`flex-1 h-auto px-4 py-3.5 rounded-xl font-semibold text-sm ${formaPagamento === 'cartao' ? 'shadow-[var(--nj-shadow)]' : ''}`}
                                    >
                                        <CreditCard className="w-4 h-4" /> Cartão (recorrente)
                                    </Button>
                                    <Button
                                        type="button"
                                        variant={formaPagamento === 'pix' ? 'default' : 'outline'}
                                        onClick={() => setFormaPagamento('pix')}
                                        className={`flex-1 h-auto px-4 py-3.5 rounded-xl font-semibold text-sm ${formaPagamento === 'pix' ? 'shadow-[var(--nj-shadow)]' : ''}`}
                                    >
                                        <QrCode className="w-4 h-4" /> PIX (avulso)
                                    </Button>
                                </div>

                                {error && (
                                    <div className="bg-destructive/10 border border-destructive/30 text-destructive p-4 rounded-xl text-sm font-medium mb-5 flex items-start gap-2">
                                        <AlertCircle className="w-5 h-5 flex-shrink-0 mt-0.5" />
                                        <span>{error}</span>
                                    </div>
                                )}

                                {/* Cartão (Stripe Elements) */}
                                {formaPagamento === 'cartao' && (
                                    stripePromise ? (
                                        <Elements stripe={stripePromise}>
                                            <StripeCardForm submitting={submitting} onSubmit={enviarCartao} />
                                        </Elements>
                                    ) : (
                                        <div className="bg-warning/10 border border-warning/30 text-warning p-4 rounded-xl text-sm">
                                            Stripe não está configurado. Avise o administrador.
                                        </div>
                                    )
                                )}

                                {/* PIX */}
                                {formaPagamento === 'pix' && !pixData && (
                                    <>
                                        <div className="bg-warning/10 border border-warning/30 rounded-xl p-3 mb-4 text-xs text-warning">
                                            ⚠️ PIX é <strong>pagamento avulso</strong>. Para o próximo período, você terá que renovar manualmente. Para renovação automática, use cartão.
                                        </div>
                                        <Button
                                            type="button"
                                            onClick={enviarPix}
                                            disabled={submitting}
                                            size="lg"
                                            className="w-full h-auto py-4 rounded-xl font-bold text-sm uppercase tracking-[0.1em] shadow-[var(--nj-shadow)]"
                                        >
                                            {submitting ? <><Loader2 className="w-5 h-5 animate-spin" /> Gerando QR Code...</> : <><QrCode className="w-5 h-5" /> Gerar QR Code PIX</>}
                                        </Button>
                                    </>
                                )}
                            </>
                        )}

                        {formaPagamento === 'pix' && pixData && (
                            <div className="space-y-4">
                                <div className="bg-success/10 border border-success/30 rounded-2xl p-6 text-center">
                                    <p className="nj-eyebrow text-success mb-3">Aguardando pagamento</p>
                                    {pixData.qr_code_base64 && (
                                        <img
                                            src={`data:image/png;base64,${pixData.qr_code_base64}`}
                                            alt="QR Code PIX"
                                            className="w-56 h-56 mx-auto rounded-xl bg-white p-3 shadow"
                                        />
                                    )}
                                    <p className="text-xs text-success mt-4">
                                        Escaneie com o app do seu banco. A confirmação é automática.
                                    </p>
                                </div>
                                <div>
                                    <label className="text-[10px] font-bold text-muted-foreground uppercase tracking-wider mb-2 block">Código PIX (copia e cola)</label>
                                    <div className="flex gap-2">
                                        <input
                                            readOnly
                                            value={pixData.qr_code}
                                            className="flex-1 px-4 py-3 border border-border rounded-xl text-xs font-mono text-muted-foreground bg-muted"
                                        />
                                        <Button
                                            type="button"
                                            onClick={copiarPix}
                                            className="px-4 py-3 h-auto rounded-xl font-bold text-xs uppercase gap-1"
                                        >
                                            {copiado ? <><Check className="w-4 h-4" /> Copiado</> : <><Copy className="w-4 h-4" /> Copiar</>}
                                        </Button>
                                    </div>
                                </div>
                                <div className="flex items-center justify-center gap-2 text-xs text-muted-foreground">
                                    <Loader2 className="w-3 h-3 animate-spin" />
                                    Aguardando confirmação do banco...
                                </div>
                            </div>
                        )}
                    </div>

                    {/* Coluna direita — resumo + planos */}
                    <div className="lg:col-span-5 lg:sticky lg:top-24 space-y-4">
                        <div className="bg-card rounded-3xl shadow-[var(--nj-shadow)] border border-border p-7">
                            <p className="nj-eyebrow mb-3">Plano</p>
                            {planos.length === 0 ? (
                                <p className="text-sm text-muted-foreground">Nenhum plano disponível.</p>
                            ) : (
                                <div className="space-y-2">
                                    {planos.map(p => (
                                        <button
                                            key={p.id}
                                            type="button"
                                            onClick={() => setPlanoSelecionado(p)}
                                            className={`w-full text-left p-4 rounded-xl border transition-all ${planoSelecionado?.id === p.id ? 'border-primary bg-primary/5 shadow-[var(--nj-shadow)]' : 'border-border hover:border-primary/40'}`}
                                        >
                                            <div className="flex items-center justify-between">
                                                <span className="font-bold text-foreground text-sm">{p.nome}</span>
                                                <span className="font-black text-foreground">{formatBRL(p.valor)}</span>
                                            </div>
                                            <p className="text-[10px] text-muted-foreground mt-1">{p.duracao} dias</p>
                                        </button>
                                    ))}
                                </div>
                            )}
                        </div>

                        {planoSelecionado && (
                            <Card className="rounded-3xl border-border py-7 shadow-[var(--nj-shadow)]">
                                <CardContent className="px-7">
                                    <p className="nj-eyebrow mb-3">Resumo</p>
                                    <div className="flex items-center justify-between text-sm mb-2">
                                        <span className="text-muted-foreground">{planoSelecionado.nome}</span>
                                        <span className="font-bold text-foreground">{formatBRL(planoSelecionado.valor)}</span>
                                    </div>
                                    <div className="border-t border-border mt-4 pt-4 flex items-center justify-between">
                                        <span className="text-[10px] font-bold text-muted-foreground uppercase tracking-wider">Total</span>
                                        <span className="text-2xl font-black text-foreground">{formatBRL(planoSelecionado.valor)}</span>
                                    </div>
                                </CardContent>
                            </Card>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
};

export default CheckoutPage;
