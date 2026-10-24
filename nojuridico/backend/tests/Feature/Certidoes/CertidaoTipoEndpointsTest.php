<?php

namespace Tests\Feature\Certidoes;

use App\Models\CertidaoCategoria;
use App\Models\Empresa;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** T4/C1 da spec de certidoes v3: CRUD do catalogo de tipos (`certidoes/tipos`). */
class CertidaoTipoEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/empresa/certidoes/tipos';

    private Empresa $empresa;

    private User $dono;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Grupo Tipos', 'cnpj' => '11.222.333/0001-44',
            'email' => 'tipos@exemplo.test', 'ativo' => true,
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

    public function test_index_semeia_e_lista_o_catalogo_padrao(): void
    {
        $resposta = $this->getJson(self::BASE, $this->cabecalho())->assertOk();

        $this->assertGreaterThan(0, count($resposta->json()));
        $nomes = collect($resposta->json())->pluck('nome');
        $this->assertContains('CRF — Regularidade do FGTS', $nomes);
    }

    public function test_store_cria_tipo_customizado(): void
    {
        $resposta = $this->postJson(self::BASE, [
            'nome' => 'Certidão Ambiental',
            'esfera' => 'estadual',
            'exigida' => true,
            'validade_padrao_dias' => 60,
        ], $this->cabecalho())->assertCreated();

        $this->assertSame('Certidão Ambiental', $resposta->json('tipo.nome'));
        $this->assertDatabaseHas('certidao_categorias', [
            'empresa_id' => $this->empresa->id, 'nome' => 'Certidão Ambiental', 'exigida' => true,
        ]);
    }

    public function test_store_recusa_nome_duplicado(): void
    {
        CertidaoCategoria::create(['empresa_id' => $this->empresa->id, 'nome' => 'CRF', 'ativa' => true]);

        $this->postJson(self::BASE, ['nome' => 'crf'], $this->cabecalho())->assertStatus(422);
    }

    public function test_update_edita_campos_do_catalogo(): void
    {
        $tipo = CertidaoCategoria::create(['empresa_id' => $this->empresa->id, 'nome' => 'CRF', 'ativa' => true]);

        $this->putJson(self::BASE . '/' . $tipo->id, [
            'exigida' => true, 'esfera' => 'federal', 'ordem' => 5,
        ], $this->cabecalho())->assertOk();

        $tipo->refresh();
        $this->assertTrue($tipo->exigida);
        $this->assertSame('federal', $tipo->esfera);
        $this->assertSame(5, $tipo->ordem);
    }

    public function test_destroy_recusa_quando_tem_certidao_vinculada(): void
    {
        $tipo = CertidaoCategoria::create(['empresa_id' => $this->empresa->id, 'nome' => 'CRF', 'ativa' => true]);
        \App\Models\Certidao::create([
            'empresa_id' => $this->empresa->id, 'categoria_id' => $tipo->id, 'nome' => 'CRF certidão', 'ativa' => true,
        ]);

        $this->deleteJson(self::BASE . '/' . $tipo->id, [], $this->cabecalho())->assertStatus(400);
        $this->assertDatabaseHas('certidao_categorias', ['id' => $tipo->id]);
    }

    public function test_destroy_remove_tipo_sem_certidoes(): void
    {
        $tipo = CertidaoCategoria::create(['empresa_id' => $this->empresa->id, 'nome' => 'CRF', 'ativa' => true]);

        $this->deleteJson(self::BASE . '/' . $tipo->id, [], $this->cabecalho())->assertOk();
        $this->assertDatabaseMissing('certidao_categorias', ['id' => $tipo->id]);
    }

    public function test_categorias_antigas_continuam_funcionando(): void
    {
        // A tela antiga usa `certidao-categorias` -- nao pode quebrar.
        $this->postJson('/api/empresa/certidao-categorias', ['nome' => 'Categoria Antiga'], $this->cabecalho())
            ->assertCreated();

        $this->getJson('/api/empresa/certidao-categorias', $this->cabecalho())->assertOk();
    }

    public function test_update_grava_e_valida_a_janela_de_aviso(): void
    {
        $tipo = CertidaoCategoria::create(['empresa_id' => $this->empresa->id, 'nome' => 'CRF', 'ativa' => true]);

        $this->putJson(self::BASE . '/' . $tipo->id, ['aviso_vencimento_dias' => 5], $this->cabecalho())->assertOk();
        $this->assertSame(5, $tipo->refresh()->aviso_vencimento_dias);

        $this->putJson(self::BASE . '/' . $tipo->id, ['aviso_vencimento_dias' => null], $this->cabecalho())->assertOk();
        $this->assertNull($tipo->refresh()->aviso_vencimento_dias);

        $this->putJson(self::BASE . '/' . $tipo->id, ['aviso_vencimento_dias' => -1], $this->cabecalho())->assertStatus(422);
    }
}
