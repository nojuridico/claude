import { useEffect, useState } from 'react';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

export interface SaasConfig {
    logoUrl: string;
    nomeSistema: string;
    telefone: string | null;
    loading: boolean;
}

export function useSaasConfig(): SaasConfig {
    const [logoUrl, setLogoUrl] = useState('');
    const [nomeSistema, setNomeSistema] = useState('NoJurídico');
    const [telefone, setTelefone] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);

    useEffect(() => {
        let cancelled = false;
        const carregar = async () => {
            try {
                const response = await fetch(`${API_URL}/configuracoes-saas`);
                if (response.ok) {
                    const data = await response.json();
                    if (cancelled) return;
                    if (data.logo_url) setLogoUrl(data.logo_url);
                    if (data.nome_sistema) setNomeSistema(data.nome_sistema);
                    if (data.telefone) setTelefone(data.telefone);
                }
            } catch (error) {
                console.error('Erro ao carregar configurações:', error);
            } finally {
                if (!cancelled) setLoading(false);
            }
        };
        carregar();
        return () => {
            cancelled = true;
        };
    }, []);

    return { logoUrl, nomeSistema, telefone, loading };
}
