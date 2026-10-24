<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Models\Documento;
use App\Models\DocumentoArDigitalEnvio;
use App\Services\GreenSignQuotaService;
use App\Services\GreenSignService;
use App\Services\NotificacaoExtrajudicialAvisoService;
use App\Services\NotificacaoExtrajudicialSyncService;
use App\Services\PermissaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class GreenSignController extends Controller
{
    use AutorizaAcaoDaEmpresa;

    public function disponivel(Request $request): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $moduloNoPlano = PermissaoService::planoTemModulo($empresaId, 'greensign');
        $configurado = GreenSignService::forEmpresa($empresaId) !== null;

        return response()->json([
            'modulo_no_plano' => $moduloNoPlano,
            'disponivel' => $moduloNoPlano && $configurado,
            'uso' => $moduloNoPlano ? (new GreenSignQuotaService())->consultarUso($empresaId) : null,
        ]);
    }

    public function enviarAr(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $documento = Documento::where('id', $id)->where('empresa_id', $empresaId)->first();
        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado'], 404);
        }

        $validated = $request->validate([
            'destinatarios' => 'required|array|min:1',
            'destinatarios.*.nome' => 'nullable|string|max:255',
            'destinatarios.*.email' => 'required|email',
            'assunto' => 'nullable|string|max:500',
            'corpo' => 'nullable|string',
            'anexos_documento_ids' => 'nullable|array',
            'anexos_documento_ids.*' => 'integer',
            'prazo_retorno' => 'nullable|date',
        ]);

        $service = GreenSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json(['message' => 'GreenSign não configurada ou inativa.'], 400);
        }

        $documentosExtras = [];
        if (!empty($validated['anexos_documento_ids'])) {
            $documentosExtras = Documento::whereIn('id', $validated['anexos_documento_ids'])
                ->where('empresa_id', $empresaId)
                ->get()
                ->all();
        }

        $opcoes = array_filter([
            'assunto' => $validated['assunto'] ?? null,
            'corpo' => $validated['corpo'] ?? null,
            'prazo_retorno' => $validated['prazo_retorno'] ?? null,
        ]);

        $resultado = $service->enviarDocumentoPorEmail($documento, $validated['destinatarios'], $documentosExtras, $opcoes);

        if (!($resultado['sucesso'] ?? false)) {
            return response()->json(['message' => $resultado['mensagem'] ?? 'Falha no envio.'], 422);
        }

        $resultado['uso'] = (new GreenSignQuotaService())->consultarUso($empresaId);

        return response()->json($resultado);
    }

    public function listarEnvios(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $documento = Documento::where('id', $id)->where('empresa_id', $empresaId)->first();
        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado'], 404);
        }

        $service = GreenSignService::forEmpresa($empresaId);
        $envios = DocumentoArDigitalEnvio::where('documento_id', $documento->id)
            ->where('empresa_id', $empresaId)
            ->orderByDesc('enviado_em')
            ->get()
            ->map(fn ($e) => $service ? $service->formatarEnvio($e) : [
                'id' => $e->id,
                'status' => $e->status,
                'destinatarios' => $e->destinatarios,
                'anexos_extra' => $e->anexos_extra,
            ]);

        return response()->json(['envios' => $envios]);
    }

    public function atualizarStatus(Request $request, int $id, int $envioId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $documento = Documento::where('id', $id)->where('empresa_id', $empresaId)->first();
        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado'], 404);
        }

        $envio = DocumentoArDigitalEnvio::where('id', $envioId)
            ->where('documento_id', $documento->id)
            ->where('empresa_id', $empresaId)
            ->first();

        if (!$envio) {
            return response()->json(['message' => 'Envio AR não encontrado'], 404);
        }

        $service = GreenSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json(['message' => 'GreenSign não configurada ou inativa.'], 400);
        }

        $resultado = $service->sincronizarEnvio($envio);

        // sincronizarEnvio já gravou o envio; o ->fresh() garante que as
        // notificações extrajudiciais vinculadas leiam o `destinatarios` novo.
        NotificacaoExtrajudicialSyncService::sincronizar(
            $envio->fresh(),
            NotificacaoExtrajudicialAvisoService::aoSincronizar(...)
        );

        return response()->json($resultado);
    }

    /**
     * Consulta o laudo (comprovante) de UM destinatário direto na API da
     * GreenSign -- usado pelo botão "Baixar laudo": se a GreenSign já
     * disponibilizou o laudo, devolve a URL; senão avisa que ainda não foi
     * disponibilizado. Não usa `sincronizarEnvio` porque esse método pula
     * destinatários já "visualizado" (ver GreenSignService::sincronizarEnvio),
     * então nunca re-consultaria um laudo que ainda não tinha chegado da
     * primeira vez.
     */
    public function baixarLaudo(Request $request, int $id, int $envioId): JsonResponse
    {
        // Leitura, como `disponivel` e `listarEnvios`: consulta o comprovante
        // de um envio que ja aconteceu, nao dispara nada. Era o unico metodo
        // do arquivo sem checagem -- passava qualquer vinculo ativo.
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        $documento = Documento::where('id', $id)->where('empresa_id', $empresaId)->first();
        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado'], 404);
        }

        $envio = DocumentoArDigitalEnvio::where('id', $envioId)
            ->where('documento_id', $documento->id)
            ->where('empresa_id', $empresaId)
            ->first();

        if (!$envio) {
            return response()->json(['message' => 'Envio AR não encontrado'], 404);
        }

        $service = GreenSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json(['message' => 'GreenSign não configurada ou inativa.'], 400);
        }

        try {
            $resultado = $service->consultarStatusDestinatario($envio, $validated['email']);

            if (!($resultado['sucesso'] ?? false)) {
                return response()->json([
                    'sucesso' => false,
                    'message' => $resultado['mensagem'] ?? 'Erro ao consultar a GreenSign.',
                ], 422);
            }

            // Atualiza o destinatário correspondente com o status/laudo mais
            // recente pelo MESMO ponto de escrita que sincronizarEnvio usa em lote
            // (ver GreenSignService::aplicarResultadoDestinatario) -- antes isto
            // era um laço copiado aqui dentro, que envelhecia em separado. Quando
            // o laudo vem em base64 (caso normal), e' aqui que ele e' salvo em
            // disco e o CAMINHO local vira o `laudo_url` do destinatario.
            $service->aplicarResultadoDestinatario($envio, $validated['email'], $resultado);

            // Depois de persistir o destinatário atualizado -- vale mesmo quando o
            // laudo ainda não veio: o status/entrega pode ter mudado assim mesmo.
            NotificacaoExtrajudicialSyncService::sincronizar(
                $envio->fresh(),
                NotificacaoExtrajudicialAvisoService::aoSincronizar(...)
            );

            $envioAtualizado = $envio->fresh();
            $laudoSalvo = collect($envioAtualizado->destinatarios ?? [])->firstWhere('email', $validated['email'])['laudo_url'] ?? null;

            if (empty($laudoSalvo)) {
                return response()->json([
                    'sucesso' => false,
                    'message' => 'O laudo deste destinatário ainda não foi disponibilizado pela API da GreenSign.',
                ]);
            }

            return response()->json([
                'sucesso' => true,
                'laudo_url' => $laudoSalvo,
                'envio' => $service->formatarEnvio($envioAtualizado),
            ]);
        } catch (\Throwable $e) {
            // Captura qualquer excecao aqui em vez de deixar virar um 500 cru:
            // sem isso a resposta de erro do Laravel as vezes nao carrega os
            // headers de CORS, e o navegador mostra "erro de CORS" escondendo
            // a causa real (que fica no log).
            Log::error('GreenSign: excecao em baixarLaudo', [
                'envio_id' => $envioId,
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            return response()->json([
                'sucesso' => false,
                'message' => 'Erro interno ao consultar/baixar o laudo.',
            ], 500);
        }
    }

    /**
     * Baixa de verdade o ARQUIVO do laudo (bytes do PDF) -- a GreenSign não
     * devolve um link pra baixar depois; o PDF inteiro vem embutido em base64
     * na própria consulta de status (ver GreenSignService::mapearStatusV7) e
     * fica salvo localmente (`laudo_url` aqui é o CAMINHO local, não uma URL
     * da GreenSign) assim que chega. Este endpoint só serve esse arquivo já
     * salvo como anexo pronto pra baixar.
     */
    public function baixarLaudoArquivo(Request $request, int $id, int $envioId)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        $documento = Documento::where('id', $id)->where('empresa_id', $empresaId)->first();
        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado'], 404);
        }

        $envio = DocumentoArDigitalEnvio::where('id', $envioId)
            ->where('documento_id', $documento->id)
            ->where('empresa_id', $empresaId)
            ->first();

        if (!$envio) {
            return response()->json(['message' => 'Envio AR não encontrado'], 404);
        }

        $destinatario = collect($envio->destinatarios ?? [])->firstWhere('email', $validated['email']);
        $laudoUrl = $destinatario['laudo_url'] ?? null;
        if (!$laudoUrl) {
            return response()->json(['message' => 'Laudo ainda não disponibilizado para este destinatário.'], 404);
        }

        $service = GreenSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json(['message' => 'GreenSign não configurada ou inativa.'], 400);
        }

        $arquivo = $service->baixarConteudoLaudo($laudoUrl);
        if (!$arquivo) {
            return response()->json(['message' => 'Não foi possível baixar o laudo junto à GreenSign. Tente novamente em instantes.'], 502);
        }

        $nomeArquivo = \Illuminate\Support\Str::slug(pathinfo($documento->titulo, PATHINFO_FILENAME) ?: 'documento') . '-laudo.pdf';

        return response($arquivo['conteudo'], 200, [
            'Content-Type' => $arquivo['content_type'],
            'Content-Disposition' => 'attachment; filename="' . $nomeArquivo . '"',
        ]);
    }

    /**
     * Config do visualizador OnlyOffice (somente leitura) pro laudo -- mesmo
     * padrao de OnlyOfficeController::config(), mas apontando pro PDF do
     * laudo salvo localmente (ver GreenSignService::salvarLaudoLocal) em vez
     * de um Documento. Sem callbackUrl: nunca e' salvo de volta.
     */
    public function laudoOnlyofficeConfig(Request $request, int $id, int $envioId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $validated = $request->validate(['email' => 'required|email']);

        $documento = Documento::where('id', $id)->where('empresa_id', $empresaId)->first();
        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado'], 404);
        }

        $envio = DocumentoArDigitalEnvio::where('id', $envioId)
            ->where('documento_id', $documento->id)
            ->where('empresa_id', $empresaId)
            ->first();

        if (!$envio) {
            return response()->json(['message' => 'Envio AR não encontrado'], 404);
        }

        $destinatario = collect($envio->destinatarios ?? [])->firstWhere('email', $validated['email']);
        $laudoPath = $destinatario['laudo_url'] ?? null;
        if (!$laudoPath) {
            return response()->json(['message' => 'Laudo ainda não disponibilizado para este destinatário.'], 404);
        }

        $serverUrl = rtrim(config('services.onlyoffice.server_url', env('ONLYOFFICE_SERVER_URL', 'http://localhost:8080')), '/');
        $jwtSecret = config('services.onlyoffice.jwt_secret', env('ONLYOFFICE_JWT_SECRET', ''));
        $appUrl = rtrim(config('app.url'), '/');
        $backendUrlParaOnlyOffice = rtrim(config('services.onlyoffice.backend_url') ?: $appUrl, '/');

        $fileUrl = $backendUrlParaOnlyOffice . '/storage/' . $laudoPath;
        $nomeArquivo = $destinatario['laudo_nome_arquivo']
            ?? (\Illuminate\Support\Str::slug(pathinfo($documento->titulo, PATHINFO_FILENAME) ?: 'documento') . '-laudo.pdf');

        $config = [
            'document' => [
                'fileType' => 'pdf',
                'key' => 'laudo_' . $envio->id . '_' . md5($validated['email']) . '_' . ($envio->updated_at?->timestamp ?? time()),
                'title' => $nomeArquivo,
                'url' => $fileUrl,
                'permissions' => [
                    'edit' => false,
                    'download' => false,
                    'print' => true,
                    'comment' => false,
                    'review' => false,
                    'copy' => true,
                    'modifyContentControl' => false,
                    'fillForms' => false,
                    'chat' => false,
                ],
            ],
            'documentType' => 'pdf',
            'editorConfig' => [
                'mode' => 'view',
                'lang' => 'pt-BR',
                'user' => [
                    'id' => (string) ($request->user()?->id ?? 'guest'),
                    'name' => $request->user()?->name ?? 'Usuário',
                ],
                'customization' => [
                    'autosave' => false,
                    'forcesave' => false,
                    'compactHeader' => true,
                    'toolbarNoTabs' => false,
                    'comments' => false,
                    'hideRightMenu' => true,
                    'uiTheme' => 'theme-light',
                ],
            ],
            'height' => '100%',
            'width' => '100%',
        ];

        $jwtEnabledCfg = config('services.onlyoffice.jwt_enabled');
        $jwtDisabled = $jwtEnabledCfg === false || strtolower((string) $jwtEnabledCfg) === 'false';

        if ($jwtSecret && !$jwtDisabled) {
            $config['token'] = $this->gerarJwtOnlyOffice([
                'document' => $config['document'],
                'documentType' => $config['documentType'],
                'editorConfig' => $config['editorConfig'],
            ], $jwtSecret);
        }

        return response()->json(['config' => $config, 'serverUrl' => $serverUrl]);
    }

    private function gerarJwtOnlyOffice(array $payload, string $secret): string
    {
        $header = $this->base64UrlEncodeOnlyOffice(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = $this->base64UrlEncodeOnlyOffice(json_encode(['payload' => $payload]));
        $signature = $this->base64UrlEncodeOnlyOffice(hash_hmac('sha256', "$header.$body", $secret, true));
        return "$header.$body.$signature";
    }

    private function base64UrlEncodeOnlyOffice(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function exigeModuloGreenSign(int $empresaId): ?JsonResponse
    {
        if (!PermissaoService::planoTemModulo($empresaId, 'greensign')) {
            return response()->json([
                'message' => 'Módulo GreenSign (AR digital) não disponível no plano da empresa.',
            ], 403);
        }

        return null;
    }

    /**
     * Empresa do contexto, ja validada pelo middleware `empresa.contexto`.
     *
     * Antes cada controller relia o header `X-Empresa-Id` por conta propria e
     * confiava nele. A resolucao e a checagem de vinculo agora acontecem uma
     * vez so, antes do controller rodar.
     */
    private function getEmpresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }

}
