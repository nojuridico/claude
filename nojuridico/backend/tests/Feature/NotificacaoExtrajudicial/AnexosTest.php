<?php

namespace Tests\Feature\NotificacaoExtrajudicial;

use App\Models\Documento;
use App\Models\DocumentoArDigitalEnvio;
use App\Models\Empresa;
use App\Models\NotificacaoExtrajudicial;
use App\Models\NotificacaoExtrajudicialAnexo;
use App\Models\NotificacaoExtrajudicialEvento;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * L4 -- anexos da notificacao extrajudicial.
 *
 * O defeito que estes testes eliminam: a resposta do destinatario -- o e-mail
 * que ele mandou de volta, a carta digitalizada, o comprovante de pagamento --
 * nao tinha onde ser guardada. A prova do cumprimento ficava na caixa de
 * entrada de alguem e sumia junto com a pessoa.
 *
 * Duas invariantes que os testes fixam:
 *  - escopo por empresa: anexo da empresa A e invisivel (404, nao 403) para a
 *    empresa B, mesmo quando ela adivinha o id;
 *  - trilha append-only: o arquivo some do disco, o evento `anexo_removido`
 *    fica -- com o titulo do que foi apagado em `dados_antes`.
 */
class AnexosTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/empresa/notificacoes-extrajudiciais';

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    /**
     * Empresa nova com documento, envio AR, notificacao e um usuario owner
     * (owner passa em todas as habilidades -- o gate por habilidade e coberto
     * pelo PermissoesTest, aqui interessa o comportamento do anexo).
     *
     * @return array{empresa: Empresa, user: User, notificacao: NotificacaoExtrajudicial}
     */
    private function cenario(): array
    {
        $this->seq++;

        $empresa = Empresa::forceCreate([
            'razao_social' => "Empresa Anexos {$this->seq}",
            'cnpj' => sprintf('%02d.888.888/0001-90', $this->seq),
            'email' => "anexos{$this->seq}@exemplo.test",
            'ativo' => true,
        ]);

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);

        $documento = Documento::create([
            'empresa_id' => $empresa->id,
            'titulo' => 'Notificacao extrajudicial',
            'status' => 'em_execucao',
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => "documentos/{$empresa->id}/notificacao.pdf",
        ]);

        $envio = DocumentoArDigitalEnvio::create([
            'documento_id' => $documento->id,
            'empresa_id' => $empresa->id,
            'identificador_cliente' => "envio-anexo-{$this->seq}",
            'assunto' => 'Notificacao extrajudicial',
            'corpo' => 'Segue notificacao.',
            'status' => DocumentoArDigitalEnvio::STATUS_ENVIADO,
            'enviado_em' => now(),
            'destinatarios' => [[
                'nome' => 'Fulano de Tal',
                'email' => 'destinatario@exemplo.test',
                'status' => 'enviado',
            ]],
        ]);

        $notificacao = NotificacaoExtrajudicial::create([
            'empresa_id' => $empresa->id,
            'referencia' => sprintf('NTF-2026-%03d', 500 + $this->seq),
            'ano' => 2026,
            'tipo' => 'AR Digital',
            'documento_id' => $documento->id,
            'ar_digital_envio_id' => $envio->id,
            'destinatario_nome' => 'Fulano de Tal',
            'destinatario_email' => 'destinatario@exemplo.test',
            'prazo_regra' => 'contado_envio',
            'prazo_dias' => 10,
            'status_tecnico' => NotificacaoExtrajudicial::STATUS_TECNICO_ENVIADA,
            'status_tecnico_atualizado_em' => now(),
            'created_by' => $user->id,
        ]);

        return compact('empresa', 'user', 'notificacao');
    }

    /** @return array<string, string> */
    private function cabecalho(Empresa $empresa): array
    {
        return ['X-Empresa-Id' => (string) $empresa->id];
    }

    /** Sobe um anexo e devolve a resposta. */
    private function anexar(array $c, array $campos = [])
    {
        Sanctum::actingAs($c['user']);

        return $this->post(
            self::BASE . "/{$c['notificacao']->id}/anexos",
            array_merge([
                'tipo' => NotificacaoExtrajudicialAnexo::TIPO_EVIDENCIA_CUMPRIMENTO,
                'titulo' => 'Comprovante de pagamento da parcela 1',
                'arquivo' => UploadedFile::fake()->create('comprovante.pdf', 12, 'application/pdf'),
            ], $campos),
            $this->cabecalho($c['empresa'])
        );
    }

    public function test_upload_cria_anexo_da_empresa_com_arquivo_no_disco_e_evento_na_trilha(): void
    {
        $c = $this->cenario();

        $resposta = $this->anexar($c)->assertStatus(201);

        $anexo = NotificacaoExtrajudicialAnexo::firstOrFail();

        $this->assertSame($c['empresa']->id, $anexo->empresa_id);
        $this->assertSame($c['notificacao']->id, $anexo->notificacao_extrajudicial_id);
        $this->assertSame(NotificacaoExtrajudicialAnexo::TIPO_EVIDENCIA_CUMPRIMENTO, $anexo->tipo);
        $this->assertSame('Comprovante de pagamento da parcela 1', $anexo->titulo);
        $this->assertSame('comprovante.pdf', $anexo->nome_original);
        $this->assertSame($c['user']->id, $anexo->uploaded_by_id);
        $this->assertSame($anexo->id, $resposta->json('anexo.id'));

        // O arquivo foi de fato gravado -- a linha so existe depois do `put`
        // conferido, entao linha sem arquivo e um estado que nao pode ocorrer.
        Storage::disk('public')->assertExists($anexo->caminho);
        $this->assertStringContainsString("notif_{$c['notificacao']->id}_", $anexo->caminho);

        $evento = NotificacaoExtrajudicialEvento::where('tipo_evento', 'anexo_adicionado')->firstOrFail();
        $this->assertSame($c['notificacao']->id, $evento->notificacao_extrajudicial_id);
        $this->assertSame($c['empresa']->id, $evento->empresa_id);
        $this->assertSame($c['user']->id, $evento->user_id);
        $this->assertSame($anexo->id, $evento->dados_depois['anexo_id']);
        $this->assertSame('Comprovante de pagamento da parcela 1', $evento->dados_depois['titulo']);
    }

    public function test_anexo_aparece_no_show_da_notificacao(): void
    {
        $c = $this->cenario();
        $this->anexar($c)->assertStatus(201);

        $this->getJson(self::BASE . "/{$c['notificacao']->id}", $this->cabecalho($c['empresa']))
            ->assertOk()
            ->assertJsonPath('anexos.0.tipo', NotificacaoExtrajudicialAnexo::TIPO_EVIDENCIA_CUMPRIMENTO)
            ->assertJsonPath('anexos.0.titulo', 'Comprovante de pagamento da parcela 1');
    }

    public function test_download_devolve_o_arquivo_gravado(): void
    {
        $c = $this->cenario();
        $this->anexar($c)->assertStatus(201);
        $anexo = NotificacaoExtrajudicialAnexo::firstOrFail();

        $this->get(self::BASE . "/{$c['notificacao']->id}/anexos/{$anexo->id}/download", $this->cabecalho($c['empresa']))
            ->assertOk()
            ->assertDownload('comprovante.pdf');
    }

    public function test_empresa_b_nao_alcanca_anexo_da_empresa_a(): void
    {
        $a = $this->cenario();
        $this->anexar($a)->assertStatus(201);
        $anexoA = NotificacaoExtrajudicialAnexo::firstOrFail();

        $b = $this->cenario();
        Sanctum::actingAs($b['user']);

        // Pela notificacao da propria empresa, com o id do anexo alheio.
        $this->getJson(self::BASE . "/{$b['notificacao']->id}/anexos/{$anexoA->id}/download", $this->cabecalho($b['empresa']))
            ->assertStatus(404);
        $this->deleteJson(self::BASE . "/{$b['notificacao']->id}/anexos/{$anexoA->id}", [], $this->cabecalho($b['empresa']))
            ->assertStatus(404);

        // E pela notificacao alheia tambem -- 404, nunca 403: a empresa B nao
        // fica sabendo que o recurso existe.
        $this->getJson(self::BASE . "/{$a['notificacao']->id}/anexos/{$anexoA->id}/download", $this->cabecalho($b['empresa']))
            ->assertStatus(404);
        $this->postJson(self::BASE . "/{$a['notificacao']->id}/anexos", [], $this->cabecalho($b['empresa']))
            ->assertStatus(404);

        // Nada disso encostou no arquivo nem na linha da empresa A.
        Storage::disk('public')->assertExists($anexoA->caminho);
        $this->assertNotNull(NotificacaoExtrajudicialAnexo::find($anexoA->id));
    }

    public function test_remover_apaga_o_arquivo_e_deixa_evento_com_o_titulo_em_dados_antes(): void
    {
        $c = $this->cenario();
        $this->anexar($c)->assertStatus(201);
        $anexo = NotificacaoExtrajudicialAnexo::firstOrFail();
        $caminho = $anexo->caminho;

        $this->deleteJson(self::BASE . "/{$c['notificacao']->id}/anexos/{$anexo->id}", [], $this->cabecalho($c['empresa']))
            ->assertOk();

        $this->assertNull(NotificacaoExtrajudicialAnexo::find($anexo->id));
        Storage::disk('public')->assertMissing($caminho);

        // O arquivo some, a trilha fica: o evento guarda o que foi apagado.
        $evento = NotificacaoExtrajudicialEvento::where('tipo_evento', 'anexo_removido')->firstOrFail();
        $this->assertSame($c['empresa']->id, $evento->empresa_id);
        $this->assertSame($c['user']->id, $evento->user_id);
        $this->assertSame('Comprovante de pagamento da parcela 1', $evento->dados_antes['titulo']);
        $this->assertSame(NotificacaoExtrajudicialAnexo::TIPO_EVIDENCIA_CUMPRIMENTO, $evento->dados_antes['tipo']);
        $this->assertSame($anexo->id, $evento->dados_antes['anexo_id']);

        // E o evento de adicao continua la -- correcao nunca reescreve evento.
        $this->assertSame(1, NotificacaoExtrajudicialEvento::where('tipo_evento', 'anexo_adicionado')->count());
    }

    public function test_tipo_fora_da_lista_e_422_e_nao_grava_nada(): void
    {
        $c = $this->cenario();

        $this->anexar($c, ['tipo' => 'peticao_inicial'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('tipo');

        $this->assertSame(0, NotificacaoExtrajudicialAnexo::count());
        $this->assertSame(0, NotificacaoExtrajudicialEvento::where('tipo_evento', 'anexo_adicionado')->count());
    }

    public function test_extensao_fora_da_lista_titulo_longo_e_arquivo_grande_sao_422(): void
    {
        $c = $this->cenario();

        $this->anexar($c, ['arquivo' => UploadedFile::fake()->create('script.exe', 5, 'application/x-msdownload')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('arquivo');

        $this->anexar($c, ['titulo' => str_repeat('a', 151)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('titulo');

        // 20 MB e o teto (20480 KB); 1 KB acima ja e recusado.
        $this->anexar($c, ['arquivo' => UploadedFile::fake()->create('gigante.pdf', 20481, 'application/pdf')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('arquivo');

        $this->assertSame(0, NotificacaoExtrajudicialAnexo::count());
    }

    /**
     * A porta do anexo passa pelo mesmo porteiro dos documentos.
     *
     * Sem isto dava para encher o disco por aqui: 20 MB por arquivo, sem teto
     * de quantidade e sem passar pelo StorageQuotaService que o upload de
     * documento consulta antes de gravar.
     */
    public function test_empresa_com_quota_estourada_recusa_o_anexo_sem_gravar_nada(): void
    {
        $c = $this->cenario();

        $c['empresa']->update(['limite_armazenamento_gb_customizado' => 1]);
        Documento::create([
            'empresa_id' => $c['empresa']->id,
            'titulo' => 'Documento que ja ocupou o limite',
            'status' => 'em_execucao',
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => "documentos/{$c['empresa']->id}/ocupado.pdf",
            'tamanho_arquivo' => 2 * 1024 * 1024 * 1024,
        ]);

        $this->anexar($c)
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains((string) $m, 'Limite de armazenamento atingido'));

        $this->assertSame(0, NotificacaoExtrajudicialAnexo::count());
        $this->assertSame(0, NotificacaoExtrajudicialEvento::where('tipo_evento', 'anexo_adicionado')->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    /**
     * O caso que motivou a correcao do medidor: o estouro vem dos PROPRIOS
     * anexos.
     *
     * Enquanto `StorageQuotaService` ignorava a tabela de anexos, este porteiro
     * era decorativo -- quem so subia anexo nunca aparecia no medidor, entao
     * passava na checagem para sempre, por mais gigabytes que ja tivesse
     * gravado. So barrava quem tinha estourado por documento, modelo, certidao
     * ou procuracao. Este teste falha se o anexo voltar a ser invisivel.
     */
    public function test_quota_estourada_pelos_proprios_anexos_recusa_o_anexo_seguinte(): void
    {
        $c = $this->cenario();

        $c['empresa']->update(['limite_armazenamento_gb_customizado' => 1]);

        // Nenhum documento, modelo, certidao ou procuracao: o limite foi todo
        // consumido por anexos ja gravados nesta mesma notificacao.
        NotificacaoExtrajudicialAnexo::create([
            'notificacao_extrajudicial_id' => $c['notificacao']->id,
            'empresa_id' => $c['empresa']->id,
            'tipo' => NotificacaoExtrajudicialAnexo::TIPO_EVIDENCIA_CUMPRIMENTO,
            'titulo' => 'Anexos que ja ocuparam o limite',
            'nome_original' => 'lote.pdf',
            'caminho' => "notificacoes-extrajudiciais/{$c['empresa']->id}/lote.pdf",
            'tipo_mime' => 'application/pdf',
            'tamanho' => 2 * 1024 * 1024 * 1024,
        ]);

        $this->anexar($c)
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains((string) $m, 'Limite de armazenamento atingido'));

        $this->assertSame(1, NotificacaoExtrajudicialAnexo::count());
        $this->assertSame(0, NotificacaoExtrajudicialEvento::where('tipo_evento', 'anexo_adicionado')->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    /**
     * Encerrada e encerrada: o fluxo do modulo registra o cumprimento antes de
     * encerrar, nunca depois. Retorno, cumprimento e reenvio ja recusavam;
     * anexar e remover ficaram de fora e passavam por cima do fecho.
     */
    public function test_notificacao_encerrada_recusa_anexar_e_remover(): void
    {
        $c = $this->cenario();

        // Enquanto aberta, os dois funcionam.
        $this->anexar($c)->assertStatus(201);
        $anexo = NotificacaoExtrajudicialAnexo::firstOrFail();

        $c['notificacao']->update([
            'encerrada_em' => now(),
            'encerrada_por_id' => $c['user']->id,
        ]);

        $this->anexar($c, ['titulo' => 'Depois do fecho'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Notificação encerrada, não é possível anexar arquivos.');

        $this->deleteJson(
            self::BASE . "/{$c['notificacao']->id}/anexos/{$anexo->id}",
            [],
            $this->cabecalho($c['empresa'])
        )
            ->assertStatus(422)
            ->assertJsonPath('message', 'Notificação encerrada, não é possível remover anexos.');

        // O que existia continua intacto e nada novo entrou.
        $this->assertSame(1, NotificacaoExtrajudicialAnexo::count());
        Storage::disk('public')->assertExists($anexo->caminho);
        $this->assertSame(0, NotificacaoExtrajudicialEvento::where('tipo_evento', 'anexo_removido')->count());
        $this->assertSame(1, NotificacaoExtrajudicialEvento::where('tipo_evento', 'anexo_adicionado')->count());
    }

    public function test_todos_os_tipos_do_model_sao_aceitos(): void
    {
        $c = $this->cenario();

        foreach (NotificacaoExtrajudicialAnexo::TIPOS as $tipo) {
            $this->anexar($c, ['tipo' => $tipo, 'titulo' => "Anexo {$tipo}"])
                ->assertStatus(201);
        }

        $this->assertSame(
            count(NotificacaoExtrajudicialAnexo::TIPOS),
            NotificacaoExtrajudicialAnexo::where('notificacao_extrajudicial_id', $c['notificacao']->id)->count()
        );
    }

    public function test_extensao_gravada_vem_do_conteudo_e_nao_do_nome_enviado(): void
    {
        $c = $this->cenario();

        // Nome mentiroso: a imagem se diz `.pdf`. O que vale e o MIME real.
        $this->anexar($c, [
            'tipo' => NotificacaoExtrajudicialAnexo::TIPO_FOTO,
            'arquivo' => UploadedFile::fake()->image('disfarce.pdf.png'),
        ])->assertStatus(201);

        $anexo = NotificacaoExtrajudicialAnexo::firstOrFail();
        $this->assertStringEndsWith('.png', $anexo->caminho);
        $this->assertSame('disfarce.pdf.png', $anexo->nome_original);
    }
}
