<?php

namespace Tests\Feature\Empresa;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\NotificacaoExtrajudicial;
use App\Models\Parte;
use App\Models\Procuracao;
use App\Models\Tag;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Ajustes 09/26 (item de PRIORIDADE ESPECIAL do cliente -- slides 4/5/7 do
 * "Ajustes-09.26.pptx" pediram tags transversais). Cobre o CRUD do
 * catalogo de tags, o vinculo/desvinculo em Documento/Procuracao/
 * NotificacaoExtrajudicial, o isolamento entre empresas e a permissao
 * negada para quem nao pode.
 *
 * O filtro `tag_ids` das listagens (Documento/Procuracao/Notificacao) tem
 * testes proprios, um por modulo, porque cada listagem tem forma diferente
 * (paginator do Eloquent nos dois primeiros, colecao paginada a mao no
 * terceiro).
 */
class TagTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresaA;
    private Empresa $empresaB;
    private User $ownerA;
    private User $ownerB;
    private array $headersA;
    private array $headersB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresaA = Empresa::forceCreate([
            'razao_social' => 'Empresa Tags A',
            'cnpj' => '11.111.111/0001-11',
            'email' => 'tagsa@exemplo.test',
        ]);

        $this->empresaB = Empresa::forceCreate([
            'razao_social' => 'Empresa Tags B',
            'cnpj' => '22.222.222/0001-22',
            'email' => 'tagsb@exemplo.test',
        ]);

        $this->ownerA = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->ownerA->id,
            'empresa_id' => $this->empresaA->id,
            'is_owner' => true,
            'ativo' => true,
        ]);

        $this->ownerB = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->ownerB->id,
            'empresa_id' => $this->empresaB->id,
            'is_owner' => true,
            'ativo' => true,
        ]);

        $this->headersA = ['X-Empresa-Id' => (string) $this->empresaA->id];
        $this->headersB = ['X-Empresa-Id' => (string) $this->empresaB->id];
    }

    /** Usuario nao-owner da empresa A, vinculado a um grupo com as habilidades dadas. */
    private function usuarioComHabilidades(array $habilidades): User
    {
        $grupo = Grupo::forceCreate([
            'nome' => 'Grupo ' . uniqid(),
            'empresa_id' => $this->empresaA->id,
            'ativo' => true,
        ]);

        foreach ($habilidades as $nome) {
            $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $nome])->id);
        }

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $this->empresaA->id,
            'is_owner' => false,
            'grupo_id' => $grupo->id,
            'ativo' => true,
        ]);

        return $user;
    }

    private int $parteSeq = 0;

    /** Procuracao valida da empresa dada -- exige duas partes (outorgante/outorgado). */
    private function criarProcuracao(Empresa $empresa): Procuracao
    {
        $this->parteSeq++;

        $outorgante = Parte::forceCreate([
            'empresa_id' => $empresa->id,
            'tipo' => 'pj',
            'documento' => sprintf('1000000%03d001', $this->parteSeq),
            'razao_social' => "Outorgante {$this->parteSeq} Ltda",
        ]);

        $outorgado = Parte::forceCreate([
            'empresa_id' => $empresa->id,
            'tipo' => 'pf',
            'documento' => sprintf('2000000%03d002', $this->parteSeq),
            'nome_fantasia' => "Outorgado {$this->parteSeq}",
        ]);

        return Procuracao::forceCreate([
            'empresa_id' => $empresa->id,
            'parte_outorgante_id' => $outorgante->id,
            'parte_outorgado_id' => $outorgado->id,
            'poderes_outorgados' => 'Poderes gerais',
        ]);
    }

    // ---------------------------------------------------------------
    // CRUD
    // ---------------------------------------------------------------

    public function test_cria_tag(): void
    {
        Sanctum::actingAs($this->ownerA);

        $response = $this->postJson('/api/empresa/tags', [
            'nome' => 'Fiscal',
            'cor' => '#FF0000',
        ], $this->headersA);

        $response->assertCreated();
        $response->assertJsonStructure(['id', 'nome', 'cor']);
        $this->assertDatabaseHas('tags', [
            'empresa_id' => $this->empresaA->id,
            'nome' => 'Fiscal',
            'cor' => '#FF0000',
        ]);
    }

    public function test_cria_tag_com_cor_padrao_quando_nao_informada(): void
    {
        Sanctum::actingAs($this->ownerA);

        $response = $this->postJson('/api/empresa/tags', ['nome' => 'Urgente'], $this->headersA);

        $response->assertCreated();
        $this->assertNotEmpty($response->json('cor'));
    }

    public function test_nao_permite_nome_duplicado_na_mesma_empresa(): void
    {
        Sanctum::actingAs($this->ownerA);

        Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);

        $response = $this->postJson('/api/empresa/tags', ['nome' => 'Fiscal'], $this->headersA);

        $response->assertStatus(422);
    }

    /**
     * Nome unico por empresa e CASE-INSENSITIVE (a collation padrao do
     * projeto ja compara assim) -- "fiscal" colide com "Fiscal" ja
     * existente.
     */
    public function test_nome_duplicado_e_case_insensitive(): void
    {
        Sanctum::actingAs($this->ownerA);

        Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);

        $response = $this->postJson('/api/empresa/tags', ['nome' => 'FISCAL'], $this->headersA);

        $response->assertStatus(422);
    }

    public function test_lista_tags_com_contagem_de_uso(): void
    {
        $tag = Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);
        $tagSemUso = Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Trabalhista', 'cor' => '#111111']);

        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresaA->id,
            'titulo' => 'Contrato',
            'status' => Documento::STATUS_RASCUNHO,
        ]);
        $documento->tags()->attach($tag->id);

        Sanctum::actingAs($this->ownerA);

        $response = $this->getJson('/api/empresa/tags', $this->headersA);

        $response->assertOk();
        $porNome = collect($response->json())->keyBy('nome');
        $this->assertSame(1, $porNome['Fiscal']['uso_total']);
        $this->assertSame(0, $porNome['Trabalhista']['uso_total']);
        $this->assertSame($tagSemUso->cor, $porNome['Trabalhista']['cor']);
    }

    public function test_renomeia_e_recolore_tag(): void
    {
        $tag = Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);

        Sanctum::actingAs($this->ownerA);

        $response = $this->putJson("/api/empresa/tags/{$tag->id}", [
            'nome' => 'Fiscal Federal',
            'cor' => '#ABCDEF',
        ], $this->headersA);

        $response->assertOk();
        $tag->refresh();
        $this->assertSame('Fiscal Federal', $tag->nome);
        $this->assertSame('#ABCDEF', $tag->cor);
    }

    public function test_exclui_tag_e_remove_vinculos(): void
    {
        $tag = Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresaA->id,
            'titulo' => 'Contrato',
            'status' => Documento::STATUS_RASCUNHO,
        ]);
        $documento->tags()->attach($tag->id);

        Sanctum::actingAs($this->ownerA);

        $response = $this->deleteJson("/api/empresa/tags/{$tag->id}", [], $this->headersA);

        $response->assertOk();
        $this->assertDatabaseMissing('tags', ['id' => $tag->id]);
        $this->assertDatabaseMissing('taggables', ['tag_id' => $tag->id]);
    }

    // ---------------------------------------------------------------
    // Vinculo / desvinculo
    // ---------------------------------------------------------------

    public function test_vincula_tags_a_um_documento(): void
    {
        $tagA = Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);
        $tagB = Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Urgente', 'cor' => '#111111']);
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresaA->id,
            'titulo' => 'Contrato',
            'status' => Documento::STATUS_RASCUNHO,
        ]);

        Sanctum::actingAs($this->ownerA);

        $response = $this->putJson('/api/empresa/tags/vinculos', [
            'tipo' => 'documento',
            'id' => $documento->id,
            'tag_ids' => [$tagA->id, $tagB->id],
        ], $this->headersA);

        $response->assertOk();
        $this->assertCount(2, $documento->tags()->get());
    }

    public function test_vinculo_substitui_conjunto_anterior(): void
    {
        $tagA = Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);
        $tagB = Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Urgente', 'cor' => '#111111']);
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresaA->id,
            'titulo' => 'Contrato',
            'status' => Documento::STATUS_RASCUNHO,
        ]);
        $documento->tags()->attach([$tagA->id]);

        Sanctum::actingAs($this->ownerA);

        $response = $this->putJson('/api/empresa/tags/vinculos', [
            'tipo' => 'documento',
            'id' => $documento->id,
            'tag_ids' => [$tagB->id],
        ], $this->headersA);

        $response->assertOk();
        $idsAtuais = $documento->tags()->pluck('tags.id')->all();
        $this->assertSame([$tagB->id], $idsAtuais);
    }

    public function test_vinculo_com_lista_vazia_desvincula_tudo(): void
    {
        $tag = Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresaA->id,
            'titulo' => 'Contrato',
            'status' => Documento::STATUS_RASCUNHO,
        ]);
        $documento->tags()->attach([$tag->id]);

        Sanctum::actingAs($this->ownerA);

        $response = $this->putJson('/api/empresa/tags/vinculos', [
            'tipo' => 'documento',
            'id' => $documento->id,
            'tag_ids' => [],
        ], $this->headersA);

        $response->assertOk();
        $this->assertCount(0, $documento->tags()->get());
    }

    public function test_vincula_tags_a_uma_procuracao(): void
    {
        $tag = Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);
        $procuracao = $this->criarProcuracao($this->empresaA);

        Sanctum::actingAs($this->ownerA);

        $response = $this->putJson('/api/empresa/tags/vinculos', [
            'tipo' => 'procuracao',
            'id' => $procuracao->id,
            'tag_ids' => [$tag->id],
        ], $this->headersA);

        $response->assertOk();
        $this->assertCount(1, $procuracao->tags()->get());
    }

    public function test_vincula_tags_a_notificacao_extrajudicial(): void
    {
        $tag = Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresaA->id,
            'titulo' => 'Contrato',
            'status' => Documento::STATUS_EM_EXECUCAO,
        ]);
        $notificacao = NotificacaoExtrajudicial::create([
            'empresa_id' => $this->empresaA->id,
            'referencia' => 'NTF-2026-001',
            'ano' => 2026,
            'tipo' => 'AR Digital',
            'documento_id' => $documento->id,
            'destinatario_nome' => 'Fulano',
            'destinatario_email' => 'fulano@exemplo.test',
            'prazo_regra' => 'contado_envio',
            'prazo_dias' => 10,
            'status_tecnico' => NotificacaoExtrajudicial::STATUS_TECNICO_GERADA,
            'status_tecnico_atualizado_em' => now(),
        ]);

        Sanctum::actingAs($this->ownerA);

        $response = $this->putJson('/api/empresa/tags/vinculos', [
            'tipo' => 'notificacao_extrajudicial',
            'id' => $notificacao->id,
            'tag_ids' => [$tag->id],
        ], $this->headersA);

        $response->assertOk();
        $this->assertCount(1, $notificacao->tags()->get());
    }

    // ---------------------------------------------------------------
    // Isolamento entre empresas
    // ---------------------------------------------------------------

    public function test_permite_mesmo_nome_de_tag_em_empresas_diferentes(): void
    {
        Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);

        Sanctum::actingAs($this->ownerB);

        $response = $this->postJson('/api/empresa/tags', ['nome' => 'Fiscal'], $this->headersB);

        $response->assertCreated();
    }

    public function test_lista_apenas_tags_da_propria_empresa(): void
    {
        Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);
        Tag::forceCreate(['empresa_id' => $this->empresaB->id, 'nome' => 'Trabalhista', 'cor' => '#111111']);

        Sanctum::actingAs($this->ownerA);

        $response = $this->getJson('/api/empresa/tags', $this->headersA);

        $response->assertOk();
        $nomes = collect($response->json())->pluck('nome')->all();
        $this->assertSame(['Fiscal'], $nomes);
    }

    public function test_usuario_de_outra_empresa_nao_pode_editar_tag_alheia(): void
    {
        $tag = Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);

        Sanctum::actingAs($this->ownerB);

        $response = $this->putJson("/api/empresa/tags/{$tag->id}", [
            'nome' => 'Tentativa Alheia',
        ], $this->headersB);

        $response->assertStatus(403);
        $this->assertSame('Fiscal', $tag->fresh()->nome);
    }

    public function test_usuario_de_outra_empresa_nao_pode_excluir_tag_alheia(): void
    {
        $tag = Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);

        Sanctum::actingAs($this->ownerB);

        $response = $this->deleteJson("/api/empresa/tags/{$tag->id}", [], $this->headersB);

        $response->assertStatus(403);
        $this->assertDatabaseHas('tags', ['id' => $tag->id]);
    }

    /**
     * Nao basta o middleware `empresa.contexto` barrar o header errado: se
     * o usuario da empresa B, no contexto DELA, tentar vincular uma tag cujo
     * ID pertence a empresa A a um item que TAMBEM e da empresa B, o vinculo
     * tem que ser rejeitado -- senao um tag_id "adivinhado" de outra empresa
     * vazaria pro vinculo.
     */
    public function test_nao_vincula_tag_de_outra_empresa_a_item_da_propria_empresa(): void
    {
        $tagDaEmpresaA = Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);
        $documentoDaEmpresaB = Documento::forceCreate([
            'empresa_id' => $this->empresaB->id,
            'titulo' => 'Contrato B',
            'status' => Documento::STATUS_RASCUNHO,
        ]);

        Sanctum::actingAs($this->ownerB);

        $response = $this->putJson('/api/empresa/tags/vinculos', [
            'tipo' => 'documento',
            'id' => $documentoDaEmpresaB->id,
            'tag_ids' => [$tagDaEmpresaA->id],
        ], $this->headersB);

        $response->assertStatus(422);
        $this->assertCount(0, $documentoDaEmpresaB->tags()->get());
    }

    public function test_nao_vincula_tag_a_documento_de_outra_empresa(): void
    {
        $tag = Tag::forceCreate(['empresa_id' => $this->empresaB->id, 'nome' => 'Fiscal', 'cor' => '#000000']);
        $documentoDaEmpresaA = Documento::forceCreate([
            'empresa_id' => $this->empresaA->id,
            'titulo' => 'Contrato A',
            'status' => Documento::STATUS_RASCUNHO,
        ]);

        Sanctum::actingAs($this->ownerB);

        $response = $this->putJson('/api/empresa/tags/vinculos', [
            'tipo' => 'documento',
            'id' => $documentoDaEmpresaA->id,
            'tag_ids' => [$tag->id],
        ], $this->headersB);

        $response->assertStatus(404);
    }

    // ---------------------------------------------------------------
    // Permissao negada
    // ---------------------------------------------------------------

    public function test_nega_listagem_de_tags_sem_nenhuma_habilidade_de_visualizar(): void
    {
        $user = $this->usuarioComHabilidades(['grupos.visualizar']);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/empresa/tags', $this->headersA);

        $response->assertStatus(403);
    }

    public function test_permite_listagem_de_tags_com_habilidade_de_visualizar_de_qualquer_um_dos_tres_modulos(): void
    {
        $user = $this->usuarioComHabilidades(['procuracoes.visualizar']);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/empresa/tags', $this->headersA);

        $response->assertOk();
    }

    public function test_nega_criacao_de_tag_para_quem_so_pode_visualizar(): void
    {
        // Ve os tres modulos, mas nao edita nenhum -- nao pode mexer no
        // catalogo de tags.
        $user = $this->usuarioComHabilidades([
            'arquivos.visualizar',
            'procuracoes.visualizar',
            'notificacoes_extrajudiciais.visualizar',
        ]);

        Sanctum::actingAs($user);

        $response = $this->postJson('/api/empresa/tags', ['nome' => 'Fiscal'], $this->headersA);

        $response->assertStatus(403);
        $this->assertDatabaseMissing('tags', ['nome' => 'Fiscal']);
    }

    public function test_permite_criacao_de_tag_com_habilidade_de_editar_de_qualquer_um_dos_tres_modulos(): void
    {
        $user = $this->usuarioComHabilidades(['notificacoes_extrajudiciais.editar']);

        Sanctum::actingAs($user);

        $response = $this->postJson('/api/empresa/tags', ['nome' => 'Fiscal'], $this->headersA);

        $response->assertCreated();
    }

    /**
     * Vincular exige a habilidade do modulo ESPECIFICO do item -- ter
     * `arquivos.editar` nao basta pra etiquetar uma procuracao.
     */
    public function test_nega_vinculo_em_procuracao_para_quem_so_edita_documentos(): void
    {
        $tag = Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);
        $procuracao = $this->criarProcuracao($this->empresaA);

        $user = $this->usuarioComHabilidades(['arquivos.editar']);
        Sanctum::actingAs($user);

        $response = $this->putJson('/api/empresa/tags/vinculos', [
            'tipo' => 'procuracao',
            'id' => $procuracao->id,
            'tag_ids' => [$tag->id],
        ], $this->headersA);

        $response->assertStatus(403);
        $this->assertCount(0, $procuracao->tags()->get());
    }

    public function test_permite_vinculo_em_documento_para_quem_edita_arquivos(): void
    {
        $tag = Tag::forceCreate(['empresa_id' => $this->empresaA->id, 'nome' => 'Fiscal', 'cor' => '#000000']);
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresaA->id,
            'titulo' => 'Contrato',
            'status' => Documento::STATUS_RASCUNHO,
        ]);

        $user = $this->usuarioComHabilidades(['arquivos.editar']);
        Sanctum::actingAs($user);

        $response = $this->putJson('/api/empresa/tags/vinculos', [
            'tipo' => 'documento',
            'id' => $documento->id,
            'tag_ids' => [$tag->id],
        ], $this->headersA);

        $response->assertOk();
    }
}
