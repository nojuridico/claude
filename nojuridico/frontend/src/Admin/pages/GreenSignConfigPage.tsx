import React, { useState, useEffect } from 'react';
import { Save, TestTube, Loader2, CheckCircle, XCircle, AlertTriangle, ExternalLink, Search, Building2 } from 'lucide-react';
import { greenSignConfigService } from '../services/api';
import { useToast } from '../components/ToastProvider';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Card, CardContent } from '../../components/ui/card';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface EmpresaItem {
    id: number;
    razao_social: string;
    nome_fantasia: string | null;
    cnpj: string | null;
    greensign_configurado: boolean;
    greensign_ativo: boolean;
}

interface ConfigData {
    configurado: boolean;
    user_id?: string;
    email_remetente?: string;
    nome_remetente?: string;
    ambiente_producao: boolean;
    ativo: boolean;
}

const GreenSignConfigPage: React.FC = () => {
    const toast = useToast();
    const [search, setSearch] = useState('');
    const [empresas, setEmpresas] = useState<EmpresaItem[]>([]);
    const [loadingLista, setLoadingLista] = useState(true);

    const [empresaSelecionada, setEmpresaSelecionada] = useState<EmpresaItem | null>(null);
    const [loadingForm, setLoadingForm] = useState(false);
    const [saving, setSaving] = useState(false);
    const [testing, setTesting] = useState(false);
    const [config, setConfig] = useState<ConfigData>({ configurado: false, ambiente_producao: false, ativo: false });
    const [clientId, setClientId] = useState('');
    const [clientSecret, setClientSecret] = useState('');
    const [userId, setUserId] = useState('');
    const [emailRemetente, setEmailRemetente] = useState('');
    const [nomeRemetente, setNomeRemetente] = useState('');
    const [ambienteProducao, setAmbienteProducao] = useState(false);
    const [ativo, setAtivo] = useState(false);
    const [testResult, setTestResult] = useState<{ sucesso: boolean; mensagem: string } | null>(null);

    const carregarEmpresas = async (termo: string) => {
        setLoadingLista(true);
        try {
            const res = await greenSignConfigService.listEmpresas({ search: termo || undefined });
            setEmpresas(res.data.data || []);
        } catch {
            toast.error('Erro', 'Não foi possível carregar as empresas');
        } finally {
            setLoadingLista(false);
        }
    };

    useEffect(() => {
        const t = setTimeout(() => carregarEmpresas(search), 300);
        return () => clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const abrirEmpresa = async (empresa: EmpresaItem) => {
        setEmpresaSelecionada(empresa);
        setTestResult(null);
        setClientId('');
        setClientSecret('');
        setLoadingForm(true);
        try {
            const res = await greenSignConfigService.show(empresa.id);
            const data = res.data;
            setConfig(data);
            setUserId(data.user_id || '');
            setEmailRemetente(data.email_remetente || '');
            setNomeRemetente(data.nome_remetente || '');
            setAmbienteProducao(data.ambiente_producao);
            setAtivo(data.ativo);
        } catch {
            toast.error('Erro', 'Não foi possível carregar a configuração dessa empresa');
        } finally {
            setLoadingForm(false);
        }
    };

    const handleSave = async () => {
        if (!empresaSelecionada) return;
        setSaving(true);
        setTestResult(null);
        try {
            const res = await greenSignConfigService.update(empresaSelecionada.id, {
                client_id: clientId || undefined,
                client_secret: clientSecret || undefined,
                user_id: userId,
                email_remetente: emailRemetente,
                nome_remetente: nomeRemetente,
                ambiente_producao: ambienteProducao,
                ativo: ativo,
            });
            setConfig(res.data);
            setClientId('');
            setClientSecret('');
            toast.success('Salvo', res.data.message || 'Configuração GreenSign salva com sucesso!');
            carregarEmpresas(search);
        } catch (error: any) {
            const data = error.response?.data;
            const erros = data?.errors ? Object.values(data.errors).flat().join(' ') : '';
            toast.error('Erro', erros || data?.message || 'Erro ao salvar configuração');
        } finally {
            setSaving(false);
        }
    };

    const handleTest = async () => {
        if (!empresaSelecionada) return;
        setTesting(true);
        setTestResult(null);
        try {
            const res = await greenSignConfigService.testar(empresaSelecionada.id);
            setTestResult(res.data);
        } catch {
            setTestResult({ sucesso: false, mensagem: 'Erro de conexão' });
        } finally {
            setTesting(false);
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                eyebrow="Integração"
                title="GreenSign — AR Digital"
                description="A GreenSign libera um client_id/secret por CNPJ registrado. Escolha a empresa abaixo pra cadastrar a credencial dela."
            />

            <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
                {/* Lista de empresas */}
                <Card className="h-fit shadow-none lg:col-span-1">
                    <CardContent className="p-4">
                        <div className="relative mb-3">
                            <Search size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                type="text"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Buscar por nome ou CNPJ..."
                                className="pl-9"
                            />
                        </div>
                        <div className="max-h-[520px] space-y-1 overflow-y-auto">
                            {loadingLista ? (
                                <div className="flex justify-center py-8">
                                    <Loader2 size={20} className="animate-spin text-muted-foreground" />
                                </div>
                            ) : empresas.length === 0 ? (
                                <p className="py-8 text-center text-xs text-muted-foreground">Nenhuma empresa encontrada.</p>
                            ) : (
                                empresas.map((empresa) => {
                                    const isActive = empresaSelecionada?.id === empresa.id;
                                    return (
                                        <button
                                            key={empresa.id}
                                            onClick={() => abrirEmpresa(empresa)}
                                            className={cn(
                                                'flex w-full items-center gap-3 rounded-md px-3 py-2.5 text-left transition-colors',
                                                isActive ? 'bg-primary text-primary-foreground' : 'text-foreground hover:bg-muted'
                                            )}
                                        >
                                            <Building2 size={16} className={isActive ? 'text-primary-foreground/70' : 'text-muted-foreground'} />
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate text-sm font-semibold">{empresa.nome_fantasia || empresa.razao_social}</p>
                                                <p className={cn('truncate text-[10px]', isActive ? 'text-primary-foreground/60' : 'text-muted-foreground')}>{empresa.cnpj || 'sem CNPJ'}</p>
                                            </div>
                                            <span className={cn(
                                                'size-2 shrink-0 rounded-full',
                                                empresa.greensign_configurado && empresa.greensign_ativo ? 'bg-success' : empresa.greensign_configurado ? 'bg-warning' : 'bg-muted-foreground/40'
                                            )} />
                                        </button>
                                    );
                                })
                            )}
                        </div>
                    </CardContent>
                </Card>

                {/* Formulario da empresa selecionada */}
                <div className="lg:col-span-2">
                    {!empresaSelecionada ? (
                        <Card className="flex h-full flex-col items-center justify-center p-12 text-center shadow-none">
                            <Building2 size={32} className="mb-3 text-muted-foreground/40" />
                            <p className="text-sm text-muted-foreground">Selecione uma empresa na lista pra ver ou cadastrar a credencial GreenSign dela.</p>
                        </Card>
                    ) : loadingForm ? (
                        <Card className="flex justify-center p-12 shadow-none">
                            <Loader2 size={28} className="animate-spin text-muted-foreground" />
                        </Card>
                    ) : (
                        <Card className="shadow-none">
                            <CardContent className="p-8">
                                <div className="mb-6 flex items-center justify-between">
                                    <div>
                                        <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Empresa</p>
                                        <h2 className="text-lg font-semibold">{empresaSelecionada.nome_fantasia || empresaSelecionada.razao_social}</h2>
                                        <p className="text-xs text-muted-foreground">{empresaSelecionada.cnpj}</p>
                                    </div>
                                    <div className="flex items-center gap-3 rounded-xl bg-muted px-3 py-2">
                                        <span className={cn('size-2.5 rounded-full', config.configurado && config.ativo ? 'animate-pulse bg-success' : 'bg-muted-foreground/40')} />
                                        <span className="text-xs font-semibold text-foreground">
                                            {config.configurado && config.ativo ? 'AR Digital Ativo' : config.configurado ? 'Configurado (Inativo)' : 'Não Configurado'}
                                        </span>
                                    </div>
                                </div>

                                <div className="space-y-6">
                                    <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                        <div className="space-y-2">
                                            <Label htmlFor="gs-client-id">Client ID</Label>
                                            <Input
                                                id="gs-client-id"
                                                type="password"
                                                value={clientId}
                                                onChange={(e) => setClientId(e.target.value)}
                                                placeholder={config.configurado ? '••••••••••••••••' : 'Client ID fornecido pela GreenSign'}
                                            />
                                        </div>
                                        <div className="space-y-2">
                                            <Label htmlFor="gs-client-secret">Client Secret</Label>
                                            <Input
                                                id="gs-client-secret"
                                                type="password"
                                                value={clientSecret}
                                                onChange={(e) => setClientSecret(e.target.value)}
                                                placeholder={config.configurado ? '••••••••••••••••' : 'Client Secret'}
                                            />
                                        </div>
                                    </div>
                                    <p className="-mt-2 text-xs text-muted-foreground">
                                        {config.configurado ? 'Credenciais já configuradas para esta empresa. Deixe em branco para manter as atuais.' : 'Obtenha as credenciais com o suporte GreenSign, depois de informar o CNPJ desta empresa a eles.'}
                                    </p>

                                    <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                                        <div className="space-y-2">
                                            <Label htmlFor="gs-user-id">User ID</Label>
                                            <Input
                                                id="gs-user-id"
                                                type="text"
                                                value={userId}
                                                onChange={(e) => setUserId(e.target.value)}
                                                placeholder="Ex: 13548"
                                            />
                                        </div>
                                        <div className="space-y-2">
                                            <Label htmlFor="gs-email">E-mail remetente</Label>
                                            <Input
                                                id="gs-email"
                                                type="email"
                                                value={emailRemetente}
                                                onChange={(e) => setEmailRemetente(e.target.value)}
                                                placeholder="registro@empresa.com.br"
                                            />
                                        </div>
                                        <div className="space-y-2">
                                            <Label htmlFor="gs-nome">Nome remetente</Label>
                                            <Input
                                                id="gs-nome"
                                                type="text"
                                                value={nomeRemetente}
                                                onChange={(e) => setNomeRemetente(e.target.value)}
                                                placeholder="Nome exibido no envio"
                                            />
                                        </div>
                                    </div>

                                    <div className="flex items-center justify-between rounded-xl bg-muted/50 p-4">
                                        <div>
                                            <p className="text-sm font-semibold">Ambiente de Produção</p>
                                            <p className="text-xs text-muted-foreground">{ambienteProducao ? 'Envios reais com validade jurídica' : 'Ambiente de homologação/QA'}</p>
                                        </div>
                                        <button
                                            onClick={() => setAmbienteProducao(!ambienteProducao)}
                                            className={cn('relative h-6 w-11 rounded-full transition-colors', ambienteProducao ? 'bg-primary' : 'bg-muted-foreground/30')}
                                        >
                                            <div className={cn('absolute top-1 size-4 rounded-full bg-card shadow transition-all', ambienteProducao ? 'left-6' : 'left-1')} />
                                        </button>
                                    </div>

                                    <div className="flex items-center justify-between rounded-xl bg-muted/50 p-4">
                                        <div>
                                            <p className="text-sm font-semibold">Integração Ativa</p>
                                            <p className="text-xs text-muted-foreground">{ativo ? 'Botão "Enviar por e-mail" disponível nos arquivos desta empresa' : 'Desativada'}</p>
                                        </div>
                                        <button
                                            onClick={() => setAtivo(!ativo)}
                                            className={cn('relative h-6 w-11 rounded-full transition-colors', ativo ? 'bg-primary' : 'bg-muted-foreground/30')}
                                        >
                                            <div className={cn('absolute top-1 size-4 rounded-full bg-card shadow transition-all', ativo ? 'left-6' : 'left-1')} />
                                        </button>
                                    </div>

                                    {ambienteProducao && (
                                        <Alert className="border-warning/30 bg-warning/10 text-warning [&>svg]:text-warning">
                                            <AlertTriangle />
                                            <AlertDescription className="text-warning">
                                                <strong>Atenção:</strong> Em produção os envios AR geram comprovantes jurídicos reais e podem consumir créditos da conta GreenSign.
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

                                    <div className="flex gap-3 pt-4">
                                        <Button
                                            variant="outline"
                                            onClick={handleTest}
                                            disabled={testing || !config.configurado}
                                            className="flex-1"
                                        >
                                            {testing ? <Loader2 size={16} className="animate-spin" /> : <TestTube size={16} />}
                                            Testar Conexão
                                        </Button>
                                        <Button onClick={handleSave} disabled={saving} className="flex-1">
                                            {saving ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                                            Salvar
                                        </Button>
                                    </div>
                                </div>
                            </CardContent>
                        </Card>
                    )}
                </div>
            </div>

            <a
                href="https://greensign.com.br/segmentos/apis/"
                target="_blank"
                rel="noopener noreferrer"
                className="flex items-center gap-2 text-sm font-medium text-muted-foreground hover:text-foreground"
            >
                <ExternalLink size={16} />
                Documentação GreenSign API
            </a>
        </div>
    );
};

export default GreenSignConfigPage;
