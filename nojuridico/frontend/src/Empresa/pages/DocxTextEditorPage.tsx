import React, { useEffect, useMemo, useRef, useState } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { Loader2, ArrowLeft, Save, RefreshCw, Lock, AlertCircle, Bold, Italic, Underline as UnderlineIcon } from 'lucide-react';
import { renderAsync } from 'docx-preview';
import { Button } from '../../components/ui/button';

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

// Estrutura de runs que o backend devolvera no endpoint definitivo.
// Cada run = um <w:t> do docx, com seu style inline.
interface DocxRun {
    id: string;            // identificador estavel do run no XML do docx
    text: string;          // texto editavel
    bold?: boolean;
    italic?: boolean;
    underline?: boolean;
    color?: string;        // hex sem # (ex.: '0A05A1')
    font_size?: number;    // half-points (ex.: 24 = 12pt)
    font_family?: string;
}

interface DocxParagraphBlock {
    type: 'paragraph';
    id: string;
    align?: 'left' | 'center' | 'right' | 'justify';
    style?: 'h1' | 'h2' | 'h3' | 'normal';
    runs: DocxRun[];
}

interface DocxTableCell {
    id: string;
    width?: number | null;     // twips (1/1440 inch)
    colspan?: number;
    blocks: DocxBlock[];
}

interface DocxTableRow {
    id: string;
    cells: DocxTableCell[];
}

interface DocxTableBlock {
    type: 'table';
    id: string;
    gridCols?: number[];       // larguras das colunas em twips
    rows: DocxTableRow[];
}

type DocxBlock = DocxParagraphBlock | DocxTableBlock;


// Converte twips (1/1440 inch) para cm — usado para larguras de coluna do .docx
const twipsToCm = (twips: number) => (twips / 1440) * 2.54;

// === HTML estatico (alternativa ao JSX) — usado via dangerouslySetInnerHTML ===
// O contentEditable e gerenciado pelo browser; React nao re-renderiza os filhos
// no meio das interacoes, evitando que drag-select seja cancelado.

const escapeHtml = (s: string): string =>
    s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');

const styleRunString = (r: DocxRun): string => {
    const parts: string[] = ['white-space:pre-wrap'];
    if (r.bold) parts.push('font-weight:700');
    if (r.italic) parts.push('font-style:italic');
    if (r.underline) parts.push('text-decoration:underline');
    if (r.color) parts.push(`color:#${r.color}`);
    if (r.font_family) parts.push(`font-family:${r.font_family.replace(/[^a-zA-Z0-9 ,'-]/g, '')}`);
    if (r.font_size) parts.push(`font-size:${r.font_size / 2}pt`);
    return parts.join(';');
};

const styleParagrafoString = (p: DocxParagraphBlock): string => {
    const align = p.align === 'justify' ? 'justify' : (p.align || 'left');
    const fontSize = p.style === 'h1' ? '20pt' : p.style === 'h2' ? '14pt' : '12pt';
    const fontWeight = (p.style === 'h1' || p.style === 'h2' || p.style === 'h3') ? 700 : 400;
    return `text-align:${align};font-size:${fontSize};font-weight:${fontWeight};margin:0 0 12pt 0;line-height:1.5`;
};

function blocksToHtml(list: DocxBlock[]): string {
    return list.map((b) => {
        if (b.type === 'paragraph') {
            const runs = b.runs.map((r) =>
                `<span data-run-id="${r.id}" style="${styleRunString(r)}">${escapeHtml(r.text)}</span>`
            ).join('');
            return `<p data-block-id="${b.id}" style="${styleParagrafoString(b)}">${runs || '<br>'}</p>`;
        }
        const totalTwips = (b.gridCols || []).reduce((s, w) => s + w, 0);
        const tableStyle = [
            `width:${totalTwips > 0 ? twipsToCm(totalTwips).toFixed(2) + 'cm' : '100%'}`,
            'border-collapse:collapse',
            'margin:0 0 8pt 0',
            'border:1px solid #888',
            `table-layout:${totalTwips > 0 ? 'fixed' : 'auto'}`,
        ].join(';');
        const colgroup = b.gridCols && b.gridCols.length > 0
            ? `<colgroup>${b.gridCols.map((w) => `<col style="width:${twipsToCm(w).toFixed(2)}cm" />`).join('')}</colgroup>`
            : '';
        const rows = b.rows.map((row) => {
            const cells = row.cells.map((cell) => {
                const cellStyle = [
                    'border:1px solid #888',
                    'padding:2pt 5pt',
                    'vertical-align:top',
                    cell.width ? `width:${twipsToCm(cell.width).toFixed(2)}cm` : '',
                ].filter(Boolean).join(';');
                const colSpanAttr = cell.colspan && cell.colspan > 1 ? ` colspan="${cell.colspan}"` : '';
                return `<td data-block-id="${cell.id}" style="${cellStyle}"${colSpanAttr}>${blocksToHtml(cell.blocks)}</td>`;
            }).join('');
            return `<tr>${cells}</tr>`;
        }).join('');
        return `<table style="${tableStyle}">${colgroup}<tbody>${rows}</tbody></table>`;
    }).join('');
}

