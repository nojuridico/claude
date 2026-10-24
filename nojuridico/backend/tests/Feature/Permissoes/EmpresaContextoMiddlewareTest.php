<?php

namespace Tests\Feature\Permissoes;

use App\Models\Empresa;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmpresaContextoMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Rota de sondagem: devolve o empresa_id que o middleware validou.
        Route::middleware(['api', 'auth:sanctum', 'empresa.contexto'])
            ->get('/_teste/contexto', fn (Request $r) => response()->json([
                'empresa_id' => $r->attributes->get('empresa_id'),
            ]));
    }

    private function empresa(): Empresa
    {
        $this->seq++;

        return Empresa::forceCreate([
            'razao_social' => "Empresa {$this->seq}",
            'cnpj' => sprintf('%02d.345.678/0001-90', $this->seq),
            'email' => "empresa{$this->seq}@exemplo.test",
        ]);
    }

    private function vincular(User $user, Empresa $empresa, bool $ativo = true): void
    {
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => true,
            'ativo' => $ativo,
        ]);
    }

    public function test_header_da_propria_empresa_passa_e_expoe_o_id_validado(): void
    {
        $user = User::factory()->create();
        $empresa = $this->empresa();
        $this->vincular($user, $empresa);
        Sanctum::actingAs($user);

        $this->getJson('/_teste/contexto', ['X-Empresa-Id' => (string) $empresa->id])
            ->assertOk()
            ->assertJsonPath('empresa_id', $empresa->id);
    }

    public function test_header_de_empresa_alheia_e_recusado(): void
    {
        $user = User::factory()->create();
        $minha = $this->empresa();
        $alheia = $this->empresa();
        $this->vincular($user, $minha);
        Sanctum::actingAs($user);

        $this->getJson('/_teste/contexto', ['X-Empresa-Id' => (string) $alheia->id])
            ->assertStatus(403)
            ->assertJsonPath('codigo', 'empresa_nao_autorizada');
    }

    public function test_header_em_json_tambem_e_validado(): void
    {
        $user = User::factory()->create();
        $minha = $this->empresa();
        $alheia = $this->empresa();
        $this->vincular($user, $minha);
        Sanctum::actingAs($user);

        $this->getJson('/_teste/contexto', ['X-Empresa-Id' => json_encode(['id' => $minha->id])])
            ->assertOk()
            ->assertJsonPath('empresa_id', $minha->id);

        $this->getJson('/_teste/contexto', ['X-Empresa-Id' => json_encode(['id' => $alheia->id])])
            ->assertStatus(403);
    }

    public function test_empresa_id_no_corpo_tambem_e_validado(): void
    {
        $user = User::factory()->create();
        $minha = $this->empresa();
        $alheia = $this->empresa();
        $this->vincular($user, $minha);
        Sanctum::actingAs($user);

        $this->getJson('/_teste/contexto?empresa_id=' . $alheia->id)->assertStatus(403);
    }

    public function test_sem_header_resolve_para_a_unica_empresa_do_usuario(): void
    {
        $user = User::factory()->create();
        $empresa = $this->empresa();
        $this->vincular($user, $empresa);
        Sanctum::actingAs($user);

        $this->getJson('/_teste/contexto')
            ->assertOk()
            ->assertJsonPath('empresa_id', $empresa->id);
    }

    /**
     * Usuario com varias empresas sem cabecalho: continua caindo na primeira
     * (nao quebra telas antigas), mas fica registrado -- foi assim que o
     * assistente de IA consultou a empresa errada em 24/09.
     */
    public function test_sem_header_com_varias_empresas_avisa_no_log(): void
    {
        $user = User::factory()->create(['tipo' => 'empresa']);
        $primeira = $this->empresa();
        $segunda = $this->empresa();
        $this->vincular($user, $primeira);
        $this->vincular($user, $segunda);
        Sanctum::actingAs($user);
        \Illuminate\Support\Facades\Log::spy();

        $this->getJson('/_teste/contexto')->assertOk()->assertJsonPath('empresa_id', $primeira->id);
        $this->getJson('/_teste/contexto', ['X-Empresa-Id' => (string) $segunda->id])->assertJsonPath('empresa_id', $segunda->id);

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn ($msg, $ctx) => str_contains($msg, 'sem X-Empresa-Id') && $ctx['user_id'] === $user->id);
    }

    public function test_usuario_sem_vinculo_algum_e_recusado(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/_teste/contexto')->assertStatus(403);
    }

    public function test_vinculo_inativo_e_recusado(): void
    {
        $user = User::factory()->create();
        $empresa = $this->empresa();
        $this->vincular($user, $empresa, false);
        Sanctum::actingAs($user);

        $this->getJson('/_teste/contexto', ['X-Empresa-Id' => (string) $empresa->id])
            ->assertStatus(403);
    }
}
