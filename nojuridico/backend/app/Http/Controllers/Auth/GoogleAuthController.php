<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\ConfiguracaoSaas;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

/**
 * Login/cadastro com Google via Socialite.
 *
 * Fluxo:
 *  1) Frontend manda usuario para GET /api/auth/google/redirect
 *  2) Backend redireciona pro Google
 *  3) Google redireciona pro callback (configurado no console)
 *  4) Backend busca/cria usuario, gera token Sanctum, redireciona pro frontend com token
 *     na URL: {APP_FRONTEND_URL}/auth/google/callback?token=...&redirect=...
 *  5) Frontend pega o token da URL, salva no localStorage e redireciona conforme `redirect`
 */
class GoogleAuthController extends Controller
{
    /**
     * Carrega config do Google a partir do banco antes do Socialite ler.
     */
    private function bootGoogleConfig(): bool
    {
        $config = ConfiguracaoSaas::getConfig();
        if (empty($config->google_client_id) || empty($config->google_client_secret)) {
            return false;
        }
        Config::set('services.google.client_id', $config->google_client_id);
        Config::set('services.google.client_secret', $config->google_client_secret);
        Config::set('services.google.redirect', $config->google_redirect_uri ?: url('/api/auth/google/callback'));
        return true;
    }

    public function redirect(Request $request)
    {
        if (!$this->bootGoogleConfig()) {
            return response()->json(['message' => 'Google OAuth nao configurado pelo admin.'], 500);
        }
        return Socialite::driver('google')->stateless()->redirect();
    }

    public function callback(Request $request)
    {
        if (!$this->bootGoogleConfig()) {
            return $this->redirectFrontendComErro('Google OAuth nao configurado pelo admin.');
        }

        try {
            /** @var \Laravel\Socialite\Two\User $googleUser */
            $googleUser = Socialite::driver('google')->stateless()->user();
        } catch (\Throwable $e) {
            Log::error('Google OAuth: erro no callback', ['error' => $e->getMessage()]);
            return $this->redirectFrontendComErro('Falha na autenticacao com o Google.');
        }

        if (empty($googleUser->getEmail())) {
            return $this->redirectFrontendComErro('Conta Google sem email valido.');
        }

        // Procura por google_id primeiro, dps por email
        $user = User::where('google_id', $googleUser->getId())->first();
        if (!$user) {
            $user = User::where('email', $googleUser->getEmail())->first();
            if ($user) {
                // Conta ja existia com email/senha — vincula google_id
                $user->update([
                    'google_id' => $googleUser->getId(),
                    'avatar' => $googleUser->getAvatar() ?: $user->avatar,
                ]);
            } else {
                // Cria novo usuario (sem empresa — empresa eh criada no checkout)
                $user = User::create([
                    'name' => $googleUser->getName() ?: $googleUser->getNickname() ?: 'Usuario Google',
                    'email' => $googleUser->getEmail(),
                    'google_id' => $googleUser->getId(),
                    'avatar' => $googleUser->getAvatar(),
                    'tipo' => 'empresa',
                    'ativo' => true,
                    'password' => null,
                    // Google ja validou a posse do endereco; nao faz sentido pedir de novo.
                    'email_verified_at' => now(),
                ]);
            }
        }

        if (!$user->ativo) {
            return $this->redirectFrontendComErro('Usuario inativo. Contate o administrador.');
        }

        $token = $user->createToken('auth-google')->plainTextToken;

        // Decide para onde mandar
        $temEmpresaValida = $user->empresas()
            ->where('empresas.ativo', true)
            ->whereHas('assinaturas', function ($q) {
                $q->where('ativo', true)->whereDate('data_fim', '>=', now()->toDateString());
            })
            ->exists();

        $redirect = $temEmpresaValida ? '/empresa' : '/checkout';

        $frontendUrl = config('app.frontend_url') ?: env('APP_FRONTEND_URL') ?: 'http://localhost:5173';
        $params = http_build_query([
            'token' => $token,
            'redirect' => $redirect,
            'user_id' => $user->id,
        ]);
        return redirect()->away("{$frontendUrl}/auth/google/callback?{$params}");
    }

    private function redirectFrontendComErro(string $msg)
    {
        $frontendUrl = config('app.frontend_url') ?: env('APP_FRONTEND_URL') ?: 'http://localhost:5173';
        $params = http_build_query(['error' => $msg]);
        return redirect()->away("{$frontendUrl}/auth/google/callback?{$params}");
    }
}
