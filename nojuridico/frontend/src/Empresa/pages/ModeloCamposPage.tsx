import React, { useState, useEffect } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { Settings, Save, Loader2, Plus, Trash2, GripVertical } from 'lucide-react';
import { toast } from 'sonner';
import { useHabilidade } from '../hooks/useHabilidade';
import { Button } from '../../components/ui/button';
import { Card, CardContent } from '../../components/ui/card';
import { Label } from '../../components/ui/label';
import { PageHeader } from '../../components/shell/PageHeader';
import { cn } from '../../lib/utils';
import type { TipoCampoModelo } from '../../lib/modeloCampoTipos';
import {
    TIPOS_FIELD_MODELO,
    TIPOS_COM_OPCOES,
    validarOpcoesEFormula,
    camposReferenciaveis as camposReferenciaveisDe,
    aplicarResetAoTrocarTipo,
} from '../../lib/modeloCampoTipos';

interface Campo {
    id?: number;
    variavel: string;
    label: string;
    texto_ajuda?: string | null;
    tipo: TipoCampoModelo;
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

interface Modelo {
    id: number;
    nome: string;
    campos: Campo[];
}

const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';

const selectClassName = 'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-50';
const inputClassName = 'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-50 placeholder:text-muted-foreground';

const ModeloCamposPage: React.FC = () => {
    const { id } = useParams();
    const navigate = useNavigate();
    const modeloId = id ? parseInt(id) : null;

    const [modelo, setModelo] = useState<Modelo | null>(null);
    const [campos, setCampos] = useState<Campo[]>([]);
    const [loading, setLoading] = useState(true);
    const [salvando, setSalvando] = useState(false);

    // Hook de habilidades
    const empresaAtiva = JSON.parse(sessionStorage.getItem('empresa_ativa') || '{}');
    const { podeAcessar } = useHabilidade(empresaAtiva?.id || null);

    const getToken = () => localStorage.getItem('empresa_token');

    useEffect(() => {
        if (modeloId) {
            carregarModelo();
        }
    }, [modeloId]);

    const carregarModelo = async () => {
        setLoading(true);
        try {
            const response = await fetch(`${API_URL}/empresa/modelos/${modeloId}`, {
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
            });

            if (response.ok) {
                const data = await response.json();
                setModelo(data);
                setCampos(data.campos || []);
            } else {
                const errorData = await response.json();
                toast.error(errorData.message || 'Erro ao carregar modelo');
            }
        } catch (error) {
            console.error('Erro ao carregar modelo:', error);
            toast.error('Erro de conexão');
        } finally {
            setLoading(false);
        }
    };

    const handleVoltar = () => {
        navigate('/modelos');
    };

    const adicionarCampo = () => {
        const novoCampo: Campo = {
            variavel: '',
            label: '',
            texto_ajuda: null,
            tipo: 'texto',
            obrigatorio: true,
            origem: 'avulsa',
            tabela_origem: null,
            campo_origem: null,
            papel_parte: null,
            opcoes: null,
            formula: null,
            valor_padrao: null,
            ordem: campos.length,
        };
        setCampos([...campos, novoCampo]);
    };

    const removerCampo = (index: number) => {
        setCampos(campos.filter((_, i) => i !== index));
    };

    const atualizarCampo = (index: number, field: keyof Campo, value: string | boolean | string[] | null) => {
        const novosCampos = [...campos];

        // Trocar de tipo descarta configuracao que so fazia sentido no tipo
        // anterior — evita salvar um `formula` orfao num campo que virou
        // 'select', por exemplo (mesma regra usada no ModeloFormPage).
        if (field === 'tipo') {
            novosCampos[index] = aplicarResetAoTrocarTipo(novosCampos[index], value as Campo['tipo']);
        } else {
            novosCampos[index] = { ...novosCampos[index], [field]: value } as Campo;
        }

        // Se mudar origem para 'avulsa', limpar campos de sistema
        if (field === 'origem' && value === 'avulsa') {
            novosCampos[index].tabela_origem = null;
            novosCampos[index].campo_origem = null;
            novosCampos[index].papel_parte = null;
        }

        setCampos(novosCampos);
    };

    const atualizarOpcao = (index: number, opcaoIndex: number, valor: string) => {
        const novosCampos = [...campos];
        const opcoes = [...(novosCampos[index].opcoes || [])];
        opcoes[opcaoIndex] = valor;
        novosCampos[index] = { ...novosCampos[index], opcoes };
        setCampos(novosCampos);
    };

    const adicionarOpcao = (index: number) => {
        const novosCampos = [...campos];
        novosCampos[index] = { ...novosCampos[index], opcoes: [...(novosCampos[index].opcoes || []), ''] };
        setCampos(novosCampos);
    };

    const removerOpcao = (index: number, opcaoIndex: number) => {
        const novosCampos = [...campos];
        novosCampos[index] = { ...novosCampos[index], opcoes: (novosCampos[index].opcoes || []).filter((_, i) => i !== opcaoIndex) };
        setCampos(novosCampos);
    };

    // Nomes de variavel dos demais campos avulsos — dica de quais {variavel}
    // a formula de um campo calculado pode referenciar. Nao valida (o
    // backend recusa formula com referencia invalida na hora de gerar o
    // documento), so orienta quem esta montando o modelo.
    const camposReferenciaveis = (indexAtual: number): string[] => camposReferenciaveisDe(campos, indexAtual);

    const handleSave = async () => {
        // Validar campos
        for (const campo of campos) {
            if (!campo.variavel.trim()) {
                toast.error('Todas as variáveis devem ter um nome');
                return;
            }
            if (!campo.label.trim()) {
                toast.error('Todos os campos devem ter um label');
                return;
            }
        }
        const erroOpcoesOuFormula = validarOpcoesEFormula(campos);
        if (erroOpcoesOuFormula) {
            toast.error(erroOpcoesOuFormula);
            return;
        }

        setSalvando(true);
        try {
            const response = await fetch(`${API_URL}/empresa/modelos/${modeloId}/campos`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${getToken()}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ campos }),
            });

