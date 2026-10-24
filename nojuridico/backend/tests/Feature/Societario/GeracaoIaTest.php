<?php

namespace Tests\Feature\Societario;

use App\Models\AiConfig;
use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\IaConsumo;
use App\Models\Parte;
use App\Models\Plano;
use App\Models\Societario\AlteracaoSocietaria;
use App\Models\Societario\AtoDocumento;
use App\Models\Societario\AtoGeracaoIa;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ParticipacaoSocietaria;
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
 * Tarefa 3 da fatia C: a geração de alteração/ata contratual com IA (C1, §22).
 *
 * O princípio que estes testes protegem, em uma frase: nada que a IA produz
 * altera a posição societária. `propor()` só grava uma PROPOSTA em
 * `ato_geracoes_ia` -- válida ou inválida --; só `aprovar()`, pelo mesmo
 * caminho de `AlteracaoRequest` do cadastro manual, cria o ato e as
 * `AlteracaoSocietaria` com `origem = ia`.
 *
 * Cobre os critérios 4 (sem versão vigente recusa e explica), 5 (endereço
 * produz `alteracoes` do tipo certo), 6 (regenerar preserva a anterior), 7
 * (aprovar cria ato + alterações `origem=ia` + minuta vinculada), 8 (mesma
 * porta do `AlteracaoRequest` -- proposta inválida não vira registro), 9
 * (instrução, modelo, versão-base e `ia_consumo_id` gravados), 16 (nenhuma
 * ação de IA muda posição societária) e as três garantias do §22 (JSON
 * estrito, não inventar, propor-não-decidir) -- com destaque para o caso do
 * JSON quebrado, o mais comum na prática real de LLM.
 */
