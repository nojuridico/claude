import { useCallback, useEffect, useState } from 'react';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

export interface OperacaoCategoria {
    id: number;
    nome: string;
}

/**
 * Tarefa 4 (Ajustes Finais, decisao 2): catalogo de categorias de operacao
 * da empresa, usado pelo combobox do campo "Operação" (detalhe do
 * documento e upload). Espelha o padrao de `useHabilidade` (token em
 * localStorage, empresa_id via query string).
 */
export function useOperacaoCategorias(empresaId: number | null) {
    const [categorias, setCategorias] = useState<OperacaoCategoria[]>([]);
    const [loading, setLoading] = useState(false);

    const carregar = useCallback(async () => {
        if (!empresaId) {
            setCategorias([]);
            return;
        }
        setLoading(true);
        try {
            const token = localStorage.getItem('empresa_token');
            const response = await fetch(`${API_URL}/empresa/operacao-categorias?empresa_id=${empresaId}`, {
                headers: {
                    'Authorization': `Bearer ${token}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setCategorias(Array.isArray(data) ? data : []);
            }
        } catch (error) {
            console.error('Erro ao carregar categorias de operação:', error);
        } finally {
            setLoading(false);
        }
    }, [empresaId]);

    useEffect(() => {
        carregar();
    }, [carregar]);

    return { categorias, loading, recarregar: carregar };
}
