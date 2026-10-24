<?php

namespace Tests\Feature\Societario;

use App\Mail\DigestDiarioMail;
use App\Models\Assinatura;
use App\Models\ConfiguracaoSaas;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Notificacao;
use App\Models\Parte;
use App\Models\Plano;
use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\Societario\RegraSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Societario\ObrigacaoAvisoService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tarefa 4 da fatia B: os alertas de obrigacao societaria no sino, o digest
 * diario e os indicadores de obrigacao na visao geral.
 *
 * Cobre os criterios 11 (um aviso em cada limiar -- 90/60/30/15/5, no dia e
 * depois de vencida --, com deep link, e segunda execucao sem duplicar), 12
 * (override da obrigacao prevalece sobre a regra; sem responsavel avisa quem
 * pode editar mais os owners; `notificacoes_ativas` respeitado) e 13 (o digest
 * inclui `societario_obrigacao`), alem da visao geral e da empresa cujo plano
 * nao tem o modulo.
 */
class AlertasObrigacoesTest extends TestCase
{
    use RefreshDatabase;

    private const COMANDO = 'societario:alertar-obrigacoes';

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Relogio fixo: os limiares sao contados em dias e uma virada de meia
        // noite no meio da suite trocaria "faltam 5" por "faltam 4".
        Carbon::setTestNow(Carbon::parse('2026-09-03 09:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ------------------------------------------------------------- cenarios

    private function criarEmpresa(): Empresa
    {
        $this->seq++;

        return Empresa::forceCreate([
            'razao_social' => "Empresa Alertas {$this->seq}",
            'cnpj' => sprintf('%02d.111.222/0001-33', $this->seq),
            'email' => "alertas{$this->seq}@exemplo.test",
            'ativo' => true,
        ]);
    }

    /** Assinatura ativa cujo plano lista exatamente estes modulos. */
    private function planoCom(Empresa $empresa, array $modulos): void
    {
        $this->seq++;
        $plano = Plano::create([
            'nome' => "Plano {$this->seq}",
            'valor' => 100,
            'duracao' => 12,
            'modulos' => $modulos,
            'ativo' => true,
        ]);

        Assinatura::create([
            'plano_id' => $plano->id,
            'empresa_id' => $empresa->id,
            'data_inicio' => now()->subMonth(),
            'data_fim' => now()->addMonth(),
            'ativo' => true,
            'valor_plano' => 100,
        ]);
    }

    /** Usuario nao-owner com exatamente as habilidades pedidas. */
    private function usuarioCom(Empresa $empresa, array $habilidades, array $vinculo = []): User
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

        $user = User::factory()->create([
            'tipo' => 'empresa',
            'email' => "user{$this->seq}@exemplo.test",
            'email_verified_at' => now(),
        ]);

        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => false,
            'grupo_id' => $grupo->id,
            'ativo' => true,
            ...$vinculo,
        ]);

