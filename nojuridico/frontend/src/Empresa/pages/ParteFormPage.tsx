import React, { useState, useEffect, useRef } from 'react';
import Select from 'react-select';
import { Users, Loader2, Building2, User, MapPin, FileText, Upload, File, Trash2, Search, Heart } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';

interface ParteFormPageProps {
    parteId?: number | null;
    onVoltar: () => void;
    onSalvar: () => void;
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const UF_OPTIONS = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'];

const SELECT_STYLES = {
    control: (base: Record<string, unknown>) => ({ ...base, borderRadius: 8, fontSize: 14, minHeight: 44, borderColor: 'var(--input)' }),
    menu: (base: Record<string, unknown>) => ({ ...base, zIndex: 9999 }),
    menuPortal: (base: Record<string, unknown>) => ({ ...base, zIndex: 9999 }),
};

const NATIVE_SELECT_CLASS = 'h-11 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const ParteFormPage: React.FC<ParteFormPageProps> = ({ parteId, onVoltar, onSalvar }) => {
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [buscandoCep, setBuscandoCep] = useState(false);
    const [buscandoCnpj, setBuscandoCnpj] = useState(false);
    const [activeTab, setActiveTab] = useState<'dados' | 'endereco' | 'representante' | 'conjuge' | 'documentos'>('dados');

    // Form states
    const [formTipo, setFormTipo] = useState<'pf' | 'pj'>('pf');
    const [formDocumento, setFormDocumento] = useState('');
    const [formNomeFantasia, setFormNomeFantasia] = useState('');
    const [formRazaoSocial, setFormRazaoSocial] = useState('');
    const [formEmail, setFormEmail] = useState('');
    const [formTelefone, setFormTelefone] = useState('');
    const [formAtivo, setFormAtivo] = useState(true);

    // Endereço
    const [formCep, setFormCep] = useState('');
    const [formLogradouro, setFormLogradouro] = useState('');
    const [formNumero, setFormNumero] = useState('');
    const [formBairro, setFormBairro] = useState('');
    const [formCidade, setFormCidade] = useState('');
    const [formUf, setFormUf] = useState('');
    const [formComplemento, setFormComplemento] = useState('');

    // Representante Legal
    const [formRepresentanteNome, setFormRepresentanteNome] = useState('');
    const [formDocumentoRepresentante, setFormDocumentoRepresentante] = useState('');
    const [formEmailRepresentante, setFormEmailRepresentante] = useState('');
    const [formTelefoneRepresentante, setFormTelefoneRepresentante] = useState('');

    // Dados pessoais (PF): estado civil, regime, profissao, nacionalidade
    const [formEstadoCivil, setFormEstadoCivil] = useState('');
    const [formRegimeCasamento, setFormRegimeCasamento] = useState('');
    const [formProfissao, setFormProfissao] = useState('');
    const [formNacionalidade, setFormNacionalidade] = useState('');

    // Cônjuge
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

    // Documentos (URLs após upload)
    const [formDocRgCnh, setFormDocRgCnh] = useState('');
    const [formDocCartaoCnpj, setFormDocCartaoCnpj] = useState('');
    const [formDocContratoSocial, setFormDocContratoSocial] = useState('');
    const [formDocRepresentante, setFormDocRepresentante] = useState('');

    // Upload states
    const [uploadingDoc, setUploadingDoc] = useState<string | null>(null);
    const fileInputRef = useRef<HTMLInputElement>(null);
    const [currentUploadField, setCurrentUploadField] = useState<string>('');

    const getToken = () => localStorage.getItem('empresa_token');

    // Formatação de CPF: 000.000.000-00
    const formatCpf = (value: string) => {
        const numbers = value.replace(/\D/g, '').slice(0, 11);
        return numbers
            .replace(/(\d{3})(\d)/, '$1.$2')
            .replace(/(\d{3})(\d)/, '$1.$2')
            .replace(/(\d{3})(\d{1,2})$/, '$1-$2');
    };

    // Formatação de CNPJ: 00.000.000/0000-00
    const formatCnpj = (value: string) => {
        const numbers = value.replace(/\D/g, '').slice(0, 14);
        return numbers
            .replace(/(\d{2})(\d)/, '$1.$2')
            .replace(/(\d{3})(\d)/, '$1.$2')
            .replace(/(\d{3})(\d)/, '$1/$2')
            .replace(/(\d{4})(\d{1,2})$/, '$1-$2');
    };

    // Formatação de CEP: 00000-000
    const formatCep = (value: string) => {
        const numbers = value.replace(/\D/g, '').slice(0, 8);
        return numbers.replace(/(\d{5})(\d)/, '$1-$2');
    };

    // Formatação de Telefone: (00) 00000-0000
    const formatTelefone = (value: string) => {
        const numbers = value.replace(/\D/g, '').slice(0, 11);
        if (numbers.length <= 10) {
            return numbers
                .replace(/(\d{2})(\d)/, '($1) $2')
                .replace(/(\d{4})(\d)/, '$1-$2');
        }
        return numbers
            .replace(/(\d{2})(\d)/, '($1) $2')
            .replace(/(\d{5})(\d)/, '$1-$2');
    };

