import React, { useState, useCallback } from 'react';
import { useEditor, EditorContent } from '@tiptap/react';
import StarterKit from '@tiptap/starter-kit';
import Underline from '@tiptap/extension-underline';
import TextAlign from '@tiptap/extension-text-align';
import Placeholder from '@tiptap/extension-placeholder';
import {
    Bold, Italic, Underline as UnderlineIcon, Strikethrough,
    AlignLeft, AlignCenter, AlignRight, AlignJustify,
    List, ListOrdered, Undo2, Redo2, Code, Minus, Quote,
    Variable, ChevronDown, Plus, Type, Heading1, Heading2, Heading3, Pilcrow
} from 'lucide-react';

interface Props {
    content: string;
    onChange: (html: string) => void;
    variaveisDisponiveis?: { variavel: string; label: string; grupo?: string }[];
    placeholder?: string;
}

const camposParteBase: { suffix: string; label: string }[] = [
    { suffix: 'nome', label: 'Nome' },
    { suffix: 'documento', label: 'CPF/CNPJ' },
    { suffix: 'email', label: 'E-mail' },
    { suffix: 'telefone', label: 'Telefone' },
    { suffix: 'logradouro', label: 'Logradouro' },
    { suffix: 'numero', label: 'Número' },
    { suffix: 'bairro', label: 'Bairro' },
    { suffix: 'cidade', label: 'Cidade' },
    { suffix: 'uf', label: 'UF' },
    { suffix: 'cep', label: 'CEP' },
    { suffix: 'representante_legal_nome', label: 'Representante Legal' },
    { suffix: 'documento_representante_legal', label: 'Doc. Representante' },
    { suffix: 'estado_civil', label: 'Estado Civil' },
    { suffix: 'regime_casamento', label: 'Regime de Casamento' },
    { suffix: 'profissao', label: 'Profissão' },
    { suffix: 'nacionalidade', label: 'Nacionalidade' },
];

const camposConjugeBase: { suffix: string; label: string }[] = [
    { suffix: 'conjuge_nome', label: 'Nome' },
    { suffix: 'conjuge_documento', label: 'CPF' },
    { suffix: 'conjuge_email', label: 'E-mail' },
    { suffix: 'conjuge_telefone', label: 'Telefone' },
    { suffix: 'conjuge_nacionalidade', label: 'Nacionalidade' },
    { suffix: 'conjuge_profissao', label: 'Profissão' },
    { suffix: 'conjuge_cep', label: 'CEP' },
    { suffix: 'conjuge_logradouro', label: 'Logradouro' },
    { suffix: 'conjuge_numero', label: 'Número' },
    { suffix: 'conjuge_complemento', label: 'Complemento' },
    { suffix: 'conjuge_bairro', label: 'Bairro' },
    { suffix: 'conjuge_cidade', label: 'Cidade' },
    { suffix: 'conjuge_uf', label: 'UF' },
];

const VARIAVEIS_PADRAO = [
    ...Array.from({ length: 15 }, (_, idx) => {
        const i = idx + 1;
        return [
            {
                grupo: `Parte ${i}`,
                items: camposParteBase.map(c => ({
                    variavel: `PARTE_${i}_${c.suffix}`,
                    label: c.label,
                })),
            },
            {
                grupo: `Parte ${i} - Cônjuge`,
                items: camposConjugeBase.map(c => ({
                    variavel: `PARTE_${i}_${c.suffix}`,
                    label: c.label,
                })),
            },
        ];
    }).flat(),
    { grupo: 'Campos Avulsos', items: [
        { variavel: 'data_documento', label: 'Data do Documento' },
        { variavel: 'valor_contrato', label: 'Valor do Contrato' },
        { variavel: 'vigencia', label: 'Vigência' },
        { variavel: 'objeto', label: 'Objeto do Contrato' },
        { variavel: 'foro', label: 'Foro' },
    ]},
    { grupo: 'Bloco Condicional', items: [
        { variavel: 'se_inicio', label: 'Início do bloco (se_inicio)' },
        { variavel: 'se_fim', label: 'Fim do bloco (se_fim)' },
    ]},
];

