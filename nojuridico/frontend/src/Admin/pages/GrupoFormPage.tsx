import React, { useState, useEffect } from 'react';
import { Save, Loader2, AlertCircle, Check } from 'lucide-react';
import { grupoService, habilidadeService } from '../services/api';
import { useToast } from '../components/ToastProvider';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface Habilidade { id: number; nome: string; descricao: string; }

interface GrupoFormPageProps {
    grupoId?: number | null;
    onBack: () => void;
    onSaved: () => void;
}

const MODULO_LABELS: Record<string, string> = {
    usuarios: 'Usuários',
    grupos: 'Grupos',
    contratos: 'Contratos',
    arquivos: 'Arquivos Digitais',
    modelos: 'Modelos',
    partes: 'Partes',
    procuracoes: 'Procurações',
    certidoes: 'Certidões',
    riscos: 'Riscos',
};

const GrupoFormPage: React.FC<GrupoFormPageProps> = ({ grupoId, onBack, onSaved }) => {
    const toast = useToast();
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const [habilidades, setHabilidades] = useState<Habilidade[]>([]);
    const [habilidadesAgrupadas, setHabilidadesAgrupadas] = useState<Record<string, Habilidade[]>>({});

    const [formData, setFormData] = useState({
        nome: '',
        ativo: true,
        habilidade_ids: [] as number[],
    });

    useEffect(() => {
        loadHabilidades();
        if (grupoId) {
            loadGrupo();
        }
    }, [grupoId]);

    const loadHabilidades = async () => {
        try {
            const response = await habilidadeService.list();
            const data = response.data.data || response.data;
            setHabilidades(data);

            // Agrupar por módulo
            const agrupadas: Record<string, Habilidade[]> = {};
            data.forEach((h: Habilidade) => {
                const modulo = h.nome.split('.')[0];
                if (!agrupadas[modulo]) agrupadas[modulo] = [];
                agrupadas[modulo].push(h);
            });
            setHabilidadesAgrupadas(agrupadas);
        } catch (error) {
            toast.error('Erro', 'Não foi possível carregar habilidades');
        }
    };

    const loadGrupo = async () => {
        setLoading(true);
        try {
            const response = await grupoService.get(grupoId!);
            const grupo = response.data.data || response.data;
            setFormData({
                nome: grupo.nome || '',
                ativo: grupo.ativo ?? true,
                habilidade_ids: grupo.habilidades?.map((h: Habilidade) => h.id) || [],
            });
        } catch (error) {
            setError('Erro ao carregar grupo');
            toast.error('Erro', 'Não foi possível carregar o grupo');
        } finally {
            setLoading(false);
        }
    };

    const toggleHabilidade = (id: number) => {
        if (formData.habilidade_ids.includes(id)) {
            setFormData({ ...formData, habilidade_ids: formData.habilidade_ids.filter(i => i !== id) });
        } else {
            setFormData({ ...formData, habilidade_ids: [...formData.habilidade_ids, id] });
        }
    };

    const toggleModulo = (modulo: string) => {
        const moduloHabs = habilidadesAgrupadas[modulo] || [];
        const moduloIds = moduloHabs.map(h => h.id);
        const todasSelecionadas = moduloIds.every(id => formData.habilidade_ids.includes(id));

        if (todasSelecionadas) {
            setFormData({ ...formData, habilidade_ids: formData.habilidade_ids.filter(id => !moduloIds.includes(id)) });
        } else {
            const novasIds = [...new Set([...formData.habilidade_ids, ...moduloIds])];
            setFormData({ ...formData, habilidade_ids: novasIds });
        }
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError('');
        setSaving(true);

        try {
            if (grupoId) {
                await grupoService.update(grupoId, formData);
                toast.success('Atualizado', 'Grupo salvo com sucesso');
            } else {
                await grupoService.create(formData);
                toast.success('Cadastrado', 'Grupo criado com sucesso');
            }
            onSaved();
        } catch (error: any) {
            const msg = error.response?.data?.message || 'Erro ao salvar';
            setError(msg);
            toast.error('Erro', msg);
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
                title={grupoId ? 'Editar Grupo' : 'Novo Grupo'}
                description={grupoId ? 'Atualize o grupo e suas habilidades' : 'Crie um novo grupo de permissões'}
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

                        {/* Dados do Grupo */}
                        <div>
                            <h3 className="mb-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Dados do Grupo</h3>
                            <div className="grid gap-4 md:grid-cols-2">
                                <div className="space-y-2">
                                    <Label htmlFor="grupo-nome">Nome *</Label>
                                    <Input
                                        id="grupo-nome"
                                        type="text"
                                        required
                                        placeholder="Nome do grupo"
                                        className="h-11"
                                        value={formData.nome}
                                        onChange={e => setFormData({ ...formData, nome: e.target.value })}
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label>Status</Label>
                                    <div className="flex gap-3">
                                        <button
                                            type="button"
                                            onClick={() => setFormData({ ...formData, ativo: true })}
                                            className={cn(
                                                'flex-1 rounded-md border py-2.5 text-xs font-semibold uppercase tracking-wide transition-all',
                                                formData.ativo ? 'border-success bg-success/10 text-success' : 'border-border text-muted-foreground'
                                            )}
                                        >
                                            Ativo
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setFormData({ ...formData, ativo: false })}
                                            className={cn(
                                                'flex-1 rounded-md border py-2.5 text-xs font-semibold uppercase tracking-wide transition-all',
                                                !formData.ativo ? 'border-destructive bg-destructive/10 text-destructive' : 'border-border text-muted-foreground'
                                            )}
                                        >
                                            Inativo
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {/* Habilidades */}
                        <div className="border-t border-border pt-6">
                            <h3 className="mb-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                Habilidades ({formData.habilidade_ids.length} selecionadas)
                            </h3>
                            <div className="space-y-3">
                                {Object.entries(habilidadesAgrupadas).map(([modulo, habs]) => {
                                    const moduloIds = habs.map(h => h.id);
                                    const todasSelecionadas = moduloIds.every(id => formData.habilidade_ids.includes(id));
                                    const algumaSelecionada = moduloIds.some(id => formData.habilidade_ids.includes(id));

                                    return (
                                        <div key={modulo} className="rounded-lg border border-border bg-muted/30 p-4">
                                            <div className="mb-3 flex items-center justify-between">
                                                <div className="flex items-center gap-2">
                                                    <button
                                                        type="button"
                                                        onClick={() => toggleModulo(modulo)}
                                                        className={cn(
                                                            'flex size-5 items-center justify-center rounded border transition-all',
                                                            todasSelecionadas ? 'border-primary bg-primary text-primary-foreground'
                                                                : algumaSelecionada ? 'border-primary/50 bg-primary/15' : 'border-border'
                                                        )}
                                                    >
                                                        {todasSelecionadas && <Check size={14} />}
                                                    </button>
                                                    <span className="text-sm font-semibold uppercase">{MODULO_LABELS[modulo] || modulo}</span>
                                                </div>
                                                <span className="text-xs font-medium text-muted-foreground">
                                                    {moduloIds.filter(id => formData.habilidade_ids.includes(id)).length}/{moduloIds.length}
                                                </span>
                                            </div>
                                            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                                {habs.map(hab => {
                                                    const isSelected = formData.habilidade_ids.includes(hab.id);
                                                    const acao = hab.nome.split('.')[1];
                                                    return (
                                                        <button
                                                            key={hab.id}
                                                            type="button"
                                                            onClick={() => toggleHabilidade(hab.id)}
                                                            className={cn(
                                                                'rounded-md p-2 text-[10px] font-semibold uppercase tracking-wide transition-all',
                                                                isSelected ? 'bg-primary text-primary-foreground' : 'border border-border bg-card text-muted-foreground hover:border-primary/40'
                                                            )}
                                                        >
                                                            {acao}
                                                        </button>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    </CardContent>

                    <div className="flex justify-end gap-3 border-t border-border bg-muted/30 px-6 py-4">
                        <Button type="button" variant="outline" onClick={onBack}>
                            Cancelar
                        </Button>
                        <Button type="submit" disabled={saving}>
                            {saving ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                            {grupoId ? 'Atualizar' : 'Cadastrar'}
                        </Button>
                    </div>
                </Card>
            </form>
        </div>
    );
};

export default GrupoFormPage;
