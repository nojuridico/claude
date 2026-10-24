<?php

namespace Tests\Feature\Societario;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Parte;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\AlteracaoSocietaria;
use App\Models\Societario\AtoDocumento;
use App\Models\Societario\AtoEvento;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\Societario\VersaoSocietaria;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tarefa 5 da fatia A: o NUCLEO do modulo -- alteracoes estruturadas, validacao
 * do ato registrado e versoes societarias (secao 15 da spec).
 *
 * A regra que tudo aqui protege: NADA fora da validacao muda a posicao
 * societaria a partir de um ato, e a validacao acontece inteira ou nao
 * acontece. Se o quadro resultante nao fecha em 100%, nenhuma linha nasce,
 * nenhuma e encerrada e o ato continua `registrado`.
 *
 * Cobre os criterios 15 (constituicao -> V1), 16 (alteracao de quadro e o
 * rollback total), 17 (endereco/razao na Parte, capital na sociedade,
 * `dados_antes`), 18 (ata que conclui sem versao), 19 (uma unica versao vigente
 * e `versao_base_desatualizada`) e 20 (evento `validado` com usuario), alem do
 * CRUD das alteracoes e da leitura das versoes.
 */
class ValidacaoTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private const BASE = '/api/empresa/societario';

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

    /** O usuario completo desta tarefa: enxerga, edita e valida registros. */
    private function validador(Empresa $empresa): User
    {
        return $this->usuarioCom($empresa, [
            'societario.visualizar',
            'societario.editar',
            'societario.validar_registros',
        ]);
    }

    private function cabecalho(Empresa $empresa): array
    {
        return ['X-Empresa-Id' => (string) $empresa->id];
    }

    private function criarParte(Empresa $empresa, string $nome, string $tipo = 'pf'): Parte
    {
        $this->seq++;

        return Parte::forceCreate([
            'empresa_id' => $empresa->id,
            'tipo' => $tipo,
            'documento' => sprintf('%011d', 10000000000 + $this->seq),
            'razao_social' => $nome,
        ]);
    }

    private function criarSociedade(Empresa $empresa, string $nome = 'Alfa Ltda'): Sociedade
    {
        $parte = $this->criarParte($empresa, $nome, 'pj');

        return Sociedade::create([
            'empresa_id' => $empresa->id,
            'parte_id' => $parte->id,
            'tipo_societario' => Sociedade::TIPO_LTDA,
            'capital_social' => 100000.00,
            'capital_integralizado' => 100000.00,
            'objeto_social' => 'Comércio de peças.',
        ]);
    }

    /** Um ato ja `registrado`, com data e documento -- o ponto de partida da validacao. */
    private function atoRegistrado(Sociedade $s, array $extra = []): AtoSocietario
    {
        $ato = AtoSocietario::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'tipo_ato' => AtoSocietario::TIPO_ALTERACAO_CONTRATUAL,
            'titulo' => 'Alteração contratual',
            'data_registro' => '2024-03-10',
            'versao_base_id' => $s->versaoVigente()?->id,
            ...$extra,
        ]);

        $ato->forceFill(['status' => AtoSocietario::STATUS_REGISTRADO])->save();
        $this->anexarRegistrado($ato);

        return $ato->refresh();
    }

    private function anexarRegistrado(AtoSocietario $ato): AtoDocumento
    {
        return AtoDocumento::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'papel' => AtoDocumento::PAPEL_REGISTRADO,
            'arquivo' => "societario/{$ato->sociedade_id}/{$ato->id}/registrado_v1.pdf",
            'nome_original' => 'registrado.pdf',
            'mime' => 'application/pdf',
            'tamanho' => 10,
            'versao' => 1,
        ]);
    }

    private function alteracao(AtoSocietario $ato, string $tipo, array $dadosDepois, ?array $dadosAntes = null): AlteracaoSocietaria
    {
        return AlteracaoSocietaria::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'tipo' => $tipo,
            'dados_antes' => $dadosAntes,
            'dados_depois' => $dadosDepois,
        ]);
    }

    private function participacao(Sociedade $s, Parte $socio, string $percentual, array $extra = []): ParticipacaoSocietaria
    {
        return ParticipacaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'socio_parte_id' => $socio->id,
            'percentual' => $percentual,
            'data_inicio' => '2020-01-01',
            ...$extra,
        ]);
    }

    private function administracao(Sociedade $s, Parte $pessoa, array $extra = []): AdministracaoSocietaria
    {
        return AdministracaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'pessoa_parte_id' => $pessoa->id,
            'cargo' => AdministracaoSocietaria::CARGO_ADMINISTRADOR,
            'data_inicio' => '2020-01-01',
            ...$extra,
        ]);
    }

    private function validar(Empresa $empresa, AtoSocietario $ato)
    {
        return $this->postJson(self::BASE."/atos/{$ato->id}/validar", [], $this->cabecalho($empresa));
    }

    // ---------------------------------------------------------------- gates

    public function test_validar_sem_a_habilidade_de_validar_registros_recebe_403(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->atoRegistrado($alfa, ['tipo_ato' => AtoSocietario::TIPO_APROVACAO_CONTAS]);

        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar', 'societario.editar']));

        $this->validar($empresa, $ato)
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.validar_registros');

        $this->assertSame(AtoSocietario::STATUS_REGISTRADO, $ato->refresh()->status);
    }

    public function test_cadastrar_alteracao_sem_editar_recebe_403(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->atoRegistrado($alfa);

        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar']));

        $this->postJson(self::BASE."/atos/{$ato->id}/alteracoes", [
            'tipo' => AlteracaoSocietaria::TIPO_OBJETO_SOCIAL,
            'dados_depois' => ['objeto_social' => 'Novo objeto.'],
        ], $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.editar');
    }

    // -------------------------------------------------------- pre-condicoes

    public function test_ato_que_nao_esta_registrado_nao_valida(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->atoRegistrado($alfa);
        $ato->forceFill(['status' => AtoSocietario::STATUS_AGUARDANDO_REGISTRO])->save();

        Sanctum::actingAs($this->validador($empresa));

        $this->validar($empresa, $ato)
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'ato_nao_registrado');

        $this->assertSame(AtoSocietario::STATUS_AGUARDANDO_REGISTRO, $ato->refresh()->status);
        $this->assertNull($ato->validado_em);
    }

    public function test_ato_sem_documento_registrado_nao_valida(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->atoRegistrado($alfa);
        $ato->documentos()->delete();

        Sanctum::actingAs($this->validador($empresa));

        $this->validar($empresa, $ato)
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'documento_registrado_ausente');

        $this->assertSame(AtoSocietario::STATUS_REGISTRADO, $ato->refresh()->status);
    }

    public function test_sociedade_inativa_nao_valida(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->atoRegistrado($alfa);
        $alfa->update(['status' => Sociedade::STATUS_INATIVA]);

        Sanctum::actingAs($this->validador($empresa));

        $this->validar($empresa, $ato)
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'sociedade_inativa');
    }

    public function test_ato_ja_concluido_nao_valida_de_novo(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->atoRegistrado($alfa);
        $ato->forceFill(['status' => AtoSocietario::STATUS_CONCLUIDO])->save();

        Sanctum::actingAs($this->validador($empresa));

        $this->validar($empresa, $ato)
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'ato_nao_registrado');
    }

    /**
     * Ato registrado ANTES do inicio de uma participacao vigente: encerrar a
     * linha na data do ato criaria um periodo negativo. A validacao para e
     * desfaz tudo, em vez de gravar uma data impossivel.
     */
    public function test_ato_registrado_antes_do_inicio_do_quadro_nao_valida(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');
        $bruno = $this->criarParte($empresa, 'Bruno');

        $antiga = $this->participacao($alfa, $ana, '100', ['data_inicio' => '2024-06-01']);

        $ato = $this->atoRegistrado($alfa); // registrado em 2024-03-10
        $this->alteracao($ato, AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO, [
            'participacoes' => [
                ['socio_parte_id' => $ana->id, 'percentual' => '50'],
                ['socio_parte_id' => $bruno->id, 'percentual' => '50'],
            ],
        ]);

        Sanctum::actingAs($this->validador($empresa));

        $this->validar($empresa, $ato)
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'data_fim_anterior');

        $antiga->refresh();
        $this->assertSame(ParticipacaoSocietaria::STATUS_VIGENTE, $antiga->status);
        $this->assertNull($antiga->data_fim);
        $this->assertSame(1, $alfa->participacoes()->count());
        $this->assertSame(AtoSocietario::STATUS_REGISTRADO, $ato->refresh()->status);
    }

    /**
     * Ato datado ANTES do inicio da versao vigente inverteria a linha do tempo:
     * a V(n) fecharia com `vigente_ate` anterior ao proprio `vigente_desde` e a
     * V(n+1) comecaria antes dela. Como ato validado nao se desfaz, o estrago
     * seria permanente -- a validacao recusa antes de aplicar qualquer coisa.
     */
    public function test_ato_datado_antes_da_versao_vigente_nao_valida(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');
        $this->participacao($alfa, $ana, '100');

        $constituicao = $this->atoRegistrado($alfa, ['tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO]);
        $v1 = VersaoSocietaria::create([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $alfa->id,
            'numero' => 1,
            'ato_id' => $constituicao->id,
            'situacao' => VersaoSocietaria::SITUACAO_VIGENTE,
            'vigente_desde' => '2025-06-01',
        ]);

        // Registrado em 2024-03-10, um ano ANTES do inicio da V1. O quadro nem
        // e tocado -- e exatamente o caso que a guarda do `QuadroService` nao
        // pegava.
        $ato = $this->atoRegistrado($alfa, ['versao_base_id' => $v1->id]);
        $this->alteracao($ato, AlteracaoSocietaria::TIPO_RAZAO_SOCIAL, ['razao_social' => 'Alfa S/A']);

        Sanctum::actingAs($this->validador($empresa));

        $this->validar($empresa, $ato)
            ->assertStatus(422)
            ->assertJsonPath('erro', 'data_registro_retroativa')
            ->assertJsonPath('codigo', 'data_registro_retroativa')
            ->assertJsonPath('vigente_desde', '2025-06-01')
            ->assertJsonPath('versao_numero', 1);

        // Rollback total: nada aplicado, nenhuma versao nova, ato intacto.
        $this->assertSame('Alfa Ltda', $alfa->parte->refresh()->razao_social);
        $this->assertSame(
            0,
            AlteracaoSocietaria::where('ato_id', $ato->id)->whereNotNull('aplicada_em')->count()
        );
        $this->assertSame(1, VersaoSocietaria::where('sociedade_id', $alfa->id)->count());

        $v1->refresh();
        $this->assertSame(VersaoSocietaria::SITUACAO_VIGENTE, $v1->situacao);
        $this->assertNull($v1->vigente_ate);

        $ato->refresh();
        $this->assertSame(AtoSocietario::STATUS_REGISTRADO, $ato->status);
        $this->assertNull($ato->validado_em);
        $this->assertNull($ato->versao_resultante_id);
        $this->assertSame(
            0,
            AtoEvento::where('ato_id', $ato->id)->where('tipo_evento', AtoEvento::EVENTO_VALIDADO)->count()
        );
    }

    /**
     * A guarda vale tambem para os tipos que NAO versionam: a data do ato nao
     * pode ser anterior a posicao vigente que ele pressupoe.
     */
    public function test_guarda_da_data_retroativa_vale_para_ato_que_nao_versiona(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');
        $this->participacao($alfa, $ana, '100');

        $constituicao = $this->atoRegistrado($alfa, ['tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO]);
        $v1 = VersaoSocietaria::create([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $alfa->id,
            'numero' => 1,
            'ato_id' => $constituicao->id,
            'situacao' => VersaoSocietaria::SITUACAO_VIGENTE,
            'vigente_desde' => '2025-06-01',
        ]);

        $ata = $this->atoRegistrado($alfa, [
            'tipo_ato' => AtoSocietario::TIPO_APROVACAO_CONTAS,
            'versao_base_id' => $v1->id,
        ]);

        Sanctum::actingAs($this->validador($empresa));

        $this->validar($empresa, $ata)
            ->assertStatus(422)
            ->assertJsonPath('erro', 'data_registro_retroativa');

        $this->assertSame(AtoSocietario::STATUS_REGISTRADO, $ata->refresh()->status);

        // No MESMO dia do inicio da versao vigente, passa.
        $ata->forceFill(['data_registro' => '2025-06-01'])->save();

        $this->validar($empresa, $ata)
            ->assertStatus(200)
            ->assertJsonPath('versao', null)
            ->assertJsonPath('ato.status', AtoSocietario::STATUS_CONCLUIDO);
    }

    // ---------------------------------------------- criterio 15: constituicao

    public function test_constituicao_com_quadro_em_100_cria_v1_e_o_quadro_com_ato_origem(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');
        $bruno = $this->criarParte($empresa, 'Bruno');

        $ato = $this->atoRegistrado($alfa, [
            'tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO,
            'titulo' => 'Contrato social',
        ]);

        $this->alteracao($ato, AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO, [
            'participacoes' => [
                ['socio_parte_id' => $ana->id, 'percentual' => '60', 'quantidade_quotas' => 60000],
                ['socio_parte_id' => $bruno->id, 'percentual' => '40', 'quantidade_quotas' => 40000],
            ],
        ]);

        $this->alteracao($ato, AlteracaoSocietaria::TIPO_ADMINISTRACAO, [
            'administracoes' => [
                [
                    'pessoa_parte_id' => $ana->id,
                    'cargo' => AdministracaoSocietaria::CARGO_ADMINISTRADOR,
                    'forma_representacao' => AdministracaoSocietaria::REPRESENTACAO_ISOLADA,
                ],
            ],
        ]);

        Sanctum::actingAs($this->validador($empresa));

        $this->validar($empresa, $ato)
            ->assertStatus(200)
            ->assertJsonPath('ato.status', AtoSocietario::STATUS_CONCLUIDO)
            ->assertJsonPath('versao.numero', 1)
            ->assertJsonPath('versao.rotulo', 'V1')
            ->assertJsonPath('versao.situacao', VersaoSocietaria::SITUACAO_VIGENTE)
            ->assertJsonPath('versao.vigente_desde', '2024-03-10')
            ->assertJsonPath('quadro_fecha', true)
            ->assertJsonPath('soma_percentual', '100.0000');

        $ato->refresh();
        $this->assertSame(AtoSocietario::STATUS_CONCLUIDO, $ato->status);
        $this->assertNotNull($ato->validado_em);
        $this->assertNotNull($ato->versao_resultante_id);

        $v1 = VersaoSocietaria::where('sociedade_id', $alfa->id)->firstOrFail();
        $this->assertSame(1, (int) $v1->numero);
        $this->assertSame(VersaoSocietaria::SITUACAO_VIGENTE, $v1->situacao);
        $this->assertSame('2024-03-10', $v1->vigente_desde->toDateString());
        $this->assertNull($v1->vigente_ate);
        $this->assertSame($ato->id, $v1->ato_id);
        $this->assertSame($ato->versao_resultante_id, $v1->id);
        $this->assertNotNull($v1->validada_em);

        $participacoes = $alfa->participacoes()->vigentes()->orderByDesc('percentual')->get();
        $this->assertCount(2, $participacoes);
        foreach ($participacoes as $p) {
            $this->assertSame($ato->id, $p->ato_origem_id);
            $this->assertSame('2024-03-10', $p->data_inicio->toDateString());
            $this->assertNull($p->data_fim);
            $this->assertSame(ParticipacaoSocietaria::STATUS_VIGENTE, $p->status);
        }
        $this->assertSame($ana->id, $participacoes[0]->socio_parte_id);
        $this->assertSame('60.0000', $participacoes[0]->percentual);
        $this->assertSame(60000, $participacoes[0]->quantidade_quotas);

        $admin = $alfa->administracoes()->vigentes()->firstOrFail();
        $this->assertSame($ana->id, $admin->pessoa_parte_id);
        $this->assertSame($ato->id, $admin->ato_nomeacao_id);
        $this->assertSame('2024-03-10', $admin->data_inicio->toDateString());
        $this->assertSame(AdministracaoSocietaria::REPRESENTACAO_ISOLADA, $admin->forma_representacao);
    }

    // ----------------------------------------- criterio 16: troca de quadro

    public function test_alteracao_de_quadro_encerra_o_anterior_e_promove_a_versao(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');
        $bruno = $this->criarParte($empresa, 'Bruno');
        $carla = $this->criarParte($empresa, 'Carla');

        $antiga = $this->participacao($alfa, $ana, '100');

        $constituicao = $this->atoRegistrado($alfa, ['tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO]);
        $v1 = VersaoSocietaria::create([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $alfa->id,
            'numero' => 1,
            'ato_id' => $constituicao->id,
            'situacao' => VersaoSocietaria::SITUACAO_VIGENTE,
            'vigente_desde' => '2020-01-01',
        ]);

        $ato = $this->atoRegistrado($alfa, ['versao_base_id' => $v1->id]);
        $this->alteracao($ato, AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO, [
            'participacoes' => [
                ['socio_parte_id' => $ana->id, 'percentual' => '50'],
                ['socio_parte_id' => $bruno->id, 'percentual' => '30'],
                ['socio_parte_id' => $carla->id, 'percentual' => '20'],
            ],
        ]);

        Sanctum::actingAs($this->validador($empresa));

        $this->validar($empresa, $ato)
            ->assertStatus(200)
            ->assertJsonPath('versao.numero', 2)
            ->assertJsonPath('quadro_fecha', true);

        $antiga->refresh();
        $this->assertSame(ParticipacaoSocietaria::STATUS_ENCERRADA, $antiga->status);
        $this->assertSame('2024-03-10', $antiga->data_fim->toDateString());
        $this->assertSame($ato->id, $antiga->ato_encerramento_id);

        $vigentes = $alfa->participacoes()->vigentes()->get();
        $this->assertCount(3, $vigentes);
        $this->assertEqualsCanonicalizing(
            [$ana->id, $bruno->id, $carla->id],
            $vigentes->pluck('socio_parte_id')->all()
        );

        $v1->refresh();
        $this->assertSame(VersaoSocietaria::SITUACAO_HISTORICA, $v1->situacao);
        $this->assertSame('2024-03-10', $v1->vigente_ate->toDateString());

        $v2 = VersaoSocietaria::where('sociedade_id', $alfa->id)->where('numero', 2)->firstOrFail();
        $this->assertSame(VersaoSocietaria::SITUACAO_VIGENTE, $v2->situacao);
        $this->assertSame('2024-03-10', $v2->vigente_desde->toDateString());
        $this->assertSame(
            1,
            VersaoSocietaria::where('sociedade_id', $alfa->id)->vigentes()->count()
        );
    }

    /**
     * O teste que protege o livro societario: quadro resultante fora de 100% e
     * uma transacao que nao aconteceu. Nem uma linha nova, nem uma encerrada,
     * nem versao, nem status novo do ato.
     */
    public function test_quadro_que_nao_fecha_em_100_aborta_tudo(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');
        $bruno = $this->criarParte($empresa, 'Bruno');

        $antiga = $this->participacao($alfa, $ana, '100');

        $ato = $this->atoRegistrado($alfa);
        $this->alteracao($ato, AlteracaoSocietaria::TIPO_RAZAO_SOCIAL, ['razao_social' => 'Alfa S/A']);
        $alteracaoDoQuadro = $this->alteracao($ato, AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO, [
            'participacoes' => [
                ['socio_parte_id' => $ana->id, 'percentual' => '50'],
                ['socio_parte_id' => $bruno->id, 'percentual' => '30'],
            ],
        ]);

        Sanctum::actingAs($this->validador($empresa));

        $this->validar($empresa, $ato)
            ->assertStatus(422)
            ->assertJsonPath('erro', 'quadro_nao_fecha')
            ->assertJsonPath('soma', '80.0000');

        // Nada mudou: a participacao antiga segue vigente e sozinha...
        $antiga->refresh();
        $this->assertSame(ParticipacaoSocietaria::STATUS_VIGENTE, $antiga->status);
        $this->assertNull($antiga->data_fim);
        $this->assertNull($antiga->ato_encerramento_id);
        $this->assertSame(1, $alfa->participacoes()->count());

        // ...nenhuma versao nasceu...
        $this->assertSame(0, VersaoSocietaria::where('sociedade_id', $alfa->id)->count());

        // ...o ato continua registrado e sem trilha de validacao...
        $ato->refresh();
        $this->assertSame(AtoSocietario::STATUS_REGISTRADO, $ato->status);
        $this->assertNull($ato->validado_em);
        $this->assertNull($ato->versao_resultante_id);

        // ...a razao social (aplicada ANTES do quadro na ordem fixa) voltou...
        $this->assertSame('Alfa Ltda', $alfa->parte->refresh()->razao_social);

        // ...e nenhuma alteracao ficou marcada como aplicada.
        $this->assertNull($alteracaoDoQuadro->refresh()->aplicada_em);
        $this->assertSame(
            0,
            AlteracaoSocietaria::where('ato_id', $ato->id)->whereNotNull('aplicada_em')->count()
        );

        $this->assertSame(
            0,
            AtoEvento::where('ato_id', $ato->id)->where('tipo_evento', AtoEvento::EVENTO_VALIDADO)->count()
        );
    }

    // ------------------------------- criterio 17: identidade, sede e capital

    public function test_endereco_razao_social_e_capital_sao_aplicados_com_dados_antes(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $alfa->parte->update([
            'razao_social' => 'Alfa Ltda',
            'nome_fantasia' => 'Alfa',
            'cep' => '01001-000',
            'logradouro' => 'Praça da Sé',
            'numero' => '1',
            'bairro' => 'Sé',
            'cidade' => 'São Paulo',
            'uf' => 'SP',
        ]);

        $ato = $this->atoRegistrado($alfa);

        $razao = $this->alteracao($ato, AlteracaoSocietaria::TIPO_RAZAO_SOCIAL, ['razao_social' => 'Alfa Participações Ltda']);
        $fantasia = $this->alteracao($ato, AlteracaoSocietaria::TIPO_NOME_FANTASIA, ['nome_fantasia' => 'Alfa Par']);
        $endereco = $this->alteracao($ato, AlteracaoSocietaria::TIPO_ENDERECO, [
            'cep' => '20031-005',
            'logradouro' => 'Avenida Rio Branco',
            'numero' => '156',
            'complemento' => 'Sala 1201',
            'bairro' => 'Centro',
            'cidade' => 'Rio de Janeiro',
            'uf' => 'RJ',
        ]);
        $objeto = $this->alteracao($ato, AlteracaoSocietaria::TIPO_OBJETO_SOCIAL, ['objeto_social' => 'Holding de participações.']);
        $capital = $this->alteracao($ato, AlteracaoSocietaria::TIPO_CAPITAL, [
            'capital_social' => 500000,
            'capital_integralizado' => 250000,
            'quantidade_quotas' => 500000,
            'valor_nominal' => 1,
        ]);

        Sanctum::actingAs($this->validador($empresa));

        $this->validar($empresa, $ato)->assertStatus(200);

        $parte = $alfa->parte->refresh();
        $this->assertSame('Alfa Participações Ltda', $parte->razao_social);
        $this->assertSame('Alfa Par', $parte->nome_fantasia);
        $this->assertSame('20031-005', $parte->cep);
        $this->assertSame('Avenida Rio Branco', $parte->logradouro);
        $this->assertSame('156', $parte->numero);
        $this->assertSame('Sala 1201', $parte->complemento);
        $this->assertSame('Rio de Janeiro', $parte->cidade);
        $this->assertSame('RJ', $parte->uf);

        $alfa->refresh();
        $this->assertSame('Holding de participações.', $alfa->objeto_social);
        $this->assertSame('500000.00', $alfa->capital_social);
        $this->assertSame('250000.00', $alfa->capital_integralizado);
        $this->assertSame(500000, $alfa->quantidade_quotas);

        // `dados_antes` guarda de onde se partiu -- preenchido na validacao.
        $this->assertSame(['razao_social' => 'Alfa Ltda'], $razao->refresh()->dados_antes);
        $this->assertSame(['nome_fantasia' => 'Alfa'], $fantasia->refresh()->dados_antes);
        $this->assertSame('Praça da Sé', $endereco->refresh()->dados_antes['logradouro']);
        $this->assertSame('SP', $endereco->dados_antes['uf']);
        $this->assertSame('Comércio de peças.', $objeto->refresh()->dados_antes['objeto_social']);
        $this->assertSame('100000.00', $capital->refresh()->dados_antes['capital_social']);

        foreach ([$razao, $fantasia, $endereco, $objeto, $capital] as $alteracao) {
            $this->assertNotNull($alteracao->refresh()->aplicada_em);
        }
    }

    /** `dados_antes` cadastrado a mao nao e sobrescrito pela validacao. */
    public function test_dados_antes_ja_preenchido_nao_e_sobrescrito(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->atoRegistrado($alfa);

        $alteracao = $this->alteracao(
            $ato,
            AlteracaoSocietaria::TIPO_OBJETO_SOCIAL,
            ['objeto_social' => 'Novo objeto.'],
            ['objeto_social' => 'Objeto informado pelo usuário.']
        );

        Sanctum::actingAs($this->validador($empresa));
        $this->validar($empresa, $ato)->assertStatus(200);

        $this->assertSame(
            ['objeto_social' => 'Objeto informado pelo usuário.'],
            $alteracao->refresh()->dados_antes
        );
        $this->assertSame('Novo objeto.', $alfa->refresh()->objeto_social);
    }

    // ------------------------------------- criterio 18: ato que nao versiona

    public function test_ata_de_aprovacao_de_contas_conclui_sem_criar_versao(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');
        $this->participacao($alfa, $ana, '100');

        $ato = $this->atoRegistrado($alfa, [
            'tipo_ato' => AtoSocietario::TIPO_APROVACAO_CONTAS,
            'titulo' => 'Ata de aprovação de contas 2023',
        ]);

        Sanctum::actingAs($this->validador($empresa));

        $this->validar($empresa, $ato)
            ->assertStatus(200)
            ->assertJsonPath('versao', null)
            ->assertJsonPath('ato.status', AtoSocietario::STATUS_CONCLUIDO);

        $this->assertSame(0, VersaoSocietaria::where('sociedade_id', $alfa->id)->count());
        $ato->refresh();
        $this->assertNull($ato->versao_resultante_id);
        $this->assertNotNull($ato->validado_em);
    }

    /**
     * Sociedade sem nenhuma participacao cadastrada (ata avulsa antes do quadro)
     * nao e barrada pelo fechamento em 100% -- nao ha quadro para fechar.
     */
    public function test_ato_sem_quadro_cadastrado_valida_sem_exigir_100(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->atoRegistrado($alfa, ['tipo_ato' => AtoSocietario::TIPO_ATA_REUNIAO]);

        Sanctum::actingAs($this->validador($empresa));

        $this->validar($empresa, $ato)
            ->assertStatus(200)
            ->assertJsonPath('quadro_fecha', false)
            ->assertJsonPath('soma_percentual', '0.0000');
    }

    /** Mas se a sociedade JA tem quadro, ele precisa continuar fechando. */
    public function test_ato_sem_alteracao_de_quadro_ainda_exige_quadro_fechado(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');
        $this->participacao($alfa, $ana, '70');

        $ato = $this->atoRegistrado($alfa, ['tipo_ato' => AtoSocietario::TIPO_APROVACAO_CONTAS]);

        Sanctum::actingAs($this->validador($empresa));

        $this->validar($empresa, $ato)
            ->assertStatus(422)
            ->assertJsonPath('erro', 'quadro_nao_fecha')
            ->assertJsonPath('soma', '70.0000');

        $this->assertSame(AtoSocietario::STATUS_REGISTRADO, $ato->refresh()->status);
    }

    // -------------------------------------------- criterio 19: uma vigente so

    public function test_dois_atos_validados_em_sequencia_deixam_uma_unica_versao_vigente(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');
        $bruno = $this->criarParte($empresa, 'Bruno');

        Sanctum::actingAs($this->validador($empresa));

        $primeiro = $this->atoRegistrado($alfa, ['tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO]);
        $this->alteracao($primeiro, AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO, [
            'participacoes' => [['socio_parte_id' => $ana->id, 'percentual' => '100']],
        ]);

        $this->validar($empresa, $primeiro)
            ->assertStatus(200)
            ->assertJsonPath('versao.numero', 1);

        $v1 = $alfa->versaoVigente();

        $segundo = $this->atoRegistrado($alfa, [
            'data_registro' => '2025-06-01',
            'versao_base_id' => $v1->id,
        ]);
        $this->alteracao($segundo, AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO, [
            'participacoes' => [
                ['socio_parte_id' => $ana->id, 'percentual' => '50'],
                ['socio_parte_id' => $bruno->id, 'percentual' => '50'],
            ],
        ]);

        $this->validar($empresa, $segundo)
            ->assertStatus(200)
            ->assertJsonPath('versao.numero', 2);

        $this->assertSame(1, VersaoSocietaria::where('sociedade_id', $alfa->id)->vigentes()->count());
        $this->assertSame(2, VersaoSocietaria::where('sociedade_id', $alfa->id)->count());
        $this->assertSame(2, (int) $alfa->versaoVigente()->numero);

        // A V1 fechou exatamente no dia do segundo registro.
        $this->assertSame('2025-06-01', $v1->refresh()->vigente_ate->toDateString());

        // O quadro anterior foi encerrado, o novo nasceu, nada foi apagado.
        $this->assertSame(3, $alfa->participacoes()->count());
        $this->assertSame(2, $alfa->participacoes()->vigentes()->count());
    }

    /** Validar o mesmo ato duas vezes pela API: a segunda nao aplica nada. */
    public function test_validar_o_mesmo_ato_duas_vezes_pela_api(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');

        $ato = $this->atoRegistrado($alfa, ['tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO]);
        $this->alteracao($ato, AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO, [
            'participacoes' => [['socio_parte_id' => $ana->id, 'percentual' => '100']],
        ]);

        Sanctum::actingAs($this->validador($empresa));

        $this->validar($empresa, $ato)->assertStatus(200)->assertJsonPath('versao.numero', 1);

        $this->validar($empresa, $ato)
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'ato_nao_registrado');

        // Uma versao, uma participacao, um evento de validacao.
        $this->assertSame(1, VersaoSocietaria::where('sociedade_id', $alfa->id)->count());
        $this->assertSame(1, $alfa->participacoes()->count());
        $this->assertSame(
            1,
            AtoEvento::where('ato_id', $ato->id)->where('tipo_evento', AtoEvento::EVENTO_VALIDADO)->count()
        );
    }

    public function test_ato_com_versao_base_desatualizada_nao_valida(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');

        Sanctum::actingAs($this->validador($empresa));

        // Os dois atos nascem com a MESMA base (nenhuma versao ainda).
        $primeiro = $this->atoRegistrado($alfa, ['tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO]);
        $this->alteracao($primeiro, AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO, [
            'participacoes' => [['socio_parte_id' => $ana->id, 'percentual' => '100']],
        ]);
        $segundo = $this->atoRegistrado($alfa);
        $this->assertNull($segundo->versao_base_id);

        $this->validar($empresa, $primeiro)->assertStatus(200);

        $this->validar($empresa, $segundo)
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'versao_base_desatualizada')
            ->assertJsonPath('versao_vigente.numero', 1);

        $this->assertSame(AtoSocietario::STATUS_REGISTRADO, $segundo->refresh()->status);
        $this->assertSame(1, VersaoSocietaria::where('sociedade_id', $alfa->id)->count());
    }

    // --------------------------------------------- criterio 20: auditoria

    public function test_validacao_grava_evento_validado_com_usuario_e_resumo(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');

        $ato = $this->atoRegistrado($alfa, ['tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO]);
        $this->alteracao($ato, AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO, [
            'participacoes' => [['socio_parte_id' => $ana->id, 'percentual' => '100']],
        ]);

        $usuario = $this->validador($empresa);
        Sanctum::actingAs($usuario);

        $this->validar($empresa, $ato)->assertStatus(200);

        $evento = AtoEvento::where('ato_id', $ato->id)
            ->where('tipo_evento', AtoEvento::EVENTO_VALIDADO)
            ->firstOrFail();

        $this->assertSame($usuario->id, $evento->user_id);
        $this->assertSame(AtoSocietario::STATUS_REGISTRADO, $evento->de);
        $this->assertSame(AtoSocietario::STATUS_CONCLUIDO, $evento->para);
        $this->assertSame(1, $evento->dados['versao']);
        $this->assertSame([AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO], $evento->dados['alteracoes']);

        $this->assertSame($usuario->id, $ato->refresh()->validado_por);
    }

    // ------------------------------------------------ CRUD das alteracoes

    public function test_cadastrar_listar_editar_e_excluir_alteracao(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->atoRegistrado($alfa);

        Sanctum::actingAs($this->validador($empresa));

        $criada = $this->postJson(self::BASE."/atos/{$ato->id}/alteracoes", [
            'tipo' => AlteracaoSocietaria::TIPO_OBJETO_SOCIAL,
            'dados_depois' => ['objeto_social' => 'Consultoria.'],
        ], $this->cabecalho($empresa))
            ->assertStatus(201)
            ->assertJsonPath('alteracao.tipo', AlteracaoSocietaria::TIPO_OBJETO_SOCIAL)
            ->assertJsonPath('alteracao.origem', AlteracaoSocietaria::ORIGEM_MANUAL)
            ->assertJsonPath('alteracao.aplicada_em', null)
            ->json('alteracao.id');

        $this->getJson(self::BASE."/atos/{$ato->id}/alteracoes", $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonCount(1, 'alteracoes')
            ->assertJsonPath('alteracoes.0.dados_depois.objeto_social', 'Consultoria.');

        $this->putJson(self::BASE."/alteracoes/{$criada}", [
            'dados_depois' => ['objeto_social' => 'Consultoria empresarial.'],
        ], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('alteracao.dados_depois.objeto_social', 'Consultoria empresarial.');

        $this->deleteJson(self::BASE."/alteracoes/{$criada}", [], $this->cabecalho($empresa))
            ->assertStatus(200);

        $this->assertSame(0, AlteracaoSocietaria::where('ato_id', $ato->id)->count());
        $this->assertSame(
            1,
            AtoEvento::where('ato_id', $ato->id)->where('tipo_evento', AtoEvento::EVENTO_ALTERACAO_REMOVIDA)->count()
        );
    }

    public function test_o_mesmo_tipo_duas_vezes_no_ato_e_422_menos_para_outro(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->atoRegistrado($alfa);

        Sanctum::actingAs($this->validador($empresa));

        $corpo = [
            'tipo' => AlteracaoSocietaria::TIPO_CAPITAL,
            'dados_depois' => ['capital_social' => 200000],
        ];

        $this->postJson(self::BASE."/atos/{$ato->id}/alteracoes", $corpo, $this->cabecalho($empresa))
            ->assertStatus(201);

        $this->postJson(self::BASE."/atos/{$ato->id}/alteracoes", $corpo, $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'alteracao_duplicada');

        $this->assertSame(1, AlteracaoSocietaria::where('ato_id', $ato->id)->count());

        // `outro` e texto livre: dois registros descritivos convivem.
        $livre = ['tipo' => AlteracaoSocietaria::TIPO_OUTRO, 'dados_depois' => ['descricao' => 'Ratificação de atos.']];
        $this->postJson(self::BASE."/atos/{$ato->id}/alteracoes", $livre, $this->cabecalho($empresa))->assertStatus(201);
        $this->postJson(self::BASE."/atos/{$ato->id}/alteracoes", $livre, $this->cabecalho($empresa))->assertStatus(201);

        $this->assertSame(2, AlteracaoSocietaria::where('ato_id', $ato->id)->where('tipo', AlteracaoSocietaria::TIPO_OUTRO)->count());
    }

    public function test_alteracao_ja_aplicada_nao_muda_nem_sai(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->atoRegistrado($alfa);
        $alteracao = $this->alteracao($ato, AlteracaoSocietaria::TIPO_OBJETO_SOCIAL, ['objeto_social' => 'X']);
        $alteracao->forceFill(['aplicada_em' => now()])->save();

        Sanctum::actingAs($this->validador($empresa));

        $this->putJson(self::BASE."/alteracoes/{$alteracao->id}", [
            'dados_depois' => ['objeto_social' => 'Y'],
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'alteracao_aplicada');

        $this->deleteJson(self::BASE."/alteracoes/{$alteracao->id}", [], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'alteracao_aplicada');

        $this->assertSame(['objeto_social' => 'X'], $alteracao->refresh()->dados_depois);
    }

    public function test_ato_concluido_ou_cancelado_nao_recebe_alteracao(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $concluido = $this->atoRegistrado($alfa);
        $concluido->forceFill(['status' => AtoSocietario::STATUS_CONCLUIDO])->save();

        $cancelado = $this->atoRegistrado($alfa);
        $cancelado->forceFill(['status' => AtoSocietario::STATUS_CANCELADO])->save();

        Sanctum::actingAs($this->validador($empresa));

        $corpo = ['tipo' => AlteracaoSocietaria::TIPO_OBJETO_SOCIAL, 'dados_depois' => ['objeto_social' => 'X']];

        $this->postJson(self::BASE."/atos/{$concluido->id}/alteracoes", $corpo, $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'ato_concluido');

        $this->postJson(self::BASE."/atos/{$cancelado->id}/alteracoes", $corpo, $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'ato_cancelado');

        $this->assertSame(0, AlteracaoSocietaria::count());
    }

    public function test_dados_depois_do_quadro_e_validado_por_tipo(): void
    {
        $empresa = $this->criarEmpresa();
        $outra = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');
        $forasteiro = $this->criarParte($outra, 'De outra empresa');
        $ato = $this->atoRegistrado($alfa);

        Sanctum::actingAs($this->validador($empresa));

        $rota = self::BASE."/atos/{$ato->id}/alteracoes";
        $cab = $this->cabecalho($empresa);

        // Lista vazia nao e quadro societario.
        $this->postJson($rota, [
            'tipo' => AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO,
            'dados_depois' => ['participacoes' => []],
        ], $cab)->assertStatus(422);

        // Percentual fora da faixa e com casas demais.
        $this->postJson($rota, [
            'tipo' => AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO,
            'dados_depois' => ['participacoes' => [['socio_parte_id' => $ana->id, 'percentual' => '120']]],
        ], $cab)->assertStatus(422);

        $this->postJson($rota, [
            'tipo' => AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO,
            'dados_depois' => ['participacoes' => [['socio_parte_id' => $ana->id, 'percentual' => '33.33333']]],
        ], $cab)->assertStatus(422);

        // O mesmo socio duas vezes seria a mesma fatia contada duas vezes.
        $this->postJson($rota, [
            'tipo' => AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO,
            'dados_depois' => ['participacoes' => [
                ['socio_parte_id' => $ana->id, 'percentual' => '50'],
                ['socio_parte_id' => $ana->id, 'percentual' => '50'],
            ]],
        ], $cab)->assertStatus(422)->assertJsonPath('codigo', 'socio_duplicado');

        // A propria sociedade nao pode ser socia dela mesma.
        $this->postJson($rota, [
            'tipo' => AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO,
            'dados_depois' => ['participacoes' => [['socio_parte_id' => $alfa->parte_id, 'percentual' => '100']]],
        ], $cab)->assertStatus(422)->assertJsonPath('codigo', 'autoparticipacao');

        // Parte de outra empresa: 404, como nas demais rotas do modulo.
        $this->postJson($rota, [
            'tipo' => AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO,
            'dados_depois' => ['participacoes' => [['socio_parte_id' => $forasteiro->id, 'percentual' => '100']]],
        ], $cab)->assertStatus(404);

        $this->assertSame(0, AlteracaoSocietaria::count());

        // O caminho feliz do mesmo tipo.
        $this->postJson($rota, [
            'tipo' => AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO,
            'dados_depois' => ['participacoes' => [['socio_parte_id' => $ana->id, 'percentual' => '100']]],
        ], $cab)->assertStatus(201);
    }

    public function test_dados_depois_da_administracao_e_dos_demais_tipos_sao_validados(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');
        $ato = $this->atoRegistrado($alfa);

        Sanctum::actingAs($this->validador($empresa));
        $rota = self::BASE."/atos/{$ato->id}/alteracoes";
        $cab = $this->cabecalho($empresa);

        // Cargo fora das constantes.
        $this->postJson($rota, [
            'tipo' => AlteracaoSocietaria::TIPO_ADMINISTRACAO,
            'dados_depois' => ['administracoes' => [['pessoa_parte_id' => $ana->id, 'cargo' => 'chefao']]],
        ], $cab)->assertStatus(422);

        // Cargo `outro` sem descricao.
        $this->postJson($rota, [
            'tipo' => AlteracaoSocietaria::TIPO_ADMINISTRACAO,
            'dados_depois' => ['administracoes' => [[
                'pessoa_parte_id' => $ana->id,
                'cargo' => AdministracaoSocietaria::CARGO_OUTRO,
            ]]],
        ], $cab)->assertStatus(422);

        // `outro` sem descricao no ato tambem nao passa.
        $this->postJson($rota, [
            'tipo' => AlteracaoSocietaria::TIPO_OUTRO,
            'dados_depois' => ['descricao' => ''],
        ], $cab)->assertStatus(422);

        // Endereco com UF invalida.
        $this->postJson($rota, [
            'tipo' => AlteracaoSocietaria::TIPO_ENDERECO,
            'dados_depois' => ['cidade' => 'Recife', 'uf' => 'Pernambuco'],
        ], $cab)->assertStatus(422);

        // Endereco so com chaves fora do contrato: passaria na validacao (todos
        // os campos sao opcionais), ganharia `aplicada_em` e nao mudaria nada.
        $this->postJson($rota, [
            'tipo' => AlteracaoSocietaria::TIPO_ENDERECO,
            'dados_depois' => ['rua' => 'Avenida Boa Viagem', 'estado' => 'PE'],
        ], $cab)->assertStatus(422);

        $this->assertSame(0, AlteracaoSocietaria::count());

        // Um unico campo valido basta: alteracao parcial de endereco e legitima.
        $this->postJson($rota, [
            'tipo' => AlteracaoSocietaria::TIPO_ENDERECO,
            'dados_depois' => ['numero' => '1200'],
        ], $cab)->assertStatus(201);

        $this->postJson($rota, [
            'tipo' => AlteracaoSocietaria::TIPO_ADMINISTRACAO,
            'dados_depois' => ['administracoes' => [[
                'pessoa_parte_id' => $ana->id,
                'cargo' => AdministracaoSocietaria::CARGO_OUTRO,
                'cargo_descricao' => 'Gerente-delegado',
            ]]],
        ], $cab)->assertStatus(201);
    }

    /**
     * O contrato de `dados_depois.administracoes` recusa as MESMAS incoerencias
     * que o cadastro manual (T3): mandato a prazo sem prazo, mandato
     * indeterminado com data de termino e periodo negativo. Os dois caminhos
     * produzem a mesma linha; o do ato e o irreversivel.
     */
    public function test_coerencia_do_mandato_vale_no_contrato_da_alteracao(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');
        $ato = $this->atoRegistrado($alfa); // data_registro 2024-03-10

        Sanctum::actingAs($this->validador($empresa));
        $rota = self::BASE."/atos/{$ato->id}/alteracoes";
        $cab = $this->cabecalho($empresa);

        $linha = fn (array $extra) => [
            'tipo' => AlteracaoSocietaria::TIPO_ADMINISTRACAO,
            'dados_depois' => ['administracoes' => [[
                'pessoa_parte_id' => $ana->id,
                'cargo' => AdministracaoSocietaria::CARGO_DIRETOR,
                ...$extra,
            ]]],
        ];

        // Mandato a prazo sem prazo — exatamente o que o formulário produz
        // quando o usuário desmarca "indeterminado" e deixa a data vazia.
        $erros = $this->postJson($rota, $linha(['mandato_indeterminado' => false, 'data_fim' => null]), $cab)
            ->assertStatus(422)
            ->json('errors');

        // O erro nomeia o ÍNDICE do item da lista — é o que a tela precisa para
        // marcar a linha certa do formulário.
        $this->assertArrayHasKey('dados_depois.administracoes.0.data_fim', $erros);
        $this->assertSame(
            'Mandato com prazo determinado exige a data de término prevista.',
            $erros['dados_depois.administracoes.0.data_fim'][0],
        );

        // Mandato indeterminado COM data de término: antes, a data era
        // descartada em silêncio na aplicação — o ato dizia uma coisa e o livro
        // registrava outra.
        $this->postJson($rota, $linha(['mandato_indeterminado' => true, 'data_fim' => '2028-12-31']), $cab)
            ->assertStatus(422);

        // Sem `mandato_indeterminado`, o default é `true` (o do banco, do model
        // e do aplicador) — então mandar só a data também é incoerente.
        $this->postJson($rota, $linha(['data_fim' => '2028-12-31']), $cab)->assertStatus(422);

        // Término anterior ao início (que, numa linha nascida de ato, é a
        // `data_registro`).
        $this->postJson($rota, $linha(['mandato_indeterminado' => false, 'data_fim' => '2023-01-01']), $cab)
            ->assertStatus(422);

        $this->assertSame(0, AlteracaoSocietaria::count());

        // Mandato a prazo coerente passa e é aplicado como veio.
        $this->postJson($rota, $linha(['mandato_indeterminado' => false, 'data_fim' => '2028-12-31']), $cab)
            ->assertStatus(201);

        $this->validar($empresa, $ato)->assertStatus(200);

        $admin = $alfa->administracoes()->vigentes()->firstOrFail();
        $this->assertFalse((bool) $admin->mandato_indeterminado);
        $this->assertSame('2028-12-31', $admin->data_fim->toDateString());
        $this->assertSame('2024-03-10', $admin->data_inicio->toDateString());
    }

    /** A mesma coerência no cadastro manual (T3), pelo caminho compartilhado. */
    public function test_coerencia_do_mandato_vale_no_cadastro_manual(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');

        Sanctum::actingAs($this->validador($empresa));
        $rota = self::BASE."/sociedades/{$alfa->id}/administracoes";
        $cab = $this->cabecalho($empresa);

        $base = [
            'pessoa_parte_id' => $ana->id,
            'cargo' => AdministracaoSocietaria::CARGO_DIRETOR,
            'data_inicio' => '2024-01-01',
        ];

        $this->postJson($rota, [...$base, 'mandato_indeterminado' => false], $cab)->assertStatus(422);
        $this->postJson($rota, [...$base, 'mandato_indeterminado' => true, 'data_fim' => '2028-12-31'], $cab)
            ->assertStatus(422);
        $this->postJson($rota, [...$base, 'mandato_indeterminado' => false, 'data_fim' => '2023-01-01'], $cab)
            ->assertStatus(422);

        $this->assertSame(0, AdministracaoSocietaria::count());

        $this->postJson($rota, [...$base, 'mandato_indeterminado' => false, 'data_fim' => '2028-12-31'], $cab)
            ->assertStatus(201);
    }

    // ------------------------------------------------- data no futuro (I2)

    public function test_ato_nao_aceita_data_de_registro_futura_no_formulario(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $amanha = now()->addDay()->toDateString();

        Sanctum::actingAs($this->validador($empresa));

        $this->postJson(self::BASE."/sociedades/{$alfa->id}/atos", [
            'tipo_ato' => AtoSocietario::TIPO_ALTERACAO_CONTRATUAL,
            'titulo' => 'Alteração contratual',
            'data_registro' => $amanha,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('errors.data_registro.0', 'A data de registro não pode ser futura.');

        $this->assertSame(0, AtoSocietario::count());

        $ato = $this->atoRegistrado($alfa);

        $this->putJson(self::BASE."/atos/{$ato->id}", ['data_registro' => $amanha], $this->cabecalho($empresa))
            ->assertStatus(422);

        $this->assertSame('2024-03-10', $ato->refresh()->data_registro->toDateString());

        // Hoje passa: o limite é o futuro, não a data de hoje.
        $this->putJson(self::BASE."/atos/{$ato->id}", [
            'data_registro' => now()->toDateString(),
        ], $this->cabecalho($empresa))->assertStatus(200);
    }

    /** Defesa em profundidade: a guarda também vive dentro do lock. */
    public function test_validacao_recusa_data_de_registro_futura(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');
        $this->participacao($alfa, $ana, '100');

        $ato = $this->atoRegistrado($alfa, ['tipo_ato' => AtoSocietario::TIPO_ALTERACAO_CONTRATUAL]);
        // Escapa da regra do formulário como escaparia um import ou console.
        $depois = now()->addYear();
        $ato->forceFill(['data_registro' => $depois->toDateString()])->save();

        $this->alteracao($ato, AlteracaoSocietaria::TIPO_RAZAO_SOCIAL, ['razao_social' => 'Alfa S/A']);

        Sanctum::actingAs($this->validador($empresa));

        $this->validar($empresa, $ato)
            ->assertStatus(422)
            ->assertJsonPath('erro', 'data_registro_futura')
            ->assertJsonPath('codigo', 'data_registro_futura')
            ->assertJsonPath('data_registro', $depois->toDateString());

        // Rollback total.
        $this->assertSame('Alfa Ltda', $alfa->parte->refresh()->razao_social);
        $this->assertSame(0, VersaoSocietaria::where('sociedade_id', $alfa->id)->count());
        $this->assertSame(
            0,
            AlteracaoSocietaria::where('ato_id', $ato->id)->whereNotNull('aplicada_em')->count()
        );

        $ato->refresh();
        $this->assertSame(AtoSocietario::STATUS_REGISTRADO, $ato->status);
        $this->assertNull($ato->validado_em);
    }

    public function test_detalhe_do_ato_devolve_as_alteracoes_reais(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->atoRegistrado($alfa);
        $this->alteracao($ato, AlteracaoSocietaria::TIPO_CAPITAL, ['capital_social' => 300000], ['capital_social' => '100000.00']);

        Sanctum::actingAs($this->validador($empresa));

        $this->getJson(self::BASE."/atos/{$ato->id}", $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonCount(1, 'alteracoes')
            ->assertJsonPath('alteracoes.0.tipo', AlteracaoSocietaria::TIPO_CAPITAL)
            ->assertJsonPath('alteracoes.0.dados_depois.capital_social', 300000)
            ->assertJsonPath('alteracoes.0.dados_antes.capital_social', '100000.00')
            ->assertJsonPath('alteracoes.0.aplicada_em', null);
    }

    // ------------------------------------------------------------- versoes

    public function test_listagem_e_detalhe_das_versoes(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ana = $this->criarParte($empresa, 'Ana');
        $bruno = $this->criarParte($empresa, 'Bruno');

        Sanctum::actingAs($this->validador($empresa));

        $constituicao = $this->atoRegistrado($alfa, [
            'tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO,
            'titulo' => 'Contrato social',
        ]);
        $this->alteracao($constituicao, AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO, [
            'participacoes' => [['socio_parte_id' => $ana->id, 'percentual' => '100']],
        ]);
        $this->alteracao($constituicao, AlteracaoSocietaria::TIPO_ADMINISTRACAO, [
            'administracoes' => [['pessoa_parte_id' => $ana->id, 'cargo' => AdministracaoSocietaria::CARGO_ADMINISTRADOR]],
        ]);
        $this->validar($empresa, $constituicao)->assertStatus(200);

        $segundo = $this->atoRegistrado($alfa, [
            'data_registro' => '2025-06-01',
            'titulo' => '1ª Alteração contratual',
            'versao_base_id' => $alfa->versaoVigente()->id,
        ]);
        $this->alteracao($segundo, AlteracaoSocietaria::TIPO_QUADRO_SOCIETARIO, [
            'participacoes' => [
                ['socio_parte_id' => $ana->id, 'percentual' => '50'],
                ['socio_parte_id' => $bruno->id, 'percentual' => '50'],
            ],
        ]);
        $this->validar($empresa, $segundo)->assertStatus(200);

        $lista = $this->getJson(self::BASE."/sociedades/{$alfa->id}/versoes", $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonCount(2, 'versoes')
            ->assertJsonPath('versoes.0.rotulo', 'V1')
            ->assertJsonPath('versoes.0.situacao', VersaoSocietaria::SITUACAO_HISTORICA)
            ->assertJsonPath('versoes.0.vigente_ate', '2025-06-01')
            ->assertJsonPath('versoes.0.ato.titulo', 'Contrato social')
            ->assertJsonPath('versoes.1.rotulo', 'V2')
            ->assertJsonPath('versoes.1.situacao', VersaoSocietaria::SITUACAO_VIGENTE)
            ->assertJsonPath('versoes.1.ato.numero', $segundo->refresh()->numero)
            ->json();

        $this->assertSame($alfa->versaoVigente()->id, $lista['versao_vigente_id']);

        // O detalhe da V1 reconstrói o quadro como ele era quando ela valia.
        $v1 = VersaoSocietaria::where('sociedade_id', $alfa->id)->where('numero', 1)->firstOrFail();

        $this->getJson(self::BASE."/versoes/{$v1->id}", $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('versao.rotulo', 'V1')
            ->assertJsonPath('ato.titulo', 'Contrato social')
            ->assertJsonCount(1, 'documentos.registrado')
            ->assertJsonCount(1, 'participacoes')
            ->assertJsonPath('participacoes.0.parte.id', $ana->id)
            ->assertJsonPath('participacoes.0.percentual', '100.0000')
            ->assertJsonCount(1, 'administracoes')
            ->assertJsonPath('soma_percentual', '100.0000')
            ->assertJsonPath('quadro_fecha', true);

        $v2 = VersaoSocietaria::where('sociedade_id', $alfa->id)->where('numero', 2)->firstOrFail();

        $this->getJson(self::BASE."/versoes/{$v2->id}", $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonCount(2, 'participacoes')
            ->assertJsonPath('soma_percentual', '100.0000');
    }

    public function test_versoes_sem_visualizar_recebe_403(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        Sanctum::actingAs($this->usuarioCom($empresa, ['partes.visualizar']));

        $this->getJson(self::BASE."/sociedades/{$alfa->id}/versoes", $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.visualizar');
    }

    // --------------------------------------------------------------- escopo

    public function test_ato_versao_e_alteracao_de_outra_empresa_dao_404(): void
    {
        $minha = $this->criarEmpresa();
        $alheia = $this->criarEmpresa();
        $sociedadeAlheia = $this->criarSociedade($alheia, 'Beta Ltda');
        $atoAlheio = $this->atoRegistrado($sociedadeAlheia, ['tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO]);
        $alteracaoAlheia = $this->alteracao($atoAlheio, AlteracaoSocietaria::TIPO_OBJETO_SOCIAL, ['objeto_social' => 'X']);
        $versaoAlheia = VersaoSocietaria::create([
            'empresa_id' => $alheia->id,
            'sociedade_id' => $sociedadeAlheia->id,
            'numero' => 1,
            'ato_id' => $atoAlheio->id,
            'vigente_desde' => '2024-01-01',
        ]);

        Sanctum::actingAs($this->validador($minha));
        $cab = $this->cabecalho($minha);

        $this->postJson(self::BASE."/atos/{$atoAlheio->id}/validar", [], $cab)->assertStatus(404);
        $this->getJson(self::BASE."/atos/{$atoAlheio->id}/alteracoes", $cab)->assertStatus(404);
        $this->postJson(self::BASE."/atos/{$atoAlheio->id}/alteracoes", [
            'tipo' => AlteracaoSocietaria::TIPO_OBJETO_SOCIAL,
            'dados_depois' => ['objeto_social' => 'Y'],
        ], $cab)->assertStatus(404);
        $this->putJson(self::BASE."/alteracoes/{$alteracaoAlheia->id}", [
            'dados_depois' => ['objeto_social' => 'Y'],
        ], $cab)->assertStatus(404);
        $this->deleteJson(self::BASE."/alteracoes/{$alteracaoAlheia->id}", [], $cab)->assertStatus(404);
        $this->getJson(self::BASE."/sociedades/{$sociedadeAlheia->id}/versoes", $cab)->assertStatus(404);
        $this->getJson(self::BASE."/versoes/{$versaoAlheia->id}", $cab)->assertStatus(404);

        $this->assertSame(AtoSocietario::STATUS_REGISTRADO, $atoAlheio->refresh()->status);
        $this->assertSame(['objeto_social' => 'X'], $alteracaoAlheia->refresh()->dados_depois);
    }
}
