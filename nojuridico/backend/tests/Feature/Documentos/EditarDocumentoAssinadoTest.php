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
 * Documento assinado: o conteudo fica travado, mas metadados (titulo,
 * descricao, operacao...) continuam editaveis. O cliente relatou erro ao
 * renomear um documento assinado na lista (Ajustes 09/26, slide 9).
 */
class EditarDocumentoAssinadoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private Documento $documento;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Doc Assinado', 'cnpj' => '81.333.444/0001-55', 'email' => 'assinado@exemplo.test',
        ]);
        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate(['user_id' => $user->id, 'empresa_id' => $this->empresa->id, 'is_owner' => true, 'ativo' => true]);
        Sanctum::actingAs($user);

        $this->documento = Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Distrato ao Contrato de Prestação de Serviços',
            'status' => Documento::STATUS_ASSINADO,
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => 'documentos/1/original.pdf',
            'tamanho_arquivo' => 1000,
        ]);
    }

    public function test_renomear_documento_assinado_como_a_lista_faz(): void
    {
        $this->putJson("/api/empresa/documentos/{$this->documento->id}", ['titulo' => 'Distrato - HENRIQUE CABELLO'], ['X-Empresa-Id' => (string) $this->empresa->id])
            ->assertOk();
        $this->assertSame('Distrato - HENRIQUE CABELLO', $this->documento->fresh()->titulo);
    }

    public function test_renomear_com_empresa_id_na_url_tambem_funciona(): void
    {
        $this->putJson("/api/empresa/documentos/{$this->documento->id}?empresa_id={$this->empresa->id}", ['titulo' => 'Novo título'])
            ->assertOk();
    }

    public function test_mover_documento_assinado_para_pasta_e_permitido(): void
    {
        $pasta = \App\Models\Pasta::forceCreate(['empresa_id' => $this->empresa->id, 'nome' => 'Sigilosos']);
        $this->putJson("/api/empresa/documentos/{$this->documento->id}", ['pasta_id' => $pasta->id], ['X-Empresa-Id' => (string) $this->empresa->id])
            ->assertOk();
        $this->assertSame($pasta->id, (int) $this->documento->fresh()->pasta_id);
    }

    public function test_conteudo_de_documento_assinado_continua_travado(): void
    {
        $this->putJson("/api/empresa/documentos/{$this->documento->id}", ['titulo' => 'x', 'conteudo_html' => '<p>alterado</p>'], ['X-Empresa-Id' => (string) $this->empresa->id])
            ->assertStatus(422);
    }

    public function test_campo_protegido_reenviado_sem_mudar_nao_bloqueia(): void
    {
        $this->putJson("/api/empresa/documentos/{$this->documento->id}", ['titulo' => 'Renomeado', 'tipo_arquivo' => 'pdf'], ['X-Empresa-Id' => (string) $this->empresa->id])
            ->assertOk();
    }
}
