import { useState, useEffect } from 'react';
import { Save, RefreshCw, Eye, FileText, Loader2, Info, Copy } from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Textarea } from '../../components/ui/textarea';
import { Card, CardContent } from '../../components/ui/card';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '../../components/ui/dialog';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';
import { toast } from 'sonner';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface EmailTemplate {
    id: number | null;
    tipo: string;
    label: string;
    assunto: string;
    corpo: string;
    rodape: string;
    ativo: boolean;
    personalizado: boolean;
    variaveis: Record<string, string>;
}

export default function EmailTemplatesPage() {
    const navigate = useNavigate();
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [templates, setTemplates] = useState<EmailTemplate[]>([]);
    const [selectedTemplate, setSelectedTemplate] = useState<EmailTemplate | null>(null);
    const [showPreview, setShowPreview] = useState(false);
    const [previewContent, setPreviewContent] = useState<{ assunto: string; corpo: string; rodape: string } | null>(null);

    const getAuthHeaders = () => {
        const token = localStorage.getItem('empresa_token');
        const empresaAtiva = sessionStorage.getItem('empresa_ativa');
        return {
            Authorization: `Bearer ${token}`,
            'Content-Type': 'application/json',
            ...(empresaAtiva ? { 'X-Empresa-Id': empresaAtiva } : {}),
        };
    };


    const fetchTemplates = async () => {
        setLoading(true);
        try {
            const res = await fetch(`${API_URL}/empresa/email-templates`, {
                headers: getAuthHeaders(),
            });
            if (res.ok) {
                const data = await res.json();
                setTemplates(data);
                if (data.length > 0 && !selectedTemplate) {
                    setSelectedTemplate(data[0]);
                }
            }
        } catch (error) {
            console.error('Erro ao carregar templates:', error);
            toast.error('Erro ao carregar templates');
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        fetchTemplates();
    }, []);

    const handleSave = async () => {
        if (!selectedTemplate) return;
        setSaving(true);
        try {
            const res = await fetch(`${API_URL}/empresa/email-templates`, {
                method: 'POST',
                headers: getAuthHeaders(),
                body: JSON.stringify({
                    tipo: selectedTemplate.tipo,
                    assunto: selectedTemplate.assunto,
                    corpo: selectedTemplate.corpo,
                    rodape: selectedTemplate.rodape,
                }),
            });
            if (res.ok) {
                toast.success('Template salvo com sucesso!');
                fetchTemplates();
            } else {
                const error = await res.json();
                toast.error(error.message || 'Erro ao salvar template');
            }
        } catch (error) {
            toast.error('Erro ao salvar template');
        } finally {
            setSaving(false);
        }
    };

    const handleRestaurar = async () => {
        if (!selectedTemplate) return;
        if (!confirm('Deseja restaurar este template para o padrão? As alterações serão perdidas.')) return;

        try {
            const res = await fetch(`${API_URL}/empresa/email-templates/${selectedTemplate.tipo}/restaurar`, {
                method: 'DELETE',
                headers: getAuthHeaders(),
            });
            if (res.ok) {
                toast.success('Template restaurado para o padrão!');
                fetchTemplates();
            } else {
                toast.error('Erro ao restaurar template');
            }
        } catch (error) {
            toast.error('Erro ao restaurar template');
        }
    };

    const handlePreview = async () => {
        if (!selectedTemplate) return;
        try {
            const res = await fetch(`${API_URL}/empresa/email-templates/preview`, {
                method: 'POST',
                headers: getAuthHeaders(),
                body: JSON.stringify({
                    tipo: selectedTemplate.tipo,
                    assunto: selectedTemplate.assunto,
                    corpo: selectedTemplate.corpo,
                    rodape: selectedTemplate.rodape,
                }),
            });
            if (res.ok) {
                const data = await res.json();
                setPreviewContent(data);
                setShowPreview(true);
            }
        } catch (error) {
            toast.error('Erro ao gerar preview');
        }
    };

    const copyVariable = (variavel: string) => {
        navigator.clipboard.writeText(variavel);
        toast.success(`Variável ${variavel} copiada!`);
    };

    if (loading) {
        return (
            <div className="flex min-h-screen items-center justify-center">
                <div className="text-center">
                    <Loader2 size={40} className="mx-auto mb-4 animate-spin text-muted-foreground" />
                    <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Carregando Templates...</p>
                </div>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                onBack={() => navigate('/configuracoes')}
                title="Templates de Email"
                description="Personalize os modelos de email enviados pelo sistema"
            />

            <div className="grid grid-cols-1 gap-6 lg:grid-cols-4">
                {/* Lista de Templates */}
                <Card className="shadow-none lg:col-span-1">
                    <CardContent>
                        <h3 className="mb-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Tipos de Email</h3>
                        <div className="space-y-2">
                            {templates.map((template) => (
                                <button
                                    key={template.tipo}
                                    onClick={() => setSelectedTemplate(template)}
                                    className={cn(
                                        'w-full rounded-lg p-3 text-left transition-colors',
                                        selectedTemplate?.tipo === template.tipo
                                            ? 'bg-primary text-primary-foreground'
                                            : 'bg-muted/50 text-foreground hover:bg-muted'
                                    )}
                                >
                                    <p className="text-sm font-semibold">{template.label}</p>
                                    <p className={cn('mt-1 text-xs', selectedTemplate?.tipo === template.tipo ? 'text-primary-foreground/70' : 'text-muted-foreground')}>
                                        {template.personalizado ? 'Personalizado' : 'Padrão'}
                                    </p>
                                </button>
                            ))}
                        </div>
                    </CardContent>
                </Card>

                {/* Editor */}
                <Card className="shadow-none lg:col-span-3">
                    <CardContent>
                        {selectedTemplate ? (
                            <div className="space-y-6">
                                {/* Título e Ações */}
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <h3 className="text-lg font-semibold">{selectedTemplate.label}</h3>
                                    <div className="flex gap-2">
                                        {selectedTemplate.personalizado && (
                                            <Button variant="outline" size="sm" onClick={handleRestaurar}>
                                                <RefreshCw size={14} />
                                                Restaurar Padrão
                                            </Button>
                                        )}
                                        <Button variant="outline" size="sm" onClick={handlePreview}>
                                            <Eye size={14} />
                                            Preview
                                        </Button>
                                        <Button size="sm" onClick={handleSave} disabled={saving}>
                                            {saving ? <Loader2 size={14} className="animate-spin" /> : <Save size={14} />}
                                            Salvar
                                        </Button>
                                    </div>
                                </div>

                                {/* Variáveis Disponíveis */}
                                <div className="rounded-lg border border-border bg-muted/40 p-4">
                                    <div className="mb-3 flex items-center gap-2">
                                        <Info size={16} className="text-muted-foreground" />
                                        <h4 className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Variáveis Disponíveis</h4>
                                    </div>
                                    <div className="flex flex-wrap gap-2">
                                        {Object.entries(selectedTemplate.variaveis).map(([variavel, descricao]) => (
                                            <button
                                                key={variavel}
                                                onClick={() => copyVariable(variavel)}
                                                title={descricao}
                                                className="flex items-center gap-1 rounded-md border border-border bg-card px-2 py-1 font-mono text-xs text-foreground transition-colors hover:bg-muted"
                                            >
                                                <Copy size={12} />
                                                {variavel}
                                            </button>
                                        ))}
                                    </div>
                                </div>

                                {/* Formulário */}
                                <div className="space-y-4">
                                    <div className="space-y-2">
                                        <Label htmlFor="template-assunto">Assunto do Email</Label>
                                        <Input
                                            id="template-assunto"
                                            type="text"
                                            value={selectedTemplate.assunto}
                                            onChange={(e) => setSelectedTemplate({ ...selectedTemplate, assunto: e.target.value })}
                                            placeholder="Assunto do email..."
                                        />
                                    </div>

                                    <div className="space-y-2">
                                        <Label htmlFor="template-corpo">Corpo do Email (HTML)</Label>
                                        <Textarea
                                            id="template-corpo"
                                            value={selectedTemplate.corpo}
                                            onChange={(e) => setSelectedTemplate({ ...selectedTemplate, corpo: e.target.value })}
                                            rows={12}
                                            className="font-mono"
                                            placeholder="<h2>Olá, {{NOME_USUARIO}}!</h2>..."
                                        />
                                    </div>

                                    <div className="space-y-2">
                                        <Label htmlFor="template-rodape">Rodapé do Email</Label>
                                        <Textarea
                                            id="template-rodape"
                                            value={selectedTemplate.rodape || ''}
                                            onChange={(e) => setSelectedTemplate({ ...selectedTemplate, rodape: e.target.value })}
                                            rows={3}
                                            placeholder="© {{ANO}} {{NOME_EMPRESA}}. Todos os direitos reservados."
                                        />
                                    </div>
                                </div>
                            </div>
                        ) : (
                            <div className="py-12 text-center">
                                <FileText size={48} className="mx-auto mb-4 text-muted-foreground/40" />
                                <p className="text-sm text-muted-foreground">Selecione um template para editar</p>
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div>

            {/* Modal Preview */}
            <Dialog open={showPreview} onOpenChange={setShowPreview}>
                <DialogContent className="ds max-h-[80vh] max-w-2xl overflow-y-auto">
                    {previewContent && (
                        <>
                            <DialogHeader>
                                <DialogTitle>Preview do Email</DialogTitle>
                            </DialogHeader>
                            <div className="rounded-lg bg-muted/40 p-4">
                                <p className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Assunto:</p>
                                <p className="text-sm font-semibold">{previewContent.assunto}</p>
                            </div>
                            <div className="rounded-lg border border-border p-6">
                                <div dangerouslySetInnerHTML={{ __html: previewContent.corpo }} />
                            </div>
                            {previewContent.rodape && (
                                <div className="rounded-lg bg-muted/40 p-4 text-center">
                                    <div className="text-xs text-muted-foreground" dangerouslySetInnerHTML={{ __html: previewContent.rodape }} />
                                </div>
                            )}
                        </>
                    )}
                </DialogContent>
            </Dialog>
        </div>
    );
}
