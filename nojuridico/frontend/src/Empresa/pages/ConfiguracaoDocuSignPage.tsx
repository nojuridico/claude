import { useState, useEffect } from 'react';
import {
    Save, TestTube, CheckCircle, XCircle,
    Loader2, ExternalLink, AlertTriangle
} from 'lucide-react';
import { Card, CardContent } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Textarea } from '../../components/ui/textarea';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { Badge } from '../../components/ui/badge';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';
import { toast } from 'sonner';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface ConfigData {
    configurado: boolean;
    ambiente_producao: boolean;
    ativo: boolean;
    campos?: {
        integration_key: boolean;
        user_id: boolean;
        account_id: boolean;
        private_key: boolean;
    };
}

function FieldStatusBadge({ ok }: { ok?: boolean }) {
    return (
        <Badge
            variant="outline"
            className={cn(
                'text-[9px] font-bold uppercase tracking-wider',
                ok ? 'border-success/30 bg-success/10 text-success' : 'border-destructive/30 bg-destructive/10 text-destructive'
            )}
        >
            {ok ? 'Salvo' : 'Falta'}
        </Badge>
    );
}

function ToggleSwitch({ on, onToggle }: { on: boolean; onToggle: () => void }) {
    return (
        <button
            type="button"
            onClick={onToggle}
            className={cn('relative h-6 w-12 rounded-full transition-all', on ? 'bg-primary' : 'bg-muted')}
        >
            <div className={cn('absolute top-1 size-4 rounded-full bg-white shadow transition-all', on ? 'left-7' : 'left-1')} />
        </button>
    );
}

