<?php

namespace Tests\Feature\Seguranca;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchemaSegurancaTest extends TestCase
{
    use RefreshDatabase;

    public function test_tabela_email_verificacoes_tem_as_colunas_esperadas(): void
    {
        $this->assertTrue(Schema::hasTable('email_verificacoes'));
        $this->assertTrue(Schema::hasColumns('email_verificacoes', [
            'id', 'user_id', 'token', 'codigo', 'expira_em', 'tentativas',
        ]));
    }

    public function test_users_tem_colunas_de_bloqueio_de_login(): void
    {
        $this->assertTrue(Schema::hasColumns('users', [
            'tentativas_login_falhas', 'bloqueado_ate', 'ultima_tentativa_falha',
        ]));
    }
}
