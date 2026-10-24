import React, { useState, useEffect } from 'react';
import { Save, Building2, Loader2, AlertCircle, Search, User, Eye, EyeOff } from 'lucide-react';
import { empresaService } from '../services/api';
import { useToast } from '../components/ToastProvider';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Card, CardContent } from '../../components/ui/card';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface EmpresaFormPageProps {
    empresaId?: number | null;
    onBack: () => void;
    onSaved: () => void;
}

// Funções de máscara
const maskCNPJ = (value: string) => {
    return value
        .replace(/\D/g, '')
        .slice(0, 14)
        .replace(/(\d{2})(\d)/, '$1.$2')
        .replace(/(\d{3})(\d)/, '$1.$2')
        .replace(/(\d{3})(\d)/, '$1/$2')
        .replace(/(\d{4})(\d)/, '$1-$2');
};

const maskCEP = (value: string) => {
    return value
        .replace(/\D/g, '')
        .slice(0, 8)
        .replace(/(\d{5})(\d)/, '$1-$2');
};

const maskTelefone = (value: string) => {
    const digits = value.replace(/\D/g, '').slice(0, 11);
    if (digits.length <= 10) {
        return digits
            .replace(/(\d{2})(\d)/, '($1) $2')
            .replace(/(\d{4})(\d)/, '$1-$2');
    }
    return digits
        .replace(/(\d{2})(\d)/, '($1) $2')
        .replace(/(\d{5})(\d)/, '$1-$2');
};

const maskCPF = (value: string) => {
    return value
        .replace(/\D/g, '')
        .slice(0, 11)
        .replace(/(\d{3})(\d)/, '$1.$2')
        .replace(/(\d{3})(\d)/, '$1.$2')
        .replace(/(\d{3})(\d)/, '$1-$2');
};

