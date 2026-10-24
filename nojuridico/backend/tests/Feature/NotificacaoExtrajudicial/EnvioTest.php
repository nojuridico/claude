<?php

namespace Tests\Feature\NotificacaoExtrajudicial;

use App\Models\Documento;
use App\Models\DocumentoArDigitalEnvio;
use App\Models\Empresa;
use App\Models\EmpresaGreenSignConfig;
use App\Models\NotificacaoExtrajudicial;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * L8 -- o envio nao deixa meia notificacao no banco, e o reenvio nao dispara
 * e-mail para endereco que nao existe mais.
 *
 * Os dois defeitos sao do mesmo momento (a hora em que a notificacao sai da
 * empresa) e nenhum dos dois tem desfazer:
 *
 * 1. `store` cria UMA notificacao por destinatario num laco sem transacao. Um
 *    erro no meio -- contador, pivot de equipe, evento -- persistia o que ja
 *    tinha passado e abortava o resto: envio unico com metade das notificacoes
 *    gravadas, referencia consumida e nenhuma tela mostrando o buraco.
 * 2. `reenviar` usava `destinatario_email` cru. Registro antigo com e-mail
 *    vazio ou invalido ia direto para a GreenSign, que respondia erro e a
 *    trilha ganhava um `erro_envio` que ninguem sabia interpretar.
 *
 * O envio em si fica FORA da transacao de proposito: e-mail disparado nao tem
 * rollback, e transacao aberta em volta de chamada de rede segura conexao do
 * banco pelo tempo da GreenSign responder.
 */
class EnvioTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $owner;

    private Documento $documento;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Envio',
            'cnpj' => '94.000.000/0001-00',
            'email' => 'envio@exemplo.test',
            'ativo' => true,
        ]);

        $this->owner = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->owner->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);

        Sanctum::actingAs($this->owner);

        $this->documento = Documento::create([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Notificação extrajudicial',
            'status' => 'em_execucao',
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => "documentos/{$this->empresa->id}/notificacao.pdf",
        ]);
    }

    /**
     * Credencial de mentira, so para `GreenSignService::forEmpresa` devolver um
     * servico em vez de null -- com `Http::fake` nenhuma delas sai da maquina.
     */
    private function configurarGreenSign(): void
    {
        EmpresaGreenSignConfig::create([
            'empresa_id' => $this->empresa->id,
            'client_id' => 'client-de-teste',
            'client_secret' => 'secret-de-teste',
            'user_id' => 'usuario-de-teste',
            'email_remetente' => 'remetente@exemplo.test',
            'nome_remetente' => 'Empresa Envio',
            'ambiente_producao' => false,
            'ativo' => true,
        ]);
    }

    private function cabecalhos(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    private function urlDoEnvio(): string
    {
        return "/api/empresa/documentos/{$this->documento->id}/notificacoes-extrajudiciais";
    }

    /** @return array<int, array{nome: string, email: string}> */
    private function doisDestinatarios(): array
    {
        return [
            ['nome' => 'Primeiro', 'email' => 'primeiro@exemplo.test'],
            ['nome' => 'Segundo', 'email' => 'segundo@exemplo.test'],
        ];
    }

    // ------------------------------------------------- store transacional

    /**
     * A falha e injetada no `creating` do model -- e o mesmo efeito de um erro
     * no contador de referencia, no attach da equipe ou na gravacao do evento,
     * sem depender de qual deles quebra primeiro.
     */
    private function quebrarNaSegundaNotificacao(): void
    {
        $criadas = 0;

        NotificacaoExtrajudicial::creating(function () use (&$criadas) {
            $criadas++;
            if ($criadas === 2) {
                throw new \RuntimeException('falha simulada na segunda notificação');
            }
        });
    }

    public function test_falha_no_segundo_destinatario_nao_deixa_registro_nenhum(): void
    {
        $this->configurarGreenSign();
        Http::fake(['*' => Http::response('', 500)]);

        $this->quebrarNaSegundaNotificacao();

        $resposta = $this->postJson($this->urlDoEnvio(), [
            'destinatarios' => $this->doisDestinatarios(),
            'prazo_regra' => 'contado_envio',
            'prazo_dias' => 10,
        ], $this->cabecalhos());

        $this->assertSame(500, $resposta->getStatusCode());

        // Zero: nem a primeira notificacao (que chegou a ser criada antes do
        // erro), nem os eventos dela, nem o contador de referencia da empresa.
        $this->assertDatabaseCount('notificacoes_extrajudiciais', 0);
        $this->assertDatabaseCount('notificacao_extrajudicial_eventos', 0);
        $this->assertDatabaseCount('notificacao_extrajudicial_contadores', 0);
    }

    /**
     * Envio ACEITO pela GreenSign: token valido, PDF lido do disco e resposta
     * 200. E o cenario que o rollback nao alcanca -- o e-mail ja saiu.
     */
    private function fingirEnvioAceito(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put($this->documento->arquivo_path, '%PDF-1.4 conteudo de teste');

        Http::fake([
            // O token primeiro: a URL dele tambem contem "GreenMailV6".
            '*/GreenMailV6/Token' => Http::response(['token' => 'cabecalho.corpo.assinatura']),
            '*/GreenMailV6?userId=*' => Http::response(['sucesso' => true]),
        ]);
    }

    /**
     * O rollback apaga o unico registro do que acabou de sair: o destinatario
     * recebeu a notificacao e o banco nao tem linha nenhuma dela. Sem log
     * proprio o vestigio seria o stack trace generico do 500, que ninguem
     * cruza com "fulano recebeu uma notificacao que o sistema nao conhece".
     */
    public function test_falha_apos_envio_aceito_deixa_rastro_no_log(): void
    {
        $this->configurarGreenSign();
        $this->fingirEnvioAceito();
        Log::spy();

        $this->quebrarNaSegundaNotificacao();

        $this->postJson($this->urlDoEnvio(), [
            'destinatarios' => $this->doisDestinatarios(),
        ], $this->cabecalhos());

        $this->assertDatabaseCount('notificacoes_extrajudiciais', 0);
        // A linha do envio e criada pelo GreenSignService, FORA da transacao:
        // sobrevive ao rollback e e por ela que o caso se reconstroi.
        $this->assertDatabaseCount('documento_ar_digital_envios', 1);

        $contextos = [];
        Log::shouldHaveReceived('error')->withArgs(function ($mensagem, $contexto = []) use (&$contextos) {
            if (!str_contains((string) $mensagem, 'falha ao persistir o envio')) {
                return false;
            }
            $contextos[] = $contexto;

            return true;
        });

        $this->assertCount(1, $contextos);
        $ctx = $contextos[0];

        $this->assertSame($this->empresa->id, $ctx['empresa_id']);
        $this->assertSame($this->documento->id, $ctx['documento_id']);
        $this->assertTrue($ctx['envio_aceito']);
        $this->assertNotNull($ctx['ar_digital_envio_id']);
        $this->assertSame($this->owner->id, $ctx['user_id']);
        $this->assertSame(\RuntimeException::class, $ctx['excecao']);
        $this->assertStringContainsString('falha simulada', $ctx['erro']);

        $serializado = json_encode($ctx, JSON_UNESCAPED_UNICODE);

        // Destinatario mascarado: e terceiro, nao usuario do sistema, e o log
        // e o unico lugar onde dado pessoal sai de tras da autenticacao. O
        // endereco inteiro fica no envio, que o ar_digital_envio_id acima
        // localiza.
        $this->assertStringContainsString('pr***@exemplo.test', $serializado);
        $this->assertStringContainsString('se***@exemplo.test', $serializado);
        $this->assertStringNotContainsString('primeiro@exemplo.test', $serializado);
        $this->assertStringNotContainsString('segundo@exemplo.test', $serializado);

        // Nenhum segredo: nem credencial da GreenSign, nem token.
        foreach (['client-de-teste', 'secret-de-teste', 'usuario-de-teste', 'cabecalho.corpo.assinatura'] as $segredo) {
            $this->assertStringNotContainsString($segredo, $serializado);
        }
    }

    /**
     * O outro lado: sem falha, os dois destinatarios viram duas notificacoes.
     * Sem isto, um `DB::transaction` que engolisse tudo passaria no teste de
     * cima e quebraria o envio de verdade.
     */
    public function test_envio_com_dois_destinatarios_cria_as_duas_notificacoes(): void
    {
        $this->configurarGreenSign();
        Http::fake(['*' => Http::response('', 500)]);

        $resposta = $this->postJson($this->urlDoEnvio(), [
            'destinatarios' => $this->doisDestinatarios(),
        ], $this->cabecalhos());

        // 422: o envio GreenSign falhou (token negado pelo fake), e e assim que
        // o controller ja respondia -- as notificacoes ficam gravadas com
        // status_tecnico com_erro em vez de sumirem sem rastro.
        $this->assertSame(422, $resposta->getStatusCode());
        $this->assertDatabaseCount('notificacoes_extrajudiciais', 2);

        foreach (['primeiro@exemplo.test', 'segundo@exemplo.test'] as $email) {
            $this->assertDatabaseHas('notificacoes_extrajudiciais', [
                'empresa_id' => $this->empresa->id,
                'destinatario_email' => $email,
                'status_tecnico' => NotificacaoExtrajudicial::STATUS_TECNICO_COM_ERRO,
            ]);
        }
    }

    /**
     * O "envio rapido" -- so o e-mail do destinatario, sem tipo, sem nome e sem
     * regra de prazo -- e exatamente o que o modal manda por padrao, e era um
     * 500 certo: `prazo_regra` era NOT NULL sem default no banco e `tipo` era
     * lido como chave obrigatoria de um campo `nullable` que nem vem no corpo.
     */
    public function test_envio_rapido_sem_tipo_nem_prazo_grava_a_notificacao(): void
    {
        $this->configurarGreenSign();
        Http::fake(['*' => Http::response('', 500)]);

        $resposta = $this->postJson($this->urlDoEnvio(), [
            'destinatarios' => [['email' => 'primeiro@exemplo.test']],
        ], $this->cabecalhos());

        $this->assertSame(422, $resposta->getStatusCode());
        $this->assertDatabaseHas('notificacoes_extrajudiciais', [
            'destinatario_email' => 'primeiro@exemplo.test',
            // Sem nome, o proprio e-mail vira o nome; sem tipo, "AR Digital".
            'destinatario_nome' => 'primeiro@exemplo.test',
            'tipo' => 'AR Digital',
            'prazo_regra' => null,
            'data_limite' => null,
        ]);
    }

    // ---------------------------------------------- reenviar revalidando

    private function criarNotificacao(?string $email): NotificacaoExtrajudicial
    {
        $envio = DocumentoArDigitalEnvio::create([
            'documento_id' => $this->documento->id,
            'empresa_id' => $this->empresa->id,
            'identificador_cliente' => 'envio-reenvio-' . uniqid(),
            'assunto' => 'Notificação extrajudicial',
            'corpo' => 'Segue notificação.',
            'status' => DocumentoArDigitalEnvio::STATUS_ENVIADO,
            'enviado_em' => now(),
            'destinatarios' => [['nome' => 'Fulano', 'email' => (string) $email, 'status' => 'enviado']],
        ]);

        return NotificacaoExtrajudicial::create([
            'empresa_id' => $this->empresa->id,
            'referencia' => 'NTF-2026-' . str_pad((string) random_int(1, 999), 3, '0', STR_PAD_LEFT),
            'ano' => 2026,
            'tipo' => 'AR Digital',
            'documento_id' => $this->documento->id,
            'ar_digital_envio_id' => $envio->id,
            'destinatario_nome' => 'Fulano',
            'destinatario_email' => $email,
            'status_tecnico' => NotificacaoExtrajudicial::STATUS_TECNICO_ENVIADA,
            'status_tecnico_atualizado_em' => now(),
            'created_by' => $this->owner->id,
        ]);
    }

    public function test_reenviar_com_email_vazio_para_antes_de_chamar_a_greensign(): void
    {
        $this->configurarGreenSign();
        Http::fake();

        $n = $this->criarNotificacao('');

        $this->postJson(
            "/api/empresa/notificacoes-extrajudiciais/{$n->id}/reenviar",
            [],
            $this->cabecalhos()
        )->assertStatus(422);

        // A prova de que o servico nao foi chamado: nenhuma requisicao saiu --
        // nem a do token.
        Http::assertNothingSent();
        $this->assertDatabaseCount('notificacao_extrajudicial_eventos', 0);
    }

    public function test_reenviar_com_email_invalido_para_antes_de_chamar_a_greensign(): void
    {
        $this->configurarGreenSign();
        Http::fake();

        $n = $this->criarNotificacao('nao-e-email');

        $this->postJson(
            "/api/empresa/notificacoes-extrajudiciais/{$n->id}/reenviar",
            [],
            $this->cabecalhos()
        )->assertStatus(422);

        Http::assertNothingSent();
        $this->assertDatabaseCount('notificacao_extrajudicial_eventos', 0);
    }

    public function test_reenviar_com_email_valido_segue_para_o_envio(): void
    {
        $this->configurarGreenSign();
        Http::fake(['*' => Http::response('', 500)]);

        $n = $this->criarNotificacao('destinatario@exemplo.test');

        // O envio falha (token negado pelo fake) e isso tambem e 422 -- o que
        // distingue os dois casos e a chamada ter acontecido.
        $this->postJson(
            "/api/empresa/notificacoes-extrajudiciais/{$n->id}/reenviar",
            [],
            $this->cabecalhos()
        )->assertStatus(422);

        Http::assertSentCount(1);
    }
}
