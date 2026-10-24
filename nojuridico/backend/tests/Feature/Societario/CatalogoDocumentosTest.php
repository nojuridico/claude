<?php

namespace Tests\Feature\Societario;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Item A do dispatch da tarefa 5 (fatia C, C5, §16.2): o catálogo de
 * documentos societários exposto por API.
 *
 * `config/societario_documentos.php` é a fonte única -- sem rota, o front
 * duplicava as entradas à mão e as duas cópias podiam divergir em silêncio
 * numa mudança aditiva (campo opcional novo, rótulo, tipo novo). Este teste
 * cobre: o formato da resposta (chave, rótulo, tipo de ato,
 * `campos_deliberacao`), a ausência do `prompt_base` (conteúdo interno, não
 * deve trafegar) e o gate `societario.visualizar` com escopo de empresa.
 */
class CatalogoDocumentosTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/empresa/societario';

    private int $seq = 0;

    private function criarEmpresa(): Empresa
    {
        $this->seq++;

        return Empresa::forceCreate([
            'razao_social' => "Empresa {$this->seq}",
            'cnpj' => sprintf('%02d.345.678/0001-90', $this->seq),
            'email' => "empresa{$this->seq}@exemplo.test",
        ]);
    }

    private function owner(Empresa $empresa): User
    {
        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);

        return $user;
    }

    private function usuarioCom(Empresa $empresa, array $habilidades): User
    {
        $this->seq++;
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

        return $user;
    }

    private function cabecalho(Empresa $empresa): array
    {
        return ['X-Empresa-Id' => (string) $empresa->id];
    }

    public function test_catalogo_devolve_chave_rotulo_tipo_ato_e_campos_de_deliberacao_sem_prompt_base(): void
    {
        $empresa = $this->criarEmpresa();
        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->getJson(self::BASE . '/catalogo-documentos', $this->cabecalho($empresa));

        $resposta->assertStatus(200);

        $catalogo = $resposta->json('catalogo');
        $this->assertIsArray($catalogo);
        $this->assertSame(count(config('societario_documentos')), count($catalogo));

        $aprovacaoContas = collect($catalogo)->firstWhere('chave', 'aprovacao_contas');
        $this->assertNotNull($aprovacaoContas);
        $this->assertSame('Ata de aprovação de contas', $aprovacaoContas['rotulo']);
        $this->assertSame('aprovacao_contas', $aprovacaoContas['tipo_ato']);
        $this->assertNotEmpty($aprovacaoContas['campos_deliberacao']);

        $campoResultado = collect($aprovacaoContas['campos_deliberacao'])->firstWhere('nome', 'resultado_votacao');
        $this->assertNotNull($campoResultado);
        $this->assertSame('Resultado da votação', $campoResultado['rotulo']);
        $this->assertSame('selecao', $campoResultado['tipo']);
        $this->assertTrue($campoResultado['obrigatorio']);

        // O prompt_base e conteudo interno da geracao -- nao tem por que
        // trafegar para o front.
        foreach ($catalogo as $entrada) {
            $this->assertArrayNotHasKey('prompt_base', $entrada);
        }
    }

    public function test_sem_a_habilidade_visualizar_devolve_403(): void
    {
        $empresa = $this->criarEmpresa();
        Sanctum::actingAs($this->usuarioCom($empresa, []));

        $resposta = $this->getJson(self::BASE . '/catalogo-documentos', $this->cabecalho($empresa));

        $resposta->assertStatus(403)->assertJsonPath('habilidade', 'societario.visualizar');
    }
}
