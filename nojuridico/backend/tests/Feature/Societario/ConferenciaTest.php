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
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\AtoConferencia;
use App\Models\Societario\AtoDocumento;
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
 * Tarefa 4 da fatia C: a conferência do documento registrado contra a minuta
 * aprovada (C3, §14).
 *
 * O princípio que estes testes protegem, em uma frase: a conferência
 * INFORMA, nunca decide. `conferir()` só grava o que a IA encontrou em
 * `ato_conferencias` -- ela não muda `status` do ato, não cria versão nova e
 * não toca `ParticipacaoSocietaria`, `AdministracaoSocietaria` nem o capital
 * da sociedade. A validação do registro (fatia A) continua sendo a única
 * porta para a posição societária oficial.
 *
 * Cobre os critérios 10 (com minuta e registrado, a conferência devolve
 * divergências de texto e de campos estruturados e grava o resultado), 11
 * (conferência não altera status, versão nem posição societária -- provado
 * de verdade, com o "antes" e "depois" comparados linha a linha) e 12
 * (divergência estruturada aparece em `AtoController::show` para a tela de
 * validação avisar), além de 422 `documentos_ausentes` sem os dois papéis, a
 * decisão desta tarefa sobre PDF registrado sem texto extraível (cair em
 * `analisarDocumento`, dentro do mesmo `IaExecutor`) e o caso raro dos dois
 * papéis sem texto extraível (recusa, sem dobrar o custo da chamada).
 */
