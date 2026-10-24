import React, { useEffect, useState } from 'react';
import { AlertTriangle, Loader2, ShieldAlert, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import { useEmpresaAuth } from './EmpresaAuthContext';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Card, CardContent } from '../../components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '../../components/ui/dialog';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface Situacao {
    tem_senha: boolean;
    motivo_de_bloqueio: string | null;
    minutos_expiracao_codigo: number;
}

/** O que sai e o que fica. Sem eufemismo: a pessoa decide sabendo. */
const O_QUE_SAI = [
    'Seu nome, seu e-mail e sua senha',
    'Sua foto de perfil e o vínculo com o Google, se houver',
    'Suas notificações',
    'O endereço de IP registrado nas suas ações',
];

const O_QUE_FICA = [
    'Os documentos e modelos que você criou, agora sem identificar você',
    'As horas lançadas e os chamados que você abriu',
    'O registro de auditoria, com a ação e a data, sem o seu IP',
];

const ExcluirContaCard: React.FC = () => {
    const { logout } = useEmpresaAuth();
    const [situacao, setSituacao] = useState<Situacao | null>(null);
    const [carregando, setCarregando] = useState(true);
    const [aberto, setAberto] = useState(false);
    const [etapa, setEtapa] = useState<'aviso' | 'codigo'>('aviso');
    const [senha, setSenha] = useState('');
    const [codigo, setCodigo] = useState('');
    const [enviando, setEnviando] = useState(false);

    const token = () => localStorage.getItem('empresa_token');

    useEffect(() => {
        fetch(`${API_URL}/conta/exclusao/situacao`, {
            headers: { Authorization: `Bearer ${token()}`, 'Content-Type': 'application/json' },
        })
            .then((r) => (r.ok ? r.json() : null))
            .then(setSituacao)
            .catch(() => setSituacao(null))
            .finally(() => setCarregando(false));
    }, []);

    const abrir = () => {
        setEtapa('aviso');
        setSenha('');
        setCodigo('');
        setAberto(true);
    };

    const solicitar = async () => {
        setEnviando(true);
        try {
            const r = await fetch(`${API_URL}/conta/exclusao/solicitar`, {
                method: 'POST',
                headers: { Authorization: `Bearer ${token()}`, 'Content-Type': 'application/json' },
                body: JSON.stringify(situacao?.tem_senha ? { senha } : {}),
            });
            const dados = await r.json().catch(() => ({}));

            if (!r.ok) {
                toast.error(dados.message || 'Não foi possível continuar.');
                return;
            }

            toast.success(dados.message || 'Código enviado para o seu e-mail.');
            setEtapa('codigo');
        } catch {
            toast.error('Não foi possível continuar. Tente de novo.');
        } finally {
            setEnviando(false);
        }
    };

    const confirmar = async () => {
        setEnviando(true);
        try {
            const r = await fetch(`${API_URL}/conta/exclusao/confirmar`, {
                method: 'POST',
                headers: { Authorization: `Bearer ${token()}`, 'Content-Type': 'application/json' },
                body: JSON.stringify({ codigo }),
            });
            const dados = await r.json().catch(() => ({}));

            if (!r.ok) {
                toast.error(dados.message || 'Não foi possível excluir a conta.');
                return;
            }

            toast.success('Sua conta foi excluída.');
            setAberto(false);
            logout();
        } catch {
            toast.error('Não foi possível excluir a conta. Tente de novo.');
        } finally {
            setEnviando(false);
        }
    };

    if (carregando || !situacao) {
        return null;
    }

    const bloqueado = Boolean(situacao.motivo_de_bloqueio);

    return (
        <>
            <Card className="border-destructive/30 shadow-none">
                <CardContent className="flex flex-col gap-4 py-5 sm:flex-row sm:items-center sm:justify-between">
                    <div className="flex items-start gap-4">
                        <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-destructive/10 text-destructive">
                            <Trash2 size={18} />
                        </div>
                        <div>
                            <h3 className="text-sm font-semibold">Excluir minha conta</h3>
                            <p className="mt-0.5 max-w-prose text-xs text-muted-foreground">
                                Seus dados pessoais são apagados de forma definitiva. Os documentos e as horas que
                                você registrou continuam com a empresa, sem identificar você.
                            </p>
                            {bloqueado && (
                                <p className="mt-3 flex max-w-prose items-start gap-2 rounded-md bg-muted px-3 py-2 text-xs text-foreground">
                                    <ShieldAlert size={14} className="mt-0.5 shrink-0 text-destructive" />
                                    <span>{situacao.motivo_de_bloqueio}</span>
                                </p>
                            )}
                        </div>
                    </div>
                    <Button
                        variant="destructive"
                        size="sm"
                        onClick={abrir}
                        disabled={bloqueado}
                        className="shrink-0"
                    >
                        Excluir minha conta
                    </Button>
                </CardContent>
            </Card>

            <Dialog open={aberto} onOpenChange={setAberto}>
                <DialogContent className="sm:max-w-lg">
                    {etapa === 'aviso' ? (
                        <>
                            <DialogHeader>
                                <DialogTitle>Excluir minha conta</DialogTitle>
                                <DialogDescription>
                                    Leia o que acontece antes de continuar.
                                </DialogDescription>
                            </DialogHeader>

                            <div className="space-y-4 text-sm">
                                <div className="flex items-start gap-2 rounded-md border border-destructive/30 bg-destructive/5 px-3 py-2.5">
                                    <AlertTriangle size={15} className="mt-0.5 shrink-0 text-destructive" />
                                    <p className="text-xs leading-relaxed text-foreground">
                                        <strong>Não tem volta.</strong> Anonimizar é definitivo — se desse para
                                        desfazer, não seria anonimização. Você perde o acesso e precisará de um
                                        cadastro novo para voltar.
                                    </p>
                                </div>

                                <div>
                                    <p className="mb-1.5 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                        O que é apagado
                                    </p>
                                    <ul className="space-y-1 text-xs text-muted-foreground">
                                        {O_QUE_SAI.map((item) => (
                                            <li key={item} className="flex gap-2">
                                                <span aria-hidden className="text-destructive">—</span>
                                                {item}
                                            </li>
                                        ))}
                                    </ul>
                                </div>

                                <div>
                                    <p className="mb-1.5 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                        O que a empresa mantém
                                    </p>
                                    <ul className="space-y-1 text-xs text-muted-foreground">
                                        {O_QUE_FICA.map((item) => (
                                            <li key={item} className="flex gap-2">
                                                <span aria-hidden>—</span>
                                                {item}
                                            </li>
                                        ))}
                                    </ul>
                                    <p className="mt-2 text-xs text-muted-foreground">
                                        São registros da empresa, que ela tem obrigação de guardar. As cópias de
                                        segurança retêm 7 dias, então o dado original desaparece nesse prazo.
                                    </p>
                                </div>

                                {situacao.tem_senha && (
                                    <div className="space-y-1.5">
                                        <Label htmlFor="senha-exclusao">Confirme sua senha</Label>
                                        <Input
                                            id="senha-exclusao"
                                            type="password"
                                            value={senha}
                                            onChange={(e) => setSenha(e.target.value)}
                                            autoComplete="current-password"
                                            placeholder="Sua senha atual"
                                        />
                                    </div>
                                )}
                            </div>

                            <DialogFooter>
                                <Button variant="outline" onClick={() => setAberto(false)} disabled={enviando}>
                                    Cancelar
                                </Button>
                                <Button
                                    variant="destructive"
                                    onClick={solicitar}
                                    disabled={enviando || (situacao.tem_senha && senha.length === 0)}
                                >
                                    {enviando && <Loader2 size={15} className="mr-2 animate-spin" />}
                                    Enviar código por e-mail
                                </Button>
                            </DialogFooter>
                        </>
                    ) : (
                        <>
                            <DialogHeader>
                                <DialogTitle>Digite o código</DialogTitle>
                                <DialogDescription>
                                    Enviamos um código de 6 dígitos para o seu e-mail. Ele expira em{' '}
                                    {situacao.minutos_expiracao_codigo} minutos.
                                </DialogDescription>
                            </DialogHeader>

                            <div className="space-y-3">
                                <Input
                                    value={codigo}
                                    onChange={(e) => setCodigo(e.target.value.replace(/\D/g, '').slice(0, 6))}
                                    inputMode="numeric"
                                    autoComplete="one-time-code"
                                    placeholder="000000"
                                    className="text-center font-mono text-2xl tracking-[0.5em]"
                                />
                                <p className="text-xs text-muted-foreground">
                                    Ao confirmar, a exclusão acontece na hora e não pode ser desfeita.
                                </p>
                            </div>

                            <DialogFooter>
                                <Button variant="outline" onClick={() => setEtapa('aviso')} disabled={enviando}>
                                    Voltar
                                </Button>
                                <Button
                                    variant="destructive"
                                    onClick={confirmar}
                                    disabled={enviando || codigo.length !== 6}
                                >
                                    {enviando && <Loader2 size={15} className="mr-2 animate-spin" />}
                                    Excluir definitivamente
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
};

export default ExcluirContaCard;
