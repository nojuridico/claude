import { useState, useEffect, useRef, useCallback } from 'react';
import { X, Plus, Trash2, Move, Check, Loader2, ChevronLeft, ChevronRight, User } from 'lucide-react';
import * as pdfjsLib from 'pdfjs-dist';

// Worker via CDN com versao casada — evita problemas de MIME type ao servir .mjs em producao
pdfjsLib.GlobalWorkerOptions.workerSrc = `https://cdn.jsdelivr.net/npm/pdfjs-dist@${pdfjsLib.version}/build/pdf.worker.min.mjs`;

interface Signatario {
    id: string;
    nome: string;
    email: string;
    telefone?: string;
    label?: string; // Label do campo de assinatura (ex: "Assinatura 1")
    variavel?: string; // Variável do modelo (ex: "ASSINATURA_1")
}

interface SignaturePosition {
    id: string;
    signatarioId: string;
    tipo: 'assinatura' | 'rubrica';
    page: number;
    x: number; // porcentagem da largura
    y: number; // porcentagem da altura
    width: number;
    height: number;
}

interface PdfSignaturePositionerProps {
    pdfUrl: string;
    authHeaders: Record<string, string>;
    signatarios: Signatario[];
    onConfirm: (signatarios: Signatario[], positions: SignaturePosition[]) => void;
    onCancel: () => void;
    isSubmitting?: boolean;
}

const SIGNATURE_COLORS = [
    'bg-blue-500',
    'bg-green-500',
    'bg-purple-500',
    'bg-orange-500',
    'bg-pink-500',
    'bg-cyan-500',
];

