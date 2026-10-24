<?php

namespace Tests\Feature\Documentos;

use App\Models\Documento;
use App\Models\DocumentoAssinatura;
use App\Models\Empresa;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * S8: um documento com envelope de assinatura ativo nao pode ser excluido —
 * o registro local sumiria enquanto o envelope segue vivo no provedor,
 * deixando signatarios assinando um documento que nao existe mais aqui.
 */
class ExclusaoComEnvelopeAtivoTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;
    private Empresa $empresa;
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seq++;

        $this->empresa = Empresa::forceCreate([
            'razao_social' => "Empresa Exclusao {$this->seq}",
            'cnpj' => sprintf('%02d.111.222/0001-33', $this->seq),
            'email' => "exclusao{$this->seq}@exemplo.test",
        ]);

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);
        Sanctum::actingAs($user);

        $this->headers = ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    private function documento(array $extra = []): Documento
    {
        return Documento::forceCreate(array_merge([
            'empresa_id' => $this->empresa->id,
            'titulo' => 'Contrato para excluir',
            'status' => Documento::STATUS_RASCUNHO,
        ], $extra));
    }

    private function assinatura(Documento $documento, string $provider, string $status): DocumentoAssinatura
    {
        return DocumentoAssinatura::forceCreate([
            'documento_id' => $documento->id,
            'provider' => $provider,
            'provider_envelope_id' => 'env-' . uniqid(),
            'status' => $status,
            'enviado_em' => now(),
        ]);
    }

    /** @return array<string, array{0: string}> */
    public static function providers(): array
    {
        return [
            'clicksign' => [DocumentoAssinatura::PROVIDER_CLICKSIGN],
            'zapsign' => [DocumentoAssinatura::PROVIDER_ZAPSIGN],
            'docusign' => [DocumentoAssinatura::PROVIDER_DOCUSIGN],
        ];
    }

    #[DataProvider('providers')]
    public function test_bloqueia_exclusao_com_envelope_enviado(string $provider): void
    {
        $documento = $this->documento(['status' => Documento::STATUS_ENVIADO_ASSINATURA]);
        $this->assinatura($documento, $provider, DocumentoAssinatura::STATUS_ENVIADO);

        $this->deleteJson("/api/empresa/documentos/{$documento->id}", [], $this->headers)
            ->assertStatus(422)
            ->assertJson([
                'erro' => 'envelope_ativo',
                'mensagem' => 'Cancele o envelope de assinatura antes de excluir o documento.',
            ]);

        $this->assertDatabaseHas('documentos', ['id' => $documento->id]);
    }

    #[DataProvider('providers')]
    public function test_bloqueia_exclusao_com_envelope_pendente(string $provider): void
    {
        // "pendente" (ainda nao confirmado no provedor) tambem conta como
        // envelope ativo: nao houve cancelamento.
        $documento = $this->documento(['status' => Documento::STATUS_ENVIADO_ASSINATURA]);
        $this->assinatura($documento, $provider, DocumentoAssinatura::STATUS_PENDENTE);

        $this->deleteJson("/api/empresa/documentos/{$documento->id}", [], $this->headers)
            ->assertStatus(422)
            ->assertJsonPath('erro', 'envelope_ativo');
    }

    #[DataProvider('providers')]
    public function test_permite_exclusao_com_envelope_cancelado(string $provider): void
    {
        // Envelope cancelado reverte o status do documento (ver
        // cancelarAssinaturaMulti / ClickSignController::cancelarAssinatura),
        // mas cobrimos tambem o caso defensivo de o status nao ter revertido.
        $documento = $this->documento(['status' => Documento::STATUS_ENVIADO_ASSINATURA]);
        $this->assinatura($documento, $provider, DocumentoAssinatura::STATUS_CANCELADO);

        $this->deleteJson("/api/empresa/documentos/{$documento->id}", [], $this->headers)
            ->assertOk();

        $this->assertDatabaseMissing('documentos', ['id' => $documento->id]);
    }

    public function test_permite_exclusao_de_documento_assinado(): void
    {
        // Uma vez concluido, o status vira "assinado" (nao mais
        // enviado_assinatura) — fora do escopo deste bloqueio.
        $documento = $this->documento(['status' => Documento::STATUS_ASSINADO]);
        $this->assinatura($documento, DocumentoAssinatura::PROVIDER_CLICKSIGN, DocumentoAssinatura::STATUS_ASSINADO);

        $this->deleteJson("/api/empresa/documentos/{$documento->id}", [], $this->headers)
            ->assertOk();
    }

    public function test_permite_exclusao_sem_nenhum_envio_para_assinatura(): void
    {
        $documento = $this->documento(['status' => Documento::STATUS_RASCUNHO]);

        $this->deleteJson("/api/empresa/documentos/{$documento->id}", [], $this->headers)
            ->assertOk();
    }
}
