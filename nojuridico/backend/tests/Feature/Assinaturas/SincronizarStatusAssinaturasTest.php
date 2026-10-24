<?php

namespace Tests\Feature\Assinaturas;

use App\Console\Commands\SincronizarStatusAssinaturas;
use App\Models\Documento;
use App\Models\DocumentoAssinatura;
use App\Models\Empresa;
use App\Services\ClickSignService;
use App\Services\DocuSignService;
use App\Services\ZapSignService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

/**
 * R2 — o botao manual "Atualizar status" sempre funcionou porque resolve o
 * empresa_id a partir da sessao autenticada. O cron automatico
 * (assinaturas:sincronizar-status) tinha um bug diferente: agrupava as
 * assinaturas pendentes com groupBy('empresa_id') mas DocumentoAssinatura
 * nao tem essa coluna (so Documento tem) — toda execucao caia no grupo
 * vazio, resolvia a empresa 0 e o provider nunca era encontrado. Por isso
 * o cliente via o status parado ate clicar manualmente.
 */
class SincronizarStatusAssinaturasTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Sincronizacao Assinaturas',
            'cnpj' => '11.222.333/0001-55',
            'email' => 'sync-assinaturas@exemplo.test',
        ]);
    }

    private function documentoEnviado(array $extra = []): Documento
    {
        return Documento::forceCreate(array_merge([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Termo Teste',
            'status' => Documento::STATUS_ENVIADO_ASSINATURA,
            'tipo_arquivo' => 'pdf',
        ], $extra));
    }

    private function runCommand(SincronizarStatusAssinaturas $command): int
    {
        $command->setLaravel($this->app);

        return $command->run(new ArrayInput([]), new NullOutput());
    }

    public function test_documento_docusign_enviado_vira_assinado_e_registra_historico_quando_provider_confirma(): void
    {
        $documento = $this->documentoEnviado(['titulo' => 'Termo Teste DocuSign']);

        $assinatura = DocumentoAssinatura::create([
            'documento_id' => $documento->id,
            'provider' => DocumentoAssinatura::PROVIDER_DOCUSIGN,
            'provider_envelope_id' => 'env-docusign-1',
            'status' => DocumentoAssinatura::STATUS_ENVIADO,
            'signatarios' => [
                ['nome' => 'Fulano de Tal', 'email' => 'fulano@teste.com', 'status' => 'pendente'],
            ],
        ]);

        $docuSignMock = \Mockery::mock(DocuSignService::class);
        $docuSignMock->shouldReceive('consultarStatus')
            ->once()
            ->with('env-docusign-1')
            ->andReturn([
                'status' => 'completed',
                'recipients' => [
                    'signers' => [
                        ['email' => 'fulano@teste.com', 'status' => 'completed'],
                    ],
                ],
            ]);

        $empresaIdRecebido = null;

        $command = new class($docuSignMock, $empresaIdRecebido) extends SincronizarStatusAssinaturas {
            public array $chamadas = [];
            public function __construct(private $docuSignMock, private &$empresaIdRecebido)
            {
                parent::__construct();
            }
            protected function resolverDocuSign(int $empresaId): ?DocuSignService
            {
                $this->chamadas[] = $empresaId;
                $this->empresaIdRecebido = $empresaId;
                return $this->docuSignMock;
            }
            protected function resolverClickSign(int $empresaId): ?ClickSignService { return null; }
            protected function resolverZapSign(int $empresaId): ?ZapSignService { return null; }
        };

        $exitCode = $this->runCommand($command);

        $this->assertSame(0, $exitCode);
        // Regressao do bug do groupBy: o empresa_id passado ao service PRECISA
        // ser o da empresa dona do documento, nunca 0.
        $this->assertSame([$this->empresa->id], $command->chamadas);

        $assinatura->refresh();
        $documento->refresh();

        $this->assertSame(DocumentoAssinatura::STATUS_ASSINADO, $assinatura->status);
        $this->assertNotNull($assinatura->assinado_em);
        $this->assertSame(Documento::STATUS_ASSINADO, $documento->status);

        $historico = $documento->historicos()->get();
        $this->assertTrue(
            $historico->contains(fn ($h) => str_contains(mb_strtolower($h->acao), 'assinad')),
            'Esperava um registro de historico mencionando a assinatura.'
        );
    }

    public function test_falha_ao_consultar_um_documento_zapsign_nao_impede_a_sincronizacao_dos_demais(): void
    {
        $docErro = $this->documentoEnviado(['titulo' => 'Termo com erro']);
        $assinaturaErro = DocumentoAssinatura::create([
            'documento_id' => $docErro->id,
            'provider' => DocumentoAssinatura::PROVIDER_ZAPSIGN,
            'provider_document_id' => 'tok-erro',
            'status' => DocumentoAssinatura::STATUS_ENVIADO,
            'signatarios' => [['nome' => 'Erro', 'email' => 'erro@teste.com', 'status' => 'pendente']],
        ]);

        $docOk = $this->documentoEnviado(['titulo' => 'Termo ok']);
        $assinaturaOk = DocumentoAssinatura::create([
            'documento_id' => $docOk->id,
            'provider' => DocumentoAssinatura::PROVIDER_ZAPSIGN,
            'provider_document_id' => 'tok-ok',
            'status' => DocumentoAssinatura::STATUS_ENVIADO,
            'signatarios' => [['nome' => 'Ok', 'email' => 'ok@teste.com', 'status' => 'pendente']],
        ]);

        $zapSignMock = \Mockery::mock(ZapSignService::class);
        $zapSignMock->shouldReceive('consultarStatus')
            ->with('tok-erro')
            ->andThrow(new \RuntimeException('falha simulada na API'));
        $zapSignMock->shouldReceive('consultarStatus')
            ->with('tok-ok')
            ->andReturn([
                'status' => 'signed',
                'signers' => [['email' => 'ok@teste.com', 'status' => 'signed']],
            ]);

        $command = new class($zapSignMock) extends SincronizarStatusAssinaturas {
            public function __construct(private $zapSignMock) { parent::__construct(); }
            protected function resolverZapSign(int $empresaId): ?ZapSignService { return $this->zapSignMock; }
            protected function resolverClickSign(int $empresaId): ?ClickSignService { return null; }
            protected function resolverDocuSign(int $empresaId): ?DocuSignService { return null; }
        };

        $exitCode = $this->runCommand($command);

        $this->assertSame(0, $exitCode);

        $assinaturaErro->refresh();
        $assinaturaOk->refresh();

        $this->assertSame(DocumentoAssinatura::STATUS_ENVIADO, $assinaturaErro->status, 'documento com erro deve permanecer pendente, sem derrubar os demais');
        $this->assertSame(DocumentoAssinatura::STATUS_ASSINADO, $assinaturaOk->status, 'o documento ok deve ter sido sincronizado mesmo com erro no outro');
    }

    public function test_documento_clicksign_enviado_vira_assinado_e_registra_historico_uma_vez_quando_envelope_fecha(): void
    {
        $documento = $this->documentoEnviado(['titulo' => 'Termo Teste ClickSign']);

        $assinatura = DocumentoAssinatura::create([
            'documento_id' => $documento->id,
            'provider' => DocumentoAssinatura::PROVIDER_CLICKSIGN,
            'clicksign_envelope_id' => 'env-cs-1',
            'status' => DocumentoAssinatura::STATUS_ENVIADO,
            'signatarios' => [
                ['nome' => 'Ciclana', 'email' => 'ciclana@teste.com', 'status' => 'pendente'],
            ],
        ]);

        $clickSignMock = \Mockery::mock(ClickSignService::class);
        $clickSignMock->shouldReceive('consultarEnvelope')
            ->once()
            ->with('env-cs-1')
            ->andReturn(['data' => ['attributes' => ['status' => 'closed']]]);
        $clickSignMock->shouldReceive('consultarEventosEnvelope')
            ->once()
            ->with('env-cs-1')
            ->andReturn(['data' => []]);

        $command = new class($clickSignMock) extends SincronizarStatusAssinaturas {
            public function __construct(private $clickSignMock) { parent::__construct(); }
            protected function resolverClickSign(int $empresaId): ?ClickSignService { return $this->clickSignMock; }
            protected function resolverZapSign(int $empresaId): ?ZapSignService { return null; }
            protected function resolverDocuSign(int $empresaId): ?DocuSignService { return null; }
        };

        $exitCode = $this->runCommand($command);

        $this->assertSame(0, $exitCode);

        $assinatura->refresh();
        $documento->refresh();

        $this->assertSame(DocumentoAssinatura::STATUS_ASSINADO, $assinatura->status);
        $this->assertNotNull($assinatura->assinado_em);
        $this->assertSame(Documento::STATUS_ASSINADO, $documento->status);

        $qtdHistorico = $documento->historicos()->get()
            ->filter(fn ($h) => str_contains(mb_strtolower($h->acao), 'assinad'))
            ->count();
        $this->assertSame(1, $qtdHistorico, 'esperava exatamente 1 registro de historico de assinatura');
    }

    public function test_rodar_o_comando_duas_vezes_nao_duplica_historico_nem_altera_assinado_em(): void
    {
        $documento = $this->documentoEnviado(['titulo' => 'Termo Teste ClickSign Idempotente']);

        $assinatura = DocumentoAssinatura::create([
            'documento_id' => $documento->id,
            'provider' => DocumentoAssinatura::PROVIDER_CLICKSIGN,
            'clicksign_envelope_id' => 'env-cs-2',
            'status' => DocumentoAssinatura::STATUS_ENVIADO,
            'signatarios' => [
                ['nome' => 'Beltrano', 'email' => 'beltrano@teste.com', 'status' => 'pendente'],
            ],
        ]);

        $clickSignMock = \Mockery::mock(ClickSignService::class);
        // A consulta ao provider so deve acontecer na 1a execucao — na 2a a
        // assinatura ja nao esta mais "enviado" e nem entra na query do cron.
        $clickSignMock->shouldReceive('consultarEnvelope')
            ->atMost()->once()
            ->with('env-cs-2')
            ->andReturn(['data' => ['attributes' => ['status' => 'closed']]]);
        $clickSignMock->shouldReceive('consultarEventosEnvelope')
            ->atMost()->once()
            ->with('env-cs-2')
            ->andReturn(['data' => []]);

        $criarComando = fn () => new class($clickSignMock) extends SincronizarStatusAssinaturas {
            public function __construct(private $clickSignMock) { parent::__construct(); }
            protected function resolverClickSign(int $empresaId): ?ClickSignService { return $this->clickSignMock; }
            protected function resolverZapSign(int $empresaId): ?ZapSignService { return null; }
            protected function resolverDocuSign(int $empresaId): ?DocuSignService { return null; }
        };

        $this->assertSame(0, $this->runCommand($criarComando()));

        $assinatura->refresh();
        $assinadoEmAposPrimeiraExecucao = $assinatura->assinado_em;
        $this->assertNotNull($assinadoEmAposPrimeiraExecucao);

        $contarHistorico = fn () => $documento->historicos()->get()
            ->filter(fn ($h) => str_contains(mb_strtolower($h->acao), 'assinad'))
            ->count();

        $this->assertSame(1, $contarHistorico());

        // Segunda execucao do cron (proxima rodada de 15 min): a assinatura ja
        // esta assinada, nao pode reprocessar nem duplicar nada.
        $this->assertSame(0, $this->runCommand($criarComando()));

        $assinatura->refresh();
        $this->assertSame(DocumentoAssinatura::STATUS_ASSINADO, $assinatura->status);
        $this->assertTrue(
            $assinadoEmAposPrimeiraExecucao->equalTo($assinatura->assinado_em),
            'assinado_em nao deveria mudar entre as duas execucoes'
        );
        $this->assertSame(1, $contarHistorico(), 'a segunda execucao nao deveria duplicar o historico de assinatura');
    }

    public function test_guard_ignora_estado_obsoleto_em_memoria_quando_webhook_confirma_durante_a_consulta_ao_provider(): void
    {
        // Reproduz a corrida do achado I1 da revisao: o webhook do ClickSign
        // confirma a assinatura ENQUANTO a chamada a API do provider (feita
        // pelo cron) ainda esta em andamento. O objeto $ass carregado no
        // inicio da execucao do cron fica obsoleto — o guard de idempotencia
        // so funciona porque aplicarStatusClickSign agora da refresh() no
        // banco imediatamente antes de checar o status.
        $documento = $this->documentoEnviado(['titulo' => 'Termo Teste ClickSign Corrida']);

        $assinatura = DocumentoAssinatura::create([
            'documento_id' => $documento->id,
            'provider' => DocumentoAssinatura::PROVIDER_CLICKSIGN,
            'clicksign_envelope_id' => 'env-cs-3',
            'status' => DocumentoAssinatura::STATUS_ENVIADO,
            'signatarios' => [
                ['nome' => 'Fulano', 'email' => 'fulano@teste.com', 'status' => 'pendente'],
            ],
        ]);

        // Capturado por referência dentro do closure — comparamos com o valor
        // já persistido/relido do banco (mesma precisão), não com o Carbon em
        // memória (que tem microssegundos que o MySQL trunca ao salvar).
        $assinadoEmPersistidoPeloWebhook = null;

        $clickSignMock = \Mockery::mock(ClickSignService::class);
        $clickSignMock->shouldReceive('consultarEnvelope')
            ->once()
            ->with('env-cs-3')
            ->andReturnUsing(function () use ($assinatura, $documento, &$assinadoEmPersistidoPeloWebhook) {
                // Simula o webhook do ClickSign confirmando a assinatura
                // ENQUANTO o cron aguardava a resposta desta chamada de API.
                $assinatura->update([
                    'status' => DocumentoAssinatura::STATUS_ASSINADO,
                    'assinado_em' => now()->subMinutes(2),
                ]);
                $documento->update(['status' => Documento::STATUS_ASSINADO]);
                $documento->registrarHistorico('Documento assinado', 'Assinatura confirmada via ClickSign (webhook).');

                $assinadoEmPersistidoPeloWebhook = $assinatura->fresh()->assinado_em;

                return ['data' => ['attributes' => ['status' => 'closed']]];
            });
        $clickSignMock->shouldReceive('consultarEventosEnvelope')
            ->once()
            ->with('env-cs-3')
            ->andReturn(['data' => []]);

        $command = new class($clickSignMock) extends SincronizarStatusAssinaturas {
            public function __construct(private $clickSignMock) { parent::__construct(); }
            protected function resolverClickSign(int $empresaId): ?ClickSignService { return $this->clickSignMock; }
            protected function resolverZapSign(int $empresaId): ?ZapSignService { return null; }
            protected function resolverDocuSign(int $empresaId): ?DocuSignService { return null; }
        };

        $this->assertSame(0, $this->runCommand($command));

        $assinatura->refresh();
        $this->assertNotNull($assinadoEmPersistidoPeloWebhook);
        $this->assertTrue(
            $assinadoEmPersistidoPeloWebhook->equalTo($assinatura->assinado_em),
            'o cron nao deveria sobrescrever o assinado_em ja gravado pelo webhook'
        );

        $qtdHistorico = $documento->historicos()->get()
            ->filter(fn ($h) => str_contains(mb_strtolower($h->acao), 'assinad'))
            ->count();
        $this->assertSame(1, $qtdHistorico, 'o cron nao deveria duplicar o historico ja registrado pelo webhook durante a corrida');
    }

    public function test_provider_sem_consulta_implementada_e_pulado_com_log_sem_quebrar_o_comando(): void
    {
        $documento = $this->documentoEnviado(['titulo' => 'Termo provedor desconhecido']);
        $assinatura = DocumentoAssinatura::create([
            'documento_id' => $documento->id,
            'provider' => 'assinafy-inexistente',
            'provider_envelope_id' => 'xyz-1',
            'status' => DocumentoAssinatura::STATUS_ENVIADO,
            'signatarios' => [],
        ]);

        Log::shouldReceive('warning')
            ->withArgs(function (string $mensagem, array $contexto = []) use ($assinatura) {
                return str_contains(mb_strtolower($mensagem), 'provider')
                    && ($contexto['documento_id'] ?? null) === $assinatura->documento_id;
            })
            ->atLeast()->once();
        Log::shouldReceive('info')->withAnyArgs();
        Log::shouldReceive('error')->withAnyArgs();

        $command = new class extends SincronizarStatusAssinaturas {
            protected function resolverClickSign(int $empresaId): ?ClickSignService { return null; }
            protected function resolverZapSign(int $empresaId): ?ZapSignService { return null; }
            protected function resolverDocuSign(int $empresaId): ?DocuSignService { return null; }
        };

        $exitCode = $this->runCommand($command);

        $this->assertSame(0, $exitCode);
        $this->assertSame(DocumentoAssinatura::STATUS_ENVIADO, $assinatura->fresh()->status);
    }
}
