<?php

namespace Tests\Feature\Avisos;

use App\Console\Commands\SincronizarStatusArDigital;
use App\Models\Certidao;
use App\Models\Documento;
use App\Models\DocumentoArDigitalEnvio;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Notificacao;
use App\Models\Obrigacao;
use App\Models\Parte;
use App\Models\Procuracao;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\PastaAcessoService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Slide 7 do "Ajustes-09.26": "Notificações ainda estão indo para todos os
 * usuários da plataforma (mesmo em perfis sem essa opção escolhida)".
 *
 * Os quatro alertas diarios (certidao/procuracao/obrigacao vencendo e prazo do
 * AR digital) nao passavam pelo `AvisoService` e gravavam a notificacao SEM
 * `user_id` -- uma linha de EMPRESA que todo usuario via no sino, mesmo quem
 * nao tem a habilidade do modulo ou desligou os avisos no proprio perfil. E
 * como o sino trata `user_id IS NULL` como "de todo mundo", marcar como
 * lida ou excluir essa linha unica compartilhada afetava TODOS os usuarios de
 * uma vez -- nao so quem clicou.
 *
 * Estes testes fixam, para os quatro comandos: o aviso so vai para quem cuida
 * do modulo (a habilidade certa) e nao desligou `notificacoes_ativas`; sem
 * ninguem elegivel nao sobra linha orfa; e a acao de um usuario nunca alcanca
 * a notificacao -- ja individual -- de outro.
 */
class AlertasVencimentoPorUsuarioTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        PastaAcessoService::limparCache();

        // Relogio fixo: os alertas contam dias ate o vencimento, e uma virada
        // de meia-noite no meio da suite mudaria "faltam 5" para "faltam 4".
        Carbon::setTestNow(Carbon::parse('2026-09-19 09:00:00'));

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Escritório Alertas',
            'cnpj' => '81.000.000/0001-00',
            'email' => 'contato@alertas.test',
            'ativo' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @param array<int, string> $habilidades */
    private function usuario(array $habilidades, bool $notificacoesAtivas = true, bool $owner = false): User
    {
        $this->seq++;

        $grupoId = null;
        if ($habilidades !== []) {
            $grupo = Grupo::forceCreate([
                'nome' => "Grupo {$this->seq}",
                'empresa_id' => $this->empresa->id,
                'ativo' => true,
            ]);
            foreach ($habilidades as $nome) {
                $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $nome])->id);
            }
            $grupoId = $grupo->id;
        }

        $user = User::factory()->create([
            'tipo' => 'empresa',
            'email' => "user{$this->seq}@alertas.test",
            'email_verified_at' => now(),
        ]);

        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => $owner,
            'grupo_id' => $grupoId,
            'ativo' => true,
            'notificacoes_ativas' => $notificacoesAtivas,
        ]);

        return $user;
    }

    private function avisosSemDestinatario(string $tipo): int
    {
        return Notificacao::where('empresa_id', $this->empresa->id)
            ->where('tipo', $tipo)
            ->whereNull('user_id')
            ->count();
    }

    // ------------------------------------------------------- certidoes

    private function certidao(int $diasParaVencer): Certidao
    {
        return Certidao::forceCreate([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Certidão Federal',
            'categoria' => 'federal',
            'orgao_emissor' => 'Receita Federal',
            'data_vencimento' => Carbon::today()->addDays($diasParaVencer)->toDateString(),
            'ativa' => true,
        ]);
    }

    public function test_certidao_vencendo_avisa_so_quem_cuida_de_certidoes_e_recebe_avisos(): void
    {
        $cuida = $this->usuario(['certidoes.editar', 'notificacoes.receber']);
        $soVisualiza = $this->usuario(['certidoes.visualizar', 'notificacoes.receber']);
        $mudo = $this->usuario(['certidoes.editar', 'notificacoes.receber'], notificacoesAtivas: false);

        $certidao = $this->certidao(5);

        $this->artisan('certidoes:alertar-vencimento')->assertExitCode(0);

        $doCuida = Notificacao::where('certidao_id', $certidao->id)->where('user_id', $cuida->id)->get();
        $this->assertCount(1, $doCuida, 'quem cuida de certidoes precisa ver o alerta no proprio sino');
        $this->assertSame(5, (int) $doCuida->first()->dias_antes_vencimento);
        $this->assertSame("/certidoes/{$certidao->id}", $doCuida->first()->deep_link);

        $this->assertSame(
            0,
            Notificacao::where('certidao_id', $certidao->id)->where('user_id', $soVisualiza->id)->count(),
            'quem so visualiza certidoes nao tem a opcao de cuidar do vencimento'
        );
        $this->assertSame(
            0,
            Notificacao::where('certidao_id', $certidao->id)->where('user_id', $mudo->id)->count(),
            'quem desligou notificacoes_ativas nao recebe'
        );

        // O defeito original: nao pode sobrar NENHUMA linha de empresa
        // (user_id nulo) para este alerta.
        $this->assertSame(0, $this->avisosSemDestinatario('certidao_vencendo'));
    }

    public function test_certidao_sem_ninguem_elegivel_nao_cria_notificacao_orfa(): void
    {
        Log::spy();

        $this->usuario(['certidoes.visualizar', 'notificacoes.receber']); // nao cuida do modulo
        $certidao = $this->certidao(5);

        $this->artisan('certidoes:alertar-vencimento')->assertExitCode(0);

        $this->assertSame(0, Notificacao::where('certidao_id', $certidao->id)->count());
        Log::shouldHaveReceived('info')->withArgs(
            fn ($mensagem) => str_contains($mensagem, 'nenhum destinatário elegível')
        )->once();
    }

    public function test_certidao_segunda_execucao_nao_duplica_mas_avisa_quem_entrou_na_equipe_depois(): void
    {
        $cuida = $this->usuario(['certidoes.editar', 'notificacoes.receber']);
        $certidao = $this->certidao(5);

        $this->artisan('certidoes:alertar-vencimento')->assertExitCode(0);
        $this->assertCount(1, Notificacao::where('certidao_id', $certidao->id)->where('user_id', $cuida->id)->get());

        // Alguem entra na equipe DEPOIS da primeira execucao, no mesmo dia
        // (mesmo limiar de 5 dias). A checagem de "ja avisado" agora e por
        // usuario -- antes, uma linha (certidao, dias) ja existente travava a
        // certidao inteira e o novo integrante nunca receberia o proprio aviso.
        $novoNaEquipe = $this->usuario(['certidoes.editar', 'notificacoes.receber']);

        $this->artisan('certidoes:alertar-vencimento')->assertExitCode(0);
        $this->artisan('certidoes:alertar-vencimento')->assertExitCode(0);

        $this->assertCount(
            1,
            Notificacao::where('certidao_id', $certidao->id)->where('user_id', $cuida->id)->get(),
            'quem ja tinha aviso nao ganha um segundo'
        );
        $this->assertCount(
            1,
            Notificacao::where('certidao_id', $certidao->id)->where('user_id', $novoNaEquipe->id)->get(),
            'quem entrou depois ainda precisa do proprio aviso'
        );
    }

    public function test_marcar_como_lida_do_alerta_de_certidao_nao_afeta_o_de_outro_usuario(): void
    {
        $userA = $this->usuario(['certidoes.editar', 'notificacoes.receber']);
        $userB = $this->usuario(['certidoes.editar', 'notificacoes.receber']);
        $certidao = $this->certidao(5);

        $this->artisan('certidoes:alertar-vencimento')->assertExitCode(0);

        $avisoA = Notificacao::where('certidao_id', $certidao->id)->where('user_id', $userA->id)->firstOrFail();
        $avisoB = Notificacao::where('certidao_id', $certidao->id)->where('user_id', $userB->id)->firstOrFail();

        Sanctum::actingAs($userA);
        PastaAcessoService::limparCache();

        $this->putJson(
            "/api/empresa/notificacoes/{$avisoA->id}/lida",
            [],
            ['X-Empresa-Id' => (string) $this->empresa->id]
        )->assertOk();

        $this->assertDatabaseHas('notificacoes', ['id' => $avisoA->id, 'lida' => true]);
        $this->assertDatabaseHas('notificacoes', ['id' => $avisoB->id, 'lida' => false]);

        // B nem enxerga a notificacao de A: linha propria, nao mais uma
        // linha de empresa compartilhada.
        Sanctum::actingAs($userB);
        PastaAcessoService::limparCache();
        $this->putJson(
            "/api/empresa/notificacoes/{$avisoA->id}/lida",
            [],
            ['X-Empresa-Id' => (string) $this->empresa->id]
        )->assertStatus(404);
    }

    // ------------------------------------------------------ procuracoes

    private function procuracao(int $diasParaVencer): Procuracao
    {
        $outorgante = Parte::forceCreate([
            'empresa_id' => $this->empresa->id,
            'tipo' => 'pf',
            'nome_fantasia' => 'Outorgante',
        ]);
        $outorgado = Parte::forceCreate([
            'empresa_id' => $this->empresa->id,
            'tipo' => 'pf',
            'nome_fantasia' => 'Outorgado',
        ]);

        return Procuracao::forceCreate([
            'empresa_id' => $this->empresa->id,
            'parte_outorgante_id' => $outorgante->id,
            'parte_outorgado_id' => $outorgado->id,
            'data_emissao' => Carbon::today()->subYear()->toDateString(),
            'data_validade' => Carbon::today()->addDays($diasParaVencer)->toDateString(),
            'ativo' => true,
        ]);
    }

    public function test_procuracao_vencendo_avisa_so_quem_cuida_de_procuracoes_e_recebe_avisos(): void
    {
        $cuida = $this->usuario(['procuracoes.editar', 'notificacoes.receber']);
        $alheio = $this->usuario(['arquivos.visualizar', 'notificacoes.receber']);
        $mudo = $this->usuario(['procuracoes.editar', 'notificacoes.receber'], notificacoesAtivas: false);

        $procuracao = $this->procuracao(10);

        $this->artisan('procuracoes:alertar-vencimento')->assertExitCode(0);

        $this->assertCount(
            1,
            Notificacao::where('procuracao_id', $procuracao->id)->where('user_id', $cuida->id)->get()
        );
        $this->assertSame(0, Notificacao::where('procuracao_id', $procuracao->id)->where('user_id', $alheio->id)->count());
        $this->assertSame(0, Notificacao::where('procuracao_id', $procuracao->id)->where('user_id', $mudo->id)->count());
        $this->assertSame(0, $this->avisosSemDestinatario('procuracao_vencendo'));
    }

    // ------------------------------------------------------- obrigacoes

    private function obrigacao(int $diasParaVencer): Obrigacao
    {
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato de Prestação',
            'status' => 'rascunho',
        ]);

        return Obrigacao::forceCreate([
            'empresa_id' => $this->empresa->id,
            'documento_id' => $documento->id,
            'descricao' => 'Renovar garantia contratual',
            'data_validade' => Carbon::today()->addDays($diasParaVencer)->toDateString(),
            'alerta_dias' => [$diasParaVencer],
            'notificado' => false,
            'concluido' => false,
        ]);
    }

    public function test_obrigacao_vencendo_avisa_so_quem_tem_a_habilidade_de_receber_aviso(): void
    {
        $interessado = $this->usuario(['obrigacoes.receber_aviso', 'notificacoes.receber']);
        $alheio = $this->usuario(['arquivos.visualizar', 'notificacoes.receber']);
        $mudo = $this->usuario(['obrigacoes.receber_aviso', 'notificacoes.receber'], notificacoesAtivas: false);

        $obrigacao = $this->obrigacao(7);

        $this->artisan('obrigacoes:alertar-vencimento')->assertExitCode(0);

        $doInteressado = Notificacao::where('obrigacao_id', $obrigacao->id)->where('user_id', $interessado->id)->get();
        $this->assertCount(1, $doInteressado);
        $this->assertSame(7, (int) $doInteressado->first()->dias_antes_vencimento);

        $this->assertSame(0, Notificacao::where('obrigacao_id', $obrigacao->id)->where('user_id', $alheio->id)->count());
        $this->assertSame(0, Notificacao::where('obrigacao_id', $obrigacao->id)->where('user_id', $mudo->id)->count());
        $this->assertSame(0, $this->avisosSemDestinatario('obrigacao_vencendo'));
    }

    // ------------------------------------------------------- ar digital

    private function envioArDigital(): DocumentoArDigitalEnvio
    {
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Notificação extrajudicial',
            'status' => 'rascunho',
        ]);

        return DocumentoArDigitalEnvio::forceCreate([
            'documento_id' => $documento->id,
            'empresa_id' => $this->empresa->id,
            'identificador_cliente' => (string) \Illuminate\Support\Str::uuid(),
            'assunto' => 'Notificação de cobrança',
            'status' => DocumentoArDigitalEnvio::STATUS_ENVIADO,
            'enviado_em' => Carbon::now()->subDays(10),
            'destinatarios' => [['email' => 'destinatario@externo.test', 'status' => 'entregue']],
            'prazo_retorno' => Carbon::today()->subDay()->toDateString(),
            'prazo_alerta_enviado' => false,
        ]);
    }

    /**
     * `alertarPrazoVencido` e privado -- roda dentro do laco de sincronizacao
     * com a GreenSign, que exige credenciais configuradas. Chamar via
     * reflection exercita exatamente o trecho corrigido (quem e avisado e
     * como a linha e gravada) sem depender do servico externo.
     */
    private function chamarAlertarPrazoVencido(DocumentoArDigitalEnvio $envio): void
    {
        $comando = new SincronizarStatusArDigital();
        $metodo = new \ReflectionMethod($comando, 'alertarPrazoVencido');
        $metodo->setAccessible(true);
        $metodo->invoke($comando, $envio);
    }

    public function test_prazo_de_ar_digital_vencido_avisa_so_quem_cuida_de_notificacoes_extrajudiciais(): void
    {
        $gestor = $this->usuario(['notificacoes_extrajudiciais.gerenciar', 'notificacoes.receber']);
        $alheio = $this->usuario(['arquivos.visualizar', 'notificacoes.receber']);
        $mudo = $this->usuario(['notificacoes_extrajudiciais.editar', 'notificacoes.receber'], notificacoesAtivas: false);

        $envio = $this->envioArDigital();

        $this->chamarAlertarPrazoVencido($envio);

        $this->assertCount(
            1,
            Notificacao::where('tipo', 'greensign_prazo_vencido')->where('user_id', $gestor->id)->get()
        );
        $this->assertSame(
            0,
            Notificacao::where('tipo', 'greensign_prazo_vencido')->where('user_id', $alheio->id)->count()
        );
        $this->assertSame(
            0,
            Notificacao::where('tipo', 'greensign_prazo_vencido')->where('user_id', $mudo->id)->count()
        );
        $this->assertSame(0, $this->avisosSemDestinatario('greensign_prazo_vencido'));

        // O flag e marcado mesmo com destinatario encontrado, para nao repetir
        // o alerta na proxima sincronizacao deste mesmo envio.
        $this->assertTrue($envio->fresh()->prazo_alerta_enviado);
    }

    public function test_prazo_de_ar_digital_sem_ninguem_elegivel_nao_cria_notificacao_e_ainda_assim_marca_o_flag(): void
    {
        Log::spy();

        $this->usuario(['arquivos.visualizar', 'notificacoes.receber']); // nao cuida do modulo
        $envio = $this->envioArDigital();

        $this->chamarAlertarPrazoVencido($envio);

        $this->assertSame(0, Notificacao::where('tipo', 'greensign_prazo_vencido')->count());
        $this->assertTrue($envio->fresh()->prazo_alerta_enviado, 'sem marcar o flag o comando tentaria de novo a cada hora, para sempre');
        Log::shouldHaveReceived('info')->withArgs(
            fn ($mensagem) => str_contains($mensagem, 'sem destinatario elegivel')
        )->once();
    }
}
