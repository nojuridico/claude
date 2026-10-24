import { useState, useEffect } from 'react';
import { toast } from 'sonner';
import {
    Bot, Save, TestTube,
    Loader2, Plus, Trash2, Settings, Eye, EyeOff, Wallet, KeyRound
} from 'lucide-react';
import { Card, CardContent } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { Badge } from '../../components/ui/badge';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface AiConfigItem {
    id: number;
    provider: 'openai' | string;
    model: string;
    api_key_masked: string | null;
    api_url: string | null;
    ativo: boolean;
    max_tokens: number | null;
    temperature: number | null;
}

type IaOrigem = 'propria' | 'plataforma';

interface OrigemIa {
    ia_origem: IaOrigem;
    tem_chave_propria_ativa: boolean;
}

const SELECT_CLASSNAME = 'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none transition-[color,box-shadow] focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 md:text-sm';

export default function AiConfigPage() {
    const [loading, setLoading] = useState(true);
    const [configs, setConfigs] = useState<AiConfigItem[]>([]);
    const [editingId, setEditingId] = useState<number | null>(null);
    const [showForm, setShowForm] = useState(false);
    const [saving, setSaving] = useState(false);
    const [testingId, setTestingId] = useState<number | null>(null);
    const [origem, setOrigem] = useState<OrigemIa | null>(null);
    const [trocandoOrigem, setTrocandoOrigem] = useState(false);

    // Form state
    const [formProvider, setFormProvider] = useState<'openai'>('openai');
    const [formModel, setFormModel] = useState('');
    const [formApiKey, setFormApiKey] = useState('');
    const [formApiUrl, setFormApiUrl] = useState('');
    const [formAtivo, setFormAtivo] = useState(false);
    const [formMaxTokens, setFormMaxTokens] = useState<string>('4096');
    const [formTemperature, setFormTemperature] = useState<string>('0.7');
    const [showApiKey, setShowApiKey] = useState(false);

    const getAuthHeaders = (): Record<string, string> => {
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

    const fetchOrigem = async () => {
        try {
            const res = await fetch(`${API_URL}/empresa/ia/origem`, { headers: getAuthHeaders() });
            if (res.ok) setOrigem(await res.json());
        } catch (error) {
            console.error('Erro ao carregar a origem da IA:', error);
        }
    };

    const fetchConfigs = async () => {
        try {
            const res = await fetch(`${API_URL}/empresa/ai-configs`, { headers: getAuthHeaders() });
            if (res.ok) {
                const data = await res.json();
                setConfigs(data);
            }
            await fetchOrigem();
        } catch (error) {
            console.error('Erro ao carregar configs:', error);
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => { fetchConfigs(); }, []);

    /**
     * A escolha do modelo hibrido. O backend recusa `propria` sem chave ativa
     * (codigo `sem_chave_propria`) — a IA da empresa pararia no clique
     * seguinte, entao a recusa e a explicacao vem de la.
     */
    const trocarOrigem = async (novaOrigem: IaOrigem) => {
        if (!origem || origem.ia_origem === novaOrigem) return;
        setTrocandoOrigem(true);
        try {
            const res = await fetch(`${API_URL}/empresa/ia/origem`, {
                method: 'PUT',
                headers: getAuthHeaders(),
                body: JSON.stringify({ ia_origem: novaOrigem }),
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok) {
                setOrigem(data);
                toast.success(novaOrigem === 'propria'
                    ? 'A partir de agora a IA usa a chave da sua empresa. A NoJurídico não cobra créditos por ela.'
                    : 'A partir de agora a IA usa a chave da NoJurídico e consome os créditos do seu plano.');
            } else {
                toast.error(data.message || `Não foi possível trocar (HTTP ${res.status})`);
            }
        } catch (error) {
            toast.error('Erro de conexão ao trocar a origem da IA.');
        } finally {
            setTrocandoOrigem(false);
        }
    };

    const resetForm = () => {
        setFormProvider('openai');
        setFormModel('');
        setFormApiKey('');
        setFormApiUrl('');
        setFormAtivo(false);
        setFormMaxTokens('4096');
        setFormTemperature('0.7');
        setShowApiKey(false);
        setEditingId(null);
    };

    const openNew = () => {
        resetForm();
        setShowForm(true);
    };

    const openEdit = (config: AiConfigItem) => {
        if (config.provider !== 'openai') {
            toast.error('Gemini está desativado. Use OpenAI.');
            return;
        }

        setEditingId(config.id);
        setFormProvider('openai');
        setFormModel(config.model);
        setFormApiKey('');
        setFormApiUrl(config.api_url || '');
        setFormAtivo(config.ativo);
        setFormMaxTokens(config.max_tokens?.toString() || '4096');
        setFormTemperature(config.temperature?.toString() || '0.7');
        setShowApiKey(false);
        setShowForm(true);
    };

    const handleSave = async () => {
        if (!formModel.trim()) { toast.error('Informe o modelo'); return; }
        if (!editingId && !formApiKey.trim()) { toast.error('Informe a API Key'); return; }

        setSaving(true);
        try {
            const body: Record<string, unknown> = {
                provider: formProvider,
                model: formModel,
                ativo: formAtivo,
                max_tokens: parseInt(formMaxTokens) || 4096,
                temperature: parseFloat(formTemperature) || 0.7,
            };
            if (formApiKey.trim()) body.api_key = formApiKey;
            if (formApiUrl.trim()) body.api_url = formApiUrl;

            const url = editingId
                ? `${API_URL}/empresa/ai-configs/${editingId}`
                : `${API_URL}/empresa/ai-configs`;
            const method = editingId ? 'PUT' : 'POST';

            const res = await fetch(url, {
                method,
                headers: getAuthHeaders(),
                body: JSON.stringify(body),
            });

            const data = await res.json().catch(() => ({}));

            if (res.ok) {
                toast.success(editingId ? 'Configuração de IA atualizada!' : 'Configuração de IA criada!');
                setShowForm(false);
                resetForm();
                fetchConfigs();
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

    const handleDelete = async (id: number) => {
        if (!confirm('Remover esta configuração de IA?')) return;
        try {
            const res = await fetch(`${API_URL}/empresa/ai-configs/${id}`, {
                method: 'DELETE',
                headers: getAuthHeaders(),
            });
            if (res.ok) {
                toast.success('Configuração removida');
                fetchConfigs();
            }
        } catch (error) {
            toast.error('Erro ao remover');
        }
    };

    const handleTest = async (id: number) => {
        setTestingId(id);
        try {
            const res = await fetch(`${API_URL}/empresa/ai-configs/${id}/testar`, {
                method: 'POST',
                headers: getAuthHeaders(),
            });
            const data = await res.json();
            if (data.success) {
                toast.success(data.message);
            } else {
                toast.error(data.message);
            }
        } catch (error) {
            toast.error('Erro ao testar conexão');
        } finally {
            setTestingId(null);
        }
    };

    const modelsForProvider = ['gpt-4o', 'gpt-4o-mini', 'gpt-4-turbo', 'gpt-3.5-turbo'];
    const openAiConfigs = configs.filter(config => config.provider === 'openai');
    const unsupportedConfigsCount = configs.length - openAiConfigs.length;

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    return (
        <div className="space-y-6">
            <PageHeader
                title="Configuração de IA"
                description="Escolha quem paga a IA e gerencie a chave da sua empresa"
                actions={
                    <Button onClick={openNew}>
                        <Plus size={18} />
                        Novo Provedor
                    </Button>
                }
            />

            {/* A escolha do modelo hibrido, em primeiro lugar na tela: e ela
                que decide se a empresa gasta credito da NoJuridico ou paga a
                OpenAI direto. */}
            {origem && (
                <Card className="shadow-none">
                    <CardContent className="space-y-4 p-6">
                        <div>
                            <h2 className="text-lg font-semibold">Quem paga a IA</h2>
                            <p className="text-sm text-muted-foreground">
                                Vale para todas as ações de IA da empresa e passa a valer na próxima ação.
                            </p>
                        </div>

                        <div className="grid gap-3 md:grid-cols-2">
                            <button
                                type="button"
                                onClick={() => trocarOrigem('plataforma')}
                                disabled={trocandoOrigem}
                                className={cn(
                                    'rounded-xl border p-4 text-left transition disabled:opacity-60',
                                    origem.ia_origem === 'plataforma' ? 'border-primary bg-primary/5' : 'border-border hover:border-primary/40',
                                )}
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <span className="flex items-center gap-2 font-semibold">
                                        <Wallet size={18} /> Créditos da NoJurídico
                                    </span>
                                    {origem.ia_origem === 'plataforma' && (
                                        <Badge className="border-transparent bg-success text-success-foreground">EM USO</Badge>
                                    )}
                                </div>
                                <p className="mt-2 text-sm text-muted-foreground">
                                    A NoJurídico fornece a chave e cada ação desconta créditos do seu plano.
                                    Quando os créditos acabam, a IA para até renovar o ciclo ou comprar um pacote.
                                </p>
                            </button>

                            <button
                                type="button"
                                onClick={() => trocarOrigem('propria')}
                                disabled={trocandoOrigem}
                                className={cn(
                                    'rounded-xl border p-4 text-left transition disabled:opacity-60',
                                    origem.ia_origem === 'propria' ? 'border-primary bg-primary/5' : 'border-border hover:border-primary/40',
                                )}
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <span className="flex items-center gap-2 font-semibold">
                                        <KeyRound size={18} /> Chave da minha empresa
                                    </span>
                                    {origem.ia_origem === 'propria' && (
                                        <Badge className="border-transparent bg-success text-success-foreground">EM USO</Badge>
                                    )}
                                </div>
                                <p className="mt-2 text-sm text-muted-foreground">
                                    Usando sua chave, a NoJurídico não cobra créditos — você paga direto à OpenAI.
                                    A IA não para por falta de crédito, e o uso continua aparecendo no painel de consumo.
                                </p>
                            </button>
                        </div>

                        {!origem.tem_chave_propria_ativa && (
                            <Alert>
                                <AlertDescription>
                                    Para usar a chave da sua empresa, cadastre-a abaixo e deixe-a <strong>ativa</strong>.
                                </AlertDescription>
                            </Alert>
                        )}

                        {origem.ia_origem === 'propria' && (
                            <Alert>
                                <AlertDescription>
                                    Remover ou desativar a chave abaixo deixa a IA da empresa parada — volte para
                                    os créditos da NoJurídico antes, se for esse o caso.
                                </AlertDescription>
                            </Alert>
                        )}
                    </CardContent>
                </Card>
            )}

            {unsupportedConfigsCount > 0 && (
                <Alert className="border-warning/30 bg-warning/10 text-warning [&>svg]:text-warning">
                    <AlertDescription className="text-warning">
                        {unsupportedConfigsCount} configuração(ões) legada(s) de Gemini detectada(s). O sistema aceita apenas OpenAI.
                    </AlertDescription>
                </Alert>
            )}

            {showForm && (
                <Card className="shadow-none">
                    <CardContent className="space-y-5 p-6">
                        <h2 className="text-lg font-semibold">
                            {editingId ? 'Editar Provedor' : 'Novo Provedor de IA'}
                        </h2>

                        <div className="grid grid-cols-1 gap-5 md:grid-cols-2">
                            <div className="space-y-2">
                                <Label>Provedor</Label>
                                <div className="flex items-center gap-2 rounded-md border border-success/30 bg-success/10 px-4 py-2.5 text-sm font-semibold text-success">
                                    <Bot size={18} /> OpenAI
                                </div>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="ai-model">Modelo</Label>
                                <select
                                    id="ai-model"
                                    value={formModel}
                                    onChange={e => setFormModel(e.target.value)}
                                    className={SELECT_CLASSNAME}
                                >
                                    <option value="">Selecione o modelo</option>
                                    {modelsForProvider.map(m => (
                                        <option key={m} value={m}>{m}</option>
                                    ))}
                                </select>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="ai-api-key">
                                    API Key {editingId && <span className="font-normal text-muted-foreground">(deixe vazio para manter)</span>}
                                </Label>
                                <div className="relative">
                                    <Input
                                        id="ai-api-key"
                                        type={showApiKey ? 'text' : 'password'}
                                        value={formApiKey}
                                        onChange={e => setFormApiKey(e.target.value)}
                                        placeholder={editingId ? '••••••••' : 'Cole sua API key aqui'}
                                        className="pr-10 font-mono"
                                    />
                                    <button
                                        type="button"
                                        onClick={() => setShowApiKey(!showApiKey)}
                                        className="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                                    >
                                        {showApiKey ? <EyeOff size={18} /> : <Eye size={18} />}
                                    </button>
                                </div>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="ai-api-url">
                                    URL Personalizada <span className="font-normal text-muted-foreground">(opcional)</span>
                                </Label>
                                <Input
                                    id="ai-api-url"
                                    type="text"
                                    value={formApiUrl}
                                    onChange={e => setFormApiUrl(e.target.value)}
                                    placeholder="Deixe vazio para usar a URL padrão"
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="ai-max-tokens">Max Tokens</Label>
                                <Input
                                    id="ai-max-tokens"
                                    type="number"
                                    value={formMaxTokens}
                                    onChange={e => setFormMaxTokens(e.target.value)}
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="ai-temperature">Temperature</Label>
                                <Input
                                    id="ai-temperature"
                                    type="number"
                                    step="0.1"
                                    min="0"
                                    max="2"
                                    value={formTemperature}
                                    onChange={e => setFormTemperature(e.target.value)}
                                />
                            </div>
                        </div>

                        <label className="flex items-center gap-3">
                            <input
                                type="checkbox"
                                checked={formAtivo}
                                onChange={e => setFormAtivo(e.target.checked)}
                                className="size-4 rounded border-input"
                            />
                            <span className="text-sm font-medium">Provedor ativo (apenas um por vez)</span>
                        </label>

                        <div className="flex items-center gap-3 pt-1">
                            <Button onClick={handleSave} disabled={saving}>
                                {saving ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                                {editingId ? 'Atualizar' : 'Salvar'}
                            </Button>
                            <Button variant="outline" onClick={() => { setShowForm(false); resetForm(); }}>
                                Cancelar
                            </Button>
                        </div>
                    </CardContent>
                </Card>
            )}

            <div className="space-y-3">
                {openAiConfigs.length === 0 && !showForm && (
                    <Card className="shadow-none">
                        <CardContent className="py-16 text-center">
                            <Bot size={48} className="mx-auto mb-4 text-muted-foreground/40" />
                            <p className="font-medium text-muted-foreground">Nenhum provedor de IA configurado</p>
                            <p className="mt-1 text-sm text-muted-foreground">Clique em "Novo Provedor" para começar</p>
                        </CardContent>
                    </Card>
                )}

                {openAiConfigs.map(config => (
                    <Card key={config.id} className={cn('shadow-none', config.ativo && 'border-success/40')}>
                        <CardContent className="p-5">
                            <div className="flex items-center justify-between">
                                <div className="flex items-center gap-4">
                                    <div className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-muted text-foreground">
                                        <Bot size={22} />
                                    </div>
                                    <div>
                                        <div className="flex items-center gap-2">
                                            <h3 className="font-semibold">{config.model}</h3>
                                            {config.ativo && (
                                                <Badge className="border-transparent bg-success text-success-foreground">ATIVO</Badge>
                                            )}
                                        </div>
                                        <p className="text-sm capitalize text-muted-foreground">{config.provider}</p>
                                    </div>
                                </div>

                                <div className="flex items-center gap-2">
                                    <span className="mr-2 font-mono text-xs text-muted-foreground">{config.api_key_masked || '—'}</span>

                                    <Button variant="outline" size="sm" onClick={() => handleTest(config.id)} disabled={testingId === config.id} title="Testar conexão">
                                        {testingId === config.id ? <Loader2 size={14} className="animate-spin" /> : <TestTube size={14} />}
                                        Testar
                                    </Button>

                                    <Button variant="outline" size="sm" onClick={() => openEdit(config)}>
                                        <Settings size={14} /> Editar
                                    </Button>

                                    <Button variant="ghost" size="icon" onClick={() => handleDelete(config.id)} title="Remover" className="text-destructive hover:bg-destructive/10 hover:text-destructive">
                                        <Trash2 size={16} />
                                    </Button>
                                </div>
                            </div>

                            <div className="mt-3 flex items-center gap-6 border-t border-border pt-3">
                                <span className="text-xs text-muted-foreground">
                                    Max Tokens: <span className="font-medium text-foreground">{config.max_tokens || 4096}</span>
                                </span>
                                <span className="text-xs text-muted-foreground">
                                    Temperature: <span className="font-medium text-foreground">{config.temperature ?? 0.7}</span>
                                </span>
                                {config.api_url && (
                                    <span className="text-xs text-muted-foreground">
                                        URL: <span className="font-medium text-foreground">{config.api_url}</span>
                                    </span>
                                )}
                            </div>
                        </CardContent>
                    </Card>
                ))}
            </div>
        </div>
    );
}
