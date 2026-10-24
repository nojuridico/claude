<?php

namespace Tests\Feature\PastasSigilosas;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Notificacao;
use App\Models\Obrigacao;
use App\Models\Pasta;
use App\Models\PastaAcesso;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\NotificacaoSigiloService;
use App\Services\PastaAcessoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A notificação de obrigação repete o título do documento. Se o documento está
 * em pasta sigilosa, o sino e o digest passam a ser a porta dos fundos do
 * sigilo. Estes testes fecham essa porta.
 */
class AvisosRespeitamSigiloTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private Pasta $sigilosa;
    private Obrigacao $obrigacaoSigilosa;
    private Obrigacao $obrigacaoAberta;

    protected function setUp(): void
    {
        parent::setUp();
        PastaAcessoService::limparCache();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Avisos',
            'cnpj' => '50.000.000/0001-00',
            'email' => 'avisos@exemplo.test',
        ]);

        $aberta = Pasta::forceCreate([
            'empresa_id' => $this->empresa->id, 'nome' => 'Aberta', 'sigilosa' => false,
        ]);
        $this->sigilosa = Pasta::forceCreate([
            'empresa_id' => $this->empresa->id, 'nome' => 'Sigilosa', 'sigilosa' => true,
        ]);

        $docSigiloso = Documento::forceCreate([
            'empresa_id' => $this->empresa->id, 'titulo' => 'Acordo confidencial',
            'status' => 'rascunho', 'pasta_id' => $this->sigilosa->id,
        ]);
        $docAberto = Documento::forceCreate([
            'empresa_id' => $this->empresa->id, 'titulo' => 'Contrato comum',
            'status' => 'rascunho', 'pasta_id' => $aberta->id,
        ]);

        $this->obrigacaoSigilosa = Obrigacao::forceCreate([
            'empresa_id' => $this->empresa->id, 'documento_id' => $docSigiloso->id,
            'descricao' => 'Renovar acordo confidencial', 'data_validade' => now()->addDays(5),
        ]);
        $this->obrigacaoAberta = Obrigacao::forceCreate([
            'empresa_id' => $this->empresa->id, 'documento_id' => $docAberto->id,
            'descricao' => 'Renovar contrato comum', 'data_validade' => now()->addDays(5),
        ]);

        $notificar = fn (Obrigacao $o, string $titulo) => Notificacao::forceCreate([
            'empresa_id' => $this->empresa->id,
            'obrigacao_id' => $o->id,
            'admin' => false,
            'tipo' => 'obrigacao_vencendo',
            'titulo' => $titulo,
            'mensagem' => $o->descricao,
            'lida' => false,
        ]);

        $notificar($this->obrigacaoSigilosa, 'Vence em 5 dias — Acordo confidencial');
        $notificar($this->obrigacaoAberta, 'Vence em 5 dias — Contrato comum');
    }

    private function usuario(bool $owner = false): User
    {
        $grupoId = null;

        if (!$owner) {
            $grupo = Grupo::forceCreate([
                'nome' => 'Recebe avisos ' . uniqid(), 'empresa_id' => $this->empresa->id, 'ativo' => true,
            ]);
            foreach (['arquivos.visualizar', 'notificacoes.receber'] as $h) {
                $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $h])->id);
            }
            $grupoId = $grupo->id;
        }

        $u = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $u->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => $owner, 'grupo_id' => $grupoId, 'ativo' => true,
        ]);

        return $u;
    }

    private function sino(User $user): array
    {
        Sanctum::actingAs($user);
        PastaAcessoService::limparCache();

        $r = $this->getJson('/api/empresa/notificacoes', ['X-Empresa-Id' => (string) $this->empresa->id]);
        $r->assertOk();

        return collect($r->json())->pluck('titulo')->filter()->values()->all();
    }

    public function test_sino_esconde_notificacao_de_documento_sigiloso(): void
    {
        $titulos = $this->sino($this->usuario());

        $this->assertContains('Vence em 5 dias — Contrato comum', $titulos);
        $this->assertNotContains('Vence em 5 dias — Acordo confidencial', $titulos);
    }

    public function test_liberado_na_pasta_ve_a_notificacao(): void
    {
        $user = $this->usuario();
        PastaAcesso::forceCreate(['pasta_id' => $this->sigilosa->id, 'user_id' => $user->id]);

        $this->assertContains('Vence em 5 dias — Acordo confidencial', $this->sino($user));
    }

    public function test_owner_ve_tudo(): void
    {
        $this->assertContains('Vence em 5 dias — Acordo confidencial', $this->sino($this->usuario(true)));
    }

    public function test_notificacao_escondida_nao_pode_ser_marcada_como_lida(): void
    {
        $user = $this->usuario();
        Sanctum::actingAs($user);
        PastaAcessoService::limparCache();

        $id = Notificacao::where('obrigacao_id', $this->obrigacaoSigilosa->id)->value('id');

        // 404, nao 403: confirmar a existencia ja seria vazar.
        $this->putJson("/api/empresa/notificacoes/{$id}/lida", [], ['X-Empresa-Id' => (string) $this->empresa->id])
            ->assertStatus(404);
    }

    public function test_marcar_todas_como_lidas_nao_toca_na_escondida(): void
    {
        $user = $this->usuario();
        Sanctum::actingAs($user);
        PastaAcessoService::limparCache();

        $this->putJson('/api/empresa/notificacoes/marcar-todas-lidas', [], ['X-Empresa-Id' => (string) $this->empresa->id])
            ->assertOk();

        $this->assertDatabaseHas('notificacoes', [
            'obrigacao_id' => $this->obrigacaoSigilosa->id, 'lida' => false,
        ]);
        $this->assertDatabaseHas('notificacoes', [
            'obrigacao_id' => $this->obrigacaoAberta->id, 'lida' => true,
        ]);
    }

    public function test_excluir_todas_nao_apaga_a_escondida(): void
    {
        $user = $this->usuario();
        Sanctum::actingAs($user);
        PastaAcessoService::limparCache();

        $this->deleteJson('/api/empresa/notificacoes/limpar', [], ['X-Empresa-Id' => (string) $this->empresa->id])
            ->assertOk();

        $this->assertDatabaseHas('notificacoes', ['obrigacao_id' => $this->obrigacaoSigilosa->id]);
        $this->assertDatabaseMissing('notificacoes', ['obrigacao_id' => $this->obrigacaoAberta->id]);
    }

    public function test_notificacao_sem_obrigacao_nunca_e_filtrada(): void
    {
        $solta = Notificacao::forceCreate([
            'empresa_id' => $this->empresa->id, 'admin' => false,
            'tipo' => 'ticket_resposta_admin', 'titulo' => 'Resposta no chamado',
            'mensagem' => 'x', 'lida' => false,
        ]);

        $user = $this->usuario();
        PastaAcessoService::limparCache();

        $restantes = NotificacaoSigiloService::filtrarPara(
            Notificacao::whereIn('id', [$solta->id])->get(),
            $user,
            $this->empresa->id
        );

        $this->assertCount(1, $restantes);
    }
}
