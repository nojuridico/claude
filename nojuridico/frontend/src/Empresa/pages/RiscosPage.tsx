import { useState, useEffect } from 'react';
import {
    ShieldAlert, TrendingUp, FileText, Award, AlertTriangle,
    ChevronRight, RefreshCw, Eye, CheckCircle, XCircle, Clock
} from 'lucide-react';
import { ResponsiveContainer, RadialBarChart, RadialBar } from 'recharts';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface PilarDetalhes {
    nome: string;
    peso: string;
    peso_pontos: number;
    pontos: number;
    percentual: number;
    detalhes: Record<string, number>;
}

interface ScoreData {
    score: number;
    nivel: 'baixo' | 'moderado' | 'alto';
    nivel_label: string;
    pilares: {
        contratos: PilarDetalhes;
        certidoes: PilarDetalhes;
        procuracoes: PilarDetalhes;
        riscos_declarados: PilarDetalhes;
    };
    atualizado_em: string;
}

interface Alerta {
    tipo: string;
    id: number;
    titulo: string;
    descricao: string;
    nota?: string;
    data_vencimento?: string;
}

export default function RiscosPage() {
    const [loading, setLoading] = useState(true);
    const [scoreData, setScoreData] = useState<ScoreData | null>(null);
    const [alertas, setAlertas] = useState<Alerta[]>([]);
    const [showDetalhes, setShowDetalhes] = useState(false);

    const getAuthHeaders = () => {
        const token = localStorage.getItem('empresa_token');
        const empresaAtiva = sessionStorage.getItem('empresa_ativa');
        return {
            'Authorization': `Bearer ${token}`,
            'Content-Type': 'application/json',
            ...(empresaAtiva ? { 'X-Empresa-Id': empresaAtiva } : {}),
        };
    };

    const fetchData = async () => {
        setLoading(true);
        try {
            const [scoreRes, alertasRes] = await Promise.all([
                fetch(`${API_URL}/empresa/riscos/score`, { headers: getAuthHeaders() }),
                fetch(`${API_URL}/empresa/riscos/alertas`, { headers: getAuthHeaders() }),
            ]);

            if (scoreRes.ok) {
                const data = await scoreRes.json();
                setScoreData(data);
            }

            if (alertasRes.ok) {
                const data = await alertasRes.json();
                setAlertas(data.alertas || []);
            }
        } catch (error) {
            console.error('Erro ao carregar dados de risco:', error);
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        fetchData();
    }, []);

    const getNivelColor = (nivel: string) => {
        switch (nivel) {
            case 'baixo': return { text: 'text-emerald-700', light: 'bg-emerald-50 border-emerald-200' };
            case 'moderado': return { text: 'text-amber-700', light: 'bg-amber-50 border-amber-200' };
            case 'alto': return { text: 'text-red-700', light: 'bg-red-50 border-red-200' };
            default: return { text: 'text-muted-foreground', light: 'bg-muted border-border' };
        }
    };

    if (loading) {
        return (
            <div className="flex min-h-[60vh] items-center justify-center">
                <div className="text-center">
                    <RefreshCw size={40} className="mx-auto mb-4 animate-spin text-muted-foreground" />
                    <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Calculando IR-NJ...</p>
                </div>
            </div>
        );
    }

    if (!scoreData) {
        return (
            <div className="flex min-h-[60vh] items-center justify-center">
                <div className="text-center">
                    <ShieldAlert size={48} className="mx-auto mb-4 text-muted-foreground/30" />
                    <p className="text-muted-foreground">Não foi possível calcular o índice de risco.</p>
                </div>
            </div>
        );
    }

    const nivelColor = getNivelColor(scoreData.nivel);

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                title="Módulo de Riscos"
                description="Índice de Risco NoJurídico (IR-NJ)"
                actions={
                    <Button variant="outline" size="sm" onClick={fetchData}>
                        <RefreshCw className="mr-2 size-4" /> Atualizar
                    </Button>
                }
            />

            {/* Score Principal */}
            <Card className="shadow-none">
                <CardContent className="p-7">
                    <div className="flex flex-col items-center gap-8 lg:flex-row">
                        {/* Gauge Visual */}
                        <div className="relative mx-auto flex h-48 w-48 items-center justify-center">
                            <ResponsiveContainer width="100%" height="100%">
                                <RadialBarChart
                                    innerRadius="70%"
                                    outerRadius="100%"
                                    data={[{ name: 'Risco', value: scoreData.score, fill: scoreData.score > 600 ? '#ef4444' : scoreData.score > 300 ? '#f59e0b' : '#10b981' }]}
                                    startAngle={180}
                                    endAngle={0}
                                >
                                    <RadialBar background dataKey="value" cornerRadius={30} />
                                </RadialBarChart>
                            </ResponsiveContainer>
                            <div className="absolute inset-0 mt-6 flex flex-col items-center justify-center">
                                <span className="text-4xl font-semibold tracking-tight">{scoreData.score}</span>
                                <span className="text-[9px] font-semibold uppercase tracking-widest text-muted-foreground">Score Risco</span>
                            </div>
                        </div>

                        {/* Info do Score */}
                        <div className="flex-1 text-center lg:text-left">
                            <Badge variant="outline" className={cn('gap-2 text-xs font-semibold uppercase tracking-wide', nivelColor.light, nivelColor.text)}>
                                {scoreData.nivel === 'baixo' && <CheckCircle size={14} />}
                                {scoreData.nivel === 'moderado' && <AlertTriangle size={14} />}
                                {scoreData.nivel === 'alto' && <XCircle size={14} />}
                                {scoreData.nivel_label}
                            </Badge>
                            <p className="mt-4 max-w-md text-sm text-muted-foreground">
                                {scoreData.nivel === 'baixo' && 'Sua operação está saneada e sob controle. Continue monitorando regularmente.'}
                                {scoreData.nivel === 'moderado' && 'Atenção recomendada para pontos específicos de renovação, vencimentos ou pendências documentais.'}
                                {scoreData.nivel === 'alto' && 'Nível crítico! Recomenda-se revisão imediata de cláusulas sensíveis e regularização de documentos.'}
                            </p>
                            <p className="mt-4 text-[10px] uppercase tracking-widest text-muted-foreground/70">
                                Atualizado em: {new Date(scoreData.atualizado_em).toLocaleString('pt-BR')}
                            </p>
                        </div>

                        {/* Botão Ver Detalhes */}
                        <Button onClick={() => setShowDetalhes(!showDetalhes)}>
                            <Eye size={16} />
                            {showDetalhes ? 'Ocultar' : 'Ver Detalhes'}
                            <ChevronRight size={14} className={cn('transition-transform', showDetalhes && 'rotate-90')} />
                        </Button>
                    </div>
                </CardContent>
            </Card>

            {/* Detalhes por Pilar */}
            {showDetalhes && (
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
                    <PilarCard pilar={scoreData.pilares.contratos} icon={<FileText size={20} />} />
                    <PilarCard pilar={scoreData.pilares.certidoes} icon={<Award size={20} />} />
                    <PilarCard pilar={scoreData.pilares.procuracoes} icon={<FileText size={20} />} />
                    <PilarCard pilar={scoreData.pilares.riscos_declarados} icon={<AlertTriangle size={20} />} tone="text-destructive" />
                </div>
            )}

            {/* Lista de Alertas */}
            <Card className="shadow-none overflow-hidden py-0">
                <CardHeader className="border-b py-4">
                    <CardTitle className="flex items-center gap-3 text-sm">
                        <span className="flex size-8 items-center justify-center rounded-lg bg-red-50 text-red-500">
                            <AlertTriangle size={16} />
                        </span>
                        <span>
                            Alertas Ativos
                            <p className="text-xs font-normal text-muted-foreground">{alertas.length} item(s) requerem atenção</p>
                        </span>
                    </CardTitle>
                </CardHeader>

                <CardContent className="p-0">
                    {alertas.length === 0 ? (
                        <div className="p-16 text-center">
                            <CheckCircle size={48} className="mx-auto mb-4 text-emerald-200" />
                            <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Nenhum alerta ativo</p>
                        </div>
                    ) : (
                        <div className="divide-y divide-border">
                            {alertas.map((alerta, idx) => (
                                <div key={`${alerta.tipo}-${alerta.id}-${idx}`} className="flex items-center gap-4 p-4 transition-colors hover:bg-muted/50">
                                    <div className={cn(
                                        'flex size-9 shrink-0 items-center justify-center rounded-lg',
                                        alerta.tipo === 'documento' ? 'bg-amber-50 text-amber-600' :
                                            alerta.tipo === 'clausula_sensivel' ? 'bg-red-50 text-red-600' :
                                                alerta.tipo === 'certidao' ? 'bg-primary/5 text-primary' :
                                                    'bg-muted text-muted-foreground'
                                    )}>
                                        {alerta.tipo === 'certidao' ? <Award size={16} /> : <FileText size={16} />}
                                    </div>
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm font-semibold">{alerta.titulo}</p>
                                        <p className="text-xs text-muted-foreground">{alerta.descricao}</p>
                                        {alerta.nota && (
                                            <p className="mt-1 text-xs italic text-muted-foreground">"{alerta.nota}"</p>
                                        )}
                                    </div>
                                    {alerta.data_vencimento && (
                                        <div className="flex items-center gap-1 text-xs text-muted-foreground">
                                            <Clock size={12} />
                                            {new Date(alerta.data_vencimento + 'T00:00:00').toLocaleDateString('pt-BR')}
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}
                </CardContent>
            </Card>
        </div>
    );
}

// Componente para card de pilar
function PilarCard({ pilar, icon, tone }: { pilar: PilarDetalhes; icon: React.ReactNode; tone?: string }) {
    return (
        <Card className="shadow-none">
            <CardContent className="p-5">
                <div className="mb-4 flex items-center gap-3">
                    <div className={cn('rounded-lg bg-muted p-2.5', tone || 'text-foreground')}>
                        {icon}
                    </div>
                    <div>
                        <h3 className="text-sm font-semibold">{pilar.nome}</h3>
                        <p className="text-xs text-muted-foreground">Peso: {pilar.peso}</p>
                    </div>
                </div>

                {/* Barra de progresso */}
                <div className="mb-4">
                    <div className="mb-1 flex items-center justify-between">
                        <span className="text-2xl font-semibold tracking-tight">{pilar.pontos}</span>
                        <span className="text-xs text-muted-foreground">/ {pilar.peso_pontos} pts</span>
                    </div>
                    <div className="h-1.5 overflow-hidden rounded-full bg-muted">
                        <div
                            className={cn('h-full rounded-full bg-primary transition-all duration-500')}
                            style={{ width: `${pilar.percentual}%` }}
                        />
                    </div>
                </div>

                {/* Detalhes */}
                <div className="space-y-1">
                    {Object.entries(pilar.detalhes).map(([key, value]) => (
                        <div key={key} className="flex justify-between text-xs">
                            <span className="capitalize text-muted-foreground">{key.replace(/_/g, ' ')}</span>
                            <span className="font-semibold">{value}</span>
                        </div>
                    ))}
                </div>
            </CardContent>
        </Card>
    );
}
