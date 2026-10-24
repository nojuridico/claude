<?php

namespace Tests\Feature\Financeiro;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Pasta;
use App\Models\PastaAcesso;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\PastaAcessoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DashboardFinanceiroTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        PastaAcessoService::limparCache();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Dashboard',
            'cnpj' => '74.000.000/0001-00',
            'email' => 'dashboard@exemplo.test',
        ]);
    }

    private function doc(array $extra): Documento
    {
        return Documento::forceCreate(array_merge([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Doc ' . uniqid(),
            'status' => 'em_execucao',
        ], $extra));
    }

    private function usuario(bool $owner = false): User
    {
        $grupoId = null;

        if (!$owner) {
            $grupo = Grupo::forceCreate([
                'nome' => 'G' . uniqid(), 'empresa_id' => $this->empresa->id, 'ativo' => true,
            ]);
            $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => 'arquivos.visualizar'])->id);
            $grupoId = $grupo->id;
        }

        $u = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $u->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => $owner, 'grupo_id' => $grupoId, 'ativo' => true,
        ]);

        return $u;
    }

    private function financeiro(User $user): ?array
    {
        Sanctum::actingAs($user);
        PastaAcessoService::limparCache();

        return $this->getJson('/api/empresa/documentos/estatisticas', [
            'X-Empresa-Id' => (string) $this->empresa->id,
        ])->assertOk()->json('financeiro');
    }

    public function test_criterio_11_empresa_sem_financeiro_nao_recebe_o_bloco(): void
    {
        // Sem isso, todas as empresas ganhariam um painel de quatro zeros no
        // dia do deploy — que nao ensina nada e sugere sistema quebrado.
        $this->doc(['titulo' => 'Documento comum']);

        Sanctum::actingAs($this->usuario());
        PastaAcessoService::limparCache();

        $resposta = $this->getJson('/api/empresa/documentos/estatisticas', [
            'X-Empresa-Id' => (string) $this->empresa->id,
        ])->assertOk();

        // json('financeiro') sozinho nao distingue "chave ausente" de "chave
        // com valor null" — as duas devolvem null. assertJsonStructure prova
        // que a chave existe; o assertNull prova que o valor e null.
        $resposta->assertJsonStructure(['financeiro']);
        $this->assertNull($resposta->json('financeiro'));
    }

    public function test_criterio_8_os_quatro_numeros_batem(): void
    {
        $this->doc(['valor_contrato' => 1000, 'financeiro_direcao' => 'a_receber', 'financeiro_status' => 'em_aberto']);
        $this->doc(['valor_contrato' => 500.50, 'financeiro_direcao' => 'a_receber', 'financeiro_status' => 'em_aberto']);
        $this->doc(['valor_contrato' => 300, 'financeiro_direcao' => 'a_pagar', 'financeiro_status' => 'em_aberto']);
        $this->doc([
            'valor_contrato' => 800, 'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'concluido', 'financeiro_liquidado_em' => now()->toDateString(),
        ]);
        // Liquidado em ciclo anterior: nao entra em liquidado_no_ciclo.
        $this->doc([
            'valor_contrato' => 9999, 'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'concluido', 'financeiro_liquidado_em' => now()->subMonths(2)->toDateString(),
        ]);

        $f = $this->financeiro($this->usuario());

        $this->assertSame('1500.50', $f['a_receber_em_aberto']['total']);
        $this->assertSame(2, $f['a_receber_em_aberto']['documentos']);
        $this->assertSame('300.00', $f['a_pagar_em_aberto']['total']);
        $this->assertSame('800.00', $f['liquidado_no_ciclo']['total']);
    }

    public function test_criterio_10_vencido_tambem_conta_em_a_receber(): void
    {
        // Sao recortes, nao categorias exclusivas. A tela precisa deixar claro.
        $this->doc([
            'valor_contrato' => 700, 'financeiro_direcao' => 'a_receber',
            'financeiro_status' => 'em_aberto', 'data_vencimento' => now()->subDays(5)->toDateString(),
        ]);

        $f = $this->financeiro($this->usuario());

        $this->assertSame('700.00', $f['vencido_sem_baixa']['total']);
        $this->assertSame('700.00', $f['a_receber_em_aberto']['total']);
    }

    public function test_criterio_9_valor_em_pasta_sigilosa_nao_entra_na_soma_de_quem_nao_alcanca(): void
    {
        // Uma soma que vaza valor de pasta sigilosa e o mesmo vazamento do
        // titulo, em forma de numero.
        $sigilosa = Pasta::forceCreate([
            'empresa_id' => $this->empresa->id, 'nome' => 'Sigilosa', 'sigilosa' => true,
        ]);

        $this->doc(['valor_contrato' => 100, 'financeiro_direcao' => 'a_receber', 'financeiro_status' => 'em_aberto']);
        $this->doc([
            'valor_contrato' => 50000, 'pasta_id' => $sigilosa->id,
            'financeiro_direcao' => 'a_receber', 'financeiro_status' => 'em_aberto',
        ]);

        $semAcesso = $this->usuario();
        $comAcesso = $this->usuario();
        PastaAcesso::forceCreate(['pasta_id' => $sigilosa->id, 'user_id' => $comAcesso->id]);

        $this->assertSame('100.00', $this->financeiro($semAcesso)['a_receber_em_aberto']['total']);
        $this->assertSame('50100.00', $this->financeiro($comAcesso)['a_receber_em_aberto']['total']);
        $this->assertSame('50100.00', $this->financeiro($this->usuario(owner: true))['a_receber_em_aberto']['total']);
    }

    public function test_documento_com_direcao_e_valor_nulo_conta_como_zero(): void
    {
        // Direcao sem valor e cadastro pela metade, nao erro: conta o
        // documento, soma zero.
        $this->doc(['financeiro_direcao' => 'a_receber', 'financeiro_status' => 'em_aberto']);

        $f = $this->financeiro($this->usuario());

        $this->assertSame('0.00', $f['a_receber_em_aberto']['total']);
        $this->assertSame(1, $f['a_receber_em_aberto']['documentos']);
    }
}