            const data = await response.json();

            if (response.ok) {
                toast.success('Campos salvos com sucesso!');
                setCampos(data.campos || campos);
            } else {
                toast.error(data.message || 'Erro ao salvar campos');
            }
        } catch (error) {
            console.error('Erro ao salvar campos:', error);
            toast.error('Erro de conexão');
        } finally {
            setSalvando(false);
        }
    };

    // Opções para selects
    const tiposField = TIPOS_FIELD_MODELO;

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

    // Validação de permissões
    const podeEditar = podeAcessar('modelos', 'editar');

    if (loading) {
        return (
            <div className="flex h-64 items-center justify-center">
                <Loader2 size={32} className="animate-spin text-primary" />
            </div>
        );
    }

    if (!modelo) {
        return (
            <div className="py-12 text-center">
                <p className="text-muted-foreground">Modelo não encontrado</p>
                <button onClick={handleVoltar} className="mt-4 text-sm font-medium text-primary hover:underline">
                    Voltar para lista
                </button>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header */}
            <PageHeader
                level="section"
                onBack={handleVoltar}
                title="Configurar Campos"
                description={`Modelo: ${modelo.nome}`}
                actions={
                    podeEditar && (
                        <Button variant="outline" onClick={adicionarCampo}>
                            <Plus size={16} />
                            Adicionar Campo
                        </Button>
                    )
                }
            />

            {/* Variáveis do Sistema */}
            <Card className="shadow-none">
                <CardContent className="p-4">
                    <details className="group">
                        <summary className="flex cursor-pointer list-none items-center justify-between">
                            <div className="flex items-center gap-2">
                                <Settings size={16} className="text-muted-foreground" />
                                <span className="text-sm font-semibold">Variáveis Automáticas do Sistema</span>
                                <span className="rounded-full bg-muted px-2 py-0.5 text-xs text-muted-foreground">Clique para expandir</span>
                            </div>
                        </summary>
                        <div className="mt-4 space-y-4">
                            <p className="text-sm text-muted-foreground">
                                Use estas variáveis no seu documento DOCX. Elas serão substituídas automaticamente pelos dados das partes selecionadas.
                            </p>
                            <div className="rounded-lg border border-warning/30 bg-warning/10 p-3">
                                <p className="text-xs text-warning">
                                    <strong>Dica:</strong> Para assinaturas digitais, use <code className="rounded bg-warning/15 px-1">{`{{ASSINATURA_1}}`}</code> até <code className="rounded bg-warning/15 px-1">{`{{ASSINATURA_6}}`}</code>. Para rubricas, use <code className="rounded bg-warning/15 px-1">{`{{RUBRICA_1}}`}</code> até <code className="rounded bg-warning/15 px-1">{`{{RUBRICA_6}}`}</code>. O número indica a ordem do signatário — no DocuSign, o campo já é posicionado automaticamente nesse ponto do texto.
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
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_numero}}`}</span> - Número</p>
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_bairro}}`}</span> - Bairro</p>
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_cidade}}`}</span> - Cidade</p>
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_uf}}`}</span> - UF</p>
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_cep}}`}</span> - CEP</p>
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_email}}`}</span> - Email</p>
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_telefone}}`}</span> - Telefone</p>
                                            <p className="text-muted-foreground"><span className="text-primary">{`{{PARTE_${num}_representante_legal_nome}}`}</span> - Representante</p>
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

            {/* Campos */}
            <div className="space-y-4">
                {campos.length === 0 ? (
                    <Card className="shadow-none">
                        <CardContent className="p-12 text-center">
                            <Settings className="mx-auto mb-4 text-muted-foreground/40" size={48} />
                            <p className="font-medium text-muted-foreground">Nenhum campo configurado</p>
                            <p className="mt-1 text-sm text-muted-foreground">Adicione campos que serão preenchidos ao gerar o contrato</p>
                            {podeEditar && (
                                <Button onClick={adicionarCampo} className="mx-auto mt-4">
                                    <Plus size={16} />
                                    Adicionar Campo
                                </Button>
                            )}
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
                                        {/* Variável */}
                                        <div className="space-y-1.5">
                                            <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Variável no DOCX</Label>
                                            <input
                                                type="text"
                                                value={campo.variavel}
                                                onChange={e => atualizarCampo(index, 'variavel', e.target.value)}
                                                placeholder="{{nome_variavel}}"
                                                className={cn(inputClassName, 'font-mono')}
                                                disabled={!podeEditar}
                                            />
                                        </div>

                                        {/* Label */}
                                        <div className="space-y-1.5">
                                            <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Label no Formulário</Label>
                                            <input
                                                type="text"
                                                value={campo.label}
                                                onChange={e => atualizarCampo(index, 'label', e.target.value)}
                                                placeholder="Nome do Campo"
                                                className={inputClassName}
                                                disabled={!podeEditar}
                                            />
                                        </div>

                                        {/* Tipo */}
                                        <div className="space-y-1.5">
                                            <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Tipo</Label>
                                            <select
                                                value={campo.tipo}
                                                onChange={e => atualizarCampo(index, 'tipo', e.target.value)}
                                                className={selectClassName}
                                                disabled={!podeEditar}
                                            >
                                                {tiposField.map(t => (
                                                    <option key={t.value} value={t.value}>{t.label}</option>
                                                ))}
                                            </select>
                                        </div>

                                        {/* Origem */}
                                        <div className="space-y-1.5">
                                            <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Origem</Label>
                                            <select
                                                value={campo.origem}
                                                onChange={e => atualizarCampo(index, 'origem', e.target.value)}
                                                className={selectClassName}
                                                disabled={!podeEditar}
                                            >
                                                <option value="avulsa">Avulsa (digitar)</option>
                                                <option value="sistema">Sistema (automático)</option>
                                            </select>
                                        </div>

                                        {/* Campos adicionais se origem = sistema */}
                                        {campo.origem === 'sistema' && (
                                            <>
                                                <div className="space-y-1.5">
                                                    <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Tabela</Label>
                                                    <select
                                                        value={campo.tabela_origem || ''}
                                                        onChange={e => atualizarCampo(index, 'tabela_origem', e.target.value || null)}
                                                        className={selectClassName}
                                                        disabled={!podeEditar}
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
                                                                disabled={!podeEditar}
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
                                                                disabled={!podeEditar}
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

                                        {/* Obrigatório */}
                                        <div className="col-span-full flex items-center gap-2 md:col-span-1">
                                            <label className="relative inline-flex cursor-pointer items-center">
                                                <input
                                                    type="checkbox"
                                                    checked={campo.obrigatorio}
                                                    onChange={e => atualizarCampo(index, 'obrigatorio', e.target.checked)}
                                                    className="peer sr-only"
                                                    disabled={!podeEditar}
                                                />
                                                <div className="peer h-5 w-9 rounded-full bg-muted transition-all after:absolute after:top-[2px] after:start-[2px] after:size-4 after:rounded-full after:border after:border-border after:bg-background after:transition-all after:content-[''] peer-checked:bg-primary peer-checked:after:translate-x-full peer-checked:after:border-white peer-focus:outline-none peer-focus:ring-[3px] peer-focus:ring-ring/30"></div>
                                            </label>
                                            <span className="text-xs font-medium text-muted-foreground">Obrigatório</span>
                                        </div>

                                        {/* Texto de ajuda ("balão") — vira icone de interrogação ao lado
                                            do label no formulario de geracao (GerarDocumentoPage). */}
                                        <div className="col-span-full space-y-1.5">
                                            <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Texto de ajuda (balão) — opcional</Label>
                                            <input
                                                type="text"
                                                value={campo.texto_ajuda || ''}
                                                onChange={e => atualizarCampo(index, 'texto_ajuda', e.target.value || null)}
                                                placeholder="Dica exibida ao passar o mouse sobre o ícone, ao lado do rótulo"
                                                className={inputClassName}
                                                disabled={!podeEditar}
                                            />
                                        </div>

                                        {/* Opções — select (dropdown), multiselect e radio guardam a mesma
                                            estrutura (array de strings na coluna `opcoes`). */}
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
                                                                onChange={e => atualizarOpcao(index, opcaoIndex, e.target.value)}
                                                                placeholder={`Opção ${opcaoIndex + 1}`}
                                                                className={inputClassName}
                                                                disabled={!podeEditar}
                                                            />
                                                            {podeEditar && (campo.opcoes || []).length > 2 && (
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="icon"
                                                                    onClick={() => removerOpcao(index, opcaoIndex)}
                                                                    className="shrink-0 text-muted-foreground hover:text-destructive"
                                                                    aria-label="Remover opção"
                                                                >
                                                                    <Trash2 size={14} />
                                                                </Button>
                                                            )}
                                                        </div>
                                                    ))}
                                                    {podeEditar && (
                                                        <Button type="button" variant="outline" size="sm" onClick={() => adicionarOpcao(index)}>
                                                            <Plus size={14} /> Adicionar opção
                                                        </Button>
                                                    )}
                                                </div>
                                            </div>
                                        )}

                                        {/* Fórmula — só para campo calculado. Referencia outros campos deste
                                            mesmo modelo como {variavel}; avaliada por
                                            App\Services\FormulaCalculadaService no backend (fonte da verdade)
                                            e por lib/formulaCalculada.ts no front (feedback em tempo real). */}
                                        {campo.tipo === 'calculado' && (
                                            <div className="col-span-full space-y-1.5">
                                                <Label className="text-[10px] font-semibold uppercase text-muted-foreground">Fórmula</Label>
                                                <input
                                                    type="text"
                                                    value={campo.formula || ''}
                                                    onChange={e => atualizarCampo(index, 'formula', e.target.value)}
                                                    placeholder="{valor_total} * {percentual_comissao} / 100"
                                                    className={cn(inputClassName, 'font-mono')}
                                                    disabled={!podeEditar}
                                                />
                                                <p className="text-xs text-muted-foreground">
                                                    Use {'{variavel}'} para referenciar outro campo, números e os operadores + - * / ( ).
                                                    {' '}
                                                    {camposReferenciaveis(index).length > 0
                                                        ? `Campos disponíveis: ${camposReferenciaveis(index).join(', ')}.`
                                                        : 'Cadastre outros campos avulsos para referenciar aqui.'}
                                                </p>
                                            </div>
                                        )}
                                    </div>

                                    {podeEditar && (
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            onClick={() => removerCampo(index)}
                                            className="text-muted-foreground hover:text-destructive"
                                            aria-label="Remover campo"
                                        >
                                            <Trash2 size={16} />
                                        </Button>
                                    )}
                                </div>
                            </CardContent>
                        </Card>
                    ))
                )}
            </div>

            {/* Actions */}
            {campos.length > 0 && podeEditar && (
                <div className="flex justify-end gap-3">
                    <Button type="button" variant="outline" onClick={handleVoltar}>
                        Cancelar
                    </Button>
                    <Button type="button" onClick={handleSave} disabled={salvando}>
                        {salvando ? <Loader2 size={16} className="animate-spin" /> : <Save size={16} />}
                        Salvar Campos
                    </Button>
                </div>
            )}
        </div>
    );
};

export default ModeloCamposPage;
