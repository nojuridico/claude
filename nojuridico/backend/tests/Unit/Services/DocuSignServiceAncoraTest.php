<?php

namespace Tests\Unit\Services;

use App\Models\Documento;
use App\Services\DocuSignService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Cobre a resolucao de ancora de assinatura/rubrica do DocuSign (S21, e a
 * rodada de correcao da revisao da Tarefa 1 -- C1/I2/I3):
 *
 * - C1: o anchorString enviado ao DocuSign precisa ser a FATIA CRUA EXATA do
 *   documento -- chaves e espacos das BORDAS inclusos (nao so o "miolo" do
 *   marcador) -- e ocultarMarcadoresAssinatura so pode esconder um marcador
 *   que REALMENTE ganhou uma ancora (nunca some campo de assinatura em
 *   silencio: um marcador detectado mas sem sufixo ativo fica visivel, como
 *   pista pro usuario).
 * - I2: o sufixo reconhecido e restrito a numerico legado ou papel de parte
 *   (com CONJUGE opcional) -- "{{ASSINATURA DO CLIENTE}}" e uma variavel
 *   comum, nao uma ancora, e nunca pode ser apagada da geracao/envio.
 * - I3: a grafia crua e guardada POR DOCUMENTO -- um envelope com anexo pode
 *   ter grafias diferentes do mesmo sufixo em documentos diferentes, e as
 *   DUAS precisam virar tab (nao "primeiro que aparecer").
 *
 * Roda via Reflection sobre uma instancia criada SEM o construtor (que exige
 * EmpresaDocuSignConfig com credenciais) -- os metodos exercitados aqui sao
 * puro processamento de string/regex/DOM, nao fazem nenhuma chamada HTTP nem
 * tocam banco.
 */
class DocuSignServiceAncoraTest extends TestCase
{
    private function invocarProtegido(object $instancia, string $metodo, array $args)
    {
        $ref = new ReflectionClass($instancia);
        $method = $ref->getMethod($metodo);
        $method->setAccessible(true);

        return $method->invokeArgs($instancia, $args);
    }

    private function novaInstancia(): DocuSignService
    {
        $ref = new ReflectionClass(DocuSignService::class);

        return $ref->newInstanceWithoutConstructor();
    }

    private function xmlComMarcador(string $marcador): string
    {
        return '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body><w:p><w:r><w:t xml:space="preserve">' . htmlspecialchars($marcador, ENT_XML1) . '</w:t></w:r></w:p></w:body>'
            . '</w:document>';
    }

    private function corDoPrimeiroRun(string $xmlResultado): ?string
    {
        $dom = new \DOMDocument();
        $dom->loadXML($xmlResultado);
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $cor = $xpath->query('//w:r/w:rPr/w:color')->item(0);

        return $cor instanceof \DOMElement ? $cor->getAttribute('w:val') : null;
    }

    // ===== resolverBlocosAssinatura() =====

    public function test_resolverBlocosAssinatura_mantem_marcador_solto_com_espaco_quando_papel_ativo(): void
    {
        $svc = $this->novaInstancia();
        $xml = 'Assine aqui: {{ASSINATURA _PARTE_2}} obrigado.';

        $resultado = $this->invocarProtegido($svc, 'resolverBlocosAssinatura', [$xml, 2, ['PARTE_1', 'PARTE_2']]);

        $this->assertStringContainsString('{{ASSINATURA _PARTE_2}}', $resultado);
    }

    public function test_resolverBlocosAssinatura_remove_marcador_solto_com_espaco_quando_papel_inativo(): void
    {
        $svc = $this->novaInstancia();
        $xml = 'Assine aqui: {{ASSINATURA _PARTE_2}} obrigado.';

        $resultado = $this->invocarProtegido($svc, 'resolverBlocosAssinatura', [$xml, 1, ['PARTE_1']]);

        $this->assertStringNotContainsString('ASSINATURA', $resultado);
    }

    public function test_resolverBlocosAssinatura_remove_bloco_condicional_com_marcador_espacado_inativo(): void
    {
        $svc = $this->novaInstancia();
        $xml = '{{se_inicio}}{{ASSINATURA _CONJUGE_PARTE_2}}{{se_fim}}';

        $resultado = $this->invocarProtegido($svc, 'resolverBlocosAssinatura', [$xml, 1, ['PARTE_1']]);

        $this->assertSame('', trim($resultado));
    }

