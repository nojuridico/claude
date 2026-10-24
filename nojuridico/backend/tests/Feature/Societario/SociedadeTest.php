<?php

namespace Tests\Feature\Societario;

use App\Models\Assinatura;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Parte;
use App\Models\Plano;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tarefa 2 da fatia A: o CRUD de sociedades, a ficha e a visao geral.
 *
 * Cobre os criterios de aceitacao 1 (gate por rota: habilidade e modulo do
 * plano; owner passa), 3 (CNPJ de Parte existente vincula, CNPJ novo cria a
 * Parte) e 5 (busca por nome de socio/administrador encontra a sociedade),
 * mais as regras que so existem aqui: DELETE bloqueado por ato, escopo por
 * empresa e a soma do quadro na ficha.
 */
class SociedadeTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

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

    private function darParticipacao(Sociedade $s, Parte $socio, string $percentual, string $status = ParticipacaoSocietaria::STATUS_VIGENTE): ParticipacaoSocietaria
    {
        return ParticipacaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'socio_parte_id' => $socio->id,
            'percentual' => $percentual,
            'data_inicio' => '2020-01-01',
            'data_fim' => $status === ParticipacaoSocietaria::STATUS_ENCERRADA ? '2024-01-01' : null,
            'status' => $status,
        ]);
    }

    private function darAdministracao(Sociedade $s, Parte $pessoa, string $status = AdministracaoSocietaria::STATUS_VIGENTE): AdministracaoSocietaria
    {
        return AdministracaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'pessoa_parte_id' => $pessoa->id,
            'cargo' => AdministracaoSocietaria::CARGO_ADMINISTRADOR,
            'data_inicio' => '2020-01-01',
            'data_fim' => $status === AdministracaoSocietaria::STATUS_ENCERRADA ? '2024-01-01' : null,
            'status' => $status,
        ]);
    }

    private function criarAto(Sociedade $s, string $status = AtoSocietario::STATUS_RASCUNHO): AtoSocietario
    {
        return AtoSocietario::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO,
            'titulo' => 'Constituicao',
            'status' => $status,
            'data_registro' => '2024-03-10',
        ]);
    }

    // ------------------------------------------------- criterio 1: gates

    public function test_sem_a_habilidade_de_visualizar_recebe_403(): void
    {
        $empresa = $this->criarEmpresa();
        Sanctum::actingAs($this->usuarioCom($empresa, ['partes.visualizar']));

        $this->getJson('/api/empresa/societario/sociedades', $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('codigo', 'sem_permissao')
            ->assertJsonPath('habilidade', 'societario.visualizar');
    }

    public function test_sem_a_habilidade_de_cadastrar_recebe_403_no_store(): void
    {
        $empresa = $this->criarEmpresa();
        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar']));

        $this->postJson('/api/empresa/societario/sociedades', [
            'documento' => '11222333000181',
            'razao_social' => 'Nova Ltda',
            'tipo_societario' => 'ltda',
        ], $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.cadastrar');
    }

    public function test_sem_a_habilidade_de_editar_recebe_403_no_update(): void
    {
        $empresa = $this->criarEmpresa();
        $sociedade = $this->criarSociedade($empresa);
        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar']));

        $this->putJson("/api/empresa/societario/sociedades/{$sociedade->id}", ['nire' => '123'], $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.editar');
    }

    public function test_sem_a_habilidade_de_excluir_recebe_403_no_destroy(): void
    {
        $empresa = $this->criarEmpresa();
        $sociedade = $this->criarSociedade($empresa);
        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar', 'societario.editar']));

        $this->deleteJson("/api/empresa/societario/sociedades/{$sociedade->id}", [], $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.excluir');
    }

    public function test_empresa_sem_o_modulo_no_plano_recebe_403_mesmo_com_a_habilidade(): void
    {
        $empresa = $this->criarEmpresa();
        $this->planoCom($empresa, ['contratos', 'ia']);
        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar']));

        $this->getJson('/api/empresa/societario/sociedades', $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.visualizar');
    }

    public function test_empresa_com_o_modulo_no_plano_e_a_habilidade_passa(): void
    {
        $empresa = $this->criarEmpresa();
        $this->planoCom($empresa, ['contratos', 'societario']);
        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar']));

        $this->getJson('/api/empresa/societario/sociedades', $this->cabecalho($empresa))
            ->assertOk();
    }

    public function test_owner_passa_em_todas_as_rotas_de_leitura(): void
    {
        $empresa = $this->criarEmpresa();
        $sociedade = $this->criarSociedade($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $h = $this->cabecalho($empresa);
        $this->getJson('/api/empresa/societario/visao-geral', $h)->assertOk();
        $this->getJson('/api/empresa/societario/sociedades', $h)->assertOk();
        $this->getJson("/api/empresa/societario/sociedades/{$sociedade->id}", $h)->assertOk();
        $this->getJson("/api/empresa/societario/sociedades/{$sociedade->id}/ficha", $h)->assertOk();
    }

    public function test_owner_passa_nas_rotas_de_escrita(): void
    {
        // As de leitura tem teste proprio; aqui e o outro lado do criterio 1 --
        // owner nao esbarra em cadastrar/editar/excluir sem ter grupo nenhum.
        $empresa = $this->criarEmpresa();
        Sanctum::actingAs($this->owner($empresa));
        $h = $this->cabecalho($empresa);

        $criada = $this->postJson('/api/empresa/societario/sociedades', [
            'documento' => '11222333000181',
            'razao_social' => 'Owner Ltda',
            'tipo_societario' => 'ltda',
        ], $h)->assertStatus(201);

        $id = $criada->json('sociedade.id');

        $this->putJson("/api/empresa/societario/sociedades/{$id}", ['nire' => '3520000000'], $h)->assertOk();
        $this->deleteJson("/api/empresa/societario/sociedades/{$id}", [], $h)->assertOk();
    }

    // ------------------------------------ criterio 3: CNPJ vincula ou cria

    public function test_criar_com_cnpj_de_parte_pj_existente_vincula_sem_duplicar(): void
    {
        $empresa = $this->criarEmpresa();
        $parte = $this->criarParte($empresa, 'pj', 'Beta Participacoes Ltda', '11222333000181');
        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->postJson('/api/empresa/societario/sociedades', [
            // Mascarado de proposito: a normalizacao tem de achar a Parte.
            'documento' => '11.222.333/0001-81',
            'razao_social' => 'Nome Diferente Que Nao Deve Sobrescrever',
            'tipo_societario' => 'ltda',
            'capital_social' => 50000,
        ], $this->cabecalho($empresa))->assertStatus(201);

        $resposta->assertJsonPath('parte_criada', false);
        $this->assertSame($parte->id, $resposta->json('sociedade.parte_id'));

        // Uma unica Parte PJ com esse CNPJ, e intocada.
        $this->assertSame(1, Parte::where('empresa_id', $empresa->id)->where('tipo', 'pj')->count());
        $this->assertSame('Beta Participacoes Ltda', $parte->fresh()->razao_social);
    }

    public function test_criar_acha_a_parte_gravada_com_o_cnpj_mascarado(): void
    {
        // Partes antigas foram gravadas com a mascara do formulario. Procurar so
        // pelos digitos criaria uma Parte PJ duplicada para o mesmo CNPJ.
        $empresa = $this->criarEmpresa();
        $parte = $this->criarParte($empresa, 'pj', 'Legado Ltda', '11.222.333/0001-81');
        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->postJson('/api/empresa/societario/sociedades', [
            'documento' => '11222333000181',
            'razao_social' => 'Legado Ltda',
            'tipo_societario' => 'ltda',
        ], $this->cabecalho($empresa))->assertStatus(201);

        $resposta->assertJsonPath('parte_criada', false);
        $this->assertSame($parte->id, $resposta->json('sociedade.parte_id'));
        $this->assertSame(1, Parte::where('empresa_id', $empresa->id)->where('tipo', 'pj')->count());
    }

    public function test_criar_com_cnpj_novo_cria_a_parte_junto(): void
    {
        $empresa = $this->criarEmpresa();
        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->postJson('/api/empresa/societario/sociedades', [
            'documento' => '11.222.333/0001-81',
            'razao_social' => 'Gama Holding Ltda',
            'nome_fantasia' => 'Gama',
            'email' => 'contato@gama.test',
            'tipo_societario' => 'ltda',
        ], $this->cabecalho($empresa))->assertStatus(201);

        $resposta->assertJsonPath('parte_criada', true);

        $this->assertDatabaseHas('partes', [
            'empresa_id' => $empresa->id,
            'tipo' => 'pj',
            'documento' => '11222333000181',
            'razao_social' => 'Gama Holding Ltda',
        ]);
        $this->assertDatabaseHas('sociedades', [
            'id' => $resposta->json('sociedade.id'),
            'empresa_id' => $empresa->id,
            'status' => Sociedade::STATUS_ATIVA,
        ]);
    }

    public function test_criar_sem_razao_social_para_cnpj_novo_e_422(): void
    {
        $empresa = $this->criarEmpresa();
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson('/api/empresa/societario/sociedades', [
            'documento' => '11222333000181',
            'tipo_societario' => 'ltda',
        ], $this->cabecalho($empresa))->assertStatus(422);
    }

    public function test_cnpj_ja_vinculado_a_outra_sociedade_e_422(): void
    {
        $empresa = $this->criarEmpresa();
        $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson('/api/empresa/societario/sociedades', [
            'documento' => '11222333000181',
            'razao_social' => 'Alfa Ltda',
            'tipo_societario' => 'ltda',
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'cnpj_ja_cadastrado');
    }

    public function test_cnpj_precisa_de_14_digitos(): void
    {
        $empresa = $this->criarEmpresa();
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson('/api/empresa/societario/sociedades', [
            'documento' => '112223330001',
            'razao_social' => 'Curta Ltda',
            'tipo_societario' => 'ltda',
        ], $this->cabecalho($empresa))->assertStatus(422);
    }

    // ------------------------------------------------- validacoes de campo

    public function test_exercicio_social_fora_do_formato_mm_dd_e_422(): void
    {
        $empresa = $this->criarEmpresa();
        Sanctum::actingAs($this->owner($empresa));
        $h = $this->cabecalho($empresa);

        $base = [
            'documento' => '11222333000181',
            'razao_social' => 'Exercicio Ltda',
            'tipo_societario' => 'ltda',
        ];

        // Mes 13 e dia 45 passariam por um simples `max:5`.
        $this->postJson('/api/empresa/societario/sociedades', $base + ['exercicio_inicio' => '13-01'], $h)
            ->assertStatus(422)
            ->assertJsonValidationErrors('exercicio_inicio');

        $this->postJson('/api/empresa/societario/sociedades', $base + ['exercicio_fim' => '02-45'], $h)
            ->assertStatus(422)
            ->assertJsonValidationErrors('exercicio_fim');

        $this->postJson('/api/empresa/societario/sociedades', $base + [
            'exercicio_inicio' => '04-01',
            'exercicio_fim' => '03-31',
        ], $h)->assertStatus(201);
    }

    public function test_capital_integralizado_maior_que_o_social_e_422(): void
    {
        $empresa = $this->criarEmpresa();
        Sanctum::actingAs($this->owner($empresa));
        $h = $this->cabecalho($empresa);

        $this->postJson('/api/empresa/societario/sociedades', [
            'documento' => '11222333000181',
            'razao_social' => 'Capital Ltda',
            'tipo_societario' => 'ltda',
            'capital_social' => 100000,
            'capital_integralizado' => 150000,
        ], $h)
            ->assertStatus(422)
            ->assertJsonValidationErrors('capital_integralizado');

        // Na edicao a comparacao usa o capital_social JA GRAVADO: o PUT parcial
        // manda so o integralizado.
        $sociedade = $this->criarSociedade($empresa, 'Alfa Ltda', '11444777000161');
        $this->putJson("/api/empresa/societario/sociedades/{$sociedade->id}", [
            'capital_integralizado' => 999999,
        ], $h)
            ->assertStatus(422)
            ->assertJsonValidationErrors('capital_integralizado');

        $this->putJson("/api/empresa/societario/sociedades/{$sociedade->id}", [
            'capital_integralizado' => 100000,
        ], $h)->assertOk();
    }

    public function test_status_nulo_na_edicao_e_422_e_nao_erro_de_banco(): void
    {
        // A coluna e NOT NULL com default: `nullable` deixaria o null chegar ao
        // banco e virar 500 em vez de mensagem de validacao.
        $empresa = $this->criarEmpresa();
        $sociedade = $this->criarSociedade($empresa);
        Sanctum::actingAs($this->owner($empresa));
        $h = $this->cabecalho($empresa);

        $this->putJson("/api/empresa/societario/sociedades/{$sociedade->id}", ['status' => null], $h)
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->putJson("/api/empresa/societario/sociedades/{$sociedade->id}", ['status' => 'suspensa'], $h)
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->assertSame(Sociedade::STATUS_ATIVA, $sociedade->fresh()->status);
    }

    // ------------------------------------------- criterio 5: busca cruzada

    public function test_busca_por_nome_de_socio_encontra_a_sociedade(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $this->criarSociedade($empresa, 'Zeta Ltda', '11444777000161');

        $socio = $this->criarParte($empresa, 'pf', 'Mariana Quintanilha', '12345678901');
        $this->darParticipacao($alfa, $socio, '100.0000');

        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->getJson('/api/empresa/societario/sociedades?busca=Quintanilha', $this->cabecalho($empresa))
            ->assertOk();

        $this->assertSame(1, $resposta->json('total'));
        $this->assertSame($alfa->id, $resposta->json('data.0.id'));
    }

    public function test_busca_por_nome_de_administrador_encontra_a_sociedade(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $this->criarSociedade($empresa, 'Zeta Ltda', '11444777000161');

        $admin = $this->criarParte($empresa, 'pf', 'Teodoro Bragantino', '12345678901');
        $this->darAdministracao($alfa, $admin);

        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->getJson('/api/empresa/societario/sociedades?busca=Bragantino', $this->cabecalho($empresa))
            ->assertOk();

        $this->assertSame(1, $resposta->json('total'));
        $this->assertSame($alfa->id, $resposta->json('data.0.id'));
    }

    public function test_busca_ignora_socio_encerrado(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $exSocio = $this->criarParte($empresa, 'pf', 'Serafim Retirante', '12345678901');
        $this->darParticipacao($alfa, $exSocio, '100.0000', ParticipacaoSocietaria::STATUS_ENCERRADA);

        Sanctum::actingAs($this->owner($empresa));

        $this->getJson('/api/empresa/societario/sociedades?busca=Retirante', $this->cabecalho($empresa))
            ->assertOk()
            ->assertJsonPath('total', 0);
    }

    public function test_busca_por_razao_social_e_por_cnpj_mascarado(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $this->criarSociedade($empresa, 'Zeta Ltda', '11444777000161');

        Sanctum::actingAs($this->owner($empresa));
        $h = $this->cabecalho($empresa);

        $porNome = $this->getJson('/api/empresa/societario/sociedades?busca=Alfa', $h)->assertOk();
        $this->assertSame($alfa->id, $porNome->json('data.0.id'));

        $porCnpj = $this->getJson('/api/empresa/societario/sociedades?busca=11.222.333/0001-81', $h)->assertOk();
        $this->assertSame($alfa->id, $porCnpj->json('data.0.id'));
    }

    // ----------------------------------------------------------- listagem

    public function test_index_traz_contagens_vigentes_e_ultimo_ato(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');

        $s1 = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $s2 = $this->criarParte($empresa, 'pf', 'Socio Dois', '22222222222');
        $s3 = $this->criarParte($empresa, 'pf', 'Socio Saiu', '33333333333');
        $this->darParticipacao($alfa, $s1, '60.0000');
        $this->darParticipacao($alfa, $s2, '40.0000');
        $this->darParticipacao($alfa, $s3, '10.0000', ParticipacaoSocietaria::STATUS_ENCERRADA);
        $this->darAdministracao($alfa, $s1);
        $this->darAdministracao($alfa, $s3, AdministracaoSocietaria::STATUS_ENCERRADA);

        $ato = $this->criarAto($alfa);

        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->getJson('/api/empresa/societario/sociedades', $this->cabecalho($empresa))->assertOk();

        $resposta->assertJsonPath('data.0.qtd_socios', 2);
        $resposta->assertJsonPath('data.0.qtd_administradores', 1);
        $resposta->assertJsonPath('data.0.pendencias', 0);
        $resposta->assertJsonPath('data.0.razao_social', 'Alfa Ltda');
        $resposta->assertJsonPath('data.0.ultimo_ato.numero', $ato->numero);
        $resposta->assertJsonPath('data.0.ultimo_ato.status', AtoSocietario::STATUS_RASCUNHO);
    }

    public function test_index_filtra_por_status(): void
    {
        $empresa = $this->criarEmpresa();
        $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $inativa = $this->criarSociedade($empresa, 'Zeta Ltda', '11444777000161');
        $inativa->update(['status' => Sociedade::STATUS_INATIVA]);

        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->getJson('/api/empresa/societario/sociedades?status=inativa', $this->cabecalho($empresa))->assertOk();

        $this->assertSame(1, $resposta->json('total'));
        $this->assertSame($inativa->id, $resposta->json('data.0.id'));
    }

    // ---------------------------------------------------- escopo e delete

    public function test_sociedade_de_outra_empresa_da_404(): void
    {
        $minha = $this->criarEmpresa();
        $outra = $this->criarEmpresa();
        $alheia = $this->criarSociedade($outra, 'Alheia Ltda', '11222333000181');

        Sanctum::actingAs($this->owner($minha));
        $h = $this->cabecalho($minha);

        $this->getJson("/api/empresa/societario/sociedades/{$alheia->id}", $h)->assertStatus(404);
        $this->getJson("/api/empresa/societario/sociedades/{$alheia->id}/ficha", $h)->assertStatus(404);
        $this->putJson("/api/empresa/societario/sociedades/{$alheia->id}", ['nire' => '9'], $h)->assertStatus(404);
        $this->deleteJson("/api/empresa/societario/sociedades/{$alheia->id}", [], $h)->assertStatus(404);

        $this->assertDatabaseHas('sociedades', ['id' => $alheia->id]);
    }

    public function test_excluir_sociedade_com_ato_e_422_possui_atos(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $this->criarAto($alfa);

        Sanctum::actingAs($this->owner($empresa));

        $this->deleteJson("/api/empresa/societario/sociedades/{$alfa->id}", [], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'possui_atos');

        $this->assertDatabaseHas('sociedades', ['id' => $alfa->id]);
    }

    public function test_excluir_sociedade_sem_ato_apaga_a_sociedade_e_preserva_a_parte(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $parteId = $alfa->parte_id;

        Sanctum::actingAs($this->owner($empresa));

        $this->deleteJson("/api/empresa/societario/sociedades/{$alfa->id}", [], $this->cabecalho($empresa))
            ->assertOk();

        $this->assertDatabaseMissing('sociedades', ['id' => $alfa->id]);
        $this->assertDatabaseHas('partes', ['id' => $parteId]);
    }

    public function test_update_nao_troca_a_parte_vinculada(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $outraParte = $this->criarParte($empresa, 'pj', 'Outra Ltda', '11444777000161');

        Sanctum::actingAs($this->owner($empresa));

        $this->putJson("/api/empresa/societario/sociedades/{$alfa->id}", [
            'parte_id' => $outraParte->id,
            'nire' => '3520000000',
        ], $this->cabecalho($empresa))->assertStatus(422);

        $this->assertSame($alfa->parte_id, $alfa->fresh()->parte_id);
    }

    public function test_update_altera_o_societario(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');

        Sanctum::actingAs($this->owner($empresa));

        $this->putJson("/api/empresa/societario/sociedades/{$alfa->id}", [
            'nire' => '3520000000',
            'capital_social' => 250000,
            'status' => Sociedade::STATUS_INATIVA,
        ], $this->cabecalho($empresa))->assertOk();

        $recarregada = $alfa->fresh();
        $this->assertSame('3520000000', $recarregada->nire);
        $this->assertSame(Sociedade::STATUS_INATIVA, $recarregada->status);
        $this->assertEqualsWithDelta(250000.0, (float) $recarregada->capital_social, 0.001);
    }

    // --------------------------------------------------------------- ficha

    public function test_ficha_traz_socios_administradores_e_o_quadro_fechado(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');

        $s1 = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $s2 = $this->criarParte($empresa, 'pf', 'Socio Dois', '22222222222');
        $antigo = $this->criarParte($empresa, 'pf', 'Socio Antigo', '33333333333');
        $this->darParticipacao($alfa, $s1, '60.0000');
        $this->darParticipacao($alfa, $s2, '40.0000');
        $this->darParticipacao($alfa, $antigo, '15.0000', ParticipacaoSocietaria::STATUS_ENCERRADA);
        $this->darAdministracao($alfa, $s1);

        $ato = $this->criarAto($alfa);

        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->getJson("/api/empresa/societario/sociedades/{$alfa->id}/ficha", $this->cabecalho($empresa))
            ->assertOk();

        $this->assertCount(2, $resposta->json('socios'));
        $this->assertCount(1, $resposta->json('administradores'));
        $this->assertEqualsWithDelta(100.0, (float) $resposta->json('soma_percentual'), 0.0001);
        $this->assertTrue($resposta->json('quadro_fecha'));
        $resposta->assertJsonPath('sociedade.parte.razao_social', 'Alfa Ltda');
        $resposta->assertJsonPath('ultimo_ato.numero', $ato->numero);
        $this->assertNull($resposta->json('versao_vigente'));
        // capital_social 100.000 - integralizado 60.000
        $this->assertEqualsWithDelta(40000.0, (float) $resposta->json('sociedade.capital_a_integralizar'), 0.001);
    }

    public function test_ficha_com_quadro_incompleto_nao_fecha(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $s1 = $this->criarParte($empresa, 'pf', 'Socio Um', '11111111111');
        $this->darParticipacao($alfa, $s1, '70.0000');

        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->getJson("/api/empresa/societario/sociedades/{$alfa->id}/ficha", $this->cabecalho($empresa))
            ->assertOk();

        $this->assertEqualsWithDelta(70.0, (float) $resposta->json('soma_percentual'), 0.0001);
        $this->assertFalse($resposta->json('quadro_fecha'));
    }

    // ---------------------------------------------------------- visao geral

    public function test_visao_geral_conta_sociedades_socios_administradores_e_atos(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $beta = $this->criarSociedade($empresa, 'Beta Ltda', '11444777000161');
        $inativa = $this->criarSociedade($empresa, 'Zeta Ltda', '11555666000191');
        $inativa->update(['status' => Sociedade::STATUS_INATIVA]);

        // A mesma pessoa em duas sociedades conta uma vez so.
        $pessoa = $this->criarParte($empresa, 'pf', 'Pessoa Comum', '11111111111');
        $outra = $this->criarParte($empresa, 'pf', 'Pessoa Outra', '22222222222');
        $this->darParticipacao($alfa, $pessoa, '100.0000');
        $this->darParticipacao($beta, $pessoa, '50.0000');
        $this->darParticipacao($beta, $outra, '50.0000');
        $this->darAdministracao($alfa, $pessoa);
        $this->darAdministracao($beta, $pessoa);

        $this->criarAto($alfa, AtoSocietario::STATUS_EM_REVISAO);
        $this->criarAto($beta, AtoSocietario::STATUS_CONCLUIDO);
        $this->criarAto($beta, AtoSocietario::STATUS_CANCELADO);

        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->getJson('/api/empresa/societario/visao-geral', $this->cabecalho($empresa))->assertOk();

        $resposta->assertJsonPath('indicadores.sociedades', 2);
        $resposta->assertJsonPath('indicadores.socios', 2);
        $resposta->assertJsonPath('indicadores.administradores', 1);
        $resposta->assertJsonPath('indicadores.atos_em_andamento', 1);
        $this->assertCount(3, $resposta->json('sociedades'));
        $this->assertCount(3, $resposta->json('ultimos_atos'));
    }

    public function test_visao_geral_nao_enxerga_outra_empresa(): void
    {
        $minha = $this->criarEmpresa();
        $outra = $this->criarEmpresa();
        $this->criarSociedade($outra, 'Alheia Ltda', '11222333000181');

        Sanctum::actingAs($this->owner($minha));

        $this->getJson('/api/empresa/societario/visao-geral', $this->cabecalho($minha))
            ->assertOk()
            ->assertJsonPath('indicadores.sociedades', 0)
            ->assertJsonCount(0, 'sociedades');
    }
}
