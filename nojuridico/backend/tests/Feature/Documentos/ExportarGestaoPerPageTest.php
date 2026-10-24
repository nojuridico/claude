<?php

namespace Tests\Feature\Documentos;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * S15: "Exportar Gestão" montava o XLSX a partir da lista JA paginada (20
 * linhas). O front agora busca todas as paginas com os filtros atuais antes
 * de montar a planilha, usando per_page alto num unico request — este teste
 * cobre o suporte do backend a esse parametro (aceita, limita a 5000, nao
 * regride o padrao de 20 quando omitido).
 */
class ExportarGestaoPerPageTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Exportar Gestao',
            'cnpj' => '82.333.444/0001-66',
            'email' => 'exportar@exemplo.test',
        ]);

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);
        Sanctum::actingAs($user);

        $this->headers = ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    private function criarDocumentos(int $quantidade): void
    {
        for ($i = 0; $i < $quantidade; $i++) {
            Documento::forceCreate([
                'empresa_id' => $this->empresa->id,
                'titulo' => "Contrato {$i}",
                'status' => Documento::STATUS_RASCUNHO,
            ]);
        }
    }

    public function test_per_page_alto_devolve_todas_as_linhas_em_uma_pagina(): void
    {
        $this->criarDocumentos(73);

        $resposta = $this->getJson('/api/empresa/documentos?per_page=5000', $this->headers)
            ->assertOk();

        $resposta->assertJsonPath('total', 73);
        $resposta->assertJsonPath('last_page', 1);
        $this->assertCount(73, $resposta->json('data'));
    }

    public function test_per_page_e_limitado_a_5000(): void
    {
        $this->criarDocumentos(3);

        $resposta = $this->getJson('/api/empresa/documentos?per_page=999999', $this->headers)
            ->assertOk();

        $resposta->assertJsonPath('per_page', 5000);
    }

    public function test_sem_per_page_mantem_o_padrao_de_20(): void
    {
        $this->criarDocumentos(25);

        $resposta = $this->getJson('/api/empresa/documentos', $this->headers)
            ->assertOk();

        $resposta->assertJsonPath('per_page', 20);
        $this->assertCount(20, $resposta->json('data'));
    }
}
