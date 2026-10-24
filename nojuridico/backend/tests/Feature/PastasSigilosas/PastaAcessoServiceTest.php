<?php

namespace Tests\Feature\PastasSigilosas;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Pasta;
use App\Models\PastaAcesso;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\PastaAcessoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A regra de acesso e validada aqui, isolada, ANTES de virar global scope.
 * Scope e silencioso: se a regra estiver errada, o documento some para o
 * usuario sem erro nenhum.
 */
class PastaAcessoServiceTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Sigilo',
            'cnpj' => '10.000.000/0001-00',
            'email' => 'sigilo@exemplo.test',
        ]);
    }

    private function pasta(string $nome, ?int $pai = null, bool $sigilosa = false): Pasta
    {
        return Pasta::forceCreate([
            'empresa_id' => $this->empresa->id,
            'pasta_pai_id' => $pai,
            'nome' => $nome,
            'sigilosa' => $sigilosa,
        ]);
    }

    private function usuario(bool $owner = false, ?int $grupoId = null): User
    {
        $u = User::factory()->create(['tipo' => 'empresa']);
        UserEmpresa::forceCreate([
            'user_id' => $u->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => $owner,
            'grupo_id' => $grupoId,
            'ativo' => true,
        ]);

        return $u;
    }

    private function grupo(string $nome): Grupo
    {
        return Grupo::forceCreate(['nome' => $nome, 'empresa_id' => $this->empresa->id, 'ativo' => true]);
    }

    public function test_pasta_aberta_e_acessivel_por_qualquer_membro(): void
    {
        $this->assertTrue(PastaAcessoService::podeAcessar($this->usuario(), $this->pasta('Aberta')));
    }

    public function test_pasta_sigilosa_sem_liberacao_bloqueia_ate_quem_e_membro(): void
    {
        $pasta = $this->pasta('Sigilosa', null, true);
        $this->assertFalse(PastaAcessoService::podeAcessar($this->usuario(), $pasta));
    }

    public function test_owner_sempre_acessa(): void
    {
        $pasta = $this->pasta('Sigilosa', null, true);
        $this->assertTrue(PastaAcessoService::podeAcessar($this->usuario(true), $pasta));
    }

    public function test_liberacao_por_grupo(): void
    {
        $pasta = $this->pasta('Sigilosa', null, true);
        $grupo = $this->grupo('Juridico');
        $user = $this->usuario(false, $grupo->id);
        PastaAcesso::forceCreate(['pasta_id' => $pasta->id, 'grupo_id' => $grupo->id]);

        $this->assertTrue(PastaAcessoService::podeAcessar($user, $pasta));
    }

    public function test_liberacao_por_usuario(): void
    {
        $pasta = $this->pasta('Sigilosa', null, true);
        $user = $this->usuario();
        PastaAcesso::forceCreate(['pasta_id' => $pasta->id, 'user_id' => $user->id]);

        $this->assertTrue(PastaAcessoService::podeAcessar($user, $pasta));
    }

    public function test_subpasta_herda_o_sigilo_do_ancestral(): void
    {
        $pai = $this->pasta('Sigilosa', null, true);
        $filha = $this->pasta('Filha', $pai->id);

        $this->assertFalse(PastaAcessoService::podeAcessar($this->usuario(), $filha));
    }

    public function test_liberacao_no_ancestral_vale_para_a_subpasta(): void
    {
        $pai = $this->pasta('Sigilosa', null, true);
        $filha = $this->pasta('Filha', $pai->id);
        $user = $this->usuario();
        PastaAcesso::forceCreate(['pasta_id' => $pai->id, 'user_id' => $user->id]);

        $this->assertTrue(PastaAcessoService::podeAcessar($user, $filha));
    }

    public function test_subpasta_sigilosa_aperta_ainda_mais(): void
    {
        // Sigilo so aperta. Para entrar numa subpasta sigilosa dentro de outra
        // sigilosa, e preciso estar liberado nas DUAS: a subpasta restringe
        // mais, nunca afrouxa o que o ancestral fechou.
        $pai = $this->pasta('Sigilosa', null, true);
        $filha = $this->pasta('Filha', $pai->id, true);
        $user = $this->usuario();

        PastaAcesso::forceCreate(['pasta_id' => $filha->id, 'user_id' => $user->id]);
        $this->assertFalse(
            PastaAcessoService::podeAcessar($user, $filha),
            'Liberado so na subpasta nao basta enquanto o ancestral bloqueia'
        );

        PastaAcesso::forceCreate(['pasta_id' => $pai->id, 'user_id' => $user->id]);
        PastaAcessoService::limparCache();
        $this->assertTrue(
            PastaAcessoService::podeAcessar($user, $filha),
            'Liberado nos dois niveis, acessa'
        );
    }

    public function test_liberado_no_pai_mas_nao_na_subpasta_sigilosa(): void
    {
        $pai = $this->pasta('Sigilosa', null, true);
        $filha = $this->pasta('Filha', $pai->id, true);
        $user = $this->usuario();
        PastaAcesso::forceCreate(['pasta_id' => $pai->id, 'user_id' => $user->id]);

        $this->assertTrue(PastaAcessoService::podeAcessar($user, $pai));
        $this->assertFalse(
            PastaAcessoService::podeAcessar($user, $filha),
            'A subpasta declarou sigilo proprio: exige liberacao propria'
        );
    }

    public function test_subpasta_nao_libera_quem_o_ancestral_bloqueou(): void
    {
        // Herda para baixo, sem excecao para cima: a subpasta acrescenta, nunca
        // afrouxa.
        $pai = $this->pasta('Sigilosa', null, true);
        $filha = $this->pasta('Filha', $pai->id);
        $neta = $this->pasta('Neta', $filha->id);
        $user = $this->usuario();
        PastaAcesso::forceCreate(['pasta_id' => $neta->id, 'user_id' => $user->id]);

        $this->assertFalse(
            PastaAcessoService::podeAcessar($user, $neta),
            'Liberar na neta nao pode furar o sigilo declarado no ancestral'
        );
    }

    public function test_lista_de_pastas_bloqueadas_para_o_scope(): void
    {
        $aberta = $this->pasta('Aberta');
        $sigilosa = $this->pasta('Sigilosa', null, true);
        $filha = $this->pasta('Filha', $sigilosa->id);
        $user = $this->usuario();

        $bloqueadas = PastaAcessoService::pastasBloqueadasPara($user, $this->empresa->id);

        $this->assertContains($sigilosa->id, $bloqueadas);
        $this->assertContains($filha->id, $bloqueadas);
        $this->assertNotContains($aberta->id, $bloqueadas);
    }

    public function test_owner_nao_tem_pasta_bloqueada(): void
    {
        $this->pasta('Sigilosa', null, true);
        $this->assertSame([], PastaAcessoService::pastasBloqueadasPara($this->usuario(true), $this->empresa->id));
    }

    public function test_o_acesso_vem_da_lista_e_nao_de_regra_implicita(): void
    {
        // O servico nao conhece "criador": quem cria a pasta sigilosa recebe
        // uma linha real em pasta_acessos (feito no controller). Assim a pessoa
        // nao perde acesso a propria pasta, o nome dela aparece na tela e o
        // owner pode remover depois.
        $pasta = $this->pasta('Sigilosa', null, true);
        $user = $this->usuario();

        $this->assertFalse(PastaAcessoService::podeAcessar($user, $pasta));

        PastaAcesso::forceCreate(['pasta_id' => $pasta->id, 'user_id' => $user->id]);
        PastaAcessoService::limparCache();

        $this->assertTrue(PastaAcessoService::podeAcessar($user, $pasta));
    }
}