class GeracaoIaTest extends TestCase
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

    private function criarParte(Empresa $empresa, string $nome, string $tipo = 'pf', array $extra = []): Parte
    {
        $this->seq++;

        return Parte::forceCreate([
            'empresa_id' => $empresa->id,
            'tipo' => $tipo,
            'documento' => sprintf('%011d', 20000000000 + $this->seq),
            'razao_social' => $nome,
            ...$extra,
        ]);
    }

    private function criarSociedade(Empresa $empresa, string $nome = 'Alfa Ltda'): Sociedade
    {
        $parte = $this->criarParte($empresa, $nome, 'pj', [
            'documento' => '11222333000181',
            'nome_fantasia' => 'Alfa',
            'cep' => '01310-100',
            'logradouro' => 'Avenida Paulista',
            'numero' => '1000',
            'bairro' => 'Bela Vista',
            'cidade' => 'São Paulo',
            'uf' => 'SP',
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
            'tipo_ato' => AtoSocietario::TIPO_ALTERACAO_CONTRATUAL,
            'titulo' => 'Alteração contratual',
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

    /** Sociedade com versão vigente e o contrato vigente extraível localmente (docx). */
    private function sociedadeComVersaoVigente(Empresa $empresa): Sociedade
    {
        $s = $this->criarSociedade($empresa);
        $ato = $this->ato($s);
        $this->versao($s, 1, $ato);

        $caminho = "societario/{$s->id}/{$ato->id}/registrado_v1.docx";
        Storage::disk('public')->put($caminho, $this->bytesDeDocx([
            'CLÁUSULA PRIMEIRA - Da razão social e sede.',
            'CLÁUSULA SEGUNDA - Do objeto social.',
            'CLÁUSULA TERCEIRA - Do capital social.',
        ]));

        AtoDocumento::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'papel' => AtoDocumento::PAPEL_REGISTRADO,
            'arquivo' => $caminho,
            'nome_original' => 'registrado.docx',
            'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'tamanho' => Storage::disk('public')->size($caminho),
            'versao' => 1,
        ]);

        return $s;
    }

    /**
     * A mesma sociedade, mas com o contrato vigente num PDF SEM camada de
     * texto (uma digitalização) -- o caso em que `propor()` cai no fallback
     * de mandar o arquivo à IA.
     */
    private function sociedadeComContratoSemTextoExtraivel(Empresa $empresa): Sociedade
    {
        $s = $this->criarSociedade($empresa);
        $ato = $this->ato($s);
        $this->versao($s, 1, $ato);

        $caminho = "societario/{$s->id}/{$ato->id}/registrado_v1.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());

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

        return $s;
    }

    /** Um PDF de verdade sem NENHUM operador de texto -- so uma imagem, como um documento escaneado. */
    private function bytesDePdfSemCamadaDeTexto(): string
    {
        $imagem = tempnam(sys_get_temp_dir(), 'ger_img') . '.png';
        $gd = imagecreatetruecolor(100, 60);
        imagefill($gd, 0, 0, (int) imagecolorallocate($gd, 210, 210, 210));
        imagepng($gd, $imagem);

        $pdf = new \FPDF();
        $pdf->AddPage();
        $pdf->Image($imagem, 10, 10, 80, 40);
        $bytes = $pdf->Output('S');

        @unlink($imagem);

        return $bytes;
    }

    private function bytesDeDocx(array $paragrafos): string
    {
        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $secao = $phpWord->addSection();
        foreach ($paragrafos as $texto) {
            $secao->addText($texto);
        }

        $arquivo = sys_get_temp_dir() . '/' . uniqid('ger_', true) . '.docx';
        \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007')->save($arquivo);
        $bytes = file_get_contents($arquivo);
        @unlink($arquivo);

        return $bytes;
    }

    private function fakeJson(array $conteudo): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => json_encode($conteudo)]]],
            'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 700],
            'model' => 'gpt-4o',
        ])]);
    }

    private function fakeTextoCru(string $texto): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => $texto]]],
            'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 100],
            'model' => 'gpt-4o',
        ])]);
    }

    /**
     * A resposta cortada no teto de tokens: texto incompleto E
     * `finish_reason = "length"`, como a OpenAI devolve.
     */
    private function fakeTruncado(string $textoCortado): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => $textoCortado], 'finish_reason' => 'length']],
            'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 256],
            'model' => 'gpt-4o',
        ])]);
    }

    private function respostaEnderecoValida(): array
    {
        return [
            'alteracoes' => [
                [
                    'tipo' => 'endereco',
                    'dados_depois' => [
                        'logradouro' => 'Rua Nova das Palmeiras',
                        'numero' => '500',
                        'bairro' => 'Jardins',
                        'cidade' => 'São Paulo',
                        'uf' => 'SP',
                    ],
                ],
            ],
            'minuta_html' => '<p>CLÁUSULA PRIMEIRA - Da sede: a sociedade passa a ter sede na Rua Nova das Palmeiras, 500.</p>'
                . '<p>CLÁUSULA SEGUNDA - Do objeto social: permanece inalterada.</p>'
                . '<p>CLÁUSULA TERCEIRA - Do capital social: permanece inalterada.</p>',
            'pendencias' => [],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    // ------------------------------------------------------ criterio 4

    public function test_sociedade_sem_versao_vigente_recusa_gerar_e_explica_o_motivo(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->criarSociedade($empresa); // sem ato, sem versao
        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'Mude o endereço da sede.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa));

        $resposta->assertStatus(422)
            ->assertJsonPath('codigo', 'sem_versao_vigente');

        $this->assertStringContainsString('vigente', $resposta->json('message'));
        $this->assertSame(0, AtoGeracaoIa::count());
    }

    // ------------------------------------------------------ criterio 5

    public function test_instrucao_de_endereco_produz_alteracao_do_tipo_certo_e_preserva_as_demais_clausulas(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $this->fakeJson($this->respostaEnderecoValida());

        $resposta = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'A sede mudou para a Rua Nova das Palmeiras, 500, Jardins, São Paulo/SP.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa));

        $resposta->assertStatus(201)
            ->assertJsonPath('geracao.status', AtoGeracaoIa::STATUS_VALIDA)
            ->assertJsonPath('geracao.base_documental', AtoGeracaoIa::BASE_TEXTO_EXTRAIDO)
            ->assertJsonPath('geracao.alteracoes.0.tipo', AlteracaoSocietaria::TIPO_ENDERECO)
            ->assertJsonPath('geracao.alteracoes.0.dados_depois.logradouro', 'Rua Nova das Palmeiras');

        $minuta = $resposta->json('geracao.minuta_html');
        $this->assertStringContainsString('CLÁUSULA SEGUNDA', $minuta);
        $this->assertStringContainsString('CLÁUSULA TERCEIRA', $minuta);

        $geracao = AtoGeracaoIa::first();
        $this->assertSame($sociedade->versaoVigente()->id, $geracao->versao_base_id);
    }

    // ------------------------------------------------------ criterio 9

    public function test_geracao_grava_instrucao_modelo_versao_base_e_consumo_de_ia(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        $user = $this->owner($empresa);
        Sanctum::actingAs($user);

        $this->fakeJson($this->respostaEnderecoValida());

        $instrucao = 'A sede mudou para a Rua Nova das Palmeiras, 500.';
        $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => $instrucao,
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa))->assertStatus(201);

        $geracao = AtoGeracaoIa::first();

        $this->assertSame($instrucao, $geracao->instrucao);
        $this->assertSame('gpt-4o', $geracao->modelo);
        $this->assertSame($sociedade->versaoVigente()->id, $geracao->versao_base_id);
        $this->assertNotNull($geracao->ia_consumo_id);

        $consumo = IaConsumo::find($geracao->ia_consumo_id);
        $this->assertNotNull($consumo);
        $this->assertSame($empresa->id, $consumo->empresa_id);
        $this->assertSame($user->id, $consumo->user_id);
        $this->assertSame('societario_gerar_alteracao', $consumo->acao);
        $this->assertSame(300, $consumo->tokens_entrada);
        $this->assertSame(700, $consumo->tokens_saida);
        $this->assertSame(5, $consumo->creditos);
    }

    /**
     * `IaExecutor` devolve o id do `IaConsumo` na propria `RespostaIA`
     * (`RespostaIA::$consumoId`, preenchido em `IaExecutor::executar()` logo
     * depois de `IaCreditoService::registrar()`) -- e `propor()` usa esse
     * valor direto, sem reconsultar "o `IaConsumo` mais novo desta empresa e
     * ação". A reconsulta antiga (por `empresa_id` + `acao` + maior `id`)
     * quebrava sob duas chamadas concorrentes: cada uma podia terminar com o
     * `IaConsumo` da OUTRA, porque "o mais novo" no banco não é
     * necessariamente "o meu". Este teste planta um `IaConsumo` alheio (da
     * mesma empresa e mesma ação, com tokens que não pertencem a nenhuma das
     * duas gerações) bem no meio das duas chamadas e prova que nenhuma das
     * duas se confunde com ele -- o id vem direto do retorno de
     * `IaCreditoService::registrar()`, nunca de uma posição na tabela.
     */
    public function test_ia_consumo_id_nao_se_confunde_entre_geracoes_concorrentes(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        Sanctum::actingAs($this->owner($empresa));

        Http::fakeSequence('*/chat/completions')
            ->push([
                'choices' => [['message' => ['content' => json_encode($this->respostaEnderecoValida())]]],
                'usage' => ['prompt_tokens' => 111, 'completion_tokens' => 222],
                'model' => 'gpt-4o',
            ])
            ->push([
                'choices' => [['message' => ['content' => json_encode($this->respostaEnderecoValida())]]],
                'usage' => ['prompt_tokens' => 333, 'completion_tokens' => 444],
                'model' => 'gpt-4o',
            ]);

        $r1 = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'Primeira geração.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa))->assertStatus(201);

        $g1 = AtoGeracaoIa::find($r1->json('geracao.id'));

        // O consumo "alheio" -- o que uma OUTRA requisicao concorrente da
        // mesma empresa e mesma acao teria deixado gravado entre as duas
        // chamadas desta.
        $alheio = IaConsumo::create([
            'empresa_id' => $empresa->id,
            'user_id' => null,
            'acao' => 'societario_gerar_alteracao',
            'tokens_entrada' => 999,
            'tokens_saida' => 999,
            'creditos' => 5,
            'origem_credito' => 'cota',
            'modelo' => 'gpt-4o',
            'custo_centavos' => 1,
            'medicao' => 'provedor',
            'ciclo_inicio' => now()->startOfMonth()->toDateString(),
        ]);

        $r2 = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'Segunda geração.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa))->assertStatus(201);

        $g2 = AtoGeracaoIa::find($r2->json('geracao.id'));

        $this->assertNotSame($alheio->id, $g1->ia_consumo_id);
        $this->assertNotSame($alheio->id, $g2->ia_consumo_id);
        $this->assertNotSame($g1->ia_consumo_id, $g2->ia_consumo_id);

        $this->assertSame(111, IaConsumo::find($g1->ia_consumo_id)->tokens_entrada);
        $this->assertSame(333, IaConsumo::find($g2->ia_consumo_id)->tokens_entrada);
    }

    // ------------------------------------------------------ JSON quebrado

    public function test_json_quebrado_grava_geracao_invalida_com_a_chamada_ja_paga(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        Sanctum::actingAs($this->owner($empresa));

        // O caso mais comum na vida real: a IA devolve prosa em vez de JSON.
        $this->fakeTextoCru('Claro! Aqui está a alteração contratual que você pediu, mas não vou usar JSON desta vez.');

        $resposta = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'Mude o endereço da sede.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa));

        $resposta->assertStatus(422)->assertJsonPath('codigo', 'resposta_ia_invalida');

        $geracaoId = $resposta->json('geracao_id');
        $this->assertNotNull($geracaoId);

        $geracao = AtoGeracaoIa::find($geracaoId);
        $this->assertSame(AtoGeracaoIa::STATUS_INVALIDA, $geracao->status);
        $this->assertStringContainsString('não vou usar JSON', $geracao->resposta_crua);
        $this->assertNull($geracao->alteracoes);
        $this->assertNull($geracao->minuta_html);
        $this->assertNotEmpty($geracao->erros);

        // A chamada foi paga mesmo assim -- e a linha existe para provar isso.
        $this->assertNotNull($geracao->ia_consumo_id);
        $this->assertSame(1, IaConsumo::where('empresa_id', $empresa->id)->count());
    }

    // ------------------------------------------------------ criterio 8

    public function test_alteracao_que_nao_passa_no_alteracaorequest_vira_422_e_nao_registra_nada(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        Sanctum::actingAs($this->owner($empresa));

        // "capital" exige capital_social -- a IA nao mandou.
        $this->fakeJson([
            'alteracoes' => [
                ['tipo' => 'capital', 'dados_depois' => ['capital_integralizado' => 50000]],
            ],
            'minuta_html' => '<p>Alteração de capital.</p>',
            'pendencias' => [],
        ]);

        $resposta = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'aumento_capital',
            'instrucao' => 'Aumente o capital social.',
            'deliberacao' => [
                'data_deliberacao' => '2026-09-09',
                'valor_aumento' => '10000',
                'capital_final' => '110000',
                'forma_integralizacao' => 'dinheiro',
                'subscricao_por_socio' => 'Sócio único, integral.',
            ],
        ], $this->cabecalho($empresa));

        $resposta->assertStatus(422)->assertJsonPath('codigo', 'resposta_ia_invalida');

        $geracao = AtoGeracaoIa::first();
        $this->assertSame(AtoGeracaoIa::STATUS_INVALIDA, $geracao->status);

        // Mesma porta, mesma regra do cadastro manual: proposta invalida NUNCA
        // vira AlteracaoSocietaria nem Ato novo (o unico ato que existe e o da
        // constituicao, ja concluido por `sociedadeComVersaoVigente()`).
        $this->assertSame(0, AlteracaoSocietaria::count());
        $this->assertSame(1, AtoSocietario::where('sociedade_id', $sociedade->id)->count());
        $this->assertSame(
            AtoSocietario::STATUS_CONCLUIDO,
            AtoSocietario::where('sociedade_id', $sociedade->id)->first()->status
        );

        // E nao aprova sozinha: tentar aprovar uma geracao invalida e 422.
        $aprova = $this->postJson(self::BASE . "/geracoes/{$geracao->id}/aprovar", [], $this->cabecalho($empresa));
        $aprova->assertStatus(422)->assertJsonPath('codigo', 'geracao_invalida');
    }

    // ------------------------------------------------------ criterio 7

    public function test_aprovar_cria_ato_em_rascunho_com_alteracoes_origem_ia_e_minuta_vinculada(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        $user = $this->owner($empresa);
        Sanctum::actingAs($user);

        $this->fakeJson($this->respostaEnderecoValida());

        $propor = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'A sede mudou.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa))->assertStatus(201);

        $geracaoId = $propor->json('geracao.id');
        $versaoVigenteId = $sociedade->versaoVigente()->id;

        $aprova = $this->postJson(self::BASE . "/geracoes/{$geracaoId}/aprovar", [], $this->cabecalho($empresa));
        $aprova->assertStatus(200);

        $atoId = $aprova->json('ato_id');
        $ato = AtoSocietario::findOrFail($atoId);

        $this->assertSame(AtoSocietario::STATUS_RASCUNHO, $ato->status);
        $this->assertSame($versaoVigenteId, $ato->versao_base_id);
        $this->assertSame($sociedade->id, $ato->sociedade_id);

        $alteracao = AlteracaoSocietaria::where('ato_id', $ato->id)->first();
        $this->assertNotNull($alteracao);
        $this->assertSame(AlteracaoSocietaria::ORIGEM_IA, $alteracao->origem);
        $this->assertSame(AlteracaoSocietaria::TIPO_ENDERECO, $alteracao->tipo);
        $this->assertNull($alteracao->aplicada_em); // nao aplicada -- so a validacao aplica

        $minuta = AtoDocumento::where('ato_id', $ato->id)->doPapel(AtoDocumento::PAPEL_MINUTA)->first();
        $this->assertNotNull($minuta);
        $this->assertSame(AtoDocumento::ORIGEM_IA, $minuta->origem);
        $this->assertNotNull($minuta->documento_id);

        $documento = Documento::find($minuta->documento_id);
        $this->assertNotNull($documento);
        $this->assertStringContainsString('Rua Nova das Palmeiras', $documento->conteudo_html);
        $this->assertSame('docx', $documento->tipo_arquivo);
        $this->assertNotNull($documento->arquivo_path);
        $this->assertTrue(Storage::disk('public')->exists($documento->arquivo_path));

        $geracao = AtoGeracaoIa::find($geracaoId);
        $this->assertSame(AtoGeracaoIa::STATUS_APROVADA, $geracao->status);
        $this->assertSame($ato->id, $geracao->ato_id);
        $this->assertSame($user->id, $geracao->aprovada_por);
        $this->assertNotNull($geracao->aprovada_em);
    }

    // ------------------------------------------------------ aprovar com ato existente (2 pontos de entrada)

    /**
     * "Nova Alteração com IA" também começa DE DENTRO de um ato em rascunho
     * (quem começou manualmente e pediu ajuda da IA no meio do caminho) --
     * não só pela ficha da sociedade. Aprovar com `ato_id` usa esse ato em
     * vez de criar um segundo para o mesmo fato.
     */
    public function test_aprovar_com_ato_id_usa_o_ato_em_rascunho_em_vez_de_criar_outro(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        $user = $this->owner($empresa);
        Sanctum::actingAs($user);

        $atoIniciadoManualmente = AtoSocietario::create([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $sociedade->id,
            'tipo_ato' => AtoSocietario::TIPO_ALTERACAO_CONTRATUAL,
            'titulo' => 'Alteração iniciada manualmente',
            'versao_base_id' => $sociedade->versaoVigente()->id,
            'criado_por' => $user->id,
        ]);
        $this->assertSame(AtoSocietario::STATUS_RASCUNHO, $atoIniciadoManualmente->status);

        $this->fakeJson($this->respostaEnderecoValida());
        $propor = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'A sede mudou.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa))->assertStatus(201);

        $totalAtosAntesDeAprovar = AtoSocietario::where('sociedade_id', $sociedade->id)->count();

        $aprova = $this->postJson(
            self::BASE . "/geracoes/{$propor->json('geracao.id')}/aprovar",
            ['ato_id' => $atoIniciadoManualmente->id],
            $this->cabecalho($empresa),
        );

        $aprova->assertStatus(200)->assertJsonPath('ato_id', $atoIniciadoManualmente->id);

        // Nenhum ato novo nasceu -- o mesmo fato, um ato so.
        $this->assertSame($totalAtosAntesDeAprovar, AtoSocietario::where('sociedade_id', $sociedade->id)->count());

        $ato = $atoIniciadoManualmente->refresh();
        $this->assertSame(AtoSocietario::STATUS_RASCUNHO, $ato->status);

        $alteracao = AlteracaoSocietaria::where('ato_id', $ato->id)->first();
        $this->assertNotNull($alteracao);
        $this->assertSame(AlteracaoSocietaria::ORIGEM_IA, $alteracao->origem);

        $minuta = AtoDocumento::where('ato_id', $ato->id)->doPapel(AtoDocumento::PAPEL_MINUTA)->first();
        $this->assertNotNull($minuta);
        $this->assertSame(AtoDocumento::ORIGEM_IA, $minuta->origem);
    }

    public function test_aprovar_recusa_ato_de_outra_sociedade(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        $outraSociedade = $this->sociedadeComVersaoVigente($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $atoDeOutraSociedade = AtoSocietario::create([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $outraSociedade->id,
            'tipo_ato' => AtoSocietario::TIPO_ALTERACAO_CONTRATUAL,
            'titulo' => 'Ato de outra sociedade',
        ]);

        $this->fakeJson($this->respostaEnderecoValida());
        $propor = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'A sede mudou.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa))->assertStatus(201);

        $aprova = $this->postJson(
            self::BASE . "/geracoes/{$propor->json('geracao.id')}/aprovar",
            ['ato_id' => $atoDeOutraSociedade->id],
            $this->cabecalho($empresa),
        );

        $aprova->assertStatus(422)->assertJsonPath('codigo', 'ato_de_outra_sociedade');
        $this->assertSame(0, AlteracaoSocietaria::where('ato_id', $atoDeOutraSociedade->id)->count());
    }

    public function test_aprovar_recusa_ato_que_ja_saiu_do_rascunho(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $atoEmPreparacao = AtoSocietario::create([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $sociedade->id,
            'tipo_ato' => AtoSocietario::TIPO_ALTERACAO_CONTRATUAL,
            'titulo' => 'Já andou no workflow',
        ]);
        $atoEmPreparacao->forceFill(['status' => AtoSocietario::STATUS_EM_PREPARACAO])->save();

        $this->fakeJson($this->respostaEnderecoValida());
        $propor = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'A sede mudou.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa))->assertStatus(201);

        $aprova = $this->postJson(
            self::BASE . "/geracoes/{$propor->json('geracao.id')}/aprovar",
            ['ato_id' => $atoEmPreparacao->id],
            $this->cabecalho($empresa),
        );

        $aprova->assertStatus(422)->assertJsonPath('codigo', 'ato_fora_do_rascunho');
        $this->assertSame(0, AlteracaoSocietaria::where('ato_id', $atoEmPreparacao->id)->count());
    }

    public function test_aprovar_com_ato_id_de_outra_empresa_e_404(): void
    {
        $empresaA = $this->criarEmpresa();
        $this->habilitarIa($empresaA);
        $sociedadeA = $this->sociedadeComVersaoVigente($empresaA);
        Sanctum::actingAs($this->owner($empresaA));

        $empresaB = $this->criarEmpresa();
        $sociedadeB = $this->criarSociedade($empresaB);
        $atoDeOutraEmpresa = AtoSocietario::create([
            'empresa_id' => $empresaB->id,
            'sociedade_id' => $sociedadeB->id,
            'tipo_ato' => AtoSocietario::TIPO_ALTERACAO_CONTRATUAL,
            'titulo' => 'Ato de outra empresa',
        ]);

        $this->fakeJson($this->respostaEnderecoValida());
        $propor = $this->postJson(self::BASE . "/sociedades/{$sociedadeA->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'A sede mudou.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresaA))->assertStatus(201);

        $aprova = $this->postJson(
            self::BASE . "/geracoes/{$propor->json('geracao.id')}/aprovar",
            ['ato_id' => $atoDeOutraEmpresa->id],
            $this->cabecalho($empresaA),
        );

        $aprova->assertStatus(404);
    }

    // ------------------------------------------------------ criterio 6

    public function test_regenerar_cria_geracao_nova_e_a_anterior_permanece(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $this->fakeJson($this->respostaEnderecoValida());
        $propor = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'A sede mudou para a Rua Nova das Palmeiras, 500.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa))->assertStatus(201);

        $anteriorId = $propor->json('geracao.id');
        $respostaCruaAnterior = AtoGeracaoIa::find($anteriorId)->resposta_crua;

        $novaResposta = $this->respostaEnderecoValida();
        $novaResposta['minuta_html'] = '<p>Versão regenerada da minuta.</p>';
        $this->fakeJson($novaResposta);

        $regenerar = $this->postJson(self::BASE . "/geracoes/{$anteriorId}/regenerar", [
            'instrucao' => 'A sede mudou para a Rua Nova das Palmeiras, 500 -- e inclua o CEP.',
        ], $this->cabecalho($empresa));

        $regenerar->assertStatus(201);
        $novaId = $regenerar->json('geracao.id');

        $this->assertNotSame($anteriorId, $novaId);
        $this->assertSame($anteriorId, AtoGeracaoIa::find($novaId)->regenerada_de_id);

        // A anterior nao foi tocada.
        $anterior = AtoGeracaoIa::find($anteriorId);
        $this->assertSame(AtoGeracaoIa::STATUS_VALIDA, $anterior->status);
        $this->assertSame($respostaCruaAnterior, $anterior->resposta_crua);

        $this->assertSame(2, AtoGeracaoIa::count());
    }

    // ------------------------------------------------------ guarantee: nao inventar

    public function test_ia_nao_inventa_dado_que_falta_no_contexto_e_pendencia_passa_intacta(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        Sanctum::actingAs($this->owner($empresa));

        // Instrucao pede aumento de capital, mas o contexto nao tem o
        // percentual de subscricao de um novo socio que nem existe na base --
        // a resposta "honesta" e nao propor a alteracao e explicar em
        // pendencias, nunca inventar um socio ou um valor.
        $pendenciaEsperada = 'Não há dados do novo sócio nem do valor de subscrição no contexto '
            . 'nem na instrução; não é possível propor a alteração de capital sem inventar esses dados.';

        $this->fakeJson([
            'alteracoes' => [],
            'minuta_html' => '<p>Nenhuma cláusula foi alterada: faltam dados da deliberação.</p>',
            'pendencias' => [$pendenciaEsperada],
        ]);

        $resposta = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'aumento_capital',
            'instrucao' => 'Aumente o capital social com a entrada de um novo sócio.',
            'deliberacao' => [
                'data_deliberacao' => '2026-09-09',
                'valor_aumento' => '10000',
                'capital_final' => '110000',
                'forma_integralizacao' => 'dinheiro',
                'subscricao_por_socio' => 'A definir.',
            ],
        ], $this->cabecalho($empresa));

        $resposta->assertStatus(201);

        $geracao = AtoGeracaoIa::first();

        // O codigo NAO preenche o buraco: alteracoes fica vazia, exatamente
        // como a IA devolveu, e a pendencia atravessa sem edicao nenhuma.
        $this->assertSame([], $geracao->alteracoes);
        $this->assertSame([$pendenciaEsperada], $geracao->pendencias);
        $this->assertSame(0, AlteracaoSocietaria::count());
    }

    // ------------------------------------------------------ criterio 16 (transversal)

    public function test_propor_nunca_altera_a_posicao_societaria(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);

        $socio = $this->criarParte($empresa, 'Sócio Original');
        ParticipacaoSocietaria::create([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $sociedade->id,
            'socio_parte_id' => $socio->id,
            'percentual' => '100.0000',
            'quantidade_quotas' => 100000,
            'data_inicio' => '2020-01-01',
        ]);

        Sanctum::actingAs($this->owner($empresa));

        $capitalAntes = $sociedade->capital_social;
        $versaoVigenteAntes = $sociedade->versaoVigente()->id;
        $participacaoAntes = ParticipacaoSocietaria::where('sociedade_id', $sociedade->id)->get()->toArray();

        // Uma geracao valida e, na sequencia, uma invalida -- `Http::fakeSequence`
        // porque um segundo `Http::fake()` nao substitui o primeiro stub do
        // mesmo padrao de URL (o primeiro registrado continua respondendo).
        Http::fakeSequence('*/chat/completions')
            ->push([
                'choices' => [['message' => ['content' => json_encode($this->respostaEnderecoValida())]]],
                'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 700],
                'model' => 'gpt-4o',
            ])
            ->push([
                'choices' => [['message' => ['content' => 'não-json']]],
                'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 100],
                'model' => 'gpt-4o',
            ]);

        $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'A sede mudou.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa))->assertStatus(201);

        $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'A sede mudou de novo.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa))->assertStatus(422);

        // ...nenhuma delas mexeu em nada da posicao societaria.
        $sociedade->refresh();
        $this->assertSame((string) $capitalAntes, (string) $sociedade->capital_social);
        $this->assertSame($versaoVigenteAntes, $sociedade->versaoVigente()->id);
        $this->assertEquals($participacaoAntes, ParticipacaoSocietaria::where('sociedade_id', $sociedade->id)->get()->toArray());
        $this->assertSame(0, AlteracaoSocietaria::count());
        $this->assertSame(1, AtoSocietario::where('sociedade_id', $sociedade->id)->count()); // so o ato original, concluido

        $this->assertSame(2, AtoGeracaoIa::count());
    }

    // ------------------------------------------------------ gate

    public function test_sem_a_habilidade_gerar_documentos_a_rota_devolve_403(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar']));

        $resposta = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'Mude o endereço.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa));

        $resposta->assertStatus(403)->assertJsonPath('habilidade', 'societario.gerar_documentos');
        $this->assertSame(0, AtoGeracaoIa::count());
    }

    // ------------------------------------------------------ campo obrigatorio da deliberacao

    public function test_campo_obrigatorio_da_deliberacao_ausente_e_422_sem_chamar_ia(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        Sanctum::actingAs($this->owner($empresa));

        // "alteracao_contratual" exige "data_deliberacao" -- nao mandado.
        $resposta = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'Mude o endereço.',
            'deliberacao' => [],
        ], $this->cabecalho($empresa));

        $resposta->assertStatus(422)->assertJsonValidationErrors('deliberacao.data_deliberacao');
        $this->assertSame(0, AtoGeracaoIa::count());
        $this->assertSame(0, IaConsumo::where('empresa_id', $empresa->id)->count());
    }

    /**
     * A mensagem nomeia o campo pelo RÓTULO do catálogo ("Data da
     * deliberação"), não pela chave crua do JSON. O que se via em staging era
     * "O campo deliberacao.data deliberacao é obrigatório" -- uma chave que
     * quem preenche o formulário nunca viu, enquanto o catálogo já tem o nome
     * certo (e `deliberacao_incompleta` já o usa bem).
     */
    public function test_mensagem_de_campo_obrigatorio_usa_o_rotulo_do_catalogo_e_nao_a_chave_crua(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'Mude o endereço.',
            'deliberacao' => [],
        ], $this->cabecalho($empresa))->assertStatus(422);

        $mensagem = $resposta->json('errors')['deliberacao.data_deliberacao'][0];
        $this->assertSame('O campo Data da deliberação é obrigatório.', $mensagem);

        // E a mensagem de topo (a que o toast mostra) vem da mesma fonte.
        $this->assertStringContainsString('Data da deliberação', (string) $resposta->json('message'));
        $this->assertStringNotContainsString('deliberacao.', (string) $resposta->json('message'));
    }

    /** O mesmo rótulo vale para erro de FORMATO, não só de campo ausente. */
    public function test_mensagem_de_formato_invalido_tambem_usa_o_rotulo_do_catalogo(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'Mude o endereço.',
            'deliberacao' => ['data_deliberacao' => '09/09/2026'],
        ], $this->cabecalho($empresa))->assertStatus(422);

        $mensagem = $resposta->json('errors')['deliberacao.data_deliberacao'][0];
        $this->assertStringContainsString('Data da deliberação', $mensagem);
        $this->assertStringNotContainsString('data deliberacao', $mensagem);
    }

    // --------------------------------------- documento-base sem texto

    /**
     * O caminho de fallback ponta a ponta (o que a revisão da Tarefa 3
     * apontou como sem teste): contrato vigente num PDF escaneado, o arquivo
     * vai à IA -- e o provedor recusa. O usuário recebe 422 explicando o que
     * fazer, nunca 500 com stack trace (que ainda expõe caminho de arquivo do
     * servidor).
     */
    public function test_provedor_recusa_o_documento_base_e_o_usuario_recebe_422_e_nao_500(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComContratoSemTextoExtraivel($empresa);
        Sanctum::actingAs($this->owner($empresa));

        // Exatamente o que a OpenAI devolveu em staging com o PDF mínimo.
        Http::fake(['*/chat/completions' => Http::response([
            'error' => ['message' => 'Invalid file format.', 'type' => 'invalid_request_error'],
        ], 400)]);

        $resposta = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'Mude o endereço da sede.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa));

        $resposta->assertStatus(422)->assertJsonPath('codigo', 'documento_base_ilegivel');

        $mensagem = (string) $resposta->json('message');
        $this->assertStringContainsString('texto', $mensagem);
        // Nada de caminho de servidor ou classe de exceção vazando na resposta.
        $this->assertStringNotContainsString('/', $mensagem);
        $this->assertNull($resposta->json('exception'));
        $this->assertNull($resposta->json('trace'));

        // A chamada não chegou a produzir resposta: nada gravado, nada cobrado.
        $this->assertSame(0, AtoGeracaoIa::count());
        $this->assertSame(0, IaConsumo::where('empresa_id', $empresa->id)->count());
    }

    // ------------------------------------------------- limite de tokens

    /**
     * O achado da verificação em staging: `ai_configs.max_tokens` é uma coluna
     * só para o sistema inteiro, e o número que serve para classificar
     * metadados corta a minuta no meio de uma cláusula. O teto desta ação vem
     * de `config/ia.php` -- e é maior que o da config, sem que a config tenha
     * de subir para todas as chamadas curtas do sistema.
     */
    public function test_o_teto_de_tokens_da_geracao_vem_da_acao_e_nao_do_valor_unico_da_config(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $this->fakeJson($this->respostaEnderecoValida());

        $daAcao = (int) config('ia.max_tokens_por_acao.societario_gerar_alteracao');
        // `habilitarIa` grava 4096 na config -- o valor de produção, que o
        // relato de staging aponta como apertado para contrato consolidado.
        $this->assertGreaterThan(4096, $daAcao);

        $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'Mude o endereço da sede.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa))->assertStatus(201);

        Http::assertSent(fn ($request) => ($request->data()['max_completion_tokens'] ?? null) === $daAcao);
    }

    /**
     * Truncamento e JSON malformado têm a mesma aparência (`json_decode`
     * falha nos dois) e causas diferentes. Quando a OpenAI diz
     * `finish_reason = "length"`, o erro precisa falar de LIMITE -- a
     * mensagem antiga ("a resposta não é um JSON válido") manda investigar
     * formato quando o problema é tamanho.
     */
    public function test_resposta_truncada_no_limite_de_tokens_diz_que_excedeu_o_limite_e_grava_a_geracao(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->sociedadeComVersaoVigente($empresa);
        Sanctum::actingAs($this->owner($empresa));

        // O corte real de staging: JSON perfeito até acabar o orçamento de
        // tokens, cortado no meio de "CLAUSULA TERCEIRA - ADMIN".
        $this->fakeTruncado(
            '{"alteracoes":[{"tipo":"endereco","dados_depois":{"logradouro":"Rua Nova das Palmeiras",'
            . '"numero":"500"}}],"minuta_html":"<p>CLÁUSULA PRIMEIRA - Da sede.</p><p>CLAUSULA TERCEIRA - ADMIN'
        );

        $resposta = $this->postJson(self::BASE . "/sociedades/{$sociedade->id}/geracoes", [
            'tipo_documento' => 'alteracao_contratual',
            'instrucao' => 'Mude o endereço da sede e consolide o contrato.',
            'deliberacao' => ['data_deliberacao' => '2026-09-09'],
        ], $this->cabecalho($empresa));

        $resposta->assertStatus(422)
            ->assertJsonPath('codigo', 'resposta_ia_truncada')
            ->assertJsonPath('motivo', 'limite_de_tokens');

        $this->assertStringContainsString('limite de tokens', $resposta->json('message'));

        $geracao = AtoGeracaoIa::find($resposta->json('geracao_id'));
        $this->assertNotNull($geracao);
        $this->assertSame(AtoGeracaoIa::STATUS_INVALIDA, $geracao->status);
        $this->assertStringContainsString('CLAUSULA TERCEIRA - ADMIN', $geracao->resposta_crua);
        $this->assertStringContainsString('limite de tokens', $geracao->erros[0]);
        // Nada de conteúdo pela metade gravado como se prestasse.
        $this->assertNull($geracao->alteracoes);
        $this->assertNull($geracao->minuta_html);

        // A chamada foi paga -- a linha existe para o crédito ter contrapartida.
        $this->assertNotNull($geracao->ia_consumo_id);
        $this->assertSame(1, IaConsumo::where('empresa_id', $empresa->id)->count());
    }
}
