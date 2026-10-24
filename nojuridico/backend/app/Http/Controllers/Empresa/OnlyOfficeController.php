<?php

namespace App\Http\Controllers\Empresa;

use App\Services\Documentos\TextoDocumentoService;
use App\Services\OnlyOfficeCallbackTokenService;
use App\Services\PermissaoService;
use App\Http\Controllers\Controller;
use App\Models\Documento;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class OnlyOfficeController extends Controller
{
    /**
     * Retorna a configuração do editor OnlyOffice para um documento.
     * O frontend usa esse JSON para instanciar o DocsAPI.DocEditor.
     */
    public function config(Request $request, int $id)
    {
        $documento = Documento::findOrFail($id);
        $empresaId = $request->attributes->get('empresa_id');
        $modoPedido = $request->query('modo', 'edit');
        $habilidade = $modoPedido === 'view' ? 'arquivos.visualizar' : 'arquivos.editar';

        // O documento precisa ser da empresa do contexto: antes bastava mandar
        // o empresa_id do alvo no header X-Empresa-Id para abrir documento de
        // qualquer empresa.
        if (!$empresaId || $documento->empresa_id !== (int) $empresaId
            || !PermissaoService::pode($request->user(), (int) $empresaId, $habilidade)) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        if (!$documento->arquivo_path) {
            return response()->json(['message' => 'Documento não possui arquivo .docx'], 422);
        }

        $ext = strtolower(pathinfo($documento->arquivo_path, PATHINFO_EXTENSION));
        if (!in_array($ext, ['docx', 'doc', 'pdf'])) {
            return response()->json(['message' => 'OnlyOffice disponível apenas para arquivos .docx ou .pdf'], 422);
        }

        $modo = $request->query('modo', 'edit'); // 'edit' ou 'view'

        $serverUrl  = rtrim(config('services.onlyoffice.server_url', env('ONLYOFFICE_SERVER_URL', 'http://localhost:8080')), '/');
        $jwtSecret  = config('services.onlyoffice.jwt_secret', env('ONLYOFFICE_JWT_SECRET', ''));

        // URL que o NAVEGADOR usa para acessar o backend
        $appUrl = rtrim(config('app.url'), '/');

        // URL que o SERVIDOR ONLYOFFICE (Docker) usa para acessar o backend.
        // Em desenvolvimento local com Docker: http://host.docker.internal:8001
        // Em produção: igual ao $appUrl
        // Via config(), igual a linha equivalente do configModelo abaixo: env()
        // puro devolve null quando a config esta cacheada.
        $backendUrlParaOnlyOffice = rtrim(config('services.onlyoffice.backend_url') ?: $appUrl, '/');

        $fileUrl     = $backendUrlParaOnlyOffice . '/storage/' . $documento->arquivo_path;
        // Token proprio, preso a este documento. Antes ia aqui o token Sanctum
        // do usuario — que o callback nunca conferia e que ficava no log do
        // Document Server.
        $tokenCallback = OnlyOfficeCallbackTokenService::emitirParaDocumento($request->user(), $documento);
        $callbackUrl = $backendUrlParaOnlyOffice . '/api/onlyoffice/callback/' . $id . '?token=' . $tokenCallback;

        $documentType = match ($ext) {
            'pdf'        => 'pdf',
            'docx', 'doc' => 'word',
            default      => 'word',
        };

        $isViewMode = ($modo === 'view');

        $config = [
            'document' => [
                'fileType' => $ext,
                'key'      => 'doc_' . $id . '_' . ($documento->updated_at?->timestamp ?? time()),
                'title'    => ($documento->titulo ?: "Documento $id") . '.' . $ext,
                'url'      => $fileUrl,
                'permissions' => [
                    'edit'               => !$isViewMode,
                    'download'           => true,
                    'print'              => true,
                    'comment'            => false,
                    'review'             => false,
                    'copy'               => true,
                    'modifyContentControl' => false,
                    'fillForms'          => false,
                    'chat'               => false,
                ],
            ],
            'documentType' => $documentType,
            'editorConfig' => [
                // Sempre mode=edit para evitar o index_loader.html do OnlyOffice 9.x
                // Em modo visualização, permissions.edit=false bloqueia alterações
                'mode' => 'edit',
                'lang' => 'pt-BR',
                'user' => [
                    'id'   => (string) ($request->user()?->id ?? 'guest'),
                    'name' => $request->user()?->name ?? 'Usuário',
                ],
                'customization' => [
                    'autosave'      => !$isViewMode,
                    'forcesave'     => false,
                    'compactHeader' => true,
                    'toolbarNoTabs' => false,
                    'comments'      => false,
                    'hideRightMenu' => $isViewMode,
                    'uiTheme'       => 'theme-light',
                ],
            ],
            'height' => '100%',
            'width'  => '100%',
        ];

        if (!$isViewMode) {
            $config['editorConfig']['callbackUrl'] = $callbackUrl;
        }

        // Assinar com JWT apenas se estiver configurado E não for ambiente local sem JWT.
        // Lido via config() (não env() direto) pra continuar correto mesmo com
        // `php artisan config:cache` rodado -- ver "Armadilhas conhecidas" em docs/DEPLOY.md.
        $jwtEnabledCfg = config('services.onlyoffice.jwt_enabled');
        $jwtDisabled = $jwtEnabledCfg === false
            || strtolower((string) $jwtEnabledCfg) === 'false';

        if ($jwtSecret && !$jwtDisabled) {
            // Assina apenas os campos relevantes para o OnlyOffice
            $payloadParaAssinar = [
                'document'     => $config['document'],
                'documentType' => $config['documentType'],
                'editorConfig' => $config['editorConfig'],
            ];
            $config['token'] = $this->gerarJwt($payloadParaAssinar, $jwtSecret);
        }

        return response()->json([
            'config'     => $config,
            'serverUrl'  => $serverUrl,
            'documentId' => $id,
        ]);
    }

    /**
     * Callback chamado pelo servidor OnlyOffice quando o documento é salvo.
     * Status 2 = documento salvo (ready for download).
     * Status 6 = forçar salvar.
     */
    public function callback(Request $request, int $id)
    {
        if (!OnlyOfficeCallbackTokenService::valido($request->query('token'), 'documento', $id)) {
            Log::warning('OnlyOffice callback com token invalido', ['doc_id' => $id, 'ip' => $request->ip()]);
            return response()->json(['error' => 1, 'message' => 'Token de callback inválido'], 403);
        }

        $body   = $request->all();
        $status = $body['status'] ?? 0;

        Log::info('OnlyOffice callback', ['doc_id' => $id, 'status' => $status]);

        // Status 2 e 6 = arquivo pronto para download
        if (in_array($status, [2, 6])) {
            $downloadUrl = $body['url'] ?? null;

            if (!$downloadUrl) {
                Log::error('OnlyOffice callback sem URL', ['body' => $body]);
                return response()->json(['error' => 0]);
            }

            // A URL vem do corpo da requisicao. Sem restringir o host, ela
            // apontaria para qualquer lugar e o backend a buscaria — SSRF, e um
            // jeito de plantar conteudo arbitrario no documento.
            if (!OnlyOfficeCallbackTokenService::urlDeDownloadPermitida($downloadUrl)) {
                Log::warning('OnlyOffice callback com URL fora do servidor esperado', [
                    'doc_id' => $id, 'url' => $downloadUrl,
                ]);
                return response()->json(['error' => 0]);
            }

            try {
                $documento = Documento::findOrFail($id);

                // Baixa o arquivo salvo do servidor OnlyOffice
                $response = Http::timeout(60)->get($downloadUrl);

                if (!$response->successful()) {
                    Log::error('OnlyOffice: falha ao baixar arquivo salvo', ['status' => $response->status()]);
                    return response()->json(['error' => 1]);
                }

                $bytes    = $response->body();
                $ext      = strtolower(pathinfo($documento->arquivo_path ?? 'doc.docx', PATHINFO_EXTENSION));
                $newPath  = 'documentos/' . $documento->empresa_id . '/doc_' . $id . '_' . time() . '.' . $ext;
                $pathAnterior = $documento->arquivo_path;

                // Grava o novo ANTES de apagar o anterior, e confere se deu
                // certo. A ordem inversa (apagar, gravar sem checar, atualizar
                // o banco) perdia o documento sempre que a escrita falhava —
                // por permissao de diretorio, disco cheio, o que fosse: o
                // registro passava a apontar para um arquivo inexistente e o
                // original ja tinha ido embora.
                if (!Storage::disk('public')->put($newPath, $bytes)) {
                    Log::error('OnlyOffice: falha ao gravar o arquivo salvo', [
                        'doc_id' => $id,
                        'path' => $newPath,
                    ]);

                    return response()->json(['error' => 1]);
                }

                if ($pathAnterior && $pathAnterior !== $newPath) {
                    Storage::disk('public')->delete($pathAnterior);
                }

                $documento->arquivo_path    = $newPath;
                $documento->tipo_arquivo    = $ext;
                $documento->tamanho_arquivo = strlen($bytes) ?: null;
                $documento->conteudo_html   = null; // invalida cache HTML
                $documento->save();

                // Arquivo trocado pelo OnlyOffice -- o texto extraido antes
                // (Camada 0 da IA que le e busca dentro dos documentos) nao
                // vale mais.
                (new TextoDocumentoService())->marcarPendente($documento);

                // Registra histórico
                $documento->historicos()->create([
                    'acao'      => 'Editado via OnlyOffice e salvo',
                    'usuario_id' => $documento->criado_por ?? null,
                ]);

                Log::info('OnlyOffice: documento salvo com sucesso', ['doc_id' => $id, 'path' => $newPath]);

            } catch (\Throwable $e) {
                Log::error('OnlyOffice: exceção ao salvar documento', ['error' => $e->getMessage()]);
                return response()->json(['error' => 1]);
            }
        }

        // OnlyOffice exige {"error": 0} para confirmar recebimento
        return response()->json(['error' => 0]);
    }

    /**
     * Retorna a configuração do editor OnlyOffice para um MODELO (template DOCX).
     */
    public function configModelo(Request $request, int $id)
    {
        $modelo = \App\Models\Modelo::findOrFail($id);

        $empresaId = $request->attributes->get('empresa_id');

        // Editar modelo e acao de modelo, nao de documento: exige
        // modelos.editar. E o modelo tem de ser da empresa do contexto.
        if (!$empresaId || $modelo->empresa_id !== (int) $empresaId
            || !PermissaoService::pode($request->user(), (int) $empresaId, 'modelos.editar')) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        if (!$modelo->arquivo_docx) {
            return response()->json(['message' => 'Modelo não possui arquivo .docx'], 422);
        }

        $ext = strtolower(pathinfo($modelo->arquivo_docx, PATHINFO_EXTENSION));
        if (!in_array($ext, ['docx', 'doc'])) {
            return response()->json(['message' => 'OnlyOffice disponível apenas para arquivos .docx'], 422);
        }

        $modo      = $request->query('modo', 'edit');
        $serverUrl = rtrim(config('services.onlyoffice.server_url', env('ONLYOFFICE_SERVER_URL', 'http://localhost:8080')), '/');
        $jwtSecret = config('services.onlyoffice.jwt_secret', env('ONLYOFFICE_JWT_SECRET', ''));
        $appUrl    = rtrim(config('app.url'), '/');
        $backendUrl = rtrim(config('services.onlyoffice.backend_url') ?: env('ONLYOFFICE_BACKEND_URL', $appUrl), '/');

        $fileUrl     = $backendUrl . '/storage/' . $modelo->arquivo_docx;
        $tokenCallback = OnlyOfficeCallbackTokenService::emitirParaModelo($request->user(), $modelo);
        $callbackUrl = $backendUrl . '/api/onlyoffice/modelo-callback/' . $id . '?token=' . $tokenCallback;
        $isViewMode  = ($modo === 'view');

        $config = [
            'document' => [
                'fileType' => $ext,
                'key'      => 'modelo_' . $id . '_' . ($modelo->updated_at?->timestamp ?? time()),
                'title'    => ($modelo->nome ?: "Modelo $id") . '.' . $ext,
                'url'      => $fileUrl,
                'permissions' => [
                    'edit'               => !$isViewMode,
                    'download'           => true,
                    'print'              => true,
                    'comment'            => false,
                    'review'             => false,
                    'copy'               => true,
                    'modifyContentControl' => false,
                    'fillForms'          => false,
                    'chat'               => false,
                ],
            ],
            'documentType' => 'word',
            'editorConfig' => [
                'mode' => 'edit',
                'lang' => 'pt-BR',
                'user' => [
                    'id'   => (string) ($request->user()?->id ?? 'guest'),
                    'name' => $request->user()?->name ?? 'Usuário',
                ],
                'customization' => [
                    'autosave'      => !$isViewMode,
                    'forcesave'     => false,
                    'compactHeader' => true,
                    'toolbarNoTabs' => false,
                    'comments'      => false,
                    'hideRightMenu' => $isViewMode,
                    'uiTheme'       => 'theme-light',
                ],
            ],
            'height' => '100%',
            'width'  => '100%',
        ];

        if (!$isViewMode) {
            $config['editorConfig']['callbackUrl'] = $callbackUrl;
        }

        $jwtEnabledCfg = config('services.onlyoffice.jwt_enabled', env('ONLYOFFICE_JWT_ENABLED', 'true'));
        $jwtDisabled = $jwtEnabledCfg === false
            || strtolower((string) $jwtEnabledCfg) === 'false';

        if ($jwtSecret && !$jwtDisabled) {
            $config['token'] = $this->gerarJwt([
                'document'     => $config['document'],
                'documentType' => $config['documentType'],
                'editorConfig' => $config['editorConfig'],
            ], $jwtSecret);
        }

        return response()->json(['config' => $config, 'serverUrl' => $serverUrl, 'documentId' => $id]);
    }

    /**
     * Callback do OnlyOffice para salvar alterações em um MODELO.
     */
    public function callbackModelo(Request $request, int $id)
    {
        if (!OnlyOfficeCallbackTokenService::valido($request->query('token'), 'modelo', $id)) {
            Log::warning('OnlyOffice modelo-callback com token invalido', ['modelo_id' => $id, 'ip' => $request->ip()]);
            return response()->json(['error' => 1, 'message' => 'Token de callback inválido'], 403);
        }

        $body   = $request->all();
        $status = $body['status'] ?? 0;

        Log::info('OnlyOffice callbackModelo', ['modelo_id' => $id, 'status' => $status]);

        if (in_array($status, [2, 6])) {
            $downloadUrl = $body['url'] ?? null;
            if (!$downloadUrl) return response()->json(['error' => 0]);

            try {
                $modelo   = \App\Models\Modelo::findOrFail($id);
                if (!OnlyOfficeCallbackTokenService::urlDeDownloadPermitida($downloadUrl)) {
                    Log::warning('OnlyOffice modelo-callback com URL fora do servidor esperado', [
                        'modelo_id' => $id, 'url' => $downloadUrl,
                    ]);
                    return response()->json(['error' => 0]);
                }

                $response = Http::timeout(60)->get($downloadUrl);
                if (!$response->successful()) return response()->json(['error' => 1]);

                $bytes   = $response->body();
                $ext     = strtolower(pathinfo($modelo->arquivo_docx ?? 'modelo.docx', PATHINFO_EXTENSION));
                $newPath = 'modelos/' . $modelo->empresa_id . '/modelo_' . $id . '_' . time() . '.' . $ext;

                // Mesma ordem segura do callback de documento: grava, confere,
                // so entao apaga o anterior.
                $pathAnterior = $modelo->arquivo_docx;

                if (!Storage::disk('public')->put($newPath, $bytes)) {
                    Log::error('OnlyOffice: falha ao gravar o modelo salvo', [
                        'modelo_id' => $id,
                        'path' => $newPath,
                    ]);

                    return response()->json(['error' => 1]);
                }

                if ($pathAnterior && $pathAnterior !== $newPath) {
                    Storage::disk('public')->delete($pathAnterior);
                }

                $modelo->arquivo_docx = $newPath;
                $modelo->tamanho_bytes = strlen($bytes) ?: null;
                $modelo->save();

                Log::info('OnlyOffice: modelo salvo', ['modelo_id' => $id, 'path' => $newPath]);
            } catch (\Throwable $e) {
                Log::error('OnlyOffice callbackModelo erro', ['error' => $e->getMessage()]);
                return response()->json(['error' => 1]);
            }
        }

        return response()->json(['error' => 0]);
    }

    /**
     * Gera um JWT HS256 simples para assinar o config do OnlyOffice.
     */
    protected function gerarJwt(array $payload, string $secret): string
    {
        $header    = $this->base64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body      = $this->base64UrlEncode(json_encode(['payload' => $payload]));
        $signature = $this->base64UrlEncode(hash_hmac('sha256', "$header.$body", $secret, true));
        return "$header.$body.$signature";
    }

    protected function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
