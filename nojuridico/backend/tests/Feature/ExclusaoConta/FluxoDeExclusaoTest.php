<?php

namespace Tests\Feature\ExclusaoConta;

use App\Mail\ExclusaoContaAvisoOwnerMail;
use App\Mail\ExclusaoContaCodigoMail;
use App\Mail\ExclusaoContaConcluidaMail;
use App\Models\ConfiguracaoSaas;
use App\Models\Empresa;
use App\Models\ExclusaoConta;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\AnonimizacaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FluxoDeExclusaoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        ConfiguracaoSaas::getConfig()->forceFill([
            'nome_sistema' => 'NoJurídico',
            'mail_host' => 'smtp.teste.invalid',
            'mail_port' => 587,
            'mail_from_address' => 'nao-responda@teste.invalid',
            'mail_from_name' => 'NoJurídico',
        ])->save();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Fluxo', 'cnpj' => '62.000.000/0001-00',
            'email' => 'fluxo@exemplo.test', 'ativo' => true,
        ]);

        $this->user = User::factory()->create([
            'name' => 'Beltrano', 'email' => 'beltrano@exemplo.test',
            'tipo' => 'empresa', 'password' => 'senha-certa-123',
        ]);
        UserEmpresa::forceCreate([
            'user_id' => $this->user->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => false, 'grupo_id' => null, 'ativo' => true,
        ]);

        $this->owner = User::factory()->create([
            'name' => 'Dona da Empresa', 'email' => 'dona@exemplo.test', 'tipo' => 'empresa',
        ]);
        UserEmpresa::forceCreate([
            'user_id' => $this->owner->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);
    }

    /** Devolve o codigo em claro capturando o e-mail enviado. */
    private function solicitarE(User $user, array $payload = ['senha' => 'senha-certa-123']): string
    {
        Sanctum::actingAs($user);
        $this->postJson('/api/conta/exclusao/solicitar', $payload)->assertOk();

        $codigo = null;
        Mail::assertSent(ExclusaoContaCodigoMail::class, function ($mail) use (&$codigo) {
            $codigo = $mail->codigo;

            return true;
        });

        return $codigo;
    }

    public function test_criterio_9_sem_a_senha_correta_e_recusado(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/conta/exclusao/solicitar', ['senha' => 'errada'])
            ->assertStatus(422);

        Mail::assertNotSent(ExclusaoContaCodigoMail::class);
    }

    public function test_criterio_9_sem_o_codigo_a_conta_continua_intacta(): void
    {
        $this->solicitarE($this->user);

        $this->postJson('/api/conta/exclusao/confirmar', ['codigo' => '000000'])
            ->assertStatus(422);

        $this->assertSame('Beltrano', $this->user->fresh()->name);
    }

    public function test_criterio_10_conta_google_sem_senha_exclui_so_com_o_codigo(): void
    {
        $google = User::factory()->create([
            'name' => 'Via Google', 'email' => 'google@exemplo.test',
            'tipo' => 'empresa', 'password' => null, 'google_id' => 'g-1',
        ]);
        UserEmpresa::forceCreate([
            'user_id' => $google->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => false, 'grupo_id' => null, 'ativo' => true,
        ]);

        $codigo = $this->solicitarE($google, []);

        $this->postJson('/api/conta/exclusao/confirmar', ['codigo' => $codigo])->assertOk();

        $this->assertNotNull($google->fresh()->anonimizado_em);
    }

    public function test_criterio_3_apos_excluir_a_senha_antiga_nao_loga_mais(): void
    {
        $codigo = $this->solicitarE($this->user);
        $this->postJson('/api/conta/exclusao/confirmar', ['codigo' => $codigo])->assertOk();

        $this->postJson('/api/login', [
            'email' => 'beltrano@exemplo.test', 'password' => 'senha-certa-123',
        ])->assertStatus(422);

        $this->assertFalse(Hash::check('senha-certa-123', $this->user->fresh()->password));
    }

    public function test_criterio_12_o_responsavel_da_empresa_e_avisado(): void
    {
        $codigo = $this->solicitarE($this->user);
        $this->postJson('/api/conta/exclusao/confirmar', ['codigo' => $codigo])->assertOk();

        Mail::assertSent(ExclusaoContaAvisoOwnerMail::class, function ($mail) {
            return $mail->hasTo('dona@exemplo.test') && $mail->nomeUsuario === 'Beltrano';
        });
    }

    public function test_o_titular_recebe_a_confirmacao_no_endereco_original(): void
    {
        $codigo = $this->solicitarE($this->user);
        $this->postJson('/api/conta/exclusao/confirmar', ['codigo' => $codigo])->assertOk();

        Mail::assertSent(ExclusaoContaConcluidaMail::class, fn ($mail) => $mail->hasTo('beltrano@exemplo.test'));
    }

    public function test_criterio_13_a_solicitacao_fica_registrada_como_executada(): void
    {
        $codigo = $this->solicitarE($this->user);
        $this->postJson('/api/conta/exclusao/confirmar', ['codigo' => $codigo])->assertOk();

        $registros = ExclusaoConta::where('user_id', $this->user->id)->get();

        $this->assertCount(1, $registros, 'o pedido pendente e consumido; sobra so o registro do que aconteceu');
        $this->assertNotNull($registros->first()->executado_em);
    }

    public function test_codigo_errado_cinco_vezes_queima_o_pedido(): void
    {
        $this->solicitarE($this->user);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/conta/exclusao/confirmar', ['codigo' => '000000'])->assertStatus(422);
        }

        $this->assertSame(0, ExclusaoConta::where('user_id', $this->user->id)->whereNull('executado_em')->count());
        $this->assertNull($this->user->fresh()->anonimizado_em);
    }

    public function test_codigo_de_um_usuario_nao_serve_para_outro(): void
    {
        $codigoDoOutro = $this->solicitarE($this->user);

        $vizinho = User::factory()->create(['tipo' => 'empresa', 'password' => 'outra-senha-123']);
        UserEmpresa::forceCreate([
            'user_id' => $vizinho->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => false, 'grupo_id' => null, 'ativo' => true,
        ]);

        Sanctum::actingAs($vizinho);
        $this->postJson('/api/conta/exclusao/solicitar', ['senha' => 'outra-senha-123'])->assertOk();

        $this->postJson('/api/conta/exclusao/confirmar', ['codigo' => $codigoDoOutro])
            ->assertStatus(422);

        $this->assertNull($vizinho->fresh()->anonimizado_em);
    }

    public function test_se_o_codigo_nao_sai_o_pedido_nao_fica(): void
    {
        // Sem SMTP nao ha como entregar o codigo. Responder "nao conseguimos
        // enviar" e deixar um pedido valido no banco descreveria errado o que
        // aconteceu.
        ConfiguracaoSaas::getConfig()->forceFill(['mail_host' => null, 'mail_from_address' => null])->save();

        Sanctum::actingAs($this->user);

        $this->postJson('/api/conta/exclusao/solicitar', ['senha' => 'senha-certa-123'])
            ->assertStatus(503);

        $this->assertSame(0, ExclusaoConta::where('user_id', $this->user->id)->count());
    }

    public function test_criterio_11_bloqueio_e_recusado_ja_na_solicitacao(): void
    {
        // Unico responsavel por empresa que ainda tem outros usuarios.
        Sanctum::actingAs($this->owner);

        $r = $this->postJson('/api/conta/exclusao/solicitar', ['senha' => 'qualquer']);

        $r->assertStatus(422);
        $this->assertStringContainsString('Transfira a titularidade', $r->json('message'));
        Mail::assertNotSent(ExclusaoContaCodigoMail::class);
    }

    public function test_criterio_14_a_situacao_informa_o_que_a_tela_precisa_dizer(): void
    {
        Sanctum::actingAs($this->owner);

        $this->getJson('/api/conta/exclusao/situacao')
            ->assertOk()
            ->assertJsonStructure(['tem_senha', 'motivo_de_bloqueio', 'minutos_expiracao_codigo']);
    }

    public function test_conta_bloqueada_por_tentativas_nao_inicia_a_exclusao(): void
    {
        $this->user->forceFill(['bloqueado_ate' => now()->addMinutes(15)])->save();

        Sanctum::actingAs($this->user);

        $this->postJson('/api/conta/exclusao/solicitar', ['senha' => 'senha-certa-123'])
            ->assertStatus(423);
    }

    public function test_anonimizado_nao_e_avisado_como_responsavel(): void
    {
        // Owner ja anonimizado nao tem endereco para onde escrever. Marcado a
        // mao: passar pelo servico esbarraria no bloqueio de unico responsavel,
        // que nao e o que este teste examina.
        $this->owner->forceFill([
            'name' => AnonimizacaoService::NOME_ANONIMO,
            'email' => 'removido+x' . AnonimizacaoService::EMAIL_DOMINIO,
            'anonimizado_em' => now(),
            'ativo' => false,
        ])->save();

        $codigo = $this->solicitarE($this->user);
        $this->postJson('/api/conta/exclusao/confirmar', ['codigo' => $codigo])->assertOk();

        Mail::assertNotSent(ExclusaoContaAvisoOwnerMail::class);
    }
}
