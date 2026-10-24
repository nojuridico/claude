import React, { useState, useEffect } from 'react';
import { Save, Loader2 } from 'lucide-react';
import { setorService } from '../services/api';
import { useToast } from '../components/ToastProvider';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Textarea } from '../../components/ui/textarea';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card';
import { PageHeader } from '../../components/shell/PageHeader';

interface SetorFormPageProps {
    setorId?: number | null;
    onBack: () => void;
    onSaved: () => void;
}

const SetorFormPage: React.FC<SetorFormPageProps> = ({ setorId, onBack, onSaved }) => {
    const toast = useToast();
    const [loading, setLoading] = useState(!!setorId);
    const [saving, setSaving] = useState(false);
    const [form, setForm] = useState({
        nome: '',
        descricao: '',
        ativo: true,
    });

    useEffect(() => {
        if (setorId) {
            loadSetor();
        } else {
            setLoading(false);
        }
    }, [setorId]);

    const loadSetor = async () => {
        setLoading(true);
        try {
            console.log('Carregando setor ID:', setorId);
            const response = await setorService.get(setorId!);
            console.log('Dados recebidos:', response.data);
            const setor = response.data;
            setForm({
                nome: setor.nome || '',
                descricao: setor.descricao || '',
                ativo: setor.ativo ?? true,
            });
        } catch (error) {
            console.error('Erro ao carregar setor:', error);
            toast.error('Erro', 'Não foi possível carregar o setor');
            onBack();
        } finally {
            setLoading(false);
        }
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!form.nome.trim()) {
            toast.error('Erro', 'Nome do setor é obrigatório');
            return;
        }

        setSaving(true);
        try {
            if (setorId) {
                await setorService.update(setorId, form);
                toast.success('Atualizado', 'Setor atualizado com sucesso');
            } else {
                await setorService.create(form);
                toast.success('Criado', 'Setor criado com sucesso');
            }
            onSaved();
        } catch (error: any) {
            toast.error('Erro', error.response?.data?.message || 'Erro ao salvar setor');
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
                title={setorId ? 'Editar Setor' : 'Novo Setor'}
                description={setorId ? 'Atualize as informações do setor' : 'Cadastre um novo setor de atendimento'}
            />

            {/* Form */}
            <form onSubmit={handleSubmit}>
                <Card className="shadow-none">
                    <CardHeader>
                        <CardTitle className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Dados do Setor</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="space-y-2">
                            <Label htmlFor="setor-nome">Nome do Setor *</Label>
                            <Input
                                id="setor-nome"
                                type="text"
                                value={form.nome}
                                onChange={(e) => setForm({ ...form, nome: e.target.value })}
                                placeholder="Ex: Suporte Técnico"
                                className="h-11"
                            />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="setor-descricao">Descrição</Label>
                            <Textarea
                                id="setor-descricao"
                                value={form.descricao}
                                onChange={(e) => setForm({ ...form, descricao: e.target.value })}
                                rows={3}
                                placeholder="Descrição do setor..."
                            />
                        </div>

                        <label className="flex items-center gap-2.5 cursor-pointer pt-2">
                            <input
                                type="checkbox"
                                checked={form.ativo}
                                onChange={(e) => setForm({ ...form, ativo: e.target.checked })}
                                className="size-4 rounded border-input text-primary focus:ring-ring"
                            />
                            <span className="text-sm font-medium">Setor Ativo</span>
                        </label>
                    </CardContent>

                    <div className="flex justify-end gap-3 border-t border-border bg-muted/30 px-6 py-4">
                        <Button type="button" variant="outline" onClick={onBack}>
                            Cancelar
                        </Button>
                        <Button type="submit" disabled={saving}>
                            {saving ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                            {saving ? 'Salvando...' : 'Salvar'}
                        </Button>
                    </div>
                </Card>
            </form>
        </div>
    );
};

export default SetorFormPage;
