import { useState, useEffect, useCallback } from 'react';
import { Bot, Loader2, RefreshCw, AlertTriangle } from 'lucide-react';
import { useToast } from '../components/ToastProvider';
import { Button } from '../../components/ui/button';
import { Card, CardContent } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../components/ui/table';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface ConsumoPorEmpresa {
    empresa_id: number;
    empresa: string;
    chamadas: number;
    creditos: number;
    tokens: number;
    custo_centavos: number;
    estimadas: number;
}

function formatBRLFromCentavos(centavos: number): string {
    return (centavos / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
}

export default function ConsumoIaPage() {
    const toast = useToast();
    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [linhas, setLinhas] = useState<ConsumoPorEmpresa[]>([]);

    const getAuthHeaders = (): Record<string, string> => {
        const token = localStorage.getItem('admin_token');
        return {
            Authorization: `Bearer ${token}`,
            'Content-Type': 'application/json',
        };
    };

    const carregar = useCallback(async () => {
        setRefreshing(true);
        try {
            const res = await fetch(`${API_URL}/admin/ia/consumo`, { headers: getAuthHeaders() });
            if (res.ok) {
                setLinhas(await res.json());
            } else {
                toast.error('Erro', 'Não foi possível carregar o consumo de IA.');
            }
        } catch (error) {
            toast.error('Erro', 'Erro de conexão ao carregar o consumo de IA.');
        } finally {
            setLoading(false);
            setRefreshing(false);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => { carregar(); }, [carregar]);

    const totalCreditos = linhas.reduce((acc, l) => acc + l.creditos, 0);
    const totalCustoCentavos = linhas.reduce((acc, l) => acc + l.custo_centavos, 0);

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    return (
        <div className="space-y-6">
            <PageHeader
                title="Consumo de IA"
                description="Chamadas, créditos, tokens e custo estimado por empresa — extrato completo, sem recorte de ciclo"
                actions={
                    <Button variant="outline" size="sm" onClick={carregar} disabled={refreshing}>
                        <RefreshCw className={cn('mr-2 size-3.5', refreshing && 'animate-spin')} />
                        {refreshing ? 'Atualizando...' : 'Atualizar'}
                    </Button>
                }
            />

            <div className="grid grid-cols-2 gap-4 sm:grid-cols-3">
                <Card className="shadow-none">
                    <CardContent className="p-4">
                        <p className="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground">Empresas com uso</p>
                        <p className="mt-1 text-2xl font-semibold">{linhas.length}</p>
                    </CardContent>
                </Card>
                <Card className="shadow-none">
                    <CardContent className="p-4">
                        <p className="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground">Créditos consumidos (líquido)</p>
                        <p className="mt-1 text-2xl font-semibold">{totalCreditos.toLocaleString('pt-BR')}</p>
                    </CardContent>
                </Card>
                <Card className="shadow-none">
                    <CardContent className="p-4">
                        <p className="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground">Custo estimado (provedor)</p>
                        <p className="mt-1 text-2xl font-semibold">{formatBRLFromCentavos(totalCustoCentavos)}</p>
                    </CardContent>
                </Card>
            </div>

            <Card className="shadow-none">
                <CardContent className="p-0">
                    {linhas.length === 0 ? (
                        <div className="py-16 text-center">
                            <Bot size={48} className="mx-auto mb-4 text-muted-foreground/40" />
                            <p className="font-medium text-muted-foreground">Nenhum consumo de IA registrado ainda</p>
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Empresa</TableHead>
                                        <TableHead className="text-right">Chamadas</TableHead>
                                        <TableHead className="text-right">Créditos</TableHead>
                                        <TableHead className="text-right">Tokens</TableHead>
                                        <TableHead className="text-right">Custo (provedor)</TableHead>
                                        <TableHead className="text-right">Medição estimada</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {linhas.map((linha) => (
                                        <TableRow key={linha.empresa_id}>
                                            <TableCell className="font-medium">{linha.empresa}</TableCell>
                                            <TableCell className="text-right">{linha.chamadas.toLocaleString('pt-BR')}</TableCell>
                                            <TableCell className="text-right">{linha.creditos.toLocaleString('pt-BR')}</TableCell>
                                            <TableCell className="text-right">{linha.tokens.toLocaleString('pt-BR')}</TableCell>
                                            <TableCell className="text-right">{formatBRLFromCentavos(linha.custo_centavos)}</TableCell>
                                            <TableCell className="text-right">
                                                {linha.estimadas > 0 ? (
                                                    <Badge className="border-warning/30 bg-warning/10 text-warning">
                                                        <AlertTriangle size={11} className="mr-1" />
                                                        {linha.estimadas}
                                                    </Badge>
                                                ) : (
                                                    <span className="text-muted-foreground">—</span>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                </CardContent>
            </Card>
        </div>
    );
}
