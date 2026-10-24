// Garante que toda chamada a `/api/empresa/...` leve a empresa que o usuario
// esta vendo na tela (`X-Empresa-Id`).
//
// Sem o cabecalho, o backend (EmpresaContextoMiddleware) cai no primeiro
// vinculo do usuario. Para quem tem uma empresa so, da no mesmo; para quem
// tem varias, a tela mostra uma empresa e a requisicao usa outra. Foi o que
// aconteceu em 24/09: logado na Dois Continentes, o assistente de IA
// (que nao mandava o cabecalho) consultou os prazos de outra empresa do
// mesmo usuario. Varias telas tinham a mesma omissao; em vez de corrigir uma
// a uma, esta camada preenche o cabecalho quando a chamada esqueceu.
//
// Nunca sobrescreve um `X-Empresa-Id` que a propria chamada ja informou.

function empresaAtivaId(): string | null {
    try {
        const bruto = sessionStorage.getItem('empresa_ativa');
        if (!bruto) return null;
        const id = JSON.parse(bruto)?.id;
        return id !== undefined && id !== null && String(id) !== '' ? String(id) : null;
    } catch {
        return null;
    }
}

function ehChamadaDeEmpresa(url: string): boolean {
    try {
        return new URL(url, window.location.href).pathname.includes('/api/empresa/');
    } catch {
        return false;
    }
}

export function instalarEmpresaAtivaNoFetch(): void {
    const fetchOriginal = window.fetch.bind(window);

    window.fetch = (entrada: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
        const url = entrada instanceof Request ? entrada.url : String(entrada);
        const empresaId = ehChamadaDeEmpresa(url) ? empresaAtivaId() : null;
        if (!empresaId) {
            return fetchOriginal(entrada, init);
        }

        const headers = new Headers(init?.headers ?? (entrada instanceof Request ? entrada.headers : undefined));
        if (headers.has('X-Empresa-Id') && headers.get('X-Empresa-Id') !== '') {
            return fetchOriginal(entrada, init);
        }
        headers.set('X-Empresa-Id', empresaId);

        return fetchOriginal(entrada, { ...init, headers });
    };
}
