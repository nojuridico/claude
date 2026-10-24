<?php

namespace Tests\Feature\Empresa;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Tag;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Ajustes 09/26 (prioridade especial -- tags): o filtro `tag_ids` da
 * listagem de documentos precisa valer NO BANCO, nao sobre a pagina atual --
 * e exatamente o defeito que "Certidões: os filtros passam a valer no
 * servidor" corrigiu, e o cliente ja reclamou dele uma vez.
 */
class DocumentoTagsFilterTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $owner;
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Documentos Tags',
            'cnpj' => '33.333.333/0001-33',
            'email' => 'docstags@exemplo.test',
        ]);

        $this->owner = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->owner->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);

        $this->headers = ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    public function test_filtra_documentos_por_tag_no_banco(): void
    {
        $fiscal = Tag::forceCreate(['empresa_id' => $this->empresa->id, 'nome' => 'Fiscal', 'cor' => '#000000']);
        $trabalhista = Tag::forceCreate(['empresa_id' => $this->empresa->id, 'nome' => 'Trabalhista', 'cor' => '#111111']);

        $documentoFiscal = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato Fiscal',
            'status' => Documento::STATUS_RASCUNHO,
        ]);
        $documentoFiscal->tags()->attach($fiscal->id);

        $documentoTrabalhista = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato Trabalhista',
            'status' => Documento::STATUS_RASCUNHO,
        ]);
        $documentoTrabalhista->tags()->attach($trabalhista->id);

        $documentoSemTag = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato Sem Tag',
            'status' => Documento::STATUS_RASCUNHO,
        ]);

        Sanctum::actingAs($this->owner);

        // per_page=1: se o filtro fosse aplicado DEPOIS da paginacao (o
        // defeito das Certidões), o total reportado seria o de todos os
        // documentos da empresa (3), nao o da tag (1) -- e a pagina viria
        // vazia ou com o documento errado, dependendo de qual pagina caisse
        // por cima do corte.
        $response = $this->getJson('/api/empresa/documentos?' . http_build_query([
            'tag_ids' => [$fiscal->id],
            'per_page' => 1,
        ]), $this->headers);

        $response->assertOk();
        $json = $response->json();

        $this->assertSame(1, $json['total']);
        $this->assertCount(1, $json['data']);
        $this->assertSame($documentoFiscal->id, $json['data'][0]['id']);
        $this->assertSame(
            [$fiscal->id],
            collect($json['data'][0]['tags'])->pluck('id')->all()
        );
    }

    public function test_filtro_por_multiplas_tags_e_uniao_ou(): void
    {
        $fiscal = Tag::forceCreate(['empresa_id' => $this->empresa->id, 'nome' => 'Fiscal', 'cor' => '#000000']);
        $trabalhista = Tag::forceCreate(['empresa_id' => $this->empresa->id, 'nome' => 'Trabalhista', 'cor' => '#111111']);

        $documentoFiscal = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato Fiscal',
            'status' => Documento::STATUS_RASCUNHO,
        ]);
        $documentoFiscal->tags()->attach($fiscal->id);

        $documentoTrabalhista = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato Trabalhista',
            'status' => Documento::STATUS_RASCUNHO,
        ]);
        $documentoTrabalhista->tags()->attach($trabalhista->id);

        Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato Sem Tag',
            'status' => Documento::STATUS_RASCUNHO,
        ]);

        Sanctum::actingAs($this->owner);

        $response = $this->getJson('/api/empresa/documentos?' . http_build_query([
            'tag_ids' => [$fiscal->id, $trabalhista->id],
        ]), $this->headers);

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame(
            collect([$documentoFiscal->id, $documentoTrabalhista->id])->sort()->values()->all(),
            $ids
        );
    }

    public function test_sem_filtro_retorna_todos_com_suas_tags(): void
    {
        $fiscal = Tag::forceCreate(['empresa_id' => $this->empresa->id, 'nome' => 'Fiscal', 'cor' => '#000000']);
        $documento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato Fiscal',
            'status' => Documento::STATUS_RASCUNHO,
        ]);
        $documento->tags()->attach($fiscal->id);

        Sanctum::actingAs($this->owner);

        $response = $this->getJson('/api/empresa/documentos', $this->headers);

        $response->assertOk();
        $item = collect($response->json('data'))->firstWhere('id', $documento->id);
        $this->assertSame('Fiscal', $item['tags'][0]['nome']);
    }
}
