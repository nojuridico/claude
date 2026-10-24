<?php

namespace Tests\Feature\NotificacaoExtrajudicial;

use App\Models\Documento;
use App\Models\DocumentoArDigitalEnvio;
use App\Models\Empresa;
use App\Models\NotificacaoExtrajudicial;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\NotificacaoExtrajudicialSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * L1 -- sincronização GreenSign -> notificação extrajudicial.
 *
 * O status técnico da notificação (e o prazo contado da entrega/abertura)
 * precisam sair do array `destinatarios` do envio e virar coluna, senão o
 * filtro do Controle nunca acha "Entregue"/"Aberta" e o prazo nunca começa.
 */
class SincronizacaoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;
    private Documento $documento;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Notificacoes',
            'cnpj' => '92.000.000/0001-00',
            'email' => 'notificacoes@exemplo.test',
            'ativo' => true,
        ]);

        $this->user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->user->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => true,
            'grupo_id' => null,
            'ativo' => true,
        ]);

        $this->documento = Documento::create([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Notificação extrajudicial modelo',
            'status' => 'em_execucao',
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => "documentos/{$this->empresa->id}/notificacao.pdf",
        ]);
    }

    /**
     * @return array{0: DocumentoArDigitalEnvio, 1: NotificacaoExtrajudicial}
     */
    private function criarEnvioComNotificacao(
        string $regra = 'contado_envio',
        string $destStatus = 'entregue',
        ?int $prazoDias = null,
        ?string $entregueEm = '2026-09-01T10:00:00-03:00',
        ?string $visualizadoEm = null,
        string $emailDestinatario = 'destinatario@exemplo.test',
        ?string $emailNotificacao = null,
        string $statusTecnico = NotificacaoExtrajudicial::STATUS_TECNICO_ENVIADA,
        ?string $dataLimite = null,
        bool $encerrada = false,
        ?string $laudoUrl = null,
    ): array {
        $this->seq++;

        $destinatario = [
            'nome' => 'Fulano de Tal',
            'email' => $emailDestinatario,
            'status' => $destStatus,
        ];
        if ($entregueEm !== null) {
            $destinatario['entregue_em'] = $entregueEm;
        }
        if ($visualizadoEm !== null) {
            $destinatario['visualizado_em'] = $visualizadoEm;
        }
        if ($laudoUrl !== null) {
            $destinatario['laudo_url'] = $laudoUrl;
        }

        $envio = DocumentoArDigitalEnvio::create([
            'documento_id' => $this->documento->id,
            'empresa_id' => $this->empresa->id,
            'identificador_cliente' => "envio-{$this->seq}",
            'assunto' => 'Notificação extrajudicial',
            'corpo' => 'Segue notificação.',
            'status' => DocumentoArDigitalEnvio::STATUS_ENVIADO,
            'enviado_em' => '2026-09-01 09:00:00',
            'destinatarios' => [$destinatario],
        ]);

        $notificacao = NotificacaoExtrajudicial::create([
            'empresa_id' => $this->empresa->id,
            'referencia' => sprintf('NTF-2026-%03d', $this->seq),
            'ano' => 2026,
            'tipo' => 'AR Digital',
            'documento_id' => $this->documento->id,
            'ar_digital_envio_id' => $envio->id,
            'destinatario_nome' => 'Fulano de Tal',
            'destinatario_email' => $emailNotificacao ?? $emailDestinatario,
            'prazo_regra' => $regra,
            'prazo_dias' => $prazoDias,
            'data_limite' => $dataLimite,
            'status_tecnico' => $statusTecnico,
            'status_tecnico_atualizado_em' => now(),
            'created_by' => $this->user->id,
            'encerrada_em' => $encerrada ? now() : null,
            'encerrada_por_id' => $encerrada ? $this->user->id : null,
        ]);

        return [$envio, $notificacao];
    }

    public function test_entrega_persiste_status_e_evento(): void
    {
        [$envio, $n] = $this->criarEnvioComNotificacao(regra: 'contado_envio', destStatus: 'entregue');

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

        $n->refresh();
        $this->assertSame('entregue', $n->status_tecnico);
        $this->assertNotNull($n->status_tecnico_atualizado_em);
        $this->assertSame(1, $n->eventos()->where('tipo_evento', 'entrega_confirmada')->count());
    }

    public function test_visualizado_vira_aberta_e_nao_volta(): void
    {
        [$envio, $n] = $this->criarEnvioComNotificacao(
            regra: 'contado_envio',
            destStatus: 'visualizado',
            visualizadoEm: '2026-09-02T11:00:00-03:00',
        );

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

        $n->refresh();
        $this->assertSame('aberta', $n->status_tecnico);
        $this->assertSame(1, $n->eventos()->where('tipo_evento', 'abertura_confirmada')->count());

        // A GreenSign volta a reportar "entregue" (status anterior): não regride.
        $dests = $envio->destinatarios;
        $dests[0]['status'] = 'entregue';
        $envio->destinatarios = $dests;
        $envio->save();

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

        $n->refresh();
        $this->assertSame('aberta', $n->status_tecnico);
        $this->assertSame(0, $n->eventos()->where('tipo_evento', 'entrega_confirmada')->count());
    }

    public function test_erro_no_destinatario_vira_com_erro(): void
    {
        [$envio, $n] = $this->criarEnvioComNotificacao(
            regra: 'contado_envio',
            destStatus: 'erro',
            entregueEm: null,
        );

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

        $n->refresh();
        $this->assertSame('com_erro', $n->status_tecnico);
        $this->assertSame(1, $n->eventos()->where('tipo_evento', 'erro_envio')->count());
    }

    public function test_erro_nao_rebaixa_quem_ja_foi_entregue(): void
    {
        [$envio, $n] = $this->criarEnvioComNotificacao(
            regra: 'contado_envio',
            destStatus: 'erro',
            entregueEm: null,
            statusTecnico: NotificacaoExtrajudicial::STATUS_TECNICO_ENTREGUE,
        );

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

        $n->refresh();
        $this->assertSame('entregue', $n->status_tecnico);
        $this->assertSame(0, $n->eventos()->where('tipo_evento', 'erro_envio')->count());
    }

    public function test_backfill_data_limite_contado_entrega(): void
    {
        [$envio, $n] = $this->criarEnvioComNotificacao(
            regra: 'contado_entrega',
            destStatus: 'entregue',
            prazoDias: 10,
            entregueEm: '2026-09-01T10:00:00-03:00',
        );

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

        $n->refresh();
        $this->assertSame('2026-09-11', $n->data_limite->toDateString());
        $this->assertSame(1, $n->eventos()->where('tipo_evento', 'prazo_iniciado')->count());

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

        $n->refresh();
        $this->assertSame('2026-09-11', $n->data_limite->toDateString());
        $this->assertSame(1, $n->eventos()->where('tipo_evento', 'prazo_iniciado')->count());
    }

    public function test_backfill_contado_abertura_usa_visualizado_em(): void
    {
        [$envio, $n] = $this->criarEnvioComNotificacao(
            regra: 'contado_abertura',
            destStatus: 'visualizado',
            prazoDias: 15,
            entregueEm: '2026-09-01T10:00:00-03:00',
            visualizadoEm: '2026-09-05T08:30:00-03:00',
        );

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

        $n->refresh();
        $this->assertSame('aberta', $n->status_tecnico);
        $this->assertSame('2026-09-20', $n->data_limite->toDateString());
        $this->assertSame(1, $n->eventos()->where('tipo_evento', 'prazo_iniciado')->count());
    }

    public function test_backfill_nao_sobrescreve_data_limite_existente(): void
    {
        [$envio, $n] = $this->criarEnvioComNotificacao(
            regra: 'contado_entrega',
            destStatus: 'entregue',
            prazoDias: 10,
            entregueEm: '2026-09-01T10:00:00-03:00',
            dataLimite: '2026-10-30',
        );

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

        $n->refresh();
        $this->assertSame('2026-10-30', $n->data_limite->toDateString());
        $this->assertSame(0, $n->eventos()->where('tipo_evento', 'prazo_iniciado')->count());
    }

    public function test_encerrada_nao_e_tocada(): void
    {
        [$envio, $n] = $this->criarEnvioComNotificacao(
            regra: 'contado_entrega',
            destStatus: 'entregue',
            prazoDias: 10,
            entregueEm: '2026-09-01T10:00:00-03:00',
            encerrada: true,
        );

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

        $n->refresh();
        $this->assertSame('enviada', $n->status_tecnico);
        $this->assertNull($n->data_limite);
        $this->assertSame(0, $n->eventos()->count());
    }

    public function test_idempotente_sem_evento_duplicado(): void
    {
        [$envio, $n] = $this->criarEnvioComNotificacao(
            regra: 'contado_entrega',
            destStatus: 'entregue',
            prazoDias: 10,
            entregueEm: '2026-09-01T10:00:00-03:00',
        );

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());
        $eventosPrimeiraRodada = $n->eventos()->count();

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

        $this->assertSame(2, $eventosPrimeiraRodada); // entrega_confirmada + prazo_iniciado
        $this->assertSame($eventosPrimeiraRodada, $n->eventos()->count());
    }

    /**
     * O laudo de entrega e o unico marco que nao tem coluna na notificacao --
     * so existe como `laudo_url` no array do envio. A trilha e a memoria dele.
     */
    public function test_laudo_disponibilizado_gera_evento_uma_vez_so(): void
    {
        [$envio, $n] = $this->criarEnvioComNotificacao(
            regra: 'contado_envio',
            destStatus: 'visualizado',
            visualizadoEm: '2026-09-02T11:00:00-03:00',
            laudoUrl: 'https://laudos.greensign.test/laudo-1.pdf',
        );

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());
        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

        $this->assertSame(
            1,
            $n->eventos()->where('tipo_evento', 'laudo_disponibilizado')->count()
        );
    }

    /**
     * O caminho real do laudo: `GreenSignService::sincronizarEnvio` para de
     * consultar quem ja esta "visualizado", entao a URL costuma chegar depois,
     * pelo botao "Baixar laudo". Sem esta deteccao, o laudo aparecia na tela e
     * ninguem era avisado.
     */
    public function test_laudo_que_chega_depois_da_abertura_e_detectado(): void
    {
        [$envio, $n] = $this->criarEnvioComNotificacao(
            regra: 'contado_envio',
            destStatus: 'visualizado',
            visualizadoEm: '2026-09-02T11:00:00-03:00',
        );

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());
        $this->assertSame(0, $n->eventos()->where('tipo_evento', 'laudo_disponibilizado')->count());

        $dests = $envio->destinatarios;
        $dests[0]['laudo_url'] = 'https://laudos.greensign.test/laudo-1.pdf';
        $envio->destinatarios = $dests;
        $envio->save();

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

        $this->assertSame(1, $n->eventos()->where('tipo_evento', 'laudo_disponibilizado')->count());
    }

    public function test_notificacao_encerrada_nao_ganha_evento_de_laudo(): void
    {
        [$envio, $n] = $this->criarEnvioComNotificacao(
            regra: 'contado_envio',
            destStatus: 'visualizado',
            visualizadoEm: '2026-09-02T11:00:00-03:00',
            encerrada: true,
            laudoUrl: 'https://laudos.greensign.test/laudo-1.pdf',
        );

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

        $this->assertSame(0, $n->eventos()->where('tipo_evento', 'laudo_disponibilizado')->count());
    }

    public function test_casamento_por_email_e_case_insensitive(): void
    {
        [$envio, $n] = $this->criarEnvioComNotificacao(
            regra: 'contado_envio',
            destStatus: 'entregue',
            emailDestinatario: 'Destinatario@Exemplo.test',
            emailNotificacao: ' destinatario@exemplo.TEST ',
        );

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

        $n->refresh();
        $this->assertSame('entregue', $n->status_tecnico);
        $this->assertSame(1, $n->eventos()->where('tipo_evento', 'entrega_confirmada')->count());
    }

    public function test_um_envio_para_varios_destinatarios_atualiza_cada_notificacao(): void
    {
        [$envio, $primeira] = $this->criarEnvioComNotificacao(
            regra: 'contado_envio',
            destStatus: 'entregue',
            emailDestinatario: 'um@exemplo.test',
        );

        $dests = $envio->destinatarios;
        $dests[] = ['nome' => 'Beltrano', 'email' => 'dois@exemplo.test', 'status' => 'visualizado', 'visualizado_em' => '2026-09-03T09:00:00-03:00'];
        $envio->destinatarios = $dests;
        $envio->save();

        $segunda = NotificacaoExtrajudicial::create([
            'empresa_id' => $this->empresa->id,
            'referencia' => 'NTF-2026-900',
            'ano' => 2026,
            'tipo' => 'AR Digital',
            'documento_id' => $this->documento->id,
            'ar_digital_envio_id' => $envio->id,
            'destinatario_nome' => 'Beltrano',
            'destinatario_email' => 'dois@exemplo.test',
            'prazo_regra' => 'contado_envio',
            'status_tecnico' => NotificacaoExtrajudicial::STATUS_TECNICO_ENVIADA,
            'status_tecnico_atualizado_em' => now(),
            'created_by' => $this->user->id,
        ]);

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());

        $this->assertSame('entregue', $primeira->refresh()->status_tecnico);
        $this->assertSame('aberta', $segunda->refresh()->status_tecnico);
    }

    public function test_callback_recebe_cada_transicao_real(): void
    {
        [$envio, $n] = $this->criarEnvioComNotificacao(
            regra: 'contado_entrega',
            destStatus: 'entregue',
            prazoDias: 10,
            entregueEm: '2026-09-01T10:00:00-03:00',
        );

        $vistos = [];
        NotificacaoExtrajudicialSyncService::sincronizar(
            $envio->fresh(),
            function (NotificacaoExtrajudicial $notificacao, string $evento) use (&$vistos, $n) {
                $this->assertSame($n->id, $notificacao->id);
                $vistos[] = $evento;
            }
        );

        $this->assertSame(['entrega_confirmada', 'prazo_iniciado'], $vistos);

        $vistosSegundaRodada = [];
        NotificacaoExtrajudicialSyncService::sincronizar(
            $envio->fresh(),
            function () use (&$vistosSegundaRodada) {
                $vistosSegundaRodada[] = true;
            }
        );

        $this->assertSame([], $vistosSegundaRodada);
    }

    public function test_filtro_do_controle_encontra_entregue_e_aberta(): void
    {
        [$envio, $entregue] = $this->criarEnvioComNotificacao(
            regra: 'contado_envio',
            destStatus: 'entregue',
            emailDestinatario: 'entregue@exemplo.test',
        );
        [$envio2, $aberta] = $this->criarEnvioComNotificacao(
            regra: 'contado_envio',
            destStatus: 'visualizado',
            visualizadoEm: '2026-09-04T12:00:00-03:00',
            emailDestinatario: 'aberta@exemplo.test',
        );

        NotificacaoExtrajudicialSyncService::sincronizar($envio->fresh());
        NotificacaoExtrajudicialSyncService::sincronizar($envio2->fresh());

        Sanctum::actingAs($this->user);
        $headers = ['X-Empresa-Id' => (string) $this->empresa->id];

        $resposta = $this->getJson('/api/empresa/notificacoes-extrajudiciais?status_tecnico=entregue', $headers);
        $resposta->assertOk();
        $ids = array_column($resposta->json('notificacoes'), 'id');
        $this->assertSame([$entregue->id], $ids);

        $resposta = $this->getJson('/api/empresa/notificacoes-extrajudiciais?status_tecnico=aberta', $headers);
        $resposta->assertOk();
        $ids = array_column($resposta->json('notificacoes'), 'id');
        $this->assertSame([$aberta->id], $ids);
    }
}
