<?php

namespace Tests\Feature\ExclusaoConta;

use App\Mail\DigestDiarioMail;
use App\Mail\ObrigacaoCadastradaMail;
use App\Models\ConfiguracaoSaas;
use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Notificacao;
use App\Models\Obrigacao;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\AnonimizacaoService;
use App\Services\ObrigacaoEmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Criterios 15 e 16: a linha anonimizada continua no banco, entao ela precisa
 * sumir de todo lugar que escolhe destinatario ou oferece usuario para selecao
 * — sem quebrar as telas que a listam.
 */
class AnonimizadoNaoReaparecerTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $anonimo;
    private User $ativo;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        ConfiguracaoSaas::getConfig()->forceFill([
            'nome_sistema' => 'NoJurídico',
            'mail_host' => 'smtp.teste.invalid', 'mail_port' => 587,
            'mail_from_address' => 'nao-responda@teste.invalid', 'mail_from_name' => 'NoJurídico',
        ])->save();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Reaparecer', 'cnpj' => '63.000.000/0001-00',
            'email' => 'reaparecer@exemplo.test', 'ativo' => true,
        ]);

        $grupo = Grupo::forceCreate([
            'nome' => 'Recebe tudo', 'empresa_id' => $this->empresa->id, 'ativo' => true,
        ]);
        foreach (['notificacoes.receber', 'obrigacoes.receber_aviso', 'usuarios.visualizar'] as $h) {
            $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $h])->id);
        }

        $criar = function (string $nome, string $email) use ($grupo) {
            $u = User::factory()->create(['name' => $nome, 'email' => $email, 'tipo' => 'empresa']);
            UserEmpresa::forceCreate([
                'user_id' => $u->id, 'empresa_id' => $this->empresa->id,
                'is_owner' => false, 'grupo_id' => $grupo->id, 'ativo' => true,
            ]);

            return $u;
        };

        // Owner, para o bloqueio de unico responsavel nao entrar em cena.
        $dono = User::factory()->create(['tipo' => 'empresa', 'email' => 'dono2@exemplo.test']);
        UserEmpresa::forceCreate([
            'user_id' => $dono->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);

        $this->ativo = $criar('Continua Aqui', 'continua@exemplo.test');
        $this->anonimo = $criar('Saiu Fora', 'saiu@exemplo.test');

        AnonimizacaoService::anonimizar($this->anonimo);
        $this->anonimo->refresh();
    }

    public function test_criterio_16_nao_recebe_o_digest_diario(): void
    {
        Notificacao::forceCreate([
            'empresa_id' => $this->empresa->id, 'admin' => false,
            'tipo' => 'ticket_resposta_admin', 'titulo' => 'x', 'mensagem' => 'y',
            'lida' => false, 'email_enviado' => false,
        ]);

        $this->artisan('notificacoes:enviar-digest-diario')->assertExitCode(0);

        Mail::assertSent(DigestDiarioMail::class, fn ($m) => $m->hasTo('continua@exemplo.test'));

        foreach (Mail::sent(DigestDiarioMail::class) as $enviado) {
            foreach ($enviado->to as $destinatario) {
                $this->assertStringNotContainsString(
                    AnonimizacaoService::EMAIL_DOMINIO,
                    $destinatario['address'],
                    'digest foi para um endereco anonimizado'
                );
            }
        }
    }

    public function test_criterio_16_nao_recebe_aviso_de_obrigacao(): void
    {
        $doc = Documento::forceCreate([
            'empresa_id' => $this->empresa->id, 'titulo' => 'Doc', 'status' => 'rascunho',
        ]);
        $obrigacao = Obrigacao::forceCreate([
            'empresa_id' => $this->empresa->id, 'documento_id' => $doc->id,
            'descricao' => 'Renovar', 'data_validade' => now()->addDays(10),
        ]);

        ObrigacaoEmailService::enviarCadastroDocumento($obrigacao);

        $enviados = [];
        Mail::assertSent(ObrigacaoCadastradaMail::class, function ($m) use (&$enviados) {
            foreach ($m->to as $t) {
                $enviados[] = $t['address'];
            }

            return true;
        });

        $this->assertContains('continua@exemplo.test', $enviados);

        foreach ($enviados as $endereco) {
            $this->assertStringNotContainsString(AnonimizacaoService::EMAIL_DOMINIO, $endereco);
        }
    }

    public function test_criterio_15_a_listagem_de_usuarios_da_empresa_nao_quebra(): void
    {
        Sanctum::actingAs($this->ativo);

        $r = $this->getJson('/api/empresa/usuarios?empresa_id=' . $this->empresa->id, [
            'X-Empresa-Id' => (string) $this->empresa->id,
        ]);
        $r->assertOk();

        $linhas = collect($r->json('usuarios') ?? $r->json('data') ?? $r->json());
        $anonima = $linhas->firstWhere('user_id', $this->anonimo->id);

        $this->assertNotNull($anonima, 'a linha continua listada — some-la esconderia o vinculo historico');
        $this->assertTrue($anonima['anonimizado'], 'a linha precisa vir marcada, senao parece cadastro corrompido');
        $this->assertSame(AnonimizacaoService::NOME_ANONIMO, $anonima['name']);
    }

    public function test_criterio_15_o_admin_pode_filtrar_contas_anonimizadas(): void
    {
        $admin = User::factory()->create(['tipo' => 'admin', 'email' => 'admin@exemplo.test', 'ativo' => true]);
        Sanctum::actingAs($admin);

        $so = collect($this->getJson('/api/admin/usuarios?anonimizado=1')->assertOk()->json('data'));
        $this->assertTrue($so->every(fn ($u) => $u['anonimizado'] === true));
        $this->assertContains($this->anonimo->id, $so->pluck('id')->all());

        $sem = collect($this->getJson('/api/admin/usuarios?anonimizado=0')->assertOk()->json('data'));
        $this->assertNotContains($this->anonimo->id, $sem->pluck('id')->all());
        $this->assertContains($this->ativo->id, $sem->pluck('id')->all());
    }
}
