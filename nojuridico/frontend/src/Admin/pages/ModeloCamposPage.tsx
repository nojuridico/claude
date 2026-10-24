import React, { useState, useEffect } from 'react';
import { Settings, Save, Loader2, Plus, Trash2, GripVertical, RefreshCw } from 'lucide-react';
import { modeloAdminService } from '../services/api';
import { useToast } from '../components/ToastProvider';
import { Button } from '../../components/ui/button';
import { Card, CardContent } from '../../components/ui/card';
import { Label } from '../../components/ui/label';
import { Alert, AlertDescription } from '../../components/ui/alert';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';
import type { TipoCampoModelo } from '../../lib/modeloCampoTipos';
import {
    TIPOS_FIELD_MODELO,
    TIPOS_COM_OPCOES,
    validarOpcoesEFormula,
    camposReferenciaveis,
    aplicarResetAoTrocarTipo,
} from '../../lib/modeloCampoTipos';

interface Campo {
    id?: number;
    variavel: string;
    label: string;
    texto_ajuda?: string | null;
    tipo: TipoCampoModelo;
    mascara: 'nenhuma' | 'cpf' | 'cnpj' | 'cep' | 'telefone' | 'celular' | 'moeda';
    tamanho: number;
    obrigatorio: boolean;
    origem: 'avulsa' | 'sistema';
    tabela_origem: string | null;
    campo_origem: string | null;
    papel_parte: string | null;
    opcoes?: string[] | null;
    formula?: string | null;
    valor_padrao: string | null;
    ordem: number;
}

// Tipos cuja definicao nao depende de mascara de digitacao.
const TIPOS_SEM_MASCARA: TipoCampoModelo[] = ['select', 'multiselect', 'checkbox', 'radio', 'percentual', 'calculado'];

interface ModeloCamposPageProps {
    modeloId: number;
    onBack: () => void;
}

const selectClassName = 'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-50';
const inputClassName = 'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-50 placeholder:text-muted-foreground';