    // Formatar documento baseado no tipo
    const formatDocumento = (value: string, tipo: string) => {
        return tipo === 'pf' ? formatCpf(value) : formatCnpj(value);
    };

    useEffect(() => {
        const init = async () => {
            if (parteId) {
                await carregarParte();
            }
            setLoading(false);
        };
        init();
    }, [parteId]);

    const carregarParte = async () => {
        try {
            const response = await fetch(`${API_URL}/empresa/partes/${parteId}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });
            if (response.ok) {
                const data = await response.json();
                setFormTipo(data.tipo);
                // Formatar documento (CPF ou CNPJ)
                if (data.documento) {
                    setFormDocumento(data.tipo === 'pf' ? formatCpf(data.documento) : formatCnpj(data.documento));
                }
                setFormNomeFantasia(data.nome_fantasia || '');
                setFormRazaoSocial(data.razao_social || '');
                setFormEmail(data.email || '');
                // Formatar telefone
                setFormTelefone(data.telefone ? formatTelefone(data.telefone) : '');
                setFormAtivo(data.ativo);
                // Formatar CEP
                setFormCep(data.cep ? formatCep(data.cep) : '');
                setFormLogradouro(data.logradouro || '');
                setFormNumero(data.numero || '');
                setFormBairro(data.bairro || '');
                setFormCidade(data.cidade || '');
                setFormUf(data.uf || '');
                setFormComplemento(data.complemento || '');
                setFormRepresentanteNome(data.representante_legal_nome || '');
                // Formatar CPF do representante
                setFormDocumentoRepresentante(data.documento_representante_legal ? formatCpf(data.documento_representante_legal) : '');
                setFormEmailRepresentante(data.email_representante || '');
                // Formatar telefone do representante
                setFormTelefoneRepresentante(data.telefone_representante ? formatTelefone(data.telefone_representante) : '');
                setFormDocRgCnh(data.documento_rg_cnh || '');
                setFormDocCartaoCnpj(data.documento_cartao_cnpj || '');
                setFormDocContratoSocial(data.documento_contrato_social || '');
                setFormDocRepresentante(data.documento_representante || '');
                setFormEstadoCivil(data.estado_civil || '');
                setFormRegimeCasamento(data.regime_casamento || '');
                setFormProfissao(data.profissao || '');
                setFormNacionalidade(data.nacionalidade || '');
                setFormConjuge(!!data.conjuge);
                setFormConjugeNome(data.conjuge_nome || '');
                setFormConjugeDocumento(data.conjuge_documento ? formatCpf(data.conjuge_documento) : '');
                setFormConjugeTelefone(data.conjuge_telefone ? formatTelefone(data.conjuge_telefone) : '');
                setFormConjugeEmail(data.conjuge_email || '');
                setFormConjugeNacionalidade(data.conjuge_nacionalidade || '');
                setFormConjugeProfissao(data.conjuge_profissao || '');
                setFormConjugeEnderecoDiferente(!!data.conjuge_endereco_diferente);
                setFormConjugeCep(data.conjuge_cep ? formatCep(data.conjuge_cep) : '');
                setFormConjugeLogradouro(data.conjuge_logradouro || '');
                setFormConjugeNumero(data.conjuge_numero || '');
                setFormConjugeComplemento(data.conjuge_complemento || '');
                setFormConjugeBairro(data.conjuge_bairro || '');
                setFormConjugeCidade(data.conjuge_cidade || '');
                setFormConjugeUf(data.conjuge_uf || '');
            } else {
                toast.error('Erro ao carregar parte');
            }
        } catch (error) {
            console.error('Erro ao carregar parte:', error);
            toast.error('Erro ao carregar parte');
        }
    };

    const buscarCep = async () => {
        const cepLimpo = formCep.replace(/\D/g, '');
        if (cepLimpo.length !== 8) return;

        setBuscandoCep(true);
        try {
            const response = await fetch(`${API_URL}/proxy/cep/${cepLimpo}`);
            const data = await response.json();

            if (!data.erro) {
                setFormLogradouro(data.logradouro || '');
                setFormBairro(data.bairro || '');
                setFormCidade(data.localidade || '');
                setFormUf(data.uf || '');
                toast.success('Endereço encontrado!');
            } else {
                toast.error('CEP não encontrado');
            }
        } catch (error) {
            console.error('Erro ao buscar CEP:', error);
            toast.error('Erro ao buscar CEP');
        } finally {
            setBuscandoCep(false);
        }
    };

    const buscarCepConjuge = async () => {
        const cepLimpo = formConjugeCep.replace(/\D/g, '');
        if (cepLimpo.length !== 8) return;

        setBuscandoCepConjuge(true);
        try {
            const response = await fetch(`${API_URL}/proxy/cep/${cepLimpo}`);
            const data = await response.json();

            if (!data.erro) {
                setFormConjugeLogradouro(data.logradouro || '');
                setFormConjugeBairro(data.bairro || '');
                setFormConjugeCidade(data.localidade || '');
                setFormConjugeUf(data.uf || '');
                toast.success('Endereço do cônjuge encontrado!');
            } else {
                toast.error('CEP não encontrado');
            }
        } catch (error) {
            console.error('Erro ao buscar CEP do cônjuge:', error);
            toast.error('Erro ao buscar CEP');
        } finally {
            setBuscandoCepConjuge(false);
        }
    };

    // Buscar dados do CNPJ na BrasilAPI
    const buscarCnpj = async () => {
        const cnpjLimpo = formDocumento.replace(/\D/g, '');
        if (cnpjLimpo.length !== 14) {
            toast.error('CNPJ deve ter 14 dígitos');
            return;
        }

        setBuscandoCnpj(true);
        try {
            const response = await fetch(`${API_URL}/proxy/cnpj/${cnpjLimpo}`);

            if (response.ok) {
                const data = await response.json();

                // Preencher dados da empresa
                setFormRazaoSocial(data.razao_social || '');
                setFormNomeFantasia(data.nome_fantasia || '');
                setFormEmail(data.email || '');
                setFormTelefone(data.ddd_telefone_1 ? formatTelefone(data.ddd_telefone_1) : '');

                // Preencher endereço
                if (data.cep) {
                    setFormCep(formatCep(data.cep.toString()));
                }
                const tipoLogradouro = data.descricao_tipo_de_logradouro ? `${data.descricao_tipo_de_logradouro} ` : '';
                setFormLogradouro((tipoLogradouro + (data.logradouro || '')).trim());
                setFormNumero(data.numero || '');
                setFormComplemento(data.complemento || '');
                setFormBairro(data.bairro || '');
                setFormCidade(data.municipio || '');
                setFormUf(data.uf || '');

                toast.success('Dados do CNPJ carregados!');
            } else {
                const errorData = await response.json();
                toast.error(errorData.message || 'CNPJ não encontrado');
            }
        } catch (error) {
            console.error('Erro ao buscar CNPJ:', error);
            toast.error('Erro ao buscar dados do CNPJ');
        } finally {
            setBuscandoCnpj(false);
        }
    };

    const handleFileSelect = (tipoDocumento: string) => {
        setCurrentUploadField(tipoDocumento);
        fileInputRef.current?.click();
    };

    const handleFileUpload = async (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file || !parteId) {
            if (!parteId) {
                toast.error('Salve a parte antes de enviar documentos');
            }
            return;
        }

        // Validar tamanho (100MB)
        if (file.size > 100 * 1024 * 1024) {
            toast.error('Arquivo muito grande. Máximo: 100MB');
            return;
        }

        // Validar tipo
        const allowedTypes = ['application/pdf', 'image/jpeg', 'image/png', 'image/jpg'];
        if (!allowedTypes.includes(file.type)) {
            toast.error('Tipo de arquivo inválido. Use PDF, JPG ou PNG');
            return;
        }

        setUploadingDoc(currentUploadField);

        try {
            const formData = new FormData();
            formData.append('arquivo', file);
            formData.append('tipo_documento', currentUploadField);

            const response = await fetch(`${API_URL}/empresa/partes/${parteId}/upload-documento`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                },
                body: formData,
            });

            const data = await response.json();

            if (response.ok) {
                // Atualizar o campo correspondente
                switch (currentUploadField) {
                    case 'documento_rg_cnh':
                        setFormDocRgCnh(data.url);
                        break;
                    case 'documento_cartao_cnpj':
                        setFormDocCartaoCnpj(data.url);
                        break;
                    case 'documento_contrato_social':
                        setFormDocContratoSocial(data.url);
                        break;
                    case 'documento_representante':
                        setFormDocRepresentante(data.url);
                        break;
                }
                toast.success('Documento enviado com sucesso!');
            } else {
                toast.error(data.message || 'Erro ao enviar documento');
            }
        } catch (error) {
            console.error('Erro ao enviar documento:', error);
            toast.error('Erro ao enviar documento');
        } finally {
            setUploadingDoc(null);
            if (fileInputRef.current) {
                fileInputRef.current.value = '';
            }
        }
    };

    const handleSave = async () => {
        if (!formNomeFantasia && !formRazaoSocial) {
            toast.error('Informe o Nome Fantasia ou Razão Social');
            return;
        }

        setSaving(true);
        try {
            const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
            const url = parteId
                ? `${API_URL}/empresa/partes/${parteId}`
                : `${API_URL}/empresa/partes`;

            // Limpar formatação para salvar só números
            const body = {
                tipo: formTipo,
                documento: formDocumento.replace(/\D/g, '') || null,
                nome_fantasia: formNomeFantasia || null,
                razao_social: formRazaoSocial || null,
                email: formEmail || null,
                telefone: formTelefone.replace(/\D/g, '') || null,
                ativo: formAtivo,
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
                empresa_id: empresaAtiva.id,
            };

            const response = await fetch(url, {
                method: parteId ? 'PUT' : 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                    ...(empresaAtiva.id ? { 'X-Empresa-Id': String(empresaAtiva.id) } : {}),
                },
                body: JSON.stringify(body),
            });

            const data = await response.json();

            if (response.ok) {
                toast.success(data.message || (parteId ? 'Parte atualizada!' : 'Parte criada!'));
                setTimeout(() => {
                    onSalvar();
                }, 1000);
            } else {
                toast.error(data.message || 'Erro ao salvar parte');
            }
        } catch (error) {
            console.error('Erro ao salvar parte:', error);
            toast.error('Erro de conexão');
        } finally {
            setSaving(false);
        }
    };

    const handleRemoveDocument = async (fieldName: string, setterFn: (val: string) => void) => {
        if (!parteId) return;

        try {
            const response = await fetch(`${API_URL}/empresa/partes/${parteId}/remove-documento`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ tipo_documento: fieldName }),
            });

            const data = await response.json();

            if (response.ok) {
                setterFn('');
                toast.success('Documento removido com sucesso!');
            } else {
                toast.error(data.message || 'Erro ao remover documento');
            }
        } catch (error) {
            console.error('Erro ao remover documento:', error);
            toast.error('Erro de conexão');
        }
    };

    const handleDownloadDocument = async (fieldName: string) => {
        if (!parteId) return;

        try {
            const response = await fetch(`${API_URL}/empresa/partes/${parteId}/download-documento/${fieldName}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                },
            });

