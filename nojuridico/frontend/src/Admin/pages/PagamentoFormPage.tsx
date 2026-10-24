import React, { useState, useEffect, useRef } from 'react';
import { Save, Loader2, AlertCircle, Search, Check, ChevronDown } from 'lucide-react';
import { pagamentoService, assinaturaService, planoService } from '../services/api';
import { useToast } from '../components/ToastProvider';
import { Card, CardContent } from '../../components/ui/card';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Textarea } from '../../components/ui/textarea';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface Assinatura {
    id: number;
    empresa?: { razao_social: string; cnpj?: string };
    plano?: { nome: string };
    valor_plano: number;
}
interface Plano { id: number; nome: string; valor: number; }

interface PagamentoFormPageProps {
    pagamentoId?: number | null;
    onBack: () => void;
    onSaved: () => void;
}

const formasPagamento = [
    { value: 'pix', label: 'PIX' },
    { value: 'boleto', label: 'Boleto' },
    { value: 'cartao_credito', label: 'Cartão de Crédito' },
    { value: 'cartao_debito', label: 'Cartão de Débito' },
    { value: 'transferencia', label: 'Transferência' },
    { value: 'dinheiro', label: 'Dinheiro' },
];

// Componente de Select Pesquisável
const SearchableSelect: React.FC<{
    options: { id: number | string; label: string; sublabel?: string }[];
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
                <div className="min-w-0 flex-1">
                    {selectedOption ? (
                        <>
                            <span className="block truncate text-foreground">{selectedOption.label}</span>
                            {selectedOption.sublabel && (
                                <span className="block truncate text-[10px] text-muted-foreground">{selectedOption.sublabel}</span>
                            )}
                        </>
                    ) : (
                        <span className="text-muted-foreground">{placeholder}</span>
                    )}
                </div>
                <ChevronDown size={16} className={cn('ml-2 shrink-0 text-muted-foreground transition-transform', isOpen && 'rotate-180')} />
            </button>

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
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm font-semibold text-foreground">{option.label}</p>
                                        {option.sublabel && <p className="truncate text-[10px] text-muted-foreground">{option.sublabel}</p>}
                                    </div>
                                    {value === option.id.toString() && <Check size={16} className="ml-2 shrink-0 text-primary" />}
                                </button>
                            ))
                        )}
                    </div>
                </div>
            )}
        </div>
    );
};