class ConferenciaTest extends TestCase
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
            'documento' => sprintf('%011d', 30000000000 + $this->seq),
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

        $ato->forceFill(['status' => $extra['status'] ?? AtoSocietario::STATUS_REGISTRADO])->save();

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

    private function participacao(Sociedade $s, Parte $socio, string $percentual): ParticipacaoSocietaria
    {
        return ParticipacaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'socio_parte_id' => $socio->id,
            'percentual' => $percentual,
            'quantidade_quotas' => (int) round(((float) $percentual / 100) * 100000),
            'valor_participacao' => (float) $percentual / 100 * 100000,
            'status' => ParticipacaoSocietaria::STATUS_VIGENTE,
            'data_inicio' => '2024-03-10',
        ]);
    }

    private function administracao(Sociedade $s, Parte $pessoa): AdministracaoSocietaria
    {
        return AdministracaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'pessoa_parte_id' => $pessoa->id,
            'cargo' => AdministracaoSocietaria::CARGO_ADMINISTRADOR,
            'data_inicio' => '2024-03-10',
            'status' => AdministracaoSocietaria::STATUS_VIGENTE,
        ]);
    }

    /** Grava um docx de verdade no disco `public` e vincula como minuta (via Documento, como AtoDocumentoController::minuta faz). */
    private function anexarMinuta(AtoSocietario $ato, array $paragrafos, int $versao = 1): AtoDocumento
    {
        $caminho = "documentos/{$ato->empresa_id}/minuta_teste_" . uniqid() . '.docx';
        Storage::disk('public')->put($caminho, $this->bytesDeDocx($paragrafos));

        $documento = Documento::create([
            'empresa_id' => $ato->empresa_id,
            'titulo' => 'Minuta de teste',
            'status' => Documento::STATUS_RASCUNHO,
            'tipo_arquivo' => 'docx',
            'arquivo_path' => $caminho,
            'tamanho_arquivo' => Storage::disk('public')->size($caminho),
            'versao' => 1,
        ]);

        return AtoDocumento::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'papel' => AtoDocumento::PAPEL_MINUTA,
            'documento_id' => $documento->id,
            'nome_original' => $documento->titulo,
            'tamanho' => $documento->tamanho_arquivo,
            'versao' => $versao,
            'origem' => AtoDocumento::ORIGEM_GERADO,
        ]);
    }

    /**
     * Grava um docx de verdade e anexa como minuta EXTERNA -- upload direto,
     * sem Documento do modulo Documentos por tras (`documento_id` fica nulo).
     * E o caminho que o cliente pediu: minuta pronta vinda de fora, um Word
     * simples que nao nasceu na plataforma.
     */
    private function anexarMinutaExterna(AtoSocietario $ato, array $paragrafos, int $versao = 1): AtoDocumento
    {
        $bytes = $this->bytesDeDocx($paragrafos);
        $caminho = "societario/{$ato->sociedade_id}/{$ato->id}/minuta_externa_v{$versao}_" . uniqid() . '.docx';
        Storage::disk('public')->put($caminho, $bytes);

        return AtoDocumento::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'papel' => AtoDocumento::PAPEL_MINUTA,
            'arquivo' => $caminho,
            'nome_original' => 'minuta-externa.docx',
            'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'tamanho' => strlen($bytes),
            'versao' => $versao,
            'origem' => AtoDocumento::ORIGEM_UPLOAD,
        ]);
    }

    /** Grava um arquivo de verdade no disco `public` e o anexa ao ato como `registrado`. */
    private function anexarRegistrado(AtoSocietario $ato, string $conteudo, string $extensao, string $mime, int $versao = 1): AtoDocumento
    {
        $caminho = "societario/{$ato->sociedade_id}/{$ato->id}/registrado_v{$versao}_" . uniqid() . ".{$extensao}";
        Storage::disk('public')->put($caminho, $conteudo);

        return AtoDocumento::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'papel' => AtoDocumento::PAPEL_REGISTRADO,
            'arquivo' => $caminho,
            'nome_original' => "registrado.{$extensao}",
            'mime' => $mime,
            'tamanho' => strlen($conteudo),
            'versao' => $versao,
        ]);
    }

    private function bytesDeDocx(array $paragrafos): string
    {
        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $secao = $phpWord->addSection();
        foreach ($paragrafos as $texto) {
            $secao->addText($texto);
        }

        $arquivo = sys_get_temp_dir() . '/' . uniqid('conf_', true) . '.docx';
        \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007')->save($arquivo);
        $bytes = file_get_contents($arquivo);
        @unlink($arquivo);

        return $bytes;
    }

    /** Um PDF de verdade sem NENHUM operador de texto -- so uma imagem, como um documento escaneado. */
    private function bytesDePdfSemCamadaDeTexto(): string
    {
        $imagem = tempnam(sys_get_temp_dir(), 'conf_img') . '.png';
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

    /** @return array<string, mixed> */
    private function corpoRespostaJson(array $conteudo): array
    {
        return [
            'choices' => [['message' => ['content' => json_encode($conteudo)]]],
            'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 700],
            'model' => 'gpt-4o',
        ];
    }

    private function fakeJson(array $conteudo): void
    {
        Http::fake(['*/chat/completions' => Http::response($this->corpoRespostaJson($conteudo))]);
    }

    private function fakeTextoCru(string $texto): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => $texto]]],
            'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 100],
            'model' => 'gpt-4o',
        ])]);
    }

    private function respostaConferenciaValida(bool $comDivergenciaEstruturada = true): array
    {
        return [
            'resumo' => 'O documento registrado mudou o endereço da sede em relação à minuta aprovada.',
            'divergencias_texto' => [
                [
                    'trecho_minuta' => 'sede na Rua Nova das Palmeiras, 500',
                    'trecho_registrado' => 'sede na Rua Nova das Palmeiras, 550',
                    'comentario' => 'O número do endereço veio diferente no registrado.',
                ],
            ],
            'divergencias_estruturadas' => $comDivergenciaEstruturada ? [
                [
                    'campo' => 'endereco',
                    'valor_registrado' => 'Rua Nova das Palmeiras, 550',
                    'valor_base' => 'Rua Nova das Palmeiras, 500',
                    'comentario' => 'Número do endereço não confere.',
                ],
            ] : [],
        ];
    }

    /** Sociedade com quadro, administração, versão vigente e um ato em `registrado` com minuta e registrado extraíveis. */
    private function cenarioCompleto(Empresa $empresa): array
    {
        $sociedade = $this->criarSociedade($empresa);
        $atoConstitutivo = $this->ato($sociedade, ['tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO, 'status' => AtoSocietario::STATUS_CONCLUIDO]);
        $this->versao($sociedade, 1, $atoConstitutivo);

        $socio = $this->criarParte($empresa, 'Sócio Um');
        $this->participacao($sociedade, $socio, '100.0000');

        $administrador = $this->criarParte($empresa, 'Administrador Um');
        $this->administracao($sociedade, $administrador);

        $ato = $this->ato($sociedade);
        $this->anexarMinuta($ato, [
            'CLÁUSULA PRIMEIRA - Da sede: a sociedade passa a ter sede na Rua Nova das Palmeiras, 500.',
            'CLÁUSULA SEGUNDA - Do objeto social: permanece inalterada.',
        ]);
        $this->anexarRegistrado(
            $ato,
            $this->bytesDeDocx([
                'CLÁUSULA PRIMEIRA - Da sede: a sociedade passa a ter sede na Rua Nova das Palmeiras, 550.',
                'CLÁUSULA SEGUNDA - Do objeto social: permanece inalterada.',
            ]),
            'docx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        );

        return [$sociedade, $ato];
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    // ------------------------------------------------------ criterio 10

    public function test_com_minuta_e_registrado_a_conferencia_devolve_divergencias_e_grava(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        [, $ato] = $this->cenarioCompleto($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $this->fakeJson($this->respostaConferenciaValida());

        $usuario = $this->owner($empresa);
        Sanctum::actingAs($usuario);

        $resposta = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa));

        $resposta->assertStatus(201)
            ->assertJsonPath('conferencia.status', AtoConferencia::STATUS_VALIDA)
            ->assertJsonPath('conferencia.divergencias_texto.0.trecho_registrado', 'sede na Rua Nova das Palmeiras, 550')
            ->assertJsonPath('conferencia.divergencias_estruturadas.0.campo', 'endereco')
            ->assertJsonPath('conferencia.tem_divergencia_estruturada', true)
            // O mesmo padrão {id, nome} que o resto do AtoController usa para
            // usuário -- não o id cru que o front teria de resolver à parte.
            ->assertJsonPath('conferencia.conferida_por_usuario.id', $usuario->id)
            ->assertJsonPath('conferencia.conferida_por_usuario.nome', $usuario->name);

        $this->assertSame(1, AtoConferencia::count());
        $conferencia = AtoConferencia::first();
        $this->assertSame($ato->id, $conferencia->ato_id);

        // Criterio 15: a resposta leva ate o consumo que pagou a conferencia,
        // no mesmo formato da geracao -- sem isso o dado so existe no banco.
        $resposta->assertJsonPath('conferencia.ia_consumo_id', $conferencia->ia_consumo_id);
        $this->assertNotNull($resposta->json('conferencia.ia_consumo_id'));
        $this->assertSame(AtoConferencia::BASE_TEXTO_EXTRAIDO, $conferencia->base_minuta);
        $this->assertSame(AtoConferencia::BASE_TEXTO_EXTRAIDO, $conferencia->base_registrado);
        $this->assertNotNull($conferencia->ia_consumo_id);

        $consumo = IaConsumo::find($conferencia->ia_consumo_id);
        $this->assertSame('societario_conferir_registro', $consumo->acao);
        $this->assertSame(5, $consumo->creditos);
    }

    /**
     * O caso que o critério 10 pede e que texto-x-texto nunca pegaria: o
     * registrado bate com a minuta, mas os dois divergem da POSIÇÃO GRAVADA
     * NO BANCO (minuta anexada à mão já com o endereço errado). Aqui a
     * comparação estruturada precisa ser contra a base -- por isso o teste
     * prova as duas metades: que a base estruturada chega ao modelo com a
     * instrução de comparar contra ela (sem isso não há como a divergência
     * existir) e que a divergência resultante é gravada e chega à tela.
     */
    public function test_registrado_igual_a_minuta_mas_divergente_do_banco_gera_divergencia_estruturada(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);

        // No banco: Avenida Paulista, 1000 (ver `criarSociedade`).
        $sociedade = $this->criarSociedade($empresa);
        $ato = $this->ato($sociedade);

        // Minuta e registrado dizem EXATAMENTE a mesma coisa -- e o endereço
        // que os dois dizem não é o do banco.
        $clausulas = ['CLÁUSULA PRIMEIRA - Da sede: a sociedade tem sede na Rua Nova das Palmeiras, 500.'];
        $this->anexarMinuta($ato, $clausulas);
        $this->anexarRegistrado(
            $ato,
            $this->bytesDeDocx($clausulas),
            'docx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        );

        Sanctum::actingAs($this->owner($empresa));

        $this->fakeJson([
            'resumo' => 'O registrado bate com a minuta, mas o endereço difere da posição gravada.',
            // Texto x minuta: nada. É a comparação estruturada que acusa.
            'divergencias_texto' => [],
            'divergencias_estruturadas' => [
                [
                    'campo' => 'endereco',
                    'valor_registrado' => 'Rua Nova das Palmeiras, 500',
                    'valor_base' => 'Avenida Paulista, 1000, Bela Vista, São Paulo/SP, CEP 01310-100',
                    'comentario' => 'O endereço registrado não confere com o da base estruturada.',
                ],
            ],
        ]);

        $resposta = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa));

        $resposta->assertStatus(201)
            ->assertJsonPath('conferencia.divergencias_texto', [])
            ->assertJsonPath('conferencia.divergencias_estruturadas.0.campo', 'endereco')
            ->assertJsonPath('conferencia.tem_divergencia_estruturada', true);

        // A prova de que a comparação estruturada tem contra o que comparar:
        // o retrato do banco vai no prompt, e a instrução manda comparar o
        // registrado com a BASE, não com a minuta.
        Http::assertSent(function ($request) {
            $prompt = $request->data()['messages'][1]['content'] ?? '';

            return is_string($prompt)
                && str_contains($prompt, 'BASE ESTRUTURADA DA SOCIEDADE')
                && str_contains($prompt, 'Avenida Paulista, 1000')
                && str_contains($prompt, 'R$ 100.000,00')
                && str_contains($prompt, 'NUNCA com a minuta');
        });

        $conferencia = AtoConferencia::firstOrFail();
        $this->assertSame([], $conferencia->divergencias_texto);
        $this->assertSame('endereco', $conferencia->divergencias_estruturadas[0]['campo']);
        $this->assertSame(
            'Avenida Paulista, 1000, Bela Vista, São Paulo/SP, CEP 01310-100',
            $conferencia->divergencias_estruturadas[0]['valor_base'],
        );
    }

    /**
     * `conferir()` é leitura e comparação, não mutação -- de propósito ela
     * NÃO bloqueia em ato `concluido` nem `cancelado`. Auditar o passado (um
     * ato já concluído há tempos, ou até um cancelado) é exatamente um caso
     * de uso legítimo, não um esquecimento a "consertar".
     */
    public function test_conferir_nao_bloqueia_em_ato_concluido_ou_cancelado(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        [, $atoConcluido] = $this->cenarioCompleto($empresa);
        $atoConcluido->forceFill(['status' => AtoSocietario::STATUS_CONCLUIDO])->save();
        Sanctum::actingAs($this->owner($empresa));

        $this->fakeJson($this->respostaConferenciaValida());

        $this->postJson(self::BASE . "/atos/{$atoConcluido->id}/conferir", [], $this->cabecalho($empresa))
            ->assertStatus(201)
            ->assertJsonPath('conferencia.status', AtoConferencia::STATUS_VALIDA);

        [, $atoCancelado] = $this->cenarioCompleto($empresa);
        $atoCancelado->forceFill(['status' => AtoSocietario::STATUS_CANCELADO])->save();

        $this->fakeJson($this->respostaConferenciaValida());

        $this->postJson(self::BASE . "/atos/{$atoCancelado->id}/conferir", [], $this->cabecalho($empresa))
            ->assertStatus(201)
            ->assertJsonPath('conferencia.status', AtoConferencia::STATUS_VALIDA);

        $this->assertSame(2, AtoConferencia::count());
        $this->assertSame(AtoSocietario::STATUS_CONCLUIDO, $atoConcluido->fresh()->status);
        $this->assertSame(AtoSocietario::STATUS_CANCELADO, $atoCancelado->fresh()->status);
    }

    /**
     * A minuta EXTERNA (upload direto, sem Documento vinculado -- ver
     * `AtoDocumentoController`/`AtoDocumentoRequest`) precisa continuar
     * funcionando aqui: `caminhoEMime()` tem que achar o arquivo em
     * `arquivo`, e nao so em `documento->arquivo_path` (que so existe para a
     * minuta VINCULADA). Sem essa leitura, a conferencia mandaria o prompt
     * SEM o texto da minuta, silenciosamente -- pior que falhar.
     */
    public function test_conferencia_funciona_com_minuta_externa_sem_documento_vinculado(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $ato = $this->ato($sociedade);

        $this->anexarMinutaExterna($ato, [
            'CLÁUSULA PRIMEIRA - Da sede: a sociedade passa a ter sede na Rua Nova das Palmeiras, 500.',
        ]);
        $this->anexarRegistrado(
            $ato,
            $this->bytesDeDocx(['CLÁUSULA PRIMEIRA - Da sede: a sociedade passa a ter sede na Rua Nova das Palmeiras, 550.']),
            'docx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        );

        Sanctum::actingAs($this->owner($empresa));
        $this->fakeJson($this->respostaConferenciaValida(comDivergenciaEstruturada: false));

        $resposta = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa));

        $resposta->assertStatus(201)
            ->assertJsonPath('conferencia.status', AtoConferencia::STATUS_VALIDA);

        // A prova de que o texto da minuta EXTERNA foi de fato extraido e foi
        // ate o prompt -- se `caminhoEMime()` nao achasse o `arquivo` proprio,
        // este trecho nunca apareceria na chamada.
        Http::assertSent(function ($request) {
            $prompt = $request->data()['messages'][1]['content'] ?? '';

            return is_string($prompt) && str_contains($prompt, 'Rua Nova das Palmeiras, 500');
        });

        $conferencia = AtoConferencia::first();
        $this->assertSame(AtoConferencia::BASE_TEXTO_EXTRAIDO, $conferencia->base_minuta);
        $this->assertSame(AtoConferencia::BASE_TEXTO_EXTRAIDO, $conferencia->base_registrado);
    }

    // ------------------------------------------------------ criterio 11

    /**
     * A prova de verdade do criterio 11: confere e assegura que NADA da
     * posicao societaria muda -- status do ato, versao (numero e contagem),
     * participacao, administracao e capital, todos comparados antes e depois.
     */
    public function test_conferencia_nao_altera_status_versao_participacao_administracao_ou_capital(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        [$sociedade, $ato] = $this->cenarioCompleto($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $this->fakeJson($this->respostaConferenciaValida());

        // O "antes", capturado com a MESMA leitura que o "depois" vai usar.
        $statusAntes = $ato->status;
        $versaoVigenteAntes = $sociedade->versaoVigente();
        $numeroVersaoAntes = $versaoVigenteAntes?->numero;
        $contagemVersoesAntes = VersaoSocietaria::where('sociedade_id', $sociedade->id)->count();
        $quadroAntes = ParticipacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->orderBy('id')
            ->get(['socio_parte_id', 'percentual', 'status', 'data_fim'])
            ->toArray();
        $administracaoAntes = AdministracaoSocietaria::where('sociedade_id', $sociedade->id)
            ->orderBy('id')
            ->get(['pessoa_parte_id', 'cargo', 'status', 'data_fim'])
            ->toArray();
        $sociedade->refresh();
        $capitalAntes = [
            'capital_social' => $sociedade->capital_social,
            'capital_integralizado' => $sociedade->capital_integralizado,
            'quantidade_quotas' => $sociedade->quantidade_quotas,
        ];

        $resposta = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa));
        $resposta->assertStatus(201);

        // A conferencia PRECISA ter encontrado divergencia estruturada --
        // senao este teste provaria "nada muda" so porque nao havia o que
        // mudar.
        $this->assertNotEmpty($resposta->json('conferencia.divergencias_estruturadas'));

        $ato->refresh();
        $sociedade->refresh();

        $this->assertSame($statusAntes, $ato->status);
        $this->assertSame($numeroVersaoAntes, $sociedade->versaoVigente()?->numero);
        $this->assertSame($contagemVersoesAntes, VersaoSocietaria::where('sociedade_id', $sociedade->id)->count());

        $quadroDepois = ParticipacaoSocietaria::where('sociedade_id', $sociedade->id)
            ->orderBy('id')
            ->get(['socio_parte_id', 'percentual', 'status', 'data_fim'])
            ->toArray();
        $administracaoDepois = AdministracaoSocietaria::where('sociedade_id', $sociedade->id)
            ->orderBy('id')
            ->get(['pessoa_parte_id', 'cargo', 'status', 'data_fim'])
            ->toArray();

        $this->assertEquals($quadroAntes, $quadroDepois);
        $this->assertEquals($administracaoAntes, $administracaoDepois);
        $this->assertEquals($capitalAntes, [
            'capital_social' => $sociedade->capital_social,
            'capital_integralizado' => $sociedade->capital_integralizado,
            'quantidade_quotas' => $sociedade->quantidade_quotas,
        ]);
    }

    // ------------------------------------------------------ criterio 12

    public function test_ato_show_devolve_a_ultima_conferencia_com_aviso_de_divergencia_estruturada(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        [, $ato] = $this->cenarioCompleto($empresa);
        Sanctum::actingAs($this->owner($empresa));

        // Sem conferencia nenhuma ainda: o campo existe e e null.
        $this->getJson(self::BASE . "/atos/{$ato->id}", $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('ultima_conferencia', null);

        // Duas respostas diferentes, na ordem das duas chamadas: `Http::fake()`
        // casa a PRIMEIRA regra que bate com a URL (nao a mais recente), entao
        // chamar `fakeJson()` de novo para a segunda conferencia reusaria a
        // resposta da primeira. `fakeSequence` e o jeito certo de simular duas
        // respostas em sequencia para o mesmo padrao de URL (mesmo desenho do
        // teste de concorrencia em GeracaoIaTest).
        Http::fakeSequence('*/chat/completions')
            ->push($this->corpoRespostaJson($this->respostaConferenciaValida(comDivergenciaEstruturada: true)))
            ->push($this->corpoRespostaJson($this->respostaConferenciaValida(comDivergenciaEstruturada: false)));

        $primeira = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa))
            ->assertStatus(201)
            ->json('conferencia.id');

        $segunda = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa))
            ->assertStatus(201)
            ->json('conferencia.id');

        $this->assertNotSame($primeira, $segunda);

        // `show` traz a MAIS RECENTE -- a segunda, sem divergencia estruturada.
        $this->getJson(self::BASE . "/atos/{$ato->id}", $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('ultima_conferencia.id', $segunda)
            ->assertJsonPath('ultima_conferencia.tem_divergencia_estruturada', false);

        // A conferencia nao mudou o status do ato (mesmo criterio 11, visto do show()).
        $this->assertSame(AtoSocietario::STATUS_REGISTRADO, $ato->fresh()->status);
    }

    // ------------------------------------------------------ 422 documentos ausentes

    public function test_sem_minuta_recebe_422_documentos_ausentes_e_nao_chama_ia(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $ato = $this->ato($sociedade);
        $this->anexarRegistrado($ato, $this->bytesDeDocx(['Cláusula única.']), 'docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        Sanctum::actingAs($this->owner($empresa));

        Http::fake();

        $resposta = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa));

        $resposta->assertStatus(422)
            ->assertJsonPath('codigo', 'documentos_ausentes')
            ->assertJsonPath('sem_minuta', true)
            ->assertJsonPath('sem_registrado', false);

        Http::assertNothingSent();
        $this->assertSame(0, AtoConferencia::count());
    }

    public function test_sem_registrado_recebe_422_documentos_ausentes_e_nao_chama_ia(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $ato = $this->ato($sociedade);
        $this->anexarMinuta($ato, ['Cláusula única.']);
        Sanctum::actingAs($this->owner($empresa));

        Http::fake();

        $resposta = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa));

        $resposta->assertStatus(422)
            ->assertJsonPath('codigo', 'documentos_ausentes')
            ->assertJsonPath('sem_minuta', false)
            ->assertJsonPath('sem_registrado', true);

        Http::assertNothingSent();
        $this->assertSame(0, AtoConferencia::count());
    }

    // ------------------------------------------------------ PDF sem texto (caso comum)

    /**
     * O caso comum: o registrado que volta da junta comercial e um PDF
     * digitalizado, sem camada de texto. A decisao desta tarefa e cair no
     * `analisarDocumento` -- dentro do MESMO `IaExecutor`, uma chamada so, com
     * o texto da minuta embutido no prompt.
     */
    public function test_registrado_pdf_sem_texto_extraivel_manda_o_arquivo_a_ia_numa_chamada_so(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $ato = $this->ato($sociedade);
        $this->anexarMinuta($ato, ['CLÁUSULA PRIMEIRA - Da sede: Rua Nova das Palmeiras, 500.']);
        $this->anexarRegistrado($ato, $this->bytesDePdfSemCamadaDeTexto(), 'pdf', 'application/pdf');
        Sanctum::actingAs($this->owner($empresa));

        $this->fakeJson($this->respostaConferenciaValida());

        $resposta = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa));

        $resposta->assertStatus(201);

        Http::assertSentCount(1);

        $conferencia = AtoConferencia::first();
        $this->assertSame(AtoConferencia::BASE_TEXTO_EXTRAIDO, $conferencia->base_minuta);
        $this->assertSame(AtoConferencia::BASE_DOCUMENTO_ENVIADO, $conferencia->base_registrado);
        $this->assertNotNull($conferencia->ia_consumo_id);

        // A chamada mandou o arquivo (o content da mensagem e um array com
        // bloco `file`, nao uma string de prompt simples).
        Http::assertSent(function ($request) {
            $conteudo = $request->data()['messages'][1]['content'] ?? null;

            return is_array($conteudo) && collect($conteudo)->contains(fn ($bloco) => ($bloco['type'] ?? null) === 'file');
        });
    }

    /**
     * O mesmo caminho de arquivo, com o provedor recusando: 422 explicando o
     * que fazer, nunca 500 com stack trace expondo caminho do servidor.
     */
    public function test_provedor_recusa_o_arquivo_da_conferencia_e_o_usuario_recebe_422_e_nao_500(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $ato = $this->ato($sociedade);
        $this->anexarMinuta($ato, ['CLÁUSULA PRIMEIRA - Da sede: Rua Nova das Palmeiras, 500.']);
        $this->anexarRegistrado($ato, $this->bytesDePdfSemCamadaDeTexto(), 'pdf', 'application/pdf');
        Sanctum::actingAs($this->owner($empresa));

        Http::fake(['*/chat/completions' => Http::response([
            'error' => ['message' => 'Invalid file format.', 'type' => 'invalid_request_error'],
        ], 400)]);

        $resposta = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa));

        $resposta->assertStatus(422)
            ->assertJsonPath('codigo', 'documento_ilegivel')
            ->assertJsonPath('papel', AtoDocumento::PAPEL_REGISTRADO);

        $this->assertStringNotContainsString('/', (string) $resposta->json('message'));
        $this->assertNull($resposta->json('trace'));
        $this->assertSame(0, AtoConferencia::count());
        $this->assertSame(0, IaConsumo::where('empresa_id', $empresa->id)->count());
    }

    /**
     * Quando NEM minuta NEM registrado tem texto extraivel, a conferencia
     * recusa em vez de mandar dois arquivos a IA (o que dobraria o custo da
     * chamada mais cara do sistema) -- julgamento explicito desta tarefa.
     */
    public function test_quando_os_dois_papeis_nao_tem_texto_extraivel_recusa_sem_chamar_ia(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        $sociedade = $this->criarSociedade($empresa);
        $ato = $this->ato($sociedade);

        $caminhoMinuta = "documentos/{$empresa->id}/minuta_escaneada_" . uniqid() . '.pdf';
        Storage::disk('public')->put($caminhoMinuta, $this->bytesDePdfSemCamadaDeTexto());
        $documentoMinuta = Documento::create([
            'empresa_id' => $empresa->id,
            'titulo' => 'Minuta escaneada',
            'status' => Documento::STATUS_RASCUNHO,
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminhoMinuta,
            'tamanho_arquivo' => Storage::disk('public')->size($caminhoMinuta),
            'versao' => 1,
        ]);
        AtoDocumento::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'papel' => AtoDocumento::PAPEL_MINUTA,
            'documento_id' => $documentoMinuta->id,
            'nome_original' => $documentoMinuta->titulo,
            'versao' => 1,
        ]);

        $this->anexarRegistrado($ato, $this->bytesDePdfSemCamadaDeTexto(), 'pdf', 'application/pdf');
        Sanctum::actingAs($this->owner($empresa));

        Http::fake();

        $resposta = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa));

        $resposta->assertStatus(422)->assertJsonPath('codigo', 'base_documental_indisponivel');

        Http::assertNothingSent();
        $this->assertSame(0, AtoConferencia::count());
    }

    // ------------------------------------------------------ ruído (achado N3)

    /**
     * O achado N3, metade um: campo cuja BASE está vazia não vira divergência
     * estruturada. Sem valor na base não há contra o que comparar -- o campo
     * divergiria de qualquer coisa que o documento dissesse, e o que está
     * sendo relatado é falta de dado nosso, não erro do órgão de registro.
     *
     * Ele não some: vai para `diferencas_ignoradas`, com o motivo.
     */
    public function test_campo_com_base_vazia_nao_vira_divergencia_estruturada(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        [, $ato] = $this->cenarioCompleto($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $this->fakeJson([
            'resumo' => 'Conferido.',
            'divergencias_texto' => [],
            'divergencias_estruturadas' => [
                [
                    'campo' => 'endereco',
                    'valor_registrado' => 'Rua Nova das Palmeiras, 550',
                    'valor_base' => 'Avenida Paulista, 1000',
                    'comentario' => 'Endereço não confere.',
                ],
                [
                    'campo' => 'nome_fantasia',
                    'valor_registrado' => 'Alfa Comércio',
                    // A base não tem o dado -- divergiria de qualquer coisa.
                    'valor_base' => '',
                    'comentario' => 'Nome fantasia não confere.',
                ],
            ],
        ]);

        $resposta = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa));

        $resposta->assertStatus(201)
            ->assertJsonCount(1, 'conferencia.divergencias_estruturadas')
            ->assertJsonPath('conferencia.divergencias_estruturadas.0.campo', 'endereco')
            ->assertJsonPath('conferencia.tem_divergencia_estruturada', true)
            // Não some: fica na lista separada, com o motivo.
            ->assertJsonCount(1, 'conferencia.diferencas_ignoradas')
            ->assertJsonPath('conferencia.diferencas_ignoradas.0.campo', 'nome_fantasia')
            ->assertJsonPath('conferencia.diferencas_ignoradas.0.motivo', AtoConferencia::MOTIVO_CAMPO_SEM_BASE)
            ->assertJsonPath('conferencia.diferencas_ignoradas.0.lista', 'divergencias_estruturadas');

        $conferencia = AtoConferencia::first();
        $this->assertCount(1, $conferencia->divergencias_estruturadas);
        $this->assertCount(1, $conferencia->diferencas_ignoradas);
    }

    /**
     * O achado N3, metade dois: a diferença natural entre uma minuta completa
     * e um documento de alteração ("As demais cláusulas permanecem
     * inalteradas") não é divergência de texto -- é a forma normal do
     * instrumento. A divergência real do mesmo lote continua apontada.
     */
    public function test_ratificacao_das_demais_clausulas_nao_vira_divergencia_de_texto(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        [, $ato] = $this->cenarioCompleto($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $this->fakeJson([
            'resumo' => 'O registrado mudou o número da sede.',
            'divergencias_texto' => [
                // A real: 500 na minuta, 550 no registrado.
                [
                    'trecho_minuta' => 'sede na Rua Nova das Palmeiras, 500',
                    'trecho_registrado' => 'sede na Rua Nova das Palmeiras, 550',
                    'comentario' => 'O número do endereço veio diferente.',
                ],
                // O ruído visto em staging.
                [
                    'trecho_minuta' => 'CLÁUSULA QUARTA - OBJETO SOCIAL: a sociedade tem por objeto o comércio '
                        . 'varejista de peças e acessórios, a prestação de serviços de manutenção e a '
                        . 'importação dos produtos que comercializa.',
                    'trecho_registrado' => 'As demais cláusulas permanecem inalteradas.',
                    'comentario' => 'O registrado não reproduz a cláusula quarta.',
                ],
            ],
            'divergencias_estruturadas' => [],
        ]);

        $resposta = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa));

        $resposta->assertStatus(201)
            ->assertJsonCount(1, 'conferencia.divergencias_texto')
            ->assertJsonPath('conferencia.divergencias_texto.0.trecho_registrado', 'sede na Rua Nova das Palmeiras, 550')
            ->assertJsonCount(1, 'conferencia.diferencas_ignoradas')
            ->assertJsonPath('conferencia.diferencas_ignoradas.0.motivo', AtoConferencia::MOTIVO_DIFERENCA_DE_ALTERACAO)
            ->assertJsonPath('conferencia.diferencas_ignoradas.0.lista', 'divergencias_texto');

        $conferencia = AtoConferencia::first();
        $this->assertCount(1, $conferencia->divergencias_texto);
        $this->assertStringContainsString(
            'demais',
            $conferencia->diferencas_ignoradas[0]['trecho_registrado'],
        );
    }

    /**
     * O caso visto na segunda verificação em staging: o filtro esvaziou a
     * lista de divergências estruturadas e o `resumo` -- prosa escrita pelo
     * modelo ANTES do filtro -- continuava afirmando "divergência estruturada
     * também no endereço em relação à base".
     *
     * Resumo e listas não podem divergir: quem lê o resumo ficaria procurando
     * abaixo dele uma divergência que não existe em lugar nenhum.
     */
    public function test_resumo_nao_pode_afirmar_divergencia_que_o_filtro_tirou(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        [, $ato] = $this->cenarioCompleto($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $this->fakeJson([
            'resumo' => 'Comparação entre documento registrado e minuta revela alteração de endereço na '
                . 'cláusula primeira. Divergência estruturada também no endereço em relação à base.',
            'divergencias_texto' => [
                [
                    'trecho_minuta' => 'sede na Rua Nova das Palmeiras, 500',
                    'trecho_registrado' => 'sede na Rua Nova das Palmeiras, 550',
                    'comentario' => 'O número do endereço veio diferente.',
                ],
            ],
            'divergencias_estruturadas' => [
                [
                    'campo' => 'endereco',
                    'valor_registrado' => 'Rua Nova das Palmeiras, 550',
                    // A base não tem o dado: o filtro tira este item da lista.
                    'valor_base' => '',
                    'comentario' => 'Endereço não confere com a base.',
                ],
            ],
        ]);

        $resposta = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa));

        $resposta->assertStatus(201)
            ->assertJsonCount(0, 'conferencia.divergencias_estruturadas')
            ->assertJsonPath('conferencia.tem_divergencia_estruturada', false)
            ->assertJsonCount(1, 'conferencia.diferencas_ignoradas');

        $resumo = (string) $resposta->json('conferencia.resumo');

        // A prosa velha não sobrevive ao filtro...
        $this->assertStringNotContainsString('Divergência estruturada também', $resumo);
        // ...e o que ficou no lugar é contado das listas finais.
        $this->assertStringContainsString('1 divergência de texto', $resumo);
        $this->assertStringContainsString('nenhuma divergência em campo estruturado', $resumo);
        $this->assertStringContainsString('campo sem valor na base', $resumo);

        // A resposta original continua inteira para auditoria.
        $conferencia = AtoConferencia::first();
        $this->assertStringContainsString(
            'Divergência estruturada também',
            json_decode($conferencia->resposta_crua, true)['resumo'],
        );
        $this->assertSame($resumo, $conferencia->resumo);
    }

    /** Sem nada filtrado -- o caso comum -- o resumo do modelo passa intacto. */
    public function test_resumo_do_modelo_passa_intacto_quando_o_filtro_nao_tira_nada(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        [, $ato] = $this->cenarioCompleto($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $conteudo = $this->respostaConferenciaValida();
        $this->fakeJson($conteudo);

        $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa))
            ->assertStatus(201)
            ->assertJsonCount(0, 'conferencia.diferencas_ignoradas')
            ->assertJsonPath('conferencia.resumo', $conteudo['resumo']);
    }

    /**
     * A guarda do filtro de texto: cláusula ALTERADA que sumiu do registrado
     * continua sendo divergência. O reconhecimento só vale para a frase curta
     * de ratificação, não para qualquer texto que cite "as demais cláusulas".
     */
    public function test_clausula_ausente_no_registrado_continua_sendo_divergencia(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        [, $ato] = $this->cenarioCompleto($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $this->fakeJson([
            'resumo' => 'O registrado não trouxe a cláusula do capital.',
            'divergencias_texto' => [
                [
                    'trecho_minuta' => 'CLÁUSULA TERCEIRA - Do capital social: o capital passa a ser de R$ 200.000,00.',
                    'trecho_registrado' => 'CLÁUSULA TERCEIRA - Do capital social: o capital permanece em R$ 100.000,00, '
                        . 'e as demais cláusulas do contrato seguem a redação anterior, sem qualquer alteração de valor.',
                    'comentario' => 'O capital registrado não é o aprovado na minuta.',
                ],
            ],
            'divergencias_estruturadas' => [],
        ]);

        $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa))
            ->assertStatus(201)
            ->assertJsonCount(1, 'conferencia.divergencias_texto')
            ->assertJsonCount(0, 'conferencia.diferencas_ignoradas');
    }

    // ------------------------------------------------------ resposta invalida

    public function test_json_quebrado_grava_conferencia_invalida_com_a_chamada_ja_paga(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        [, $ato] = $this->cenarioCompleto($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $this->fakeTextoCru('Claro! Os documentos parecem iguais, mas não vou usar JSON desta vez.');

        $resposta = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa));

        $resposta->assertStatus(422)->assertJsonPath('codigo', 'resposta_ia_invalida');

        $conferenciaId = $resposta->json('conferencia_id');
        $this->assertNotNull($conferenciaId);

        $conferencia = AtoConferencia::find($conferenciaId);
        $this->assertSame(AtoConferencia::STATUS_INVALIDA, $conferencia->status);
        $this->assertStringContainsString('não vou usar JSON', $conferencia->resposta_crua);
        $this->assertNull($conferencia->resumo);
        $this->assertNull($conferencia->divergencias_texto);
        $this->assertNotEmpty($conferencia->erros);

        // A chamada foi paga mesmo assim.
        $this->assertNotNull($conferencia->ia_consumo_id);
        $this->assertSame(1, IaConsumo::where('empresa_id', $empresa->id)->count());

        // E o status do ato continua intacto -- ate resposta invalida nao mexe em nada alem da propria linha.
        $this->assertSame(AtoSocietario::STATUS_REGISTRADO, $ato->fresh()->status);
    }

    /**
     * Resposta cortada no teto de tokens tem código próprio: a causa é
     * tamanho, não formato, e meia conferência gravada como válida esconderia
     * as divergências que ficaram depois do corte.
     */
    public function test_resposta_truncada_no_limite_de_tokens_tem_codigo_proprio(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        [, $ato] = $this->cenarioCompleto($empresa);
        Sanctum::actingAs($this->owner($empresa));

        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [[
                'message' => ['content' => '{"resumo":"O registrado mudou o número da sede","divergencias_texto":[{"trecho_minuta":"Rua Nova das Palmeir'],
                'finish_reason' => 'length',
            ]],
            'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 256],
            'model' => 'gpt-4o',
        ])]);

        $resposta = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa));

        $resposta->assertStatus(422)
            ->assertJsonPath('codigo', 'resposta_ia_truncada')
            ->assertJsonPath('motivo', 'limite_de_tokens');

        $conferencia = AtoConferencia::find($resposta->json('conferencia_id'));
        $this->assertSame(AtoConferencia::STATUS_INVALIDA, $conferencia->status);
        $this->assertStringContainsString('limite de tokens', $conferencia->erros[0]);
        $this->assertNull($conferencia->divergencias_texto);
        $this->assertNotNull($conferencia->ia_consumo_id);
    }

    /** O teto de tokens da conferência vem da ação, não do valor único da config (que `habilitarIa` grava em 4096). */
    public function test_o_teto_de_tokens_da_conferencia_vem_da_acao(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        [, $ato] = $this->cenarioCompleto($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $this->fakeJson($this->respostaConferenciaValida());

        $daAcao = (int) config('ia.max_tokens_por_acao.societario_conferir_registro');
        $this->assertGreaterThan(4096, $daAcao);

        $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa))->assertStatus(201);

        Http::assertSent(fn ($request) => ($request->data()['max_completion_tokens'] ?? null) === $daAcao);
    }

    // ------------------------------------------------------ gate e escopo

    public function test_conferir_sem_a_habilidade_societario_editar_recebe_403(): void
    {
        $empresa = $this->criarEmpresa();
        $this->habilitarIa($empresa);
        [, $ato] = $this->cenarioCompleto($empresa);
        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar']));

        Http::fake();

        $resposta = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresa));

        $resposta->assertStatus(403);
        Http::assertNothingSent();
        $this->assertSame(0, AtoConferencia::count());
    }

    public function test_ato_de_outra_empresa_recebe_404_ao_conferir(): void
    {
        $empresaA = $this->criarEmpresa();
        $this->habilitarIa($empresaA);
        [, $ato] = $this->cenarioCompleto($empresaA);

        $empresaB = $this->criarEmpresa();
        Sanctum::actingAs($this->owner($empresaB));

        Http::fake();

        $resposta = $this->postJson(self::BASE . "/atos/{$ato->id}/conferir", [], $this->cabecalho($empresaB));

        $resposta->assertStatus(404);
        Http::assertNothingSent();
    }
}
