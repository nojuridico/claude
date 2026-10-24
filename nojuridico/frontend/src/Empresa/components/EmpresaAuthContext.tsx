import React, { createContext, useContext, useState, useEffect, ReactNode } from 'react';

interface Empresa {
    id: number;
    razao_social: string;
    cnpj?: string;
    cpf?: string;
    email?: string;
    nome_fantasia?: string;
    ativo: boolean;
    tem_assinatura_ativa?: boolean;
    assinatura_vencida?: boolean;
}

interface User {
    id: number;
    name: string;
    email: string;
    tipo: string;
    ativo: boolean;
}

interface EmpresaAuthContextType {
    user: User | null;
    empresas: Empresa[];
    empresaAtiva: Empresa | null;
    token: string | null;
    isAuthenticated: boolean;
    loading: boolean;
    login: (email: string, password: string) => Promise<{ success: boolean; message?: string }>;
    logout: () => void;
    selecionarEmpresa: (empresa: Empresa) => void;
    trocarEmpresa: () => void;
    updateUser: (userData: Partial<User>) => void;
}

const EmpresaAuthContext = createContext<EmpresaAuthContextType | null>(null);

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

export const EmpresaAuthProvider: React.FC<{ children: ReactNode }> = ({ children }) => {
    const [user, setUser] = useState<User | null>(null);
    const [empresas, setEmpresas] = useState<Empresa[]>([]);
    const [empresaAtiva, setEmpresaAtiva] = useState<Empresa | null>(null);
    const [token, setToken] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);

    useEffect(() => {
        const storedToken = localStorage.getItem('empresa_token');
        const storedUser = localStorage.getItem('empresa_user');
        const storedEmpresas = localStorage.getItem('empresa_empresas');
        const storedEmpresaAtiva = sessionStorage.getItem('empresa_ativa');

        if (storedToken && storedUser) {
            setToken(storedToken);
            setUser(JSON.parse(storedUser));

            if (storedEmpresas) setEmpresas(JSON.parse(storedEmpresas));
            if (storedEmpresaAtiva) setEmpresaAtiva(JSON.parse(storedEmpresaAtiva));

            // Refresh /me em background para pegar empresas criadas depois do login
            // (ex: usuario cadastrou, pagou checkout — empresa foi criada apos o login)
            fetch(`${API_URL}/me`, { headers: { Authorization: `Bearer ${storedToken}` } })
                .then(r => r.ok ? r.json() : null)
                .then(data => {
                    if (!data) return;
                    if (data.user) {
                        setUser(data.user);
                        localStorage.setItem('empresa_user', JSON.stringify(data.user));
                    }
                    if (Array.isArray(data.empresas)) {
                        setEmpresas(data.empresas);
                        localStorage.setItem('empresa_empresas', JSON.stringify(data.empresas));
                        // Se nao tem empresa ativa selecionada e ha exatamente 1 disponivel, auto-seleciona
                        if (!storedEmpresaAtiva && data.empresas.length === 1 && !data.empresas[0].bloqueada) {
                            const empresa = data.empresas[0];
                            setEmpresaAtiva(empresa);
                            sessionStorage.setItem('empresa_ativa', JSON.stringify(empresa));
                        }
                    }
                })
                .catch(() => { /* mantem o que veio do localStorage */ })
                .finally(() => setLoading(false));
        } else {
            setLoading(false);
        }
    }, []);

    const login = async (email: string, password: string): Promise<{ success: boolean; message?: string }> => {
        try {
            const response = await fetch(`${API_URL}/login`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ email, password }),
            });

            const data = await response.json();

            if (!response.ok) {
                return { success: false, message: data.message || data.errors?.email?.[0] || 'Erro ao fazer login' };
            }

            // Verificar se é usuário do tipo empresa
            if (data.user.tipo !== 'empresa') {
                return { success: false, message: 'Esta área é restrita para usuários de empresa.' };
            }

            // Salvar dados
            setToken(data.token);
            setUser(data.user);
            setEmpresas(data.empresas || []);

            localStorage.setItem('empresa_token', data.token);
            localStorage.setItem('empresa_user', JSON.stringify(data.user));
            localStorage.setItem('empresa_empresas', JSON.stringify(data.empresas || []));

            // Se só tem uma empresa, selecionar automaticamente
            if (data.empresas && data.empresas.length === 1) {
                const empresa = data.empresas[0];
                setEmpresaAtiva(empresa);
                sessionStorage.setItem('empresa_ativa', JSON.stringify(empresa));
            }

            return { success: true };
        } catch (error) {
            return { success: false, message: 'Erro de conexão com o servidor' };
        }
    };

    const logout = () => {
        setUser(null);
        setToken(null);
        setEmpresas([]);
        setEmpresaAtiva(null);
        localStorage.removeItem('empresa_token');
        localStorage.removeItem('empresa_user');
        localStorage.removeItem('empresa_empresas');
        sessionStorage.removeItem('empresa_ativa');
    };

    const selecionarEmpresa = (empresa: Empresa) => {
        setEmpresaAtiva(empresa);
        sessionStorage.setItem('empresa_ativa', JSON.stringify(empresa));
    };

    const trocarEmpresa = () => {
        // Remove empresa ativa para forçar voltar à tela de seleção
        setEmpresaAtiva(null);
        sessionStorage.removeItem('empresa_ativa');
    };

    const updateUser = (userData: Partial<User>) => {
        if (user) {
            const updatedUser = { ...user, ...userData };
            setUser(updatedUser as User);
            localStorage.setItem('empresa_user', JSON.stringify(updatedUser));
        }
    };

    return (
        <EmpresaAuthContext.Provider
            value={{
                user,
                empresas,
                empresaAtiva,
                token,
                isAuthenticated: !!token && !!user,
                loading,
                login,
                logout,
                selecionarEmpresa,
                trocarEmpresa,
                updateUser,
            }}
        >
            {children}
        </EmpresaAuthContext.Provider>
    );
};

export const useEmpresaAuth = () => {
    const context = useContext(EmpresaAuthContext);
    if (!context) {
        throw new Error('useEmpresaAuth must be used within EmpresaAuthProvider');
    }
    return context;
};
