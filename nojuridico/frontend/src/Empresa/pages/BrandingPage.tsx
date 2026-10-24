import React, { useState, useEffect, useRef } from 'react';
import { toast } from 'sonner';
import { Loader2, X, Save, Upload, Trash2, Image as ImageIcon, Link as LinkIcon, Info, Crop as CropIcon } from 'lucide-react';
import ReactCrop, { type Crop, type PixelCrop, centerCrop, makeAspectCrop } from 'react-image-crop';
import 'react-image-crop/dist/ReactCrop.css';
import { useEmpresaAuth } from '../components/EmpresaAuthContext';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Card, CardContent } from '../../components/ui/card';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const COR_PRIMARIA_PADRAO = '#18130f';
const COR_SECUNDARIA_PADRAO = '#fe8330';

const BrandingPage: React.FC = () => {
    const { empresaAtiva } = useEmpresaAuth();
    const [loading, setLoading] = useState(true);
    const [salvando, setSalvando] = useState(false);
    const [removendoLogo, setRemovendoLogo] = useState(false);

    const [logoUrl, setLogoUrl] = useState<string | null>(null);
    const [novoLogo, setNovoLogo] = useState<File | null>(null);
    const [previewLogo, setPreviewLogo] = useState<string | null>(null);
    const [corPrimaria, setCorPrimaria] = useState<string>(COR_PRIMARIA_PADRAO);
    const [corSecundaria, setCorSecundaria] = useState<string>(COR_SECUNDARIA_PADRAO);

    // Crop state
    const [cropSrc, setCropSrc] = useState<string | null>(null);
    const [cropOriginalName, setCropOriginalName] = useState<string>('logo.png');
    const [crop, setCrop] = useState<Crop>();
    const [completedCrop, setCompletedCrop] = useState<PixelCrop | null>(null);
    const [aspect, setAspect] = useState<number | undefined>(undefined);
    const [aplicandoCrop, setAplicandoCrop] = useState(false);

    const fileRef = useRef<HTMLInputElement>(null);
    const imgRef = useRef<HTMLImageElement | null>(null);

    const onImageLoad = (e: React.SyntheticEvent<HTMLImageElement>) => {
        const { width, height } = e.currentTarget;
        // crop inicial cobrindo 90% da imagem (livre); se aspect definido, respeita
        if (aspect) {
            const c = centerCrop(makeAspectCrop({ unit: '%', width: 90 }, aspect, width, height), width, height);
            setCrop(c);
        } else {
            setCrop({ unit: '%', x: 5, y: 5, width: 90, height: 90 });
        }
    };

    const fecharCrop = () => {
        setCropSrc(null);
        setCrop(undefined);
        setCompletedCrop(null);
        setAspect(undefined);
    };

    const aplicarCrop = async () => {
        if (!cropSrc || !completedCrop || !imgRef.current) return;
        setAplicandoCrop(true);
        try {
            const blob = await getCroppedBlob(imgRef.current, completedCrop);
            if (!blob) throw new Error('Falha ao gerar imagem');
            const baseName = cropOriginalName.replace(/\.[^.]+$/, '');
            const file = new File([blob], `${baseName}.png`, { type: 'image/png' });
            setNovoLogo(file);
            setPreviewLogo(URL.createObjectURL(blob));
            fecharCrop();
        } catch (e: any) {
            toast.error(e.message || 'Erro ao recortar imagem');
        } finally {
            setAplicandoCrop(false);
        }
    };

    const getCroppedBlob = (image: HTMLImageElement, c: PixelCrop): Promise<Blob | null> => new Promise((resolve) => {
        const scaleX = image.naturalWidth / image.width;
        const scaleY = image.naturalHeight / image.height;
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(c.width * scaleX);
        canvas.height = Math.round(c.height * scaleY);
        const ctx = canvas.getContext('2d');
        if (!ctx) return resolve(null);
        ctx.drawImage(
            image,
            c.x * scaleX,
            c.y * scaleY,
            c.width * scaleX,
            c.height * scaleY,
            0,
            0,
            canvas.width,
            canvas.height,
        );
        canvas.toBlob(b => resolve(b), 'image/png', 0.95);
    });

    const getToken = () => localStorage.getItem('empresa_token');

    useEffect(() => {
        carregar();
    }, []);

    const carregar = async () => {
        setLoading(true);
        try {
            const empresa = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const r = await fetch(`${API_URL}/empresa/branding?empresa_id=${empresa.id}`, {
                headers: { 'Authorization': `Bearer ${getToken()}`, 'Content-Type': 'application/json' },
            });
            if (r.ok) {
                const data = await r.json();
                setLogoUrl(data.logo_url);
                setCorPrimaria(data.cor_primaria || COR_PRIMARIA_PADRAO);
                setCorSecundaria(data.cor_secundaria || COR_SECUNDARIA_PADRAO);
            }
        } catch (e) {
            toast.error('Erro ao carregar configurações');
        } finally {
            setLoading(false);
        }
    };

    const onSelecionarLogo = (e: React.ChangeEvent<HTMLInputElement>) => {
        const f = e.target.files?.[0];
        if (!f) return;
        if (f.size > 5 * 1024 * 1024) {
            toast.error('Logo não pode ultrapassar 5MB');
            return;
        }
        // SVG nao suporta crop por canvas — vai direto
        if (f.type === 'image/svg+xml') {
            setNovoLogo(f);
            const reader = new FileReader();
            reader.onload = (ev) => setPreviewLogo(ev.target?.result as string);
            reader.readAsDataURL(f);
            return;
        }
        // Outras imagens: abre modal de crop
        const reader = new FileReader();
        reader.onload = (ev) => {
            setCropSrc(ev.target?.result as string);
            setCropOriginalName(f.name);
            setCrop({ x: 0, y: 0 });
            setZoom(1);
        };
        reader.readAsDataURL(f);
        // Reseta input pra permitir reescolher o mesmo arquivo
        e.target.value = '';
    };

    const reabrirCropDoLogoAtual = async () => {
        if (!previewLogo && !logoUrl) return;
        const src = previewLogo || logoUrl!;
        // Converte URL absoluta do backend em path relativo (proxy do Vite cuida do CORS)
        const fetchUrl = src.startsWith('blob:') || src.startsWith('data:')
            ? src
            : src.replace(/^https?:\/\/[^/]+/, '');
        try {
            // Buscar como blob para evitar canvas tainted por CORS
            const resp = await fetch(fetchUrl);
            if (!resp.ok) throw new Error('Falha ao carregar logo');
            const blob = await resp.blob();
            const dataUrl = await new Promise<string>((resolve, reject) => {
                const r = new FileReader();
                r.onload = () => resolve(r.result as string);
                r.onerror = () => reject(new Error('Erro ao ler logo'));
                r.readAsDataURL(blob);
            });
            setCropSrc(dataUrl);
            setCropOriginalName('logo.png');
            setCrop(undefined);
            setCompletedCrop(null);
            setAspect(undefined);
        } catch (e: any) {
            toast.error(e.message || 'Não foi possível carregar o logo para recortar');
        }
    };

    const salvar = async () => {
        setSalvando(true);
        try {
            const empresa = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const fd = new FormData();
            fd.append('empresa_id', String(empresa.id));
            fd.append('cor_primaria', corPrimaria);
            fd.append('cor_secundaria', corSecundaria);
            if (novoLogo) fd.append('logo', novoLogo);

            const r = await fetch(`${API_URL}/empresa/branding`, {
                method: 'POST',
                headers: { 'Authorization': `Bearer ${getToken()}` },
                body: fd,
            });
            const data = await r.json();
            if (!r.ok) throw new Error(data.message || 'Erro ao salvar');

            setLogoUrl(data.logo_url);
            setNovoLogo(null);
            setPreviewLogo(null);
            toast.success('Configurações salvas com sucesso');
        } catch (e: any) {
            toast.error(e.message || 'Erro ao salvar configurações');
        } finally {
            setSalvando(false);
        }
    };

    const removerLogo = async () => {
        if (!confirm('Remover o logo atual?')) return;
        setRemovendoLogo(true);
        try {
            const empresa = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const r = await fetch(`${API_URL}/empresa/branding/logo?empresa_id=${empresa.id}`, {
                method: 'DELETE',
                headers: { 'Authorization': `Bearer ${getToken()}` },
            });
            if (!r.ok) throw new Error('Erro ao remover logo');
            setLogoUrl(null);
            setNovoLogo(null);
            setPreviewLogo(null);
            toast.success('Logo removido');
        } catch (e: any) {
            toast.error(e.message || 'Erro ao remover logo');
        } finally {
            setRemovendoLogo(false);
        }
    };

    const logoExibido = previewLogo || logoUrl;

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                title="Marca da Empresa"
                description="Personalize o logo e as cores que aparecem no link público de cadastro de partes."
            />

            {/* Info */}
            <Alert>
                <Info />
                <AlertDescription>
                    <p className="font-semibold text-foreground">Onde isso aparece</p>
                    <p className="flex flex-wrap items-center gap-1.5">
                        <LinkIcon size={14} />
                        No link <span className="rounded bg-muted px-1.5 py-0.5 font-mono text-xs text-foreground">/cadastro-parte/&lt;token&gt;</span> que você envia para terceiros se cadastrarem como Parte.
                    </p>
                </AlertDescription>
            </Alert>

            <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                {/* Logo */}
                <Card className="shadow-none">
                    <CardContent>
                        <h2 className="mb-1 text-sm font-semibold">Logo</h2>
                        <p className="mb-4 text-xs text-muted-foreground">PNG, JPG, SVG ou WEBP. Máx 5MB.</p>

                        <div className="flex min-h-[180px] flex-col items-center justify-center rounded-lg border-2 border-dashed border-border bg-muted/30 p-6">
                            {logoExibido ? (
                                <img
                                    src={logoExibido}
                                    alt="Logo"
                                    className="max-h-32 max-w-full object-contain"
                                />
                            ) : (
                                <>
                                    <ImageIcon size={48} className="mb-2 text-muted-foreground/40" />
                                    <p className="text-sm text-muted-foreground">Nenhum logo enviado</p>
                                </>
                            )}
                        </div>

                        <div className="mt-4 flex flex-wrap gap-3">
                            <input
                                ref={fileRef}
                                type="file"
                                accept="image/png,image/jpeg,image/jpg,image/svg+xml,image/webp"
                                onChange={onSelecionarLogo}
                                className="hidden"
                            />
                            <Button type="button" variant="outline" onClick={() => fileRef.current?.click()}>
                                <Upload size={14} />
                                {logoExibido ? 'Trocar logo' : 'Escolher logo'}
                            </Button>
                            {logoExibido && !logoExibido.endsWith('.svg') && (
                                <Button type="button" variant="outline" onClick={reabrirCropDoLogoAtual}>
                                    <CropIcon size={14} /> Recortar
                                </Button>
                            )}
                            {logoUrl && !previewLogo && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={removerLogo}
                                    disabled={removendoLogo}
                                    className="border-destructive/30 text-destructive hover:bg-destructive/10"
                                >
                                    {removendoLogo ? <Loader2 size={14} className="animate-spin" /> : <Trash2 size={14} />}
                                    Remover
                                </Button>
                            )}
                            {novoLogo && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => { setNovoLogo(null); setPreviewLogo(null); }}
                                >
                                    Cancelar troca
                                </Button>
                            )}
                        </div>
                    </CardContent>
                </Card>

                {/* Cores */}
                <Card className="shadow-none">
                    <CardContent>
                        <h2 className="mb-1 text-sm font-semibold">Cores</h2>
                        <p className="mb-4 text-xs text-muted-foreground">Use o seletor ou digite o código HEX.</p>

                        <div className="space-y-4">
                            <div className="space-y-2">
                                <Label htmlFor="cor-primaria">Cor primária (fundo)</Label>
                                <div className="flex items-center gap-3">
                                    <input
                                        id="cor-primaria"
                                        type="color"
                                        value={corPrimaria}
                                        onChange={(e) => setCorPrimaria(e.target.value)}
                                        className="h-11 w-14 cursor-pointer rounded-md border border-input"
                                    />
                                    <Input
                                        type="text"
                                        value={corPrimaria}
                                        onChange={(e) => setCorPrimaria(e.target.value)}
                                        className="h-11 flex-1 font-mono uppercase"
                                        placeholder="#18130f"
                                        maxLength={7}
                                    />
                                    <button
                                        type="button"
                                        onClick={() => setCorPrimaria(COR_PRIMARIA_PADRAO)}
                                        className="px-2 text-xs font-medium text-muted-foreground hover:text-foreground"
                                        title="Restaurar padrão"
                                    >
                                        Padrão
                                    </button>
                                </div>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="cor-secundaria">Cor secundária (destaque)</Label>
                                <div className="flex items-center gap-3">
                                    <input
                                        id="cor-secundaria"
                                        type="color"
                                        value={corSecundaria}
                                        onChange={(e) => setCorSecundaria(e.target.value)}
                                        className="h-11 w-14 cursor-pointer rounded-md border border-input"
                                    />
                                    <Input
                                        type="text"
                                        value={corSecundaria}
                                        onChange={(e) => setCorSecundaria(e.target.value)}
                                        className="h-11 flex-1 font-mono uppercase"
                                        placeholder="#fe8330"
                                        maxLength={7}
                                    />
                                    <button
                                        type="button"
                                        onClick={() => setCorSecundaria(COR_SECUNDARIA_PADRAO)}
                                        className="px-2 text-xs font-medium text-muted-foreground hover:text-foreground"
                                        title="Restaurar padrão"
                                    >
                                        Padrão
                                    </button>
                                </div>
                            </div>
                        </div>
                    </CardContent>
                </Card>
            </div>

            {/* Preview */}
            <Card className="shadow-none">
                <CardContent>
                    <h2 className="mb-4 text-sm font-semibold">Pré-visualização do header</h2>
                    <div
                        className="relative overflow-hidden rounded-xl text-white"
                        style={{ background: `linear-gradient(160deg, ${corPrimaria} 0%, ${corPrimaria}dd 100%)` }}
                    >
                        <div
                            aria-hidden
                            className="pointer-events-none absolute -right-16 -top-16 size-56 rounded-full opacity-30"
                            style={{ background: `radial-gradient(circle, ${corSecundaria}, transparent 70%)` }}
                        />
                        <div className="relative px-6 py-10">
                            <div className="flex items-center gap-4">
                                <div className="flex min-h-16 min-w-16 items-center justify-center rounded-2xl border border-white/15 bg-white/10 p-3 backdrop-blur-sm">
                                    {logoExibido ? (
                                        <img src={logoExibido} alt="Logo" className="max-h-12 max-w-20 object-contain" />
                                    ) : (
                                        <ImageIcon size={28} className="text-white/70" />
                                    )}
                                </div>
                                <div>
                                    <p className="text-[10px] font-bold uppercase tracking-[0.2em]" style={{ color: 'rgba(255,255,255,0.6)' }}>Cadastro</p>
                                    <h1 className="mt-1 text-2xl font-bold">
                                        Cadastro de parte.
                                    </h1>
                                    <p className="mt-1 text-sm text-white/65">{empresaAtiva?.nome_fantasia || empresaAtiva?.razao_social || 'Sua empresa'}</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </CardContent>
            </Card>

            {/* Actions */}
            <div className="flex justify-end">
                <Button type="button" onClick={salvar} disabled={salvando}>
                    {salvando ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                    {salvando ? 'Salvando...' : 'Salvar Alterações'}
                </Button>
            </div>

            {/* Modal de Crop */}
            {cropSrc && (
                <div className="pointer-events-none fixed inset-0 z-50 flex items-center justify-center p-4">
                    <div className="pointer-events-auto flex max-h-[90vh] w-full max-w-3xl flex-col rounded-xl border border-border bg-card shadow-2xl">
                        <div className="flex items-center justify-between border-b border-border p-5">
                            <div className="flex items-center gap-3">
                                <div className="flex size-10 items-center justify-center rounded-xl bg-primary/10"><CropIcon className="text-primary" size={20} /></div>
                                <div>
                                    <h3 className="text-lg font-semibold">Recortar logo</h3>
                                    <p className="text-xs text-muted-foreground">Arraste para desenhar a área, ou ajuste as bordas do retângulo</p>
                                </div>
                            </div>
                            <button onClick={fecharCrop} className="rounded-lg p-2 text-muted-foreground hover:bg-muted">
                                <X size={20} />
                            </button>
                        </div>

                        {/* Aspect ratio buttons */}
                        <div className="flex flex-wrap items-center gap-2 border-b border-border px-5 py-3">
                            <span className="mr-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Proporção:</span>
                            {[
                                { v: undefined, l: 'Livre' },
                                { v: 1, l: '1:1' },
                                { v: 4 / 3, l: '4:3' },
                                { v: 16 / 9, l: '16:9' },
                                { v: 3 / 1, l: '3:1' },
                            ].map(opt => (
                                <button
                                    key={opt.l}
                                    type="button"
                                    onClick={() => {
                                        setAspect(opt.v);
                                        if (imgRef.current) {
                                            const { width, height } = imgRef.current;
                                            if (opt.v) {
                                                const c = centerCrop(makeAspectCrop({ unit: '%', width: 90 }, opt.v, width, height), width, height);
                                                setCrop(c);
                                            } else {
                                                setCrop({ unit: '%', x: 5, y: 5, width: 90, height: 90 });
                                            }
                                        }
                                    }}
                                    className={cn(
                                        'rounded-md px-3 py-1.5 text-xs font-semibold transition-colors',
                                        aspect === opt.v ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground hover:bg-muted/70'
                                    )}
                                >
                                    {opt.l}
                                </button>
                            ))}
                        </div>

                        {/* Cropper area */}
                        <div className="flex min-h-0 flex-1 items-center justify-center overflow-auto bg-[repeating-conic-gradient(#f3f4f6_0%_25%,#ffffff_0%_50%)] bg-[length:20px_20px] p-4">
                            <ReactCrop
                                crop={crop}
                                onChange={(_, percent) => setCrop(percent)}
                                onComplete={(c) => setCompletedCrop(c)}
                                aspect={aspect}
                                keepSelection
                            >
                                <img
                                    ref={imgRef}
                                    src={cropSrc}
                                    alt="Imagem para recortar"
                                    onLoad={onImageLoad}
                                    style={{ maxHeight: '60vh', maxWidth: '100%', display: 'block' }}
                                />
                            </ReactCrop>
                        </div>

                        {/* Footer */}
                        <div className="flex justify-end gap-3 border-t border-border p-5">
                            <Button type="button" variant="outline" onClick={fecharCrop} disabled={aplicandoCrop}>
                                Cancelar
                            </Button>
                            <Button
                                type="button"
                                onClick={aplicarCrop}
                                disabled={aplicandoCrop || !completedCrop || completedCrop.width === 0}
                            >
                                {aplicandoCrop ? <Loader2 size={14} className="animate-spin" /> : <CropIcon size={14} />}
                                Aplicar recorte
                            </Button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
};

export default BrandingPage;
