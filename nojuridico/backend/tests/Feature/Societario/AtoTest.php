<?php

namespace Tests\Feature\Societario;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Parte;
use App\Models\Societario\AtoDocumento;
use App\Models\Societario\AtoEvento;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\Sociedade;
use App\Models\Societario\VersaoSocietaria;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tarefa 4 da fatia A: o ato societario -- CRUD, workflow com guardas,
 * documentos por papel e trilha append-only.
 *
 * Cobre os criterios 10 (numeracao por empresa e `ordem` por sociedade),
 * 11 (transicao so para o vizinho na ordem; `registrado` exige data e
 * documento; `concluido` nunca por transicao), 12 (hash SHA-256 e versao do
 * upload, com o anterior preservado), 13 (a minuta tem DOIS caminhos: VINCULO
 * de um Documento do modulo Documentos, da MESMA empresa -- editavel, com
 * OnlyOffice e assinatura --, ou UPLOAD de um arquivo externo -- so leitura,
 * sem Documento por tras --, e os dois coexistem versionando juntos), 14
 * (cancelamento com motivo, que trava o workflow, e ato concluido que nao
 * cancela) e 20 (todo passo grava evento com o usuario), alem do gate de
 * `societario.aprovar_minutas`.
 */
class AtoTest extends TestCase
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

    private function criarSociedade(Empresa $empresa, string $nome = 'Alfa Ltda', string $documento = '11222333000181'): Sociedade
    {
        $parte = Parte::forceCreate([
            'empresa_id' => $empresa->id,
            'tipo' => 'pj',
            'documento' => $documento,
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

    private function criarAto(Sociedade $s, array $extra = []): AtoSocietario
    {
        return AtoSocietario::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'tipo_ato' => AtoSocietario::TIPO_ALTERACAO_CONTRATUAL,
            'titulo' => 'Alteracao contratual',
            ...$extra,
        ]);
    }

    /**
     * Coloca o ato num estado do fluxo SEM passar pelo workflow -- e como o
     * teste monta o cenario de partida (inclusive `concluido`, que a T5 e a
     * unica autorizada a produzir de verdade).
     */
    private function forcarStatus(AtoSocietario $ato, string $status): AtoSocietario
    {
        $ato->forceFill(['status' => $status])->save();

        return $ato->refresh();
    }

    private function anexarDocumento(AtoSocietario $ato, string $papel, int $versao = 1): AtoDocumento
    {
        return AtoDocumento::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'papel' => $papel,
            'arquivo' => "societario/{$ato->sociedade_id}/{$ato->id}/{$papel}_v{$versao}.pdf",
            'nome_original' => "{$papel}.pdf",
            'mime' => 'application/pdf',
            'tamanho' => 10,
            'versao' => $versao,
            'origem' => AtoDocumento::ORIGEM_UPLOAD,
        ]);
    }

    private function pdf(string $nome = 'contrato.pdf', int $kb = 40): UploadedFile
    {
        return UploadedFile::fake()->create($nome, $kb, 'application/pdf');
    }

    // ---------------------------------------------------------------- gates

    public function test_listar_atos_sem_visualizar_recebe_403(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        Sanctum::actingAs($this->usuarioCom($empresa, ['partes.visualizar']));

        $this->getJson(self::BASE."/sociedades/{$alfa->id}/atos", $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.visualizar');
    }

    public function test_criar_ato_sem_editar_recebe_403(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar']));

        $this->postJson(self::BASE."/sociedades/{$alfa->id}/atos", [
            'tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO,
            'titulo' => 'Constituicao',
        ], $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.editar');
    }

    /**
     * Mandar a minuta para assinatura e o unico passo do fluxo que exige
     * habilidade EXTRA: quem edita o ato prepara a minuta, mas so quem aprova
     * minutas decide que ela esta pronta para virar documento assinado.
     */
    public function test_aguardando_assinatura_exige_habilidade_de_aprovar_minutas(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->forcarStatus($this->criarAto($alfa), AtoSocietario::STATUS_EM_REVISAO);

        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar', 'societario.editar']));

        $this->postJson(self::BASE."/atos/{$ato->id}/transicao", [
            'para' => AtoSocietario::STATUS_AGUARDANDO_ASSINATURA,
        ], $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.aprovar_minutas');

        $this->assertSame(AtoSocietario::STATUS_EM_REVISAO, $ato->refresh()->status);

        Sanctum::actingAs($this->usuarioCom($empresa, [
            'societario.visualizar', 'societario.editar', 'societario.aprovar_minutas',
        ]));

        $this->postJson(self::BASE."/atos/{$ato->id}/transicao", [
            'para' => AtoSocietario::STATUS_AGUARDANDO_ASSINATURA,
        ], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('ato.status', AtoSocietario::STATUS_AGUARDANDO_ASSINATURA);
    }

    public function test_demais_transicoes_nao_exigem_aprovar_minutas(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);

        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar', 'societario.editar']));

        $this->postJson(self::BASE."/atos/{$ato->id}/transicao", [
            'para' => AtoSocietario::STATUS_EM_PREPARACAO,
        ], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('ato.status', AtoSocietario::STATUS_EM_PREPARACAO);
    }

    // --------------------------------------------- criterio 10: numeracao

    public function test_numeracao_e_sequencial_por_empresa_e_a_ordem_por_sociedade(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $beta = $this->criarSociedade($empresa, 'Beta Ltda', '22333444000199');
        Sanctum::actingAs($this->owner($empresa));

        $ano = now()->year;

        $primeiro = $this->postJson(self::BASE."/sociedades/{$alfa->id}/atos", [
            'tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO,
            'titulo' => 'Constituicao da Alfa',
        ], $this->cabecalho($empresa))->assertStatus(201);

        $primeiro->assertJsonPath('ato.numero', "ATO-{$ano}-0001");
        $primeiro->assertJsonPath('ato.ordem', 1);
        $primeiro->assertJsonPath('ato.status', AtoSocietario::STATUS_RASCUNHO);

        $segundo = $this->postJson(self::BASE."/sociedades/{$alfa->id}/atos", [
            'tipo_ato' => AtoSocietario::TIPO_ALTERACAO_CONTRATUAL,
            'titulo' => '1a alteracao',
        ], $this->cabecalho($empresa))->assertStatus(201);

        $segundo->assertJsonPath('ato.numero', "ATO-{$ano}-0002");
        $segundo->assertJsonPath('ato.ordem', 2);

        // A numeracao e da EMPRESA; a ordem e da SOCIEDADE e recomeca em 1.
        $daBeta = $this->postJson(self::BASE."/sociedades/{$beta->id}/atos", [
            'tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO,
            'titulo' => 'Constituicao da Beta',
        ], $this->cabecalho($empresa))->assertStatus(201);

        $daBeta->assertJsonPath('ato.numero', "ATO-{$ano}-0003");
        $daBeta->assertJsonPath('ato.ordem', 1);

        // Outra empresa recomeca a numeracao.
        $outra = $this->criarEmpresa();
        $gama = $this->criarSociedade($outra, 'Gama Ltda', '33444555000188');
        Sanctum::actingAs($this->owner($outra));

        $this->postJson(self::BASE."/sociedades/{$gama->id}/atos", [
            'tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO,
            'titulo' => 'Constituicao da Gama',
        ], $this->cabecalho($outra))
            ->assertStatus(201)
            ->assertJsonPath('ato.numero', "ATO-{$ano}-0001");
    }

    public function test_ato_nasce_em_rascunho_com_a_versao_vigente_como_base_e_evento_criado(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $atoAntigo = $this->criarAto($alfa, ['titulo' => 'Constituicao']);

        $historica = VersaoSocietaria::create([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $alfa->id,
            'numero' => 1,
            'ato_id' => $atoAntigo->id,
            'situacao' => VersaoSocietaria::SITUACAO_HISTORICA,
            'vigente_desde' => '2020-01-01',
            'vigente_ate' => '2023-01-01',
        ]);
        $vigente = VersaoSocietaria::create([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $alfa->id,
            'numero' => 2,
            'ato_id' => $atoAntigo->id,
            'situacao' => VersaoSocietaria::SITUACAO_VIGENTE,
            'vigente_desde' => '2023-01-01',
        ]);

        $user = $this->owner($empresa);
        Sanctum::actingAs($user);

        $resposta = $this->postJson(self::BASE."/sociedades/{$alfa->id}/atos", [
            'tipo_ato' => AtoSocietario::TIPO_ALTERACAO_CONTRATUAL,
            'titulo' => '2a alteracao',
            'descricao' => 'Mudanca de endereco',
            'data_assinatura' => '2026-02-01',
        ], $this->cabecalho($empresa))->assertStatus(201);

        $resposta->assertJsonPath('ato.status', AtoSocietario::STATUS_RASCUNHO);
        $resposta->assertJsonPath('ato.versao_base_id', $vigente->id);
        $this->assertNotSame($historica->id, $resposta->json('ato.versao_base_id'));

        $ato = AtoSocietario::find($resposta->json('ato.id'));
        $this->assertSame($user->id, $ato->criado_por);

        $evento = $ato->eventos()->first();
        $this->assertSame(AtoEvento::EVENTO_CRIADO, $evento->tipo_evento);
        $this->assertSame($user->id, $evento->user_id);
    }

    public function test_sociedade_sem_versao_cria_ato_com_versao_base_nula(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson(self::BASE."/sociedades/{$alfa->id}/atos", [
            'tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO,
            'titulo' => 'Constituicao',
        ], $this->cabecalho($empresa))
            ->assertStatus(201)
            ->assertJsonPath('ato.versao_base_id', null);
    }

    // ------------------------------------------- criterio 11: workflow

    public function test_transicao_fora_da_ordem_e_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson(self::BASE."/atos/{$ato->id}/transicao", [
            'para' => AtoSocietario::STATUS_ASSINADO,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'transicao_invalida');

        $this->assertSame(AtoSocietario::STATUS_RASCUNHO, $ato->refresh()->status);
    }

    public function test_transicao_anda_um_passo_para_frente_e_volta_um_passo(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson(self::BASE."/atos/{$ato->id}/transicao", [
            'para' => AtoSocietario::STATUS_EM_PREPARACAO,
        ], $this->cabecalho($empresa))->assertStatus(200);

        $this->postJson(self::BASE."/atos/{$ato->id}/transicao", [
            'para' => AtoSocietario::STATUS_EM_REVISAO,
        ], $this->cabecalho($empresa))->assertStatus(200);

        // Voltar um passo e permitido: revisao pode devolver o ato para preparo.
        $this->postJson(self::BASE."/atos/{$ato->id}/transicao", [
            'para' => AtoSocietario::STATUS_EM_PREPARACAO,
            'motivo' => 'Faltou clausula de quorum',
        ], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('ato.status', AtoSocietario::STATUS_EM_PREPARACAO);
    }

    public function test_registrado_exige_data_de_registro_e_documento_registrado(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->forcarStatus($this->criarAto($alfa), AtoSocietario::STATUS_AGUARDANDO_REGISTRO);
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson(self::BASE."/atos/{$ato->id}/transicao", [
            'para' => AtoSocietario::STATUS_REGISTRADO,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'data_registro_ausente');

        $ato->forceFill(['data_registro' => '2026-03-10'])->save();

        // Com a data, mas ainda sem o documento que prova o registro.
        $this->postJson(self::BASE."/atos/{$ato->id}/transicao", [
            'para' => AtoSocietario::STATUS_REGISTRADO,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'documento_registrado_ausente');

        // Um documento de outro papel nao serve.
        $this->anexarDocumento($ato, AtoDocumento::PAPEL_ASSINADO);

        $this->postJson(self::BASE."/atos/{$ato->id}/transicao", [
            'para' => AtoSocietario::STATUS_REGISTRADO,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'documento_registrado_ausente');

        $this->anexarDocumento($ato, AtoDocumento::PAPEL_REGISTRADO);

        $this->postJson(self::BASE."/atos/{$ato->id}/transicao", [
            'para' => AtoSocietario::STATUS_REGISTRADO,
        ], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('ato.status', AtoSocietario::STATUS_REGISTRADO);
    }

    public function test_concluido_por_transicao_direta_e_422_porque_so_a_validacao_conclui(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->forcarStatus($this->criarAto($alfa), AtoSocietario::STATUS_REGISTRADO);
        Sanctum::actingAs($this->owner($empresa));

        $resposta = $this->postJson(self::BASE."/atos/{$ato->id}/transicao", [
            'para' => AtoSocietario::STATUS_CONCLUIDO,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'transicao_invalida');

        $this->assertStringContainsString('valida', mb_strtolower((string) $resposta->json('message')));
        $this->assertSame(AtoSocietario::STATUS_REGISTRADO, $ato->refresh()->status);
    }

    public function test_cancelado_nao_se_alcanca_por_transicao(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson(self::BASE."/atos/{$ato->id}/transicao", [
            'para' => AtoSocietario::STATUS_CANCELADO,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'transicao_invalida');

        $this->assertSame(AtoSocietario::STATUS_RASCUNHO, $ato->refresh()->status);
    }

    public function test_ato_concluido_nao_transiciona_para_lugar_nenhum(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->forcarStatus($this->criarAto($alfa), AtoSocietario::STATUS_CONCLUIDO);
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson(self::BASE."/atos/{$ato->id}/transicao", [
            'para' => AtoSocietario::STATUS_REGISTRADO,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'transicao_invalida');

        $this->assertSame(AtoSocietario::STATUS_CONCLUIDO, $ato->refresh()->status);
    }

    // ------------------------------------------- criterio 12: documentos

    public function test_upload_grava_hash_versao_e_o_arquivo_no_disco(): void
    {
        Storage::fake('public');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        $user = $this->owner($empresa);
        Sanctum::actingAs($user);

        $arquivo = $this->pdf('registro-junta.pdf');
        $esperado = hash_file('sha256', $arquivo->getRealPath());

        $resposta = $this->post(self::BASE."/atos/{$ato->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_REGISTRADO,
            'arquivo' => $arquivo,
        ], $this->cabecalho($empresa))->assertStatus(201);

        $resposta->assertJsonPath('documento.papel', AtoDocumento::PAPEL_REGISTRADO);
        $resposta->assertJsonPath('documento.versao', 1);
        $resposta->assertJsonPath('documento.origem', AtoDocumento::ORIGEM_UPLOAD);
        $resposta->assertJsonPath('documento.hash_sha256', $esperado);
        $resposta->assertJsonPath('documento.nome_original', 'registro-junta.pdf');
        $resposta->assertJsonPath('documento.uploaded_by.id', $user->id);

        $registro = AtoDocumento::find($resposta->json('documento.id'));
        $this->assertSame(64, strlen($registro->hash_sha256));
        $this->assertStringStartsWith("societario/{$alfa->id}/{$ato->id}/", $registro->arquivo);
        $this->assertStringContainsString('registrado_v1_', $registro->arquivo);
        Storage::disk('public')->assertExists($registro->arquivo);

        $evento = $ato->eventos()->where('tipo_evento', AtoEvento::EVENTO_DOCUMENTO_ANEXADO)->first();
        $this->assertNotNull($evento);
        $this->assertSame($user->id, $evento->user_id);
        $this->assertSame(AtoDocumento::PAPEL_REGISTRADO, $evento->dados['papel']);
        $this->assertSame(1, $evento->dados['versao']);
    }

    public function test_segundo_upload_do_mesmo_papel_vira_versao_2_e_o_anterior_permanece(): void
    {
        Storage::fake('public');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        Sanctum::actingAs($this->owner($empresa));

        $primeiro = $this->post(self::BASE."/atos/{$ato->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_REGISTRADO,
            'arquivo' => $this->pdf('v1.pdf'),
        ], $this->cabecalho($empresa))->assertStatus(201);

        $segundo = $this->post(self::BASE."/atos/{$ato->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_REGISTRADO,
            'arquivo' => $this->pdf('v2.pdf', 60),
        ], $this->cabecalho($empresa))->assertStatus(201);

        $segundo->assertJsonPath('documento.versao', 2);

        // O anterior nao foi substituido: continua no banco e no disco.
        $antigo = AtoDocumento::find($primeiro->json('documento.id'));
        $this->assertNotNull($antigo);
        $this->assertSame(1, $antigo->versao);
        Storage::disk('public')->assertExists($antigo->arquivo);
        $this->assertSame(2, $ato->documentos()->doPapel(AtoDocumento::PAPEL_REGISTRADO)->count());

        // O papel de outro documento tem contagem propria.
        $anexo = $this->post(self::BASE."/atos/{$ato->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_ANEXO,
            'arquivo' => $this->pdf('procuracao.pdf'),
        ], $this->cabecalho($empresa))->assertStatus(201);

        $anexo->assertJsonPath('documento.versao', 1);
    }

    public function test_upload_recusa_arquivo_grande_demais_e_tipo_nao_permitido(): void
    {
        Storage::fake('public');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        Sanctum::actingAs($this->owner($empresa));

        $this->post(self::BASE."/atos/{$ato->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_ANEXO,
            'arquivo' => UploadedFile::fake()->create('gigante.pdf', 26 * 1024, 'application/pdf'),
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('arquivo');

        $this->post(self::BASE."/atos/{$ato->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_ANEXO,
            'arquivo' => UploadedFile::fake()->create('planilha.xlsx', 10, 'application/vnd.ms-excel'),
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('arquivo');

        // `minuta` TAMBEM entra por upload agora (minuta externa) -- mas continua
        // com o mesmo porteiro de tipo dos demais papeis.
        $this->post(self::BASE."/atos/{$ato->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_MINUTA,
            'arquivo' => UploadedFile::fake()->create('planilha.xlsx', 10, 'application/vnd.ms-excel'),
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('arquivo');

        // Papel que nao existe continua 422 em `papel`.
        $this->post(self::BASE."/atos/{$ato->id}/documentos", [
            'papel' => 'rascunho',
            'arquivo' => $this->pdf(),
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('papel');

        $this->assertSame(0, $ato->documentos()->count());
    }

    /**
     * O porteiro da quota tambem vale aqui.
     *
     * 69e6a69 fez o documento de ato CONTAR no medidor de armazenamento da
     * empresa, mas a rota que o grava nunca chamou `verificarEspacoDisponivel`:
     * o arquivo pesava na quota e nao passava por ela. E a mesma assimetria que
     * aquele commit fechou do lado do anexo de notificacao.
     *
     * O estouro aqui vem dos PROPRIOS documentos de ato -- versoes anteriores,
     * que o modulo nunca apaga. Recusado, nada e gravado: nem linha, nem evento,
     * nem arquivo no disco.
     */
    public function test_upload_com_quota_estourada_e_recusado_sem_gravar_nada(): void
    {
        Storage::fake('public');

        $empresa = $this->criarEmpresa();
        $empresa->update(['limite_armazenamento_gb_customizado' => 1]);
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        Sanctum::actingAs($this->owner($empresa));

        // Sem documento, modelo, certidao ou procuracao: o limite foi todo
        // consumido pelas versoes ja anexadas a este mesmo ato.
        AtoDocumento::create([
            'empresa_id' => $empresa->id,
            'ato_id' => $ato->id,
            'papel' => AtoDocumento::PAPEL_REGISTRADO,
            'arquivo' => "societario/{$alfa->id}/{$ato->id}/registrado_v1.pdf",
            'nome_original' => 'registrado.pdf',
            'mime' => 'application/pdf',
            'tamanho' => 2 * 1024 * 1024 * 1024,
            'versao' => 1,
            'origem' => AtoDocumento::ORIGEM_UPLOAD,
        ]);

        $this->post(self::BASE."/atos/{$ato->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_REGISTRADO,
            'arquivo' => $this->pdf('registro-junta.pdf'),
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains((string) $m, 'Limite de armazenamento atingido'));

        $this->assertSame(1, $ato->documentos()->count());
        $this->assertSame(0, $ato->eventos()->where('tipo_evento', AtoEvento::EVENTO_DOCUMENTO_ANEXADO)->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_upload_em_ato_concluido_ou_cancelado_e_422(): void
    {
        Storage::fake('public');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $concluido = $this->forcarStatus($this->criarAto($alfa), AtoSocietario::STATUS_CONCLUIDO);
        $this->post(self::BASE."/atos/{$concluido->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_ANEXO,
            'arquivo' => $this->pdf(),
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'ato_concluido');

        $cancelado = $this->forcarStatus($this->criarAto($alfa), AtoSocietario::STATUS_CANCELADO);
        $this->post(self::BASE."/atos/{$cancelado->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_ANEXO,
            'arquivo' => $this->pdf(),
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'ato_cancelado');

        $this->assertSame(0, AtoDocumento::count());
    }

    public function test_download_e_remocao_de_anexo(): void
    {
        Storage::fake('public');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        Sanctum::actingAs($this->owner($empresa));

        $anexo = $this->post(self::BASE."/atos/{$ato->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_ANEXO,
            'arquivo' => $this->pdf('procuracao.pdf'),
        ], $this->cabecalho($empresa))->assertStatus(201)->json('documento.id');

        $registrado = $this->post(self::BASE."/atos/{$ato->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_REGISTRADO,
            'arquivo' => $this->pdf('registro.pdf'),
        ], $this->cabecalho($empresa))->assertStatus(201)->json('documento.id');

        $this->get(self::BASE."/atos/{$ato->id}/documentos/{$anexo}/download", $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertDownload('procuracao.pdf');

        // So `anexo` sai: assinado e registrado sao prova do que aconteceu.
        $this->deleteJson(self::BASE."/atos/{$ato->id}/documentos/{$registrado}", [], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'papel_nao_removivel');

        $caminho = AtoDocumento::find($anexo)->arquivo;

        $this->deleteJson(self::BASE."/atos/{$ato->id}/documentos/{$anexo}", [], $this->cabecalho($empresa))
            ->assertStatus(200);

        $this->assertNull(AtoDocumento::find($anexo));
        Storage::disk('public')->assertMissing($caminho);
        $this->assertNotNull(
            $ato->eventos()->where('tipo_evento', AtoEvento::EVENTO_DOCUMENTO_REMOVIDO)->first()
        );
    }

    public function test_remover_anexo_de_ato_concluido_ou_cancelado_e_422(): void
    {
        Storage::fake('public');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        Sanctum::actingAs($this->owner($empresa));

        // O anexo entra enquanto o ato ainda esta aberto...
        $concluido = $this->criarAto($alfa);
        $doConcluido = $this->post(self::BASE."/atos/{$concluido->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_ANEXO,
            'arquivo' => $this->pdf('apoio.pdf'),
        ], $this->cabecalho($empresa))->assertStatus(201)->json('documento.id');

        $cancelado = $this->criarAto($alfa, ['titulo' => 'Outra alteracao']);
        $doCancelado = $this->post(self::BASE."/atos/{$cancelado->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_ANEXO,
            'arquivo' => $this->pdf('apoio2.pdf'),
        ], $this->cabecalho($empresa))->assertStatus(201)->json('documento.id');

        // ...e nao sai mais depois que o ato fecha.
        $this->forcarStatus($concluido, AtoSocietario::STATUS_CONCLUIDO);
        $this->forcarStatus($cancelado, AtoSocietario::STATUS_CANCELADO);

        $this->deleteJson(self::BASE."/atos/{$concluido->id}/documentos/{$doConcluido}", [], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'ato_concluido');

        $this->deleteJson(self::BASE."/atos/{$cancelado->id}/documentos/{$doCancelado}", [], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'ato_cancelado');

        foreach ([$doConcluido, $doCancelado] as $id) {
            $documento = AtoDocumento::find($id);
            $this->assertNotNull($documento);
            Storage::disk('public')->assertExists($documento->arquivo);
        }
    }

    public function test_extensao_do_arquivo_salvo_vem_do_mime_real_e_nao_do_nome(): void
    {
        Storage::fake('public');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        Sanctum::actingAs($this->owner($empresa));

        // O nome diz `.jpeg`, o conteudo e PDF: quem manda e o conteudo.
        $id = $this->post(self::BASE."/atos/{$ato->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_ANEXO,
            'arquivo' => UploadedFile::fake()->create('disfarcado.jpeg', 20, 'application/pdf'),
        ], $this->cabecalho($empresa))->assertStatus(201)->json('documento.id');

        $documento = AtoDocumento::find($id);
        $this->assertStringEndsWith('.pdf', $documento->arquivo);
        // O nome ORIGINAL e preservado como o usuario mandou -- e o que ele
        // reconhece na lista e o que desce no download.
        $this->assertSame('disfarcado.jpeg', $documento->nome_original);
        Storage::disk('public')->assertExists($documento->arquivo);

        $docx = $this->post(self::BASE."/atos/{$ato->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_ANEXO,
            'arquivo' => UploadedFile::fake()->create(
                'minuta',
                20,
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
            ),
        ], $this->cabecalho($empresa))->assertStatus(201)->json('documento.id');

        $this->assertStringEndsWith('.docx', AtoDocumento::find($docx)->arquivo);
    }

    // ---------------------------------------------- criterio 13: minuta

    public function test_minuta_vincula_documento_da_empresa_e_versiona(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        $user = $this->owner($empresa);
        Sanctum::actingAs($user);

        $documento = Documento::create([
            'empresa_id' => $empresa->id,
            'titulo' => 'Minuta da 2a alteracao',
            'status' => 'em_execucao',
            'tipo_arquivo' => 'docx',
            'arquivo_path' => "documentos/{$empresa->id}/minuta.docx",
        ]);

        $resposta = $this->postJson(self::BASE."/atos/{$ato->id}/minuta", [
            'documento_id' => $documento->id,
        ], $this->cabecalho($empresa))->assertStatus(201);

        $resposta->assertJsonPath('documento.papel', AtoDocumento::PAPEL_MINUTA);
        $resposta->assertJsonPath('documento.origem', AtoDocumento::ORIGEM_GERADO);
        $resposta->assertJsonPath('documento.documento_id', $documento->id);
        $resposta->assertJsonPath('documento.versao', 1);
        $resposta->assertJsonPath('documento.ativo', true);

        $evento = $ato->eventos()->where('tipo_evento', AtoEvento::EVENTO_MINUTA_VINCULADA)->first();
        $this->assertNotNull($evento);
        $this->assertSame($user->id, $evento->user_id);

        // Segunda minuta: historico, e a ativa passa a ser a de maior versao.
        $novo = Documento::create([
            'empresa_id' => $empresa->id,
            'titulo' => 'Minuta revisada',
            'status' => 'em_execucao',
            'tipo_arquivo' => 'docx',
            'arquivo_path' => "documentos/{$empresa->id}/minuta-v2.docx",
        ]);

        $this->postJson(self::BASE."/atos/{$ato->id}/minuta", [
            'documento_id' => $novo->id,
        ], $this->cabecalho($empresa))
            ->assertStatus(201)
            ->assertJsonPath('documento.versao', 2);

        $this->assertSame(2, $ato->documentos()->doPapel(AtoDocumento::PAPEL_MINUTA)->count());

        $detalhe = $this->getJson(self::BASE."/atos/{$ato->id}", $this->cabecalho($empresa))->assertStatus(200);
        $minutas = $detalhe->json('documentos.minuta');
        $this->assertCount(2, $minutas);
        $this->assertSame(2, $minutas[0]['versao']);
        $this->assertTrue($minutas[0]['ativo']);
        $this->assertFalse($minutas[1]['ativo']);
    }

    public function test_minuta_de_documento_de_outra_empresa_e_404(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        Sanctum::actingAs($this->owner($empresa));

        $outra = $this->criarEmpresa();
        $alheio = Documento::create([
            'empresa_id' => $outra->id,
            'titulo' => 'Minuta de outra empresa',
            'status' => 'em_execucao',
            'tipo_arquivo' => 'docx',
            'arquivo_path' => "documentos/{$outra->id}/minuta.docx",
        ]);

        $this->postJson(self::BASE."/atos/{$ato->id}/minuta", [
            'documento_id' => $alheio->id,
        ], $this->cabecalho($empresa))->assertStatus(404);

        $this->assertSame(0, $ato->documentos()->count());
    }

    public function test_download_da_minuta_serve_o_arquivo_do_documento_vinculado(): void
    {
        Storage::fake('public');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        Sanctum::actingAs($this->owner($empresa));

        $caminho = "documentos/{$empresa->id}/minuta.docx";
        Storage::disk('public')->put($caminho, 'conteudo da minuta');

        $documento = Documento::create([
            'empresa_id' => $empresa->id,
            'titulo' => 'Minuta da alteracao',
            'status' => 'em_execucao',
            'tipo_arquivo' => 'docx',
            'arquivo_path' => $caminho,
        ]);

        $atoDocumentoId = $this->postJson(self::BASE."/atos/{$ato->id}/minuta", [
            'documento_id' => $documento->id,
        ], $this->cabecalho($empresa))->assertStatus(201)->json('documento.id');

        $this->get(self::BASE."/atos/{$ato->id}/documentos/{$atoDocumentoId}/download", $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertDownload('Minuta da alteracao.docx');
    }

    // ---------------------------- criterio 13: minuta externa (upload)

    /**
     * O caso que o cliente pediu: a minuta muitas vezes NAO nasce dentro da
     * plataforma -- e um Word simples vindo do contador, do cartorio ou de
     * outro escritorio. Esta e a prova de que ela sobe pela MESMA rota de
     * upload dos demais papeis, sem precisar criar um Documento primeiro.
     */
    public function test_minuta_externa_sobe_por_upload_sem_documento_vinculado(): void
    {
        Storage::fake('public');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        $user = $this->owner($empresa);
        Sanctum::actingAs($user);

        $arquivo = UploadedFile::fake()->create('minuta-do-contador.docx', 30, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');

        $resposta = $this->post(self::BASE."/atos/{$ato->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_MINUTA,
            'arquivo' => $arquivo,
        ], $this->cabecalho($empresa))->assertStatus(201);

        $resposta->assertJsonPath('documento.papel', AtoDocumento::PAPEL_MINUTA);
        $resposta->assertJsonPath('documento.origem', AtoDocumento::ORIGEM_UPLOAD);
        // Sem Documento por tras: nao ha vinculo, nao ha OnlyOffice nem assinatura.
        $resposta->assertJsonPath('documento.documento_id', null);
        $resposta->assertJsonPath('documento.nome_original', 'minuta-do-contador.docx');
        $resposta->assertJsonPath('documento.versao', 1);

        $minuta = AtoDocumento::find($resposta->json('documento.id'));
        $this->assertNull($minuta->documento_id);
        $this->assertNotNull($minuta->arquivo);
        Storage::disk('public')->assertExists($minuta->arquivo);

        // A trilha diz que foi upload externo, nao vinculo -- quem le o
        // historico nao pode confundir os dois caminhos.
        $evento = $ato->eventos()->where('tipo_evento', AtoEvento::EVENTO_DOCUMENTO_ANEXADO)->first();
        $this->assertNotNull($evento);
        $this->assertStringContainsString('Minuta externa', $evento->descricao);
        $this->assertSame(AtoDocumento::PAPEL_MINUTA, $evento->dados['papel']);

        // O download serve o ARQUIVO PROPRIO (nao ha Documento vinculado para buscar).
        $this->get(self::BASE."/atos/{$ato->id}/documentos/{$minuta->id}/download", $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertDownload('minuta-do-contador.docx');
    }

    /**
     * Os dois caminhos da minuta (vinculo e upload) coexistem no MESMO papel:
     * versionam juntos, e a "ativa" e sempre a de maior versao, venha ela de
     * onde vier -- nunca dois "papeis minuta" concorrentes.
     */
    public function test_minuta_externa_e_vinculo_coexistem_e_versionam_juntos(): void
    {
        Storage::fake('public');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        Sanctum::actingAs($this->owner($empresa));

        // v1: minuta externa, por upload.
        $externa = $this->post(self::BASE."/atos/{$ato->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_MINUTA,
            'arquivo' => UploadedFile::fake()->create('minuta-v1.docx', 20, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
        ], $this->cabecalho($empresa))->assertStatus(201)->assertJsonPath('documento.versao', 1)->json('documento.id');

        // v2: a mesma minuta, agora revisada e vinculada como Documento interno.
        $documento = Documento::create([
            'empresa_id' => $empresa->id,
            'titulo' => 'Minuta revisada internamente',
            'status' => 'em_execucao',
            'tipo_arquivo' => 'docx',
            'arquivo_path' => "documentos/{$empresa->id}/minuta-revisada.docx",
        ]);

        $this->postJson(self::BASE."/atos/{$ato->id}/minuta", [
            'documento_id' => $documento->id,
        ], $this->cabecalho($empresa))
            ->assertStatus(201)
            ->assertJsonPath('documento.versao', 2)
            ->assertJsonPath('documento.documento_id', $documento->id);

        $this->assertSame(2, $ato->documentos()->doPapel(AtoDocumento::PAPEL_MINUTA)->count());

        $detalhe = $this->getJson(self::BASE."/atos/{$ato->id}", $this->cabecalho($empresa))->assertStatus(200);
        $minutas = $detalhe->json('documentos.minuta');
        $this->assertCount(2, $minutas);
        // A v2 (vinculada) e a ativa; a v1 (externa) virou historico.
        $this->assertSame(2, $minutas[0]['versao']);
        $this->assertTrue($minutas[0]['ativo']);
        $this->assertNotNull($minutas[0]['documento_id']);
        $this->assertSame(1, $minutas[1]['versao']);
        $this->assertFalse($minutas[1]['ativo']);
        $this->assertNull($minutas[1]['documento_id']);

        // A v1 (externa, historico) continua baixavel pelo proprio arquivo.
        $this->get(self::BASE."/atos/{$ato->id}/documentos/{$externa}/download", $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertDownload('minuta-v1.docx');
    }

    // ------------------------------------------ criterio 14: cancelamento

    public function test_cancelar_exige_motivo_grava_trilha_e_trava_o_workflow(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->forcarStatus($this->criarAto($alfa), AtoSocietario::STATUS_EM_REVISAO);
        $user = $this->owner($empresa);
        Sanctum::actingAs($user);

        $this->postJson(self::BASE."/atos/{$ato->id}/cancelar", [], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('motivo');

        $this->postJson(self::BASE."/atos/{$ato->id}/cancelar", ['motivo' => 'erro'], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('motivo');

        $this->assertSame(AtoSocietario::STATUS_EM_REVISAO, $ato->refresh()->status);

        $this->postJson(self::BASE."/atos/{$ato->id}/cancelar", [
            'motivo' => 'Socios desistiram da alteracao',
        ], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('ato.status', AtoSocietario::STATUS_CANCELADO);

        $ato->refresh();
        $this->assertSame('Socios desistiram da alteracao', $ato->motivo_cancelamento);
        $this->assertSame($user->id, $ato->cancelado_por);
        $this->assertNotNull($ato->cancelado_em);

        $evento = $ato->eventos()->where('tipo_evento', AtoEvento::EVENTO_CANCELADO)->first();
        $this->assertNotNull($evento);
        $this->assertSame(AtoSocietario::STATUS_EM_REVISAO, $evento->de);
        $this->assertSame(AtoSocietario::STATUS_CANCELADO, $evento->para);
        $this->assertSame('Socios desistiram da alteracao', $evento->dados['motivo']);

        // Cancelado nao anda mais.
        $this->postJson(self::BASE."/atos/{$ato->id}/transicao", [
            'para' => AtoSocietario::STATUS_AGUARDANDO_ASSINATURA,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'transicao_invalida');

        $this->assertSame(AtoSocietario::STATUS_CANCELADO, $ato->refresh()->status);
    }

    public function test_ato_concluido_nao_pode_ser_cancelado(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->forcarStatus($this->criarAto($alfa), AtoSocietario::STATUS_CONCLUIDO);
        Sanctum::actingAs($this->owner($empresa));

        $this->postJson(self::BASE."/atos/{$ato->id}/cancelar", [
            'motivo' => 'Mudamos de ideia depois do registro',
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'ato_concluido');

        $ato->refresh();
        $this->assertSame(AtoSocietario::STATUS_CONCLUIDO, $ato->status);
        $this->assertNull($ato->cancelado_em);
    }

    // ----------------------------------------------------- edicao do ato

    public function test_put_altera_campos_descritivos(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        Sanctum::actingAs($this->owner($empresa));

        $this->putJson(self::BASE."/atos/{$ato->id}", [
            'titulo' => '3a alteracao contratual',
            'descricao' => 'Aumento de capital',
            'data_assinatura' => '2026-04-01',
            'data_registro' => '2026-04-20',
            'orgao_registro' => 'JUCESP',
            'protocolo' => 'PRT-9988',
        ], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('ato.titulo', '3a alteracao contratual')
            ->assertJsonPath('ato.orgao_registro', 'JUCESP')
            ->assertJsonPath('ato.protocolo', 'PRT-9988')
            ->assertJsonPath('ato.data_registro', '2026-04-20');

        // Numero e ordem sao do sistema: o corpo nao os move.
        $numero = $ato->numero;
        $this->putJson(self::BASE."/atos/{$ato->id}", [
            'numero' => 'ATO-1999-0001',
            'ordem' => 99,
            'status' => AtoSocietario::STATUS_REGISTRADO,
        ], $this->cabecalho($empresa))->assertStatus(200);

        $ato->refresh();
        $this->assertSame($numero, $ato->numero);
        $this->assertSame(1, $ato->ordem);
        $this->assertSame(AtoSocietario::STATUS_RASCUNHO, $ato->status);
    }

    public function test_tipo_do_ato_so_muda_enquanto_rascunho(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        Sanctum::actingAs($this->owner($empresa));

        $this->putJson(self::BASE."/atos/{$ato->id}", [
            'tipo_ato' => AtoSocietario::TIPO_AUMENTO_CAPITAL,
        ], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('ato.tipo_ato', AtoSocietario::TIPO_AUMENTO_CAPITAL);

        $this->forcarStatus($ato, AtoSocietario::STATUS_EM_REVISAO);

        $this->putJson(self::BASE."/atos/{$ato->id}", [
            'tipo_ato' => AtoSocietario::TIPO_CESSAO_QUOTAS,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'tipo_ato_imutavel');

        $this->assertSame(AtoSocietario::TIPO_AUMENTO_CAPITAL, $ato->refresh()->tipo_ato);
    }

    public function test_put_em_ato_concluido_ou_cancelado_e_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        Sanctum::actingAs($this->owner($empresa));

        $concluido = $this->forcarStatus($this->criarAto($alfa), AtoSocietario::STATUS_CONCLUIDO);
        $this->putJson(self::BASE."/atos/{$concluido->id}", [
            'titulo' => 'Novo titulo',
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'ato_concluido');

        $cancelado = $this->forcarStatus($this->criarAto($alfa), AtoSocietario::STATUS_CANCELADO);
        $this->putJson(self::BASE."/atos/{$cancelado->id}", [
            'titulo' => 'Novo titulo',
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'ato_cancelado');

        $this->assertSame('Alteracao contratual', $concluido->refresh()->titulo);
    }

    // -------------------------------------------------------- listagem

    public function test_listagem_pagina_filtra_e_ordena_pela_ordem_decrescente(): void
    {
        Storage::fake('public');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $beta = $this->criarSociedade($empresa, 'Beta Ltda', '22333444000199');

        $primeiro = $this->criarAto($alfa, ['tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO, 'titulo' => 'Constituicao']);
        $segundo = $this->criarAto($alfa, ['titulo' => '1a alteracao']);
        $this->forcarStatus($segundo, AtoSocietario::STATUS_EM_REVISAO);
        $this->criarAto($beta, ['titulo' => 'Ato da Beta']);

        $this->anexarDocumento($segundo, AtoDocumento::PAPEL_ANEXO);
        $this->anexarDocumento($segundo, AtoDocumento::PAPEL_ANEXO, 2);
        $this->anexarDocumento($segundo, AtoDocumento::PAPEL_REGISTRADO);

        Sanctum::actingAs($this->owner($empresa));

        $lista = $this->getJson(self::BASE."/sociedades/{$alfa->id}/atos", $this->cabecalho($empresa))
            ->assertStatus(200);

        $this->assertSame(2, $lista->json('total'));
        $this->assertSame($segundo->id, $lista->json('data.0.id'));
        $this->assertSame($primeiro->id, $lista->json('data.1.id'));
        $this->assertSame(2, $lista->json('data.0.documentos_por_papel.anexo'));
        $this->assertSame(1, $lista->json('data.0.documentos_por_papel.registrado'));
        $this->assertSame(0, $lista->json('data.0.documentos_por_papel.minuta'));
        $this->assertSame(0, $lista->json('data.1.documentos_por_papel.anexo'));

        $porStatus = $this->getJson(
            self::BASE."/sociedades/{$alfa->id}/atos?status=".AtoSocietario::STATUS_EM_REVISAO,
            $this->cabecalho($empresa)
        )->assertStatus(200);
        $this->assertSame(1, $porStatus->json('total'));
        $this->assertSame($segundo->id, $porStatus->json('data.0.id'));

        $porTipo = $this->getJson(
            self::BASE."/sociedades/{$alfa->id}/atos?tipo_ato=".AtoSocietario::TIPO_CONSTITUICAO,
            $this->cabecalho($empresa)
        )->assertStatus(200);
        $this->assertSame(1, $porTipo->json('total'));
        $this->assertSame($primeiro->id, $porTipo->json('data.0.id'));
    }

    // ----------------------------------- criterio 20: detalhe e trilha

    public function test_detalhe_traz_documentos_por_papel_eventos_versao_base_e_alteracoes(): void
    {
        Storage::fake('public');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $atoAnterior = $this->criarAto($alfa, ['titulo' => 'Constituicao']);
        $versao = VersaoSocietaria::create([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $alfa->id,
            'numero' => 1,
            'ato_id' => $atoAnterior->id,
            'situacao' => VersaoSocietaria::SITUACAO_VIGENTE,
            'vigente_desde' => '2020-01-01',
        ]);

        $user = $this->owner($empresa);
        Sanctum::actingAs($user);

        $atoId = $this->postJson(self::BASE."/sociedades/{$alfa->id}/atos", [
            'tipo_ato' => AtoSocietario::TIPO_ALTERACAO_CONTRATUAL,
            'titulo' => '1a alteracao',
        ], $this->cabecalho($empresa))->assertStatus(201)->json('ato.id');

        $this->postJson(self::BASE."/atos/{$atoId}/transicao", [
            'para' => AtoSocietario::STATUS_EM_PREPARACAO,
        ], $this->cabecalho($empresa))->assertStatus(200);

        $this->post(self::BASE."/atos/{$atoId}/documentos", [
            'papel' => AtoDocumento::PAPEL_ANEXO,
            'arquivo' => $this->pdf('anexo.pdf'),
        ], $this->cabecalho($empresa))->assertStatus(201);

        $detalhe = $this->getJson(self::BASE."/atos/{$atoId}", $this->cabecalho($empresa))->assertStatus(200);

        $detalhe->assertJsonPath('ato.id', $atoId);
        $detalhe->assertJsonPath('ato.status', AtoSocietario::STATUS_EM_PREPARACAO);
        $detalhe->assertJsonPath('ato.sociedade_id', $alfa->id);
        $detalhe->assertJsonPath('versao_base.id', $versao->id);
        $detalhe->assertJsonPath('versao_base.rotulo', 'V1');
        $detalhe->assertJsonPath('alteracoes', []);

        $this->assertCount(1, $detalhe->json('documentos.anexo'));
        $this->assertSame([], $detalhe->json('documentos.minuta'));
        $this->assertSame([], $detalhe->json('documentos.assinado'));
        $this->assertSame([], $detalhe->json('documentos.registrado'));

        // Trilha em ordem decrescente e sempre com autor (criterio 20).
        $eventos = $detalhe->json('eventos');
        $this->assertCount(3, $eventos);
        $this->assertSame(AtoEvento::EVENTO_DOCUMENTO_ANEXADO, $eventos[0]['tipo_evento']);
        $this->assertSame(AtoEvento::EVENTO_TRANSICAO, $eventos[1]['tipo_evento']);
        $this->assertSame(AtoSocietario::STATUS_RASCUNHO, $eventos[1]['de']);
        $this->assertSame(AtoSocietario::STATUS_EM_PREPARACAO, $eventos[1]['para']);
        $this->assertSame(AtoEvento::EVENTO_CRIADO, $eventos[2]['tipo_evento']);

        foreach ($eventos as $evento) {
            $this->assertSame($user->id, $evento['user']['id']);
            $this->assertSame($user->name, $evento['user']['nome']);
        }
    }

    // ---------------------------------------------------------- escopo

    public function test_ato_de_outra_empresa_e_404_em_todas_as_rotas(): void
    {
        Storage::fake('public');

        $outra = $this->criarEmpresa();
        $sociedadeAlheia = $this->criarSociedade($outra, 'Alheia Ltda', '99888777000166');
        $atoAlheio = $this->criarAto($sociedadeAlheia);
        $documentoAlheio = $this->anexarDocumento($atoAlheio, AtoDocumento::PAPEL_ANEXO);

        $empresa = $this->criarEmpresa();
        Sanctum::actingAs($this->owner($empresa));
        $cabecalho = $this->cabecalho($empresa);

        $this->getJson(self::BASE."/sociedades/{$sociedadeAlheia->id}/atos", $cabecalho)->assertStatus(404);
        $this->postJson(self::BASE."/sociedades/{$sociedadeAlheia->id}/atos", [
            'tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO,
            'titulo' => 'Invasao',
        ], $cabecalho)->assertStatus(404);
        $this->getJson(self::BASE."/atos/{$atoAlheio->id}", $cabecalho)->assertStatus(404);
        $this->putJson(self::BASE."/atos/{$atoAlheio->id}", ['titulo' => 'Invasao'], $cabecalho)->assertStatus(404);
        $this->postJson(self::BASE."/atos/{$atoAlheio->id}/transicao", [
            'para' => AtoSocietario::STATUS_EM_PREPARACAO,
        ], $cabecalho)->assertStatus(404);
        $this->postJson(self::BASE."/atos/{$atoAlheio->id}/cancelar", [
            'motivo' => 'Invasao de escopo',
        ], $cabecalho)->assertStatus(404);
        $this->post(self::BASE."/atos/{$atoAlheio->id}/documentos", [
            'papel' => AtoDocumento::PAPEL_ANEXO,
            'arquivo' => $this->pdf(),
        ], $cabecalho)->assertStatus(404);
        $this->postJson(self::BASE."/atos/{$atoAlheio->id}/minuta", ['documento_id' => 1], $cabecalho)->assertStatus(404);
        $this->getJson(self::BASE."/atos/{$atoAlheio->id}/documentos/{$documentoAlheio->id}/download", $cabecalho)
            ->assertStatus(404);
        $this->deleteJson(self::BASE."/atos/{$atoAlheio->id}/documentos/{$documentoAlheio->id}", [], $cabecalho)
            ->assertStatus(404);

        $atoAlheio->refresh();
        $this->assertSame(AtoSocietario::STATUS_RASCUNHO, $atoAlheio->status);
        $this->assertSame('Alteracao contratual', $atoAlheio->titulo);
        $this->assertNotNull(AtoDocumento::find($documentoAlheio->id));
    }

    /**
     * Guarda do grupo de rotas `societario/` inteiro (o `whereNumber` em
     * `routes/api.php`), nao so das rotas de ato: todos os controllers do
     * modulo recebem `int $id`, e sem a restricao um id de texto viraria
     * TypeError -- 500 -- antes de qualquer consulta.
     *
     * Mora aqui, e nao num arquivo proprio, para reaproveitar o cenario de
     * empresa/owner. Rota nova do modulo com parametro novo ganha uma linha.
     */
    public function test_id_nao_numerico_devolve_404_em_todas_as_familias_de_rota(): void
    {
        $empresa = $this->criarEmpresa();
        Sanctum::actingAs($this->owner($empresa));
        $cabecalho = $this->cabecalho($empresa);

        $this->getJson(self::BASE.'/sociedades/abc', $cabecalho)->assertStatus(404);
        $this->getJson(self::BASE.'/sociedades/abc/ficha', $cabecalho)->assertStatus(404);
        $this->putJson(self::BASE.'/participacoes/abc', [], $cabecalho)->assertStatus(404);
        $this->putJson(self::BASE.'/administracoes/abc', [], $cabecalho)->assertStatus(404);
        $this->getJson(self::BASE.'/atos/abc', $cabecalho)->assertStatus(404);
        $this->getJson(self::BASE.'/atos/1/documentos/abc/download', $cabecalho)->assertStatus(404);
        $this->putJson(self::BASE.'/alteracoes/abc', [], $cabecalho)->assertStatus(404);
        $this->getJson(self::BASE.'/versoes/abc', $cabecalho)->assertStatus(404);
        $this->getJson(self::BASE.'/pessoas/abc', $cabecalho)->assertStatus(404);
    }

    public function test_documento_de_outro_ato_da_mesma_empresa_e_404(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $ato = $this->criarAto($alfa);
        $outroAto = $this->criarAto($alfa, ['titulo' => 'Outro ato']);
        $documento = $this->anexarDocumento($outroAto, AtoDocumento::PAPEL_ANEXO);

        Sanctum::actingAs($this->owner($empresa));

        $this->getJson(self::BASE."/atos/{$ato->id}/documentos/{$documento->id}/download", $this->cabecalho($empresa))
            ->assertStatus(404);
        $this->deleteJson(self::BASE."/atos/{$ato->id}/documentos/{$documento->id}", [], $this->cabecalho($empresa))
            ->assertStatus(404);

        $this->assertNotNull(AtoDocumento::find($documento->id));
    }

    // ------------------------------------------------------------ exclusao

    public function test_ato_nao_concluido_pode_ser_excluido_e_obrigacao_fica_sem_vinculo(): void
    {
        $empresa = $this->criarEmpresa();
        $sociedade = $this->criarSociedade($empresa);
        $ato = $this->criarAto($sociedade);
        $obrigacao = \App\Models\Societario\ObrigacaoSocietaria::forceCreate([
            'empresa_id' => $empresa->id, 'sociedade_id' => $sociedade->id, 'tipo' => 'outra',
            'titulo' => 'Registrar na Junta', 'data_limite' => now()->addMonth()->toDateString(),
            'status' => 'pendente', 'recorrencia' => 'nenhuma', 'ato_id' => $ato->id,
        ]);
        \Laravel\Sanctum\Sanctum::actingAs($this->owner($empresa));

        $this->deleteJson(self::BASE . "/atos/{$ato->id}", [], $this->cabecalho($empresa))->assertOk();

        $this->assertNull(AtoSocietario::find($ato->id));
        $this->assertNull($obrigacao->fresh()->ato_id);
    }

    public function test_ato_concluido_nao_pode_ser_excluido(): void
    {
        $empresa = $this->criarEmpresa();
        $ato = $this->forcarStatus($this->criarAto($this->criarSociedade($empresa)), AtoSocietario::STATUS_CONCLUIDO);
        \Laravel\Sanctum\Sanctum::actingAs($this->owner($empresa));

        $this->deleteJson(self::BASE . "/atos/{$ato->id}", [], $this->cabecalho($empresa))
            ->assertStatus(422)->assertJsonPath('codigo', 'ato_concluido');
        $this->assertNotNull(AtoSocietario::find($ato->id));
    }

    public function test_ato_de_outra_empresa_nao_e_excluido(): void
    {
        $empresa = $this->criarEmpresa();
        $outra = $this->criarEmpresa('Outra Empresa');
        $ato = $this->criarAto($this->criarSociedade($outra, 'Beta Ltda', '22333444000190'));
        \Laravel\Sanctum\Sanctum::actingAs($this->owner($empresa));

        $this->deleteJson(self::BASE . "/atos/{$ato->id}", [], $this->cabecalho($empresa))->assertStatus(404);
        $this->assertNotNull(AtoSocietario::find($ato->id));
    }
}
