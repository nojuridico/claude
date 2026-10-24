<?php

namespace Tests\Feature\Certidoes;

use App\Models\Certidao;
use App\Models\CertidaoCategoria;
use App\Models\Empresa;
use App\Models\Parte;
use App\Services\Certidoes\CatalogoTipos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * `certidoes:organizar` -- semeia o catalogo, classifica o legado pelos
 * NOMES REAIS de producao, aplica o resultado legado (C2) e reconstroi
 * vigente/substituida (C3). `--dry-run` roda em transacao com ROLLBACK,
 * igual ao `certidoes:vincular-titulares`.
 */
class OrganizarCertidoesCommandTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private Parte $parte;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Espírito Santo Holding', 'cnpj' => '11.222.333/0001-44',
            'email' => 'organizar@exemplo.test', 'ativo' => true,
        ]);

        $this->parte = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Espírito Santo SPE Ltda', 'ativo' => true,
        ]);
    }

    /** Um PDF de verdade (FPDF, já dependência da casa) com o texto dado, uma linha por Cell. */
    private function anexarPdfComTexto(Certidao $certidao, string $texto): void
    {
        $pdf = new \FPDF();
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', '', 11);
        foreach (explode("\n", $texto) as $linha) {
            $pdf->Cell(0, 6, trim($linha), 0, 1);
        }
        $bytes = $pdf->Output('S');

        $path = "certidoes/{$this->empresa->id}/certidao_{$certidao->id}.pdf";
        Storage::disk('public')->put($path, $bytes);

        $certidao->update(['anexo' => asset('storage/' . $path)]);
    }

    /** As certidoes com os nomes reais de producao citados na spec, sem tipo (categoria_id nulo) e sem titular. */
    private function semearCertidoesReais(): void
    {
        $nomes = [
            'Certificado de Regularidade do FGTS - CRF',
            'Certidão Estadual de Distribuições Cíveis',
            'Certidão Estadual de Distribuições Cíveis – Segundo Grau',
            'Comprovante de Inscrição e de Situação Cadastral',
            'Certidão Negativa de Débitos Inscritos da Dívida Ativa do Estado de São Paulo',
            'Certidão Simplificada',
            'Certidão Específica',
            'Certidão de Débitos Tributários Não Inscritos na Dívida Ativa do Estado de São Paulo',
            'Certidão Negativa de Débitos Relativos aos Tributos Federais e à Dívida Ativa da União',
            'Certidão Conjunta de Débitos de Tributos Mobiliários',
            'Certidão Negativa de Débitos Trabalhistas',
            'Um Documento Qualquer Sem Tipo Correspondente',
        ];

        foreach ($nomes as $nome) {
            Certidao::create([
                'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id,
                'nome' => $nome, 'ativa' => true,
            ]);
        }
    }

    public function test_dry_run_nao_grava_nada(): void
    {
        $this->semearCertidoesReais();

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id, '--dry-run' => true])
            ->assertExitCode(0);

        $this->assertSame(0, CertidaoCategoria::where('empresa_id', $this->empresa->id)->count());
        $this->assertSame(0, Certidao::where('empresa_id', $this->empresa->id)->whereNotNull('categoria_id')->count());
    }

    public function test_classifica_os_nomes_reais_de_producao_nos_tipos_esperados(): void
    {
        $this->semearCertidoesReais();

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])->assertExitCode(0);

        $mapa = [
            'Certificado de Regularidade do FGTS - CRF' => 'CRF — Regularidade do FGTS',
            'Certidão Estadual de Distribuições Cíveis' => 'Distribuição Cível — 1º grau SAJ (TJ)',
            'Certidão Estadual de Distribuições Cíveis – Segundo Grau' => 'Distribuição Cível — 2º grau (TJ)',
            'Comprovante de Inscrição e de Situação Cadastral' => 'Comprovante de Inscrição CNPJ',
            'Certidão Negativa de Débitos Inscritos da Dívida Ativa do Estado de São Paulo' => 'Dívida Ativa Estadual',
            'Certidão Simplificada' => 'Certidão Simplificada (Junta Comercial)',
            'Certidão Específica' => 'Certidão Específica (Junta Comercial)',
            'Certidão de Débitos Tributários Não Inscritos na Dívida Ativa do Estado de São Paulo' => 'CND Estadual — Débitos Tributários',
            'Certidão Negativa de Débitos Relativos aos Tributos Federais e à Dívida Ativa da União' => 'CND Federal (Receita Federal/PGFN)',
            'Certidão Conjunta de Débitos de Tributos Mobiliários' => 'CND Municipal — Tributos Mobiliários',
            'Certidão Negativa de Débitos Trabalhistas' => 'CNDT — Débitos Trabalhistas',
        ];

        foreach ($mapa as $nome => $tipoEsperado) {
            $certidao = Certidao::where('empresa_id', $this->empresa->id)->where('nome', $nome)->first();
            $this->assertNotNull($certidao->categoria_id, "\"{$nome}\" ficou sem tipo.");
            $this->assertSame($tipoEsperado, $certidao->categoriaRelation->nome, "\"{$nome}\" classificou errado.");
        }

        $semTipo = Certidao::where('empresa_id', $this->empresa->id)
            ->where('nome', 'Um Documento Qualquer Sem Tipo Correspondente')->first();
        $this->assertNull($semTipo->categoria_id);
    }

    public function test_aplica_resultado_legado_e_nao_sobrescreve_explicito(): void
    {
        $comApontamento = Certidao::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'CND', 'ativa' => true,
            'possui_apontamentos_pendencias' => true,
        ]);
        $jaConfirmada = Certidao::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'CND', 'ativa' => true,
            'possui_apontamentos_pendencias' => true, 'resultado' => 'negativa',
        ]);

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])->assertExitCode(0);

        $this->assertSame('positiva', $comApontamento->fresh()->resultado);
        $this->assertSame('negativa', $jaConfirmada->fresh()->resultado); // nao sobrescreve.
    }

    public function test_reconstroi_vigente_e_substituida_por_titular_e_tipo(): void
    {
        $tipo = CertidaoCategoria::create(['empresa_id' => $this->empresa->id, 'nome' => 'CRF', 'ativa' => true]);

        $antiga = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id, 'categoria_id' => $tipo->id,
            'nome' => 'CRF', 'data_emissao' => '2026-01-01', 'ativa' => true,
        ]);
        $nova = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id, 'categoria_id' => $tipo->id,
            'nome' => 'CRF', 'data_emissao' => '2026-06-01', 'ativa' => true,
        ]);

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])->assertExitCode(0);

        $this->assertSame($nova->id, $antiga->fresh()->substituida_por_id);
        $this->assertNull($nova->fresh()->substituida_por_id);
    }

    public function test_e_idempotente(): void
    {
        $this->semearCertidoesReais();

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])->assertExitCode(0);
        $totalDepoisDaPrimeira = CertidaoCategoria::where('empresa_id', $this->empresa->id)->count();

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])->assertExitCode(0);
        $totalDepoisDaSegunda = CertidaoCategoria::where('empresa_id', $this->empresa->id)->count();

        $this->assertSame($totalDepoisDaPrimeira, $totalDepoisDaSegunda);
    }

    // -----------------------------------------------------------------
    // --reclassificar com o texto do PDF (v3.1): o problema real de
    // producao -- 1º e 2º grau do TJSP salvos com o MESMO nome generico,
    // classificados (sem texto) como 1º grau, com a de 2º grau "substituindo"
    // errado a de 1º grau (C3). `--reclassificar` reroda com o texto do PDF
    // e reconstroi C3 do zero, desfazendo a substituicao errada.

    private const NOME_GENERICO = 'Certidão Estadual de Distribuições Cíveis';

    private const TEXTO_SEGUNDO_GRAU = <<<'TXT'
        TRIBUNAL DE JUSTICA DO ESTADO DE SAO PAULO
        CERTIDAO CIVEL N. 123.2026 - TRIBUNAL DE JUSTICA (SEGUNDO GRAU)
        CERTIDAO ESTADUAL DE DISTRIBUICOES CIVEIS
        Nos registros do Tribunal de Justica (Segundo Grau), abrangendo as Secoes de
        Direito Privado, Direito Publico, Camara Especial e Orgao Especial, referentes
        a 2a Instancia, nao constam distribuicoes em nome da parte interessada.
        TXT;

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

    public function test_reclassificar_com_texto_do_pdf_corrige_1_e_2_grau_e_ambos_ficam_vigentes(): void
    {
        (new CatalogoTipos())->garantir($this->empresa->id);
        $tipo1Grau = CertidaoCategoria::where('empresa_id', $this->empresa->id)
            ->where('nome', 'Distribuição Cível — 1º grau SAJ (TJ)')->firstOrFail();
        $tipo2Grau = CertidaoCategoria::where('empresa_id', $this->empresa->id)
            ->where('nome', 'Distribuição Cível — 2º grau (TJ)')->firstOrFail();

        // Estado ANTES da correção: as duas certidões (na verdade uma de 1º e
        // outra de 2º grau) foram salvas com o mesmo nome genérico e uma
        // rodada anterior do `certidoes:organizar` (sem o texto do PDF)
        // classificou as duas como 1º grau -- e a de 2º grau "substituiu"
        // errado a de 1º (C3 pelo nome só, sem saber que eram tipos diferentes).
        $primeiroGrau = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id,
            'categoria_id' => $tipo1Grau->id, 'nome' => self::NOME_GENERICO,
            'data_emissao' => '2026-01-10', 'ativa' => true,
        ]);
        $segundoGrau = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id,
            'categoria_id' => $tipo1Grau->id, 'nome' => self::NOME_GENERICO,
            'data_emissao' => '2026-02-10', 'ativa' => true,
        ]);
        $primeiroGrau->update(['substituida_por_id' => $segundoGrau->id]);

        $this->anexarPdfComTexto($primeiroGrau, self::TEXTO_PRIMEIRO_GRAU);
        $this->anexarPdfComTexto($segundoGrau, self::TEXTO_SEGUNDO_GRAU);

        $this->artisan('certidoes:organizar', [
            '--empresa' => $this->empresa->id,
            '--reclassificar' => true,
        ])->assertExitCode(0);

        $primeiroGrau->refresh();
        $segundoGrau->refresh();

        $this->assertSame($tipo1Grau->id, $primeiroGrau->categoria_id, 'A certidão de 1º grau não deveria mudar de tipo.');
        $this->assertSame($tipo2Grau->id, $segundoGrau->categoria_id, 'A certidão de 2º grau deveria ser corrigida pelo texto do PDF.');

        // Corrigidos os tipos, elas não competem mais pelo mesmo titular+tipo
        // -- nenhuma substitui a outra, as duas ficam vigentes.
        $this->assertNull($primeiroGrau->substituida_por_id);
        $this->assertNull($segundoGrau->substituida_por_id);
    }

    public function test_sem_reclassificar_nao_corrige_certidao_que_ja_tem_tipo(): void
    {
        (new CatalogoTipos())->garantir($this->empresa->id);
        $tipo1Grau = CertidaoCategoria::where('empresa_id', $this->empresa->id)
            ->where('nome', 'Distribuição Cível — 1º grau SAJ (TJ)')->firstOrFail();

        $segundoGrau = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id,
            'categoria_id' => $tipo1Grau->id, 'nome' => self::NOME_GENERICO,
            'data_emissao' => '2026-02-10', 'ativa' => true,
        ]);
        $this->anexarPdfComTexto($segundoGrau, self::TEXTO_SEGUNDO_GRAU);

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])->assertExitCode(0);

        $this->assertSame($tipo1Grau->id, $segundoGrau->fresh()->categoria_id, 'Sem --reclassificar, uma certidão já classificada não deve mudar de tipo.');
    }

    public function test_refinadas_pelo_texto_do_pdf_aparece_no_resumo(): void
    {
        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id,
            'nome' => self::NOME_GENERICO, 'data_emissao' => '2026-02-10', 'ativa' => true,
        ]);
        $this->anexarPdfComTexto($certidao, self::TEXTO_SEGUNDO_GRAU);

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])
            ->expectsOutputToContain('refinadas pelo texto do PDF: 1')
            ->assertExitCode(0);
    }

    // -----------------------------------------------------------------
    // Empate de data_emissao no MESMO titular+tipo (C3): hashes diferentes
    // é uma pendência pra conferir; hashes IGUAIS (mesmo arquivo) é
    // duplicata clara e não entra no aviso.

    public function test_empate_de_mesmo_dia_com_arquivos_diferentes_entra_no_resumo_para_conferir(): void
    {
        $tipo = CertidaoCategoria::create(['empresa_id' => $this->empresa->id, 'nome' => 'CRF', 'ativa' => true]);

        Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id, 'categoria_id' => $tipo->id,
            'nome' => 'CRF', 'data_emissao' => '2026-03-01', 'ativa' => true,
        ]);
        Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id, 'categoria_id' => $tipo->id,
            'nome' => 'CRF', 'data_emissao' => '2026-03-01', 'ativa' => true,
        ]);

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])
            ->expectsOutputToContain('empates de mesmo dia (conferir): 1')
            ->assertExitCode(0);
    }

    public function test_empate_de_mesmo_dia_com_mesmo_hash_de_arquivo_e_duplicata_e_nao_conta(): void
    {
        $tipo = CertidaoCategoria::create(['empresa_id' => $this->empresa->id, 'nome' => 'CRF', 'ativa' => true]);

        $antiga = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id, 'categoria_id' => $tipo->id,
            'nome' => 'CRF', 'data_emissao' => '2026-03-01', 'ativa' => true,
        ]);
        $nova = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id, 'categoria_id' => $tipo->id,
            'nome' => 'CRF', 'data_emissao' => '2026-03-01', 'ativa' => true,
        ]);

        $bytes = (function () {
            $pdf = new \FPDF();
            $pdf->AddPage();
            $pdf->SetFont('Helvetica', '', 11);
            $pdf->Cell(0, 6, 'CERTIFICADO DE REGULARIDADE DO FGTS - CRF');
            return $pdf->Output('S');
        })();

        Storage::disk('public')->put("certidoes/{$this->empresa->id}/duplicata_a.pdf", $bytes);
        Storage::disk('public')->put("certidoes/{$this->empresa->id}/duplicata_b.pdf", $bytes);
        $antiga->update(['anexo' => asset('storage/certidoes/' . $this->empresa->id . '/duplicata_a.pdf')]);
        $nova->update(['anexo' => asset('storage/certidoes/' . $this->empresa->id . '/duplicata_b.pdf')]);

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])
            ->expectsOutputToContain('empates de mesmo dia (conferir): 0')
            ->assertExitCode(0);

        // A regra de substituição continua: a de id menor perde (duplicata).
        $this->assertSame($nova->id, $antiga->fresh()->substituida_por_id);
        $this->assertNull($nova->fresh()->substituida_por_id);
    }

    // -----------------------------------------------------------------
    // C2 revisado -- `resultado` derivado do TEXTO do PDF (não só do proxy
    // `possui_apontamentos_pendencias`), com snippets realistas dos órgãos
    // reais da spec.

    public function test_resultado_tjsp_eproc_nada_constar_fica_negativa(): void
    {
        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id,
            'nome' => 'Certidão Estadual de Distribuições Cíveis', 'ativa' => true,
        ]);
        $this->anexarPdfComTexto($certidao, <<<'TXT'
            CERTIDAO CIVEL No: 2604272
            Comarcas e Turmas Recursais (Primeiro Grau)
            CERTIFICAMOS que, pesquisando os registros de distribuicoes de ACOES
            CIVEIS EM GERAL no sistema eproc, verificamos NADA CONSTAR em nome de:
            NOME: EMPRESA EXEMPLO LTDA
            Raiz do CNPJ: 50.166.848
            TXT);

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])->assertExitCode(0);

        $this->assertSame('negativa', $certidao->fresh()->resultado);
    }

    public function test_resultado_crf_situacao_regular_fica_negativa(): void
    {
        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id,
            'nome' => 'Certificado de Regularidade do FGTS - CRF', 'ativa' => true,
        ]);
        $this->anexarPdfComTexto($certidao, <<<'TXT'
            CERTIFICADO DE REGULARIDADE DO FGTS - CRF
            Certificamos que a empresa acima identificada encontra-se em situacao
            REGULAR perante o Fundo de Garantia do Tempo de Servico - FGTS.
            TXT);

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])->assertExitCode(0);

        $this->assertSame('negativa', $certidao->fresh()->resultado);
    }

    public function test_resultado_cnd_federal_positiva_com_efeitos_de_negativa(): void
    {
        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id,
            'nome' => 'CND Federal', 'ativa' => true,
        ]);
        $this->anexarPdfComTexto($certidao, <<<'TXT'
            CERTIDAO POSITIVA COM EFEITOS DE NEGATIVA
            Certificamos que constam debitos em nome do contribuinte acima
            identificado, os quais se encontram com a exigibilidade suspensa.
            TXT);

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])->assertExitCode(0);

        $this->assertSame('positiva_efeito_negativa', $certidao->fresh()->resultado);
    }

    public function test_resultado_cndt_positiva(): void
    {
        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id,
            'nome' => 'Certidão Negativa de Débitos Trabalhistas', 'ativa' => true,
        ]);
        $this->anexarPdfComTexto($certidao, <<<'TXT'
            CERTIFICAMOS que constam os seguintes processos trabalhistas em nome
            da parte interessada, conforme relacao anexa.
            TXT);

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])->assertExitCode(0);

        $this->assertSame('positiva', $certidao->fresh()->resultado);
    }

    public function test_resultado_lido_do_pdf_aparece_no_resumo(): void
    {
        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id,
            'nome' => 'CND Federal', 'ativa' => true,
        ]);
        $this->anexarPdfComTexto($certidao, 'CERTIDAO NEGATIVA DE DEBITOS.');

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])
            ->expectsOutputToContain('resultado lido do PDF: 1')
            ->assertExitCode(0);
    }

    public function test_resultado_tipo_cadastral_nao_e_tocado_mesmo_com_anexo(): void
    {
        (new CatalogoTipos())->garantir($this->empresa->id);
        $simplificada = CertidaoCategoria::where('empresa_id', $this->empresa->id)
            ->where('nome', 'Certidão Simplificada (Junta Comercial)')->firstOrFail();

        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id,
            'categoria_id' => $simplificada->id, 'nome' => 'Certidão Simplificada', 'ativa' => true,
        ]);
        $this->anexarPdfComTexto($certidao, 'CERTIDAO SIMPLIFICADA NIRE 35224272267 DATA DA CONSTITUICAO 18/05/2010');

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])->assertExitCode(0);

        $this->assertSame(
            'indeterminado',
            $certidao->fresh()->resultado,
            'Tipo cadastral não tem noção de negativa/positiva -- API/tela devem tratar "indeterminado" + esfera=cadastral como "Não se aplica".'
        );
    }

    public function test_resultado_fallback_sem_texto_mas_com_anexo_fica_negativa(): void
    {
        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id,
            'nome' => 'CND Federal', 'ativa' => true,
        ]);
        // Anexo que não é um PDF de verdade -- não gera texto nenhum (o
        // extrator devolve null), mas o anexo existe: cai no fallback (2)
        // sem apontamento pendente -> negativa.
        Storage::disk('public')->put("certidoes/{$this->empresa->id}/sem_texto.pdf", 'não é um pdf de verdade');
        $certidao->update(['anexo' => asset('storage/certidoes/' . $this->empresa->id . '/sem_texto.pdf')]);

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])->assertExitCode(0);

        $this->assertSame('negativa', $certidao->fresh()->resultado);
    }

    public function test_resultado_fallback_apontamento_pendente_sem_texto_fica_positiva(): void
    {
        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id,
            'nome' => 'CND Federal', 'ativa' => true, 'possui_apontamentos_pendencias' => true,
        ]);

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])->assertExitCode(0);

        $this->assertSame('positiva', $certidao->fresh()->resultado);
    }

    public function test_resultado_fallback_sem_apontamento_e_sem_anexo_fica_indeterminado(): void
    {
        $certidao = Certidao::create([
            'empresa_id' => $this->empresa->id, 'parte_id' => $this->parte->id,
            'nome' => 'CND Federal', 'ativa' => true,
        ]);

        $this->artisan('certidoes:organizar', ['--empresa' => $this->empresa->id])->assertExitCode(0);

        $this->assertSame('indeterminado', $certidao->fresh()->resultado);
    }
}
