import { useState, useEffect, useCallback } from 'react';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface PermissoesData {
    is_owner: boolean;
    grupo: { id: number; nome: string } | null;
    habilidades: string[];
    todas_permissoes: boolean;
    modulos_plano: string[];
}

interface UseHabilidadeReturn {
    habilidades: string[];
    modulosPlano: string[];
    isOwner: boolean;
    loading: boolean;
    todasPermissoes: boolean;
    temHabilidade: (habilidade: string) => boolean;
    temAlgumaHabilidade: (habilidades: string[]) => boolean;
    podeAcessar: (modulo: string, acao?: string) => boolean;
    temModuloPlano: (modulo: string) => boolean;
    recarregar: () => Promise<void>;
}

export const useHabilidade = (empresaId: number | null): UseHabilidadeReturn => {
    const [data, setData] = useState<PermissoesData | null>(null);
    const [loading, setLoading] = useState(true);

    const carregarPermissoes = useCallback(async () => {
        if (!empresaId) {
            setData(null);
            setLoading(false);
            return;
        }

        setLoading(true);
        try {
            const token = localStorage.getItem('empresa_token');
            const response = await fetch(`${API_URL}/empresa/minhas-habilidades?empresa_id=${empresaId}`, {
                headers: {
                    'Authorization': `Bearer ${token}`,
                    'Content-Type': 'application/json',
                },
            });

            if (response.ok) {
                const result = await response.json();
                setData(result);
            } else {
                setData(null);
            }
        } catch (error) {
            console.error('Erro ao carregar permissões:', error);
            setData(null);
        } finally {
            setLoading(false);
        }
    }, [empresaId]);

    useEffect(() => {
        carregarPermissoes();
    }, [carregarPermissoes]);

    const temHabilidade = useCallback((habilidade: string): boolean => {
        if (!data) return false;
        if (data.is_owner || data.todas_permissoes) return true;
        return data.habilidades.includes(habilidade);
    }, [data]);

    const temAlgumaHabilidade = useCallback((habilidades: string[]): boolean => {
        if (!data) return false;
        if (data.is_owner || data.todas_permissoes) return true;
        return habilidades.some(h => data.habilidades.includes(h));
    }, [data]);

    /**
     * Verifica se o plano da empresa tem o módulo
     */
    const moduloDoPlano = useCallback((modulo: string): string => {
        // Espelha PermissaoService::MAPA_MODULO_PLANO no backend: habilidades
        // cujo prefixo nao e o nome do modulo vendido. Faltar aqui esconde o
        // menu ate para o owner.
        const mapa: Record<string, string> = {
            arquivos: 'contratos',
            modelos: 'contratos',
            notificacoes_extrajudiciais: 'greensign',
        };

        return mapa[modulo] || modulo;
    }, []);

    const temModuloPlano = useCallback((modulo: string): boolean => {
        if (!data) return false;
        const moduloPlano = moduloDoPlano(modulo);
        // Se não tem módulos definidos no plano, libera tudo (retrocompatibilidade)
        if (!data.modulos_plano || data.modulos_plano.length === 0) return true;
        return data.modulos_plano.includes(moduloPlano);
    }, [data, moduloDoPlano]);

    // Módulos básicos que todos os planos têm (não são opcionais)
    const MODULOS_BASICOS = ['grupos', 'usuarios'];

    /**
     * Verifica se pode acessar um módulo (ex: 'partes', 'contratos')
     * AGORA VERIFICA: 1) Se o plano tem o módulo (exceto módulos básicos) 2) Se o user tem habilidade
     * Se acao for especificada, verifica 'modulo.acao' (ex: 'partes.cadastrar')
     * Se não, verifica se tem QUALQUER habilidade do módulo
     */
    const podeAcessar = useCallback((modulo: string, acao?: string): boolean => {
        if (!data) return false;

        // Módulos básicos (grupos, usuarios) não precisam verificar plano
        const ehModuloBasico = MODULOS_BASICOS.includes(modulo);

        // Primeiro verifica se o plano da empresa tem o módulo
        // Se modulos_plano estiver vazio, permite tudo (retrocompatibilidade)
        // Módulos básicos ignoram essa verificação
        if (!ehModuloBasico && data.modulos_plano && data.modulos_plano.length > 0) {
            if (!data.modulos_plano.includes(moduloDoPlano(modulo))) {
                return false; // Plano não tem o módulo
            }
        }

        // Depois verifica permissões do usuário
        if (data.is_owner || data.todas_permissoes) return true;

        if (acao) {
            return data.habilidades.includes(`${modulo}.${acao}`);
        }

        // Verifica se tem qualquer habilidade do módulo
        return data.habilidades.some(h => h.startsWith(`${modulo}.`));
    }, [data, moduloDoPlano]);

    return {
        habilidades: data?.habilidades || [],
        modulosPlano: data?.modulos_plano || [],
        isOwner: data?.is_owner || false,
        loading,
        todasPermissoes: data?.todas_permissoes || false,
        temHabilidade,
        temAlgumaHabilidade,
        podeAcessar,
        temModuloPlano,
        recarregar: carregarPermissoes,
    };
};

export default useHabilidade;