const TemplateEditor: React.FC<Props> = ({ content, onChange, variaveisDisponiveis, placeholder }) => {
    const [showVariaveis, setShowVariaveis] = useState(false);
    const [expandedGrupo, setExpandedGrupo] = useState<string | null>(null);
    const [customVariavel, setCustomVariavel] = useState('');

    const editor = useEditor({
        extensions: [
            StarterKit.configure({
                heading: { levels: [1, 2, 3] },
            }),
            Underline,
            TextAlign.configure({ types: ['heading', 'paragraph'] }),
            Placeholder.configure({
                placeholder: placeholder || 'Comece a escrever seu modelo aqui...\n\nUse {{variável}} para inserir campos dinâmicos.',
            }),
        ],
        content: content || '',
        onUpdate: ({ editor }) => {
            onChange(editor.getHTML());
        },
        editorProps: {
            attributes: {
                class: 'prose prose-sm max-w-none focus:outline-none min-h-[400px] px-8 py-6',
            },
        },
    });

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

    if (!editor) return null;

    const ToolbarButton = ({ onClick, active, disabled, children, title }: {
        onClick: () => void; active?: boolean; disabled?: boolean; children: React.ReactNode; title?: string;
    }) => (
        <button type="button" onClick={onClick} disabled={disabled} title={title}
            className={`p-1.5 rounded-lg transition-all ${active ? 'bg-primary/10 text-primary' : 'text-gray-500 hover:bg-gray-100 hover:text-gray-700'} ${disabled ? 'opacity-30 cursor-not-allowed' : ''}`}>
            {children}
        </button>
    );

    const Separator = () => <div className="w-px h-6 bg-gray-200 mx-1" />;

    return (
        <div className="border border-gray-200 rounded-xl overflow-hidden bg-white">
            {/* Toolbar */}
            <div className="flex flex-wrap items-center gap-0.5 px-3 py-2 bg-gray-50 border-b border-gray-200">
                {/* Text style */}
                <ToolbarButton onClick={() => editor.chain().focus().toggleBold().run()} active={editor.isActive('bold')} title="Negrito">
                    <Bold size={16} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().toggleItalic().run()} active={editor.isActive('italic')} title="Itálico">
                    <Italic size={16} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().toggleUnderline().run()} active={editor.isActive('underline')} title="Sublinhado">
                    <UnderlineIcon size={16} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().toggleStrike().run()} active={editor.isActive('strike')} title="Tachado">
                    <Strikethrough size={16} />
                </ToolbarButton>

                <Separator />

                {/* Headings */}
                <ToolbarButton onClick={() => editor.chain().focus().setParagraph().run()} active={editor.isActive('paragraph')} title="Parágrafo">
                    <Pilcrow size={16} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().toggleHeading({ level: 1 }).run()} active={editor.isActive('heading', { level: 1 })} title="Título 1">
                    <Heading1 size={16} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().toggleHeading({ level: 2 }).run()} active={editor.isActive('heading', { level: 2 })} title="Título 2">
                    <Heading2 size={16} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().toggleHeading({ level: 3 }).run()} active={editor.isActive('heading', { level: 3 })} title="Título 3">
                    <Heading3 size={16} />
                </ToolbarButton>

                <Separator />

                {/* Alignment */}
                <ToolbarButton onClick={() => editor.chain().focus().setTextAlign('left').run()} active={editor.isActive({ textAlign: 'left' })} title="Alinhar à esquerda">
                    <AlignLeft size={16} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().setTextAlign('center').run()} active={editor.isActive({ textAlign: 'center' })} title="Centralizar">
                    <AlignCenter size={16} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().setTextAlign('right').run()} active={editor.isActive({ textAlign: 'right' })} title="Alinhar à direita">
                    <AlignRight size={16} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().setTextAlign('justify').run()} active={editor.isActive({ textAlign: 'justify' })} title="Justificar">
                    <AlignJustify size={16} />
                </ToolbarButton>

                <Separator />

                {/* Lists */}
                <ToolbarButton onClick={() => editor.chain().focus().toggleBulletList().run()} active={editor.isActive('bulletList')} title="Lista">
                    <List size={16} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().toggleOrderedList().run()} active={editor.isActive('orderedList')} title="Lista numerada">
                    <ListOrdered size={16} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().toggleBlockquote().run()} active={editor.isActive('blockquote')} title="Citação">
                    <Quote size={16} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().setHorizontalRule().run()} title="Linha horizontal">
                    <Minus size={16} />
                </ToolbarButton>

                <Separator />

                {/* Undo/Redo */}
                <ToolbarButton onClick={() => editor.chain().focus().undo().run()} disabled={!editor.can().undo()} title="Desfazer">
                    <Undo2 size={16} />
                </ToolbarButton>
                <ToolbarButton onClick={() => editor.chain().focus().redo().run()} disabled={!editor.can().redo()} title="Refazer">
                    <Redo2 size={16} />
                </ToolbarButton>

                <Separator />

                {/* Insert Variable */}
                <div className="relative">
                    <button type="button" onClick={() => setShowVariaveis(!showVariaveis)}
                        className={`flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-bold transition-all ${showVariaveis ? 'bg-amber-100 text-amber-700 ring-2 ring-amber-300' : 'bg-amber-50 text-amber-700 hover:bg-amber-100'}`}>
                        <Variable size={14} />
                        Inserir Variável
                        <ChevronDown size={12} className={`transition-transform ${showVariaveis ? 'rotate-180' : ''}`} />
                    </button>

                    {showVariaveis && (
                        <div className="absolute top-full left-0 mt-1 w-80 bg-white rounded-xl shadow-xl border border-gray-200 z-50 max-h-96 overflow-y-auto">
                            {/* Custom variable input */}
                            <div className="p-3 border-b bg-gray-50">
                                <label className="block text-xs font-bold text-gray-600 mb-1.5">Variável personalizada</label>
                                <div className="flex gap-2">
                                    <input type="text" value={customVariavel} onChange={e => setCustomVariavel(e.target.value)}
                                        placeholder="nome_da_variavel"
                                        onKeyDown={e => e.key === 'Enter' && addCustomVariavel()}
                                        className="flex-1 px-3 py-1.5 text-sm border border-gray-200 rounded-lg focus:ring-2 focus:ring-amber-200 focus:border-amber-400 outline-none" />
                                    <button type="button" onClick={addCustomVariavel} disabled={!customVariavel.trim()}
                                        className="px-3 py-1.5 bg-amber-600 text-white rounded-lg text-xs font-bold hover:bg-amber-700 disabled:opacity-40">
                                        <Plus size={14} />
                                    </button>
                                </div>
                            </div>

                            {/* Predefined variables */}
                            {VARIAVEIS_PADRAO.map((grupo) => (
                                <div key={grupo.grupo}>
                                    <button type="button" onClick={() => setExpandedGrupo(expandedGrupo === grupo.grupo ? null : grupo.grupo)}
                                        className="w-full flex items-center justify-between px-4 py-2.5 text-xs font-bold text-gray-600 uppercase tracking-wide hover:bg-gray-50 border-b">
                                        <span>{grupo.grupo}</span>
                                        <ChevronDown size={12} className={`transition-transform ${expandedGrupo === grupo.grupo ? 'rotate-180' : ''}`} />
                                    </button>
                                    {expandedGrupo === grupo.grupo && (
                                        <div className="py-1">
                                            {grupo.items.map((item) => (
                                                <button key={item.variavel} type="button" onClick={() => insertVariavel(item.variavel)}
                                                    className="w-full flex items-center justify-between px-4 py-2 text-sm hover:bg-amber-50 transition-colors">
                                                    <span className="text-gray-700">{item.label}</span>
                                                    <code className="text-xs bg-gray-100 text-amber-700 px-2 py-0.5 rounded font-mono">{`{{${item.variavel}}}`}</code>
                                                </button>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            ))}

                            {/* Extra custom variables from props */}
                            {variaveisDisponiveis && variaveisDisponiveis.length > 0 && (
                                <div>
                                    <div className="px-4 py-2.5 text-xs font-bold text-gray-600 uppercase tracking-wide border-b border-t">
                                        Variáveis do Modelo
                                    </div>
                                    <div className="py-1">
                                        {variaveisDisponiveis.map((v) => (
                                            <button key={v.variavel} type="button" onClick={() => insertVariavel(v.variavel)}
                                                className="w-full flex items-center justify-between px-4 py-2 text-sm hover:bg-amber-50 transition-colors">
                                                <span className="text-gray-700">{v.label}</span>
                                                <code className="text-xs bg-gray-100 text-amber-700 px-2 py-0.5 rounded font-mono">{`{{${v.variavel}}}`}</code>
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            )}
                        </div>
                    )}
                </div>
            </div>

            {/* Editor Content */}
            <div className="relative">
                {/* Close variable dropdown on click outside */}
                {showVariaveis && <div className="fixed inset-0 z-40" onClick={() => setShowVariaveis(false)} />}

                <EditorContent editor={editor} className="[&_.ProseMirror]:min-h-[400px] [&_.ProseMirror]:px-8 [&_.ProseMirror]:py-6 [&_.ProseMirror]:outline-none
                    [&_.ProseMirror_h1]:text-2xl [&_.ProseMirror_h1]:font-bold [&_.ProseMirror_h1]:mb-4
                    [&_.ProseMirror_h2]:text-xl [&_.ProseMirror_h2]:font-bold [&_.ProseMirror_h2]:mb-3
                    [&_.ProseMirror_h3]:text-lg [&_.ProseMirror_h3]:font-semibold [&_.ProseMirror_h3]:mb-2
                    [&_.ProseMirror_p]:mb-2 [&_.ProseMirror_p]:leading-relaxed
                    [&_.ProseMirror_ul]:list-disc [&_.ProseMirror_ul]:pl-6 [&_.ProseMirror_ul]:mb-3
                    [&_.ProseMirror_ol]:list-decimal [&_.ProseMirror_ol]:pl-6 [&_.ProseMirror_ol]:mb-3
                    [&_.ProseMirror_li]:mb-1
                    [&_.ProseMirror_blockquote]:border-l-4 [&_.ProseMirror_blockquote]:border-gray-300 [&_.ProseMirror_blockquote]:pl-4 [&_.ProseMirror_blockquote]:italic [&_.ProseMirror_blockquote]:text-gray-600
                    [&_.ProseMirror_hr]:my-4 [&_.ProseMirror_hr]:border-gray-200
                    [&_.ProseMirror_.is-editor-empty:first-child::before]:text-gray-400 [&_.ProseMirror_.is-editor-empty:first-child::before]:content-[attr(data-placeholder)] [&_.ProseMirror_.is-editor-empty:first-child::before]:float-left [&_.ProseMirror_.is-editor-empty:first-child::before]:h-0 [&_.ProseMirror_.is-editor-empty:first-child::before]:pointer-events-none" />
            </div>

            {/* Footer info */}
            <div className="flex items-center justify-between px-4 py-2 bg-gray-50 border-t text-xs text-gray-400">
                <span>Use <code className="bg-gray-200 px-1 rounded">{'{{variavel}}'}</code> para campos dinâmicos</span>
                <span>{editor.storage.characterCount?.characters?.() || 0} caracteres</span>
            </div>
        </div>
    );
};

export default TemplateEditor;
