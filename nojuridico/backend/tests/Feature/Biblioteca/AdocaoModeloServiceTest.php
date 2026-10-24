<?php

namespace Tests\Feature\Biblioteca;

use App\Models\Empresa;
use App\Models\Modelo;
use App\Models\ModeloAdmin;
use App\Models\ModeloAdminCampo;
use App\Models\ModeloCampo;
use App\Models\User;
use App\Services\AdocaoModeloService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdocaoModeloServiceTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private ModeloAdmin $minuta;
    private User $autor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Biblioteca',
            'cnpj' => '80.000.000/0001-00',
            'email' => 'biblioteca@exemplo.test',
        ]);

        $this->autor = User::factory()->create(['tipo' => 'empresa']);

        $this->minuta = ModeloAdmin::forceCreate([
            'nome' => 'Contrato de Locação',
            'categoria' => 'Imobiliários',
            'descricao' => 'Locação residencial',
            'partes_labels' => ['locador', 'locatario'],
            'tipo_template' => 'html',
            'conteudo_html' => '<p>Contrato entre {{locador}} e {{locatario}}</p>',
            'versao' => '1.0',
            'ativo' => true,
        ]);

        ModeloAdminCampo::forceCreate([
            'modelo_admin_id' => $this->minuta->id,
            'variavel' => 'valor_aluguel', 'label' => 'Valor do aluguel',
            'tipo' => 'moeda', 'mascara' => 'moeda', 'tamanho' => 50,
            'obrigatorio' => true, 'origem' => 'avulsa', 'ordem' => 0,
        ]);
    }

    public function test_adotar_copia_os_dados_da_minuta(): void
    {
        $copia = AdocaoModeloService::adotar($this->minuta, $this->empresa->id, $this->autor);

        $this->assertSame($this->empresa->id, $copia->empresa_id);
        $this->assertSame($this->minuta->id, $copia->modelo_admin_id);
        $this->assertSame('Contrato de Locação', $copia->nome);
        $this->assertSame('Locação residencial', $copia->descricao);
        $this->assertSame(['locador', 'locatario'], $copia->partes_labels);
        $this->assertTrue((bool) $copia->ativo);
    }

    public function test_adotar_copia_os_campos_preenchiveis(): void
    {
        // Sem os campos o modelo adotado nao gera documento. E a parte que uma
        // implementacao nova esqueceria.
        $copia = AdocaoModeloService::adotar($this->minuta, $this->empresa->id, $this->autor);

        $campos = ModeloCampo::where('modelo_id', $copia->id)->get();

        $this->assertCount(1, $campos);
        $this->assertSame('valor_aluguel', $campos->first()->variavel);
        $this->assertSame('moeda', $campos->first()->tipo);
    }

    public function test_adotar_duas_vezes_nao_duplica(): void
    {
        $primeira = AdocaoModeloService::adotar($this->minuta, $this->empresa->id, $this->autor);
        $segunda = AdocaoModeloService::adotar($this->minuta, $this->empresa->id, $this->autor);

        $this->assertSame($primeira->id, $segunda->id);
        $this->assertSame(1, Modelo::where('empresa_id', $this->empresa->id)
            ->where('modelo_admin_id', $this->minuta->id)->count());
    }

    public function test_ja_adotado_devolve_a_copia_ou_null(): void
    {
        $this->assertNull(AdocaoModeloService::jaAdotado($this->minuta, $this->empresa->id));

        $copia = AdocaoModeloService::adotar($this->minuta, $this->empresa->id, $this->autor);

        $this->assertSame($copia->id, AdocaoModeloService::jaAdotado($this->minuta, $this->empresa->id)?->id);
    }

    public function test_editar_a_copia_nao_altera_a_minuta(): void
    {
        $copia = AdocaoModeloService::adotar($this->minuta, $this->empresa->id, $this->autor);

        $copia->forceFill(['nome' => 'Meu contrato adaptado'])->save();

        $this->assertSame('Contrato de Locação', $this->minuta->fresh()->nome);
    }

    public function test_empresas_diferentes_recebem_copias_independentes(): void
    {
        $outra = Empresa::forceCreate([
            'razao_social' => 'Outra Empresa', 'cnpj' => '81.000.000/0001-00',
            'email' => 'outra-bib@exemplo.test',
        ]);

        $a = AdocaoModeloService::adotar($this->minuta, $this->empresa->id, $this->autor);
        $b = AdocaoModeloService::adotar($this->minuta, $outra->id, $this->autor);

        $this->assertNotSame($a->id, $b->id);
        $this->assertSame($this->empresa->id, $a->empresa_id);
        $this->assertSame($outra->id, $b->empresa_id);
    }

    public function test_copiar_arquivo_mantem_o_formato_de_nome_do_metodo_antigo(): void
    {
        // Fixa o formato de nome do arquivo copiado — 'modelo_<time>_<uniqid>.<ext>' —
        // que e o mesmo que copiarArquivoParaEmpresa produzia antes da extracao.
        // Sem este teste, a proxima "melhoria" no nome muda o formato sem ninguem notar.
        Storage::fake('public');
        Storage::disk('public')->put('modelos_admin/origem_teste.docx', 'conteudo');

        $destino = AdocaoModeloService::copiarArquivo('modelos_admin/origem_teste.docx', $this->empresa->id);

        $this->assertMatchesRegularExpression(
            '~^modelos/\d+/modelo_\d+_[a-f0-9]+\.docx$~',
            $destino
        );
        Storage::disk('public')->assertExists($destino);
        $this->assertSame('conteudo', Storage::disk('public')->get($destino));
    }

    public function test_adotar_grava_tamanho_bytes_do_arquivo_copiado(): void
    {
        // StorageQuotaService::calcularBytesUsados soma tamanho_bytes para
        // contabilizar o uso de disco — sem gravar aqui, o DOCX adotado ocupa
        // espaco real e some do calculo de quota.
        Storage::fake('public');
        Storage::disk('public')->put('modelos_admin/locacao.docx', 'conteudo do docx da minuta');

        $this->minuta->forceFill(['tipo_template' => 'docx', 'arquivo_docx' => 'modelos_admin/locacao.docx'])->save();

        $copia = AdocaoModeloService::adotar($this->minuta, $this->empresa->id, $this->autor);

        $this->assertNotNull($copia->arquivo_docx);
        $this->assertGreaterThan(0, $copia->tamanho_bytes);
        $this->assertSame(
            Storage::disk('public')->size($copia->arquivo_docx),
            $copia->tamanho_bytes
        );
    }

    public function test_copiar_arquivo_sem_extensao_na_origem_usa_docx(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('modelos_admin/origem_sem_extensao', 'conteudo');

        $destino = AdocaoModeloService::copiarArquivo('modelos_admin/origem_sem_extensao', $this->empresa->id);

        $this->assertMatchesRegularExpression(
            '~^modelos/\d+/modelo_\d+_[a-f0-9]+\.docx$~',
            $destino
        );
    }
}
