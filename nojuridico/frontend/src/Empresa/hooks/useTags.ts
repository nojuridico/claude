import { useCallback, useEffect, useState } from 'react';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

/** Um dos três tipos marcáveis aceitos por `PUT empresa/tags/vinculos` (ver TagController::TIPOS_SUPORTADOS no backend). */
export type TagTipoMarcavel = 'documento' | 'procuracao' | 'notificacao_extrajudicial';

export interface Tag {
    id: number;
    nome: string;
    cor: string;
    /** Só vem em `GET empresa/tags` (soma dos três tipos) — usado para avisar antes de excluir. */
    uso_total?: number;
}

const getToken = () => localStorage.getItem('empresa_token');

const authHeaders = (empresaId: number | null): Record<string, string> => ({
    'Authorization': `Bearer ${getToken()}`,
    'Content-Type': 'application/json',
    'X-Empresa-Id': empresaId ? String(empresaId) : '',
});

/**
 * Ajustes 09/26 (prioridade especial, slides 4/5/7): catálogo de tags da
 * empresa e vínculo com os itens marcáveis (documentos, procurações e
 * notificações extrajudiciais). Espelha o padrão de `useOperacaoCategorias`,
 * mas transversal aos três módulos — por isso mora fora de qualquer página
 * específica e é consumido tanto pela tela de gerenciamento (Configurações
 * > Tags) quanto pelo seletor/chip usados nos três módulos.
 */
export function useTags(empresaId: number | null) {
    const [tags, setTags] = useState<Tag[]>([]);
    const [loading, setLoading] = useState(false);

    const carregar = useCallback(async () => {
        if (!empresaId) {
            setTags([]);
            return;
        }
        setLoading(true);
        try {
            const response = await fetch(`${API_URL}/empresa/tags`, {
                headers: authHeaders(empresaId),
            });
            if (response.ok) {
                const data = await response.json();
                setTags(Array.isArray(data) ? data : []);
            }
        } catch (error) {
            console.error('Erro ao carregar tags:', error);
        } finally {
            setLoading(false);
        }
    }, [empresaId]);

    useEffect(() => {
        carregar();
    }, [carregar]);

    /** POST empresa/tags. Retorna a tag criada (sem `uso_total` — acabou de nascer) ou null em erro (o chamador decide a mensagem). */
    const criarTag = useCallback(async (nome: string, cor?: string): Promise<{ tag: Tag | null; mensagemErro?: string }> => {
        try {
            const response = await fetch(`${API_URL}/empresa/tags`, {
                method: 'POST',
                headers: authHeaders(empresaId),
                body: JSON.stringify({ nome, ...(cor ? { cor } : {}) }),
            });
            const data = await response.json();
            if (response.ok) {
                const nova: Tag = { ...data, uso_total: 0 };
                setTags(prev => [...prev, nova].sort((a, b) => a.nome.localeCompare(b.nome, 'pt-BR')));
                return { tag: nova };
            }
            return { tag: null, mensagemErro: data.message || 'Erro ao criar tag' };
        } catch (error) {
            console.error('Erro ao criar tag:', error);
            return { tag: null, mensagemErro: 'Erro de conexão' };
        }
    }, [empresaId]);

    /** PUT empresa/tags/{id}. */
    const atualizarTag = useCallback(async (id: number, dados: { nome?: string; cor?: string }): Promise<{ tag: Tag | null; mensagemErro?: string }> => {
        try {
            const response = await fetch(`${API_URL}/empresa/tags/${id}`, {
                method: 'PUT',
                headers: authHeaders(empresaId),
                body: JSON.stringify(dados),
            });
            const data = await response.json();
            if (response.ok) {
                setTags(prev => prev
                    .map(t => (t.id === id ? { ...t, ...data } : t))
                    .sort((a, b) => a.nome.localeCompare(b.nome, 'pt-BR')));
                return { tag: data };
            }
            return { tag: null, mensagemErro: data.message || 'Erro ao atualizar tag' };
        } catch (error) {
            console.error('Erro ao atualizar tag:', error);
            return { tag: null, mensagemErro: 'Erro de conexão' };
        }
    }, [empresaId]);

    /** DELETE empresa/tags/{id} — o cascade dos vínculos é do backend, aqui só tira do catálogo local. */
    const excluirTag = useCallback(async (id: number): Promise<{ ok: boolean; mensagemErro?: string }> => {
        try {
            const response = await fetch(`${API_URL}/empresa/tags/${id}`, {
                method: 'DELETE',
                headers: authHeaders(empresaId),
            });
            const data = await response.json();
            if (response.ok) {
                setTags(prev => prev.filter(t => t.id !== id));
                return { ok: true };
            }
            return { ok: false, mensagemErro: data.message || 'Erro ao excluir tag' };
        } catch (error) {
            console.error('Erro ao excluir tag:', error);
            return { ok: false, mensagemErro: 'Erro de conexão' };
        }
    }, [empresaId]);

    /**
     * PUT empresa/tags/vinculos — SUBSTITUI o conjunto de tags do item pelo
     * enviado (não é incremental). Usado pelos três módulos marcáveis.
     */
    const vincularTags = useCallback(async (tipo: TagTipoMarcavel, id: number, tagIds: number[]): Promise<{ tags: Tag[] | null; mensagemErro?: string }> => {
        try {
            const response = await fetch(`${API_URL}/empresa/tags/vinculos`, {
                method: 'PUT',
                headers: authHeaders(empresaId),
                body: JSON.stringify({ tipo, id, tag_ids: tagIds }),
            });
            const data = await response.json();
            if (response.ok) {
                return { tags: data.tags || [] };
            }
            return { tags: null, mensagemErro: data.message || 'Erro ao salvar tags' };
        } catch (error) {
            console.error('Erro ao vincular tags:', error);
            return { tags: null, mensagemErro: 'Erro de conexão' };
        }
    }, [empresaId]);

    return { tags, loading, recarregar: carregar, criarTag, atualizarTag, excluirTag, vincularTags };
}

export default useTags;
