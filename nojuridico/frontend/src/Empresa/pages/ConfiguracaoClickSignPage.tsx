import { useState, useEffect } from 'react';
import {
    Save, TestTube, CheckCircle, XCircle,
    Loader2, ExternalLink, AlertTriangle
} from 'lucide-react';
import { toast } from 'sonner';
import { Card, CardContent } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface ConfigData {
    configurado: boolean;
    ambiente_producao: boolean;
    ativo: boolean;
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

export default function ConfiguracaoClickSignPage() {
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [testing, setTesting] = useState(false);
    const [config, setConfig] = useState<ConfigData>({ configurado: false, ambiente_producao: false, ativo: false });
    const [accessToken, setAccessToken] = useState('');
    const [ambienteProducao, setAmbienteProducao] = useState(false);
    const [ativo, setAtivo] = useState(false);
    const [testResult, setTestResult] = useState<{ sucesso: boolean; mensagem: string } | null>(null);

    const getAuthHeaders = () => {
        const token = localStorage.getItem('empresa_token');
        const empresaAtiva = sessionStorage.getItem('empresa_ativa');
        return {
            'Authorization': `Bearer ${token}`,
            'Content-Type': 'application/json',
            ...(empresaAtiva ? { 'X-Empresa-Id': empresaAtiva } : {}),
        };
    };

    const fetchConfig = async () => {
        try {
            const res = await fetch(`${API_URL}/empresa/clicksign/config`, { headers: getAuthHeaders() });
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

    useEffect(() => {
        fetchConfig();
    }, []);

    const handleSave = async () => {
        setSaving(true);
        setTestResult(null);
        try {
            const res = await fetch(`${API_URL}/empresa/clicksign/config`, {
                method: 'POST',
                headers: getAuthHeaders(),
                body: JSON.stringify({
                    access_token: accessToken || undefined,
                    ambiente_producao: ambienteProducao,
                    ativo: ativo,
                }),
            });

            const data = await res.json().catch(() => ({}));

            if (res.ok) {
                setConfig(data);
                setAccessToken(''); // Limpar campo após salvar
                toast.success(data.message || 'Configuração ClickSign salva com sucesso!');
            } else {
                const erros = data.errors ? Object.values(data.errors).flat().join(' ') : '';
                toast.error(erros || data.message || `Erro ao salvar (HTTP ${res.status})`);
            }
        } catch (error) {
            toast.error('Erro de conexão. Verifique sua internet e o backend.');
        } finally {
            setSaving(false);
        }
    };

    const handleTest = async () => {
        setTesting(true);
        setTestResult(null);
        try {
            const res = await fetch(`${API_URL}/empresa/clicksign/testar`, {
                method: 'POST',
                headers: getAuthHeaders(),
            });

            const data = await res.json();
            setTestResult(data);
        } catch (error) {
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

    return (
        <div className="space-y-6">
            <PageHeader
                eyebrow="Integração"
                title="ClickSign"
                description="Configure a integração para assinaturas digitais"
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
                        <Label htmlFor="access-token">Access Token</Label>
                        <Input
                            id="access-token"
                            type="password"
                            value={accessToken}
                            onChange={(e) => setAccessToken(e.target.value)}
                            placeholder={config.configurado ? '••••••••••••••••' : 'Cole seu Access Token aqui'}
                        />
                        <p className="text-xs text-muted-foreground">
                            {config.configurado ? 'Token já configurado. Deixe em branco para manter o atual.' : 'Obtenha seu token em app.clicksign.com'}
                        </p>
                    </div>

                    <div className="flex items-center justify-between rounded-xl bg-muted p-4">
                        <div>
                            <p className="text-sm font-semibold">Ambiente de Produção</p>
                            <p className="text-xs text-muted-foreground">
                                {ambienteProducao ? 'Usando API de produção (real)' : 'Usando Sandbox (testes)'}
                            </p>
                        </div>
                        <ToggleSwitch on={ambienteProducao} onToggle={() => setAmbienteProducao(!ambienteProducao)} />
                    </div>

                    <div className="flex items-center justify-between rounded-xl bg-muted p-4">
                        <div>
                            <p className="text-sm font-semibold">Integração Ativa</p>
                            <p className="text-xs text-muted-foreground">
                                {ativo ? 'Assinaturas digitais habilitadas' : 'Integração desativada'}
                            </p>
                        </div>
                        <ToggleSwitch on={ativo} onToggle={() => setAtivo(!ativo)} />
                    </div>

                    {ambienteProducao && (
                        <Alert className="border-warning/30 bg-warning/10 text-warning [&>svg]:text-warning">
                            <AlertTriangle />
                            <AlertDescription className="text-warning">
                                <strong>Atenção:</strong> O ambiente de produção envia notificações reais e consome créditos da sua conta ClickSign.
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
                    href="https://developers.clicksign.com/docs/primeiros-passos"
                    target="_blank"
                    rel="noopener noreferrer"
                    className="flex items-center gap-2 text-sm font-semibold text-primary hover:text-primary/80"
                >
                    <ExternalLink size={16} />
                    Documentação da API ClickSign
                </a>
            </div>
        </div>
    );
}
