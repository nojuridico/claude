<?php

namespace App\Services;

use App\Models\Documento;
use App\Models\Modelo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OnlyOfficeCallbackTokenService
{
    /**
     * Sessao de edicao pode ficar aberta muito tempo, e o OnlyOffice so chama o
     * callback ao salvar ou fechar. Um prazo curto quebraria o salvamento.
     */
    public const HORAS_VALIDADE = 24;

    public static function emitirParaDocumento(User $user, Documento $documento): string
    {
        return self::emitir($user, 'documento', $documento->id);
    }

    public static function emitirParaModelo(User $user, Modelo $modelo): string
    {
        return self::emitir($user, 'modelo', $modelo->id);
    }

    private static function emitir(User $user, string $tipo, int $recursoId): string
    {
        self::limparExpirados();

        $token = Str::random(48);

        DB::table('onlyoffice_callback_tokens')->insert([
            'user_id' => $user->id,
            'tipo' => $tipo,
            'recurso_id' => $recursoId,
            'token' => hash('sha256', $token),
            'expira_em' => now()->addHours(self::HORAS_VALIDADE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $token;
    }

    /**
     * O token vale para UM recurso. Nao e consumido no uso: o autosave dispara
     * o callback varias vezes na mesma sessao.
     */
    public static function valido(?string $token, string $tipo, int $recursoId): bool
    {
        if (!$token) {
            return false;
        }

        return DB::table('onlyoffice_callback_tokens')
            ->where('token', hash('sha256', $token))
            ->where('tipo', $tipo)
            ->where('recurso_id', $recursoId)
            ->where('expira_em', '>', now())
            ->exists();
    }

    /**
     * O corpo do callback traz a URL de onde baixar o arquivo salvo. Sem
     * restricao, quem chamasse a rota escolheria qualquer endereco e o backend
     * o buscaria — SSRF, alem de permitir plantar conteudo arbitrario no
     * documento. So o proprio Document Server e aceito.
     */
    public static function urlDeDownloadPermitida(?string $url): bool
    {
        if (!$url) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!$host) {
            return false;
        }

        $permitidos = [];
        foreach ([config('services.onlyoffice.server_url'), config('services.onlyoffice.backend_url')] as $base) {
            if ($base && ($h = parse_url($base, PHP_URL_HOST))) {
                $permitidos[] = strtolower($h);
            }
        }

        return $permitidos !== [] && in_array(strtolower($host), $permitidos, true);
    }

    private static function limparExpirados(): void
    {
        DB::table('onlyoffice_callback_tokens')->where('expira_em', '<', now()->subDay())->delete();
    }
}
