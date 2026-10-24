import React, { useEffect } from 'react';
import { AlertTriangle, Info, Loader2, Sparkles } from 'lucide-react';

import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card';
import { Input } from '../../../components/ui/input';
import { Label } from '../../../components/ui/label';
import { Textarea } from '../../../components/ui/textarea';
import {
    detalharErro,
    formatarData,
    type CampoDeliberacaoIa,
    type ErroApi,
    type ItemDoCatalogoDeDocumentos,
    type TipoDocumentoIa,
    type VersaoResumo,
} from '../../services/societarioApi';

/**
 * Só as entradas do catálogo (C5) que fazem sentido para instrução livre
 * sobre o contrato vigente — as outras nove (atas, aprovação de contas...)
 * pertencem ao fluxo de "Gerar documentos" da obrigação (C4), fora desta
 * tela. Filtra por `tipo_ato`, uma propriedade do próprio item, não por uma
 * lista de chaves escrita à mão: uma entrada nova do catálogo com este
 * `tipo_ato` aparece aqui sozinha, sem precisar tocar neste arquivo.
 */
const TIPO_ATO_DESTA_TELA = 'alteracao_contratual';

interface InstrucaoIaFormProps {
    /** O catálogo inteiro (C5), como veio de `getCatalogoDocumentos` — o filtro é responsabilidade deste componente. */
    catalogo: ItemDoCatalogoDeDocumentos[];
    tipoDocumento: TipoDocumentoIa;
    onTipoDocumentoChange: (tipo: TipoDocumentoIa) => void;
    instrucao: string;
    onInstrucaoChange: (valor: string) => void;
    deliberacao: Record<string, unknown>;
    onDeliberacaoChange: (campo: string, valor: unknown) => void;
    /** A versão vigente da sociedade — a base que a geração vai usar (§22). `undefined` enquanto carrega. */
    versaoVigente: VersaoResumo | null | undefined;
    enviando: boolean;
    erro: ErroApi | null;
    /** Regenerando a partir de uma geração existente: muda o rótulo do botão. */
    modoEdicao: boolean;
    onSubmit: () => void;
    onIrParaAtos: () => void;
}

const INSTRUCAO_MAXIMA = 5000;

/** Exportado para o modal "Gerar documentos" do C4 (`GerarDocumentosModal`) reaproveitar — mesmo campo, mesma renderização. */
export function CampoDeliberacaoInput({
    campo,
    valor,
    onChange,
}: {
    campo: CampoDeliberacaoIa;
    valor: unknown;
    onChange: (valor: unknown) => void;
}) {
    const id = `deliberacao-${campo.nome}`;

    if (campo.tipo === 'booleano') {
        return (
            <label className="flex items-center gap-2 text-sm" htmlFor={id}>
                <input
                    id={id}
                    type="checkbox"
                    checked={valor === true}
                    onChange={(e) => onChange(e.target.checked)}
                    className="size-4 rounded border-input"
                />
                {campo.rotulo}
            </label>
        );
    }

    if (campo.tipo === 'texto_longo') {
        return (
            <div>
                <Label htmlFor={id} className="mb-1.5 block text-xs">
                    {campo.rotulo} {campo.obrigatorio && '*'}
                </Label>
                <Textarea
                    id={id}
                    rows={3}
                    value={typeof valor === 'string' ? valor : ''}
                    onChange={(e) => onChange(e.target.value)}
                />
            </div>
        );
    }

    if (campo.tipo === 'selecao') {
        const opcoes = campo.opcoes ?? {};
        return (
            <div>
                <Label htmlFor={id} className="mb-1.5 block text-xs">
                    {campo.rotulo} {campo.obrigatorio && '*'}
                </Label>
                <select
                    id={id}
                    className="h-10 w-full rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    value={typeof valor === 'string' ? valor : ''}
                    onChange={(e) => onChange(e.target.value)}
                >
                    {/* O valor submetido é a CHAVE do enum (o que o backend valida com
                        `Rule::in(array_keys($campo['opcoes']))`), o rótulo exibido é
                        legível. Nenhuma opção fica pré-selecionada sozinha: a opção
                        vazia inicial obriga o usuário a decidir, e ela mesma nunca é
                        um valor válido para o backend — se o campo for obrigatório,
                        `camposObrigatoriosFaltando` trata "" como ausente. */}
                    <option value="" disabled>
                        Selecione…
                    </option>
                    {Object.entries(opcoes).map(([chave, rotulo]) => (
                        <option key={chave} value={chave}>
                            {rotulo}
                        </option>
                    ))}
                </select>
            </div>
        );
    }

    return (
        <div>
            <Label htmlFor={id} className="mb-1.5 block text-xs">
                {campo.rotulo} {campo.obrigatorio && '*'}
            </Label>
            <Input
                id={id}
                type={campo.tipo === 'data' ? 'date' : campo.tipo === 'numero' || campo.tipo === 'moeda' || campo.tipo === 'percentual' ? 'number' : 'text'}
                value={typeof valor === 'string' || typeof valor === 'number' ? valor : ''}
                onChange={(e) => onChange(e.target.value)}
            />
        </div>
    );
}

