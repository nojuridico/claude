<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ModeloAdmin;
use Illuminate\Http\Request;

class OnlyOfficeController extends Controller
{
    /**
     * Configuração somente-leitura do OnlyOffice pra pré-visualizar um modelo
     * do admin (global, sem empresa_id) -- usado no botão "Visualizar" da
     * tela de Modelos do admin. Nunca edita/salva de volta (permissions.edit
     * = false), então não precisa de callbackUrl nem de token de autorização
     * pro OnlyOffice chamar de volta o backend.
     */
    public function configModeloAdmin(Request $request, int $id)
    {
        $modelo = ModeloAdmin::findOrFail($id);

        if (!$modelo->arquivo_docx) {
            return response()->json(['message' => 'Modelo não possui arquivo .docx'], 422);
        }

        $ext = strtolower(pathinfo($modelo->arquivo_docx, PATHINFO_EXTENSION));
        if (!in_array($ext, ['docx', 'doc'])) {
            return response()->json(['message' => 'OnlyOffice disponível apenas para arquivos .docx'], 422);
        }

        $serverUrl  = rtrim(config('services.onlyoffice.server_url', env('ONLYOFFICE_SERVER_URL', 'http://localhost:8080')), '/');
        $jwtSecret  = config('services.onlyoffice.jwt_secret', env('ONLYOFFICE_JWT_SECRET', ''));
        $appUrl     = rtrim(config('app.url'), '/');
        $backendUrl = rtrim(config('services.onlyoffice.backend_url') ?: env('ONLYOFFICE_BACKEND_URL', $appUrl), '/');

        $fileUrl = $backendUrl . '/storage/' . $modelo->arquivo_docx;

        $config = [
            'document' => [
                'fileType' => $ext,
                'key'      => 'modeloadmin_' . $id . '_' . ($modelo->updated_at?->timestamp ?? time()),
                'title'    => ($modelo->nome ?: "Modelo $id") . '.' . $ext,
                'url'      => $fileUrl,
                'permissions' => [
                    'edit'                 => false,
                    'download'             => true,
                    'print'                => true,
                    'comment'              => false,
                    'review'               => false,
                    'copy'                 => true,
                    'modifyContentControl' => false,
                    'fillForms'            => false,
                    'chat'                 => false,
                ],
            ],
            'documentType' => 'word',
            'editorConfig' => [
                // Sempre 'edit' pra nao cair no index_loader.html do OnlyOffice 9.x --
                // permissions.edit=false acima ja bloqueia qualquer alteracao.
                'mode' => 'edit',
                'lang' => 'pt-BR',
                'user' => [
                    'id'   => (string) ($request->user()?->id ?? 'admin'),
                    'name' => $request->user()?->name ?? 'Administrador',
                ],
                'customization' => [
                    'autosave'      => false,
                    'forcesave'     => false,
                    'compactHeader' => true,
                    'toolbarNoTabs' => false,
                    'comments'      => false,
                    'hideRightMenu' => true,
                    'uiTheme'       => 'theme-light',
                ],
            ],
            'height' => '100%',
            'width'  => '100%',
        ];

        $jwtEnabledCfg = config('services.onlyoffice.jwt_enabled', env('ONLYOFFICE_JWT_ENABLED', 'true'));
        $jwtDisabled = $jwtEnabledCfg === false || strtolower((string) $jwtEnabledCfg) === 'false';

        if ($jwtSecret && !$jwtDisabled) {
            $config['token'] = $this->gerarJwt([
                'document'     => $config['document'],
                'documentType' => $config['documentType'],
                'editorConfig' => $config['editorConfig'],
            ], $jwtSecret);
        }

        return response()->json(['config' => $config, 'serverUrl' => $serverUrl, 'documentId' => $id]);
    }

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
