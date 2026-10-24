<?php

namespace Tests\Feature\Permissoes;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * O callback do OnlyOffice e publico e, ate aqui, nao autenticava nada: bastava
 * um POST com {"status":2,"url":"..."} para o servidor BAIXAR aquela URL e
 * SOBRESCREVER o documento. Sobrescrita de arquivo sem autenticacao, mais SSRF
 * na busca da URL.
 */
class OnlyOfficeCallbackTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function documento(): array
    {
        $this->seq++;
        $empresa = Empresa::forceCreate([
            'razao_social' => "Empresa {$this->seq}",
            'cnpj' => sprintf('%02d.777.888/0001-99', $this->seq),
            'email' => "oo{$this->seq}@exemplo.test",
        ]);

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);

        $doc = Documento::forceCreate([
            'empresa_id' => $empresa->id,
            'titulo' => "Doc {$this->seq}",
            'status' => 'rascunho',
            'arquivo_path' => "documentos/{$empresa->id}/original.docx",
        ]);

        Storage::disk('public')->put($doc->arquivo_path, 'CONTEUDO ORIGINAL');

        return [$user, $empresa, $doc];
    }

    public function test_callback_sem_token_nao_sobrescreve(): void
    {
        [, , $doc] = $this->documento();
        Http::fake();

        $this->postJson("/api/onlyoffice/callback/{$doc->id}", [
            'status' => 2,
            'url' => 'https://servidor-do-atacante.invalid/malicioso.docx',
        ])->assertStatus(403);

        Http::assertNothingSent();
        $this->assertSame('CONTEUDO ORIGINAL', Storage::disk('public')->get($doc->fresh()->arquivo_path));
    }

    public function test_callback_com_token_invalido_nao_sobrescreve(): void
    {
        [, , $doc] = $this->documento();
        Http::fake();

        $this->postJson("/api/onlyoffice/callback/{$doc->id}?token=nao-existe", [
            'status' => 2,
            'url' => 'https://servidor-do-atacante.invalid/malicioso.docx',
        ])->assertStatus(403);

        Http::assertNothingSent();
        $this->assertSame('CONTEUDO ORIGINAL', Storage::disk('public')->get($doc->fresh()->arquivo_path));
    }

    public function test_token_de_um_documento_nao_serve_para_outro(): void
    {
        [$user, , $doc] = $this->documento();
        [, , $outro] = $this->documento();
        Http::fake();

        $token = \App\Services\OnlyOfficeCallbackTokenService::emitirParaDocumento($user, $doc);

        $this->postJson("/api/onlyoffice/callback/{$outro->id}?token={$token}", [
            'status' => 2,
            'url' => 'https://servidor-do-atacante.invalid/malicioso.docx',
        ])->assertStatus(403);

        Http::assertNothingSent();
    }

    public function test_url_de_download_fora_do_servidor_onlyoffice_e_recusada(): void
    {
        [$user, , $doc] = $this->documento();
        Http::fake();

        $token = \App\Services\OnlyOfficeCallbackTokenService::emitirParaDocumento($user, $doc);

        $this->postJson("/api/onlyoffice/callback/{$doc->id}?token={$token}", [
            'status' => 2,
            'url' => 'https://servidor-do-atacante.invalid/malicioso.docx',
        ])->assertOk();

        // Nao pode nem tentar buscar a URL: e o vetor de SSRF.
        Http::assertNothingSent();
        $this->assertSame('CONTEUDO ORIGINAL', Storage::disk('public')->get($doc->fresh()->arquivo_path));
    }

    public function test_callback_legitimo_salva_o_documento(): void
    {
        [$user, , $doc] = $this->documento();
        $servidor = rtrim(config('services.onlyoffice.server_url') ?: 'http://localhost:8080', '/');

        Http::fake([$servidor . '/*' => Http::response('CONTEUDO NOVO', 200)]);

        $token = \App\Services\OnlyOfficeCallbackTokenService::emitirParaDocumento($user, $doc);

        $this->postJson("/api/onlyoffice/callback/{$doc->id}?token={$token}", [
            'status' => 2,
            'url' => $servidor . '/cache/files/doc.docx',
        ])->assertOk()->assertJsonPath('error', 0);

        $this->assertSame('CONTEUDO NOVO', Storage::disk('public')->get($doc->fresh()->arquivo_path));
    }

    public function test_config_recusa_documento_de_outra_empresa(): void
    {
        [$user, $empresa, ] = $this->documento();
        [, , $docAlheio] = $this->documento();
        Sanctum::actingAs($user);

        $this->getJson("/api/empresa/documentos/{$docAlheio->id}/onlyoffice-config",
            ['X-Empresa-Id' => (string) $empresa->id])
            ->assertStatus(403);
    }

    public function test_falha_ao_gravar_nao_atualiza_o_banco_nem_apaga_o_original(): void
    {
        [$user, , $doc] = $this->documento();
        $original = $doc->arquivo_path;
        $servidor = rtrim(config('services.onlyoffice.server_url') ?: 'http://localhost:8080', '/');

        Http::fake([$servidor . '/*' => Http::response('CONTEUDO NOVO', 200)]);

        // Simula disco que recusa a escrita (na pratica: diretorio sem
        // permissao para o www-data, disco cheio).
        Storage::shouldReceive('disk')->with('public')->andReturn(
            \Mockery::mock()->shouldReceive('put')->andReturn(false)->getMock()
        );

        $token = \App\Services\OnlyOfficeCallbackTokenService::emitirParaDocumento($user, $doc);

        $this->postJson("/api/onlyoffice/callback/{$doc->id}?token={$token}", [
            'status' => 2,
            'url' => $servidor . '/cache/files/doc.docx',
        ])->assertOk()->assertJsonPath('error', 1);

        $this->assertSame(
            $original,
            $doc->fresh()->arquivo_path,
            'O banco nao pode passar a apontar para um arquivo que nao foi gravado'
        );
    }
}
