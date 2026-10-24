<?php

namespace Tests\Feature\Seguranca;

use App\Services\EmailValidatorService;
use Tests\TestCase;

class EmailValidatorServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        EmailValidatorService::$resolvedorDns = null;
        parent::tearDown();
    }

    private function comDnsRespondendo(bool $existe): void
    {
        EmailValidatorService::$resolvedorDns = fn (string $dominio) => $existe;
    }

    public function test_rejeita_sintaxe_invalida(): void
    {
        $r = EmailValidatorService::validar('nao-e-email');
        $this->assertFalse($r['valido']);
        $this->assertNotNull($r['motivo']);
    }

    public function test_rejeita_dominio_descartavel(): void
    {
        $this->comDnsRespondendo(true);
        $r = EmailValidatorService::validar('teste@mailinator.com');
        $this->assertFalse($r['valido']);
        $this->assertStringContainsString('tempor', strtolower($r['motivo']));
    }

    public function test_rejeita_dominio_sem_registro_dns(): void
    {
        $this->comDnsRespondendo(false);
        $r = EmailValidatorService::validar('alguem@dominio-que-nao-existe-xyz.com');
        $this->assertFalse($r['valido']);
    }

    public function test_sugere_correcao_quando_dominio_nao_existe_e_parece_typo(): void
    {
        $this->comDnsRespondendo(false);
        $r = EmailValidatorService::validar('alguem@gmial.com');
        $this->assertFalse($r['valido']);
        $this->assertSame('alguem@gmail.com', $r['sugestao']);
    }

    public function test_aceita_dominio_real_mesmo_parecido_com_um_comum(): void
    {
        // "email.com" fica a distancia 1 de "gmail.com" e e um dominio real.
        // Nao pode ser rejeitado so por semelhanca.
        $this->comDnsRespondendo(true);
        $r = EmailValidatorService::validar('alguem@email.com');
        $this->assertTrue($r['valido']);
    }

    public function test_aceita_endereco_valido(): void
    {
        $this->comDnsRespondendo(true);
        $r = EmailValidatorService::validar('pessoa@gmail.com');
        $this->assertTrue($r['valido']);
        $this->assertNull($r['motivo']);
    }

    public function test_aceita_quando_dns_indisponivel(): void
    {
        // Indisponibilidade de DNS nao pode barrar cadastro.
        EmailValidatorService::$resolvedorDns = function () {
            throw new \RuntimeException('dns fora do ar');
        };
        $r = EmailValidatorService::validar('pessoa@gmail.com');
        $this->assertTrue($r['valido']);
    }
}
