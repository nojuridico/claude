<?php

namespace Tests\Feature\Ia;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Ia\Ferramentas\ConsultaSocietarioFerramenta;
use App\Services\Ia\Ferramentas\IaFerramentaRegistro;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * O catalogo de ferramentas do chat so oferece ao modelo o que a
 * habilidade/plano do usuario autoriza, e confere de novo na hora de
 * executar -- em profundidade, o modelo nunca e a unica barreira.
 */
class IaFerramentaRegistroTest extends TestCase
{
    use RefreshDatabase;

    private function empresaComPlano(array $modulos): Empresa
    {
        $empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Ferramentas',
            'cnpj' => '77.000.000/0001-00',
            'email' => 'ferramentas@exemplo.test',
        ]);

        $plano = Plano::create([
            'nome' => 'Plano ' . implode('-', $modulos), 'valor' => 100, 'duracao' => 30,
            'modulos' => $modulos, 'creditos_ia_mensais' => 1000,
        ]);
        DB::table('assinaturas')->insert([
            'plano_id' => $plano->id, 'empresa_id' => $empresa->id,
            'data_inicio' => now()->subMonth()->toDateString(),
            'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true, 'valor_plano' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $empresa;
    }

    private function usuarioComHabilidades(Empresa $empresa, array $habilidades): User
    {
        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);

        $grupo = Grupo::forceCreate(['nome' => 'Grupo Teste', 'empresa_id' => $empresa->id, 'ativo' => true]);
        foreach ($habilidades as $nome) {
            $h = Habilidade::firstOrCreate(['nome' => $nome]);
            $grupo->habilidades()->attach($h->id);
        }

        UserEmpresa::forceCreate([
            'user_id' => $user->id, 'empresa_id' => $empresa->id,
            'is_owner' => false, 'grupo_id' => $grupo->id, 'ativo' => true,
        ]);

        return $user;
    }

    public function test_usuario_sem_nenhuma_habilidade_nao_recebe_nenhuma_ferramenta(): void
    {
        $empresa = $this->empresaComPlano(['ia']);
        $user = $this->usuarioComHabilidades($empresa, []);

        $ferramentas = IaFerramentaRegistro::disponiveisPara($empresa->id, $user);

        $this->assertSame([], $ferramentas);
    }

    public function test_habilidade_arquivos_libera_documentos_e_prazos_mas_nao_societario(): void
    {
        $empresa = $this->empresaComPlano(['contratos', 'ia']);
        $user = $this->usuarioComHabilidades($empresa, ['arquivos.visualizar']);

        $nomes = array_map(fn ($f) => $f->nome(), IaFerramentaRegistro::disponiveisPara($empresa->id, $user));

        $this->assertContains('consultar_documentos', $nomes);
        $this->assertContains('consultar_prazos', $nomes);
        $this->assertNotContains('consultar_dados_societarios', $nomes);
    }

    public function test_modulo_societario_no_plano_mais_habilidade_libera_a_ferramenta_societaria(): void
    {
        $empresa = $this->empresaComPlano(['societario', 'ia']);
        $user = $this->usuarioComHabilidades($empresa, ['societario.visualizar']);

        $nomes = array_map(fn ($f) => $f->nome(), IaFerramentaRegistro::disponiveisPara($empresa->id, $user));

        $this->assertSame(['consultar_dados_societarios'], $nomes);
    }

    /**
     * Defesa em profundidade: mesmo que o modelo "alucine" e peça para rodar
     * uma ferramenta que NUNCA foi oferecida a ele (fora da lista devolvida
     * por `disponiveisPara`), `executar()` confere a habilidade de novo e
     * recusa -- o dado nao pode escapar so porque o nome da funcao apareceu
     * numa chamada.
     */
    public function test_executar_recusa_ferramenta_que_o_usuario_nao_tem_permissao_mesmo_fora_da_lista_oferecida(): void
    {
        $empresa = $this->empresaComPlano(['contratos', 'ia']); // sem 'societario'
        $user = $this->usuarioComHabilidades($empresa, ['arquivos.visualizar']);

        // Simula o modelo pedindo uma ferramenta que NAO estava em `tools`
        // (sem habilidade nem oferta): o array de ferramentas "oferecidas"
        // passado a executar() nem contem a societaria.
        $oferecidas = IaFerramentaRegistro::disponiveisPara($empresa->id, $user);

        $resultado = IaFerramentaRegistro::executar($oferecidas, $empresa->id, $user, 'consultar_dados_societarios', []);

        $this->assertSame('ferramenta_desconhecida', $resultado['erro']);
    }

    /**
     * Mesmo cenario, mas simulando um bug de outra camada que oferecesse a
     * ferramenta indevidamente: mesmo presente na lista passada, `executar()`
     * confere a habilidade de novo e recusa.
     */
    public function test_executar_recusa_por_falta_de_habilidade_mesmo_se_a_ferramenta_estiver_na_lista(): void
    {
        $empresa = $this->empresaComPlano(['contratos', 'ia']);
        $user = $this->usuarioComHabilidades($empresa, ['arquivos.visualizar']); // sem societario.visualizar

        $resultado = IaFerramentaRegistro::executar(
            [new ConsultaSocietarioFerramenta()], $empresa->id, $user, 'consultar_dados_societarios', []
        );

        $this->assertSame('sem_permissao', $resultado['erro']);
    }

    public function test_executar_erro_para_nome_de_ferramenta_desconhecido(): void
    {
        $empresa = $this->empresaComPlano(['contratos', 'ia']);
        $user = $this->usuarioComHabilidades($empresa, ['arquivos.visualizar']);

        $resultado = IaFerramentaRegistro::executar(
            IaFerramentaRegistro::disponiveisPara($empresa->id, $user), $empresa->id, $user, 'apagar_tudo', []
        );

        $this->assertSame('ferramenta_desconhecida', $resultado['erro']);
    }

    public function test_schemas_tem_o_formato_esperado_pela_api_de_function_calling(): void
    {
        $empresa = $this->empresaComPlano(['contratos', 'societario', 'ia']);
        $user = $this->usuarioComHabilidades($empresa, ['arquivos.visualizar', 'societario.visualizar']);

        $schemas = IaFerramentaRegistro::schemas(IaFerramentaRegistro::disponiveisPara($empresa->id, $user));

        // 3 ferramentas originais + buscar_em_documentos/ler_documento
        // (Camada 2, spec 2026-09-22-ia-busca-em-documentos.md, parte D),
        // as duas tambem gate por arquivos.visualizar.
        $this->assertCount(5, $schemas);
        foreach ($schemas as $schema) {
            $this->assertArrayHasKey('name', $schema);
            $this->assertArrayHasKey('description', $schema);
            $this->assertArrayHasKey('parameters', $schema);
            $this->assertSame('object', $schema['parameters']['type']);
        }
    }
}
