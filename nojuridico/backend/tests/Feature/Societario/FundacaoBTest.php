<?php

namespace Tests\Feature\Societario;

use App\Models\Empresa;
use App\Models\Notificacao;
use App\Models\Parte;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\ObrigacaoChecklistItem;
use App\Models\Societario\ObrigacaoDocumento;
use App\Models\Societario\ObrigacaoEvento;
use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\Societario\RegraSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Fundacao da fatia B do modulo Societario (tarefa 1): as 5 tabelas novas, a
 * coluna de vinculo em `notificacoes`, os models e os contratos que as tarefas
 * 2-5 consomem (constantes, criticidade derivada, alertas efetivos, trilha
 * append-only, templates de checklist em config).
 */
class FundacaoBTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa A',
            'cnpj' => '11.111.111/0001-11',
            'email' => 'empresaa@exemplo.test',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function criarSociedade(string $documento = '99.999.999/0001-99'): Sociedade
    {
        $parte = Parte::forceCreate([
            'empresa_id' => $this->empresa->id,
            'tipo' => 'pj',
            'documento' => $documento,
            'razao_social' => 'Alfa Participacoes Ltda',
        ]);

        return Sociedade::create([
            'empresa_id' => $this->empresa->id,
            'parte_id' => $parte->id,
            'tipo_societario' => Sociedade::TIPO_LTDA,
            'capital_social' => 100000.00,
            'capital_integralizado' => 40000.00,
        ]);
    }

    private function criarRegra(Sociedade $sociedade, array $extra = []): RegraSocietaria
    {
        return RegraSocietaria::create(array_merge([
            'empresa_id' => $sociedade->empresa_id,
            'sociedade_id' => $sociedade->id,
        ], $extra));
    }

    private function criarObrigacao(Sociedade $sociedade, array $extra = []): ObrigacaoSocietaria
    {
        return ObrigacaoSocietaria::create(array_merge([
            'empresa_id' => $sociedade->empresa_id,
            'sociedade_id' => $sociedade->id,
            'tipo' => ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS,
            'titulo' => 'Aprovacao de Contas 2026',
            'data_limite' => '2027-04-30',
        ], $extra));
    }

    // ------------------------------------------------------------- estrutura

    public function test_as_tabelas_da_fatia_b_existem_com_as_colunas_da_spec(): void
    {
        $esperado = [
            'regras_societarias' => [
                'empresa_id', 'sociedade_id', 'aprovacao_contas_obrigatoria',
                'prazo_aprovacao_contas_meses', 'possui_conselho', 'periodicidade_conselho',
                'mandato_administradores_anos', 'alertas_dias',
                'gerar_demonstracoes_financeiras', 'horizonte_meses',
            ],
            'obrigacoes_societarias' => [
                'empresa_id', 'sociedade_id', 'tipo', 'titulo', 'descricao', 'data_limite',
                'responsavel_id', 'status', 'recorrencia', 'competencia', 'regra_origem_id',
                'administracao_id', 'ato_id', 'concluida_em', 'concluida_por', 'cancelada_em',
                'cancelada_por', 'motivo_cancelamento', 'alertas_dias', 'origem',
            ],
            'obrigacao_checklist_itens' => [
                'empresa_id', 'obrigacao_id', 'ordem', 'descricao', 'concluido',
                'concluido_por', 'concluido_em',
            ],
            'obrigacao_documentos' => [
                'empresa_id', 'obrigacao_id', 'documento_id', 'ato_documento_id', 'titulo',
            ],
            'obrigacao_eventos' => [
                'empresa_id', 'obrigacao_id', 'tipo_evento', 'user_id', 'descricao',
                'dados', 'created_at',
            ],
        ];

        foreach ($esperado as $tabela => $colunas) {
            $this->assertTrue(Schema::hasTable($tabela), "Tabela {$tabela} nao existe.");
            foreach ($colunas as $coluna) {
                $this->assertTrue(
                    Schema::hasColumn($tabela, $coluna),
                    "Coluna {$tabela}.{$coluna} nao existe."
                );
            }
        }

        $this->assertTrue(Schema::hasColumn('notificacoes', 'obrigacao_societaria_id'));
        // Trilha append-only nao tem updated_at (mesmo desenho de ato_eventos).
        $this->assertFalse(Schema::hasColumn('obrigacao_eventos', 'updated_at'));
    }

    public function test_regra_e_um_para_um_com_a_sociedade(): void
    {
        $sociedade = $this->criarSociedade();
        $regra = $this->criarRegra($sociedade);

        $this->assertTrue($sociedade->fresh()->regra->is($regra));

        $this->expectException(QueryException::class);
        $this->criarRegra($sociedade);
    }

    public function test_defaults_da_regra_seguem_a_spec(): void
    {
        $regra = $this->criarRegra($this->criarSociedade())->fresh();

        $this->assertTrue($regra->aprovacao_contas_obrigatoria);
        $this->assertSame(4, $regra->prazo_aprovacao_contas_meses);
        $this->assertFalse($regra->possui_conselho);
        $this->assertSame(RegraSocietaria::PERIODICIDADE_TRIMESTRAL, $regra->periodicidade_conselho);
        $this->assertNull($regra->mandato_administradores_anos);
        $this->assertTrue($regra->gerar_demonstracoes_financeiras);
        $this->assertSame(12, $regra->horizonte_meses);
    }

    public function test_constantes_dos_enums_das_obrigacoes(): void
    {
        $this->assertCount(9, ObrigacaoSocietaria::TIPOS);
        $this->assertContains(ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS, ObrigacaoSocietaria::TIPOS);
        $this->assertContains('personalizada', ObrigacaoSocietaria::TIPOS);

        $this->assertSame(
            ['pendente', 'em_andamento', 'concluida', 'cancelada'],
            ObrigacaoSocietaria::STATUS
        );
        $this->assertCount(6, ObrigacaoSocietaria::RECORRENCIAS);
        $this->assertCount(5, RegraSocietaria::PERIODICIDADES);
    }

    public function test_relacoes_da_obrigacao(): void
    {
        $sociedade = $this->criarSociedade();
        $regra = $this->criarRegra($sociedade);
        $user = User::factory()->create(['tipo' => 'empresa']);

        $administracao = AdministracaoSocietaria::create([
            'empresa_id' => $this->empresa->id,
            'sociedade_id' => $sociedade->id,
            'pessoa_parte_id' => Parte::forceCreate([
                'empresa_id' => $this->empresa->id,
                'tipo' => 'pf',
                'documento' => '111.111.111-11',
                'razao_social' => 'Joao da Silva',
            ])->id,
            'cargo' => AdministracaoSocietaria::CARGO_ADMINISTRADOR,
            'data_inicio' => '2026-01-01',
            'data_fim' => '2027-01-01',
            'mandato_indeterminado' => false,
        ]);

        $obrigacao = $this->criarObrigacao($sociedade, [
            'tipo' => ObrigacaoSocietaria::TIPO_RENOVACAO_MANDATO,
            'responsavel_id' => $user->id,
            'regra_origem_id' => $regra->id,
            'administracao_id' => $administracao->id,
            'origem' => ObrigacaoSocietaria::ORIGEM_REGRA,
            'competencia' => '2027-01',
        ]);

        ObrigacaoChecklistItem::create([
            'empresa_id' => $this->empresa->id,
            'obrigacao_id' => $obrigacao->id,
            'ordem' => 1,
            'descricao' => 'Item 1',
        ]);
        ObrigacaoDocumento::create([
            'empresa_id' => $this->empresa->id,
            'obrigacao_id' => $obrigacao->id,
            'titulo' => 'Ata assinada',
        ]);
        ObrigacaoEvento::registrar($obrigacao, $user, ObrigacaoEvento::EVENTO_CRIADA);

        $obrigacao->refresh();

        $this->assertTrue($obrigacao->sociedade->is($sociedade));
        $this->assertTrue($obrigacao->responsavel->is($user));
        $this->assertTrue($obrigacao->regraOrigem->is($regra));
        $this->assertTrue($obrigacao->administracao->is($administracao));
        $this->assertNull($obrigacao->ato);
        $this->assertCount(1, $obrigacao->checklist);
        $this->assertCount(1, $obrigacao->documentos);
        $this->assertCount(1, $obrigacao->eventos);

        $this->assertCount(1, $sociedade->obrigacoes);
        $this->assertCount(1, $regra->obrigacoes);
        $this->assertCount(1, $administracao->obrigacoesRenovacao);
    }

    public function test_scope_abertas_traz_pendentes_e_em_andamento(): void
    {
        $sociedade = $this->criarSociedade();

        $pendente = $this->criarObrigacao($sociedade, ['competencia' => '2026']);
        $andamento = $this->criarObrigacao($sociedade, [
            'tipo' => ObrigacaoSocietaria::TIPO_ASSEMBLEIA,
            'status' => ObrigacaoSocietaria::STATUS_EM_ANDAMENTO,
        ]);
        $this->criarObrigacao($sociedade, [
            'tipo' => ObrigacaoSocietaria::TIPO_DEMONSTRACOES_FINANCEIRAS,
            'status' => ObrigacaoSocietaria::STATUS_CONCLUIDA,
        ]);
        $this->criarObrigacao($sociedade, [
            'tipo' => ObrigacaoSocietaria::TIPO_ARQUIVAMENTO_ATO,
            'status' => ObrigacaoSocietaria::STATUS_CANCELADA,
        ]);

        $abertas = ObrigacaoSocietaria::abertas()->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$pendente->id, $andamento->id], $abertas);
    }

    // ----------------------------------------------------------- criticidade

    public function test_criticidade_derivada_nos_cinco_casos(): void
    {
        Carbon::setTestNow('2026-09-03 10:00:00');
        $sociedade = $this->criarSociedade();

        $vencida = $this->criarObrigacao($sociedade, [
            'data_limite' => '2026-09-02',
            'tipo' => ObrigacaoSocietaria::TIPO_ASSEMBLEIA,
        ]);
        $critica = $this->criarObrigacao($sociedade, [
            'data_limite' => '2026-09-08',
            'tipo' => ObrigacaoSocietaria::TIPO_ARQUIVAMENTO_ATO,
        ]);
        $atencao = $this->criarObrigacao($sociedade, [
            'data_limite' => '2026-10-03',
            'tipo' => ObrigacaoSocietaria::TIPO_AGO_REUNIAO_SOCIOS,
        ]);
        $normal = $this->criarObrigacao($sociedade, [
            'data_limite' => '2026-12-31',
            'tipo' => ObrigacaoSocietaria::TIPO_REUNIAO_CONSELHO,
        ]);
        $concluida = $this->criarObrigacao($sociedade, [
            'data_limite' => '2026-09-02',
            'tipo' => ObrigacaoSocietaria::TIPO_INTEGRALIZACAO_CAPITAL,
            'status' => ObrigacaoSocietaria::STATUS_CONCLUIDA,
        ]);
        $cancelada = $this->criarObrigacao($sociedade, [
            'data_limite' => '2026-09-02',
            'tipo' => ObrigacaoSocietaria::TIPO_PERSONALIZADA,
            'status' => ObrigacaoSocietaria::STATUS_CANCELADA,
        ]);

        $this->assertSame('vencida', $vencida->criticidade);
        $this->assertSame('critica', $critica->criticidade);
        $this->assertSame('atencao', $atencao->criticidade);
        $this->assertSame('normal', $normal->criticidade);
        $this->assertSame('nenhuma', $concluida->criticidade);
        $this->assertSame('nenhuma', $cancelada->criticidade);

        // Vence hoje ainda e critica, nao vencida.
        $hoje = $this->criarObrigacao($sociedade, [
            'data_limite' => '2026-09-03',
            'tipo' => ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS,
            'competencia' => '2026',
        ]);
        $this->assertSame('critica', $hoje->criticidade);

        // Serializa junto com o model (o front le `criticidade` direto).
        $this->assertSame('critica', $hoje->toArray()['criticidade']);
    }

    public function test_criticidade_usa_o_relogio_de_teste(): void
    {
        $sociedade = $this->criarSociedade();
        $obrigacao = $this->criarObrigacao($sociedade, ['data_limite' => '2026-09-08']);

        // A mesma linha muda de degrau so porque o relogio andou.
        Carbon::setTestNow('2026-06-01 00:00:00');
        $this->assertSame('normal', $obrigacao->criticidade);

        Carbon::setTestNow('2026-08-20 00:00:00');
        $this->assertSame('atencao', $obrigacao->criticidade);

        Carbon::setTestNow('2026-09-03 23:59:00');
        $this->assertSame('critica', $obrigacao->criticidade);

        Carbon::setTestNow('2026-09-09 00:00:00');
        $this->assertSame('vencida', $obrigacao->criticidade);
    }

    // ------------------------------------------------------ alertas efetivos

    public function test_alertas_efetivos_nos_tres_niveis(): void
    {
        $sociedade = $this->criarSociedade();

        // 3. Sem regra e sem override: cai no config.
        $semNada = $this->criarObrigacao($sociedade, ['tipo' => ObrigacaoSocietaria::TIPO_ASSEMBLEIA]);
        $this->assertSame([90, 60, 30, 15, 5], $semNada->alertasEfetivos());

        // 2. Regra manda quando a obrigacao nao tem override.
        $regra = $this->criarRegra($sociedade, ['alertas_dias' => [45, 10]]);
        $this->assertSame([45, 10], $regra->alertasEfetivos());

        $daRegra = $this->criarObrigacao($sociedade, [
            'tipo' => ObrigacaoSocietaria::TIPO_ARQUIVAMENTO_ATO,
            'regra_origem_id' => $regra->id,
        ]);
        $this->assertSame([45, 10], $daRegra->alertasEfetivos());

        // 1. Override da obrigacao prevalece sobre a regra.
        $override = $this->criarObrigacao($sociedade, [
            'tipo' => ObrigacaoSocietaria::TIPO_AGO_REUNIAO_SOCIOS,
            'regra_origem_id' => $regra->id,
            'alertas_dias' => [7, 30, 1],
        ]);
        $this->assertSame([30, 7, 1], $override->alertasEfetivos(), 'Sempre ordenado desc.');

        // Regra sem alertas proprios cai no config.
        $regraVazia = $this->criarRegra($this->criarSociedade('88.888.888/0001-88'), ['alertas_dias' => null]);
        $this->assertSame([90, 60, 30, 15, 5], $regraVazia->alertasEfetivos());
    }

    // -------------------------------------------------------- trilha e unique

    public function test_evento_da_obrigacao_e_append_only(): void
    {
        $sociedade = $this->criarSociedade();
        $obrigacao = $this->criarObrigacao($sociedade);
        $user = User::factory()->create(['tipo' => 'empresa']);

        $evento = ObrigacaoEvento::registrar(
            $obrigacao,
            $user,
            ObrigacaoEvento::EVENTO_STATUS_ALTERADO,
            'Pendente para em andamento',
            ['de' => 'pendente', 'para' => 'em_andamento']
        );

        $this->assertSame($this->empresa->id, $evento->empresa_id);
        $this->assertSame($user->id, $evento->user_id);
        $this->assertSame(['de' => 'pendente', 'para' => 'em_andamento'], $evento->dados);

        try {
            $evento->update(['descricao' => 'outra coisa']);
            $this->fail('Evento de obrigacao nao deveria aceitar update.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        try {
            $evento->delete();
            $this->fail('Evento de obrigacao nao deveria aceitar delete.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        $this->assertDatabaseHas('obrigacao_eventos', [
            'id' => $evento->id,
            'descricao' => 'Pendente para em andamento',
        ]);
    }

    public function test_unique_por_sociedade_tipo_e_competencia(): void
    {
        $sociedade = $this->criarSociedade();
        $regra = $this->criarRegra($sociedade);

        $this->criarObrigacao($sociedade, [
            'competencia' => '2026',
            'origem' => ObrigacaoSocietaria::ORIGEM_REGRA,
            'regra_origem_id' => $regra->id,
        ]);

        $this->expectException(QueryException::class);
        $this->criarObrigacao($sociedade, [
            'competencia' => '2026',
            'origem' => ObrigacaoSocietaria::ORIGEM_REGRA,
            'regra_origem_id' => $regra->id,
        ]);
    }

    public function test_obrigacoes_manuais_sem_competencia_nao_colidem(): void
    {
        $sociedade = $this->criarSociedade();

        $a = $this->criarObrigacao($sociedade, ['titulo' => 'Reuniao extra 1']);
        $b = $this->criarObrigacao($sociedade, ['titulo' => 'Reuniao extra 2']);

        $this->assertNotSame($a->id, $b->id);
        $this->assertNull($a->competencia);
        $this->assertNull($b->competencia);
        $this->assertSame(2, ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)->count());
    }

    // ------------------------------------------------------------ deep link

    public function test_deep_link_da_notificacao_de_obrigacao_societaria(): void
    {
        $sociedade = $this->criarSociedade();
        $obrigacao = $this->criarObrigacao($sociedade);
        $user = User::factory()->create(['tipo' => 'empresa']);

        $notificacao = Notificacao::create([
            'user_id' => $user->id,
            'empresa_id' => $this->empresa->id,
            'obrigacao_societaria_id' => $obrigacao->id,
            'tipo' => 'societario_obrigacao',
            'titulo' => 'Obrigacao vencendo',
            'mensagem' => 'Aprovacao de contas em 30 dias.',
        ]);

        $this->assertSame("/societario/obrigacoes/{$obrigacao->id}", $notificacao->deep_link);
        $this->assertTrue($notificacao->obrigacaoSocietaria->is($obrigacao));

        // Sem vinculo nenhum continua caindo no fallback (null).
        $solta = Notificacao::create([
            'user_id' => $user->id,
            'empresa_id' => $this->empresa->id,
            'tipo' => 'generica',
            'titulo' => 'Aviso',
            'mensagem' => 'Sem item.',
        ]);
        $this->assertNull($solta->deep_link);
    }

    // ------------------------------------------------------------- templates

    public function test_templates_de_checklist_e_padroes_em_config(): void
    {
        $this->assertSame([90, 60, 30, 15, 5], config('societario.alertas_padrao'));
        $this->assertSame(12, config('societario.horizonte_padrao'));

        $checklists = config('societario.checklists');

        $this->assertCount(8, $checklists['aprovacao_contas']);
        $this->assertSame([], $checklists['personalizada']);

        // Todo tipo do enum tem template (nem que seja vazio) e nenhum item passa
        // dos 200 caracteres da coluna `descricao`.
        foreach (ObrigacaoSocietaria::TIPOS as $tipo) {
            $this->assertArrayHasKey($tipo, $checklists, "Sem template para {$tipo}.");
            foreach ($checklists[$tipo] as $descricao) {
                $this->assertIsString($descricao);
                $this->assertLessThanOrEqual(200, mb_strlen($descricao));
            }
        }

        foreach (['ago_reuniao_socios', 'assembleia', 'reuniao_conselho', 'renovacao_mandato',
            'integralizacao_capital', 'arquivamento_ato', 'demonstracoes_financeiras'] as $tipo) {
            $this->assertGreaterThanOrEqual(2, count($checklists[$tipo]));
            $this->assertLessThanOrEqual(4, count($checklists[$tipo]));
        }
    }

    // ------------------------------------------------------------- auditoria

    public function test_os_models_da_fatia_b_sao_auditaveis(): void
    {
        foreach ([
            RegraSocietaria::class,
            ObrigacaoSocietaria::class,
            ObrigacaoChecklistItem::class,
            ObrigacaoDocumento::class,
        ] as $classe) {
            $this->assertContains(
                \App\Traits\Auditable::class,
                class_uses_recursive($classe),
                "{$classe} deveria usar Auditable."
            );
        }

        // A trilha nao e auditada: auditar a auditoria e gravar o mesmo fato duas vezes.
        $this->assertNotContains(\App\Traits\Auditable::class, class_uses_recursive(ObrigacaoEvento::class));
    }
}
