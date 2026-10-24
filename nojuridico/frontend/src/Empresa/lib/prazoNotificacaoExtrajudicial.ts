/**
 * O badge de prazo da notificação extrajudicial -- UM lugar, três telas
 * (Controle, Detalhes e Dashboard).
 *
 * Antes eram três cópias da mesma função, cada uma com `dias <= 3` fixo: a
 * mesma tela do Controle oferecia "Vencendo em {limiar} dias" no filtro e
 * pintava de verde o que vence em 4. O limiar é o CONFIGURADO da empresa
 * (`limiar_vencendo_em_dias`, que o backend devolve no dashboard, no index e
 * nos detalhes) -- o mesmo número que o sino usa para avisar.
 *
 * Os rótulos mudam de tela (a lista diz "Encerrada", os detalhes dizem
 * "Notificação encerrada"), então entram por parâmetro; a REGRA, não.
 */

/** O padrão do backend quando a empresa não configurou limiar nenhum. */
export const LIMIAR_VENCENDO_PADRAO = 5;

export interface PrazoBadge {
    texto: string;
    classe: string;
}

export interface PrazoBadgeOpcoes {
    encerrada?: boolean;
    /** O limiar da empresa; sem ele, o padrão do backend. */
    limiarEmDias?: number | null;
    rotuloEncerrada?: string;
    rotuloSemPrazo?: string;
}

const CLASSE_NEUTRA = 'bg-muted text-muted-foreground';

const plural = (n: number): string => (n !== 1 ? 's' : '');

export const prazoBadge = (
    dataLimite: string | null,
    {
        encerrada = false,
        limiarEmDias = LIMIAR_VENCENDO_PADRAO,
        rotuloEncerrada = 'Encerrada',
        rotuloSemPrazo = 'Sem prazo',
    }: PrazoBadgeOpcoes = {}
): PrazoBadge => {
    // Encerrada não tem prazo correndo -- a mesma regra do backend, onde
    // `situacaoDePrazo` devolve null para ela.
    if (encerrada) return { texto: rotuloEncerrada, classe: CLASSE_NEUTRA };
    if (!dataLimite) return { texto: rotuloSemPrazo, classe: CLASSE_NEUTRA };

    const hoje = new Date();
    hoje.setHours(0, 0, 0, 0);
    const limite = new Date(dataLimite + 'T00:00:00');
    const dias = Math.round((limite.getTime() - hoje.getTime()) / 86400000);

    if (dias < 0) {
        const passados = Math.abs(dias);
        return { texto: `Esgotado há ${passados} dia${plural(passados)}`, classe: 'bg-destructive/10 text-destructive' };
    }
    if (dias === 0) return { texto: 'Vence hoje', classe: 'bg-warning/10 text-warning' };

    // A janela é INCLUSIVA, como a do filtro `prazo=vencendo_em_breve`: o
    // último dia do limiar ainda é "vencendo".
    const limiar = limiarEmDias ?? LIMIAR_VENCENDO_PADRAO;

    return {
        texto: `Faltam ${dias} dia${plural(dias)}`,
        classe: dias <= limiar ? 'bg-warning/10 text-warning' : 'bg-success/10 text-success',
    };
};
