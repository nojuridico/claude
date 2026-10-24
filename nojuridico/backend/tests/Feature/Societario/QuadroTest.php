<?php

namespace Tests\Feature\Societario;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Parte;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Societario\QuadroService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tarefa 3 da fatia A: o quadro societario e a administracao como registros
 * TEMPORAIS -- linha encerrada nao some, ganha `data_fim` e continua no
 * historico -- mais a reconstrucao da posicao numa data passada.
 *
 * Cobre os criterios 4 (uma sociedade e candidata a socia de outra), 7 (soma
 * dos vigentes fecha em 100% e encerrar preserva a linha), 8 (nenhum endpoint
 * edita `data_inicio`/`ato_origem_id`, nem toca registro encerrado) e 9
 * (`posicao?data=` reconstroi quadro e administracao pela data), alem das
 * regras da coordenacao: autoparticipacao, socio ja vigente, registro nascido
 * de ato intocavel por estas rotas e mandato a prazo que segue vigente.
 */
class QuadroTest extends TestCase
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

    private function owner(Empresa $empresa): User
    {
        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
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

    private function criarParte(Empresa $empresa, string $tipo, string $nome, string $documento): Parte
    {
        return Parte::forceCreate([
            'empresa_id' => $empresa->id,
            'tipo' => $tipo,
            'documento' => $documento,
            'razao_social' => $nome,
        ]);
    }

    private function criarSociedade(Empresa $empresa, string $nome = 'Alfa Ltda', string $documento = '11222333000181'): Sociedade
    {
        $parte = $this->criarParte($empresa, 'pj', $nome, $documento);

        return Sociedade::create([
            'empresa_id' => $empresa->id,
            'parte_id' => $parte->id,
            'tipo_societario' => Sociedade::TIPO_LTDA,
            'capital_social' => 100000.00,
            'capital_integralizado' => 60000.00,
        ]);
    }

    private function criarAto(Sociedade $s): AtoSocietario
    {
        return AtoSocietario::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO,
            'titulo' => 'Constituicao',
            'data_registro' => '2024-03-10',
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

    // ------------------------------------------------------------ gates

    public function test_listar_participacoes_sem_visualizar_recebe_403(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        Sanctum::actingAs($this->usuarioCom($empresa, ['partes.visualizar']));

        $this->getJson(self::BASE."/sociedades/{$alfa->id}/participacoes", $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.visualizar');
    }

    public function test_criar_participacao_sem_editar_recebe_403(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar']));

        $this->postJson(self::BASE."/sociedades/{$alfa->id}/participacoes", [
            'socio_parte_id' => $socio->id,
            'percentual' => 50,
            'data_inicio' => '2024-01-01',
        ], $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.editar');
    }

    public function test_encerrar_administracao_sem_editar_recebe_403(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $pessoa = $this->criarParte($empresa, 'pf', 'Admin Um', '11111111111');
        $adm = $this->administracao($alfa, $pessoa);
        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar']));

        $this->postJson(self::BASE."/administracoes/{$adm->id}/encerrar", ['data_fim' => '2024-01-01'], $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.editar');
    }

    // -------------------------------------------- participacoes: cadastro

    public function test_cadastro_manual_de_participacao_nasce_vigente_e_sem_ato(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->postJson(self::BASE."/sociedades/{$alfa->id}/participacoes", [
            'socio_parte_id' => $socio->id,
            'percentual' => 60,
            'quantidade_quotas' => 600,
            'valor_participacao' => 60000,
            'data_inicio' => '2024-01-01',
        ], $this->cabecalho($empresa))->assertStatus(201);

        $resposta->assertJsonPath('participacao.status', ParticipacaoSocietaria::STATUS_VIGENTE);
        $resposta->assertJsonPath('participacao.data_fim', null);
        $resposta->assertJsonPath('participacao.ato_origem_id', null);
        $resposta->assertJsonPath('participacao.parte.id', $socio->id);
        // Cadastro manual nao bloqueia quadro != 100: posicoes intermediarias existem.
        $resposta->assertJsonPath('quadro_fecha', false);
        $this->assertSame('60.0000', $resposta->json('soma_percentual'));

        $this->assertDatabaseHas('participacoes_societarias', [
            'sociedade_id' => $alfa->id,
            'socio_parte_id' => $socio->id,
            'status' => ParticipacaoSocietaria::STATUS_VIGENTE,
            'data_fim' => null,
            'empresa_id' => $empresa->id,
        ]);
    }

    /** Criterio 4: a sociedade cadastrada e uma Parte PJ, logo pode ser socia de outra. */
    public function test_sociedade_pode_ser_socia_de_outra_sociedade(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $holding = $this->criarSociedade($empresa, 'Holding SA', '99888777000166');
        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->postJson(self::BASE."/sociedades/{$alfa->id}/participacoes", [
            'socio_parte_id' => $holding->parte_id,
            'percentual' => 100,
            'data_inicio' => '2024-01-01',
        ], $this->cabecalho($empresa))->assertStatus(201);

        $resposta->assertJsonPath('participacao.parte.id', $holding->parte_id);
        $resposta->assertJsonPath('quadro_fecha', true);
    }

    public function test_sociedade_socia_de_si_mesma_e_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson(self::BASE."/sociedades/{$alfa->id}/participacoes", [
            'socio_parte_id' => $alfa->parte_id,
            'percentual' => 10,
            'data_inicio' => '2024-01-01',
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'autoparticipacao');

        $this->assertSame(0, $alfa->participacoes()->count());
    }

    public function test_socio_ja_vigente_e_422_e_passa_depois_de_encerrar(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $vigente = $this->participacao($alfa, $socio, '40.0000');
        Sanctum::actingAs($this->owner($empresa));

        $corpo = ['socio_parte_id' => $socio->id, 'percentual' => 60, 'data_inicio' => '2024-01-01'];

        $this->postJson(self::BASE."/sociedades/{$alfa->id}/participacoes", $corpo, $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'socio_ja_vigente');

        $this->postJson(self::BASE."/participacoes/{$vigente->id}/encerrar", ['data_fim' => '2023-12-31'], $this->cabecalho($empresa))
            ->assertOk();

        $this->postJson(self::BASE."/sociedades/{$alfa->id}/participacoes", $corpo, $this->cabecalho($empresa))
            ->assertStatus(201);
    }

    public function test_socio_de_outra_empresa_e_404(): void
    {
        $empresa = $this->criarEmpresa();
        $outra = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $estranho = $this->criarParte($outra, 'pf', 'Socio Alheio', '11111111111');
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson(self::BASE."/sociedades/{$alfa->id}/participacoes", [
            'socio_parte_id' => $estranho->id,
            'percentual' => 10,
            'data_inicio' => '2024-01-01',
        ], $this->cabecalho($empresa))->assertStatus(404);
    }

    public function test_percentual_fora_da_faixa_e_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        Sanctum::actingAs($this->owner($empresa));

        foreach ([0, 100.5, -1] as $percentual) {
            $this->postJson(self::BASE."/sociedades/{$alfa->id}/participacoes", [
                'socio_parte_id' => $socio->id,
                'percentual' => $percentual,
                'data_inicio' => '2024-01-01',
            ], $this->cabecalho($empresa))->assertStatus(422);
        }
    }

    /** A coluna e decimal(8,4): a quinta casa seria truncada em silencio. */
    public function test_percentual_com_mais_de_quatro_casas_e_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson(self::BASE."/sociedades/{$alfa->id}/participacoes", [
            'socio_parte_id' => $socio->id,
            'percentual' => '33.33333',
            'data_inicio' => '2024-01-01',
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('percentual');

        $p = $this->participacao($alfa, $socio, '33.3333');

        $this->putJson(self::BASE."/participacoes/{$p->id}", ['percentual' => '33.33334'], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('percentual');

        $this->assertSame('33.3333', $p->fresh()->percentual);
    }

    public function test_cliente_nao_manda_status_data_fim_nem_ato_na_criacao(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $ato = $this->criarAto($alfa);
        Sanctum::actingAs($this->owner($empresa));

        $base = ['socio_parte_id' => $socio->id, 'percentual' => 60, 'data_inicio' => '2024-01-01'];

        foreach ([
            ['status' => ParticipacaoSocietaria::STATUS_ENCERRADA],
            ['data_fim' => '2025-01-01'],
            ['ato_origem_id' => $ato->id],
        ] as $proibido) {
            $this->postJson(self::BASE."/sociedades/{$alfa->id}/participacoes", [...$base, ...$proibido], $this->cabecalho($empresa))
                ->assertStatus(422);
        }

        $this->assertSame(0, $alfa->participacoes()->count());
    }

    // ------------------------------------- participacoes: listagem (crit. 7)

    public function test_listagem_traz_vigentes_com_soma_e_historico_sob_demanda(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $um = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $dois = $this->criarParte($empresa, 'pf', 'Socio Dois', '22222222222');
        $antigo = $this->criarParte($empresa, 'pf', 'Socio Antigo', '33333333333');
        $this->participacao($alfa, $um, '60.0000');
        $this->participacao($alfa, $dois, '40.0000');
        $this->participacao($alfa, $antigo, '15.0000', [
            'data_fim' => '2023-12-31',
            'status' => ParticipacaoSocietaria::STATUS_ENCERRADA,
        ]);
        Sanctum::actingAs($this->owner($empresa));

        $vigentes = $this->getJson(self::BASE."/sociedades/{$alfa->id}/participacoes", $this->cabecalho($empresa))
            ->assertOk();
        $this->assertCount(2, $vigentes->json('participacoes'));
        $this->assertSame('100.0000', $vigentes->json('soma_percentual'));
        $this->assertTrue($vigentes->json('quadro_fecha'));

        $comHistorico = $this->getJson(self::BASE."/sociedades/{$alfa->id}/participacoes?historico=1", $this->cabecalho($empresa))
            ->assertOk();
        $this->assertCount(3, $comHistorico->json('participacoes'));
        // A soma continua sendo a dos VIGENTES; o historico so entra na lista.
        $this->assertSame('100.0000', $comHistorico->json('soma_percentual'));
    }

    public function test_quadro_incompleto_nao_fecha(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $um = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $this->participacao($alfa, $um, '70.0000');
        Sanctum::actingAs($this->owner($empresa));

        $this->getJson(self::BASE."/sociedades/{$alfa->id}/participacoes", $this->cabecalho($empresa))
            ->assertOk()
            ->assertJsonPath('quadro_fecha', false)
            ->assertJsonPath('soma_percentual', '70.0000');
    }

    // ------------------------------------ participacoes: encerrar (crit. 7)

    public function test_encerrar_marca_data_fim_e_a_linha_continua_no_historico(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $p = $this->participacao($alfa, $socio, '100.0000');
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson(self::BASE."/participacoes/{$p->id}/encerrar", ['data_fim' => '2024-06-30'], $this->cabecalho($empresa))
            ->assertOk()
            ->assertJsonPath('participacao.status', ParticipacaoSocietaria::STATUS_ENCERRADA)
            ->assertJsonPath('participacao.data_fim', '2024-06-30');

        $recarregada = $p->fresh();
        $this->assertSame(ParticipacaoSocietaria::STATUS_ENCERRADA, $recarregada->status);
        $this->assertSame('2024-06-30', $recarregada->data_fim->toDateString());
        $this->assertNull($recarregada->ato_encerramento_id);

        $vigentes = $this->getJson(self::BASE."/sociedades/{$alfa->id}/participacoes", $this->cabecalho($empresa));
        $this->assertCount(0, $vigentes->json('participacoes'));
        $this->assertSame('0.0000', $vigentes->json('soma_percentual'));

        $historico = $this->getJson(self::BASE."/sociedades/{$alfa->id}/participacoes?historico=1", $this->cabecalho($empresa));
        $this->assertCount(1, $historico->json('participacoes'));
    }

    public function test_encerrar_antes_da_data_inicio_e_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $p = $this->participacao($alfa, $socio, '100.0000'); // data_inicio 2020-01-01
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson(self::BASE."/participacoes/{$p->id}/encerrar", ['data_fim' => '2019-12-31'], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'data_fim_anterior');

        $this->assertTrue($p->fresh()->estaVigente());
    }

    public function test_encerrar_registro_ja_encerrado_e_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $p = $this->participacao($alfa, $socio, '100.0000', [
            'data_fim' => '2023-12-31',
            'status' => ParticipacaoSocietaria::STATUS_ENCERRADA,
        ]);
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson(self::BASE."/participacoes/{$p->id}/encerrar", ['data_fim' => '2024-06-30'], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'registro_encerrado');
    }

    // ------------------------------------------ participacoes: PUT (crit. 8)

    public function test_put_em_participacao_encerrada_e_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $p = $this->participacao($alfa, $socio, '100.0000', [
            'data_fim' => '2023-12-31',
            'status' => ParticipacaoSocietaria::STATUS_ENCERRADA,
        ]);
        Sanctum::actingAs($this->owner($empresa));

        $this->putJson(self::BASE."/participacoes/{$p->id}", ['percentual' => 50], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'registro_encerrado');

        $this->assertSame('100.0000', $p->fresh()->percentual);
    }

    public function test_data_inicio_e_ato_origem_sao_imutaveis_mesmo_em_vigente(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $p = $this->participacao($alfa, $socio, '100.0000');
        $ato = $this->criarAto($alfa);
        Sanctum::actingAs($this->owner($empresa));

        foreach ([
            ['data_inicio' => '2021-05-05'],
            ['ato_origem_id' => $ato->id],
            ['status' => ParticipacaoSocietaria::STATUS_ENCERRADA],
            ['data_fim' => '2025-01-01'],
        ] as $imutavel) {
            $this->putJson(self::BASE."/participacoes/{$p->id}", $imutavel, $this->cabecalho($empresa))
                ->assertStatus(422)
                ->assertJsonPath('codigo', 'campo_imutavel');
        }

        $recarregada = $p->fresh();
        $this->assertSame('2020-01-01', $recarregada->data_inicio->toDateString());
        $this->assertNull($recarregada->ato_origem_id);
        $this->assertTrue($recarregada->estaVigente());
    }

    public function test_put_altera_percentual_e_quotas_da_participacao_vigente(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $p = $this->participacao($alfa, $socio, '60.0000');
        Sanctum::actingAs($this->owner($empresa));

        $this->putJson(self::BASE."/participacoes/{$p->id}", [
            'percentual' => 100,
            'quantidade_quotas' => 1000,
            'observacoes' => 'corrigido',
        ], $this->cabecalho($empresa))
            ->assertOk()
            ->assertJsonPath('quadro_fecha', true);

        $recarregada = $p->fresh();
        $this->assertSame('100.0000', $recarregada->percentual);
        $this->assertSame(1000, $recarregada->quantidade_quotas);
        $this->assertSame('corrigido', $recarregada->observacoes);
    }

    public function test_registro_nascido_de_ato_nao_e_editado_nem_excluido(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $ato = $this->criarAto($alfa);
        $p = $this->participacao($alfa, $socio, '100.0000', ['ato_origem_id' => $ato->id]);
        Sanctum::actingAs($this->owner($empresa));

        $this->putJson(self::BASE."/participacoes/{$p->id}", ['percentual' => 50], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'registro_de_ato');

        $this->deleteJson(self::BASE."/participacoes/{$p->id}", [], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'registro_de_ato');

        $this->assertDatabaseHas('participacoes_societarias', ['id' => $p->id, 'percentual' => '100.0000']);
    }

    /**
     * Encerrar NAO e editar: e datar o fim de um periodo.
     *
     * Por isso a linha nascida de um ato, que nao se edita nem se apaga, ainda
     * pode ser encerrada a mao -- senao a saida de um socio de sociedade cujo
     * quadro veio de ato ficaria sem caminho na fatia A. O `ato_encerramento_id`
     * fica null: quem encerrou foi a tela, nao um ato.
     */
    public function test_registro_de_ato_pode_ser_encerrado_a_mao_pelo_http(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $ato = $this->criarAto($alfa);
        $p = $this->participacao($alfa, $socio, '100.0000', ['ato_origem_id' => $ato->id]);
        $adm = $this->administracao($alfa, $socio, ['ato_nomeacao_id' => $ato->id]);
        Sanctum::actingAs($this->owner($empresa));
        $h = $this->cabecalho($empresa);

        // Editar e excluir continuam barrados nos mesmos registros.
        $this->putJson(self::BASE."/participacoes/{$p->id}", ['percentual' => 50], $h)
            ->assertStatus(422)->assertJsonPath('codigo', 'registro_de_ato');
        $this->deleteJson(self::BASE."/participacoes/{$p->id}", [], $h)
            ->assertStatus(422)->assertJsonPath('codigo', 'registro_de_ato');
        $this->putJson(self::BASE."/administracoes/{$adm->id}", ['cargo' => AdministracaoSocietaria::CARGO_DIRETOR], $h)
            ->assertStatus(422)->assertJsonPath('codigo', 'registro_de_ato');
        $this->deleteJson(self::BASE."/administracoes/{$adm->id}", [], $h)
            ->assertStatus(422)->assertJsonPath('codigo', 'registro_de_ato');

        $this->postJson(self::BASE."/participacoes/{$p->id}/encerrar", ['data_fim' => '2024-06-30'], $h)
            ->assertOk()
            ->assertJsonPath('participacao.status', ParticipacaoSocietaria::STATUS_ENCERRADA)
            ->assertJsonPath('participacao.data_fim', '2024-06-30')
            ->assertJsonPath('participacao.ato_origem_id', $ato->id)
            ->assertJsonPath('participacao.ato_encerramento_id', null);

        $this->postJson(self::BASE."/administracoes/{$adm->id}/encerrar", ['data_fim' => '2024-06-30'], $h)
            ->assertOk()
            ->assertJsonPath('administracao.status', AdministracaoSocietaria::STATUS_ENCERRADA)
            ->assertJsonPath('administracao.data_fim', '2024-06-30')
            ->assertJsonPath('administracao.ato_nomeacao_id', $ato->id)
            ->assertJsonPath('administracao.ato_destituicao_id', null);

        $recarregada = $p->fresh();
        $this->assertSame(ParticipacaoSocietaria::STATUS_ENCERRADA, $recarregada->status);
        $this->assertNull($recarregada->ato_encerramento_id);
        $this->assertNull($adm->fresh()->ato_destituicao_id);
    }

    // --------------------------------------------- participacoes: DELETE

    public function test_delete_apaga_participacao_vigente_sem_ato(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $p = $this->participacao($alfa, $socio, '100.0000');
        Sanctum::actingAs($this->owner($empresa));

        $this->deleteJson(self::BASE."/participacoes/{$p->id}", [], $this->cabecalho($empresa))->assertOk();

        $this->assertDatabaseMissing('participacoes_societarias', ['id' => $p->id]);
        // A Parte do socio nunca e apagada junto.
        $this->assertDatabaseHas('partes', ['id' => $socio->id]);
    }

    public function test_delete_de_participacao_encerrada_e_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $p = $this->participacao($alfa, $socio, '100.0000', [
            'data_fim' => '2023-12-31',
            'status' => ParticipacaoSocietaria::STATUS_ENCERRADA,
        ]);
        Sanctum::actingAs($this->owner($empresa));

        $this->deleteJson(self::BASE."/participacoes/{$p->id}", [], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'registro_encerrado');

        $this->assertDatabaseHas('participacoes_societarias', ['id' => $p->id]);
    }

    // ----------------------------------------------------- administracoes

    public function test_cargo_outro_exige_descricao(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $pessoa = $this->criarParte($empresa, 'pf', 'Admin Um', '11111111111');
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson(self::BASE."/sociedades/{$alfa->id}/administracoes", [
            'pessoa_parte_id' => $pessoa->id,
            'cargo' => AdministracaoSocietaria::CARGO_OUTRO,
            'data_inicio' => '2024-01-01',
        ], $this->cabecalho($empresa))->assertStatus(422);

        $this->postJson(self::BASE."/sociedades/{$alfa->id}/administracoes", [
            'pessoa_parte_id' => $pessoa->id,
            'cargo' => AdministracaoSocietaria::CARGO_OUTRO,
            'cargo_descricao' => 'Diretor de Compliance',
            'data_inicio' => '2024-01-01',
        ], $this->cabecalho($empresa))
            ->assertStatus(201)
            ->assertJsonPath('administracao.cargo_rotulo', 'Diretor de Compliance');
    }

    public function test_mandato_a_prazo_exige_data_fim_prevista_e_segue_vigente(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $pessoa = $this->criarParte($empresa, 'pf', 'Admin Um', '11111111111');
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson(self::BASE."/sociedades/{$alfa->id}/administracoes", [
            'pessoa_parte_id' => $pessoa->id,
            'cargo' => AdministracaoSocietaria::CARGO_DIRETOR,
            'data_inicio' => '2024-01-01',
            'mandato_indeterminado' => false,
        ], $this->cabecalho($empresa))->assertStatus(422);

        $resposta = $this->postJson(self::BASE."/sociedades/{$alfa->id}/administracoes", [
            'pessoa_parte_id' => $pessoa->id,
            'cargo' => AdministracaoSocietaria::CARGO_DIRETOR,
            'data_inicio' => '2024-01-01',
            'mandato_indeterminado' => false,
            'data_fim' => '2027-12-31',
        ], $this->cabecalho($empresa))->assertStatus(201);

        // A excecao proposital da administracao: data_fim PREVISTA convive com
        // status vigente ate alguem encerrar.
        $resposta->assertJsonPath('administracao.status', AdministracaoSocietaria::STATUS_VIGENTE);
        $resposta->assertJsonPath('administracao.data_fim', '2027-12-31');

        $this->assertCount(1, $this->getJson(self::BASE."/sociedades/{$alfa->id}/administracoes", $this->cabecalho($empresa))
            ->json('administracoes'));
    }

    /**
     * Corrigir o prazo previsto do mandato e edicao legitima -- `data_fim` na
     * administracao e previsao, nao marcador de encerramento. O registro segue
     * VIGENTE depois do PUT.
     */
    public function test_put_altera_a_data_fim_prevista_e_o_mandato_segue_vigente(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $pessoa = $this->criarParte($empresa, 'pf', 'Admin Um', '11111111111');
        $adm = $this->administracao($alfa, $pessoa, [
            'data_fim' => '2026-12-31',
            'mandato_indeterminado' => false,
        ]);
        Sanctum::actingAs($this->owner($empresa));

        $this->putJson(self::BASE."/administracoes/{$adm->id}", ['data_fim' => '2028-12-31'], $this->cabecalho($empresa))
            ->assertOk()
            ->assertJsonPath('administracao.data_fim', '2028-12-31')
            ->assertJsonPath('administracao.status', AdministracaoSocietaria::STATUS_VIGENTE);

        $recarregada = $adm->fresh();
        $this->assertSame('2028-12-31', $recarregada->data_fim->toDateString());
        $this->assertTrue($recarregada->estaVigente());
        $this->assertFalse($recarregada->mandato_indeterminado);

        // E continua contando como administrador em exercicio.
        $this->assertCount(1, $this->getJson(self::BASE."/sociedades/{$alfa->id}/administracoes", $this->cabecalho($empresa))
            ->json('administracoes'));
    }

    public function test_mesma_pessoa_pode_ter_dois_cargos_vigentes(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $pessoa = $this->criarParte($empresa, 'pf', 'Admin Um', '11111111111');
        Sanctum::actingAs($this->owner($empresa));

        foreach ([AdministracaoSocietaria::CARGO_DIRETOR, AdministracaoSocietaria::CARGO_CONSELHEIRO] as $cargo) {
            $this->postJson(self::BASE."/sociedades/{$alfa->id}/administracoes", [
                'pessoa_parte_id' => $pessoa->id,
                'cargo' => $cargo,
                'data_inicio' => '2024-01-01',
            ], $this->cabecalho($empresa))->assertStatus(201);
        }

        $this->assertCount(2, $this->getJson(self::BASE."/sociedades/{$alfa->id}/administracoes", $this->cabecalho($empresa))
            ->json('administracoes'));
    }

    public function test_encerrar_administracao_preserva_o_historico(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $pessoa = $this->criarParte($empresa, 'pf', 'Admin Um', '11111111111');
        $adm = $this->administracao($alfa, $pessoa);
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson(self::BASE."/administracoes/{$adm->id}/encerrar", ['data_fim' => '2024-06-30'], $this->cabecalho($empresa))
            ->assertOk()
            ->assertJsonPath('administracao.status', AdministracaoSocietaria::STATUS_ENCERRADA);

        $this->assertCount(0, $this->getJson(self::BASE."/sociedades/{$alfa->id}/administracoes", $this->cabecalho($empresa))
            ->json('administracoes'));
        $this->assertCount(1, $this->getJson(self::BASE."/sociedades/{$alfa->id}/administracoes?historico=1", $this->cabecalho($empresa))
            ->json('administracoes'));
    }

    public function test_administracao_de_ato_nao_e_editada_e_data_inicio_e_imutavel(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $pessoa = $this->criarParte($empresa, 'pf', 'Admin Um', '11111111111');
        $ato = $this->criarAto($alfa);
        $deAto = $this->administracao($alfa, $pessoa, ['ato_nomeacao_id' => $ato->id]);
        $manual = $this->administracao($alfa, $pessoa, ['cargo' => AdministracaoSocietaria::CARGO_DIRETOR]);
        Sanctum::actingAs($this->owner($empresa));

        $this->putJson(self::BASE."/administracoes/{$deAto->id}", ['cargo' => AdministracaoSocietaria::CARGO_DIRETOR], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'registro_de_ato');

        $this->putJson(self::BASE."/administracoes/{$manual->id}", ['data_inicio' => '2021-01-01'], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'campo_imutavel');

        $this->putJson(self::BASE."/administracoes/{$manual->id}", [
            'cargo' => AdministracaoSocietaria::CARGO_DIRETOR_PRESIDENTE,
            'forma_representacao' => AdministracaoSocietaria::REPRESENTACAO_ISOLADA,
        ], $this->cabecalho($empresa))->assertOk();

        $this->assertSame(AdministracaoSocietaria::CARGO_DIRETOR_PRESIDENTE, $manual->fresh()->cargo);
    }

    // ------------------------------------------- posicao na data (crit. 9)

    public function test_posicao_na_data_reconstroi_quadro_e_administracao(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $fundador = $this->criarParte($empresa, 'pf', 'Fundador', '11111111111');
        $um = $this->criarParte($empresa, 'pf', 'Socio Um', '22222222222');
        $dois = $this->criarParte($empresa, 'pf', 'Socio Dois', '33333333333');

        // Ate 30/06/2023 o fundador tinha 100%; a partir de 01/07/2023, 60/40.
        $this->participacao($alfa, $fundador, '100.0000', [
            'data_inicio' => '2018-01-01',
            'data_fim' => '2023-06-30',
            'status' => ParticipacaoSocietaria::STATUS_ENCERRADA,
        ]);
        $this->participacao($alfa, $um, '60.0000', ['data_inicio' => '2023-07-01']);
        $this->participacao($alfa, $dois, '40.0000', ['data_inicio' => '2023-07-01']);

        $this->administracao($alfa, $fundador, [
            'data_inicio' => '2018-01-01',
            'data_fim' => '2023-06-30',
            'status' => AdministracaoSocietaria::STATUS_ENCERRADA,
        ]);
        $this->administracao($alfa, $um, ['data_inicio' => '2023-07-01']);

        Sanctum::actingAs($this->owner($empresa));

        $antes = $this->getJson(self::BASE."/sociedades/{$alfa->id}/posicao?data=2020-05-10", $this->cabecalho($empresa))
            ->assertOk();
        $this->assertCount(1, $antes->json('participacoes'));
        $this->assertSame($fundador->id, $antes->json('participacoes.0.parte.id'));
        $this->assertSame('100.0000', $antes->json('soma_percentual'));
        $this->assertTrue($antes->json('quadro_fecha'));
        $this->assertCount(1, $antes->json('administracoes'));
        $this->assertSame($fundador->id, $antes->json('administracoes.0.parte.id'));
        $antes->assertJsonPath('data', '2020-05-10');

        // No proprio dia do encerramento a linha antiga ainda vale (data_fim > data e falso).
        $noDia = $this->getJson(self::BASE."/sociedades/{$alfa->id}/posicao?data=2023-06-30", $this->cabecalho($empresa))
            ->assertOk();
        $this->assertCount(0, $noDia->json('participacoes'));

        $depois = $this->getJson(self::BASE."/sociedades/{$alfa->id}/posicao?data=2024-01-01", $this->cabecalho($empresa))
            ->assertOk();
        $this->assertCount(2, $depois->json('participacoes'));
        $this->assertSame('100.0000', $depois->json('soma_percentual'));
        $this->assertCount(1, $depois->json('administracoes'));
        $this->assertSame($um->id, $depois->json('administracoes.0.parte.id'));
    }

    public function test_posicao_sem_data_usa_hoje(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $socio = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $this->participacao($alfa, $socio, '100.0000');
        Sanctum::actingAs($this->owner($empresa));

        $this->getJson(self::BASE."/sociedades/{$alfa->id}/posicao", $this->cabecalho($empresa))
            ->assertOk()
            ->assertJsonPath('data', now()->toDateString())
            ->assertJsonCount(1, 'participacoes');
    }

    public function test_posicao_ignora_mandato_a_prazo_ja_vencido_na_data(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $pessoa = $this->criarParte($empresa, 'pf', 'Admin Um', '11111111111');
        // Mandato com prazo: segue VIGENTE no cadastro, mas na data consultada
        // depois do termino ele nao aparece na reconstrucao.
        $adm = $this->administracao($alfa, $pessoa, [
            'data_inicio' => '2020-01-01',
            'data_fim' => '2022-12-31',
            'mandato_indeterminado' => false,
        ]);
        Sanctum::actingAs($this->owner($empresa));

        $this->assertTrue($adm->fresh()->estaVigente());

        $this->getJson(self::BASE."/sociedades/{$alfa->id}/posicao?data=2021-06-01", $this->cabecalho($empresa))
            ->assertOk()
            ->assertJsonCount(1, 'administracoes');

        $this->getJson(self::BASE."/sociedades/{$alfa->id}/posicao?data=2023-06-01", $this->cabecalho($empresa))
            ->assertOk()
            ->assertJsonCount(0, 'administracoes');
    }

    public function test_posicao_com_data_invalida_e_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $this->getJson(self::BASE."/sociedades/{$alfa->id}/posicao?data=10/05/2020", $this->cabecalho($empresa))
            ->assertStatus(422);
    }

    // ------------------------------------------- contrato do QuadroService

    /**
     * O que a validacao do ato (T5) chama: somar, saber se fecha e encerrar
     * COM ato. Aqui sem HTTP, porque e assim que a T5 vai usar.
     */
    public function test_quadro_service_soma_fecha_e_encerra_com_ato(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $um = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $dois = $this->criarParte($empresa, 'pf', 'Socio Dois', '22222222222');
        $p1 = $this->participacao($alfa, $um, '60.0000');
        $this->participacao($alfa, $dois, '40.0000');
        $adm = $this->administracao($alfa, $um);
        $ato = $this->criarAto($alfa);

        $this->assertEqualsWithDelta(100.0, QuadroService::somaVigente($alfa), 0.0001);
        $this->assertTrue(QuadroService::fecha($alfa));

        QuadroService::encerrar($p1, Carbon::parse('2024-03-10'), $ato);
        QuadroService::encerrar($adm, Carbon::parse('2024-03-10'), $ato);

        $p1 = $p1->fresh();
        $this->assertSame(ParticipacaoSocietaria::STATUS_ENCERRADA, $p1->status);
        $this->assertSame('2024-03-10', $p1->data_fim->toDateString());
        $this->assertSame($ato->id, $p1->ato_encerramento_id);

        $adm = $adm->fresh();
        $this->assertSame(AdministracaoSocietaria::STATUS_ENCERRADA, $adm->status);
        $this->assertSame($ato->id, $adm->ato_destituicao_id);

        $alfa->refresh();
        $this->assertEqualsWithDelta(40.0, QuadroService::somaVigente($alfa), 0.0001);
        $this->assertFalse(QuadroService::fecha($alfa));
    }

    // ------------------------------------------------- escopo por empresa

    public function test_registros_e_sociedades_de_outra_empresa_dao_404(): void
    {
        $empresa = $this->criarEmpresa();
        $outra = $this->criarEmpresa();
        $alheia = $this->criarSociedade($outra, 'Beta Ltda', '99888777000166');
        $socio = $this->criarParte($outra, 'pf', 'Socio Alheio', '11111111111');
        $p = $this->participacao($alheia, $socio, '100.0000');
        $adm = $this->administracao($alheia, $socio);

        Sanctum::actingAs($this->owner($empresa));
        $h = $this->cabecalho($empresa);

        $this->getJson(self::BASE."/sociedades/{$alheia->id}/participacoes", $h)->assertStatus(404);
        $this->getJson(self::BASE."/sociedades/{$alheia->id}/posicao", $h)->assertStatus(404);
        $this->postJson(self::BASE."/sociedades/{$alheia->id}/participacoes", [
            'socio_parte_id' => $socio->id, 'percentual' => 10, 'data_inicio' => '2024-01-01',
        ], $h)->assertStatus(404);
        $this->putJson(self::BASE."/participacoes/{$p->id}", ['percentual' => 10], $h)->assertStatus(404);
        $this->deleteJson(self::BASE."/participacoes/{$p->id}", [], $h)->assertStatus(404);
        $this->postJson(self::BASE."/participacoes/{$p->id}/encerrar", ['data_fim' => '2024-01-01'], $h)->assertStatus(404);
        $this->putJson(self::BASE."/administracoes/{$adm->id}", ['cargo' => 'diretor'], $h)->assertStatus(404);
        $this->postJson(self::BASE."/administracoes/{$adm->id}/encerrar", ['data_fim' => '2024-01-01'], $h)->assertStatus(404);

        $this->assertDatabaseHas('participacoes_societarias', [
            'id' => $p->id, 'percentual' => '100.0000', 'status' => ParticipacaoSocietaria::STATUS_VIGENTE,
        ]);
    }
}
