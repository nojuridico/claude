<?php

namespace Tests\Feature\Societario;

use App\Models\ActivityLog;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Parte;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\ObrigacaoEvento;
use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\Societario\RegraSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Societario\ObrigacaoGeradorService;
use App\Services\Societario\ObrigacaoService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tarefa 3 da fatia B: as regras da sociedade e o motor que gera obrigacoes a
 * partir delas.
 *
 * Cobre os criterios 1 (aprovacao de contas com competencia do exercicio e
 * prazo em meses; rodar de novo nao duplica), 2 (demonstracoes 30 dias antes,
 * mesma competencia), 3 (conselho por periodicidade; mudar a periodicidade so
 * alcanca competencia ainda nao gerada), 4 (renovacao de mandato para
 * administracao vigente com `data_fim` no horizonte -- encerrada ou
 * indeterminada nao gera) e 5 (competencia cancelada/concluida nunca volta),
 * mais o gate `societario.gerenciar` das rotas de regra e o comando diario.
 *
 * Todo teste com relogio fixo (`Carbon::setTestNow`): o motor decide janela a
 * partir de "hoje", e uma suite que passa em setembro e quebra em janeiro nao
 * e uma suite.
 */
class GeradorObrigacoesTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/empresa/societario';

    private int $seq = 0;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ------------------------------------------------------------- cenarios

    private function criarEmpresa(?string $nome = null): Empresa
    {
        $this->seq++;
        $nome ??= "Empresa {$this->seq}";

        return Empresa::forceCreate([
            'razao_social' => $nome,
            'cnpj' => sprintf('%02d.345.678/0001-90', $this->seq),
            'email' => "empresa{$this->seq}@exemplo.test",
        ]);
    }

    /** Usuario nao-owner com exatamente as habilidades pedidas. */
    private function usuarioCom(Empresa $empresa, array $habilidades): User
    {
        $this->seq++;
        $grupo = Grupo::forceCreate([
            'nome' => "Grupo {$this->seq}",
            'empresa_id' => $empresa->id,
            'ativo' => true,
        ]);

        foreach ($habilidades as $nome) {
            $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $nome])->id);
        }

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => false,
            'grupo_id' => $grupo->id,
            'ativo' => true,
        ]);

        return $user;
    }

    /** O ator padrao: ve e gerencia as regras do societario. */
    private function gestor(Empresa $empresa): User
    {
        $user = $this->usuarioCom($empresa, ['societario.visualizar', 'societario.gerenciar']);
        Sanctum::actingAs($user);

        return $user;
    }

    /** O owner da empresa -- e quem o motor usa como autor quando ninguem esta logado. */
    private function owner(Empresa $empresa, string $nome = 'Dona da Empresa'): User
    {
        $user = User::factory()->create([
            'tipo' => 'empresa',
            'name' => $nome,
            'email_verified_at' => now(),
        ]);

        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);

        return $user;
    }

    private function cabecalho(Empresa $empresa): array
    {
        return ['X-Empresa-Id' => (string) $empresa->id];
    }

    private function criarSociedade(Empresa $empresa, array $extra = [], string $nome = 'Alfa Ltda'): Sociedade
    {
        $this->seq++;
        $parte = Parte::forceCreate([
            'empresa_id' => $empresa->id,
            'tipo' => 'pj',
            'documento' => sprintf('112223330001%02d', $this->seq),
            'razao_social' => $nome,
        ]);

        return Sociedade::create([
            'empresa_id' => $empresa->id,
            'parte_id' => $parte->id,
            'tipo_societario' => Sociedade::TIPO_LTDA,
            'capital_social' => 100000.00,
            'capital_integralizado' => 100000.00,
            ...$extra,
        ]);
    }

    private function criarRegra(Sociedade $s, array $extra = []): RegraSocietaria
    {
        return RegraSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            ...$extra,
        ]);
    }

    private function criarAdministracao(Sociedade $s, array $extra = [], string $nome = 'Ana Silva'): AdministracaoSocietaria
    {
        $this->seq++;
        $pessoa = Parte::forceCreate([
            'empresa_id' => $s->empresa_id,
            'tipo' => 'pf',
            'documento' => sprintf('9998887%04d', $this->seq),
            'nome_fantasia' => $nome,
        ]);

        return AdministracaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'pessoa_parte_id' => $pessoa->id,
            'cargo' => AdministracaoSocietaria::CARGO_ADMINISTRADOR,
            'data_inicio' => '2024-01-01',
            'mandato_indeterminado' => true,
            'status' => AdministracaoSocietaria::STATUS_VIGENTE,
            ...$extra,
        ]);
    }

    /** As competencias de um tipo, em ordem -- o que o teste normalmente afere. */
    private function competencias(Sociedade $s, string $tipo): array
    {
        return ObrigacaoSocietaria::where('sociedade_id', $s->id)
            ->where('tipo', $tipo)
            ->orderBy('competencia')
            ->pluck('competencia')
            ->all();
    }

    // ------------------------------------------------- criterio 1: aprovacao

    public function test_aprovacao_de_contas_nasce_com_competencia_do_exercicio_e_prazo_em_meses(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, [
            'prazo_aprovacao_contas_meses' => 4,
            'gerar_demonstracoes_financeiras' => false,
        ]);

        $criadas = ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $de2026 = ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->where('tipo', ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS)
            ->where('competencia', '2026')
            ->firstOrFail();

        $this->assertSame('2027-04-30', $de2026->data_limite->toDateString());
        $this->assertSame('Aprovação de Contas do Exercício 2026', $de2026->titulo);
        $this->assertSame(ObrigacaoSocietaria::ORIGEM_REGRA, $de2026->origem);
        $this->assertSame(ObrigacaoSocietaria::STATUS_PENDENTE, $de2026->status);
        $this->assertSame($sociedade->regra->id, $de2026->regra_origem_id);

        // A janela olha 12 meses para tras: o exercicio 2025 tambem entra.
        $this->assertSame(['2025', '2026'], $this->competencias($sociedade, ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS));
        $this->assertCount(2, $criadas);
    }

    public function test_obrigacao_gerada_herda_o_checklist_do_tipo_e_abre_a_trilha(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $owner = $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, ['gerar_demonstracoes_financeiras' => false]);

        $criadas = ObrigacaoGeradorService::gerar($sociedade, Carbon::today());
        $obrigacao = $criadas->firstWhere('competencia', '2026');

        $this->assertCount(8, $obrigacao->checklist()->get());

        $evento = $obrigacao->eventos()->where('tipo_evento', ObrigacaoEvento::EVENTO_CRIADA)->firstOrFail();
        $this->assertSame($owner->id, $evento->user_id);
        $this->assertSame('regra', $evento->dados['origem']);
    }

    public function test_rodar_o_motor_duas_vezes_nao_duplica_competencia(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade);

        $primeira = ObrigacaoGeradorService::gerar($sociedade, Carbon::today());
        $segunda = ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $this->assertGreaterThan(0, $primeira->count());
        $this->assertCount(0, $segunda);
        $this->assertSame(
            $primeira->count(),
            ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)->count()
        );
    }

    public function test_exercicio_nao_calendario_usa_o_fim_declarado(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa, [
            'exercicio_inicio' => '07-01',
            'exercicio_fim' => '06-30',
        ]);
        $this->criarRegra($sociedade, [
            'prazo_aprovacao_contas_meses' => 4,
            'gerar_demonstracoes_financeiras' => false,
        ]);

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $de2026 = ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->where('tipo', ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS)
            ->where('competencia', '2026')
            ->firstOrFail();

        // Exercicio 01/07/2025 a 30/06/2026 -> limite 30/10/2026. O prazo conta
        // MESES a partir do fim (`addMonthsNoOverflow`), nao "fim de mes + n".
        $this->assertSame('2026-10-30', $de2026->data_limite->toDateString());
    }

    public function test_prazo_que_cai_em_mes_curto_nao_transborda(): void
    {
        Carbon::setTestNow('2027-06-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        // Exercicio encerrado em 31/12: +2 meses cai em fevereiro.
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, [
            'prazo_aprovacao_contas_meses' => 2,
            'gerar_demonstracoes_financeiras' => false,
        ]);

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $limites = ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->where('tipo', ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS)
            ->orderBy('competencia')
            ->pluck('data_limite')
            ->map(fn ($d) => $d->toDateString())
            ->all();

        // 2028 e bissexto (29/02), 2027 nao (28/02) -- nenhum vira 01/03.
        $this->assertSame(['2027-02-28', '2028-02-29'], $limites);
    }

    public function test_exercicio_que_fecha_em_29_02_nao_transborda_em_ano_comum(): void
    {
        Carbon::setTestNow('2028-06-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa, [
            'exercicio_inicio' => '03-01',
            'exercicio_fim' => '02-29',
        ]);
        $this->criarRegra($sociedade, [
            'prazo_aprovacao_contas_meses' => 4,
            'gerar_demonstracoes_financeiras' => false,
        ]);

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $limites = ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->where('tipo', ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS)
            ->orderBy('competencia')
            ->pluck('data_limite')
            ->map(fn ($d) => $d->toDateString())
            ->all();

        // 2028 e bissexto (fim 29/02) e 2029 nao (fim 28/02) -- em nenhum dos
        // dois o exercicio escorrega para 01/03.
        $this->assertSame(['2028', '2029'], $this->competencias($sociedade, ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS));
        $this->assertSame(['2028-06-29', '2029-06-28'], $limites);
    }

    public function test_aprovacao_desligada_nao_gera(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, [
            'aprovacao_contas_obrigatoria' => false,
            'gerar_demonstracoes_financeiras' => false,
        ]);

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $this->assertSame([], $this->competencias($sociedade, ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS));
    }

    // -------------------------------------------- criterio 2: demonstracoes

    public function test_demonstracoes_nascem_trinta_dias_antes_com_a_mesma_competencia(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, [
            'prazo_aprovacao_contas_meses' => 4,
            'gerar_demonstracoes_financeiras' => true,
        ]);

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $demonstracoes = ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->where('tipo', ObrigacaoSocietaria::TIPO_DEMONSTRACOES_FINANCEIRAS)
            ->where('competencia', '2026')
            ->firstOrFail();

        $this->assertSame('2027-03-31', $demonstracoes->data_limite->toDateString());
        $this->assertSame(['2025', '2026'], $this->competencias($sociedade, ObrigacaoSocietaria::TIPO_DEMONSTRACOES_FINANCEIRAS));
    }

    public function test_demonstracoes_desligadas_nao_geram(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, ['gerar_demonstracoes_financeiras' => false]);

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $this->assertSame([], $this->competencias($sociedade, ObrigacaoSocietaria::TIPO_DEMONSTRACOES_FINANCEIRAS));
    }

    // ------------------------------------------------ criterio 3: conselho

    public function test_conselho_trimestral_gera_quatro_competencias_por_exercicio(): void
    {
        Carbon::setTestNow('2026-01-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, [
            'aprovacao_contas_obrigatoria' => false,
            'gerar_demonstracoes_financeiras' => false,
            'possui_conselho' => true,
            'periodicidade_conselho' => RegraSocietaria::PERIODICIDADE_TRIMESTRAL,
        ]);

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $de2026 = ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->where('tipo', ObrigacaoSocietaria::TIPO_REUNIAO_CONSELHO)
            ->where('competencia', 'like', '2026-%')
            ->orderBy('competencia')
            ->get();

        $this->assertSame(['2026-01', '2026-04', '2026-07', '2026-10'], $de2026->pluck('competencia')->all());
        $this->assertSame(
            ['2026-03-31', '2026-06-30', '2026-09-30', '2026-12-31'],
            $de2026->map(fn ($o) => $o->data_limite->toDateString())->all()
        );
        $this->assertSame('Reunião de Conselho — 1º trimestre/2026', $de2026->first()->titulo);
    }

    public function test_conselho_em_exercicio_nao_calendario_conta_a_partir_do_inicio_do_exercicio(): void
    {
        Carbon::setTestNow('2026-01-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa, [
            'exercicio_inicio' => '07-01',
            'exercicio_fim' => '06-30',
        ]);
        $this->criarRegra($sociedade, [
            'aprovacao_contas_obrigatoria' => false,
            'gerar_demonstracoes_financeiras' => false,
            'possui_conselho' => true,
            'periodicidade_conselho' => RegraSocietaria::PERIODICIDADE_TRIMESTRAL,
        ]);

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        // Numa sociedade de julho a junho, o "1o trimestre" e julho-setembro:
        // os periodos correm a partir do INICIO do exercicio, nao de janeiro.
        $primeiro = ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->where('tipo', ObrigacaoSocietaria::TIPO_REUNIAO_CONSELHO)
            ->where('competencia', '2025-07')
            ->firstOrFail();

        $this->assertSame('2025-09-30', $primeiro->data_limite->toDateString());
        $this->assertSame('Reunião de Conselho — 1º trimestre/2025', $primeiro->titulo);
        // A descricao nomeia o exercicio, que e o que desambigua o rotulo.
        $this->assertStringContainsString('30/06/2026', $primeiro->descricao);

        $this->assertSame(
            ['2025-01', '2025-04', '2025-07', '2025-10', '2026-01', '2026-04'],
            $this->competencias($sociedade, ObrigacaoSocietaria::TIPO_REUNIAO_CONSELHO)
        );
    }

    public function test_conselho_desligado_nao_gera(): void
    {
        Carbon::setTestNow('2026-01-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, ['possui_conselho' => false]);

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $this->assertSame([], $this->competencias($sociedade, ObrigacaoSocietaria::TIPO_REUNIAO_CONSELHO));
    }

    public function test_mudar_a_periodicidade_nao_mexe_em_competencia_ja_gerada(): void
    {
        Carbon::setTestNow('2026-01-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $regra = $this->criarRegra($sociedade, [
            'aprovacao_contas_obrigatoria' => false,
            'gerar_demonstracoes_financeiras' => false,
            'possui_conselho' => true,
            'periodicidade_conselho' => RegraSocietaria::PERIODICIDADE_TRIMESTRAL,
            'horizonte_meses' => 12,
        ]);

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $regra->update([
            'periodicidade_conselho' => RegraSocietaria::PERIODICIDADE_SEMESTRAL,
            'horizonte_meses' => 24,
        ]);

        ObrigacaoGeradorService::gerar($sociedade->fresh(), Carbon::today());

        // 2026 ja tinha as quatro competencias trimestrais: elas ficam como estao.
        $de2026 = ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->where('tipo', ObrigacaoSocietaria::TIPO_REUNIAO_CONSELHO)
            ->where('competencia', 'like', '2026-%')
            ->orderBy('competencia')
            ->get();

        $this->assertSame(['2026-01', '2026-04', '2026-07', '2026-10'], $de2026->pluck('competencia')->all());
        $this->assertStringContainsString('trimestre', $de2026->first()->titulo);

        // 2027 nunca tinha sido gerado: nasce ja com a periodicidade nova.
        $de2027 = ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->where('tipo', ObrigacaoSocietaria::TIPO_REUNIAO_CONSELHO)
            ->where('competencia', 'like', '2027-%')
            ->orderBy('competencia')
            ->get();

        $this->assertSame(['2027-01', '2027-07'], $de2027->pluck('competencia')->all());
        $this->assertStringContainsString('semestre', $de2027->first()->titulo);
    }

    public function test_conselho_mensal_usa_o_nome_do_mes_no_titulo(): void
    {
        Carbon::setTestNow('2026-01-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, [
            'aprovacao_contas_obrigatoria' => false,
            'gerar_demonstracoes_financeiras' => false,
            'possui_conselho' => true,
            'periodicidade_conselho' => RegraSocietaria::PERIODICIDADE_MENSAL,
        ]);

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $janeiro = ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->where('tipo', ObrigacaoSocietaria::TIPO_REUNIAO_CONSELHO)
            ->where('competencia', '2026-01')
            ->firstOrFail();

        $this->assertSame('Reunião de Conselho — janeiro/2026', $janeiro->titulo);
        $this->assertSame('2026-01-31', $janeiro->data_limite->toDateString());
    }

    // --------------------------------------- criterio 4: renovacao de mandato

    public function test_administracao_vigente_com_fim_no_horizonte_gera_renovacao(): void
    {
        Carbon::setTestNow('2026-01-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, [
            'aprovacao_contas_obrigatoria' => false,
            'gerar_demonstracoes_financeiras' => false,
        ]);

        $administracao = $this->criarAdministracao($sociedade, [
            'data_fim' => '2026-06-30',
            'mandato_indeterminado' => false,
        ], 'Ana Silva');

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $renovacao = ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->where('tipo', ObrigacaoSocietaria::TIPO_RENOVACAO_MANDATO)
            ->firstOrFail();

        $this->assertSame("2026-06/adm{$administracao->id}", $renovacao->competencia);
        $this->assertSame('2026-06-30', $renovacao->data_limite->toDateString());
        $this->assertSame($administracao->id, $renovacao->administracao_id);
        $this->assertSame('Renovação de mandato — Ana Silva (administrador)', $renovacao->titulo);
    }

    public function test_mandato_indeterminado_encerrado_ou_fora_do_horizonte_nao_gera(): void
    {
        Carbon::setTestNow('2026-01-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, [
            'aprovacao_contas_obrigatoria' => false,
            'gerar_demonstracoes_financeiras' => false,
            'horizonte_meses' => 12,
        ]);

        // Indeterminado: sem data_fim, nao ha o que renovar.
        $this->criarAdministracao($sociedade, ['data_fim' => null], 'Sem Prazo');
        // Encerrada: o mandato ja acabou e foi registrado como tal.
        $this->criarAdministracao($sociedade, [
            'data_fim' => '2026-05-31',
            'mandato_indeterminado' => false,
            'status' => AdministracaoSocietaria::STATUS_ENCERRADA,
        ], 'Ja Saiu');
        // Vigente, mas o fim esta alem do horizonte de 12 meses.
        $this->criarAdministracao($sociedade, [
            'data_fim' => '2028-01-31',
            'mandato_indeterminado' => false,
        ], 'Longe Demais');

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $this->assertSame([], $this->competencias($sociedade, ObrigacaoSocietaria::TIPO_RENOVACAO_MANDATO));
    }

    public function test_dois_mandatos_que_terminam_no_mesmo_mes_geram_duas_obrigacoes(): void
    {
        Carbon::setTestNow('2026-01-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, [
            'aprovacao_contas_obrigatoria' => false,
            'gerar_demonstracoes_financeiras' => false,
        ]);

        // O que se renova e o mandato de UMA pessoa, nao o mes. Com a
        // competencia em `AAAA-MM` puro o segundo administrador era tratado
        // para sempre como "ja existe" e sumia do sino, do digest, da lista e do
        // calendario; o id da administracao na competencia separa os dois.
        $primeiro = $this->criarAdministracao($sociedade, [
            'data_fim' => '2026-06-10',
            'mandato_indeterminado' => false,
        ], 'Ana Silva');

        $segundo = $this->criarAdministracao($sociedade, [
            'data_fim' => '2026-06-30',
            'mandato_indeterminado' => false,
        ], 'Bruno Souza');

        $criadas = ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $this->assertCount(2, $criadas);
        $this->assertSame(
            [$primeiro->id, $segundo->id],
            $criadas->pluck('administracao_id')->all()
        );
        $this->assertSame(
            ["2026-06/adm{$primeiro->id}", "2026-06/adm{$segundo->id}"],
            $criadas->pluck('competencia')->all()
        );
        $this->assertStringContainsString('Ana Silva', $criadas->first()->titulo);
        $this->assertStringContainsString('Bruno Souza', $criadas->last()->titulo);

        // Rodar de novo nao duplica nenhuma das duas: a idempotencia continua
        // sendo a competencia, agora com o administrador dentro dela.
        $this->assertCount(0, ObrigacaoGeradorService::gerar($sociedade->fresh(), Carbon::today()));
        $this->assertSame(2, ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->where('tipo', ObrigacaoSocietaria::TIPO_RENOVACAO_MANDATO)
            ->count());

        // E as duas aparecem na previa, cada uma com a sua administracao.
        $previa = collect(ObrigacaoGeradorService::previa($sociedade->fresh(), Carbon::today()))
            ->where('tipo', ObrigacaoSocietaria::TIPO_RENOVACAO_MANDATO);

        $this->assertCount(2, $previa);
        $this->assertSame([$primeiro->id, $segundo->id], $previa->pluck('administracao_id')->values()->all());
        $this->assertTrue($previa->every(fn ($item) => $item['ja_existe'] === true));
    }

    public function test_renovacao_gerada_no_formato_antigo_e_reescrita_pela_migration(): void
    {
        Carbon::setTestNow('2026-01-15');

        $empresa = $this->criarEmpresa();
        $owner = $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $regra = $this->criarRegra($sociedade, [
            'aprovacao_contas_obrigatoria' => false,
            'gerar_demonstracoes_financeiras' => false,
        ]);

        $administracao = $this->criarAdministracao($sociedade, [
            'data_fim' => '2026-06-30',
            'mandato_indeterminado' => false,
        ], 'Ana Silva');

        // Uma obrigacao como o motor antigo a gravava: competencia `AAAA-MM`.
        $antiga = ObrigacaoService::criar($sociedade, [
            'tipo' => ObrigacaoSocietaria::TIPO_RENOVACAO_MANDATO,
            'titulo' => 'Renovação de mandato — Ana Silva (administrador)',
            'data_limite' => '2026-06-30',
            'competencia' => '2026-06',
            'recorrencia' => ObrigacaoSocietaria::RECORRENCIA_NENHUMA,
            'regra_origem_id' => $regra->id,
            'administracao_id' => $administracao->id,
        ], $owner, ObrigacaoSocietaria::ORIGEM_REGRA);

        // RefreshDatabase ja rodou a migration antes da fixture existir; e
        // preciso chama-la de novo, com dado no banco (mesmo padrao de
        // Tests\Feature\Ia\ConsolidarConfigIaMigrationTest).
        (require database_path(
            'migrations/2026_09_08_090000_alargar_competencia_obrigacoes_societarias.php'
        ))->up();

        $this->assertSame("2026-06/adm{$administracao->id}", $antiga->fresh()->competencia);

        // Reescrita, nao recriada: o motor reconhece a competencia nova e nao
        // gera uma segunda obrigacao para o mesmo mandato.
        $this->assertCount(0, ObrigacaoGeradorService::gerar($sociedade->fresh(), Carbon::today()));
        $this->assertSame(1, ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->where('tipo', ObrigacaoSocietaria::TIPO_RENOVACAO_MANDATO)
            ->count());
    }

    public function test_mandato_ja_vencido_nao_volta_pela_janela_retroativa(): void
    {
        Carbon::setTestNow('2026-01-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, [
            'aprovacao_contas_obrigatoria' => false,
            'gerar_demonstracoes_financeiras' => false,
        ]);

        // A janela da aprovacao olha 12 meses para tras; a do mandato comeca hoje.
        $this->criarAdministracao($sociedade, [
            'data_fim' => '2025-10-31',
            'mandato_indeterminado' => false,
        ], 'Venceu Antes');

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $this->assertSame([], $this->competencias($sociedade, ObrigacaoSocietaria::TIPO_RENOVACAO_MANDATO));
    }

    // ------------------------------ criterio 5: cancelada/concluida nao volta

    public function test_competencia_cancelada_ou_concluida_nao_e_recriada(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $owner = $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, ['gerar_demonstracoes_financeiras' => false]);

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $de2025 = ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->where('competencia', '2025')->firstOrFail();
        $de2026 = ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->where('competencia', '2026')->firstOrFail();

        $de2025->update([
            'status' => ObrigacaoSocietaria::STATUS_CANCELADA,
            'cancelada_em' => now(),
            'cancelada_por' => $owner->id,
            'motivo_cancelamento' => 'Empresa dormente no exercicio.',
        ]);
        $de2026->update([
            'status' => ObrigacaoSocietaria::STATUS_CONCLUIDA,
            'concluida_em' => now(),
            'concluida_por' => $owner->id,
        ]);

        $criadas = ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $this->assertCount(0, $criadas);
        $this->assertSame(2, ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)->count());
        $this->assertSame(ObrigacaoSocietaria::STATUS_CANCELADA, $de2025->fresh()->status);
        $this->assertSame(ObrigacaoSocietaria::STATUS_CONCLUIDA, $de2026->fresh()->status);
    }

    public function test_obrigacao_manual_do_mesmo_tipo_nao_bloqueia_o_motor(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, ['gerar_demonstracoes_financeiras' => false]);

        // Manual nasce sem competencia: nao colide com a chave do motor.
        ObrigacaoSocietaria::create([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $sociedade->id,
            'tipo' => ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS,
            'titulo' => 'Aprovacao feita a mao',
            'data_limite' => '2027-04-30',
        ]);

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        // A manual (competencia null) convive com as duas do motor.
        $this->assertSame([null, '2025', '2026'], $this->competencias($sociedade, ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS));
        $this->assertSame(3, ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)->count());
    }

    public function test_manual_com_competencia_preenchida_e_respeitada_pelo_motor(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, ['gerar_demonstracoes_financeiras' => false]);

        // A chave de idempotencia e (sociedade, tipo, competencia) -- a ORIGEM
        // nao entra. Uma linha manual que ja ocupa a competencia 2026 (por
        // migracao de dados ou por alguem preenchendo o campo direto no banco)
        // e "ja existe", nao um convite a duplicata: o unique do banco tambem
        // nao distingue origem, e insistir seria QueryException, nao no-op.
        $manual = ObrigacaoSocietaria::create([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $sociedade->id,
            'tipo' => ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS,
            'titulo' => 'Aprovacao de 2026 lancada a mao',
            'data_limite' => '2027-04-30',
            'competencia' => '2026',
            'origem' => ObrigacaoSocietaria::ORIGEM_MANUAL,
        ]);

        $criadas = ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $this->assertSame(['2025'], $criadas->pluck('competencia')->all());
        $this->assertSame(['2025', '2026'], $this->competencias($sociedade, ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS));

        // A manual segue intacta: o motor nunca reescreve o que ja existe.
        $manual->refresh();
        $this->assertSame(ObrigacaoSocietaria::ORIGEM_MANUAL, $manual->origem);
        $this->assertSame('Aprovacao de 2026 lancada a mao', $manual->titulo);

        // E a previa a mostra como ja resolvida.
        $previa = collect(ObrigacaoGeradorService::previa($sociedade->fresh(), Carbon::today()));
        $this->assertTrue($previa->firstWhere('competencia', '2026')['ja_existe']);
    }

    // --------------------------------------------------------------- previa

    public function test_previa_nao_grava_nada_e_lista_o_que_seria_criado(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, [
            'prazo_aprovacao_contas_meses' => 4,
            'gerar_demonstracoes_financeiras' => false,
        ]);

        $previa = ObrigacaoGeradorService::previa($sociedade, Carbon::today());

        $this->assertSame(0, ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)->count());
        $this->assertCount(2, $previa);
        $this->assertSame('2025', $previa[0]['competencia']);
        $this->assertSame('2026', $previa[1]['competencia']);
        $this->assertSame('2027-04-30', $previa[1]['data_limite']);
        $this->assertFalse($previa[1]['ja_existe']);
    }

    public function test_previa_marca_o_que_ja_foi_gerado(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, ['gerar_demonstracoes_financeiras' => false]);

        ObrigacaoGeradorService::gerar($sociedade, Carbon::today());
        $previa = ObrigacaoGeradorService::previa($sociedade->fresh(), Carbon::today());

        $this->assertCount(2, $previa);
        $this->assertTrue(collect($previa)->every(fn ($item) => $item['ja_existe'] === true));
    }

    public function test_sociedade_sem_regra_nao_gera_mas_tem_previa_com_os_padroes(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);
        $sociedade = $this->criarSociedade($empresa);

        $criadas = ObrigacaoGeradorService::gerar($sociedade, Carbon::today());

        $this->assertCount(0, $criadas);
        $this->assertSame(0, ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)->count());
        $this->assertNotEmpty(ObrigacaoGeradorService::previa($sociedade, Carbon::today()));
    }

    // ---------------------------------------------------------------- rotas

    public function test_get_regras_devolve_os_padroes_quando_ainda_nao_ha_regra(): void
    {
        $empresa = $this->criarEmpresa();
        $this->gestor($empresa);
        $sociedade = $this->criarSociedade($empresa);

        $resposta = $this->getJson(self::BASE . "/sociedades/{$sociedade->id}/regras", $this->cabecalho($empresa));

        $resposta->assertOk()
            ->assertJsonPath('existe', false)
            ->assertJsonPath('regra.id', null)
            ->assertJsonPath('regra.prazo_aprovacao_contas_meses', 4)
            ->assertJsonPath('regra.horizonte_meses', 12)
            ->assertJsonPath('regra.alertas_efetivos', [90, 60, 30, 15, 5]);
    }

    public function test_put_regras_cria_a_regra_e_ja_gera_as_obrigacoes(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->gestor($empresa);
        $sociedade = $this->criarSociedade($empresa);

        $resposta = $this->putJson(self::BASE . "/sociedades/{$sociedade->id}/regras", [
            'prazo_aprovacao_contas_meses' => 4,
            'gerar_demonstracoes_financeiras' => false,
            'horizonte_meses' => 12,
            'alertas_dias' => [30, 90],
        ], $this->cabecalho($empresa));

        $resposta->assertOk()
            ->assertJsonPath('existe', true)
            ->assertJsonCount(2, 'criadas');

        // Normalizado na gravacao: do maior para o menor (repetido e 422).
        $this->assertSame([90, 30], $sociedade->fresh()->regra->alertas_dias);
        $this->assertSame('2027-04-30', $resposta->json('criadas.1.data_limite'));
        $this->assertSame('2026', $resposta->json('criadas.1.competencia'));
        $this->assertSame('regra', $resposta->json('criadas.1.origem'));
    }

    public function test_put_regras_atualiza_a_regra_existente_sem_duplicar(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->gestor($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $regra = $this->criarRegra($sociedade, ['prazo_aprovacao_contas_meses' => 4]);

        $this->putJson(self::BASE . "/sociedades/{$sociedade->id}/regras", [
            'prazo_aprovacao_contas_meses' => 5,
        ], $this->cabecalho($empresa))->assertOk();

        $this->assertSame(1, RegraSocietaria::where('sociedade_id', $sociedade->id)->count());
        $this->assertSame(5, $regra->fresh()->prazo_aprovacao_contas_meses);
    }

    public function test_post_gerar_devolve_as_criadas_e_a_segunda_chamada_vem_vazia(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->gestor($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, ['gerar_demonstracoes_financeiras' => false]);

        $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/regras/gerar", [], $this->cabecalho($empresa))
            ->assertOk()
            ->assertJsonCount(2, 'criadas');

        $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/regras/gerar", [], $this->cabecalho($empresa))
            ->assertOk()
            ->assertJsonCount(0, 'criadas');
    }

    public function test_post_gerar_sem_regra_salva_recusa_com_codigo(): void
    {
        $empresa = $this->criarEmpresa();
        $this->gestor($empresa);
        $sociedade = $this->criarSociedade($empresa);

        $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/regras/gerar", [], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'regra_inexistente');
    }

    public function test_get_previa_nao_grava(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->gestor($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade, ['gerar_demonstracoes_financeiras' => false]);

        $resposta = $this->getJson(self::BASE . "/sociedades/{$sociedade->id}/regras/previa", $this->cabecalho($empresa));

        $resposta->assertOk()
            ->assertJsonCount(2, 'previa')
            ->assertJsonPath('novas', 2);

        $this->assertSame(0, ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)->count());
    }

    public function test_faixas_da_spec_sao_validadas(): void
    {
        $empresa = $this->criarEmpresa();
        $this->gestor($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $url = self::BASE . "/sociedades/{$sociedade->id}/regras";

        $this->putJson($url, ['prazo_aprovacao_contas_meses' => 13], $this->cabecalho($empresa))
            ->assertStatus(422)->assertJsonValidationErrors('prazo_aprovacao_contas_meses');

        $this->putJson($url, ['mandato_administradores_anos' => 11], $this->cabecalho($empresa))
            ->assertStatus(422)->assertJsonValidationErrors('mandato_administradores_anos');

        $this->putJson($url, ['horizonte_meses' => 2], $this->cabecalho($empresa))
            ->assertStatus(422)->assertJsonValidationErrors('horizonte_meses');

        $this->putJson($url, ['horizonte_meses' => 25], $this->cabecalho($empresa))
            ->assertStatus(422)->assertJsonValidationErrors('horizonte_meses');

        $this->putJson($url, ['periodicidade_conselho' => 'quinzenal'], $this->cabecalho($empresa))
            ->assertStatus(422)->assertJsonValidationErrors('periodicidade_conselho');

        $this->putJson($url, ['alertas_dias' => [0]], $this->cabecalho($empresa))
            ->assertStatus(422)->assertJsonValidationErrors('alertas_dias.0');

        $this->putJson($url, ['alertas_dias' => [400]], $this->cabecalho($empresa))
            ->assertStatus(422)->assertJsonValidationErrors('alertas_dias.0');

        $this->putJson($url, ['alertas_dias' => []], $this->cabecalho($empresa))
            ->assertStatus(422)->assertJsonValidationErrors('alertas_dias');

        // Repetido e 422, nao normalizacao silenciosa: a lista e escolha do
        // usuario, e "30, 30, 15" quase sempre e um erro de digitacao.
        $this->putJson($url, ['alertas_dias' => [30, 30]], $this->cabecalho($empresa))
            ->assertStatus(422)->assertJsonValidationErrors('alertas_dias.0');

        $this->assertSame(0, RegraSocietaria::count());
    }

    public function test_extremos_validos_das_faixas_sao_aceitos(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->gestor($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $url = self::BASE . "/sociedades/{$sociedade->id}/regras";

        $this->putJson($url, [
            'prazo_aprovacao_contas_meses' => 1,
            'mandato_administradores_anos' => 1,
            'horizonte_meses' => 3,
            'alertas_dias' => [1, 365],
        ], $this->cabecalho($empresa))->assertOk();

        $this->putJson($url, [
            'prazo_aprovacao_contas_meses' => 12,
            'mandato_administradores_anos' => 10,
            'horizonte_meses' => 24,
        ], $this->cabecalho($empresa))->assertOk();

        $regra = $sociedade->fresh()->regra;
        $this->assertSame(12, $regra->prazo_aprovacao_contas_meses);
        $this->assertSame(10, $regra->mandato_administradores_anos);
        $this->assertSame(24, $regra->horizonte_meses);
        $this->assertSame([365, 1], $regra->alertas_dias);
    }

    public function test_conselho_sem_periodicidade_e_recusado(): void
    {
        $empresa = $this->criarEmpresa();
        $this->gestor($empresa);
        $sociedade = $this->criarSociedade($empresa);

        $this->putJson(self::BASE . "/sociedades/{$sociedade->id}/regras", [
            'possui_conselho' => true,
            'periodicidade_conselho' => null,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'periodicidade_obrigatoria');
    }

    // ------------------------------------------------- permissoes e escopo

    public function test_leitura_exige_visualizar_e_escrita_exige_gerenciar(): void
    {
        $empresa = $this->criarEmpresa();
        $sociedade = $this->criarSociedade($empresa);
        $this->criarRegra($sociedade);
        $url = self::BASE . "/sociedades/{$sociedade->id}/regras";

        // So visualizar: le, mas nao gerencia.
        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar']));
        $this->getJson($url, $this->cabecalho($empresa))->assertOk();
        $this->getJson("{$url}/previa", $this->cabecalho($empresa))->assertOk();
        $this->putJson($url, ['horizonte_meses' => 6], $this->cabecalho($empresa))->assertStatus(403);
        $this->postJson("{$url}/gerar", [], $this->cabecalho($empresa))->assertStatus(403);

        // Editar obrigacao nao e gerenciar regra.
        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.editar']));
        $this->getJson($url, $this->cabecalho($empresa))->assertStatus(403);
        $this->putJson($url, ['horizonte_meses' => 6], $this->cabecalho($empresa))->assertStatus(403);
    }

    public function test_sociedade_de_outra_empresa_e_404(): void
    {
        $empresa = $this->criarEmpresa();
        $this->gestor($empresa);

        $outra = $this->criarEmpresa();
        $alheia = $this->criarSociedade($outra, [], 'Beta Ltda');

        $this->getJson(self::BASE . "/sociedades/{$alheia->id}/regras", $this->cabecalho($empresa))
            ->assertStatus(404);
        $this->putJson(self::BASE . "/sociedades/{$alheia->id}/regras", ['horizonte_meses' => 6], $this->cabecalho($empresa))
            ->assertStatus(404);
        $this->postJson(self::BASE . "/sociedades/{$alheia->id}/regras/gerar", [], $this->cabecalho($empresa))
            ->assertStatus(404);
        $this->getJson(self::BASE . "/sociedades/{$alheia->id}/regras/previa", $this->cabecalho($empresa))
            ->assertStatus(404);

        $this->assertSame(0, RegraSocietaria::where('sociedade_id', $alheia->id)->count());
    }

    public function test_id_nao_numerico_e_404(): void
    {
        $empresa = $this->criarEmpresa();
        $this->gestor($empresa);

        $this->getJson(self::BASE . '/sociedades/abc/regras', $this->cabecalho($empresa))->assertStatus(404);
    }

    // -------------------------------------------------------------- comando

    public function test_comando_gera_para_sociedades_ativas_com_regra(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);

        $comRegra = $this->criarSociedade($empresa, [], 'Com Regra Ltda');
        $this->criarRegra($comRegra, ['gerar_demonstracoes_financeiras' => false]);

        $semRegra = $this->criarSociedade($empresa, [], 'Sem Regra Ltda');

        $inativa = $this->criarSociedade($empresa, ['status' => Sociedade::STATUS_INATIVA], 'Inativa Ltda');
        $this->criarRegra($inativa);

        $this->artisan('societario:gerar-obrigacoes')->assertSuccessful();

        $this->assertSame(2, ObrigacaoSocietaria::where('sociedade_id', $comRegra->id)->count());
        $this->assertSame(0, ObrigacaoSocietaria::where('sociedade_id', $semRegra->id)->count());
        $this->assertSame(0, ObrigacaoSocietaria::where('sociedade_id', $inativa->id)->count());

        // Segunda passada nao duplica.
        $this->artisan('societario:gerar-obrigacoes')->assertSuccessful();
        $this->assertSame(2, ObrigacaoSocietaria::where('sociedade_id', $comRegra->id)->count());
    }

    public function test_comando_usa_o_owner_como_autor_e_pula_empresa_sem_usuario(): void
    {
        Carbon::setTestNow('2026-06-15');

        $comOwner = $this->criarEmpresa();
        $owner = $this->owner($comOwner);
        $sociedade = $this->criarSociedade($comOwner, [], 'Com Owner Ltda');
        $this->criarRegra($sociedade, ['gerar_demonstracoes_financeiras' => false]);

        // Empresa sem nenhum usuario vinculado: nao ha autor possivel.
        $orfa = $this->criarEmpresa();
        $sozinha = $this->criarSociedade($orfa, [], 'Orfa Ltda');
        $this->criarRegra($sozinha);

        $this->artisan('societario:gerar-obrigacoes')->assertSuccessful();

        $this->assertSame(2, ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)->count());
        $this->assertSame(0, ObrigacaoSocietaria::where('sociedade_id', $sozinha->id)->count());

        $evento = ObrigacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->firstOrFail()
            ->eventos()
            ->where('tipo_evento', ObrigacaoEvento::EVENTO_CRIADA)
            ->firstOrFail();

        $this->assertSame($owner->id, $evento->user_id);
    }

    public function test_comando_aceita_uma_sociedade_especifica(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);

        $alvo = $this->criarSociedade($empresa, [], 'Alvo Ltda');
        $this->criarRegra($alvo, ['gerar_demonstracoes_financeiras' => false]);

        $outra = $this->criarSociedade($empresa, [], 'Outra Ltda');
        $this->criarRegra($outra, ['gerar_demonstracoes_financeiras' => false]);

        $this->artisan('societario:gerar-obrigacoes', ['--sociedade' => $alvo->id])->assertSuccessful();

        $this->assertSame(2, ObrigacaoSocietaria::where('sociedade_id', $alvo->id)->count());
        $this->assertSame(0, ObrigacaoSocietaria::where('sociedade_id', $outra->id)->count());
    }

    public function test_sociedade_que_estoura_nao_derruba_as_seguintes(): void
    {
        Carbon::setTestNow('2026-06-15');

        $empresa = $this->criarEmpresa();
        $this->owner($empresa);

        // A quebrada vem antes na ordem do comando (empresa_id, id).
        $quebrada = $this->criarSociedade($empresa, [], 'Quebrada Ltda');
        $this->criarRegra($quebrada, ['gerar_demonstracoes_financeiras' => false]);

        $sadia = $this->criarSociedade($empresa, [], 'Sadia Ltda');
        $this->criarRegra($sadia, ['gerar_demonstracoes_financeiras' => false]);

        // O dispatcher de eventos e recriado a cada teste, entao este listener
        // nao vaza para os proximos. Ele simula qualquer falha dentro de
        // `gerar()` -- e o que o try/catch por sociedade do comando existe para
        // conter.
        ObrigacaoSocietaria::creating(function (ObrigacaoSocietaria $o) use ($quebrada) {
            if ((int) $o->sociedade_id === $quebrada->id) {
                throw new \RuntimeException('falha simulada no cálculo');
            }
        });

        $this->artisan('societario:gerar-obrigacoes')
            ->expectsOutputToContain('falha simulada no cálculo')
            ->expectsOutputToContain('1 com falha')
            ->assertSuccessful();

        $this->assertSame(0, ObrigacaoSocietaria::where('sociedade_id', $quebrada->id)->count());
        $this->assertSame(2, ObrigacaoSocietaria::where('sociedade_id', $sadia->id)->count());
    }

    // ------------------------------------------------- cascata do autor

    public function test_autor_e_quem_criou_a_sociedade_quando_nao_ha_owner(): void
    {
        $empresa = $this->criarEmpresa();

        // Sem owner: o vinculo mais antigo NAO e o criador, para o degrau 3
        // nao poder ser confundido com o degrau 2.
        $antigo = $this->usuarioCom($empresa, ['societario.visualizar']);
        $criador = $this->usuarioCom($empresa, ['societario.visualizar']);

        $sociedade = $this->criarSociedade($empresa);
        $this->registrarCriacaoNaTrilha($sociedade, $criador->id);

        $this->assertSame($criador->id, ObrigacaoGeradorService::autorPara($sociedade)?->id);
        $this->assertNotSame($antigo->id, $criador->id);
    }

    public function test_criador_sem_vinculo_ativo_cede_para_qualquer_usuario_ativo(): void
    {
        $empresa = $this->criarEmpresa();

        $ativo = $this->usuarioCom($empresa, ['societario.visualizar']);
        $desligado = $this->usuarioCom($empresa, ['societario.visualizar']);
        UserEmpresa::where('user_id', $desligado->id)->update(['ativo' => false]);

        $sociedade = $this->criarSociedade($empresa);
        $this->registrarCriacaoNaTrilha($sociedade, $desligado->id);

        $this->assertSame($ativo->id, ObrigacaoGeradorService::autorPara($sociedade)?->id);
    }

    public function test_sem_owner_e_sem_criador_rastreavel_usa_o_vinculo_mais_antigo(): void
    {
        $empresa = $this->criarEmpresa();

        $primeiro = $this->usuarioCom($empresa, ['societario.visualizar']);
        $this->usuarioCom($empresa, ['societario.visualizar']);

        $sociedade = $this->criarSociedade($empresa);

        $this->assertSame($primeiro->id, ObrigacaoGeradorService::autorPara($sociedade)?->id);
    }

    public function test_owner_ganha_do_criador(): void
    {
        $empresa = $this->criarEmpresa();

        $criador = $this->usuarioCom($empresa, ['societario.visualizar']);
        $owner = $this->owner($empresa);

        $sociedade = $this->criarSociedade($empresa);
        $this->registrarCriacaoNaTrilha($sociedade, $criador->id);

        $this->assertSame($owner->id, ObrigacaoGeradorService::autorPara($sociedade)?->id);
    }

    /**
     * A trilha do `Auditable` grava `user_id` do request; num teste sem HTTP
     * ela nasce nula, entao a linha "com autor" e escrita aqui a mao -- que e
     * exatamente a linha que a producao teria.
     */
    private function registrarCriacaoNaTrilha(Sociedade $sociedade, int $userId): void
    {
        ActivityLog::create([
            'acao' => ActivityLog::ACAO_CREATED,
            'entidade' => 'Sociedade',
            'entidade_id' => $sociedade->id,
            'user_id' => $userId,
            'empresa_id' => $sociedade->empresa_id,
            'descricao' => 'Sociedade criada',
        ]);
    }
}
