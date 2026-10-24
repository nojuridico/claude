<?php

namespace Tests\Feature\Permissoes;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Fase 4: os controllers que nao tinham checagem nenhuma passaram a exigir
 * habilidade. Antes disto, qualquer usuario da empresa listava obrigacoes,
 * riscos e disparava assinatura, independentemente do grupo.
 */
class GuardasGranularesTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function cenario(array $habilidades): array
    {
        $this->seq++;
        $empresa = Empresa::forceCreate([
            'razao_social' => "Empresa {$this->seq}",
            'cnpj' => sprintf('%02d.345.678/0001-90', $this->seq),
            'email' => "e{$this->seq}@exemplo.test",
        ]);

        $grupo = Grupo::forceCreate([
            'nome' => "Grupo {$this->seq}",
            'empresa_id' => $empresa->id,
            'ativo' => true,
        ]);

        foreach ($habilidades as $nome) {
            $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $nome])->id);
        }

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => false,
            'grupo_id' => $grupo->id,
            'ativo' => true,
        ]);

        Sanctum::actingAs($user);

        return [$user, $empresa];
    }

    public function test_obrigacoes_exige_arquivos_visualizar(): void
    {
        [, $empresa] = $this->cenario(['partes.visualizar']);

        $this->getJson('/api/empresa/obrigacoes', ['X-Empresa-Id' => (string) $empresa->id])
            ->assertStatus(403)
            ->assertJsonPath('codigo', 'sem_permissao')
            ->assertJsonPath('habilidade', 'arquivos.visualizar');
    }

    public function test_obrigacoes_libera_com_a_habilidade(): void
    {
        [, $empresa] = $this->cenario(['arquivos.visualizar']);

        $this->getJson('/api/empresa/obrigacoes', ['X-Empresa-Id' => (string) $empresa->id])
            ->assertOk();
    }

    public function test_riscos_exige_riscos_visualizar(): void
    {
        [, $empresa] = $this->cenario(['arquivos.visualizar']);

        // arquivos.visualizar nao basta: o backfill concede riscos.visualizar
        // aos grupos existentes, mas um grupo novo sem ela deve ser barrado.
        $this->getJson('/api/empresa/riscos/score', ['X-Empresa-Id' => (string) $empresa->id])
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'riscos.visualizar');
    }

    public function test_grupos_exige_grupos_visualizar(): void
    {
        [, $empresa] = $this->cenario(['arquivos.visualizar']);

        $this->getJson('/api/empresa/grupos', ['X-Empresa-Id' => (string) $empresa->id])
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'grupos.visualizar');
    }

    public function test_owner_passa_por_todas(): void
    {
        $this->seq++;
        $empresa = Empresa::forceCreate([
            'razao_social' => "Owner {$this->seq}",
            'cnpj' => sprintf('%02d.999.999/0001-90', $this->seq),
            'email' => "o{$this->seq}@exemplo.test",
        ]);
        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);
        Sanctum::actingAs($user);

        $h = ['X-Empresa-Id' => (string) $empresa->id];
        $this->getJson('/api/empresa/obrigacoes', $h)->assertOk();
        $this->getJson('/api/empresa/grupos', $h)->assertOk();
    }
}
