<?php

namespace Tests\Feature\PastasSigilosas;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Pasta;
use App\Models\PastaAcesso;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\PastaAcessoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EscopoSigiloTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private Pasta $aberta;
    private Pasta $sigilosa;
    private Documento $docAberto;
    private Documento $docSigiloso;
    private Documento $docRaiz;

    protected function setUp(): void
    {
        parent::setUp();
        PastaAcessoService::limparCache();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Escopo',
            'cnpj' => '20.000.000/0001-00',
            'email' => 'escopo@exemplo.test',
        ]);

        $this->aberta = Pasta::forceCreate([
            'empresa_id' => $this->empresa->id, 'nome' => 'Aberta', 'sigilosa' => false,
        ]);
        $this->sigilosa = Pasta::forceCreate([
            'empresa_id' => $this->empresa->id, 'nome' => 'Sigilosa', 'sigilosa' => true,
        ]);

        $doc = fn ($titulo, $pastaId) => Documento::forceCreate([
            'empresa_id' => $this->empresa->id,
            'titulo' => $titulo,
            'status' => 'rascunho',
            'pasta_id' => $pastaId,
        ]);

        $this->docAberto = $doc('Doc aberto', $this->aberta->id);
        $this->docSigiloso = $doc('Doc sigiloso', $this->sigilosa->id);
        // Documento na raiz: pasta_id nulo. Um whereNotIn ingenuo o excluiria.
        $this->docRaiz = $doc('Doc na raiz', null);
    }

    /**
     * Nao-owner precisa de grupo com arquivos.visualizar, senao e barrado pela
     * permissao antes de o sigilo de pasta entrar em cena.
     */
    private function usuario(bool $owner = false): User
    {
        $grupoId = null;

        if (!$owner) {
            $grupo = \App\Models\Grupo::forceCreate([
                'nome' => 'Ve documentos ' . uniqid(),
                'empresa_id' => $this->empresa->id,
                'ativo' => true,
            ]);
            $grupo->habilidades()->attach(
                \App\Models\Habilidade::firstOrCreate(['nome' => 'arquivos.visualizar'])->id
            );
            $grupoId = $grupo->id;
        }

        $u = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $u->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => $owner, 'grupo_id' => $grupoId, 'ativo' => true,
        ]);

        return $u;
    }

    private function titulosVisiveis(User $user): array
    {
        Sanctum::actingAs($user);
        PastaAcessoService::limparCache();

        $r = $this->getJson('/api/empresa/documentos', ['X-Empresa-Id' => (string) $this->empresa->id]);
        $r->assertOk();

        $dados = $r->json('data') ?? $r->json('documentos') ?? $r->json();

        return collect(is_array($dados) ? $dados : [])
            ->pluck('titulo')->filter()->values()->all();
    }

    public function test_sem_acesso_nao_ve_documento_da_pasta_sigilosa(): void
    {
        $titulos = $this->titulosVisiveis($this->usuario());

        $this->assertContains('Doc aberto', $titulos);
        $this->assertNotContains('Doc sigiloso', $titulos);
    }

    public function test_documento_na_raiz_continua_visivel(): void
    {
        // pasta_id nulo nao pode ser varrido junto com as pastas bloqueadas.
        $this->assertContains('Doc na raiz', $this->titulosVisiveis($this->usuario()));
    }

    public function test_liberado_ve_o_documento_sigiloso(): void
    {
        $user = $this->usuario();
        PastaAcesso::forceCreate(['pasta_id' => $this->sigilosa->id, 'user_id' => $user->id]);

        $this->assertContains('Doc sigiloso', $this->titulosVisiveis($user));
    }

    public function test_owner_ve_tudo(): void
    {
        $titulos = $this->titulosVisiveis($this->usuario(true));

        $this->assertContains('Doc sigiloso', $titulos);
        $this->assertContains('Doc aberto', $titulos);
    }

    public function test_acesso_direto_por_id_tambem_e_barrado(): void
    {
        Sanctum::actingAs($this->usuario());
        PastaAcessoService::limparCache();

        $this->getJson("/api/empresa/documentos/{$this->docSigiloso->id}",
            ['X-Empresa-Id' => (string) $this->empresa->id])
            ->assertStatus(404);
    }

    public function test_contadores_batem_com_a_listagem(): void
    {
        // E no agregado que o vazamento costuma passar despercebido.
        Sanctum::actingAs($this->usuario());
        PastaAcessoService::limparCache();

        $stats = $this->getJson('/api/empresa/documentos/stats',
            ['X-Empresa-Id' => (string) $this->empresa->id]);
        $stats->assertOk();

        $this->assertSame(2, $stats->json('total'), 'O total nao pode contar o documento sigiloso');
    }

    public function test_pasta_sigilosa_nao_aparece_na_arvore(): void
    {
        Sanctum::actingAs($this->usuario());
        PastaAcessoService::limparCache();

        $r = $this->getJson('/api/empresa/pastas', ['X-Empresa-Id' => (string) $this->empresa->id]);
        $r->assertOk();

        $this->assertStringNotContainsString('Sigilosa', $r->getContent());
        $this->assertStringContainsString('Aberta', $r->getContent());
    }

    public function test_comando_de_console_enxerga_tudo(): void
    {
        // Alertas de vencimento precisam ver documento sigiloso, senao deixam
        // de avisar. O filtro do sigilo e do ENVIO, nao da varredura.
        $this->assertSame(3, Documento::where('empresa_id', $this->empresa->id)->count());
    }
}
