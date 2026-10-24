import React, { useState, useEffect, useRef } from 'react';
import { Save, Loader2, AlertCircle, Upload, Trash2, Building2, Mail, Phone, FileText, Image, Server, Lock, ExternalLink, DollarSign, ShieldCheck, BookOpen, Eye, EyeOff, ChevronDown } from 'lucide-react';
import { useToast } from '../components/ToastProvider';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface ConfiguracoesSaasPageProps {
    onBack: () => void;
}

function EnvironmentToggle({ value, onChange, testLabel, liveLabel }: { value: boolean; onChange: (v: boolean) => void; testLabel: string; liveLabel: string }) {
    return (
        <div className="flex gap-3">
            <button
                type="button"
                onClick={() => onChange(true)}
                className={cn(
                    'rounded-xl border-2 px-5 py-3 text-[10px] font-bold uppercase tracking-widest transition-all',
                    value ? 'border-warning bg-warning/10 text-warning' : 'border-border text-muted-foreground hover:border-foreground/20'
                )}
            >
                🧪 {testLabel}
            </button>
            <button
                type="button"
                onClick={() => onChange(false)}
                className={cn(
                    'rounded-xl border-2 px-5 py-3 text-[10px] font-bold uppercase tracking-widest transition-all',
                    !value ? 'border-success bg-success/10 text-success' : 'border-border text-muted-foreground hover:border-foreground/20'
                )}
            >
                🚀 {liveLabel}
            </button>
        </div>
    );
}

function SecretInput({ id, value, onChange, placeholder, shown, onToggle }: { id: string; value: string; onChange: (v: string) => void; placeholder: string; shown: boolean; onToggle: () => void }) {
    return (
        <div className="relative">
            <Input
                id={id}
                type={shown ? 'text' : 'password'}
                placeholder={placeholder}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                className="pr-10 font-mono"
            />
            <button type="button" onClick={onToggle} className="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground">
                {shown ? <EyeOff size={16} /> : <Eye size={16} />}
            </button>
        </div>
    );
}

