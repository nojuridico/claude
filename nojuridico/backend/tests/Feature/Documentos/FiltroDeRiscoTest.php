<?php

namespace Tests\Feature\Documentos;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * S2: o card "Com risco / sensível" da Gestão de Documentos nao tinha
 * onClick nenhum (diferente dos outros cards da mesma linha, todos
 * envolvidos por <button onClick=...>) — clicar nele nao fazia nada.
 * Os chips "Com risco" da barra de filtros e da barra lateral ja mandavam
 * risco_ativo=true corretamente; o card top foi ligado a um novo parametro
 * (atencao_necessaria) que espelha o OR usado em estatisticas().
 */
class FiltroDeRiscoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Filtro Risco',
            'cnpj' => '81.222.333/0001-55',
            'email' => 'risco@exemplo.test',
        ]);

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);
        Sanctum::actingAs($user);

        $this->headers = ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    private function documento(array $extra = []): Documento
    {
        return Documento::forceCreate(array_merge([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato ' . uniqid(),
            'status' => Documento::STATUS_RASCUNHO,
        ], $extra));
    }

    public function test_risco_ativo_filtra_apenas_documentos_com_risco_declarado(): void
    {
        $comRisco = $this->documento(['risco_ativo' => true]);
        $semRisco = $this->documento(['risco_ativo' => false]);

        $resposta = $this->getJson('/api/empresa/documentos?risco_ativo=true', $this->headers)
            ->assertOk()
            ->json('data');

        $ids = array_column($resposta, 'id');
        $this->assertContains($comRisco->id, $ids);
        $this->assertNotContains($semRisco->id, $ids);
    }

    public function test_atencao_necessaria_filtra_risco_ou_clausula_sensivel(): void
    {
        $comRisco = $this->documento(['risco_ativo' => true, 'possui_clausula_sensivel' => false]);
        $comClausulaSensivel = $this->documento(['risco_ativo' => false, 'possui_clausula_sensivel' => true]);
        $semNenhum = $this->documento(['risco_ativo' => false, 'possui_clausula_sensivel' => false]);

        $resposta = $this->getJson('/api/empresa/documentos?atencao_necessaria=true', $this->headers)
            ->assertOk()
            ->json('data');

        $ids = array_column($resposta, 'id');
        $this->assertContains($comRisco->id, $ids);
        $this->assertContains($comClausulaSensivel->id, $ids);
        $this->assertNotContains($semNenhum->id, $ids);
    }

    public function test_sem_filtro_retorna_todos(): void
    {
        $this->documento(['risco_ativo' => true]);
        $this->documento(['risco_ativo' => false]);

        $this->getJson('/api/empresa/documentos', $this->headers)
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }
}
