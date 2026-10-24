import React, { useState, useEffect } from 'react';
import { Bot, Save, TestTube, Loader2, Plus, Trash2, Eye, EyeOff, CheckCircle } from 'lucide-react';
import { aiConfigService } from '../services/api';
import { useToast } from '../components/ToastProvider';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Card, CardContent } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogDescription } from '../../components/ui/dialog';
import { PageHeader } from '../../components/shell/PageHeader';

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

const AiConfigPage: React.FC = () => {
    const toast = useToast();
    const [loading, setLoading] = useState(true);
    const [configs, setConfigs] = useState<AiConfigItem[]>([]);
    const [editingId, setEditingId] = useState<number | null>(null);
    const [showForm, setShowForm] = useState(false);
    const [saving, setSaving] = useState(false);
    const [testingId, setTestingId] = useState<number | null>(null);
    const [deleteId, setDeleteId] = useState<number | null>(null);

    const [form, setForm] = useState({
        provider: 'openai' as 'openai',
        model: 'gpt-4o',
        api_key: '',
        api_url: '',
        ativo: true,
        max_tokens: '4096',
        temperature: '0.7',
    });
    const [showApiKey, setShowApiKey] = useState(false);

    const load = async () => {
        try {
            const r = await aiConfigService.list();
            setConfigs(r.data);
        } catch (e) {
            toast.error('Erro', 'Não foi possível carregar configurações');
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => { load(); }, []);

    const reset = () => {
        setForm({
            provider: 'openai',
            model: 'gpt-4o',
            api_key: '',
            api_url: '',
            ativo: true,
            max_tokens: '4096',
            temperature: '0.7',
        });
        setShowApiKey(false);
        setEditingId(null);
    };

    const openNew = () => { reset(); setShowForm(true); };

    const openEdit = (c: AiConfigItem) => {
        setEditingId(c.id);
        setForm({
            provider: 'openai',
            model: c.model,
            api_key: '',
            api_url: c.api_url || '',
            ativo: c.ativo,
            max_tokens: String(c.max_tokens || 4096),
            temperature: String(c.temperature ?? 0.7),
        });
        setShowApiKey(false);
        setShowForm(true);
    };

    const handleSave = async () => {
        if (!form.model.trim()) { toast.error('Erro', 'Informe o modelo'); return; }
        if (!editingId && !form.api_key.trim()) { toast.error('Erro', 'Informe a API Key'); return; }

        setSaving(true);
        try {
            const body: any = {
                provider: form.provider,
                model: form.model,
                ativo: form.ativo,
                max_tokens: parseInt(form.max_tokens) || 4096,
                temperature: parseFloat(form.temperature) || 0.7,
            };
            if (form.api_key.trim()) body.api_key = form.api_key;
            if (form.api_url.trim()) body.api_url = form.api_url;

            if (editingId) {
                await aiConfigService.update(editingId, body);
                toast.success('Atualizada', 'Configuração de IA atualizada');
            } else {
                await aiConfigService.create(body);
                toast.success('Criada', 'Configuração de IA criada');
            }
            setShowForm(false);
            reset();
            load();
        } catch (error: any) {
            const msg = error.response?.data?.message
                || (error.response?.data?.errors && Object.values(error.response.data.errors).flat().join(' '))
                || 'Erro ao salvar configuração';
            toast.error('Erro', msg);
        } finally {
            setSaving(false);
        }
    };

    const handleDelete = async () => {
        if (!deleteId) return;
        try {
            await aiConfigService.delete(deleteId);
            toast.success('Removida', 'Configuração removida');
            load();
        } catch (error: any) {
            toast.error('Erro', error.response?.data?.message || 'Erro ao remover');
        }
        setDeleteId(null);
    };

    const handleTest = async (id: number) => {
        setTestingId(id);
        try {
            const r = await aiConfigService.testar(id);
            if (r.data.success) {
                toast.success('Conectado', r.data.message || 'IA respondeu OK');
            } else {
                toast.error('Falhou', r.data.message || 'Não foi possível testar');
            }
        } catch (error: any) {
            toast.error('Falhou', error.response?.data?.message || 'Erro ao testar conexão');
        } finally {
            setTestingId(null);
        }
    };

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    if (showForm) {
        return (
            <div className="space-y-6">
                {/* Header do form */}
                <PageHeader
                    level="section"
                    onBack={() => { setShowForm(false); reset(); }}
                    title={editingId ? 'Editar Configuração' : 'Nova Configuração'}
                    description="Chave de IA usada pelo admin (geração e análise de modelos)"
                />

                {/* Form inline */}
                <Card className="shadow-none">
                    <CardContent className="p-8">
                        <form onSubmit={(e) => { e.preventDefault(); handleSave(); }} className="space-y-6">
                            <div className="grid grid-cols-1 gap-6 md:grid-cols-2">
                                <div className="space-y-2">
                                    <Label>Provider</Label>
                                    <select
                                        value={form.provider}
                                        disabled
                                        className="h-9 w-full cursor-not-allowed rounded-md border border-input bg-muted px-3 text-sm font-medium text-muted-foreground"
                                    >
                                        <option value="openai">OpenAI</option>
                                    </select>
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="ai-model">Modelo *</Label>
                                    <Input
                                        id="ai-model"
                                        type="text"
                                        value={form.model}
                                        onChange={(e) => setForm({ ...form, model: e.target.value })}
                                        className="font-mono"
                                        placeholder="gpt-4o"
                                    />
                                    <p className="text-xs text-muted-foreground">Ex: gpt-4o, gpt-4o-mini, gpt-4-turbo</p>
                                </div>

                                <div className="space-y-2 md:col-span-2">
                                    <Label htmlFor="ai-api-key">
                                        API Key {editingId ? '(deixe vazio para manter a atual)' : '*'}
                                    </Label>
                                    <div className="relative">
                                        <Input
                                            id="ai-api-key"
                                            type={showApiKey ? 'text' : 'password'}
                                            value={form.api_key}
                                            onChange={(e) => setForm({ ...form, api_key: e.target.value })}
                                            className="pr-10 font-mono"
                                            placeholder="sk-..."
                                        />
                                        <button
                                            type="button"
                                            onClick={() => setShowApiKey(!showApiKey)}
                                            className="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                                        >
                                            {showApiKey ? <EyeOff size={16} /> : <Eye size={16} />}
                                        </button>
                                    </div>
                                </div>

                                <div className="space-y-2 md:col-span-2">
                                    <Label htmlFor="ai-api-url">API URL (opcional)</Label>
                                    <Input
                                        id="ai-api-url"
                                        type="text"
                                        value={form.api_url}
                                        onChange={(e) => setForm({ ...form, api_url: e.target.value })}
                                        className="font-mono"
                                        placeholder="https://api.openai.com/v1"
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="ai-max-tokens">Max Tokens</Label>
                                    <Input
                                        id="ai-max-tokens"
                                        type="number"
                                        value={form.max_tokens}
                                        onChange={(e) => setForm({ ...form, max_tokens: e.target.value })}
                                        min="100" max="32000"
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="ai-temperature">Temperature</Label>
                                    <Input
                                        id="ai-temperature"
                                        type="number"
                                        value={form.temperature}
                                        onChange={(e) => setForm({ ...form, temperature: e.target.value })}
                                        step="0.1" min="0" max="2"
                                    />
                                </div>

                                <div className="md:col-span-2">
                                    <label className="flex items-center gap-3 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={form.ativo}
                                            onChange={(e) => setForm({ ...form, ativo: e.target.checked })}
                                            className="size-4 rounded border border-input"
                                        />
                                        <span className="text-sm font-medium">
                                            Ativa <span className="text-xs font-normal text-muted-foreground">(desativa as outras)</span>
                                        </span>
                                    </label>
                                </div>
                            </div>

                            <div className="flex justify-end gap-3 border-t border-border pt-6">
                                <Button type="button" variant="outline" onClick={() => { setShowForm(false); reset(); }}>
                                    Cancelar
                                </Button>
                                <Button type="submit" disabled={saving}>
                                    {saving ? <Loader2 size={16} className="animate-spin" /> : <CheckCircle size={16} />}
                                    {saving ? 'Salvando...' : 'Salvar'}
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            <PageHeader
                level="section"
                title="Configurações de IA"
                description="Chave global usada pelo admin (geração e análise de modelos)"
                actions={
                    <Button onClick={openNew}>
                        <Plus size={16} /> Nova Configuração
                    </Button>
                }
            />

            <Card className="shadow-none overflow-hidden">
                <CardContent className="p-0">
                    {configs.length === 0 ? (
                        <div className="p-12 text-center">
                            <Bot size={48} className="mx-auto mb-4 text-muted-foreground/40" />
                            <p className="text-sm font-medium text-muted-foreground">Nenhuma configuração de IA cadastrada</p>
                            <p className="mt-1 text-xs text-muted-foreground">Adicione uma chave OpenAI para usar a IA na criação de modelos</p>
                        </div>
                    ) : (
                        <div className="divide-y divide-border">
                            {configs.map((c) => (
                                <div key={c.id} className="p-4 transition-colors hover:bg-muted/50 lg:p-6">
                                    <div className="flex items-center justify-between gap-4">
                                        <div className="flex min-w-0 flex-1 items-center gap-4">
                                            <div className={`flex size-11 items-center justify-center rounded-xl ${c.ativo ? 'bg-success/10 text-success' : 'bg-muted text-muted-foreground'}`}>
                                                <Bot size={20} />
                                            </div>
                                            <div className="min-w-0 flex-1">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <p className="truncate text-sm font-semibold uppercase">{c.provider}</p>
                                                    <Badge variant="outline">{c.model}</Badge>
                                                    {c.ativo ? (
                                                        <Badge variant="outline" className="border-success/30 bg-success/10 text-success">Ativa</Badge>
                                                    ) : (
                                                        <Badge variant="outline">Inativa</Badge>
                                                    )}
                                                </div>
                                                <p className="mt-1 truncate font-mono text-xs text-muted-foreground">
                                                    {c.api_key_masked || '—'}
                                                </p>
                                            </div>
                                        </div>
                                        <div className="flex items-center gap-1">
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                onClick={() => handleTest(c.id)}
                                                disabled={testingId === c.id}
                                                title="Testar conexão"
                                            >
                                                {testingId === c.id ? <Loader2 size={16} className="animate-spin" /> : <TestTube size={16} />}
                                            </Button>
                                            <Button variant="ghost" size="icon" onClick={() => openEdit(c)} title="Editar">
                                                <Save size={16} />
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                onClick={() => setDeleteId(c.id)}
                                                title="Excluir"
                                                className="text-destructive hover:bg-destructive/10 hover:text-destructive"
                                            >
                                                <Trash2 size={16} />
                                            </Button>
                                        </div>
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </CardContent>
            </Card>

            <Dialog open={deleteId !== null} onOpenChange={(open) => { if (!open) setDeleteId(null); }}>
                <DialogContent className="ds sm:max-w-sm">
                    <DialogHeader>
                        <DialogTitle>Confirmar Exclusão</DialogTitle>
                        <DialogDescription>Tem certeza que deseja excluir esta configuração?</DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleteId(null)}>Cancelar</Button>
                        <Button variant="destructive" onClick={handleDelete}>Excluir</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
};

export default AiConfigPage;