const ModeloCamposPage: React.FC<ModeloCamposPageProps> = ({ modeloId, onBack }) => {
    const toast = useToast();
    const [modelo, setModelo] = useState<any>(null);
    const [campos, setCampos] = useState<Campo[]>([]);
    const [loading, setLoading] = useState(true);
    const [salvando, setSalvando] = useState(false);
    const [propagando, setPropagando] = useState(false);
    const [copiasCount, setCopiasCount] = useState(0);

    useEffect(() => {
        carregarModelo();
    }, [modeloId]);

    const carregarModelo = async () => {
        setLoading(true);
        try {
            const r = await modeloAdminService.get(modeloId);
            setModelo(r.data);
            setCampos(r.data.campos || []);
            setCopiasCount(r.data.copias_count || 0);
        } catch (e) {
            toast.error('Erro', 'Não foi possível carregar o modelo');
            onBack();
        } finally {
            setLoading(false);
        }
    };

    const adicionarCampo = () => {
        setCampos([...campos, {
            variavel: '',
            label: '',
            tipo: 'texto',
            mascara: 'nenhuma',
            tamanho: 50,
            obrigatorio: true,
            origem: 'avulsa',
            tabela_origem: null,
            campo_origem: null,
            papel_parte: null,
            valor_padrao: null,
            ordem: campos.length,
        }]);
    };

    const removerCampo = (index: number) => {
        setCampos(campos.filter((_, i) => i !== index));
    };

    const atualizarCampo = (index: number, field: keyof Campo, value: any) => {
        const novos = [...campos];
        if (field === 'tipo') {
            novos[index] = aplicarResetAoTrocarTipo(novos[index], value as TipoCampoModelo);
        } else {
            novos[index] = { ...novos[index], [field]: value };
        }
        if (field === 'origem' && value === 'avulsa') {
            novos[index].tabela_origem = null;
            novos[index].campo_origem = null;
            novos[index].papel_parte = null;
        }
        setCampos(novos);
    };

    const atualizarOpcaoCampo = (index: number, opcaoIndex: number, valor: string) => {
        const novos = [...campos];
        const opcoes = [...(novos[index].opcoes || [])];
        opcoes[opcaoIndex] = valor;
        novos[index] = { ...novos[index], opcoes };
        setCampos(novos);
    };

    const adicionarOpcaoCampo = (index: number) => {
        const novos = [...campos];
        novos[index] = { ...novos[index], opcoes: [...(novos[index].opcoes || []), ''] };
        setCampos(novos);
    };

    const removerOpcaoCampo = (index: number, opcaoIndex: number) => {
        const novos = [...campos];
        novos[index] = { ...novos[index], opcoes: (novos[index].opcoes || []).filter((_, i) => i !== opcaoIndex) };
        setCampos(novos);
    };

    const handleSave = async () => {
        for (const c of campos) {
            if (!c.variavel.trim()) {
                toast.error('Erro', 'Todas as variáveis devem ter um nome');
                return;
            }
            if (!c.label.trim()) {
                toast.error('Erro', 'Todos os campos devem ter um label');
                return;
            }
        }
        const erroOpcoesOuFormula = validarOpcoesEFormula(campos);
        if (erroOpcoesOuFormula) {
            toast.error('Erro', erroOpcoesOuFormula);
            return;
        }
        setSalvando(true);
        try {
            const r = await modeloAdminService.salvarCampos(modeloId, campos);
            setCampos(r.data.campos || campos);
            toast.success('Salvo', 'Campos salvos com sucesso');

            if (copiasCount > 0) {
                if (confirm(`Este modelo está em uso por ${copiasCount} empresa(s). Propagar os campos atualizados para essas cópias agora? (sobrescreve campos existentes)`)) {
                    await propagarAgora();
                }
            }
        } catch (e: any) {
            toast.error('Erro', e.response?.data?.message || 'Erro ao salvar campos');
        } finally {
            setSalvando(false);
        }
    };

    const propagarAgora = async () => {
        setPropagando(true);
        try {
            const r = await modeloAdminService.propagarAtualizacao(modeloId);
            toast.success('Propagado', r.data.message || 'Cópias atualizadas');
        } catch (e: any) {
            toast.error('Erro', e.response?.data?.message || 'Erro ao propagar atualização');
        } finally {
            setPropagando(false);
        }
    };

    // Este editor permite escolher 'Assinatura' manualmente (diferente do
    // fluxo por extração de DOCX, que a detecta pelo nome da variável), por
    // isso o tipo é adicionado à lista compartilhada em vez de removido.
    const tiposField = [...TIPOS_FIELD_MODELO, { value: 'assinatura' as const, label: 'Assinatura' }];

    const mascarasField = [
        { value: 'nenhuma', label: 'Nenhuma' },
        { value: 'cpf', label: 'CPF' },
        { value: 'cnpj', label: 'CNPJ' },
        { value: 'cep', label: 'CEP' },
        { value: 'telefone', label: 'Telefone' },
        { value: 'celular', label: 'Celular' },
        { value: 'moeda', label: 'Moeda' },
    ];

    const tamanhosField = [
        { value: 25, label: '25%' },
        { value: 33, label: '33%' },
        { value: 50, label: '50%' },
        { value: 66, label: '66%' },
        { value: 75, label: '75%' },
        { value: 100, label: '100%' },
    ];

    const tabelasOrigem = [
        { value: 'partes', label: 'Partes' },
        { value: 'procuracoes', label: 'Procurações' },
        { value: 'certidoes', label: 'Certidões' },
    ];

    const papeisPartes = Array.from({ length: 15 }, (_, i) => ({
        value: `PARTE_${i + 1}`,
        label: `Parte ${i + 1}`,
    }));

    const camposPartes = [
        { value: 'tipo', label: 'Tipo (PF/PJ)' },
        { value: 'documento', label: 'CPF/CNPJ' },
        { value: 'nome_fantasia', label: 'Nome Fantasia' },
        { value: 'razao_social', label: 'Razão Social' },
        { value: 'representante_legal_nome', label: 'Nome do Representante' },
        { value: 'documento_representante_legal', label: 'CPF do Representante' },
        { value: 'email_representante', label: 'Email do Representante' },
        { value: 'telefone_representante', label: 'Telefone do Representante' },
        { value: 'estado_civil', label: 'Estado Civil' },
        { value: 'regime_casamento', label: 'Regime de Casamento' },
        { value: 'profissao', label: 'Profissão' },
        { value: 'nacionalidade', label: 'Nacionalidade' },
        { value: 'cep', label: 'CEP' },
        { value: 'logradouro', label: 'Logradouro' },
        { value: 'numero', label: 'Número' },
        { value: 'bairro', label: 'Bairro' },
        { value: 'cidade', label: 'Cidade' },
        { value: 'uf', label: 'UF' },
        { value: 'complemento', label: 'Complemento' },
        { value: 'email', label: 'Email' },
        { value: 'telefone', label: 'Telefone' },
        { value: 'conjuge_nome', label: 'Cônjuge - Nome' },
        { value: 'conjuge_documento', label: 'Cônjuge - CPF' },
        { value: 'conjuge_email', label: 'Cônjuge - Email' },
        { value: 'conjuge_telefone', label: 'Cônjuge - Telefone' },
        { value: 'conjuge_nacionalidade', label: 'Cônjuge - Nacionalidade' },
        { value: 'conjuge_profissao', label: 'Cônjuge - Profissão' },
        { value: 'conjuge_cep', label: 'Cônjuge - CEP' },
        { value: 'conjuge_logradouro', label: 'Cônjuge - Logradouro' },
        { value: 'conjuge_numero', label: 'Cônjuge - Número' },
        { value: 'conjuge_complemento', label: 'Cônjuge - Complemento' },
        { value: 'conjuge_bairro', label: 'Cônjuge - Bairro' },
        { value: 'conjuge_cidade', label: 'Cônjuge - Cidade' },
        { value: 'conjuge_uf', label: 'Cônjuge - UF' },
    ];

    if (loading) {
        return (
            <div className="flex items-center justify-center h-64">
                <Loader2 size={32} className="animate-spin text-primary" />
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                level="section"
                onBack={onBack}
                title="Configurar Campos"
                description={`Modelo: ${modelo?.nome || ''}`}
                actions={
                    <Button variant="outline" onClick={adicionarCampo} className="whitespace-nowrap">
                        <Plus size={16} /> Adicionar Campo
                    </Button>
                }
            />

            {copiasCount > 0 && (
                <Alert className="border-warning/30 bg-warning/10 text-warning [&>svg]:text-warning">
                    <RefreshCw />
                    <AlertDescription className="text-warning">
                        <p className="font-semibold">Em uso por {copiasCount} empresa(s).</p>
                        <p className="mt-1 text-xs opacity-90">
                            Após salvar os campos, você poderá propagar essa configuração para as cópias existentes.
                        </p>
                    </AlertDescription>
                </Alert>
            )}

            {/* Variáveis do Sistema (referência) */}
            <Card className="shadow-none">
                <CardContent className="p-4">
                    <details className="group">
                        <summary className="flex cursor-pointer list-none items-center justify-between">
                            <div className="flex flex-wrap items-center gap-2">
                                <Settings size={16} className="text-muted-foreground" />
                                <span className="text-sm font-semibold">Variáveis Automáticas do Sistema</span>
                                <span className="rounded-full bg-muted px-2 py-0.5 text-xs text-muted-foreground">Clique para expandir</span>
                            </div>
                        </summary>
                        <div className="mt-4 space-y-4">
                            <p className="text-sm text-muted-foreground">
                                Use estas variáveis no DOCX. Elas serão substituídas automaticamente ao gerar o documento na empresa.
                            </p>
                            <div className="rounded-lg border border-warning/30 bg-warning/10 p-3">
                                <p className="text-xs text-warning">
                                    <strong>Dica:</strong> Para assinaturas digitais, use <code className="rounded bg-warning/15 px-1">{`{{ASSINATURA_1}}`}</code> até <code className="rounded bg-warning/15 px-1">{`{{ASSINATURA_6}}`}</code>. Para rubricas, use <code className="rounded bg-warning/15 px-1">{`{{RUBRICA_1}}`}</code> até <code className="rounded bg-warning/15 px-1">{`{{RUBRICA_6}}`}</code>. O número indica a ordem do signatário (1º, 2º...) — no DocuSign, o campo já é posicionado automaticamente nesse ponto do texto.
                                </p>
                            </div>
                            <div className="grid grid-cols-1 gap-3 md:grid-cols-2 lg:grid-cols-3">
                                {Array.from({ length: 15 }, (_, i) => i + 1).map(num => (
                                    <div key={num} className="rounded-lg border border-border p-3">
                                        <h4 className="mb-2 text-sm font-semibold">PARTE {num}</h4>
                                        <div className="space-y-1 font-mono text-xs">
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_nome}}`}</span> - Nome/Razão Social</p>
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_documento}}`}</span> - CPF/CNPJ</p>
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_logradouro}}`}</span> - Endereço</p>
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_cidade}}`}</span> - Cidade</p>
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_uf}}`}</span> - UF</p>
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_email}}`}</span> - Email</p>
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_telefone}}`}</span> - Telefone</p>
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_estado_civil}}`}</span> - Estado civil</p>
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_regime_casamento}}`}</span> - Regime de casamento</p>
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_conjuge_nome}}`}</span> - Cônjuge</p>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </details>
                </CardContent>
            </Card>

            {/* Lista de campos */}
            <div className="space-y-4">
                {campos.length === 0 ? (
                    <Card className="shadow-none">
                        <CardContent className="p-12 text-center">
                            <Settings className="mx-auto mb-4 text-muted-foreground/40" size={48} />
                            <p className="font-medium text-muted-foreground">Nenhum campo configurado</p>
                            <p className="mt-1 text-sm text-muted-foreground">Adicione campos que serão preenchidos ao gerar o documento</p>
                            <Button onClick={adicionarCampo} className="mx-auto mt-4">
                                <Plus size={16} /> Adicionar Campo
                            </Button>
                        </CardContent>
                    </Card>
                ) : (
                    campos.map((campo, index) => (
                        <Card key={index} className="shadow-none">
                            <CardContent className="p-4">
                                <div className="flex items-start gap-4">
                                    <div className="cursor-move p-2 text-muted-foreground">
                                        <GripVertical size={18} />
                                    </div>

                                    <div className="grid flex-1 grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
                                        <div className="space-y-1.5">
                                            <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Variável no DOCX</Label>
                                            <input
                                                type="text"
                                                value={campo.variavel}
                                                onChange={e => atualizarCampo(index, 'variavel', e.target.value)}
                                                placeholder="nome_variavel"
                                                className={cn(inputClassName, 'font-mono')}
                                            />
                                        </div>

                                        <div className="space-y-1.5">
                                            <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Label no Formulário</Label>
                                            <input
                                                type="text"
                                                value={campo.label}
                                                onChange={e => atualizarCampo(index, 'label', e.target.value)}
                                                placeholder="Nome do Campo"
                                                className={inputClassName}
                                            />
                                        </div>

                                        <div className="space-y-1.5">
                                            <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Tipo</Label>
                                            <select
                                                value={campo.tipo}
                                                onChange={e => atualizarCampo(index, 'tipo', e.target.value)}
                                                className={selectClassName}
                                            >
                                                {tiposField.map(t => (
                                                    <option key={t.value} value={t.value}>{t.label}</option>
                                                ))}
                                            </select>
                                        </div>

                                        {!TIPOS_SEM_MASCARA.includes(campo.tipo) && (
                                            <div className="space-y-1.5">
                                                <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Máscara</Label>
                                                <select
                                                    value={campo.mascara}
                                                    onChange={e => atualizarCampo(index, 'mascara', e.target.value)}
                                                    className={selectClassName}
                                                >
                                                    {mascarasField.map(m => (
                                                        <option key={m.value} value={m.value}>{m.label}</option>
                                                    ))}
                                                </select>
                                            </div>
                                        )}

                                        <div className="space-y-1.5">
                                            <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Largura</Label>
                                            <select
                                                value={campo.tamanho}
                                                onChange={e => atualizarCampo(index, 'tamanho', Number(e.target.value))}
                                                className={selectClassName}
                                            >
                                                {tamanhosField.map(t => (
                                                    <option key={t.value} value={t.value}>{t.label}</option>
                                                ))}
                                            </select>
                                        </div>

                                        <div className="space-y-1.5">
                                            <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Origem</Label>
                                            <select
                                                value={campo.origem}
                                                onChange={e => atualizarCampo(index, 'origem', e.target.value)}
                                                className={selectClassName}
                                            >
                                                <option value="avulsa">Avulsa (digitar)</option>
                                                <option value="sistema">Sistema (automático)</option>
                                            </select>
                                        </div>

                                        {campo.origem === 'sistema' && (
                                            <>
                                                <div className="space-y-1.5">
                                                    <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Tabela</Label>
                                                    <select
                                                        value={campo.tabela_origem || ''}
                                                        onChange={e => atualizarCampo(index, 'tabela_origem', e.target.value || null)}
                                                        className={selectClassName}
                                                    >
                                                        <option value="">Selecione...</option>
                                                        {tabelasOrigem.map(t => (
                                                            <option key={t.value} value={t.value}>{t.label}</option>
                                                        ))}
                                                    </select>
                                                </div>

                                                {campo.tabela_origem === 'partes' && (
                                                    <>
                                                        <div className="space-y-1.5">
                                                            <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Campo</Label>
                                                            <select
                                                                value={campo.campo_origem || ''}
                                                                onChange={e => atualizarCampo(index, 'campo_origem', e.target.value || null)}
                                                                className={selectClassName}
                                                            >
                                                                <option value="">Selecione...</option>
                                                                {camposPartes.map(c => (
                                                                    <option key={c.value} value={c.value}>{c.label}</option>
                                                                ))}
                                                            </select>
                                                        </div>

                                                        <div className="space-y-1.5">
                                                            <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Papel da Parte</Label>
                                                            <select
                                                                value={campo.papel_parte || ''}
                                                                onChange={e => atualizarCampo(index, 'papel_parte', e.target.value || null)}
                                                                className={selectClassName}
                                                            >
                                                                <option value="">Selecione...</option>
                                                                {papeisPartes.map(p => (
                                                                    <option key={p.value} value={p.value}>{p.label}</option>
                                                                ))}
                                                            </select>
                                                        </div>
                                                    </>
                                                )}
                                            </>
                                        )}

                                        <div className="col-span-full flex items-center gap-2 md:col-span-1">
                                            <label className="relative inline-flex cursor-pointer items-center">
                                                <input
                                                    type="checkbox"
                                                    checked={campo.obrigatorio}
                                                    onChange={e => atualizarCampo(index, 'obrigatorio', e.target.checked)}
                                                    className="peer sr-only"
                                                />
                                                <div className="peer h-5 w-9 rounded-full bg-muted transition-all after:absolute after:top-[2px] after:start-[2px] after:size-4 after:rounded-full after:border after:border-border after:bg-background after:transition-all after:content-[''] peer-checked:bg-primary peer-checked:after:translate-x-full peer-checked:after:border-white peer-focus:outline-none peer-focus:ring-[3px] peer-focus:ring-ring/30"></div>
                                            </label>
                                            <span className="text-xs font-medium text-muted-foreground">Obrigatório</span>
                                        </div>

                                        {/* Texto de ajuda ("balão") — vira ícone de interrogação ao lado
                                            do label no formulário de geração. Vale para todos os tipos. */}
                                        <div className="col-span-full space-y-1.5">
                                            <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Texto de ajuda (balão) — opcional</Label>
                                            <input
                                                type="text"
                                                value={campo.texto_ajuda || ''}
                                                onChange={e => atualizarCampo(index, 'texto_ajuda', e.target.value || null)}
                                                placeholder="Dica exibida ao passar o mouse sobre o ícone, ao lado do rótulo"
                                                className={inputClassName}
                                            />
                                        </div>

                                        {/* Opções — select (dropdown), multiselect e radio guardam a mesma
                                            estrutura (array de strings). */}
                                        {TIPOS_COM_OPCOES.includes(campo.tipo) && (
                                            <div className="col-span-full space-y-1.5">
                                                <Label className="text-[10px] font-semibold uppercase text-muted-foreground">
                                                    Opções (mínimo 2)
                                                </Label>
                                                <div className="space-y-2">
                                                    {(campo.opcoes || []).map((opcao, opcaoIndex) => (
                                                        <div key={opcaoIndex} className="flex items-center gap-2">
                                                            <input
                                                                type="text"
                                                                value={opcao}
                                                                onChange={e => atualizarOpcaoCampo(index, opcaoIndex, e.target.value)}
                                                                placeholder={`Opção ${opcaoIndex + 1}`}
                                                                className={inputClassName}
                                                            />
                                                            {(campo.opcoes || []).length > 2 && (
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="icon"
                                                                    onClick={() => removerOpcaoCampo(index, opcaoIndex)}
                                                                    className="shrink-0 text-muted-foreground hover:text-destructive"
                                                                    aria-label="Remover opção"
                                                                >
                                                                    <Trash2 size={14} />
                                                                </Button>
                                                            )}
                                                        </div>
                                                    ))}
                                                    <Button type="button" variant="outline" size="sm" onClick={() => adicionarOpcaoCampo(index)}>
                                                        <Plus size={14} /> Adicionar opção
                                                    </Button>
                                                </div>
                                            </div>
                                        )}

                                        {/* Fórmula — só para campo calculado. */}
                                        {campo.tipo === 'calculado' && (
                                            <div className="col-span-full space-y-1.5">
                                                <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Fórmula</Label>
                                                <input
                                                    type="text"
                                                    value={campo.formula || ''}
                                                    onChange={e => atualizarCampo(index, 'formula', e.target.value)}
                                                    placeholder="{valor_total} * {percentual_comissao} / 100"
                                                    className={cn(inputClassName, 'font-mono')}
                                                />
                                                <p className="text-xs text-muted-foreground">
                                                    Use {'{variavel}'} para referenciar outro campo, números e os operadores + - * / ( ).
                                                    {' '}
                                                    {camposReferenciaveis(campos, index).length > 0
                                                        ? `Campos disponíveis: ${camposReferenciaveis(campos, index).join(', ')}.`
                                                        : 'Cadastre outros campos avulsos para referenciar aqui.'}
                                                </p>
                                            </div>
                                        )}
                                    </div>

                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        onClick={() => removerCampo(index)}
                                        className="text-muted-foreground hover:text-destructive"
                                        aria-label="Remover campo"
                                    >
                                        <Trash2 size={16} />
                                    </Button>
                                </div>
                            </CardContent>
                        </Card>
                    ))
                )}
            </div>

            {/* Preview do formulário gerado */}
            {campos.filter(c => c.origem === 'avulsa').length > 0 && (
                <Card className="shadow-none">
                    <CardContent className="p-6">
                        <div className="mb-4 flex items-center gap-2">
                            <Settings size={16} className="text-muted-foreground" />
                            <p className="text-sm font-semibold">Preview dos Campos Avulsos</p>
                            <span className="text-xs text-muted-foreground">(como aparecerão no formulário ao gerar o documento)</span>
                        </div>
                        <div className="flex flex-wrap gap-4">
                            {campos.filter(c => c.origem === 'avulsa').map((campo, i) => {
                                const widthStyle = { width: `calc(${campo.tamanho}% - 1rem)` };
                                return (
                                    <div key={i} className="space-y-1" style={widthStyle}>
                                        <label className="block text-sm font-medium text-foreground">
                                            {campo.label || <span className="text-muted-foreground/50">(sem label)</span>}
                                            {campo.obrigatorio && <span className="ml-1 text-destructive">*</span>}
                                            <span className="ml-2 text-xs text-muted-foreground">({campo.tamanho}%)</span>
                                        </label>
                                        {campo.tipo === 'textarea' ? (
                                            <textarea
                                                disabled
                                                className="w-full rounded-lg border border-border bg-muted px-3 py-2 text-sm"
                                                placeholder={`Digite ${(campo.label || 'valor').toLowerCase()}...`}
                                                rows={3}
                                            />
                                        ) : campo.tipo === 'moeda' || campo.mascara === 'moeda' ? (
                                            <div className="relative">
                                                <span className="absolute left-3 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">R$</span>
                                                <input
                                                    type="text"
                                                    disabled
                                                    className="w-full rounded-lg border border-border bg-muted py-2 pl-10 pr-3 text-sm"
                                                    placeholder="0,00"
                                                />
                                            </div>
                                        ) : campo.tipo === 'data' ? (
                                            <input
                                                type="date"
                                                disabled
                                                className="w-full rounded-lg border border-border bg-muted px-3 py-2 text-sm"
                                            />
                                        ) : (
                                            <input
                                                type={campo.tipo === 'numero' ? 'number' : 'text'}
                                                disabled
                                                className="w-full rounded-lg border border-border bg-muted px-3 py-2 text-sm"
                                                placeholder={
                                                    campo.mascara === 'cpf' ? '000.000.000-00' :
                                                    campo.mascara === 'cnpj' ? '00.000.000/0000-00' :
                                                    campo.mascara === 'cep' ? '00000-000' :
                                                    campo.mascara === 'telefone' ? '(00) 0000-0000' :
                                                    campo.mascara === 'celular' ? '(00) 00000-0000' :
                                                    `Digite ${(campo.label || 'valor').toLowerCase()}...`
                                                }
                                            />
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    </CardContent>
                </Card>
            )}

            {/* Actions */}
            {campos.length > 0 && (
                <div className="flex justify-end gap-3">
                    <Button type="button" variant="outline" onClick={onBack}>
                        Cancelar
                    </Button>
                    <Button type="button" onClick={handleSave} disabled={salvando || propagando}>
                        {salvando || propagando ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                        {propagando ? 'Propagando...' : salvando ? 'Salvando...' : 'Salvar Campos'}
                    </Button>
                </div>
            )}
        </div>
    );
};

export default ModeloCamposPage;