        return $user;
    }

    /** O destinatario tipico: edita o societario e recebe avisos. */
    private function editor(Empresa $empresa, array $vinculo = []): User
    {
        return $this->usuarioCom(
            $empresa,
            ['societario.visualizar', 'societario.editar', 'notificacoes.receber'],
            $vinculo
        );
    }

    private function owner(Empresa $empresa): User
    {
        $this->seq++;
        $user = User::factory()->create([
            'tipo' => 'empresa',
            'email' => "owner{$this->seq}@exemplo.test",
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

    private function criarSociedade(Empresa $empresa, string $nome = 'Alfa Ltda'): Sociedade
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
        ]);
    }

    private function criarObrigacao(Sociedade $s, array $extra = []): ObrigacaoSocietaria
    {
        return ObrigacaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'tipo' => ObrigacaoSocietaria::TIPO_ASSEMBLEIA,
            'titulo' => 'Assembleia geral ordinária',
            'data_limite' => Carbon::today()->addDays(90)->toDateString(),
            ...$extra,
        ]);
    }

    /** Empresa com plano do societario + sociedade, o cenario base. */
    private function cenario(): array
    {
        $empresa = $this->criarEmpresa();
        $this->planoCom($empresa, ['societario', 'contratos']);

        return [$empresa, $this->criarSociedade($empresa)];
    }

    private function rodar(): void
    {
        $this->artisan(self::COMANDO)->assertExitCode(0);
    }

    private function avisosDe(ObrigacaoSocietaria $o)
    {
        return Notificacao::where('obrigacao_societaria_id', $o->id)->get();
    }

    // ------------------------------------------------------- criterio 11

    /**
     * 90, 60, 30, 15, 5 dias, o dia do vencimento e o dia seguinte a ele: um
     * aviso em cada, para o responsavel, com o deep link da obrigacao.
     */
    public function test_criterio_11_cada_limiar_gera_um_aviso_para_o_responsavel(): void
    {
        [$empresa, $sociedade] = $this->cenario();
        $responsavel = $this->editor($empresa);

        foreach ([90, 60, 30, 15, 5, 0, -1] as $dias) {
            $obrigacao = $this->criarObrigacao($sociedade, [
                'titulo' => "Obrigação de {$dias}",
                'data_limite' => Carbon::today()->addDays($dias)->toDateString(),
                'responsavel_id' => $responsavel->id,
            ]);

            $this->rodar();

            $avisos = $this->avisosDe($obrigacao);

            $this->assertCount(1, $avisos, "esperava um aviso para o limiar {$dias}");

            $aviso = $avisos->first();
            $this->assertSame($responsavel->id, $aviso->user_id);
            $this->assertSame($empresa->id, $aviso->empresa_id);
            $this->assertSame(ObrigacaoAvisoService::TIPO, $aviso->tipo);
            $this->assertFalse((bool) $aviso->lida);
            $this->assertSame(
                "/societario/obrigacoes/{$obrigacao->id}",
                $aviso->deep_link,
                'o aviso precisa levar para a ficha da obrigação'
            );

            // Vencida usa o limiar unico -1, nao o numero de dias de atraso.
            $this->assertSame(
                $dias < 0 ? ObrigacaoAvisoService::DIAS_VENCIDA : $dias,
                (int) $aviso->dias_antes_vencimento
            );
        }
    }

    public function test_criterio_11_segunda_execucao_nao_duplica(): void
    {
        [$empresa, $sociedade] = $this->cenario();
        $responsavel = $this->editor($empresa);

        $obrigacao = $this->criarObrigacao($sociedade, [
            'data_limite' => Carbon::today()->addDays(30)->toDateString(),
            'responsavel_id' => $responsavel->id,
        ]);

        $this->rodar();
        $this->rodar();
        $this->rodar();

        $this->assertCount(1, $this->avisosDe($obrigacao));
    }

    /** Dia que nao e limiar nenhum nao gera aviso. */
    public function test_criterio_11_dia_fora_dos_limiares_nao_avisa(): void
    {
        [$empresa, $sociedade] = $this->cenario();
        $responsavel = $this->editor($empresa);

        $obrigacao = $this->criarObrigacao($sociedade, [
            'data_limite' => Carbon::today()->addDays(45)->toDateString(),
            'responsavel_id' => $responsavel->id,
        ]);

        $this->rodar();

        $this->assertCount(0, $this->avisosDe($obrigacao));
    }

    /** Vencida avisa UMA vez, nao todo dia enquanto continuar em aberto. */
    public function test_criterio_11_vencida_avisa_uma_unica_vez(): void
    {
        [$empresa, $sociedade] = $this->cenario();
        $responsavel = $this->editor($empresa);

        $obrigacao = $this->criarObrigacao($sociedade, [
            'data_limite' => Carbon::today()->subDay()->toDateString(),
            'responsavel_id' => $responsavel->id,
        ]);

        $this->rodar();

        Carbon::setTestNow(Carbon::now()->addDays(4));
        $this->rodar();

        $avisos = $this->avisosDe($obrigacao);
        $this->assertCount(1, $avisos);
        $this->assertSame(ObrigacaoAvisoService::DIAS_VENCIDA, (int) $avisos->first()->dias_antes_vencimento);
    }

    /** Concluida ou cancelada saiu da agenda: nao vira aviso. */
    public function test_criterio_11_obrigacao_encerrada_nao_avisa(): void
    {
        [$empresa, $sociedade] = $this->cenario();
        $responsavel = $this->editor($empresa);

        $concluida = $this->criarObrigacao($sociedade, [
            'data_limite' => Carbon::today()->addDays(5)->toDateString(),
            'responsavel_id' => $responsavel->id,
            'status' => ObrigacaoSocietaria::STATUS_CONCLUIDA,
        ]);
        $cancelada = $this->criarObrigacao($sociedade, [
            'data_limite' => Carbon::today()->addDays(5)->toDateString(),
            'responsavel_id' => $responsavel->id,
            'status' => ObrigacaoSocietaria::STATUS_CANCELADA,
        ]);

        $this->rodar();

        $this->assertCount(0, $this->avisosDe($concluida));
        $this->assertCount(0, $this->avisosDe($cancelada));
    }

    /**
     * Obrigacao SEM PRAZO (NOJUR-1) nao tem de que ser avisada: nao ha data
     * para contar dias ate, e "vence em ? dias" nao e aviso, e ruido. O
     * comando a ignora sem tropecar -- e, no mesmo passe, continua avisando
     * normalmente das que tem prazo.
     */
    public function test_obrigacao_sem_prazo_nao_gera_aviso_e_nao_quebra_o_comando(): void
    {
        [$empresa, $sociedade] = $this->cenario();
        $responsavel = $this->editor($empresa);

        $semPrazo = $this->criarObrigacao($sociedade, [
            'titulo' => 'Manter o livro de atas em dia',
            'data_limite' => null,
            'responsavel_id' => $responsavel->id,
        ]);
        $comPrazo = $this->criarObrigacao($sociedade, [
            'data_limite' => Carbon::today()->addDays(5)->toDateString(),
            'responsavel_id' => $responsavel->id,
        ]);

        $this->rodar();

        $this->assertCount(0, $this->avisosDe($semPrazo));
        $this->assertCount(1, $this->avisosDe($comPrazo), 'a sem prazo levou junto a que tinha prazo');
    }

    // ------------------------------------------------------- criterio 12

    /** O override da obrigacao manda; o limiar da regra deixa de valer. */
    public function test_criterio_12_override_da_obrigacao_prevalece_sobre_a_regra(): void
    {
        [$empresa, $sociedade] = $this->cenario();
        $responsavel = $this->editor($empresa);

        $regra = RegraSocietaria::create([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $sociedade->id,
            'alertas_dias' => [90, 60],
        ]);

        $comOverride = $this->criarObrigacao($sociedade, [
            'titulo' => 'Com override',
            'data_limite' => Carbon::today()->addDays(45)->toDateString(),
            'responsavel_id' => $responsavel->id,
            'regra_origem_id' => $regra->id,
            'alertas_dias' => [45],
        ]);

        // Mesma regra, mesmo dia (45), SEM override: 45 nao esta na regra.
        $semOverride = $this->criarObrigacao($sociedade, [
            'titulo' => 'Sem override',
            'data_limite' => Carbon::today()->addDays(45)->toDateString(),
            'responsavel_id' => $responsavel->id,
            'regra_origem_id' => $regra->id,
        ]);

        // Herda a regra: 60 dias avisa, apesar de 60 nao estar no override acima.
        $daRegra = $this->criarObrigacao($sociedade, [
            'titulo' => 'Herda a regra',
            'data_limite' => Carbon::today()->addDays(60)->toDateString(),
            'responsavel_id' => $responsavel->id,
            'regra_origem_id' => $regra->id,
        ]);

        $this->rodar();

        $this->assertCount(1, $this->avisosDe($comOverride));
        $this->assertCount(0, $this->avisosDe($semOverride));
        $this->assertCount(1, $this->avisosDe($daRegra));
    }

    /**
     * Sem responsavel o aviso vai para quem pode mexer no societario -- mais os
     * owners, que passam por cima da habilidade. Quem so visualiza fica de fora.
     */
    public function test_criterio_12_sem_responsavel_avisa_editores_e_owners(): void
    {
        [$empresa, $sociedade] = $this->cenario();

        $owner = $this->owner($empresa);
        $editor = $this->editor($empresa);
        $somenteLeitura = $this->usuarioCom($empresa, ['societario.visualizar', 'notificacoes.receber']);
        $deOutraEmpresa = $this->editor($this->criarEmpresa());

        $obrigacao = $this->criarObrigacao($sociedade, [
            'data_limite' => Carbon::today()->addDays(15)->toDateString(),
        ]);

        $this->rodar();

        $avisados = $this->avisosDe($obrigacao)->pluck('user_id')->sort()->values()->all();

        $this->assertSame([$owner->id, $editor->id], collect($avisados)->sort()->values()->all());
        $this->assertNotContains($somenteLeitura->id, $avisados);
        $this->assertNotContains($deOutraEmpresa->id, $avisados);
    }

    /** Quem desligou os avisos no proprio perfil nao recebe nada. */
    public function test_criterio_12_notificacoes_ativas_desligado_nao_recebe(): void
    {
        [$empresa, $sociedade] = $this->cenario();

        $mudo = $this->editor($empresa, ['notificacoes_ativas' => false]);

        $obrigacao = $this->criarObrigacao($sociedade, [
            'data_limite' => Carbon::today()->addDays(5)->toDateString(),
            'responsavel_id' => $mudo->id,
        ]);

        $this->rodar();

        $this->assertCount(0, $this->avisosDe($obrigacao));
        $this->assertCount(0, ObrigacaoAvisoService::destinatarios($obrigacao));
    }

    /** Sem `notificacoes.receber` o usuario nao entra na lista, nem como responsavel. */
    public function test_criterio_12_responsavel_sem_habilidade_de_receber_fica_de_fora(): void
    {
        [$empresa, $sociedade] = $this->cenario();

        $semReceber = $this->usuarioCom($empresa, ['societario.visualizar', 'societario.editar']);

        $obrigacao = $this->criarObrigacao($sociedade, [
            'data_limite' => Carbon::today()->addDays(5)->toDateString(),
            'responsavel_id' => $semReceber->id,
        ]);

        $this->rodar();

        $this->assertCount(0, $this->avisosDe($obrigacao));
    }

    /**
     * Responsavel definido: so ele. A obrigacao tem dono, e cair de volta na
     * lista dos editores transformaria o recado em mural.
     */
    public function test_criterio_12_com_responsavel_o_owner_nao_e_avisado(): void
    {
        [$empresa, $sociedade] = $this->cenario();

        $this->owner($empresa);
        $responsavel = $this->editor($empresa);

        $obrigacao = $this->criarObrigacao($sociedade, [
            'data_limite' => Carbon::today()->addDays(5)->toDateString(),
            'responsavel_id' => $responsavel->id,
        ]);

        $this->rodar();

        $avisos = $this->avisosDe($obrigacao);
        $this->assertCount(1, $avisos);
        $this->assertSame($responsavel->id, $avisos->first()->user_id);
    }

    // --------------------------------------------------------- modulo do plano

    public function test_empresa_sem_o_modulo_societario_nao_recebe_aviso(): void
    {
        $empresa = $this->criarEmpresa();
        $this->planoCom($empresa, ['contratos']);
        $sociedade = $this->criarSociedade($empresa);
        $responsavel = $this->editor($empresa);

        $obrigacao = $this->criarObrigacao($sociedade, [
            'data_limite' => Carbon::today()->addDays(5)->toDateString(),
            'responsavel_id' => $responsavel->id,
        ]);

        $this->rodar();

        $this->assertCount(0, $this->avisosDe($obrigacao));
    }

    /** Empresa sem plano nenhum continua liberada (retrocompatibilidade). */
    public function test_empresa_sem_plano_continua_recebendo(): void
    {
        $empresa = $this->criarEmpresa();
        $sociedade = $this->criarSociedade($empresa);
        $responsavel = $this->editor($empresa);

        $obrigacao = $this->criarObrigacao($sociedade, [
            'data_limite' => Carbon::today()->addDays(5)->toDateString(),
            'responsavel_id' => $responsavel->id,
        ]);

        $this->rodar();

        $this->assertCount(1, $this->avisosDe($obrigacao));
    }

    // ------------------------------------------------------- criterio 13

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

    public function test_criterio_13_digest_inclui_o_aviso_societario(): void
    {
        $this->prepararEmail();

        [$empresa, $sociedade] = $this->cenario();
        $responsavel = $this->editor($empresa);

        $obrigacao = $this->criarObrigacao($sociedade, [
            'data_limite' => Carbon::today()->addDays(5)->toDateString(),
            'responsavel_id' => $responsavel->id,
        ]);

        $this->rodar();
        $this->artisan('notificacoes:enviar-digest-diario')->assertExitCode(0);

        Mail::assertSent(DigestDiarioMail::class, function (DigestDiarioMail $mail) use ($responsavel, $obrigacao) {
            if (! $mail->hasTo($responsavel->email)) {
                return false;
            }

            $item = collect($mail->itens)->firstWhere('categoria', 'Obrigação societária');

            return $item !== null
                && $item['deep_link'] === "/societario/obrigacoes/{$obrigacao->id}"
                && $item['vencimento'] === $obrigacao->data_limite->format('d/m/Y');
        });

        $this->assertDatabaseHas('notificacoes', [
            'obrigacao_societaria_id' => $obrigacao->id,
            'email_enviado' => true,
        ]);
    }

    /** Plano sem o modulo: o aviso e marcado como enviado, mas nao vira e-mail. */
    public function test_criterio_13_digest_ignora_societario_fora_do_plano(): void
    {
        $this->prepararEmail();

        $empresa = $this->criarEmpresa();
        $this->planoCom($empresa, ['contratos']);
        $sociedade = $this->criarSociedade($empresa);
        $responsavel = $this->editor($empresa);

        $obrigacao = $this->criarObrigacao($sociedade, [
            'data_limite' => Carbon::today()->addDays(5)->toDateString(),
            'responsavel_id' => $responsavel->id,
        ]);

        // O comando de alertas nem criaria o aviso aqui; a linha e escrita a mao
        // para exercitar a rede de seguranca do digest (empresa que trocou de
        // plano depois de a notificacao existir).
        Notificacao::create([
            'empresa_id' => $empresa->id,
            'user_id' => $responsavel->id,
            'obrigacao_societaria_id' => $obrigacao->id,
            'dias_antes_vencimento' => 5,
            'admin' => false,
            'tipo' => ObrigacaoAvisoService::TIPO,
            'titulo' => 'Assembleia vence em 5 dias',
            'mensagem' => 'x',
            'lida' => false,
        ]);

        $this->artisan('notificacoes:enviar-digest-diario')->assertExitCode(0);

        Mail::assertNotSent(DigestDiarioMail::class);
        $this->assertDatabaseHas('notificacoes', [
            'obrigacao_societaria_id' => $obrigacao->id,
            'email_enviado' => true,
        ]);
    }

    /** Aviso enderecado a um usuario nao entra no digest dos outros. */
    public function test_criterio_13_digest_respeita_o_destinatario_do_aviso(): void
    {
        $this->prepararEmail();

        [$empresa, $sociedade] = $this->cenario();
        $responsavel = $this->editor($empresa);
        $outro = $this->editor($empresa);

        $this->criarObrigacao($sociedade, [
            'data_limite' => Carbon::today()->addDays(5)->toDateString(),
            'responsavel_id' => $responsavel->id,
        ]);

        $this->rodar();
        $this->artisan('notificacoes:enviar-digest-diario')->assertExitCode(0);

        Mail::assertSent(DigestDiarioMail::class, fn (DigestDiarioMail $m) => $m->hasTo($responsavel->email));
        Mail::assertNotSent(DigestDiarioMail::class, fn (DigestDiarioMail $m) => $m->hasTo($outro->email));
    }

    // -------------------------------------------------------- visao geral

    private function visaoGeral(Empresa $empresa, User $user): array
    {
        Sanctum::actingAs($user);

        $resposta = $this->getJson(
            '/api/empresa/societario/visao-geral',
            ['X-Empresa-Id' => (string) $empresa->id]
        );

        $resposta->assertOk();

        return $resposta->json();
    }

    public function test_visao_geral_traz_contagens_e_proximas_obrigacoes(): void
    {
        [$empresa, $sociedade] = $this->cenario();
        $editor = $this->editor($empresa);

        // 2 criticas (uma vencida, uma em 3 dias), 1 de atencao, 1 normal.
        $vencida = $this->criarObrigacao($sociedade, [
            'titulo' => 'Vencida',
            'data_limite' => Carbon::today()->subDays(2)->toDateString(),
            'responsavel_id' => $editor->id,
        ]);
        $critica = $this->criarObrigacao($sociedade, [
            'titulo' => 'Crítica',
            'data_limite' => Carbon::today()->addDays(3)->toDateString(),
        ]);
        $atencao = $this->criarObrigacao($sociedade, [
            'titulo' => 'Atenção',
            'data_limite' => Carbon::today()->addDays(20)->toDateString(),
        ]);
        $this->criarObrigacao($sociedade, [
            'titulo' => 'Normal',
            'data_limite' => Carbon::today()->addDays(200)->toDateString(),
        ]);
        // Encerradas nao contam nem aparecem.
        $this->criarObrigacao($sociedade, [
            'titulo' => 'Concluída',
            'data_limite' => Carbon::today()->addDay()->toDateString(),
            'status' => ObrigacaoSocietaria::STATUS_CONCLUIDA,
        ]);

        $corpo = $this->visaoGeral($empresa, $editor);

        $this->assertSame(4, $corpo['indicadores']['obrigacoes_pendentes']);
        $this->assertSame(2, $corpo['indicadores']['pendencias_criticas']);

        $proximas = $corpo['proximas_obrigacoes'];
        $this->assertCount(4, $proximas);

        // Vencidas primeiro: a lista e ordenada pela data limite.
        $this->assertSame($vencida->id, $proximas[0]['id']);
        $this->assertSame('vencida', $proximas[0]['criticidade']);
        $this->assertSame('Alfa Ltda', $proximas[0]['sociedade']['razao_social']);
        $this->assertSame($sociedade->id, $proximas[0]['sociedade_id']);
        $this->assertSame(['id' => $editor->id, 'nome' => $editor->name], $proximas[0]['responsavel']);
        $this->assertSame($vencida->data_limite->toDateString(), $proximas[0]['data_limite']);

        $this->assertSame($critica->id, $proximas[1]['id']);
        $this->assertSame('critica', $proximas[1]['criticidade']);
        $this->assertNull($proximas[1]['responsavel']);

        $this->assertSame($atencao->id, $proximas[2]['id']);
        $this->assertSame('atencao', $proximas[2]['criticidade']);
        $this->assertSame('normal', $proximas[3]['criticidade']);
    }

    public function test_visao_geral_limita_as_dez_proximas_obrigacoes(): void
    {
        [$empresa, $sociedade] = $this->cenario();
        $editor = $this->editor($empresa);

        for ($i = 1; $i <= 14; $i++) {
            $this->criarObrigacao($sociedade, [
                'titulo' => "Obrigação {$i}",
                'data_limite' => Carbon::today()->addDays($i)->toDateString(),
            ]);
        }

        $corpo = $this->visaoGeral($empresa, $editor);

        $this->assertSame(14, $corpo['indicadores']['obrigacoes_pendentes']);
        $this->assertCount(10, $corpo['proximas_obrigacoes']);
        $this->assertSame('Obrigação 1', $corpo['proximas_obrigacoes'][0]['titulo']);
        $this->assertSame('Obrigação 10', $corpo['proximas_obrigacoes'][9]['titulo']);
    }

    /** Obrigacao de outra empresa nao entra na visao geral desta. */
    public function test_visao_geral_nao_conta_obrigacao_de_outra_empresa(): void
    {
        [$empresa, $sociedade] = $this->cenario();
        $editor = $this->editor($empresa);

        [$outra, $sociedadeAlheia] = $this->cenario();
        $this->criarObrigacao($sociedadeAlheia, [
            'titulo' => 'Da outra empresa',
            'data_limite' => Carbon::today()->addDay()->toDateString(),
        ]);

        $this->criarObrigacao($sociedade, [
            'titulo' => 'Desta empresa',
            'data_limite' => Carbon::today()->addDays(9)->toDateString(),
        ]);

        $corpo = $this->visaoGeral($empresa, $editor);

        $this->assertSame(1, $corpo['indicadores']['obrigacoes_pendentes']);
        $this->assertCount(1, $corpo['proximas_obrigacoes']);
        $this->assertSame('Desta empresa', $corpo['proximas_obrigacoes'][0]['titulo']);
    }

    // ----------------------------------------------- faixa unificada (T2)

    /**
     * Ruling da coordenacao: `alertas_dias` da obrigacao passa a valer a MESMA
     * faixa da regra -- 1..365, sem repetidos. 0 e o proprio dia do vencimento
     * (que o comando cobre sozinho) e 3650 esta fora da janela de varredura:
     * aceitar qualquer um dos dois seria gravar um alerta que nunca dispara.
     */
    public function test_alertas_dias_da_obrigacao_usa_a_mesma_faixa_da_regra(): void
    {
        [$empresa, $sociedade] = $this->cenario();
        $editor = $this->editor($empresa);
        Sanctum::actingAs($editor);

        $cabecalho = ['X-Empresa-Id' => (string) $empresa->id];
        $base = [
            'tipo' => ObrigacaoSocietaria::TIPO_ASSEMBLEIA,
            'titulo' => 'Assembleia',
            'data_limite' => Carbon::today()->addDays(30)->toDateString(),
        ];
        $rota = "/api/empresa/societario/sociedades/{$sociedade->id}/obrigacoes";

        foreach ([[0], [366], [30, 30]] as $invalido) {
            $this->postJson($rota, [...$base, 'alertas_dias' => $invalido], $cabecalho)
                ->assertStatus(422)
                ->assertJsonValidationErrors(['alertas_dias.0']);
        }

        // Aceita as duas bordas; o servico grava ja normalizado (desc, sem
        // repetidos), como `RegraSocietaria::normalizarAlertas()` manda.
        $this->postJson($rota, [...$base, 'alertas_dias' => [1, 365]], $cabecalho)
            ->assertStatus(201)
            ->assertJsonPath('obrigacao.alertas_dias', [365, 1]);
    }
}
