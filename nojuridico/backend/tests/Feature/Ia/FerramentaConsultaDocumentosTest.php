<?php

namespace Tests\Feature\Ia;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Ia\Ferramentas\ConsultaDocumentosFerramenta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ferramenta 1 do chat de IA: contagem/status/tipo/periodo de documentos.
 *
 * O isolamento por sigilo de pasta (`PastaSigilosaScope`) depende do
 * `request()` autenticado da requisicao HTTP em curso -- ver
 * `ChatComFerramentasTest` para esse cenario fim-a-fim. Aqui o foco e a
 * query em si: contagem certa, isolamento por empresa (o crivo que NAO
 * depende de request nenhum) e os filtros do schema.
 */
class FerramentaConsultaDocumentosTest extends TestCase
{
    use RefreshDatabase;

    private function empresa(string $sufixo): Empresa
    {
        return Empresa::forceCreate([
            'razao_social' => "Empresa {$sufixo}",
            'cnpj' => "1{$sufixo}.000.000/0001-00",
            'email' => "empresa{$sufixo}@exemplo.test",
        ]);
    }

    private function usuario(): User
    {
        return User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
    }

    private function documento(Empresa $empresa, array $atributos = []): Documento
    {
        return Documento::forceCreate(array_merge([
            'empresa_id' => $empresa->id,
            'titulo' => 'Documento de teste',
            'status' => Documento::STATUS_RASCUNHO,
        ], $atributos));
    }

    public function test_conta_so_documento_da_propria_empresa(): void
    {
        $empresaA = $this->empresa('A');
        $empresaB = $this->empresa('B');

        $this->documento($empresaA);
        $this->documento($empresaA);
        $this->documento($empresaB);
        $this->documento($empresaB);
        $this->documento($empresaB);

        $resultado = (new ConsultaDocumentosFerramenta())->executar($empresaA->id, $this->usuario(), []);

        $this->assertSame(2, $resultado['total_encontrado']);
    }

    public function test_filtra_por_status(): void
    {
        $empresa = $this->empresa('A');
        $this->documento($empresa, ['status' => Documento::STATUS_EM_EXECUCAO]);
        $this->documento($empresa, ['status' => Documento::STATUS_EM_EXECUCAO]);
        $this->documento($empresa, ['status' => Documento::STATUS_FINALIZADO]);

        $resultado = (new ConsultaDocumentosFerramenta())->executar(
            $empresa->id, $this->usuario(), ['status' => Documento::STATUS_EM_EXECUCAO]
        );

        $this->assertSame(2, $resultado['total_encontrado']);
    }

    public function test_filtra_por_tipo_operacao(): void
    {
        $empresa = $this->empresa('A');
        $this->documento($empresa, ['tipo_operacao' => 'Locação']);
        $this->documento($empresa, ['tipo_operacao' => 'Prestação de serviço']);

        $resultado = (new ConsultaDocumentosFerramenta())->executar(
            $empresa->id, $this->usuario(), ['tipo_operacao' => 'Locação']
        );

        $this->assertSame(1, $resultado['total_encontrado']);
    }

    public function test_filtra_por_periodo_de_criacao(): void
    {
        $empresa = $this->empresa('A');
        $antigo = $this->documento($empresa);
        $antigo->forceFill(['created_at' => now()->subYear()])->save();
        $this->documento($empresa); // criado agora

        $resultado = (new ConsultaDocumentosFerramenta())->executar(
            $empresa->id, $this->usuario(), ['data_inicio' => now()->subDay()->toDateString()]
        );

        $this->assertSame(1, $resultado['total_encontrado']);
    }

    public function test_agrupa_por_status_quando_pedido(): void
    {
        $empresa = $this->empresa('A');
        $this->documento($empresa, ['status' => Documento::STATUS_FINALIZADO]);
        $this->documento($empresa, ['status' => Documento::STATUS_FINALIZADO]);
        $this->documento($empresa, ['status' => Documento::STATUS_RASCUNHO]);

        $resultado = (new ConsultaDocumentosFerramenta())->executar(
            $empresa->id, $this->usuario(), ['agrupar_por' => 'status']
        );

        $this->assertSame(3, $resultado['total_encontrado']);
        $this->assertSame(2, $resultado['por_status']['Finalizado']);
        $this->assertSame(1, $resultado['por_status']['Rascunho']);
    }

    public function test_data_ilegivel_e_ignorada_em_vez_de_quebrar(): void
    {
        $empresa = $this->empresa('A');
        $this->documento($empresa);

        $resultado = (new ConsultaDocumentosFerramenta())->executar(
            $empresa->id, $this->usuario(), ['data_inicio' => 'não é uma data']
        );

        $this->assertSame(1, $resultado['total_encontrado']);
        $this->assertNull($resultado['filtros_aplicados']['data_inicio']);
    }
}
