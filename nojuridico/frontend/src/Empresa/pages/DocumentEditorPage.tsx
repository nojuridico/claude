import React, { useState, useEffect } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { Loader2 } from 'lucide-react';
import DocumentEditor from '../components/DocumentEditor';
import { Button } from '../../components/ui/button';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const DocumentEditorPage: React.FC = () => {
    const { id } = useParams<{ id: string }>();
    const navigate = useNavigate();
    const [titulo, setTitulo] = useState<string>('');
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const token = localStorage.getItem('empresa_token') || '';

    useEffect(() => {
        if (!id) return;
        const fetchDoc = async () => {
            try {
                const res = await fetch(`${API_URL}/empresa/documentos/${id}`, {
                    headers: { 'Authorization': `Bearer ${token}`, 'Accept': 'application/json' },
                });
                if (!res.ok) throw new Error('Documento não encontrado');
                const data = await res.json();
                setTitulo(data.data?.titulo || data.titulo || `Documento #${id}`);
            } catch (err: any) {
                setError(err.message);
            } finally {
                setLoading(false);
            }
        };
        fetchDoc();
    }, [id, token]);

    if (!id) {
        navigate('/arquivos');
        return null;
    }

    if (loading) {
        return (
            <div className="fixed inset-0 z-[100] bg-muted flex items-center justify-center">
                <Loader2 size={32} className="animate-spin text-primary" />
            </div>
        );
    }

    if (error) {
        return (
            <div className="fixed inset-0 z-[100] bg-muted flex flex-col items-center justify-center gap-3">
                <p className="text-destructive font-bold">{error}</p>
                <Button onClick={() => navigate('/arquivos')}>
                    Voltar
                </Button>
            </div>
        );
    }

    return (
        <DocumentEditor
            documentoId={parseInt(id)}
            titulo={titulo}
            token={token}
            onClose={() => navigate('/arquivos')}
        />
    );
};

export default DocumentEditorPage;
