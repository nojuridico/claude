<?php

namespace Tests\Feature\Seguranca;

use App\Models\Empresa;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AcoesCriticasTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function empresa(): Empresa
    {
        $this->seq++;

        return Empresa::forceCreate([
            'razao_social' => "Empresa {$this->seq}",
            'cnpj' => sprintf('%02d.345.678/0001-90', $this->seq),
            'email' => "empresa{$this->seq}@exemplo.test",
        ]);
    }

    /**
     * Usuario com vinculo real de owner. Antes estes testes usavam usuario sem
     * empresa nenhuma, o que so passava porque nada validava o contexto — hoje
     * o middleware `empresa.contexto` barra antes, e com razao.
     */
    private function usuarioComEmpresa(?string $verificadoEm): array
    {
        $user = User::factory()->create([
            'email_verified_at' => $verificadoEm,
            'tipo' => 'empresa',
        ]);
        $empresa = $this->empresa();

        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);

        return [$user, $empresa];
    }

    public function test_usuario_nao_verificado_recebe_403_ao_convidar(): void
    {
        [$user, $empresa] = $this->usuarioComEmpresa(null);
        Sanctum::actingAs($user);

        $this->postJson('/api/empresa/usuarios', [
            'name' => 'Novo',
            'email' => 'novo@exemplo.com',
            'password' => 'senha123',
        ], ['X-Empresa-Id' => (string) $empresa->id])
            ->assertStatus(403)
            ->assertJsonPath('codigo', 'email_nao_verificado');
    }

    public function test_usuario_verificado_passa_do_middleware(): void
    {
        [$user, $empresa] = $this->usuarioComEmpresa(now()->toDateTimeString());
        Sanctum::actingAs($user);

        $resposta = $this->postJson('/api/empresa/usuarios', [
            'name' => 'Novo',
            'email' => 'novo@exemplo.com',
            'password' => 'senha123',
        ], ['X-Empresa-Id' => (string) $empresa->id]);

        $this->assertNotSame('email_nao_verificado', $resposta->json('codigo'));
    }

    public function test_usuario_de_outra_empresa_e_barrado_antes_da_verificacao_de_email(): void
    {
        [$user] = $this->usuarioComEmpresa(now()->toDateTimeString());
        $alheia = $this->empresa();
        Sanctum::actingAs($user);

        $this->postJson('/api/empresa/usuarios', [
            'name' => 'Novo',
            'email' => 'novo@exemplo.com',
            'password' => 'senha123',
        ], ['X-Empresa-Id' => (string) $alheia->id])
            ->assertStatus(403)
            ->assertJsonPath('codigo', 'empresa_nao_autorizada');
    }
}
