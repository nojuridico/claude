/**
 * S22: o app já foi visto renderizado DENTRO do próprio editor/visualizador
 * OnlyOffice — um iframe recursivo mostrando o SPA inteiro em vez do
 * documento. A hipótese mais provável: em algum ambiente a variável
 * ONLYOFFICE_SERVER_URL fica vazia ou mal preenchida (o `env()` do Laravel
 * devolve string vazia quando a chave existe no .env só que sem valor —
 * não cai no default) e a URL do editor vira relativa/aponta pra própria
 * origem do app. Como o SPA serve `index.html` pra qualquer rota não
 * reconhecida (fallback de client-side routing), qualquer requisição do
 * OnlyOffice de volta pra própria origem acaba recebendo o app inteiro.
 *
 * Este guard barra a tentativa ANTES de carregar o script/instanciar o
 * editor sempre que a URL do servidor OnlyOffice aponta pra própria
 * origem do app (ou é vazia/inválida) — nunca deve, então é sinal seguro
 * de configuração quebrada, não de um problema passageiro de rede.
 */
export function validarServidorOnlyOffice(serverUrl: string | undefined | null): string | null {
    if (!serverUrl || !serverUrl.trim()) {
        return 'Servidor OnlyOffice não configurado (URL vazia). Contate o suporte.';
    }

    let alvo: URL;
    try {
        alvo = new URL(serverUrl, window.location.origin);
    } catch {
        return 'URL do servidor OnlyOffice inválida. Contate o suporte.';
    }

    if (alvo.origin === window.location.origin) {
        return 'O servidor OnlyOffice está configurado incorretamente (aponta para o próprio sistema). Contate o suporte.';
    }

    return null;
}
