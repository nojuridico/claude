import React, { useState, useEffect } from 'react';
import { toast } from 'sonner';
import { Loader2, Shield, FileCheck, ShieldCheck, AlertTriangle, Save } from 'lucide-react';
import { useEmpresaAuth } from '../components/EmpresaAuthContext';
import useHabilidade from '../hooks/useHabilidade';
import { Button } from '../../components/ui/button';
import { Card, CardContent } from '../../components/ui/card';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface AlertaModuloConfig {
    ativo: boolean;
    dias: number[];
}

interface AlertaConfig {
    procuracoes: AlertaModuloConfig;
    certidoes: AlertaModuloConfig;
    obrigacoes: AlertaModuloConfig;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const DIAS_DISPONIVEIS = [1, 2, 3, 4, 5, 10, 15, 30, 60, 90];

const AlertaConfigPage: React.FC = () => {
    const { empresaAtiva } = useEmpresaAuth();
    const { temModuloPlano } = useHabilidade(empresaAtiva?.id || null);
    const [config, setConfig] = useState<AlertaConfig>({
        procuracoes: { ativo: true, dias: [1, 2, 3, 4, 5, 10, 15, 30, 60, 90] },
        certidoes: { ativo: true, dias: [1, 2, 3, 4, 5, 10, 15, 30, 60, 90] },
        obrigacoes: { ativo: true, dias: [1, 2, 3, 4, 5, 10, 15, 30, 60, 90] },
    });
    const [loading, setLoading] = useState(true);
    const [salvando, setSalvando] = useState(false);

    const getToken = () => localStorage.getItem('empresa_token');

    useEffect(() => {
        carregarConfig();
    }, []);

    const carregarConfig = async () => {
        setLoading(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/alertas-config?empresa_id=${empresaAtiva.id}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                // Normalizar formato antigo (dias_antes_vencimento) para o novo (dias array)
                const normalized: AlertaConfig = {
                    procuracoes: normalizarModulo(data.procuracoes),
                    certidoes: normalizarModulo(data.certidoes),
                    obrigacoes: normalizarModulo(data.obrigacoes),
                };
                setConfig(normalized);
            }
        } catch (error) {
            console.error('Erro ao carregar configurações de alertas:', error);
        } finally {
            setLoading(false);
        }
    };

    const normalizarModulo = (modulo: any): AlertaModuloConfig => {
        if (!modulo) return { ativo: true, dias: [...DIAS_DISPONIVEIS] };

        // Se já tem formato novo (dias array)
        if (Array.isArray(modulo.dias)) {
            return { ativo: modulo.ativo ?? true, dias: modulo.dias };
        }

        // Formato antigo (habilitado + dias_antes_vencimento single number)
        if ('habilitado' in modulo) {
            return {
                ativo: modulo.habilitado ?? true,
                dias: [...DIAS_DISPONIVEIS],
            };
        }

        return { ativo: true, dias: [...DIAS_DISPONIVEIS] };
    };

    const salvarConfig = async () => {
        setSalvando(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const response = await fetch(`${API_URL}/empresa/alertas-config?empresa_id=${empresaAtiva.id}`, {
                method: 'PUT',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify(config),
            });
            if (response.ok) {
                toast.success('Configurações de alertas salvas com sucesso!');
            } else {
                const data = await response.json();
                toast.error(data.message || 'Erro ao salvar configurações');
            }
        } catch (error) {
            console.error('Erro ao salvar configurações:', error);
            toast.error('Erro de conexão');
        } finally {
            setSalvando(false);
        }
    };

    const toggleAtivo = (tipo: keyof AlertaConfig) => {
        setConfig(prev => ({
            ...prev,
            [tipo]: {
                ...prev[tipo],
                ativo: !prev[tipo].ativo,
            },
        }));
    };

    const toggleDia = (tipo: keyof AlertaConfig, dia: number) => {
        setConfig(prev => {
            const diasAtuais = prev[tipo].dias;
            const novosDias = diasAtuais.includes(dia)
                ? diasAtuais.filter(d => d !== dia)
                : [...diasAtuais, dia].sort((a, b) => a - b);
            return {
                ...prev,
                [tipo]: {
                    ...prev[tipo],
                    dias: novosDias,
                },
            };
        });
    };

    const selecionarTodos = (tipo: keyof AlertaConfig) => {
        setConfig(prev => ({
            ...prev,
            [tipo]: {
                ...prev[tipo],
                dias: [...DIAS_DISPONIVEIS],
            },
        }));
    };

    const limparTodos = (tipo: keyof AlertaConfig) => {
        setConfig(prev => ({
            ...prev,
            [tipo]: {
                ...prev[tipo],
                dias: [],
            },
        }));
    };

    const tiposAlertaTodos = [
        {
            key: 'procuracoes' as keyof AlertaConfig,
            label: 'Procurações',
            descricao: 'Alertas quando procurações estiverem próximas do vencimento',
            icon: FileCheck,
            modulo: 'procuracoes',
        },
        {
            key: 'certidoes' as keyof AlertaConfig,
            label: 'Certidões',
            descricao: 'Alertas quando certidões estiverem próximas do vencimento',
            icon: ShieldCheck,
            modulo: 'certidoes',
        },
        {
            key: 'obrigacoes' as keyof AlertaConfig,
            label: 'Obrigações',
            descricao: 'Alertas quando obrigações acessórias estiverem próximas do prazo',
            icon: AlertTriangle,
            modulo: 'contratos', // obrigações sao parte do modulo de documentos/contratos
        },
    ];

