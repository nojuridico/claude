import React, { useEffect, useState } from 'react';
import { ArrowLeft, CheckCircle2, KeyRound, Loader2, Mail, XCircle } from 'lucide-react';
import { Button } from './components/ui/button';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

/** Marca o usuário logado como verificado no localStorage, se houver um. */
const marcarUsuarioVerificado = () => {
    try {
        const raw = localStorage.getItem('empresa_user');
        if (!raw) return;
        const user = JSON.parse(raw);
        localStorage.setItem('empresa_user', JSON.stringify({ ...user, email_verificado: true }));
    } catch {
        // ignore
    }
};

const VerificarEmailPage: React.FC = () => {
    const params = new URLSearchParams(window.location.search);
    const token = params.get('token');

    const [logoUrl, setLogoUrl] = useState('');

    // Fluxo com token (link do e-mail)
    const [tokenStatus, setTokenStatus] = useState<'carregando' | 'sucesso' | 'erro'>('carregando');
    const [tokenMessage, setTokenMessage] = useState('');

    // Fluxo com código (usuário logado, sem token na URL)
    const [codigo, setCodigo] = useState('');
    const [codigoLoading, setCodigoLoading] = useState(false);
    const [codigoError, setCodigoError] = useState('');
    const [codigoSucesso, setCodigoSucesso] = useState(false);

    // Reenvio de e-mail (compartilhado pelos dois fluxos)
    const [reenviando, setReenviando] = useState(false);
    const [reenvioMensagem, setReenvioMensagem] = useState('');
    const [reenvioErro, setReenvioErro] = useState('');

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

    useEffect(() => {
        if (!token) return;

        const confirmar = async () => {
            try {
                const res = await fetch(`${API_URL}/email/verificacao/confirmar/${encodeURIComponent(token)}`);
                const data = await res.json().catch(() => ({}));
                if (res.ok) {
                    marcarUsuarioVerificado();
                    setTokenStatus('sucesso');
                    setTokenMessage(data.message || 'E-mail verificado com sucesso.');
                } else {
                    setTokenStatus('erro');
                    setTokenMessage(data.message || 'Não foi possível confirmar o e-mail. O link pode ter expirado.');
                }
            } catch {
                setTokenStatus('erro');
                setTokenMessage('Erro de conexão. Tente novamente.');
            }
        };
        confirmar();
    }, [token]);

    const handleReenviar = async () => {
        setReenviando(true);
        setReenvioMensagem('');
        setReenvioErro('');
        try {
            const res = await fetch(`${API_URL}/email/verificacao/enviar`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Authorization: `Bearer ${localStorage.getItem('empresa_token') || ''}`,
                },
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok) {
                setReenvioMensagem(data.message || 'E-mail reenviado. Confira sua caixa de entrada.');
            } else if (res.status === 429) {
                setReenvioErro('Aguarde alguns minutos antes de pedir outro e-mail.');
            } else {
                setReenvioErro(data.message || 'Não foi possível reenviar o e-mail.');
            }
        } catch {
            setReenvioErro('Erro de conexão. Tente novamente.');
        } finally {
            setReenviando(false);
        }
    };

    const handleConfirmarCodigo = async (e: React.FormEvent) => {
        e.preventDefault();
        setCodigoError('');
        setCodigoLoading(true);
        try {
            const res = await fetch(`${API_URL}/email/verificacao/confirmar-codigo`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Authorization: `Bearer ${localStorage.getItem('empresa_token') || ''}`,
                },
                body: JSON.stringify({ codigo }),
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok) {
                marcarUsuarioVerificado();
                setCodigoSucesso(true);
            } else if (data.errors?.codigo) {
                setCodigoError(data.errors.codigo.join(' '));
            } else {
                setCodigoError(data.message || 'Código inválido.');
            }
        } catch {
            setCodigoError('Erro de conexão. Tente novamente.');
        } finally {
            setCodigoLoading(false);
        }
    };

    const header = (
        <header className="bg-background/80 backdrop-blur border-b border-border">
            <div className="max-w-[1600px] mx-auto px-4 md:px-8 grid grid-cols-[1fr_auto_1fr] items-center gap-2 h-16">
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={() => (window.location.href = '/')}
                    className="-ml-2 justify-self-start text-muted-foreground hover:text-foreground"
                >
                    <ArrowLeft className="w-4 h-4" /> <span className="hidden sm:inline">Voltar ao site</span>
                </Button>
                {logoUrl ? (
                    <img
                        src={logoUrl}
                        alt="Logo"
                        className="h-6 justify-self-center sm:h-7"
                        style={{ filter: 'drop-shadow(0 2px 6px rgba(24,19,15,0.18))' }}
                    />
                ) : (
                    <div className="h-7 w-28 justify-self-center" />
                )}
                <span
                    className="hidden justify-self-end text-right text-primary font-semibold uppercase tracking-[0.12em] sm:inline"
                    style={{ fontSize: 10 }}
                >
                    Verificação de e-mail
                </span>
            </div>
        </header>
    );

    const inputClass =
        'w-full px-4 py-3.5 bg-background border border-border focus-within:border-primary focus:border-primary rounded-xl text-sm text-foreground outline-none transition-colors placeholder:text-muted-foreground text-center tracking-[0.5em] font-semibold';
    const labelClass = 'text-[11px] font-bold text-foreground uppercase tracking-[0.1em] block mb-2';

    const resendBlock = (
        <div className="mt-6">
            <Button
                type="button"
                variant="outline"
                size="lg"
                disabled={reenviando}
                onClick={handleReenviar}
                className="w-full gap-2"
            >
                {reenviando ? <Loader2 className="w-4 h-4 animate-spin" /> : <Mail className="w-4 h-4" />}
                {reenviando ? 'Reenviando...' : 'Reenviar e-mail'}
            </Button>
            {reenvioMensagem && (
                <p className="text-sm text-primary mt-3 text-center font-medium">{reenvioMensagem}</p>
            )}
            {reenvioErro && (
                <p className="text-sm text-destructive mt-3 text-center font-medium">{reenvioErro}</p>
            )}
        </div>
    );

    let content: React.ReactNode;

    if (token) {
        if (tokenStatus === 'carregando') {
            content = (
                <div className="text-center py-6">
                    <Loader2 className="w-10 h-10 text-primary animate-spin mx-auto mb-4" />
                    <p className="text-muted-foreground text-sm">Confirmando seu e-mail...</p>
                </div>
            );
        } else if (tokenStatus === 'sucesso') {
            content = (
                <div className="text-center">
                    <div className="w-16 h-16 bg-success/10 rounded-full flex items-center justify-center mx-auto mb-5">
                        <CheckCircle2 className="w-9 h-9 text-success" />
                    </div>
                    <p className="mb-2 text-xs font-semibold uppercase tracking-[0.12em] text-primary">Sucesso</p>
                    <h1 className="nj-display text-2xl font-bold text-foreground">
                        E-mail <span className="text-primary">verificado.</span>
                    </h1>
                    <p className="text-muted-foreground text-sm mt-3">{tokenMessage}</p>
                    <Button
                        type="button"
                        size="lg"
                        onClick={() => (window.location.href = '/empresa')}
                        className="w-full mt-6 font-bold text-sm uppercase tracking-[0.1em]"
                    >
                        Ir para o sistema
                    </Button>
                </div>
            );
        } else {
            content = (
                <div className="text-center">
                    <div className="w-16 h-16 bg-destructive/10 rounded-full flex items-center justify-center mx-auto mb-5">
                        <XCircle className="w-9 h-9 text-destructive" />
                    </div>
                    <p className="mb-2 text-xs font-semibold uppercase tracking-[0.12em] text-destructive">
                        Link inválido
                    </p>
                    <h1 className="nj-display text-2xl font-bold text-foreground">
                        Não foi possível <span className="text-primary">verificar.</span>
                    </h1>
                    <p className="text-muted-foreground text-sm mt-3">{tokenMessage}</p>
                    {resendBlock}
                </div>
            );
        }
    } else if (codigoSucesso) {
        content = (
            <div className="text-center">
                <div className="w-16 h-16 bg-success/10 rounded-full flex items-center justify-center mx-auto mb-5">
                    <CheckCircle2 className="w-9 h-9 text-success" />
                </div>
                <p className="mb-2 text-xs font-semibold uppercase tracking-[0.12em] text-primary">Sucesso</p>
                <h1 className="nj-display text-2xl font-bold text-foreground">
                    E-mail <span className="text-primary">verificado.</span>
                </h1>
                <p className="text-muted-foreground text-sm mt-3">
                    Seu e-mail foi confirmado. Agora você já pode enviar documentos e convites.
                </p>
                <Button
                    type="button"
                    size="lg"
                    onClick={() => (window.location.href = '/empresa')}
                    className="w-full mt-6 font-bold text-sm uppercase tracking-[0.1em]"
                >
                    Ir para o sistema
                </Button>
            </div>
        );
    } else {
        content = (
            <div>
                <div className="w-16 h-16 bg-primary/10 rounded-full flex items-center justify-center mx-auto mb-5">
                    <KeyRound className="w-8 h-8 text-primary" />
                </div>
                <p className="mb-2 text-xs font-semibold uppercase tracking-[0.12em] text-primary text-center">
                    Verificação
                </p>
                <h1 className="nj-display text-2xl font-bold text-foreground text-center">
                    Confirme seu <span className="text-primary">e-mail.</span>
                </h1>
                <p className="text-muted-foreground text-sm mt-3 mb-7 text-center">
                    Digite o código de 6 dígitos que enviamos para o seu e-mail.
                </p>

                <form onSubmit={handleConfirmarCodigo} className="space-y-4">
                    <div>
                        <label className={labelClass}>Código</label>
                        <input
                            required
                            inputMode="numeric"
                            maxLength={6}
                            placeholder="000000"
                            className={inputClass}
                            value={codigo}
                            onChange={(e) => setCodigo(e.target.value.replace(/\D/g, '').slice(0, 6))}
                        />
                    </div>

                    {codigoError && (
                        <div className="bg-destructive/10 border border-destructive/20 text-destructive p-4 rounded-xl text-sm font-medium">
                            {codigoError}
                        </div>
                    )}

                    <Button
                        type="submit"
                        disabled={codigoLoading || codigo.length !== 6}
                        size="lg"
                        className="w-full gap-2 font-bold text-sm uppercase tracking-[0.1em]"
                    >
                        {codigoLoading ? (
                            <>
                                <Loader2 className="w-5 h-5 animate-spin" /> Confirmando...
                            </>
                        ) : (
                            'Confirmar código'
                        )}
                    </Button>
                </form>

                {resendBlock}
            </div>
        );
    }

    return (
        <div className="ds min-h-screen bg-background text-foreground">
            {header}
            <div className="max-w-md w-full mx-auto px-4 py-10 md:py-16">
                <div className="bg-card rounded-3xl shadow-[var(--nj-shadow-lg)] border border-border p-6 sm:p-10">
                    {content}
                </div>
            </div>
        </div>
    );
};

export default VerificarEmailPage;
