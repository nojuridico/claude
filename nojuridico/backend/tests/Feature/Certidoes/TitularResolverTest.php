<?php

namespace Tests\Feature\Certidoes;

use App\Models\Empresa;
use App\Models\Parte;
use App\Services\Certidoes\TitularResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * D2 da spec de certidoes v2: o titular casa pelo DOCUMENTO (CNPJ/CPF), com
 * o nome normalizado como último recurso -- nunca o contrário. Estes testes
 * fixam o dígito verificador de verdade (a IA inventava sufixos como
 * "/0000-00", que são CNPJs inválidos), a raiz como fallback, e o
 * isolamento por empresa.
 */
class TitularResolverTest extends TestCase
{
    use RefreshDatabase;

    private TitularResolver $resolver;

    private Empresa $empresa;

    private Empresa $outraEmpresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = new TitularResolver();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Grupo Titulares', 'cnpj' => '11.222.333/0001-44',
            'email' => 'titulares@exemplo.test', 'ativo' => true,
        ]);
        $this->outraEmpresa = Empresa::forceCreate([
            'razao_social' => 'Outra Empresa', 'cnpj' => '55.666.777/0001-88',
            'email' => 'outra@exemplo.test', 'ativo' => true,
        ]);
    }

    private function parte(array $atributos): Parte
    {
        return Parte::create(array_merge([
            'empresa_id' => $this->empresa->id,
            'tipo' => 'pj',
            'ativo' => true,
        ], $atributos));
    }

    // ---- Dígito verificador ----

    public function test_cnpj_com_dv_valido_e_reconhecido(): void
    {
        // Real (Espirito Santo Empreendimento, do problema descrito na spec).
        $this->assertTrue(TitularResolver::cnpjValido('12081176000102'));
    }

    public function test_cnpj_com_sufixo_inventado_e_invalido(): void
    {
        $this->assertFalse(TitularResolver::cnpjValido('12081176000000')); // "/0000-00"
        $this->assertFalse(TitularResolver::cnpjValido('50166848000000'));
    }

    public function test_cpf_com_dv_valido_e_reconhecido(): void
    {
        $this->assertTrue(TitularResolver::cpfValido('23342042850'));
        $this->assertTrue(TitularResolver::cpfValido('14922965890'));
    }

    public function test_cpf_com_dv_invalido_e_rejeitado(): void
    {
        $this->assertFalse(TitularResolver::cpfValido('11111111111'));
        $this->assertFalse(TitularResolver::cpfValido('12345678900'));
    }

    // ---- Casamento por CNPJ completo ----

    public function test_casa_por_cnpj_completo_quando_a_parte_ja_tem_o_cnpj_inteiro(): void
    {
        $parte = $this->parte(['razao_social' => 'Espirito Santo SPE Ltda', 'documento' => '12.081.176/0001-02']);

        $resultado = $this->resolver->resolver($this->empresa->id, 'ESPIRITO SANTO SPE LTDA', '12081176000102');

        $this->assertSame($parte->id, $resultado->parte?->id);
        $this->assertSame('cnpj', $resultado->criterio);
        $this->assertSame('pj', $resultado->tipo);
    }

    // ---- Raiz como fallback ----

    public function test_dv_invalido_cai_para_a_raiz_e_casa_com_parte_da_mesma_raiz(): void
    {
        $parte = $this->parte(['razao_social' => 'Espirito Santo SPE Ltda', 'documento' => '12.081.176/0001-02']);

        // A mesma empresa, mas a IA "completou" com um sufixo invalido.
        $resultado = $this->resolver->resolver($this->empresa->id, 'ESPIRITO SANTO SPE LTDA', '12081176000000');

        $this->assertSame($parte->id, $resultado->parte?->id);
        $this->assertSame('raiz_cnpj', $resultado->criterio);
    }

    public function test_so_a_raiz_no_documento_ja_casa_direto(): void
    {
        $parte = $this->parte(['razao_social' => 'Dois Continentes Ltda', 'documento' => '47.792.810']);

        $resultado = $this->resolver->resolver($this->empresa->id, 'DOIS CONTINENTES LTDA', '47792810');

        $this->assertSame($parte->id, $resultado->parte?->id);
        $this->assertSame('raiz_cnpj', $resultado->criterio);
    }

    public function test_raizes_diferentes_nao_casam(): void
    {
        $this->parte(['razao_social' => 'Espirito Santo SPE Ltda', 'documento' => '12.081.176/0001-02']);

        $resultado = $this->resolver->resolver($this->empresa->id, 'OUTRA EMPRESA LTDA', '99999999000102');

        $this->assertNull($resultado->parte);
    }

    public function test_matriz_e_preferida_sobre_filial_na_mesma_raiz(): void
    {
        $filial = $this->parte(['razao_social' => 'Acuri Filial', 'documento' => '50.166.848/0002-44']);
        $matriz = $this->parte(['razao_social' => 'Acuri Matriz', 'documento' => '50.166.848/0001-63']);

        $resultado = $this->resolver->resolver($this->empresa->id, 'ACURI', '50166848'); // só a raiz

        $this->assertSame($matriz->id, $resultado->parte?->id);
        $this->assertNotSame($filial->id, $resultado->parte?->id);
    }

    public function test_sem_matriz_entre_os_candidatos_usa_o_menor_id(): void
    {
        $primeira = $this->parte(['razao_social' => 'Filial A', 'documento' => '50.166.848/0002-44']);
        $this->parte(['razao_social' => 'Filial B', 'documento' => '50.166.848/0003-25']);

        $resultado = $this->resolver->resolver($this->empresa->id, 'ACURI', '50166848');

        $this->assertSame($primeira->id, $resultado->parte?->id);
    }

    // ---- CPF ----

    public function test_casa_pessoa_fisica_por_cpf(): void
    {
        $pf = $this->parte(['tipo' => 'pf', 'nome_fantasia' => 'Antonio Barbero Martinez', 'documento' => '233.420.428-50']);

        $resultado = $this->resolver->resolver($this->empresa->id, 'ANTONIO BARBERO MARTINEZ', '23342042850');

        $this->assertSame($pf->id, $resultado->parte?->id);
        $this->assertSame('cpf', $resultado->criterio);
        $this->assertSame('pf', $resultado->tipo);
    }

    public function test_cpf_invalido_fica_sem_documento_mas_ainda_tenta_nome(): void
    {
        $pf = $this->parte(['tipo' => 'pf', 'nome_fantasia' => 'Fulano de Tal']);

        $resultado = $this->resolver->resolver($this->empresa->id, 'FULANO DE TAL', '11111111111', 'pf');

        $this->assertNull($resultado->documentoNormalizado);
        $this->assertSame($pf->id, $resultado->parte?->id);
        $this->assertSame('nome', $resultado->criterio);
    }

    // ---- Nome normalizado (sem documento) ----

    public function test_sem_documento_casa_pelo_nome_normalizado_ignorando_sufixo_societario(): void
    {
        $parte = $this->parte(['razao_social' => 'Espirito Santo Empreendimento Imobiliario Acurui SPE Ltda']);

        // "LTDA." com ponto, sem CNPJ nenhum.
        $resultado = $this->resolver->resolver(
            $this->empresa->id,
            'ESPIRITO SANTO EMPREENDIMENTO IMOBILIARIO ACURUI SPE LTDA.',
            null
        );

        $this->assertSame($parte->id, $resultado->parte?->id);
        $this->assertSame('nome', $resultado->criterio);
    }

    public function test_nome_normalizado_ignora_acento_caixa_e_pontuacao(): void
    {
        $this->assertSame(
            TitularResolver::normalizarNome('Espírito Santo, S.A.'),
            TitularResolver::normalizarNome('ESPIRITO SANTO SA')
        );
    }

    public function test_nada_casa_fica_sem_titular(): void
    {
        $resultado = $this->resolver->resolver($this->empresa->id, 'Empresa Totalmente Desconhecida Ltda', null);

        $this->assertNull($resultado->parte);
        $this->assertNull($resultado->criterio);
    }

    // ---- Isolamento por empresa ----

    public function test_isolamento_por_empresa_nao_casa_parte_de_outra_empresa(): void
    {
        Parte::create([
            'empresa_id' => $this->outraEmpresa->id,
            'tipo' => 'pj',
            'razao_social' => 'Espirito Santo SPE Ltda',
            'documento' => '12.081.176/0001-02',
            'ativo' => true,
        ]);

        $resultado = $this->resolver->resolver($this->empresa->id, 'ESPIRITO SANTO SPE LTDA', '12081176000102');

        $this->assertNull($resultado->parte);
    }

    // ---- criarParte ----

    public function test_criar_parte_pj_preenche_razao_social_documento_e_status_completo(): void
    {
        $resultado = $this->resolver->resolver($this->empresa->id, 'Nova Empresa Ltda', '11444777000161');

        $parte = $this->resolver->criarParte($this->empresa->id, $resultado);

        $this->assertSame('pj', $parte->tipo);
        $this->assertSame('Nova Empresa Ltda', $parte->razao_social);
        $this->assertNotNull($parte->documento);
        $this->assertTrue($parte->ativo);
        $this->assertSame('aprovada', $parte->status_cadastro);
        $this->assertSame($this->empresa->id, $parte->empresa_id);
    }

    public function test_criar_parte_pf_preenche_nome_fantasia(): void
    {
        $resultado = $this->resolver->resolver($this->empresa->id, 'Fulano de Tal', '23342042850');

        $parte = $this->resolver->criarParte($this->empresa->id, $resultado);

        $this->assertSame('pf', $parte->tipo);
        $this->assertSame('Fulano de Tal', $parte->nome_fantasia);
    }

    public function test_criar_parte_sem_tipo_lanca_excecao(): void
    {
        $resultado = $this->resolver->resolver($this->empresa->id, null, null);

        $this->expectException(\InvalidArgumentException::class);
        $this->resolver->criarParte($this->empresa->id, $resultado);
    }

    // ---- atualizarDocumentoSeIncompleto ----

    public function test_atualiza_documento_da_parte_de_raiz_para_o_cnpj_completo(): void
    {
        $parte = $this->parte(['razao_social' => 'Acuri', 'documento' => '50.166.848']);

        $resultado = $this->resolver->resolver($this->empresa->id, 'Acuri', '50166848000163');

        $atualizou = $this->resolver->atualizarDocumentoSeIncompleto($parte, $resultado);

        $this->assertTrue($atualizou);
        $this->assertSame('50.166.848/0001-63', $parte->fresh()->documento);
    }

    public function test_nao_atualiza_quando_a_parte_ja_tem_o_cnpj_completo(): void
    {
        $parte = $this->parte(['razao_social' => 'Acuri', 'documento' => '50.166.848/0001-63']);

        $resultado = $this->resolver->resolver($this->empresa->id, 'Acuri', '50166848000163');

        $atualizou = $this->resolver->atualizarDocumentoSeIncompleto($parte, $resultado);

        $this->assertFalse($atualizou);
    }
}
