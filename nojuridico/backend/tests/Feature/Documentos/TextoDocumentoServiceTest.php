<?php

namespace Tests\Feature\Documentos;

use App\Models\AiConfig;
use App\Models\Documento;
use App\Models\DocumentoTexto;
use App\Models\Empresa;
use App\Models\IaConsumo;
use App\Models\Plano;
use App\Services\Documentos\TextoDocumentoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Camada 0 da IA que le e busca dentro dos documentos (spec
 * `2026-09-22-ia-busca-em-documentos.md`): `TextoDocumentoService` precisa
 * ter o texto de todo documento extraido, guardado e CONFIAVEL.
 *
 * O que estes testes protegem, em uma frase: `status = pronto` so acontece
 * quando o extrator de fato confia no texto -- caso contrario e `sem_texto`
 * (com motivo legivel) ou `falhou`, nunca um chute.
 */
class TextoDocumentoServiceTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private TextoDocumentoService $servico;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->servico = new TextoDocumentoService();

        // Motor `local` (o padrão) só chega a rodar o processo depois de
        // `is_file()` achar o "python" e o "script" -- aponta os dois para
        // este mesmo arquivo de teste, que sempre existe no disco. O
        // conteúdo nunca importa: o processo em si é sempre fakeado via
        // `Process::fake()` nos testes que de fato o exercitam.
        config([
            'documentos.ocr.python' => __FILE__,
            'documentos.ocr.script' => __FILE__,
        ]);
    }

    // ------------------------------------------------------------- cenarios

    private function empresa(): Empresa
    {
        $this->seq++;

        return Empresa::forceCreate([
            'razao_social' => "Empresa Texto {$this->seq}",
            'cnpj' => sprintf('%02d.777.888/0001-%02d', $this->seq, $this->seq),
            'email' => "texto{$this->seq}@exemplo.test",
            'ativo' => true,
        ]);
    }

    /** Empresa com plano contendo (ou nao) o modulo `ia`, com a cota informada. */
    private function comPlano(Empresa $empresa, bool $moduloIa = true, int $creditos = 1000): void
    {
        $plano = Plano::create([
            'nome' => "Plano {$empresa->id}", 'valor' => 100, 'duracao' => 30,
            'modulos' => $moduloIa ? ['contratos', 'ia'] : ['contratos'],
            'creditos_ia_mensais' => $creditos,
        ]);

        DB::table('assinaturas')->insert([
            'plano_id' => $plano->id, 'empresa_id' => $empresa->id,
            'data_inicio' => now()->subMonth()->toDateString(),
            'data_fim' => now()->addYear()->toDateString(),
            'ativo' => true, 'valor_plano' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function plataformaComIa(): void
    {
        AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-plataforma-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.1,
        ]);
    }

    private function documento(Empresa $empresa, array $extra = []): Documento
    {
        return Documento::forceCreate(array_merge([
            'empresa_id' => $empresa->id,
            'titulo' => 'Documento de teste',
            'status' => Documento::STATUS_RASCUNHO,
            'is_externo' => true,
            'versao' => 1,
        ], $extra));
    }

    private function fakeOcr(string $textoTranscrito): void
    {
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => $textoTranscrito]]],
            'usage' => ['prompt_tokens' => 400, 'completion_tokens' => 200],
            'model' => 'gpt-4o',
        ])]);
    }

    /**
     * Motor `ia` (plano B) precisa de config explícita nos testes que o
     * exercitam -- o padrão da aplicação (`config/documentos.php`) é
     * `local` desde a decisão do dono do produto.
     */
    private function motorIa(): void
    {
        config(['documentos.ocr.motor' => 'ia']);
    }

    /**
     * Fakeia o processo do OCR local (`nice ... python ocr_pdf.py <pdf>`)
     * sem rodar nenhum Python de verdade -- só o script/binário
     * PRE-configurado (ver setUp()) é considerado "instalado" pelo
     * `is_file()` de `TextoDocumentoService::extrairComOcrLocal()`.
     */
    private function fakeOcrLocal(string $saida = '', string $erro = '', int $exitCode = 0): void
    {
        Process::fake(['*' => Process::result(output: $saida, errorOutput: $erro, exitCode: $exitCode)]);
    }

    /** Um .docx de verdade, escrito com o mesmo PhpWord que o servico le. */
    private function bytesDeDocx(array $paragrafos): string
    {
        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $secao = $phpWord->addSection();
        foreach ($paragrafos as $texto) {
            $secao->addText($texto);
        }

        $arquivo = sys_get_temp_dir() . '/' . uniqid('texto_', true) . '.docx';
        \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007')->save($arquivo);
        $bytes = file_get_contents($arquivo);
        @unlink($arquivo);

        return $bytes;
    }

    /** Um .pdf de verdade com camada de texto, escrito com o FPDF (ja dependencia da casa). */
    private function bytesDePdfComTexto(array $linhasPorPagina): string
    {
        $pdf = new \FPDF();
        foreach ($linhasPorPagina as $linhas) {
            $pdf->AddPage();
            $pdf->SetFont('Helvetica', '', 12);
            foreach ((array) $linhas as $linha) {
                $pdf->Cell(0, 8, $linha, 0, 1);
            }
        }

        return $pdf->Output('S');
    }

    /** Um .pdf de verdade SEM nenhum operador de texto -- so uma imagem, como um documento escaneado. */
    private function bytesDePdfSemCamadaDeTexto(): string
    {
        return $this->bytesDePdfSemCamadaDeTextoComPaginas(1);
    }

    /** Igual ao acima, mas com N paginas -- para os testes de timeout proporcional. */
    private function bytesDePdfSemCamadaDeTextoComPaginas(int $paginas): string
    {
        $imagem = tempnam(sys_get_temp_dir(), 'texto_img') . '.png';
        $gd = imagecreatetruecolor(100, 60);
        imagefill($gd, 0, 0, (int) imagecolorallocate($gd, 210, 210, 210));
        imagepng($gd, $imagem);

        $pdf = new \FPDF();
        for ($i = 0; $i < $paginas; $i++) {
            $pdf->AddPage();
            $pdf->Image($imagem, 10, 10, 80, 40);
        }
        $bytes = $pdf->Output('S');

        @unlink($imagem);

        return $bytes;
    }

    // ------------------------------------------------------------------ html

    public function test_extrai_texto_de_conteudo_html_preservando_paragrafos(): void
    {
        $empresa = $this->empresa();
        $documento = $this->documento($empresa, [
            'conteudo_html' => '<p>Cláusula primeira.</p><p>Cláusula segunda.</p>',
        ]);

        $registro = $this->servico->extrair($documento);

        $this->assertSame(DocumentoTexto::STATUS_PRONTO, $registro->status);
        $this->assertSame(DocumentoTexto::METODO_HTML, $registro->metodo);
        $this->assertStringContainsString("Cláusula primeira.\nCláusula segunda.", $registro->texto);
        $this->assertNull($registro->erro);
        $this->assertNotNull($registro->extraido_em);
        $this->assertGreaterThan(0, $registro->tokens_estimados);
    }

    public function test_html_em_branco_fica_sem_texto(): void
    {
        $empresa = $this->empresa();
        $documento = $this->documento($empresa, ['conteudo_html' => '<p>&nbsp;</p>']);

        $registro = $this->servico->extrair($documento);

        $this->assertSame(DocumentoTexto::STATUS_SEM_TEXTO, $registro->status);
        $this->assertNotNull($registro->erro);
    }

    // ------------------------------------------------------------------ docx

    public function test_extrai_texto_de_docx(): void
    {
        $empresa = $this->empresa();
        $caminho = "documentos/{$empresa->id}/contrato.docx";
        Storage::disk('public')->put($caminho, $this->bytesDeDocx([
            'CLÁUSULA PRIMEIRA - Do objeto.',
            'CLÁUSULA SEGUNDA - Do prazo.',
        ]));

        $documento = $this->documento($empresa, [
            'tipo_arquivo' => 'docx',
            'arquivo_path' => $caminho,
        ]);

        $registro = $this->servico->extrair($documento);

        $this->assertSame(DocumentoTexto::STATUS_PRONTO, $registro->status);
        $this->assertSame(DocumentoTexto::METODO_DOCX, $registro->metodo);
        $this->assertStringContainsString('CLÁUSULA PRIMEIRA', $registro->texto);
        $this->assertStringContainsString('CLÁUSULA SEGUNDA - Do prazo.', $registro->texto);
        $this->assertSame(64, mb_strlen($registro->hash_origem));
    }

    // ------------------------------------------------------------------- pdf

    public function test_extrai_texto_de_pdf_com_texto_confiavel_marcando_paginas(): void
    {
        $empresa = $this->empresa();
        $caminho = "documentos/{$empresa->id}/contrato.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfComTexto([
            ['CLAUSULA PRIMEIRA - conteudo da pagina um.'],
            ['CLAUSULA SEGUNDA - conteudo da pagina dois.'],
        ]));

        $documento = $this->documento($empresa, [
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminho,
        ]);

        $registro = $this->servico->extrair($documento);

        $this->assertSame(DocumentoTexto::STATUS_PRONTO, $registro->status);
        $this->assertSame(DocumentoTexto::METODO_PDF_TEXTO, $registro->metodo);
        $this->assertSame(2, $registro->paginas);
        $this->assertStringContainsString('[[PÁGINA 1]]', $registro->texto);
        $this->assertStringContainsString('[[PÁGINA 2]]', $registro->texto);
        $posUm = mb_strpos($registro->texto, '[[PÁGINA 1]]');
        $posDois = mb_strpos($registro->texto, '[[PÁGINA 2]]');
        $this->assertLessThan($posDois, $posUm);
    }

    // -------------------------------------------------------- ocr (motor ia)

    public function test_motor_ia_aciona_ocr_pelo_modelo_e_fica_pronto(): void
    {
        $this->motorIa();
        $empresa = $this->empresa();
        $this->comPlano($empresa, moduloIa: true, creditos: 1000);
        $this->plataformaComIa();
        $this->fakeOcr("[[PÁGINA 1]]\nTexto transcrito do documento escaneado.");

        $caminho = "documentos/{$empresa->id}/escaneado.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());

        $documento = $this->documento($empresa, [
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminho,
        ]);

        $registro = $this->servico->extrair($documento);

        $this->assertSame(DocumentoTexto::STATUS_PRONTO, $registro->status);
        $this->assertSame(DocumentoTexto::METODO_OCR_IA, $registro->metodo);
        $this->assertStringContainsString('Texto transcrito do documento escaneado.', $registro->texto);
        $this->assertSame($empresa->id, $registro->empresa_id);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $mensagens = $request->data()['messages'] ?? [];
            $ultima = end($mensagens);
            $conteudo = $ultima['content'] ?? [];
            $tipos = array_column(is_array($conteudo) ? $conteudo : [], 'type');

            return in_array('file', $tipos, true);
        });
    }

    public function test_empresa_sem_modulo_de_ia_fica_sem_texto_com_motivo_em_vez_de_falhar(): void
    {
        $this->motorIa();
        $empresa = $this->empresa();
        $this->comPlano($empresa, moduloIa: false);
        Http::fake();

        $caminho = "documentos/{$empresa->id}/escaneado.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());

        $documento = $this->documento($empresa, [
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminho,
        ]);

        $registro = $this->servico->extrair($documento);

        $this->assertSame(DocumentoTexto::STATUS_SEM_TEXTO, $registro->status);
        $this->assertNull($registro->texto);
        $this->assertStringContainsString('OCR indisponível para o plano', $registro->erro);
        Http::assertNothingSent();
    }

    /**
     * `permitirOcr: false` e o que a fila NATIVA do comando agendado chama
     * (`ExtrairTextosDosDocumentos::processarFilaNativa()`). ANTES desta
     * fatia (duas filas com `precisa_ocr` persistido), isto marcava
     * `sem_texto` -- o que escondia o documento como "concluido sem texto"
     * quando na verdade ele so ainda nao tinha passado pelo OCR. Agora
     * CLASSIFICA (`precisa_ocr = true`) e devolve `pendente`, para a fila
     * de OCR (`--fila=ocr`) processar depois -- sem OCR nenhum aqui, nem
     * Process, nem chamada de IA.
     */
    public function test_pdf_sem_texto_na_fila_nativa_fica_pendente_classificado_para_ocr_sem_acionar_nada(): void
    {
        $empresa = $this->empresa();
        Http::fake();

        $caminho = "documentos/{$empresa->id}/escaneado.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());

        $documento = $this->documento($empresa, [
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminho,
        ]);

        $registro = $this->servico->extrair($documento, permitirOcr: false);

        $this->assertSame(DocumentoTexto::STATUS_PENDENTE, $registro->status);
        $this->assertTrue($registro->precisa_ocr);
        $this->assertNull($registro->texto);
        $this->assertNull($registro->erro);
        $this->assertSame(1, $registro->paginas);
        Http::assertNothingSent();
        Process::assertNothingRan();
    }

    // ----------------------------------------------------- ocr (motor local)

    public function test_pdf_sem_texto_aciona_ocr_local_por_padrao_e_fica_pronto_preservando_paginas(): void
    {
        // Nenhuma config de motor aqui de proposito -- `local` e o PADRAO
        // da aplicacao (config/documentos.php) desde a decisao do dono do
        // produto.
        $this->fakeOcrLocal("[[PÁGINA 1]]\nTexto transcrito localmente.\n\n[[PÁGINA 2]]\nSegunda página.\n");

        $empresa = $this->empresa();
        $caminho = "documentos/{$empresa->id}/escaneado.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());

        $documento = $this->documento($empresa, [
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminho,
        ]);

        $registro = $this->servico->extrair($documento);

        $this->assertSame(DocumentoTexto::STATUS_PRONTO, $registro->status);
        $this->assertSame(DocumentoTexto::METODO_OCR_LOCAL, $registro->metodo);
        $this->assertStringContainsString('[[PÁGINA 1]]', $registro->texto);
        $this->assertStringContainsString('[[PÁGINA 2]]', $registro->texto);
        $this->assertStringContainsString('Texto transcrito localmente.', $registro->texto);
        $this->assertSame($empresa->id, $registro->empresa_id);
    }

    /**
     * `--modelo`/`--dpi` vem de `ocr.modelo`/`ocr.dpi` (padrao `small`/150,
     * ver config/documentos.php) e as threads de `ocr.threads` (padrao 2,
     * NAO 1 -- medido em producao que 1 thread leva ~2x mais tempo, e o
     * `nice -n 19` e quem garante a precedencia de CPU da producao, nao o
     * numero de threads).
     */
    public function test_ocr_local_roda_com_nice_baixa_prioridade_modelo_dpi_e_threads_da_config(): void
    {
        $this->fakeOcrLocal("[[PÁGINA 1]]\nTexto.");

        $empresa = $this->empresa();
        $caminho = "documentos/{$empresa->id}/escaneado.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());
        $absoluto = Storage::disk('public')->path($caminho);

        $documento = $this->documento($empresa, [
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminho,
        ]);

        $this->servico->extrair($documento);

        Process::assertRan(function ($process) use ($absoluto) {
            return $process->command === [
                'nice', '-n', '19', __FILE__, __FILE__, $absoluto, '--modelo', 'small', '--dpi', '150',
            ]
                && ($process->environment['OMP_NUM_THREADS'] ?? null) === '2'
                && ($process->environment['OPENBLAS_NUM_THREADS'] ?? null) === '2'
                && ($process->environment['MKL_NUM_THREADS'] ?? null) === '2';
        });
    }

    public function test_ocr_local_usa_modelo_dpi_e_threads_customizados_por_config(): void
    {
        config([
            'documentos.ocr.modelo' => 'tiny',
            'documentos.ocr.dpi' => 200,
            'documentos.ocr.threads' => 1,
        ]);
        $this->fakeOcrLocal("[[PÁGINA 1]]\nTexto.");

        $empresa = $this->empresa();
        $caminho = "documentos/{$empresa->id}/escaneado.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());
        $absoluto = Storage::disk('public')->path($caminho);

        $documento = $this->documento($empresa, [
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminho,
        ]);

        $this->servico->extrair($documento);

        Process::assertRan(function ($process) use ($absoluto) {
            return $process->command === [
                'nice', '-n', '19', __FILE__, __FILE__, $absoluto, '--modelo', 'tiny', '--dpi', '200',
            ]
                && ($process->environment['OMP_NUM_THREADS'] ?? null) === '1';
        });
    }

    public function test_ocr_local_com_saida_diferente_de_zero_fica_falhou_com_o_stderr(): void
    {
        $this->fakeOcrLocal(saida: '', erro: 'traceback: falha ao carregar o modelo', exitCode: 1);

        $empresa = $this->empresa();
        $caminho = "documentos/{$empresa->id}/escaneado.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());

        $documento = $this->documento($empresa, [
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminho,
        ]);

        $registro = $this->servico->extrair($documento);

        $this->assertSame(DocumentoTexto::STATUS_FALHOU, $registro->status);
        $this->assertNull($registro->texto);
        $this->assertStringContainsString('traceback: falha ao carregar o modelo', $registro->erro);
    }

    /** stderr do Paddle maior que a coluna TEXT nao pode derrubar o save. */
    public function test_ocr_local_com_stderr_enorme_guarda_so_o_final(): void
    {
        $this->fakeOcrLocal(saida: '', erro: str_repeat("log do paddle\n", 10_000) . 'CAUSA REAL NO FIM', exitCode: 1);

        $empresa = $this->empresa();
        $caminho = "documentos/{$empresa->id}/escaneado.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());

        $registro = $this->servico->extrair($this->documento($empresa, [
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminho,
        ]));

        $this->assertSame(DocumentoTexto::STATUS_FALHOU, $registro->status);
        $this->assertStringEndsWith('CAUSA REAL NO FIM', $registro->fresh()->erro);
        $this->assertLessThanOrEqual(4001, mb_strlen($registro->erro));
    }

    public function test_ocr_local_com_texto_vazio_fica_sem_texto(): void
    {
        $this->fakeOcrLocal(saida: '   ' . PHP_EOL, exitCode: 0);

        $empresa = $this->empresa();
        $caminho = "documentos/{$empresa->id}/escaneado.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());

        $documento = $this->documento($empresa, [
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminho,
        ]);

        $registro = $this->servico->extrair($documento);

        $this->assertSame(DocumentoTexto::STATUS_SEM_TEXTO, $registro->status);
        $this->assertNull($registro->texto);
        $this->assertNotNull($registro->erro);
    }

    public function test_ocr_local_timeout_fica_falhou_com_motivo(): void
    {
        // Simula o mesmo `Illuminate\Process\Exceptions\ProcessTimedOutException`
        // que `Process::run()` lança de verdade quando o timeout expira --
        // sem rodar nenhum processo real. O `match` interno do fake trata
        // qualquer `\Throwable` devolvido pelo handler como "lance isto".
        Process::fake(function () {
            $processoSymfony = new \Symfony\Component\Process\Process(['true']);

            return new ProcessTimedOutException(
                new \Symfony\Component\Process\Exception\ProcessTimedOutException($processoSymfony, 1),
                new \Illuminate\Process\ProcessResult($processoSymfony)
            );
        });

        $empresa = $this->empresa();
        $caminho = "documentos/{$empresa->id}/escaneado.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());

        $documento = $this->documento($empresa, [
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminho,
        ]);

        $registro = $this->servico->extrair($documento);

        $this->assertSame(DocumentoTexto::STATUS_FALHOU, $registro->status);
        $this->assertStringContainsString('Timeout', $registro->erro);
    }

    /**
     * Timeout PROPORCIONAL as paginas -- substitui o antigo teto fixo
     * (600s) que quebrava SEMPRE os PDFs grandes do backlog de producao
     * (o maior tem 111 paginas, ~10-18 min de OCR no hardware medido).
     * `max(timeout_minimo_segundos, paginas x timeout_segundos_por_pagina)`
     * -- ver `TextoDocumentoService::timeoutOcr()` e os comentarios de
     * `config/documentos.php`.
     */
    public function test_timeout_do_ocr_local_e_proporcional_as_paginas_e_nunca_menor_que_o_minimo(): void
    {
        config([
            'documentos.ocr.timeout_minimo_segundos' => 120,
            'documentos.ocr.timeout_segundos_por_pagina' => 20,
        ]);
        $this->fakeOcrLocal("[[PÁGINA 1]]\nTexto.");

        $empresa = $this->empresa();

        // 1 pagina: 1 * 20 = 20s, MENOR que o minimo -- preso no piso (120s).
        $caminhoUmaPagina = "documentos/{$empresa->id}/uma-pagina.pdf";
        Storage::disk('public')->put($caminhoUmaPagina, $this->bytesDePdfSemCamadaDeTextoComPaginas(1));
        $docUmaPagina = $this->documento($empresa, ['tipo_arquivo' => 'pdf', 'arquivo_path' => $caminhoUmaPagina]);

        $this->servico->extrair($docUmaPagina);

        Process::assertRan(fn ($process) => $process->timeout === 120);

        // 111 paginas (o maior documento do backlog de producao): 111 * 20
        // = 2220s -- bem maior que o piso E maior que o timeout do
        // documento de 1 pagina acima.
        $caminho111 = "documentos/{$empresa->id}/muitas-paginas.pdf";
        Storage::disk('public')->put($caminho111, $this->bytesDePdfSemCamadaDeTextoComPaginas(111));
        $doc111 = $this->documento($empresa, ['tipo_arquivo' => 'pdf', 'arquivo_path' => $caminho111]);

        $this->servico->extrair($doc111);

        Process::assertRan(fn ($process) => $process->timeout === 2220);
    }

    public function test_timeout_do_ocr_local_usa_paginas_padrao_quando_desconhecidas(): void
    {
        config([
            'documentos.ocr.timeout_minimo_segundos' => 120,
            'documentos.ocr.timeout_segundos_por_pagina' => 20,
            'documentos.ocr.paginas_padrao_quando_desconhecidas' => 111,
        ]);
        $this->fakeOcrLocal("[[PÁGINA 1]]\nTexto.");

        // ExtratorDeTexto::paginasDoPdf() devolve null quando nao consegue
        // ler o PDF -- aqui simulado direto, sem precisar de um arquivo
        // corrompido de verdade, so para provar que o timeout usa o padrao
        // seguro (111 paginas) em vez de qualquer numero pequeno.
        $extratorMock = $this->createMock(\App\Services\Documentos\ExtratorDeTexto::class);
        $extratorMock->method('paginasDoPdf')->willReturn(null);
        $extratorMock->method('textoDePdf')->willReturn(null);
        $servico = new TextoDocumentoService($extratorMock);

        $empresa = $this->empresa();
        $caminho = "documentos/{$empresa->id}/paginas-desconhecidas.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());
        $documento = $this->documento($empresa, ['tipo_arquivo' => 'pdf', 'arquivo_path' => $caminho]);

        $servico->extrair($documento);

        Process::assertRan(fn ($process) => $process->timeout === 111 * 20);
    }

    public function test_ocr_local_sem_python_ou_script_no_servidor_fica_sem_texto_com_motivo_claro(): void
    {
        // Servidor novo, venv ainda nao provisionado (docs/DEPLOY.md, "OCR
        // local (PP-OCRv6)") -- caminho que nao existe no disco NENHUM.
        config(['documentos.ocr.python' => '/opt/nojuridico-ocr/venv/bin/python']);
        Process::fake(); // nenhum processo pode ser tentado

        $empresa = $this->empresa();
        $caminho = "documentos/{$empresa->id}/escaneado.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());

        $documento = $this->documento($empresa, [
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminho,
        ]);

        $registro = $this->servico->extrair($documento);

        $this->assertSame(DocumentoTexto::STATUS_SEM_TEXTO, $registro->status);
        $this->assertStringContainsString('OCR local não instalado no servidor', $registro->erro);
        Process::assertNothingRan();
    }

    public function test_ocr_local_nao_passa_pelo_iaexecutor_nem_gera_consumo_de_ia(): void
    {
        $this->fakeOcrLocal("[[PÁGINA 1]]\nTexto transcrito.");
        Http::fake();

        $empresa = $this->empresa();
        $caminho = "documentos/{$empresa->id}/escaneado.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());

        $documento = $this->documento($empresa, [
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminho,
        ]);

        $registro = $this->servico->extrair($documento);

        $this->assertSame(DocumentoTexto::STATUS_PRONTO, $registro->status);
        $this->assertSame(0, IaConsumo::where('empresa_id', $empresa->id)->count());
        Http::assertNothingSent();
    }

    public function test_ocr_local_idempotente_por_hash_nao_reaciona_o_processo(): void
    {
        $this->fakeOcrLocal("[[PÁGINA 1]]\nTexto transcrito.");

        $empresa = $this->empresa();
        $caminho = "documentos/{$empresa->id}/escaneado.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());

        $documento = $this->documento($empresa, [
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminho,
        ]);

        $primeiro = $this->servico->extrair($documento);
        $this->assertSame(DocumentoTexto::STATUS_PRONTO, $primeiro->status);
        Process::assertRanTimes(fn () => true, 1);

        $segundo = $this->servico->extrair($documento->fresh());

        Process::assertRanTimes(fn () => true, 1);
        $this->assertSame($primeiro->id, $segundo->id);
        $this->assertSame($primeiro->texto, $segundo->texto);
    }

    // --------------------------------------------------------- idempotencia

    public function test_idempotente_por_hash_nao_reextrai_nem_re_aciona_ocr_motor_ia(): void
    {
        $this->motorIa();
        $empresa = $this->empresa();
        $this->comPlano($empresa, moduloIa: true, creditos: 1000);
        $this->plataformaComIa();
        $this->fakeOcr("[[PÁGINA 1]]\nTexto transcrito.");

        $caminho = "documentos/{$empresa->id}/escaneado.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());

        $documento = $this->documento($empresa, [
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminho,
        ]);

        $primeiro = $this->servico->extrair($documento);
        Http::assertSentCount(1);
        $this->assertSame(DocumentoTexto::STATUS_PRONTO, $primeiro->status);

        // Mesmo arquivo, chamado de novo -- nao pode acionar o OCR outra vez.
        $segundo = $this->servico->extrair($documento->fresh());

        Http::assertSentCount(1);
        $this->assertSame($primeiro->id, $segundo->id);
        $this->assertSame($primeiro->texto, $segundo->texto);
        $this->assertSame($primeiro->hash_origem, $segundo->hash_origem);
    }

    public function test_arquivo_que_muda_volta_a_extrair(): void
    {
        $empresa = $this->empresa();
        $caminho = "documentos/{$empresa->id}/contrato.docx";
        Storage::disk('public')->put($caminho, $this->bytesDeDocx(['Versão A do contrato.']));

        $documento = $this->documento($empresa, [
            'tipo_arquivo' => 'docx',
            'arquivo_path' => $caminho,
        ]);

        $primeiro = $this->servico->extrair($documento);
        $this->assertStringContainsString('Versão A', $primeiro->texto);
        $hashA = $primeiro->hash_origem;

        // Mesmo caminho, bytes diferentes -- como uma edicao via OnlyOffice
        // ou o editor de runs do .docx faz.
        Storage::disk('public')->put($caminho, $this->bytesDeDocx(['Versão B do contrato, totalmente diferente.']));

        $segundo = $this->servico->extrair($documento->fresh());

        $this->assertSame(DocumentoTexto::STATUS_PRONTO, $segundo->status);
        $this->assertStringContainsString('Versão B', $segundo->texto);
        $this->assertStringNotContainsString('Versão A', $segundo->texto);
        $this->assertNotSame($hashA, $segundo->hash_origem);
    }

    // -------------------------------------------------------------- pendente

    public function test_marcar_pendente_cria_linha_pendente_sem_ler_nada(): void
    {
        $empresa = $this->empresa();
        $documento = $this->documento($empresa);

        $this->servico->marcarPendente($documento);

        $registro = DocumentoTexto::where('documento_id', $documento->id)->first();
        $this->assertNotNull($registro);
        $this->assertSame(DocumentoTexto::STATUS_PENDENTE, $registro->status);
        $this->assertNull($registro->texto);
        $this->assertSame($empresa->id, $registro->empresa_id);
        $this->assertFalse($registro->precisa_ocr);
    }

    /**
     * `marcarPendente()` volta `precisa_ocr` para `false`: o CONTEUDO
     * mudou (novo arquivo/versao), entao a classificacao antiga (feita
     * sobre o arquivo ANTERIOR) nao vale mais -- precisa passar pela fila
     * NATIVA de novo para ser reclassificado. Sem isto, um documento que
     * ficou marcado `precisa_ocr = true` (PDF escaneado) e depois foi
     * substituido por um arquivo com texto nativo ficaria preso fora da
     * fila nativa (que so olha `precisa_ocr = false`) para sempre.
     */
    public function test_marcar_pendente_zera_precisa_ocr(): void
    {
        $empresa = $this->empresa();
        $caminho = "documentos/{$empresa->id}/escaneado.pdf";
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());
        $documento = $this->documento($empresa, ['tipo_arquivo' => 'pdf', 'arquivo_path' => $caminho]);

        // Passa pela fila nativa uma vez -- fica classificado.
        $this->servico->extrair($documento, permitirOcr: false);
        $this->assertTrue(DocumentoTexto::where('documento_id', $documento->id)->value('precisa_ocr'));

        // Arquivo trocado por um com texto nativo -- marcarPendente() e o
        // que o ponto de upload chama.
        $this->servico->marcarPendente($documento);

        $registro = DocumentoTexto::where('documento_id', $documento->id)->first();
        $this->assertSame(DocumentoTexto::STATUS_PENDENTE, $registro->status);
        $this->assertFalse($registro->precisa_ocr);
    }

    public function test_marcar_pendente_sobre_registro_pronto_nao_apaga_o_texto_anterior(): void
    {
        $empresa = $this->empresa();
        $documento = $this->documento($empresa, ['conteudo_html' => '<p>Conteúdo original.</p>']);
        $this->servico->extrair($documento);

        $this->servico->marcarPendente($documento);

        $registro = DocumentoTexto::where('documento_id', $documento->id)->first();
        $this->assertSame(DocumentoTexto::STATUS_PENDENTE, $registro->status);
        // O texto antigo fica ali ate a proxima extracao rodar -- marcarPendente
        // e so o sinalizador, barato de proposito.
        $this->assertStringContainsString('Conteúdo original.', $registro->texto);
    }

    // --------------------------------------------------------------- pronto

    public function test_pronto_so_devolve_quando_status_e_pronto(): void
    {
        $empresa = $this->empresa();
        $documento = $this->documento($empresa);

        $this->assertNull($this->servico->pronto($documento));

        $this->servico->marcarPendente($documento);
        $this->assertNull($this->servico->pronto($documento));

        $documento->conteudo_html = '<p>Texto pronto.</p>';
        $documento->save();
        $this->servico->extrair($documento);

        $this->assertNotNull($this->servico->pronto($documento));
    }

    public function test_empresa_id_do_registro_e_sempre_o_do_documento(): void
    {
        $empresaA = $this->empresa();
        $documento = $this->documento($empresaA, ['conteudo_html' => '<p>Texto.</p>']);

        $registro = $this->servico->extrair($documento);

        $this->assertSame($empresaA->id, $registro->empresa_id);
    }
}
