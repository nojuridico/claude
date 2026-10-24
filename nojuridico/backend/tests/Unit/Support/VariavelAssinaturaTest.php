<?php

namespace Tests\Unit\Support;

use App\Support\VariavelAssinatura;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class VariavelAssinaturaTest extends TestCase
{
    // ===== normalizar() =====

    public static function nomesEquivalentesProvider(): array
    {
        return [
            'ja normalizado' => ['ASSINATURA_PARTE_2', 'ASSINATURA_PARTE_2'],
            'espaco em vez de underscore' => ['ASSINATURA _PARTE_2', 'ASSINATURA_PARTE_2'],
            'underscore duplicado' => ['ASSINATURA__PARTE_2', 'ASSINATURA_PARTE_2'],
            'minusculo' => ['assinatura_parte_2', 'ASSINATURA_PARTE_2'],
            'espacos multiplos' => ['ASSINATURA   PARTE   2', 'ASSINATURA_PARTE_2'],
            'espaco/underscore ao redor' => ['  ASSINATURA_PARTE_2  ', 'ASSINATURA_PARTE_2'],
            'tudo com espaco' => ['ASSINATURA CONJUGE PARTE 2', 'ASSINATURA_CONJUGE_PARTE_2'],
            // I1: NBSP (U+00A0) e narrow no-break space (U+202F) -- o Word
            // insere sozinho (Ctrl+Shift+Espaco, autocorrecao, colar de
            // conteudo web). Nem \s nem trim() nativos do PHP tratam isso
            // como espaco sem o tratamento explicito em normalizar().
            'NBSP no meio' => ["ASSINATURA\u{00A0}PARTE_2", 'ASSINATURA_PARTE_2'],
            'NBSP nas bordas' => ["\u{00A0}ASSINATURA_PARTE_2\u{00A0}", 'ASSINATURA_PARTE_2'],
            'narrow NBSP no meio' => ["ASSINATURA\u{202F}PARTE_2", 'ASSINATURA_PARTE_2'],
            'NBSP e underscore misturados' => ["ASSINATURA\u{00A0}_PARTE_2", 'ASSINATURA_PARTE_2'],
        ];
    }

    #[DataProvider('nomesEquivalentesProvider')]
    public function test_normalizar_trata_variacoes_de_espaco_e_underscore_como_equivalentes(string $entrada, string $esperado): void
    {
        $this->assertSame($esperado, VariavelAssinatura::normalizar($entrada));
    }

    // ===== eAncora() =====

    public static function ancorasProvider(): array
    {
        return [
            'numerica legada' => ['ASSINATURA_2', true],
            'numerica legada com espaco' => ['ASSINATURA 1', true],
            'rubrica numerica legada' => ['RUBRICA_1', true],
            'por papel de parte' => ['ASSINATURA_PARTE_2', true],
            'por papel com espaco (S19/S20)' => ['ASSINATURA _PARTE_2', true],
            'conjuge por papel' => ['ASSINATURA_CONJUGE_PARTE_2', true],
            'conjuge por papel com espaco' => ['ASSINATURA CONJUGE PARTE 2', true],
            'rubrica conjuge por papel' => ['RUBRICA_CONJUGE_PARTE_10', true],
            'case insensitivo' => ['assinatura_parte_2', true],
            'NBSP (I1)' => ["ASSINATURA\u{00A0}_PARTE_2", true],
            'nao e ancora: variavel comum' => ['NOME_CONTRATANTE', false],
            'nao e ancora: prefixo parecido' => ['ASSINATURA', false],
            'nao e ancora: string vazia' => ['', false],
            // I2: eAncora era `ASSINATURA_<qualquer coisa>` -- larga demais.
            // Uma variavel comum que so COMECA parecido com um marcador de
            // assinatura precisa continuar sendo uma variavel normal.
            'I2: variavel comum "ASSINATURA DO CLIENTE"' => ['ASSINATURA DO CLIENTE', false],
            'I2: variavel comum "RUBRICA DO PERITO"' => ['RUBRICA DO PERITO', false],
            'I2: ASSINATURA_DIGITAL nao e ancora' => ['ASSINATURA_DIGITAL', false],
            'I2: DATA_ASSINATURA nao e ancora (nao comeca com o prefixo)' => ['DATA_ASSINATURA', false],
            'I2: CLAUSULA_ASSINATURA_DIGITAL nao e ancora' => ['CLAUSULA_ASSINATURA_DIGITAL', false],
            'I2: PARTE sem numero nao e ancora' => ['ASSINATURA_PARTE', false],
            'I2: CONJUGE_PARTE sem numero nao e ancora' => ['ASSINATURA_CONJUGE_PARTE', false],
        ];
    }

    #[DataProvider('ancorasProvider')]
    public function test_eAncora_detecta_variavel_de_assinatura_mesmo_com_espaco(string $nome, bool $esperado): void
    {
        $this->assertSame($esperado, VariavelAssinatura::eAncora($nome));
    }

    // ===== partirMarcador() =====

    public function test_partirMarcador_separa_tipo_e_sufixo(): void
    {
        $this->assertSame(
            ['tipo' => 'assinatura', 'sufixo' => 'PARTE_2'],
            VariavelAssinatura::partirMarcador('ASSINATURA_PARTE_2')
        );
        $this->assertSame(
            ['tipo' => 'rubrica', 'sufixo' => 'CONJUGE_PARTE_1'],
            VariavelAssinatura::partirMarcador('RUBRICA_CONJUGE_PARTE_1')
        );
        $this->assertSame(
            ['tipo' => 'assinatura', 'sufixo' => '2'],
            VariavelAssinatura::partirMarcador('ASSINATURA _2')
        );
    }

    public function test_partirMarcador_retorna_null_para_nome_que_nao_e_ancora(): void
    {
        $this->assertNull(VariavelAssinatura::partirMarcador('NOME_CONTRATANTE'));
    }

    public function test_partirMarcador_retorna_null_para_variavel_comum_que_comeca_com_assinatura(): void
    {
        $this->assertNull(VariavelAssinatura::partirMarcador('ASSINATURA DO CLIENTE'));
    }

    // ===== papelDaAncora() =====

    public function test_papelDaAncora_reconhece_ancora_por_papel_de_parte(): void
    {
        $this->assertSame(
            ['tipo' => 'assinatura', 'conjuge' => false, 'numero_parte' => 2],
            VariavelAssinatura::papelDaAncora('ASSINATURA_PARTE_2')
        );
    }

    public function test_papelDaAncora_reconhece_ancora_de_conjuge_mesmo_com_espaco(): void
    {
        $this->assertSame(
            ['tipo' => 'assinatura', 'conjuge' => true, 'numero_parte' => 2],
            VariavelAssinatura::papelDaAncora('ASSINATURA _CONJUGE_PARTE_2')
        );
    }

    public function test_papelDaAncora_retorna_null_para_ancora_numerica_legada(): void
    {
        $this->assertNull(VariavelAssinatura::papelDaAncora('ASSINATURA_2'));
    }

    public function test_papelDaAncora_retorna_null_para_variavel_comum(): void
    {
        $this->assertNull(VariavelAssinatura::papelDaAncora('NOME_CONTRATANTE'));
    }

    // ===== PADRAO_MARCADOR (regex bruta usada pelo DocuSignService) =====

    public function test_padrao_marcador_casa_marcador_com_espaco_interno_preservando_grafia_original(): void
    {
        $texto = 'Assine aqui: {{ASSINATURA _PARTE_2}} obrigado.';
        preg_match('/' . VariavelAssinatura::PADRAO_MARCADOR . '/iu', $texto, $m);

        $this->assertSame('{{ASSINATURA _PARTE_2}}', $m[0] ?? null);
        $this->assertSame('ASSINATURA _PARTE_2', $m[1] ?? null);
    }

    // C1: os espacos das BORDAS (entre "{{" e o marcador, e entre o marcador
    // e "}}") tambem precisam estar no match INTEIRO ($m[0]) -- e esse texto
    // completo, chaves inclusas, que serve de anchorString pro DocuSign.
    public function test_padrao_marcador_preserva_espacos_das_bordas_no_match_completo(): void
    {
        $texto = 'Assine: {{ ASSINATURA_PARTE_2 }} obrigado.';
        preg_match('/' . VariavelAssinatura::PADRAO_MARCADOR . '/iu', $texto, $m);

        $this->assertSame('{{ ASSINATURA_PARTE_2 }}', $m[0] ?? null);
        $this->assertSame('ASSINATURA_PARTE_2', $m[1] ?? null);
    }

    public function test_padrao_marcador_casa_multiplos_marcadores_no_mesmo_texto(): void
    {
        $texto = '{{ASSINATURA_PARTE_1}} texto {{RUBRICA_PARTE_2}}';
        preg_match_all('/' . VariavelAssinatura::PADRAO_MARCADOR . '/iu', $texto, $m);

        $this->assertSame(['ASSINATURA_PARTE_1', 'RUBRICA_PARTE_2'], $m[1]);
    }

    // I2: o padrao de deteccao no texto bruto tambem precisa respeitar a
    // gramatica restrita -- nunca casar uma variavel comum.
    public function test_padrao_marcador_nao_casa_variavel_comum_que_comeca_com_assinatura(): void
    {
        $texto = 'Campo: {{ASSINATURA DO CLIENTE}} preenchido.';

        $this->assertSame(0, preg_match('/' . VariavelAssinatura::PADRAO_MARCADOR . '/iu', $texto));
    }

    // I1: NBSP dentro do marcador tambem precisa ser reconhecido pelo padrao
    // bruto (nao so por normalizar()) -- e o que obterAncorasAssinatura usa
    // pra encontrar a ancora no texto do .docx.
    public function test_padrao_marcador_casa_marcador_com_nbsp(): void
    {
        $texto = "Assine: {{ASSINATURA\u{00A0}PARTE_2}} obrigado.";

        $this->assertSame(1, preg_match('/' . VariavelAssinatura::PADRAO_MARCADOR . '/iu', $texto, $m));
        $this->assertSame("ASSINATURA\u{00A0}PARTE_2", $m[1]);
    }

    // ===== Paridade PHP × TS (I1) =====
    //
    // Nao ha test runner JS neste repo (sem vitest/jest, sem script "test"
    // no package.json) -- o fixture abaixo e a fonte da verdade compartilhada
    // entre este teste (roda toda vez que a suite PHP roda) e
    // frontend/scripts/verificar-paridade-assinatura.mjs (roda sob demanda
    // via `node`, importa o modulo TS de verdade -- Node 22+ importa .ts
    // nativamente). Ao mudar VariavelAssinatura::normalizar()/eAncora() OU
    // frontend/src/lib/variaveisAssinatura.ts, atualize o fixture E rode os
    // dois lados; ver task-1-report.md ("Fix round 1") pra evidencia de que
    // os dois bateram na ultima vez que isso foi verificado manualmente.
    public function test_paridade_com_o_front_usa_fixture_compartilhado(): void
    {
        $caminho = __DIR__ . '/../../fixtures/variaveis_assinatura_paridade.json';
        $this->assertFileExists($caminho);

        $casos = json_decode(file_get_contents($caminho), true, flags: JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($casos, 'fixture de paridade vazio');

        foreach ($casos as $caso) {
            $this->assertSame(
                $caso['ehAncora'],
                VariavelAssinatura::eAncora($caso['entrada']),
                'eAncora(' . json_encode($caso['entrada']) . ') deveria ser ' . var_export($caso['ehAncora'], true)
                . ' -- descricao do caso: ' . ($caso['descricao'] ?? '(sem descricao)')
            );
        }
    }
}
