<?php

namespace Tests\Feature\NotificacaoExtrajudicial;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\NotificacaoExtrajudicial;
use App\Models\Tag;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Ajustes 09/26 (prioridade especial -- tags): o Controle de notificacoes
 * extrajudiciais monta a lista inteira numa Collection e so pagina DEPOIS
 * (NotificacaoExtrajudicialController::linhasDoControle) -- por isso o
 * filtro `tag_ids` precisa estar no `whereHas` da query, ANTES do `->get()`,
 * e nao virar mais um `->filter()` sobre a colecao ja carregada. Este teste
 * prova que o `total` bate com o numero de notificacoes DA TAG, nao com o
 * total da empresa.
 */
class TagsFilterTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $owner;
    private array $headers;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Notificacoes Tags',
            'cnpj' => '55.555.555/0001-55',
            'email' => 'notiftags@exemplo.test',
            'ativo' => true,
        ]);

        $this->owner = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->owner->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);

        $this->headers = ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    private function criarNotificacao(): NotificacaoExtrajudicial
    {
        $this->seq++;

        $documento = Documento::create([
            'empresa_id' => $this->empresa->id,
            'titulo' => "Notificacao base {$this->seq}",
            'status' => 'em_execucao',
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => "documentos/{$this->empresa->id}/notificacao-{$this->seq}.pdf",
        ]);

        return NotificacaoExtrajudicial::create([
            'empresa_id' => $this->empresa->id,
            'referencia' => sprintf('NTF-2026-%04d', $this->seq),
            'ano' => 2026,
            'tipo' => 'AR Digital',
            'documento_id' => $documento->id,
            'destinatario_nome' => "Fulano {$this->seq}",
            'destinatario_email' => "fulano{$this->seq}@exemplo.test",
            'prazo_regra' => 'contado_envio',
            'prazo_dias' => 10,
            'status_tecnico' => NotificacaoExtrajudicial::STATUS_TECNICO_GERADA,
            'status_tecnico_atualizado_em' => now(),
        ]);
    }

    public function test_filtra_notificacoes_por_tag_no_banco(): void
    {
        $urgente = Tag::forceCreate(['empresa_id' => $this->empresa->id, 'nome' => 'Urgente', 'cor' => '#000000']);

        $notificacaoComTag = $this->criarNotificacao();
        $notificacaoComTag->tags()->attach($urgente->id);

        $this->criarNotificacao(); // sem tag
        $this->criarNotificacao(); // sem tag

        Sanctum::actingAs($this->owner);

        $response = $this->getJson('/api/empresa/notificacoes-extrajudiciais?' . http_build_query([
            'tag_ids' => [$urgente->id],
        ]), $this->headers);

        $response->assertOk();
        $json = $response->json();

        // 3 notificacoes existem na empresa -- o total tem que refletir SO
        // a tagueada, provando que o filtro rodou no SQL (whereHas) e nao
        // sobre a colecao inteira ja carregada e paginada depois.
        $this->assertSame(1, $json['total']);
        $this->assertCount(1, $json['notificacoes']);
        $this->assertSame($notificacaoComTag->id, $json['notificacoes'][0]['id']);
        $this->assertSame('Urgente', $json['notificacoes'][0]['tags'][0]['nome']);
    }

    public function test_sem_filtro_de_tag_retorna_todas_com_suas_tags_vazias(): void
    {
        $this->criarNotificacao();

        Sanctum::actingAs($this->owner);

        $response = $this->getJson('/api/empresa/notificacoes-extrajudiciais', $this->headers);

        $response->assertOk();
        $this->assertSame(1, $response->json('total'));
        $this->assertSame([], $response->json('notificacoes.0.tags'));
    }
}
