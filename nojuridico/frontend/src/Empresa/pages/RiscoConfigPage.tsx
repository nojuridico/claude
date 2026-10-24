import React, { useState, useEffect } from 'react';
import { Loader2, Save } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '../../components/ui/button';
import { Textarea } from '../../components/ui/textarea';
import { Label } from '../../components/ui/label';
import { Card, CardContent } from '../../components/ui/card';
import { PageHeader } from '../../components/shell/PageHeader';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const RiscoConfigPage: React.FC = () => {
    const [prompt, setPrompt] = useState('');
    const [loading, setLoading] = useState(true);
    const [salvando, setSalvando] = useState(false);

    const getToken = () => localStorage.getItem('empresa_token');

    const getEmpresaId = (): number | null => {
        const empresaAtivaStr = sessionStorage.getItem('empresa_ativa');
        const empresaAtiva = empresaAtivaStr ? JSON.parse(empresaAtivaStr) : null;
        return empresaAtiva?.id ?? null;
    };

    useEffect(() => {
        carregarConfig();
    }, []);

    const carregarConfig = async () => {
        const empresaId = getEmpresaId();
        if (!empresaId) {
            setLoading(false);
            return;
        }
        setLoading(true);
        try {
            const response = await fetch(`${API_URL}/empresa/risco-config?empresa_id=${empresaId}`, {
                headers: { 'Authorization': `Bearer ${getToken()}` },
            });
            if (response.ok) {
                const data = await response.json();
                setPrompt(data.prompt_risco_personalizado || '');
            }
        } catch (error) {
            console.error('Erro ao carregar configuração de risco:', error);
        } finally {
            setLoading(false);
        }
    };

    const salvar = async () => {
        const empresaId = getEmpresaId();
        if (!empresaId) return;
        setSalvando(true);
        try {
            const response = await fetch(`${API_URL}/empresa/risco-config`, {
                method: 'PUT',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ empresa_id: empresaId, prompt_risco_personalizado: prompt || null }),
            });
            const data = await response.json();
            if (response.ok) {
                toast.success(data.message || 'Critério salvo com sucesso!');
            } else {
                toast.error(data.message || 'Erro ao salvar critério');
            }
        } catch (error) {
            toast.error('Erro de conexão');
        } finally {
            setSalvando(false);
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Critério de Risco Declarado"
                description="Personalize o que a IA deve considerar como risco ao analisar seus documentos"
            />

            <Card className="shadow-none">
                <CardContent>
                    {loading ? (
                        <div className="flex h-32 items-center justify-center">
                            <Loader2 size={24} className="animate-spin text-muted-foreground" />
                        </div>
                    ) : (
                        <div className="space-y-4">
                            <div className="space-y-2">
                                <Label htmlFor="risco-prompt">O que deve ser considerado risco?</Label>
                                <p className="text-xs text-muted-foreground">
                                    Deixe em branco para usar o critério padrão (cláusulas claramente arriscadas: multas elevadas,
                                    garantias pessoais, jurisdição desfavorável, rescisão desbalanceada, etc). Se preencher, a IA vai
                                    usar exatamente essa descrição para sugerir o "Risco Declarado" — a sugestão sempre precisa ser
                                    aceita manualmente antes de valer.
                                </p>
                                <Textarea
                                    id="risco-prompt"
                                    value={prompt}
                                    onChange={e => setPrompt(e.target.value)}
                                    rows={6}
                                    maxLength={4000}
                                    placeholder='Ex: "Considere risco apenas cláusulas desfavoráveis à nossa empresa como parte contratante, ignorando riscos padrão de mercado."'
                                />
                            </div>

                            <div className="flex justify-end pt-2">
                                <Button type="button" onClick={salvar} disabled={salvando}>
                                    {salvando ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                                    Salvar Critério
                                </Button>
                            </div>
                        </div>
                    )}
                </CardContent>
            </Card>
        </div>
    );
};

export default RiscoConfigPage;
