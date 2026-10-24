<?php

namespace App\Services;

use App\Mail\ContaBloqueadaMail;
use App\Models\ActivityLog;
use App\Models\ConfiguracaoSaas;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class LoginThrottleService
{
    public const LIMITE_CURTO = 5;
    public const LIMITE_LONGO = 10;
    public const MINUTOS_CURTO = 15;
    public const MINUTOS_LONGO = 60;

    /** Falhas mais antigas que isso nao contam mais. */
    private const HORAS_JANELA = 24;

    public static function minutosRestantes(User $user): ?int
    {
        if (!$user->bloqueado_ate || $user->bloqueado_ate->isPast()) {
            return null;
        }

        return max(1, (int) ceil(now()->diffInSeconds($user->bloqueado_ate) / 60));
    }

    public static function registrarFalha(User $user, Request $request): void
    {
        $expirou = $user->ultima_tentativa_falha
            && $user->ultima_tentativa_falha->lt(now()->subHours(self::HORAS_JANELA));

        $tentativas = $expirou ? 1 : $user->tentativas_login_falhas + 1;

        $minutos = null;
        if ($tentativas >= self::LIMITE_LONGO) {
            $minutos = self::MINUTOS_LONGO;
        } elseif ($tentativas >= self::LIMITE_CURTO) {
            $minutos = self::MINUTOS_CURTO;
        }

        $user->forceFill([
            'tentativas_login_falhas' => $tentativas,
            'ultima_tentativa_falha' => now(),
            'bloqueado_ate' => $minutos ? now()->addMinutes($minutos) : $user->bloqueado_ate,
        ])->save();

        if ($minutos !== null) {
            self::registrarBloqueio($user, $request, $tentativas, $minutos);
        }
    }

    public static function limpar(User $user): void
    {
        $user->forceFill([
            'tentativas_login_falhas' => 0,
            'bloqueado_ate' => null,
            'ultima_tentativa_falha' => null,
        ])->save();
    }

    private static function registrarBloqueio(User $user, Request $request, int $tentativas, int $minutos): void
    {
        try {
            ActivityLog::create([
                'acao' => 'login_bloqueado',
                'entidade' => 'User',
                'entidade_id' => $user->id,
                'user_id' => $user->id,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'descricao' => "Conta bloqueada por {$minutos} minutos apos {$tentativas} tentativas de login invalidas.",
            ]);
        } catch (\Throwable $e) {
            Log::warning('Falha ao registrar bloqueio em ActivityLog: ' . $e->getMessage());
        }

        try {
            if (!MailConfigService::configurar()) {
                return;
            }

            $config = ConfiguracaoSaas::getConfig();
            $urlLogin = rtrim(config('app.frontend_url', config('app.url')), '/') . '/login';

            Mail::to($user->email)->send(new ContaBloqueadaMail(
                $user->name,
                $user->email,
                (string) $request->ip(),
                now()->format('d/m/Y H:i'),
                $minutos,
                $tentativas,
                $urlLogin,
                $config?->nome_sistema ?? 'NoJurídico',
            ));
        } catch (\Throwable $e) {
            Log::warning('Falha ao enviar aviso de conta bloqueada: ' . $e->getMessage());
        }
    }
}