/**
 * Passo 1 do fluxo (C1): tipo de alteração, instrução em linguagem natural e
 * o aviso — não decorativo — de qual versão vai servir de base (§22). O
 * usuário precisa saber que está pedindo alteração sobre a versão vigente
 * registrada, não sobre o que ele lembra do contrato.
 */
export const InstrucaoIaForm: React.FC<InstrucaoIaFormProps> = ({
    catalogo,
    tipoDocumento,
    onTipoDocumentoChange,
    instrucao,
    onInstrucaoChange,
    deliberacao,
    onDeliberacaoChange,
    versaoVigente,
    enviando,
    erro,
    modoEdicao,
    onSubmit,
    onIrParaAtos,
}) => {
    const catalogoFiltrado = catalogo.filter((item) => item.tipo_ato === TIPO_ATO_DESTA_TELA);
    const entradaAtual = catalogoFiltrado.find((item) => item.chave === tipoDocumento) ?? catalogoFiltrado[0] ?? null;
    const semCatalogo = catalogoFiltrado.length === 0;

    // `tipoDocumento` chega da página com um valor que pode não bater com
    // nenhuma chave real do catálogo (antes dele carregar, ou se a primeira
    // entrada mudar de chave um dia) — sem isto, o formulário mostraria os
    // campos de `entradaAtual` (o fallback) mas SUBMETERIA o valor errado,
    // porque quem decide o que é enviado é o estado do pai, não o fallback
    // local. Convergir aqui garante que os dois nunca divergem.
    useEffect(() => {
        if (entradaAtual && entradaAtual.chave !== tipoDocumento) {
            onTipoDocumentoChange(entradaAtual.chave);
        }
    }, [entradaAtual, tipoDocumento, onTipoDocumentoChange]);

    const semVersaoVigente = versaoVigente === null;
    const camposObrigatoriosFaltando = (entradaAtual?.campos_deliberacao ?? []).some(
        (campo) => campo.obrigatorio && !deliberacao[campo.nome] && deliberacao[campo.nome] !== false
    );
    const podeSubmeter =
        !enviando && !semVersaoVigente && !semCatalogo && instrucao.trim().length > 0 && !camposObrigatoriosFaltando;

    return (
        <div className="space-y-4">
            {semVersaoVigente ? (
                <Alert variant="destructive">
                    <AlertTriangle className="size-4" />
                    <AlertTitle>Esta sociedade ainda não tem versão vigente</AlertTitle>
                    <AlertDescription>
                        <p>
                            {/* O código só chega aqui com uma geração que falhou de verdade quando o
                                estado local ficou desatualizado (a sociedade tinha versão vigente ao
                                carregar e deixou de ter até o envio) — nesse caso, a frase é a do
                                próprio backend, não uma segunda cópia escrita à mão que divergiria dela
                                com o tempo. Sem geração ainda (bloqueio de tela cheia), não há erro do
                                backend para citar, e o texto abaixo é o único disponível. */}
                            {erro && erro.codigo === 'sem_versao_vigente'
                                ? detalharErro(erro)
                                : 'A geração parte sempre do contrato em vigor. Valide o ato de constituição (ou a última alteração registrada) para que exista uma base a alterar — só então "Nova Alteração com IA" fica disponível.'}
                        </p>
                        <Button variant="outline" size="sm" className="mt-2" onClick={onIrParaAtos}>
                            Ver atos da sociedade
                        </Button>
                    </AlertDescription>
                </Alert>
            ) : (
                <Alert>
                    <Info className="size-4" />
                    <AlertTitle>Versão-base desta geração</AlertTitle>
                    <AlertDescription>
                        {versaoVigente ? (
                            <p>
                                Esta geração vai usar a <strong>{versaoVigente.rotulo}</strong>
                                {versaoVigente.vigente_desde ? `, vigente desde ${formatarData(versaoVigente.vigente_desde)},` : ''}{' '}
                                como base — não o que você lembra do contrato. Se algo mudou fora daqui, valide o ato
                                correspondente antes de gerar.
                            </p>
                        ) : (
                            <p>Carregando a versão vigente da sociedade…</p>
                        )}
                    </AlertDescription>
                </Alert>
            )}

            {erro && erro.codigo !== 'sem_versao_vigente' && (
                <Alert variant="destructive">
                    <AlertTriangle className="size-4" />
                    <AlertTitle>Não foi possível gerar a proposta</AlertTitle>
                    <AlertDescription>{detalharErro(erro)}</AlertDescription>
                </Alert>
            )}

            <Card className="shadow-none">
                <CardHeader className="border-b pb-3">
                    <CardTitle className="text-xs uppercase tracking-wide text-muted-foreground">Instrução</CardTitle>
                </CardHeader>
                <CardContent className="space-y-4 p-5">
                    <div>
                        <Label className="mb-1.5 block text-xs">Tipo de documento *</Label>
                        {semCatalogo ? (
                            // Nunca um <select> vazio parecendo quebrado: a tela já
                            // esperou o catálogo carregar (gate de página cheia em
                            // `NovaAlteracaoIaPage`); chegar aqui sem nenhuma entrada
                            // é uma falha real (rota fora do ar, catálogo sem nenhum
                            // tipo de alteração contratual), e o texto diz isso.
                            <p className="rounded-md border border-destructive/30 bg-destructive/5 p-2.5 text-xs text-destructive">
                                Não foi possível carregar os tipos de documento. Recarregue a página para tentar de novo.
                            </p>
                        ) : (
                            <select
                                className="h-10 w-full rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:opacity-60"
                                value={entradaAtual?.chave ?? ''}
                                disabled={modoEdicao}
                                onChange={(e) => onTipoDocumentoChange(e.target.value)}
                            >
                                {catalogoFiltrado.map((item) => (
                                    <option key={item.chave} value={item.chave}>
                                        {item.rotulo}
                                    </option>
                                ))}
                            </select>
                        )}
                    </div>

                    <div>
                        <Label htmlFor="instrucao-ia" className="mb-1.5 block text-xs">
                            O que deve mudar? *
                        </Label>
                        <Textarea
                            id="instrucao-ia"
                            rows={5}
                            maxLength={INSTRUCAO_MAXIMA}
                            placeholder="Ex.: Mude a sede da sociedade para Av. Paulista, 1000, sala 10, Bela Vista, São Paulo/SP, CEP 01310-100."
                            value={instrucao}
                            onChange={(e) => onInstrucaoChange(e.target.value)}
                        />
                        <p className="mt-1 text-right text-[11px] text-muted-foreground">
                            {instrucao.length}/{INSTRUCAO_MAXIMA}
                        </p>
                    </div>

                    {entradaAtual && entradaAtual.campos_deliberacao.length > 0 && (
                        <div className="space-y-3 border-t border-border pt-4">
                            <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                Dados da deliberação
                            </p>
                            <div className="grid gap-3 sm:grid-cols-2">
                                {entradaAtual.campos_deliberacao.map((campo) => (
                                    <div key={campo.nome} className={campo.tipo === 'texto_longo' ? 'sm:col-span-2' : ''}>
                                        <CampoDeliberacaoInput
                                            campo={campo}
                                            valor={deliberacao[campo.nome]}
                                            onChange={(valor) => onDeliberacaoChange(campo.nome, valor)}
                                        />
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                </CardContent>
            </Card>

            <div className="flex justify-end">
                <Button onClick={onSubmit} disabled={!podeSubmeter}>
                    {enviando ? (
                        <Loader2 className="mr-2 size-4 animate-spin" />
                    ) : (
                        <Sparkles className="mr-2 size-4" />
                    )}
                    {modoEdicao ? 'Gerar nova proposta' : 'Gerar proposta com IA'}
                </Button>
            </div>
        </div>
    );
};

export default InstrucaoIaForm;
