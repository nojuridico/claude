import React, { useMemo } from 'react';
import { FileText } from 'lucide-react';

import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card';
import { nomeDaParte, type AlteracaoProposta, type Administracao, type Participacao } from '../../services/societarioApi';

interface MinutaPreviewProps {
    minutaHtml: string | null;
    alteracoes: AlteracaoProposta[];
    participacoesVigentes: Participacao[];
    administracoesVigentes: Administracao[];
}

const CLASSE_DESTACADA = 'geracao-ia-clausula-alterada';

/**
 * As "agulhas" de busca de cada alteração: os valores que ela introduz. O
 * backend não marca no `minuta_html` qual trecho corresponde a qual
 * `alteracoes[]` — a redação é prosa livre, sem âncoras. A aproximação viável
 * sem tocar o backend: um bloco (parágrafo, item de lista, célula) que CONTÉM
 * um valor novo proposto quase certamente É a cláusula que mudou, porque o
 * prompt do serviço instrui a IA a reproduzir literalmente o que não muda —
 * ver `GeracaoDocumentoIaService::SYSTEM_PROMPT`.
 */
function coletarAgulhas(
    alteracoes: AlteracaoProposta[],
    nomePorSocio: Record<number, string>,
    nomePorAdmin: Record<number, string>
): string[] {
    const agulhas = new Set<string>();

    const adicionarPrimitivo = (valor: unknown) => {
        if (typeof valor === 'string' && valor.trim().length >= 3) agulhas.add(valor.trim());
        if (typeof valor === 'number') agulhas.add(String(valor));
    };

    alteracoes.forEach((alteracao) => {
        const dados = alteracao.dados_depois || {};

        if (alteracao.tipo === 'quadro_societario') {
            ((dados.participacoes as Record<string, unknown>[] | undefined) ?? []).forEach((linha) => {
                const id = Number(linha.socio_parte_id);
                if (nomePorSocio[id]) agulhas.add(nomePorSocio[id]);
            });
        } else if (alteracao.tipo === 'administracao') {
            ((dados.administracoes as Record<string, unknown>[] | undefined) ?? []).forEach((linha) => {
                const id = Number(linha.pessoa_parte_id);
                if (nomePorAdmin[id]) agulhas.add(nomePorAdmin[id]);
            });
        } else if (alteracao.tipo !== 'outro') {
            // "outro" é texto livre demais para virar agulha de busca útil.
            Object.values(dados).forEach(adicionarPrimitivo);
        }
    });

    return Array.from(agulhas);
}

/** Marca com `CLASSE_DESTACADA` todo bloco cujo texto contenha alguma agulha. */
function destacarClausulasAlteradas(html: string, agulhas: string[]): string {
    if (!agulhas.length || typeof DOMParser === 'undefined') return html;

    try {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const normalizadas = agulhas.map((a) => a.toLowerCase());
        const blocos = doc.body.querySelectorAll('p, li, td, h1, h2, h3, h4, h5');

        blocos.forEach((bloco) => {
            const texto = (bloco.textContent || '').toLowerCase().trim();
            if (!texto) return;
            if (normalizadas.some((agulha) => texto.includes(agulha))) {
                bloco.classList.add(CLASSE_DESTACADA);
            }
        });

        return doc.body.innerHTML;
    } catch {
        return html;
    }
}

/**
 * A prévia da minuta com as cláusulas alteradas destacadas (C2). Quem revisa
 * precisa achar rápido o que mudou dentro de um texto contratual inteiro —
 * a mesma razão de ser da tabela Campo/Atual/Proposto, só que sobre a prosa.
 */
export const MinutaPreview: React.FC<MinutaPreviewProps> = ({
    minutaHtml,
    alteracoes,
    participacoesVigentes,
    administracoesVigentes,
}) => {
    const nomePorSocio = useMemo(() => {
        const mapa: Record<number, string> = {};
        participacoesVigentes.forEach((p) => {
            if (p.parte) mapa[p.parte.id] = nomeDaParte(p.parte);
        });
        return mapa;
    }, [participacoesVigentes]);

    const nomePorAdmin = useMemo(() => {
        const mapa: Record<number, string> = {};
        administracoesVigentes.forEach((a) => {
            if (a.parte) mapa[a.parte.id] = nomeDaParte(a.parte);
        });
        return mapa;
    }, [administracoesVigentes]);

    const htmlDestacado = useMemo(() => {
        if (!minutaHtml) return '';
        const agulhas = coletarAgulhas(alteracoes, nomePorSocio, nomePorAdmin);
        return destacarClausulasAlteradas(minutaHtml, agulhas);
    }, [minutaHtml, alteracoes, nomePorSocio, nomePorAdmin]);

    return (
        <Card className="shadow-none">
            <CardHeader className="flex flex-row items-center justify-between border-b pb-3">
                <CardTitle className="flex items-center gap-2 text-xs uppercase tracking-wide text-muted-foreground">
                    <FileText className="size-4" /> Prévia da minuta
                </CardTitle>
                {!!minutaHtml && (
                    <span className="flex items-center gap-1.5 text-[11px] text-muted-foreground">
                        <span
                            className="size-2.5 shrink-0 rounded-sm"
                            style={{ background: 'var(--warning)' }}
                            aria-hidden="true"
                        />
                        cláusula alterada
                    </span>
                )}
            </CardHeader>
            <CardContent className="p-5">
                {!minutaHtml ? (
                    <p className="py-10 text-center text-sm text-muted-foreground">Esta geração não trouxe minuta.</p>
                ) : (
                    <>
                        <style>{`
                            .geracao-ia-minuta .${CLASSE_DESTACADA} {
                                background: color-mix(in srgb, var(--warning) 14%, transparent);
                                border-left: 3px solid var(--warning);
                                padding: 0.375rem 0.75rem;
                                border-radius: var(--radius-sm);
                                margin-block: 0.375rem;
                            }
                        `}</style>
                        <div
                            className="geracao-ia-minuta max-h-[32rem] overflow-y-auto rounded-md border border-border bg-muted/20 p-4 text-sm leading-relaxed [&_p]:mb-2 [&_table]:w-full [&_td]:border [&_td]:border-border [&_td]:p-1 [&_th]:border [&_th]:border-border [&_th]:p-1"
                            dangerouslySetInnerHTML={{ __html: htmlDestacado }}
                        />
                    </>
                )}
            </CardContent>
        </Card>
    );
};

export default MinutaPreview;
