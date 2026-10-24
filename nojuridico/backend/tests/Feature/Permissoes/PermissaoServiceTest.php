<?php

namespace Tests\Feature\Permissoes;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\PermissaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PermissaoServiceTest extends TestCase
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

    private function grupoCom(Empresa $empresa, array $habilidades): Grupo
    {
        $grupo = Grupo::forceCreate([
            'nome' => 'Grupo ' . $empresa->id,
            'empresa_id' => $empresa->id,
            'ativo' => true,
        ]);

        foreach ($habilidades as $nome) {
            $h = Habilidade::firstOrCreate(['nome' => $nome]);
            $grupo->habilidades()->attach($h->id);
        }

        return $grupo;
    }

    private function vincular(User $user, Empresa $empresa, array $opts = []): UserEmpresa
    {
        return UserEmpresa::forceCreate(array_merge([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => false,
            'grupo_id' => null,
            'ativo' => true,
        ], $opts));
    }

    public function test_sem_vinculo_nao_pertence_e_nao_pode(): void
    {
        $user = User::factory()->create();
        $empresa = $this->empresa();

        $this->assertFalse(PermissaoService::pertenceAEmpresa($user, $empresa->id));
        $this->assertFalse(PermissaoService::pode($user, $empresa->id, 'partes.visualizar'));
    }

    public function test_owner_pode_tudo_na_propria_empresa(): void
    {
        $user = User::factory()->create();
        $empresa = $this->empresa();
        $this->vincular($user, $empresa, ['is_owner' => true]);

        $this->assertTrue(PermissaoService::pertenceAEmpresa($user, $empresa->id));
        $this->assertTrue(PermissaoService::pode($user, $empresa->id, 'partes.visualizar'));
        $this->assertTrue(PermissaoService::pode($user, $empresa->id, 'qualquer.coisa'));
    }

    public function test_owner_de_uma_empresa_nao_alcanca_outra(): void
    {
        $user = User::factory()->create();
        $minha = $this->empresa();
        $alheia = $this->empresa();
        $this->vincular($user, $minha, ['is_owner' => true]);

        $this->assertFalse(PermissaoService::pertenceAEmpresa($user, $alheia->id));
        $this->assertFalse(PermissaoService::pode($user, $alheia->id, 'partes.visualizar'));
    }

    public function test_grupo_com_a_habilidade_pode(): void
    {
        $user = User::factory()->create();
        $empresa = $this->empresa();
        $grupo = $this->grupoCom($empresa, ['partes.visualizar']);
        $this->vincular($user, $empresa, ['grupo_id' => $grupo->id]);

        $this->assertTrue(PermissaoService::pode($user, $empresa->id, 'partes.visualizar'));
    }

    public function test_grupo_sem_a_habilidade_nao_pode(): void
    {
        $user = User::factory()->create();
        $empresa = $this->empresa();
        $grupo = $this->grupoCom($empresa, ['partes.visualizar']);
        $this->vincular($user, $empresa, ['grupo_id' => $grupo->id]);

        $this->assertFalse(PermissaoService::pode($user, $empresa->id, 'partes.excluir'));
    }

    public function test_vinculo_sem_grupo_e_sem_owner_nao_pode(): void
    {
        $user = User::factory()->create();
        $empresa = $this->empresa();
        $this->vincular($user, $empresa);

        $this->assertTrue(PermissaoService::pertenceAEmpresa($user, $empresa->id));
        $this->assertFalse(PermissaoService::pode($user, $empresa->id, 'partes.visualizar'));
    }

    public function test_vinculo_inativo_nao_da_acesso(): void
    {
        $user = User::factory()->create();
        $empresa = $this->empresa();
        $grupo = $this->grupoCom($empresa, ['partes.visualizar']);
        $this->vincular($user, $empresa, ['grupo_id' => $grupo->id, 'ativo' => false]);

        $this->assertFalse(PermissaoService::pertenceAEmpresa($user, $empresa->id));
        $this->assertFalse(PermissaoService::pode($user, $empresa->id, 'partes.visualizar'));
    }

    public function test_owner_inativo_tambem_perde_acesso(): void
    {
        $user = User::factory()->create();
        $empresa = $this->empresa();
        $this->vincular($user, $empresa, ['is_owner' => true, 'ativo' => false]);

        $this->assertFalse(PermissaoService::pode($user, $empresa->id, 'partes.visualizar'));
    }
}
