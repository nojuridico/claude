import { toast } from 'sonner';

/**
 * Corpo do 402 devolvido pelo IaExecutor quando os créditos de IA da empresa
 * acabam (mesmo contrato usado pelo AiAssistantPanel/CreditosEsgotadosBanner):
 * `{ codigo: 'creditos_esgotados', saldo, custo_da_acao, renova_em, message }`.
 */
interface ErroIaData {
    codigo?: string;
    message?: string;
    [key: string]: unknown;
}

/**
 * Toast de erro para chamadas de IA feitas via fetch direto em páginas
 * (fora do AiAssistantPanel, que já trata o 402 com o CreditosEsgotadosBanner).
 * Quando o erro é `creditos_esgotados`, mostra a mensagem do backend com um
 * CTA "Ver créditos" que leva para `/ia/consumo` — mesmo destino do banner do
 * painel de IA. Para qualquer outro erro, mantém o toast genérico de sempre.
 */
export function avisarErroIa(data: ErroIaData | null | undefined, mensagemPadrao: string) {
    if (data?.codigo === 'creditos_esgotados') {
        toast.error(data.message || 'Seus créditos de IA acabaram.', {
            action: {
                label: 'Ver créditos',
                onClick: () => { window.location.href = '/ia/consumo'; },
            },
        });
        return;
    }
    toast.error(data?.message || mensagemPadrao);
}
