<?php

namespace Tests\Feature\Seguranca;

use App\Mail\ConfirmacaoEmailMail;
use App\Mail\ContaBloqueadaMail;
use App\Mail\EmailConfirmadoMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MailablesTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmacao_renderiza_link_e_codigo(): void
    {
        $mail = new ConfirmacaoEmailMail(
            'Ana', 'ana@exemplo.com', 'https://app.test/verificar-email?token=abc',
            '123456', 24, 'NoJurídico', 'Escritório Teste'
        );

        $html = $mail->render();

        $this->assertStringContainsString('https://app.test/verificar-email?token=abc', $html);
        $this->assertStringContainsString('123456', $html);
        $this->assertStringContainsString('Ana', $html);
    }

    public function test_confirmacao_escapa_nome_do_usuario(): void
    {
        $mail = new ConfirmacaoEmailMail(
            '<script>x</script>', 'a@b.com', 'https://app.test/v', '000000', 24, 'NoJurídico'
        );

        $this->assertStringNotContainsString('<script>x</script>', $mail->render());
    }

    public function test_email_confirmado_renderiza(): void
    {
        $mail = new EmailConfirmadoMail('Ana', 'ana@exemplo.com', 'https://app.test');
        $this->assertStringContainsString('https://app.test', $mail->render());
    }

    public function test_conta_bloqueada_mostra_ip_e_prazo(): void
    {
        $mail = new ContaBloqueadaMail(
            'Ana', 'ana@exemplo.com', '203.0.113.9', '24/08/2026 21:30',
            15, 5, 'https://app.test/login'
        );

        $html = $mail->render();

        $this->assertStringContainsString('203.0.113.9', $html);
        $this->assertStringContainsString('15', $html);
    }
}
