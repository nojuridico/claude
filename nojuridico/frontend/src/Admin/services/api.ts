import axios from 'axios';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const api = axios.create({
    baseURL: API_URL,
    headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
    },
});

// Interceptor para adicionar token
api.interceptors.request.use((config) => {
    const token = localStorage.getItem('admin_token');
    if (token) {
        config.headers.Authorization = `Bearer ${token}`;
    }
    return config;
});

// Interceptor para tratar erros
api.interceptors.response.use(
    (response) => response,
    (error) => {
        if (error.response?.status === 401) {
            localStorage.removeItem('admin_token');
            localStorage.removeItem('admin_user');
            window.location.href = '/';
        }
        return Promise.reject(error);
    }
);

// Auth
export const authService = {
    login: (email: string, password: string) =>
        api.post('/login', { email, password }),
    logout: () => api.post('/logout'),
    me: () => api.get('/me'),
};

// Empresas
export const empresaService = {
    list: (params?: Record<string, any>) => api.get('/admin/empresas', { params }),
    get: (id: number) => api.get(`/admin/empresas/${id}`),
    create: (data: any) => api.post('/admin/empresas', data),
    update: (id: number, data: any) => api.put(`/admin/empresas/${id}`, data),
    delete: (id: number) => api.delete(`/admin/empresas/${id}`),
    exportar: (id: number) => api.get(`/admin/empresas/${id}/exportar`),
    exportacoes: (id: number) => api.get(`/admin/empresas/${id}/exportacoes`),
    baixarExportacao: (exportacaoId: number) => api.get(`/admin/exportacoes/${exportacaoId}/baixar`, { responseType: 'blob' }),
};

// Planos
export const planoService = {
    list: (params?: Record<string, any>) => api.get('/admin/planos', { params }),
    get: (id: number) => api.get(`/admin/planos/${id}`),
    create: (data: any) => api.post('/admin/planos', data),
    update: (id: number, data: any) => api.put(`/admin/planos/${id}`, data),
    delete: (id: number) => api.delete(`/admin/planos/${id}`),
};

// Assinaturas
export const assinaturaService = {
    list: (params?: Record<string, any>) => api.get('/admin/assinaturas', { params }),
    get: (id: number) => api.get(`/admin/assinaturas/${id}`),
    create: (data: any) => api.post('/admin/assinaturas', data),
    update: (id: number, data: any) => api.put(`/admin/assinaturas/${id}`, data),
    delete: (id: number) => api.delete(`/admin/assinaturas/${id}`),
};

// Pagamentos
export const pagamentoService = {
    list: (params?: Record<string, any>) => api.get('/admin/pagamentos', { params }),
    get: (id: number) => api.get(`/admin/pagamentos/${id}`),
    create: (data: any) => api.post('/admin/pagamentos', data),
    update: (id: number, data: any) => api.put(`/admin/pagamentos/${id}`, data),
    delete: (id: number) => api.delete(`/admin/pagamentos/${id}`),
};

// Usuários
export const userService = {
    list: (params?: Record<string, any>) => api.get('/admin/usuarios', { params }),
    get: (id: number) => api.get(`/admin/usuarios/${id}`),
    create: (data: any) => api.post('/admin/usuarios', data),
    update: (id: number, data: any) => api.put(`/admin/usuarios/${id}`, data),
    delete: (id: number) => api.delete(`/admin/usuarios/${id}`),
};

// Grupos
export const grupoService = {
    list: (params?: Record<string, any>) => api.get('/admin/grupos', { params }),
    get: (id: number) => api.get(`/admin/grupos/${id}`),
    create: (data: any) => api.post('/admin/grupos', data),
    update: (id: number, data: any) => api.put(`/admin/grupos/${id}`, data),
    delete: (id: number) => api.delete(`/admin/grupos/${id}`),
};

// Habilidades
export const habilidadeService = {
    list: (params?: Record<string, any>) => api.get('/admin/habilidades', { params }),
};

// Setores
export const setorService = {
    list: (params?: Record<string, any>) => api.get('/admin/setores', { params }),
    get: (id: number) => api.get(`/admin/setores/${id}`),
    create: (data: any) => api.post('/admin/setores', data),
    update: (id: number, data: any) => api.put(`/admin/setores/${id}`, data),
    delete: (id: number) => api.delete(`/admin/setores/${id}`),
    listar: () => api.get('/admin/setores-lista'),
};

