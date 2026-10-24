import React, { useEffect, useState, useRef } from 'react';
import { useParams } from 'react-router-dom';
import { Loader2, AlertCircle, CheckCircle, UserCheck } from 'lucide-react';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

export function ImpersonatePage() {
    const { token } = useParams<{ token: string }>();
    const [status, setStatus] = useState<'loading' | 'success' | 'error'>('loading');
    const [error, setError] = useState<string | null>(null);
    const [userData, setUserData] = useState<any>(null);
    const hasValidated = useRef(false);

    useEffect(() => {
        if (!token) {
            setError('Token não fornecido');
            setStatus('error');
            return;
        }

        // Evitar execução duplicada (React StrictMode)
        if (hasValidated.current) return;
        hasValidated.current = true;

        validateToken();
    }, [token]);

    const validateToken = async () => {
        try {
            const response = await fetch(`${API_URL}/impersonate/validar`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                },
                body: JSON.stringify({ token }),
            });

            const data = await response.json();

            if (!response.ok) {
                throw new Error(data.message || 'Erro ao validar token');
            }

            // Salvar dados de autenticação (mesmas chaves do EmpresaAuthContext)
            localStorage.setItem('empresa_token', data.token);
            localStorage.setItem('empresa_user', JSON.stringify(data.user));
            localStorage.setItem('empresa_empresas', JSON.stringify([data.empresa]));
            sessionStorage.setItem('empresa_ativa', JSON.stringify(data.empresa));

            // Marcar como modo impersonate
            sessionStorage.setItem('impersonate_mode', 'true');
            sessionStorage.setItem('impersonate_admin', data.admin_name || 'Admin');

            setUserData(data);
            setStatus('success');

            // Redirecionar para o dashboard após 2 segundos
            setTimeout(() => {
                window.location.href = '/empresa/dashboard';
            }, 2000);
        } catch (err: any) {
            setError(err.message || 'Erro ao validar token');
            setStatus('error');
        }
    };

    return (
        <div className="min-h-screen bg-gradient-to-br from-gray-900 via-gray-800 to-gray-900 flex items-center justify-center p-4">
            <div className="bg-white rounded-3xl shadow-2xl p-8 w-full max-w-md text-center">
                {status === 'loading' && (
                    <>
                        <div className="w-16 h-16 bg-primary/10 rounded-full flex items-center justify-center mx-auto mb-6">
                            <Loader2 size={32} className="text-primary animate-spin" />
                        </div>
                        <h1 className="text-xl font-black text-gray-800 uppercase tracking-tight mb-2">
                            Validando Acesso
                        </h1>
                        <p className="text-gray-500 text-sm">
                            Aguarde enquanto validamos seu token de acesso...
                        </p>
                    </>
                )}

                {status === 'success' && (
                    <>
                        <div className="w-16 h-16 bg-emerald-100 rounded-full flex items-center justify-center mx-auto mb-6">
                            <CheckCircle size={32} className="text-emerald-600" />
                        </div>
                        <h1 className="text-xl font-black text-gray-800 uppercase tracking-tight mb-2">
                            Acesso Autorizado!
                        </h1>
                        <p className="text-gray-500 text-sm mb-4">
                            Você está acessando como <strong>{userData?.user?.name}</strong> na empresa{' '}
                            <strong>{userData?.empresa?.nome_fantasia || userData?.empresa?.razao_social}</strong>.
                        </p>
                        <div className="bg-emerald-50 border border-emerald-200 rounded-xl p-4">
                            <div className="flex items-center justify-center gap-2 text-emerald-700">
                                <UserCheck size={18} />
                                <span className="text-sm font-bold">Modo Impersonate Ativo</span>
                            </div>
                            <p className="text-xs text-emerald-600 mt-2">
                                Redirecionando para o dashboard...
                            </p>
                        </div>
                    </>
                )}

                {status === 'error' && (
                    <>
                        <div className="w-16 h-16 bg-red-100 rounded-full flex items-center justify-center mx-auto mb-6">
                            <AlertCircle size={32} className="text-red-600" />
                        </div>
                        <h1 className="text-xl font-black text-gray-800 uppercase tracking-tight mb-2">
                            Erro de Acesso
                        </h1>
                        <p className="text-gray-500 text-sm mb-4">
                            {error}
                        </p>
                        <button
                            onClick={() => window.close()}
                            className="px-6 py-3 bg-gray-100 text-gray-700 rounded-xl font-bold text-sm hover:bg-gray-200 transition-all"
                        >
                            Fechar Janela
                        </button>
                    </>
                )}
            </div>
        </div>
    );
}

export default ImpersonatePage;
