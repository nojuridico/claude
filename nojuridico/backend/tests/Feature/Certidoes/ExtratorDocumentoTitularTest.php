<?php

namespace Tests\Feature\Certidoes;

use App\Services\Certidoes\ExtratorDocumentoTitular;
use Tests\TestCase;

/**
 * `--revalidar-titular` de `certidoes:organizar`: acha o documento do
 * TITULAR direto do texto do PDF -- prioridade (1) rótulo típico no
 * cabeçalho, (2) primeiro CNPJ com DV válido do cabeçalho, (3) mesma busca
 * no resto do texto, cortado antes de uma seção societária (sócio/quadro
 * societário/administrador/capital).
 */
class ExtratorDocumentoTitularTest extends TestCase
{
    private ExtratorDocumentoTitular $extrator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extrator = new ExtratorDocumentoTitular();
    }

    public function test_raiz_apos_raiz_do_cnpj(): void
    {
        $texto = "CERTIDAO CIVEL\nNOME: EMPRESA EXEMPLO LTDA\nRaiz do CNPJ: 50.166.848\n";

        $this->assertSame('50166848', $this->extrator->extrair($texto));
    }

    public function test_cnpj_completo_apos_label_cnpj(): void
    {
        $texto = "CERTIDAO SIMPLIFICADA\nEMPRESA: EMPRESA EXEMPLO LTDA\nCNPJ: 12.345.678/0001-95\n";

        $this->assertSame('12345678000195', $this->extrator->extrair($texto));
    }

    public function test_cnpj_apos_inscrito_no_cnpj_mf_sob_o_no(): void
    {
        $texto = 'EMPRESA EXEMPLO LTDA, inscrita no CNPJ/MF sob o nº 12.345.678/0001-95, '
            . 'vem requerer a presente certidão.';

        $this->assertSame('12345678000195', $this->extrator->extrair($texto));
    }

    public function test_primeiro_cnpj_valido_do_cabecalho_sem_rotulo(): void
    {
        $texto = "CERTIDAO\nEMPRESA EXEMPLO LTDA - 12.345.678/0001-95\nNada consta.";

        $this->assertSame('12345678000195', $this->extrator->extrair($texto));
    }

    public function test_cnpj_de_socio_em_quadro_societario_e_ignorado(): void
    {
        // Sem CNPJ nenhum no cabeçalho -- só o da JUCESP no NIRE -- e o
        // único CNPJ "de verdade" no texto está na seção de QUADRO
        // SOCIETÁRIO (o do sócio pessoa jurídica), que não é o titular.
        $texto = "CERTIDAO SIMPLIFICADA\nNIRE: 35224272267\nDATA DA CONSTITUICAO: 18/05/2010\n"
            . "Sede: Sao Paulo/SP\n\n"
            . "QUADRO SOCIETARIO\nSOCIO: OUTRA EMPRESA LTDA - CNPJ: 99.887.766/0001-05\n";

        $this->assertNull($this->extrator->extrair($texto));
    }

    public function test_cnpj_do_titular_apos_nire_e_antes_do_quadro_societario_e_encontrado(): void
    {
        // A Simplificada real: NIRE no topo, CNPJ do PRÓPRIO titular só
        // aparece bem mais abaixo -- nenhum documento no CABEÇALHO (por
        // isso o preenchimento longo, pra empurrar o CNPJ do titular pra
        // além dos ~2500 caracteres do cabeçalho), forçando o passo (3):
        // procurar no resto do texto, cortado ANTES da seção societária.
        $preenchimento = str_repeat('Texto de preenchimento sem nenhum documento aqui. ', 60);

        $texto = "CERTIDAO SIMPLIFICADA\nNIRE: 35224272267\nDATA DA CONSTITUICAO: 18/05/2010\n"
            . $preenchimento
            . "CNPJ: 50.166.848/0001-63\n\n"
            . "QUADRO SOCIETARIO\nSOCIO: OUTRA EMPRESA LTDA - CNPJ: 99.887.766/0001-05\n";

        $this->assertSame('50166848000163', $this->extrator->extrair($texto));
    }

    public function test_sem_cnpj_nenhum_devolve_null(): void
    {
        $texto = "CERTIDAO SIMPLIFICADA\nNIRE: 35224272267\nDATA DA CONSTITUICAO: 18/05/2010\n";

        $this->assertNull($this->extrator->extrair($texto));
    }

    public function test_cnpj_com_dv_invalido_no_cabecalho_e_ignorado(): void
    {
        // "12.345.678/0001-99" tem DV inválido (o correto é -95) -- não
        // pode ser aceito como "primeiro CNPJ válido do cabeçalho".
        $texto = 'CERTIDAO - EMPRESA EXEMPLO LTDA - 12.345.678/0001-99 - documento inválido.';

        $this->assertNull($this->extrator->extrair($texto));
    }
}
