<?php

namespace App\Services;

use App\Mail\ConfirmacaoEmailMail;
use App\Mail\EmailConfirmadoMail;
use App\Models\ConfiguracaoSaas;
use App\Models\EmailVerificacao;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class EmailVerificacaoService
{
    public const HORAS_EXPIRACAO = 24;
    public const MAX_TENTATIVAS_CODIGO = 5;

    /**
     * @return array{token: string, codigo: string}
     */
    public static function gerar(User $user): array
    {
        EmailVerificacao::where('user_id', $user->id)->delete();

        $token = Str::random(64);
        $codigo = (string) random_int(100000, 999999);

        EmailVerificacao::create([
            'user_id' => $user->id,
            // Guarda so o hash: quem ler o banco nao consegue confirmar contas.
            'token' => hash('sha256', $token),
            'codigo' => Hash::make($codigo),
            'expira_em' => now()->addHours(self::HORAS_EXPIRACAO),
            'tentativas' => 0,
        ]);

        return ['token' => $token, 'codigo' => $codigo];
    }

    public static function enviar(User $user): bool
    {
        $dados = self::gerar($user);

        if (!MailConfigService::configurar()) {
            Log::warning('Verificacao de e-mail nao enviada: SMTP nao configurado.', ['user_id' => $user->id]);

            return false;
        }

        $config = ConfiguracaoSaas::getConfig();
        $nomeSistema = $config?->nome_sistema ?? 'NoJurídico';

        try {
            Mail::to($user->email)->send(new ConfirmacaoEmailMail(
                $user->name,
                $user->email,
                self::urlConfirmacao($dados['token']),
                $dados['codigo'],
                self::HORAS_EXPIRACAO,
                $nomeSistema,
                $nomeSistema,
            ));

            return true;
        } catch (\Throwable $e) {
            Log::error('Falha ao enviar verificacao de e-mail: ' . $e->getMessage(), ['user_id' => $user->id]);

            return false;
        }
    }

    public static function confirmarPorToken(string $token): ?User
    {
        $linha = EmailVerificacao::where('token', hash('sha256', $token))->first();

        if (!$linha || $linha->expirou()) {
            return null;
        }

        $user = $linha->user;
        if (!$user) {
            return null;
        }

        self::marcarVerificado($user);
        $linha->delete();

        return $user;
    }

    public static function confirmarPorCodigo(User $user, string $codigo): bool
    {
        $linha = EmailVerificacao::where('user_id', $user->id)->first();

        if (!$linha || $linha->expirou()) {
            return false;
        }

        if (!Hash::check($codigo, $linha->codigo)) {
            $linha->increment('tentativas');

            if ($linha->fresh()->tentativas >= self::MAX_TENTATIVAS_CODIGO) {
                // Queima o codigo: forca reenvio em vez de deixar continuar
                // tentando ate acertar 6 digitos.
                $linha->delete();
            }

            return false;
        }

        self::marcarVerificado($user);
        $linha->delete();

        return true;
    }

    private static function marcarVerificado(User $user): void
    {
        $user->forceFill(['email_verified_at' => now()])->save();

        try {
            if (MailConfigService::configurar()) {
                $config = ConfiguracaoSaas::getConfig();
                Mail::to($user->email)->send(new EmailConfirmadoMail(
                    $user->name,
                    $user->email,
                    self::urlFrontend(),
                    $config?->nome_sistema ?? 'NoJurídico',
                ));
            }
        } catch (\Throwable $e) {
            // Confirmacao ja aconteceu; falhar o aviso nao pode desfazer isso.
            Log::warning('Falha ao enviar aviso de e-mail confirmado: ' . $e->getMessage());
        }
    }

    public static function urlConfirmacao(string $token): string
    {
        return self::urlFrontend() . '/verificar-email?token=' . urlencode($token);
    }

    private static function urlFrontend(): string
    {
        return rtrim(config('app.frontend_url', config('app.url')), '/');
    }
}
