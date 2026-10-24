<?php

namespace Tests\Feature\NotificacaoExtrajudicial;

use App\Mail\DigestDiarioMail;
use App\Models\Assinatura;
use App\Models\ConfiguracaoSaas;
use App\Models\Documento;
use App\Models\DocumentoArDigitalEnvio;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Notificacao;
use App\Models\NotificacaoExtrajudicial;
use App\Models\Plano;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\NotificacaoExtrajudicialAvisoService;
use App\Services\NotificacaoExtrajudicialSyncService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * L3 -- avisos internos no sino da notificacao extrajudicial.
 *
 * O defeito que estes testes eliminam: a notificacao era entregue, aberta,
 * dava erro ou vencia o prazo e ninguem no escritorio ficava sabendo -- so
 * quem abrisse a tela e olhasse. O sino ja existia e ja era alimentado por
 * outros modulos; faltava ligar este.
 *
 * Duas coisas sao verificadas aqui alem do "criou o aviso": o DEEP LINK
 * (sem ele o sino jogava o usuario no /dashboard) e o DEDUPE do alerta de
 * prazo (sem ele o comando diario reenvia o mesmo aviso todo dia ate a
 * pessoa aprender a ignorar o sino).
 */
class AvisosTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    /** Quem criou a notificacao -- owner, e o fallback quando nao ha equipe. */
    private User $criador;

    private User $responsavel;

    private User $equipeA;

    private User $equipeB;

    private Documento $documento;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Data congelada: os limiares sao contados de "hoje" e um teste que
        // roda a meia-noite nao pode virar vermelho por causa disso.
        Carbon::setTestNow(Carbon::parse('2026-09-08 09:00:00'));

        // O corte dos avisos (a data em que o modulo entrou no ar) fica ANTES
        // do mundo congelado da suite: aqui todo acontecimento e novo, e os
        // testes falam do comportamento normal. Os dois testes do corte o
        // reposicionam por conta propria.
        config(['notificacoes_extrajudiciais.avisos_a_partir_de' => '2026-08-01']);

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Avisos',
            'cnpj' => '93.000.000/0001-00',
            'email' => 'avisos@exemplo.test',
            'ativo' => true,
        ]);

        $this->criador = $this->criarUsuario(owner: true);
        $this->responsavel = $this->criarUsuario();
        $this->equipeA = $this->criarUsuario();
        $this->equipeB = $this->criarUsuario();

        $this->documento = Documento::create([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Notificação extrajudicial modelo',
            'status' => 'em_execucao',
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => "documentos/{$this->empresa->id}/notificacao.pdf",
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Usuario da empresa. Quem nao e owner entra num grupo com
     * `notificacoes.receber` -- o mesmo crivo dos avisos que ja existem.
     */
    private function criarUsuario(bool $owner = false): User
    {
        $this->seq++;

        $grupoId = null;
        if (! $owner) {
            $grupo = Grupo::forceCreate([
                'nome' => "Grupo Avisos {$this->seq}",
                'empresa_id' => $this->empresa->id,
                'ativo' => true,
            ]);
            $grupo->habilidades()->attach(
                Habilidade::firstOrCreate(['nome' => 'notificacoes.receber'])->id
            );
            $grupoId = $grupo->id;
        }

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);

        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => $owner,
            'grupo_id' => $grupoId,
            'ativo' => true,
        ]);

        return $user;
    }

    /**
     * Notificacao com envio AR vinculado, responsavel e dois membros de equipe.
     *
     * @return array{0: DocumentoArDigitalEnvio, 1: NotificacaoExtrajudicial}
     */
    private function criarNotificacao(
        string $destStatus = 'entregue',
        string $regra = 'contado_envio',
        ?int $prazoDias = null,
        ?string $entregueEm = '2026-09-01T10:00:00-03:00',
        ?string $visualizadoEm = null,
        ?string $dataLimite = null,
        bool $comEquipe = true,
        bool $encerrada = false,
        ?DocumentoArDigitalEnvio $envio = null,
        ?string $laudoUrl = null,
    ): array {
        $this->seq++;

        $destinatario = [
            'nome' => 'Fulano de Tal',
            'email' => "destinatario{$this->seq}@exemplo.test",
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

        // Envio proprio, ou mais um destinatario num envio que ja existe --
        // e assim que um unico envio vira N notificacoes no laco do sync.
        if ($envio === null) {
            $envio = DocumentoArDigitalEnvio::create([
                'documento_id' => $this->documento->id,
                'empresa_id' => $this->empresa->id,
                'identificador_cliente' => "envio-aviso-{$this->seq}",
                'assunto' => 'Notificação extrajudicial',
                'corpo' => 'Segue notificação.',
                'status' => DocumentoArDigitalEnvio::STATUS_ENVIADO,
                'enviado_em' => '2026-09-01 09:00:00',
                'destinatarios' => [$destinatario],
            ]);
        } else {
            $envio->update([
                'destinatarios' => array_merge($envio->destinatarios ?? [], [$destinatario]),
            ]);
        }

        $notificacao = NotificacaoExtrajudicial::create([
            'empresa_id' => $this->empresa->id,
            'referencia' => sprintf('NTF-2026-%03d', $this->seq),
            'ano' => 2026,
            'tipo' => 'AR Digital',
            'documento_id' => $this->documento->id,
            'ar_digital_envio_id' => $envio->id,
            'destinatario_nome' => 'Fulano de Tal',
            'destinatario_email' => $destinatario['email'],
            'responsavel_id' => $comEquipe ? $this->responsavel->id : null,
            'prazo_regra' => $regra,
            'prazo_dias' => $prazoDias,
            'data_limite' => $dataLimite,
            'status_tecnico' => NotificacaoExtrajudicial::STATUS_TECNICO_ENVIADA,
            'status_tecnico_atualizado_em' => now(),
            'created_by' => $this->criador->id,
            'encerrada_em' => $encerrada ? now() : null,
            'encerrada_por_id' => $encerrada ? $this->criador->id : null,
        ]);

        if ($comEquipe) {
            $notificacao->equipe()->attach([$this->equipeA->id, $this->equipeB->id]);
        }

        return [$envio, $notificacao];
    }

    /** O sync com o gancho de avisos ligado -- exatamente como as tres portas fazem. */
    private function sincronizar(DocumentoArDigitalEnvio $envio): void
    {
        NotificacaoExtrajudicialSyncService::sincronizar(
            $envio->fresh(),
            NotificacaoExtrajudicialAvisoService::aoSincronizar(...)
        );
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, Notificacao> */
    private function avisosDe(NotificacaoExtrajudicial $n)
    {
        return Notificacao::where('notificacao_extrajudicial_id', $n->id)->get();
    }

    // ------------------------------------------------------------ deep link

    public function test_deep_link_abre_a_tela_de_detalhes_da_notificacao(): void
    {
        [, $n] = $this->criarNotificacao();

        $aviso = Notificacao::create([
            'empresa_id' => $this->empresa->id,
            'user_id' => $this->responsavel->id,
            'notificacao_extrajudicial_id' => $n->id,
            'admin' => false,
            'tipo' => NotificacaoExtrajudicialAvisoService::TIPO_ENTREGUE,
            'titulo' => 'Aviso',
            'mensagem' => 'Mensagem',
            'lida' => false,
        ]);

        $this->assertSame("/notificacoes-extrajudiciais/{$n->id}", $aviso->deep_link);
    }

    // ---------------------------------------------------------- gancho sync

    public function test_entrega_confirmada_avisa_responsavel_e_equipe_uma_vez_so(): void
    {
        [$envio, $n] = $this->criarNotificacao(destStatus: 'entregue');

        $this->sincronizar($envio);

        $avisos = $this->avisosDe($n);
        $this->assertCount(3, $avisos);
        $this->assertEqualsCanonicalizing(
            [$this->responsavel->id, $this->equipeA->id, $this->equipeB->id],
            $avisos->pluck('user_id')->all()
        );

        $primeiro = $avisos->first();
        $this->assertSame(NotificacaoExtrajudicialAvisoService::TIPO_ENTREGUE, $primeiro->tipo);
        $this->assertSame($this->empresa->id, $primeiro->empresa_id);
        $this->assertFalse($primeiro->lida);
        $this->assertStringContainsString($n->referencia, $primeiro->titulo);
        $this->assertSame("/notificacoes-extrajudiciais/{$n->id}", $primeiro->deep_link);

        // Segundo sync: o status ja andou, nao ha transicao nova -- nenhum aviso novo.
        $this->sincronizar($envio->fresh());
        $this->assertCount(3, $this->avisosDe($n));
    }

    public function test_abertura_e_erro_tem_tipo_proprio(): void
    {
        [$envioAberta, $aberta] = $this->criarNotificacao(
            destStatus: 'visualizado',
            visualizadoEm: '2026-09-02T11:00:00-03:00',
        );
        [$envioErro, $erro] = $this->criarNotificacao(destStatus: 'erro', entregueEm: null);

        $this->sincronizar($envioAberta);
        $this->sincronizar($envioErro);

        $this->assertSame(
            [NotificacaoExtrajudicialAvisoService::TIPO_ABERTA],
            $this->avisosDe($aberta)->pluck('tipo')->unique()->values()->all()
        );
        $this->assertSame(
            [NotificacaoExtrajudicialAvisoService::TIPO_ERRO],
            $this->avisosDe($erro)->pluck('tipo')->unique()->values()->all()
        );
    }

    /**
     * O laudo de entrega -- a lacuna que so aparece na pratica: como
     * `GreenSignService::sincronizarEnvio` para de consultar quem ja esta
     * "visualizado", a URL do laudo quase sempre chega pelo botao "Baixar
     * laudo", e ate aqui ninguem era avisado de que o comprovante ficou
     * pronto.
     */
    public function test_laudo_disponibilizado_avisa_pelo_tipo_proprio(): void
    {
        [$envio, $n] = $this->criarNotificacao(
            destStatus: 'visualizado',
            visualizadoEm: '2026-09-02T11:00:00-03:00',
        );

        $this->sincronizar($envio);
        $avisosAntes = $this->avisosDe($n)->count();

        // O "Baixar laudo" grava a URL no envio; o sync roda logo depois.
        $dests = $envio->destinatarios;
        $dests[0]['laudo_url'] = 'https://laudos.greensign.test/laudo-1.pdf';
        $envio->destinatarios = $dests;
        $envio->save();

        $this->sincronizar($envio->fresh());

        $doLaudo = $this->avisosDe($n)
            ->where('tipo', NotificacaoExtrajudicialAvisoService::TIPO_LAUDO);

        // Enderecado, como todo aviso deste modulo: responsavel + equipe.
        $this->assertCount(3, $doLaudo);
        $this->assertEqualsCanonicalizing(
            [$this->responsavel->id, $this->equipeA->id, $this->equipeB->id],
            $doLaudo->pluck('user_id')->all()
        );
        $this->assertSame($avisosAntes + 3, $this->avisosDe($n)->count());

        $primeiro = $doLaudo->first();
        $this->assertStringContainsString($n->referencia, $primeiro->titulo);
        $this->assertSame("/notificacoes-extrajudiciais/{$n->id}", $primeiro->deep_link);
        // A URL do laudo e credencial de acesso ao comprovante: nao vaza pro sino.
        $this->assertStringNotContainsString('laudos.greensign.test', $primeiro->mensagem);

        // Terceira rodada, mesmo estado: nada novo.
        $this->sincronizar($envio->fresh());
        $this->assertSame($avisosAntes + 3, $this->avisosDe($n)->count());
    }

    // ------------------------------------------------- corte da base historica

    public function test_transicao_anterior_ao_corte_alinha_o_estado_sem_avisar(): void
    {
        // A primeira madrugada depois do deploy: o cron varre o envio
        // historico e detecta, pela primeira vez, uma entrega de semanas
        // atras. O estado TEM de ficar correto; o aviso e que nao sai --
        // ninguem quer acordar com dezenas de avisos sobre o que ja sabe.
        config(['notificacoes_extrajudiciais.avisos_a_partir_de' => '2026-09-05']);

        [$envio, $n] = $this->criarNotificacao(
            destStatus: 'entregue',
            entregueEm: '2026-08-20T10:00:00-03:00',
        );

        $this->sincronizar($envio);

        $n->refresh();
        $this->assertSame(NotificacaoExtrajudicial::STATUS_TECNICO_ENTREGUE, $n->status_tecnico);
        // A trilha da notificacao registra o alinhamento: silencio e do sino,
        // nao do historico.
        $this->assertTrue(
            $n->eventos()->where('tipo_evento', NotificacaoExtrajudicialSyncService::EVENTO_ENTREGA_CONFIRMADA)->exists()
        );
        $this->assertCount(0, $this->avisosDe($n));
    }

    public function test_transicao_posterior_ao_corte_avisa_normalmente(): void
    {
        // O dia seguinte: entrega de verdade, aviso de verdade.
        config(['notificacoes_extrajudiciais.avisos_a_partir_de' => '2026-09-05']);

        [$envio, $n] = $this->criarNotificacao(
            destStatus: 'entregue',
            entregueEm: '2026-09-07T10:00:00-03:00',
        );

        $this->sincronizar($envio);

        $this->assertCount(3, $this->avisosDe($n));
    }

    public function test_transicao_sem_marco_no_envio_continua_avisando(): void
    {
        // Sem carimbo nao da para dizer que e velha -- e perder um evento real
        // por causa da mitigacao seria pior que o backlog que ela evita.
        config(['notificacoes_extrajudiciais.avisos_a_partir_de' => '2026-09-05']);

        [$envio, $n] = $this->criarNotificacao(destStatus: 'entregue', entregueEm: null);

        $this->sincronizar($envio);

        $this->assertCount(3, $this->avisosDe($n));
    }

    /**
     * A unica excecao consciente ao "sem carimbo, avisa" logo acima: a
     * GreenSign nao carimba o laudo, so devolve a URL. Se todo laudo que a
     * base historica ja tinha guardado no array do envio virasse aviso, a
     * primeira madrugada depois do deploy seria exatamente a avalanche que o
     * corte existe para evitar -- entao vale a abertura/entrega, que e o piso
     * da data do laudo. O evento na trilha continua saindo.
     */
    public function test_laudo_de_notificacao_anterior_ao_corte_nao_avisa(): void
    {
        config(['notificacoes_extrajudiciais.avisos_a_partir_de' => '2026-09-05']);

        [$envio, $n] = $this->criarNotificacao(
            destStatus: 'visualizado',
            visualizadoEm: '2026-08-20T11:00:00-03:00',
            laudoUrl: 'https://laudos.greensign.test/laudo-1.pdf',
        );

        $this->sincronizar($envio);

        $this->assertCount(0, $this->avisosDe($n));
        $this->assertTrue(
            $n->eventos()
                ->where('tipo_evento', NotificacaoExtrajudicialSyncService::EVENTO_LAUDO_DISPONIBILIZADO)
                ->exists()
        );
    }

    public function test_laudo_de_notificacao_posterior_ao_corte_avisa(): void
    {
        config(['notificacoes_extrajudiciais.avisos_a_partir_de' => '2026-09-05']);

        [$envio, $n] = $this->criarNotificacao(
            destStatus: 'visualizado',
            visualizadoEm: '2026-09-07T11:00:00-03:00',
            laudoUrl: 'https://laudos.greensign.test/laudo-1.pdf',
        );

        $this->sincronizar($envio);

        $this->assertCount(
            3,
            $this->avisosDe($n)->where('tipo', NotificacaoExtrajudicialAvisoService::TIPO_LAUDO)
        );
    }

    public function test_prazo_vencido_antes_do_corte_nao_alerta_e_o_de_depois_alerta(): void
    {
        // O backfill de `data_limite` acende prazos que venceram ha meses. O
        // aviso "o prazo venceu em <data>" para uma data anterior ao corte e
        // exatamente o ruido que derruba a credibilidade do sino no dia 1.
        config(['notificacoes_extrajudiciais.avisos_a_partir_de' => '2026-09-05']);

        [, $antiga] = $this->criarNotificacao(
            destStatus: 'enviado',
            entregueEm: null,
            dataLimite: '2026-07-15',
        );
        [, $recente] = $this->criarNotificacao(
            destStatus: 'enviado',
            entregueEm: null,
            dataLimite: '2026-09-06',
        );

        $this->artisan('notificacoes-extrajudiciais:alertar-prazos')->assertSuccessful();

        $this->assertCount(0, $this->avisosDe($antiga));
        $this->assertCount(3, $this->avisosDe($recente));
    }

    public function test_prazo_iniciado_pela_entrega_nao_vira_um_segundo_aviso(): void
    {
        // Entrega + backfill de data_limite = dois eventos na trilha, mas um
        // aviso so: "o prazo comecou" e a mesma noticia que "foi entregue".
        [$envio, $n] = $this->criarNotificacao(regra: 'contado_entrega', prazoDias: 10);

        $this->sincronizar($envio);

        $this->assertNotNull($n->fresh()->data_limite);
        $this->assertCount(3, $this->avisosDe($n));
    }

    public function test_sem_responsavel_e_sem_equipe_avisa_quem_criou(): void
    {
        [$envio, $n] = $this->criarNotificacao(comEquipe: false);

        $this->sincronizar($envio);

        $avisos = $this->avisosDe($n);
        $this->assertCount(1, $avisos);
        $this->assertSame($this->criador->id, $avisos->first()->user_id);
    }

    // ---------------------------------------------------- isolamento da falha

    /**
     * O agravante que faz o isolamento ser obrigatorio: a transicao de
     * `status_tecnico` e salva ANTES do callback e o sync e idempotente --
     * na proxima rodada nao ha mais transicao a detectar. Sem isolar, quem
     * ficou depois do destinatario que estourou fica sem aviso PARA SEMPRE,
     * sem nova tentativa.
     */
    public function test_falha_ao_avisar_um_destinatario_nao_impede_os_outros(): void
    {
        [$envio, $n] = $this->criarNotificacao(destStatus: 'entregue');

        // O do meio da fila (responsavel, equipeA, equipeB) estoura.
        Notificacao::creating(function (Notificacao $aviso) {
            if ((int) $aviso->user_id === $this->equipeA->id) {
                throw new \RuntimeException('falha simulada ao gravar o aviso');
            }
        });

        $this->sincronizar($envio);

        $this->assertEqualsCanonicalizing(
            [$this->responsavel->id, $this->equipeB->id],
            $this->avisosDe($n)->pluck('user_id')->all()
        );

        // E a transicao continua salva: o sync nao repete a tentativa.
        $this->assertSame(
            NotificacaoExtrajudicial::STATUS_TECNICO_ENTREGUE,
            $n->fresh()->status_tecnico
        );
    }

    public function test_falha_no_aviso_de_uma_notificacao_nao_impede_as_demais_do_mesmo_envio(): void
    {
        // Um envio, dois destinatarios = duas notificacoes no mesmo laco.
        [$envio, $primeira] = $this->criarNotificacao(destStatus: 'entregue');
        [, $segunda] = $this->criarNotificacao(destStatus: 'entregue', envio: $envio);

        Notificacao::creating(function (Notificacao $aviso) use ($primeira) {
            if ((int) $aviso->notificacao_extrajudicial_id === $primeira->id) {
                throw new \RuntimeException('falha simulada ao gravar o aviso');
            }
        });

        $this->sincronizar($envio);

        $this->assertCount(0, $this->avisosDe($primeira));
        $this->assertCount(3, $this->avisosDe($segunda));
        $this->assertSame(
            NotificacaoExtrajudicial::STATUS_TECNICO_ENTREGUE,
            $segunda->fresh()->status_tecnico
        );
    }

    // ------------------------------------------------------ disparos da tela

    public function test_retorno_registrado_avisa_a_equipe(): void
    {
        [, $n] = $this->criarNotificacao();
        Sanctum::actingAs($this->criador);

        $this->postJson(
            "/api/empresa/notificacoes-extrajudiciais/{$n->id}/retorno",
            ['status_retorno' => 'recebido'],
            ['X-Empresa-Id' => (string) $this->empresa->id]
        )->assertOk();

        $avisos = $this->avisosDe($n);
        $this->assertCount(3, $avisos);
        $this->assertSame(NotificacaoExtrajudicialAvisoService::TIPO_RETORNO, $avisos->first()->tipo);
    }

    public function test_cumprimento_avisa_no_parcial_e_no_descumprimento_mas_nao_no_integral(): void
    {
        Sanctum::actingAs($this->criador);
        $cabecalhos = ['X-Empresa-Id' => (string) $this->empresa->id];

        [, $integral] = $this->criarNotificacao();
        $this->postJson(
            "/api/empresa/notificacoes-extrajudiciais/{$integral->id}/cumprimento",
            ['status_cumprimento' => 'integral'],
            $cabecalhos
        )->assertOk();
        $this->assertCount(0, $this->avisosDe($integral));

        [, $parcial] = $this->criarNotificacao();
        $this->postJson(
            "/api/empresa/notificacoes-extrajudiciais/{$parcial->id}/cumprimento",
            ['status_cumprimento' => 'parcial'],
            $cabecalhos
        )->assertOk();
        $this->assertCount(3, $this->avisosDe($parcial));
        $this->assertSame(
            NotificacaoExtrajudicialAvisoService::TIPO_CUMPRIMENTO,
            $this->avisosDe($parcial)->first()->tipo
        );

        [, $naoCumprida] = $this->criarNotificacao();
        $this->postJson(
            "/api/empresa/notificacoes-extrajudiciais/{$naoCumprida->id}/cumprimento",
            ['status_cumprimento' => NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_NAO_CUMPRIDA],
            $cabecalhos
        )->assertOk();
        $this->assertCount(3, $this->avisosDe($naoCumprida));
    }

    // ------------------------------------------------------- alerta de prazo

    /** @return array<int, NotificacaoExtrajudicial> dias ate o limite => notificacao */
    private function notificacoesEm(array $dias): array
    {
        $mapa = [];
        foreach ($dias as $d) {
            [, $n] = $this->criarNotificacao(
                destStatus: 'enviado',
                entregueEm: null,
                dataLimite: Carbon::today()->copy()->addDays($d)->toDateString(),
            );
            $mapa[$d] = $n;
        }

        return $mapa;
    }

    public function test_comando_de_prazos_avisa_em_cada_limiar_uma_unica_vez(): void
    {
        $mapa = $this->notificacoesEm([5, 3, 1, 0, -1]);

        $this->artisan('notificacoes-extrajudiciais:alertar-prazos')->assertSuccessful();
        // Rodar de novo (cron duplicado, reprocessamento) nao pode duplicar nada.
        $this->artisan('notificacoes-extrajudiciais:alertar-prazos')->assertSuccessful();

        // O aviso da vencida sai uma vez so, com o limiar -1 -- nao "-7", "-30".
        $esperado = [5 => 5, 3 => 3, 1 => 1, 0 => 0, -1 => -1];

        foreach ($esperado as $diasAte => $limiar) {
            $avisos = $this->avisosDe($mapa[$diasAte]);

            $this->assertCount(3, $avisos, "notificacao a {$diasAte} dia(s) do limite");
            $this->assertSame(
                [NotificacaoExtrajudicialAvisoService::TIPO_PRAZO],
                $avisos->pluck('tipo')->unique()->values()->all()
            );
            $this->assertSame(
                [$limiar],
                $avisos->pluck('dias_antes_vencimento')->unique()->values()->all()
            );
        }
    }

    public function test_comando_de_prazos_ignora_dias_fora_dos_limiares(): void
    {
        $mapa = $this->notificacoesEm([4, 2]);

        $this->artisan('notificacoes-extrajudiciais:alertar-prazos')->assertSuccessful();

        $this->assertCount(0, $this->avisosDe($mapa[4]));
        $this->assertCount(0, $this->avisosDe($mapa[2]));
    }

    public function test_limiares_da_empresa_substituem_o_padrao_mas_nao_o_vencimento(): void
    {
        $this->empresa->update([
            'alertas_config' => ['notificacoes_extrajudiciais' => ['dias' => [2]]],
        ]);

        $mapa = $this->notificacoesEm([5, 2, 0, -1]);

        $this->artisan('notificacoes-extrajudiciais:alertar-prazos')->assertSuccessful();

        // 5 saiu porque a empresa trocou os limiares...
        $this->assertCount(0, $this->avisosDe($mapa[5]));
        $this->assertCount(3, $this->avisosDe($mapa[2]));
        // ...mas "vence hoje" e "venceu" nao sao configuraveis.
        $this->assertCount(3, $this->avisosDe($mapa[0]));
        $this->assertCount(3, $this->avisosDe($mapa[-1]));
    }

    /**
     * Empresa sem `alertas_config` nenhum -- o estado da maioria das empresas.
     * Ausencia de config nao pode significar ausencia de aviso.
     */
    public function test_alertas_config_nulo_usa_os_limiares_padrao(): void
    {
        $this->assertNull($this->empresa->alertas_config);

        $mapa = $this->notificacoesEm([5, 4, 3, 1, 0, -1]);

        $this->artisan('notificacoes-extrajudiciais:alertar-prazos')->assertSuccessful();

        foreach ([5, 3, 1, 0, -1] as $dia) {
            $this->assertCount(3, $this->avisosDe($mapa[$dia]), "limiar {$dia}");
        }
        $this->assertCount(0, $this->avisosDe($mapa[4]));
    }

    /**
     * `alertas_config = []` e config vazia, nao config zerada: nao ha nada
     * dito sobre este modulo, entao vale o padrao.
     */
    public function test_alertas_config_vazio_usa_os_limiares_padrao(): void
    {
        $this->empresa->update(['alertas_config' => []]);

        $mapa = $this->notificacoesEm([5, 4, 0, -1]);

        $this->artisan('notificacoes-extrajudiciais:alertar-prazos')->assertSuccessful();

        $this->assertCount(3, $this->avisosDe($mapa[5]));
        $this->assertCount(0, $this->avisosDe($mapa[4]));
        $this->assertCount(3, $this->avisosDe($mapa[0]));
        $this->assertCount(3, $this->avisosDe($mapa[-1]));
    }

    /**
     * Config parcial: a chave do modulo existe mas nao traz `dias` -- cai no
     * padrao, sem apagar aviso nenhum. E `dias: []` e o unico jeito de a
     * empresa dizer "so me avise no vencimento": os limiares customizados
     * somem, os obrigatorios (0 e -1) ficam.
     */
    public function test_alertas_config_parcial_completa_com_o_padrao_e_mantem_os_obrigatorios(): void
    {
        $this->empresa->update([
            'alertas_config' => ['notificacoes_extrajudiciais' => ['ativo' => true]],
        ]);

        $semDias = $this->notificacoesEm([5, 3, 1, 0]);

        $this->artisan('notificacoes-extrajudiciais:alertar-prazos')->assertSuccessful();

        foreach ([5, 3, 1, 0] as $dia) {
            $this->assertCount(3, $this->avisosDe($semDias[$dia]), "sem dias, limiar {$dia}");
        }

        $this->empresa->update([
            'alertas_config' => ['notificacoes_extrajudiciais' => ['dias' => []]],
        ]);

        $diasVazio = $this->notificacoesEm([5, 3, 1, 0, -1]);

        $this->artisan('notificacoes-extrajudiciais:alertar-prazos')->assertSuccessful();

        foreach ([5, 3, 1] as $dia) {
            $this->assertCount(0, $this->avisosDe($diasVazio[$dia]), "dias vazio, limiar {$dia}");
        }
        $this->assertCount(3, $this->avisosDe($diasVazio[0]));
        $this->assertCount(3, $this->avisosDe($diasVazio[-1]));
    }

    public function test_comando_de_prazos_nao_toca_notificacao_encerrada(): void
    {
        [, $encerrada] = $this->criarNotificacao(
            destStatus: 'enviado',
            entregueEm: null,
            dataLimite: Carbon::today()->toDateString(),
            encerrada: true,
        );

        $this->artisan('notificacoes-extrajudiciais:alertar-prazos')->assertSuccessful();

        $this->assertCount(0, $this->avisosDe($encerrada));
    }

    // ------------------------------------------------------- digest diario

    /**
     * O digest so sai com SMTP configurado -- sem isto o comando aborta antes
     * de escolher destinatario e o teste passaria por engano.
     */
    private function prepararEmail(): void
    {
        Mail::fake();

        ConfiguracaoSaas::getConfig()->forceFill([
            'nome_sistema' => 'NoJurídico',
            'mail_host' => 'smtp.teste.invalid',
            'mail_port' => 587,
            'mail_from_address' => 'nao-responda@teste.invalid',
            'mail_from_name' => 'NoJurídico',
        ])->save();
    }

    /** Plano ativo com exatamente estes modulos. */
    private function planoCom(array $modulos): void
    {
        $plano = Plano::create([
            'nome' => 'Plano Avisos',
            'valor' => 100,
            'duracao' => 12,
            'modulos' => $modulos,
            'ativo' => true,
        ]);

        Assinatura::create([
            'plano_id' => $plano->id,
            'empresa_id' => $this->empresa->id,
            'data_inicio' => now()->subMonth(),
            'data_fim' => now()->addMonth(),
            'ativo' => true,
            'valor_plano' => 100,
        ]);
    }

    private function avisoDePrazo(NotificacaoExtrajudicial $n): Notificacao
    {
        return Notificacao::create([
            'empresa_id' => $this->empresa->id,
            'user_id' => $this->responsavel->id,
            'notificacao_extrajudicial_id' => $n->id,
            'dias_antes_vencimento' => 5,
            'admin' => false,
            'tipo' => NotificacaoExtrajudicialAvisoService::TIPO_PRAZO,
            'titulo' => 'Prazo da NTF vence em 5 dias',
            'mensagem' => 'Providencia pendente.',
            'lida' => false,
        ]);
    }

    /**
     * O aviso deste modulo caia no `default => 'Aviso'` do digest: o usuario
     * lia "Aviso" no e-mail sem saber de que modulo veio, enquanto certidao,
     * procuracao e societario chegavam nomeados.
     */
    public function test_digest_nomeia_o_aviso_de_notificacao_extrajudicial(): void
    {
        $this->prepararEmail();

        [, $n] = $this->criarNotificacao();
        $this->avisoDePrazo($n);

        $this->artisan('notificacoes:enviar-digest-diario')->assertExitCode(0);

        Mail::assertSent(DigestDiarioMail::class, function (DigestDiarioMail $mail) use ($n) {
            if (! $mail->hasTo($this->responsavel->email)) {
                return false;
            }

            $item = collect($mail->itens)->firstWhere('categoria', 'Notificação extrajudicial');

            return $item !== null
                && $item['deep_link'] === "/notificacoes-extrajudiciais/{$n->id}";
        });
    }

    /**
     * Plano sem `greensign`: o aviso e marcado como processado, mas nao vira
     * e-mail -- a mesma rede de seguranca que certidao/procuracao/societario
     * ja tinham para a empresa que trocou de plano depois do aviso existir.
     */
    public function test_digest_ignora_o_modulo_fora_do_plano(): void
    {
        $this->prepararEmail();
        $this->planoCom(['contratos']);

        [, $n] = $this->criarNotificacao();
        $aviso = $this->avisoDePrazo($n);

        $this->artisan('notificacoes:enviar-digest-diario')->assertExitCode(0);

        Mail::assertNotSent(DigestDiarioMail::class);
        $this->assertDatabaseHas('notificacoes', [
            'id' => $aviso->id,
            'email_enviado' => true,
        ]);
    }

    public function test_digest_manda_o_aviso_quando_o_plano_tem_greensign(): void
    {
        $this->prepararEmail();
        $this->planoCom(['contratos', 'greensign']);

        [, $n] = $this->criarNotificacao();
        $this->avisoDePrazo($n);

        $this->artisan('notificacoes:enviar-digest-diario')->assertExitCode(0);

        Mail::assertSent(
            DigestDiarioMail::class,
            fn (DigestDiarioMail $mail) => $mail->hasTo($this->responsavel->email)
        );
    }
}