const PagamentoFormPage: React.FC<PagamentoFormPageProps> = ({ pagamentoId, onBack, onSaved }) => {
    const toast = useToast();
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const [assinaturas, setAssinaturas] = useState<Assinatura[]>([]);
    const [planos, setPlanos] = useState<Plano[]>([]);

    const [formData, setFormData] = useState({
        assinatura_id: '',
        plano_id: '',
        forma_pagamento: 'pix',
        valor: '0,00',
        desconto: '0,00',
        valor_pago: '0,00',
        data_pagamento: new Date().toISOString().split('T')[0],
        observacao: '',
    });

    useEffect(() => {
        loadOptions();
        if (pagamentoId) {
            loadPagamento();
        }
    }, [pagamentoId]);

    const loadOptions = async () => {
        try {
            const [assinaturaRes, planoRes] = await Promise.all([
                assinaturaService.list(),
                planoService.list(),
            ]);
            setAssinaturas(assinaturaRes.data.data || assinaturaRes.data);
            setPlanos(planoRes.data.data || planoRes.data);
        } catch (error) {
            toast.error('Erro ao carregar', 'Não foi possível carregar assinaturas e planos');
        }
    };

    const loadPagamento = async () => {
        setLoading(true);
        try {
            const response = await pagamentoService.get(pagamentoId!);
            const pagamento = response.data.data || response.data;
            setFormData({
                assinatura_id: pagamento.assinatura_id?.toString() || '',
                plano_id: pagamento.plano_id?.toString() || '',
                forma_pagamento: pagamento.forma_pagamento || 'pix',
                valor: formatToDisplay(pagamento.valor),
                desconto: formatToDisplay(pagamento.desconto),
                valor_pago: formatToDisplay(pagamento.valor_pago),
                data_pagamento: pagamento.data_pagamento || '',
                observacao: pagamento.observacao || '',
            });
        } catch (error) {
            setError('Erro ao carregar pagamento');
            toast.error('Erro ao carregar', 'Não foi possível carregar os dados do pagamento');
        } finally {
            setLoading(false);
        }
    };

    // Formatação de moeda
    const formatToDisplay = (value: number | string) => {
        const num = typeof value === 'string' ? parseFloat(value) || 0 : value;
        return num.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    };

    const maskCurrency = (value: string) => {
        let digits = value.replace(/\D/g, '');
        let num = parseInt(digits) || 0;
        return (num / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    };

    const parseCurrency = (value: string) => {
        return parseFloat(value.replace(/\./g, '').replace(',', '.')) || 0;
    };

    const displayCurrency = (value: string) => {
        const num = parseCurrency(value);
        return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(num);
    };

    // Quando seleciona assinatura, preenche plano e valor
    const handleAssinaturaChange = (assinaturaId: string) => {
        const assinatura = assinaturas.find(a => a.id.toString() === assinaturaId);
        if (assinatura) {
            const valorFormatado = formatToDisplay(assinatura.valor_plano || 0);
            setFormData({
                ...formData,
                assinatura_id: assinaturaId,
                plano_id: assinatura.plano?.nome ? planos.find(p => p.nome === assinatura.plano?.nome)?.id.toString() || '' : '',
                valor: valorFormatado,
                valor_pago: valorFormatado,
            });
        } else {
            setFormData({ ...formData, assinatura_id: assinaturaId });
        }
    };

    // Calcula valor pago automaticamente
    const handleValorChange = (value: string) => {
        const maskedValue = maskCurrency(value);
        const valorNum = parseCurrency(maskedValue);
        const descontoNum = parseCurrency(formData.desconto);
        const valorPago = Math.max(0, valorNum - descontoNum);

        setFormData({
            ...formData,
            valor: maskedValue,
            valor_pago: formatToDisplay(valorPago),
        });
    };

    const handleDescontoChange = (value: string) => {
        const maskedValue = maskCurrency(value);
        const valorNum = parseCurrency(formData.valor);
        const descontoNum = parseCurrency(maskedValue);
        const valorPago = Math.max(0, valorNum - descontoNum);

        setFormData({
            ...formData,
            desconto: maskedValue,
            valor_pago: formatToDisplay(valorPago),
        });
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError('');
        setSaving(true);

        try {
            const payload = {
                assinatura_id: parseInt(formData.assinatura_id),
                plano_id: parseInt(formData.plano_id) || null,
                forma_pagamento: formData.forma_pagamento,
                valor: parseCurrency(formData.valor),
                desconto: parseCurrency(formData.desconto),
                valor_pago: parseCurrency(formData.valor_pago),
                data_pagamento: formData.data_pagamento || null,
                observacao: formData.observacao || null,
            };

            if (pagamentoId) {
                await pagamentoService.update(pagamentoId, payload);
                toast.success('Pagamento atualizado', 'Os dados foram salvos com sucesso');
            } else {
                await pagamentoService.create(payload);
                toast.success('Pagamento registrado', 'Novo pagamento adicionado com sucesso');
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

    const assinaturaOptions = assinaturas.map(a => ({
        id: a.id,
        label: a.empresa?.razao_social || `Assinatura #${a.id}`,
        sublabel: a.empresa?.cnpj ? `${a.empresa.cnpj} • ${a.plano?.nome || ''}` : a.plano?.nome
    }));

    const planoOptions = planos.map(p => ({
        id: p.id,
        label: p.nome,
        sublabel: `R$ ${p.valor.toLocaleString('pt-BR', { minimumFractionDigits: 2 })}`
    }));

    const formaPagamentoOptions = formasPagamento.map(f => ({
        id: f.value,
        label: f.label
    }));

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                level="section"
                onBack={onBack}
                title={pagamentoId ? 'Editar Pagamento' : 'Novo Pagamento'}
                description={pagamentoId ? 'Atualize os dados do pagamento' : 'Registre um novo pagamento'}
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

                        {/* Dados do Pagamento */}
                        <div>
                            <h3 className="mb-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Dados do Pagamento</h3>
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <div className="space-y-2">
                                    <Label>Assinatura *</Label>
                                    <SearchableSelect
                                        options={assinaturaOptions}
                                        value={formData.assinatura_id}
                                        onChange={handleAssinaturaChange}
                                        placeholder="Selecione a assinatura..."
                                        required
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label>Plano</Label>
                                    <SearchableSelect
                                        options={planoOptions}
                                        value={formData.plano_id}
                                        onChange={(v) => setFormData({ ...formData, plano_id: v })}
                                        placeholder="Selecione o plano..."
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label>Forma de Pagamento *</Label>
                                    <SearchableSelect
                                        options={formaPagamentoOptions}
                                        value={formData.forma_pagamento}
                                        onChange={(v) => setFormData({ ...formData, forma_pagamento: v })}
                                        placeholder="Selecione a forma de pagamento..."
                                        required
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="data_pagamento">Data do Pagamento</Label>
                                    <Input
                                        id="data_pagamento"
                                        type="date"
                                        value={formData.data_pagamento}
                                        onChange={e => setFormData({ ...formData, data_pagamento: e.target.value })}
                                    />
                                </div>
                            </div>
                        </div>

                        {/* Valores */}
                        <div className="border-t border-border pt-8">
                            <h3 className="mb-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Valores</h3>
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                                <div className="space-y-2">
                                    <Label htmlFor="valor">Valor (R$) *</Label>
                                    <Input
                                        id="valor"
                                        type="text"
                                        inputMode="numeric"
                                        required
                                        placeholder="0,00"
                                        value={formData.valor}
                                        onChange={e => handleValorChange(e.target.value)}
                                    />
                                    {formData.valor && formData.valor !== '0,00' && (
                                        <p className="text-xs font-medium text-muted-foreground">{displayCurrency(formData.valor)}</p>
                                    )}
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="desconto">Desconto (R$)</Label>
                                    <Input
                                        id="desconto"
                                        type="text"
                                        inputMode="numeric"
                                        placeholder="0,00"
                                        value={formData.desconto}
                                        onChange={e => handleDescontoChange(e.target.value)}
                                    />
                                    {formData.desconto && formData.desconto !== '0,00' && (
                                        <p className="text-xs font-medium text-destructive">-{displayCurrency(formData.desconto)}</p>
                                    )}
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="valor_pago">Valor Pago (R$) *</Label>
                                    <Input
                                        id="valor_pago"
                                        type="text"
                                        inputMode="numeric"
                                        required
                                        placeholder="0,00"
                                        className="border-success/40 bg-success/5 font-semibold text-success"
                                        value={formData.valor_pago}
                                        onChange={e => setFormData({ ...formData, valor_pago: maskCurrency(e.target.value) })}
                                    />
                                    {formData.valor_pago && formData.valor_pago !== '0,00' && (
                                        <p className="text-xs font-semibold text-success">{displayCurrency(formData.valor_pago)}</p>
                                    )}
                                </div>
                            </div>
                        </div>

                        {/* Observação */}
                        <div className="border-t border-border pt-8">
                            <div className="space-y-2">
                                <Label htmlFor="observacao">Observação</Label>
                                <Textarea
                                    id="observacao"
                                    placeholder="Observações adicionais sobre o pagamento..."
                                    rows={3}
                                    value={formData.observacao}
                                    onChange={e => setFormData({ ...formData, observacao: e.target.value })}
                                />
                            </div>
                        </div>

                        {/* Botões */}
                        <div className="flex flex-col justify-end gap-3 border-t border-border pt-6 sm:flex-row">
                            <Button type="button" variant="outline" onClick={onBack}>
                                Cancelar
                            </Button>
                            <Button type="submit" disabled={saving}>
                                {saving ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                                {pagamentoId ? 'Atualizar' : 'Registrar Pagamento'}
                            </Button>
                        </div>
                    </form>
                </CardContent>
            </Card>
        </div>
    );
};

export default PagamentoFormPage;