const EmpresaFormPage: React.FC<EmpresaFormPageProps> = ({ empresaId, onBack, onSaved }) => {
    const toast = useToast();
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const [fetchingCNPJ, setFetchingCNPJ] = useState(false);
    const [fetchingCEP, setFetchingCEP] = useState(false);
    const [showPassword, setShowPassword] = useState(false);

    const [formData, setFormData] = useState({
        tipo_pessoa: 'PJ' as 'PJ' | 'PF',
        razao_social: '',
        nome_fantasia: '',
        cnpj: '',
        cpf: '',
        nome_completo: '',
        ie: '',
        email: '',
        telefone: '',
        cep: '',
        logradouro: '',
        bairro: '',
        cidade: '',
        numero: '',
        uf: '',
        ativo: true,
        limite_armazenamento_gb_customizado: '' as string,
    });

    // Campos do usuário owner
    const [criarUsuario, setCriarUsuario] = useState(false);
    const [usuarioData, setUsuarioData] = useState({
        usuario_nome: '',
        usuario_email: '',
        usuario_senha: '',
    });

    useEffect(() => {
        if (empresaId) {
            loadEmpresa();
        }
    }, [empresaId]);

    const loadEmpresa = async () => {
        setLoading(true);
        try {
            const response = await empresaService.get(empresaId!);
            const empresa = response.data.data || response.data;
            setFormData({
                tipo_pessoa: empresa.tipo_pessoa || 'PJ',
                razao_social: empresa.razao_social || '',
                nome_fantasia: empresa.nome_fantasia || '',
                cnpj: empresa.cnpj || '',
                cpf: empresa.cpf || '',
                nome_completo: empresa.nome_completo || '',
                ie: empresa.ie || '',
                email: empresa.email || '',
                telefone: empresa.telefone || '',
                cep: empresa.cep || '',
                logradouro: empresa.logradouro || '',
                bairro: empresa.bairro || '',
                cidade: empresa.cidade || '',
                numero: empresa.numero || '',
                uf: empresa.uf || '',
                ativo: empresa.ativo ?? true,
                limite_armazenamento_gb_customizado: empresa.limite_armazenamento_gb_customizado?.toString() || '',
            });
        } catch (error) {
            setError('Erro ao carregar empresa');
        } finally {
            setLoading(false);
        }
    };

    const fetchCNPJ = async () => {
        const cnpjClean = formData.cnpj.replace(/\D/g, '');
        if (cnpjClean.length !== 14) {
            setError('CNPJ deve ter 14 dígitos');
            return;
        }

        setFetchingCNPJ(true);
        setError('');

        try {
            const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';
            const response = await fetch(`${API_URL}/proxy/cnpj/${cnpjClean}`);
            if (!response.ok) throw new Error('CNPJ não encontrado');

            const data = await response.json();
            setFormData(prev => ({
                ...prev,
                razao_social: data.razao_social || prev.razao_social,
                nome_fantasia: data.nome_fantasia || prev.nome_fantasia,
                email: data.email || prev.email,
                telefone: data.ddd_telefone_1 ? maskTelefone(`${data.ddd_telefone_1}`) : prev.telefone,
                cep: data.cep ? maskCEP(data.cep) : prev.cep,
                logradouro: data.logradouro || prev.logradouro,
                bairro: data.bairro || prev.bairro,
                cidade: data.municipio || prev.cidade,
                numero: data.numero || prev.numero,
                uf: data.uf || prev.uf,
            }));
        } catch (error) {
            setError('Não foi possível buscar dados do CNPJ');
        } finally {
            setFetchingCNPJ(false);
        }
    };

    const fetchCEP = async () => {
        const cepClean = formData.cep.replace(/\D/g, '');
        if (cepClean.length !== 8) {
            return;
        }

        setFetchingCEP(true);

        try {
            const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';
            const response = await fetch(`${API_URL}/proxy/cep/${cepClean}`);
            if (!response.ok) throw new Error('CEP não encontrado');

            const data = await response.json();
            if (data.erro) throw new Error('CEP não encontrado');

            setFormData(prev => ({
                ...prev,
                logradouro: data.logradouro || prev.logradouro,
                bairro: data.bairro || prev.bairro,
                cidade: data.localidade || prev.cidade,
                uf: data.uf || prev.uf,
            }));
        } catch (error) {
            // Silently fail for CEP
        } finally {
            setFetchingCEP(false);
        }
    };

    const handleCEPChange = (value: string) => {
        const masked = maskCEP(value);
        setFormData({ ...formData, cep: masked });

        if (masked.replace(/\D/g, '').length === 8) {
            setTimeout(() => {
                fetchCEP();
            }, 100);
        }
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError('');
        setSaving(true);

        try {
            const payload: any = { ...formData };
            payload.limite_armazenamento_gb_customizado = formData.limite_armazenamento_gb_customizado
                ? parseFloat(formData.limite_armazenamento_gb_customizado)
                : null;

            // Adiciona dados do usuário se for criação e checkbox marcado
            if (!empresaId && criarUsuario) {
                payload.criar_usuario = true;
                payload.usuario_nome = usuarioData.usuario_nome;
                payload.usuario_email = usuarioData.usuario_email;
                payload.usuario_senha = usuarioData.usuario_senha;
            }

            if (empresaId) {
                await empresaService.update(empresaId, payload);
                toast.success('Empresa atualizada', 'Os dados foram salvos com sucesso');
            } else {
                await empresaService.create(payload);
                const msg = criarUsuario
                    ? 'Empresa e usuário administrador criados com sucesso'
                    : 'Nova empresa adicionada com sucesso';
                toast.success('Empresa cadastrada', msg);
            }
            onSaved();
        } catch (error: any) {
            const errorMsg = error.response?.data?.message || 'Erro ao salvar empresa';
            setError(errorMsg);
            toast.error('Erro ao salvar', errorMsg);
        } finally {
            setSaving(false);
        }
    };

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                level="section"
                onBack={onBack}
                title={empresaId ? 'Editar Cliente' : 'Novo Cliente'}
                description={empresaId ? 'Atualize os dados do cliente' : 'Cadastre um novo cliente'}
            />

            {/* Form */}
            <form onSubmit={handleSubmit}>
                <Card className="shadow-none">
                    <CardContent className="space-y-8 pt-6">
                        {error && (
                            <Alert variant="destructive">
                                <AlertCircle />
                                <AlertDescription>{error}</AlertDescription>
                            </Alert>
                        )}

                        {/* Tipo de Pessoa */}
                        <div>
                            <h3 className="mb-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Tipo de Cadastro</h3>
                            <div className="flex gap-3">
                                <button
                                    type="button"
                                    onClick={() => setFormData({ ...formData, tipo_pessoa: 'PJ' })}
                                    className={cn(
                                        'rounded-md border px-4 py-2.5 text-xs font-semibold uppercase tracking-wide transition-all',
                                        formData.tipo_pessoa === 'PJ' ? 'border-primary bg-primary/10 text-primary' : 'border-border text-muted-foreground hover:border-muted-foreground/40'
                                    )}
                                >
                                    <Building2 size={14} className="mr-2 inline" />
                                    Pessoa Jurídica
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setFormData({ ...formData, tipo_pessoa: 'PF' })}
                                    className={cn(
                                        'rounded-md border px-4 py-2.5 text-xs font-semibold uppercase tracking-wide transition-all',
                                        formData.tipo_pessoa === 'PF' ? 'border-primary bg-primary/10 text-primary' : 'border-border text-muted-foreground hover:border-muted-foreground/40'
                                    )}
                                >
                                    <User size={14} className="mr-2 inline" />
                                    Pessoa Física
                                </button>
                            </div>
                        </div>

                        {/* Dados Básicos */}
                        <div>
                            <h3 className="mb-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                {formData.tipo_pessoa === 'PJ' ? 'Dados da Empresa' : 'Dados Pessoais'}
                            </h3>
                            <div className="grid gap-4 md:grid-cols-2">
                                {formData.tipo_pessoa === 'PJ' ? (
                                    <>
                                        {/* CNPJ com busca */}
                                        <div className="space-y-2">
                                            <Label htmlFor="empresa-cnpj">CNPJ *</Label>
                                            <div className="relative">
                                                <Input
                                                    id="empresa-cnpj"
                                                    type="text"
                                                    required
                                                    placeholder="00.000.000/0000-00"
                                                    className="h-11 pr-12 font-mono"
                                                    value={formData.cnpj}
                                                    onChange={e => setFormData({ ...formData, cnpj: maskCNPJ(e.target.value) })}
                                                />
                                                <button
                                                    type="button"
                                                    onClick={fetchCNPJ}
                                                    disabled={fetchingCNPJ}
                                                    className="absolute right-2 top-1/2 -translate-y-1/2 rounded-md p-2 text-primary transition-all hover:bg-primary/10 disabled:opacity-50"
                                                    title="Buscar dados do CNPJ"
                                                >
                                                    {fetchingCNPJ ? (
                                                        <Loader2 size={18} className="animate-spin" />
                                                    ) : (
                                                        <Search size={18} />
                                                    )}
                                                </button>
                                            </div>
                                        </div>

                                        <div className="space-y-2">
                                            <Label htmlFor="empresa-ie">Inscrição Estadual</Label>
                                            <Input
                                                id="empresa-ie"
                                                type="text"
                                                placeholder="Isento ou número"
                                                className="h-11"
                                                value={formData.ie}
                                                onChange={e => setFormData({ ...formData, ie: e.target.value })}
                                            />
                                        </div>

                                        <div className="space-y-2">
                                            <Label htmlFor="empresa-razao-social">Razão Social *</Label>
                                            <Input
                                                id="empresa-razao-social"
                                                type="text"
                                                required
                                                placeholder="Razão Social da Empresa"
                                                className="h-11"
                                                value={formData.razao_social}
                                                onChange={e => setFormData({ ...formData, razao_social: e.target.value })}
                                            />
                                        </div>

                                        <div className="space-y-2">
                                            <Label htmlFor="empresa-nome-fantasia">Nome Fantasia</Label>
                                            <Input
                                                id="empresa-nome-fantasia"
                                                type="text"
                                                placeholder="Nome comercial"
                                                className="h-11"
                                                value={formData.nome_fantasia}
                                                onChange={e => setFormData({ ...formData, nome_fantasia: e.target.value })}
                                            />
                                        </div>
                                    </>
                                ) : (
                                    <>
                                        {/* CPF */}
                                        <div className="space-y-2">
                                            <Label htmlFor="empresa-cpf">CPF *</Label>
                                            <Input
                                                id="empresa-cpf"
                                                type="text"
                                                required
                                                placeholder="000.000.000-00"
                                                className="h-11 font-mono"
                                                value={formData.cpf}
                                                onChange={e => setFormData({ ...formData, cpf: maskCPF(e.target.value) })}
                                            />
                                        </div>

                                        <div className="space-y-2">
                                            <Label htmlFor="empresa-nome-completo">Nome Completo *</Label>
                                            <Input
                                                id="empresa-nome-completo"
                                                type="text"
                                                required
                                                placeholder="Nome completo"
                                                className="h-11"
                                                value={formData.nome_completo}
                                                onChange={e => setFormData({ ...formData, nome_completo: e.target.value })}
                                            />
                                        </div>
                                    </>
                                )}

                                <div className="space-y-2">
                                    <Label htmlFor="empresa-email">E-mail *</Label>
                                    <Input
                                        id="empresa-email"
                                        type="email"
                                        required
                                        placeholder="contato@empresa.com.br"
                                        className="h-11"
                                        value={formData.email}
                                        onChange={e => setFormData({ ...formData, email: e.target.value })}
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="empresa-telefone">Telefone</Label>
                                    <Input
                                        id="empresa-telefone"
                                        type="text"
                                        placeholder="(00) 00000-0000"
                                        className="h-11"
                                        value={formData.telefone}
                                        onChange={e => setFormData({ ...formData, telefone: maskTelefone(e.target.value) })}
                                    />
                                </div>
                            </div>
                        </div>

                        {/* Endereço */}
                        <div className="border-t border-border pt-6">
                            <h3 className="mb-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Endereço</h3>
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                <div className="space-y-2">
                                    <Label htmlFor="empresa-cep">CEP</Label>
                                    <div className="relative">
                                        <Input
                                            id="empresa-cep"
                                            type="text"
                                            placeholder="00000-000"
                                            className="h-11"
                                            value={formData.cep}
                                            onChange={e => handleCEPChange(e.target.value)}
                                        />
                                        {fetchingCEP && (
                                            <Loader2 size={16} className="absolute right-4 top-1/2 -translate-y-1/2 animate-spin text-primary" />
                                        )}
                                    </div>
                                </div>

                                <div className="space-y-2 sm:col-span-2 lg:col-span-2">
                                    <Label htmlFor="empresa-logradouro">Logradouro</Label>
                                    <Input
                                        id="empresa-logradouro"
                                        type="text"
                                        placeholder="Rua, Avenida..."
                                        className="h-11"
                                        value={formData.logradouro}
                                        onChange={e => setFormData({ ...formData, logradouro: e.target.value })}
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="empresa-numero">Número</Label>
                                    <Input
                                        id="empresa-numero"
                                        type="text"
                                        placeholder="123"
                                        className="h-11"
                                        value={formData.numero}
                                        onChange={e => setFormData({ ...formData, numero: e.target.value })}
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="empresa-bairro">Bairro</Label>
                                    <Input
                                        id="empresa-bairro"
                                        type="text"
                                        placeholder="Centro"
                                        className="h-11"
                                        value={formData.bairro}
                                        onChange={e => setFormData({ ...formData, bairro: e.target.value })}
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="empresa-cidade">Cidade</Label>
                                    <Input
                                        id="empresa-cidade"
                                        type="text"
                                        placeholder="São Paulo"
                                        className="h-11"
                                        value={formData.cidade}
                                        onChange={e => setFormData({ ...formData, cidade: e.target.value })}
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="empresa-uf">UF</Label>
                                    <Input
                                        id="empresa-uf"
                                        type="text"
                                        maxLength={2}
                                        placeholder="SP"
                                        className="h-11 uppercase"
                                        value={formData.uf}
                                        onChange={e => setFormData({ ...formData, uf: e.target.value.toUpperCase() })}
                                    />
                                </div>
                            </div>
                        </div>

                        {/* Status */}
                        <div className="border-t border-border pt-6">
                            <h3 className="mb-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Status</h3>
                            <div className="flex gap-3">
                                <button
                                    type="button"
                                    onClick={() => setFormData({ ...formData, ativo: true })}
                                    className={cn(
                                        'rounded-md border px-4 py-2.5 text-xs font-semibold uppercase tracking-wide transition-all',
                                        formData.ativo ? 'border-success bg-success/10 text-success' : 'border-border text-muted-foreground hover:border-muted-foreground/40'
                                    )}
                                >
                                    Ativa
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setFormData({ ...formData, ativo: false })}
                                    className={cn(
                                        'rounded-md border px-4 py-2.5 text-xs font-semibold uppercase tracking-wide transition-all',
                                        !formData.ativo ? 'border-destructive bg-destructive/10 text-destructive' : 'border-border text-muted-foreground hover:border-muted-foreground/40'
                                    )}
                                >
                                    Inativa
                                </button>
                            </div>
                        </div>

                        {/* Armazenamento */}
                        <div className="border-t border-border pt-6">
                            <h3 className="mb-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Armazenamento</h3>
                            <p className="mb-4 text-xs text-muted-foreground">Sobrepõe o limite do plano contratado (exceção pontual pra essa empresa)</p>
                            <div className="max-w-xs space-y-2">
                                <Input
                                    type="number"
                                    min="1"
                                    step="0.1"
                                    placeholder="Usar limite do plano"
                                    className="h-11"
                                    value={formData.limite_armazenamento_gb_customizado}
                                    onChange={e => setFormData({ ...formData, limite_armazenamento_gb_customizado: e.target.value })}
                                />
                                <p className="text-xs text-muted-foreground">GB. Deixe vazio para usar o limite do plano ativo</p>
                            </div>
                        </div>

                        {/* Usuário Administrador (apenas para criação) */}
                        {!empresaId && (
                            <div className="border-t border-border pt-6">
                                <label className="mb-4 flex items-center gap-3 cursor-pointer">
                                    <button
                                        type="button"
                                        role="switch"
                                        aria-checked={criarUsuario}
                                        onClick={() => setCriarUsuario(!criarUsuario)}
                                        className={cn('relative h-6 w-12 rounded-full transition-colors', criarUsuario ? 'bg-primary' : 'bg-muted')}
                                    >
                                        <span className={cn('absolute top-0.5 size-5 rounded-full bg-white shadow-md transition-transform', criarUsuario ? 'translate-x-6' : 'translate-x-0.5')} />
                                    </button>
                                    <span className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                        Criar usuário administrador da empresa
                                    </span>
                                </label>

                                {criarUsuario && (
                                    <div className="rounded-xl border border-dashed border-border bg-muted/30 p-4 lg:p-6">
                                        <div className="mb-4 flex items-center gap-3">
                                            <div className="flex size-9 items-center justify-center rounded-lg bg-success/10 text-success">
                                                <User size={18} />
                                            </div>
                                            <div>
                                                <p className="text-sm font-semibold">Usuário Proprietário</p>
                                                <p className="text-xs text-muted-foreground">Este usuário terá acesso completo à empresa</p>
                                            </div>
                                        </div>

                                        <div className="grid gap-4 md:grid-cols-3">
                                            <div className="space-y-2">
                                                <Label htmlFor="empresa-usuario-nome">Nome *</Label>
                                                <Input
                                                    id="empresa-usuario-nome"
                                                    type="text"
                                                    required={criarUsuario}
                                                    placeholder="Nome do usuário"
                                                    className="h-11 bg-card"
                                                    value={usuarioData.usuario_nome}
                                                    onChange={e => setUsuarioData({ ...usuarioData, usuario_nome: e.target.value })}
                                                />
                                            </div>

                                            <div className="space-y-2">
                                                <Label htmlFor="empresa-usuario-email">E-mail *</Label>
                                                <Input
                                                    id="empresa-usuario-email"
                                                    type="email"
                                                    required={criarUsuario}
                                                    placeholder="email@usuario.com"
                                                    className="h-11 bg-card"
                                                    value={usuarioData.usuario_email}
                                                    onChange={e => setUsuarioData({ ...usuarioData, usuario_email: e.target.value })}
                                                />
                                            </div>

                                            <div className="space-y-2">
                                                <Label htmlFor="empresa-usuario-senha">Senha *</Label>
                                                <div className="relative">
                                                    <Input
                                                        id="empresa-usuario-senha"
                                                        type={showPassword ? 'text' : 'password'}
                                                        required={criarUsuario}
                                                        placeholder="Mínimo 6 caracteres"
                                                        className="h-11 bg-card pr-10"
                                                        value={usuarioData.usuario_senha}
                                                        onChange={e => setUsuarioData({ ...usuarioData, usuario_senha: e.target.value })}
                                                    />
                                                    <button
                                                        type="button"
                                                        onClick={() => setShowPassword(!showPassword)}
                                                        className="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                                                    >
                                                        {showPassword ? <EyeOff size={18} /> : <Eye size={18} />}
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                )}
                            </div>
                        )}
                    </CardContent>

                    <div className="flex justify-end gap-3 border-t border-border bg-muted/30 px-6 py-4">
                        <Button type="button" variant="outline" onClick={onBack}>
                            Cancelar
                        </Button>
                        <Button type="submit" disabled={saving}>
                            {saving ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                            {empresaId ? 'Atualizar' : 'Cadastrar'}
                        </Button>
                    </div>
                </Card>
            </form>
        </div>
    );
};

export default EmpresaFormPage;
