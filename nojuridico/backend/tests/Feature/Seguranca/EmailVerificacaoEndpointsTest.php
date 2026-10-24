<?php

namespace Tests\Feature\Seguranca;

use App\Models\User;
use App\Services\EmailVerificacaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailVerificacaoEndpointsTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirma_por_token_publico(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        $dados = EmailVerificacaoService::gerar($user);

        $this->getJson('/api/email/verificacao/confirmar/' . $dados['token'])->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_token_invalido_devolve_422(): void
    {
        $this->getJson('/api/email/verificacao/confirmar/invalido')->assertStatus(422);
    }

    public function test_confirma_por_codigo_autenticado(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        $dados = EmailVerificacaoService::gerar($user);
        Sanctum::actingAs($user);

        $this->postJson('/api/email/verificacao/confirmar-codigo', ['codigo' => $dados['codigo']])
            ->assertOk()
            ->assertJsonPath('email_verificado', true);
    }

    public function test_codigo_errado_devolve_422(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        EmailVerificacaoService::gerar($user);
        Sanctum::actingAs($user);

        $this->postJson('/api/email/verificacao/confirmar-codigo', ['codigo' => '000001'])
            ->assertStatus(422);
    }

    public function test_confirmar_codigo_exige_autenticacao(): void
    {
        $this->postJson('/api/email/verificacao/confirmar-codigo', ['codigo' => '123456'])
            ->assertStatus(401);
    }
}