    // Mostra apenas tipos cujos modulos estao no plano da empresa
    const tiposAlerta = tiposAlertaTodos.filter(t => temModuloPlano(t.modulo));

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
                title="Configuração de Alertas"
                description="Personalize notificações de vencimento por módulo"
                actions={
                    <Button onClick={salvarConfig} disabled={salvando}>
                        {salvando ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                        Salvar Configurações
                    </Button>
                }
            />

            {/* Info box */}
            <Alert>
                <Shield />
                <AlertDescription>
                    <p className="font-semibold text-foreground">Como funciona?</p>
                    <p>
                        Selecione com quantos dias de antecedência deseja ser alertado sobre vencimentos.
                        Cada módulo pode ser habilitado/desabilitado individualmente. Os alertas são enviados por email e aparecem como notificações no sistema.
                    </p>
                </AlertDescription>
            </Alert>

            {/* Cards de configuração */}
            <div className="space-y-4">
                {tiposAlerta.length === 0 && (
                    <Card className="shadow-none">
                        <CardContent className="py-8 text-center text-sm text-muted-foreground">
                            Nenhum módulo de vencimento disponível no seu plano.
                        </CardContent>
                    </Card>
                )}
                {tiposAlerta.map(tipo => {
                    const alertConfig = config[tipo.key];
                    const todosAtivos = DIAS_DISPONIVEIS.every(d => alertConfig.dias.includes(d));
                    return (
                        <Card key={tipo.key} className={cn('shadow-none transition-opacity', !alertConfig.ativo && 'opacity-60')}>
                            <CardContent className="py-2">
                                <div className="flex items-center justify-between">
                                    <div className="flex items-center gap-4">
                                        <div className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-muted text-foreground">
                                            <tipo.icon size={20} />
                                        </div>
                                        <div>
                                            <h3 className="text-sm font-semibold">{tipo.label}</h3>
                                            <p className="mt-0.5 text-xs text-muted-foreground">{tipo.descricao}</p>
                                        </div>
                                    </div>
                                    {/* Toggle */}
                                    <label className="relative inline-flex shrink-0 cursor-pointer items-center">
                                        <input
                                            type="checkbox"
                                            checked={alertConfig.ativo}
                                            onChange={() => toggleAtivo(tipo.key)}
                                            className="peer sr-only"
                                        />
                                        <div className="peer h-6 w-11 rounded-full bg-muted transition-colors after:absolute after:start-[2px] after:top-[2px] after:size-5 after:rounded-full after:border after:border-border after:bg-white after:transition-all after:content-[''] peer-checked:bg-primary peer-checked:after:translate-x-full peer-checked:after:border-white peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-primary/20" />
                                    </label>
                                </div>

                                {/* Configuração de dias */}
                                {alertConfig.ativo && (
                                    <div className="mt-5 pl-15">
                                        <div className="mb-3 flex items-center justify-between">
                                            <span className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                                Alertar com antecedência de:
                                            </span>
                                            <button
                                                onClick={() => todosAtivos ? limparTodos(tipo.key) : selecionarTodos(tipo.key)}
                                                className="text-xs font-medium text-primary hover:underline"
                                            >
                                                {todosAtivos ? 'Limpar todos' : 'Selecionar todos'}
                                            </button>
                                        </div>
                                        {/* Day chips grid */}
                                        <div className="flex flex-wrap gap-2">
                                            {DIAS_DISPONIVEIS.map(dia => {
                                                const ativo = alertConfig.dias.includes(dia);
                                                return (
                                                    <button
                                                        key={dia}
                                                        onClick={() => toggleDia(tipo.key, dia)}
                                                        className={cn(
                                                            'rounded-md border px-3 py-1.5 text-xs font-semibold transition-colors',
                                                            ativo
                                                                ? 'border-transparent bg-primary text-primary-foreground'
                                                                : 'border-border bg-muted/50 text-muted-foreground hover:bg-muted'
                                                        )}
                                                    >
                                                        {dia}D
                                                    </button>
                                                );
                                            })}
                                        </div>
                                        {alertConfig.dias.length === 0 && (
                                            <p className="mt-2 text-xs font-medium text-warning">
                                                ⚠ Nenhum dia selecionado — nenhum alerta será enviado
                                            </p>
                                        )}
                                        {alertConfig.dias.length > 0 && (
                                            <p className="mt-2 text-xs text-muted-foreground">
                                                {alertConfig.dias.length} alerta{alertConfig.dias.length > 1 ? 's' : ''} configurado{alertConfig.dias.length > 1 ? 's' : ''}: {alertConfig.dias.map(d => `${d}D`).join(', ')} antes do vencimento
                                            </p>
                                        )}
                                    </div>
                                )}
                            </CardContent>
                        </Card>
                    );
                })}
            </div>
        </div>
    );
};

export default AlertaConfigPage;
