<?php

namespace Tests\Feature\Societario;

use App\Models\AiConfig;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Plano;
use App\Models\Societario\AtoDocumento;
use App\Models\Societario\AtoGeracaoIa;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ObrigacaoEvento;
use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\Societario\VersaoSocietaria;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tarefa 5 da fatia C: atas a partir da obrigação (C4, §17).
 *
 * O que muda em relação à T3 (`GeracaoIaTest`): aqui não há instrução livre
 * nem revisão intermediária -- a obrigação já sabe o tipo de documento (pelo
 * mapa do catálogo), a sociedade, os sócios, o capital e a administração,
 * então "gerar documentos" pede só os dados da deliberação e entrega o ato +
 * a minuta prontos, já vinculados à obrigação em `ato_id`.
 *
 * Cobre os critérios 13 ("gerar documentos" numa obrigação de aprovação de
 * contas pede só a deliberação e cria ato + minuta vinculados a ela) e 14
 * (concluir esse ato oferece concluir a obrigação, com trilha nos dois lados,
 * sem concluir a obrigação sozinho), mais os dois cuidados do dispatch: tipo
 * de obrigação sem documento correspondente devolve resposta clara, e campo
 * obrigatório da deliberação ausente nomeia o que falta.
 */
class GeracaoPorObrigacaoTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private const BASE = '/api/empresa/societario';

    // ------------------------------------------------------------- cenarios

    private function criarEmpresa(): Empresa
    {
        $this->seq++;

        return Empresa::forceCreate([
            'razao_social' => "Empresa {$this->seq}",
            'cnpj' => sprintf('%02d.345.678/0001-90', $this->seq),
            'email' => "empresa{$this->seq}@exemplo.test",
        ]);
    }

    private function habilitarIa(Empresa $empresa): void
    {
        AiConfig::forceCreate([
            'empresa_id' => null,
            'provider' => 'openai',
            'model' => 'gpt-4o',
            'api_key' => 'sk-teste',
            'ativo' => true,
            'max_tokens' => 4096,
            'temperature' => 0.2,
        ]);

        $plano = Plano::create([
            'nome' => 'Com IA e Societário',
            'valor' => 100,
            'duracao' => 30,
            'modulos' => ['societario', 'ia'],
            'creditos_ia_mensais' => 1000,
        ]);

        DB::table('assinaturas')->insert([
            'plano_id' => $plano->id,
            'empresa_id' => $empresa->id,
            'data_inicio' => now()->subMonth()->toDateString(),
            'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true,
            'valor_plano' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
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

    private function cabecalho(Empresa $empresa): array
    {
        return ['X-Empresa-Id' => (string) $empresa->id];
    }

    private function criarSociedade(Empresa $empresa, string $nome = 'Alfa Ltda'): Sociedade
    {
        $this->seq++;
        $parte = \App\Models\Parte::forceCreate([
            'empresa_id' => $empresa->id,
            'tipo' => 'pj',
            'documento' => sprintf('112223330001%02d', $this->seq),
            'razao_social' => $nome,
            'nome_fantasia' => 'Alfa',
        ]);

        return Sociedade::create([
            'empresa_id' => $empresa->id,
            'parte_id' => $parte->id,
            'tipo_societario' => Sociedade::TIPO_LTDA,
            'capital_social' => 100000.00,
            'capital_integralizado' => 100000.00,
            'quantidade_quotas' => 100000,
            'valor_nominal' => 1.00,
            'objeto_social' => 'Comércio de peças.',
        ]);
    }

    private function ato(Sociedade $s, array $extra = []): AtoSocietario
    {
        $ato = AtoSocietario::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO,
            'titulo' => 'Constituição',
            'data_registro' => '2024-03-10',
            ...$extra,
        ]);

        $ato->forceFill(['status' => $extra['status'] ?? AtoSocietario::STATUS_CONCLUIDO])->save();

        return $ato->refresh();
    }

    private function versao(Sociedade $s, int $numero, AtoSocietario $ato): VersaoSocietaria
    {
        return VersaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'numero' => $numero,
            'ato_id' => $ato->id,
            'situacao' => VersaoSocietaria::SITUACAO_VIGENTE,
            'vigente_desde' => '2024-03-10',
            'validada_em' => '2024-03-11 09:00:00',
        ]);
    }

    /** Sociedade com versão vigente -- sem contrato extraível, so o retrato estruturado. */
    private function sociedadeComVersaoVigente(Empresa $empresa): Sociedade
    {
        $s = $this->criarSociedade($empresa);
        $ato = $this->ato($s);
        $this->versao($s, 1, $ato);

        return $s;
    }

    private function criarObrigacao(Sociedade $s, array $extra = []): ObrigacaoSocietaria
    {
        return ObrigacaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'tipo' => ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS,
            'titulo' => 'Aprovação de contas 2026',
            'data_limite' => '2027-04-30',
            ...$extra,
        ]);
    }

    private function fakeJson(array $conteudo): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => json_encode($conteudo)]]],
            'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 700],
            'model' => 'gpt-4o',
        ])]);
    }

    private function respostaAprovacaoContasValida(): array
    {
        return [
            'alteracoes' => [],
            'minuta_html' => '<p>ATA DE REUNIÃO DE SÓCIOS - APROVAÇÃO DE CONTAS DO EXERCÍCIO DE 2026.</p>'
                . '<p>As contas foram aprovadas sem ressalvas.</p>',
            'pendencias' => [],
        ];
    }

    /** Os dados de deliberação que `aprovacao_contas` exige no catálogo. */
    private function deliberacaoCompleta(array $sobrescrever = []): array
    {
        return [
            'exercicio_social' => '2026',
            'data_deliberacao' => '2027-03-15',
            'resultado_exercicio' => '250000.00',
            'resultado_votacao' => 'aprovadas',
            'destinacao_resultado' => 'Distribuição integral aos sócios, na proporção de suas quotas.',
            ...$sobrescrever,
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    // ------------------------------------------------------ criterio 13

    public function test_gerar_documentos_pede_so_a_deliberacao_e_cria_ato_mais_minuta_vinculados_a_obrigacao(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        $obrigacao = $this->criarObrigacao($sociedade);
        $usuario = $this->owner($empresa);
        Sanctum::actingAs($usuario);

        $this->fakeJson($this->respostaAprovacaoContasValida());

        $resposta = $this->postJson(self::BASE . "/obrigacoes/{$obrigacao->id}/gerar-documentos", [
            'deliberacao' => $this->deliberacaoCompleta(),
        ], $this->cabecalho($empresa));

        $resposta->assertStatus(201)->assertJsonPath('tipo_documento', 'aprovacao_contas');

        $atoId = $resposta->json('ato_id');
        $this->assertNotNull($atoId);

        $ato = AtoSocietario::findOrFail($atoId);
        $this->assertSame(AtoSocietario::STATUS_RASCUNHO, $ato->status);
        $this->assertSame(AtoSocietario::TIPO_APROVACAO_CONTAS, $ato->tipo_ato);
        $this->assertSame($sociedade->versaoVigente()->id, $ato->versao_base_id);

        $minuta = AtoDocumento::where('ato_id', $ato->id)->doPapel(AtoDocumento::PAPEL_MINUTA)->first();
        $this->assertNotNull($minuta);
        $this->assertSame(AtoDocumento::ORIGEM_IA, $minuta->origem);

        // O ato nasce vinculado -- a obrigacao aponta para ele em `ato_id`,
        // mesmo ainda em rascunho e antes de qualquer conclusao.
        $obrigacao->refresh();
        $this->assertSame($ato->id, $obrigacao->ato_id);
        $this->assertSame(ObrigacaoSocietaria::STATUS_PENDENTE, $obrigacao->status);

        $evento = $obrigacao->eventos()->where('tipo_evento', ObrigacaoEvento::EVENTO_ATO_VINCULADO)->first();
        $this->assertNotNull($evento);
        $this->assertSame($usuario->id, $evento->user_id);

        $geracao = AtoGeracaoIa::findOrFail($resposta->json('geracao_id'));
        $this->assertSame(AtoGeracaoIa::STATUS_APROVADA, $geracao->status);
        $this->assertSame('aprovacao_contas', $geracao->tipo_documento);
        $this->assertSame($ato->id, $geracao->ato_id);
        $this->assertNotNull($geracao->ia_consumo_id);
    }

    public function test_documentos_disponiveis_devolve_o_tipo_e_os_campos_exigidos_sem_gerar_nada(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        $obrigacao = $this->criarObrigacao($sociedade);
        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->getJson(self::BASE . "/obrigacoes/{$obrigacao->id}/documentos-disponiveis", $this->cabecalho($empresa));

        $resposta->assertStatus(200)
            ->assertJsonPath('disponivel', true)
            ->assertJsonPath('tipo_documento', 'aprovacao_contas');

        $campos = collect($resposta->json('campos_deliberacao'));
        $resultadoVotacao = $campos->firstWhere('nome', 'resultado_votacao');
        $this->assertNotNull($resultadoVotacao);
        $this->assertTrue($resultadoVotacao['obrigatorio']);

        $this->assertSame(0, AtoGeracaoIa::count());
        $this->assertNull($obrigacao->fresh()->ato_id);

        // Com versão vigente, nada impede: o front pode abrir o formulário.
        $resposta->assertJsonPath('exige_versao_vigente', true)
            ->assertJsonPath('tem_versao_vigente', true)
            ->assertJsonPath('impedimento', null);
    }

    /**
     * A exigência de versão vigente é herdada de `propor()` e não muda -- o
     * que muda é QUANDO o usuário fica sabendo. Sem este aviso, o cliente novo
     * preenche a deliberação inteira para receber `sem_versao_vigente` no fim.
     */
    public function test_documentos_disponiveis_avisa_antes_quando_falta_versao_vigente(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        // Sociedade sem NENHUM ato validado: e o cliente recem-cadastrado.
        $sociedade = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($sociedade);
        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->getJson(
            self::BASE . "/obrigacoes/{$obrigacao->id}/documentos-disponiveis",
            $this->cabecalho($empresa),
        );

        $resposta->assertStatus(200)
            // O documento existe no catálogo -- o que falta é a base.
            ->assertJsonPath('disponivel', true)
            ->assertJsonPath('tipo_documento', 'aprovacao_contas')
            ->assertJsonPath('exige_versao_vigente', true)
            ->assertJsonPath('tem_versao_vigente', false)
            ->assertJsonPath('impedimento.codigo', 'sem_versao_vigente');

        // O mesmo código que a geração devolveria depois do formulário --
        // dito antes, sem gastar chamada de IA nenhuma.
        $this->assertStringContainsString(
            'versão societária vigente',
            (string) $resposta->json('impedimento.message'),
        );
        $this->assertSame(0, AtoGeracaoIa::count());
    }

    // ------------------------------- guarda contra alteracao estrutural (I3)

    /**
     * O caso que ninguém exercitava: este caminho aprova sem parada para
     * revisão, e `renovacao_mandato -> nomeacao_destituicao` tem `prompt_base`
     * mandando reescrever a cláusula da administração -- então a IA PODE
     * devolver `alteracoes`. A guarda é explícita: elas são descartadas (não
     * viram `AlteracaoSocietaria`), ficam registradas na geração e num evento
     * do ato, e a resposta avisa quem gerou. Nada da posição societária muda.
     */
    public function test_alteracao_estrutural_devolvida_pela_ia_na_obrigacao_e_descartada_com_registro(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);

        $this->seq++;
        $administrador = \App\Models\Parte::forceCreate([
            'empresa_id' => $empresa->id,
            'tipo' => 'pf',
            'documento' => sprintf('%011d', 40000000000 + $this->seq),
            'razao_social' => 'Administrador Um',
        ]);

        $obrigacao = $this->criarObrigacao($sociedade, [
            'tipo' => ObrigacaoSocietaria::TIPO_RENOVACAO_MANDATO,
            'titulo' => 'Renovação de mandato 2026',
        ]);
        Sanctum::actingAs($this->owner($empresa));

        $this->fakeJson([
            // Uma alteração estruturada VÁLIDA (passa por `AlteracaoRequest`):
            // o ponto do teste é que ela não é escrita, não que é rejeitada
            // por formato.
            'alteracoes' => [
                [
                    'tipo' => 'administracao',
                    'dados_depois' => [
                        'administracoes' => [
                            [
                                'pessoa_parte_id' => $administrador->id,
                                'cargo' => 'administrador',
                                'data_nomeacao' => '2027-03-15',
                                'mandato_indeterminado' => false,
                                'data_fim' => '2029-03-15',
                            ],
                        ],
                    ],
                ],
            ],
            'minuta_html' => '<p>ATA - RENOVAÇÃO DO MANDATO DO ADMINISTRADOR.</p>',
            'pendencias' => [],
        ]);

        $resposta = $this->postJson(self::BASE . "/obrigacoes/{$obrigacao->id}/gerar-documentos", [
            'deliberacao' => ['data_deliberacao' => '2027-03-15', 'operacao' => 'nomeacao'],
        ], $this->cabecalho($empresa));

        $resposta->assertStatus(201)
            ->assertJsonPath('tipo_documento', 'nomeacao_destituicao')
            ->assertJsonPath('alteracoes_ignoradas', ['administracao']);

        $ato = AtoSocietario::findOrFail($resposta->json('ato_id'));

        // A guarda: nenhuma `AlteracaoSocietaria` nasceu neste caminho.
        $this->assertSame(0, \App\Models\Societario\AlteracaoSocietaria::where('ato_id', $ato->id)->count());

        // E a posição societária continua exatamente onde estava.
        $this->assertSame(
            0,
            \App\Models\Societario\AdministracaoSocietaria::where('sociedade_id', $sociedade->id)->count(),
        );

        // O que a IA propôs não some: fica na geração (auditoria) e nomeado
        // num evento do ato, para quem revisar saber o que foi descartado.
        $geracao = AtoGeracaoIa::findOrFail($resposta->json('geracao_id'));
        $this->assertCount(1, $geracao->alteracoes);
        $this->assertSame('administracao', $geracao->alteracoes[0]['tipo']);

        $evento = $ato->eventos()
            ->where('tipo_evento', \App\Models\Societario\AtoEvento::EVENTO_COMENTARIO)
            ->get()
            ->first(fn ($e) => isset($e->dados['alteracoes_descartadas']));

        $this->assertNotNull($evento, 'o descarte precisa deixar rastro no ato');
        $this->assertSame(['administracao'], $evento->dados['alteracoes_descartadas']);
        $this->assertStringContainsString('NÃO foram registradas', (string) $evento->descricao);

        // A minuta continua sendo entregue -- descartar a alteração não
        // cancela o documento.
        $this->assertNotNull(
            AtoDocumento::where('ato_id', $ato->id)->doPapel(AtoDocumento::PAPEL_MINUTA)->first(),
        );
    }

    /** Sem alteração nenhuma (o caso comum), o campo vem vazio -- nada a avisar. */
    public function test_sem_alteracao_estrutural_a_resposta_traz_a_lista_de_ignoradas_vazia(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        $obrigacao = $this->criarObrigacao($sociedade);
        Sanctum::actingAs($this->owner($empresa));

        $this->fakeJson($this->respostaAprovacaoContasValida());

        $this->postJson(self::BASE . "/obrigacoes/{$obrigacao->id}/gerar-documentos", [
            'deliberacao' => $this->deliberacaoCompleta(),
        ], $this->cabecalho($empresa))
            ->assertStatus(201)
            ->assertJsonPath('alteracoes_ignoradas', []);
    }

    // ------------------------------------------------------ tipo sem documento

    public function test_obrigacao_de_tipo_sem_documento_correspondente_devolve_resposta_clara(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        $obrigacao = $this->criarObrigacao($sociedade, [
            'tipo' => ObrigacaoSocietaria::TIPO_REUNIAO_CONSELHO,
            'titulo' => 'Reunião de conselho',
        ]);
        Sanctum::actingAs($this->owner($empresa));

        $disponiveis = $this->getJson(self::BASE . "/obrigacoes/{$obrigacao->id}/documentos-disponiveis", $this->cabecalho($empresa));
        $disponiveis->assertStatus(200)
            ->assertJsonPath('disponivel', false)
            ->assertJsonPath('tipo_documento', null);
        $this->assertNotEmpty($disponiveis->json('message'));

        // Nenhum `Http::fake` registrado -- se o codigo tentasse chamar a IA
        // antes de checar o tipo, esta chamada estouraria por falta de fake.
        $gerar = $this->postJson(self::BASE . "/obrigacoes/{$obrigacao->id}/gerar-documentos", [
            'deliberacao' => [],
        ], $this->cabecalho($empresa));

        $gerar->assertStatus(422)->assertJsonPath('codigo', 'tipo_obrigacao_sem_documento');
        $this->assertStringContainsString(ObrigacaoSocietaria::TIPO_REUNIAO_CONSELHO, $gerar->json('message'));
        $this->assertSame(0, AtoGeracaoIa::count());
        $this->assertNull($obrigacao->fresh()->ato_id);
    }

    // ------------------------------------------------------ deliberacao incompleta

    public function test_campos_obrigatorios_da_deliberacao_ausentes_devolvem_422_nomeando_os_campos(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        $obrigacao = $this->criarObrigacao($sociedade);
        Sanctum::actingAs($this->owner($empresa));

        // So "exercicio_social" e "data_deliberacao" vieram -- faltam
        // "resultado_exercicio", "resultado_votacao" e "destinacao_resultado".
        $resposta = $this->postJson(self::BASE . "/obrigacoes/{$obrigacao->id}/gerar-documentos", [
            'deliberacao' => [
                'exercicio_social' => '2026',
                'data_deliberacao' => '2027-03-15',
            ],
        ], $this->cabecalho($empresa));

        $resposta->assertStatus(422)->assertJsonPath('codigo', 'deliberacao_incompleta');

        $faltando = $resposta->json('campos_faltando');
        $this->assertIsArray($faltando);
        sort($faltando);
        $this->assertSame(['destinacao_resultado', 'resultado_exercicio', 'resultado_votacao'], $faltando);

        $mensagem = $resposta->json('message');
        $this->assertStringContainsString('Resultado da votação', $mensagem);
        $this->assertStringContainsString('Destinação do resultado', $mensagem);

        $this->assertSame(0, AtoGeracaoIa::count());
        $this->assertNull($obrigacao->fresh()->ato_id);
    }

    /**
     * A mesma regra que C1 usa (`GeracaoIaRequest::regrasDeliberacao()`),
     * reaproveitada aqui -- um valor fora do enum de `selecao` não pode
     * seguir para o prompt da IA só porque "presença" já passou.
     */
    public function test_valor_fora_do_enum_da_selecao_devolve_422_deliberacao_invalida(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        $obrigacao = $this->criarObrigacao($sociedade);
        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->postJson(self::BASE . "/obrigacoes/{$obrigacao->id}/gerar-documentos", [
            'deliberacao' => $this->deliberacaoCompleta(['resultado_votacao' => 'aprovadas_por_aclamacao']),
        ], $this->cabecalho($empresa));

        $resposta->assertStatus(422)->assertJsonPath('codigo', 'deliberacao_invalida');

        $invalidos = $resposta->json('campos_invalidos');
        $this->assertSame(['resultado_votacao'], $invalidos);

        $mensagem = $resposta->json('message');
        $this->assertStringContainsString('Resultado da votação', $mensagem);
        $this->assertStringContainsString('aprovadas', $mensagem); // uma das opcoes validas, citada no "esperado"

        $this->assertSame(0, AtoGeracaoIa::count());
        $this->assertNull($obrigacao->fresh()->ato_id);
    }

    /** Mesma regra do C1: campo `moeda`/`numero` que recebe texto não passa. */
    public function test_campo_numerico_recebendo_texto_devolve_422_deliberacao_invalida(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        $obrigacao = $this->criarObrigacao($sociedade);
        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->postJson(self::BASE . "/obrigacoes/{$obrigacao->id}/gerar-documentos", [
            'deliberacao' => $this->deliberacaoCompleta(['resultado_exercicio' => 'lucro bom']),
        ], $this->cabecalho($empresa));

        $resposta->assertStatus(422)->assertJsonPath('codigo', 'deliberacao_invalida');

        $invalidos = $resposta->json('campos_invalidos');
        $this->assertSame(['resultado_exercicio'], $invalidos);

        $mensagem = $resposta->json('message');
        $this->assertStringContainsString('Resultado do exercício', $mensagem);
        $this->assertStringContainsString('número', $mensagem);

        $this->assertSame(0, AtoGeracaoIa::count());
        $this->assertNull($obrigacao->fresh()->ato_id);
    }

    // ------------------------------------------------------ gate

    public function test_sem_a_habilidade_gerar_documentos_a_rota_devolve_403(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        $obrigacao = $this->criarObrigacao($sociedade);
        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar']));

        $resposta = $this->postJson(self::BASE . "/obrigacoes/{$obrigacao->id}/gerar-documentos", [
            'deliberacao' => $this->deliberacaoCompleta(),
        ], $this->cabecalho($empresa));

        $resposta->assertStatus(403)->assertJsonPath('habilidade', 'societario.gerar_documentos');
        $this->assertSame(0, AtoGeracaoIa::count());
    }

    public function test_obrigacao_encerrada_recusa_gerar_documentos(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        $usuario = $this->owner($empresa);
        $obrigacao = $this->criarObrigacao($sociedade);
        $obrigacao->forceFill([
            'status' => ObrigacaoSocietaria::STATUS_CANCELADA,
            'cancelada_em' => now(),
            'cancelada_por' => $usuario->id,
            'motivo_cancelamento' => 'Não se aplica mais.',
        ])->save();
        Sanctum::actingAs($usuario);

        $resposta = $this->postJson(self::BASE . "/obrigacoes/{$obrigacao->id}/gerar-documentos", [
            'deliberacao' => $this->deliberacaoCompleta(),
        ], $this->cabecalho($empresa));

        $resposta->assertStatus(422)->assertJsonPath('codigo', 'obrigacao_encerrada');
        $this->assertSame(0, AtoGeracaoIa::count());
    }

    // ------------------------------------------------------ criterio 14

    /** Leva o ato gerado ate `registrado`, sem passar pelo workflow -- mesmo atalho de ConferenciaTest/GeracaoIaTest. */
    private function levarAtoAteRegistrado(AtoSocietario $ato): AtoSocietario
    {
        $caminho = "societario/{$ato->sociedade_id}/{$ato->id}/registrado_v1.pdf";
        Storage::disk('public')->put($caminho, 'conteudo qualquer');

        AtoDocumento::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'papel' => AtoDocumento::PAPEL_REGISTRADO,
            'arquivo' => $caminho,
            'nome_original' => 'registrado.pdf',
            'mime' => 'application/pdf',
            'tamanho' => Storage::disk('public')->size($caminho),
            'versao' => 1,
        ]);

        $ato->forceFill([
            'status' => AtoSocietario::STATUS_REGISTRADO,
            'data_registro' => now()->subDay()->toDateString(),
        ])->save();

        return $ato->refresh();
    }

    public function test_concluir_o_ato_oferece_concluir_a_obrigacao_com_trilha_nos_dois_lados_sem_conclui_la_sozinho(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        $obrigacao = $this->criarObrigacao($sociedade);
        $usuario = $this->owner($empresa);
        Sanctum::actingAs($usuario);

        $this->fakeJson($this->respostaAprovacaoContasValida());
        $gerar = $this->postJson(self::BASE . "/obrigacoes/{$obrigacao->id}/gerar-documentos", [
            'deliberacao' => $this->deliberacaoCompleta(),
        ], $this->cabecalho($empresa))->assertStatus(201);

        $ato = $this->levarAtoAteRegistrado(AtoSocietario::findOrFail($gerar->json('ato_id')));

        $validar = $this->postJson(self::BASE . "/atos/{$ato->id}/validar", [], $this->cabecalho($empresa));

        $validar->assertStatus(200)
            ->assertJsonPath('obrigacao_vinculada.id', $obrigacao->id)
            ->assertJsonPath('obrigacao_vinculada.pode_concluir', true)
            ->assertJsonPath('obrigacao_vinculada.status', ObrigacaoSocietaria::STATUS_PENDENTE);

        // O ato concluiu (trilha do lado dele, ja coberta por AtoTest); do
        // lado da obrigacao, o evento novo registra que o ato vinculado
        // concluiu -- mas a obrigacao continua ABERTA, porque so um humano
        // conclui ela (criterio 14).
        $obrigacao->refresh();
        $this->assertSame(ObrigacaoSocietaria::STATUS_PENDENTE, $obrigacao->status);
        $this->assertNull($obrigacao->concluida_em);

        $evento = $obrigacao->eventos()->where('tipo_evento', ObrigacaoEvento::EVENTO_ATO_CONCLUIDO)->first();
        $this->assertNotNull($evento);
        $this->assertSame($usuario->id, $evento->user_id);

        // A conclusao continua sendo um passo explicito -- e funciona, porque
        // o ato ja esta vinculado.
        $concluir = $this->postJson(self::BASE . "/obrigacoes/{$obrigacao->id}/concluir", [], $this->cabecalho($empresa));
        $concluir->assertStatus(200)->assertJsonPath('obrigacao.status', ObrigacaoSocietaria::STATUS_CONCLUIDA);
    }

    public function test_validar_sem_obrigacao_vinculada_devolve_obrigacao_vinculada_nula(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $ato = $this->levarAtoAteRegistrado(AtoSocietario::create([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $sociedade->id,
            'tipo_ato' => AtoSocietario::TIPO_ALTERACAO_CONTRATUAL,
            'titulo' => 'Alteração avulsa',
            'versao_base_id' => $sociedade->versaoVigente()->id,
        ]));

        $validar = $this->postJson(self::BASE . "/atos/{$ato->id}/validar", [], $this->cabecalho($empresa));

        $validar->assertStatus(200)->assertJsonPath('obrigacao_vinculada', null);
    }

    public function test_validar_com_obrigacao_ja_encerrada_nao_reoferece_concluir(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        $obrigacao = $this->criarObrigacao($sociedade);
        $usuario = $this->owner($empresa);
        Sanctum::actingAs($usuario);

        $this->fakeJson($this->respostaAprovacaoContasValida());
        $gerar = $this->postJson(self::BASE . "/obrigacoes/{$obrigacao->id}/gerar-documentos", [
            'deliberacao' => $this->deliberacaoCompleta(),
        ], $this->cabecalho($empresa))->assertStatus(201);

        $ato = $this->levarAtoAteRegistrado(AtoSocietario::findOrFail($gerar->json('ato_id')));

        // A obrigacao ja foi cancelada por outro motivo, antes do ato concluir.
        $obrigacao->forceFill([
            'status' => ObrigacaoSocietaria::STATUS_CANCELADA,
            'cancelada_em' => now(),
            'cancelada_por' => $usuario->id,
            'motivo_cancelamento' => 'Substituída por outra obrigação.',
        ])->save();

        $validar = $this->postJson(self::BASE . "/atos/{$ato->id}/validar", [], $this->cabecalho($empresa));

        $validar->assertStatus(200)
            ->assertJsonPath('obrigacao_vinculada.pode_concluir', false)
            ->assertJsonPath('obrigacao_vinculada.status', ObrigacaoSocietaria::STATUS_CANCELADA);

        $this->assertSame(
            0,
            $obrigacao->eventos()->where('tipo_evento', ObrigacaoEvento::EVENTO_ATO_CONCLUIDO)->count()
        );
    }
}
