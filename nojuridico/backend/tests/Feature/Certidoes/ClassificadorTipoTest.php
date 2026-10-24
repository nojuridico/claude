<?php

namespace Tests\Feature\Certidoes;

use App\Models\CertidaoCategoria;
use App\Models\Empresa;
use App\Services\Certidoes\CatalogoTipos;
use App\Services\Certidoes\ClassificadorTipo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Classificacao por palavras-chave (sem IA) com os NOMES REAIS DE PRODUCAO
 * -- cada um tem de cair no tipo esperado do catalogo padrao (C1 da spec de
 * certidoes v3).
 */
class ClassificadorTipoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Grupo Classificador', 'cnpj' => '11.222.333/0001-44',
            'email' => 'classificador@exemplo.test', 'ativo' => true,
        ]);

        (new CatalogoTipos())->garantir($this->empresa->id);
    }

    /** @return \Illuminate\Support\Collection<int, CertidaoCategoria> */
    private function tipos(): \Illuminate\Support\Collection
    {
        return CertidaoCategoria::where('empresa_id', $this->empresa->id)->get();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nomesReaisDeProducao')]
    public function test_classifica_nome_real_de_producao_no_tipo_esperado(string $nomeReal, string $tipoEsperado): void
    {
        $tipo = (new ClassificadorTipo())->classificar($nomeReal, $this->tipos());

        $this->assertNotNull($tipo, "\"{$nomeReal}\" deveria classificar em \"{$tipoEsperado}\", mas não classificou em nada.");
        $this->assertSame($tipoEsperado, $tipo->nome, "\"{$nomeReal}\" classificou como \"{$tipo->nome}\", esperado \"{$tipoEsperado}\".");
    }

    public static function nomesReaisDeProducao(): array
    {
        return [
            'CRF' => [
                'Certificado de Regularidade do FGTS - CRF',
                'CRF — Regularidade do FGTS',
            ],
            'Distribuição cível 1º grau' => [
                'Certidão Estadual de Distribuições Cíveis',
                'Distribuição Cível — 1º grau SAJ (TJ)',
            ],
            'Distribuição cível 2º grau (en dash)' => [
                'Certidão Estadual de Distribuições Cíveis – Segundo Grau',
                'Distribuição Cível — 2º grau (TJ)',
            ],
            'Distribuição cível 2º grau (parênteses)' => [
                'Certidão Estadual de Distribuições Cíveis (Segundo Grau)',
                'Distribuição Cível — 2º grau (TJ)',
            ],
            'Comprovante CNPJ' => [
                'Comprovante de Inscrição e de Situação Cadastral',
                'Comprovante de Inscrição CNPJ',
            ],
            'Dívida Ativa Estadual' => [
                'Certidão Negativa de Débitos Inscritos da Dívida Ativa do Estado de São Paulo',
                'Dívida Ativa Estadual',
            ],
            'Simplificada' => [
                'Certidão Simplificada',
                'Certidão Simplificada (Junta Comercial)',
            ],
            'Específica' => [
                'Certidão Específica',
                'Certidão Específica (Junta Comercial)',
            ],
            'CND Estadual' => [
                'Certidão de Débitos Tributários Não Inscritos na Dívida Ativa do Estado de São Paulo',
                'CND Estadual — Débitos Tributários',
            ],
            'CND Federal' => [
                'Certidão Negativa de Débitos Relativos aos Tributos Federais e à Dívida Ativa da União',
                'CND Federal (Receita Federal/PGFN)',
            ],
            'Municipal Mobiliários' => [
                'Certidão Conjunta de Débitos de Tributos Mobiliários',
                'CND Municipal — Tributos Mobiliários',
            ],
            'CNDT' => [
                'Certidão Negativa de Débitos Trabalhistas',
                'CNDT — Débitos Trabalhistas',
            ],
        ];
    }

    public function test_nome_que_nao_casa_com_nada_fica_sem_tipo(): void
    {
        $tipo = (new ClassificadorTipo())->classificar('Ata de Reunião de Sócios', $this->tipos());

        $this->assertNull($tipo);
    }

    public function test_nome_vazio_fica_sem_tipo(): void
    {
        $tipo = (new ClassificadorTipo())->classificar(null, $this->tipos());

        $this->assertNull($tipo);
    }

    // ---------------------------------------------------------------------
    // Refinamento pelo texto do documento (v3.1) -- o problema real: 1º grau,
    // 2º grau e criminal do TJSP compartilham o MESMO nome genérico
    // "Certidão Estadual de Distribuições Cíveis" no legado.

    private const NOME_GENERICO_DISTRIBUICOES = 'Certidão Estadual de Distribuições Cíveis';

    /** Texto realista de uma certidão de 2º grau do TJSP -- título "(Segundo Grau)" e marcadores fortes da própria competência do 2º grau. */
    private const TEXTO_SEGUNDO_GRAU = <<<'TXT'
        TRIBUNAL DE JUSTICA DO ESTADO DE SAO PAULO
        CERTIDAO CIVEL N. 123.2026 - TRIBUNAL DE JUSTICA (SEGUNDO GRAU)
        CERTIDAO ESTADUAL DE DISTRIBUICOES CIVEIS
        Nos registros do Tribunal de Justica (Segundo Grau), abrangendo as Secoes de
        Direito Privado, Direito Publico, Camara Especial e Orgao Especial, referentes
        a 2a Instancia, nao constam distribuicoes em nome da parte interessada.
        TXT;

    /**
     * Texto realista de uma certidão de 1º grau do TJSP -- título "(Primeiro
     * Grau)"/"1ª Instância", e uma ressalva que CITA o Tribunal de Justiça
     * (Segundo Grau) e a Segunda Instância sem ser, ela mesma, uma certidão
     * de 2º grau. É o caso que a spec avisa para não confundir.
     */
    private const TEXTO_PRIMEIRO_GRAU = <<<'TXT'
        TRIBUNAL DE JUSTICA DO ESTADO DE SAO PAULO
        CERTIDAO CIVEL N. 456.2026 - COMARCAS E TURMAS RECURSAIS (PRIMEIRO GRAU)
        CERTIDAO ESTADUAL DE DISTRIBUICOES CIVEIS
        Referente a 1a Instancia, nao constam distribuicoes civeis em nome da parte
        interessada nas Comarcas e Turmas Recursais (Primeiro Grau). Esta certidao
        abrange somente o Primeiro Grau de jurisdicao; e necessario complementar com
        certidao do Tribunal de Justica (Segundo Grau), pois esta nao abrange a
        Segunda Instancia.
        TXT;

    public function test_nome_generico_com_texto_de_segundo_grau_classifica_como_segundo_grau(): void
    {
        $tipo = (new ClassificadorTipo())->classificar(
            self::NOME_GENERICO_DISTRIBUICOES,
            $this->tipos(),
            self::TEXTO_SEGUNDO_GRAU
        );

        $this->assertNotNull($tipo);
        $this->assertSame('Distribuição Cível — 2º grau (TJ)', $tipo->nome);
    }

    public function test_nome_generico_com_texto_de_primeiro_grau_continua_primeiro_grau(): void
    {
        $tipo = (new ClassificadorTipo())->classificar(
            self::NOME_GENERICO_DISTRIBUICOES,
            $this->tipos(),
            self::TEXTO_PRIMEIRO_GRAU
        );

        $this->assertNotNull($tipo);
        $this->assertSame(
            'Distribuição Cível — 1º grau SAJ (TJ)',
            $tipo->nome,
            'O texto do 1º grau cita "Segundo Grau"/"Segunda Instância" só como ressalva -- não pode virar 2º grau.'
        );
    }

    public function test_nome_generico_sem_texto_continua_classificando_so_pelo_nome(): void
    {
        $tipo = (new ClassificadorTipo())->classificar(self::NOME_GENERICO_DISTRIBUICOES, $this->tipos());

        $this->assertSame('Distribuição Cível — 1º grau SAJ (TJ)', $tipo->nome);
    }

    public function test_nome_generico_com_texto_criminal_classifica_como_distribuicao_criminal(): void
    {
        $texto = <<<'TXT'
            TRIBUNAL DE JUSTICA DO ESTADO DE SAO PAULO
            CERTIDAO ESTADUAL DE DISTRIBUICOES CRIMINAIS
            Nao constam distribuicoes de acoes penais / processos criminais em nome da
            parte interessada.
            TXT;

        $tipo = (new ClassificadorTipo())->classificar(self::NOME_GENERICO_DISTRIBUICOES, $this->tipos(), $texto);

        $this->assertNotNull($tipo);
        $this->assertSame('Distribuição Criminal (TJ)', $tipo->nome);
    }

    public function test_nome_de_distribuicoes_criminais_classifica_direto_pelo_nome(): void
    {
        $tipo = (new ClassificadorTipo())->classificar('Certidão Estadual de Distribuições Criminais', $this->tipos());

        $this->assertNotNull($tipo);
        $this->assertSame('Distribuição Criminal (TJ)', $tipo->nome);
    }

    public function test_texto_mencionando_divida_ativa_nao_sobrepoe_nome_que_ja_casou_crf(): void
    {
        $texto = <<<'TXT'
            CERTIFICADO DE REGULARIDADE DO FGTS - CRF
            Em caso de inadimplencia, os valores poderao ser inscritos em Divida Ativa
            da Uniao, sujeitos aos Debitos Tributarios correspondentes.
            TXT;

        $tipo = (new ClassificadorTipo())->classificar(
            'Certificado de Regularidade do FGTS - CRF',
            $this->tipos(),
            $texto
        );

        $this->assertNotNull($tipo);
        $this->assertSame(
            'CRF — Regularidade do FGTS',
            $tipo->nome,
            'Texto de CRF mencionando "dívida ativa" não pode virar Dívida Ativa/CND Estadual.'
        );
    }

    // ---------------------------------------------------------------------
    // SAJ x eproc (v3.2): o TJSP emite a distribuição cível de 1º grau por
    // DOIS sistemas -- o escritório precisa das duas, mas ambas caem no
    // legado com o MESMO nome genérico "Certidão Estadual de Distribuições
    // Cíveis". Textos reais de produção de cada sistema.

    private const TEXTO_SAJ_PRIMEIRO_GRAU = <<<'TXT'
        PODER JUDICIARIO
        TRIBUNAL DE JUSTICA DO ESTADO DE SAO PAULO
        CERTIDAO ESTADUAL DE DISTRIBUICOES CIVEIS
        CERTIDAO No: 4838074 FOLHA: 1/1
        A Diretoria de Servico Tecnico de Informacoes Civeis do(a) Comarca de
        Sao Paulo - Capital, no uso de suas atribuicoes legais, CERTIFICA E DA
        FE que, pesquisando os registros de distribuicoes de ACOES CIVEIS,
        FAMILIA E SUCESSOES, FALENCIAS, CONCORDATAS, RECUPERACOES JUDICIAIS E
        EXTRAJUDICIAIS, EXECUCOES FISCAIS E JUIZADOS ESPECIAIS, nao foi
        encontrado nenhum registro de distribuicao em nome da parte
        interessada.
        TXT;

    private const TEXTO_EPROC_PRIMEIRO_GRAU = <<<'TXT'
        CERTIDAO CIVEL No: 2604272
        Comarcas e Turmas Recursais (Primeiro Grau)
        CERTIFICAMOS que, pesquisando os registros de distribuicoes de ACOES
        CIVEIS EM GERAL no sistema eproc, verificamos NADA CONSTAR em nome de:
        NOME: EMPRESA EXEMPLO LTDA
        Raiz do CNPJ: 50.166.848
        TXT;

    public function test_nome_generico_com_texto_saj_continua_classificando_como_saj(): void
    {
        $tipo = (new ClassificadorTipo())->classificar(
            self::NOME_GENERICO_DISTRIBUICOES,
            $this->tipos(),
            self::TEXTO_SAJ_PRIMEIRO_GRAU
        );

        $this->assertNotNull($tipo);
        $this->assertSame('Distribuição Cível — 1º grau SAJ (TJ)', $tipo->nome);
    }

    public function test_nome_generico_com_texto_eproc_refina_para_eproc(): void
    {
        $tipo = (new ClassificadorTipo())->classificar(
            self::NOME_GENERICO_DISTRIBUICOES,
            $this->tipos(),
            self::TEXTO_EPROC_PRIMEIRO_GRAU
        );

        $this->assertNotNull($tipo);
        $this->assertSame('Distribuição Cível — 1º grau eproc (TJ)', $tipo->nome);
    }

    public function test_texto_de_segundo_grau_que_tambem_cita_eproc_continua_segundo_grau(): void
    {
        $texto = self::TEXTO_SEGUNDO_GRAU . "\nEmitida a partir de dados do sistema eproc.";

        $tipo = (new ClassificadorTipo())->classificar(
            self::NOME_GENERICO_DISTRIBUICOES,
            $this->tipos(),
            $texto
        );

        $this->assertNotNull($tipo);
        $this->assertSame(
            'Distribuição Cível — 2º grau (TJ)',
            $tipo->nome,
            'Uma certidão de 2º grau que também cite eproc não pode virar eproc de 1º grau.'
        );
    }

    public function test_nome_sem_match_classifica_pelo_cabecalho_do_texto(): void
    {
        $texto = <<<'TXT'
            CERTIFICADO DE REGULARIDADE DO FGTS
            Nada consta.
            TXT;

        $tipo = (new ClassificadorTipo())->classificar('Documento anexo.pdf', $this->tipos(), $texto);

        $this->assertNotNull($tipo);
        $this->assertSame('CRF — Regularidade do FGTS', $tipo->nome);
    }
}