export default function PdfSignaturePositioner({
    pdfUrl,
    authHeaders,
    signatarios: initialSignatarios,
    onConfirm,
    onCancel,
    isSubmitting = false,
}: PdfSignaturePositionerProps) {
    const [signatarios, setSignatarios] = useState<Signatario[]>(initialSignatarios);
    const [positions, setPositions] = useState<SignaturePosition[]>([]);
    const [currentPage, setCurrentPage] = useState(1);
    const [totalPages, setTotalPages] = useState(0);
    const [pdfDoc, setPdfDoc] = useState<any>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [dragging, setDragging] = useState<string | null>(null);
    const [dragOffset, setDragOffset] = useState({ x: 0, y: 0 });

    const canvasRef = useRef<HTMLCanvasElement>(null);
    const containerRef = useRef<HTMLDivElement>(null);

    // Carregar PDF com autenticação
    useEffect(() => {
        const loadPdf = async () => {
            try {
                setLoading(true);
                setError(null);

                // Fazer fetch com headers de autenticação
                const response = await fetch(pdfUrl, {
                    headers: authHeaders,
                });

                if (!response.ok) {
                    throw new Error('Erro ao carregar PDF');
                }

                const arrayBuffer = await response.arrayBuffer();
                const loadingTask = pdfjsLib.getDocument({ data: arrayBuffer });
                const pdf = await loadingTask.promise;
                setPdfDoc(pdf);
                setTotalPages(pdf.numPages);
                setLoading(false);
            } catch (err) {
                console.error('Erro ao carregar PDF:', err);
                setError('Erro ao carregar o documento PDF');
                setLoading(false);
            }
        };
        loadPdf();
    }, [pdfUrl, authHeaders]);

    // Renderizar página atual
    useEffect(() => {
        const renderPage = async () => {
            if (!pdfDoc || !canvasRef.current) return;

            const page = await pdfDoc.getPage(currentPage);
            const canvas = canvasRef.current;
            const context = canvas.getContext('2d');

            const containerWidth = containerRef.current?.clientWidth || 800;
            const viewport = page.getViewport({ scale: 1 });
            const scale = (containerWidth - 40) / viewport.width;
            const scaledViewport = page.getViewport({ scale });

            canvas.width = scaledViewport.width;
            canvas.height = scaledViewport.height;

            await page.render({
                canvasContext: context,
                viewport: scaledViewport,
            }).promise;
        };
        renderPage();
    }, [pdfDoc, currentPage]);

    // Adicionar campo de assinatura ou rubrica
    const addSignatureField = (signatarioId: string, tipo: 'assinatura' | 'rubrica' = 'assinatura') => {
        const newPosition: SignaturePosition = {
            id: `sig-${Date.now()}`,
            signatarioId,
            tipo,
            page: currentPage,
            x: 10, // 10% da esquerda
            y: 80, // 80% do topo
            width: tipo === 'assinatura' ? 25 : 10, // 25% da largura (rubrica menor)
            height: 8, // 8% da altura
        };
        setPositions([...positions, newPosition]);
    };

    // Remover campo de assinatura
    const removeSignatureField = (id: string) => {
        setPositions(positions.filter(p => p.id !== id));
    };

    // Handlers de drag
    const handleMouseDown = (e: React.MouseEvent, positionId: string) => {
        const rect = (e.target as HTMLElement).getBoundingClientRect();
        setDragOffset({
            x: e.clientX - rect.left,
            y: e.clientY - rect.top,
        });
        setDragging(positionId);
    };

    const handleMouseMove = useCallback((e: MouseEvent) => {
        if (!dragging || !containerRef.current || !canvasRef.current) return;

        const containerRect = containerRef.current.getBoundingClientRect();
        const canvasRect = canvasRef.current.getBoundingClientRect();

        const x = ((e.clientX - canvasRect.left - dragOffset.x) / canvasRect.width) * 100;
        const y = ((e.clientY - canvasRect.top - dragOffset.y) / canvasRect.height) * 100;

        setPositions(prev => prev.map(p =>
            p.id === dragging
                ? { ...p, x: Math.max(0, Math.min(100 - p.width, x)), y: Math.max(0, Math.min(100 - p.height, y)) }
                : p
        ));
    }, [dragging, dragOffset]);

    const handleMouseUp = useCallback(() => {
        setDragging(null);
    }, []);

    useEffect(() => {
        if (dragging) {
            window.addEventListener('mousemove', handleMouseMove);
            window.addEventListener('mouseup', handleMouseUp);
            return () => {
                window.removeEventListener('mousemove', handleMouseMove);
                window.removeEventListener('mouseup', handleMouseUp);
            };
        }
    }, [dragging, handleMouseMove, handleMouseUp]);

    // Adicionar/remover signatário
    const addSignatario = () => {
        const newSig: Signatario = {
            id: `sig-${Date.now()}`,
            nome: '',
            email: '',
        };
        setSignatarios([...signatarios, newSig]);
    };

    const updateSignatario = (id: string, field: string, value: string) => {
        setSignatarios(prev => prev.map(s =>
            s.id === id ? { ...s, [field]: value } : s
        ));
    };

    const removeSignatario = (id: string) => {
        if (signatarios.length <= 1) return;
        setSignatarios(prev => prev.filter(s => s.id !== id));
        setPositions(prev => prev.filter(p => p.signatarioId !== id));
    };

    const getSignatarioColor = (signatarioId: string) => {
        const index = signatarios.findIndex(s => s.id === signatarioId);
        return SIGNATURE_COLORS[index % SIGNATURE_COLORS.length];
    };

    const handleConfirm = () => {
        // Validar signatários
        const validSignatarios = signatarios.filter(s => s.nome && s.email);
        if (validSignatarios.length === 0) {
            alert('Adicione pelo menos um signatário com nome e email');
            return;
        }
        onConfirm(validSignatarios, positions);
    };

    const currentPagePositions = positions.filter(p => p.page === currentPage);

    return (
        <div className="fixed inset-0 bg-black/80 z-[70] flex">
            {/* Sidebar - Signatários */}
            <div className="w-80 bg-white flex flex-col h-full">
                <div className="p-4 border-b">
                    <h3 className="font-bold text-lg">Signatários</h3>
                    <p className="text-xs text-gray-500 mt-1">
                        Adicione os signatários e arraste os campos para o documento
                    </p>
                </div>

                <div className="flex-1 overflow-y-auto p-4 space-y-3">
                    {signatarios.map((sig, idx) => (
                        <div
                            key={sig.id}
                            className={`p-3 rounded-xl border-2 space-y-2 ${getSignatarioColor(sig.id).replace('bg-', 'border-')}`}
                        >
                            <div className="flex items-center justify-between">
                                <div className="flex items-center gap-2">
                                    <div className={`w-6 h-6 rounded-full ${getSignatarioColor(sig.id)} text-white text-xs flex items-center justify-center font-bold`}>
                                        {idx + 1}
                                    </div>
                                    <span className="text-[10px] font-bold text-gray-500 uppercase">{sig.label || `Signatário ${idx + 1}`}</span>
                                </div>
                                {signatarios.length > 1 && (
                                    <button onClick={() => removeSignatario(sig.id)} className="text-red-400 hover:text-red-600">
                                        <Trash2 size={14} />
                                    </button>
                                )}
                            </div>
                            <input
                                type="text"
                                placeholder="Nome completo"
                                value={sig.nome}
                                onChange={(e) => updateSignatario(sig.id, 'nome', e.target.value)}
                                className="w-full px-2 py-1.5 border rounded text-sm"
                            />
                            <input
                                type="email"
                                placeholder="E-mail"
                                value={sig.email}
                                onChange={(e) => updateSignatario(sig.id, 'email', e.target.value)}
                                className="w-full px-2 py-1.5 border rounded text-sm"
                            />
                            <div className="flex gap-1.5">
                                <button
                                    onClick={() => addSignatureField(sig.id, 'assinatura')}
                                    className={`flex-1 py-1.5 rounded text-white text-xs font-bold flex items-center justify-center gap-1 ${getSignatarioColor(sig.id)} hover:opacity-90`}
                                >
                                    <Plus size={14} /> Assinatura
                                </button>
                                <button
                                    onClick={() => addSignatureField(sig.id, 'rubrica')}
                                    className={`flex-1 py-1.5 rounded text-white text-xs font-bold flex items-center justify-center gap-1 ${getSignatarioColor(sig.id)} hover:opacity-90 opacity-70`}
                                >
                                    <Plus size={14} /> Rúbrica
                                </button>
                            </div>
                        </div>
                    ))}

                    <button
                        onClick={addSignatario}
                        className="w-full py-2 border-2 border-dashed border-gray-300 rounded-xl text-gray-400 hover:text-gray-600 hover:border-gray-400 text-xs font-bold flex items-center justify-center gap-1"
                    >
                        <Plus size={14} /> Novo Signatário
                    </button>
                </div>

                <div className="p-4 border-t space-y-2">
                    <button
                        onClick={handleConfirm}
                        disabled={isSubmitting}
                        className="w-full py-3 bg-green-600 text-white rounded-xl font-bold text-sm flex items-center justify-center gap-2 hover:bg-green-700 disabled:opacity-50"
                    >
                        {isSubmitting ? <Loader2 size={18} className="animate-spin" /> : <Check size={18} />}
                        {isSubmitting ? 'Enviando...' : 'Confirmar e Enviar'}
                    </button>
                    <button
                        onClick={onCancel}
                        className="w-full py-2 text-gray-500 hover:text-gray-700 font-bold text-sm"
                    >
                        Cancelar
                    </button>
                </div>
            </div>

            {/* Área do PDF */}
            <div className="flex-1 flex flex-col bg-gray-800">
                {/* Header */}
                <div className="h-14 bg-gray-900 flex items-center justify-between px-4">
                    <div className="flex items-center gap-2">
                        <button onClick={onCancel} className="p-2 text-gray-400 hover:text-white">
                            <X size={20} />
                        </button>
                        <span className="text-white font-bold">Posicionar Assinaturas</span>
                    </div>

                    {/* Navegação de páginas */}
                    <div className="flex items-center gap-3">
                        <button
                            onClick={() => setCurrentPage(p => Math.max(1, p - 1))}
                            disabled={currentPage <= 1}
                            className="p-2 text-gray-400 hover:text-white disabled:opacity-30"
                        >
                            <ChevronLeft size={20} />
                        </button>
                        <span className="text-white text-sm">
                            Página {currentPage} de {totalPages}
                        </span>
                        <button
                            onClick={() => setCurrentPage(p => Math.min(totalPages, p + 1))}
                            disabled={currentPage >= totalPages}
                            className="p-2 text-gray-400 hover:text-white disabled:opacity-30"
                        >
                            <ChevronRight size={20} />
                        </button>
                    </div>

                    <div className="w-24"></div>
                </div>

                {/* Canvas do PDF */}
                <div
                    ref={containerRef}
                    className="flex-1 overflow-auto p-5 flex justify-center"
                >
                    {loading ? (
                        <div className="flex items-center justify-center h-full">
                            <Loader2 size={40} className="animate-spin text-white" />
                        </div>
                    ) : (
                        <div className="relative inline-block shadow-2xl">
                            <canvas ref={canvasRef} className="bg-white" />

                            {/* Campos de assinatura posicionados */}
                            {currentPagePositions.map((pos) => {
                                const sig = signatarios.find(s => s.id === pos.signatarioId);
                                return (
                                    <div
                                        key={pos.id}
                                        className={`absolute border-2 rounded cursor-move flex items-center justify-center gap-1 ${getSignatarioColor(pos.signatarioId)} bg-opacity-20 ${getSignatarioColor(pos.signatarioId).replace('bg-', 'border-')}`}
                                        style={{
                                            left: `${pos.x}%`,
                                            top: `${pos.y}%`,
                                            width: `${pos.width}%`,
                                            height: `${pos.height}%`,
                                        }}
                                        onMouseDown={(e) => handleMouseDown(e, pos.id)}
                                    >
                                        <div className={`px-2 py-1 rounded text-white text-[10px] font-bold flex items-center gap-1 ${getSignatarioColor(pos.signatarioId)}`}>
                                            <User size={12} />
                                            {pos.tipo === 'rubrica' ? `Rúbrica — ${sig?.nome || 'Signatário'}` : (sig?.nome || 'Signatário')}
                                        </div>
                                        <button
                                            onClick={(e) => { e.stopPropagation(); removeSignatureField(pos.id); }}
                                            className="absolute -top-2 -right-2 w-5 h-5 bg-red-500 text-white rounded-full flex items-center justify-center hover:bg-red-600"
                                        >
                                            <X size={12} />
                                        </button>
                                        <Move size={14} className="absolute bottom-1 right-1 text-gray-400 opacity-50" />
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>

                {/* Footer com instruções */}
                <div className="h-10 bg-gray-900 flex items-center justify-center">
                    <p className="text-gray-400 text-xs">
                        Arraste os campos de assinatura para posicioná-los no documento
                    </p>
                </div>
            </div>
        </div>
    );
}
