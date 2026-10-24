<?php

namespace Tests\Feature\ExclusaoConta;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Modelo;
use App\Models\Notificacao;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\AnonimizacaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A fase 1 e testada isolada, antes de existir rota que a acione: a operacao e
 * irreversivel pela aplicacao, entao errar aqui so se desfaz por restore de
 * backup — que traria junto tudo o que aconteceu depois.
 */
class AnonimizacaoServiceTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa LGPD',
            'cnpj' => '60.000.000/0001-00',
            'email' => 'lgpd@exemplo.test',
            'ativo' => true,
        ]);

        $this->user = User::factory()->create([
            'name' => 'Fulano de Tal',
            'email' => 'fulano@exemplo.test',
            'tipo' => 'empresa',
            'google_id' => 'google-123',
            'avatar' => 'https://exemplo.test/avatar.png',
            'email_verified_at' => now(),
        ]);

        UserEmpresa::forceCreate([
            'user_id' => $this->user->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => false, 'grupo_id' => null, 'ativo' => true,
        ]);

        // Outro responsavel, senao o bloqueio de unico owner entra em cena.
        $outro = User::factory()->create(['tipo' => 'empresa', 'email' => 'dono@exemplo.test']);
        UserEmpresa::forceCreate([
            'user_id' => $outro->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);
    }

    // ---------- Anonimização ----------

    public function test_criterio_1_a_linha_continua_existindo_anonimizada(): void
    {
        AnonimizacaoService::anonimizar($this->user);

        $this->user->refresh();

        $this->assertSame(AnonimizacaoService::NOME_ANONIMO, $this->user->name);
        $this->assertStringEndsWith(AnonimizacaoService::EMAIL_DOMINIO, $this->user->email);
        $this->assertNotNull($this->user->anonimizado_em);
        $this->assertFalse((bool) $this->user->ativo);
        $this->assertNull($this->user->google_id);
        $this->assertNull($this->user->avatar);
        $this->assertNull($this->user->email_verified_at);
    }

    public function test_criterio_2_o_email_original_some_do_banco(): void
    {
        AnonimizacaoService::anonimizar($this->user);

        $encontrado = [];

        foreach (DB::select('SHOW TABLES') as $linha) {
            $tabela = array_values((array) $linha)[0];

            foreach (DB::select("SHOW COLUMNS FROM `{$tabela}`") as $coluna) {
                if (!preg_match('/char|text/i', $coluna->Type)) {
                    continue;
                }

                $n = DB::table($tabela)->where($coluna->Field, 'like', '%fulano@exemplo.test%')->count();

                if ($n > 0) {
                    $encontrado[] = "{$tabela}.{$coluna->Field} ({$n})";
                }
            }
        }

        $this->assertSame([], $encontrado, 'E-mail original ainda presente em: ' . implode(', ', $encontrado));
    }

    public function test_criterio_4_o_email_original_fica_livre_para_novo_cadastro(): void
    {
        AnonimizacaoService::anonimizar($this->user);

        $novo = User::factory()->create(['email' => 'fulano@exemplo.test', 'tipo' => 'empresa']);

        $this->assertNotSame($this->user->id, $novo->id);
    }

    public function test_dois_usuarios_anonimizados_nao_colidem_no_email_unique(): void
    {
        $segundo = User::factory()->create(['email' => 'sicrano@exemplo.test', 'tipo' => 'empresa']);
        UserEmpresa::forceCreate([
            'user_id' => $segundo->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => false, 'grupo_id' => null, 'ativo' => true,
        ]);

        AnonimizacaoService::anonimizar($this->user);
        AnonimizacaoService::anonimizar($segundo);

        $this->assertNotSame($this->user->fresh()->email, $segundo->fresh()->email);
    }

    // ---------- Preservação ----------

    public function test_criterio_5_documentos_e_modelos_continuam_com_autoria_na_linha_anonima(): void
    {
        $doc = Documento::forceCreate([
            'empresa_id' => $this->empresa->id, 'titulo' => 'Contrato do Fulano',
            'status' => 'rascunho', 'created_by' => $this->user->id,
        ]);
        $modelo = Modelo::forceCreate([
            'empresa_id' => $this->empresa->id, 'nome' => 'Modelo do Fulano',
            'arquivo_docx' => 'modelos/x.docx', 'ativo' => true, 'created_by' => $this->user->id,
        ]);

        AnonimizacaoService::anonimizar($this->user);

        $this->assertDatabaseHas('documentos', ['id' => $doc->id, 'created_by' => $this->user->id]);
        $this->assertDatabaseHas('modelos', ['id' => $modelo->id, 'created_by' => $this->user->id]);
    }

    public function test_criterio_6_horas_e_tickets_continuam_existindo(): void
    {
        // O motivo de anonimizar em vez de apagar: `timesheet_entries` e
        // `demandas` sao ON DELETE CASCADE, entao um delete real levaria junto
        // horas faturaveis da empresa.
        $demandaId = DB::table('demandas')->insertGetId([
            'usuario_id' => $this->user->id, 'empresa_id' => $this->empresa->id,
            'titulo' => 'Demanda do Fulano', 'status' => 'concluida', 'prioridade' => 'media',
            'tempo_total_segundos' => 7200, 'valor_hora' => 150,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $lancamentoId = DB::table('timesheet_entries')->insertGetId([
            'demanda_id' => $demandaId, 'usuario_id' => $this->user->id,
            'inicio' => now()->subHours(2), 'fim' => now(), 'duracao_segundos' => 7200,
            'fechado' => true, 'manual' => false, 'valor_hora_usado' => 150,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $setorId = DB::table('setores')->insertGetId([
            'nome' => 'Suporte', 'ativo' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $ticketId = DB::table('tickets')->insertGetId([
            'empresa_id' => $this->empresa->id, 'user_id' => $this->user->id, 'setor_id' => $setorId,
            'titulo' => 'Chamado do Fulano', 'descricao' => 'x',
            'status' => 'fechado', 'prioridade' => 'media', 'tipo' => 'duvida',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        AnonimizacaoService::anonimizar($this->user);

        $this->assertDatabaseHas('demandas', ['id' => $demandaId, 'usuario_id' => $this->user->id]);
        $this->assertDatabaseHas('timesheet_entries', [
            'id' => $lancamentoId, 'usuario_id' => $this->user->id, 'duracao_segundos' => 7200,
        ]);
        $this->assertDatabaseHas('tickets', ['id' => $ticketId, 'user_id' => $this->user->id]);
    }

    public function test_criterio_7_activity_logs_ficam_sem_ip_e_user_agent(): void
    {
        DB::table('activity_logs')->insert([
            'acao' => 'documento.criado', 'entidade' => 'documento', 'entidade_id' => 1,
            'user_id' => $this->user->id, 'empresa_id' => $this->empresa->id,
            'ip_address' => '203.0.113.7', 'user_agent' => 'Mozilla/5.0',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        AnonimizacaoService::anonimizar($this->user);

        $log = DB::table('activity_logs')->where('user_id', $this->user->id)->first();

        $this->assertNotNull($log, 'a acao e a data precisam continuar');
        $this->assertSame('documento.criado', $log->acao);
        $this->assertNull($log->ip_address);
        $this->assertNull($log->user_agent);
    }

    public function test_criterio_8_notificacoes_e_verificacoes_do_titular_sao_apagadas(): void
    {
        Notificacao::forceCreate([
            'user_id' => $this->user->id, 'empresa_id' => $this->empresa->id,
            'admin' => false, 'tipo' => 'ticket_resposta_admin',
            'titulo' => 'x', 'mensagem' => 'y', 'lida' => false,
        ]);
        DB::table('email_verificacoes')->insert([
            'user_id' => $this->user->id, 'token' => str_repeat('a', 64), 'codigo' => '123456',
            'expira_em' => now()->addHour(), 'tentativas' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        AnonimizacaoService::anonimizar($this->user);

        $this->assertDatabaseMissing('notificacoes', ['user_id' => $this->user->id]);
        $this->assertDatabaseMissing('email_verificacoes', ['user_id' => $this->user->id]);
    }

    public function test_criterio_13_registra_a_solicitacao_com_executado_em(): void
    {
        AnonimizacaoService::anonimizar($this->user, '198.51.100.4');

        $registro = DB::table('exclusoes_conta')->where('user_id', $this->user->id)->first();

        $this->assertNotNull($registro);
        $this->assertNotNull($registro->executado_em);
        $this->assertSame('198.51.100.4', $registro->ip_address);
        $this->assertSame('autoatendimento', $registro->origem);
    }

    public function test_o_vinculo_com_a_empresa_fica_inativo_e_nao_some(): void
    {
        AnonimizacaoService::anonimizar($this->user);

        $this->assertDatabaseHas('user_empresas', [
            'user_id' => $this->user->id, 'empresa_id' => $this->empresa->id, 'ativo' => 0,
        ]);
    }

    public function test_tokens_sao_revogados(): void
    {
        $this->user->createToken('sessao');
        $this->assertSame(1, $this->user->tokens()->count());

        AnonimizacaoService::anonimizar($this->user);

        $this->assertSame(0, $this->user->fresh()->tokens()->count());
    }

    // ---------- Bloqueio ----------

    private function unicoOwnerDe(string $razao): array
    {
        $empresa = Empresa::forceCreate([
            'razao_social' => $razao, 'cnpj' => '61.000.000/0001-' . random_int(10, 99),
            'email' => uniqid() . '@exemplo.test', 'ativo' => true,
        ]);
        $dono = User::factory()->create(['tipo' => 'empresa']);
        UserEmpresa::forceCreate([
            'user_id' => $dono->id, 'empresa_id' => $empresa->id,
            'is_owner' => true, 'grupo_id' => null, 'ativo' => true,
        ]);

        return [$empresa, $dono];
    }

    public function test_criterio_11_unico_owner_com_outros_usuarios_e_bloqueado(): void
    {
        [$empresa, $dono] = $this->unicoOwnerDe('Empresa Com Equipe');

        $colega = User::factory()->create(['tipo' => 'empresa']);
        UserEmpresa::forceCreate([
            'user_id' => $colega->id, 'empresa_id' => $empresa->id,
            'is_owner' => false, 'grupo_id' => null, 'ativo' => true,
        ]);

        $motivo = AnonimizacaoService::motivoDeBloqueio($dono);

        $this->assertNotNull($motivo);
        $this->assertStringContainsString('Transfira a titularidade', $motivo);
    }

    public function test_criterio_11_unico_owner_com_assinatura_ativa_e_bloqueado(): void
    {
        [$empresa, $dono] = $this->unicoOwnerDe('Empresa Assinante');

        DB::table('assinaturas')->insert([
            'plano_id' => \App\Models\Plano::create([
                'nome' => 'Plano X', 'valor' => 100, 'duracao' => 1,
                'modulos' => ['contratos'],
            ])->id,
            'empresa_id' => $empresa->id, 'data_inicio' => now()->subMonth(), 'data_fim' => now()->addMonth(),
            'ativo' => true, 'valor_plano' => 100, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $motivo = AnonimizacaoService::motivoDeBloqueio($dono);

        $this->assertNotNull($motivo);
        $this->assertStringContainsString('assinatura ativa', $motivo);
    }

    public function test_assinatura_vencida_nao_bloqueia(): void
    {
        [$empresa, $dono] = $this->unicoOwnerDe('Empresa Assinatura Vencida');

        DB::table('assinaturas')->insert([
            'plano_id' => \App\Models\Plano::create([
                'nome' => 'Plano Y', 'valor' => 100, 'duracao' => 1, 'modulos' => ['contratos'],
            ])->id,
            'empresa_id' => $empresa->id, 'data_inicio' => now()->subYear(),
            'data_fim' => now()->subMonth(), 'ativo' => true, 'valor_plano' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Nao ha cobranca correndo, entao nao ha o que transferir antes.
        $this->assertNull(AnonimizacaoService::motivoDeBloqueio($dono));
    }

    public function test_anonimizar_recusa_quando_ha_bloqueio(): void
    {
        [$empresa, $dono] = $this->unicoOwnerDe('Empresa Bloqueada');
        $colega = User::factory()->create(['tipo' => 'empresa']);
        UserEmpresa::forceCreate([
            'user_id' => $colega->id, 'empresa_id' => $empresa->id,
            'is_owner' => false, 'grupo_id' => null, 'ativo' => true,
        ]);

        $this->expectException(\RuntimeException::class);
        AnonimizacaoService::anonimizar($dono);
    }

    // ---------- Empresa vazia ----------

    public function test_criterio_12a_unico_owner_de_empresa_vazia_consegue_excluir(): void
    {
        [$empresa, $dono] = $this->unicoOwnerDe('Empresa Vazia');

        $doc = Documento::forceCreate([
            'empresa_id' => $empresa->id, 'titulo' => 'Doc que deve sobreviver',
            'status' => 'rascunho', 'created_by' => $dono->id,
        ]);

        $this->assertNull(AnonimizacaoService::motivoDeBloqueio($dono));

        AnonimizacaoService::anonimizar($dono);

        $this->assertDatabaseHas('documentos', ['id' => $doc->id]);
        $this->assertSame(AnonimizacaoService::NOME_ANONIMO, $dono->fresh()->name);
    }

    public function test_criterio_12b_a_empresa_vazia_fica_inativa(): void
    {
        [$empresa, $dono] = $this->unicoOwnerDe('Empresa A Inativar');

        AnonimizacaoService::anonimizar($dono);

        $this->assertDatabaseHas('empresas', ['id' => $empresa->id, 'ativo' => 0]);
    }

    public function test_criterio_12b_empresa_inativa_volta_bloqueada_no_me(): void
    {
        // O mecanismo do qual o criterio depende: /me marca como bloqueada toda
        // empresa inativa, entao ela nao pode ser aberta nem cobrada. Depois da
        // exclusao ninguem mais a enxerga — quem a tinha no seletor era o unico
        // usuario, agora anonimizado e sem login.
        $empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Inativa', 'cnpj' => '64.000.000/0001-00',
            'email' => 'inativa@exemplo.test', 'ativo' => false,
        ]);
        $espectador = User::factory()->create(['tipo' => 'empresa', 'ativo' => true]);
        UserEmpresa::forceCreate([
            'user_id' => $espectador->id, 'empresa_id' => $empresa->id,
            'is_owner' => false, 'grupo_id' => null, 'ativo' => true,
        ]);

        \Laravel\Sanctum\Sanctum::actingAs($espectador);

        $linha = collect($this->getJson('/api/me')->assertOk()->json('empresas'))
            ->firstWhere('id', $empresa->id);

        $this->assertNotNull($linha);
        $this->assertFalse($linha['ativo']);
        $this->assertTrue($linha['bloqueada']);
    }

    public function test_empresa_com_outro_owner_nao_e_inativada(): void
    {
        AnonimizacaoService::anonimizar($this->user);

        $this->assertDatabaseHas('empresas', ['id' => $this->empresa->id, 'ativo' => 1]);
    }
}
