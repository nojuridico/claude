<?php

namespace Tests\Feature\Certidoes;

use App\Models\Certidao;
use App\Models\Empresa;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * C2 da spec de certidoes v3: `resultado` -- a IA/usuario confirma; o
 * LEGADO (linha ja existente/criada sem informar) usa
 * `possui_apontamentos_pendencias = true` -> 'positiva', senao
 * 'indeterminado'.
 */
class ResultadoLegadoTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/empresa/certidoes';

    private Empresa $empresa;

    private User $dono;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Grupo Resultado', 'cnpj' => '11.222.333/0001-44',
            'email' => 'resultado@exemplo.test', 'ativo' => true,
        ]);

        $this->dono = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->dono->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'ativo' => true,
        ]);

        Sanctum::actingAs($this->dono);
    }

    private function cabecalho(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    public function test_store_sem_apontamentos_fica_indeterminado(): void
    {
        $resposta = $this->postJson(self::BASE, ['nome' => 'CND'], $this->cabecalho())->assertCreated();

        $this->assertSame('indeterminado', $resposta->json('certidao.resultado'));
    }

    public function test_store_com_apontamentos_pendentes_fica_positiva(): void
    {
        $resposta = $this->postJson(self::BASE, [
            'nome' => 'CND', 'possui_apontamentos_pendencias' => true,
        ], $this->cabecalho())->assertCreated();

        $this->assertSame('positiva', $resposta->json('certidao.resultado'));
    }

    public function test_store_aceita_resultado_explicito(): void
    {
        $resposta = $this->postJson(self::BASE, [
            'nome' => 'CND', 'resultado' => 'positiva_efeito_negativa',
        ], $this->cabecalho())->assertCreated();

        $this->assertSame('positiva_efeito_negativa', $resposta->json('certidao.resultado'));
    }

    public function test_update_sem_tocar_resultado_nao_apaga_o_que_ja_estava_confirmado(): void
    {
        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'CND', 'resultado' => 'positiva', 'ativa' => true,
        ]);

        $this->putJson(self::BASE . '/' . $certidao->id, ['nome' => 'CND atualizada'], $this->cabecalho())->assertOk();

        $this->assertSame('positiva', $certidao->fresh()->resultado);
    }

    public function test_update_pode_confirmar_resultado_explicitamente(): void
    {
        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'CND', 'ativa' => true,
        ]);

        $this->putJson(self::BASE . '/' . $certidao->id, [
            'nome' => 'CND', 'resultado' => 'negativa',
        ], $this->cabecalho())->assertOk();

        $this->assertSame('negativa', $certidao->fresh()->resultado);
    }

    public function test_resultado_invalido_e_rejeitado(): void
    {
        $this->postJson(self::BASE, ['nome' => 'CND', 'resultado' => 'nao-existe'], $this->cabecalho())
            ->assertStatus(422);
    }
}