    public function test_resolverBlocosAssinatura_mantem_bloco_condicional_com_marcador_espacado_ativo(): void
    {
        $svc = $this->novaInstancia();
        $xml = '{{se_inicio}}{{ASSINATURA _CONJUGE_PARTE_2}}{{se_fim}}';

        $resultado = $this->invocarProtegido($svc, 'resolverBlocosAssinatura', [$xml, 1, ['CONJUGE_PARTE_2']]);

        $this->assertStringContainsString('ASSINATURA _CONJUGE_PARTE_2', $resultado);
        $this->assertStringNotContainsString('{{se_inicio}}', $resultado);
    }

    public function test_resolverBlocosAssinatura_compatibilidade_com_marcador_numerico_legado(): void
    {
        $svc = $this->novaInstancia();
        $xml = '{{ASSINATURA_1}} {{ASSINATURA_3}}';

        $resultado = $this->invocarProtegido($svc, 'resolverBlocosAssinatura', [$xml, 2, []]);

        $this->assertStringContainsString('{{ASSINATURA_1}}', $resultado);
        $this->assertStringNotContainsString('ASSINATURA_3', $resultado);
    }

    // C1: espacos nas BORDAS do marcador precisam sobreviver intactos --
    // reconstruir sem eles faz o anchorString nao bater com o PDF depois.
    public function test_resolverBlocosAssinatura_preserva_espacos_das_bordas_do_marcador(): void
    {
        $svc = $this->novaInstancia();
        $xml = 'Assine: {{ ASSINATURA_PARTE_2 }} obrigado.';

        $resultado = $this->invocarProtegido($svc, 'resolverBlocosAssinatura', [$xml, 0, ['PARTE_2']]);

        $this->assertStringContainsString('{{ ASSINATURA_PARTE_2 }}', $resultado);
    }

    // I2: variavel comum que so COMECA parecido com um marcador de assinatura
    // nunca pode ser tratada como ancora e apagada.
    public function test_resolverBlocosAssinatura_nunca_apaga_variavel_comum_que_comeca_com_assinatura(): void
    {
        $svc = $this->novaInstancia();
        $xml = 'Campo: {{ASSINATURA DO CLIENTE}} preenchido.';

        $resultado = $this->invocarProtegido($svc, 'resolverBlocosAssinatura', [$xml, 0, []]);

        $this->assertSame($xml, $resultado);
    }

    // ===== obterAncorasAssinatura() =====

    public function test_obterAncorasAssinatura_detecta_marcador_com_espaco_e_preserva_grafia_bruta_com_chaves(): void
    {
        $svc = new class extends DocuSignService {
            public function __construct() {}

            protected function extrairTextoPlano(Documento $doc): ?string
            {
                return 'Texto com {{ASSINATURA _PARTE_2}} e {{RUBRICA_PARTE_1}}.';
            }

            public function obterAncorasPublico(array $documentos): array
            {
                return $this->obterAncorasAssinatura($documentos);
            }
        };

        $doc = new Documento();
        $doc->id = 1;
        $ancoras = $svc->obterAncorasPublico([$doc]);

        $this->assertSame(['PARTE_2'], $ancoras['assinatura']);
        $this->assertSame(['PARTE_1'], $ancoras['rubrica']);
        $this->assertSame('{{ASSINATURA _PARTE_2}}', $ancoras['assinatura_bruto'][1]['PARTE_2']);
        $this->assertSame('{{RUBRICA_PARTE_1}}', $ancoras['rubrica_bruto'][1]['PARTE_1']);
    }

