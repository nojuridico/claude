
import React, { useState, useRef, useEffect } from 'react';
import { Upload, FileText, Save, Variable, Trash2, Plus, Code, ChevronLeft, Loader2, FileDown, RefreshCw, Bold, Italic, Type, Table, List, AlignLeft, AlignCenter, AlignRight, AlignJustify, Image as ImageIcon, X, CheckCircle2 } from 'lucide-react';
import { Template, FieldType, TemplateField } from '../types';
import mammoth from 'mammoth';
import * as XLSX from 'xlsx';

interface TemplatesProps {
  templates: Template[];
  onSave: (template: Template) => void;
}

const Templates: React.FC<TemplatesProps> = ({ templates, onSave }) => {
  const [activeStep, setActiveStep] = useState<'list' | 'editor'>('list');
  const [editingTemplate, setEditingTemplate] = useState<Partial<Template> | null>(null);
  const [detectedVariables, setDetectedVariables] = useState<string[]>([]);
  const [isProcessingFile, setIsProcessingFile] = useState(false);
  const fileInputRef = useRef<HTMLInputElement>(null);
  const bgInputRef = useRef<HTMLInputElement>(null);
  const editorRef = useRef<HTMLDivElement>(null);

  const extractVariables = (text: string) => {
    if (!text) return [];
    const regex = /\{\{\s*([^}]+?)\s*\}\}/g;
    const vars: string[] = [];
    let match;
    const cleanText = text.replace(/[\u200B-\u200D\uFEFF]/g, '');
    while ((match = regex.exec(cleanText)) !== null) {
      if (match[1]) {
        const varName = match[1].trim();
        if (varName && !vars.includes(varName)) vars.push(varName);
      }
    }
    return vars;
  };

  const handleExportExcel = () => {
    if (templates.length === 0) return;
    const dataToExport = templates.map(t => ({
      Nome: t.name,
      Categoria: t.category,
      Versão: t.version,
      Status: t.status.toUpperCase(),
      "Campos Detectados": t.fields.length,
      Criado: t.createdAt
    }));

    const worksheet = XLSX.utils.json_to_sheet(dataToExport);
    const workbook = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(workbook, worksheet, "Modelos");
    XLSX.writeFile(workbook, "Modelos_de_Documentos.xlsx");
  };

  const handleCreateNew = () => {
    setEditingTemplate({
      id: Date.now().toString(),
      name: '',
      category: 'Contrato',
      version: '1.0',
      status: 'ativo',
      contentTemplate: '',
      fields: [],
      createdAt: new Date().toLocaleDateString('pt-BR')
    });
    setDetectedVariables([]);
    setActiveStep('editor');
  };

  const handleFileUpload = async (event: React.ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0];
    if (!file) return;
    setIsProcessingFile(true);
    try {
      const arrayBuffer = await file.arrayBuffer();
      const base64 = btoa(new Uint8Array(arrayBuffer).reduce((data, byte) => data + String.fromCharCode(byte), ''));
      const textResult = await mammoth.extractRawText({ arrayBuffer });
      const vars = extractVariables(textResult.value);
      setDetectedVariables(vars);
      const htmlResult = await mammoth.convertToHtml({ arrayBuffer });
      const html = htmlResult.value;
      const newFields: TemplateField[] = vars.map(v => ({
        id: Math.random().toString(36).substr(2, 9),
        template_id: editingTemplate?.id || '',
        variableName: v,
        label: v.replace(/_/g, ' ').toUpperCase(),
        type: FieldType.TEXT,
        required: true
      }));
      setEditingTemplate(prev => ({ ...prev, contentTemplate: html, docxBuffer: base64, name: prev?.name || file.name.replace('.docx', ''), fields: newFields }));
      if (editorRef.current) editorRef.current.innerHTML = html;
    } catch (error) {
      alert("Erro ao ler arquivo Word.");
    } finally {
      setIsProcessingFile(false);
    }
  };

  const handleSave = () => {
    if (!editingTemplate?.name) return alert("Dê um nome ao modelo.");
    const finalContent = editorRef.current?.innerHTML || editingTemplate.contentTemplate || '';
    onSave({ ...editingTemplate, contentTemplate: finalContent } as Template);
    setActiveStep('list');
  };

  useEffect(() => {
    if (activeStep === 'editor' && editorRef.current && editingTemplate?.contentTemplate) {
      editorRef.current.innerHTML = editingTemplate.contentTemplate;
    }
  }, [activeStep]);

  return (
    <div className="space-y-8 animate-fadeIn">
      {/* CABEÇALHO PADRONIZADO */}
      <div className="flex flex-col lg:flex-row justify-between items-start lg:items-center gap-6">
        <div className="flex items-center gap-4">
          <div className="p-4 bg-primary/10 rounded-2xl text-primary shadow-sm">
            <FileText size={32} />
          </div>
          <div>
            <h2 className="text-2xl font-black text-gray-800 uppercase tracking-tighter">Modelos de Documentos</h2>
            <p className="text-gray-400 font-medium text-sm">Crie e gerencie os padrões para automação.</p>
          </div>
        </div>
        <div className="flex gap-3 overflow-x-auto w-full lg:w-auto">
          {activeStep === 'list' && (
            <>
              <button onClick={handleExportExcel} className="bg-white text-primary border-2 border-primary/10 px-6 py-4 rounded-2xl font-black text-[10px] uppercase tracking-widest flex items-center gap-2 hover:bg-primary/5 transition-all shadow-sm">
                <FileDown size={18} /> Exportar
              </button>
              <button onClick={handleCreateNew} className="bg-primary text-white px-8 py-4 rounded-2xl font-black text-xs uppercase tracking-widest flex items-center gap-2 hover:bg-blue-800 transition-all shadow-xl whitespace-nowrap">
                <Plus size={18} /> Novo Modelo
              </button>
            </>
          )}
        </div>
      </div>

      {activeStep === 'list' && (
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-8">
          {templates.map(template => (
            <div key={template.id} className="bg-white p-8 rounded-[2rem] border border-gray-100 shadow-xl hover:shadow-2xl transition-all group overflow-hidden">
              <div className="flex justify-between items-start mb-6">
                <div className="bg-blue-50 p-4 rounded-2xl text-primary group-hover:scale-110 transition-transform"><FileText size={28} /></div>
              </div>
              <h3 className="text-xl font-black text-gray-800 mb-2 tracking-tight">{template.name}</h3>
              <p className="text-[10px] text-gray-400 font-black mb-8 uppercase tracking-widest">{template.category} • {template.fields.length} campos</p>
              <button onClick={() => { setEditingTemplate(template); setDetectedVariables(extractVariables(template.contentTemplate || "")); setActiveStep('editor'); }} className="w-full py-4 text-primary font-black text-[10px] uppercase tracking-widest border-2 border-primary/10 rounded-2xl hover:bg-primary hover:text-white transition-all shadow-sm">Editar Modelo</button>
            </div>
          ))}
          {templates.length === 0 && (
            <div className="col-span-full py-24 text-center text-gray-400 border-2 border-dashed border-gray-100 rounded-[2.5rem] bg-white">
              <FileText size={64} className="mx-auto mb-6 opacity-5" />
              <p className="text-[10px] font-black uppercase tracking-widest">Nenhum modelo cadastrado.</p>
            </div>
          )}
        </div>
      )}
      
      {activeStep === 'editor' && (
        <div className="bg-white rounded-[2.5rem] border border-gray-100 shadow-2xl overflow-hidden animate-fadeIn flex flex-col min-h-[700px]">
           {/* Editor logic here - same as before but integrated in standard UI */}
           <div className="p-8 border-b flex justify-between items-center bg-gray-50/50">
             <button onClick={() => setActiveStep('list')} className="text-[10px] font-black uppercase text-gray-400 flex items-center gap-2 hover:text-primary transition-all"><ChevronLeft size={16} /> Voltar para Lista</button>
             <div className="flex gap-4">
               <button onClick={handleSave} className="bg-primary text-white px-8 py-3 rounded-xl font-black text-[10px] uppercase tracking-widest shadow-lg hover:bg-blue-800 transition-all flex items-center gap-2"><Save size={18} /> Salvar Modelo</button>
             </div>
           </div>
           <div className="p-8 flex-1 flex flex-col">
             <div className="grid grid-cols-1 md:grid-cols-2 gap-8 mb-8">
               <input 
                type="text" placeholder="Nome do Modelo" 
                className="w-full p-4 bg-gray-50 border-2 border-transparent focus:border-primary focus:bg-white rounded-xl outline-none font-bold text-gray-700" 
                value={editingTemplate?.name} onChange={e => setEditingTemplate({...editingTemplate, name: e.target.value})}
               />
               <button onClick={() => fileInputRef.current?.click()} className="flex items-center justify-center gap-3 p-4 bg-blue-50 text-primary border-2 border-primary/10 border-dashed rounded-xl font-black text-[10px] uppercase hover:bg-blue-100 transition-all">
                 {isProcessingFile ? <Loader2 className="animate-spin" size={18} /> : <Upload size={18} />} Importar Word (.docx)
               </button>
               <input type="file" ref={fileInputRef} className="hidden" accept=".docx" onChange={handleFileUpload} />
             </div>
             <div ref={editorRef} contentEditable className="flex-1 p-12 border border-gray-100 rounded-3xl outline-none bg-white shadow-inner overflow-y-auto min-h-[400px]" style={{ fontFamily: 'Calibri, sans-serif' }}></div>
           </div>
        </div>
      )}
    </div>
  );
};

export default Templates;
