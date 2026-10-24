import React, { useState } from 'react';
import { AlertTriangle, CheckCircle2, KeyRound, Loader2, Mail, X } from 'lucide-react';
import { Button } from '../../components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '../../components/ui/dialog';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const DISMISS_KEY = 'nj_banner_email_dispensado';

const lerEmpresaUser = (): any => {
    try {
        const raw = localStorage.getItem('empresa_user');
        return raw ? JSON.parse(raw) : null;
    } catch {
        return null;
    }
};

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

const EmailVerificacaoBanner: React.FC = () => {
    const user = lerEmpresaUser();
    const [dispensado, setDispensado] = useState(() => sessionStorage.getItem(DISMISS_KEY) === 'true');
    const [verificado, setVerificado] = useState(false);

    const [modalAberto, setModalAberto] = useState(false);
    const [codigo, setCodigo] = useState('');
    const [codigoLoading, setCodigoLoading] = useState(false);
    const [codigoError, setCodigoError] = useState('');

    const [reenviando, setReenviando] = useState(false);
    const [reenvioMensagem, setReenvioMensagem] = useState('');
    const [reenvioErro, setReenvioErro] = useState('');

    // Regra explícita: só exibe quando email_verificado é literalmente false.
    // Usuários sem o campo (contas antigas, migradas como verificadas) ou já
    // verificados não veem o banner.
    if (!user || user.email_verificado !== false || dispensado || verificado) {
        return null;
    }

    const handleDispensar = () => {
        sessionStorage.setItem(DISMISS_KEY, 'true');
        setDispensado(true);
    };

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
                setModalAberto(false);
                setVerificado(true);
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

    return (
        <>
            <div className="mb-6 rounded-xl border border-warning/30 bg-warning/10 p-4 text-foreground">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div className="flex items-start gap-3">
                        <AlertTriangle size={18} className="mt-0.5 shrink-0 text-warning" />
                        <p className="text-sm">
                            Confirme seu e-mail para liberar o envio de documentos e convites.
                        </p>
                    </div>
                    <div className="flex shrink-0 flex-wrap items-center gap-2">
                        <Button type="button" size="sm" variant="outline" onClick={() => setModalAberto(true)}>
                            <KeyRound size={14} /> Inserir código
                        </Button>
                        <Button type="button" size="sm" variant="outline" disabled={reenviando} onClick={handleReenviar}>
                            {reenviando ? <Loader2 size={14} className="animate-spin" /> : <Mail size={14} />}
                            Reenviar e-mail
                        </Button>
                        <button
                            type="button"
                            onClick={handleDispensar}
                            aria-label="Dispensar aviso"
                            className="rounded-lg p-1.5 text-muted-foreground transition-colors hover:bg-warning/20 hover:text-foreground"
                        >
                            <X size={16} />
                        </button>
                    </div>
                </div>
                {reenvioMensagem && (
                    <p className="mt-3 text-xs font-medium text-primary">{reenvioMensagem}</p>
                )}
                {reenvioErro && (
                    <p className="mt-3 text-xs font-medium text-destructive">{reenvioErro}</p>
                )}
            </div>

            <Dialog open={modalAberto} onOpenChange={setModalAberto}>
                <DialogContent className="ds">
                    <DialogHeader>
                        <div className="flex items-center gap-3">
                            <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-muted text-foreground">
                                <KeyRound size={20} />
                            </div>
                            <div>
                                <DialogTitle>Confirme seu e-mail</DialogTitle>
                                <DialogDescription>Digite o código de 6 dígitos que enviamos para o seu e-mail.</DialogDescription>
                            </div>
                        </div>
                    </DialogHeader>
                    <form onSubmit={handleConfirmarCodigo} className="space-y-4">
                        <input
                            required
                            inputMode="numeric"
                            maxLength={6}
                            placeholder="000000"
                            autoFocus
                            className="w-full rounded-xl border border-border bg-background px-4 py-3.5 text-center text-sm font-semibold tracking-[0.5em] text-foreground outline-none transition-colors focus:border-primary placeholder:text-muted-foreground"
                            value={codigo}
                            onChange={(e) => setCodigo(e.target.value.replace(/\D/g, '').slice(0, 6))}
                        />
                        {codigoError && (
                            <div className="rounded-xl border border-destructive/20 bg-destructive/10 p-3 text-sm font-medium text-destructive">
                                {codigoError}
                            </div>
                        )}
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setModalAberto(false)}>
                                Cancelar
                            </Button>
                            <Button type="submit" disabled={codigoLoading || codigo.length !== 6}>
                                {codigoLoading ? <Loader2 size={16} className="animate-spin" /> : <CheckCircle2 size={16} />}
                                {codigoLoading ? 'Confirmando...' : 'Confirmar'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
};

export default EmailVerificacaoBanner;
