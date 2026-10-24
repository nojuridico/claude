<?php

namespace Tests\Feature\Ia;

use App\Models\Empresa;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Venda de pacote avulso de credito de IA desativada por padrao desde
 * 20/09 (config/ia.php -> `venda_pacote_ativa`): decisao de produto
 * enquanto o webhook novo (`/api/webhooks/stripe/ia`) nao esta cadastrado
 * no painel do Stripe -- ver docs/DEPLOY.md. Sem essa recusa, o cliente
 * paga o pacote e nao recebe credito, sem erro visivel.
 *
 * O comportamento do fluxo de compra em SI (Stripe, catalogo, permissao,
 * webhook) continua coberto por PacoteCreditoTest, que religa o
 * interruptor no seu setUp -- este arquivo cobre so o interruptor.
 */
class VendaPacoteDesativadaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Venda Pacote', 'cnpj' => '93.000.000/0001-00',
            'email' => 'vendapacote@exemplo.test', 'ativo' => true,
        ]);

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);
        Sanctum::actingAs($user);
    }

    private function h(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    public function test_config_default_e_venda_desativada(): void
    {
        $this->assertFalse(config('ia.venda_pacote_ativa'));
    }

    public function test_comprar_com_venda_desativada_devolve_503_sem_chamar_stripe(): void
    {
        // Nao ha AiConfig/StripeService configurado neste teste: se o
        // controller tentasse mesmo assim contatar o Stripe, a chamada
        // quebraria com RuntimeException("Stripe nao configurado.") em vez
        // de devolver a resposta JSON abaixo -- e o que prova que a recusa
        // acontece ANTES de qualquer contato com o Stripe.
        $this->postJson('/api/empresa/ia/pacotes/p50/comprar', [], $this->h())
            ->assertStatus(503)
            ->assertJsonPath('codigo', 'venda_de_pacote_desativada')
            ->assertJsonPath('message', 'A compra de pacotes de créditos está temporariamente indisponível.');
    }

    public function test_comprar_pacote_inexistente_tambem_devolve_503_pela_venda_desativada(): void
    {
        // A recusa e incondicional: nem chega a validar se o pacote existe
        // no catalogo (contraste com o teste abaixo, com a venda ligada).
        $this->postJson('/api/empresa/ia/pacotes/pacote_fantasma/comprar', [], $this->h())
            ->assertStatus(503)
            ->assertJsonPath('codigo', 'venda_de_pacote_desativada');
    }

    public function test_index_informa_venda_desativada(): void
    {
        $this->getJson('/api/empresa/ia/pacotes', $this->h())
            ->assertOk()
            ->assertJsonPath('venda_ativa', false)
            // O catalogo continua visivel (preco/creditos), so a compra que
            // fica bloqueada -- o front usa isso pra montar a tela sem
            // precisar tentar comprar so pra descobrir que esta desligado.
            ->assertJsonPath('pacotes.p50.creditos', 50);
    }

    public function test_venda_ativada_por_config_volta_ao_comportamento_antigo(): void
    {
        config(['ia.venda_pacote_ativa' => true]);

        $this->getJson('/api/empresa/ia/pacotes', $this->h())
            ->assertOk()
            ->assertJsonPath('venda_ativa', true);

        // Com a venda ligada, "pacote inexistente" volta a virar 404 (a
        // validacao de catalogo de sempre) em vez do 503 do interruptor --
        // prova que o resto do fluxo de compra nao foi tocado.
        $this->postJson('/api/empresa/ia/pacotes/pacote_fantasma/comprar', [], $this->h())
            ->assertStatus(404);
    }
}
