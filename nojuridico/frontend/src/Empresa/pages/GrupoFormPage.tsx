import React, { useState, useEffect, useMemo } from 'react';
import { Shield, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import { useEmpresaAuth } from '../components/EmpresaAuthContext';
import useHabilidade from '../hooks/useHabilidade';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Textarea } from '../../components/ui/textarea';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface Habilidade {
    id: number;
    nome: string;
    slug: string;
    modulo: string;
}

// Módulos da tabela habilidades sempre visíveis (não dependem do plano)
const MODULOS_SEMPRE_VISIVEIS = ['grupos', 'usuarios', 'modelos', 'notificacoes'];

// Mapeamento entre o módulo da habilidade e o módulo do plano
// Quando ausente, assume-se que o módulo da habilidade tem o mesmo nome no plano
const HABILIDADE_PARA_PLANO: Record<string, string> = {
    arquivos: 'contratos',
    ai_config: 'ia',
};

interface Grupo {
    id: number;
    nome: string;
    descricao?: string;
    ativo: boolean;
    habilidades: Habilidade[];
}

interface GrupoFormPageProps {
    grupoId?: number | null;
    onVoltar: () => void;
    onSalvar: () => void;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const GrupoFormPage: React.FC<GrupoFormPageProps> = ({ grupoId, onVoltar, onSalvar }) => {
    const { empresaAtiva } = useEmpresaAuth();
    const { temModuloPlano, loading: loadingPermissoes } = useHabilidade(empresaAtiva?.id || null);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [habilidadesDisponiveis, setHabilidadesDisponiveis] = useState<Record<string, Habilidade[]>>({});

    // Form states
    const [formNome, setFormNome] = useState('');
    const [formDescricao, setFormDescricao] = useState('');
    const [formAtivo, setFormAtivo] = useState(true);
    const [formHabilidades, setFormHabilidades] = useState<number[]>([]);

    const getToken = () => localStorage.getItem('empresa_token');

    useEffect(() => {
        const init = async () => {
            await carregarHabilidades();
            if (grupoId) {
                await carregarGrupo();
            }
            setLoading(false);
        };
        init();
    }, [grupoId]);

    const carregarHabilidades = async () => {
        try {
            const response = await fetch(`${API_URL}/empresa/habilidades?agrupar=1`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setHabilidadesDisponiveis(data);
            }
        } catch (error) {
            console.error('Erro ao carregar habilidades:', error);
            toast.error('Erro ao carregar habilidades');
        }
    };

    const carregarGrupo = async () => {
        try {
            const response = await fetch(`${API_URL}/empresa/grupos/${grupoId}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const grupo: Grupo = await response.json();
                setFormNome(grupo.nome);
                setFormDescricao(grupo.descricao || '');
                setFormAtivo(grupo.ativo);
                setFormHabilidades(grupo.habilidades.map(h => h.id));
            }
        } catch (error) {
            console.error('Erro ao carregar grupo:', error);
            toast.error('Erro ao carregar grupo');
        }
    };

    const handleSave = async () => {
        if (!formNome.trim()) {
            toast.error('Nome do grupo é obrigatório');
            return;
        }

        setSaving(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const url = grupoId
                ? `${API_URL}/empresa/grupos/${grupoId}`
                : `${API_URL}/empresa/grupos`;

            const response = await fetch(url, {
                method: grupoId ? 'PUT' : 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({
                    nome: formNome,
                    descricao: formDescricao,
                    ativo: formAtivo,
                    empresa_id: empresaAtiva.id,
                    habilidades: formHabilidades,
                }),
            });

            if (response.ok) {
                toast.success(grupoId ? 'Grupo atualizado com sucesso!' : 'Grupo criado com sucesso!');
                setTimeout(() => {
                    onSalvar();
                }, 1000);
            } else {
                const data = await response.json();
                toast.error(data.message || 'Erro ao salvar grupo');
            }
        } catch (error) {
            console.error('Erro ao salvar grupo:', error);
            toast.error('Erro de conexão ao salvar grupo');
        } finally {
            setSaving(false);
        }
    };

    const toggleHabilidade = (id: number) => {
        setFormHabilidades(prev =>
            prev.includes(id)
                ? prev.filter(h => h !== id)
                : [...prev, id]
        );
    };

    const toggleModulo = (modulo: string) => {
        const habs = habilidadesDisponiveis[modulo] || [];
        const habIds = habs.map(h => h.id);
        const todosSelecionados = habIds.every(id => formHabilidades.includes(id));

        if (todosSelecionados) {
            setFormHabilidades(prev => prev.filter(id => !habIds.includes(id)));
        } else {
            setFormHabilidades(prev => [...new Set([...prev, ...habIds])]);
        }
    };

    // Filtra habilidades para exibir apenas módulos do plano da empresa
    const habilidadesFiltradas = useMemo(() => {
        const filtrado: Record<string, Habilidade[]> = {};
        Object.entries(habilidadesDisponiveis).forEach(([modulo, habs]) => {
            if (MODULOS_SEMPRE_VISIVEIS.includes(modulo)) {
                filtrado[modulo] = habs;
                return;
            }
            const moduloPlano = HABILIDADE_PARA_PLANO[modulo] ?? modulo;
            if (temModuloPlano(moduloPlano)) {
                filtrado[modulo] = habs;
            }
        });
        return filtrado;
    }, [habilidadesDisponiveis, temModuloPlano]);

    const selecionarTodos = () => {
        const todasHabs = Object.values(habilidadesFiltradas).flat().map(h => h.id);
        setFormHabilidades(prev => [...new Set([...prev, ...todasHabs])]);
    };

    const desmarcarTodos = () => {
        const idsVisiveis = new Set(Object.values(habilidadesFiltradas).flat().map(h => h.id));
        setFormHabilidades(prev => prev.filter(id => !idsVisiveis.has(id)));
    };

    if (loading || loadingPermissoes) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    const totalHabilidades = Object.values(habilidadesFiltradas).flat().length;
    const idsVisiveis = new Set(Object.values(habilidadesFiltradas).flat().map(h => h.id));
    const selecionadasVisiveis = formHabilidades.filter(id => idsVisiveis.has(id)).length;

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                level="section"
                onBack={onVoltar}
                title={grupoId ? 'Editar Grupo' : 'Novo Grupo'}
                description={grupoId ? 'Atualize as informações do grupo' : 'Preencha as informações para criar um novo grupo'}
            />

            {/* Form Card */}
            <Card className="shadow-none">
                {/* Dados Básicos */}
                <CardHeader className="border-b border-border pb-6">
                    <CardTitle className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Dados do Grupo</CardTitle>
                </CardHeader>
                <CardContent className="border-b border-border pb-6">
                    <div className="grid gap-4 md:grid-cols-2">
                        <div className="space-y-2">
                            <Label htmlFor="grupo-nome">Nome do Grupo *</Label>
                            <Input
                                id="grupo-nome"
                                type="text"
                                value={formNome}
                                onChange={e => setFormNome(e.target.value)}
                                placeholder="Ex: Administradores"
                                className="h-11"
                            />
                        </div>
                        <div className="flex items-center gap-4">
                            <label className="flex items-center gap-2.5 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={formAtivo}
                                    onChange={e => setFormAtivo(e.target.checked)}
                                    className="size-4 rounded border-input text-primary focus:ring-ring"
                                />
                                <span className="text-sm font-medium">Grupo ativo</span>
                            </label>
                        </div>
                    </div>
                    <div className="mt-4 space-y-2">
                        <Label htmlFor="grupo-descricao">Descrição</Label>
                        <Textarea
                            id="grupo-descricao"
                            value={formDescricao}
                            onChange={e => setFormDescricao(e.target.value)}
                            rows={2}
                            placeholder="Descrição opcional do grupo"
                        />
                    </div>
                </CardContent>

                {/* Permissões */}
                <CardContent className="pt-6">
                    <div className="mb-4 flex items-center justify-between">
                        <div>
                            <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Permissões</p>
                            <p className="mt-1 text-xs text-muted-foreground">
                                {selecionadasVisiveis} de {totalHabilidades} permissões selecionadas
                            </p>
                        </div>
                        <div className="flex gap-2">
                            <Button type="button" variant="ghost" size="sm" onClick={selecionarTodos} className="text-xs">
                                Selecionar Tudo
                            </Button>
                            <Button type="button" variant="ghost" size="sm" onClick={desmarcarTodos} className="text-xs text-muted-foreground">
                                Limpar
                            </Button>
                        </div>
                    </div>

                    <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                        {Object.entries(habilidadesFiltradas).map(([modulo, habs]) => {
                            const habIds = habs.map(h => h.id);
                            const todosSelecionados = habIds.every(id => formHabilidades.includes(id));
                            const algunsSelecionados = habIds.some(id => formHabilidades.includes(id));

                            return (
                                <div key={modulo} className="overflow-hidden rounded-lg border border-border">
                                    <button
                                        type="button"
                                        onClick={() => toggleModulo(modulo)}
                                        className={cn(
                                            'flex w-full items-center justify-between px-4 py-3 text-left text-sm font-semibold uppercase tracking-wide transition-colors',
                                            todosSelecionados ? 'bg-primary text-primary-foreground' : algunsSelecionados ? 'bg-primary/10 text-primary' : 'bg-muted/50 text-foreground hover:bg-muted'
                                        )}
                                    >
                                        <span>{modulo}</span>
                                        <span className="text-xs font-normal opacity-70">
                                            {habIds.filter(id => formHabilidades.includes(id)).length}/{habs.length}
                                        </span>
                                    </button>
                                    <div className="space-y-1 bg-card p-3">
                                        {habs.map(hab => (
                                            <label
                                                key={hab.id}
                                                className={cn(
                                                    'flex items-center gap-2 rounded-md p-2 cursor-pointer transition-colors',
                                                    formHabilidades.includes(hab.id) ? 'bg-primary/10' : 'hover:bg-muted'
                                                )}
                                            >
                                                <input
                                                    type="checkbox"
                                                    checked={formHabilidades.includes(hab.id)}
                                                    onChange={() => toggleHabilidade(hab.id)}
                                                    className="size-4 rounded border-input text-primary focus:ring-ring"
                                                />
                                                <span className="text-sm">{hab.nome}</span>
                                            </label>
                                        ))}
                                    </div>
                                </div>
                            );
                        })}
                    </div>

                    {Object.keys(habilidadesFiltradas).length === 0 && (
                        <div className="py-8 text-center text-muted-foreground">
                            <Shield className="mx-auto mb-2" size={32} />
                            <p className="text-sm">Nenhuma habilidade disponível para o plano da empresa</p>
                        </div>
                    )}
                </CardContent>

                {/* Footer */}
                <div className="flex justify-end gap-3 border-t border-border bg-muted/30 px-6 py-4">
                    <Button variant="outline" onClick={onVoltar}>
                        Cancelar
                    </Button>
                    <Button onClick={handleSave} disabled={saving || !formNome.trim()}>
                        {saving && <Loader2 size={16} className="animate-spin" />}
                        {grupoId ? 'Salvar Alterações' : 'Criar Grupo'}
                    </Button>
                </div>
            </Card>
        </div>
    );
};

export default GrupoFormPage;
