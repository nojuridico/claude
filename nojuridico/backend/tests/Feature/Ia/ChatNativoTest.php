<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Models\Empresa;
use App\Models\IaConsumo;
use App\Models\IaConversa;
use App\Models\IaMensagem;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\AnonimizacaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChatNativoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Chat', 'cnpj' => '92.000.000/0001-00',
            'email' => 'chat@exemplo.test', 'ativo' => true,
        ]);

        $plano = Plano::create([
            'nome' => 'Com IA', 'valor' => 100, 'duracao' => 30,
            'modulos' => ['contratos', 'ia'], 'creditos_ia_mensais' => 1000,
        ]);
        DB::table('assinaturas')->insert([
            'plano_id' => $plano->id, 'empresa_id' => $this->empresa->id,
            'data_inicio' => now()->subMonth()->toDateString(),
            'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true, 'valor_plano' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $this->user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->user->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);
        Sanctum::actingAs($this->user);
    }

    private function fakeOk(string $texto = 'resposta da ia'): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => $texto]]],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50],
            'model' => 'gpt-4o',
        ])]);
    }

    private function h(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    private function criarConversa(): IaConversa
    {
        $r = $this->postJson('/api/empresa/ia/conversas', [], $this->h());
        $r->assertCreated();

        return IaConversa::find($r->json('conversa.id'));
    }

    public function test_criterio_15_mensagem_com_saldo_grava_uma_linha_de_consumo_e_derruba_o_saldo(): void
    {
        $this->fakeOk('Olá! Como posso ajudar com seu contrato?');
        $conversa = $this->criarConversa();

        $saldoAntes = \App\Services\Ia\IaCreditoService::saldo($this->empresa->id);

        $r = $this->postJson("/api/empresa/ia/conversas/{$conversa->id}/mensagens", [
            'conteudo' => 'Preciso de ajuda com uma cláusula de rescisão.',
        ], $this->h());

        $r->assertSuccessful();
        $this->assertSame('Preciso de ajuda com uma cláusula de rescisão.', $r->json('mensagem_usuario.conteudo'));
        $this->assertSame('Olá! Como posso ajudar com seu contrato?', $r->json('mensagem_assistente.conteudo'));

        // O dono da empresa tem acesso a ferramenta de consulta (bypass de
        // owner em PermissaoService::pode — mesma regra de qualquer outra
        // habilidade do sistema), entao esta mensagem usa a acao
        // 'chat_com_ferramentas' (2 creditos), nao 'chat' (1) — ver
        // IaChatController::enviarMensagem e o comentario de
        // 'chat_com_ferramentas' em config/ia.php.
        $this->assertSame($saldoAntes - 2, $r->json('saldo'));

        $consumos = IaConsumo::where('empresa_id', $this->empresa->id)->where('acao', 'chat_com_ferramentas')->get();
        $this->assertCount(1, $consumos);
        $this->assertSame(2, $consumos->first()->creditos);
        $this->assertSame($this->user->id, $consumos->first()->user_id);

        $this->assertCount(2, IaMensagem::where('conversa_id', $conversa->id)->get());

        $mensagemAssistente = IaMensagem::where('conversa_id', $conversa->id)->where('papel', 'assistente')->first();
        $this->assertSame($consumos->first()->id, $mensagemAssistente->ia_consumo_id);

        // Titulo da conversa preenchido com a 1a mensagem.
        $this->assertNotNull($conversa->fresh()->titulo);
    }

    public function test_criterio_16_sem_saldo_devolve_402_e_nao_grava_nenhuma_mensagem(): void
    {
        $this->fakeOk();
        DB::table('planos')->update(['creditos_ia_mensais' => 0]);
        $conversa = $this->criarConversa();

        $r = $this->postJson("/api/empresa/ia/conversas/{$conversa->id}/mensagens", [
            'conteudo' => 'Isso não deveria ser gravado.',
        ], $this->h());

        $r->assertStatus(402);
        $this->assertSame('creditos_esgotados', $r->json('codigo'));
        $this->assertIsInt($r->json('saldo'));
        $this->assertIsInt($r->json('custo_da_acao'));
        $this->assertArrayHasKey('renova_em', $r->json());

        $this->assertSame(0, IaMensagem::where('conversa_id', $conversa->id)->count());
        $this->assertSame(0, IaConsumo::where('empresa_id', $this->empresa->id)->where('acao', 'chat')->count());
    }

    public function test_falha_do_provedor_nao_deixa_mensagem_orfa_do_usuario(): void
    {
        Http::fake(['*/chat/completions' => Http::response(['error' => 'x'], 500)]);
        $conversa = $this->criarConversa();

        $this->postJson("/api/empresa/ia/conversas/{$conversa->id}/mensagens", [
            'conteudo' => 'Essa mensagem não pode ficar órfã.',
        ], $this->h())->assertStatus(500);

        $this->assertSame(0, IaMensagem::where('conversa_id', $conversa->id)->count());
        $this->assertSame(0, IaConsumo::where('empresa_id', $this->empresa->id)->where('acao', 'chat')->count());
    }

    public function test_criterio_usuario_b_nao_ve_conversas_de_a_e_recebe_404_ao_pedir_mensagens(): void
    {
        $this->fakeOk();
        $conversaDeA = $this->criarConversa();
        $this->postJson("/api/empresa/ia/conversas/{$conversaDeA->id}/mensagens", [
            'conteudo' => 'Conversa sigilosa do usuário A.',
        ], $this->h())->assertSuccessful();

        $usuarioB = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $usuarioB->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => false, 'grupo_id' => null, 'ativo' => true,
        ]);
        Sanctum::actingAs($usuarioB);

        $listaDeB = $this->getJson('/api/empresa/ia/conversas', $this->h());
        $listaDeB->assertSuccessful();
        $this->assertCount(0, $listaDeB->json('conversas'));

        $this->getJson("/api/empresa/ia/conversas/{$conversaDeA->id}/mensagens", $this->h())
            ->assertStatus(404);

        $this->postJson("/api/empresa/ia/conversas/{$conversaDeA->id}/mensagens", [
            'conteudo' => 'B tentando escrever na conversa de A.',
        ], $this->h())->assertStatus(404);
    }

    public function test_exclusao_de_conta_apaga_as_conversas_do_usuario(): void
    {
        $this->fakeOk();
        $conversa = $this->criarConversa();
        $this->postJson("/api/empresa/ia/conversas/{$conversa->id}/mensagens", [
            'conteudo' => 'Mensagem que deve sumir com a conta.',
        ], $this->h())->assertSuccessful();

        $this->assertSame(1, IaConversa::where('user_id', $this->user->id)->count());
        $this->assertGreaterThan(0, IaMensagem::where('conversa_id', $conversa->id)->count());

        // Sozinho na empresa e a assinatura ativa bloquearia a exclusao;
        // adiciona outro responsavel para o teste focar so no chat.
        $outroOwner = User::factory()->create(['tipo' => 'empresa', 'email' => 'outro-dono@exemplo.test']);
        UserEmpresa::forceCreate([
            'user_id' => $outroOwner->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);
        UserEmpresa::where('user_id', $this->user->id)->update(['is_owner' => false]);

        AnonimizacaoService::anonimizar($this->user);

        $this->assertSame(0, IaConversa::where('user_id', $this->user->id)->count());
        $this->assertSame(0, IaMensagem::where('conversa_id', $conversa->id)->count());
    }

    public function test_janela_manda_so_as_ultimas_20_mensagens_ao_provedor(): void
    {
        $conversa = $this->criarConversa();

        // 25 mensagens ja gravadas na conversa (12 pares usuario/assistente + 1 do usuario).
        for ($i = 1; $i <= 25; $i++) {
            IaMensagem::create([
                'conversa_id' => $conversa->id,
                'papel' => $i % 2 === 1 ? 'usuario' : 'assistente',
                'conteudo' => "mensagem antiga {$i}",
            ]);
        }

        $this->fakeOk('resposta nova');

        $this->postJson("/api/empresa/ia/conversas/{$conversa->id}/mensagens", [
            'conteudo' => 'mensagem 26, a atual',
        ], $this->h())->assertSuccessful();

        Http::assertSent(function ($request) {
            $body = $request->data();
            $mensagensEnviadas = array_values(array_filter(
                $body['messages'],
                fn ($m) => $m['role'] !== 'system'
            ));

            $this->assertCount(20, $mensagensEnviadas);
            $this->assertSame('mensagem 26, a atual', end($mensagensEnviadas)['content']);

            return true;
        });
    }

    /**
     * 429 da OpenAI por limite de uso por minuto: antes virava 500 com
     * "Erro na API OpenAI: 429"; agora 429 com mensagem clara, sem gravar
     * mensagem nem debitar credito.
     */
    public function test_limite_por_minuto_do_provedor_vira_429_com_mensagem_clara(): void
    {
        Http::fake(['*/chat/completions' => Http::response(
            ['error' => ['code' => 'rate_limit_exceeded', 'message' => 'Rate limit reached for tokens per min']],
            429,
            ['retry-after' => '7'],
        )]);
        $conversa = $this->criarConversa();
        $saldoAntes = \App\Services\Ia\IaCreditoService::saldo($this->empresa->id);

        $r = $this->postJson("/api/empresa/ia/conversas/{$conversa->id}/mensagens", ['conteudo' => 'Oi'], $this->h());

        $r->assertStatus(429)
            ->assertJsonPath('codigo', 'ia_limite_provedor')
            ->assertJsonPath('tentar_em_segundos', 7)
            ->assertHeader('Retry-After', '7');
        $this->assertStringContainsString('Aguarde alguns segundos', $r->json('message'));
        $this->assertSame(0, IaMensagem::where('conversa_id', $conversa->id)->count());
        $this->assertSame($saldoAntes, \App\Services\Ia\IaCreditoService::saldo($this->empresa->id));
    }

    public function test_chave_da_empresa_sem_saldo_na_openai_avisa_a_empresa(): void
    {
        $this->empresa->forceFill(['ia_origem' => 'propria'])->save();
        AiConfig::forceCreate([
            'empresa_id' => $this->empresa->id, 'provider' => 'openai', 'model' => 'gpt-6-luna',
            'api_key' => 'sk-cliente', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
        Http::fake(['*/chat/completions' => Http::response(
            ['error' => ['code' => 'insufficient_quota', 'message' => 'You exceeded your current quota']],
            429,
        )]);
        $conversa = $this->criarConversa();

        $r = $this->postJson("/api/empresa/ia/conversas/{$conversa->id}/mensagens", ['conteudo' => 'Oi'], $this->h());

        $r->assertStatus(503)->assertJsonPath('codigo', 'ia_provedor_sem_saldo');
        $this->assertStringContainsString('chave de IA da sua empresa está sem saldo', $r->json('message'));
    }
}
