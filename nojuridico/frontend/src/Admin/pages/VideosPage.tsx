import React, { useState, useEffect } from 'react';
import { Plus, Edit2, Trash2, Loader2, Save, X, Eye, EyeOff, Youtube, ArrowUp, ArrowDown, Play } from 'lucide-react';
import { Button } from '../../components/ui/button';
import { Card, CardContent } from '../../components/ui/card';
import { Badge } from '../../components/ui/badge';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Textarea } from '../../components/ui/textarea';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '../../components/ui/dialog';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

interface Video {
    id: number;
    titulo: string;
    descricao: string | null;
    youtube_url: string;
    youtube_id: string;
    local: string;
    ordem: number;
    ativo: boolean;
}

interface VideoFormData {
    titulo: string;
    descricao: string;
    youtube_url: string;
    local: string;
    ordem: number;
    ativo: boolean;
}

const emptyForm: VideoFormData = {
    titulo: '',
    descricao: '',
    youtube_url: '',
    local: 'landing',
    ordem: 0,
    ativo: true,
};

const VideosPage: React.FC = () => {
    const [videos, setVideos] = useState<Video[]>([]);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [showForm, setShowForm] = useState(false);
    const [editingId, setEditingId] = useState<number | null>(null);
    const [form, setForm] = useState<VideoFormData>(emptyForm);
    const [error, setError] = useState('');
    const [confirmDelete, setConfirmDelete] = useState<Video | null>(null);

    const getToken = () => localStorage.getItem('admin_token');
    const headers = () => ({
        'Authorization': `Bearer ${getToken()}`,
        'Content-Type': 'application/json',
    });

    const carregar = async () => {
        setLoading(true);
        try {
            const res = await fetch(`${API_URL}/admin/videos`, { headers: headers() });
            if (res.ok) {
                const data = await res.json();
                setVideos(data.videos || []);
            }
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => { carregar(); }, []);

    const abrirNovo = () => {
        setForm(emptyForm);
        setEditingId(null);
        setError('');
        setShowForm(true);
    };

    const abrirEdicao = (v: Video) => {
        setForm({
            titulo: v.titulo,
            descricao: v.descricao || '',
            youtube_url: v.youtube_url,
            local: v.local,
            ordem: v.ordem,
            ativo: v.ativo,
        });
        setEditingId(v.id);
        setError('');
        setShowForm(true);
    };

    const salvar = async () => {
        setError('');
        if (!form.titulo.trim() || !form.youtube_url.trim()) {
            setError('Título e URL do YouTube são obrigatórios.');
            return;
        }
        setSaving(true);
        try {
            const url = editingId ? `${API_URL}/admin/videos/${editingId}` : `${API_URL}/admin/videos`;
            const method = editingId ? 'PUT' : 'POST';
            const res = await fetch(url, {
                method,
                headers: headers(),
                body: JSON.stringify(form),
            });
            const data = await res.json();
            if (!res.ok) {
                setError(data.message || (data.errors ? Object.values(data.errors).flat().join(' ') : 'Erro ao salvar.'));
                return;
            }
            setShowForm(false);
            await carregar();
        } catch {
            setError('Erro de conexão.');
        } finally {
            setSaving(false);
        }
    };

    const excluir = async (v: Video) => {
        try {
            const res = await fetch(`${API_URL}/admin/videos/${v.id}`, {
                method: 'DELETE',
                headers: headers(),
            });
            if (res.ok) {
                setConfirmDelete(null);
                await carregar();
            }
        } catch { /* ignore */ }
    };

    const toggleAtivo = async (v: Video) => {
        await fetch(`${API_URL}/admin/videos/${v.id}`, {
            method: 'PUT',
            headers: headers(),
            body: JSON.stringify({ ativo: !v.ativo }),
        });
        await carregar();
    };

    const moverOrdem = async (v: Video, dir: -1 | 1) => {
        await fetch(`${API_URL}/admin/videos/${v.id}`, {
            method: 'PUT',
            headers: headers(),
            body: JSON.stringify({ ordem: Math.max(0, v.ordem + dir) }),
        });
        await carregar();
    };

    const previewYoutubeId = form.youtube_url
        ? extrairYoutubeId(form.youtube_url)
        : null;

    return (
        <div className="space-y-6">
            <PageHeader
                title="Vídeos"
                description="Vídeos exibidos na landing page (institucional, demo, etc.)"
                actions={
                    <Button onClick={abrirNovo}>
                        <Plus className="mr-2 size-4" />
                        Novo Vídeo
                    </Button>
                }
            />

            {loading ? (
                <div className="flex items-center justify-center py-16">
                    <Loader2 className="animate-spin text-muted-foreground" size={32} />
                </div>
            ) : videos.length === 0 ? (
                <Card className="shadow-none">
                    <CardContent className="p-12 text-center">
                        <Youtube size={48} className="mx-auto mb-3 text-muted-foreground/40" />
                        <p className="font-medium text-foreground">Nenhum vídeo cadastrado</p>
                        <p className="mt-1 text-sm text-muted-foreground">Clique em "Novo Vídeo" para começar.</p>
                    </CardContent>
                </Card>
            ) : (
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5">
                    {videos.map(v => (
                        <Card key={v.id} className={cn('shadow-none overflow-hidden p-0', !v.ativo && 'opacity-70')}>
                            <div className="relative aspect-video bg-muted">
                                <img src={`https://i.ytimg.com/vi/${v.youtube_id}/hqdefault.jpg`} alt="thumb" className="h-full w-full object-cover" />
                                <a
                                    href={v.youtube_url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="group absolute inset-0 flex items-center justify-center bg-black/0 transition-all hover:bg-black/30"
                                >
                                    <div className="flex size-14 items-center justify-center rounded-full bg-white shadow-lg transition-transform group-hover:scale-110">
                                        <Play size={22} className="ml-1 fill-primary text-primary" />
                                    </div>
                                </a>
                                <Badge className={cn('absolute right-3 top-3 text-[10px] uppercase tracking-wide', v.ativo ? 'bg-success text-success-foreground' : 'bg-muted-foreground text-background')}>
                                    {v.ativo ? 'Ativo' : 'Inativo'}
                                </Badge>
                            </div>
                            <CardContent className="p-4">
                                <h3 className="mb-1 line-clamp-2 text-sm font-semibold">{v.titulo}</h3>
                                {v.descricao && <p className="mb-3 line-clamp-2 text-xs text-muted-foreground">{v.descricao}</p>}
                                <div className="mb-3 flex items-center gap-1">
                                    <span className="mr-2 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">Ordem: {v.ordem}</span>
                                    <button onClick={() => moverOrdem(v, -1)} className="p-1 text-muted-foreground hover:text-foreground" title="Subir">
                                        <ArrowUp size={14} />
                                    </button>
                                    <button onClick={() => moverOrdem(v, 1)} className="p-1 text-muted-foreground hover:text-foreground" title="Descer">
                                        <ArrowDown size={14} />
                                    </button>
                                </div>
                                <div className="flex items-center gap-2">
                                    <Button variant="outline" size="sm" className="flex-1" onClick={() => abrirEdicao(v)}>
                                        <Edit2 className="mr-1 size-3" /> Editar
                                    </Button>
                                    <Button variant="outline" size="icon" onClick={() => toggleAtivo(v)} title={v.ativo ? 'Desativar' : 'Ativar'}>
                                        {v.ativo ? <EyeOff size={14} /> : <Eye size={14} />}
                                    </Button>
                                    <Button variant="outline" size="icon" className="text-destructive hover:bg-destructive/10" onClick={() => setConfirmDelete(v)} title="Excluir">
                                        <Trash2 size={14} />
                                    </Button>
                                </div>
                            </CardContent>
                        </Card>
                    ))}
                </div>
            )}

            <Dialog open={showForm} onOpenChange={setShowForm}>
                <DialogContent className="ds max-h-[90vh] max-w-2xl overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>{editingId ? 'Editar Vídeo' : 'Novo Vídeo'}</DialogTitle>
                    </DialogHeader>
                    <div className="space-y-4">
                        <div className="space-y-2">
                            <Label>Título *</Label>
                            <Input
                                value={form.titulo}
                                onChange={e => setForm({ ...form, titulo: e.target.value })}
                                placeholder="Ex: Demo da plataforma"
                            />
                        </div>
                        <div className="space-y-2">
                            <Label>URL do YouTube *</Label>
                            <Input
                                value={form.youtube_url}
                                onChange={e => setForm({ ...form, youtube_url: e.target.value })}
                                placeholder="https://youtube.com/watch?v=XXXXX ou https://youtu.be/XXXXX"
                                className="font-mono"
                            />
                            <p className="text-[10px] text-muted-foreground">Aceita formatos: youtube.com/watch, youtu.be, youtube.com/shorts ou apenas o ID.</p>
                        </div>
                        <div className="space-y-2">
                            <Label>Descrição</Label>
                            <Textarea
                                value={form.descricao}
                                onChange={e => setForm({ ...form, descricao: e.target.value })}
                                rows={2}
                                placeholder="Subtítulo curto exibido abaixo do título (opcional)"
                            />
                        </div>
                        <div className="grid grid-cols-2 gap-4">
                            <div className="space-y-2">
                                <Label>Ordem</Label>
                                <Input
                                    type="number"
                                    min={0}
                                    value={form.ordem}
                                    onChange={e => setForm({ ...form, ordem: parseInt(e.target.value || '0', 10) })}
                                />
                            </div>
                            <div className="space-y-2">
                                <Label>Status</Label>
                                <button
                                    type="button"
                                    onClick={() => setForm({ ...form, ativo: !form.ativo })}
                                    className={cn(
                                        'h-9 w-full rounded-md border text-sm font-medium',
                                        form.ativo ? 'border-success bg-success/10 text-success' : 'border-input text-muted-foreground'
                                    )}
                                >
                                    {form.ativo ? '✓ Ativo (visível na landing)' : '○ Inativo (oculto)'}
                                </button>
                            </div>
                        </div>

                        {previewYoutubeId && (
                            <div className="space-y-2">
                                <Label>Preview</Label>
                                <div className="aspect-video overflow-hidden rounded-md bg-muted">
                                    <iframe
                                        src={`https://www.youtube.com/embed/${previewYoutubeId}`}
                                        title="Preview"
                                        className="h-full w-full"
                                        allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                                        allowFullScreen
                                    />
                                </div>
                            </div>
                        )}

                        {error && (
                            <Alert variant="destructive">
                                <AlertDescription>{error}</AlertDescription>
                            </Alert>
                        )}
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setShowForm(false)}>Cancelar</Button>
                        <Button onClick={salvar} disabled={saving}>
                            {saving ? <Loader2 size={14} className="mr-2 animate-spin" /> : <Save size={14} className="mr-2" />}
                            {editingId ? 'Salvar' : 'Criar'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!confirmDelete} onOpenChange={(open) => !open && setConfirmDelete(null)}>
                <DialogContent className="ds max-w-md">
                    <DialogHeader>
                        <DialogTitle>Excluir vídeo?</DialogTitle>
                    </DialogHeader>
                    <p className="text-sm text-muted-foreground">"{confirmDelete?.titulo}" será removido permanentemente.</p>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setConfirmDelete(null)}>Cancelar</Button>
                        <Button variant="destructive" onClick={() => confirmDelete && excluir(confirmDelete)}>Excluir</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
};

// Mesma logica do backend pra preview ao vivo no form
function extrairYoutubeId(url: string): string | null {
    url = url.trim();
    if (!url) return null;
    if (/^[a-zA-Z0-9_-]{11}$/.test(url)) return url;
    const patterns = [
        /youtube\.com\/watch\?(?:[^&]+&)*v=([a-zA-Z0-9_-]{11})/i,
        /youtu\.be\/([a-zA-Z0-9_-]{11})/i,
        /youtube\.com\/embed\/([a-zA-Z0-9_-]{11})/i,
        /youtube\.com\/shorts\/([a-zA-Z0-9_-]{11})/i,
        /youtube\.com\/v\/([a-zA-Z0-9_-]{11})/i,
    ];
    for (const rx of patterns) {
        const m = url.match(rx);
        if (m) return m[1];
    }
    return null;
}

export default VideosPage;
