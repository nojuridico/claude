<?php

namespace Tests\Feature\Certidoes;

use App\Models\CertidaoCategoria;
use App\Models\Empresa;
use App\Services\Certidoes\CatalogoTipos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * C1 da spec de certidoes v3: a semeadura do catalogo padrao -- idempotente,
 * e reaproveitando (sem duplicar) uma categoria ja existente com o mesmo
 * nome (case-insensitive).
 */
class CatalogoTiposTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Grupo Catálogo', 'cnpj' => '11.222.333/0001-44',
            'email' => 'catalogo@exemplo.test', 'ativo' => true,
        ]);
    }

    public function test_garantir_semeia_o_catalogo_padrao_completo(): void
    {
        (new CatalogoTipos())->garantir($this->empresa->id);

        $total = CertidaoCategoria::where('empresa_id', $this->empresa->id)->count();
        $this->assertSame(count(CatalogoTipos::CATALOGO_PADRAO), $total);

        $crf = CertidaoCategoria::where('empresa_id', $this->empresa->id)->where('nome', 'CRF — Regularidade do FGTS')->first();
        $this->assertNotNull($crf);
        $this->assertTrue($crf->exigida);
        $this->assertSame('federal', $crf->esfera);
        $this->assertSame(30, $crf->validade_padrao_dias);
        $this->assertIsArray($crf->palavras_chave);
    }

    public function test_garantir_e_idempotente_nao_duplica_ao_chamar_de_novo(): void
    {
        $catalogo = new CatalogoTipos();
        $catalogo->garantir($this->empresa->id);
        $catalogo->garantir($this->empresa->id);
        $catalogo->garantir($this->empresa->id);

        $this->assertSame(
            count(CatalogoTipos::CATALOGO_PADRAO),
            CertidaoCategoria::where('empresa_id', $this->empresa->id)->count()
        );
    }

    public function test_categoria_existente_com_mesmo_nome_case_insensitive_e_reaproveitada_nao_duplicada(): void
    {
        $existente = CertidaoCategoria::create([
            'empresa_id' => $this->empresa->id,
            'nome' => 'crf — regularidade do fgts', // caixa diferente de propósito
            'ativa' => true,
        ]);

        (new CatalogoTipos())->garantir($this->empresa->id);

        $this->assertSame(
            count(CatalogoTipos::CATALOGO_PADRAO),
            CertidaoCategoria::where('empresa_id', $this->empresa->id)->count(),
            'Não deveria ter criado uma segunda linha para o mesmo nome.'
        );

        $existente->refresh();
        $this->assertTrue($existente->exigida);
        $this->assertSame('federal', $existente->esfera);
    }

    public function test_garantir_nao_sobrescreve_categoria_ja_semeada_ou_editada_a_mao(): void
    {
        $catalogo = new CatalogoTipos();
        $catalogo->garantir($this->empresa->id);

        $crf = CertidaoCategoria::where('empresa_id', $this->empresa->id)->where('nome', 'CRF — Regularidade do FGTS')->first();
        $crf->update(['exigida' => false, 'validade_padrao_dias' => 45]);

        $catalogo->garantir($this->empresa->id);

        $crf->refresh();
        $this->assertFalse($crf->exigida);
        $this->assertSame(45, $crf->validade_padrao_dias);
    }

    public function test_garantir_se_vazio_so_semeia_quando_a_empresa_nao_tem_nenhum_tipo(): void
    {
        CertidaoCategoria::create(['empresa_id' => $this->empresa->id, 'nome' => 'Categoria manual', 'ativa' => true]);

        (new CatalogoTipos())->garantirSeVazio($this->empresa->id);

        $this->assertSame(1, CertidaoCategoria::where('empresa_id', $this->empresa->id)->count());
    }

    public function test_garantir_se_vazio_semeia_quando_a_empresa_nao_tem_tipo_nenhum(): void
    {
        (new CatalogoTipos())->garantirSeVazio($this->empresa->id);

        $this->assertSame(count(CatalogoTipos::CATALOGO_PADRAO), CertidaoCategoria::where('empresa_id', $this->empresa->id)->count());
    }

    public function test_catalogo_e_isolado_por_empresa(): void
    {
        $outraEmpresa = Empresa::forceCreate([
            'razao_social' => 'Outra Empresa', 'cnpj' => '55.666.777/0001-88',
            'email' => 'outra-catalogo@exemplo.test', 'ativo' => true,
        ]);

        (new CatalogoTipos())->garantir($this->empresa->id);

        $this->assertSame(0, CertidaoCategoria::where('empresa_id', $outraEmpresa->id)->count());
    }
}