export default function ConfiguracaoDocuSignPage() {
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [testing, setTesting] = useState(false);
    const [config, setConfig] = useState<ConfigData>({ configurado: false, ambiente_producao: false, ativo: false });
    const [integrationKey, setIntegrationKey] = useState('');
    const [userId, setUserId] = useState('');
    const [accountId, setAccountId] = useState('');
    const [privateKey, setPrivateKey] = useState('');
    const [ambienteProducao, setAmbienteProducao] = useState(false);
    const [ativo, setAtivo] = useState(false);
    const [testResult, setTestResult] = useState<{ sucesso: boolean; mensagem: string } | null>(null);

    const getAuthHeaders = () => {
        const token = localStorage.getItem('empresa_token');
        const empresaAtivaRaw = sessionStorage.getItem('empresa_ativa');
        const empresaAtiva = empresaAtivaRaw ? JSON.parse(empresaAtivaRaw) : null;
        const headers: Record<string, string> = {
            'Authorization': `Bearer ${token}`,
            'Content-Type': 'application/json',
        };
        if (empresaAtiva?.id) {
            headers['X-Empresa-Id'] = JSON.stringify({ id: empresaAtiva.id });
        }
        return headers;
    };

    const fetchConfig = async () => {
        try {
            const res = await fetch(`${API_URL}/empresa/docusign/config`, { headers: getAuthHeaders() });
            if (res.ok) {
                const data = await res.json();
                setConfig(data);
                setAmbienteProducao(data.ambiente_producao);
                setAtivo(data.ativo);
            }
        } catch (error) {
            console.error('Erro ao carregar config:', error);
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => { fetchConfig(); }, []);

    const handleSave = async () => {
        setSaving(true);
        setTestResult(null);
        try {
            const body: Record<string, unknown> = {
                ambiente_producao: ambienteProducao,
                ativo: ativo,
            };
            if (integrationKey) body.integration_key = integrationKey;
            if (userId) body.user_id = userId;
            if (accountId) body.account_id = accountId;
            if (privateKey) body.private_key = privateKey;

            const res = await fetch(`${API_URL}/empresa/docusign/config`, {
                method: 'POST',
                headers: getAuthHeaders(),
                body: JSON.stringify(body),
            });

            const data = await res.json().catch(() => ({}));

            if (res.ok) {
                setConfig(data);
                setIntegrationKey('');
                setUserId('');
                setAccountId('');
                setPrivateKey('');
                toast.success(data.message || 'Configuração DocuSign salva com sucesso!');
            } else {
                const erros = data.errors ? Object.values(data.errors).flat().join(' ') : '';
                toast.error(erros || data.message || `Erro ao salvar (HTTP ${res.status})`);
            }
        } catch {
            toast.error('Erro de conexão. Verifique sua internet e o backend.');
        } finally {
            setSaving(false);
        }
    };

    const handleTest = async () => {
        setTesting(true);
        setTestResult(null);
        try {
            const res = await fetch(`${API_URL}/empresa/docusign/testar`, {
                method: 'POST',
                headers: getAuthHeaders(),
            });
            const data = await res.json();
            setTestResult(data);
        } catch {
            setTestResult({ sucesso: false, mensagem: 'Erro de conexão' });
        } finally {
            setTesting(false);
        }
    };

    if (loading) {
        return (
            <div className="flex min-h-[60vh] items-center justify-center">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    const placeholderPara = (field: 'integration_key' | 'user_id' | 'account_id' | 'private_key', vazio: string) => {
        return config.campos?.[field] ? '••••••••••••••••' : vazio;
    };

    return (
        <div className="space-y-6">
            <PageHeader
                eyebrow="Integração"
                title="DocuSign"
                description="Configure a autenticação JWT do DocuSign para enviar envelopes"
            />

            <Card className="shadow-none">
                <CardContent className="space-y-6 p-8">
                    <div className="flex items-center gap-3 rounded-xl bg-muted p-4">
                        <span className={cn('size-2.5 rounded-full', config.configurado && config.ativo ? 'bg-success animate-pulse' : 'bg-muted-foreground/30')} />
                        <span className="text-sm font-semibold text-foreground">
                            {config.configurado && config.ativo ? 'Integração Ativa' : config.configurado ? 'Configurado (Inativo)' : 'Não Configurado'}
                        </span>
                    </div>

                    <div className="space-y-2">
                        <div className="flex items-center gap-2">
                            <Label htmlFor="integration-key">Integration Key (Client ID)</Label>
                            {config.campos && <FieldStatusBadge ok={config.campos.integration_key} />}
                        </div>
                        <Input
                            id="integration-key"
                            type="password"
                            value={integrationKey}
                            onChange={(e) => setIntegrationKey(e.target.value)}
                            placeholder={placeholderPara('integration_key', 'Ex: 12345678-abcd-...')}
                        />
                    </div>

                    <div className="space-y-2">
                        <div className="flex items-center gap-2">
                            <Label htmlFor="user-id">API Username (User ID GUID)</Label>
                            {config.campos && <FieldStatusBadge ok={config.campos.user_id} />}
                        </div>
                        <Input
                            id="user-id"
                            type="password"
                            value={userId}
                            onChange={(e) => setUserId(e.target.value)}
                            placeholder={placeholderPara('user_id', 'GUID do usuário API')}
                        />
                    </div>

                    <div className="space-y-2">
                        <div className="flex items-center gap-2">
                            <Label htmlFor="account-id">API Account ID</Label>
                            {config.campos && <FieldStatusBadge ok={config.campos.account_id} />}
                        </div>
                        <Input
                            id="account-id"
                            type="password"
                            value={accountId}
                            onChange={(e) => setAccountId(e.target.value)}
                            placeholder={placeholderPara('account_id', 'Ex: 12345678-abcd-...')}
                        />
                    </div>

                    <div className="space-y-2">
                        <div className="flex items-center gap-2">
                            <Label htmlFor="private-key">RSA Private Key</Label>
                            {config.campos && <FieldStatusBadge ok={config.campos.private_key} />}
                        </div>
                        <Textarea
                            id="private-key"
                            value={privateKey}
                            onChange={(e) => setPrivateKey(e.target.value)}
                            placeholder={placeholderPara('private_key', '-----BEGIN RSA PRIVATE KEY-----\n...\n-----END RSA PRIVATE KEY-----')}
                            rows={6}
                            className="font-mono text-xs"
                        />
                        <p className="text-xs text-muted-foreground">
                            {config.campos?.private_key ? 'Chave já salva — deixe em branco para manter a atual.' : 'Cole a chave privada gerada em Apps & Keys do DocuSign Admin (com BEGIN/END).'}
                        </p>
                    </div>

                    <div className="flex items-center justify-between rounded-xl bg-muted p-4">
                        <div>
                            <p className="text-sm font-semibold">Ambiente de Produção</p>
                            <p className="text-xs text-muted-foreground">{ambienteProducao ? 'Conta DocuSign de produção' : 'Demo (account-d.docusign.com)'}</p>
                        </div>
                        <ToggleSwitch on={ambienteProducao} onToggle={() => setAmbienteProducao(!ambienteProducao)} />
                    </div>

                    <div className="flex items-center justify-between rounded-xl bg-muted p-4">
                        <div>
                            <p className="text-sm font-semibold">Integração Ativa</p>
                            <p className="text-xs text-muted-foreground">{ativo ? 'Disponível como provedor de assinatura' : 'Desativada'}</p>
                        </div>
                        <ToggleSwitch on={ativo} onToggle={() => setAtivo(!ativo)} />
                    </div>

                    {ambienteProducao && (
                        <Alert className="border-warning/30 bg-warning/10 text-warning [&>svg]:text-warning">
                            <AlertTriangle />
                            <AlertDescription className="text-warning">
                                <strong>Atenção:</strong> Em produção o DocuSign envia envelopes reais e consome créditos.
                            </AlertDescription>
                        </Alert>
                    )}

                    {testResult && (
                        <Alert
                            variant={testResult.sucesso ? 'default' : 'destructive'}
                            className={testResult.sucesso ? 'border-success/30 bg-success/10 text-success [&>svg]:text-success' : undefined}
                        >
                            {testResult.sucesso ? <CheckCircle /> : <XCircle />}
                            <AlertDescription className={testResult.sucesso ? 'text-success' : undefined}>{testResult.mensagem}</AlertDescription>
                        </Alert>
                    )}

                    <div className="flex gap-3 pt-2">
                        <Button variant="outline" className="flex-1" onClick={handleTest} disabled={testing || !config.configurado}>
                            {testing ? <Loader2 size={16} className="animate-spin" /> : <TestTube size={16} />}
                            Testar Conexão
                        </Button>
                        <Button className="flex-1" onClick={handleSave} disabled={saving}>
                            {saving ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                            Salvar
                        </Button>
                    </div>
                </CardContent>
            </Card>

            <div className="max-w-2xl">
                <a
                    href="https://developers.docusign.com/platform/auth/jwt/"
                    target="_blank"
                    rel="noopener noreferrer"
                    className="flex items-center gap-2 text-sm font-semibold text-primary hover:text-primary/80"
                >
                    <ExternalLink size={16} />
                    Como gerar credenciais JWT no DocuSign
                </a>
            </div>
        </div>
    );
}