const ConfiguracoesSaasPage: React.FC<ConfiguracoesSaasPageProps> = ({ onBack }) => {
    const toast = useToast();
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const fileInputRef = useRef<HTMLInputElement>(null);
    const termosInputRef = useRef<HTMLInputElement>(null);
    const [previewLogo, setPreviewLogo] = useState<string | null>(null);
    const [logoFile, setLogoFile] = useState<File | null>(null);
    const [termosFile, setTermosFile] = useState<File | null>(null);
    const [termosNome, setTermosNome] = useState<string | null>(null);
    const [logoRelatorioFile, setLogoRelatorioFile] = useState<File | null>(null);
    const [previewLogoRelatorio, setPreviewLogoRelatorio] = useState<string | null>(null);
    const logoRelatorioInputRef = useRef<HTMLInputElement>(null);
    const politicasGeraisInputRef = useRef<HTMLInputElement>(null);
    const politicasPrivacidadeInputRef = useRef<HTMLInputElement>(null);
    const [politicasGeraisFile, setPoliticasGeraisFile] = useState<File | null>(null);
    const [politicasGeraisNome, setPoliticasGeraisNome] = useState<string | null>(null);
    const [politicasPrivacidadeFile, setPoliticasPrivacidadeFile] = useState<File | null>(null);
    const [politicasPrivacidadeNome, setPoliticasPrivacidadeNome] = useState<string | null>(null);

    // Toggle de visibilidade pros campos secretos (chaves de API, webhook secrets, etc.)
    const [shownSecrets, setShownSecrets] = useState<Record<string, boolean>>({});
    const toggleSecret = (key: string) => setShownSecrets(prev => ({ ...prev, [key]: !prev[key] }));

    const [formData, setFormData] = useState({
        nome_sistema: '',
        email: '',
        telefone: '',
        cnpj: '',
        logo_url: '',
        // Configurações de e-mail
        mail_host: '',
        mail_port: '',
        mail_username: '',
        mail_password: '',
        mail_encryption: 'tls',
        mail_from_address: '',
        mail_from_name: '',
        // Termos de uso
        termos_uso_url: '',
        // Valor hora
        valor_hora: '',
        logo_relatorio_url: '',
        politicas_gerais_url: '',
        politicas_privacidade_url: '',
        // Mercado Pago (PIX)
        mp_access_token: '',
        mp_public_key: '',
        mp_webhook_secret: '',
        mp_sandbox: true,
        // Stripe (cartao)
        stripe_secret_key: '',
        stripe_publishable_key: '',
        stripe_webhook_secret: '',
        stripe_sandbox: true,
        // Google OAuth
        google_client_id: '',
        google_client_secret: '',
        google_redirect_uri: '',
    });

    const getToken = () => localStorage.getItem('admin_token');

    useEffect(() => {
        carregarConfiguracoes();
    }, []);

    const carregarConfiguracoes = async () => {
        setLoading(true);
        try {
            const response = await fetch(`${API_URL}/admin/configuracoes-saas`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            if (response.ok) {
                const data = await response.json();
                setFormData({
                    nome_sistema: data.nome_sistema || '',
                    email: data.email || '',
                    telefone: data.telefone || '',
                    cnpj: data.cnpj || '',
                    logo_url: data.logo_url || '',
                    mail_host: data.mail_host || '',
                    mail_port: data.mail_port?.toString() || '',
                    mail_username: data.mail_username || '',
                    mail_password: data.mail_password || '',
                    mail_encryption: data.mail_encryption || 'tls',
                    mail_from_address: data.mail_from_address || '',
                    mail_from_name: data.mail_from_name || '',
                    termos_uso_url: data.termos_uso_url || '',
                    valor_hora: data.valor_hora ? Math.round(parseFloat(data.valor_hora) * 100).toString() : '',
                    logo_relatorio_url: data.logo_relatorio_url || '',
                    politicas_gerais_url: data.politicas_gerais_url || '',
                    politicas_privacidade_url: data.politicas_privacidade_url || '',
                    // Mercado Pago (PIX)
                    mp_access_token: data.mp_access_token || '',
                    mp_public_key: data.mp_public_key || '',
                    mp_webhook_secret: data.mp_webhook_secret || '',
                    mp_sandbox: data.mp_sandbox ?? true,
                    // Stripe (cartao)
                    stripe_secret_key: data.stripe_secret_key || '',
                    stripe_publishable_key: data.stripe_publishable_key || '',
                    stripe_webhook_secret: data.stripe_webhook_secret || '',
                    stripe_sandbox: data.stripe_sandbox ?? true,
                    // Google OAuth
                    google_client_id: data.google_client_id || '',
                    google_client_secret: data.google_client_secret || '',
                    google_redirect_uri: data.google_redirect_uri || '',
                });
                if (data.logo_url) {
                    setPreviewLogo(data.logo_url);
                }
                if (data.logo_relatorio_url) {
                    setPreviewLogoRelatorio(data.logo_relatorio_url);
                }
                if (data.politicas_gerais) {
                    setPoliticasGeraisNome(data.politicas_gerais.split('/').pop());
                }
                if (data.politicas_privacidade) {
                    setPoliticasPrivacidadeNome(data.politicas_privacidade.split('/').pop());
                }
                if (data.termos_uso) {
                    setTermosNome(data.termos_uso.split('/').pop());
                }
            }
        } catch (error) {
            toast.error('Erro', 'Não foi possível carregar as configurações');
        } finally {
            setLoading(false);
        }
    };

    const handleFileSelect = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (file) {
            if (file.size > 400 * 1024 * 1024) {
                toast.error('Erro', 'A imagem deve ter no máximo 400MB');
                return;
            }
            setLogoFile(file);
            const reader = new FileReader();
            reader.onloadend = () => {
                setPreviewLogo(reader.result as string);
            };
            reader.readAsDataURL(file);
        }
    };

    const handleTermosSelect = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (file) {
            if (file.size > 10 * 1024 * 1024) {
                toast.error('Erro', 'O arquivo deve ter no máximo 10MB');
                return;
            }
            setTermosFile(file);
            setTermosNome(file.name);
        }
    };

    const handleRemoveLogo = async () => {
        try {
            const response = await fetch(`${API_URL}/admin/configuracoes-saas/logo`, {
                method: 'DELETE',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                },
            });

            if (response.ok) {
                setPreviewLogo(null);
                setLogoFile(null);
                setFormData(prev => ({ ...prev, logo_url: '' }));
                toast.success('Sucesso', 'Logo removida com sucesso');
            }
        } catch (error) {
            toast.error('Erro', 'Não foi possível remover a logo');
        }
    };

    const handleRemoveTermos = async () => {
        try {
            const response = await fetch(`${API_URL}/admin/configuracoes-saas/termos`, {
                method: 'DELETE',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                },
            });

            if (response.ok) {
                setTermosNome(null);
                setTermosFile(null);
                setFormData(prev => ({ ...prev, termos_uso_url: '' }));
                toast.success('Sucesso', 'Termos de uso removidos com sucesso');
            }
        } catch (error) {
            toast.error('Erro', 'Não foi possível remover os termos de uso');
        }
    };

    const handleLogoRelatorioSelect = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (file) {
            if (file.size > 400 * 1024 * 1024) {
                toast.error('Erro', 'A imagem deve ter no máximo 400MB');
                return;
            }
            setLogoRelatorioFile(file);
            const reader = new FileReader();
            reader.onloadend = () => {
                setPreviewLogoRelatorio(reader.result as string);
            };
            reader.readAsDataURL(file);
        }
    };

    const handleRemoveLogoRelatorio = async () => {
        try {
            const response = await fetch(`${API_URL}/admin/configuracoes-saas/logo-relatorio`, {
                method: 'DELETE',
                headers: { 'Authorization': `Bearer ${getToken()}` },
            });
            if (response.ok) {
                setPreviewLogoRelatorio(null);
                setLogoRelatorioFile(null);
                setFormData(prev => ({ ...prev, logo_relatorio_url: '' }));
                toast.success('Sucesso', 'Logo de relatório removida com sucesso');
            }
        } catch (error) {
            toast.error('Erro', 'Não foi possível remover a logo de relatório');
        }
    };

    const handlePoliticasGeraisSelect = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (file) {
            if (file.size > 10 * 1024 * 1024) { toast.error('Erro', 'O arquivo deve ter no máximo 10MB'); return; }
            setPoliticasGeraisFile(file);
            setPoliticasGeraisNome(file.name);
        }
    };

    const handlePoliticasPrivacidadeSelect = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (file) {
            if (file.size > 10 * 1024 * 1024) { toast.error('Erro', 'O arquivo deve ter no máximo 10MB'); return; }
            setPoliticasPrivacidadeFile(file);
            setPoliticasPrivacidadeNome(file.name);
        }
    };

    const handleRemovePoliticasGerais = async () => {
        try {
            const response = await fetch(`${API_URL}/admin/configuracoes-saas/politicas-gerais`, {
                method: 'DELETE',
                headers: { 'Authorization': `Bearer ${getToken()}` },
            });
            if (response.ok) {
                setPoliticasGeraisNome(null);
                setPoliticasGeraisFile(null);
                setFormData(prev => ({ ...prev, politicas_gerais_url: '' }));
                toast.success('Sucesso', 'Políticas gerais removidas com sucesso');
            }
        } catch (error) { toast.error('Erro', 'Não foi possível remover'); }
    };

    const handleRemovePoliticasPrivacidade = async () => {
        try {
            const response = await fetch(`${API_URL}/admin/configuracoes-saas/politicas-privacidade`, {
                method: 'DELETE',
                headers: { 'Authorization': `Bearer ${getToken()}` },
            });
            if (response.ok) {
                setPoliticasPrivacidadeNome(null);
                setPoliticasPrivacidadeFile(null);
                setFormData(prev => ({ ...prev, politicas_privacidade_url: '' }));
                toast.success('Sucesso', 'Políticas de privacidade removidas com sucesso');
            }
        } catch (error) { toast.error('Erro', 'Não foi possível remover'); }
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError('');
        setSaving(true);

        try {
            const formDataToSend = new FormData();
            formDataToSend.append('nome_sistema', formData.nome_sistema);
            formDataToSend.append('email', formData.email || '');
            formDataToSend.append('telefone', formData.telefone || '');
            formDataToSend.append('cnpj', formData.cnpj || '');

            // Configurações de e-mail
            formDataToSend.append('mail_host', formData.mail_host || '');
            if (formData.mail_port) {
                formDataToSend.append('mail_port', formData.mail_port);
            }
            formDataToSend.append('mail_username', formData.mail_username || '');
            formDataToSend.append('mail_password', formData.mail_password || '');
            formDataToSend.append('mail_encryption', formData.mail_encryption || '');
            formDataToSend.append('mail_from_address', formData.mail_from_address || '');
            formDataToSend.append('mail_from_name', formData.mail_from_name || '');

            // Valor hora (converter de centavos para reais)
            if (formData.valor_hora) {
                formDataToSend.append('valor_hora', (parseInt(formData.valor_hora) / 100).toFixed(2));
            } else {
                formDataToSend.append('valor_hora', '0');
            }

            // Mercado Pago (PIX)
            formDataToSend.append('mp_access_token', formData.mp_access_token || '');
            formDataToSend.append('mp_public_key', formData.mp_public_key || '');
            formDataToSend.append('mp_webhook_secret', formData.mp_webhook_secret || '');
            formDataToSend.append('mp_sandbox', formData.mp_sandbox ? '1' : '0');
            // Stripe (cartao)
            formDataToSend.append('stripe_secret_key', formData.stripe_secret_key || '');
            formDataToSend.append('stripe_publishable_key', formData.stripe_publishable_key || '');
            formDataToSend.append('stripe_webhook_secret', formData.stripe_webhook_secret || '');
            formDataToSend.append('stripe_sandbox', formData.stripe_sandbox ? '1' : '0');
            // Google OAuth
            formDataToSend.append('google_client_id', formData.google_client_id || '');
            formDataToSend.append('google_client_secret', formData.google_client_secret || '');
            formDataToSend.append('google_redirect_uri', formData.google_redirect_uri || '');

            if (logoFile) {
                formDataToSend.append('logo', logoFile);
            }

            if (termosFile) {
                formDataToSend.append('termos_uso', termosFile);
            }

            if (logoRelatorioFile) {
                formDataToSend.append('logo_relatorio', logoRelatorioFile);
            }

            if (politicasGeraisFile) {
                formDataToSend.append('politicas_gerais', politicasGeraisFile);
            }

            if (politicasPrivacidadeFile) {
                formDataToSend.append('politicas_privacidade', politicasPrivacidadeFile);
            }

            const response = await fetch(`${API_URL}/admin/configuracoes-saas`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                },
                body: formDataToSend,
            });

            const data = await response.json();

            if (response.ok) {
                toast.success('Sucesso', 'Configurações atualizadas com sucesso');
                setLogoFile(null);
                setTermosFile(null);
                if (data.data?.logo_url) {
                    setPreviewLogo(data.data.logo_url);
                    setFormData(prev => ({ ...prev, logo_url: data.data.logo_url }));
                }
                if (data.data?.termos_uso_url) {
                    setFormData(prev => ({ ...prev, termos_uso_url: data.data.termos_uso_url }));
                }
            } else {
                setError(data.message || 'Erro ao salvar configurações');
                toast.error('Erro', data.message || 'Erro ao salvar configurações');
            }
        } catch (error) {
            setError('Erro de conexão');
            toast.error('Erro', 'Erro de conexão com o servidor');
        } finally {
            setSaving(false);
        }
    };

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <div className="text-center">
                    <Loader2 size={32} className="mx-auto mb-4 animate-spin text-muted-foreground" />
                    <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Carregando...</p>
                </div>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                level="section"
                onBack={onBack}
                title="Configurações do Sistema"
                description="Gerencie as informações do SaaS"
            />

            {/* Form */}
            <form onSubmit={handleSubmit} className="space-y-6">
                {error && (
                    <Alert variant="destructive">
                        <AlertCircle />
                        <AlertDescription>{error}</AlertDescription>
                    </Alert>
                )}

                {/* Logo Upload */}
                <Card className="shadow-none">
                    <CardHeader>
                        <CardTitle className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Logo do Sistema</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="flex flex-wrap items-center gap-6">
                            <div className="flex size-32 shrink-0 items-center justify-center overflow-hidden rounded-2xl border-2 border-dashed border-border bg-muted lg:size-40">
                                {previewLogo ? (
                                    <img src={previewLogo} alt="Logo" className="size-full object-contain p-2" />
                                ) : (
                                    <Image size={40} className="text-muted-foreground/40" />
                                )}
                            </div>
                            <div className="space-y-3">
                                <input type="file" ref={fileInputRef} onChange={handleFileSelect} accept="image/jpeg,image/png,image/jpg,image/gif,image/svg+xml,image/webp" className="hidden" />
                                <div className="flex gap-2">
                                    <Button type="button" onClick={() => fileInputRef.current?.click()}>
                                        <Upload size={14} /> Upload Logo
                                    </Button>
                                    {previewLogo && (
                                        <Button type="button" variant="outline" onClick={handleRemoveLogo} className="text-destructive hover:bg-destructive/10 hover:text-destructive">
                                            <Trash2 size={14} /> Remover
                                        </Button>
                                    )}
                                </div>
                                <p className="text-[10px] text-muted-foreground">PNG, JPG, SVG ou WEBP (máx. 400MB)</p>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {/* Logo Relatório Upload */}
                <Card className="shadow-none">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <FileText size={14} /> Logo dos Relatórios (PDF)
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="flex flex-wrap items-center gap-6">
                            <div className="flex size-32 shrink-0 items-center justify-center overflow-hidden rounded-2xl border-2 border-dashed border-border bg-muted lg:size-40">
                                {previewLogoRelatorio ? (
                                    <img src={previewLogoRelatorio} alt="Logo Relatório" className="size-full object-contain p-2" />
                                ) : (
                                    <FileText size={40} className="text-muted-foreground/40" />
                                )}
                            </div>
                            <div className="space-y-3">
                                <input type="file" ref={logoRelatorioInputRef} onChange={handleLogoRelatorioSelect} accept="image/jpeg,image/png,image/jpg,image/gif,image/svg+xml,image/webp" className="hidden" />
                                <div className="flex gap-2">
                                    <Button type="button" onClick={() => logoRelatorioInputRef.current?.click()}>
                                        <Upload size={14} /> Upload Logo Relatório
                                    </Button>
                                    {previewLogoRelatorio && (
                                        <Button type="button" variant="outline" onClick={handleRemoveLogoRelatorio} className="text-destructive hover:bg-destructive/10 hover:text-destructive">
                                            <Trash2 size={14} /> Remover
                                        </Button>
                                    )}
                                </div>
                                <p className="text-[10px] text-muted-foreground">PNG, JPG, SVG ou WEBP (máx. 400MB) — Exibido no cabeçalho dos PDFs</p>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {/* Dados do Sistema */}
                <Card className="shadow-none">
                    <CardHeader>
                        <CardTitle className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Informações do Sistema</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="saas-nome" className="flex items-center gap-2"><Building2 size={12} /> Nome do Sistema *</Label>
                                <Input
                                    id="saas-nome"
                                    type="text"
                                    required
                                    placeholder="Ex: NoJurídico"
                                    value={formData.nome_sistema}
                                    onChange={e => setFormData({ ...formData, nome_sistema: e.target.value })}
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="saas-email" className="flex items-center gap-2"><Mail size={12} /> Email de Contato</Label>
                                <Input
                                    id="saas-email"
                                    type="email"
                                    placeholder="contato@sistema.com"
                                    value={formData.email}
                                    onChange={e => setFormData({ ...formData, email: e.target.value })}
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="saas-telefone" className="flex items-center gap-2"><Phone size={12} /> Telefone / WhatsApp</Label>
                                <Input
                                    id="saas-telefone"
                                    type="text"
                                    placeholder="(99) 99999-9999"
                                    value={formData.telefone}
                                    onChange={e => {
                                        let v = e.target.value.replace(/\D/g, '').slice(0, 11);
                                        if (v.length > 6) v = v.replace(/^(\d{2})(\d{5})(\d{0,4}).*/, '($1) $2-$3');
                                        else if (v.length > 2) v = v.replace(/^(\d{2})(\d{0,5}).*/, '($1) $2');
                                        else if (v.length > 0) v = v.replace(/^(\d{0,2}).*/, '($1');
                                        setFormData({ ...formData, telefone: v });
                                    }}
                                    maxLength={15}
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="saas-cnpj" className="flex items-center gap-2"><FileText size={12} /> CNPJ</Label>
                                <Input
                                    id="saas-cnpj"
                                    type="text"
                                    placeholder="00.000.000/0000-00"
                                    value={formData.cnpj}
                                    onChange={e => {
                                        let v = e.target.value.replace(/\D/g, '').slice(0, 14);
                                        if (v.length > 12) v = v.replace(/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{0,2}).*/, '$1.$2.$3/$4-$5');
                                        else if (v.length > 8) v = v.replace(/^(\d{2})(\d{3})(\d{3})(\d{0,4}).*/, '$1.$2.$3/$4');
                                        else if (v.length > 5) v = v.replace(/^(\d{2})(\d{3})(\d{0,3}).*/, '$1.$2.$3');
                                        else if (v.length > 2) v = v.replace(/^(\d{2})(\d{0,3}).*/, '$1.$2');
                                        setFormData({ ...formData, cnpj: v });
                                    }}
                                    maxLength={18}
                                />
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {/* Valor Hora */}
                <Card className="shadow-none">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <DollarSign size={14} /> Valor Hora
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="saas-valor-hora" className="flex items-center gap-2"><DollarSign size={12} /> Valor por Hora (R$)</Label>
                                <div className="relative">
                                    <span className="absolute left-3 top-1/2 -translate-y-1/2 text-sm font-medium text-muted-foreground">R$</span>
                                    <Input
                                        id="saas-valor-hora"
                                        type="text"
                                        placeholder="0,00"
                                        className="pl-10 text-right"
                                        value={formData.valor_hora ? (parseInt(formData.valor_hora) / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : ''}
                                        onChange={e => {
                                            const digits = e.target.value.replace(/\D/g, '');
                                            setFormData({ ...formData, valor_hora: digits });
                                        }}
                                    />
                                </div>
                                <p className="text-[10px] text-muted-foreground">Este valor será gravado em cada nova demanda criada</p>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {/* Configurações de E-mail */}
                <Card className="shadow-none">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <Server size={14} /> Configurações de E-mail (SMTP)
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                            <div className="space-y-2">
                                <Label htmlFor="saas-mail-host">Host SMTP</Label>
                                <Input id="saas-mail-host" type="text" placeholder="smtp.gmail.com" value={formData.mail_host} onChange={e => setFormData({ ...formData, mail_host: e.target.value })} />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="saas-mail-port">Porta</Label>
                                <Input id="saas-mail-port" type="number" placeholder="587" value={formData.mail_port} onChange={e => setFormData({ ...formData, mail_port: e.target.value })} />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="saas-mail-encryption">Criptografia</Label>
                                <select
                                    id="saas-mail-encryption"
                                    className="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                                    value={formData.mail_encryption}
                                    onChange={e => setFormData({ ...formData, mail_encryption: e.target.value })}
                                >
                                    <option value="tls">TLS</option>
                                    <option value="ssl">SSL</option>
                                    <option value="">Nenhuma</option>
                                </select>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="saas-mail-user">Usuário SMTP</Label>
                                <Input id="saas-mail-user" type="text" placeholder="seu@email.com" value={formData.mail_username} onChange={e => setFormData({ ...formData, mail_username: e.target.value })} />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="saas-mail-password" className="flex items-center gap-2"><Lock size={12} /> Senha SMTP</Label>
                                <SecretInput
                                    id="saas-mail-password"
                                    value={formData.mail_password}
                                    onChange={(v) => setFormData({ ...formData, mail_password: v })}
                                    placeholder="••••••••"
                                    shown={!!shownSecrets.mail_password}
                                    onToggle={() => toggleSecret('mail_password')}
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="saas-mail-from">E-mail Remetente</Label>
                                <Input id="saas-mail-from" type="email" placeholder="noreply@sistema.com" value={formData.mail_from_address} onChange={e => setFormData({ ...formData, mail_from_address: e.target.value })} />
                            </div>

                            <div className="space-y-2 md:col-span-2 lg:col-span-3">
                                <Label htmlFor="saas-mail-from-name">Nome do Remetente</Label>
                                <Input id="saas-mail-from-name" type="text" placeholder="Sistema NoJurídico" value={formData.mail_from_name} onChange={e => setFormData({ ...formData, mail_from_name: e.target.value })} />
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {/* Termos de Uso */}
                <Card className="shadow-none">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <FileText size={14} /> Termos de Uso
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="flex flex-wrap items-center gap-3">
                            <input type="file" ref={termosInputRef} onChange={handleTermosSelect} accept="application/pdf" className="hidden" />
                            <Button type="button" onClick={() => termosInputRef.current?.click()}>
                                <Upload size={14} /> Upload PDF
                            </Button>
                            {termosNome && (
                                <>
                                    <span className="flex items-center gap-2 rounded-xl bg-success/10 px-4 py-2 text-xs font-semibold text-success">
                                        <FileText size={14} />
                                        {termosNome}
                                    </span>
                                    {formData.termos_uso_url && (
                                        <Button type="button" variant="outline" asChild>
                                            <a href={formData.termos_uso_url} target="_blank" rel="noopener noreferrer">
                                                <ExternalLink size={14} /> Visualizar
                                            </a>
                                        </Button>
                                    )}
                                    <Button type="button" variant="outline" onClick={handleRemoveTermos} className="text-destructive hover:bg-destructive/10 hover:text-destructive">
                                        <Trash2 size={14} /> Remover
                                    </Button>
                                </>
                            )}
                            <p className="mt-2 w-full text-[10px] text-muted-foreground">
                                Arquivo PDF (máx. 10MB) - Este documento será exibido para os usuários durante o cadastro
                            </p>
                        </div>
                    </CardContent>
                </Card>

                {/* Políticas Gerais */}
                <Card className="shadow-none">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <BookOpen size={14} /> Políticas Gerais
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="flex flex-wrap items-center gap-3">
                            <input type="file" ref={politicasGeraisInputRef} onChange={handlePoliticasGeraisSelect} accept="application/pdf" className="hidden" />
                            <Button type="button" onClick={() => politicasGeraisInputRef.current?.click()}>
                                <Upload size={14} /> Upload PDF
                            </Button>
                            {politicasGeraisNome && (
                                <>
                                    <span className="flex items-center gap-2 rounded-xl bg-success/10 px-4 py-2 text-xs font-semibold text-success">
                                        <FileText size={14} />
                                        {politicasGeraisNome}
                                    </span>
                                    {formData.politicas_gerais_url && (
                                        <Button type="button" variant="outline" asChild>
                                            <a href={formData.politicas_gerais_url} target="_blank" rel="noopener noreferrer">
                                                <ExternalLink size={14} /> Visualizar
                                            </a>
                                        </Button>
                                    )}
                                    <Button type="button" variant="outline" onClick={handleRemovePoliticasGerais} className="text-destructive hover:bg-destructive/10 hover:text-destructive">
                                        <Trash2 size={14} /> Remover
                                    </Button>
                                </>
                            )}
                            <p className="mt-2 w-full text-[10px] text-muted-foreground">
                                Arquivo PDF (máx. 10MB) - Documento de políticas gerais da segurança cibernética
                            </p>
                        </div>
                    </CardContent>
                </Card>

                {/* Políticas de Privacidade */}
                <Card className="shadow-none">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <ShieldCheck size={14} /> Políticas de Privacidade
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="flex flex-wrap items-center gap-3">
                            <input type="file" ref={politicasPrivacidadeInputRef} onChange={handlePoliticasPrivacidadeSelect} accept="application/pdf" className="hidden" />
                            <Button type="button" onClick={() => politicasPrivacidadeInputRef.current?.click()}>
                                <Upload size={14} /> Upload PDF
                            </Button>
                            {politicasPrivacidadeNome && (
                                <>
                                    <span className="flex items-center gap-2 rounded-xl bg-success/10 px-4 py-2 text-xs font-semibold text-success">
                                        <FileText size={14} />
                                        {politicasPrivacidadeNome}
                                    </span>
                                    {formData.politicas_privacidade_url && (
                                        <Button type="button" variant="outline" asChild>
                                            <a href={formData.politicas_privacidade_url} target="_blank" rel="noopener noreferrer">
                                                <ExternalLink size={14} /> Visualizar
                                            </a>
                                        </Button>
                                    )}
                                    <Button type="button" variant="outline" onClick={handleRemovePoliticasPrivacidade} className="text-destructive hover:bg-destructive/10 hover:text-destructive">
                                        <Trash2 size={14} /> Remover
                                    </Button>
                                </>
                            )}
                            <p className="mt-2 w-full text-[10px] text-muted-foreground">
                                Arquivo PDF (máx. 10MB) - Documento de política de privacidade
                            </p>
                        </div>
                    </CardContent>
                </Card>

                {/* Stripe (Cartao) */}
                <Card className="shadow-none">
                    <CardHeader>
                        <CardTitle className="text-xl font-semibold tracking-tight">Stripe — Pagamentos com Cartão</CardTitle>
                        <p className="text-sm text-muted-foreground">Configure o Stripe para processar cartão de crédito no checkout.</p>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        <details className="overflow-hidden rounded-xl border border-border bg-muted/40">
                            <summary className="cursor-pointer rounded-xl p-4 text-sm font-semibold text-foreground hover:bg-muted">
                                📖 Passo a passo — Stripe (clique para expandir)
                            </summary>
                            <div className="space-y-4 border-t border-border p-5 text-sm text-muted-foreground">
                                <div>
                                    <p className="mb-1 font-semibold text-foreground">1. Criar conta no Stripe</p>
                                    <p className="text-xs">Acesse <a href="https://dashboard.stripe.com/register" target="_blank" rel="noreferrer" className="text-primary underline">dashboard.stripe.com/register</a> e cadastre. Pode pular o "Activate your account" e usar **modo Test** primeiro.</p>
                                </div>
                                <div>
                                    <p className="mb-1 font-semibold text-foreground">2. Pegar Publishable Key e Secret Key</p>
                                    <p className="text-xs">No painel: ative <strong>"Test mode"</strong> (toggle no canto superior direito) → menu <strong>"Developers"</strong> → <strong>"API keys"</strong>.</p>
                                    <ul className="mt-1 list-disc space-y-1 pl-5 text-xs">
                                        <li><strong>Publishable key</strong> (começa com <code className="rounded bg-card px-1">pk_test_</code>) → cole no campo <em>Publishable Key</em> abaixo.</li>
                                        <li><strong>Secret key</strong> (começa com <code className="rounded bg-card px-1">sk_test_</code>) → clique em "Reveal" e cole no campo <em>Secret Key</em> abaixo.</li>
                                    </ul>
                                </div>
                                <div>
                                    <p className="mb-1 font-semibold text-foreground">3. Configurar webhook (essencial pro status atualizar)</p>
                                    <p className="text-xs">Em <strong>Developers → Webhooks → "Add endpoint"</strong>:</p>
                                    <ul className="mt-1 list-disc space-y-1 pl-5 text-xs">
                                        <li><strong>Endpoint URL</strong>: <code className="rounded bg-card px-1">https://SEU-DOMINIO/api/webhooks/stripe</code> (em produção). Em dev local, instale o <a href="https://docs.stripe.com/stripe-cli" target="_blank" rel="noreferrer" className="text-primary underline">Stripe CLI</a> e rode: <code className="rounded bg-card px-1 text-[10px]">stripe listen --forward-to localhost:8001/api/webhooks/stripe</code></li>
                                        <li><strong>Events</strong>: marca <code className="rounded bg-card px-1">payment_intent.succeeded</code>, <code className="rounded bg-card px-1">payment_intent.payment_failed</code> e <code className="rounded bg-card px-1">payment_intent.canceled</code>.</li>
                                        <li>Clica <strong>"Add endpoint"</strong>. Na tela do webhook criado, clica em <strong>"Reveal"</strong> ao lado de <strong>Signing secret</strong> (começa com <code className="rounded bg-card px-1">whsec_</code>) → cole no campo <em>Webhook Signing Secret</em> abaixo.</li>
                                        <li>Em dev com Stripe CLI: o secret aparece no terminal quando você roda <code className="rounded bg-card px-1 text-[10px]">stripe listen</code>.</li>
                                    </ul>
                                </div>
                                <div>
                                    <p className="mb-1 font-semibold text-foreground">4. Cartões de teste</p>
                                    <p className="text-xs">No modo Test, use o número <code className="rounded bg-card px-1">4242 4242 4242 4242</code> com validade futura e CVV <code className="rounded bg-card px-1">123</code>. Lista completa: <a href="https://docs.stripe.com/testing#cards" target="_blank" rel="noreferrer" className="text-primary underline">docs.stripe.com/testing</a>.</p>
                                </div>
                                <div>
                                    <p className="mb-1 font-semibold text-foreground">5. Ir pra produção</p>
                                    <p className="text-xs">Complete a "Activate your account" no Stripe (dados bancários, etc.), gere as chaves <code className="rounded bg-card px-1">pk_live_</code> e <code className="rounded bg-card px-1">sk_live_</code> no modo Live, troque o webhook pra URL de produção, e clique em <strong>🚀 Live</strong> no toggle abaixo.</p>
                                </div>
                            </div>
                        </details>

                        <div className="space-y-4">
                            <div className="space-y-2">
                                <Label htmlFor="saas-stripe-secret">Secret Key (sk_test_ ou sk_live_)</Label>
                                <SecretInput
                                    id="saas-stripe-secret"
                                    value={formData.stripe_secret_key}
                                    onChange={(v) => setFormData({ ...formData, stripe_secret_key: v })}
                                    placeholder="sk_test_..."
                                    shown={!!shownSecrets.stripe_secret_key}
                                    onToggle={() => toggleSecret('stripe_secret_key')}
                                />
                                <p className="text-[10px] text-muted-foreground">Mantém vazio pra preservar o atual.</p>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="saas-stripe-pub">Publishable Key (pk_test_ ou pk_live_)</Label>
                                <Input id="saas-stripe-pub" type="text" placeholder="pk_test_..." className="font-mono" value={formData.stripe_publishable_key} onChange={e => setFormData({ ...formData, stripe_publishable_key: e.target.value })} />
                                <p className="text-[10px] text-muted-foreground">Usada no frontend para Stripe Elements.</p>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="saas-stripe-webhook">Webhook Signing Secret (whsec_)</Label>
                                <SecretInput
                                    id="saas-stripe-webhook"
                                    value={formData.stripe_webhook_secret}
                                    onChange={(v) => setFormData({ ...formData, stripe_webhook_secret: v })}
                                    placeholder="whsec_..."
                                    shown={!!shownSecrets.stripe_webhook_secret}
                                    onToggle={() => toggleSecret('stripe_webhook_secret')}
                                />
                                <p className="text-[10px] text-muted-foreground">No Stripe Dashboard → Developers → Webhooks → Add endpoint apontando pra <code className="rounded bg-muted px-1">/api/webhooks/stripe</code>.</p>
                            </div>

                            <div className="space-y-2">
                                <Label>Ambiente</Label>
                                <EnvironmentToggle
                                    value={formData.stripe_sandbox}
                                    onChange={(v) => setFormData({ ...formData, stripe_sandbox: v })}
                                    testLabel="Test"
                                    liveLabel="Live"
                                />
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {/* Google OAuth */}
                <Card className="shadow-none">
                    <CardHeader>
                        <CardTitle className="text-xl font-semibold tracking-tight">Google OAuth — Login com Google</CardTitle>
                        <p className="text-sm text-muted-foreground">Permite cadastro/login com conta Google.</p>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        <details className="overflow-hidden rounded-xl border border-border bg-muted/40">
                            <summary className="cursor-pointer rounded-xl p-4 text-sm font-semibold text-foreground hover:bg-muted">
                                📖 Passo a passo — Google OAuth (UI nova - 2026)
                            </summary>
                            <div className="space-y-4 border-t border-border p-5 text-sm text-muted-foreground">
                                <div>
                                    <p className="mb-1 font-semibold text-foreground">1. Criar projeto no Google Cloud</p>
                                    <p className="text-xs">Acesse <a href="https://console.cloud.google.com/" target="_blank" rel="noreferrer" className="text-primary underline">console.cloud.google.com</a> → topo da tela, dropdown de projeto → "New Project" → preenche o nome → Create.</p>
                                </div>

                                <div>
                                    <p className="mb-1 font-semibold text-foreground">2. Abrir Google Auth Platform</p>
                                    <p className="text-xs">Pesquisa por <strong>"Google Auth Platform"</strong> na barra de pesquisa do topo, ou vai direto em <a href="https://console.cloud.google.com/auth" target="_blank" rel="noreferrer" className="text-primary underline">console.cloud.google.com/auth</a>.</p>
                                    <p className="mt-1 text-xs">Se aparecer a tela "A plataforma de autenticação do Google ainda não está configurada", clica em <strong>"Vamos começar"</strong>.</p>
                                </div>

                                <div>
                                    <p className="mb-1 font-semibold text-foreground">3. Configurar a plataforma (wizard de 4 telas)</p>
                                    <ul className="list-disc space-y-1 pl-5 text-xs">
                                        <li><strong>App information</strong>: App name (ex. "NoJurídico") + User support email → Next.</li>
                                        <li><strong>Audience</strong>: marca <strong>External</strong> → Next.</li>
                                        <li><strong>Contact information</strong>: seu email → Next.</li>
                                        <li><strong>Finish</strong>: marca o termo → Continue → Create.</li>
                                    </ul>
                                </div>

                                <div>
                                    <p className="mb-1 font-semibold text-foreground">4. Criar OAuth Client ID</p>
                                    <p className="text-xs">No menu lateral esquerdo, clica em <strong>"Clientes"</strong> → <strong>"+ Criar cliente"</strong>:</p>
                                    <ul className="mt-1 list-disc space-y-1 pl-5 text-xs">
                                        <li><strong>Tipo de aplicativo</strong>: <strong>Aplicativo da Web</strong></li>
                                        <li><strong>Nome</strong>: ex. "NoJurídico Web"</li>
                                        <li><strong>URIs de origem JavaScript autorizados</strong>: <code className="rounded bg-card px-1 text-[10px]">http://localhost:3000</code> (e em prod o domínio HTTPS do frontend)</li>
                                        <li><strong>URIs de redirecionamento autorizados</strong>: <code className="rounded bg-card px-1 text-[10px]">http://localhost:8001/api/auth/google/callback</code> (e em prod <code className="rounded bg-card px-1 text-[10px]">https://SEU-DOMINIO/api/auth/google/callback</code>)</li>
                                        <li>Clica em <strong>Criar</strong>. Popup mostra <strong>ID do cliente</strong> e <strong>Chave secreta</strong>.</li>
                                    </ul>
                                </div>

                                <div>
                                    <p className="mb-1 font-semibold text-foreground">5. Copia pra cá ↓</p>
                                    <ul className="list-disc space-y-1 pl-5 text-xs">
                                        <li>"ID do cliente" (termina em <code className="rounded bg-card px-1 text-[10px]">.apps.googleusercontent.com</code>) → campo <em>Client ID</em>.</li>
                                        <li>"Chave secreta" (começa com <code className="rounded bg-card px-1 text-[10px]">GOCSPX-</code>) → campo <em>Client Secret</em>.</li>
                                        <li>O mesmo redirect URI que você cadastrou → campo <em>Redirect URI</em> (tem que bater <strong>EXATAMENTE</strong>).</li>
                                    </ul>
                                </div>

                                <Alert className="border-warning/30 bg-warning/10 text-warning [&>svg]:text-warning">
                                    <AlertCircle />
                                    <AlertDescription className="text-warning">
                                        <strong>6. Adicionar você como Test User (essencial!)</strong> Volta no menu lateral → <strong>"Público-alvo"</strong>. Na seção <strong>Test users</strong> → <strong>+ Add users</strong> → adiciona seu email do Gmail → Save.
                                        Sem isso, qualquer login com Google retorna <code className="rounded bg-card px-1">access_denied</code> ou "Acesso bloqueado". Pode adicionar até 100 emails de teste.
                                    </AlertDescription>
                                </Alert>

                                <div>
                                    <p className="mb-1 font-semibold text-foreground">7. Publicar (quando for pra produção)</p>
                                    <p className="text-xs">No menu <strong>"Público-alvo"</strong>, clica em <strong>"Publish app"</strong>. Como só usamos scopes básicos (email + profile), não precisa de revisão do Google.</p>
                                </div>
                            </div>
                        </details>

                        <div className="space-y-4">
                            <div className="space-y-2">
                                <Label htmlFor="saas-google-client-id">Client ID</Label>
                                <Input id="saas-google-client-id" type="text" placeholder="xxxxx.apps.googleusercontent.com" className="font-mono" value={formData.google_client_id} onChange={e => setFormData({ ...formData, google_client_id: e.target.value })} />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="saas-google-secret">Client Secret</Label>
                                <SecretInput
                                    id="saas-google-secret"
                                    value={formData.google_client_secret}
                                    onChange={(v) => setFormData({ ...formData, google_client_secret: v })}
                                    placeholder="GOCSPX-..."
                                    shown={!!shownSecrets.google_client_secret}
                                    onToggle={() => toggleSecret('google_client_secret')}
                                />
                                <p className="text-[10px] text-muted-foreground">Mantém vazio pra preservar o atual.</p>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="saas-google-redirect">Redirect URI</Label>
                                <Input id="saas-google-redirect" type="text" placeholder="http://localhost:8000/api/auth/google/callback" className="font-mono" value={formData.google_redirect_uri} onChange={e => setFormData({ ...formData, google_redirect_uri: e.target.value })} />
                                <p className="text-[10px] text-muted-foreground">Em produção use o domínio HTTPS. Tem que bater com o cadastrado no Google Console.</p>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {/* Botões */}
                <div className="flex flex-col justify-end gap-3 border-t border-border pt-6 sm:flex-row">
                    <Button type="button" variant="outline" onClick={onBack}>
                        Voltar
                    </Button>
                    <Button type="submit" disabled={saving}>
                        {saving ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                        Salvar Configurações
                    </Button>
                </div>
            </form>
        </div>
    );
};

export default ConfiguracoesSaasPage;
