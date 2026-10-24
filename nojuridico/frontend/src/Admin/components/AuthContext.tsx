import React, { createContext, useContext, useState, useEffect, ReactNode } from 'react';
import { authService } from '../services/api';

interface User {
    id: number;
    name: string;
    email: string;
    tipo: 'admin' | 'empresa';
    subtipo?: 'admin' | 'advogado' | null;
    ativo: boolean;
}

interface AuthContextType {
    user: User | null;
    token: string | null;
    loading: boolean;
    login: (email: string, password: string) => Promise<{ success: boolean; redirectTo?: string; error?: string }>;
    logout: () => void;
    updateUser: (userData: Partial<User>) => void;
    isAuthenticated: boolean;
}

const AuthContext = createContext<AuthContextType | undefined>(undefined);

export const AuthProvider: React.FC<{ children: ReactNode }> = ({ children }) => {
    const [user, setUser] = useState<User | null>(null);
    const [token, setToken] = useState<string | null>(localStorage.getItem('admin_token'));
    const [loading, setLoading] = useState(true);

    useEffect(() => {
        const initAuth = async () => {
            const storedToken = localStorage.getItem('admin_token');
            const storedUser = localStorage.getItem('admin_user');

            if (storedToken && storedUser) {
                setToken(storedToken);
                setUser(JSON.parse(storedUser));
            }
            setLoading(false);
        };
        initAuth();
    }, []);

    const login = async (email: string, password: string) => {
        try {
            const response = await authService.login(email, password);
            const { user: userData, token: authToken, redirect_to } = response.data;

            setUser(userData);
            setToken(authToken);
            localStorage.setItem('admin_token', authToken);
            localStorage.setItem('admin_user', JSON.stringify(userData));

            return { success: true, redirectTo: redirect_to };
        } catch (error: any) {
            const message = error.response?.data?.message ||
                error.response?.data?.errors?.email?.[0] ||
                'Erro ao fazer login';
            return { success: false, error: message };
        }
    };

    const logout = () => {
        authService.logout().catch(() => { });
        setUser(null);
        setToken(null);
        localStorage.removeItem('admin_token');
        localStorage.removeItem('admin_user');
        // Redirecionar para login unificado
        window.location.href = '/';
    };

    const updateUser = (userData: Partial<User>) => {
        if (user) {
            const updatedUser = { ...user, ...userData };
            setUser(updatedUser);
            localStorage.setItem('admin_user', JSON.stringify(updatedUser));
        }
    };

    return (
        <AuthContext.Provider value={{
            user,
            token,
            loading,
            login,
            logout,
            updateUser,
            isAuthenticated: !!token
        }}>
            {children}
        </AuthContext.Provider>
    );
};

export const useAuth = () => {
    const context = useContext(AuthContext);
    if (!context) {
        throw new Error('useAuth must be used within an AuthProvider');
    }
    return context;
};
