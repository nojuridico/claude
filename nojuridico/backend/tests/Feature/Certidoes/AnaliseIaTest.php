<?php

namespace Tests\Feature\Certidoes;

use App\Models\AiConfig;
use App\Models\Certidao;
use App\Models\CertidaoCategoria;
use App\Models\Empresa;
use App\Models\Parte;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * D3 (a IA extrai um titular, sem inventar) e D4 (vencimento padrão) de
 * ponta a ponta pela rota real de análise -- `ExtracaoCertidaoIa` +
 * `TitularResolver` enriquecendo a resposta que a tabela de API promete.
 */
class AnaliseIaTest extends TestCase
{
    use RefreshDatabase;

    private const ROTA = '/api/empresa/certidoes/analisar-arquivo-ia';

    private Empresa $empresa;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Analise IA', 'cnpj' => '91.000.000/0001-00',
            'email' => 'analise-ia@exemplo.test', 'ativo' => true,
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
            'is_owner' => true, 'ativo' => true,
        ]);

        Sanctum::actingAs($this->user);
    }

    private function h(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    private function fakeJson(array $conteudo): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => json_encode($conteudo)]]],
            'usage' => ['prompt_tokens' => 200, 'completion_tokens' => 500],
            'model' => 'gpt-4o',
        ])]);
    }

    public function test_titular_com_cnpj_valido_e_resolvido_e_categoria_e_casada_por_nome(): void
    {
        $parte = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Alfa Holding', 'documento' => '11.444.777/0001-61', 'ativo' => true,
        ]);
        CertidaoCategoria::create(['empresa_id' => $this->empresa->id, 'nome' => 'Trabalhista', 'ativa' => true]);

        $this->fakeJson([
            'nome' => 'Certidão Negativa de Débitos Trabalhistas',
            'orgao_emissor' => 'TST',
            'titular' => ['nome' => 'Alfa Holding', 'tipo' => 'pj', 'documento' => '11444777000161'],
            'outros_envolvidos' => [],
            'categoria_sugerida' => 'trabalhista', // caixa diferente de propósito
            'data_emissao' => '2026-09-01',
            'data_vencimento' => null,
            'possui_apontamentos' => false,
            'apontamentos' => [],
        ]);

        $arquivo = UploadedFile::fake()->create('cndt.pdf', 10, 'application/pdf');

        $resposta = $this->postJson(self::ROTA, ['arquivo' => $arquivo], $this->h())->assertOk();

        $dados = $resposta->json('dados');

        $this->assertSame($parte->id, $dados['titular']['parte_id']);
        $this->assertSame('cnpj', $dados['titular']['criterio']);
        $this->assertSame('pj', $dados['titular']['tipo']);

        // D4: sem vencimento na certidão, estima 30 dias após a emissão.
        $this->assertSame('2026-10-01', $dados['data_vencimento']);
        $this->assertTrue($dados['vencimento_estimado']);

        // Categoria casada por nome, ignorando caixa.
        $categoria = CertidaoCategoria::where('empresa_id', $this->empresa->id)->where('nome', 'Trabalhista')->first();
        $this->assertSame($categoria->id, $dados['categoria_id']);
    }

    public function test_titular_sem_documento_valido_fica_sem_parte_e_sem_inventar_cnpj(): void
    {
        // A IA achou só a raiz (8 dígitos) -- nunca deve "completar" pra 14.
        $this->fakeJson([
            'nome' => 'Certidão Negativa Federal',
            'titular' => ['nome' => 'Empresa Desconhecida Ltda', 'tipo' => 'pj', 'documento' => '12345678'],
            'outros_envolvidos' => ['Fulano de Tal'],
            'categoria_sugerida' => null,
            'data_emissao' => null,
            'data_vencimento' => null,
            'possui_apontamentos' => false,
            'apontamentos' => [],
        ]);

        $arquivo = UploadedFile::fake()->create('cnd.pdf', 10, 'application/pdf');

        $resposta = $this->postJson(self::ROTA, ['arquivo' => $arquivo], $this->h())->assertOk();

        $dados = $resposta->json('dados');

        $this->assertNull($dados['titular']['parte_id']);
        $this->assertSame('12.345.678', $dados['titular']['documento']); // raiz, nao "12.345.678/0001-00" inventado
        $this->assertNull($dados['categoria_id']);
        $this->assertSame(['Fulano de Tal'], $dados['outros_envolvidos']);
        $this->assertFalse($dados['vencimento_estimado']); // sem emissão, não tem como estimar
    }

    /**
     * Revisão pós-staging (item 2): uma certidão de Dívida Ativa (SP) traz só
     * a RAIZ do CNPJ ("12.081.176") e a IA não leu nome nenhum de titular
     * (`titular.nome: null`) -- o `TitularResolver` ainda assim casa a Parte
     * pela raiz (`criterio: raiz_cnpj`), mas antes desta fatia a resposta
     * saía com `titular.nome: null` mesmo com `parte_id` preenchido, e a
     * tela mostrava "sem titular". Agora usa o nome/documento CADASTRADOS na
     * Parte, preservando o que a IA leu em `documento_lido`.
     */
    public function test_titular_casado_pela_raiz_do_documento_traz_nome_e_documento_da_parte_mesmo_com_nome_nulo_da_ia(): void
    {
        $parte = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Espírito Santo SPE Ltda', 'documento' => '12.081.176/0001-02', 'ativo' => true,
        ]);

        $this->fakeJson([
            'nome' => 'Dívida Ativa Estadual',
            'titular' => ['nome' => null, 'tipo' => 'pj', 'documento' => '12.081.176'],
            'outros_envolvidos' => [],
            'categoria_sugerida' => null,
            'data_emissao' => '2026-09-01',
            'data_vencimento' => null,
            'possui_apontamentos' => false,
            'apontamentos' => [],
        ]);

        $arquivo = UploadedFile::fake()->create('divida-ativa.pdf', 10, 'application/pdf');

        $resposta = $this->postJson(self::ROTA, ['arquivo' => $arquivo], $this->h())->assertOk();

        $dados = $resposta->json('dados');

        $this->assertSame($parte->id, $dados['titular']['parte_id']);
        $this->assertSame('raiz_cnpj', $dados['titular']['criterio']);
        $this->assertSame('Espírito Santo SPE Ltda', $dados['titular']['nome']);
        $this->assertSame('12.081.176/0001-02', $dados['titular']['documento']);
        $this->assertSame('12.081.176', $dados['titular']['documento_lido']);
    }

    /**
     * Revisão pós-staging (item 3): no lote, o usuário reenvia (sem querer)
     * um arquivo que já foi anexado a outra certidão da mesma empresa. A
     * análise calcula o sha256 do arquivo enviado e compara com
     * `certidoes.hash_arquivo` -- achando, devolve `ja_cadastrada` com os
     * dados da certidão existente e ZERA `substituira` (nunca faz sentido
     * "substituir por ela mesma").
     */
    public function test_arquivo_ja_cadastrado_retorna_ja_cadastrada_e_zera_substituira(): void
    {
        $parte = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Beta Comércio Ltda', 'documento' => '22.333.444/0001-55', 'ativo' => true,
        ]);
        $tipo = CertidaoCategoria::create(['empresa_id' => $this->empresa->id, 'nome' => 'Trabalhista', 'ativa' => true]);

        $conteudo = '%PDF-1.4 conteudo-de-teste-ja-cadastrado';
        $hash = hash('sha256', $conteudo);

        $existente = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $parte->id, 'categoria_id' => $tipo->id,
            'nome' => 'CNDT — Débitos Trabalhistas', 'data_emissao' => '2026-08-01',
            'hash_arquivo' => $hash, 'resultado' => 'negativa', 'ativa' => true,
        ]);

        $this->fakeJson([
            'nome' => 'CNDT — Débitos Trabalhistas',
            'titular' => ['nome' => 'Beta Comércio Ltda', 'tipo' => 'pj', 'documento' => '22333444000155'],
            'outros_envolvidos' => [],
            'categoria_sugerida' => 'Trabalhista',
            'tipo_id' => $tipo->id,
            'data_emissao' => '2026-09-01', // mais recente que a existente -- ainda assim NAO deve substituir, e' o MESMO arquivo.
            'data_vencimento' => null,
            'possui_apontamentos' => false,
            'apontamentos' => [],
        ]);

        $arquivo = UploadedFile::fake()->createWithContent('cndt.pdf', $conteudo);

        $resposta = $this->postJson(self::ROTA, ['arquivo' => $arquivo], $this->h())->assertOk();

        $dados = $resposta->json('dados');

        $this->assertNotNull($dados['ja_cadastrada']);
        $this->assertSame($existente->id, $dados['ja_cadastrada']['certidao_id']);
        $this->assertSame($existente->nome, $dados['ja_cadastrada']['nome']);
        $this->assertSame('2026-08-01', $dados['ja_cadastrada']['data_emissao']);
        $this->assertSame('Beta Comércio Ltda', $dados['ja_cadastrada']['titular_nome']);
        $this->assertNull($dados['substituira']);
    }

    /**
     * Revisão pós-staging (item 4): `substituira` NÃO aponta quando a nova
     * certidão é mais ANTIGA que a vigente do mesmo titular+tipo -- antes
     * desta fatia, o método devolvia a vigente só por ela EXISTIR, sem
     * checar a data (a tela mostraria "vai substituir" mesmo sendo o
     * arquivo mais velho).
     */
    public function test_substituira_nao_aponta_quando_a_nova_certidao_e_mais_antiga_que_a_vigente(): void
    {
        $parte = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Gama Serviços Ltda', 'documento' => '33.444.555/0001-66', 'ativo' => true,
        ]);
        $tipo = CertidaoCategoria::create(['empresa_id' => $this->empresa->id, 'nome' => 'Trabalhista', 'ativa' => true]);

        Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $parte->id, 'categoria_id' => $tipo->id,
            'nome' => 'CNDT — Débitos Trabalhistas', 'data_emissao' => '2026-09-01',
            'hash_arquivo' => hash('sha256', 'conteudo-vigente-original'),
            'resultado' => 'negativa', 'ativa' => true,
        ]);

        $this->fakeJson([
            'nome' => 'CNDT — Débitos Trabalhistas',
            'titular' => ['nome' => 'Gama Serviços Ltda', 'tipo' => 'pj', 'documento' => '33444555000166'],
            'outros_envolvidos' => [],
            'categoria_sugerida' => 'Trabalhista',
            'tipo_id' => $tipo->id,
            'data_emissao' => '2026-08-01',
            'data_vencimento' => null,
            'possui_apontamentos' => false,
            'apontamentos' => [],
        ]);
        $arquivoAntigo = UploadedFile::fake()->createWithContent('cndt-antigo.pdf', 'conteudo-mais-antigo');

        $respostaAntiga = $this->postJson(self::ROTA, ['arquivo' => $arquivoAntigo], $this->h())->assertOk();

        $this->assertNull($respostaAntiga->json('dados.substituira'));
        $this->assertNull($respostaAntiga->json('dados.ja_cadastrada'));
    }

    /**
     * Revisão pós-staging (item 4): `substituira` aponta quando a nova
     * certidão é DE FATO mais recente (mesma regra de
     * `VigenciaCertidoes::substitui()`) -- e não confunde com "já
     * cadastrada" (item 3), já que o arquivo tem conteúdo diferente.
     */
    public function test_substituira_aponta_quando_a_nova_certidao_e_realmente_mais_recente(): void
    {
        $parte = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Gama Serviços Ltda', 'documento' => '33.444.555/0001-66', 'ativo' => true,
        ]);
        $tipo = CertidaoCategoria::create(['empresa_id' => $this->empresa->id, 'nome' => 'Trabalhista', 'ativa' => true]);

        $vigente = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $parte->id, 'categoria_id' => $tipo->id,
            'nome' => 'CNDT — Débitos Trabalhistas', 'data_emissao' => '2026-09-01',
            'hash_arquivo' => hash('sha256', 'conteudo-vigente-original'),
            'resultado' => 'negativa', 'ativa' => true,
        ]);

        $this->fakeJson([
            'nome' => 'CNDT — Débitos Trabalhistas',
            'titular' => ['nome' => 'Gama Serviços Ltda', 'tipo' => 'pj', 'documento' => '33444555000166'],
            'outros_envolvidos' => [],
            'categoria_sugerida' => 'Trabalhista',
            'tipo_id' => $tipo->id,
            'data_emissao' => '2026-09-20',
            'data_vencimento' => null,
            'possui_apontamentos' => false,
            'apontamentos' => [],
        ]);
        $arquivoNovo = UploadedFile::fake()->createWithContent('cndt-novo.pdf', 'conteudo-mais-novo');

        $respostaNova = $this->postJson(self::ROTA, ['arquivo' => $arquivoNovo], $this->h())->assertOk();
        $dadosNova = $respostaNova->json('dados');

        $this->assertNotNull($dadosNova['substituira']);
        $this->assertSame($vigente->id, $dadosNova['substituira']['certidao_id']);
        $this->assertNull($dadosNova['ja_cadastrada']);
    }
}