            if (!response.ok) {
                const data = await response.json();
                toast.error(data.message || 'Erro ao baixar documento');
                return;
            }

            // Obter o blob do arquivo
            const blob = await response.blob();

            // Obter nome do arquivo do header ou usar padrão
            const contentDisposition = response.headers.get('content-disposition');
            let filename = `documento_${fieldName}.pdf`;
            if (contentDisposition) {
                const match = contentDisposition.match(/filename="?([^";\s]+)"?/);
                if (match) filename = match[1];
            }

            // Criar link de download
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = filename;
            document.body.appendChild(a);
            a.click();
            window.URL.revokeObjectURL(url);
            document.body.removeChild(a);
        } catch (error) {
            console.error('Erro ao baixar documento:', error);
            toast.error('Erro ao baixar documento');
        }
    };

    const renderDocumentUpload = (label: string, fieldName: string, value: string, setterFn: (val: string) => void) => (
        <div className="rounded-lg border border-border bg-muted/30 p-4">
            <Label className="mb-3 block">{label}</Label>

            {value ? (
                <div className="flex items-center gap-3">
                    <div className="flex flex-1 items-center gap-2 rounded-md border border-border bg-card px-4 py-3">
                        <File size={18} className="text-primary" />
                        <span className="flex-1 truncate text-sm text-muted-foreground">Documento enviado</span>
                        <button
                            type="button"
                            onClick={() => handleDownloadDocument(fieldName)}
                            className="flex items-center gap-1 text-sm font-medium text-primary hover:underline"
                        >
                            <Upload size={14} className="rotate-180" />
                            Baixar
                        </button>
                    </div>
                    <button
                        type="button"
                        onClick={() => handleRemoveDocument(fieldName, setterFn)}
                        className="rounded-md p-2 text-destructive transition-colors hover:bg-destructive/10"
                        title="Remover documento"
                    >
                        <Trash2 size={18} />
                    </button>
                </div>
            ) : (
                <button
                    type="button"
                    onClick={() => handleFileSelect(fieldName)}
                    disabled={!parteId || uploadingDoc === fieldName}
                    className="flex w-full items-center justify-center gap-2 rounded-lg border-2 border-dashed border-border px-4 py-4 text-muted-foreground transition-all hover:border-primary hover:bg-primary/5 hover:text-primary disabled:cursor-not-allowed disabled:opacity-50"
                >
                    {uploadingDoc === fieldName ? (
                        <Loader2 size={20} className="animate-spin" />
                    ) : (
                        <Upload size={20} />
                    )}
                    <span className="text-sm font-medium">
                        {!parteId ? 'Salve a parte primeiro' : 'Clique para enviar (PDF, JPG, PNG - Max: 100MB)'}
                    </span>
                </button>
            )}
        </div>
    );

    const tabs = [
        { id: 'dados', label: 'Dados Básicos', icon: formTipo === 'pf' ? User : Building2 },
        { id: 'endereco', label: 'Endereço', icon: MapPin },
        { id: 'representante', label: 'Representante Legal', icon: Users },
        ...(formTipo === 'pf' ? [{ id: 'conjuge', label: 'Estado Civil / Cônjuge', icon: Heart }] : []),
        { id: 'documentos', label: 'Documentos', icon: FileText },
    ];

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-muted-foreground" />
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Hidden file input */}
            <input
                ref={fileInputRef}
                type="file"
                accept=".pdf,.jpg,.jpeg,.png"
                onChange={handleFileUpload}
                className="hidden"
            />

            {/* Header */}
            <PageHeader
                level="section"
                onBack={onVoltar}
                title={parteId ? 'Editar Parte' : 'Nova Parte'}
                description={parteId ? 'Atualize as informações' : 'Cadastre uma nova parte'}
            />

            {/* Tipo Toggle */}
            <div className="rounded-lg border border-border bg-card p-4 shadow-sm">
                <div className="flex gap-3">
                    <button
                        type="button"
                        onClick={() => { setFormTipo('pf'); setFormDocumento(''); }}
                        className={cn(
                            'flex flex-1 items-center justify-center gap-3 rounded-lg px-6 py-3.5 font-semibold transition-all',
                            formTipo === 'pf' ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground hover:bg-muted/70'
                        )}
                    >
                        <User size={18} />
                        Pessoa Física (PF)
                    </button>
                    <button
                        type="button"
                        onClick={() => { setFormTipo('pj'); setFormDocumento(''); }}
                        className={cn(
                            'flex flex-1 items-center justify-center gap-3 rounded-lg px-6 py-3.5 font-semibold transition-all',
                            formTipo === 'pj' ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground hover:bg-muted/70'
                        )}
                    >
                        <Building2 size={18} />
                        Pessoa Jurídica (PJ)
                    </button>
                </div>
            </div>

            {/* Tabs */}
            <div className="overflow-hidden rounded-lg border border-border bg-card shadow-sm">
                <div className="flex overflow-x-auto border-b border-border">
                    {tabs.map(tab => (
                        <button
                            key={tab.id}
                            onClick={() => setActiveTab(tab.id as typeof activeTab)}
                            className={cn(
                                'flex items-center gap-2 whitespace-nowrap px-6 py-3.5 text-sm font-semibold transition-all',
                                activeTab === tab.id ? 'border-b-2 border-primary bg-primary/5 text-primary' : 'text-muted-foreground hover:bg-muted/50 hover:text-foreground'
                            )}
                        >
                            <tab.icon size={16} />
                            {tab.label}
                        </button>
                    ))}
                </div>

                <div className="p-6">
                    {/* Tab: Dados Básicos */}
                    {activeTab === 'dados' && (
                        <div className="space-y-4">
                            <div className="grid gap-4 md:grid-cols-2">
                                <div className="space-y-2">
                                    <Label>{formTipo === 'pf' ? 'CPF' : 'CNPJ'}</Label>
                                    <div className="relative">
                                        <Input
                                            type="text"
                                            value={formDocumento}
                                            onChange={e => setFormDocumento(formatDocumento(e.target.value, formTipo))}
                                            className="h-11 pr-11 font-mono"
                                            placeholder={formTipo === 'pf' ? '000.000.000-00' : '00.000.000/0000-00'}
                                            maxLength={formTipo === 'pf' ? 14 : 18}
                                        />
                                        {formTipo === 'pj' && (
                                            <button
                                                type="button"
                                                onClick={buscarCnpj}
                                                disabled={buscandoCnpj || formDocumento.replace(/\D/g, '').length !== 14}
                                                className="absolute right-2 top-1/2 -translate-y-1/2 rounded-md p-1.5 text-muted-foreground transition-colors hover:text-primary disabled:opacity-50"
                                                title="Buscar dados do CNPJ"
                                            >
                                                {buscandoCnpj ? (
                                                    <Loader2 size={18} className="animate-spin" />
                                                ) : (
                                                    <Search size={18} />
                                                )}
                                            </button>
                                        )}
                                    </div>
                                    {formTipo === 'pj' && (
                                        <p className="text-xs text-muted-foreground">Digite o CNPJ e clique na lupa para buscar dados</p>
                                    )}
                                </div>
                                <div className="flex items-center gap-4 pt-6">
                                    <label className="flex items-center gap-2.5 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={formAtivo}
                                            onChange={e => setFormAtivo(e.target.checked)}
                                            className="size-4 rounded border-input text-primary focus:ring-ring"
                                        />
                                        <span className="text-sm font-medium">Ativo</span>
                                    </label>
                                </div>
                            </div>

                            <div className="grid gap-4 md:grid-cols-2">
                                <div className="space-y-2">
                                    <Label>{formTipo === 'pf' ? 'Nome Completo *' : 'Nome Fantasia'}</Label>
                                    <Input
                                        type="text"
                                        value={formNomeFantasia}
                                        onChange={e => setFormNomeFantasia(e.target.value)}
                                        placeholder={formTipo === 'pf' ? 'Nome completo' : 'Nome fantasia'}
                                        className="h-11"
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label>{formTipo === 'pj' ? 'Razão Social *' : 'Nome Alternativo'}</Label>
                                    <Input
                                        type="text"
                                        value={formRazaoSocial}
                                        onChange={e => setFormRazaoSocial(e.target.value)}
                                        placeholder={formTipo === 'pj' ? 'Razão social' : 'Nome alternativo (opcional)'}
                                        className="h-11"
                                    />
                                </div>
                            </div>

                            <div className="grid gap-4 md:grid-cols-2">
                                <div className="space-y-2">
                                    <Label>Email</Label>
                                    <Input
                                        type="email"
                                        value={formEmail}
                                        onChange={e => setFormEmail(e.target.value)}
                                        placeholder="email@exemplo.com"
                                        className="h-11"
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label>Telefone</Label>
                                    <Input
                                        type="tel"
                                        value={formTelefone}
                                        onChange={e => setFormTelefone(formatTelefone(e.target.value))}
                                        placeholder="(00) 00000-0000"
                                        maxLength={15}
                                        className="h-11"
                                    />
                                </div>
                            </div>

                            {formTipo === 'pf' && (
                                <div className="grid gap-4 md:grid-cols-2">
                                    <div className="space-y-2">
                                        <Label>Profissão</Label>
                                        <Input
                                            type="text"
                                            value={formProfissao}
                                            onChange={e => setFormProfissao(e.target.value)}
                                            placeholder="Ex: Advogado, Empresário"
                                            className="h-11"
                                        />
                                    </div>
                                    <div className="space-y-2">
                                        <Label>Nacionalidade</Label>
                                        <Input
                                            type="text"
                                            value={formNacionalidade}
                                            onChange={e => setFormNacionalidade(e.target.value)}
                                            placeholder="Ex: Brasileiro(a)"
                                            className="h-11"
                                        />
                                    </div>
                                </div>
                            )}
                        </div>
                    )}

                    {/* Tab: Endereço */}
                    {activeTab === 'endereco' && (
                        <div className="space-y-4">
                            <div className="grid gap-4 md:grid-cols-3">
                                <div className="space-y-2">
                                    <Label>CEP</Label>
                                    <div className="relative">
                                        <Input
                                            type="text"
                                            value={formCep}
                                            onChange={e => setFormCep(formatCep(e.target.value))}
                                            onBlur={buscarCep}
                                            className="h-11 pr-11"
                                            placeholder="00000-000"
                                            maxLength={9}
                                        />
                                        <button
                                            type="button"
                                            onClick={buscarCep}
                                            disabled={buscandoCep || formCep.replace(/\D/g, '').length !== 8}
                                            className="absolute right-2 top-1/2 -translate-y-1/2 rounded-md p-1.5 text-muted-foreground transition-colors hover:text-primary disabled:opacity-50"
                                            title="Buscar CEP"
                                        >
                                            {buscandoCep ? (
                                                <Loader2 size={18} className="animate-spin" />
                                            ) : (
                                                <Search size={18} />
                                            )}
                                        </button>
                                    </div>
                                </div>
                                <div className="space-y-2 md:col-span-2">
                                    <Label>Logradouro</Label>
                                    <Input
                                        type="text"
                                        value={formLogradouro}
                                        onChange={e => setFormLogradouro(e.target.value)}
                                        placeholder="Rua, Av, etc"
                                        className="h-11"
                                    />
                                </div>
                            </div>

                            <div className="grid gap-4 md:grid-cols-4">
                                <div className="space-y-2">
                                    <Label>Número</Label>
                                    <Input
                                        type="text"
                                        value={formNumero}
                                        onChange={e => setFormNumero(e.target.value)}
                                        placeholder="123"
                                        className="h-11"
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label>Complemento</Label>
                                    <Input
                                        type="text"
                                        value={formComplemento}
                                        onChange={e => setFormComplemento(e.target.value)}
                                        placeholder="Apto, Sala"
                                        className="h-11"
                                    />
                                </div>
                                <div className="space-y-2 md:col-span-2">
                                    <Label>Bairro</Label>
                                    <Input
                                        type="text"
                                        value={formBairro}
                                        onChange={e => setFormBairro(e.target.value)}
                                        placeholder="Bairro"
                                        className="h-11"
                                    />
                                </div>
                            </div>

                            <div className="grid gap-4 md:grid-cols-2">
                                <div className="space-y-2">
                                    <Label>Cidade</Label>
                                    <Input
                                        type="text"
                                        value={formCidade}
                                        onChange={e => setFormCidade(e.target.value)}
                                        placeholder="Cidade"
                                        className="h-11"
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label>UF</Label>
                                    <select
                                        value={formUf}
                                        onChange={e => setFormUf(e.target.value)}
                                        className={NATIVE_SELECT_CLASS}
                                    >
                                        <option value="">Selecione</option>
                                        {UF_OPTIONS.map(uf => (
                                            <option key={uf} value={uf}>{uf}</option>
                                        ))}
                                    </select>
                                </div>
                            </div>
                        </div>
                    )}

                    {/* Tab: Representante Legal */}
                    {activeTab === 'representante' && (
                        <div className="space-y-4">
                            <div className="mb-4 rounded-lg border border-border bg-muted/50 p-4 text-sm text-muted-foreground">
                                <strong className="text-foreground">Representante Legal:</strong> Pessoa física autorizada a representar a parte em contratos e documentos.
                            </div>

                            <div className="grid gap-4 md:grid-cols-2">
                                <div className="space-y-2">
                                    <Label>Nome do Representante</Label>
                                    <Input
                                        type="text"
                                        value={formRepresentanteNome}
                                        onChange={e => setFormRepresentanteNome(e.target.value)}
                                        placeholder="Nome completo"
                                        className="h-11"
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label>CPF do Representante</Label>
                                    <Input
                                        type="text"
                                        value={formDocumentoRepresentante}
                                        onChange={e => setFormDocumentoRepresentante(formatCpf(e.target.value))}
                                        placeholder="000.000.000-00"
                                        maxLength={14}
                                        className="h-11 font-mono"
                                    />
                                </div>
                            </div>

                            <div className="grid gap-4 md:grid-cols-2">
                                <div className="space-y-2">
                                    <Label>Email do Representante</Label>
                                    <Input
                                        type="email"
                                        value={formEmailRepresentante}
                                        onChange={e => setFormEmailRepresentante(e.target.value)}
                                        placeholder="email@exemplo.com"
                                        className="h-11"
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label>Telefone do Representante</Label>
                                    <Input
                                        type="tel"
                                        value={formTelefoneRepresentante}
                                        onChange={e => setFormTelefoneRepresentante(formatTelefone(e.target.value))}
                                        placeholder="(00) 00000-0000"
                                        maxLength={15}
                                        className="h-11"
                                    />
                                </div>
                            </div>
                        </div>
                    )}

                    {/* Tab: Estado Civil / Cônjuge (apenas PF) */}
                    {activeTab === 'conjuge' && formTipo === 'pf' && (
                        <div className="space-y-4">
                            <div className="mb-4 rounded-lg border border-border bg-muted/50 p-4 text-sm text-muted-foreground">
                                <strong className="text-foreground">Estado civil e cônjuge:</strong> usados em variáveis de modelos e como signatário opcional.
                            </div>

                            <div className="grid gap-4 md:grid-cols-2">
                                <div className="space-y-2">
                                    <Label>Estado Civil</Label>
                                    <Select
                                        isClearable
                                        placeholder="Pesquise ou selecione..."
                                        noOptionsMessage={() => 'Nenhum estado civil encontrado'}
                                        options={ESTADOS_CIVIS.map(ec => ({ value: ec, label: ec }))}
                                        value={formEstadoCivil ? { value: formEstadoCivil, label: formEstadoCivil } : null}
                                        onChange={opt => setFormEstadoCivil((opt as { value: string } | null)?.value || '')}
                                        menuPortalTarget={typeof document !== 'undefined' ? document.body : undefined}
                                        menuPosition="fixed"
                                        styles={SELECT_STYLES}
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
                                            menuPortalTarget={typeof document !== 'undefined' ? document.body : undefined}
                                            menuPosition="fixed"
                                            styles={SELECT_STYLES}
                                        />
                                    </div>
                                )}
                            </div>

                            <div className="pt-2">
                                <label className="flex items-center gap-2.5 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={formConjuge}
                                        onChange={e => setFormConjuge(e.target.checked)}
                                        className="size-4 rounded border-input text-primary focus:ring-ring"
                                    />
                                    <span className="text-sm font-medium">Possui cônjuge?</span>
                                </label>
                            </div>

                            {formConjuge && (
                                <div className="space-y-4 rounded-lg border border-border bg-muted/30 p-4">
                                    <div className="grid gap-4 md:grid-cols-2">
                                        <div className="space-y-2">
                                            <Label>Nome do Cônjuge</Label>
                                            <Input
                                                type="text"
                                                value={formConjugeNome}
                                                onChange={e => setFormConjugeNome(e.target.value)}
                                                placeholder="Nome completo"
                                                className="h-11"
                                            />
                                        </div>
                                        <div className="space-y-2">
                                            <Label>CPF do Cônjuge</Label>
                                            <Input
                                                type="text"
                                                value={formConjugeDocumento}
                                                onChange={e => setFormConjugeDocumento(formatCpf(e.target.value))}
                                                placeholder="000.000.000-00"
                                                maxLength={14}
                                                className="h-11 font-mono"
                                            />
                                        </div>
                                    </div>

                                    <div className="grid gap-4 md:grid-cols-2">
                                        <div className="space-y-2">
                                            <Label>Email do Cônjuge</Label>
                                            <Input
                                                type="email"
                                                value={formConjugeEmail}
                                                onChange={e => setFormConjugeEmail(e.target.value)}
                                                placeholder="email@exemplo.com"
                                                className="h-11"
                                            />
                                        </div>
                                        <div className="space-y-2">
                                            <Label>Telefone do Cônjuge</Label>
                                            <Input
                                                type="tel"
                                                value={formConjugeTelefone}
                                                onChange={e => setFormConjugeTelefone(formatTelefone(e.target.value))}
                                                placeholder="(00) 00000-0000"
                                                maxLength={15}
                                                className="h-11"
                                            />
                                        </div>
                                    </div>

                                    <div className="grid gap-4 md:grid-cols-2">
                                        <div className="space-y-2">
                                            <Label>Profissão do Cônjuge</Label>
                                            <Input
                                                type="text"
                                                value={formConjugeProfissao}
                                                onChange={e => setFormConjugeProfissao(e.target.value)}
                                                placeholder="Ex: Médica"
                                                className="h-11"
                                            />
                                        </div>
                                        <div className="space-y-2">
                                            <Label>Nacionalidade do Cônjuge</Label>
                                            <Input
                                                type="text"
                                                value={formConjugeNacionalidade}
                                                onChange={e => setFormConjugeNacionalidade(e.target.value)}
                                                placeholder="Ex: Brasileiro(a)"
                                                className="h-11"
                                            />
                                        </div>
                                    </div>

                                    <div className="pt-2">
                                        <label className="flex items-center gap-2.5 cursor-pointer">
                                            <input
                                                type="checkbox"
                                                checked={formConjugeEnderecoDiferente}
                                                onChange={e => setFormConjugeEnderecoDiferente(e.target.checked)}
                                                className="size-4 rounded border-input text-primary focus:ring-ring"
                                            />
                                            <span className="text-sm font-medium">Cônjuge possui endereço diferente</span>
                                        </label>
                                    </div>

                                    {formConjugeEnderecoDiferente && (
                                        <div className="space-y-4 rounded-lg border border-border bg-card p-4">
                                            <div className="grid gap-4 md:grid-cols-3">
                                                <div className="space-y-2">
                                                    <Label>CEP</Label>
                                                    <div className="relative">
                                                        <Input
                                                            type="text"
                                                            value={formConjugeCep}
                                                            onChange={e => setFormConjugeCep(formatCep(e.target.value))}
                                                            onBlur={buscarCepConjuge}
                                                            className="h-11 pr-11"
                                                            placeholder="00000-000"
                                                            maxLength={9}
                                                        />
                                                        <button
                                                            type="button"
                                                            onClick={buscarCepConjuge}
                                                            disabled={buscandoCepConjuge || formConjugeCep.replace(/\D/g, '').length !== 8}
                                                            className="absolute right-2 top-1/2 -translate-y-1/2 rounded-md p-1.5 text-muted-foreground transition-colors hover:text-primary disabled:opacity-50"
                                                            title="Buscar CEP"
                                                        >
                                                            {buscandoCepConjuge ? <Loader2 size={18} className="animate-spin" /> : <Search size={18} />}
                                                        </button>
                                                    </div>
                                                </div>
                                                <div className="space-y-2 md:col-span-2">
                                                    <Label>Logradouro</Label>
                                                    <Input
                                                        type="text"
                                                        value={formConjugeLogradouro}
                                                        onChange={e => setFormConjugeLogradouro(e.target.value)}
                                                        placeholder="Rua, Av, etc"
                                                        className="h-11"
                                                    />
                                                </div>
                                            </div>

                                            <div className="grid gap-4 md:grid-cols-4">
                                                <div className="space-y-2">
                                                    <Label>Número</Label>
                                                    <Input
                                                        type="text"
                                                        value={formConjugeNumero}
                                                        onChange={e => setFormConjugeNumero(e.target.value)}
                                                        placeholder="123"
                                                        className="h-11"
                                                    />
                                                </div>
                                                <div className="space-y-2">
                                                    <Label>Complemento</Label>
                                                    <Input
                                                        type="text"
                                                        value={formConjugeComplemento}
                                                        onChange={e => setFormConjugeComplemento(e.target.value)}
                                                        placeholder="Apto, Sala"
                                                        className="h-11"
                                                    />
                                                </div>
                                                <div className="space-y-2 md:col-span-2">
                                                    <Label>Bairro</Label>
                                                    <Input
                                                        type="text"
                                                        value={formConjugeBairro}
                                                        onChange={e => setFormConjugeBairro(e.target.value)}
                                                        placeholder="Bairro"
                                                        className="h-11"
                                                    />
                                                </div>
                                            </div>

                                            <div className="grid gap-4 md:grid-cols-2">
                                                <div className="space-y-2">
                                                    <Label>Cidade</Label>
                                                    <Input
                                                        type="text"
                                                        value={formConjugeCidade}
                                                        onChange={e => setFormConjugeCidade(e.target.value)}
                                                        placeholder="Cidade"
                                                        className="h-11"
                                                    />
                                                </div>
                                                <div className="space-y-2">
                                                    <Label>UF</Label>
                                                    <select
                                                        value={formConjugeUf}
                                                        onChange={e => setFormConjugeUf(e.target.value)}
                                                        className={NATIVE_SELECT_CLASS}
                                                    >
                                                        <option value="">Selecione</option>
                                                        {UF_OPTIONS.map(uf => (
                                                            <option key={uf} value={uf}>{uf}</option>
                                                        ))}
                                                    </select>
                                                </div>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>
                    )}

                    {/* Tab: Documentos */}
                    {activeTab === 'documentos' && (
                        <div className="space-y-4">
                            <div className="mb-4 rounded-lg border border-border bg-muted/50 p-4 text-sm text-muted-foreground">
                                <strong className="text-foreground">Documentos:</strong> {parteId ? 'Faça upload dos documentos. Formatos: PDF, JPG, PNG' : 'Salve a parte primeiro para poder enviar documentos.'}
                            </div>

                            {formTipo === 'pf' ? (
                                renderDocumentUpload('RG ou CNH', 'documento_rg_cnh', formDocRgCnh, setFormDocRgCnh)
                            ) : (
                                <>
                                    {renderDocumentUpload('Cartão CNPJ', 'documento_cartao_cnpj', formDocCartaoCnpj, setFormDocCartaoCnpj)}
                                    {renderDocumentUpload('Contrato Social', 'documento_contrato_social', formDocContratoSocial, setFormDocContratoSocial)}
                                </>
                            )}

                            {renderDocumentUpload('Documento do Representante', 'documento_representante', formDocRepresentante, setFormDocRepresentante)}
                        </div>
                    )}
                </div>

                {/* Footer */}
                <div className="flex justify-end gap-3 border-t border-border bg-muted/30 px-6 py-4">
                    <Button variant="outline" onClick={onVoltar}>
                        Cancelar
                    </Button>
                    <Button onClick={handleSave} disabled={saving || (!formNomeFantasia && !formRazaoSocial)}>
                        {saving && <Loader2 size={16} className="animate-spin" />}
                        {parteId ? 'Salvar Alterações' : 'Criar Parte'}
                    </Button>
                </div>
            </div>
        </div>
    );
};

export default ParteFormPage;
