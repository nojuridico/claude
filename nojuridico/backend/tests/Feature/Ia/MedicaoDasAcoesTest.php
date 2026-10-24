<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Models\Empresa;
use App\Models\IaConsumo;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MedicaoDasAcoesTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Medicao', 'cnpj' => '91.000.000/0001-00',
            'email' => 'medicao@exemplo.test', 'ativo' => true,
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
        AiConfig::forceCreate([
            'empresa_id' => $this->empresa->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $this->user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->user->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);
        Sanctum::actingAs($this->user);
    }

    private function fakeOk(): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => '<p>resultado</p>']]],
            'usage' => ['prompt_tokens' => 200, 'completion_tokens' => 500],
            'model' => 'gpt-4o',
        ])]);
    }

    private function fakeJson(array $conteudo): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => json_encode($conteudo)]]],
            'usage' => ['prompt_tokens' => 200, 'completion_tokens' => 500],
            'model' => 'gpt-4o',
        ])]);
    }

    private function h(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    private function admin(): User
    {
        return User::factory()->create(['tipo' => 'admin', 'ativo' => true]);
    }

    private function contagemPorAcao(string $acao): int
    {
        return IaConsumo::where('empresa_id', $this->empresa->id)->where('acao', $acao)->count();
    }

    public function test_criterio_1_gerar_modelo_grava_uma_linha_com_o_usuario(): void
    {
        $this->fakeOk();

        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'contrato de locação'], $this->h())
            ->assertSuccessful();

        $consumos = IaConsumo::where('empresa_id', $this->empresa->id)->get();

        $this->assertCount(1, $consumos);
        $this->assertSame($this->user->id, $consumos->first()->user_id);
        $this->assertSame('gerar_modelo', $consumos->first()->acao);
        $this->assertSame(200, $consumos->first()->tokens_entrada);
        $this->assertSame(500, $consumos->first()->tokens_saida);
    }

    public function test_criterio_2_falha_do_provedor_nao_grava_consumo(): void
    {
        Http::fake(['*/chat/completions' => Http::response(['error' => 'x'], 500)]);

        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'x'], $this->h());

        $this->assertSame(0, IaConsumo::where('empresa_id', $this->empresa->id)->count());
    }

    public function test_falha_no_registro_do_consumo_nao_descarta_resposta_ja_paga(): void
    {
        // O registro e telemetria de cobranca, nao contrato com o usuario: se
        // o INSERT do ledger falhar (banco fora, deadlock, disco), a resposta
        // que a NoJuridico ja pagou ao provedor nao pode ser descartada.
        //
        // Forca a falha via listener do model, em vez de Schema::drop: um
        // DROP TABLE faz commit implicito no MySQL e vazaria os dados do
        // setUp() para fora da transacao de teste, contaminando o resto da
        // suite.
        $this->fakeOk();

        Log::spy();

        IaConsumo::creating(function () {
            throw new \RuntimeException('falha simulada no INSERT do ledger');
        });

        try {
            $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'contrato de locação'], $this->h())
                ->assertSuccessful()
                ->assertJson(['success' => true]);
        } finally {
            IaConsumo::flushEventListeners();
        }

        // A resposta voltou normalmente, mas nada foi gravado no ledger.
        $this->assertSame(0, IaConsumo::where('empresa_id', $this->empresa->id)->count());

        Log::shouldHaveReceived('error')
            ->once()
            ->with('IA: consumo nao registrado', \Mockery::on(function (array $contexto) {
                return ($contexto['acao'] ?? null) === 'gerar_modelo'
                    && ($contexto['empresa_id'] ?? null) === $this->empresa->id
                    && array_key_exists('tokens_entrada', $contexto)
                    && array_key_exists('tokens_saida', $contexto);
            }));
    }

    public function test_criterio_21_toda_acao_de_ia_passa_pelo_executor(): void
    {
        // Uso de IA fora do executor nao entra no ledger, e a NoJuridico paga
        // sem debitar. Varre TODO `app/` — nao so os Controllers — porque um
        // Job, Command ou Service que instancie AiService escaparia de uma
        // varredura restrita a Http/Controllers (achado M2 da revisao final
        // da branch). Excecoes: os `testar` de AiConfigController e o comando
        // `ia:testar-modelo` — ping de configuracao/diagnostico de staging,
        // nao uso do produto (nenhuma empresa, nenhum credito, nenhuma linha
        // no ledger) — e o proprio funil (Services/AiService.php, que define
        // os metodos, e Services/Ia/IaExecutor.php, que e quem tem permissao
        // de chamar AiService::paraEmpresa).
        $foraDoExecutor = [];
        $excecoes = [
            'Http/Controllers/Empresa/AiConfigController.php',
            'Http/Controllers/Admin/AiConfigController.php',
            'Services/AiService.php',
            'Services/Ia/IaExecutor.php',
            'Console/Commands/TestarModeloIa.php',
        ];

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));
        foreach ($it as $arquivo) {
            if ($arquivo->getExtension() !== 'php') {
                continue;
            }
            $rel = str_replace(app_path() . '/', '', $arquivo->getPathname());
            if (in_array($rel, $excecoes, true)) {
                continue;
            }
            $conteudo = file_get_contents($arquivo->getPathname());
            if (preg_match_all('/AiService::paraEmpresa|AiService::paraAdmin|new (\\\\App\\\\Services\\\\)?AiService\(/', $conteudo, $m)) {
                $foraDoExecutor[$rel] = count($m[0]);
            }
        }

        $this->assertSame([], $foraDoExecutor,
            'AiService instanciado direto fora do IaExecutor — deve passar por IaExecutor. Em: ' . json_encode($foraDoExecutor));
    }

    // ---- Um teste por acao (9 acoes), via rota real, asserta a linha em ia_consumos ----

    public function test_acao_gerar_modelo_via_rota_empresa(): void
    {
        $this->fakeOk();

        $this->postJson('/api/empresa/ai/gerar-modelo', ['descricao' => 'contrato de locação'], $this->h())
            ->assertSuccessful();

        $this->assertSame(1, $this->contagemPorAcao('gerar_modelo'));
    }

    public function test_acao_sugerir_clausula_via_rota_empresa(): void
    {
        $this->fakeOk();

        $this->postJson('/api/empresa/ai/sugerir-clausula', ['descricao' => 'cláusula de rescisão'], $this->h())
            ->assertSuccessful();

        $this->assertSame(1, $this->contagemPorAcao('sugerir_clausula'));
    }

    public function test_acao_melhorar_via_rota_empresa(): void
    {
        $this->fakeOk();

        $this->postJson('/api/empresa/ai/melhorar', [
            'html' => '<p>documento</p>',
            'instrucao' => 'deixe mais formal',
        ], $this->h())->assertSuccessful();

        $this->assertSame(1, $this->contagemPorAcao('melhorar'));
    }

    public function test_acao_sugerir_funcao_partes_via_rota_empresa(): void
    {
        $this->fakeJson(['PARTE_1' => 'Contratante', 'PARTE_2' => 'Contratado']);

        $this->postJson('/api/empresa/ai/sugerir-funcao-partes', [
            'conteudo' => 'Texto do contrato entre PARTE_1 e PARTE_2',
            'partes' => ['PARTE_1', 'PARTE_2'],
        ], $this->h())->assertSuccessful();

        $this->assertSame(1, $this->contagemPorAcao('sugerir_funcao_partes'));
    }

    public function test_acao_analisar_arquivo_via_rota_certidoes(): void
    {
        $this->fakeJson(['nome' => 'CND Federal', 'possui_apontamentos' => false, 'apontamentos' => []]);

        $arquivo = UploadedFile::fake()->create('x.pdf', 10, 'application/pdf');

        $this->postJson('/api/empresa/certidoes/analisar-arquivo-ia', ['arquivo' => $arquivo], $this->h())
            ->assertSuccessful();

        $this->assertSame(1, $this->contagemPorAcao('analisar_arquivo'));
    }

    public function test_acao_sugerir_obrigacoes_via_rota_documentos(): void
    {
        $modelo = \App\Models\Modelo::create([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Modelo Teste',
            'categoria' => 'Locação',
            'conteudo_html' => '<p>Contrato entre as partes.</p>',
        ]);

        $this->fakeJson(['risco_ativo' => false, 'obrigacoes' => []]);

        $this->postJson('/api/empresa/documentos/sugerir-obrigacoes-ia', [
            'modelo_id' => $modelo->id,
        ], $this->h())->assertSuccessful();

        $this->assertSame(1, $this->contagemPorAcao('sugerir_obrigacoes'));
    }

    public function test_acao_analisar_metadados_via_rota_modelos(): void
    {
        $this->fakeJson(['nome' => 'Contrato', 'categoria' => 'Locação', 'descricao' => 'x']);

        $arquivo = UploadedFile::fake()->create('x.pdf', 10, 'application/pdf');

        $this->postJson('/api/empresa/modelos/analisar-metadados-ia', ['arquivo' => $arquivo], $this->h())
            ->assertSuccessful();

        $this->assertSame(1, $this->contagemPorAcao('analisar_metadados'));
    }

    public function test_acao_avaliar_via_rota_admin_nao_grava_consumo_de_empresa(): void
    {
        $this->fakeOk();
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/admin/ai/avaliar', ['html' => '<p>documento</p>'])
            ->assertSuccessful();

        // Uso do admin e interno, nao vendido: nao gera linha em nenhuma empresa.
        $this->assertSame(0, IaConsumo::count());
    }

    public function test_acao_chat_via_rota_admin_tirar_duvida(): void
    {
        $this->fakeOk();
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/admin/ai/duvida', ['pergunta' => 'O que é uma cláusula de foro?'])
            ->assertSuccessful();

        $this->assertSame(0, IaConsumo::count());
    }
}
