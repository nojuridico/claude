import React, { useState, useEffect, useRef } from 'react';
import { Save, Loader2, AlertCircle, Search, Check, DollarSign, ChevronDown } from 'lucide-react';
import { assinaturaService, empresaService, planoService, pagamentoService } from '../services/api';
import { useToast } from '../components/ToastProvider';
import { Card, CardContent } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface Empresa { id: number; razao_social: string; cnpj?: string; ativo: boolean; }
interface Plano { id: number; nome: string; valor: number; duracao: number; ativo: boolean; }

interface AssinaturaFormPageProps {
    assinaturaId?: number | null;
    onBack: () => void;
    onSaved: () => void;
}

// Componente de Select Pesquisável
const SearchableSelect: React.FC<{
    options: { id: number; label: string; sublabel?: string }[];
    value: string;
    onChange: (value: string) => void;
    placeholder: string;
    required?: boolean;
}> = ({ options, value, onChange, placeholder, required }) => {
    const [isOpen, setIsOpen] = useState(false);
    const [search, setSearch] = useState('');
    const containerRef = useRef<HTMLDivElement>(null);

    const selectedOption = options.find(o => o.id.toString() === value);

    const filteredOptions = options.filter(o =>
        o.label.toLowerCase().includes(search.toLowerCase()) ||
        (o.sublabel && o.sublabel.toLowerCase().includes(search.toLowerCase()))
    );

    useEffect(() => {
        const handleClickOutside = (e: MouseEvent) => {
            if (containerRef.current && !containerRef.current.contains(e.target as Node)) {
                setIsOpen(false);
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    return (
        <div ref={containerRef} className="relative">
            <button
                type="button"
                onClick={() => setIsOpen(!isOpen)}
                className="flex h-9 w-full items-center justify-between rounded-md border border-input bg-transparent px-3 text-left text-sm shadow-xs outline-none focus:border-ring focus:ring-[3px] focus:ring-ring/50"
            >
                <span className={selectedOption ? 'text-foreground' : 'text-muted-foreground'}>
                    {selectedOption ? selectedOption.label : placeholder}
                </span>
                <ChevronDown size={16} className={cn('text-muted-foreground transition-transform', isOpen && 'rotate-180')} />
            </button>

            {/* Hidden input for form validation */}
            <input type="hidden" value={value} required={required} />

            {isOpen && (
                <div className="absolute z-50 mt-2 w-full overflow-hidden rounded-md border border-border bg-card shadow-lg">
                    <div className="border-b border-border p-2">
                        <div className="relative">
                            <Search size={14} className="absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                            <input
                                type="text"
                                placeholder="Pesquisar..."
                                className="w-full rounded-md bg-muted py-2 pl-9 pr-3 text-sm outline-none"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                autoFocus
                            />
                        </div>
                    </div>
                    <div className="max-h-48 overflow-y-auto">
                        {filteredOptions.length === 0 ? (
                            <div className="p-4 text-center text-sm text-muted-foreground">Nenhum resultado</div>
                        ) : (
                            filteredOptions.map(option => (
                                <button
                                    key={option.id}
                                    type="button"
                                    onClick={() => {
                                        onChange(option.id.toString());
                                        setIsOpen(false);
                                        setSearch('');
                                    }}
                                    className={cn(
                                        'flex w-full items-center justify-between px-4 py-3 text-left hover:bg-muted',
                                        value === option.id.toString() && 'bg-primary/5'
                                    )}
                                >
                                    <div>
                                        <p className="text-sm font-semibold text-foreground">{option.label}</p>
                                        {option.sublabel && <p className="text-[10px] text-muted-foreground">{option.sublabel}</p>}
                                    </div>
                                    {value === option.id.toString() && <Check size={16} className="text-primary" />}
                                </button>
                            ))
                        )}
                    </div>
                </div>
            )}
        </div>
    );
};

const AssinaturaFormPage: React.FC<AssinaturaFormPageProps> = ({ assinaturaId, onBack, onSaved }) => {
    const toast = useToast();
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const [empresas, setEmpresas] = useState<Empresa[]>([]);
    const [planos, setPlanos] = useState<Plano[]>([]);

    const [formData, setFormData] = useState({
        empresa_id: '',
        plano_id: '',
        data_inicio: new Date().toISOString().split('T')[0],
        data_fim: '',
        valor_plano: '0,00',
        ativo: true,
    });

    // Dados do pagamento
    const [registrarPagamento, setRegistrarPagamento] = useState(false);
    const [pagamentoData, setPagamentoData] = useState({
        data_pagamento: new Date().toISOString().split('T')[0],
        valor_pago: '0,00',
        forma_pagamento: 'pix',
        observacao: '',
    });

    useEffect(() => {
        loadOptions();
        if (assinaturaId) {
            loadAssinatura();
        }
    }, [assinaturaId]);

    const loadOptions = async () => {
        try {
            const [empresaRes, planoRes] = await Promise.all([
                empresaService.list(),
                planoService.list(),
            ]);
            setEmpresas(empresaRes.data.data || empresaRes.data);
            setPlanos(planoRes.data.data || planoRes.data);
        } catch (error) {
            toast.error('Erro ao carregar', 'Não foi possível carregar empresas e planos');
        }
    };

    const loadAssinatura = async () => {
        setLoading(true);
        try {
            const response = await assinaturaService.get(assinaturaId!);
            const assinatura = response.data.data || response.data;
            setFormData({
                empresa_id: assinatura.empresa_id?.toString() || '',
                plano_id: assinatura.plano_id?.toString() || '',
                data_inicio: assinatura.data_inicio || '',
                data_fim: assinatura.data_fim || '',
                valor_plano: (parseFloat(assinatura.valor_plano) || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }),
                ativo: assinatura.ativo ?? true,
            });
        } catch (error) {
            setError('Erro ao carregar assinatura');
            toast.error('Erro ao carregar', 'Não foi possível carregar os dados da assinatura');
        } finally {
            setLoading(false);
        }
    };

    // Máscara de moeda
    const maskCurrency = (value: string) => {
        let digits = value.replace(/\D/g, '');
        let num = parseInt(digits) || 0;
        return (num / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    };

    const parseCurrency = (value: string) => {
        return parseFloat(value.replace(/\./g, '').replace(',', '.')) || 0;
    };

    const handlePlanoChange = (planoId: string) => {
        const plano = planos.find(p => p.id.toString() === planoId);
        if (plano) {
            const dataInicio = new Date(formData.data_inicio || new Date());
            const dataFim = new Date(dataInicio);
            dataFim.setDate(dataFim.getDate() + plano.duracao);

            // Garantir que o valor seja tratado como número
            const valorNumerico = typeof plano.valor === 'string'
                ? parseFloat(plano.valor)
                : plano.valor;
            const valorFormatado = valorNumerico.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

            setFormData({
                ...formData,
                plano_id: planoId,
                data_fim: dataFim.toISOString().split('T')[0],
                valor_plano: valorFormatado,
            });

            // Atualiza também o valor do pagamento
            setPagamentoData({
                ...pagamentoData,
                valor_pago: valorFormatado,
            });
        } else {
            setFormData({ ...formData, plano_id: planoId });
        }
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError('');
        setSaving(true);

        try {
            const valorEmReais = parseCurrency(formData.valor_plano);

            const payload: any = {
                empresa_id: parseInt(formData.empresa_id),
                plano_id: parseInt(formData.plano_id),
                data_inicio: formData.data_inicio,
                data_fim: formData.data_fim,
                valor_plano: valorEmReais,
                ativo: formData.ativo,
            };

            let assinaturaResponse;
            if (assinaturaId) {
                assinaturaResponse = await assinaturaService.update(assinaturaId, payload);
                toast.success('Assinatura atualizada', 'Os dados foram salvos com sucesso');
            } else {
                assinaturaResponse = await assinaturaService.create(payload);
                toast.success('Assinatura cadastrada', 'Nova assinatura adicionada com sucesso');
            }

            // Se marcou para registrar pagamento
            if (registrarPagamento) {
                const assinaturaIdFinal = assinaturaId || assinaturaResponse.data.id || assinaturaResponse.data.data?.id;

                const pagamentoPayload = {
                    assinatura_id: assinaturaIdFinal,
                    data_pagamento: pagamentoData.data_pagamento,
                    valor_pago: parseCurrency(pagamentoData.valor_pago),
                    forma_pagamento: pagamentoData.forma_pagamento,
                    observacao: pagamentoData.observacao || null,
                };

                await pagamentoService.create(pagamentoPayload);
                toast.success('Pagamento registrado', 'O pagamento foi registrado com sucesso');
            }

            onSaved();
        } catch (error: any) {
            const errorMsg = error.response?.data?.message || 'Erro ao salvar';
            setError(errorMsg);
            toast.error('Erro ao salvar', errorMsg);
        } finally {
            setSaving(false);
        }
    };

    const displayCurrency = (value: string) => {
        const num = parseCurrency(value);
        return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(num);
    };

    if (loading) {
        return (
            <div className="flex items-center justify-center h-64">
                <div className="text-center">
                    <Loader2 size={32} className="mx-auto mb-4 animate-spin text-primary" />
                    <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Carregando...</p>
                </div>
            </div>
        );
    }

    const empresaOptions = empresas.filter(e => e.ativo !== false).map(e => ({
        id: e.id,
        label: e.razao_social,
        sublabel: e.cnpj || undefined
    }));
    const planoOptions = planos.filter(p => p.ativo !== false).map(p => ({
        id: p.id,
        label: p.nome,
        sublabel: `R$ ${(typeof p.valor === 'string' ? parseFloat(p.valor) : p.valor).toLocaleString('pt-BR', { minimumFractionDigits: 2 })} / ${p.duracao} dias`
    }));

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                level="section"
                onBack={onBack}
                title={assinaturaId ? 'Editar Assinatura' : 'Nova Assinatura'}
                description={assinaturaId ? 'Atualize os dados da assinatura' : 'Configure uma nova assinatura'}
            />

            {/* Form */}
            <Card className="shadow-none">
                <CardContent className="p-6 lg:p-8">
                    <form onSubmit={handleSubmit} className="space-y-8">
                        {error && (
                            <Alert variant="destructive">
                                <AlertCircle />
                                <AlertDescription>{error}</AlertDescription>
                            </Alert>
                        )}

                        {/* Dados da Assinatura */}
                        <div>
                            <h3 className="mb-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Dados da Assinatura</h3>
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <div className="space-y-2">
                                    <Label>Empresa *</Label>
                                    <SearchableSelect
                                        options={empresaOptions}
                                        value={formData.empresa_id}
                                        onChange={(v) => setFormData({ ...formData, empresa_id: v })}
                                        placeholder="Selecione a empresa..."
                                        required
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label>Plano *</Label>
                                    <SearchableSelect
                                        options={planoOptions}
                                        value={formData.plano_id}
                                        onChange={handlePlanoChange}
                                        placeholder="Selecione o plano..."
                                        required
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="data_inicio">Data Início *</Label>
                                    <Input
                                        id="data_inicio"
                                        type="date"
                                        required
                                        value={formData.data_inicio}
                                        onChange={e => setFormData({ ...formData, data_inicio: e.target.value })}
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="data_fim">Data Fim *</Label>
                                    <Input
                                        id="data_fim"
                                        type="date"
                                        required
                                        value={formData.data_fim}
                                        onChange={e => setFormData({ ...formData, data_fim: e.target.value })}
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="valor_plano">Valor (R$) *</Label>
                                    <Input
                                        id="valor_plano"
                                        type="text"
                                        inputMode="numeric"
                                        required
                                        placeholder="0,00"
                                        value={formData.valor_plano}
                                        onChange={e => setFormData({ ...formData, valor_plano: maskCurrency(e.target.value) })}
                                    />
                                    {formData.valor_plano && formData.valor_plano !== '0,00' && (
                                        <p className="text-xs font-medium text-primary">{displayCurrency(formData.valor_plano)}</p>
                                    )}
                                </div>

                                <div className="space-y-2">
                                    <Label>Status</Label>
                                    <div className="flex gap-2">
                                        <Button
                                            type="button"
                                            variant={formData.ativo ? 'default' : 'outline'}
                                            className={cn(!formData.ativo && 'text-muted-foreground')}
                                            onClick={() => setFormData({ ...formData, ativo: true })}
                                        >
                                            Ativa
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            className={cn(!formData.ativo && 'border-destructive text-destructive hover:bg-destructive/10')}
                                            onClick={() => setFormData({ ...formData, ativo: false })}
                                        >
                                            Inativa
                                        </Button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {/* Registro de Pagamento */}
                        <div className="border-t border-border pt-8">
                            <label className="flex w-fit items-center gap-3 cursor-pointer">
                                <button
                                    type="button"
                                    role="switch"
                                    aria-checked={registrarPagamento}
                                    onClick={() => setRegistrarPagamento(v => !v)}
                                    className={cn('relative h-6 w-11 shrink-0 rounded-full transition-colors', registrarPagamento ? 'bg-primary' : 'bg-muted')}
                                >
                                    <span className={cn('absolute top-0.5 size-5 rounded-full bg-white shadow-sm transition-transform', registrarPagamento ? 'translate-x-[22px]' : 'translate-x-0.5')} />
                                </button>
                                <span className="text-sm font-medium">Registrar pagamento</span>
                            </label>

                            {registrarPagamento && (
                                <Card className="mt-4 border-dashed shadow-none">
                                    <CardContent className="p-4 lg:p-6">
                                        <div className="mb-4 flex items-center gap-3">
                                            <div className="flex size-9 items-center justify-center rounded-lg bg-success/10 text-success">
                                                <DollarSign size={18} />
                                            </div>
                                            <div>
                                                <p className="text-sm font-semibold">Dados do Pagamento</p>
                                                <p className="text-xs text-muted-foreground">Registre o pagamento desta assinatura</p>
                                            </div>
                                        </div>

                                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
                                            <div className="space-y-2">
                                                <Label htmlFor="data_pagamento">Data Pagamento *</Label>
                                                <Input
                                                    id="data_pagamento"
                                                    type="date"
                                                    required={registrarPagamento}
                                                    value={pagamentoData.data_pagamento}
                                                    onChange={e => setPagamentoData({ ...pagamentoData, data_pagamento: e.target.value })}
                                                />
                                            </div>

                                            <div className="space-y-2">
                                                <Label htmlFor="valor_pago">Valor Pago *</Label>
                                                <Input
                                                    id="valor_pago"
                                                    type="text"
                                                    inputMode="numeric"
                                                    required={registrarPagamento}
                                                    placeholder="0,00"
                                                    value={pagamentoData.valor_pago}
                                                    onChange={e => setPagamentoData({ ...pagamentoData, valor_pago: maskCurrency(e.target.value) })}
                                                />
                                            </div>

                                            <div className="space-y-2">
                                                <Label htmlFor="forma_pagamento">Forma de Pagamento *</Label>
                                                <select
                                                    id="forma_pagamento"
                                                    required={registrarPagamento}
                                                    className="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus:border-ring focus:ring-[3px] focus:ring-ring/50"
                                                    value={pagamentoData.forma_pagamento}
                                                    onChange={e => setPagamentoData({ ...pagamentoData, forma_pagamento: e.target.value })}
                                                >
                                                    <option value="pix">PIX</option>
                                                    <option value="boleto">Boleto</option>
                                                    <option value="cartao_credito">Cartão de Crédito</option>
                                                    <option value="cartao_debito">Cartão de Débito</option>
                                                    <option value="transferencia">Transferência</option>
                                                    <option value="dinheiro">Dinheiro</option>
                                                </select>
                                            </div>

                                            <div className="space-y-2">
                                                <Label htmlFor="obs_pagamento">Observação</Label>
                                                <Input
                                                    id="obs_pagamento"
                                                    type="text"
                                                    placeholder="Opcional"
                                                    value={pagamentoData.observacao}
                                                    onChange={e => setPagamentoData({ ...pagamentoData, observacao: e.target.value })}
                                                />
                                            </div>
                                        </div>
                                    </CardContent>
                                </Card>
                            )}
                        </div>

                        {/* Botões */}
                        <div className="flex flex-col justify-end gap-3 border-t border-border pt-6 sm:flex-row">
                            <Button type="button" variant="outline" onClick={onBack}>
                                Cancelar
                            </Button>
                            <Button type="submit" disabled={saving}>
                                {saving ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                                {assinaturaId ? 'Atualizar' : 'Cadastrar'}
                            </Button>
                        </div>
                    </form>
                </CardContent>
            </Card>
        </div>
    );
};

export default AssinaturaFormPage;
