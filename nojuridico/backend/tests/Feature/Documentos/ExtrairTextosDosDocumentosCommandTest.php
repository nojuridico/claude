<?php

namespace Tests\Feature\Documentos;

use App\Models\Documento;
use App\Models\DocumentoTexto;
use App\Models\Empresa;
use App\Services\Documentos\TextoDocumentoService;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * `documentos:extrair-textos` -- a UNICA linha que roda a extracao de
 * verdade (spec `2026-09-22-ia-busca-em-documentos.md`, "Processamento:
 * comando agendado, nunca na requisicao"). Cobre os dois grupos que o
 * comando processa (pendente e backfill) e a garantia de que um documento
 * ruim nao derruba os outros do lote.
 */
class ExtrairTextosDosDocumentosCommandTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        // Motor `local` (o padrao): `is_file()` precisa achar "python" e
        // "script" -- aponta os dois para este arquivo de teste, que
        // sempre existe. O processo em si e sempre fakeado, com sucesso por
        // padrao -- os testes que precisam de outro resultado sobrescrevem.
        config([
            'documentos.ocr.python' => __FILE__,
            'documentos.ocr.script' => __FILE__,
        ]);
        Process::fake(['*' => Process::result(output: "[[PÁGINA 1]]\nTexto OCR.")]);
    }

    private function empresa(): Empresa
    {
        $this->seq++;

        return Empresa::forceCreate([
            'razao_social' => "Empresa Comando {$this->seq}",
            'cnpj' => sprintf('%02d.999.111/0001-%02d', $this->seq, $this->seq),
            'email' => "comando{$this->seq}@exemplo.test",
        ]);
    }

    private function documentoComHtml(Empresa $empresa, string $html): Documento
    {
        return Documento::forceCreate([
            'empresa_id' => $empresa->id,
            'titulo' => 'Documento de teste',
            'status' => Documento::STATUS_RASCUNHO,
            'conteudo_html' => $html,
            'versao' => 1,
        ]);
    }

    private function documentoComPdfEscaneado(Empresa $empresa): Documento
    {
        $caminho = "documentos/{$empresa->id}/escaneado-" . uniqid('', true) . '.pdf';
        Storage::disk('public')->put($caminho, $this->bytesDePdfSemCamadaDeTexto());

        return Documento::forceCreate([
            'empresa_id' => $empresa->id,
            'titulo' => 'Documento escaneado',
            'status' => Documento::STATUS_RASCUNHO,
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => $caminho,
            'versao' => 1,
        ]);
    }

    /** Um .pdf de verdade SEM nenhum operador de texto -- so uma imagem, como um documento escaneado. */
    private function bytesDePdfSemCamadaDeTexto(): string
    {
        $imagem = tempnam(sys_get_temp_dir(), 'cmd_img') . '.png';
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

    public function test_processa_documentos_marcados_como_pendentes(): void
    {
        $empresa = $this->empresa();
        $documento = $this->documentoComHtml($empresa, '<p>Conteúdo a extrair.</p>');
        (new TextoDocumentoService())->marcarPendente($documento);

        $this->assertSame(
            DocumentoTexto::STATUS_PENDENTE,
            DocumentoTexto::where('documento_id', $documento->id)->value('status')
        );

        $this->artisan('documentos:extrair-textos')->assertExitCode(0);

        $registro = DocumentoTexto::where('documento_id', $documento->id)->first();
        $this->assertSame(DocumentoTexto::STATUS_PRONTO, $registro->status);
        $this->assertStringContainsString('Conteúdo a extrair.', $registro->texto);
    }

    public function test_faz_backfill_de_documento_sem_linha_em_documento_textos(): void
    {
        $empresa = $this->empresa();
        $documento = $this->documentoComHtml($empresa, '<p>Documento do acervo antigo.</p>');

        // Nunca passou por marcarPendente() -- nao ha linha nenhuma ainda.
        $this->assertSame(0, DocumentoTexto::where('documento_id', $documento->id)->count());

        $this->artisan('documentos:extrair-textos')->assertExitCode(0);

        $registro = DocumentoTexto::where('documento_id', $documento->id)->first();
        $this->assertNotNull($registro);
        $this->assertSame(DocumentoTexto::STATUS_PRONTO, $registro->status);
        $this->assertStringContainsString('Documento do acervo antigo.', $registro->texto);
    }

    public function test_nao_toca_documento_ja_pronto_e_sem_pendencia(): void
    {
        $empresa = $this->empresa();
        $documento = $this->documentoComHtml($empresa, '<p>Já extraído.</p>');
        (new TextoDocumentoService())->extrair($documento);

        $antes = DocumentoTexto::where('documento_id', $documento->id)->first();
        $this->assertSame(DocumentoTexto::STATUS_PRONTO, $antes->status);

        $this->artisan('documentos:extrair-textos')->assertExitCode(0);

        $depois = DocumentoTexto::where('documento_id', $documento->id)->first();
        // Nem pendente (nao foi marcado) nem sem-linha (ja tem linha) --
        // o comando nao devia ter mexido nele.
        $this->assertEquals($antes->updated_at, $depois->updated_at);
    }

    public function test_respeita_o_limite_somando_pendentes_e_backfill(): void
    {
        $empresa = $this->empresa();

        $pendente = $this->documentoComHtml($empresa, '<p>Pendente.</p>');
        (new TextoDocumentoService())->marcarPendente($pendente);

        $semLinha1 = $this->documentoComHtml($empresa, '<p>Sem linha um.</p>');
        $semLinha2 = $this->documentoComHtml($empresa, '<p>Sem linha dois.</p>');

        // limite=2: o pendente entra, e so 1 dos 2 "sem linha" cabe.
        $this->artisan('documentos:extrair-textos', ['--limite' => 2])->assertExitCode(0);

        $this->assertSame(
            DocumentoTexto::STATUS_PRONTO,
            DocumentoTexto::where('documento_id', $pendente->id)->value('status')
        );

        $processados = DocumentoTexto::whereIn('documento_id', [$semLinha1->id, $semLinha2->id])
            ->where('status', DocumentoTexto::STATUS_PRONTO)
            ->count();
        $this->assertSame(1, $processados);
    }

    public function test_falha_em_um_documento_nao_interrompe_o_lote(): void
    {
        $empresa = $this->empresa();

        $vaiFalhar = $this->documentoComHtml($empresa, '<p>Este vai falhar.</p>');
        $vaiFuncionar = $this->documentoComHtml($empresa, '<p>Este processa normal.</p>');

        (new TextoDocumentoService())->marcarPendente($vaiFalhar);
        (new TextoDocumentoService())->marcarPendente($vaiFuncionar);

        $idQueFalha = $vaiFalhar->id;

        $this->app->bind(TextoDocumentoService::class, function () use ($idQueFalha) {
            return new class($idQueFalha) extends TextoDocumentoService {
                public function __construct(private int $idQueFalha)
                {
                    parent::__construct();
                }

                public function extrair(Documento $documento, bool $permitirOcr = true): DocumentoTexto
                {
                    if ($documento->id === $this->idQueFalha) {
                        throw new \RuntimeException('falha simulada para o teste');
                    }

                    return parent::extrair($documento, $permitirOcr);
                }
            };
        });

        // O comando nao pode estourar -- mesmo com uma excecao de verdade
        // escapando de extrair() para um dos documentos.
        $this->artisan('documentos:extrair-textos')->assertExitCode(0);

        $registroFalha = DocumentoTexto::where('documento_id', $vaiFalhar->id)->first();
        $this->assertSame(DocumentoTexto::STATUS_FALHOU, $registroFalha->status);
        $this->assertStringContainsString('falha simulada', $registroFalha->erro);

        $registroOk = DocumentoTexto::where('documento_id', $vaiFuncionar->id)->first();
        $this->assertSame(DocumentoTexto::STATUS_PRONTO, $registroOk->status);
        $this->assertStringContainsString('Este processa normal.', $registroOk->texto);
    }

    // -------------------------------------------- ordem nativo x ocr, e N

    public function test_processa_todos_os_nativos_antes_de_qualquer_documento_que_precise_de_ocr(): void
    {
        $empresa = $this->empresa();

        // Tres documentos que PRECISAM de OCR, marcados pendentes ANTES dos
        // nativos -- se a ordem fosse so "por id" ou "por pendencia", eles
        // sairiam na frente dos nativos.
        $docsOcr = [
            $this->documentoComPdfEscaneado($empresa),
            $this->documentoComPdfEscaneado($empresa),
            $this->documentoComPdfEscaneado($empresa),
        ];
        foreach ($docsOcr as $documento) {
            (new TextoDocumentoService())->marcarPendente($documento);
        }

        $nativo1 = $this->documentoComHtml($empresa, '<p>Nativo um.</p>');
        $nativo2 = $this->documentoComHtml($empresa, '<p>Nativo dois.</p>');
        (new TextoDocumentoService())->marcarPendente($nativo1);
        (new TextoDocumentoService())->marcarPendente($nativo2);

        // limite alto (cabem os 5 no lote), limite-ocr=1 -- so 1 dos 3 que
        // precisam de OCR pode ser processado NESTA execucao.
        $this->artisan('documentos:extrair-textos', ['--limite' => 10, '--limite-ocr' => 1])
            ->assertExitCode(0);

        // Os dois nativos processam TODOS, mesmo com um lote dominado por
        // documentos de OCR marcados pendentes primeiro.
        $this->assertSame(
            DocumentoTexto::STATUS_PRONTO,
            DocumentoTexto::where('documento_id', $nativo1->id)->value('status')
        );
        $this->assertSame(
            DocumentoTexto::STATUS_PRONTO,
            DocumentoTexto::where('documento_id', $nativo2->id)->value('status')
        );

        $registrosOcr = DocumentoTexto::whereIn('documento_id', array_map(fn ($d) => $d->id, $docsOcr))->get();

        $this->assertSame(
            1,
            $registrosOcr->filter(fn ($r) => $r->status !== DocumentoTexto::STATUS_PENDENTE)->count(),
            'so 1 documento que precisa de OCR podia ter sido processado nesta execução'
        );
        $pendentes = $registrosOcr->filter(fn ($r) => $r->status === DocumentoTexto::STATUS_PENDENTE);
        $this->assertSame(
            2,
            $pendentes->count(),
            'os que excedem o limite de OCR ficam pendentes para a próxima execução, não falham nem se perdem'
        );
        // A fila NATIVA classificou os 3 nesta MESMA execução (o parse
        // nativo, que so devolve null, e rapido -- e feito UMA vez so) --
        // os 2 que sobraram pendentes ja saem da fila nativa na proxima
        // execucao, sem reparse nenhum (ver teste dedicado abaixo).
        $this->assertTrue(
            $pendentes->every(fn ($r) => $r->precisa_ocr),
            'os que ficaram pendentes ja deviam estar classificados como precisa_ocr'
        );
    }

    public function test_limite_ocr_zero_nao_processa_nenhum_documento_que_precise_de_ocr(): void
    {
        $empresa = $this->empresa();
        $ocr1 = $this->documentoComPdfEscaneado($empresa);
        $ocr2 = $this->documentoComPdfEscaneado($empresa);
        (new TextoDocumentoService())->marcarPendente($ocr1);
        (new TextoDocumentoService())->marcarPendente($ocr2);

        $this->artisan('documentos:extrair-textos', ['--limite-ocr' => 0])->assertExitCode(0);

        $this->assertSame(DocumentoTexto::STATUS_PENDENTE, DocumentoTexto::where('documento_id', $ocr1->id)->value('status'));
        $this->assertSame(DocumentoTexto::STATUS_PENDENTE, DocumentoTexto::where('documento_id', $ocr2->id)->value('status'));
        Process::assertNothingRan();
    }

    public function test_limite_ocr_padrao_e_um_quando_a_opcao_nao_e_informada(): void
    {
        $empresa = $this->empresa();

        $docsOcr = [];
        for ($i = 0; $i < 5; $i++) {
            $documento = $this->documentoComPdfEscaneado($empresa);
            (new TextoDocumentoService())->marcarPendente($documento);
            $docsOcr[] = $documento;
        }

        // Sem passar --limite-ocr -- usa o padrão da classe (1: cada
        // processo de OCR local usa ~1,5 GB de RAM medidos em produção,
        // nunca rodar dois ao mesmo tempo).
        $this->artisan('documentos:extrair-textos', ['--limite' => 10])->assertExitCode(0);

        $processados = DocumentoTexto::whereIn('documento_id', array_map(fn ($d) => $d->id, $docsOcr))
            ->where('status', '!=', DocumentoTexto::STATUS_PENDENTE)
            ->count();

        $this->assertSame(1, $processados);
    }

    // ------------------------------------------ --fila e a classificacao persistida

    /**
     * A fila NATIVA classifica (`precisa_ocr = true`) um PDF escaneado na
     * PRIMEIRA vez que o vê -- a partir daí, ele NUNCA MAIS e candidato da
     * fila nativa (que so olha `precisa_ocr = false`). Prova isto sem
     * depender de mockar o parser: se o documento fosse reselecionado e
     * reprocessado, `extrair()` chamaria `save()` de novo e `updated_at`
     * mudaria -- fica EXATAMENTE igual.
     */
    public function test_fila_nativa_nao_reparseia_documento_ja_marcado_precisa_ocr(): void
    {
        $empresa = $this->empresa();
        $documento = $this->documentoComPdfEscaneado($empresa);

        $registro = DocumentoTexto::create([
            'documento_id' => $documento->id,
            'empresa_id' => $empresa->id,
            'status' => DocumentoTexto::STATUS_PENDENTE,
            'precisa_ocr' => true,
            'paginas' => 3,
        ]);

        // updated_at fixado no passado via UPDATE direto (bypassa o
        // auto-touch do Eloquent) -- se o registro nao for tocado pelo
        // comando, continua EXATAMENTE nesse valor.
        DB::table('documento_textos')->where('id', $registro->id)->update(['updated_at' => now()->subDays(3)]);
        $updatedAtAntes = DocumentoTexto::find($registro->id)->updated_at;

        $this->artisan('documentos:extrair-textos', ['--fila' => 'nativa'])->assertExitCode(0);

        $depois = DocumentoTexto::find($registro->id);
        $this->assertTrue($updatedAtAntes->equalTo($depois->updated_at));
        $this->assertSame(DocumentoTexto::STATUS_PENDENTE, $depois->status);
        $this->assertTrue($depois->precisa_ocr);
        Process::assertNothingRan();
    }

    /**
     * SEM FILA TRAVADA: escaneados JA CLASSIFICADOS (`precisa_ocr = true`)
     * -- mesmo em quantidade MAIOR que `--limite` -- não ocupam vaga
     * nenhuma na fila nativa (que só olha `precisa_ocr = false`). Um
     * documento Word de id MAIOR processa na MESMA execução, sem esperar
     * nenhum deles. Antes desta fatia, a query de lote não distinguia
     * "pendente aguardando classificação" de "pendente aguardando OCR" --
     * um acervo de escaneados maior que `--limite` bastava para o
     * documento de id maior nunca ser nem SELECIONADO.
     */
    public function test_fila_nativa_nao_fica_travada_por_escaneados_ja_classificados_maior_que_o_limite(): void
    {
        $empresa = $this->empresa();

        // 3 escaneados JA classificados -- MAIS que o --limite=2 usado
        // abaixo -- todos com id MENOR que o documento Word criado depois.
        for ($i = 0; $i < 3; $i++) {
            $documentoEscaneado = $this->documentoComPdfEscaneado($empresa);
            DocumentoTexto::create([
                'documento_id' => $documentoEscaneado->id,
                'empresa_id' => $empresa->id,
                'status' => DocumentoTexto::STATUS_PENDENTE,
                'precisa_ocr' => true,
                'paginas' => 5,
            ]);
        }

        $wordDeIdMaior = $this->documentoComHtml($empresa, '<p>Upload novo, rápido.</p>');
        (new TextoDocumentoService())->marcarPendente($wordDeIdMaior);

        $this->artisan('documentos:extrair-textos', ['--fila' => 'nativa', '--limite' => 2])
            ->assertExitCode(0);

        $registroWord = DocumentoTexto::where('documento_id', $wordDeIdMaior->id)->first();
        $this->assertSame(DocumentoTexto::STATUS_PRONTO, $registroWord->status);
        $this->assertStringContainsString('Upload novo, rápido.', $registroWord->texto);
    }

    /**
     * Fila de OCR: só documentos JÁ CLASSIFICADOS (`precisa_ocr = true`),
     * e o processo roda com `nice`, `--modelo`/`--dpi` da config e as
     * variáveis de threads -- mesmo contrato de
     * `TextoDocumentoServiceTest::test_ocr_local_roda_com_nice_baixa_prioridade_modelo_dpi_e_threads_da_config()`,
     * agora exercitado pelo comando de ponta a ponta.
     */
    public function test_fila_ocr_roda_o_processo_com_nice_modelo_dpi_e_threads_da_config(): void
    {
        config([
            'documentos.ocr.modelo' => 'small',
            'documentos.ocr.dpi' => 150,
            'documentos.ocr.threads' => 2,
        ]);

        $empresa = $this->empresa();
        $documento = $this->documentoComPdfEscaneado($empresa);
        DocumentoTexto::create([
            'documento_id' => $documento->id,
            'empresa_id' => $empresa->id,
            'status' => DocumentoTexto::STATUS_PENDENTE,
            'precisa_ocr' => true,
            'paginas' => 2,
        ]);

        $this->artisan('documentos:extrair-textos', ['--fila' => 'ocr'])->assertExitCode(0);

        $absoluto = Storage::disk('public')->path($documento->arquivo_path);

        Process::assertRan(function ($process) use ($absoluto) {
            return $process->command === [
                'nice', '-n', '19', __FILE__, __FILE__, $absoluto, '--modelo', 'small', '--dpi', '150',
            ]
                && ($process->environment['OMP_NUM_THREADS'] ?? null) === '2'
                && ($process->environment['OPENBLAS_NUM_THREADS'] ?? null) === '2'
                && ($process->environment['MKL_NUM_THREADS'] ?? null) === '2';
        });

        $this->assertSame(
            DocumentoTexto::STATUS_PRONTO,
            DocumentoTexto::where('documento_id', $documento->id)->value('status')
        );
    }

    public function test_fila_ocr_ignora_documentos_pendentes_que_ainda_nao_foram_classificados(): void
    {
        $empresa = $this->empresa();
        $documento = $this->documentoComPdfEscaneado($empresa);
        (new TextoDocumentoService())->marcarPendente($documento); // precisa_ocr = false

        $this->artisan('documentos:extrair-textos', ['--fila' => 'ocr'])->assertExitCode(0);

        $this->assertSame(
            DocumentoTexto::STATUS_PENDENTE,
            DocumentoTexto::where('documento_id', $documento->id)->value('status')
        );
        Process::assertNothingRan();
    }

    public function test_fila_invalida_falha_sem_processar_nada(): void
    {
        $this->artisan('documentos:extrair-textos', ['--fila' => 'inexistente'])
            ->assertExitCode(Command::FAILURE);

        Process::assertNothingRan();
    }

    /**
     * Producao, 23/09: a excecao de um PDF trazia um byte Latin-1 (`\xF4`)
     * na mensagem; o MySQL recusou grava-la em `erro`, a fallback do comando
     * tentou gravar a MESMA mensagem, falhou de novo e o comando abortou --
     * travando a fila nativa nesse documento a cada minuto.
     */
    public function test_mensagem_de_erro_fora_de_utf8_nao_trava_o_lote(): void
    {
        $extrator = new class extends \App\Services\Documentos\ExtratorDeTexto {
            public function textoDeHtml(string $html): string
            {
                if (str_contains($html, 'BOMBA')) {
                    throw new \RuntimeException("Fonte inv\xF4lida - Teste");
                }

                return parent::textoDeHtml($html);
            }
        };
        $this->app->instance(TextoDocumentoService::class, new TextoDocumentoService($extrator));

        $empresa = $this->empresa();
        $ruim = $this->documentoComHtml($empresa, '<p>BOMBA</p>');
        $bom = $this->documentoComHtml($empresa, '<p>Clausula primeira.</p>');

        $this->artisan('documentos:extrair-textos', ['--fila' => 'nativa'])->assertExitCode(Command::SUCCESS);

        $registroRuim = DocumentoTexto::where('documento_id', $ruim->id)->first();
        $this->assertSame(DocumentoTexto::STATUS_FALHOU, $registroRuim->status);
        $this->assertTrue(mb_check_encoding($registroRuim->erro, 'UTF-8'));
        $this->assertSame(DocumentoTexto::STATUS_PRONTO, DocumentoTexto::where('documento_id', $bom->id)->value('status'));
    }

    public function test_texto_extraido_com_byte_invalido_e_gravado_saneado(): void
    {
        $extrator = new class extends \App\Services\Documentos\ExtratorDeTexto {
            public function textoDeHtml(string $html): string
            {
                return "Clausula S\xF4 - Teste";
            }
        };
        $this->app->instance(TextoDocumentoService::class, new TextoDocumentoService($extrator));

        $documento = $this->documentoComHtml($this->empresa(), '<p>x</p>');

        $this->artisan('documentos:extrair-textos', ['--fila' => 'nativa'])->assertExitCode(Command::SUCCESS);

        $registro = DocumentoTexto::where('documento_id', $documento->id)->first();
        $this->assertSame(DocumentoTexto::STATUS_PRONTO, $registro->status);
        $this->assertSame('Clausula S? - Teste', $registro->texto);
    }
}
