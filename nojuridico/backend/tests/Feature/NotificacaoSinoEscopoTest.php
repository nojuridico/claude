<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Notificacao;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\PastaAcessoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * O sino da empresa listava TODAS as notificacoes da empresa, sem olhar o
 * `user_id`. Notificacao enderecada a uma pessoa (resposta de chamado, aviso
 * de obrigacao societaria) aparecia para todo mundo da empresa — e as acoes de
 * marcar lida / excluir operavam sobre a notificacao alheia.
 *
 * O escopo correto: notificacoes da empresa onde `user_id` e o do usuario
 * autenticado OU `user_id` e null (aviso de empresa, sem destinatario).
 *
 * Escolha documentada para as acoes em massa: "marcar todas" / "limpar" agem
 * sobre o que o usuario VE — as dele e as de empresa. A notificacao de empresa
 * e uma linha unica compartilhada (nao ha estado de leitura por usuario no
 * schema), entao continua valendo o comportamento de hoje para ela; o que muda
 * e so parar de tocar na notificacao enderecada a outra pessoa.
 */
class NotificacaoSinoEscopoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $userA;
    private User $userB;

    protected function setUp(): void
    {
        parent::setUp();
        PastaAcessoService::limparCache();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Sino',
            'cnpj' => '51.000.000/0001-00',
            'email' => 'sino@exemplo.test',
        ]);

        $this->userA = $this->usuario();
        $this->userB = $this->usuario();
    }

    private function usuario(): User
    {
        $grupo = Grupo::forceCreate([
            'nome' => 'Recebe avisos ' . uniqid(), 'empresa_id' => $this->empresa->id, 'ativo' => true,
        ]);
        foreach (['arquivos.visualizar', 'notificacoes.receber'] as $h) {
            $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $h])->id);
        }

        $u = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $u->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => false, 'grupo_id' => $grupo->id, 'ativo' => true,
        ]);

        return $u;
    }

    private function notificacao(?User $destinatario, string $titulo): Notificacao
    {
        return Notificacao::forceCreate([
            'user_id' => $destinatario?->id,
            'empresa_id' => $this->empresa->id,
            'admin' => false,
            'tipo' => 'ticket_resposta_admin',
            'titulo' => $titulo,
            'mensagem' => 'x',
            'lida' => false,
        ]);
    }

    /** @return array<int,string> */
    private function sino(User $user): array
    {
        Sanctum::actingAs($user);
        PastaAcessoService::limparCache();

        $r = $this->getJson('/api/empresa/notificacoes', ['X-Empresa-Id' => (string) $this->empresa->id]);
        $r->assertOk();

        return collect($r->json())->pluck('titulo')->filter()->values()->all();
    }

    private function headers(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    public function test_usuario_nao_ve_notificacao_enderecada_a_outro(): void
    {
        $this->notificacao($this->userB, 'Para o B');

        $this->assertNotContains('Para o B', $this->sino($this->userA));
        $this->assertContains('Para o B', $this->sino($this->userB));
    }

    public function test_ambos_veem_notificacao_de_empresa(): void
    {
        $this->notificacao(null, 'Aviso da empresa');

        $this->assertContains('Aviso da empresa', $this->sino($this->userA));
        $this->assertContains('Aviso da empresa', $this->sino($this->userB));
    }

    public function test_sino_traz_as_proprias_e_as_de_empresa_e_a_contagem_bate(): void
    {
        $this->notificacao($this->userA, 'Para o A');
        $this->notificacao($this->userB, 'Para o B');
        $this->notificacao(null, 'Aviso da empresa');

        $titulos = $this->sino($this->userA);

        $this->assertCount(2, $titulos);
        $this->assertContains('Para o A', $titulos);
        $this->assertContains('Aviso da empresa', $titulos);
        $this->assertNotContains('Para o B', $titulos);
    }

    public function test_nao_pode_marcar_lida_notificacao_de_outro(): void
    {
        $deB = $this->notificacao($this->userB, 'Para o B');

        Sanctum::actingAs($this->userA);
        PastaAcessoService::limparCache();

        $this->putJson("/api/empresa/notificacoes/{$deB->id}/lida", [], $this->headers())
            ->assertStatus(404);

        $this->assertDatabaseHas('notificacoes', ['id' => $deB->id, 'lida' => false]);
    }

    public function test_nao_pode_excluir_notificacao_de_outro(): void
    {
        $deB = $this->notificacao($this->userB, 'Para o B');

        Sanctum::actingAs($this->userA);
        PastaAcessoService::limparCache();

        $this->deleteJson("/api/empresa/notificacoes/{$deB->id}", [], $this->headers())
            ->assertStatus(404);

        $this->assertDatabaseHas('notificacoes', ['id' => $deB->id]);
    }

    public function test_marcar_e_excluir_a_propria_continua_funcionando(): void
    {
        $deA = $this->notificacao($this->userA, 'Para o A');
        $daEmpresa = $this->notificacao(null, 'Aviso da empresa');

        Sanctum::actingAs($this->userA);
        PastaAcessoService::limparCache();

        $this->putJson("/api/empresa/notificacoes/{$deA->id}/lida", [], $this->headers())->assertOk();
        $this->assertDatabaseHas('notificacoes', ['id' => $deA->id, 'lida' => true]);

        $this->deleteJson("/api/empresa/notificacoes/{$daEmpresa->id}", [], $this->headers())->assertOk();
        $this->assertDatabaseMissing('notificacoes', ['id' => $daEmpresa->id]);
    }

    public function test_marcar_todas_lidas_nao_toca_na_de_outro_usuario(): void
    {
        $deA = $this->notificacao($this->userA, 'Para o A');
        $deB = $this->notificacao($this->userB, 'Para o B');
        $daEmpresa = $this->notificacao(null, 'Aviso da empresa');

        Sanctum::actingAs($this->userA);
        PastaAcessoService::limparCache();

        $this->putJson('/api/empresa/notificacoes/marcar-todas-lidas', [], $this->headers())->assertOk();

        $this->assertDatabaseHas('notificacoes', ['id' => $deA->id, 'lida' => true]);
        $this->assertDatabaseHas('notificacoes', ['id' => $deB->id, 'lida' => false]);
        // Escolha documentada: a de empresa e uma linha so, entao "marcar todas"
        // do A a marca — como ja acontecia antes da correcao.
        $this->assertDatabaseHas('notificacoes', ['id' => $daEmpresa->id, 'lida' => true]);
    }

    public function test_excluir_todas_nao_apaga_a_de_outro_usuario(): void
    {
        $deA = $this->notificacao($this->userA, 'Para o A');
        $deB = $this->notificacao($this->userB, 'Para o B');
        $daEmpresa = $this->notificacao(null, 'Aviso da empresa');

        Sanctum::actingAs($this->userA);
        PastaAcessoService::limparCache();

        $r = $this->deleteJson('/api/empresa/notificacoes/limpar', [], $this->headers());
        $r->assertOk();
        $this->assertSame(2, $r->json('excluidas'));

        $this->assertDatabaseMissing('notificacoes', ['id' => $deA->id]);
        $this->assertDatabaseMissing('notificacoes', ['id' => $daEmpresa->id]);
        $this->assertDatabaseHas('notificacoes', ['id' => $deB->id]);
    }

    public function test_excluir_todas_apenas_lidas_respeita_o_escopo(): void
    {
        $deA = $this->notificacao($this->userA, 'Para o A');
        $deA->update(['lida' => true]);
        $deB = $this->notificacao($this->userB, 'Para o B');
        $deB->update(['lida' => true]);
        $daEmpresa = $this->notificacao(null, 'Aviso da empresa');

        Sanctum::actingAs($this->userA);
        PastaAcessoService::limparCache();

        $this->deleteJson('/api/empresa/notificacoes/limpar?apenas_lidas=true', [], $this->headers())
            ->assertOk();

        $this->assertDatabaseMissing('notificacoes', ['id' => $deA->id]);
        $this->assertDatabaseHas('notificacoes', ['id' => $deB->id]);
        $this->assertDatabaseHas('notificacoes', ['id' => $daEmpresa->id]);
    }
}
