import React, { useState, useEffect } from 'react';
import { Save, CreditCard, Loader2, AlertCircle, Plus, X, Check, Package, Users, Mail, HardDrive, Sparkles } from 'lucide-react';
import { planoService } from '../services/api';
import { useToast } from '../components/ToastProvider';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Card, CardContent } from '../../components/ui/card';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface ItemPlano {
    id?: number;
    descricao: string;
}

interface PlanoFormPageProps {
    planoId?: number | null;
    onBack: () => void;
    onSaved: () => void;
}

const PlanoFormPage: React.FC<PlanoFormPageProps> = ({ planoId, onBack, onSaved }) => {
    const toast = useToast();
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const [novoItem, setNovoItem] = useState('');

    // Módulos disponíveis (deve corresponder ao backend)
    const MODULOS_DISPONIVEIS = [
        { id: 'certidoes', label: 'Certidões' },
        { id: 'procuracoes', label: 'Procurações' },
        { id: 'partes', label: 'Partes' },
        { id: 'contratos', label: 'Contratos' },
        { id: 'clicksign', label: 'Assinatura Digital' },
        { id: 'greensign', label: 'GreenSign (AR Digital)' },
        { id: 'tickets', label: 'Tickets' },
        { id: 'ia', label: 'Inteligência Artificial' },
        { id: 'societario', label: 'Societário' },
    ];

    const [formData, setFormData] = useState({
        nome: '',
        valor: '',
        gratuito: false,
        duracao: '30',
        modulos: [] as string[],
        limite_usuarios: '' as string,
        limite_armazenamento_gb: '' as string,
        limite_envelopes_greensign: '' as string,
        valor_excedente_envelope: '' as string,
        creditos_ia_mensais: '' as string,
        ativo: true,
        visivel_landing_page: false,
        itens: [] as ItemPlano[],
    });

    useEffect(() => {
        if (planoId) {
            loadPlano();
        }
    }, [planoId]);

    const loadPlano = async () => {
        setLoading(true);
        try {
            const response = await planoService.get(planoId!);
            const plano = response.data.data || response.data;
            setFormData({
                nome: plano.nome || '',
                valor: plano.valor ? (parseFloat(plano.valor) || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '0,00',
                gratuito: plano.gratuito ?? false,
                duracao: plano.duracao?.toString() || '30',
                modulos: plano.modulos || [],
                limite_usuarios: plano.limite_usuarios?.toString() || '',
                limite_armazenamento_gb: plano.limite_armazenamento_gb?.toString() || '',
                limite_envelopes_greensign: plano.limite_envelopes_greensign?.toString() || '',
                valor_excedente_envelope: plano.valor_excedente_envelope?.toString() || '',
                creditos_ia_mensais: plano.creditos_ia_mensais?.toString() || '',
                ativo: plano.ativo ?? true,
                visivel_landing_page: plano.visivel_landing_page ?? false,
                itens: plano.itens || [],
            });
        } catch (error) {
            setError('Erro ao carregar plano');
            toast.error('Erro ao carregar', 'Não foi possível carregar os dados do plano');
        } finally {
            setLoading(false);
        }
    };

    const addItem = () => {
        if (!novoItem.trim()) return;
        setFormData({
            ...formData,
            itens: [...formData.itens, { descricao: novoItem.trim() }],
        });
        setNovoItem('');
    };

    const removeItem = (index: number) => {
        setFormData({
            ...formData,
            itens: formData.itens.filter((_, i) => i !== index),
        });
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError('');
        setSaving(true);

        try {
            // Converte o valor de centavos para reais
            const valorEmReais = parseInt(formData.valor.replace(/\D/g, '') || '0') / 100;

            const payload = {
                nome: formData.nome,
                valor: formData.gratuito ? 0 : valorEmReais,
                gratuito: formData.gratuito,
                duracao: parseInt(formData.duracao),
                modulos: formData.modulos,
                limite_usuarios: formData.limite_usuarios ? parseInt(formData.limite_usuarios) : null,
                limite_armazenamento_gb: formData.limite_armazenamento_gb ? parseFloat(formData.limite_armazenamento_gb) : null,
                limite_envelopes_greensign: formData.limite_envelopes_greensign ? parseInt(formData.limite_envelopes_greensign) : null,
                valor_excedente_envelope: formData.valor_excedente_envelope ? parseFloat(formData.valor_excedente_envelope.replace(',', '.')) : null,
                creditos_ia_mensais: formData.creditos_ia_mensais ? parseInt(formData.creditos_ia_mensais) : null,
                ativo: formData.ativo,
                visivel_landing_page: formData.visivel_landing_page,
                itens: formData.itens,
            };

            if (planoId) {
                await planoService.update(planoId, payload);
                toast.success('Plano atualizado', 'Os dados foram salvos com sucesso');
            } else {
                await planoService.create(payload);
                toast.success('Plano cadastrado', 'Novo plano adicionado com sucesso');
            }
            onSaved();
        } catch (error: any) {
            const errorMsg = error.response?.data?.message || 'Erro ao salvar plano';
            setError(errorMsg);
            toast.error('Erro ao salvar', errorMsg);
        } finally {
            setSaving(false);
        }
    };

    // Máscara de moeda: digita 10 -> mostra 0,10
    const maskCurrency = (value: string) => {
        // Remove tudo que não é número
        let digits = value.replace(/\D/g, '');

        // Converte para número
        let num = parseInt(digits) || 0;

        // Formata como moeda brasileira
        return (num / 100).toLocaleString('pt-BR', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        });
    };

    const handleValorChange = (value: string) => {
        const masked = maskCurrency(value);
        setFormData({ ...formData, valor: masked });
    };

    // Para exibição em R$
    const displayCurrency = (value: string) => {
        const num = parseFloat(value.replace(/\./g, '').replace(',', '.')) || 0;
        return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(num);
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
                title={planoId ? 'Editar Plano' : 'Novo Plano'}
                description={planoId ? 'Atualize os dados do plano' : 'Configure um novo plano de assinatura'}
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

                        {/* Dados do Plano */}
                        <div>
                            <h3 className="mb-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Informações do Plano</h3>
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
                                <div className="space-y-2 md:col-span-2">
                                    <Label htmlFor="plano-nome">Nome do Plano *</Label>
                                    <Input
                                        id="plano-nome"
                                        type="text"
                                        required
                                        placeholder="Ex: Plano Básico"
                                        className="h-11"
                                        value={formData.nome}
                                        onChange={e => setFormData({ ...formData, nome: e.target.value })}
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="plano-valor">Valor (R$) *</Label>
                                    <Input
                                        id="plano-valor"
                                        type="text"
                                        inputMode="numeric"
                                        required
                                        placeholder="0,00"
                                        className="h-11"
                                        value={formData.valor}
                                        onChange={e => handleValorChange(e.target.value)}
                                    />
                                    {formData.valor && formData.valor !== '0,00' && (
                                        <p className="text-xs font-medium text-primary">{displayCurrency(formData.valor)}</p>
                                    )}
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="plano-duracao">Duração (dias) *</Label>
                                    <Input
                                        id="plano-duracao"
                                        type="number"
                                        min="1"
                                        required
                                        placeholder="30"
                                        className="h-11"
                                        value={formData.duracao}
                                        onChange={e => setFormData({ ...formData, duracao: e.target.value })}
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="plano-limite-usuarios" className="flex items-center gap-2">
                                        <Users size={12} /> Limite de Usuários
                                    </Label>
                                    <Input
                                        id="plano-limite-usuarios"
                                        type="number"
                                        min="1"
                                        placeholder="Ilimitado"
                                        className="h-11"
                                        value={formData.limite_usuarios}
                                        onChange={e => setFormData({ ...formData, limite_usuarios: e.target.value })}
                                    />
                                    <p className="text-xs text-muted-foreground">Deixe vazio para ilimitado</p>
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="plano-limite-storage" className="flex items-center gap-2">
                                        <HardDrive size={12} /> Limite de Armazenamento (GB)
                                    </Label>
                                    <Input
                                        id="plano-limite-storage"
                                        type="number"
                                        min="1"
                                        step="0.1"
                                        placeholder="Ilimitado"
                                        className="h-11"
                                        value={formData.limite_armazenamento_gb}
                                        onChange={e => setFormData({ ...formData, limite_armazenamento_gb: e.target.value })}
                                    />
                                    <p className="text-xs text-muted-foreground">Soma de documentos, modelos, certidões e procurações. Deixe vazio para ilimitado</p>
                                </div>
                            </div>

                            {/* Status */}
                            <div className="mt-6 space-y-2">
                                <Label>Status</Label>
                                <div className="flex gap-3">
                                    <button
                                        type="button"
                                        onClick={() => setFormData({ ...formData, ativo: true })}
                                        className={cn(
                                            'rounded-md border px-4 py-2.5 text-xs font-semibold uppercase tracking-wide transition-all',
                                            formData.ativo ? 'border-success bg-success/10 text-success' : 'border-border text-muted-foreground hover:border-muted-foreground/40'
                                        )}
                                    >
                                        <Check size={14} className="mr-2 inline" />
                                        Ativo
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setFormData({ ...formData, ativo: false })}
                                        className={cn(
                                            'rounded-md border px-4 py-2.5 text-xs font-semibold uppercase tracking-wide transition-all',
                                            !formData.ativo ? 'border-destructive bg-destructive/10 text-destructive' : 'border-border text-muted-foreground hover:border-muted-foreground/40'
                                        )}
                                    >
                                        <X size={14} className="mr-2 inline" />
                                        Inativo
                                    </button>
                                </div>
                            </div>

                            {/* Plano Gratuito */}
                            <div className="mt-6">
                                <label className="flex items-center gap-3 cursor-pointer">
                                    <button
                                        type="button"
                                        role="switch"
                                        aria-checked={formData.gratuito}
                                        onClick={() => setFormData({ ...formData, gratuito: !formData.gratuito, valor: !formData.gratuito ? '0,00' : formData.valor })}
                                        className={cn('relative h-6 w-12 rounded-full transition-colors', formData.gratuito ? 'bg-primary' : 'bg-muted')}
                                    >
                                        <span className={cn('absolute left-0.5 top-0.5 size-5 rounded-full bg-white shadow-md transition-transform', formData.gratuito ? 'translate-x-6' : 'translate-x-0')} />
                                    </button>
                                    <span className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                        Plano Gratuito
                                    </span>
                                </label>
                                <p className="ml-[60px] mt-1 text-xs text-muted-foreground">Quando ativo, o plano é livre de cobrança e só pode ser assinado uma vez por empresa</p>
                            </div>

                            {/* Visível na Landing Page */}
                            <div className="mt-6">
                                <label className="flex items-center gap-3 cursor-pointer">
                                    <button
                                        type="button"
                                        role="switch"
                                        aria-checked={formData.visivel_landing_page}
                                        onClick={() => setFormData({ ...formData, visivel_landing_page: !formData.visivel_landing_page })}
                                        className={cn('relative h-6 w-12 rounded-full transition-colors', formData.visivel_landing_page ? 'bg-primary' : 'bg-muted')}
                                    >
                                        <span className={cn('absolute left-0.5 top-0.5 size-5 rounded-full bg-white shadow-md transition-transform', formData.visivel_landing_page ? 'translate-x-6' : 'translate-x-0')} />
                                    </button>
                                    <span className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                        Exibir na Landing Page
                                    </span>
                                </label>
                                <p className="ml-[60px] mt-1 text-xs text-muted-foreground">Este plano aparecerá na página de preços do site institucional</p>
                            </div>
                        </div>

                        {/* Módulos Inclusos */}
                        <div className="border-t border-border pt-6">
                            <h3 className="mb-4 flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                <Package size={14} />
                                Módulos Inclusos
                            </h3>
                            <p className="mb-4 text-xs text-muted-foreground">Selecione os módulos que estarão disponíveis para empresas com este plano</p>

                            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                                {MODULOS_DISPONIVEIS.map(modulo => {
                                    const isSelected = formData.modulos.includes(modulo.id);
                                    return (
                                        <button
                                            key={modulo.id}
                                            type="button"
                                            onClick={() => {
                                                if (isSelected) {
                                                    setFormData({
                                                        ...formData,
                                                        modulos: formData.modulos.filter(m => m !== modulo.id)
                                                    });
                                                } else {
                                                    setFormData({
                                                        ...formData,
                                                        modulos: [...formData.modulos, modulo.id]
                                                    });
                                                }
                                            }}
                                            className={cn(
                                                'rounded-md border p-3 text-center text-xs font-semibold uppercase tracking-wide transition-all',
                                                isSelected ? 'border-primary bg-primary/10 text-primary' : 'border-border text-muted-foreground hover:border-muted-foreground/40'
                                            )}
                                        >
                                            {isSelected && <Check size={14} className="mr-1 inline" />}
                                            {modulo.label}
                                        </button>
                                    );
                                })}
                            </div>

                            {formData.modulos.length === 0 && (
                                <p className="mt-3 flex items-center gap-1.5 text-xs font-medium text-warning">
                                    <AlertCircle size={13} />
                                    Nenhum módulo selecionado. Empresas com este plano não terão acesso a funcionalidades extras.
                                </p>
                            )}

                            {formData.modulos.includes('greensign') && (
                                <div className="mt-6 grid grid-cols-1 gap-4 rounded-lg bg-muted/30 p-4 md:grid-cols-2">
                                    <div className="space-y-2">
                                        <Label htmlFor="plano-limite-envelopes" className="flex items-center gap-2">
                                            <Mail size={12} /> Limite de envelopes GreenSign / mês
                                        </Label>
                                        <Input
                                            id="plano-limite-envelopes"
                                            type="number"
                                            min="1"
                                            placeholder="Ilimitado"
                                            className="h-11 bg-card"
                                            value={formData.limite_envelopes_greensign}
                                            onChange={e => setFormData({ ...formData, limite_envelopes_greensign: e.target.value })}
                                        />
                                        <p className="text-xs text-muted-foreground">Cada destinatário de um envio conta 1 envelope. Deixe vazio para ilimitado.</p>
                                    </div>
                                    <div className="space-y-2">
                                        <Label htmlFor="plano-valor-excedente">Valor do envelope excedente (R$)</Label>
                                        <Input
                                            id="plano-valor-excedente"
                                            type="text"
                                            inputMode="decimal"
                                            placeholder="0,00"
                                            className="h-11 bg-card"
                                            value={formData.valor_excedente_envelope}
                                            onChange={e => setFormData({ ...formData, valor_excedente_envelope: e.target.value })}
                                        />
                                        <p className="text-xs text-muted-foreground">Cobrado por envelope enviado após atingir o limite mensal.</p>
                                    </div>
                                </div>
                            )}

                            {formData.modulos.includes('ia') && (
                                <div className="mt-6 grid grid-cols-1 gap-4 rounded-lg bg-muted/30 p-4 md:grid-cols-2">
                                    <div className="space-y-2">
                                        <Label htmlFor="plano-creditos-ia" className="flex items-center gap-2">
                                            <Sparkles size={12} /> Créditos de IA mensais
                                        </Label>
                                        <Input
                                            id="plano-creditos-ia"
                                            type="number"
                                            min="0"
                                            placeholder="Vazio = plano sem IA"
                                            className="h-11 bg-card"
                                            value={formData.creditos_ia_mensais}
                                            onChange={e => setFormData({ ...formData, creditos_ia_mensais: e.target.value })}
                                        />
                                        <p className="text-xs text-muted-foreground">Vazio = plano sem IA</p>
                                    </div>
                                </div>
                            )}
                        </div>

                        {/* Itens do Plano */}
                        <div className="border-t border-border pt-6">
                            <h3 className="mb-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Recursos do Plano</h3>

                            <div className="mb-4 flex flex-col gap-3 sm:flex-row">
                                <Input
                                    type="text"
                                    placeholder="Adicionar recurso do plano..."
                                    className="h-11 flex-1"
                                    value={novoItem}
                                    onChange={(e) => setNovoItem(e.target.value)}
                                    onKeyDown={(e) => e.key === 'Enter' && (e.preventDefault(), addItem())}
                                />
                                <Button type="button" variant="outline" onClick={addItem}>
                                    <Plus size={16} /> Adicionar
                                </Button>
                            </div>

                            {formData.itens.length > 0 ? (
                                <ul className="max-h-48 space-y-2 overflow-y-auto">
                                    {formData.itens.map((item, index) => (
                                        <li key={index} className="group flex items-center justify-between rounded-lg bg-muted/30 p-3 transition-all hover:bg-muted">
                                            <span className="flex items-center gap-3 text-sm font-medium">
                                                <Check size={16} className="text-success" />
                                                {item.descricao}
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() => removeItem(index)}
                                                className="rounded-md p-2 text-muted-foreground opacity-0 transition-all hover:bg-destructive/10 hover:text-destructive group-hover:opacity-100"
                                            >
                                                <X size={16} />
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            ) : (
                                <div className="py-8 text-center text-muted-foreground">
                                    <CreditCard size={32} className="mx-auto mb-2" />
                                    <p className="text-xs font-medium uppercase tracking-wide">Nenhum recurso adicionado</p>
                                </div>
                            )}
                        </div>
                    </CardContent>

                    <div className="flex justify-end gap-3 border-t border-border bg-muted/30 px-6 py-4">
                        <Button type="button" variant="outline" onClick={onBack}>
                            Cancelar
                        </Button>
                        <Button type="submit" disabled={saving}>
                            {saving ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                            {planoId ? 'Atualizar' : 'Cadastrar'}
                        </Button>
                    </div>
                </Card>
            </form>
        </div>
    );
};

export default PlanoFormPage;