    // I2: "{{ASSINATURA DO CLIENTE}}" nao e ancora -- nunca deveria virar
    // sufixo "DO_CLIENTE" nem ser removida do documento.
    public function test_obterAncorasAssinatura_ignora_variavel_comum_que_comeca_com_assinatura(): void
    {
        $svc = new class extends DocuSignService {
            public function __construct() {}

            protected function extrairTextoPlano(Documento $doc): ?string
            {
                return '{{ASSINATURA DO CLIENTE}} {{ASSINATURA_PARTE_1}}';
            }

            public function obterAncorasPublico(array $documentos): array
            {
                return $this->obterAncorasAssinatura($documentos);
            }
        };

        $doc = new Documento();
        $doc->id = 1;
        $ancoras = $svc->obterAncorasPublico([$doc]);

        $this->assertSame(['PARTE_1'], $ancoras['assinatura']);
    }

    // I3: envelope multi-documento (doc principal + anexo) com grafias
    // DIFERENTES do mesmo sufixo -- as duas precisam ser guardadas, nao so a
    // primeira encontrada.
    public function test_obterAncorasAssinatura_guarda_grafia_por_documento_nao_primeiro_que_aparecer(): void
    {
        $svc = new class extends DocuSignService {
            public function __construct() {}

            protected function extrairTextoPlano(Documento $doc): ?string
            {
                return $doc->id === 1
                    ? 'Documento principal: {{ASSINATURA _PARTE_2}}'
                    : 'Anexo: {{ASSINATURA_PARTE_2}}';
            }

            public function obterAncorasPublico(array $documentos): array
            {
                return $this->obterAncorasAssinatura($documentos);
            }

            public function grafiasPublico(array $ancoras, string $tipo, string $sufixo): array
            {
                return $this->grafiasBrutasDoSufixo($ancoras, $tipo, $sufixo);
            }
        };

        $docPrincipal = new Documento();
        $docPrincipal->id = 1;
        $anexo = new Documento();
        $anexo->id = 2;

        $ancoras = $svc->obterAncorasPublico([$docPrincipal, $anexo]);
        $grafias = $svc->grafiasPublico($ancoras, 'assinatura', 'PARTE_2');
        sort($grafias);

        $this->assertSame(['{{ASSINATURA _PARTE_2}}', '{{ASSINATURA_PARTE_2}}'], $grafias);
    }

    // ===== montarTabsSignatario() =====

    public function test_montarTabsSignatario_usa_grafia_original_do_marcador_com_espaco(): void
    {
        $svc = $this->novaInstancia();
        $ancoras = [
            'assinatura' => ['PARTE_2'],
            'rubrica' => [],
            'assinatura_bruto' => [1 => ['PARTE_2' => '{{ASSINATURA _PARTE_2}}']],
            'rubrica_bruto' => [],
        ];

        $tabs = $this->invocarProtegido($svc, 'montarTabsSignatario', [2, $ancoras, [], 'PARTE_2']);

        $this->assertSame('{{ASSINATURA _PARTE_2}}', $tabs['signHereTabs'][0]['anchorString']);
    }

    // C1: espaco nas BORDAS ("{{ ASSINATURA_PARTE_2 }}") precisa ser
    // preservado ate o anchorString final -- reconstruir sem ele (grupo 1
    // re-embrulhado em chaves) faz o DocuSign nao encontrar o marcador no
    // PDF (o campo de assinatura simplesmente nao aparece, sem nenhum erro).
    public function test_anchorString_bate_exatamente_com_marcador_com_espaco_nas_bordas_ponta_a_ponta(): void
    {
        $svc = new class extends DocuSignService {
            public function __construct() {}

            protected function extrairTextoPlano(Documento $doc): ?string
            {
                return 'Assine aqui: {{ ASSINATURA_PARTE_2 }}.';
            }

            public function obterAncorasPublico(array $documentos): array
            {
                return $this->obterAncorasAssinatura($documentos);
            }

            public function montarTabsPublico(int $numero, array $ancoras, array $posicoesManuais, ?string $papel): array
            {
                return $this->montarTabsSignatario($numero, $ancoras, $posicoesManuais, $papel);
            }
        };

        $doc = new Documento();
        $doc->id = 1;
        $ancoras = $svc->obterAncorasPublico([$doc]);
        $tabs = $svc->montarTabsPublico(1, $ancoras, [], 'PARTE_2');

        $this->assertSame('{{ ASSINATURA_PARTE_2 }}', $tabs['signHereTabs'][0]['anchorString']);
    }

