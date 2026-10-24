<?php

namespace Tests\Feature\Seguranca;

use App\Models\User;
use App\Services\LoginThrottleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LoginBloqueioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Este teste mede o bloqueio POR CONTA. O throttle por IP (Task 8)
        // usa cache array, que persiste durante todo o processo do PHPUnit —
        // sem desligar aqui, os testes seguintes desta classe receberiam 429
        // por IP e passariam/falhariam pelo motivo errado.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    private function usuario(): User
    {
        return User::factory()->create([
            'email' => 'pessoa@exemplo.com',
            'password' => Hash::make('senha-correta'),
            'tipo' => 'empresa',
            'ativo' => true,
        ]);
    }

    private function tentarErrado(): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/login', [
            'email' => 'pessoa@exemplo.com',
            'password' => 'senha-errada',
        ]);
    }

    public function test_bloqueia_apos_cinco_tentativas(): void
    {
        $this->usuario();

        for ($i = 0; $i < LoginThrottleService::LIMITE_CURTO; $i++) {
            $this->tentarErrado();
        }

        $this->tentarErrado()->assertStatus(429);
    }

    public function test_login_correto_zera_o_contador(): void
    {
        $user = $this->usuario();
        $this->tentarErrado();
        $this->tentarErrado();

        $this->postJson('/api/login', [
            'email' => 'pessoa@exemplo.com',
            'password' => 'senha-correta',
        ])->assertOk();

        $this->assertSame(0, $user->fresh()->tentativas_login_falhas);
    }

    public function test_login_devolve_email_verificado(): void
    {
        $this->usuario();

        $this->postJson('/api/login', [
            'email' => 'pessoa@exemplo.com',
            'password' => 'senha-correta',
        ])->assertOk()->assertJsonPath('user.email_verificado', true);
    }

    public function test_conta_bloqueada_nao_entra_nem_com_senha_certa(): void
    {
        $user = $this->usuario();
        $user->forceFill(['bloqueado_ate' => now()->addMinutes(10)])->save();

        $this->postJson('/api/login', [
            'email' => 'pessoa@exemplo.com',
            'password' => 'senha-correta',
        ])->assertStatus(429);
    }
}
