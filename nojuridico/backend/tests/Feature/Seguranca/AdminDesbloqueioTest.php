<?php

namespace Tests\Feature\Seguranca;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminDesbloqueioTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_desbloqueia_conta(): void
    {
        Sanctum::actingAs(User::factory()->create(['tipo' => 'admin', 'ativo' => true]));

        $alvo = User::factory()->create([
            'bloqueado_ate' => now()->addHour(),
            'tentativas_login_falhas' => 12,
        ]);

        $this->postJson("/api/admin/usuarios/{$alvo->id}/desbloquear")->assertOk();

        $alvo->refresh();
        $this->assertNull($alvo->bloqueado_ate);
        $this->assertSame(0, $alvo->tentativas_login_falhas);
    }

    public function test_nao_admin_nao_desbloqueia(): void
    {
        Sanctum::actingAs(User::factory()->create(['tipo' => 'empresa', 'ativo' => true]));
        $alvo = User::factory()->create(['bloqueado_ate' => now()->addHour()]);

        $this->postJson("/api/admin/usuarios/{$alvo->id}/desbloquear")->assertForbidden();
    }
}