    public function test_montarTabsSignatario_cai_pro_numero_sequencial_quando_signatario_sem_papel(): void
    {
        $svc = $this->novaInstancia();
        $ancoras = [
            'assinatura' => ['3'],
            'rubrica' => [],
            'assinatura_bruto' => [1 => ['3' => '{{ASSINATURA_3}}']],
            'rubrica_bruto' => [],
        ];

        $tabs = $this->invocarProtegido($svc, 'montarTabsSignatario', [3, $ancoras, [], null]);

        $this->assertSame('{{ASSINATURA_3}}', $tabs['signHereTabs'][0]['anchorString']);
    }

    public function test_montarTabsSignatario_sem_ancora_nao_gera_tab(): void
    {
        $svc = $this->novaInstancia();
        $ancoras = ['assinatura' => [], 'rubrica' => [], 'assinatura_bruto' => [], 'rubrica_bruto' => []];

        $tabs = $this->invocarProtegido($svc, 'montarTabsSignatario', [1, $ancoras, [], null]);

        $this->assertSame([], $tabs);
    }

    // I3: grafias diferentes do mesmo sufixo em documentos diferentes do
    // mesmo envelope precisam virar UMA tab cada (o DocuSign procura cada
    // anchorString em todos os documentos do envelope).
    public function test_montarTabsSignatario_gera_uma_tab_por_grafia_distinta_multi_documento(): void
    {
        $svc = $this->novaInstancia();
        $ancoras = [
            'assinatura' => ['PARTE_2'],
            'rubrica' => [],
            'assinatura_bruto' => [
                1 => ['PARTE_2' => '{{ASSINATURA _PARTE_2}}'],
                2 => ['PARTE_2' => '{{ASSINATURA_PARTE_2}}'],
            ],
            'rubrica_bruto' => [],
        ];

        $tabs = $this->invocarProtegido($svc, 'montarTabsSignatario', [2, $ancoras, [], 'PARTE_2']);
        $anchorStrings = array_column($tabs['signHereTabs'], 'anchorString');
        sort($anchorStrings);

        $this->assertSame(['{{ASSINATURA _PARTE_2}}', '{{ASSINATURA_PARTE_2}}'], $anchorStrings);
    }

    // ===== ocultarMarcadoresAssinatura() =====
    // C1: so pode esconder um marcador que REALMENTE ganhou ancora -- nunca
    // "some" um campo de assinatura em silencio.

    public function test_ocultarMarcadoresAssinatura_esconde_marcador_ancorado(): void
    {
        $svc = $this->novaInstancia();
        $xml = $this->xmlComMarcador('{{ASSINATURA_PARTE_2}}');

        $resultado = $this->invocarProtegido($svc, 'ocultarMarcadoresAssinatura', [$xml, 0, ['PARTE_2']]);

        $this->assertSame('FFFFFF', $this->corDoPrimeiroRun($resultado));
    }

    public function test_ocultarMarcadoresAssinatura_nao_esconde_marcador_detectado_sem_ancora_ativa(): void
    {
        $svc = $this->novaInstancia();
        $xml = $this->xmlComMarcador('{{ASSINATURA_CONJUGE_PARTE_2}}');

        // Nenhum signatario enviado tem o papel CONJUGE_PARTE_2 -- o marcador
        // foi detectado mas nao vai ganhar tab nenhuma; precisa continuar
        // visivel no PDF como pista, nao sumir em silencio.
        $resultado = $this->invocarProtegido($svc, 'ocultarMarcadoresAssinatura', [$xml, 0, ['PARTE_2']]);

        $this->assertNull($this->corDoPrimeiroRun($resultado));
    }

    public function test_ocultarMarcadoresAssinatura_nunca_esconde_run_com_texto_misto(): void
    {
        $svc = $this->novaInstancia();
        $xml = '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body><w:p><w:r><w:t>Assine: {{ASSINATURA_PARTE_2}} aqui</w:t></w:r></w:p></w:body>'
            . '</w:document>';

        $resultado = $this->invocarProtegido($svc, 'ocultarMarcadoresAssinatura', [$xml, 0, ['PARTE_2']]);

        $this->assertNull($this->corDoPrimeiroRun($resultado));
    }
}
