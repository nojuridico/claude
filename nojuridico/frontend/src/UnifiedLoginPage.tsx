import React, { useState, useEffect } from 'react';
import { LogIn, Loader2, AlertCircle, Mail, Lock, Eye, EyeOff, Building2, XCircle, CheckCircle, KeyRound, ArrowRight, Sparkles, FileText, ShieldCheck } from 'lucide-react';
import { Button } from './components/ui/button';
import { Input } from './components/ui/input';
import { Label } from './components/ui/label';
import { Alert, AlertDescription } from './components/ui/alert';
import { Separator } from './components/ui/separator';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogDescription } from './components/ui/dialog';
import { ThemeToggle } from './components/shell/ThemeToggle';
import { cn } from './lib/utils';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface LoginResponse {
    user: { id: number; name: string; email: string; tipo: string; ativo: boolean };
    token: string;
    redirect_to: string;
    precisa_checkout?: boolean;
    checkout_url?: string | null;
    empresas?: {
        id: number;
        razao_social: string;
        cnpj?: string;
        cpf?: string;
        email?: string;
        nome_fantasia?: string;
        ativo: boolean;
        tem_assinatura_ativa?: boolean;
        assinatura_vencida?: boolean;
    }[];
}

const BULLETS = [
    { icon: FileText, t: 'Documentos prontos em minutos', d: 'modelos padronizados e dados reaproveitados.' },
    { icon: Sparkles, t: 'Assistente inteligente', d: 'leitura, resumos e acompanhamento de obrigações.' },
    { icon: ShieldCheck, t: 'Tudo centralizado', d: 'sem perder versão, prazo ou contexto.' },
];

