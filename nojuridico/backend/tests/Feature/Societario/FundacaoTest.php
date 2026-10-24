<?php

namespace Tests\Feature\Societario;

use App\Models\Empresa;
use App\Models\Parte;
use App\Models\Plano;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\AtoEvento;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\Societario\VersaoSocietaria;
use App\Models\User;
use Database\Seeders\HabilidadeSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Fundacao do modulo Societario (fatia A, tarefa 1): as 8 tabelas, os models,
 * os contratos que as tarefas 2-6 consomem (relacoes, scopes, constantes,
 * numeracao) e a entrada do modulo no plano/catalogo de permissoes.
 */
class FundacaoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = $this->criarEmpresa('Empresa A', '11.111.111/0001-11');
    }

    private function criarEmpresa(string $razao, string $cnpj): Empresa
    {
        return Empresa::forceCreate([
            'razao_social' => $razao,
            'cnpj' => $cnpj,
            'email' => str_replace(' ', '', strtolower($razao)) . '@exemplo.test',
        ]);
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

    private function criarSociedade(?Empresa $empresa = null, string $documento = '99.999.999/0001-99'): Sociedade
    {
        $empresa ??= $this->empresa;
        $parte = $this->criarParte($empresa, 'pj', 'Alfa Participacoes Ltda', $documento);

        return Sociedade::create([
            'empresa_id' => $empresa->id,
            'parte_id' => $parte->id,
            'tipo_societario' => Sociedade::TIPO_LTDA,
            'capital_social' => 100000.00,
            'capital_integralizado' => 40000.00,
        ]);
    }

    private function criarAto(Sociedade $sociedade, string $titulo = 'Constituicao'): AtoSocietario
    {
        return AtoSocietario::create([
            'empresa_id' => $sociedade->empresa_id,
            'sociedade_id' => $sociedade->id,
            'tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO,
            'titulo' => $titulo,
        ]);
    }

    // ---------------------------------------------------------------- sociedade

    public function test_sociedade_e_uma_parte_pj_e_carrega_so_o_societario(): void
    {
        $sociedade = $this->criarSociedade();

        $this->assertDatabaseHas('sociedades', [
            'id' => $sociedade->id,
            'empresa_id' => $this->empresa->id,
            'status' => Sociedade::STATUS_ATIVA,
            'exercicio_inicio' => '01-01',
            'exercicio_fim' => '12-31',
        ]);

        $this->assertInstanceOf(Parte::class, $sociedade->parte);
        $this->assertSame('pj', $sociedade->parte->tipo);
        $this->assertInstanceOf(Sociedade::class, $sociedade->parte->sociedade);
        $this->assertSame($sociedade->id, $sociedade->parte->sociedade->id);
    }

    public function test_uma_parte_so_pode_ser_uma_sociedade(): void
    {
        $sociedade = $this->criarSociedade();

        $this->expectException(QueryException::class);

        Sociedade::create([
            'empresa_id' => $this->empresa->id,
            'parte_id' => $sociedade->parte_id,
            'tipo_societario' => Sociedade::TIPO_LTDA,
        ]);
    }

    public function test_capital_a_integralizar_e_derivado(): void
    {
        $sociedade = $this->criarSociedade();

        $this->assertEqualsWithDelta(60000.00, $sociedade->capital_a_integralizar, 0.001);

        $sociedade->capital_integralizado = null;
        $this->assertNull($sociedade->capital_a_integralizar);
    }

    // ------------------------------------------------------------------- atos

    public function test_numero_do_ato_e_sequencial_por_empresa(): void
    {
        $ano = now()->year;

        $sociedadeA = $this->criarSociedade();
        $sociedadeB = $this->criarSociedade($this->empresa, '88.888.888/0001-88');

        $primeiro = $this->criarAto($sociedadeA);
        $segundo = $this->criarAto($sociedadeB);

        $this->assertSame(sprintf('ATO-%d-0001', $ano), $primeiro->numero);
        $this->assertSame(sprintf('ATO-%d-0002', $ano), $segundo->numero);

        // Outra empresa recomeca do 0001.
        $outraEmpresa = $this->criarEmpresa('Empresa B', '22.222.222/0001-22');
        $sociedadeC = $this->criarSociedade($outraEmpresa, '77.777.777/0001-77');

        $this->assertSame(sprintf('ATO-%d-0001', $ano), $this->criarAto($sociedadeC)->numero);
    }

    public function test_ordem_do_ato_e_sequencial_por_sociedade(): void
    {
        $sociedadeA = $this->criarSociedade();
        $sociedadeB = $this->criarSociedade($this->empresa, '88.888.888/0001-88');

        $this->assertSame(1, $this->criarAto($sociedadeA, 'Primeira')->ordem);
        $this->assertSame(2, $this->criarAto($sociedadeA, 'Segunda')->ordem);
        $this->assertSame(1, $this->criarAto($sociedadeB, 'Primeira de B')->ordem);
    }

    public function test_ato_nasce_em_rascunho_e_conhece_os_nove_status_e_dezesseis_tipos(): void
    {
        $ato = $this->criarAto($this->criarSociedade());

        $this->assertSame(AtoSocietario::STATUS_RASCUNHO, $ato->status);

        $this->assertSame([
            'rascunho',
            'em_preparacao',
            'em_revisao',
            'aguardando_assinatura',
            'assinado',
            'aguardando_registro',
            'registrado',
            'concluido',
            'cancelado',
        ], AtoSocietario::STATUS);

        $this->assertCount(16, AtoSocietario::TIPOS);
        $this->assertContains('constituicao', AtoSocietario::TIPOS);
        $this->assertContains('outro', AtoSocietario::TIPOS);
    }

    // ----------------------------------------------------------------- eventos

    public function test_ato_evento_registra_a_transicao(): void
    {
        $ato = $this->criarAto($this->criarSociedade());
        $user = User::factory()->create(['tipo' => 'empresa']);

        $evento = AtoEvento::registrar(
            $ato,
            $user,
            AtoEvento::EVENTO_TRANSICAO,
            AtoSocietario::STATUS_RASCUNHO,
            AtoSocietario::STATUS_EM_PREPARACAO,
            'Enviado para preparacao',
            ['motivo' => null]
        );

        $this->assertSame($ato->empresa_id, $evento->empresa_id);
        $this->assertSame($user->id, $evento->user_id);
        $this->assertSame('rascunho', $evento->de);
        $this->assertSame('em_preparacao', $evento->para);
        $this->assertSame(['motivo' => null], $evento->dados);
        $this->assertNotNull($evento->created_at);
        $this->assertCount(1, $ato->refresh()->eventos);
    }

    public function test_ato_evento_e_append_only(): void
    {
        $ato = $this->criarAto($this->criarSociedade());
        $evento = AtoEvento::registrar($ato, null, AtoEvento::EVENTO_CRIADO);

        try {
            $evento->update(['descricao' => 'corrigindo a historia']);
            $this->fail('Evento de ato societario nao deveria aceitar update.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        try {
            $evento->delete();
            $this->fail('Evento de ato societario nao deveria aceitar delete.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        $this->assertDatabaseHas('ato_eventos', [
            'id' => $evento->id,
            'tipo_evento' => AtoEvento::EVENTO_CRIADO,
        ]);
    }

    // ---------------------------------------------- participacoes e administracoes

    public function test_scopes_vigentes_e_historico_das_participacoes(): void
    {
        $sociedade = $this->criarSociedade();
        $socio = $this->criarParte($this->empresa, 'pf', 'Fulano', '111.111.111-11');
        $exSocio = $this->criarParte($this->empresa, 'pf', 'Beltrano', '222.222.222-22');

        ParticipacaoSocietaria::create([
            'empresa_id' => $this->empresa->id,
            'sociedade_id' => $sociedade->id,
            'socio_parte_id' => $socio->id,
            'percentual' => 100,
            'data_inicio' => '2026-01-01',
            'status' => ParticipacaoSocietaria::STATUS_VIGENTE,
        ]);

        ParticipacaoSocietaria::create([
            'empresa_id' => $this->empresa->id,
            'sociedade_id' => $sociedade->id,
            'socio_parte_id' => $exSocio->id,
            'percentual' => 40,
            'data_inicio' => '2025-01-01',
            'data_fim' => '2026-01-01',
            'status' => ParticipacaoSocietaria::STATUS_ENCERRADA,
        ]);

        $this->assertCount(1, $sociedade->participacoes()->vigentes()->get());
        $this->assertCount(1, $sociedade->participacoes()->historico()->get());
        $this->assertCount(2, $sociedade->participacoes);
        $this->assertCount(1, $socio->participacoes()->vigentes()->get());
    }

    public function test_scopes_vigentes_e_historico_das_administracoes(): void
    {
        $sociedade = $this->criarSociedade();
        $pessoa = $this->criarParte($this->empresa, 'pf', 'Administrador', '333.333.333-33');

        AdministracaoSocietaria::create([
            'empresa_id' => $this->empresa->id,
            'sociedade_id' => $sociedade->id,
            'pessoa_parte_id' => $pessoa->id,
            'cargo' => AdministracaoSocietaria::CARGO_ADMINISTRADOR,
            'data_inicio' => '2026-01-01',
            'status' => AdministracaoSocietaria::STATUS_VIGENTE,
        ]);

        AdministracaoSocietaria::create([
            'empresa_id' => $this->empresa->id,
            'sociedade_id' => $sociedade->id,
            'pessoa_parte_id' => $pessoa->id,
            'cargo' => AdministracaoSocietaria::CARGO_DIRETOR,
            'data_inicio' => '2024-01-01',
            'data_fim' => '2025-12-31',
            'status' => AdministracaoSocietaria::STATUS_ENCERRADA,
        ]);

        $this->assertCount(1, $sociedade->administracoes()->vigentes()->get());
        $this->assertCount(1, $sociedade->administracoes()->historico()->get());
        $this->assertCount(2, $pessoa->administracoes);
        $this->assertTrue($sociedade->administracoes()->vigentes()->first()->mandato_indeterminado);
    }

    // ----------------------------------------------------------------- versoes

    public function test_versao_vigente_da_sociedade(): void
    {
        $sociedade = $this->criarSociedade();
        $ato = $this->criarAto($sociedade);

        $this->assertNull($sociedade->versaoVigente());

        VersaoSocietaria::create([
            'empresa_id' => $this->empresa->id,
            'sociedade_id' => $sociedade->id,
            'numero' => 1,
            'ato_id' => $ato->id,
            'situacao' => VersaoSocietaria::SITUACAO_HISTORICA,
            'vigente_desde' => '2025-01-01',
            'vigente_ate' => '2026-01-01',
        ]);

        $vigente = VersaoSocietaria::create([
            'empresa_id' => $this->empresa->id,
            'sociedade_id' => $sociedade->id,
            'numero' => 2,
            'ato_id' => $ato->id,
            'situacao' => VersaoSocietaria::SITUACAO_VIGENTE,
            'vigente_desde' => '2026-01-01',
        ]);

        $this->assertCount(2, $sociedade->refresh()->versoes);
        $this->assertSame($vigente->id, $sociedade->versaoVigente()->id);
        $this->assertCount(1, $sociedade->atos);
    }

    // ---------------------------------------------------- documentos e alteracoes

    public function test_ato_documento_e_alteracao_pendurados_no_ato(): void
    {
        $ato = $this->criarAto($this->criarSociedade());

        $ato->documentos()->create([
            'empresa_id' => $ato->empresa_id,
            'papel' => \App\Models\Societario\AtoDocumento::PAPEL_REGISTRADO,
            'arquivo' => 'societario/atos/1/registrado.pdf',
            'nome_original' => 'registrado.pdf',
            'mime' => 'application/pdf',
            'tamanho' => 1024,
            'hash_sha256' => str_repeat('a', 64),
            'origem' => \App\Models\Societario\AtoDocumento::ORIGEM_UPLOAD,
        ]);

        $alteracao = $ato->alteracoes()->create([
            'empresa_id' => $ato->empresa_id,
            'tipo' => \App\Models\Societario\AlteracaoSocietaria::TIPO_CAPITAL,
            'dados_depois' => ['capital_social' => 200000.0],
        ]);

        $this->assertCount(1, $ato->refresh()->documentos);
        $this->assertSame(1, $ato->documentos->first()->versao);
        // O JSON do MySQL normaliza 200000.0 para 200000: comparar por valor,
        // nao por tipo -- o contrato e o numero, nao o float do PHP.
        $this->assertEqualsWithDelta(
            200000.0,
            $alteracao->refresh()->dados_depois['capital_social'],
            0.001
        );
        $this->assertSame('manual', $alteracao->origem);
    }

    // ------------------------------------------------------- plano e habilidades

    public function test_o_modulo_societario_e_vendavel(): void
    {
        $this->assertContains('societario', Plano::MODULOS_DISPONIVEIS);
    }

    /**
     * Criterio 20, segunda metade: os models societarios sao auditaveis.
     *
     * `AtoEvento` fica de fora de proposito (ruling da T1): ele JA e a trilha,
     * append-only, e auditar a auditoria seria gravar duas vezes o mesmo fato.
     * Sem este teste, remover o trait de um model passaria despercebido -- e a
     * perda so apareceria no dia em que alguem precisasse saber quem mexeu.
     */
    public function test_os_models_societarios_sao_auditaveis(): void
    {
        foreach ([
            Sociedade::class,
            ParticipacaoSocietaria::class,
            AdministracaoSocietaria::class,
            AtoSocietario::class,
            \App\Models\Societario\AtoDocumento::class,
            \App\Models\Societario\AlteracaoSocietaria::class,
            VersaoSocietaria::class,
        ] as $model) {
            $this->assertContains(
                \App\Traits\Auditable::class,
                class_uses_recursive($model),
                "{$model} precisa usar o trait Auditable.",
            );
        }

        $this->assertNotContains(
            \App\Traits\Auditable::class,
            class_uses_recursive(AtoEvento::class),
            'AtoEvento é a própria trilha: auditar a auditoria grava o mesmo fato duas vezes.',
        );
    }

    public function test_seeder_cria_as_sete_habilidades_do_societario(): void
    {
        (new HabilidadeSeeder())->run();

        foreach ([
            'societario.visualizar',
            'societario.cadastrar',
            'societario.editar',
            'societario.excluir',
            'societario.gerar_documentos',
            'societario.aprovar_minutas',
            'societario.validar_registros',
        ] as $habilidade) {
            $this->assertDatabaseHas('habilidades', ['nome' => $habilidade]);
        }
    }
}
