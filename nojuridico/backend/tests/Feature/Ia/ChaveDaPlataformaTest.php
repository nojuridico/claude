<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Models\Empresa;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\AiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChaveDaPlataformaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Chave cadastrada nao e escolha de origem: enquanto a empresa estiver em
     * `ia_origem = plataforma` (o default), a chave usada e a da NoJuridico.
     * Quem troca isso e a tela Configuracoes > IA — ver ModeloHibridoTest.
     */
    public function test_empresa_com_chave_propria_mas_origem_plataforma_usa_a_da_plataforma(): void
    {
        $empresa = Empresa::forceCreate([
            'razao_social' => 'Com Chave', 'cnpj' => '92.000.000/0001-00',
            'email' => 'chave@exemplo.test',
        ]);

        AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-plataforma', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
        AiConfig::forceCreate([
            'empresa_id' => $empresa->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-do-cliente', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $this->assertSame('sk-plataforma', AiConfig::daPlataforma()->api_key);
        $this->assertSame('sk-plataforma', AiService::paraEmpresa($empresa->id)->configAtual()->api_key);
    }

    public function test_criterio_19_empresa_sem_config_propria_tem_ia(): void
    {
        // Antes, empresa sem linha propria nao tinha IA alguma.
        $empresa = Empresa::forceCreate([
            'razao_social' => 'Sem Chave', 'cnpj' => '93.000.000/0001-00',
            'email' => 'semchave@exemplo.test',
        ]);

        AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-plataforma', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $this->assertSame('sk-plataforma', AiService::paraEmpresa($empresa->id)->configAtual()->api_key);
    }

    public function test_sem_config_da_plataforma_a_mensagem_e_generica(): void
    {
        // A mensagem da excecao pode vazar para o cliente (controllers de
        // Empresa devolvem $e->getMessage()), que nao tem acesso a tela
        // "Configuracoes > IA" — por isso ela precisa ser generica, e o
        // detalhe operacional vai so pro log.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('O assistente de IA está temporariamente indisponível. Tente de novo em alguns minutos.');

        AiService::paraEmpresa(1);
    }

    public function test_endpoint_de_empresa_sem_ia_da_plataforma_devolve_mensagem_generica(): void
    {
        $empresa = Empresa::forceCreate([
            'razao_social' => 'Sem Ia Ativa', 'cnpj' => '95.000.000/0001-00',
            'email' => 'semia@exemplo.test', 'ativo' => true,
        ]);

        $plano = Plano::create([
            'nome' => 'Com IA', 'valor' => 100, 'duracao' => 30,
            'modulos' => ['contratos', 'ia'], 'creditos_ia_mensais' => 1000,
        ]);
        DB::table('assinaturas')->insert([
            'plano_id' => $plano->id, 'empresa_id' => $empresa->id,
            'data_inicio' => now()->subMonth()->toDateString(),
            'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true, 'valor_plano' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id, 'empresa_id' => $empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);
        Sanctum::actingAs($user);

        // Nenhuma AiConfig::daPlataforma() ativa: o unico endpoint de IA da
        // empresa que passa pelo bloqueio de credito chega ate AiService e
        // precisa devolver a mensagem generica, nao o detalhe operacional.
        $response = $this->postJson(
            '/api/empresa/ai/gerar-modelo',
            ['descricao' => 'Contrato de prestação de serviços'],
            ['X-Empresa-Id' => (string) $empresa->id]
        );

        $response->assertStatus(500);
        // Via json() (nao getContent()): a resposta crua vem com unicode
        // escapado (á etc.), o que faria as duas asserts de string falhar
        // por engano.
        $mensagem = $response->json('message');
        $this->assertStringNotContainsString('Configurações > IA', $mensagem);
        $this->assertStringContainsString('temporariamente indisponível', $mensagem);
    }

    public function test_testar_exercita_a_chave_da_propria_empresa(): void
    {
        // Com o modelo hibrido a chave da empresa volta a ser usavel, entao
        // testa-la deixou de ser enganoso: o botao "Testar" fala com a OpenAI
        // usando exatamente a chave que ela cadastrou.
        $empresa = Empresa::forceCreate([
            'razao_social' => 'Testar Chave', 'cnpj' => '96.000.000/0001-00',
            'email' => 'testarchave@exemplo.test',
        ]);

        $config = AiConfig::forceCreate([
            'empresa_id' => $empresa->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-do-cliente-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id, 'empresa_id' => $empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);
        Sanctum::actingAs($user);

        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'OK']]],
            'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 1],
            'model' => 'gpt-4o',
        ])]);

        $response = $this->postJson(
            "/api/empresa/ai-configs/{$config->id}/testar",
            [],
            ['X-Empresa-Id' => (string) $empresa->id]
        );

        $response->assertOk();
        $response->assertJson(['success' => true]);
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer sk-do-cliente-teste'));

        // Teste de chave nao e uso do produto: nao entra no extrato.
        $this->assertSame(0, \App\Models\IaConsumo::where('empresa_id', $empresa->id)->count());
    }

    public function test_empresa_volta_a_poder_cadastrar_chave_propria(): void
    {
        // O oposto do que valia antes do modelo hibrido: a empresa escolhe
        // entre a chave dela e os creditos da NoJuridico, entao cadastrar a
        // propria chave e um caminho de novo.
        $empresa = Empresa::forceCreate([
            'razao_social' => 'Sem Cadastro', 'cnpj' => '94.000.000/0001-00',
            'email' => 'semcadastro@exemplo.test',
        ]);

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id, 'empresa_id' => $empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/empresa/ai-configs', [
            'provider' => 'openai', 'model' => 'gpt-4o', 'api_key' => 'sk-do-cliente-teste', 'ativo' => true,
        ], ['X-Empresa-Id' => (string) $empresa->id]);

        $response->assertStatus(201);
        $this->assertArrayNotHasKey('api_key', $response->json());
    }

}
