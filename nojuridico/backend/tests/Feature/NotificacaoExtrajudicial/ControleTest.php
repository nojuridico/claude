<?php

namespace Tests\Feature\NotificacaoExtrajudicial;

use App\Models\Documento;
use App\Models\DocumentoArDigitalEnvio;
use App\Models\Empresa;
use App\Models\NotificacaoExtrajudicial;
use App\Models\User;
use App\Models\UserEmpresa;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * L7 -- a tela de Controle deixa de ser so uma lista: ordenacao por coluna,
 * busca que alcanca o assunto do e-mail, exportacao (PDF no servidor, XLSX no
 * cliente a partir do mesmo endpoint) e download em lote dos documentos.
 *
 * Tres invariantes ficam fixadas aqui:
 *
 * 1. `ordenar` fora da whitelist e IGNORADO (cai no default), nunca erro --
 *    quem monta a URL na mao ou guarda um link antigo continua vendo a lista.
 * 2. A janela do "vencendo em breve" e a limiar CONFIGURADA da empresa, a
 *    mesma que o dashboard conta e que o sino usa. Tres leituras diferentes da
 *    mesma configuracao e o defeito que este teste impede de voltar.
 * 3. Id de outra empresa no download em lote e ignorado em silencio: nao vaza
 *    o arquivo alheio e nao derruba o download inteiro de quem pediu certo.
 */
class ControleTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/empresa/notificacoes-extrajudiciais';

    private Empresa $empresa;

    private User $dono;

    private Documento $documento;

    private DocumentoArDigitalEnvio $envio;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Data congelada: "vencendo em breve" conta de hoje, e um teste que
        // roda a meia-noite nao pode virar vermelho por causa disso.
        Carbon::setTestNow(Carbon::parse('2026-09-08 09:00:00'));
        Storage::fake('public');

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Controle',
            'cnpj' => '97.555.555/0001-00',
            'email' => 'controle@exemplo.test',
            'ativo' => true,
        ]);

        $this->dono = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->dono->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);

        $this->documento = Documento::create([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Notificação extrajudicial',
            'status' => 'em_execucao',
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => "documentos/{$this->empresa->id}/notificacao.pdf",
        ]);
        Storage::disk('public')->put($this->documento->arquivo_path, "%PDF-1.4\nconteudo do documento");

        $this->envio = DocumentoArDigitalEnvio::create([
            'documento_id' => $this->documento->id,
            'empresa_id' => $this->empresa->id,
            'identificador_cliente' => 'envio-controle',
            'assunto' => 'Cobrança de aluguel em atraso',
            'corpo' => 'Segue notificação.',
            'status' => DocumentoArDigitalEnvio::STATUS_ENVIADO,
            'enviado_em' => now(),
            'destinatarios' => [[
                'nome' => 'Fulano de Tal',
                'email' => 'destinatario@exemplo.test',
                'status' => 'entregue',
                'laudo_url' => 'https://laudos.greensign.test/laudo-1.pdf',
            ]],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function criarNotificacao(array $atributos = []): NotificacaoExtrajudicial
    {
        $this->seq++;
        $criadoEm = $atributos['created_at'] ?? null;
        unset($atributos['created_at']);

        $n = NotificacaoExtrajudicial::create(array_merge([
            'empresa_id' => $this->empresa->id,
            'referencia' => sprintf('NTF-2026-%03d', 100 + $this->seq),
            'ano' => 2026,
            'tipo' => 'AR Digital',
            'documento_id' => $this->documento->id,
            'ar_digital_envio_id' => $this->envio->id,
            'destinatario_nome' => 'Fulano de Tal',
            'destinatario_email' => 'destinatario@exemplo.test',
            'providencia_exigida' => 'Pagar a parcela 1.',
            'prazo_regra' => 'contado_envio',
            'prazo_dias' => 10,
            'data_limite' => '2026-09-20',
            'status_tecnico' => NotificacaoExtrajudicial::STATUS_TECNICO_ENVIADA,
            'status_tecnico_atualizado_em' => now(),
            'status_retorno' => NotificacaoExtrajudicial::STATUS_RETORNO_NAO_RECEBIDO,
            'status_cumprimento' => NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_PENDENTE,
            'created_by' => $this->dono->id,
        ], $atributos));

        if ($criadoEm) {
            $n->created_at = $criadoEm;
            $n->save();
        }

        return $n;
    }

    /** @return array<string, string> */
    private function cabecalho(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    // ------------------------------------------------------------ ordenacao

    public function test_ordenar_por_data_limite_asc_e_desc_muda_a_primeira_linha(): void
    {
        $this->criarNotificacao(['referencia' => 'NTF-2026-MEIO', 'data_limite' => '2026-09-20']);
        $this->criarNotificacao(['referencia' => 'NTF-2026-CEDO', 'data_limite' => '2026-09-10']);
        $this->criarNotificacao(['referencia' => 'NTF-2026-TARDE', 'data_limite' => '2026-09-30']);

        Sanctum::actingAs($this->dono);

        $this->getJson(self::BASE . '?ordenar=data_limite&direcao=asc', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('notificacoes.0.referencia', 'NTF-2026-CEDO');

        $this->getJson(self::BASE . '?ordenar=data_limite&direcao=desc', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('notificacoes.0.referencia', 'NTF-2026-TARDE');
    }

    public function test_ordenar_por_referencia_e_destinatario(): void
    {
        $this->criarNotificacao(['referencia' => 'NTF-2026-B01', 'destinatario_nome' => 'Zuleica']);
        $this->criarNotificacao(['referencia' => 'NTF-2026-A01', 'destinatario_nome' => 'Amanda']);

        Sanctum::actingAs($this->dono);

        $this->getJson(self::BASE . '?ordenar=referencia&direcao=asc', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('notificacoes.0.referencia', 'NTF-2026-A01');

        $this->getJson(self::BASE . '?ordenar=destinatario_nome&direcao=desc', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('notificacoes.0.destinatario_nome', 'Zuleica');
    }

    public function test_ordenar_fora_da_whitelist_e_ignorado_e_usa_o_default(): void
    {
        // `destinatario_email` e coluna de verdade, mas nao esta na whitelist:
        // ordenar por ela seria expor a tabela inteira ao parametro da URL.
        $this->criarNotificacao([
            'referencia' => 'NTF-2026-ANTIGA',
            'destinatario_email' => 'aaa@exemplo.test',
            'created_at' => '2026-09-01 08:00:00',
        ]);
        $this->criarNotificacao([
            'referencia' => 'NTF-2026-NOVA',
            'destinatario_email' => 'zzz@exemplo.test',
            'created_at' => '2026-09-07 08:00:00',
        ]);

        Sanctum::actingAs($this->dono);

        // Coluna de fora e ignorada: cai no default `created_at` (mais recente
        // primeiro) -- e nao um 422 que esconderia a lista de quem pode ve-la.
        $this->getJson(self::BASE . '?ordenar=destinatario_email', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('notificacoes.0.referencia', 'NTF-2026-NOVA');

        // So a COLUNA cai no default; a direcao pedida continua valendo.
        $this->getJson(self::BASE . '?ordenar=destinatario_email&direcao=asc', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('notificacoes.0.referencia', 'NTF-2026-ANTIGA');

        $this->getJson(self::BASE . '?ordenar=' . urlencode('; DROP TABLE users'), $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('notificacoes.0.referencia', 'NTF-2026-NOVA');
        $this->assertDatabaseHas('users', ['id' => $this->dono->id]);
    }

    // ---------------------------------------------------------------- busca

    public function test_busca_encontra_por_trecho_do_assunto_do_email(): void
    {
        // O placeholder da tela ja prometia "assunto" -- so o backend nao
        // olhava para o envio vinculado.
        $outroEnvio = DocumentoArDigitalEnvio::create([
            'documento_id' => $this->documento->id,
            'empresa_id' => $this->empresa->id,
            'identificador_cliente' => 'envio-controle-2',
            'assunto' => 'Rescisão contratual imediata',
            'corpo' => 'Segue notificação.',
            'status' => DocumentoArDigitalEnvio::STATUS_ENVIADO,
            'enviado_em' => now(),
            'destinatarios' => [['nome' => 'Fulano de Tal', 'email' => 'destinatario@exemplo.test']],
        ]);

        $this->criarNotificacao(['referencia' => 'NTF-2026-ALUGUEL']);
        $this->criarNotificacao(['referencia' => 'NTF-2026-RESCISAO', 'ar_digital_envio_id' => $outroEnvio->id]);

        Sanctum::actingAs($this->dono);

        $this->getJson(self::BASE . '?busca=rescis', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('notificacoes.0.referencia', 'NTF-2026-RESCISAO');

        // A busca antiga (referencia/destinatario/documento) continua valendo.
        $this->getJson(self::BASE . '?busca=ALUGUEL', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('notificacoes.0.referencia', 'NTF-2026-ALUGUEL');
    }

    // ------------------------------------------------- filtros que faltavam

    public function test_prazo_vencendo_em_breve_usa_o_limiar_configurado_da_empresa(): void
    {
        // Sem config: limiar padrao 5. A de +6 dias fica de fora da janela.
        $this->criarNotificacao(['referencia' => 'NTF-2026-D05', 'data_limite' => '2026-09-13']); // +5
        $this->criarNotificacao(['referencia' => 'NTF-2026-D06', 'data_limite' => '2026-09-14']); // +6
        $this->criarNotificacao(['referencia' => 'NTF-2026-HOJE', 'data_limite' => '2026-09-08']);
        $this->criarNotificacao(['referencia' => 'NTF-2026-VELHA', 'data_limite' => '2026-09-01']);

        Sanctum::actingAs($this->dono);

        // Hoje (0) e o quinto dia entram; o sexto e o prazo esgotado, nao.
        $this->getJson(self::BASE . '?prazo=vencendo_em_breve', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('total', 2);

        // A empresa que pede aviso com 10 dias ve a MESMA janela do dashboard
        // e do sino -- nao um 5 fixo escondido no controller.
        $this->empresa->update([
            'alertas_config' => ['notificacoes_extrajudiciais' => ['dias' => [1, 10, 3]]],
        ]);

        $this->getJson(self::BASE . '?prazo=vencendo_em_breve', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('total', 3);
    }

    public function test_vencendo_em_breve_inclui_o_que_vence_hoje_e_bate_com_o_dashboard(): void
    {
        // A janela e INCLUSIVA nas duas pontas: hoje (0) e o ultimo dia
        // (limiar) contam. Excluir hoje esconderia do filtro exatamente as
        // mais urgentes -- que e o que "vencendo" quer dizer.
        $this->criarNotificacao(['referencia' => 'NTF-2026-HOJE', 'data_limite' => '2026-09-08']);
        $this->criarNotificacao(['referencia' => 'NTF-2026-D05', 'data_limite' => '2026-09-13']); // +5
        $this->criarNotificacao(['referencia' => 'NTF-2026-D06', 'data_limite' => '2026-09-14']); // +6
        $this->criarNotificacao(['referencia' => 'NTF-2026-VELHA', 'data_limite' => '2026-09-01']);

        Sanctum::actingAs($this->dono);

        $lista = $this->getJson(self::BASE . '?prazo=vencendo_em_breve', $this->cabecalho())->assertOk();
        $referencias = collect($lista->json('notificacoes'))->pluck('referencia')->all();

        $this->assertContains('NTF-2026-HOJE', $referencias);
        $this->assertContains('NTF-2026-D05', $referencias);
        $this->assertNotContains('NTF-2026-D06', $referencias);
        $this->assertNotContains('NTF-2026-VELHA', $referencias);

        // O numero do dashboard e a lista que o clique abre saem da MESMA
        // regra: se um contasse a janela e o outro os baldes exclusivos, o
        // usuario clicaria num 2 e cairia numa lista de 1.
        $this->getJson(self::BASE . '/dashboard', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('vencendo_em_breve_total', $lista->json('total'))
            ->assertJsonPath('vencendo_em_breve_total', 2)
            // Os baldes do donut continuam exclusivos (senao a rosca soma
            // mais que o total): "vence hoje" nao esta nos dois.
            ->assertJsonPath('prazos.vencendo_em_breve', 1)
            ->assertJsonPath('prazos.vencendo_hoje', 1);

        // E o recorte mais estreito continua existindo.
        $this->getJson(self::BASE . '?prazo=vencendo_hoje', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('notificacoes.0.referencia', 'NTF-2026-HOJE');
    }

    public function test_prazo_desconhecido_continua_sendo_ignorado(): void
    {
        $this->criarNotificacao();
        $this->criarNotificacao();

        Sanctum::actingAs($this->dono);

        // Ignorado quer dizer "traz tudo", nao "traz nada" nem 500.
        $this->getJson(self::BASE . '?prazo=inventado', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('total', 2);
    }

    public function test_detalhes_devolvem_o_limiar_configurado_da_empresa(): void
    {
        // O badge de prazo da tela de Detalhes pinta pelo limiar da empresa,
        // igual ao Controle e ao Dashboard. Sem o limiar no payload do
        // `show` ele voltaria a ter um numero proprio -- que e o defeito que
        // esta branch passou inteira eliminando.
        $n = $this->criarNotificacao();
        $this->empresa->update([
            'alertas_config' => ['notificacoes_extrajudiciais' => ['dias' => [10, 3]]],
        ]);

        Sanctum::actingAs($this->dono);

        $this->getJson(self::BASE . "/{$n->id}", $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('limiar_vencendo_em_dias', 10);
    }

    public function test_filtro_de_entrega_bate_com_os_cards_de_entregues_e_abertas(): void
    {
        // O caso que quebrava: entregue E JA ABERTA. O sync avanca o
        // `status_tecnico` para `aberta`, entao filtrar por
        // `status_tecnico=entregue` (estado ATUAL) deixava esta de fora da
        // lista enquanto o card continuava contando a entrega, que aconteceu.
        $this->criarNotificacaoEntregue('NTF-2026-ABERTA', '2026-09-01 10:00:00', '2026-09-02 11:00:00');
        $this->criarNotificacaoEntregue('NTF-2026-ENTREGUE', '2026-09-03 10:00:00');
        // Enviada e nao entregue: fora dos dois cards e dos dois filtros.
        $this->criarNotificacao(['referencia' => 'NTF-2026-SOENVIADA']);

        Sanctum::actingAs($this->dono);

        $resumo = $this->getJson(self::BASE . '/dashboard', $this->cabecalho())->assertOk();

        // Cumulativo: quem abriu continua contando como entregue.
        $resumo->assertJsonPath('entregues', 2)->assertJsonPath('abertas', 1);

        $entregues = $this->getJson(self::BASE . '?entrega=entregue', $this->cabecalho())->assertOk();
        $entregues->assertJsonPath('total', $resumo->json('entregues'));
        $this->assertSame(
            ['NTF-2026-ABERTA', 'NTF-2026-ENTREGUE'],
            collect($entregues->json('notificacoes'))->pluck('referencia')->sort()->values()->all()
        );

        $abertas = $this->getJson(self::BASE . '?entrega=aberta', $this->cabecalho())->assertOk();
        $abertas->assertJsonPath('total', $resumo->json('abertas'));
        $abertas->assertJsonPath('notificacoes.0.referencia', 'NTF-2026-ABERTA');
    }

    public function test_entrega_desconhecida_continua_sendo_ignorada(): void
    {
        $this->criarNotificacao();
        $this->criarNotificacao();

        Sanctum::actingAs($this->dono);

        // Mesma regra do `prazo`: valor fora do vocabulario traz tudo, nao
        // quebra a lista de quem guardou um link antigo.
        $this->getJson(self::BASE . '?entrega=inventada', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('total', 2);
    }

    /**
     * Uma notificacao com envio PROPRIO -- o do `setUp` e compartilhado, e o
     * carimbo de entrega mora no destinatario do envio.
     */
    private function criarNotificacaoEntregue(string $referencia, string $entregueEm, ?string $visualizadoEm = null): NotificacaoExtrajudicial
    {
        $envio = DocumentoArDigitalEnvio::create([
            'documento_id' => $this->documento->id,
            'empresa_id' => $this->empresa->id,
            'identificador_cliente' => 'envio-' . strtolower($referencia),
            'assunto' => 'Cobrança de aluguel em atraso',
            'corpo' => 'Segue notificação.',
            'status' => DocumentoArDigitalEnvio::STATUS_ENVIADO,
            'enviado_em' => now(),
            'destinatarios' => [array_filter([
                'nome' => 'Fulano de Tal',
                'email' => 'destinatario@exemplo.test',
                'status' => $visualizadoEm ? 'visualizado' : 'entregue',
                'entregue_em' => $entregueEm,
                'visualizado_em' => $visualizadoEm,
            ])],
        ]);

        return $this->criarNotificacao([
            'referencia' => $referencia,
            'ar_digital_envio_id' => $envio->id,
            'status_tecnico' => $visualizadoEm
                ? NotificacaoExtrajudicial::STATUS_TECNICO_ABERTA
                : NotificacaoExtrajudicial::STATUS_TECNICO_ENTREGUE,
        ]);
    }

    public function test_filtro_sem_retorno_bate_com_o_contador_do_dashboard(): void
    {
        $this->criarNotificacao(['referencia' => 'NTF-2026-SEMRET']);
        $this->criarNotificacao([
            'referencia' => 'NTF-2026-COMRET',
            'status_retorno' => NotificacaoExtrajudicial::STATUS_RETORNO_RECEBIDO,
            'retorno_registrado_em' => now(),
        ]);
        // Encerrada nao esta "aguardando" nada -- e o contador do dashboard
        // so conta as ativas.
        $this->criarNotificacao(['referencia' => 'NTF-2026-FECHADA', 'encerrada_em' => now()]);

        Sanctum::actingAs($this->dono);

        $resumo = $this->getJson(self::BASE . '/dashboard', $this->cabecalho())->assertOk();

        $this->getJson(self::BASE . '?sem_retorno=1', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('total', $resumo->json('aguardando_retorno'))
            ->assertJsonPath('total', 1)
            ->assertJsonPath('notificacoes.0.referencia', 'NTF-2026-SEMRET');

        // `sem_retorno` e `resultado=aguardando_retorno` SAO recortes
        // diferentes -- o derivado exige tambem cumprimento pendente. Os nomes
        // quase iguais eram a armadilha; o teste fixa a diferenca.
        $this->criarNotificacao([
            'referencia' => 'NTF-2026-PARCIAL',
            'status_cumprimento' => NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_PARCIAL,
        ]);

        $porSemRetorno = collect($this->getJson(self::BASE . '?sem_retorno=1', $this->cabecalho())
            ->assertOk()->json('notificacoes'))->pluck('referencia')->sort()->values()->all();
        $porResultado = collect($this->getJson(self::BASE . '?resultado=aguardando_retorno', $this->cabecalho())
            ->assertOk()->json('notificacoes'))->pluck('referencia')->sort()->values()->all();

        // Sem retorno: ativa e sem retorno -- a parcial entra, a encerrada nao.
        $this->assertSame(['NTF-2026-PARCIAL', 'NTF-2026-SEMRET'], $porSemRetorno);
        // Resultado derivado: cumprimento decide primeiro -- a parcial sai, e
        // a encerrada continua tendo um resultado.
        $this->assertSame(['NTF-2026-FECHADA', 'NTF-2026-SEMRET'], $porResultado);
    }

    // ------------------------------------------------------------ exportar

    public function test_exportar_pdf_responde_application_pdf(): void
    {
        $this->criarNotificacao();

        Sanctum::actingAs($this->dono);

        $resposta = $this->get(self::BASE . '/exportar-pdf', $this->cabecalho());

        $resposta->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $resposta->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF-', (string) $resposta->getContent());
    }

    public function test_exportar_respeita_os_filtros_e_nao_pagina(): void
    {
        foreach (range(1, 21) as $i) {
            $this->criarNotificacao(['status_tecnico' => NotificacaoExtrajudicial::STATUS_TECNICO_ENTREGUE]);
        }
        $this->criarNotificacao(['referencia' => 'NTF-2026-ERRO', 'status_tecnico' => NotificacaoExtrajudicial::STATUS_TECNICO_COM_ERRO]);

        Sanctum::actingAs($this->dono);

        // O index pagina em 20; a exportacao leva a lista filtrada inteira --
        // e o XLSX do cliente come exatamente estas linhas.
        $this->getJson(self::BASE . '?per_page=20', $this->cabecalho())
            ->assertOk()
            ->assertJsonCount(20, 'notificacoes');

        $resposta = $this->getJson(self::BASE . '/exportar-pdf?formato=json&status_tecnico=entregue', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('total', 21)
            ->assertJsonCount(21, 'linhas');

        $this->assertSame(500, $resposta->json('limite'));
        $this->assertContains('Referência', $resposta->json('colunas'));
        // O cabecalho do relatorio diz o recorte, em portugues -- quem recebe
        // o PDF por e-mail precisa saber que lista esta lendo.
        $this->assertContains('Status: Entregue', $resposta->json('filtros'));
    }

    // -------------------------------------------------------- download lote

    public function test_download_lote_devolve_zip_com_documento_e_laudo(): void
    {
        Http::fake([
            'laudos.greensign.test/*' => Http::response("%PDF-1.4\nlaudo greensign", 200),
        ]);

        $n = $this->criarNotificacao(['referencia' => 'NTF-2026-028']);

        Sanctum::actingAs($this->dono);

        $resposta = $this->post(self::BASE . '/download-lote', ['ids' => [$n->id]], $this->cabecalho());
        $resposta->assertOk();

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($resposta->baseResponse->getFile()->getPathname()) === true);
        $this->assertNotFalse($zip->locateName('NTF-2026-028/documento.pdf'));
        $this->assertNotFalse($zip->locateName('NTF-2026-028/laudo.pdf'));
        $this->assertStringStartsWith('%PDF-', (string) $zip->getFromName('NTF-2026-028/documento.pdf'));
        $zip->close();
    }

    public function test_download_lote_busca_os_laudos_em_paralelo(): void
    {
        // Em serie, 50 laudos de 20s de timeout dariam ~16 minutos no pior
        // caso -- o ZIP morreria no limite de execucao antes de existir. As
        // buscas vao num pool so; o que este teste fixa e que TODAS as
        // notificacoes do lote saem com laudo, e nao so a primeira.
        Http::fake([
            'laudos.greensign.test/*' => Http::response("%PDF-1.4\nlaudo greensign", 200),
        ]);

        $primeira = $this->criarNotificacao(['referencia' => 'NTF-2026-201']);
        $segunda = $this->criarNotificacao(['referencia' => 'NTF-2026-202']);
        $terceira = $this->criarNotificacao(['referencia' => 'NTF-2026-203']);

        Sanctum::actingAs($this->dono);

        $resposta = $this->post(
            self::BASE . '/download-lote',
            ['ids' => [$primeira->id, $segunda->id, $terceira->id]],
            $this->cabecalho()
        );
        $resposta->assertOk();

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($resposta->baseResponse->getFile()->getPathname()) === true);
        foreach (['NTF-2026-201', 'NTF-2026-202', 'NTF-2026-203'] as $referencia) {
            $this->assertNotFalse($zip->locateName("{$referencia}/documento.pdf"), "faltou o documento de {$referencia}");
            $this->assertNotFalse($zip->locateName("{$referencia}/laudo.pdf"), "faltou o laudo de {$referencia}");
        }
        $zip->close();
    }

    public function test_download_lote_segue_sem_o_laudo_que_a_greensign_nao_entregou(): void
    {
        // Laudo indisponivel e o caso normal (a GreenSign publica depois): nao
        // pode derrubar o ZIP nem tirar o documento de dentro dele.
        Http::fake(['laudos.greensign.test/*' => Http::response('', 404)]);

        $n = $this->criarNotificacao(['referencia' => 'NTF-2026-SEMLAUDO']);

        Sanctum::actingAs($this->dono);

        $resposta = $this->post(self::BASE . '/download-lote', ['ids' => [$n->id]], $this->cabecalho());
        $resposta->assertOk();

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($resposta->baseResponse->getFile()->getPathname()) === true);
        $this->assertNotFalse($zip->locateName('NTF-2026-SEMLAUDO/documento.pdf'));
        $this->assertFalse($zip->locateName('NTF-2026-SEMLAUDO/laudo.pdf'));
        $zip->close();
    }

    public function test_download_lote_ignora_id_de_outra_empresa_sem_falhar(): void
    {
        Http::fake(['*' => Http::response('', 404)]);

        $outraEmpresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Vizinha',
            'cnpj' => '97.666.666/0001-00',
            'email' => 'vizinha@exemplo.test',
            'ativo' => true,
        ]);
        $outroDocumento = Documento::create([
            'empresa_id' => $outraEmpresa->id,
            'titulo' => 'Documento alheio',
            'status' => 'em_execucao',
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => "documentos/{$outraEmpresa->id}/alheio.pdf",
        ]);
        Storage::disk('public')->put($outroDocumento->arquivo_path, "%PDF-1.4\nsegredo alheio");

        $alheia = NotificacaoExtrajudicial::create([
            'empresa_id' => $outraEmpresa->id,
            'referencia' => 'NTF-2026-ALHEIA',
            'ano' => 2026,
            'tipo' => 'AR Digital',
            'documento_id' => $outroDocumento->id,
            'destinatario_nome' => 'Vizinho',
            'destinatario_email' => 'vizinho@exemplo.test',
            'prazo_regra' => 'contado_envio',
            'prazo_dias' => 10,
            'data_limite' => '2026-09-20',
            'status_tecnico' => NotificacaoExtrajudicial::STATUS_TECNICO_ENVIADA,
            'status_tecnico_atualizado_em' => now(),
            'status_retorno' => NotificacaoExtrajudicial::STATUS_RETORNO_NAO_RECEBIDO,
            'status_cumprimento' => NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_PENDENTE,
        ]);

        $minha = $this->criarNotificacao(['referencia' => 'NTF-2026-MINHA']);

        Sanctum::actingAs($this->dono);

        $resposta = $this->post(
            self::BASE . '/download-lote',
            ['ids' => [$minha->id, $alheia->id]],
            $this->cabecalho()
        );

        // Nao falha a requisicao inteira por causa do id intruso...
        $resposta->assertOk();

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($resposta->baseResponse->getFile()->getPathname()) === true);
        // ... e nao vaza uma linha do arquivo alheio.
        $this->assertNotFalse($zip->locateName('NTF-2026-MINHA/documento.pdf'));
        $this->assertFalse($zip->locateName('NTF-2026-ALHEIA/documento.pdf'));
        $this->assertSame(1, $zip->numFiles);
        $zip->close();
    }

    public function test_download_lote_recusa_lista_vazia_ou_acima_do_teto(): void
    {
        Sanctum::actingAs($this->dono);

        $this->postJson(self::BASE . '/download-lote', ['ids' => []], $this->cabecalho())
            ->assertStatus(422);

        $this->postJson(self::BASE . '/download-lote', ['ids' => range(1, 51)], $this->cabecalho())
            ->assertStatus(422);
    }

    public function test_download_lote_sem_nenhuma_notificacao_da_empresa_responde_404(): void
    {
        Sanctum::actingAs($this->dono);

        $this->postJson(self::BASE . '/download-lote', ['ids' => [999999]], $this->cabecalho())
            ->assertStatus(404);
    }
}
