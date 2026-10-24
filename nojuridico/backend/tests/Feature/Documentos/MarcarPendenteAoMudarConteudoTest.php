<?php

namespace Tests\Feature\Documentos;

use App\Models\Documento;
use App\Models\DocumentoTexto;
use App\Models\Empresa;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Documentos\TextoDocumentoService;
use App\Services\OnlyOfficeCallbackTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Camada 0 da IA que le e busca dentro dos documentos: todo ponto que muda o
 * arquivo ou o `conteudo_html` de um `Documento` tem que marcar
 * `documento_textos` como `pendente` -- SEM extrair nada na propria
 * requisicao (producao nao tem worker de fila).
 */
class MarcarPendenteAoMudarConteudoTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    private function empresaComUsuario(): array
    {
        $this->seq++;

        $empresa = Empresa::forceCreate([
            'razao_social' => "Empresa Pendente {$this->seq}",
            'cnpj' => sprintf('%02d.333.222/0001-%02d', $this->seq, $this->seq),
            'email' => "pendente{$this->seq}@exemplo.test",
        ]);

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id, 'empresa_id' => $empresa->id,
            'is_owner' => true, 'ativo' => true,
        ]);
        Sanctum::actingAs($user);

        return [$empresa, $user];
    }

    private function h(Empresa $empresa): array
    {
        return ['X-Empresa-Id' => (string) $empresa->id];
    }

    private function statusDoTexto(Documento $documento): ?string
    {
        return DocumentoTexto::where('documento_id', $documento->id)->value('status');
    }

    /** Um .docx de verdade, escrito com o mesmo PhpWord que o extrator le. */
    private function bytesDeDocx(string $texto): string
    {
        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $phpWord->addSection()->addText($texto);

        $arquivo = sys_get_temp_dir() . '/' . uniqid('pendente_', true) . '.docx';
        \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007')->save($arquivo);
        $bytes = file_get_contents($arquivo);
        @unlink($arquivo);

        return $bytes;
    }

    public function test_upload_de_documento_novo_marca_pendente(): void
    {
        [$empresa] = $this->empresaComUsuario();

        $arquivo = UploadedFile::fake()->create('contrato.pdf', 10, 'application/pdf');

        $resposta = $this->postJson('/api/empresa/documentos', [
            'titulo' => 'Contrato novo',
            'arquivo' => $arquivo,
        ], $this->h($empresa))->assertStatus(201);

        $documentoId = $resposta->json('documento.id');
        $this->assertSame(DocumentoTexto::STATUS_PENDENTE, $this->statusDoTexto(Documento::find($documentoId)));
    }

    public function test_upload_de_nova_versao_do_arquivo_marca_pendente(): void
    {
        [$empresa] = $this->empresaComUsuario();

        $documento = Documento::forceCreate([
            'empresa_id' => $empresa->id,
            'titulo' => 'Documento existente',
            'status' => Documento::STATUS_RASCUNHO,
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => "documentos/{$empresa->id}/original.pdf",
            'versao' => 1,
        ]);
        Storage::disk('public')->put($documento->arquivo_path, 'PDF ORIGINAL');
        (new TextoDocumentoService())->extrair($documento); // ja tinha um texto "pronto" antes

        $novoArquivo = UploadedFile::fake()->create('nova-versao.pdf', 10, 'application/pdf');

        $this->postJson("/api/empresa/documentos/{$documento->id}/upload", [
            'arquivo' => $novoArquivo,
        ], $this->h($empresa))->assertOk();

        $this->assertSame(DocumentoTexto::STATUS_PENDENTE, $this->statusDoTexto($documento));
    }

    public function test_salvar_conteudo_html_marca_pendente(): void
    {
        [$empresa] = $this->empresaComUsuario();

        $documento = Documento::forceCreate([
            'empresa_id' => $empresa->id,
            'titulo' => 'Documento editável',
            'status' => Documento::STATUS_RASCUNHO,
            'tipo_arquivo' => 'docx',
            'versao' => 1,
        ]);

        $this->putJson("/api/empresa/documentos/{$documento->id}/conteudo", [
            'conteudo_html' => '<p>Novo conteúdo editado.</p>',
        ], $this->h($empresa))->assertOk();

        $this->assertSame(DocumentoTexto::STATUS_PENDENTE, $this->statusDoTexto($documento));
    }

    public function test_callback_do_onlyoffice_marca_pendente(): void
    {
        [$empresa, $user] = $this->empresaComUsuario();

        $documento = Documento::forceCreate([
            'empresa_id' => $empresa->id,
            'titulo' => 'Documento no OnlyOffice',
            'status' => Documento::STATUS_RASCUNHO,
            'arquivo_path' => "documentos/{$empresa->id}/original.docx",
            'versao' => 1,
        ]);
        Storage::disk('public')->put($documento->arquivo_path, $this->bytesDeDocx('Conteúdo original do contrato.'));
        (new TextoDocumentoService())->extrair($documento);
        $this->assertSame(DocumentoTexto::STATUS_PRONTO, $this->statusDoTexto($documento));

        $servidor = rtrim(config('services.onlyoffice.server_url') ?: 'http://localhost:8080', '/');
        Http::fake([$servidor . '/*' => Http::response('CONTEUDO EDITADO NO ONLYOFFICE', 200)]);

        $token = OnlyOfficeCallbackTokenService::emitirParaDocumento($user, $documento);

        $this->postJson("/api/onlyoffice/callback/{$documento->id}?token={$token}", [
            'status' => 2,
            'url' => $servidor . '/cache/files/doc.docx',
        ])->assertOk()->assertJsonPath('error', 0);

        $this->assertSame(DocumentoTexto::STATUS_PENDENTE, $this->statusDoTexto($documento));
    }
}
