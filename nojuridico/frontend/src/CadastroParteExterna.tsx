import React, { useState, useEffect, useRef } from 'react';
import Select from 'react-select';
import { toast } from 'sonner';
import {
    Users, Building2, User, MapPin, FileText, Upload,
    Loader2, CheckCircle, AlertTriangle, Clock, Shield, Search, Scale, Heart, Mail
} from 'lucide-react';
import { Button } from './components/ui/button';
import { Input } from './components/ui/input';
import { Label } from './components/ui/label';

const API_URL = (import.meta as any).env?.VITE_API_URL || 'http://localhost:8000/api';

const CadastroParteExterna: React.FC = () => {
    const token = window.location.pathname.split('/cadastro-parte/')[1] || '';

    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [submitted, setSubmitted] = useState(false);
    const [emailAvisoEnviado, setEmailAvisoEnviado] = useState(false);
    const [error, setError] = useState('');
    const [empresaNome, setEmpresaNome] = useState('');
    const [empresaLogo, setEmpresaLogo] = useState<string | null>(null);
    const [empresaCorPrimaria, setEmpresaCorPrimaria] = useState<string | null>(null);
    const [empresaCorSecundaria, setEmpresaCorSecundaria] = useState<string | null>(null);
    const [tokenExpiraEm, setTokenExpiraEm] = useState('');
    const [activeTab, setActiveTab] = useState<'dados' | 'endereco' | 'representante' | 'conjuge' | 'documentos' | 'revisao'>('dados');
    const [visitedTabs, setVisitedTabs] = useState<Set<string>>(new Set(['dados']));

    const [buscandoCep, setBuscandoCep] = useState(false);
    const [buscandoCnpj, setBuscandoCnpj] = useState(false);

    const [formTipo, setFormTipo] = useState<'pf' | 'pj'>('pf');
    const [formDocumento, setFormDocumento] = useState('');
    const [formNomeFantasia, setFormNomeFantasia] = useState('');
    const [formRazaoSocial, setFormRazaoSocial] = useState('');
    const [formEmail, setFormEmail] = useState('');
    const [formTelefone, setFormTelefone] = useState('');
    const [formCep, setFormCep] = useState('');
    const [formLogradouro, setFormLogradouro] = useState('');
    const [formNumero, setFormNumero] = useState('');
    const [formBairro, setFormBairro] = useState('');
    const [formCidade, setFormCidade] = useState('');
    const [formUf, setFormUf] = useState('');
    const [formComplemento, setFormComplemento] = useState('');
    const [formRepresentanteNome, setFormRepresentanteNome] = useState('');
    const [formDocumentoRepresentante, setFormDocumentoRepresentante] = useState('');
    const [formEmailRepresentante, setFormEmailRepresentante] = useState('');
    const [formTelefoneRepresentante, setFormTelefoneRepresentante] = useState('');
    // Para PF, o representante legal é opcional e fica escondido atrás desse toggle
    const [formPossuiRepresentante, setFormPossuiRepresentante] = useState(false);

    // Estado civil / Cônjuge (PF)
    const [formEstadoCivil, setFormEstadoCivil] = useState('');
    const [formRegimeCasamento, setFormRegimeCasamento] = useState('');
    const [formProfissao, setFormProfissao] = useState('');
    const [formNacionalidade, setFormNacionalidade] = useState('');
    const [formConjuge, setFormConjuge] = useState(false);
    const [formConjugeNome, setFormConjugeNome] = useState('');
    const [formConjugeDocumento, setFormConjugeDocumento] = useState('');
    const [formConjugeTelefone, setFormConjugeTelefone] = useState('');
    const [formConjugeEmail, setFormConjugeEmail] = useState('');
    const [formConjugeNacionalidade, setFormConjugeNacionalidade] = useState('');
    const [formConjugeProfissao, setFormConjugeProfissao] = useState('');
    const [formConjugeEnderecoDiferente, setFormConjugeEnderecoDiferente] = useState(false);
    const [formConjugeCep, setFormConjugeCep] = useState('');
    const [formConjugeLogradouro, setFormConjugeLogradouro] = useState('');
    const [formConjugeNumero, setFormConjugeNumero] = useState('');
    const [formConjugeComplemento, setFormConjugeComplemento] = useState('');
    const [formConjugeBairro, setFormConjugeBairro] = useState('');
    const [formConjugeCidade, setFormConjugeCidade] = useState('');
    const [formConjugeUf, setFormConjugeUf] = useState('');
    const [buscandoCepConjuge, setBuscandoCepConjuge] = useState(false);

    const ESTADOS_CIVIS = [
        'Solteiro(a)',
        'Convivente em união estável',
        'Casado(a)',
        'Divorciado(a)',
        'Separado(a) judicialmente',
        'Viúvo(a)',
    ];
    const REGIMES_CASAMENTO = [
        'Comunhão parcial de bens',
        'Comunhão universal de bens',
        'Separação total de bens',
        'Separação obrigatória de bens',
        'Participação final nos aquestos',
    ];
    const estadoCivilCasado = formEstadoCivil.toLowerCase() === 'casado(a)';

    const [docRgCnh, setDocRgCnh] = useState(false);
    const [docCartaoCnpj, setDocCartaoCnpj] = useState(false);
    const [docContratoSocial, setDocContratoSocial] = useState(false);
    const [docRepresentante, setDocRepresentante] = useState(false);
    const [uploadingDoc, setUploadingDoc] = useState<string | null>(null);

    const fileInputRef = useRef<HTMLInputElement>(null);
    const [currentUploadField, setCurrentUploadField] = useState('');

    const formatCpf = (value: string) => {
        const n = value.replace(/\D/g, '').slice(0, 11);
        return n.replace(/(\d{3})(\d)/, '$1.$2').replace(/(\d{3})(\d)/, '$1.$2').replace(/(\d{3})(\d{1,2})$/, '$1-$2');
    };
    const formatCnpj = (value: string) => {
        const n = value.replace(/\D/g, '').slice(0, 14);
        return n.replace(/(\d{2})(\d)/, '$1.$2').replace(/(\d{3})(\d)/, '$1.$2').replace(/(\d{3})(\d)/, '$1/$2').replace(/(\d{4})(\d{1,2})$/, '$1-$2');
    };
    const formatCep = (value: string) => {
        const n = value.replace(/\D/g, '').slice(0, 8);
        return n.replace(/(\d{5})(\d)/, '$1-$2');
    };
    const formatTelefone = (value: string) => {
        const n = value.replace(/\D/g, '').slice(0, 11);
        if (n.length <= 10) return n.replace(/(\d{2})(\d)/, '($1) $2').replace(/(\d{4})(\d)/, '$1-$2');
        return n.replace(/(\d{2})(\d)/, '($1) $2').replace(/(\d{5})(\d)/, '$1-$2');
    };
    const formatDocumento = (value: string, tipo: string) => tipo === 'pf' ? formatCpf(value) : formatCnpj(value);

    useEffect(() => {
        if (!token) { setError('Link inválido.'); setLoading(false); return; }
        carregarDados();
    }, []);

    const carregarDados = async () => {
        try {
            const res = await fetch(`${API_URL}/cadastro-parte/${token}`);
            if (res.status === 410) { setError('Este link expirou. Solicite um novo link ao escritório.'); setLoading(false); return; }
            if (!res.ok) { setError('Link inválido ou expirado.'); setLoading(false); return; }
            const data = await res.json();
            setEmpresaNome(data.empresa_nome);
            setEmpresaLogo(data.empresa_logo || null);
            setEmpresaCorPrimaria(data.empresa_cor_primaria || null);
            setEmpresaCorSecundaria(data.empresa_cor_secundaria || null);
            setTokenExpiraEm(data.token_expira_em);
            const p = data.parte;
            setFormTipo(p.tipo || 'pf');
            if (p.documento) setFormDocumento(p.tipo === 'pf' ? formatCpf(p.documento) : formatCnpj(p.documento));
            setFormNomeFantasia(p.nome_fantasia || '');
            setFormRazaoSocial(p.razao_social || '');
            setFormEmail(p.email || '');
            setFormTelefone(p.telefone ? formatTelefone(p.telefone) : '');
            setFormCep(p.cep ? formatCep(p.cep) : '');
            setFormLogradouro(p.logradouro || '');
            setFormNumero(p.numero || '');
            setFormBairro(p.bairro || '');
            setFormCidade(p.cidade || '');
            setFormUf(p.uf || '');
            setFormComplemento(p.complemento || '');
            setFormRepresentanteNome(p.representante_legal_nome || '');
            setFormDocumentoRepresentante(p.documento_representante_legal ? formatCpf(p.documento_representante_legal) : '');
            setFormEmailRepresentante(p.email_representante || '');
            setFormTelefoneRepresentante(p.telefone_representante ? formatTelefone(p.telefone_representante) : '');
            setFormPossuiRepresentante(p.tipo === 'pj' ? true : !!(p.representante_legal_nome || p.documento_representante_legal));
            setDocRgCnh(!!p.documento_rg_cnh);
            setDocCartaoCnpj(!!p.documento_cartao_cnpj);
            setDocContratoSocial(!!p.documento_contrato_social);
            setDocRepresentante(!!p.documento_representante);
            setFormEstadoCivil(p.estado_civil || '');
            setFormRegimeCasamento(p.regime_casamento || '');
            setFormProfissao(p.profissao || '');
            setFormNacionalidade(p.nacionalidade || '');
            setFormConjuge(!!p.conjuge);
            setFormConjugeNome(p.conjuge_nome || '');
            setFormConjugeDocumento(p.conjuge_documento ? formatCpf(p.conjuge_documento) : '');
            setFormConjugeTelefone(p.conjuge_telefone ? formatTelefone(p.conjuge_telefone) : '');
            setFormConjugeEmail(p.conjuge_email || '');
            setFormConjugeNacionalidade(p.conjuge_nacionalidade || '');
            setFormConjugeProfissao(p.conjuge_profissao || '');
            setFormConjugeEnderecoDiferente(!!p.conjuge_endereco_diferente);
            setFormConjugeCep(p.conjuge_cep ? formatCep(p.conjuge_cep) : '');
            setFormConjugeLogradouro(p.conjuge_logradouro || '');
            setFormConjugeNumero(p.conjuge_numero || '');
            setFormConjugeComplemento(p.conjuge_complemento || '');
            setFormConjugeBairro(p.conjuge_bairro || '');
            setFormConjugeCidade(p.conjuge_cidade || '');
            setFormConjugeUf(p.conjuge_uf || '');
        } catch {
            setError('Erro ao carregar formulário.');
        } finally {
            setLoading(false);
        }
    };

    const buscarCep = async () => {
        const cepLimpo = formCep.replace(/\D/g, '');
        if (cepLimpo.length !== 8) return;
        setBuscandoCep(true);
        try {
            const res = await fetch(`${API_URL}/proxy/cep/${cepLimpo}`);
            const data = await res.json();
            if (!data.erro) {
                setFormLogradouro(data.logradouro || '');
                setFormBairro(data.bairro || '');
                setFormCidade(data.localidade || '');
                setFormUf(data.uf || '');
                toast.success('Endereço encontrado!');
            } else { toast.error('CEP não encontrado'); }
        } catch { toast.error('Erro ao buscar CEP'); }
        finally { setBuscandoCep(false); }
    };

    const buscarCepConjuge = async () => {
        const cepLimpo = formConjugeCep.replace(/\D/g, '');
        if (cepLimpo.length !== 8) return;
        setBuscandoCepConjuge(true);
        try {
            const res = await fetch(`${API_URL}/proxy/cep/${cepLimpo}`);
            const data = await res.json();
            if (!data.erro) {
                setFormConjugeLogradouro(data.logradouro || '');
                setFormConjugeBairro(data.bairro || '');
                setFormConjugeCidade(data.localidade || '');
                setFormConjugeUf(data.uf || '');
                toast.success('Endereço do cônjuge encontrado!');
            } else { toast.error('CEP não encontrado'); }
        } catch { toast.error('Erro ao buscar CEP'); }
        finally { setBuscandoCepConjuge(false); }
    };

    const buscarCnpj = async () => {
        const cnpjLimpo = formDocumento.replace(/\D/g, '');
        if (cnpjLimpo.length !== 14) { toast.error('CNPJ deve ter 14 dígitos'); return; }
        setBuscandoCnpj(true);
        try {
            const res = await fetch(`${API_URL}/proxy/cnpj/${cnpjLimpo}`);
            if (res.ok) {
                const data = await res.json();
                setFormRazaoSocial(data.razao_social || '');
                setFormNomeFantasia(data.nome_fantasia || '');
                setFormEmail(data.email || '');
                setFormTelefone(data.ddd_telefone_1 ? formatTelefone(data.ddd_telefone_1) : '');
                if (data.cep) setFormCep(formatCep(data.cep.toString()));
                const tipoLogradouro = data.descricao_tipo_de_logradouro ? `${data.descricao_tipo_de_logradouro} ` : '';
                setFormLogradouro((tipoLogradouro + (data.logradouro || '')).trim());
                setFormNumero(data.numero || '');
                setFormComplemento(data.complemento || '');
                setFormBairro(data.bairro || '');
                setFormCidade(data.municipio || '');
                setFormUf(data.uf || '');
                toast.success('Dados do CNPJ carregados!');
            } else { toast.error('CNPJ não encontrado'); }
        } catch { toast.error('Erro ao buscar CNPJ'); }
        finally { setBuscandoCnpj(false); }
    };

    const handleFileSelect = (tipoDoc: string) => {
        setCurrentUploadField(tipoDoc);
        fileInputRef.current?.click();
    };

    const handleFileUpload = async (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file) return;
        if (file.size > 100 * 1024 * 1024) { toast.error('Arquivo muito grande (máximo 100MB)'); return; }
        const allowed = ['application/pdf', 'image/jpeg', 'image/png', 'image/jpg'];
        if (!allowed.includes(file.type)) { toast.error('Use PDF, JPG ou PNG'); return; }
        setUploadingDoc(currentUploadField);
        try {
            const fd = new FormData();
            fd.append('arquivo', file);
            fd.append('tipo_documento', currentUploadField);
            const res = await fetch(`${API_URL}/cadastro-parte/${token}/upload`, { method: 'POST', body: fd });
            if (res.ok) {
                switch (currentUploadField) {
                    case 'documento_rg_cnh': setDocRgCnh(true); break;
                    case 'documento_cartao_cnpj': setDocCartaoCnpj(true); break;
                    case 'documento_contrato_social': setDocContratoSocial(true); break;
                    case 'documento_representante': setDocRepresentante(true); break;
                }
                toast.success('Documento enviado!');
            } else {
                const d = await res.json();
                toast.error(d.message || 'Erro ao enviar');
            }
        } catch { toast.error('Erro ao enviar documento'); }
        finally {
            setUploadingDoc(null);
            if (fileInputRef.current) fileInputRef.current.value = '';
        }
    };

    const handleSubmit = async () => {
        if (!formNomeFantasia && !formRazaoSocial) { toast.error('Informe o Nome ou Razão Social'); return; }
        setSaving(true);
        try {
            const body = {
                tipo: formTipo,
                documento: formDocumento.replace(/\D/g, '') || null,
                nome_fantasia: formNomeFantasia || null,
                razao_social: formRazaoSocial || null,
                email: formEmail || null,
                telefone: formTelefone.replace(/\D/g, '') || null,
                cep: formCep.replace(/\D/g, '') || null,
                logradouro: formLogradouro || null,
                numero: formNumero || null,
                bairro: formBairro || null,
                cidade: formCidade || null,
                uf: formUf || null,
                complemento: formComplemento || null,
                representante_legal_nome: formRepresentanteNome || null,
                documento_representante_legal: formDocumentoRepresentante.replace(/\D/g, '') || null,
                email_representante: formEmailRepresentante || null,
                telefone_representante: formTelefoneRepresentante.replace(/\D/g, '') || null,
                estado_civil: formEstadoCivil || null,
                regime_casamento: estadoCivilCasado ? (formRegimeCasamento || null) : null,
                profissao: formProfissao || null,
                nacionalidade: formNacionalidade || null,
                conjuge: formConjuge,
                conjuge_nome: formConjuge ? (formConjugeNome || null) : null,
                conjuge_documento: formConjuge ? (formConjugeDocumento.replace(/\D/g, '') || null) : null,
                conjuge_telefone: formConjuge ? (formConjugeTelefone.replace(/\D/g, '') || null) : null,
                conjuge_email: formConjuge ? (formConjugeEmail || null) : null,
                conjuge_nacionalidade: formConjuge ? (formConjugeNacionalidade || null) : null,
                conjuge_profissao: formConjuge ? (formConjugeProfissao || null) : null,
                conjuge_endereco_diferente: formConjuge ? formConjugeEnderecoDiferente : false,
                conjuge_cep: formConjuge && formConjugeEnderecoDiferente ? (formConjugeCep.replace(/\D/g, '') || null) : null,
                conjuge_logradouro: formConjuge && formConjugeEnderecoDiferente ? (formConjugeLogradouro || null) : null,
                conjuge_numero: formConjuge && formConjugeEnderecoDiferente ? (formConjugeNumero || null) : null,
                conjuge_complemento: formConjuge && formConjugeEnderecoDiferente ? (formConjugeComplemento || null) : null,
                conjuge_bairro: formConjuge && formConjugeEnderecoDiferente ? (formConjugeBairro || null) : null,
                conjuge_cidade: formConjuge && formConjugeEnderecoDiferente ? (formConjugeCidade || null) : null,
                conjuge_uf: formConjuge && formConjugeEnderecoDiferente ? (formConjugeUf || null) : null,
            };
            const res = await fetch(`${API_URL}/cadastro-parte/${token}`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(body),
            });
            if (res.ok) {
                const data = await res.json();
                setEmailAvisoEnviado(Boolean(data.email_aviso_enviado));
                setSubmitted(true);
            }
            else {
                const d = await res.json();
                toast.error(d.message || 'Erro ao enviar cadastro');
            }
        } catch { toast.error('Erro de conexão'); }
        finally { setSaving(false); }
    };

    // Completude por etapa — usada só para dar feedback visual (checkmark) e para o
    // aviso suave ao chegar na Revisão; nunca bloqueia a navegação entre abas.
    const dadosCompleto = !!(formNomeFantasia || formRazaoSocial);
    const enderecoCompleto = !!(formCep && formCidade && formUf);
    const representanteCompleto = formTipo === 'pf' ? true : !!formRepresentanteNome;
    const conjugeCompleto = !formConjuge || !!formConjugeNome;

    const tabs = [
        { id: 'dados', label: 'Dados Pessoais', icon: formTipo === 'pf' ? User : Building2, completo: dadosCompleto },
        { id: 'endereco', label: 'Endereço', icon: MapPin, completo: enderecoCompleto },
        { id: 'representante', label: 'Representante Legal', icon: Users, completo: representanteCompleto },
        ...(formTipo === 'pf' ? [{ id: 'conjuge' as const, label: 'Cônjuge', icon: Heart, completo: conjugeCompleto }] : []),
        { id: 'documentos', label: 'Documentos', icon: FileText, completo: true },
        { id: 'revisao' as const, label: 'Revisão', icon: CheckCircle, completo: false },
    ];

    // Navega entre abas sem nunca bloquear — ao chegar na Revisão com campos
    // obrigatórios pendentes, apenas avisa (mesmo padrão do toast de handleSubmit).
    const goToTab = (id: typeof activeTab) => {
        if (id === 'revisao') {
            if (!dadosCompleto) toast.error('Informe o Nome ou Razão Social');
            else if (!enderecoCompleto) toast.error('Preencha o endereço completo (CEP, Cidade e UF)');
            else if (!representanteCompleto) toast.error('Informe o nome do representante legal');
        }
        setVisitedTabs(prev => { const next = new Set(prev); next.add(id); return next; });
        setActiveTab(id);
    };

    const selectStyles = {
        control: (base: any) => ({ ...base, borderRadius: 12, fontSize: 14, minHeight: 52, borderColor: 'var(--input)' }),
        menu: (base: any) => ({ ...base, zIndex: 9999 }),
        menuPortal: (base: any) => ({ ...base, zIndex: 9999 }),
    };
    const menuPortalTarget = typeof document !== 'undefined' ? document.body : undefined;

    const UF_LIST = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'];

    const NATIVE_SELECT_CLASS = 'h-11 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

    const searchButtonClass = 'absolute right-2 top-1/2 -translate-y-1/2 rounded-md p-1.5 text-muted-foreground transition-colors hover:text-primary disabled:opacity-50';

    const renderDocUpload = (label: string, field: string, uploaded: boolean) => (
        <div className="rounded-2xl border border-border bg-card p-5 transition-shadow hover:shadow-md">
            <Label className="mb-3 block">{label}</Label>
            {uploaded ? (
                <div className="flex items-center gap-3 rounded-xl border border-success/30 bg-success/10 px-4 py-4">
                    <div className="rounded-lg bg-success/15 p-2"><CheckCircle size={18} className="text-success" /></div>
                    <div>
                        <span className="text-sm font-bold text-success">Documento enviado</span>
                        <p className="mt-0.5 text-xs text-success/80">Arquivo anexado com sucesso</p>
                    </div>
                </div>
            ) : (
                <button
                    type="button"
                    onClick={() => handleFileSelect(field)}
                    disabled={uploadingDoc === field}
                    className="group flex w-full flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed border-border px-4 py-6 text-muted-foreground transition-all hover:border-primary hover:bg-primary/5 hover:text-primary disabled:opacity-50"
                >
                    {uploadingDoc === field ? <Loader2 size={24} className="animate-spin" /> : <Upload size={24} className="transition-transform group-hover:scale-110" />}
                    <span className="text-xs font-bold uppercase tracking-wider">Clique para enviar</span>
                    <span className="text-[10px] text-muted-foreground">PDF, JPG ou PNG — máx. 100MB</span>
                </button>
            )}
        </div>
    );

    const campoResumo = (label: string, value: string) => (
        <div>
            <p className="text-[11px] font-semibold uppercase tracking-wide text-muted-foreground">{label}</p>
            <p className="text-sm text-foreground">{value || <span className="text-muted-foreground">—</span>}</p>
        </div>
    );

    const renderResumoSecao = (title: string, tabId: typeof activeTab, children: React.ReactNode) => (
        <div className="rounded-2xl border border-border bg-card p-5">
            <div className="mb-4 flex items-center justify-between">
                <Label className="text-sm font-bold text-foreground">{title}</Label>
                <button type="button" onClick={() => goToTab(tabId)} className="text-xs font-semibold text-primary hover:underline">
                    Editar
                </button>
            </div>
            <div className="grid gap-3 sm:grid-cols-2">{children}</div>
        </div>
    );

    // Marca da empresa (logo configurado no Branding)
    const EmpresaLogo = () => (
        empresaLogo ? (
            <img src={empresaLogo} alt={empresaNome || 'Logo'} className="max-h-8 max-w-[140px] object-contain" />
        ) : (
            <span className="text-sm font-bold tracking-tight text-foreground">{empresaNome || ''}</span>
        )
    );

    // Loading
    if (loading) {
        return (
            <div className="ds flex min-h-screen items-center justify-center bg-background">
                <div className="text-center">
                    <div className="mx-auto mb-4 flex h-16 w-16 animate-pulse items-center justify-center rounded-2xl bg-primary">
                        <Scale size={28} className="text-primary-foreground" />
                    </div>
                    <Loader2 size={28} className="mx-auto mb-3 animate-spin text-muted-foreground" />
                    <p className="text-sm font-medium text-muted-foreground">Carregando formulário...</p>
                </div>
            </div>
        );
    }

    // Error
    if (error) {
        return (
            <div className="ds flex min-h-screen items-center justify-center bg-background p-4">
                <div className="w-full max-w-md rounded-3xl border border-border bg-card p-10 text-center shadow-2xl">
                    <div className="mx-auto mb-6 flex h-20 w-20 items-center justify-center rounded-2xl bg-destructive/10">
                        <AlertTriangle size={40} className="text-destructive" />
                    </div>
                    <p className="mb-2 text-xs font-semibold uppercase tracking-[0.1em] text-destructive">Erro</p>
                    <h1 className="mb-3 text-2xl font-bold text-foreground">Link indisponível</h1>
                    <p className="mb-8 leading-relaxed text-muted-foreground">{error}</p>
                    <div className="border-t border-border pt-6">
                        <EmpresaLogo />
                    </div>
                </div>
            </div>
        );
    }

    // Success
    if (submitted) {
        return (
            <div className="ds flex min-h-screen items-center justify-center bg-background p-4">
                <div className="w-full max-w-md rounded-3xl border border-border bg-card p-10 text-center shadow-[var(--nj-shadow-lg)]">
                    <div className="mx-auto mb-6 flex h-20 w-20 items-center justify-center rounded-2xl bg-success/10">
                        <CheckCircle size={40} className="text-success" />
                    </div>
                    <p className="mb-2 text-xs font-semibold uppercase tracking-[0.1em] text-success">Sucesso</p>
                    <h1 className="mb-3 text-2xl font-bold text-foreground">
                        Cadastro enviado.
                    </h1>
                    <p className="mb-2 leading-relaxed text-muted-foreground">
                        Seus dados foram enviados com sucesso para <strong className="text-foreground">{empresaNome}</strong>.
                    </p>
                    <p className="mb-6 text-sm text-muted-foreground">
                        A equipe irá analisar suas informações e você será notificado sobre o resultado.
                    </p>
                    {emailAvisoEnviado && (
                        <div className="mb-4 flex items-center gap-3 rounded-xl border border-success/30 bg-success/10 p-4 text-left">
                            <Mail size={20} className="shrink-0 text-success" />
                            <span className="text-sm font-medium text-success">
                                A equipe responsável foi avisada por email sobre o novo cadastro.
                            </span>
                        </div>
                    )}
                    <div className="mb-6 flex items-center gap-3 rounded-xl bg-muted p-4">
                        <Shield size={20} className="text-foreground" />
                        <span className="text-sm font-medium text-foreground">Seus dados estão protegidos e criptografados</span>
                    </div>
                    <div className="border-t border-border pt-6">
                        <EmpresaLogo />
                    </div>
                </div>
            </div>
        );
    }

    return (
        <div className="ds min-h-screen bg-background">
            <input ref={fileInputRef} type="file" accept=".pdf,.jpg,.jpeg,.png" onChange={handleFileUpload} className="hidden" />

            {/* Top Bar */}
            <div className="sticky top-0 z-40 border-b border-border bg-card/80 backdrop-blur-sm">
                <div className="mx-auto flex max-w-5xl items-center justify-between px-6 py-3">
                    <EmpresaLogo />
                    {tokenExpiraEm && (
                        <div className="flex items-center gap-2 rounded-full border border-warning/30 bg-warning/10 px-3 py-1.5">
                            <Clock size={13} className="text-warning" />
                            <span className="text-[11px] font-bold text-warning">
                                Válido até {new Date(tokenExpiraEm).toLocaleString('pt-BR')}
                            </span>
                        </div>
                    )}
                </div>
            </div>

            {/* Hero Header */}
            <div
                className="relative overflow-hidden text-white"
                style={{
                    background: empresaCorPrimaria
                        ? `linear-gradient(160deg, ${empresaCorPrimaria} 0%, ${empresaCorPrimaria}dd 100%)`
                        : 'linear-gradient(160deg, #18130f 0%, #2a221c 100%)'
                }}
            >
                <div
                    aria-hidden
                    className="pointer-events-none absolute -right-16 -top-16 h-56 w-56 rounded-full opacity-30"
                    style={{
                        background: `radial-gradient(circle, ${empresaCorSecundaria || 'rgba(254,131,48,0.6)'}, transparent 70%)`
                    }}
                />
                <div className="relative mx-auto max-w-5xl px-6 py-6 sm:py-7">
                    <div className="flex items-center gap-4">
                        <div className="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl border border-white/15 bg-white/10 p-2.5 backdrop-blur-sm">
                            {empresaLogo ? (
                                <img
                                    src={empresaLogo}
                                    alt={empresaNome}
                                    className="max-h-8 max-w-[90px] object-contain"
                                />
                            ) : (
                                <Scale size={20} className="text-white" />
                            )}
                        </div>
                        <div>
                            <p className="text-[11px] font-semibold uppercase tracking-[0.12em] text-white/60">Cadastro</p>
                            <h1 className="mt-0.5 text-xl font-semibold sm:text-2xl">
                                Cadastro de parte.
                            </h1>
                            <p className="mt-0.5 text-sm text-white/65">{empresaNome}</p>
                        </div>
                    </div>
                </div>
            </div>

            {/* Content */}
            <div className="mx-auto max-w-5xl px-6 pt-6">
                {/* Tipo Toggle */}
                <div className="mb-6 flex gap-2 rounded-2xl border border-border bg-card p-2 shadow-[var(--nj-shadow)]">
                    <button
                        type="button"
                        onClick={() => { setFormTipo('pf'); setFormDocumento(''); }}
                        className={`flex flex-1 items-center justify-center gap-2 rounded-xl px-5 py-3 text-sm font-semibold transition-all ${formTipo === 'pf'
                            ? 'bg-primary text-primary-foreground shadow-[var(--nj-shadow)]'
                            : 'text-muted-foreground hover:bg-muted hover:text-foreground'
                            }`}
                    >
                        <User size={18} />
                        Pessoa Física
                    </button>
                    <button
                        type="button"
                        onClick={() => { setFormTipo('pj'); setFormDocumento(''); }}
                        className={`flex flex-1 items-center justify-center gap-2 rounded-xl px-5 py-3 text-sm font-semibold transition-all ${formTipo === 'pj'
                            ? 'bg-primary text-primary-foreground shadow-[var(--nj-shadow)]'
                            : 'text-muted-foreground hover:bg-muted hover:text-foreground'
                            }`}
                    >
                        <Building2 size={18} />
                        Pessoa Jurídica
                    </button>
                </div>

                {/* Tabs + Form */}
                <div className="mb-6 overflow-hidden rounded-2xl border border-border bg-card shadow-[var(--nj-shadow)]">
                    {/* Tabs */}
                    <div className="flex border-b border-border bg-muted/40">
                        {tabs.map((tab, i) => (
                            <button
                                key={tab.id}
                                onClick={() => goToTab(tab.id as typeof activeTab)}
                                className={`relative flex flex-1 items-center justify-center gap-1.5 px-3 py-3 text-sm font-semibold transition-all ${activeTab === tab.id
                                    ? 'bg-card text-foreground'
                                    : 'text-muted-foreground hover:bg-muted hover:text-foreground'
                                    }`}
                            >
                                {tab.completo ? (
                                    <span className={`flex h-5 w-5 items-center justify-center rounded-full ${activeTab === tab.id ? 'bg-primary text-primary-foreground' : 'bg-success/15 text-success'}`}>
                                        <CheckCircle size={11} />
                                    </span>
                                ) : (
                                    <span className={`flex h-5 w-5 items-center justify-center rounded-full text-[10px] font-bold ${activeTab === tab.id ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground'}`}>{i + 1}</span>
                                )}
                                <tab.icon size={14} />
                                <span className="hidden sm:inline">{tab.label}</span>
                                {activeTab === tab.id && <div className="absolute bottom-0 left-0 right-0 h-0.5 bg-primary" />}
                            </button>
                        ))}
                    </div>

                    <div className="p-6 lg:p-8">
                        {/* Dados Básicos */}
                        {activeTab === 'dados' && (
                            <div className="space-y-6">
                                <div>
                                    <h3 className="mb-1 text-base font-semibold text-foreground">
                                        {formTipo === 'pf' ? 'Dados da Pessoa Física' : 'Dados da Pessoa Jurídica'}
                                    </h3>
                                    <p className="mb-5 text-sm text-muted-foreground">Preencha todos os campos obrigatórios (*)</p>
                                </div>
                                <div className="grid gap-5 md:grid-cols-3">
                                    <div className="space-y-2 md:col-span-1">
                                        <Label>{formTipo === 'pf' ? 'CPF' : 'CNPJ'}</Label>
                                        <div className="relative">
                                            <Input type="text" value={formDocumento} onChange={e => setFormDocumento(formatDocumento(e.target.value, formTipo))}
                                                className={`h-11 font-mono ${formTipo === 'pj' ? 'pr-11' : ''}`}
                                                placeholder={formTipo === 'pf' ? '000.000.000-00' : '00.000.000/0000-00'}
                                                maxLength={formTipo === 'pf' ? 14 : 18} />
                                            {formTipo === 'pj' && (
                                                <button type="button" onClick={buscarCnpj} disabled={buscandoCnpj || formDocumento.replace(/\D/g, '').length !== 14}
                                                    className={searchButtonClass} title="Buscar CNPJ">
                                                    {buscandoCnpj ? <Loader2 size={16} className="animate-spin" /> : <Search size={16} />}
                                                </button>
                                            )}
                                        </div>
                                        {formTipo === 'pj' && <p className="text-xs text-muted-foreground">🔍 Clique na lupa para preencher automaticamente</p>}
                                    </div>
                                    <div className="space-y-2">
                                        <Label>{formTipo === 'pf' ? 'Nome Completo *' : 'Nome Fantasia'}</Label>
                                        <Input type="text" value={formNomeFantasia} onChange={e => setFormNomeFantasia(e.target.value)} className="h-11"
                                            placeholder={formTipo === 'pf' ? 'Nome completo' : 'Nome fantasia'} />
                                    </div>
                                    <div className="space-y-2">
                                        <Label>{formTipo === 'pj' ? 'Razão Social *' : 'Nome Alternativo'}</Label>
                                        <Input type="text" value={formRazaoSocial} onChange={e => setFormRazaoSocial(e.target.value)} className="h-11"
                                            placeholder={formTipo === 'pj' ? 'Razão social' : 'Nome alternativo (opcional)'} />
                                    </div>
                                </div>
                                <div className="grid gap-5 md:grid-cols-2">
                                    <div className="space-y-2">
                                        <Label>Email</Label>
                                        <Input type="email" value={formEmail} onChange={e => setFormEmail(e.target.value)} className="h-11" placeholder="email@exemplo.com" />
                                    </div>
                                    <div className="space-y-2">
                                        <Label>Telefone</Label>
                                        <Input type="tel" value={formTelefone} onChange={e => setFormTelefone(formatTelefone(e.target.value))} className="h-11" placeholder="(00) 00000-0000" maxLength={15} />
                                    </div>
                                </div>
                                {formTipo === 'pf' && (
                                    <>
                                        <div className="grid gap-5 md:grid-cols-2">
                                            <div className="space-y-2">
                                                <Label>Estado Civil</Label>
                                                <Select
                                                    isClearable
                                                    placeholder="Pesquise ou selecione..."
                                                    noOptionsMessage={() => 'Nenhum estado civil encontrado'}
                                                    options={ESTADOS_CIVIS.map(ec => ({ value: ec, label: ec }))}
                                                    value={formEstadoCivil ? { value: formEstadoCivil, label: formEstadoCivil } : null}
                                                    onChange={opt => setFormEstadoCivil((opt as { value: string } | null)?.value || '')}
                                                    menuPortalTarget={menuPortalTarget}
                                                    menuPosition="fixed"
                                                    styles={selectStyles}
                                                />
                                            </div>
                                            {estadoCivilCasado && (
                                                <div className="space-y-2">
                                                    <Label>Regime de Casamento</Label>
                                                    <Select
                                                        isClearable
                                                        placeholder="Pesquise ou selecione..."
                                                        noOptionsMessage={() => 'Nenhum regime encontrado'}
                                                        options={REGIMES_CASAMENTO.map(rc => ({ value: rc, label: rc }))}
                                                        value={formRegimeCasamento ? { value: formRegimeCasamento, label: formRegimeCasamento } : null}
                                                        onChange={opt => setFormRegimeCasamento((opt as { value: string } | null)?.value || '')}
                                                        menuPortalTarget={menuPortalTarget}
                                                        menuPosition="fixed"
                                                        styles={selectStyles}
                                                    />
                                                </div>
                                            )}
                                        </div>
                                        <div className="grid gap-5 md:grid-cols-2">
                                            <div className="space-y-2">
                                                <Label>Profissão</Label>
                                                <Input type="text" value={formProfissao} onChange={e => setFormProfissao(e.target.value)} className="h-11" placeholder="Ex: Advogado, Empresário" />
                                            </div>
                                            <div className="space-y-2">
                                                <Label>Nacionalidade</Label>
                                                <Input type="text" value={formNacionalidade} onChange={e => setFormNacionalidade(e.target.value)} className="h-11" placeholder="Ex: Brasileiro(a)" />
                                            </div>
                                        </div>
                                    </>
                                )}
                            </div>
                        )}

                        {/* Endereço */}
                        {activeTab === 'endereco' && (
                            <div className="space-y-6">
                                <div>
                                    <h3 className="mb-1 text-base font-semibold text-foreground">Endereço Completo</h3>
                                    <p className="mb-5 text-sm text-muted-foreground">Digite o CEP para preenchimento automático</p>
                                </div>
                                <div className="grid gap-5 md:grid-cols-4">
                                    <div className="space-y-2">
                                        <Label>CEP</Label>
                                        <div className="relative">
                                            <Input type="text" value={formCep} onChange={e => setFormCep(formatCep(e.target.value))} onBlur={buscarCep}
                                                className="h-11 pr-11" placeholder="00000-000" maxLength={9} />
                                            <button type="button" onClick={buscarCep} disabled={buscandoCep || formCep.replace(/\D/g, '').length !== 8}
                                                className={searchButtonClass} title="Buscar CEP">
                                                {buscandoCep ? <Loader2 size={16} className="animate-spin" /> : <Search size={16} />}
                                            </button>
                                        </div>
                                    </div>
                                    <div className="space-y-2 md:col-span-3">
                                        <Label>Logradouro</Label>
                                        <Input type="text" value={formLogradouro} onChange={e => setFormLogradouro(e.target.value)} className="h-11" placeholder="Rua, Av, Alameda, etc" />
                                    </div>
                                </div>
                                <div className="grid gap-5 md:grid-cols-4">
                                    <div className="space-y-2">
                                        <Label>Número</Label>
                                        <Input type="text" value={formNumero} onChange={e => setFormNumero(e.target.value)} className="h-11" placeholder="123" />
                                    </div>
                                    <div className="space-y-2">
                                        <Label>Complemento</Label>
                                        <Input type="text" value={formComplemento} onChange={e => setFormComplemento(e.target.value)} className="h-11" placeholder="Apto, Sala" />
                                    </div>
                                    <div className="space-y-2 md:col-span-2">
                                        <Label>Bairro</Label>
                                        <Input type="text" value={formBairro} onChange={e => setFormBairro(e.target.value)} className="h-11" placeholder="Bairro" />
                                    </div>
                                </div>
                                <div className="grid gap-5 md:grid-cols-3">
                                    <div className="space-y-2 md:col-span-2">
                                        <Label>Cidade</Label>
                                        <Input type="text" value={formCidade} onChange={e => setFormCidade(e.target.value)} className="h-11" placeholder="Cidade" />
                                    </div>
                                    <div className="space-y-2">
                                        <Label>UF</Label>
                                        <select value={formUf} onChange={e => setFormUf(e.target.value)} className={NATIVE_SELECT_CLASS}>
                                            <option value="">Selecione</option>
                                            {UF_LIST.map(uf => <option key={uf} value={uf}>{uf}</option>)}
                                        </select>
                                    </div>
                                </div>
                            </div>
                        )}

                        {/* Representante */}
                        {activeTab === 'representante' && (
                            <div className="space-y-6">
                                <div>
                                    <h3 className="mb-1 text-base font-semibold text-foreground">Representante Legal</h3>
                                    <p className="mb-5 text-sm text-muted-foreground">{formTipo === 'pj' ? 'Obrigatório para Pessoa Jurídica' : 'Preencha caso haja representante legal'}</p>
                                </div>

                                {formTipo === 'pf' && (
                                    <div className="pb-2">
                                        <label className="flex cursor-pointer items-center gap-3">
                                            <input
                                                type="checkbox"
                                                checked={formPossuiRepresentante}
                                                onChange={e => setFormPossuiRepresentante(e.target.checked)}
                                                className="size-4 rounded border-input text-primary focus:ring-ring"
                                            />
                                            <span className="text-sm font-medium text-foreground">Este cadastro possui um representante legal?</span>
                                        </label>
                                    </div>
                                )}

                                {(formTipo === 'pj' || formPossuiRepresentante) && (
                                    <>
                                        {formTipo === 'pj' && (
                                            <div className="mb-2 flex items-center gap-3 rounded-xl border border-info/30 bg-info/10 p-4">
                                                <Shield size={18} className="shrink-0 text-info" />
                                                <p className="text-sm font-medium text-info">Dados obrigatórios para validação jurídica da pessoa jurídica</p>
                                            </div>
                                        )}
                                        <div className="grid gap-5 md:grid-cols-2">
                                            <div className="space-y-2">
                                                <Label>Nome do Representante</Label>
                                                <Input type="text" value={formRepresentanteNome} onChange={e => setFormRepresentanteNome(e.target.value)} className="h-11" placeholder="Nome completo" />
                                            </div>
                                            <div className="space-y-2">
                                                <Label>CPF do Representante</Label>
                                                <Input type="text" value={formDocumentoRepresentante} onChange={e => setFormDocumentoRepresentante(formatCpf(e.target.value))}
                                                    className="h-11 font-mono" placeholder="000.000.000-00" maxLength={14} />
                                            </div>
                                        </div>
                                        <div className="grid gap-5 md:grid-cols-2">
                                            <div className="space-y-2">
                                                <Label>Email do Representante</Label>
                                                <Input type="email" value={formEmailRepresentante} onChange={e => setFormEmailRepresentante(e.target.value)} className="h-11" placeholder="email@exemplo.com" />
                                            </div>
                                            <div className="space-y-2">
                                                <Label>Telefone do Representante</Label>
                                                <Input type="tel" value={formTelefoneRepresentante} onChange={e => setFormTelefoneRepresentante(formatTelefone(e.target.value))}
                                                    className="h-11" placeholder="(00) 00000-0000" maxLength={15} />
                                            </div>
                                        </div>
                                    </>
                                )}
                            </div>
                        )}

                        {/* Cônjuge (PF) */}
                        {activeTab === 'conjuge' && formTipo === 'pf' && (
                            <div className="space-y-6">
                                <div>
                                    <h3 className="mb-1 text-base font-semibold text-foreground">Cônjuge</h3>
                                    <p className="mb-5 text-sm text-muted-foreground">Usados em documentos jurídicos quando aplicável</p>
                                </div>

                                <div className="pt-2">
                                    <label className="flex cursor-pointer items-center gap-3">
                                        <input
                                            type="checkbox"
                                            checked={formConjuge}
                                            onChange={e => setFormConjuge(e.target.checked)}
                                            className="size-4 rounded border-input text-primary focus:ring-ring"
                                        />
                                        <span className="text-sm font-medium text-foreground">Possui cônjuge?</span>
                                    </label>
                                </div>

                                {formConjuge && (
                                    <div className="space-y-5 rounded-2xl border border-border bg-muted/30 p-5">
                                        <div className="grid gap-5 md:grid-cols-2">
                                            <div className="space-y-2">
                                                <Label>Nome do Cônjuge</Label>
                                                <Input type="text" value={formConjugeNome} onChange={e => setFormConjugeNome(e.target.value)} className="h-11" placeholder="Nome completo" />
                                            </div>
                                            <div className="space-y-2">
                                                <Label>CPF do Cônjuge</Label>
                                                <Input type="text" value={formConjugeDocumento} onChange={e => setFormConjugeDocumento(formatCpf(e.target.value))} className="h-11 font-mono" placeholder="000.000.000-00" maxLength={14} />
                                            </div>
                                        </div>
                                        <div className="grid gap-5 md:grid-cols-2">
                                            <div className="space-y-2">
                                                <Label>Email do Cônjuge</Label>
                                                <Input type="email" value={formConjugeEmail} onChange={e => setFormConjugeEmail(e.target.value)} className="h-11" placeholder="email@exemplo.com" />
                                            </div>
                                            <div className="space-y-2">
                                                <Label>Telefone do Cônjuge</Label>
                                                <Input type="tel" value={formConjugeTelefone} onChange={e => setFormConjugeTelefone(formatTelefone(e.target.value))} className="h-11" placeholder="(00) 00000-0000" maxLength={15} />
                                            </div>
                                        </div>
                                        <div className="grid gap-5 md:grid-cols-2">
                                            <div className="space-y-2">
                                                <Label>Nacionalidade do Cônjuge</Label>
                                                <Input type="text" value={formConjugeNacionalidade} onChange={e => setFormConjugeNacionalidade(e.target.value)} className="h-11" placeholder="Ex: Brasileiro(a)" />
                                            </div>
                                            <div className="space-y-2">
                                                <Label>Profissão do Cônjuge</Label>
                                                <Input type="text" value={formConjugeProfissao} onChange={e => setFormConjugeProfissao(e.target.value)} className="h-11" placeholder="Ex: Médica" />
                                            </div>
                                        </div>
                                        <div className="pt-2">
                                            <label className="flex cursor-pointer items-center gap-3">
                                                <input
                                                    type="checkbox"
                                                    checked={formConjugeEnderecoDiferente}
                                                    onChange={e => setFormConjugeEnderecoDiferente(e.target.checked)}
                                                    className="size-4 rounded border-input text-primary focus:ring-ring"
                                                />
                                                <span className="text-sm font-medium text-foreground">Cônjuge possui endereço diferente</span>
                                            </label>
                                        </div>

                                        {formConjugeEnderecoDiferente && (
                                            <div className="space-y-5 rounded-2xl border border-border bg-card p-5">
                                                <div className="grid gap-5 md:grid-cols-4">
                                                    <div className="space-y-2">
                                                        <Label>CEP</Label>
                                                        <div className="relative">
                                                            <Input type="text" value={formConjugeCep} onChange={e => setFormConjugeCep(formatCep(e.target.value))} onBlur={buscarCepConjuge}
                                                                className="h-11 pr-11" placeholder="00000-000" maxLength={9} />
                                                            <button type="button" onClick={buscarCepConjuge} disabled={buscandoCepConjuge || formConjugeCep.replace(/\D/g, '').length !== 8}
                                                                className={searchButtonClass} title="Buscar CEP">
                                                                {buscandoCepConjuge ? <Loader2 size={16} className="animate-spin" /> : <Search size={16} />}
                                                            </button>
                                                        </div>
                                                    </div>
                                                    <div className="space-y-2 md:col-span-3">
                                                        <Label>Logradouro</Label>
                                                        <Input type="text" value={formConjugeLogradouro} onChange={e => setFormConjugeLogradouro(e.target.value)} className="h-11" placeholder="Rua, Av, Alameda, etc" />
                                                    </div>
                                                </div>
                                                <div className="grid gap-5 md:grid-cols-4">
                                                    <div className="space-y-2">
                                                        <Label>Número</Label>
                                                        <Input type="text" value={formConjugeNumero} onChange={e => setFormConjugeNumero(e.target.value)} className="h-11" placeholder="123" />
                                                    </div>
                                                    <div className="space-y-2">
                                                        <Label>Complemento</Label>
                                                        <Input type="text" value={formConjugeComplemento} onChange={e => setFormConjugeComplemento(e.target.value)} className="h-11" placeholder="Apto, Sala" />
                                                    </div>
                                                    <div className="space-y-2 md:col-span-2">
                                                        <Label>Bairro</Label>
                                                        <Input type="text" value={formConjugeBairro} onChange={e => setFormConjugeBairro(e.target.value)} className="h-11" placeholder="Bairro" />
                                                    </div>
                                                </div>
                                                <div className="grid gap-5 md:grid-cols-3">
                                                    <div className="space-y-2 md:col-span-2">
                                                        <Label>Cidade</Label>
                                                        <Input type="text" value={formConjugeCidade} onChange={e => setFormConjugeCidade(e.target.value)} className="h-11" placeholder="Cidade" />
                                                    </div>
                                                    <div className="space-y-2">
                                                        <Label>UF</Label>
                                                        <select value={formConjugeUf} onChange={e => setFormConjugeUf(e.target.value)} className={NATIVE_SELECT_CLASS}>
                                                            <option value="">Selecione</option>
                                                            {UF_LIST.map(uf => <option key={uf} value={uf}>{uf}</option>)}
                                                        </select>
                                                    </div>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                )}
                            </div>
                        )}

                        {/* Documentos */}
                        {activeTab === 'documentos' && (
                            <div className="space-y-6">
                                <div>
                                    <h3 className="mb-1 text-base font-semibold text-foreground">Documentos</h3>
                                    <p className="mb-5 text-sm text-muted-foreground">Anexe os documentos solicitados pelo escritório</p>
                                </div>
                                <div className="grid gap-4 md:grid-cols-2">
                                    {renderDocUpload(formTipo === 'pf' ? 'RG ou CNH' : 'RG ou CNH do Representante', 'documento_rg_cnh', docRgCnh)}
                                    {formTipo === 'pj' && renderDocUpload('Cartão CNPJ', 'documento_cartao_cnpj', docCartaoCnpj)}
                                    {formTipo === 'pj' && renderDocUpload('Contrato Social', 'documento_contrato_social', docContratoSocial)}
                                    {renderDocUpload('Comprovante de Residência / Sede', 'documento_representante', docRepresentante)}
                                </div>
                            </div>
                        )}

                        {/* Revisão */}
                        {activeTab === 'revisao' && (
                            <div className="space-y-6">
                                <div>
                                    <h3 className="mb-1 text-base font-semibold text-foreground">Revisão do Cadastro</h3>
                                    <p className="mb-5 text-sm text-muted-foreground">Confira todos os dados antes de enviar. Clique em "Editar" para corrigir qualquer seção.</p>
                                </div>

                                {renderResumoSecao(formTipo === 'pf' ? 'Dados Pessoais' : 'Dados da Pessoa Jurídica', 'dados', <>
                                    {campoResumo(formTipo === 'pf' ? 'CPF' : 'CNPJ', formDocumento)}
                                    {campoResumo(formTipo === 'pf' ? 'Nome Completo' : 'Nome Fantasia', formNomeFantasia)}
                                    {campoResumo(formTipo === 'pf' ? 'Nome Alternativo' : 'Razão Social', formRazaoSocial)}
                                    {campoResumo('Email', formEmail)}
                                    {campoResumo('Telefone', formTelefone)}
                                    {formTipo === 'pf' && campoResumo('Estado Civil', formEstadoCivil)}
                                    {formTipo === 'pf' && estadoCivilCasado && campoResumo('Regime de Casamento', formRegimeCasamento)}
                                    {formTipo === 'pf' && campoResumo('Profissão', formProfissao)}
                                    {formTipo === 'pf' && campoResumo('Nacionalidade', formNacionalidade)}
                                </>)}

                                {renderResumoSecao('Endereço', 'endereco', <>
                                    {campoResumo('CEP', formCep)}
                                    {campoResumo('Logradouro', formLogradouro)}
                                    {campoResumo('Número', formNumero)}
                                    {campoResumo('Complemento', formComplemento)}
                                    {campoResumo('Bairro', formBairro)}
                                    {campoResumo('Cidade / UF', [formCidade, formUf].filter(Boolean).join(' / '))}
                                </>)}

                                {renderResumoSecao('Representante Legal', 'representante',
                                    (formTipo === 'pf' && !formPossuiRepresentante) ? (
                                        <p className="text-sm text-muted-foreground sm:col-span-2">Não informado (opcional para Pessoa Física)</p>
                                    ) : (
                                        <>
                                            {campoResumo('Nome', formRepresentanteNome)}
                                            {campoResumo('CPF', formDocumentoRepresentante)}
                                            {campoResumo('Email', formEmailRepresentante)}
                                            {campoResumo('Telefone', formTelefoneRepresentante)}
                                        </>
                                    )
                                )}

                                {formTipo === 'pf' && renderResumoSecao('Cônjuge', 'conjuge', <>
                                    {formConjuge ? (
                                        <>
                                            {campoResumo('Nome do Cônjuge', formConjugeNome)}
                                            {campoResumo('CPF do Cônjuge', formConjugeDocumento)}
                                            {campoResumo('Email do Cônjuge', formConjugeEmail)}
                                            {campoResumo('Telefone do Cônjuge', formConjugeTelefone)}
                                        </>
                                    ) : (
                                        <p className="text-sm text-muted-foreground sm:col-span-2">Sem cônjuge informado</p>
                                    )}
                                </>)}

                                {renderResumoSecao('Documentos Anexados', 'documentos', <>
                                    {campoResumo(formTipo === 'pf' ? 'RG ou CNH' : 'RG ou CNH do Representante', docRgCnh ? 'Enviado' : 'Não enviado')}
                                    {formTipo === 'pj' && campoResumo('Cartão CNPJ', docCartaoCnpj ? 'Enviado' : 'Não enviado')}
                                    {formTipo === 'pj' && campoResumo('Contrato Social', docContratoSocial ? 'Enviado' : 'Não enviado')}
                                    {campoResumo('Comprovante de Residência / Sede', docRepresentante ? 'Enviado' : 'Não enviado')}
                                </>)}
                            </div>
                        )}
                    </div>

                    {/* Navigation Footer */}
                    <div className="flex flex-col gap-4 border-t border-border bg-muted/30 px-6 py-5 lg:flex-row lg:items-center lg:justify-between lg:px-8">
                        <div className="flex flex-wrap items-center gap-1.5">
                            {tabs.map((tab, i) => {
                                const activeIdx = tabs.findIndex(t => t.id === activeTab);
                                const isActive = activeTab === tab.id;
                                const isVisited = visitedTabs.has(tab.id) || i <= activeIdx;
                                const clickable = isVisited && !isActive;
                                return (
                                    <React.Fragment key={tab.id}>
                                        {i > 0 && <div className={`h-px w-3 sm:w-6 ${isVisited ? 'bg-primary/40' : 'bg-border'}`} />}
                                        <button
                                            type="button"
                                            onClick={() => clickable && goToTab(tab.id as typeof activeTab)}
                                            disabled={!clickable}
                                            title={tab.label}
                                            className={`flex items-center gap-1.5 rounded-full px-1 py-1 text-[11px] font-semibold transition-colors ${isActive ? 'text-primary' : isVisited ? 'cursor-pointer text-foreground hover:text-primary' : 'cursor-default text-muted-foreground'}`}
                                        >
                                            <span className={`flex h-5 w-5 items-center justify-center rounded-full text-[10px] font-bold ${isActive ? 'bg-primary text-primary-foreground' : tab.completo ? 'bg-success/15 text-success' : isVisited ? 'bg-muted text-foreground' : 'bg-muted text-muted-foreground'}`}>
                                                {tab.completo ? <CheckCircle size={11} /> : i + 1}
                                            </span>
                                            <span className="hidden md:inline">{tab.label}</span>
                                        </button>
                                    </React.Fragment>
                                );
                            })}
                        </div>
                        <div className="flex items-center gap-3">
                            {activeTab !== 'dados' && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => {
                                        const idx = tabs.findIndex(t => t.id === activeTab);
                                        if (idx > 0) goToTab(tabs[idx - 1].id as typeof activeTab);
                                    }}
                                >
                                    Anterior
                                </Button>
                            )}
                            {activeTab !== 'revisao' ? (
                                <Button
                                    type="button"
                                    onClick={() => {
                                        const idx = tabs.findIndex(t => t.id === activeTab);
                                        if (idx < tabs.length - 1) goToTab(tabs[idx + 1].id as typeof activeTab);
                                    }}
                                >
                                    {tabs[tabs.findIndex(t => t.id === activeTab) + 1]?.id === 'revisao' ? 'Próximo → Revisão' : 'Próximo →'}
                                </Button>
                            ) : (
                                <Button
                                    type="button"
                                    onClick={handleSubmit}
                                    disabled={saving}
                                    className="bg-success text-success-foreground shadow-lg shadow-success/20 hover:bg-success/90"
                                >
                                    {saving ? <><Loader2 size={16} className="animate-spin" /> Enviando...</> : <><CheckCircle size={16} /> Enviar Cadastro</>}
                                </Button>
                            )}
                        </div>
                    </div>
                </div>

                {/* Footer */}
                <div className="py-8 text-center">
                    <div className="flex items-center justify-center gap-2">
                        <Shield size={14} className="text-muted-foreground" />
                        <span className="text-xs font-medium text-muted-foreground">Formulário seguro • Dados criptografados</span>
                    </div>
                </div>
            </div>
        </div>
    );
};

export default CadastroParteExterna;
