<?php

namespace Tests\Feature\Societario;

use App\Models\Empresa;
use App\Models\Parte;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\AtoDocumento;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\Societario\VersaoSocietaria;
use App\Services\Societario\ContextoSocietarioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Tarefa 2 da fatia C: o CATALOGO de documentos societarios e o CONTEXTO que a
 * geracao consome (secao C5 da spec e o §16.2 citado nela).
 *
 * O que estes testes protegem, em uma frase: a IA so pode ver a posicao
 * VIGENTE. Quadro societario com linha encerrada junto, administracao de quem
 * ja saiu, ou a versao errada como base -- qualquer um dos tres faz a IA propor
 * alteracao sobre um retrato falso, e a fatia A inteira existe para que a
 * posicao societaria so mude por validacao humana.
 *
 * O outro contrato: sociedade sem versao validada devolve `versao_vigente =
 * null`, e null aqui e informacao ("nao ha base"), nao ausencia de resposta --
 * a tarefa 3 recusa gerar exatamente nesse caso.
 */
class ContextoSocietarioTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private ContextoSocietarioService $contexto;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->contexto = new ContextoSocietarioService();
    }

    // ------------------------------------------------------------- cenarios

    private function criarEmpresa(): Empresa
    {
        $this->seq++;

        return Empresa::forceCreate([
            'razao_social' => "Empresa {$this->seq}",
            'cnpj' => sprintf('%02d.345.678/0001-90', $this->seq),
            'email' => "empresa{$this->seq}@exemplo.test",
        ]);
    }

    private function criarParte(Empresa $empresa, string $nome, string $tipo = 'pf', array $extra = []): Parte
    {
        $this->seq++;

        return Parte::forceCreate([
            'empresa_id' => $empresa->id,
            'tipo' => $tipo,
            'documento' => sprintf('%011d', 10000000000 + $this->seq),
            'razao_social' => $nome,
            ...$extra,
        ]);
    }

    private function criarSociedade(Empresa $empresa, string $nome = 'Alfa Ltda'): Sociedade
    {
        $parte = $this->criarParte($empresa, $nome, 'pj', [
            'documento' => '11222333000181',
            'nome_fantasia' => 'Alfa',
            'cep' => '01310-100',
            'logradouro' => 'Avenida Paulista',
            'numero' => '1000',
            'complemento' => 'conjunto 12',
            'bairro' => 'Bela Vista',
            'cidade' => 'São Paulo',
            'uf' => 'SP',
        ]);

        return Sociedade::create([
            'empresa_id' => $empresa->id,
            'parte_id' => $parte->id,
            'nire' => '35200000001',
            'tipo_societario' => Sociedade::TIPO_LTDA,
            'data_constituicao' => '2015-06-10',
            'orgao_registro' => 'JUCESP',
            'capital_social' => 100000.00,
            'capital_integralizado' => 60000.00,
            'quantidade_quotas' => 100000,
            'valor_nominal' => 1.00,
            'objeto_social' => 'Comércio de peças.',
        ]);
    }

    private function ato(Sociedade $s, array $extra = []): AtoSocietario
    {
        $ato = AtoSocietario::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'tipo_ato' => AtoSocietario::TIPO_ALTERACAO_CONTRATUAL,
            'titulo' => 'Alteração contratual',
            'data_registro' => '2024-03-10',
            ...$extra,
        ]);

        $ato->forceFill(['status' => $extra['status'] ?? AtoSocietario::STATUS_CONCLUIDO])->save();

        return $ato->refresh();
    }

    private function versao(Sociedade $s, int $numero, AtoSocietario $ato, string $situacao = VersaoSocietaria::SITUACAO_VIGENTE): VersaoSocietaria
    {
        return VersaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'numero' => $numero,
            'ato_id' => $ato->id,
            'situacao' => $situacao,
            'vigente_desde' => '2024-03-10',
            'validada_em' => '2024-03-11 09:00:00',
        ]);
    }

    private function participacao(Sociedade $s, Parte $socio, string $percentual, array $extra = []): ParticipacaoSocietaria
    {
        return ParticipacaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'socio_parte_id' => $socio->id,
            'percentual' => $percentual,
            'quantidade_quotas' => 50000,
            'data_inicio' => '2020-01-01',
            ...$extra,
        ]);
    }

    private function administracao(Sociedade $s, Parte $pessoa, array $extra = []): AdministracaoSocietaria
    {
        return AdministracaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'pessoa_parte_id' => $pessoa->id,
            'cargo' => AdministracaoSocietaria::CARGO_ADMINISTRADOR,
            'data_inicio' => '2020-01-01',
            ...$extra,
        ]);
    }

    /** Grava um arquivo no disco `public` e o anexa ao ato como `registrado`. */
    private function anexarRegistrado(AtoSocietario $ato, string $conteudo, string $extensao, string $mime): AtoDocumento
    {
        $caminho = "societario/{$ato->sociedade_id}/{$ato->id}/registrado_v1.{$extensao}";
        Storage::disk('public')->put($caminho, $conteudo);

        return AtoDocumento::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'papel' => AtoDocumento::PAPEL_REGISTRADO,
            'arquivo' => $caminho,
            'nome_original' => "registrado.{$extensao}",
            'mime' => $mime,
            'tamanho' => strlen($conteudo),
            'versao' => 1,
        ]);
    }

    /** Um .docx de verdade, escrito com o mesmo PhpWord que o servico le. */
    private function bytesDeDocx(array $paragrafos): string
    {
        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $secao = $phpWord->addSection();
        foreach ($paragrafos as $texto) {
            $secao->addText($texto);
        }

        $arquivo = sys_get_temp_dir() . '/' . uniqid('ctx_', true) . '.docx';
        \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007')->save($arquivo);
        $bytes = file_get_contents($arquivo);
        @unlink($arquivo);

        return $bytes;
    }

    /** Um .pdf de verdade, escrito com o FPDF que ja e dependencia da casa. */
    private function bytesDePdf(array $linhas): string
    {
        $pdf = new \FPDF();
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', '', 12);
        foreach ($linhas as $linha) {
            $pdf->Cell(0, 8, $linha, 0, 1);
        }

        return $pdf->Output('S');
    }

    /**
     * Igual a `bytesDePdf`, mas com acentuacao pt-BR. O FPDF escreve as
     * fontes core (Helvetica) em CP1252, entao a string de entrada -- em
     * UTF-8, como o resto da suite -- precisa ser convertida antes do
     * `Cell()`; e assim que um documento real com "ç"/"ã"/"õ" chegaria a um
     * PDF gerado por essa familia de biblioteca.
     */
    private function bytesDePdfAcentuado(array $linhas): string
    {
        $pdf = new \FPDF();
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', '', 12);
        foreach ($linhas as $linha) {
            $pdf->Cell(0, 8, iconv('UTF-8', 'CP1252', $linha), 0, 1);
        }

        return $pdf->Output('S');
    }

    /** Um PDF de varias paginas, uma linha por pagina, nesta ordem. */
    private function bytesDePdfMultipagina(array $linhasPorPagina): string
    {
        $pdf = new \FPDF();
        foreach ($linhasPorPagina as $linha) {
            $pdf->AddPage();
            $pdf->SetFont('Helvetica', '', 12);
            $pdf->Cell(0, 8, $linha, 0, 1);
        }

        return $pdf->Output('S');
    }

    /**
     * Um PDF de verdade sem NENHUM operador de texto -- so uma imagem, como
     * um documento escaneado. E o unico caso em que `textoDaVersaoVigente`
     * continua certo em devolver null.
     */
    private function bytesDePdfSemCamadaDeTexto(): string
    {
        $imagem = tempnam(sys_get_temp_dir(), 'ctx_img') . '.png';
        $gd = imagecreatetruecolor(100, 60);
        imagefill($gd, 0, 0, (int) imagecolorallocate($gd, 210, 210, 210));
        imagepng($gd, $imagem);

        $pdf = new \FPDF();
        $pdf->AddPage();
        $pdf->Image($imagem, 10, 10, 80, 40);
        $bytes = $pdf->Output('S');

        @unlink($imagem);

        return $bytes;
    }

    /**
     * Monta, byte a byte, um PDF minimo com fonte Type0/CID -- o caso que
     * motivou a tarefa: PDF gerado por Word, LibreOffice ou dompdf embute a
     * fonte como um SUBCONJUNTO Type0/CID, e o codigo de cada glifo no
     * content stream NAO e o codepoint Unicode do caractere, e sim um indice
     * sequencial dentro do subconjunto (1, 2, 3...). O `/ToUnicode` e o
     * unico lugar do arquivo que amarra esse indice de volta ao caractere
     * real -- por isso o parametro `$comToUnicode`: com ele, o documento e
     * decodificavel de verdade (como um PDF real de Word/LibreOffice/dompdf
     * sempre e); sem ele, simula o unico caso em que a extracao TEM que
     * desistir (null) em vez de arriscar "texto" errado.
     *
     * Nenhuma biblioteca do projeto sabe escrever Type0/CID (FPDF so faz
     * fonte core Type1; PhpWord e Word, nao PDF), entao o PDF e montado a
     * mao -- e o unico jeito de obter esse fixture em codigo.
     */
    private function bytesDePdfType0(array $linhas, bool $comToUnicode): string
    {
        $cidDe = [];
        $proximoCid = 1;
        foreach ($linhas as $linha) {
            foreach (mb_str_split($linha) as $caractere) {
                if (!isset($cidDe[$caractere])) {
                    $cidDe[$caractere] = $proximoCid++;
                }
            }
        }

        $operadores = [];
        $y = 700;
        foreach ($linhas as $linha) {
            $hex = '';
            foreach (mb_str_split($linha) as $caractere) {
                $hex .= sprintf('%04X', $cidDe[$caractere]);
            }
            $operadores[] = "BT 34 {$y} Td /F1 12 Tf <{$hex}> Tj ET";
            $y -= 20;
        }
        $conteudo = implode("\n", $operadores);

        $bfchar = [];
        foreach ($cidDe as $caractere => $cid) {
            $bfchar[] = sprintf('<%04X> <%04X>', $cid, mb_ord($caractere));
        }
        $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
            . "/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            . "/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n"
            . "1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
            . count($bfchar) . " beginbfchar\n" . implode("\n", $bfchar) . "\nendbfchar\nendcmap\n"
            . "CMapName currentdict /CMap defineresource pop\nend\nend";

        // Numeracao fixa de objetos: 1 catalogo, 2 paginas, 3 pagina,
        // 4 fonte Type0, 5 fonte CIDFontType2 descendente, 6 FontDescriptor,
        // 7 content stream, 8 CMap /ToUnicode (so quando $comToUnicode).
        $objetos = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /Resources << /Font << /F1 4 0 R >> >> /MediaBox [0 0 612 792] /Contents 7 0 R >>',
            '<< /Type /Font /Subtype /Type0 /BaseFont /Subset1 /Encoding /Identity-H /DescendantFonts [5 0 R]'
                . ($comToUnicode ? ' /ToUnicode 8 0 R' : '') . ' >>',
            '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /Subset1 '
                . '/CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> '
                . '/FontDescriptor 6 0 R /DW 1000 /CIDToGIDMap /Identity >>',
            '<< /Type /FontDescriptor /FontName /Subset1 /Flags 4 /FontBBox [0 0 1000 1000] '
                . '/ItalicAngle 0 /Ascent 800 /Descent -200 /CapHeight 700 /StemV 80 >>',
            "<< /Length " . strlen($conteudo) . " >>\nstream\n{$conteudo}\nendstream",
        ];

        if ($comToUnicode) {
            $objetos[] = "<< /Length " . strlen($cmap) . " >>\nstream\n{$cmap}\nendstream";
        }

        return $this->montaPdfBruto($objetos);
    }

    /**
     * A mesma ideia de `bytesDePdfType0`, mas SEM `/ToUnicode` e com os CIDs
     * escolhidos a dedo -- nao sequenciais (1, 2, 3...) como um subconjunto
     * comum produziria, e sim cada byte, alto e baixo, dentro da faixa que o
     * filtro estatistico antigo (`majoritariamenteLegivel`, ja removido do
     * codigo de producao) classificava como "texto legivel" (0x20-0x7E ou
     * >=0xA0). Em Windows-1252 esses bytes decodificam para letras de
     * verdade (A, B, a, l, s, Á, Â...) -- nao para caractere de controle,
     * que a normalizacao (`normalizar()`) descartaria de qualquer jeito.
     *
     * Isso importa porque CIDs sequenciais baixos (como o subconjunto de
     * `bytesDePdfType0` produz de verdade) viram, quase sempre, byte de
     * controle -- e tanto o filtro antigo quanto o fallback do
     * `smalot/pdfparser` para texto sem `/ToUnicode` (`decodeContentByAutodetectIfNecessary`,
     * que reinterpreta os bytes crus como Windows-1252) ja devolvem `null`
     * PARA ESSE CASO, com guarda ou sem guarda -- um teste que usasse CIDs
     * sequenciais aqui passaria com o codigo antigo E com o novo, sem provar
     * nada. Os CIDs deste fixture sao os que fazem a diferenca aparecer: sem
     * `temFonteCidSemToUnicode()`, o resultado e a string de letras abaixo
     * (nao-vazia, "com cara de texto", e ERRADA -- nao tem nenhuma relacao
     * com um documento real); com a guarda, e `null`.
     */
    private function bytesDePdfType0SemToUnicodeComCidsLegiveis(): string
    {
        $cids = [
            [0x41, 0x41], [0x42, 0x6C], [0x61, 0x61], [0x61, 0x75],
            [0x6C, 0x73], [0x42, 0x61], [0xC1, 0xA0], [0x41, 0xC1],
            [0xC1, 0x61], [0x43, 0x41], [0x43, 0x75], [0x61, 0x41],
            [0x41, 0x41], [0x6C, 0x42], [0x73, 0x43], [0x41, 0x43],
            [0x6C, 0xC1], [0x61, 0xC1], [0xC1, 0x73], [0x62, 0x6C],
            [0x62, 0x73], [0x61, 0x20], [0xC2, 0x41], [0xC2, 0x20],
            [0x42, 0x61], [0x62, 0x61], [0x61, 0x6C], [0x42, 0x20],
            [0x61, 0x41], [0x41, 0x75], [0x41, 0x61], [0xC2, 0x61],
            [0x43, 0x61], [0xC2, 0x41], [0xC1, 0x75], [0x43, 0x41],
            [0x62, 0x41], [0x43, 0x61], [0xC2, 0x20], [0x61, 0x73],
            [0x42, 0x61], [0x41, 0x41], [0xC1, 0x6C],
        ];

        $hex = '';
        foreach ($cids as [$hi, $lo]) {
            $hex .= sprintf('%02X%02X', $hi, $lo);
        }

        $conteudo = "BT 34 700 Td /F1 12 Tf <{$hex}> Tj ET";

        // Mesma estrutura de `bytesDePdfType0`, mas sem a chave /ToUnicode
        // na fonte Type0 (objeto 4) -- nenhum objeto de CMap e criado.
        $objetos = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /Resources << /Font << /F1 4 0 R >> >> /MediaBox [0 0 612 792] /Contents 6 0 R >>',
            '<< /Type /Font /Subtype /Type0 /BaseFont /Subset2 /Encoding /Identity-H /DescendantFonts [5 0 R] >>',
            '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /Subset2 '
                . '/CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> '
                . '/FontDescriptor 7 0 R /DW 1000 /CIDToGIDMap /Identity >>',
            "<< /Length " . strlen($conteudo) . " >>\nstream\n{$conteudo}\nendstream",
            '<< /Type /FontDescriptor /FontName /Subset2 /Flags 4 /FontBBox [0 0 1000 1000] '
                . '/ItalicAngle 0 /Ascent 800 /Descent -200 /CapHeight 700 /StemV 80 >>',
        ];

        return $this->montaPdfBruto($objetos);
    }

    /** Serializa uma lista de corpos de objeto (1..N, nesta ordem) num PDF valido, com xref. */
    private function montaPdfBruto(array $objetos): string
    {
        $corpo = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objetos as $indice => $objeto) {
            $numero = $indice + 1;
            $offsets[$numero] = strlen($corpo);
            $corpo .= "{$numero} 0 obj\n{$objeto}\nendobj\n";
        }

        $totalObjetos = count($objetos);
        $posicaoXref = strlen($corpo);

        $corpo .= "xref\n0 " . ($totalObjetos + 1) . "\n0000000000 65535 f \n";
        for ($numero = 1; $numero <= $totalObjetos; $numero++) {
            $corpo .= sprintf("%010d 00000 n \n", $offsets[$numero]);
        }

        $corpo .= "trailer\n<< /Size " . ($totalObjetos + 1) . " /Root 1 0 R >>\n"
            . "startxref\n{$posicaoXref}\n%%EOF";

        return $corpo;
    }

    // ------------------------------------------------- contexto: so vigentes

    public function test_quadro_traz_so_a_participacao_vigente(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $atual = $this->criarParte($empresa, 'Sócia Atual');
        $saiu = $this->criarParte($empresa, 'Sócio Que Saiu');

        $this->participacao($alfa, $atual, '100.0000');
        $this->participacao($alfa, $saiu, '40.0000', [
            'data_fim' => '2023-05-01',
            'status' => ParticipacaoSocietaria::STATUS_ENCERRADA,
        ]);

        $contexto = $this->contexto->paraSociedade($alfa);

        $nomes = array_column($contexto['quadro'], 'socio');
        $this->assertSame(['Sócia Atual'], $nomes);
        $this->assertSame('100,0000%', $contexto['quadro'][0]['percentual']);
    }

    public function test_administracao_vigente_sai_pelo_status_e_nao_pela_data_fim(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        // Mandato a prazo cuja data prevista JA PASSOU, mas que ninguem
        // encerrou: pela fatia B o administrador continua no cargo. Filtrar por
        // `data_fim` aqui tiraria do contexto quem ainda administra.
        $noCargo = $this->criarParte($empresa, 'Administrador No Cargo');
        $this->administracao($alfa, $noCargo, [
            'mandato_indeterminado' => false,
            'data_fim' => '2024-01-01',
        ]);

        $destituido = $this->criarParte($empresa, 'Administrador Destituído');
        $this->administracao($alfa, $destituido, [
            'data_fim' => '2023-01-01',
            'status' => AdministracaoSocietaria::STATUS_ENCERRADA,
        ]);

        $contexto = $this->contexto->paraSociedade($alfa);

        $nomes = array_column($contexto['administracao'], 'pessoa');
        $this->assertSame(['Administrador No Cargo'], $nomes);
    }

    public function test_versao_vigente_e_a_vigente_e_nao_a_historica(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $atoV1 = $this->ato($alfa, ['tipo_ato' => AtoSocietario::TIPO_CONSTITUICAO, 'titulo' => 'Constituição']);
        $this->versao($alfa, 1, $atoV1, VersaoSocietaria::SITUACAO_HISTORICA);

        $atoV2 = $this->ato($alfa, ['titulo' => 'Mudança de endereço']);
        $this->versao($alfa, 2, $atoV2);

        $contexto = $this->contexto->paraSociedade($alfa);

        $this->assertNotNull($contexto['versao_vigente']);
        $this->assertSame(2, $contexto['versao_vigente']['numero']);
        $this->assertSame('V2', $contexto['versao_vigente']['rotulo']);
        $this->assertSame('Mudança de endereço', $contexto['versao_vigente']['ato']['titulo']);
        $this->assertSame('10/03/2024', $contexto['versao_vigente']['ato']['data_registro']);
    }

    public function test_sociedade_sem_versao_validada_devolve_versao_vigente_null(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $contexto = $this->contexto->paraSociedade($alfa);

        $this->assertArrayHasKey('versao_vigente', $contexto);
        $this->assertNull($contexto['versao_vigente']);
    }

    public function test_ultimos_atos_vem_do_mais_recente_para_o_mais_antigo_sem_cancelados(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $this->ato($alfa, ['titulo' => 'Primeiro']);
        $this->ato($alfa, ['titulo' => 'Cancelado', 'status' => AtoSocietario::STATUS_CANCELADO]);
        $this->ato($alfa, ['titulo' => 'Segundo']);

        $contexto = $this->contexto->paraSociedade($alfa);

        $this->assertSame(['Segundo', 'Primeiro'], array_column($contexto['ultimos_atos'], 'titulo'));
        $this->assertSame('Alteração contratual', $contexto['ultimos_atos'][0]['tipo']);
    }

    public function test_dados_da_sociedade_ja_vem_formatados_em_pt_br(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $s = $this->contexto->paraSociedade($alfa)['sociedade'];

        $this->assertSame('Alfa Ltda', $s['razao_social']);
        $this->assertSame('11.222.333/0001-81', $s['cnpj']);
        $this->assertSame('35200000001', $s['nire']);
        $this->assertSame('Sociedade Empresária Limitada', $s['tipo']);
        $this->assertSame('10/06/2015', $s['data_constituicao']);
        $this->assertSame(
            'Avenida Paulista, 1000, conjunto 12, Bela Vista, São Paulo/SP, CEP 01310-100',
            $s['endereco']
        );
        $this->assertSame('Comércio de peças.', $s['objeto']);
        $this->assertSame('R$ 100.000,00', $s['capital_social']);
        $this->assertSame('R$ 60.000,00', $s['capital_integralizado']);
        $this->assertSame('R$ 40.000,00', $s['capital_a_integralizar']);
        $this->assertSame('100.000', $s['quantidade_quotas']);
        $this->assertSame('R$ 1,00', $s['valor_nominal']);
        $this->assertSame('01/01 a 31/12', $s['exercicio_social']);
    }

    // ------------------------------------------ texto da versao vigente

    public function test_texto_da_versao_vigente_extrai_o_docx_registrado(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $ato = $this->ato($alfa);
        $this->versao($alfa, 1, $ato);
        $this->anexarRegistrado(
            $ato,
            $this->bytesDeDocx(['CLÁUSULA PRIMEIRA - Da razão social.', 'CLÁUSULA SEGUNDA - Do objeto.']),
            'docx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
        );

        $texto = $this->contexto->textoDaVersaoVigente($alfa);

        $this->assertNotNull($texto);
        $this->assertStringContainsString('CLÁUSULA PRIMEIRA', $texto);
        $this->assertStringContainsString('CLÁUSULA SEGUNDA - Do objeto.', $texto);
    }

    public function test_texto_da_versao_vigente_extrai_o_pdf_registrado(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $ato = $this->ato($alfa);
        $this->versao($alfa, 1, $ato);
        $this->anexarRegistrado(
            $ato,
            $this->bytesDePdf(['CLAUSULA PRIMEIRA - Da razao social.', 'CLAUSULA SEGUNDA - Do objeto.']),
            'pdf',
            'application/pdf'
        );

        $texto = $this->contexto->textoDaVersaoVigente($alfa);

        $this->assertNotNull($texto);
        $this->assertStringContainsString('CLAUSULA PRIMEIRA', $texto);
        $this->assertStringContainsString('CLAUSULA SEGUNDA', $texto);
    }

    public function test_texto_da_versao_vigente_extrai_pdf_com_acentuacao_pt_br(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $ato = $this->ato($alfa);
        $this->versao($alfa, 1, $ato);
        $this->anexarRegistrado(
            $ato,
            $this->bytesDePdfAcentuado([
                'CLÁUSULA PRIMEIRA - Razão social, sede e endereço da sociedade.',
                'CLÁUSULA SEGUNDA - Da administração e distribuição de lucros, com objeção.',
            ]),
            'pdf',
            'application/pdf'
        );

        $texto = $this->contexto->textoDaVersaoVigente($alfa);

        $this->assertNotNull($texto);
        $this->assertStringContainsString('CLÁUSULA PRIMEIRA - Razão social, sede e endereço', $texto);
        $this->assertStringContainsString('administração e distribuição de lucros, com objeção', $texto);
    }

    public function test_texto_da_versao_vigente_extrai_pdf_multipagina_preservando_ordem(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $ato = $this->ato($alfa);
        $this->versao($alfa, 1, $ato);
        $this->anexarRegistrado(
            $ato,
            $this->bytesDePdfMultipagina([
                'CLAUSULA PRIMEIRA - conteudo da pagina um.',
                'CLAUSULA SEGUNDA - conteudo da pagina dois.',
                'CLAUSULA TERCEIRA - conteudo da pagina tres.',
            ]),
            'pdf',
            'application/pdf'
        );

        $texto = $this->contexto->textoDaVersaoVigente($alfa);

        $this->assertNotNull($texto);
        // Nao basta as tres clausulas estarem presentes -- tem que estar na
        // ordem das paginas do arquivo, no texto que vira base do contrato.
        $posPrimeira = mb_strpos($texto, 'PRIMEIRA');
        $posSegunda = mb_strpos($texto, 'SEGUNDA');
        $posTerceira = mb_strpos($texto, 'TERCEIRA');

        $this->assertNotFalse($posPrimeira);
        $this->assertNotFalse($posSegunda);
        $this->assertNotFalse($posTerceira);
        $this->assertTrue($posPrimeira < $posSegunda);
        $this->assertTrue($posSegunda < $posTerceira);
    }

    public function test_texto_da_versao_vigente_pdf_sem_camada_de_texto_devolve_null(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $ato = $this->ato($alfa);
        $this->versao($alfa, 1, $ato);
        $this->anexarRegistrado($ato, $this->bytesDePdfSemCamadaDeTexto(), 'pdf', 'application/pdf');

        // PDF de verdade, so que digitalizado (so imagem, sem operador de
        // texto nenhum): continua sendo o caso em que null e a resposta
        // certa -- nao ha camada de texto para extrair, em biblioteca
        // nenhuma.
        $this->assertNull($this->contexto->textoDaVersaoVigente($alfa));
    }

    public function test_texto_da_versao_vigente_extrai_pdf_com_fonte_type0_cid(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $ato = $this->ato($alfa);
        $this->versao($alfa, 1, $ato);
        $this->anexarRegistrado(
            $ato,
            // Fonte Type0/CID COM /ToUnicode -- o caso comum de PDF gerado
            // por Word, LibreOffice ou dompdf com fonte embutida em
            // subconjunto. O motivo original desta tarefa: antes da troca de
            // biblioteca, isso caia no filtro de legibilidade e voltava
            // null quase sempre.
            $this->bytesDePdfType0(['CLÁUSULA PRIMEIRA - Razão social e situação da sociedade.'], comToUnicode: true),
            'pdf',
            'application/pdf'
        );

        $texto = $this->contexto->textoDaVersaoVigente($alfa);

        $this->assertNotNull($texto);
        $this->assertStringContainsString('CLÁUSULA PRIMEIRA - Razão social e situação da sociedade', $texto);
    }

    public function test_texto_da_versao_vigente_pdf_type0_sem_tounicode_devolve_null_em_vez_de_lixo(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $ato = $this->ato($alfa);
        $this->versao($alfa, 1, $ato);
        $this->anexarRegistrado(
            $ato,
            // Fonte Type0/CID SEM /ToUnicode e com CIDs escolhidos para
            // passar no filtro de legibilidade antigo (ver o comentario de
            // `bytesDePdfType0SemToUnicodeComCidsLegiveis`) -- o arquivo nao
            // tem, em lugar nenhum, como traduzir esses indices de glifo de
            // volta a caractere real. O risco que motivou o acrescimo
            // urgente a esta tarefa: sem `temFonteCidSemToUnicode()`, o
            // resultado nao e null -- e texto com cara de texto e conteudo
            // ERRADO, que uma alteracao contratual gerada por IA usaria como
            // se fosse o contrato social vigente, sem ninguem perceber. CIDs
            // sequenciais (como um subconjunto comum produz) NAO servem para
            // este teste: eles ja voltam null de qualquer jeito, com guarda
            // ou sem guarda, porque viram byte de controle -- o teste
            // precisa do caso em que so a checagem estrutural evita o lixo.
            $this->bytesDePdfType0SemToUnicodeComCidsLegiveis(),
            'pdf',
            'application/pdf'
        );

        $this->assertNull($this->contexto->textoDaVersaoVigente($alfa));
    }

    public function test_texto_longo_e_truncado_em_fronteira_de_clausula(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        // Cada paragrafo tem ~500 caracteres; 60 deles passam bem dos 12000.
        $paragrafos = [];
        for ($i = 1; $i <= 60; $i++) {
            $paragrafos[] = "CLAUSULA {$i} - " . str_repeat('texto da clausula. ', 25);
        }

        $ato = $this->ato($alfa);
        $this->versao($alfa, 1, $ato);
        $this->anexarRegistrado(
            $ato,
            $this->bytesDeDocx($paragrafos),
            'docx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
        );

        $texto = $this->contexto->textoDaVersaoVigente($alfa);

        $this->assertNotNull($texto);
        $this->assertLessThanOrEqual(ContextoSocietarioService::LIMITE_TEXTO, mb_strlen($texto));
        $this->assertGreaterThan(10000, mb_strlen($texto));
        // O corte avisa que houve corte -- sem isso a IA le o documento como se
        // ele acabasse ali e "consolida" um contrato pela metade.
        $this->assertStringContainsString('[texto truncado]', $texto);
        // E nao corta no meio de uma clausula: o que sobrou termina no ponto
        // final de uma delas, nao no caractere 12000 cru.
        $corpo = trim(str_replace('[texto truncado]', '', $texto));
        $this->assertStringEndsWith('.', $corpo);
    }

    public function test_sem_versao_vigente_o_texto_e_null(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $this->assertNull($this->contexto->textoDaVersaoVigente($alfa));
    }

    public function test_versao_vigente_sem_documento_registrado_devolve_null(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $ato = $this->ato($alfa);
        $this->versao($alfa, 1, $ato);

        $this->assertNull($this->contexto->textoDaVersaoVigente($alfa));
    }

    public function test_arquivo_sumido_do_disco_devolve_null_em_vez_de_estourar(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $ato = $this->ato($alfa);
        $this->versao($alfa, 1, $ato);
        $documento = $this->anexarRegistrado($ato, 'qualquer', 'pdf', 'application/pdf');
        Storage::disk('public')->delete($documento->arquivo);

        $this->assertNull($this->contexto->textoDaVersaoVigente($alfa));
    }

    public function test_le_a_versao_mais_recente_do_papel_registrado(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);

        $ato = $this->ato($alfa);
        $this->versao($alfa, 1, $ato);

        $this->anexarRegistrado(
            $ato,
            $this->bytesDeDocx(['VERSAO ANTIGA DO REGISTRADO']),
            'docx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
        );

        $bytes = $this->bytesDeDocx(['VERSAO NOVA DO REGISTRADO']);
        $caminho = "societario/{$alfa->id}/{$ato->id}/registrado_v2.docx";
        Storage::disk('public')->put($caminho, $bytes);
        AtoDocumento::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'papel' => AtoDocumento::PAPEL_REGISTRADO,
            'arquivo' => $caminho,
            'nome_original' => 'registrado.docx',
            'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'tamanho' => strlen($bytes),
            'versao' => 2,
        ]);

        $texto = $this->contexto->textoDaVersaoVigente($alfa);

        $this->assertStringContainsString('VERSAO NOVA', $texto);
        $this->assertStringNotContainsString('VERSAO ANTIGA', $texto);
    }

    // ------------------------------------------------------------- catalogo

    /**
     * Os 11 tipos do §16.2, na ordem em que a spec os lista. "Aumento e reducao
     * de capital" e UM item da frase da spec e DOIS documentos no catalogo:
     * cada entrada aponta para exatamente uma constante de `AtoSocietario`, e
     * aumento e reducao sao constantes diferentes. Por isso 12 chaves para 11
     * itens -- ver o cabecalho de `config/societario_documentos.php`.
     */
    public function test_catalogo_cobre_os_tipos_do_16_2(): void
    {
        $catalogo = config('societario_documentos');

        $esperados = [
            'alteracao_contratual',
            'contrato_consolidado',
            'ata_reuniao_socios',
            'ata_assembleia',
            'aprovacao_contas',
            'distribuicao_lucros',
            'aumento_capital',
            'reducao_capital',
            'cessao_quotas',
            'nomeacao_destituicao',
            'termo_posse',
            'carta_renuncia',
        ];

        $this->assertSame($esperados, array_keys($catalogo));
    }

    public function test_tipo_ato_de_cada_item_do_catalogo_existe_em_ato_societario(): void
    {
        foreach (config('societario_documentos') as $chave => $item) {
            $this->assertContains(
                $item['tipo_ato'],
                AtoSocietario::TIPOS,
                "O tipo_ato de \"{$chave}\" nao existe em AtoSocietario::TIPOS."
            );
        }
    }

    public function test_cada_item_do_catalogo_tem_rotulo_campos_e_prompt(): void
    {
        foreach (config('societario_documentos') as $chave => $item) {
            $this->assertNotEmpty($item['rotulo'] ?? null, "\"{$chave}\" sem rotulo.");
            $this->assertNotEmpty($item['prompt_base'] ?? null, "\"{$chave}\" sem prompt_base.");
            $this->assertIsArray($item['campos_deliberacao'] ?? null, "\"{$chave}\" sem campos_deliberacao.");
            $this->assertNotEmpty($item['campos_deliberacao'], "\"{$chave}\" com campos_deliberacao vazio.");

            foreach ($item['campos_deliberacao'] as $i => $campo) {
                foreach (['nome', 'rotulo', 'tipo', 'obrigatorio'] as $atributo) {
                    $this->assertArrayHasKey($atributo, $campo, "\"{$chave}\" campo #{$i} sem \"{$atributo}\".");
                }

                $this->assertIsBool($campo['obrigatorio'], "\"{$chave}\" campo \"{$campo['nome']}\": obrigatorio nao e booleano.");
                $this->assertContains(
                    $campo['tipo'],
                    ContextoSocietarioService::TIPOS_DE_CAMPO,
                    "\"{$chave}\" campo \"{$campo['nome']}\": tipo \"{$campo['tipo']}\" desconhecido."
                );

                if ($campo['tipo'] === 'selecao') {
                    $this->assertNotEmpty($campo['opcoes'] ?? null, "\"{$chave}\" campo \"{$campo['nome']}\": selecao sem opcoes.");
                }
            }

            // Nome de campo repetido dentro do mesmo documento sobrescreveria o
            // valor do outro na hora de preencher a deliberacao.
            $nomes = array_column($item['campos_deliberacao'], 'nome');
            $this->assertSame($nomes, array_unique($nomes), "\"{$chave}\" tem campo de deliberacao repetido.");
        }
    }
}
