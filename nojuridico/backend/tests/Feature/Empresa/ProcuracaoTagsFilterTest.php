<?php

namespace Tests\Feature\Empresa;

use App\Models\Empresa;
use App\Models\Parte;
use App\Models\Procuracao;
use App\Models\Tag;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Ajustes 09/26 (prioridade especial -- tags): mesmo cuidado de
 * DocumentoTagsFilterTest, aqui pra listagem de procuracoes.
 */
class ProcuracaoTagsFilterTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $owner;
    private array $headers;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Procuracoes Tags',
            'cnpj' => '44.444.444/0001-44',
            'email' => 'proctags@exemplo.test',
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

    private function criarProcuracao(): Procuracao
    {
        $this->seq++;

        $outorgante = Parte::forceCreate([
            'empresa_id' => $this->empresa->id,
            'tipo' => 'pj',
            'documento' => sprintf('300000%03d001', $this->seq),
            'razao_social' => "Outorgante {$this->seq} Ltda",
        ]);

        $outorgado = Parte::forceCreate([
            'empresa_id' => $this->empresa->id,
            'tipo' => 'pf',
            'documento' => sprintf('400000%03d002', $this->seq),
            'nome_fantasia' => "Outorgado {$this->seq}",
        ]);

        return Procuracao::forceCreate([
            'empresa_id' => $this->empresa->id,
            'parte_outorgante_id' => $outorgante->id,
            'parte_outorgado_id' => $outorgado->id,
            'poderes_outorgados' => 'Poderes gerais',
        ]);
    }

    public function test_filtra_procuracoes_por_tag_no_banco(): void
    {
        $fiscal = Tag::forceCreate(['empresa_id' => $this->empresa->id, 'nome' => 'Fiscal', 'cor' => '#000000']);

        $procuracaoComTag = $this->criarProcuracao();
        $procuracaoComTag->tags()->attach($fiscal->id);

        $this->criarProcuracao(); // sem tag

        Sanctum::actingAs($this->owner);

        $response = $this->getJson('/api/empresa/procuracoes?' . http_build_query([
            'tag_ids' => [$fiscal->id],
        ]), $this->headers);

        $response->assertOk();
        $json = $response->json();

        $this->assertSame(1, $json['total']);
        $this->assertSame($procuracaoComTag->id, $json['data'][0]['id']);
        $this->assertSame('Fiscal', $json['data'][0]['tags'][0]['nome']);
    }

    public function test_filtro_por_tag_inexistente_na_empresa_devolve_lista_vazia(): void
    {
        $this->criarProcuracao();

        Sanctum::actingAs($this->owner);

        $response = $this->getJson('/api/empresa/procuracoes?' . http_build_query([
            'tag_ids' => [999999],
        ]), $this->headers);

        $response->assertOk();
        $this->assertSame(0, $response->json('total'));
    }
}
