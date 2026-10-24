import React, { useState, useEffect, useRef } from 'react';
import { Save, Loader2, AlertCircle, Search, Check, ChevronDown, Eye, EyeOff, Building2, Crown, RefreshCw } from 'lucide-react';
import { userService, empresaService, setorService } from '../services/api';
import { useToast } from '../components/ToastProvider';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Card, CardContent } from '../../components/ui/card';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface Empresa { id: number; razao_social: string; cnpj?: string; ativo: boolean; }
interface Setor { id: number; nome: string; }
interface EmpresaVinculo { empresa_id: number; is_owner: boolean; }

interface UserFormPageProps {
    userId?: number | null;
    onBack: () => void;
    onSaved: () => void;
}

// Componente de Multi-Select com Checkbox para Empresas e is_owner
const MultiSelectEmpresasWithOwner: React.FC<{
    empresas: Empresa[];
    selectedEmpresas: EmpresaVinculo[];
    onChange: (empresas: EmpresaVinculo[]) => void;
}> = ({ empresas, selectedEmpresas, onChange }) => {
    const [isOpen, setIsOpen] = useState(false);
    const [search, setSearch] = useState('');
    const containerRef = useRef<HTMLDivElement>(null);

    const filteredEmpresas = empresas.filter(e =>
        e.ativo !== false && (
            e.razao_social.toLowerCase().includes(search.toLowerCase()) ||
            (e.cnpj && e.cnpj.includes(search))
        )
    );

    const isSelected = (id: number) => selectedEmpresas.some(e => e.empresa_id === id);
    const isOwner = (id: number) => selectedEmpresas.find(e => e.empresa_id === id)?.is_owner ?? false;

    const toggleEmpresa = (id: number) => {
        if (isSelected(id)) {
            onChange(selectedEmpresas.filter(e => e.empresa_id !== id));
        } else {
            onChange([...selectedEmpresas, { empresa_id: id, is_owner: false }]);
        }
    };

    const toggleOwner = (id: number, e: React.MouseEvent) => {
        e.stopPropagation();
        onChange(selectedEmpresas.map(emp =>
            emp.empresa_id === id ? { ...emp, is_owner: !emp.is_owner } : emp
        ));
    };

    useEffect(() => {
        const handleClickOutside = (e: MouseEvent) => {
            if (containerRef.current && !containerRef.current.contains(e.target as Node)) {
                setIsOpen(false);
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    const selectedEmpresasFull = empresas.filter(e => isSelected(e.id));

    return (
        <div ref={containerRef} className="relative">
            <button
                type="button"
                onClick={() => setIsOpen(!isOpen)}
                className="flex min-h-11 w-full items-center justify-between rounded-md border border-input px-3 py-2 text-left text-sm"
            >
                <div className="min-w-0 flex-1">
                    {selectedEmpresas.length === 0 ? (
                        <span className="text-muted-foreground">Selecione as empresas...</span>
                    ) : (
                        <div className="flex flex-wrap gap-1">
                            {selectedEmpresasFull.slice(0, 3).map(e => (
                                <span key={e.id} className="inline-flex items-center gap-1 rounded-md bg-primary/10 px-2 py-0.5 text-[10px] font-semibold text-primary">
                                    {isOwner(e.id) && <Crown size={10} className="text-warning" />}
                                    <Building2 size={10} /> {e.razao_social}
                                </span>
                            ))}
                            {selectedEmpresas.length > 3 && (
                                <span className="text-[10px] font-medium text-muted-foreground">
                                    +{selectedEmpresas.length - 3} mais
                                </span>
                            )}
                        </div>
                    )}
                </div>
                <ChevronDown size={18} className={cn('ml-2 shrink-0 text-muted-foreground transition-transform', isOpen && 'rotate-180')} />
            </button>

            {isOpen && (
                <div className="absolute z-50 mt-2 w-full overflow-hidden rounded-lg border border-border bg-card shadow-xl">
                    <div className="border-b border-border p-2">
                        <div className="relative">
                            <Search size={16} className="absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                            <input
                                type="text"
                                placeholder="Pesquisar empresa..."
                                className="w-full rounded-md bg-muted py-2 pl-9 pr-3 text-sm outline-none"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                autoFocus
                            />
                        </div>
                    </div>
                    <div className="max-h-64 overflow-y-auto">
                        {filteredEmpresas.length === 0 ? (
                            <div className="p-4 text-center text-sm text-muted-foreground">Nenhuma empresa encontrada</div>
                        ) : (
                            filteredEmpresas.map(empresa => (
                                <div
                                    key={empresa.id}
                                    className={cn('flex cursor-pointer items-center gap-3 px-4 py-3 hover:bg-muted', isSelected(empresa.id) && 'bg-primary/5')}
                                    onClick={() => toggleEmpresa(empresa.id)}
                                >
                                    <div className={cn(
                                        'flex size-5 shrink-0 items-center justify-center rounded border transition-all',
                                        isSelected(empresa.id) ? 'border-primary bg-primary text-primary-foreground' : 'border-border'
                                    )}>
                                        {isSelected(empresa.id) && <Check size={14} />}
                                    </div>
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm font-semibold">{empresa.razao_social}</p>
                                        {empresa.cnpj && <p className="truncate text-[10px] text-muted-foreground">{empresa.cnpj}</p>}
                                    </div>
                                    {isSelected(empresa.id) && (
                                        <button
                                            type="button"
                                            onClick={(e) => toggleOwner(empresa.id, e)}
                                            className={cn(
                                                'flex shrink-0 items-center gap-1 rounded-md px-2 py-1 text-[9px] font-semibold uppercase tracking-wide transition-all',
                                                isOwner(empresa.id) ? 'border border-warning/30 bg-warning/10 text-warning' : 'bg-muted text-muted-foreground hover:bg-warning/10 hover:text-warning'
                                            )}
                                            title="Marcar como proprietário da empresa"
                                        >
                                            <Crown size={12} />
                                            {isOwner(empresa.id) ? 'Owner' : 'Não Owner'}
                                        </button>
                                    )}
                                </div>
                            ))
                        )}
                    </div>
                    {selectedEmpresas.length > 0 && (
                        <div className="border-t border-border bg-muted/30 p-3">
                            <p className="mb-2 text-center text-[10px] font-medium text-muted-foreground">
                                {selectedEmpresas.length} empresa(s) selecionada(s) - clique para alternar Owner
                            </p>
                            <div className="space-y-1">
                                {selectedEmpresasFull.map(e => (
                                    <div key={e.id} className="flex items-center justify-between rounded-lg border border-border bg-card px-2 py-1.5 hover:border-primary/30">
                                        <span className="flex-1 truncate text-xs font-semibold">{e.razao_social}</span>
                                        <button
                                            type="button"
                                            onClick={(ev) => { ev.stopPropagation(); toggleOwner(e.id, ev); }}
                                            className={cn(
                                                'flex cursor-pointer items-center gap-1 rounded-md border px-2 py-1 text-[9px] font-semibold uppercase tracking-wide transition-all',
                                                isOwner(e.id) ? 'border-warning/30 bg-warning/10 text-warning' : 'border-transparent bg-muted text-muted-foreground hover:border-warning/20 hover:bg-warning/10 hover:text-warning'
                                            )}
                                        >
                                            <Crown size={12} />
                                            {isOwner(e.id) ? 'Owner' : 'Membro'}
                                        </button>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
};

const UserFormPage: React.FC<UserFormPageProps> = ({ userId, onBack, onSaved }) => {
    const toast = useToast();
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const [empresas, setEmpresas] = useState<Empresa[]>([]);
    const [setores, setSetores] = useState<Setor[]>([]);
    const [showPassword, setShowPassword] = useState(false);

    const [formData, setFormData] = useState({
        name: '',
        email: '',
        password: '',
        tipo: 'empresa' as 'admin' | 'empresa',
        subtipo: '' as '' | 'admin' | 'advogado',
        ativo: true,
        empresas: [] as EmpresaVinculo[],
        ver_todos_tickets: false,
        setores_ids: [] as number[],
        valor_hora: '' as string,
    });

    useEffect(() => {
        loadEmpresas();
        loadSetores();
        if (userId) {
            loadUser();
        }
    }, [userId]);

    const loadEmpresas = async () => {
        try {
            const response = await empresaService.list();
            setEmpresas(response.data.data || response.data);
        } catch (error) {
            toast.error('Erro ao carregar', 'Não foi possível carregar as empresas');
        }
    };

    const loadSetores = async () => {
        try {
            const response = await setorService.listar();
            setSetores(response.data || []);
        } catch (error) {
            console.error('Erro ao carregar setores');
        }
    };

    const loadUser = async () => {
        setLoading(true);
        try {
            const response = await userService.get(userId!);
            const user = response.data.data || response.data;
            setFormData({
                name: user.name || '',
                email: user.email || '',
                password: '',
                tipo: user.tipo || 'empresa',
                subtipo: user.subtipo || '',
                ativo: user.ativo ?? true,
                empresas: user.empresas?.map((e: any) => ({
                    empresa_id: e.id,
                    is_owner: e.pivot?.is_owner ?? false,
                })) || [],
                ver_todos_tickets: user.ver_todos_tickets ?? false,
                setores_ids: user.setores_ids || [],
                valor_hora: user.valor_hora != null ? String(Math.round(Number(user.valor_hora) * 100)) : '',
            });
        } catch (error) {
            setError('Erro ao carregar usuário');
            toast.error('Erro ao carregar', 'Não foi possível carregar os dados do usuário');
        } finally {
            setLoading(false);
        }
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError('');
        setSaving(true);

        try {
            const payload: any = {
                name: formData.name,
                email: formData.email,
                tipo: formData.tipo,
                subtipo: formData.tipo === 'admin' ? formData.subtipo : null,
                ativo: formData.ativo,
                empresas: formData.empresas,
                ver_todos_tickets: formData.ver_todos_tickets,
                setores_ids: formData.setores_ids,
                valor_hora: formData.valor_hora ? parseInt(formData.valor_hora, 10) / 100 : null,
            };

            if (formData.password) {
                payload.password = formData.password;
            } else if (!userId) {
                setError('A senha é obrigatória para novos usuários');
                setSaving(false);
                return;
            }

            if (userId) {
                await userService.update(userId, payload);
                toast.success('Usuário atualizado', 'Os dados foram salvos com sucesso');
            } else {
                await userService.create(payload);
                toast.success('Usuário cadastrado', 'Novo usuário adicionado com sucesso');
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
                title={userId ? 'Editar Usuário' : 'Novo Usuário'}
                description={userId ? 'Atualize os dados do usuário' : 'Cadastre um novo usuário'}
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

                        {/* Dados do Usuário */}
                        <div>
                            <h3 className="mb-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Dados do Usuário</h3>
                            <div className="grid gap-4 md:grid-cols-2">
                                <div className="space-y-2">
                                    <Label htmlFor="user-nome">Nome *</Label>
                                    <Input
                                        id="user-nome"
                                        type="text"
                                        required
                                        placeholder="Nome completo"
                                        className="h-11"
                                        value={formData.name}
                                        onChange={e => setFormData({ ...formData, name: e.target.value })}
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="user-email">Email *</Label>
                                    <Input
                                        id="user-email"
                                        type="email"
                                        required
                                        placeholder="email@exemplo.com"
                                        className="h-11"
                                        value={formData.email}
                                        onChange={e => setFormData({ ...formData, email: e.target.value })}
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="user-senha">
                                        Senha {userId ? '(deixe vazio para manter)' : '*'}
                                    </Label>
                                    <div className="relative">
                                        <Input
                                            id="user-senha"
                                            type={showPassword ? 'text' : 'password'}
                                            required={!userId}
                                            placeholder="••••••••"
                                            className="h-11 pr-20"
                                            value={formData.password}
                                            onChange={e => setFormData({ ...formData, password: e.target.value })}
                                        />
                                        <div className="absolute right-2 top-1/2 flex -translate-y-1/2 items-center gap-1">
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789!@#$%&*';
                                                    let pwd = '';
                                                    for (let i = 0; i < 12; i++) pwd += chars.charAt(Math.floor(Math.random() * chars.length));
                                                    setFormData({ ...formData, password: pwd });
                                                    setShowPassword(true);
                                                }}
                                                className="rounded-md p-1.5 text-primary transition-colors hover:bg-primary/10"
                                                title="Gerar senha aleatória"
                                            >
                                                <RefreshCw size={16} />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => setShowPassword(!showPassword)}
                                                className="rounded-md p-1.5 text-muted-foreground hover:text-foreground"
                                            >
                                                {showPassword ? <EyeOff size={18} /> : <Eye size={18} />}
                                            </button>
                                        </div>
                                    </div>
                                </div>

                                <div className="space-y-2">
                                    <Label>Tipo *</Label>
                                    <div className="flex gap-3">
                                        <button
                                            type="button"
                                            onClick={() => setFormData({ ...formData, tipo: 'admin' })}
                                            className={cn(
                                                'flex-1 rounded-md border py-2.5 text-xs font-semibold uppercase tracking-wide transition-all',
                                                formData.tipo === 'admin' ? 'border-primary bg-primary/10 text-primary' : 'border-border text-muted-foreground hover:border-muted-foreground/40'
                                            )}
                                        >
                                            Administrador
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setFormData({ ...formData, tipo: 'empresa' })}
                                            className={cn(
                                                'flex-1 rounded-md border py-2.5 text-xs font-semibold uppercase tracking-wide transition-all',
                                                formData.tipo === 'empresa' ? 'border-primary bg-primary/10 text-primary' : 'border-border text-muted-foreground hover:border-muted-foreground/40'
                                            )}
                                        >
                                            Cliente
                                        </button>
                                    </div>
                                </div>

                                {/* Subtipo (apenas quando admin) */}
                                {formData.tipo === 'admin' && (
                                    <div className="space-y-2">
                                        <Label htmlFor="user-subtipo">Subtipo</Label>
                                        <select
                                            id="user-subtipo"
                                            className="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                            value={formData.subtipo}
                                            onChange={e => setFormData({ ...formData, subtipo: e.target.value as '' | 'admin' | 'advogado' })}
                                        >
                                            <option value="">Selecione...</option>
                                            <option value="admin">Administrador</option>
                                            <option value="advogado">Operador</option>
                                        </select>
                                    </div>
                                )}

                                {/* Valor/Hora (R$) */}
                                {formData.tipo === 'admin' && (
                                    <div className="space-y-2">
                                        <Label htmlFor="user-valor-hora">
                                            Valor/Hora (R$) <span className="font-normal normal-case text-muted-foreground">— deixe vazio para usar o padrão das configurações</span>
                                        </Label>
                                        <div className="relative">
                                            <span className="absolute left-3 top-1/2 -translate-y-1/2 text-sm font-medium text-muted-foreground">R$</span>
                                            <Input
                                                id="user-valor-hora"
                                                type="text"
                                                inputMode="numeric"
                                                value={formData.valor_hora ? (parseInt(formData.valor_hora, 10) / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : ''}
                                                onChange={e => {
                                                    const digits = e.target.value.replace(/\D/g, '');
                                                    setFormData({ ...formData, valor_hora: digits });
                                                }}
                                                placeholder="0,00"
                                                className="h-11 pl-9"
                                            />
                                        </div>
                                    </div>
                                )}
                            </div>
                        </div>

                        {/* Clientes Vinculados */}
                        <div className="border-t border-border pt-6">
                            <h3 className="mb-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                Clientes Vinculados
                            </h3>
                            <div className="space-y-4">
                                <div className="space-y-2">
                                    <Label>Selecione os clientes que o usuário terá acesso</Label>
                                    <MultiSelectEmpresasWithOwner
                                        empresas={empresas}
                                        selectedEmpresas={formData.empresas}
                                        onChange={(empresas) => setFormData({ ...formData, empresas })}
                                    />
                                </div>

                                {/* Lista de empresas vinculadas com toggle owner */}
                                {formData.empresas.length > 0 && (
                                    <div className="mt-4 rounded-lg border border-border bg-muted/30 p-4">
                                        <p className="mb-3 text-[10px] font-medium uppercase tracking-wide text-muted-foreground">
                                            Definir Proprietário (is_owner)
                                        </p>
                                        <div className="space-y-2">
                                            {formData.empresas.map((vinculo) => {
                                                const empresa = empresas.find(e => e.id === vinculo.empresa_id);
                                                if (!empresa) return null;
                                                return (
                                                    <div key={vinculo.empresa_id} className="flex items-center justify-between rounded-lg border border-border bg-card p-3 hover:border-primary/30">
                                                        <div className="flex min-w-0 flex-1 items-center gap-3">
                                                            <Building2 size={18} className="shrink-0 text-primary" />
                                                            <div className="min-w-0">
                                                                <p className="truncate text-sm font-semibold">{empresa.razao_social}</p>
                                                                {empresa.cnpj && <p className="text-[10px] text-muted-foreground">{empresa.cnpj}</p>}
                                                            </div>
                                                        </div>
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                setFormData({
                                                                    ...formData,
                                                                    empresas: formData.empresas.map(e =>
                                                                        e.empresa_id === vinculo.empresa_id
                                                                            ? { ...e, is_owner: !e.is_owner }
                                                                            : e
                                                                    )
                                                                });
                                                            }}
                                                            className={cn(
                                                                'flex shrink-0 items-center gap-2 rounded-md border px-3 py-2 text-[10px] font-semibold uppercase tracking-wide transition-all',
                                                                vinculo.is_owner ? 'border-warning/30 bg-warning/10 text-warning' : 'border-transparent bg-muted text-muted-foreground hover:border-warning/20 hover:bg-warning/10 hover:text-warning'
                                                            )}
                                                        >
                                                            <Crown size={14} />
                                                            {vinculo.is_owner ? 'É Owner' : 'Definir Owner'}
                                                        </button>
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    </div>
                                )}
                            </div>
                        </div>

                        {/* Configurações de Tickets (apenas para admin) */}
                        {formData.tipo === 'admin' && (
                            <div className="border-t border-border pt-6">
                                <h3 className="mb-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                    Configurações de Tickets
                                </h3>
                                <div className="space-y-4">
                                    {/* Ver Todos os Tickets */}
                                    <div className="flex items-center justify-between rounded-lg bg-muted/30 p-4">
                                        <div>
                                            <p className="text-sm font-semibold">Ver Todos os Tickets</p>
                                            <p className="text-xs text-muted-foreground">Permite visualizar tickets de todos os setores</p>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() => setFormData({ ...formData, ver_todos_tickets: !formData.ver_todos_tickets })}
                                            className={cn('relative h-8 w-14 rounded-full transition-all', formData.ver_todos_tickets ? 'bg-primary' : 'bg-muted')}
                                        >
                                            <span className={cn('absolute top-1 size-6 rounded-full bg-white shadow transition-all', formData.ver_todos_tickets ? 'left-7' : 'left-1')} />
                                        </button>
                                    </div>

                                    {/* Setores Vinculados (apenas se não ver todos) */}
                                    {!formData.ver_todos_tickets && (
                                        <div className="space-y-2">
                                            <Label>Setores com Acesso a Tickets</Label>
                                            <div className="grid grid-cols-2 gap-2 md:grid-cols-3">
                                                {setores.map(setor => (
                                                    <label
                                                        key={setor.id}
                                                        className={cn(
                                                            'flex cursor-pointer items-center gap-2 rounded-lg border p-3 transition-all',
                                                            formData.setores_ids.includes(setor.id) ? 'border-primary bg-primary/10' : 'border-border hover:border-muted-foreground/40'
                                                        )}
                                                    >
                                                        <input
                                                            type="checkbox"
                                                            checked={formData.setores_ids.includes(setor.id)}
                                                            onChange={(e) => {
                                                                if (e.target.checked) {
                                                                    setFormData({ ...formData, setores_ids: [...formData.setores_ids, setor.id] });
                                                                } else {
                                                                    setFormData({ ...formData, setores_ids: formData.setores_ids.filter(id => id !== setor.id) });
                                                                }
                                                            }}
                                                            className="size-4 rounded border-input text-primary focus:ring-ring"
                                                        />
                                                        <span className="text-sm font-medium">{setor.nome}</span>
                                                    </label>
                                                ))}
                                            </div>
                                            {setores.length === 0 && (
                                                <p className="text-sm italic text-muted-foreground">Nenhum setor cadastrado</p>
                                            )}
                                        </div>
                                    )}
                                </div>
                            </div>
                        )}

                        {/* Status */}
                        <div className="border-t border-border pt-6">
                            <div className="space-y-2">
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
                                        Inativo
                                    </button>
                                </div>
                            </div>
                        </div>
                    </CardContent>

                    <div className="flex justify-end gap-3 border-t border-border bg-muted/30 px-6 py-4">
                        <Button type="button" variant="outline" onClick={onBack}>
                            Cancelar
                        </Button>
                        <Button type="submit" disabled={saving}>
                            {saving ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                            {userId ? 'Atualizar' : 'Cadastrar'}
                        </Button>
                    </div>
                </Card>
            </form>
        </div>
    );
};

export default UserFormPage;
