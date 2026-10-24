<?php

namespace Tests\Feature\Seguranca;

use App\Models\EmailVerificacao;
use App\Models\User;
use App\Services\EmailVerificacaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmailVerificacaoServiceTest extends TestCase
{
    use RefreshDatabase;

    private function usuarioNaoVerificado(): User
    {
        return User::factory()->create(['email_verified_at' => null]);
    }

    public function test_gerar_cria_uma_unica_linha_com_token_e_codigo(): void
    {
        $user = $this->usuarioNaoVerificado();

        $primeiro = EmailVerificacaoService::gerar($user);
        $segundo = EmailVerificacaoService::gerar($user);

        $this->assertSame(1, EmailVerificacao::where('user_id', $user->id)->count());
        $this->assertNotSame($primeiro['token'], $segundo['token']);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $segundo['codigo']);
    }

    public function test_token_e_guardado_hasheado(): void
    {
        $user = $this->usuarioNaoVerificado();
        $dados = EmailVerificacaoService::gerar($user);

        $linha = EmailVerificacao::where('user_id', $user->id)->firstOrFail();

        $this->assertNotSame($dados['token'], $linha->token);
        $this->assertSame(hash('sha256', $dados['token']), $linha->token);
    }

    public function test_confirmar_por_token_marca_email_verificado(): void
    {
        $user = $this->usuarioNaoVerificado();
        $dados = EmailVerificacaoService::gerar($user);

        $confirmado = EmailVerificacaoService::confirmarPorToken($dados['token']);

        $this->assertNotNull($confirmado);
        $this->assertNotNull($confirmado->fresh()->email_verified_at);
        $this->assertSame(0, EmailVerificacao::where('user_id', $user->id)->count());
    }

    public function test_token_expirado_nao_confirma(): void
    {
        $user = $this->usuarioNaoVerificado();
        $dados = EmailVerificacaoService::gerar($user);

        EmailVerificacao::where('user_id', $user->id)->update(['expira_em' => now()->subMinute()]);

        $this->assertNull(EmailVerificacaoService::confirmarPorToken($dados['token']));
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_token_invalido_nao_confirma(): void
    {
        $this->assertNull(EmailVerificacaoService::confirmarPorToken('token-que-nao-existe'));
    }

    public function test_codigo_correto_confirma(): void
    {
        $user = $this->usuarioNaoVerificado();
        $dados = EmailVerificacaoService::gerar($user);

        $this->assertTrue(EmailVerificacaoService::confirmarPorCodigo($user, $dados['codigo']));
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_codigo_errado_incrementa_tentativas_e_invalida_no_limite(): void
    {
        $user = $this->usuarioNaoVerificado();
        EmailVerificacaoService::gerar($user);

        for ($i = 0; $i < EmailVerificacaoService::MAX_TENTATIVAS_CODIGO; $i++) {
            $this->assertFalse(EmailVerificacaoService::confirmarPorCodigo($user, '000000'));
        }

        $this->assertSame(0, EmailVerificacao::where('user_id', $user->id)->count());
        $this->assertNull($user->fresh()->email_verified_at);
    }
}
