<?php

namespace Tests\Feature\Seguranca;

use App\Models\EmailVerificacao;
use App\Models\User;
use App\Services\EmailValidatorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CadastroVerificacaoTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        EmailValidatorService::$resolvedorDns = null;
        parent::tearDown();
    }

    public function test_rejeita_email_com_dominio_inexistente(): void
    {
        EmailValidatorService::$resolvedorDns = fn () => false;

        $this->postJson('/api/cadastro', [
            'nome' => 'Ana',
            'email' => 'ana@dominio-inexistente-xyz.com',
            'senha' => 'senha123',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_rejeita_email_descartavel(): void
    {
        EmailValidatorService::$resolvedorDns = fn () => true;

        $this->postJson('/api/cadastro', [
            'nome' => 'Ana',
            'email' => 'ana@mailinator.com',
            'senha' => 'senha123',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_cadastro_valido_cria_usuario_nao_verificado_com_token(): void
    {
        EmailValidatorService::$resolvedorDns = fn () => true;

        $this->postJson('/api/cadastro', [
            'nome' => 'Ana',
            'email' => 'ana@gmail.com',
            'senha' => 'senha123',
        ])->assertStatus(201);

        $user = User::where('email', 'ana@gmail.com')->firstOrFail();

        $this->assertNull($user->email_verified_at);
        $this->assertSame(1, EmailVerificacao::where('user_id', $user->id)->count());
    }
}
