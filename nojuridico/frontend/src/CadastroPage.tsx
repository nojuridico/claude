import React, { useEffect, useState } from 'react';
import { ArrowLeft, CheckCircle2, Loader2, Shield, Zap, Lock, Clock } from 'lucide-react';
import { Button } from './components/ui/button';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const CadastroPage: React.FC = () => {
    const params = new URLSearchParams(window.location.search);
    const planoId = params.get('plano');

    const [loading, setLoading] = useState(false);
    const [success, setSuccess] = useState(false);
    const [error, setError] = useState('');
    const [logoUrl, setLogoUrl] = useState('');
    const [sugestaoEmail, setSugestaoEmail] = useState<string | null>(null);

    const [form, setForm] = useState({
        nome: '',
        email: '',
        senha: '',
    });

    useEffect(() => {
        const loadConfig = async () => {
            try {
                const res = await fetch(`${API_URL}/configuracoes-saas`);
                if (!res.ok) return;
                const data = await res.json();
                if (data.logo_url) setLogoUrl(data.logo_url);
            } catch {
                // ignore
            }
        };
        loadConfig();
    }, []);

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError('');
        setSugestaoEmail(null);
        setLoading(true);

        try {
            const res = await fetch(`${API_URL}/cadastro`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(form),
            });
            const data = await res.json();
            if (!res.ok) {
                if (data.errors) {
                    setError(Object.values(data.errors).flat().join(' '));
                } else {
                    setError(data.message || 'Erro ao realizar cadastro.');
                }
                if (data.sugestao_email) {
                    setSugestaoEmail(data.sugestao_email);
                }
                return;
            }

            // Token e user já vem na resposta — loga direto e manda pro checkout
            if (data.token) {
                localStorage.setItem('empresa_token', data.token);
                localStorage.setItem('empresa_user', JSON.stringify(data.user));
            }
            if (planoId) {
                localStorage.setItem('onboarding_plano_id', planoId);
            }
            setSuccess(true);
            setTimeout(() => {
                const planoQuery = planoId ? `?plano=${encodeURIComponent(planoId)}` : '';
                window.location.href = `/checkout${planoQuery}`;
            }, 800);
        } catch {
            setError('Erro de conexão. Tente novamente.');
        } finally {
            setLoading(false);
        }
    };

    const handleGoogleSignup = () => {
        window.location.href = `${API_URL}/auth/google/redirect`;
    };

    const inputClass = 'w-full px-4 py-3.5 bg-background border border-border focus-within:border-primary focus:border-primary rounded-xl text-sm text-foreground outline-none transition-colors placeholder:text-muted-foreground';
    const labelClass = 'text-[11px] font-bold text-foreground uppercase tracking-[0.1em] block mb-2';

    if (success) {
        return (
            <div className="ds min-h-screen bg-background text-foreground flex items-center justify-center p-4">
                <div className="bg-card rounded-3xl shadow-[var(--nj-shadow-lg)] border border-border p-10 max-w-lg w-full text-center">
                    <div className="w-16 h-16 bg-emerald-50 rounded-full flex items-center justify-center mx-auto mb-5">
                        <CheckCircle2 className="w-9 h-9 text-emerald-600" />
                    </div>
                    <p className="mb-2 text-xs font-semibold uppercase tracking-[0.12em] text-primary">Sucesso</p>
                    <h2 className="nj-display text-2xl font-bold text-foreground">
                        Cadastro <span className="text-primary">concluído.</span>
                    </h2>
                    <p className="text-muted-foreground text-sm mt-3">Redirecionando para o checkout...</p>
                </div>
            </div>
        );
    }

    return (
        <div className="ds min-h-screen bg-background text-foreground">
            <header className="bg-background/80 backdrop-blur border-b border-border">
                <div className="max-w-[1600px] mx-auto px-4 md:px-8 grid grid-cols-[1fr_auto_1fr] items-center gap-2 h-16">
                    <Button type="button" variant="ghost" size="sm" onClick={() => (window.location.href = '/')} className="-ml-2 justify-self-start text-muted-foreground hover:text-foreground">
                        <ArrowLeft className="w-4 h-4" /> <span className="hidden sm:inline">Voltar ao site</span>
                    </Button>
                    {logoUrl ? (
                        <img src={logoUrl} alt="Logo" className="h-6 justify-self-center sm:h-7" style={{ filter: 'drop-shadow(0 2px 6px rgba(24,19,15,0.18))' }} />
                    ) : (
                        <div className="h-7 w-28 justify-self-center" />
                    )}
                    <span className="hidden justify-self-end text-right text-primary font-semibold uppercase tracking-[0.12em] sm:inline" style={{ fontSize: 10 }}>Etapa 1 de 2 — Cadastro</span>
                </div>
            </header>

            <div className="max-w-[1400px] mx-auto px-4 py-10 md:py-16 lg:py-20">
                <div className="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-12 items-center">
                    {/* Coluna esquerda — branding/marketing (apenas desktop) */}
                    <div className="hidden lg:block lg:col-span-6 xl:col-span-7">
                        <p className="mb-4 text-xs font-semibold uppercase tracking-[0.12em] text-primary">Bem-vindo</p>
                        <h2 className="nj-display text-5xl xl:text-6xl font-bold text-foreground leading-tight">
                            Gestão jurídica<br />
                            <span className="text-primary">simplificada.</span>
                        </h2>
                        <p className="text-muted-foreground text-lg mt-6 max-w-lg leading-relaxed">
                            Controle de contratos, partes, assinaturas digitais (ClickSign, ZapSign, DocuSign), obrigações e muito mais — tudo num só lugar.
                        </p>

                        <div className="mt-12 grid grid-cols-1 sm:grid-cols-3 gap-4 max-w-2xl">
                            <div className="bg-card rounded-2xl border border-border p-5 shadow-sm">
                                <div className="w-10 h-10 rounded-xl bg-emerald-50 flex items-center justify-center text-emerald-600 mb-3">
                                    <Zap className="w-5 h-5" />
                                </div>
                                <p className="text-[10px] font-bold text-muted-foreground uppercase tracking-wider">Cadastro</p>
                                <p className="text-sm font-bold text-foreground mt-0.5">Em 30 segundos</p>
                                <p className="text-xs text-muted-foreground mt-1">Só nome, email e senha. CPF/CNPJ no pagamento.</p>
                            </div>
                            <div className="bg-card rounded-2xl border border-border p-5 shadow-sm">
                                <div className="w-10 h-10 rounded-xl bg-primary/10 flex items-center justify-center text-primary mb-3">
                                    <Lock className="w-5 h-5" />
                                </div>
                                <p className="text-[10px] font-bold text-muted-foreground uppercase tracking-wider">Pagamento</p>
                                <p className="text-sm font-bold text-foreground mt-0.5">Stripe + PIX</p>
                                <p className="text-xs text-muted-foreground mt-1">Cartão via Stripe, PIX via Mercado Pago. PCI DSS.</p>
                            </div>
                            <div className="bg-card rounded-2xl border border-border p-5 shadow-sm">
                                <div className="w-10 h-10 rounded-xl bg-amber-50 flex items-center justify-center text-amber-600 mb-3">
                                    <Clock className="w-5 h-5" />
                                </div>
                                <p className="text-[10px] font-bold text-muted-foreground uppercase tracking-wider">Acesso</p>
                                <p className="text-sm font-bold text-foreground mt-0.5">Imediato</p>
                                <p className="text-xs text-muted-foreground mt-1">Pagou, já entra. Sem esperar análise.</p>
                            </div>
                        </div>
                    </div>

                    {/* Coluna direita — formulário */}
                    <div className="lg:col-span-6 xl:col-span-5 max-w-md w-full mx-auto lg:mx-0">
                        <div className="bg-card rounded-3xl shadow-[var(--nj-shadow-lg)] border border-border p-8 md:p-10">
                            <p className="text-xs font-semibold uppercase tracking-[0.12em] text-primary">Cadastro</p>
                            <h1 className="nj-display text-3xl font-bold text-foreground mt-1">
                                Crie sua <span className="text-primary">conta.</span>
                            </h1>
                            <p className="text-muted-foreground text-sm mt-3 mb-7">
                                Comece em segundos. Os dados de empresa (CPF/CNPJ) você completa no pagamento.
                            </p>

                            <Button
                                type="button"
                                variant="outline"
                                size="lg"
                                onClick={handleGoogleSignup}
                                className="w-full gap-3 mb-5"
                            >
                                <svg className="w-5 h-5" viewBox="0 0 48 48">
                                    <path fill="#FFC107" d="M43.611 20.083H42V20H24v8h11.303c-1.649 4.657-6.08 8-11.303 8-6.627 0-12-5.373-12-12s5.373-12 12-12c3.059 0 5.842 1.154 7.961 3.039l5.657-5.657C34.046 6.053 29.268 4 24 4 12.955 4 4 12.955 4 24s8.955 20 20 20 20-8.955 20-20c0-1.341-.138-2.65-.389-3.917z" />
                                    <path fill="#FF3D00" d="M6.306 14.691l6.571 4.819C14.655 15.108 18.961 12 24 12c3.059 0 5.842 1.154 7.961 3.039l5.657-5.657C34.046 6.053 29.268 4 24 4 16.318 4 9.656 8.337 6.306 14.691z" />
                                    <path fill="#4CAF50" d="M24 44c5.166 0 9.86-1.977 13.409-5.192l-6.19-5.238A11.91 11.91 0 0 1 24 36c-5.202 0-9.619-3.317-11.283-7.946l-6.522 5.025C9.505 39.556 16.227 44 24 44z" />
                                    <path fill="#1976D2" d="M43.611 20.083H42V20H24v8h11.303a12.04 12.04 0 0 1-4.087 5.571l.003-.002 6.19 5.238C36.971 39.205 44 34 44 24c0-1.341-.138-2.65-.389-3.917z" />
                                </svg>
                                Cadastrar com Google
                            </Button>

                            <div className="flex items-center gap-3 mb-5">
                                <div className="flex-1 h-px bg-border"></div>
                                <span className="text-[10px] font-bold text-muted-foreground uppercase tracking-wider">ou</span>
                                <div className="flex-1 h-px bg-border"></div>
                            </div>

                            <form onSubmit={handleSubmit} className="space-y-4">
                                <div>
                                    <label className={labelClass}>Nome *</label>
                                    <input
                                        required
                                        placeholder="Seu nome"
                                        className={inputClass}
                                        value={form.nome}
                                        onChange={(e) => setForm({ ...form, nome: e.target.value })}
                                    />
                                </div>
                                <div>
                                    <label className={labelClass}>E-mail *</label>
                                    <input
                                        type="email"
                                        required
                                        placeholder="seu@email.com"
                                        className={inputClass}
                                        value={form.email}
                                        onChange={(e) => {
                                            setForm({ ...form, email: e.target.value });
                                            setSugestaoEmail(null);
                                        }}
                                    />
                                    {sugestaoEmail && (
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setForm({ ...form, email: sugestaoEmail });
                                                setSugestaoEmail(null);
                                                setError('');
                                            }}
                                            className="mt-2 text-xs text-primary hover:underline"
                                        >
                                            Quis dizer <span className="font-semibold">{sugestaoEmail}</span>?
                                        </button>
                                    )}
                                </div>
                                <div>
                                    <label className={labelClass}>Senha *</label>
                                    <input
                                        type="password"
                                        required
                                        minLength={6}
                                        placeholder="Mínimo 6 caracteres"
                                        className={inputClass}
                                        value={form.senha}
                                        onChange={(e) => setForm({ ...form, senha: e.target.value })}
                                    />
                                </div>

                                {error && <div className="bg-destructive/10 border border-destructive/20 text-destructive p-4 rounded-xl text-sm font-medium">{error}</div>}

                                <Button
                                    type="submit"
                                    disabled={loading}
                                    size="lg"
                                    className="w-full gap-2 font-bold text-sm uppercase tracking-[0.1em] shadow-[var(--nj-shadow)]"
                                >
                                    {loading ? (
                                        <><Loader2 className="w-5 h-5 animate-spin" /> Cadastrando...</>
                                    ) : (
                                        <><Shield className="w-5 h-5" /> Continuar para o pagamento</>
                                    )}
                                </Button>
                            </form>

                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => {
                                    const planoQuery = planoId ? `?plano=${encodeURIComponent(planoId)}` : '';
                                    window.location.href = `/login${planoQuery}`;
                                }}
                                className="w-full mt-4"
                            >
                                Já tem conta? Entrar
                            </Button>
                        </div>

                        <p className="text-center text-[10px] text-muted-foreground mt-5">
                            Ao continuar, você concorda com nossos Termos de Uso e Política de Privacidade.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    );
};

export default CadastroPage;