const UnifiedLoginPage: React.FC = () => {
    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const [showPassword, setShowPassword] = useState(false);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const [info, setInfo] = useState('');
    const [errorDetails, setErrorDetails] = useState<string[]>([]);
    const [isEmpresaError, setIsEmpresaError] = useState(false);
    const [checkingAuth, setCheckingAuth] = useState(true);
    const [logoUrl, setLogoUrl] = useState("");

    // Estado para recuperação de senha
    const [showRecovery, setShowRecovery] = useState(false);
    const [recoveryEmail, setRecoveryEmail] = useState('');
    const [recoveryLoading, setRecoveryLoading] = useState(false);
    const [recoverySuccess, setRecoverySuccess] = useState(false);
    const [recoveryError, setRecoveryError] = useState('');

    // Carregar configurações SaaS (logo)
    useEffect(() => {
        const carregarConfiguracoes = async () => {
            try {
                const response = await fetch(`${API_URL}/configuracoes-saas`);
                if (response.ok) {
                    const data = await response.json();
                    if (data.logo_url) {
                        setLogoUrl(data.logo_url);
                    }
                }
            } catch (error) {
                console.error('Erro ao carregar configurações:', error);
            }
        };
        carregarConfiguracoes();
    }, []);

    // Computa destino apos login: respeita ?redirect=/<path> mantendo dentro de /empresa
    const computeEmpresaTarget = (): string => {
        const params = new URLSearchParams(window.location.search);
        const fromQuery = params.get('redirect');
        const fromStorage = sessionStorage.getItem('empresa_post_login_redirect');
        const candidate = fromQuery || fromStorage || '';
        // Aceita apenas paths relativos comecando com "/" (evita open-redirect)
        const safe = candidate && candidate.startsWith('/') && !candidate.startsWith('//') ? candidate : '';
        if (fromQuery && fromQuery.startsWith('/')) {
            sessionStorage.setItem('empresa_post_login_redirect', fromQuery);
        }
        return `/empresa${safe}`;
    };

    // Verificar se já está logado
    useEffect(() => {
        const params = new URLSearchParams(window.location.search);
        const emailFromQuery = params.get('email');
        const planoFromQuery = params.get('plano');
        const redirectFromQuery = params.get('redirect');
        if (emailFromQuery) {
            setEmail(emailFromQuery);
        }
        if (planoFromQuery) {
            localStorage.setItem('onboarding_plano_id', planoFromQuery);
        }
        if (redirectFromQuery && redirectFromQuery.startsWith('/')) {
            sessionStorage.setItem('empresa_post_login_redirect', redirectFromQuery);
        }

        const adminToken = localStorage.getItem('admin_token');
        const empresaToken = localStorage.getItem('empresa_token');
        const adminUser = localStorage.getItem('admin_user');
        const empresaUser = localStorage.getItem('empresa_user');

        if (adminToken && adminUser) {
            const user = JSON.parse(adminUser);
            if (user.tipo === 'admin') {
                window.location.href = '/admin';
                return;
            }
        }

        if (empresaToken && empresaUser) {
            const target = computeEmpresaTarget();
            sessionStorage.removeItem('empresa_post_login_redirect');
            window.location.href = target;
            return;
        }

        setCheckingAuth(false);
    }, []);

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError('');
        setInfo('');
        setErrorDetails([]);
        setIsEmpresaError(false);
        setLoading(true);

        try {
            const response = await fetch(`${API_URL}/login`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ email, password }),
            });

            // Tentar parsear JSON mesmo em caso de erro
            let data: any;
            try {
                data = await response.json();
            } catch {
                setError('Erro ao processar resposta do servidor.');
                setLoading(false);
                return;
            }

            if (!response.ok) {
                setError(data.message || data.errors?.email?.[0] || 'Erro ao fazer login');
                setLoading(false);
                return;
            }

            const loginData = data as LoginResponse;

            // Salvar token e dados baseado no tipo de usuário
            if (loginData.user.tipo === 'admin') {
                localStorage.setItem('admin_token', loginData.token);
                localStorage.setItem('admin_user', JSON.stringify(loginData.user));
                window.location.href = '/admin';
            } else if (loginData.user.tipo === 'empresa') {
                localStorage.setItem('empresa_token', loginData.token);
                localStorage.setItem('empresa_user', JSON.stringify(loginData.user));

                // Salvar empresas disponíveis
                if (loginData.empresas && loginData.empresas.length > 0) {
                    localStorage.setItem('empresa_empresas', JSON.stringify(loginData.empresas));

                    // Selecionar automaticamente a primeira empresa válida
                    const empresaValida = loginData.empresas.find(e => e.ativo && e.tem_assinatura_ativa);
                    if (empresaValida) {
                        localStorage.setItem('empresa_id', empresaValida.id.toString());
                        sessionStorage.setItem('empresa_ativa', JSON.stringify(empresaValida));
                    }
                }

                if (loginData.precisa_checkout && loginData.checkout_url) {
                    const planoOnboarding = localStorage.getItem('onboarding_plano_id');
                    const urlBase = loginData.checkout_url;
                    const checkoutUrl = planoOnboarding
                        ? `${urlBase}${urlBase.includes('?') ? '&' : '?'}plano=${encodeURIComponent(planoOnboarding)}`
                        : urlBase;

                    setInfo('Assinatura inativa ou vencida. Redirecionando para o checkout...');
                    setTimeout(() => {
                        if (planoOnboarding) {
                            localStorage.removeItem('onboarding_plano_id');
                        }
                        window.location.href = checkoutUrl || '/checkout';
                    }, 900);
                } else {
                    const target = computeEmpresaTarget();
                    sessionStorage.removeItem('empresa_post_login_redirect');
                    window.location.href = target;
                }
            } else {
                window.location.href = loginData.redirect_to || '/';
            }
        } catch (err) {
            setError('Erro de conexão. Verifique sua internet.');
            setLoading(false);
        }
    };

    const handleRecoverySubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setRecoveryLoading(true);
        setRecoveryError('');
        setRecoverySuccess(false);

        try {
            const response = await fetch(`${API_URL}/forgot-password`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ email: recoveryEmail }),
            });

            const data = await response.json();

            if (response.ok) {
                setRecoverySuccess(true);
            } else {
                setRecoveryError(data.message || 'Erro ao recuperar senha');
            }
        } catch (err) {
            setRecoveryError('Erro de conexão. Verifique sua internet.');
        } finally {
            setRecoveryLoading(false);
        }
    };

    const closeRecoveryModal = () => {
        setShowRecovery(false);
        setRecoveryEmail('');
        setRecoverySuccess(false);
        setRecoveryError('');
    };

    if (checkingAuth) {
        return (
            <div className="ds flex min-h-screen items-center justify-center bg-background">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    return (
        <div className="ds relative flex min-h-screen bg-background text-foreground">
            <ThemeToggle className="absolute right-4 top-4 z-20" />

            {/* PAINEL ESQUERDO - VISUAL */}
            <aside className="dark relative hidden w-[44%] max-w-xl shrink-0 flex-col justify-between overflow-hidden bg-background p-14 text-foreground lg:flex">
                <a href="/" className="relative z-10 inline-flex items-center">
                    {logoUrl && <img src={logoUrl} alt="Logo" className="h-8 w-auto object-contain brightness-0 invert" />}
                </a>

                <div className="relative z-10 max-w-md">
                    <p className="mb-3 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Plataforma Jurídica</p>
                    <h1 className="text-4xl font-semibold tracking-tight sm:text-5xl">Bem-vindo de volta.</h1>
                    <p className="mt-4 text-base text-muted-foreground">
                        Acesse sua conta para gerar documentos, acompanhar contratos e organizar o seu jurídico em um só lugar.
                    </p>

                    <ul className="mt-9 space-y-3">
                        {BULLETS.map((b, i) => (
                            <li key={i} className="flex items-start gap-3 rounded-lg border border-border p-4">
                                <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-muted text-foreground">
                                    <b.icon size={16} />
                                </span>
                                <div>
                                    <p className="text-sm font-semibold">{b.t}</p>
                                    <p className="mt-0.5 text-xs text-muted-foreground">{b.d}</p>
                                </div>
                            </li>
                        ))}
                    </ul>
                </div>

                <div className="relative z-10 flex items-center justify-between text-xs text-muted-foreground">
                    <span>© 2026 NoJurídico</span>
                    <a href="/" className="font-medium text-foreground hover:text-primary">← Voltar para o site</a>
                </div>
            </aside>

            {/* PAINEL DIREITO - FORMULÁRIO */}
            <main className="flex flex-1 items-center justify-center p-6 sm:p-12">
                <div className="w-full max-w-md">
                    <a href="/" className="mb-8 inline-flex items-center lg:hidden">
                        {logoUrl && <img src={logoUrl} alt="Logo" className="h-8 w-auto object-contain" />}
                    </a>

                    <div className="mb-8">
                        <p className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Acesso</p>
                        <h2 className="text-3xl font-semibold tracking-tight sm:text-4xl">Entrar na sua conta</h2>
                        <p className="mt-2 text-sm text-muted-foreground">Use seu e-mail e senha cadastrados para continuar.</p>
                    </div>

                    {info && (
                        <Alert className="mb-5 border-info/30 bg-info/10 text-info">
                            <CheckCircle />
                            <AlertDescription className="text-info">{info}</AlertDescription>
                        </Alert>
                    )}

                    {error && (
                        <Alert
                            variant="destructive"
                            className={cn('mb-5', isEmpresaError && 'border-warning/30 bg-warning/10 text-warning [&>svg]:text-warning')}
                        >
                            {isEmpresaError ? <Building2 /> : <XCircle />}
                            <AlertDescription className={isEmpresaError ? 'text-warning' : undefined}>
                                <p className="font-semibold">{error}</p>
                                {errorDetails.length > 0 && (
                                    <ul className="mt-1.5 space-y-0.5 text-xs opacity-90">
                                        {errorDetails.slice(0, 3).map((detail, i) => (
                                            <li key={i}>• {detail}</li>
                                        ))}
                                        {errorDetails.length > 3 && (
                                            <li className="italic opacity-70">...e mais {errorDetails.length - 3} empresa(s)</li>
                                        )}
                                    </ul>
                                )}
                                {isEmpresaError && (
                                    <p className="mt-1.5 text-[11px] font-bold uppercase tracking-wide">Entre em contato com o administrador</p>
                                )}
                            </AlertDescription>
                        </Alert>
                    )}

                    <form onSubmit={handleSubmit} className="space-y-5">
                        <div className="space-y-2">
                            <Label htmlFor="email">Email</Label>
                            <div className="relative">
                                <Mail size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                                <Input
                                    id="email"
                                    type="email"
                                    required
                                    placeholder="seu@email.com"
                                    value={email}
                                    onChange={(e) => setEmail(e.target.value)}
                                    autoFocus
                                    className="h-11 pl-9"
                                />
                            </div>
                        </div>

                        <div className="space-y-2">
                            <div className="flex items-center justify-between">
                                <Label htmlFor="password">Senha</Label>
                                <button type="button" onClick={() => setShowRecovery(true)} className="text-xs font-medium text-primary hover:underline">
                                    Esqueci minha senha
                                </button>
                            </div>
                            <div className="relative">
                                <Lock size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                                <Input
                                    id="password"
                                    type={showPassword ? 'text' : 'password'}
                                    required
                                    placeholder="••••••••"
                                    value={password}
                                    onChange={(e) => setPassword(e.target.value)}
                                    className="h-11 pl-9 pr-9"
                                />
                                <button
                                    type="button"
                                    onClick={() => setShowPassword(!showPassword)}
                                    className="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                                    aria-label={showPassword ? 'Ocultar senha' : 'Mostrar senha'}
                                >
                                    {showPassword ? <EyeOff size={16} /> : <Eye size={16} />}
                                </button>
                            </div>
                        </div>

                        <Button type="submit" disabled={loading} className="h-11 w-full">
                            {loading ? <Loader2 size={16} className="animate-spin" /> : <LogIn size={16} />}
                            {loading ? (info ? 'Redirecionando...' : 'Entrando...') : 'Entrar'}
                            {!loading && <ArrowRight size={16} />}
                        </Button>

                        <div className="flex items-center gap-3">
                            <Separator className="flex-1" />
                            <span className="text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">ou</span>
                            <Separator className="flex-1" />
                        </div>

                        <Button
                            type="button"
                            variant="outline"
                            className="h-11 w-full"
                            onClick={() => { window.location.href = `${API_URL}/auth/google/redirect`; }}
                        >
                            <svg width="18" height="18" viewBox="0 0 48 48">
                                <path fill="#FFC107" d="M43.611 20.083H42V20H24v8h11.303c-1.649 4.657-6.08 8-11.303 8-6.627 0-12-5.373-12-12s5.373-12 12-12c3.059 0 5.842 1.154 7.961 3.039l5.657-5.657C34.046 6.053 29.268 4 24 4 12.955 4 4 12.955 4 24s8.955 20 20 20 20-8.955 20-20c0-1.341-.138-2.65-.389-3.917z" />
                                <path fill="#FF3D00" d="M6.306 14.691l6.571 4.819C14.655 15.108 18.961 12 24 12c3.059 0 5.842 1.154 7.961 3.039l5.657-5.657C34.046 6.053 29.268 4 24 4 16.318 4 9.656 8.337 6.306 14.691z" />
                                <path fill="#4CAF50" d="M24 44c5.166 0 9.86-1.977 13.409-5.192l-6.19-5.238A11.91 11.91 0 0 1 24 36c-5.202 0-9.619-3.317-11.283-7.946l-6.522 5.025C9.505 39.556 16.227 44 24 44z" />
                                <path fill="#1976D2" d="M43.611 20.083H42V20H24v8h11.303a12.04 12.04 0 0 1-4.087 5.571l.003-.002 6.19 5.238C36.971 39.205 44 34 44 24c0-1.341-.138-2.65-.389-3.917z" />
                            </svg>
                            Entrar com Google
                        </Button>
                    </form>

                    <div className="mt-8 flex items-center justify-between text-xs text-muted-foreground lg:hidden">
                        <a href="/" className="font-medium text-foreground hover:text-primary">← Voltar para o site</a>
                        <span>© 2026 NoJurídico</span>
                    </div>
                </div>
            </main>

            {/* Modal de Recuperação de Senha */}
            <Dialog open={showRecovery} onOpenChange={(open) => { if (!open) closeRecoveryModal(); }}>
                <DialogContent className="ds">
                    {recoverySuccess ? (
                        <div className="py-2 text-center">
                            <div className="mx-auto mb-4 flex size-14 items-center justify-center rounded-full bg-success/10 text-success">
                                <CheckCircle size={28} />
                            </div>
                            <h4 className="text-lg font-semibold">Email enviado!</h4>
                            <p className="mt-1.5 text-sm text-muted-foreground">Se o email estiver cadastrado, você receberá uma senha temporária em instantes.</p>
                            <Button onClick={closeRecoveryModal} className="mt-6 w-full">Voltar ao login</Button>
                        </div>
                    ) : (
                        <>
                            <DialogHeader>
                                <div className="flex items-center gap-3">
                                    <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-muted text-foreground">
                                        <KeyRound size={20} />
                                    </div>
                                    <div>
                                        <DialogTitle>Recuperar senha</DialogTitle>
                                        <DialogDescription>Enviaremos uma senha temporária para o seu email.</DialogDescription>
                                    </div>
                                </div>
                            </DialogHeader>
                            <form onSubmit={handleRecoverySubmit} className="space-y-4">
                                {recoveryError && (
                                    <Alert variant="destructive">
                                        <AlertCircle />
                                        <AlertDescription>{recoveryError}</AlertDescription>
                                    </Alert>
                                )}

                                <div className="space-y-2">
                                    <Label htmlFor="recovery-email">Email cadastrado</Label>
                                    <div className="relative">
                                        <Mail size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                                        <Input
                                            id="recovery-email"
                                            type="email"
                                            required
                                            placeholder="seu@email.com"
                                            value={recoveryEmail}
                                            onChange={(e) => setRecoveryEmail(e.target.value)}
                                            autoFocus
                                            className="h-11 pl-9"
                                        />
                                    </div>
                                </div>

                                <DialogFooter>
                                    <Button type="button" variant="outline" onClick={closeRecoveryModal}>
                                        Cancelar
                                    </Button>
                                    <Button type="submit" disabled={recoveryLoading}>
                                        {recoveryLoading ? <Loader2 size={16} className="animate-spin" /> : <Mail size={16} />}
                                        {recoveryLoading ? 'Enviando...' : 'Enviar'}
                                    </Button>
                                </DialogFooter>
                            </form>
                        </>
                    )}
                </DialogContent>
            </Dialog>
        </div>
    );
};

export default UnifiedLoginPage;