// IA - Configurações (chave global do admin)
export const aiConfigService = {
    list: () => api.get('/admin/ai-configs'),
    create: (data: any) => api.post('/admin/ai-configs', data),
    update: (id: number, data: any) => api.put(`/admin/ai-configs/${id}`, data),
    delete: (id: number) => api.delete(`/admin/ai-configs/${id}`),
    testar: (id: number) => api.post(`/admin/ai-configs/${id}/testar`),
};

// GreenSign - AR digital (credencial por cliente/CNPJ, cadastrada pelo Admin)
export const greenSignConfigService = {
    listEmpresas: (params?: Record<string, any>) => api.get('/admin/greensign-configs', { params }),
    show: (empresaId: number) => api.get(`/admin/greensign-configs/${empresaId}`),
    update: (empresaId: number, data: any) => api.post(`/admin/greensign-configs/${empresaId}`, data),
    testar: (empresaId: number) => api.post(`/admin/greensign-configs/${empresaId}/testar`),
};

// IA - Assistente (gerar/sugerir/melhorar)
export const aiService = {
    gerarModelo: (data: { descricao: string; categoria?: string; partes?: string[]; variaveis?: string[] }) =>
        api.post('/admin/ai/gerar-modelo', data),
    sugerirClausula: (data: { descricao: string; contexto?: string; variaveis?: string[] }) =>
        api.post('/admin/ai/sugerir-clausula', data),
    melhorar: (data: { html: string; instrucao: string; variaveis?: string[] }) =>
        api.post('/admin/ai/melhorar', data),
    avaliar: (data: { html: string; foco?: string }) =>
        api.post('/admin/ai/avaliar', data),
    tirarDuvida: (data: { pergunta: string; contexto?: string }) =>
        api.post('/admin/ai/duvida', data),
    analisarMetadadosModelo: (arquivo: File) => {
        const fd = new FormData();
        fd.append('arquivo', arquivo);
        return api.post('/admin/modelos/analisar-metadados-ia', fd, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
    },
};

// Categorias de Modelos (admin)
export const modeloCategoriaService = {
    list: (params?: Record<string, any>) => api.get('/admin/modelo-categorias', { params }),
    get: (id: number) => api.get(`/admin/modelo-categorias/${id}`),
    create: (data: any) => api.post('/admin/modelo-categorias', data),
    update: (id: number, data: any) => api.put(`/admin/modelo-categorias/${id}`, data),
    delete: (id: number) => api.delete(`/admin/modelo-categorias/${id}`),
};

// Modelos (master templates do admin)
export const modeloAdminService = {
    list: (params?: Record<string, any>) => api.get('/admin/modelos', { params }),
    get: (id: number) => api.get(`/admin/modelos/${id}`),
    create: (data: FormData) => api.post('/admin/modelos', data, {
        headers: { 'Content-Type': 'multipart/form-data' },
    }),
    update: (id: number, data: FormData) => api.post(`/admin/modelos/${id}?_method=PUT`, data, {
        headers: { 'Content-Type': 'multipart/form-data' },
    }),
    delete: (id: number) => api.delete(`/admin/modelos/${id}`),
    categorias: () => api.get('/admin/modelos/categorias'),
    uploadArquivo: (id: number, arquivo: File) => {
        const fd = new FormData();
        fd.append('arquivo', arquivo);
        return api.post(`/admin/modelos/${id}/upload-arquivo`, fd, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
    },
    download: (id: number) => api.get(`/admin/modelos/${id}/download`, { responseType: 'blob' }),
    salvarCampos: (id: number, campos: any[]) => api.post(`/admin/modelos/${id}/campos`, { campos }),
    copiasEmpresas: (id: number) => api.get(`/admin/modelos/${id}/copias-empresas`),
    enviarParaEmpresas: (id: number, empresaIds: number[]) =>
        api.post(`/admin/modelos/${id}/enviar`, { empresa_ids: empresaIds }),
    propagarAtualizacao: (id: number, empresaIds?: number[]) =>
        api.post(`/admin/modelos/${id}/propagar`, empresaIds ? { empresa_ids: empresaIds } : {}),
};

// Impersonate
export const impersonateService = {
    gerarToken: (empresaId: number, userId?: number) =>
        api.post('/admin/impersonate/gerar-token', { empresa_id: empresaId, user_id: userId }),
    listar: () => api.get('/admin/impersonate/listar'),
};

export default api;
