import { useEffect } from 'react';
import { Loader2 } from 'lucide-react';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

/**
 * Recebe o redirect do backend apos OAuth Google.
 * URL: /auth/google/callback?token=...&redirect=/checkout&user_id=...
 *      ou /auth/google/callback?error=...
 */
const GoogleAuthCallback: React.FC = () => {
    useEffect(() => {
        const params = new URLSearchParams(window.location.search);
        const token = params.get('token');
        const redirect = params.get('redirect') || '/empresa';
        const error = params.get('error');

        if (error) {
            window.location.href = `/login?error=${encodeURIComponent(error)}`;
            return;
        }

        if (!token) {
            window.location.href = '/login?error=token_ausente';
            return;
        }

        // Salva token e busca dados do user
        localStorage.setItem('empresa_token', token);

        fetch(`${API_URL}/me`, {
            headers: { Authorization: `Bearer ${token}` },
        })
            .then(r => r.json())
            .then(data => {
                if (data.user) {
                    localStorage.setItem('empresa_user', JSON.stringify(data.user));
                }
                if (data.empresas && data.empresas.length > 0) {
                    const empresaAtiva = data.empresas.find((e: any) => !e.bloqueada) || data.empresas[0];
                    sessionStorage.setItem('empresa_ativa', JSON.stringify(empresaAtiva));
                }
                window.location.href = redirect;
            })
            .catch(() => {
                window.location.href = redirect;
            });
    }, []);

    return (
        <div className="min-h-screen flex items-center justify-center bg-paper-soft">
            <div className="text-center">
                <Loader2 className="w-10 h-10 animate-spin text-ink mx-auto mb-3" />
                <p className="text-ink/60 text-sm">Concluindo o login com Google...</p>
            </div>
        </div>
    );
};

export default GoogleAuthCallback;
