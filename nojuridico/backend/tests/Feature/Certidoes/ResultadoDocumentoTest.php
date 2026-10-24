<?php

namespace Tests\Feature\Certidoes;

use App\Services\Certidoes\ResultadoDocumento;
use Tests\TestCase;

/**
 * C2 da spec de certidoes v3 (legado), revisão pós-staging: deriva
 * `resultado` do TEXTO do PDF -- precedência "positiva com efeito(s) de
 * negativa" > "positiva" > "negativa", só na sentença certificante (~600
 * caracteres depois de "certifica(mos/o)") e no cabeçalho (~1500
 * caracteres), nunca no corpo inteiro (ver o comentário da classe).
 */
class ResultadoDocumentoTest extends TestCase
{
    private ResultadoDocumento $servico;

    protected function setUp(): void
    {
        parent::setUp();
        $this->servico = new ResultadoDocumento();
    }

    public function test_sem_texto_devolve_null(): void
    {
        $this->assertNull($this->servico->detectar(null));
        $this->assertNull($this->servico->detectar('   '));
    }

    public function test_texto_sem_marcador_nenhum_devolve_null(): void
    {
        $texto = 'Ata de Reunião de Sócios, sem nenhum resultado de certidão aqui.';

        $this->assertNull($this->servico->detectar($texto));
    }

    public function test_tjsp_eproc_nada_constar_e_negativa(): void
    {
        $texto = <<<'TXT'
            CERTIDAO CIVEL No: 2604272
            Comarcas e Turmas Recursais (Primeiro Grau)
            CERTIFICAMOS que, pesquisando os registros de distribuicoes de ACOES
            CIVEIS EM GERAL no sistema eproc, verificamos NADA CONSTAR em nome de:
            NOME: EMPRESA EXEMPLO LTDA
            Raiz do CNPJ: 50.166.848
            Esta certidão não abrange eventuais processos em segredo de justiça.
            TXT;

        $this->assertSame('negativa', $this->servico->detectar($texto));
    }

    public function test_crf_situacao_regular_e_negativa(): void
    {
        $texto = <<<'TXT'
            CERTIFICADO DE REGULARIDADE DO FGTS - CRF
            Certificamos que a empresa acima identificada encontra-se em situação
            REGULAR perante o Fundo de Garantia do Tempo de Serviço - FGTS.
            TXT;

        $this->assertSame('negativa', $this->servico->detectar($texto));
    }

    public function test_cnd_federal_positiva_com_efeitos_de_negativa(): void
    {
        $texto = <<<'TXT'
            CERTIDÃO POSITIVA COM EFEITOS DE NEGATIVA
            Nome: Empresa Exemplo Ltda
            A Secretaria Especial da Receita Federal do Brasil e a Procuradoria-Geral
            da Fazenda Nacional certificam que constam débitos em nome do
            contribuinte acima identificado, cuja exigibilidade se encontra
            suspensa nos termos da lei.
            TXT;

        $this->assertSame('positiva_efeito_negativa', $this->servico->detectar($texto));
    }

    public function test_cndt_positiva(): void
    {
        $texto = <<<'TXT'
            CERTIDÃO NEGATIVA DE DÉBITOS TRABALHISTAS
            CERTIFICAMOS que constam os seguintes processos trabalhistas em nome da
            parte interessada, conforme relação anexa a esta certidão.
            TXT;

        $this->assertSame('positiva', $this->servico->detectar($texto));
    }

    public function test_certidao_negativa_literal_e_negativa(): void
    {
        $texto = 'CERTIDÃO NEGATIVA DE DÉBITOS. Nada consta em nome do contribuinte.';

        $this->assertSame('negativa', $this->servico->detectar($texto));
    }

    /**
     * O caso que motivou restringir a busca à sentença certificante: o
     * "verificamos NADA CONSTAR" está na sentença, mas uma ressalva bem mais
     * adiante ainda cita "processos" -- isso NÃO pode virar "positiva" pelo
     * casamento solto de "consta(m) ... processo(s)".
     */
    public function test_ressalva_distante_mencionando_processos_nao_vira_positiva(): void
    {
        $enchimento = str_repeat('Texto de preenchimento sem relevância para o resultado. ', 20);

        $texto = 'CERTIFICAMOS que, pesquisando os registros, verificamos NADA CONSTAR em nome '
            . 'da parte interessada. ' . $enchimento
            . 'Esta certidão não substitui certidões de outros processos ou instâncias.';

        $this->assertSame('negativa', $this->servico->detectar($texto));
    }

    public function test_nao_constam_processos_continua_negativa_apesar_da_palavra_processos(): void
    {
        $texto = 'CERTIFICAMOS que não constam os seguintes processos em nome da parte interessada.';

        $this->assertSame('negativa', $this->servico->detectar($texto));
    }
}
