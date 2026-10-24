import React, { useState, useCallback, useRef, useEffect } from 'react';
import { useEditor, EditorContent } from '@tiptap/react';
import StarterKit from '@tiptap/starter-kit';
import Underline from '@tiptap/extension-underline';
import TextAlign from '@tiptap/extension-text-align';
import { Table } from '@tiptap/extension-table';
import { TableRow } from '@tiptap/extension-table-row';
import { TableCell } from '@tiptap/extension-table-cell';
import { TableHeader } from '@tiptap/extension-table-header';
import { Color } from '@tiptap/extension-color';
import { TextStyle } from '@tiptap/extension-text-style';
import Highlight from '@tiptap/extension-highlight';
import Image from '@tiptap/extension-image';
import FontFamily from '@tiptap/extension-font-family';
import {
    Bold, Italic, Underline as UnderlineIcon, Strikethrough,
    AlignLeft, AlignCenter, AlignRight, AlignJustify,
    List, ListOrdered, Undo2, Redo2, Minus, Quote,
    Heading1, Heading2, Heading3, Pilcrow,
    Palette, Highlighter, ImagePlus, TableIcon,
    ChevronDown, Plus, Variable, Eye, Settings2,
    Rows3
} from 'lucide-react';

// ── Font Size Extension ──
const FontSize = TextStyle.extend({
    addAttributes() {
        return {
            ...this.parent?.(),
            fontSize: {
                default: null,
                parseHTML: el => el.style.fontSize?.replace(/['"]+/g, '') || null,
                renderHTML: attrs => {
                    if (!attrs.fontSize) return {};
                    return { style: `font-size: ${attrs.fontSize}` };
                },
            },
        };
    },
    addCommands() {
        return {
            ...this.parent?.(),
            setFontSize: (size: string) => ({ chain }: any) => {
                return chain().setMark('textStyle', { fontSize: size }).run();
            },
            unsetFontSize: () => ({ chain }: any) => {
                return chain().setMark('textStyle', { fontSize: null }).removeEmptyTextStyle().run();
            },
        };
    },
});

// ── Line Height Extension ──
import { Extension } from '@tiptap/core';
const LineHeight = Extension.create({
    name: 'lineHeight',
    addOptions() { return { types: ['paragraph', 'heading'] }; },
    addGlobalAttributes() {
        return [{
            types: this.options.types,
            attributes: {
                lineHeight: {
                    default: null,
                    parseHTML: el => el.style.lineHeight || null,
                    renderHTML: attrs => {
                        if (!attrs.lineHeight) return {};
                        return { style: `line-height: ${attrs.lineHeight}` };
                    },
                },
            },
        }];
    },
    addCommands() {
        return {
            setLineHeight: (height: string) => ({ commands }: any) => {
                return this.options.types.every((type: string) =>
                    commands.updateAttributes(type, { lineHeight: height })
                );
            },
        };
    },
});

// ── Spacing Extension ──
const SpacingExtension = Extension.create({
    name: 'spacing',
    addOptions() { return { types: ['paragraph', 'heading'] }; },
    addGlobalAttributes() {
        return [{
            types: this.options.types,
            attributes: {
                marginTop: {
                    default: null,
                    parseHTML: el => el.style.marginTop || null,
                    renderHTML: attrs => {
                        if (!attrs.marginTop) return {};
                        return { style: `margin-top: ${attrs.marginTop}` };
                    },
                },
                marginBottom: {
                    default: null,
                    parseHTML: el => el.style.marginBottom || null,
                    renderHTML: attrs => {
                        if (!attrs.marginBottom) return {};
                        return { style: `margin-bottom: ${attrs.marginBottom}` };
                    },
                },
            },
        }];
    },
});

// ── Page Sizes ──
const PAGE_SIZES: Record<string, { width: number; height: number; label: string }> = {
    a4: { width: 210, height: 297, label: 'A4 (210×297mm)' },
    a3: { width: 297, height: 420, label: 'A3 (297×420mm)' },
    a5: { width: 148, height: 210, label: 'A5 (148×210mm)' },
    custom: { width: 210, height: 297, label: 'Personalizado' },
};

const FONTS = [
    'Arial', 'Calibri', 'Cambria', 'Comic Sans MS', 'Courier New',
    'Georgia', 'Helvetica', 'Impact', 'Roboto', 'Times New Roman',
    'Trebuchet MS', 'Verdana',
];

const FONT_SIZES = [8, 9, 10, 11, 12, 14, 16, 18, 20, 22, 24, 26, 28, 32, 36, 40, 44, 48, 54, 60, 66, 72];

const LINE_HEIGHTS = [
    { label: '1.0', value: '1' },
    { label: '1.15', value: '1.15' },
    { label: '1.5', value: '1.5' },
    { label: '2.0', value: '2' },
    { label: '2.5', value: '2.5' },
    { label: '3.0', value: '3' },
];

const COLORS = [
    '#000000', '#434343', '#666666', '#999999', '#b7b7b7', '#cccccc', '#d9d9d9', '#efefef', '#f3f3f3', '#ffffff',
    '#980000', '#ff0000', '#ff9900', '#ffff00', '#00ff00', '#00ffff', '#4a86e8', '#0000ff', '#9900ff', '#ff00ff',
    '#e6b8af', '#f4cccc', '#fce5cd', '#fff2cc', '#d9ead3', '#d0e0e3', '#c9daf8', '#cfe2f3', '#d9d2e9', '#ead1dc',
    '#dd7e6b', '#ea9999', '#f9cb9c', '#ffe599', '#b6d7a8', '#a2c4c9', '#a4c2f4', '#9fc5e8', '#b4a7d6', '#d5a6bd',
    '#cc4125', '#e06666', '#f6b26b', '#ffd966', '#93c47d', '#76a5af', '#6d9eeb', '#6fa8dc', '#8e7cc3', '#c27ba0',
];

// ── Variables (for template mode) ──
const CAMPOS_PARTE = [
    { sufixo: 'nome', label: 'Nome' },
    { sufixo: 'tipo', label: 'Tipo' },
    { sufixo: 'documento', label: 'CPF/CNPJ' },
    { sufixo: 'nome_fantasia', label: 'Nome/Fantasia' },
    { sufixo: 'razao_social', label: 'Razão Social' },
    { sufixo: 'email', label: 'E-mail' },
    { sufixo: 'telefone', label: 'Telefone' },
    { sufixo: 'logradouro', label: 'Logradouro' },
    { sufixo: 'numero', label: 'Número' },
    { sufixo: 'complemento', label: 'Complemento' },
    { sufixo: 'bairro', label: 'Bairro' },
    { sufixo: 'cidade', label: 'Cidade' },
    { sufixo: 'uf', label: 'UF' },
    { sufixo: 'cep', label: 'CEP' },
    { sufixo: 'representante_legal_nome', label: 'Representante Legal' },
    { sufixo: 'documento_representante_legal', label: 'Doc. Representante' },
    { sufixo: 'estado_civil', label: 'Estado Civil' },
    { sufixo: 'regime_casamento', label: 'Regime de Casamento' },
    { sufixo: 'profissao', label: 'Profissão' },
    { sufixo: 'nacionalidade', label: 'Nacionalidade' },
    { sufixo: 'conjuge_nome', label: 'Cônjuge - Nome' },
    { sufixo: 'conjuge_documento', label: 'Cônjuge - CPF' },
    { sufixo: 'conjuge_email', label: 'Cônjuge - E-mail' },
    { sufixo: 'conjuge_telefone', label: 'Cônjuge - Telefone' },
    { sufixo: 'conjuge_nacionalidade', label: 'Cônjuge - Nacionalidade' },
    { sufixo: 'conjuge_profissao', label: 'Cônjuge - Profissão' },
    { sufixo: 'conjuge_cep', label: 'Cônjuge - CEP' },
    { sufixo: 'conjuge_logradouro', label: 'Cônjuge - Logradouro' },
    { sufixo: 'conjuge_numero', label: 'Cônjuge - Número' },
    { sufixo: 'conjuge_complemento', label: 'Cônjuge - Complemento' },
    { sufixo: 'conjuge_bairro', label: 'Cônjuge - Bairro' },
    { sufixo: 'conjuge_cidade', label: 'Cônjuge - Cidade' },
    { sufixo: 'conjuge_uf', label: 'Cônjuge - UF' },
];

const VARIAVEIS_PADRAO = [
    ...Array.from({ length: 15 }, (_, i) => {
        const num = i + 1;
        return {
            grupo: `Parte ${num}`,
            items: CAMPOS_PARTE.map(c => ({
                variavel: `PARTE_${num}_${c.sufixo}`,
                label: c.label,
            })),
        };
    }),
    { grupo: 'Campos Avulsos', items: [
        { variavel: 'data_documento', label: 'Data do Documento' }, { variavel: 'valor_contrato', label: 'Valor do Contrato' },
        { variavel: 'vigencia', label: 'Vigência' }, { variavel: 'objeto', label: 'Objeto do Contrato' },
        { variavel: 'foro', label: 'Foro' },
    ]},
];

export interface PageSettings {
    pageSize: string;
    width: number;
    height: number;
    marginTop: number;
    marginBottom: number;
    marginLeft: number;
    marginRight: number;
    headerHtml: string;
    footerHtml: string;
}

interface Props {
    content: string;
    onChange: (html: string) => void;
    onPreview?: () => void;
    showVariables?: boolean;
    showPageSettings?: boolean;
    pageSettings?: PageSettings;
    onPageSettingsChange?: (settings: PageSettings) => void;
    variaveisDisponiveis?: { variavel: string; label: string; grupo?: string }[];
    placeholder?: string;
    minHeight?: string;
}

const DEFAULT_PAGE_SETTINGS: PageSettings = {
    pageSize: 'a4',
    width: 210,
    height: 297,
    marginTop: 25,
    marginBottom: 25,
    marginLeft: 30,
    marginRight: 30,
    headerHtml: '',
    footerHtml: '',
};

const RichTextEditor: React.FC<Props> = ({
    content, onChange, onPreview, showVariables = false, showPageSettings = false,
    pageSettings: externalPageSettings, onPageSettingsChange,
    variaveisDisponiveis, placeholder, minHeight = '500px'
}) => {
    const [showVariaveis, setShowVariaveis] = useState(false);
    const [expandedGrupo, setExpandedGrupo] = useState<string | null>(null);
    const [customVariavel, setCustomVariavel] = useState('');
    const [showColorPicker, setShowColorPicker] = useState(false);
    const [showHighlightPicker, setShowHighlightPicker] = useState(false);
    const [showTableMenu, setShowTableMenu] = useState(false);
    const [showLineHeightMenu, setShowLineHeightMenu] = useState(false);
    const [showSettingsPanel, setShowSettingsPanel] = useState(false);
    const [pageSettings, setPageSettings] = useState<PageSettings>(externalPageSettings || DEFAULT_PAGE_SETTINGS);
    const imageInputRef = useRef<HTMLInputElement>(null);

    useEffect(() => {
        if (externalPageSettings) setPageSettings(externalPageSettings);
    }, [externalPageSettings]);

    const updatePageSettings = (partial: Partial<PageSettings>) => {
        const updated = { ...pageSettings, ...partial };
        setPageSettings(updated);
        onPageSettingsChange?.(updated);
    };

    const editor = useEditor({
        extensions: [
            StarterKit.configure({ heading: { levels: [1, 2, 3] } }),
            TextAlign.configure({ types: ['heading', 'paragraph'] }),
            Table.configure({ resizable: true }),
            TableRow, TableCell, TableHeader,
            FontSize,
            Color,
            Highlight.configure({ multicolor: true }),
            Image.configure({ inline: false, allowBase64: true }),
            FontFamily,
            LineHeight,
            SpacingExtension,
        ],
        content: content || '',
        onUpdate: ({ editor }) => { onChange(editor.getHTML()); },
        editorProps: {
            attributes: {
                class: 'ProseMirror',
            },
        },
    });

    // Sync external content changes (e.g. AI generation) into the editor
    useEffect(() => {
        if (editor && content !== undefined && !editor.isFocused) {
            const currentHtml = editor.getHTML();
            if (content !== currentHtml) {
                editor.commands.setContent(content || '', false);
            }
        }
    }, [content, editor]);

    // Margins are applied via injected CSS style tag

    const insertVariavel = useCallback((variavel: string) => {
        if (!editor) return;
        editor.chain().focus().insertContent(`{{${variavel}}}`).run();
        setShowVariaveis(false);
    }, [editor]);

    const addCustomVariavel = useCallback(() => {
        if (!customVariavel.trim() || !editor) return;
        const nome = customVariavel.trim().replace(/\s+/g, '_').toUpperCase();
        editor.chain().focus().insertContent(`{{${nome}}}`).run();
        setCustomVariavel('');
        setShowVariaveis(false);
    }, [editor, customVariavel]);

    const handleImageUpload = useCallback((e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file || !editor) return;
        const reader = new FileReader();
        reader.onload = () => {
            const base64 = reader.result as string;
            editor.chain().focus().setImage({ src: base64 }).run();
        };
        reader.readAsDataURL(file);
        e.target.value = '';
    }, [editor]);

    const insertTable = useCallback((rows: number, cols: number) => {
        if (!editor) return;
        editor.chain().focus().insertTable({ rows, cols, withHeaderRow: true }).run();
        setShowTableMenu(false);
    }, [editor]);

    if (!editor) return null;

    // Get current font & size
    const currentFont = editor.getAttributes('textStyle').fontFamily || 'Arial';
    const currentSize = editor.getAttributes('textStyle').fontSize || '';
    const currentColor = editor.getAttributes('textStyle').color || '#000000';

    const ToolbarButton = ({ onClick, active, disabled, children, title }: {
        onClick: () => void; active?: boolean; disabled?: boolean; children: React.ReactNode; title?: string;
    }) => (
        <button type="button" onClick={onClick} disabled={disabled} title={title}
            className={`p-1.5 rounded transition-all ${active ? 'bg-primary/10 text-primary' : 'text-gray-600 hover:bg-gray-100'} ${disabled ? 'opacity-30 cursor-not-allowed' : ''}`}>
            {children}
        </button>
    );

    const Sep = () => <div className="w-px h-5 bg-gray-200 mx-0.5" />;

    // Dropdown closer
    const closeAllDropdowns = () => {
        setShowColorPicker(false);
        setShowHighlightPicker(false);
        setShowTableMenu(false);
        setShowLineHeightMenu(false);
        setShowVariaveis(false);
    };

    // Pixel width for editor (used by page settings display only)
    const pageWidthPx = (pageSettings.width / 25.4) * 96;

    return (
        <div className="flex flex-col h-full">
            {/* Click overlay to close dropdowns */}
            {(showColorPicker || showHighlightPicker || showTableMenu || showLineHeightMenu || showVariaveis) && (
                <div className="fixed inset-0 z-40" onClick={closeAllDropdowns} />
            )}

            {/* ═══ TOOLBAR ROW 1: Font, Size, Colors ═══ */}
            <div className="flex flex-wrap items-center gap-1 px-3 py-1.5 bg-gray-50 border-b border-gray-200">
                {/* Font Family */}
                <select value={currentFont} onChange={e => editor.chain().focus().setFontFamily(e.target.value).run()}
                    className="h-7 px-2 text-xs border border-gray-200 rounded bg-white focus:ring-1 focus:ring-primary/40 outline-none w-32"
                    title="Fonte">
                    {FONTS.map(f => <option key={f} value={f} style={{ fontFamily: f }}>{f}</option>)}
                </select>

                {/* Font Size */}
                <select value={currentSize} onChange={e => {
                    if (e.target.value) (editor.commands as any).setFontSize(e.target.value);
                    else (editor.commands as any).unsetFontSize();
                }}
                    className="h-7 px-1 text-xs border border-gray-200 rounded bg-white focus:ring-1 focus:ring-primary/40 outline-none w-16"
                    title="Tamanho">
                    <option value="">Auto</option>
                    {FONT_SIZES.map(s => <option key={s} value={`${s}pt`}>{s}</option>)}
                </select>

                <Sep />

                {/* Text Color */}
                <div className="relative">
                    <button type="button" onClick={() => { closeAllDropdowns(); setShowColorPicker(!showColorPicker); }}
                        className="p-1.5 rounded hover:bg-gray-100 flex items-center gap-0.5" title="Cor do texto">
                        <Palette size={15} />
                        <div className="w-4 h-1 rounded-sm" style={{ backgroundColor: currentColor }} />
                    </button>
                    {showColorPicker && (
                        <div className="absolute top-full left-0 mt-1 p-2 bg-white rounded-lg shadow-xl border z-50 w-52">
                            <div className="grid grid-cols-10 gap-0.5">
                                {COLORS.map(c => (
                                    <button key={c} type="button" onClick={() => { editor.chain().focus().setColor(c).run(); setShowColorPicker(false); }}
                                        className="w-4 h-4 rounded-sm border border-gray-200 hover:scale-125 transition-transform"
                                        style={{ backgroundColor: c }} title={c} />
                                ))}
                            </div>
                            <input type="color" className="mt-2 w-full h-6 cursor-pointer"
                                onChange={e => { editor.chain().focus().setColor(e.target.value).run(); setShowColorPicker(false); }} />
                        </div>
                    )}
                </div>

                {/* Highlight */}
                <div className="relative">
                    <button type="button" onClick={() => { closeAllDropdowns(); setShowHighlightPicker(!showHighlightPicker); }}
                        className="p-1.5 rounded hover:bg-gray-100" title="Realçar">
                        <Highlighter size={15} />
                    </button>
                    {showHighlightPicker && (
                        <div className="absolute top-full left-0 mt-1 p-2 bg-white rounded-lg shadow-xl border z-50 w-52">
                            <div className="grid grid-cols-10 gap-0.5">
                                {COLORS.slice(20).map(c => (
                                    <button key={c} type="button" onClick={() => { editor.chain().focus().toggleHighlight({ color: c }).run(); setShowHighlightPicker(false); }}
                                        className="w-4 h-4 rounded-sm border border-gray-200 hover:scale-125 transition-transform"
                                        style={{ backgroundColor: c }} title={c} />
                                ))}
                            </div>
                            <button type="button" onClick={() => { editor.chain().focus().unsetHighlight().run(); setShowHighlightPicker(false); }}
                                className="mt-2 w-full text-xs text-gray-500 hover:text-red-500">Remover realce</button>
                        </div>
                    )}
                </div>

                <Sep />

                {/* Line Height */}
                <div className="relative">
                    <button type="button" onClick={() => { closeAllDropdowns(); setShowLineHeightMenu(!showLineHeightMenu); }}
                        className="p-1.5 rounded hover:bg-gray-100 flex items-center gap-0.5 text-xs text-gray-600" title="Espaçamento entre linhas">
                        <Rows3 size={15} />
                        <ChevronDown size={10} />
                    </button>
                    {showLineHeightMenu && (
                        <div className="absolute top-full left-0 mt-1 bg-white rounded-lg shadow-xl border z-50 w-40 py-1">
                            <div className="px-3 py-1 text-[10px] font-bold text-gray-400 uppercase">Espaçamento entre linhas</div>
                            {LINE_HEIGHTS.map(lh => (
                                <button key={lh.value} type="button" onClick={() => { (editor.commands as any).setLineHeight(lh.value); setShowLineHeightMenu(false); }}
                                    className="w-full text-left px-3 py-1.5 text-xs hover:bg-primary/5 text-gray-700">{lh.label}</button>
                            ))}
                        </div>
                    )}
                </div>

                {showPageSettings && (
                    <>
                        <Sep />
                        <button type="button" onClick={() => setShowSettingsPanel(!showSettingsPanel)}
                            className={`p-1.5 rounded flex items-center gap-1 text-xs ${showSettingsPanel ? 'bg-primary/10 text-primary' : 'hover:bg-gray-100 text-gray-600'}`}
                            title="Configurações da página">
                            <Settings2 size={15} /> Página
                        </button>
                    </>
                )}

                {onPreview && (
                    <>
                        <Sep />
                        <button type="button" onClick={onPreview}
                            className="p-1.5 rounded flex items-center gap-1 text-xs text-primary hover:bg-primary/5 font-bold"
                            title="Pré-visualizar">
                            <Eye size={15} /> Preview
                        </button>
                    </>
                )}
            </div>

            {/* ═══ TOOLBAR ROW 2: Formatting ═══ */}
            <div className="flex flex-wrap items-center gap-0.5 px-3 py-1 bg-white border-b border-gray-100">
                <ToolbarButton onClick={() => editor.chain().focus().toggleBold().run()} active={editor.isActive('bold')} title="Negrito (Ctrl+B)">
                    <Bold size={15} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().toggleItalic().run()} active={editor.isActive('italic')} title="Itálico (Ctrl+I)">
                    <Italic size={15} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().toggleUnderline().run()} active={editor.isActive('underline')} title="Sublinhado (Ctrl+U)">
                    <UnderlineIcon size={15} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().toggleStrike().run()} active={editor.isActive('strike')} title="Tachado">
                    <Strikethrough size={15} />
                </ToolbarButton>

                <Sep />

                <ToolbarButton onClick={() => editor.chain().focus().setParagraph().run()} active={editor.isActive('paragraph')} title="Parágrafo">
                    <Pilcrow size={15} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().toggleHeading({ level: 1 }).run()} active={editor.isActive('heading', { level: 1 })} title="Título 1">
                    <Heading1 size={15} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().toggleHeading({ level: 2 }).run()} active={editor.isActive('heading', { level: 2 })} title="Título 2">
                    <Heading2 size={15} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().toggleHeading({ level: 3 }).run()} active={editor.isActive('heading', { level: 3 })} title="Título 3">
                    <Heading3 size={15} />
                </ToolbarButton>

                <Sep />

                <ToolbarButton onClick={() => editor.chain().focus().setTextAlign('left').run()} active={editor.isActive({ textAlign: 'left' })} title="Esquerda">
                    <AlignLeft size={15} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().setTextAlign('center').run()} active={editor.isActive({ textAlign: 'center' })} title="Centro">
                    <AlignCenter size={15} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().setTextAlign('right').run()} active={editor.isActive({ textAlign: 'right' })} title="Direita">
                    <AlignRight size={15} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().setTextAlign('justify').run()} active={editor.isActive({ textAlign: 'justify' })} title="Justificar">
                    <AlignJustify size={15} />
                </ToolbarButton>

                <Sep />

                <ToolbarButton onClick={() => editor.chain().focus().toggleBulletList().run()} active={editor.isActive('bulletList')} title="Lista">
                    <List size={15} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().toggleOrderedList().run()} active={editor.isActive('orderedList')} title="Lista numerada">
                    <ListOrdered size={15} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().toggleBlockquote().run()} active={editor.isActive('blockquote')} title="Citação">
                    <Quote size={15} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().setHorizontalRule().run()} title="Linha horizontal">
                    <Minus size={15} />
                </ToolbarButton>

                <Sep />

                {/* Table */}
                <div className="relative">
                    <button type="button" onClick={() => { closeAllDropdowns(); setShowTableMenu(!showTableMenu); }}
                        className="p-1.5 rounded hover:bg-gray-100 text-gray-600" title="Inserir tabela">
                        <TableIcon size={15} />
                    </button>
                    {showTableMenu && (
                        <div className="absolute top-full left-0 mt-1 bg-white rounded-lg shadow-xl border z-50 p-3 w-48">
                            <div className="text-[10px] font-bold text-gray-400 uppercase mb-2">Inserir Tabela</div>
                            <div className="grid grid-cols-5 gap-1">
                                {Array.from({ length: 25 }, (_, i) => {
                                    const r = Math.floor(i / 5) + 1;
                                    const c = (i % 5) + 1;
                                    return (
                                        <button key={i} type="button" onClick={() => insertTable(r, c)}
                                            className="w-6 h-6 border border-gray-300 rounded hover:bg-primary/20 transition-colors text-[8px] text-gray-400"
                                            title={`${r}×${c}`} />
                                    );
                                })}
                            </div>
                            {editor.isActive('table') && (
                                <div className="mt-2 pt-2 border-t space-y-1">
                                    <button type="button" onClick={() => { editor.chain().focus().addColumnAfter().run(); setShowTableMenu(false); }}
                                        className="w-full text-left text-xs px-2 py-1 hover:bg-gray-100 rounded">+ Coluna à direita</button>
                                    <button type="button" onClick={() => { editor.chain().focus().addRowAfter().run(); setShowTableMenu(false); }}
                                        className="w-full text-left text-xs px-2 py-1 hover:bg-gray-100 rounded">+ Linha abaixo</button>
                                    <button type="button" onClick={() => { editor.chain().focus().deleteColumn().run(); setShowTableMenu(false); }}
                                        className="w-full text-left text-xs px-2 py-1 hover:bg-red-50 text-red-600 rounded">Remover coluna</button>
                                    <button type="button" onClick={() => { editor.chain().focus().deleteRow().run(); setShowTableMenu(false); }}
                                        className="w-full text-left text-xs px-2 py-1 hover:bg-red-50 text-red-600 rounded">Remover linha</button>
                                    <button type="button" onClick={() => { editor.chain().focus().deleteTable().run(); setShowTableMenu(false); }}
                                        className="w-full text-left text-xs px-2 py-1 hover:bg-red-50 text-red-600 rounded font-bold">Excluir tabela</button>
                                </div>
                            )}
                        </div>
                    )}
                </div>

                {/* Image */}
                <ToolbarButton onClick={() => imageInputRef.current?.click()} title="Inserir imagem">
                    <ImagePlus size={15} />
                </ToolbarButton>
                <input ref={imageInputRef} type="file" accept="image/*" className="hidden" onChange={handleImageUpload} />

                <Sep />

                <ToolbarButton onClick={() => editor.chain().focus().undo().run()} disabled={!editor.can().undo()} title="Desfazer (Ctrl+Z)">
                    <Undo2 size={15} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().redo().run()} disabled={!editor.can().redo()} title="Refazer (Ctrl+Y)">
                    <Redo2 size={15} />
                </ToolbarButton>

                {showVariables && (
                    <>
                        <Sep />
                        <div className="relative">
                            <button type="button" onClick={() => { closeAllDropdowns(); setShowVariaveis(!showVariaveis); }}
                                className={`flex items-center gap-1 px-2 py-1 rounded text-xs font-bold transition-all ${showVariaveis ? 'bg-amber-100 text-amber-700' : 'bg-amber-50 text-amber-700 hover:bg-amber-100'}`}>
                                <Variable size={13} /> Variável <ChevronDown size={10} />
                            </button>
                            {showVariaveis && (
                                <div className="absolute top-full left-0 mt-1 w-80 bg-white rounded-xl shadow-xl border z-50 max-h-80 overflow-y-auto">
                                    <div className="p-2 border-b bg-gray-50">
                                        <div className="flex gap-1">
                                            <input type="text" value={customVariavel} onChange={e => setCustomVariavel(e.target.value)}
                                                placeholder="variavel_personalizada" onKeyDown={e => e.key === 'Enter' && addCustomVariavel()}
                                                className="flex-1 px-2 py-1 text-xs border border-gray-200 rounded focus:ring-1 focus:ring-amber-300 outline-none" />
                                            <button type="button" onClick={addCustomVariavel} disabled={!customVariavel.trim()}
                                                className="px-2 py-1 bg-amber-600 text-white rounded text-xs font-bold disabled:opacity-40"><Plus size={12} /></button>
                                        </div>
                                    </div>
                                    {VARIAVEIS_PADRAO.map(grupo => (
                                        <div key={grupo.grupo}>
                                            <button type="button" onClick={() => setExpandedGrupo(expandedGrupo === grupo.grupo ? null : grupo.grupo)}
                                                className="w-full flex items-center justify-between px-3 py-2 text-[10px] font-bold text-gray-500 uppercase hover:bg-gray-50 border-b">
                                                <span>{grupo.grupo}</span>
                                                <ChevronDown size={10} className={expandedGrupo === grupo.grupo ? 'rotate-180' : ''} />
                                            </button>
                                            {expandedGrupo === grupo.grupo && grupo.items.map(item => (
                                                <button key={item.variavel} type="button" onClick={() => insertVariavel(item.variavel)}
                                                    className="w-full flex items-center justify-between px-3 py-1.5 text-xs hover:bg-amber-50">
                                                    <span>{item.label}</span>
                                                    <code className="text-[10px] bg-gray-100 text-amber-700 px-1 rounded">{`{{${item.variavel}}}`}</code>
                                                </button>
                                            ))}
                                        </div>
                                    ))}
                                    {variaveisDisponiveis?.map(v => (
                                        <button key={v.variavel} type="button" onClick={() => insertVariavel(v.variavel)}
                                            className="w-full flex items-center justify-between px-3 py-1.5 text-xs hover:bg-amber-50">
                                            <span>{v.label}</span>
                                            <code className="text-[10px] bg-gray-100 text-amber-700 px-1 rounded">{`{{${v.variavel}}}`}</code>
                                        </button>
                                    ))}
                                </div>
                            )}
                        </div>
                    </>
                )}
            </div>

            {/* ═══ MAIN AREA ═══ */}
            <div className="flex flex-1 overflow-hidden">
                {/* Settings Panel (collapsible) */}
                {showSettingsPanel && showPageSettings && (
                    <div className="w-56 border-r bg-gray-50 overflow-y-auto p-3 space-y-3 text-xs">
                        <h4 className="font-bold text-gray-700 uppercase text-[10px] tracking-wide">Tamanho da Página</h4>
                        <select value={pageSettings.pageSize}
                            onChange={e => {
                                const sz = PAGE_SIZES[e.target.value];
                                updatePageSettings({ pageSize: e.target.value, width: sz.width, height: sz.height });
                            }}
                            className="w-full px-2 py-1.5 border rounded text-xs">
                            {Object.entries(PAGE_SIZES).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
                        </select>
                        {pageSettings.pageSize === 'custom' && (
                            <div className="grid grid-cols-2 gap-2">
                                <div>
                                    <label className="text-[10px] text-gray-500">Largura (mm)</label>
                                    <input type="number" value={pageSettings.width} onChange={e => updatePageSettings({ width: Number(e.target.value) })}
                                        className="w-full px-2 py-1 border rounded" />
                                </div>
                                <div>
                                    <label className="text-[10px] text-gray-500">Altura (mm)</label>
                                    <input type="number" value={pageSettings.height} onChange={e => updatePageSettings({ height: Number(e.target.value) })}
                                        className="w-full px-2 py-1 border rounded" />
                                </div>
                            </div>
                        )}

                        <h4 className="font-bold text-gray-700 uppercase text-[10px] tracking-wide pt-2">Margens (mm)</h4>
                        <div className="grid grid-cols-2 gap-2">
                            <div>
                                <label className="text-[10px] text-gray-500">Superior</label>
                                <input type="number" value={pageSettings.marginTop} onChange={e => updatePageSettings({ marginTop: Number(e.target.value) })}
                                    className="w-full px-2 py-1 border rounded" />
                            </div>
                            <div>
                                <label className="text-[10px] text-gray-500">Inferior</label>
                                <input type="number" value={pageSettings.marginBottom} onChange={e => updatePageSettings({ marginBottom: Number(e.target.value) })}
                                    className="w-full px-2 py-1 border rounded" />
                            </div>
                            <div>
                                <label className="text-[10px] text-gray-500">Esquerda</label>
                                <input type="number" value={pageSettings.marginLeft} onChange={e => updatePageSettings({ marginLeft: Number(e.target.value) })}
                                    className="w-full px-2 py-1 border rounded" />
                            </div>
                            <div>
                                <label className="text-[10px] text-gray-500">Direita</label>
                                <input type="number" value={pageSettings.marginRight} onChange={e => updatePageSettings({ marginRight: Number(e.target.value) })}
                                    className="w-full px-2 py-1 border rounded" />
                            </div>
                        </div>

                        <h4 className="font-bold text-gray-700 uppercase text-[10px] tracking-wide pt-2">Cabeçalho</h4>
                        <textarea value={pageSettings.headerHtml} onChange={e => updatePageSettings({ headerHtml: e.target.value })}
                            placeholder="HTML do cabeçalho..."
                            className="w-full px-2 py-1.5 border rounded text-[11px] h-16 resize-y" />

                        <h4 className="font-bold text-gray-700 uppercase text-[10px] tracking-wide pt-2">Rodapé</h4>
                        <textarea value={pageSettings.footerHtml} onChange={e => updatePageSettings({ footerHtml: e.target.value })}
                            placeholder="HTML do rodapé..."
                            className="w-full px-2 py-1.5 border rounded text-[11px] h-16 resize-y" />
                    </div>
                )}

                {/* Editor Area */}
                <div className="flex-1 overflow-auto bg-gray-200">
                    <div className="rich-editor-page">

                        {/* CSS for Word-like fidelity */}
                        <style>{`
                            .rich-editor-page {
                                background: #fff;
                                min-height: 100%;
                            }
                            .rich-editor-page .ProseMirror {
                                outline: none !important;
                                font-family: Calibri, Arial, sans-serif !important;
                                font-size: 11pt !important;
                                line-height: 1.15 !important;
                                color: #000 !important;
                                word-wrap: break-word;
                                overflow-wrap: break-word;
                                padding: ${pageSettings.marginTop}mm ${pageSettings.marginRight}mm ${pageSettings.marginBottom}mm ${pageSettings.marginLeft}mm !important;
                                min-height: 500px;
                            }
                            .rich-editor-page .ProseMirror > * {
                                max-width: 100% !important;
                            }
                            .rich-editor-page .ProseMirror h1 {
                                font-size: 18pt !important;
                                font-weight: bold !important;
                                margin: 12pt 0 6pt 0 !important;
                                line-height: 1.2 !important;
                            }
                            .rich-editor-page .ProseMirror h2 {
                                font-size: 14pt !important;
                                font-weight: bold !important;
                                margin: 10pt 0 4pt 0 !important;
                                line-height: 1.2 !important;
                            }
                            .rich-editor-page .ProseMirror h3 {
                                font-size: 12pt !important;
                                font-weight: bold !important;
                                margin: 8pt 0 4pt 0 !important;
                                line-height: 1.2 !important;
                            }
                            .rich-editor-page .ProseMirror p {
                                margin: 0 !important;
                                line-height: 1.15 !important;
                                min-height: 1em;
                            }
                            .rich-editor-page .ProseMirror ul {
                                list-style-type: disc !important;
                                padding-left: 24pt !important;
                                margin: 3pt 0 !important;
                            }
                            .rich-editor-page .ProseMirror ol {
                                list-style-type: decimal !important;
                                padding-left: 24pt !important;
                                margin: 3pt 0 !important;
                            }
                            .rich-editor-page .ProseMirror li { margin-bottom: 1pt !important; }
                            .rich-editor-page .ProseMirror li p { margin: 0 !important; }
                            .rich-editor-page .ProseMirror blockquote {
                                border-left: 3px solid #999 !important;
                                padding-left: 12pt !important;
                                margin: 6pt 0 !important;
                                color: #333 !important;
                            }
                            .rich-editor-page .ProseMirror hr {
                                border: none !important;
                                border-top: 1px solid #000 !important;
                                margin: 8pt 0 !important;
                            }
                            .rich-editor-page .ProseMirror table {
                                border-collapse: collapse !important;
                                width: 100% !important;
                                margin: 4pt 0 !important;
                                table-layout: auto !important;
                            }
                            .rich-editor-page .ProseMirror td,
                            .rich-editor-page .ProseMirror th {
                                border: 1px solid #000 !important;
                                padding: 2pt 5pt !important;
                                vertical-align: top !important;
                                font-size: 11pt !important;
                                line-height: 1.15 !important;
                            }
                            .rich-editor-page .ProseMirror th {
                                background-color: #f0f0f0 !important;
                                font-weight: bold !important;
                            }
                            .rich-editor-page .ProseMirror td p,
                            .rich-editor-page .ProseMirror th p {
                                margin: 0 !important;
                                line-height: 1.15 !important;
                            }
                            .rich-editor-page .ProseMirror img {
                                max-width: 100% !important;
                                height: auto !important;
                            }
                            .rich-editor-page .ProseMirror img.ProseMirror-selectednode {
                                outline: 2px solid #4f46e5 !important;
                            }
                            .rich-editor-page .ProseMirror .is-editor-empty:first-child::before {
                                color: #aaa; content: attr(data-placeholder);
                                float: left; height: 0; pointer-events: none;
                            }
                            .rich-editor-page .ProseMirror .selectedCell { background-color: #d4e3fc !important; }
                            .rich-editor-page .ProseMirror .column-resize-handle {
                                position: absolute; right: -2px; top: 0; bottom: 0;
                                width: 4px; background-color: #4f46e5; cursor: col-resize;
                            }
                            .rich-editor-page .ProseMirror strong,
                            .rich-editor-page .ProseMirror b { font-weight: bold !important; }
                        `}</style>

                        <EditorContent editor={editor} />
                    </div>
                </div>
            </div>

            {/* Footer status */}
            <div className="flex items-center justify-between px-3 py-1 bg-gray-50 border-t text-[10px] text-gray-400">
                <span>{PAGE_SIZES[pageSettings.pageSize]?.label || `${pageSettings.width}×${pageSettings.height}mm`} · Margens: {pageSettings.marginTop}/{pageSettings.marginRight}/{pageSettings.marginBottom}/{pageSettings.marginLeft}mm</span>
                <span>{editor.getText().length} caracteres</span>
            </div>
        </div>
    );
};

export default RichTextEditor;