// Aplica edicoes (texto + formatacao) recursivamente a runs dentro de blocks (incluindo tables)
function aplicarEdicoesAosBlocks(
    list: DocxBlock[],
    edicoes: Record<string, string>,
    formatos: Record<string, { bold?: boolean; italic?: boolean; underline?: boolean }> = {},
): DocxBlock[] {
    return list.map((b) => {
        if (b.type === 'paragraph') {
            return {
                ...b,
                runs: b.runs.map((r) => {
                    const fmt = formatos[r.id];
                    const out = edicoes[r.id] !== undefined ? { ...r, text: edicoes[r.id] } : { ...r };
                    if (fmt) {
                        if (fmt.bold !== undefined) out.bold = fmt.bold;
                        if (fmt.italic !== undefined) out.italic = fmt.italic;
                        if (fmt.underline !== undefined) out.underline = fmt.underline;
                    }
                    return out;
                }),
            };
        }
        // table
        return {
            ...b,
            rows: b.rows.map((row) => ({
                ...row,
                cells: row.cells.map((cell) => ({
                    ...cell,
                    blocks: aplicarEdicoesAosBlocks(cell.blocks, edicoes, formatos),
                })),
            })),
        };
    });
}

// Busca recursiva de um run por id (atravessa tabelas)
function findRun(list: DocxBlock[], runId: string): DocxRun | null {
    for (const b of list) {
        if (b.type === 'paragraph') {
            const r = b.runs.find((x) => x.id === runId);
            if (r) return r;
        } else {
            for (const row of b.rows) {
                for (const cell of row.cells) {
                    const r = findRun(cell.blocks, runId);
                    if (r) return r;
                }
            }
        }
    }
    return null;
}

// Coleta todos os run IDs originais (para detectar deletes completos)
function collectAllRunIds(list: DocxBlock[]): string[] {
    const ids: string[] = [];
    for (const b of list) {
        if (b.type === 'paragraph') {
            b.runs.forEach((r) => ids.push(r.id));
        } else {
            for (const row of b.rows) {
                for (const cell of row.cells) {
                    ids.push(...collectAllRunIds(cell.blocks));
                }
            }
        }
    }
    return ids;
}

