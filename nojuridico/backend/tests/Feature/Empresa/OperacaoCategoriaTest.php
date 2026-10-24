<?php

namespace Tests\Feature\Empresa;

use App\Models\Empresa;
use App\Models\OperacaoCategoria;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tarefa 4 (Ajustes Finais, decisao 2): CRUD do catalogo de categorias de
 * operacao, escopado por empresa — espelha o comportamento ja coberto pra
 * `certidao-categorias`.
 */
class OperacaoCategoriaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresaA;
    private Empresa $empresaB;
    private array $headersA;
    private array $headersB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresaA = Empresa::forceCreate([
            'razao_social' => 'Empresa A',
            'cnpj' => '11.111.111/0001-11',
            'email' => 'empresaa@exemplo.test',
        ]);

        $this->empresaB = Empresa::forceCreate([
            'razao_social' => 'Empresa B',
            'cnpj' => '22.222.222/0001-22',
            'email' => 'empresab@exemplo.test',
        ]);

        $userA = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $userA->id,
            'empresa_id' => $this->empresaA->id,
            'is_owner' => true,
            'ativo' => true,
        ]);

        $userB = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $userB->id,
            'empresa_id' => $this->empresaB->id,
            'is_owner' => true,
            'ativo' => true,
        ]);

        $this->headersA = ['X-Empresa-Id' => (string) $this->empresaA->id];
        $this->headersB = ['X-Empresa-Id' => (string) $this->empresaB->id];

        // Sanctum::actingAs so aceita um user por chamada; guardamos os dois
        // e trocamos o ator em cada teste conforme a empresa que estiver
        // exercitando.
        $this->userA = $userA;
        $this->userB = $userB;
    }

    private User $userA;
    private User $userB;

    public function test_cria_categoria(): void
    {
        Sanctum::actingAs($this->userA);

        $response = $this->postJson('/api/empresa/operacao-categorias', [
            'nome' => 'Locação',
        ], $this->headersA);

        $response->assertCreated();
        $this->assertDatabaseHas('operacao_categorias', [
            'empresa_id' => $this->empresaA->id,
            'nome' => 'Locação',
        ]);
    }

    public function test_nao_permite_nome_duplicado_na_mesma_empresa(): void
    {
        Sanctum::actingAs($this->userA);

        OperacaoCategoria::forceCreate([
            'empresa_id' => $this->empresaA->id,
            'nome' => 'Locação',
        ]);

        $response = $this->postJson('/api/empresa/operacao-categorias', [
            'nome' => 'Locação',
        ], $this->headersA);

        $response->assertStatus(422);
    }

    public function test_permite_mesmo_nome_em_empresas_diferentes(): void
    {
        OperacaoCategoria::forceCreate([
            'empresa_id' => $this->empresaA->id,
            'nome' => 'Locação',
        ]);

        Sanctum::actingAs($this->userB);

        $response = $this->postJson('/api/empresa/operacao-categorias', [
            'nome' => 'Locação',
        ], $this->headersB);

        $response->assertCreated();
    }

    public function test_lista_apenas_categorias_da_propria_empresa(): void
    {
        OperacaoCategoria::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Locação']);
        OperacaoCategoria::forceCreate(['empresa_id' => $this->empresaB->id, 'nome' => 'Compra e Venda']);

        Sanctum::actingAs($this->userA);

        $response = $this->getJson('/api/empresa/operacao-categorias', $this->headersA);

        $response->assertOk();
        $nomes = collect($response->json())->pluck('nome')->all();
        $this->assertSame(['Locação'], $nomes);
    }

    public function test_renomeia_categoria(): void
    {
        $categoria = OperacaoCategoria::forceCreate([
            'empresa_id' => $this->empresaA->id,
            'nome' => 'Locação',
        ]);

        Sanctum::actingAs($this->userA);

        $response = $this->putJson("/api/empresa/operacao-categorias/{$categoria->id}", [
            'nome' => 'Locação Comercial',
        ], $this->headersA);

        $response->assertOk();
        $this->assertSame('Locação Comercial', $categoria->fresh()->nome);
    }

    public function test_nao_permite_renomear_para_nome_ja_usado_na_empresa(): void
    {
        OperacaoCategoria::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Locação']);
        $categoria = OperacaoCategoria::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Compra e Venda']);

        Sanctum::actingAs($this->userA);

        $response = $this->putJson("/api/empresa/operacao-categorias/{$categoria->id}", [
            'nome' => 'Locação',
        ], $this->headersA);

        $response->assertStatus(422);
    }

    public function test_usuario_de_outra_empresa_nao_pode_editar_categoria_alheia(): void
    {
        $categoria = OperacaoCategoria::forceCreate([
            'empresa_id' => $this->empresaA->id,
            'nome' => 'Locação',
        ]);

        Sanctum::actingAs($this->userB);

        $response = $this->putJson("/api/empresa/operacao-categorias/{$categoria->id}", [
            'nome' => 'Tentativa Alheia',
        ], $this->headersB);

        $response->assertStatus(403);
        $this->assertSame('Locação', $categoria->fresh()->nome);
    }

    public function test_usuario_de_outra_empresa_nao_pode_excluir_categoria_alheia(): void
    {
        $categoria = OperacaoCategoria::forceCreate([
            'empresa_id' => $this->empresaA->id,
            'nome' => 'Locação',
        ]);

        Sanctum::actingAs($this->userB);

        $response = $this->deleteJson("/api/empresa/operacao-categorias/{$categoria->id}", [], $this->headersB);

        $response->assertStatus(403);
        $this->assertDatabaseHas('operacao_categorias', ['id' => $categoria->id]);
    }

    public function test_exclui_categoria_sem_afetar_documentos_existentes(): void
    {
        $categoria = OperacaoCategoria::forceCreate([
            'empresa_id' => $this->empresaA->id,
            'nome' => 'Locação',
        ]);

        $documento = \App\Models\Documento::forceCreate([
            'empresa_id' => $this->empresaA->id,
            'titulo' => 'Contrato de locação',
            'tipo_operacao' => 'Locação',
            'status' => \App\Models\Documento::STATUS_RASCUNHO,
        ]);

        Sanctum::actingAs($this->userA);

        $response = $this->deleteJson("/api/empresa/operacao-categorias/{$categoria->id}", [], $this->headersA);

        $response->assertOk();
        $this->assertDatabaseMissing('operacao_categorias', ['id' => $categoria->id]);
        $this->assertSame('Locação', $documento->fresh()->tipo_operacao);
    }
}
