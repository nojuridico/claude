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
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * L6 -- os dois derivados: `resultado` (tabela 6.3) e `retorno_no_prazo`.
 *
 * O defeito que estes testes eliminam: a tela mostrava dado cru -- status
 * tecnico de um lado, cumprimento de outro -- e quem olhava tinha de cruzar
 * na cabeca para saber se aquela notificacao estava resolvida ou cobrando
 * providencia.
 *
 * Duas invariantes ficam fixadas aqui. A ORDEM da tabela 6.3: cumprimento
 * decide primeiro, retorno so depois -- inverter troca o resultado de casos
 * reais (retorno recebido + providencia nao cumprida vira "em analise", como
 * se nao houvesse nada a fazer). E o `null` de `retorno_no_prazo`, que NAO e
 * `false`: sem `data_limite` ou sem retorno a pergunta nao tem resposta, e
 * "fora do prazo" seria uma acusacao inventada.
 */
class ResultadoConsolidadoTest extends TestCase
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

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Resultado',
            'cnpj' => '97.444.444/0001-00',
            'email' => 'resultado@exemplo.test',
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

        $this->envio = DocumentoArDigitalEnvio::create([
            'documento_id' => $this->documento->id,
            'empresa_id' => $this->empresa->id,
            'identificador_cliente' => 'envio-resultado',
            'assunto' => 'Notificação extrajudicial',
            'corpo' => 'Segue notificação.',
            'status' => DocumentoArDigitalEnvio::STATUS_ENVIADO,
            'enviado_em' => now(),
            'destinatarios' => [[
                'nome' => 'Fulano de Tal',
                'email' => 'destinatario@exemplo.test',
                'status' => 'entregue',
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

        return NotificacaoExtrajudicial::create(array_merge([
            'empresa_id' => $this->empresa->id,
            'referencia' => sprintf('NTF-2026-%03d', 900 + $this->seq),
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
    }

    /** @return array<string, string> */
    private function cabecalho(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    // ------------------------------------------------------- tabela 6.3

    /**
     * Os 5 casos da tabela, na ordem em que a tabela decide. As duas primeiras
     * linhas trazem `status_retorno = recebido` de proposito: se o retorno
     * fosse consultado antes do cumprimento, elas dariam `retorno_em_analise`.
     */
    public static function casosDaTabela63(): array
    {
        return [
            'integral => cumprida' => ['integral', 'recebido', 'cumprida'],
            'parcial => cumprimento_parcial' => ['parcial', 'recebido', 'cumprimento_parcial'],
            'nao cumprida => providencia_necessaria' => ['nao_cumprida', 'recebido', 'providencia_necessaria'],
            'pendente + recebido => retorno_em_analise' => ['pendente', 'recebido', 'retorno_em_analise'],
            'pendente + nao recebido => aguardando_retorno' => ['pendente', 'nao_recebido', 'aguardando_retorno'],
        ];
    }

    #[DataProvider('casosDaTabela63')]
    public function test_resultado_segue_a_tabela_63(string $cumprimento, string $retorno, string $esperado): void
    {
        $n = $this->criarNotificacao([
            'status_cumprimento' => $cumprimento,
            'status_retorno' => $retorno,
        ]);

        $this->assertSame($esperado, $n->resultado);
    }

    public function test_cumprimento_decide_antes_do_retorno(): void
    {
        // O caso real que a inversao da ordem estragaria: o destinatario
        // respondeu, mas nao cumpriu. Isso e providencia a tomar, nao
        // "retorno em analise".
        $n = $this->criarNotificacao([
            'status_cumprimento' => NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_NAO_CUMPRIDA,
            'status_retorno' => NotificacaoExtrajudicial::STATUS_RETORNO_RECEBIDO,
        ]);
        $this->assertSame('providencia_necessaria', $n->resultado);

        // E o inverso: cumpriu sem que o retorno formal tenha sido registrado.
        // O caso esta resolvido -- cobrar retorno agora seria burocracia.
        $m = $this->criarNotificacao([
            'status_cumprimento' => NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_INTEGRAL,
            'status_retorno' => NotificacaoExtrajudicial::STATUS_RETORNO_NAO_RECEBIDO,
        ]);
        $this->assertSame('cumprida', $m->resultado);
    }

    // ---------------------------------------------------- retorno no prazo

    public function test_retorno_em_cima_do_limite_conta_como_no_prazo(): void
    {
        $n = $this->criarNotificacao([
            'data_limite' => '2026-09-20',
            'status_retorno' => NotificacaoExtrajudicial::STATUS_RETORNO_RECEBIDO,
            // Ultimo minuto do dia do prazo: ainda e o dia do prazo.
            'retorno_registrado_em' => '2026-09-20 23:59:00',
        ]);

        $this->assertTrue($n->retorno_no_prazo);
    }

    public function test_retorno_antes_e_depois_do_limite(): void
    {
        $antes = $this->criarNotificacao([
            'data_limite' => '2026-09-20',
            'status_retorno' => NotificacaoExtrajudicial::STATUS_RETORNO_RECEBIDO,
            'retorno_registrado_em' => '2026-09-18 10:00:00',
        ]);
        $this->assertTrue($antes->retorno_no_prazo);

        $depois = $this->criarNotificacao([
            'data_limite' => '2026-09-20',
            'status_retorno' => NotificacaoExtrajudicial::STATUS_RETORNO_RECEBIDO,
            'retorno_registrado_em' => '2026-09-21 00:01:00',
        ]);
        $this->assertFalse($depois->retorno_no_prazo);
    }

    public function test_retorno_no_prazo_e_null_e_nao_false_quando_a_pergunta_nao_cabe(): void
    {
        // Sem data_limite nao ha com o que comparar.
        $semPrazo = $this->criarNotificacao([
            'prazo_regra' => 'contado_entrega',
            'data_limite' => null,
            'status_retorno' => NotificacaoExtrajudicial::STATUS_RETORNO_RECEBIDO,
            'retorno_registrado_em' => '2026-09-18 10:00:00',
        ]);
        $this->assertNull($semPrazo->retorno_no_prazo);

        // Sem retorno nenhum: ainda pode chegar dentro do prazo.
        $semRetorno = $this->criarNotificacao(['data_limite' => '2026-09-20']);
        $this->assertNull($semRetorno->retorno_no_prazo);

        // Registro dizendo que o retorno NAO veio marca a data do registro,
        // nao a do retorno -- e nao ha retorno para julgar.
        $naoRecebido = $this->criarNotificacao([
            'data_limite' => '2026-09-20',
            'status_retorno' => NotificacaoExtrajudicial::STATUS_RETORNO_NAO_RECEBIDO,
            'retorno_registrado_em' => '2026-09-18 10:00:00',
        ]);
        $this->assertNull($naoRecebido->retorno_no_prazo);
    }

    // ---------------------------------------------------------- index/show

    public function test_index_e_show_expoem_os_dois_derivados(): void
    {
        $n = $this->criarNotificacao([
            'data_limite' => '2026-09-20',
            'status_retorno' => NotificacaoExtrajudicial::STATUS_RETORNO_RECEBIDO,
            'retorno_registrado_em' => '2026-09-22 08:00:00',
            'status_cumprimento' => NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_PARCIAL,
        ]);

        Sanctum::actingAs($this->dono);

        $this->getJson(self::BASE, $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('notificacoes.0.resultado', 'cumprimento_parcial')
            ->assertJsonPath('notificacoes.0.retorno_no_prazo', false);

        $this->getJson(self::BASE . "/{$n->id}", $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('resultado', 'cumprimento_parcial')
            ->assertJsonPath('retorno_no_prazo', false);
    }

    public function test_index_filtra_por_resultado(): void
    {
        $aguardando = $this->criarNotificacao();
        $emAnalise = $this->criarNotificacao([
            'status_retorno' => NotificacaoExtrajudicial::STATUS_RETORNO_RECEBIDO,
            'retorno_registrado_em' => '2026-09-10 10:00:00',
        ]);
        $cumprida = $this->criarNotificacao([
            'status_cumprimento' => NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_INTEGRAL,
        ]);

        Sanctum::actingAs($this->dono);

        foreach ([
            'aguardando_retorno' => $aguardando,
            'retorno_em_analise' => $emAnalise,
            'cumprida' => $cumprida,
        ] as $resultado => $esperada) {
            $resposta = $this->getJson(self::BASE . "?resultado={$resultado}", $this->cabecalho())->assertOk();

            $this->assertSame([$esperada->id], array_column($resposta->json('notificacoes'), 'id'), "Filtro {$resultado}");
            $this->assertSame(1, $resposta->json('total'));
        }
    }

    public function test_o_filtro_cru_de_cumprimento_continua_aceito(): void
    {
        // O front trocou o filtro na UI; quem tem link/relatorio salvo com o
        // parametro antigo nao pode receber a lista inteira de volta.
        $parcial = $this->criarNotificacao(['status_cumprimento' => NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_PARCIAL]);
        $this->criarNotificacao(['status_cumprimento' => NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_INTEGRAL]);

        Sanctum::actingAs($this->dono);

        $resposta = $this->getJson(self::BASE . '?status_cumprimento=parcial', $this->cabecalho())->assertOk();

        $this->assertSame([$parcial->id], array_column($resposta->json('notificacoes'), 'id'));
    }

    public function test_resultado_desconhecido_nao_derruba_nem_esvazia_a_lista(): void
    {
        $this->criarNotificacao();

        Sanctum::actingAs($this->dono);

        // Valor fora do vocabulario: filtro que ninguem casa devolve zero
        // linha, e nao a lista inteira nem um 500.
        $this->getJson(self::BASE . '?resultado=inventado', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('total', 0);
    }

    // ------------------------------------------------- dashboard: limiares

    public function test_vencendo_em_breve_usa_o_maior_limiar_da_empresa(): void
    {
        // Limiares 10/3/1: a de 8 dias entra em "vencendo em breve", que com o
        // 5 fixo antigo ficaria em "dentro do prazo" -- e a empresa que pediu
        // para ser avisada com 10 dias veria o dashboard discordar do sino.
        $this->empresa->update([
            'alertas_config' => ['notificacoes_extrajudiciais' => ['dias' => [1, 10, 3]]],
        ]);

        $this->criarNotificacao(['data_limite' => '2026-09-16']); // +8 dias
        $this->criarNotificacao(['data_limite' => '2026-09-30']); // +22 dias

        Sanctum::actingAs($this->dono);

        $this->getJson(self::BASE . '/dashboard', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('limiar_vencendo_em_dias', 10)
            ->assertJsonPath('prazos.vencendo_em_breve', 1)
            ->assertJsonPath('prazos.dentro_do_prazo', 1);
    }

    public function test_sem_config_o_dashboard_usa_o_limiar_padrao_de_5_dias(): void
    {
        $this->criarNotificacao(['data_limite' => '2026-09-12']); // +4 dias
        $this->criarNotificacao(['data_limite' => '2026-09-16']); // +8 dias

        Sanctum::actingAs($this->dono);

        $this->getJson(self::BASE . '/dashboard', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('limiar_vencendo_em_dias', 5)
            ->assertJsonPath('prazos.vencendo_em_breve', 1)
            ->assertJsonPath('prazos.dentro_do_prazo', 1);
    }

    public function test_empresa_que_so_quer_aviso_no_vencimento_cai_no_padrao_do_dashboard(): void
    {
        // `dias: []` e uma escolha valida para o SINO ("so me avise no
        // vencimento"), mas o dashboard precisa de uma janela para chamar de
        // "em breve" -- sem limiar configurado ele volta ao padrao.
        $this->empresa->update([
            'alertas_config' => ['notificacoes_extrajudiciais' => ['dias' => []]],
        ]);

        $this->criarNotificacao(['data_limite' => '2026-09-12']); // +4 dias

        Sanctum::actingAs($this->dono);

        $this->getJson(self::BASE . '/dashboard', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('limiar_vencendo_em_dias', 5)
            ->assertJsonPath('prazos.vencendo_em_breve', 1);
    }

    public function test_dashboard_conta_por_resultado(): void
    {
        $this->criarNotificacao();
        $this->criarNotificacao();
        $this->criarNotificacao(['status_cumprimento' => NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_INTEGRAL]);

        Sanctum::actingAs($this->dono);

        $this->getJson(self::BASE . '/dashboard', $this->cabecalho())
            ->assertOk()
            ->assertJsonPath('por_resultado.aguardando_retorno', 2)
            ->assertJsonPath('por_resultado.cumprida', 1);
    }
}