const DocxTextEditorPage: React.FC = () => {
    const { id } = useParams<{ id: string }>();
    const navigate = useNavigate();
    const token = localStorage.getItem('empresa_token') || '';

    const [titulo, setTitulo] = useState<string>('');
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [blocks, setBlocks] = useState<DocxBlock[]>([]);
    const [edicoes, setEdicoes] = useState<Record<string, string>>({});
    const [formatos, setFormatos] = useState<Record<string, { bold?: boolean; italic?: boolean; underline?: boolean }>>({});
    const [salvando, setSalvando] = useState(false);
    const [previewKey, setPreviewKey] = useState(0);

    // Editor: o navegador e' dono do contentEditable. innerHTML e' setado
    // manualmente via useEffect quando blocks muda — React nao toca nos filhos
    // depois disso, entao Ctrl+C/V, Delete e selecao funcionam nativamente.
    const editorRef = useRef<HTMLDivElement>(null);
    const editorHtml = useMemo(() => blocksToHtml(blocks), [blocks]);

    // Define o innerHTML do editor uma unica vez por mudanca de blocks. React
    // nao gerencia mais os filhos — quem manda e o navegador. Isso evita
    // qualquer interferencia da reconciliacao do React com Ctrl+V/C/Delete.
    useEffect(() => {
        const root = editorRef.current;
        if (!root) return;
        if (root.innerHTML !== editorHtml) {
            root.innerHTML = editorHtml;
        }
    }, [editorHtml]);

    // Pinta runs editados (texto ou formato) em amarelo via DOM, sem re-render
    // do React. Tambem aplica formatos pendentes (bold/italic/underline) inline
    // pra dar feedback visual antes do save.
    useEffect(() => {
        const root = editorRef.current;
        if (!root) return;
        root.querySelectorAll<HTMLElement>('[data-run-id]').forEach((span) => {
            const runId = span.dataset.runId;
            if (!runId) return;
            const isEdited = edicoes[runId] !== undefined || formatos[runId] !== undefined;
            const fmt = formatos[runId];
            if (isEdited) {
                span.style.backgroundColor = '#fef9c3';
                span.style.borderRadius = '2px';
            } else {
                span.style.backgroundColor = '';
                span.style.borderRadius = '';
            }
            if (fmt) {
                if (fmt.bold !== undefined) span.style.fontWeight = fmt.bold ? '700' : '';
                if (fmt.italic !== undefined) span.style.fontStyle = fmt.italic ? 'italic' : '';
                if (fmt.underline !== undefined) span.style.textDecoration = fmt.underline ? 'underline' : '';
            }
        });
    }, [edicoes, formatos, editorHtml]);

    const empresaAtiva = useMemo(() => {
        try { return JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}'); }
        catch { return {}; }
    }, []);

    const authHeaders = useMemo(() => ({
        'Authorization': `Bearer ${token}`,
        'X-Empresa-Id': empresaAtiva?.id?.toString() || '',
    }), [token, empresaAtiva?.id]);

    useEffect(() => {
        if (!id) return;
        const carregar = async () => {
            try {
                const res = await fetch(`${API_URL}/empresa/documentos/${id}/conteudo-edicao-texto`, {
                    headers: { ...authHeaders, 'Accept': 'application/json' },
                });
                if (!res.ok) {
                    let msg = `Erro ao carregar conteúdo (HTTP ${res.status}).`;
                    try {
                        const j = await res.json();
                        if (j?.message) msg = j.message;
                    } catch { /* response sem JSON */ }
                    throw new Error(msg);
                }
                const data = await res.json();
                setTitulo(data.titulo || `Documento #${id}`);
                setBlocks(Array.isArray(data.paragrafos) ? data.paragrafos : []);
            } catch (err: any) {
                setError(err.message || 'Erro ao carregar documento');
            } finally {
                setLoading(false);
            }
        };
        carregar();
    }, [id, authHeaders]);

    // Preview renderiza o .docx direto no browser via docx-preview (sem depender
    // do LibreOffice). Usa o mesmo metodo do "Pre-visualizar" da lista de arquivos.
    const previewIframeRef = useRef<HTMLIFrameElement>(null);
    const [previewUrl, setPreviewUrl] = useState<string>('');
    const [previewLoading, setPreviewLoading] = useState(false);
    const [previewError, setPreviewError] = useState<string | null>(null);

    const carregarPreview = async () => {
        if (!id) return;
        setPreviewLoading(true);
        setPreviewError(null);
        try {
            const res = await fetch(`${API_URL}/empresa/documentos/${id}/download?t=${Date.now()}`, {
                headers: authHeaders,
                cache: 'no-store',
            });
            if (!res.ok) {
                let msg = `Não foi possível baixar o documento (HTTP ${res.status}).`;
                try {
                    const data = await res.json();
                    if (data?.message) msg = data.message;
                } catch { /* response sem JSON */ }
                setPreviewError(msg);
                return;
            }
            const buffer = await res.arrayBuffer();

            // Renderiza o docx em containers desconectados (sem interferencia de CSS pai)
            const tempStyleContainer = document.createElement('div');
            const tempBodyContainer = document.createElement('div');

            await renderAsync(buffer, tempBodyContainer, tempStyleContainer, {
                className: 'docx',
                inWrapper: true,
                ignoreWidth: false,
                ignoreHeight: false,
                ignoreFonts: false,
                breakPages: true,
                ignoreLastRenderedPageBreak: false,
                trimXmlDeclaration: true,
                useBase64URL: true,
                renderHeaders: true,
                renderFooters: true,
                renderFootnotes: true,
                renderEndnotes: true,
            });

            // Limpa propriedades de espacamento negativo que o Word exporta junto
            // com text-align: justify e que colam palavras quando renderizado fora.
            tempStyleContainer.querySelectorAll('style').forEach((styleEl) => {
                let css = styleEl.textContent || '';
                css = css.replace(/letter-spacing\s*:\s*[^;}]+;?/gi, '');
                css = css.replace(/word-spacing\s*:\s*[^;}]+;?/gi, '');
                css = css.replace(/text-align-last\s*:\s*justify[^;}]*;?/gi, '');
                css = css.replace(/text-justify\s*:\s*[^;}]+;?/gi, '');
                styleEl.textContent = css;
            });
            tempBodyContainer.querySelectorAll('[style]').forEach((el) => {
                const raw = el.getAttribute('style') || '';
                const cleaned = raw
                    .replace(/letter-spacing\s*:\s*[^;]+;?/gi, '')
                    .replace(/word-spacing\s*:\s*[^;]+;?/gi, '')
                    .replace(/text-align-last\s*:\s*justify[^;]*;?/gi, '')
                    .replace(/text-justify\s*:\s*[^;]+;?/gi, '');
                el.setAttribute('style', cleaned);
            });

            let finalHtml = `<!DOCTYPE html>
<html><head>
<meta charset="UTF-8">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Roboto:ital,wght@0,100;0,300;0,400;0,500;0,700;0,900;1,100;1,300;1,400;1,500;1,700;1,900&family=Open+Sans:wght@300;400;600;700&display=swap" rel="stylesheet">
${tempStyleContainer.innerHTML}
<style>
html, body { margin: 0; padding: 0; background: #f3f4f6; }
.docx-wrapper {
    background: #fff !important;
    margin: 16px auto !important;
    padding: 0 !important;
    box-shadow: 0 1px 10px rgba(0,0,0,0.10) !important;
    border-radius: 2px;
}
.docx-wrapper > section.docx { box-sizing: border-box; }
.docx-wrapper table { border-collapse: collapse; }
.docx-wrapper img { max-width: 100%; }
.docx-wrapper span[style*="text-decoration"] { word-break: keep-all; white-space: nowrap; }
</style>
</head><body>${tempBodyContainer.innerHTML}</body></html>`;

            // Rede de seguranca final via regex no HTML inteiro
            finalHtml = finalHtml
                .replace(/letter-spacing\s*:\s*[^;"}]+;?/gi, '')
                .replace(/word-spacing\s*:\s*[^;"}]+;?/gi, '')
                .replace(/text-align-last\s*:\s*justify[^;"}]*;?/gi, '')
                .replace(/text-justify\s*:\s*(distribute|inter-character)[^;"}]*;?/gi, '');

            const blob = new Blob([finalHtml], { type: 'text/html;charset=utf-8' });
            const url = URL.createObjectURL(blob);
            setPreviewUrl((prev) => {
                if (prev) URL.revokeObjectURL(prev);
                return url;
            });
        } catch (err: any) {
            setPreviewError(err?.message || 'Erro ao renderizar preview do .docx');
        } finally {
            setPreviewLoading(false);
        }
    };
    useEffect(() => {
        carregarPreview();
        return () => {
            if (previewUrl) URL.revokeObjectURL(previewUrl);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [id, previewKey]);

    // Diff principal: varre os spans, compara texto atual vs original e
    // atualiza edicoes. Tambem detecta runs deletados completamente do DOM.
    const recalcEdicoes = () => {
        const root = editorRef.current;
        console.log('[recalcEdicoes] root:', !!root, 'blocks:', blocks.length);
        if (!root) return;
        const spans = root.querySelectorAll<HTMLElement>('[data-run-id]');
        console.log('[recalcEdicoes] spans no DOM:', spans.length);
        setEdicoes((prev) => {
            const next = { ...prev };
            let changesDetected = 0;
            spans.forEach((span) => {
                const runId = span.getAttribute('data-run-id');
                if (!runId) return;
                const original = findRun(blocks, runId);
                if (!original) {
                    console.log('[recalcEdicoes] run NAO ACHADO no blocks:', runId);
                    return;
                }
                const newText = span.textContent ?? '';
                if (newText !== original.text) {
                    console.log('[recalcEdicoes] DIFF:', runId, 'original:', JSON.stringify(original.text.slice(0, 30)), 'novo:', JSON.stringify(newText.slice(0, 30)));
                    next[runId] = newText;
                    changesDetected++;
                } else if (next[runId] !== undefined) {
                    delete next[runId];
                }
            });
            for (const runId of collectAllRunIds(blocks)) {
                const stillExists = !!document.querySelector(`[data-run-id="${runId}"]`);
                if (!stillExists && next[runId] !== '') {
                    next[runId] = '';
                    changesDetected++;
                }
            }
            console.log('[recalcEdicoes] changes:', changesDetected, 'total edicoes:', Object.keys(next).length);
            return next;
        });
    };

    // Chamado pelo browser apos cada digitacao/delete dentro do contentEditable.
    const onContainerInput = () => recalcEdicoes();

    // Atalhos de formatacao no container — agem sobre o run focado (via selection)
    const onContainerKeyDown = (e: React.KeyboardEvent<HTMLElement>) => {
        const ctrl = e.ctrlKey || e.metaKey;
        if (ctrl) {
            const k = e.key.toLowerCase();
            if (k === 'b') { e.preventDefault(); toggleFormato('bold'); return; }
            if (k === 'i') { e.preventDefault(); toggleFormato('italic'); return; }
            if (k === 'u') { e.preventDefault(); toggleFormato('underline'); return; }
        }
        // Bloqueia Enter para nao criar novos paragrafos/runs no XML
        if (e.key === 'Enter') {
            e.preventDefault();
        }
    };

    const onContainerPaste = (e: React.ClipboardEvent<HTMLElement>) => {
        e.preventDefault();
        const text = e.clipboardData.getData('text/plain');
        console.log('[paste] text length:', text.length, 'preview:', text.slice(0, 50));
        if (!text) return;

        const sel = window.getSelection();
        if (!sel || sel.rangeCount === 0) {
            console.log('[paste] sem selecao');
            return;
        }
        const range = sel.getRangeAt(0);
        console.log('[paste] startContainer:', range.startContainer.nodeName, 'startOffset:', range.startOffset);

        // 1) Tenta achar a span pelo ancestral
        let span: HTMLElement | null = null;
        let cursorNode: Node | null = range.startContainer;
        while (cursorNode && cursorNode !== editorRef.current) {
            if (cursorNode.nodeType === Node.ELEMENT_NODE) {
                const el = cursorNode as HTMLElement;
                if (el.dataset?.runId) { span = el; break; }
            }
            cursorNode = cursorNode.parentNode;
        }

        // Modo de insercao: 'inside' (cursor esta dentro da span),
        // 'after' (insere no fim da span anterior),
        // 'before' (insere no inicio da span posterior).
        let mode: 'inside' | 'after' | 'before' = 'inside';

        // 2) Se nao achou pelo ancestral, o cursor esta entre elementos —
        // pega o filho na posicao do offset ou o anterior.
        if (!span && range.startContainer.nodeType === Node.ELEMENT_NODE) {
            const parentEl = range.startContainer as Element;
            const off = range.startOffset;
            const children = parentEl.childNodes;
            console.log('[paste] parent:', parentEl.nodeName, 'children:', children.length, 'off:', off);

            const tryFind = (c: Node, side: 'after' | 'before'): boolean => {
                if (c.nodeType !== Node.ELEMENT_NODE) return false;
                const el = c as Element;
                const runId = el.getAttribute('data-run-id');
                console.log('[paste]   child:', el.nodeName, 'runId:', runId);
                if (runId) {
                    span = el as HTMLElement;
                    mode = side;
                    return true;
                }
                // Procura span descendente (filho aninhado)
                const inner = el.querySelectorAll<HTMLElement>('[data-run-id]');
                if (inner.length > 0) {
                    span = side === 'after' ? inner[inner.length - 1] : inner[0];
                    mode = side;
                    return true;
                }
                return false;
            };

            // Procura para tras a partir do offset
            for (let i = off - 1; i >= 0 && !span; i--) tryFind(children[i], 'after');
            // Senao, procura para frente
            for (let i = off; i < children.length && !span; i++) tryFind(children[i], 'before');

            // Ainda nao achou? Sobe pra paragraph/td pai e pega qualquer span dentro
            if (!span) {
                let walker: Element | null = parentEl;
                while (walker && walker !== editorRef.current) {
                    const innerSpans = walker.querySelectorAll<HTMLElement>('[data-run-id]');
                    if (innerSpans.length > 0) {
                        span = innerSpans[innerSpans.length - 1]; // ultima span do bloco pai
                        mode = 'after';
                        console.log('[paste]   fallback: ultima span do bloco pai', walker.nodeName);
                        break;
                    }
                    walker = walker.parentElement;
                }
            }
        }

        // 3) Ultimo fallback global: paragraph e' realmente vazio (so <br>).
        // Acha a span mais proxima no documento — anterior se possivel, senao posterior.
        if (!span && editorRef.current) {
            const allSpans = Array.from(editorRef.current.querySelectorAll<HTMLElement>('[data-run-id]'));
            if (allSpans.length > 0) {
                const cursorRef = range.startContainer;
                // Procura span ANTERIOR ao cursor (no documento)
                for (let i = allSpans.length - 1; i >= 0; i--) {
                    const s = allSpans[i];
                    const pos = s.compareDocumentPosition(cursorRef);
                    // s aparece ANTES do cursor
                    if (pos & Node.DOCUMENT_POSITION_FOLLOWING) {
                        span = s;
                        mode = 'after';
                        break;
                    }
                }
                // Se nao achou anterior, pega a primeira posterior
                if (!span) {
                    span = allSpans[0];
                    mode = 'before';
                }
                console.log('[paste]   fallback global: span', span?.dataset?.runId, 'mode', mode);
            }
        }

        console.log('[paste] span:', span?.dataset?.runId, 'mode:', mode);

        if (!span) {
            console.log('[paste] nenhuma span encontrada — abortando paste');
            return;
        }

        // 3) Calcula posicao de insercao dentro da span e modifica textContent
        let cursorOffsetInSpan = 0;
        if (mode === 'inside') {
            const preRange = document.createRange();
            preRange.selectNodeContents(span);
            preRange.setEnd(range.startContainer, range.startOffset);
            cursorOffsetInSpan = preRange.toString().length;
        } else if (mode === 'after') {
            cursorOffsetInSpan = (span.textContent || '').length;
        } else {
            cursorOffsetInSpan = 0;
        }

        const oldText = span.textContent || '';
        const newText = oldText.slice(0, cursorOffsetInSpan) + text + oldText.slice(cursorOffsetInSpan);
        span.textContent = newText;
        console.log('[paste] inserido na posicao', cursorOffsetInSpan, 'do run', span.dataset.runId);

        // Reposiciona cursor apos o texto inserido
        const newCursorOffset = cursorOffsetInSpan + text.length;
        const tn = span.firstChild;
        if (tn && tn.nodeType === Node.TEXT_NODE) {
            const newRange = document.createRange();
            newRange.setStart(tn, Math.min(newCursorOffset, tn.textContent!.length));
            newRange.collapse(true);
            sel.removeAllRanges();
            sel.addRange(newRange);
        }

        recalcEdicoes();
    };

    // Calcula formatacao efetiva de um run (original + edicao pendente)
    const formatoEfetivo = (runId: string): { bold: boolean; italic: boolean; underline: boolean } => {
        const r = findRun(blocks, runId);
        const fmt = formatos[runId] || {};
        return {
            bold: fmt.bold !== undefined ? !!fmt.bold : !!r?.bold,
            italic: fmt.italic !== undefined ? !!fmt.italic : !!r?.italic,
            underline: fmt.underline !== undefined ? !!fmt.underline : !!r?.underline,
        };
    };

    // Identifica os run IDs que a selecao atual cobre (intersecta).
    // Se a selecao estiver collapsed (so cursor), devolve o run que contem o cursor.
    const getRunsAfetadosPelaSelecao = (): string[] => {
        const sel = window.getSelection();
        if (!sel || sel.rangeCount === 0) {
            const cur = detectarRunDoCursor();
            return cur ? [cur] : [];
        }
        const range = sel.getRangeAt(0);
        if (range.collapsed) {
            const cur = detectarRunDoCursor();
            return cur ? [cur] : [];
        }
        const ids = new Set<string>();
        document.querySelectorAll<HTMLElement>('[data-run-id]').forEach((span) => {
            try {
                if (range.intersectsNode(span)) {
                    const id = span.getAttribute('data-run-id');
                    if (id) ids.add(id);
                }
            } catch { /* span fora da DOM ainda */ }
        });
        if (ids.size === 0) {
            const cur = detectarRunDoCursor();
            if (cur) ids.add(cur);
        }
        return Array.from(ids);
    };

    const toggleFormato = (campo: 'bold' | 'italic' | 'underline') => {
        const ids = getRunsAfetadosPelaSelecao();
        if (ids.length === 0) return;
        // Decide o novo estado pelo PRIMEIRO run afetado (igual Word: se o
        // primeiro nao tiver bold, aplica bold em todos; senao remove de todos)
        const primeiroAtual = formatoEfetivo(ids[0])[campo];
        const novo = !primeiroAtual;
        setFormatos((prev) => {
            const next = { ...prev };
            ids.forEach((id) => {
                next[id] = { ...(next[id] || {}), [campo]: novo };
            });
            return next;
        });
    };

    // O foco do run e calculado on-demand na hora do toggle (toolbar) ou
    // do atalho de teclado — sem listener global em document, sem re-render
    // durante drag-select. A seguranca de selecao vem de NAO mexer em estado
    // enquanto o usuario interage com o mouse.
    const detectarRunDoCursor = (): string | null => {
        const sel = window.getSelection();
        if (!sel || sel.rangeCount === 0) return null;
        const node = sel.anchorNode;
        if (!node) return null;
        let el: HTMLElement | null = node.nodeType === Node.TEXT_NODE
            ? (node.parentElement as HTMLElement | null)
            : (node as HTMLElement);
        while (el && !el.dataset?.runId) {
            el = el.parentElement;
        }
        return el?.dataset?.runId || null;
    };

    const totalEditados = Object.keys(edicoes).length + Object.keys(formatos).length;

    const [saveError, setSaveError] = useState<string | null>(null);

    const handleSalvar = async () => {
        if (totalEditados === 0) return;
        setSalvando(true);
        setSaveError(null);
        try {
            const res = await fetch(`${API_URL}/empresa/documentos/${id}/salvar-docx-texto`, {
                method: 'PUT',
                headers: { ...authHeaders, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ runs: edicoes, formatos }),
            });
            if (!res.ok) {
                let msg = `Erro ao salvar (HTTP ${res.status}).`;
                try {
                    const j = await res.json();
                    if (j?.message) msg = j.message;
                } catch { /* sem JSON */ }
                setSaveError(msg);
                return;
            }
            // Reflete edicoes (texto + formato) no state local
            setBlocks((prev) => aplicarEdicoesAosBlocks(prev, edicoes, formatos));
            setEdicoes({});
            setFormatos({});
            // Recarrega o preview pra mostrar o .docx atualizado
            setPreviewKey((k) => k + 1);
        } catch (err: any) {
            setSaveError(err?.message || 'Erro de conexão ao salvar');
        } finally {
            setSalvando(false);
        }
    };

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
                <Button onClick={() => navigate('/arquivos')} size="sm">
                    Voltar
                </Button>
            </div>
        );
    }

    return (
        <div className="fixed inset-0 z-[100] bg-muted flex flex-col">
            {/* Header */}
            <header className="h-16 bg-card border-b border-border flex items-center justify-between px-6 shadow-sm shrink-0">
                <div className="flex items-center gap-3 min-w-0">
                    <button
                        onClick={() => navigate('/arquivos')}
                        className="p-2 text-muted-foreground hover:bg-accent hover:text-accent-foreground rounded-xl transition-all shrink-0"
                        title="Voltar"
                    >
                        <ArrowLeft size={20} />
                    </button>
                    <div className="min-w-0">
                        <h1 className="text-base font-black text-foreground truncate">{titulo}</h1>
                        <p className="text-[11px] text-muted-foreground flex items-center gap-1.5 mt-0.5">
                            <Lock size={11} /> Edição de texto preserva 100% do layout do .docx
                        </p>
                    </div>
                </div>
                <div className="flex items-center gap-2 shrink-0">
                    {/* Toolbar B / I / U — atua na selecao atual ou no run sob o cursor */}
                    <div className="flex items-center gap-0.5 mr-2 border border-border rounded-xl p-0.5 bg-muted">
                        {(['bold', 'italic', 'underline'] as const).map((campo) => {
                            const Icon = campo === 'bold' ? Bold : campo === 'italic' ? Italic : UnderlineIcon;
                            const ativo = false;
                            const disabled = false;
                            return (
                                <button
                                    key={campo}
                                    type="button"
                                    onMouseDown={(e) => { e.preventDefault(); /* nao perde foco/selecao */ }}
                                    onClick={() => toggleFormato(campo)}
                                    disabled={disabled}
                                    className={`p-1.5 rounded-lg transition-all ${disabled
                                        ? 'text-muted-foreground/40 cursor-not-allowed'
                                        : ativo
                                            ? 'bg-primary text-primary-foreground shadow-sm'
                                            : 'text-muted-foreground hover:bg-card hover:text-foreground'}`}
                                    title={`${campo === 'bold' ? 'Negrito' : campo === 'italic' ? 'Itálico' : 'Sublinhado'} (Ctrl+${campo[0].toUpperCase()})`}
                                >
                                    <Icon size={14} />
                                </button>
                            );
                        })}
                    </div>
                    {saveError && (
                        <span className="flex items-center gap-1.5 text-xs text-destructive bg-destructive/10 border border-destructive/20 rounded-lg px-3 py-1.5 mr-1">
                            <AlertCircle size={12} /> {saveError}
                        </span>
                    )}
                    <span className="text-xs text-muted-foreground mr-2">
                        {totalEditados > 0 ? `${totalEditados} alteração${totalEditados > 1 ? 'ões' : ''} pendente${totalEditados > 1 ? 's' : ''}` : 'Sem alterações'}
                    </span>
                    <Button
                        onClick={() => setPreviewKey((k) => k + 1)}
                        variant="ghost"
                        title="Atualizar preview"
                    >
                        <RefreshCw size={14} /> Atualizar preview
                    </Button>
                    <Button
                        onClick={handleSalvar}
                        disabled={totalEditados === 0 || salvando}
                        variant="default"
                        className="font-bold shadow"
                    >
                        {salvando ? <Loader2 size={14} className="animate-spin" /> : <Save size={14} />}
                        Salvar alterações
                    </Button>
                </div>
            </header>

            {/* Split */}
            <div className="flex-1 flex overflow-hidden">
                {/* Editor */}
                <section className="flex-1 min-w-0 flex flex-col border-r border-border bg-muted">
                    <div className="px-6 py-2 bg-muted border-b border-border text-[10px] font-black text-muted-foreground uppercase tracking-widest flex items-center justify-between">
                        <span>Editor de texto</span>
                        <span className="font-medium text-muted-foreground normal-case tracking-normal text-[11px]">Apenas texto editável • formatação preservada</span>
                    </div>
                    <div className="flex-1 overflow-auto py-10">
                        {/* "Folha A4" — UM unico contentEditable, gerenciado pelo browser via
                            dangerouslySetInnerHTML. React nao re-renderiza filhos durante
                            interacoes, entao drag-select funciona normalmente. */}
                        {blocks.length === 0 ? (
                            <div className="mx-auto bg-card shadow-sm border border-border rounded-md p-12 text-center text-muted-foreground text-sm" style={{ width: '21cm' }}>
                                Nenhum conteúdo de texto encontrado no documento.
                            </div>
                        ) : (
                            <div
                                ref={editorRef}
                                className="mx-auto bg-white shadow-[0_1px_3px_rgba(0,0,0,0.08),0_8px_24px_rgba(0,0,0,0.06)] docx-editor-root"
                                contentEditable
                                suppressContentEditableWarning
                                spellCheck
                                draggable={false}
                                onInput={onContainerInput}
                                onKeyDown={onContainerKeyDown}
                                onPaste={onContainerPaste}
                                // Impede que o browser inicie drag-and-drop do texto:
                                // sem isso, mousedown+arrastar em uma <span> dentro de
                                // contenteditable e' interpretado como "mover texto",
                                // bloqueando a selecao normal por arrasto.
                                onDragStart={(e) => e.preventDefault()}
                                style={{
                                    width: '21cm',
                                    minHeight: '29.7cm',
                                    padding: '2.54cm 2.54cm 2.54cm 2.54cm',
                                    fontFamily: 'Calibri, "Segoe UI", Arial, sans-serif',
                                    color: '#222',
                                    lineHeight: 1.4,
                                    fontSize: '11pt',
                                    outline: 'none',
                                    cursor: 'text',
                                    userSelect: 'text',
                                    WebkitUserSelect: 'text',
                                    MozUserSelect: 'text',
                                    WebkitUserDrag: 'none',
                                } as React.CSSProperties}
                            />
                        )}
                    </div>
                </section>

                {/* Preview */}
                <section className="flex-1 min-w-0 flex flex-col bg-muted">
                    <div className="px-6 py-2 bg-muted border-b border-border text-[10px] font-black text-muted-foreground uppercase tracking-widest">
                        Preview do .docx
                    </div>
                    <div className="flex-1 overflow-hidden">
                        {previewLoading && !previewUrl ? (
                            <div className="w-full h-full flex items-center justify-center text-muted-foreground text-sm">
                                <Loader2 size={20} className="animate-spin mr-2" />
                                Gerando preview...
                            </div>
                        ) : previewError ? (
                            <div className="w-full h-full flex items-center justify-center p-8">
                                <div className="max-w-md text-center bg-card border border-amber-200 rounded-2xl p-6 shadow-sm">
                                    <div className="w-12 h-12 rounded-full bg-amber-50 flex items-center justify-center mx-auto mb-3">
                                        <AlertCircle size={22} className="text-amber-600" />
                                    </div>
                                    <p className="text-sm font-bold text-foreground mb-1">Preview indisponível</p>
                                    <p className="text-xs text-muted-foreground mb-4">{previewError}</p>
                                    <button
                                        onClick={() => setPreviewKey((k) => k + 1)}
                                        disabled={previewLoading}
                                        className="inline-flex items-center gap-2 px-4 py-2 bg-amber-500 hover:bg-amber-600 text-white rounded-xl text-xs font-bold uppercase tracking-wider disabled:opacity-50"
                                    >
                                        {previewLoading ? <Loader2 size={12} className="animate-spin" /> : <RefreshCw size={12} />}
                                        Tentar novamente
                                    </button>
                                </div>
                            </div>
                        ) : previewUrl ? (
                            <iframe
                                ref={previewIframeRef}
                                src={previewUrl}
                                title="Preview do documento"
                                className="w-full h-full border-0 bg-white"
                            />
                        ) : (
                            <div className="w-full h-full flex items-center justify-center text-muted-foreground text-sm">
                                Sem preview disponível
                            </div>
                        )}
                    </div>
                </section>
            </div>
        </div>
    );
};

export default DocxTextEditorPage;
