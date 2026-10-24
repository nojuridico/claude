<?php

namespace Tests\Feature\Seguranca;

use App\Models\User;
use App\Services\LoginThrottleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class LoginThrottleServiceTest extends TestCase
{
    use RefreshDatabase;

    private function req(): Request
    {
        return Request::create('/api/login', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.7']);
    }

    private function falhar(User $user, int $vezes): void
    {
        for ($i = 0; $i < $vezes; $i++) {
            LoginThrottleService::registrarFalha($user, $this->req());
        }
    }

    public function test_nao_bloqueia_antes_do_limite(): void
    {
        $user = User::factory()->create();
        $this->falhar($user, LoginThrottleService::LIMITE_CURTO - 1);

        $this->assertNull(LoginThrottleService::minutosRestantes($user->fresh()));
    }

    public function test_bloqueia_por_15_minutos_no_quinto_erro(): void
    {
        $user = User::factory()->create();
        $this->falhar($user, LoginThrottleService::LIMITE_CURTO);

        $restante = LoginThrottleService::minutosRestantes($user->fresh());

        $this->assertNotNull($restante);
        $this->assertLessThanOrEqual(LoginThrottleService::MINUTOS_CURTO, $restante);
        $this->assertGreaterThan(0, $restante);
    }

    public function test_escala_para_uma_hora_no_decimo_erro(): void
    {
        $user = User::factory()->create();
        $this->falhar($user, LoginThrottleService::LIMITE_LONGO);

        $restante = LoginThrottleService::minutosRestantes($user->fresh());

        $this->assertGreaterThan(LoginThrottleService::MINUTOS_CURTO, $restante);
        $this->assertLessThanOrEqual(LoginThrottleService::MINUTOS_LONGO, $restante);
    }

    public function test_limpar_zera_o_bloqueio(): void
    {
        $user = User::factory()->create();
        $this->falhar($user, LoginThrottleService::LIMITE_LONGO);

        LoginThrottleService::limpar($user);
        $user->refresh();

        $this->assertNull(LoginThrottleService::minutosRestantes($user));
        $this->assertSame(0, $user->tentativas_login_falhas);
        $this->assertNull($user->bloqueado_ate);
    }

    public function test_bloqueio_expirado_deixa_de_valer(): void
    {
        $user = User::factory()->create();
        $this->falhar($user, LoginThrottleService::LIMITE_CURTO);

        $user->forceFill(['bloqueado_ate' => now()->subMinute()])->save();

        $this->assertNull(LoginThrottleService::minutosRestantes($user->fresh()));
    }

    public function test_contador_reinicia_apos_24h_sem_falha(): void
    {
        $user = User::factory()->create();
        $this->falhar($user, 4);

        $user->forceFill(['ultima_tentativa_falha' => now()->subHours(25)])->save();
        LoginThrottleService::registrarFalha($user, $this->req());

        // A falha antiga caducou, entao esta conta como a primeira.
        $this->assertSame(1, $user->fresh()->tentativas_login_falhas);
        $this->assertNull(LoginThrottleService::minutosRestantes($user->fresh()));
    }
}
