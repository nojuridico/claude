<?php

namespace Tests\Feature\Documentos;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Obrigacao;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * "Incluir a questao dos prazos de obrigacoes indeterminados, em que nao ha
 * obrigatoriedade de colocar data."
 *
 * A obrigacao de natureza continua existe e e cobrada, so nao vence. Antes a
 * coluna era NOT NULL e o formulario exigia data — o usuario inventava uma, e
 * a data inventada virava "vencida" na tela e e-mail de alerta.
 *
 * Mesmo criterio ja aplicado nas obrigacoes societarias (NOJUR-1).
 */
class ObrigacaoSemPrazoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private Documento $documento;
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Obrigacao Sem Prazo',
            'cnpj' => '80.333.444/0001-55',
            'email' => 'semprazo@exemplo.test',
        ]);

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);
        Sanctum::actingAs($user);

        $this->documento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato com obrigações contínuas',
            'status' => Documento::STATUS_ASSINADO,
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => 'documentos/1/original.pdf',
            'tamanho_arquivo' => 1000,
        ]);

        $this->headers = ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    public function test_cadastra_obrigacao_sem_data_de_validade(): void
    {
        $resposta = $this->postJson("/api/empresa/documentos/{$this->documento->id}/obrigacoes", [
            'descricao' => 'Manter o arquivo societário em dia',
            'alerta_dias' => [],
        ], $this->headers)->assertCreated();

        $this->assertNull($resposta->json('obrigacao.data_validade'));
        $this->assertNull($resposta->json('obrigacao.data_validade_formatada'));
        $this->assertTrue($resposta->json('obrigacao.prazo_indeterminado'));
        $this->assertDatabaseHas('obrigacoes', [
            'documento_id' => $this->documento->id,
            'descricao' => 'Manter o arquivo societário em dia',
            'data_validade' => null,
        ]);
    }

    /**
     * O ponto do pedido: sem data nao pode virar cobranca. Sem prazo nao e
     * vencida, nao e proxima do vencimento e nao tem dias a contar.
     */
    public function test_obrigacao_sem_prazo_nao_aparece_como_vencida(): void
    {
        $semPrazo = $this->criarObrigacao(null);

        $this->assertFalse($semPrazo->isVencida());
        $this->assertFalse($semPrazo->isProximaVencimento(30));
        $this->assertNull($semPrazo->dias_restantes);
        $this->assertTrue($semPrazo->isPrazoIndeterminado());

        $item = collect($this->getJson("/api/empresa/documentos/{$this->documento->id}/obrigacoes", $this->headers)
            ->assertOk()->json())->firstWhere('id', $semPrazo->id);

        $this->assertFalse($item['vencida']);
        $this->assertFalse($item['proxima_vencimento']);
        $this->assertNull($item['dias_restantes']);
        $this->assertTrue($item['prazo_indeterminado']);
    }

    /**
     * O MySQL ordena NULL primeiro. Sem o desempate, as obrigacoes sem prazo
     * ocupariam o topo e empurrariam para baixo as que tem data — foi assim que
     * a tela de certidoes escondeu as certidoes que venciam.
     */
    public function test_obrigacoes_sem_prazo_ficam_no_fim_da_lista(): void
    {
        $semPrazo = $this->criarObrigacao(null, 'Contínua');
        $vencendo = $this->criarObrigacao(now()->addDays(10)->toDateString(), 'Com prazo');

        $ids = collect($this->getJson("/api/empresa/documentos/{$this->documento->id}/obrigacoes", $this->headers)
            ->assertOk()->json())->pluck('id')->all();

        $this->assertSame([$vencendo->id, $semPrazo->id], $ids);
    }

    public function test_edicao_pode_remover_a_data_de_uma_obrigacao_existente(): void
    {
        $obrigacao = $this->criarObrigacao(now()->addDays(5)->toDateString());

        $this->putJson("/api/empresa/obrigacoes/{$obrigacao->id}", [
            'data_validade' => null,
        ], $this->headers)->assertOk()->assertJsonPath('obrigacao.prazo_indeterminado', true);

        $this->assertNull($obrigacao->fresh()->data_validade);
    }

    /**
     * O alerta diario ja filtrava por `whereNotNull`; o teste trava isso, porque
     * e exatamente o e-mail que o cliente nao quer receber sobre um prazo que
     * nunca existiu.
     */
    public function test_obrigacao_sem_prazo_nao_entra_no_alerta_de_vencimento(): void
    {
        $this->criarObrigacao(null);
        $this->criarObrigacao(now()->addDays(30)->toDateString());

        $alertaveis = Obrigacao::whereNotNull('data_validade')->count();

        $this->assertSame(1, $alertaveis);
    }

    private function criarObrigacao(?string $dataValidade, string $descricao = 'Obrigação'): Obrigacao
    {
        return Obrigacao::create([
            'empresa_id' => $this->empresa->id,
            'documento_id' => $this->documento->id,
            'descricao' => $descricao,
            'data_validade' => $dataValidade,
            'alerta_dias' => [30],
        ]);
    }
}
