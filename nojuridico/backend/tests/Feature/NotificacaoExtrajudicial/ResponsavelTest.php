<?php

namespace Tests\Feature\NotificacaoExtrajudicial;

use App\Models\Documento;
use App\Models\DocumentoArDigitalEnvio;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Notificacao;
use App\Models\NotificacaoExtrajudicial;
use App\Models\NotificacaoExtrajudicialEvento;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\NotificacaoExtrajudicialAvisoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * L5 -- responsavel definido depois da criacao.
 *
 * O defeito que estes testes eliminam: o responsavel so era escolhido no
 * envio. Quem saia de ferias ou deixava o escritorio levava junto o dono da
 * notificacao -- ela ficava orfa, ninguem era avisado e ninguem sabia de quem
 * era a bola.
 *
 * Duas invariantes ficam fixadas aqui: a trilha guarda o antes E o depois
 * (append-only, sem reescrever o evento anterior) e o aviso vai SO para o
 * novo responsavel -- a equipe inteira nao precisa saber que a bola trocou
 * de mao, e remover o responsavel nao avisa ninguem, porque nao ha novo dono
 * a quem cobrar.
 */
class ResponsavelTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/empresa/notificacoes-extrajudiciais';

    private Empresa $empresa;

    /** Owner: quem atribui (passa em `.gerenciar` sem grupo). */
    private User $dono;

    private User $ana;

    private User $bruno;

    private NotificacaoExtrajudicial $notificacao;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Responsavel',
            'cnpj' => '94.111.111/0001-00',
            'email' => 'responsavel@exemplo.test',
            'ativo' => true,
        ]);

        $this->dono = $this->criarUsuario($this->empresa, owner: true);
        $this->ana = $this->criarUsuario($this->empresa);
        $this->bruno = $this->criarUsuario($this->empresa);

        $this->notificacao = $this->criarNotificacao($this->empresa, $this->dono);
    }

    /**
     * Usuario da empresa. Quem nao e owner entra num grupo com
     * `notificacoes.receber` -- sem isso o crivo do sino descarta o aviso e o
     * teste mediria a permissao, nao a atribuicao.
     */
    private function criarUsuario(Empresa $empresa, bool $owner = false, bool $ativo = true, array $habilidades = []): User
    {
        $this->seq++;

        $grupoId = null;
        if (! $owner) {
            $grupo = Grupo::forceCreate([
                'nome' => "Grupo Responsavel {$this->seq}",
                'empresa_id' => $empresa->id,
                'ativo' => true,
            ]);
            foreach (array_unique(array_merge(['notificacoes.receber'], $habilidades)) as $nome) {
                $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $nome])->id);
            }
            $grupoId = $grupo->id;
        }

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);

        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => $owner,
            'grupo_id' => $grupoId,
            'ativo' => $ativo,
        ]);

        return $user;
    }

    private function criarNotificacao(Empresa $empresa, User $criador): NotificacaoExtrajudicial
    {
        $this->seq++;

        $documento = Documento::create([
            'empresa_id' => $empresa->id,
            'titulo' => 'Notificação extrajudicial',
            'status' => 'em_execucao',
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => "documentos/{$empresa->id}/notificacao.pdf",
        ]);

        $envio = DocumentoArDigitalEnvio::create([
            'documento_id' => $documento->id,
            'empresa_id' => $empresa->id,
            'identificador_cliente' => "envio-responsavel-{$this->seq}",
            'assunto' => 'Notificação extrajudicial',
            'corpo' => 'Segue notificação.',
            'status' => DocumentoArDigitalEnvio::STATUS_ENVIADO,
            'enviado_em' => now(),
            'destinatarios' => [[
                'nome' => 'Fulano de Tal',
                'email' => 'destinatario@exemplo.test',
                'status' => 'entregue',
            ]],
        ]);

        return NotificacaoExtrajudicial::create([
            'empresa_id' => $empresa->id,
            'referencia' => sprintf('NTF-2026-%03d', 700 + $this->seq),
            'ano' => 2026,
            'tipo' => 'AR Digital',
            'documento_id' => $documento->id,
            'ar_digital_envio_id' => $envio->id,
            'destinatario_nome' => 'Fulano de Tal',
            'destinatario_email' => 'destinatario@exemplo.test',
            'providencia_exigida' => 'Pagar a parcela 1.',
            'prazo_regra' => 'contado_envio',
            'prazo_dias' => 10,
            'data_limite' => '2026-09-20',
            'status_tecnico' => NotificacaoExtrajudicial::STATUS_TECNICO_ENVIADA,
            'status_tecnico_atualizado_em' => now(),
            'created_by' => $criador->id,
        ]);
    }

    /** @return array<string, string> */
    private function cabecalho(?Empresa $empresa = null): array
    {
        return ['X-Empresa-Id' => (string) ($empresa ?? $this->empresa)->id];
    }

    private function atribuir(?int $responsavelId, ?User $como = null, ?NotificacaoExtrajudicial $n = null)
    {
        Sanctum::actingAs($como ?? $this->dono);

        $n ??= $this->notificacao;

        return $this->putJson(
            self::BASE . "/{$n->id}/responsavel",
            ['responsavel_id' => $responsavelId],
            $this->cabecalho()
        );
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, NotificacaoExtrajudicialEvento> */
    private function eventos()
    {
        return NotificacaoExtrajudicialEvento::where('tipo_evento', NotificacaoExtrajudicialEvento::EVENTO_RESPONSAVEL_ATRIBUIDO)
            ->orderBy('id')
            ->get();
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, Notificacao> */
    private function avisos()
    {
        return Notificacao::where('notificacao_extrajudicial_id', $this->notificacao->id)->get();
    }

    // ------------------------------------------------------------ atribuicao

    public function test_atribuir_grava_responsavel_evento_e_avisa_so_o_novo(): void
    {
        $this->atribuir($this->ana->id)
            ->assertOk()
            ->assertJsonPath('responsavel.id', $this->ana->id)
            ->assertJsonPath('responsavel.name', $this->ana->name);

        $this->assertSame($this->ana->id, $this->notificacao->fresh()->responsavel_id);

        $evento = $this->eventos()->firstOrFail();
        $this->assertSame($this->empresa->id, $evento->empresa_id);
        $this->assertSame($this->dono->id, $evento->user_id);
        $this->assertNull($evento->dados_antes['responsavel_id']);
        $this->assertSame($this->ana->id, $evento->dados_depois['responsavel_id']);

        // O recado e do novo dono, nao da equipe: uma linha so no sino.
        $avisos = $this->avisos();
        $this->assertCount(1, $avisos);
        $this->assertSame($this->ana->id, $avisos->first()->user_id);
        $this->assertSame(NotificacaoExtrajudicialAvisoService::TIPO_RESPONSAVEL, $avisos->first()->tipo);
        $this->assertStringContainsString($this->notificacao->referencia, $avisos->first()->titulo);
        $this->assertSame("/notificacoes-extrajudiciais/{$this->notificacao->id}", $avisos->first()->deep_link);
    }

    public function test_trocar_responsavel_guarda_o_antes_e_o_depois_e_avisa_so_quem_entrou(): void
    {
        $this->atribuir($this->ana->id)->assertOk();
        $this->atribuir($this->bruno->id)->assertOk();

        $this->assertSame($this->bruno->id, $this->notificacao->fresh()->responsavel_id);

        // Dois eventos: correcao nunca reescreve evento (append-only).
        $eventos = $this->eventos();
        $this->assertCount(2, $eventos);
        $this->assertSame($this->ana->id, $eventos->last()->dados_antes['responsavel_id']);
        $this->assertSame($this->bruno->id, $eventos->last()->dados_depois['responsavel_id']);

        $this->assertEqualsCanonicalizing(
            [$this->ana->id, $this->bruno->id],
            $this->avisos()->pluck('user_id')->all()
        );
    }

    public function test_remover_responsavel_grava_evento_com_depois_nulo_e_nao_avisa_ninguem(): void
    {
        $this->atribuir($this->ana->id)->assertOk();
        $this->avisos()->each->delete();

        $this->atribuir(null)
            ->assertOk()
            ->assertJsonPath('responsavel', null);

        $this->assertNull($this->notificacao->fresh()->responsavel_id);

        $evento = $this->eventos()->last();
        $this->assertSame($this->ana->id, $evento->dados_antes['responsavel_id']);
        $this->assertNull($evento->dados_depois['responsavel_id']);

        // Ninguem novo a quem cobrar a bola: nada no sino.
        $this->assertCount(0, $this->avisos());
    }

    public function test_atribuir_o_mesmo_responsavel_nao_repete_evento_nem_aviso(): void
    {
        $this->atribuir($this->ana->id)->assertOk();

        $this->atribuir($this->ana->id)->assertOk();

        $this->assertCount(1, $this->eventos());
        $this->assertCount(1, $this->avisos());
    }

    // -------------------------------------------------------------- recusas

    public function test_usuario_sem_vinculo_ativo_com_a_empresa_e_422(): void
    {
        $deOutraEmpresa = User::factory()->create(['tipo' => 'empresa']);
        $desligado = $this->criarUsuario($this->empresa, ativo: false);

        foreach ([$deOutraEmpresa, $desligado] as $candidato) {
            $this->atribuir($candidato->id)
                ->assertStatus(422)
                ->assertJsonValidationErrors('responsavel_id');
        }

        $this->assertNull($this->notificacao->fresh()->responsavel_id);
        $this->assertCount(0, $this->eventos());
        $this->assertCount(0, $this->avisos());
    }

    public function test_sem_a_habilidade_gerenciar_e_403(): void
    {
        // `.editar` nao serve de atalho: quem registra retorno nao redistribui
        // o caso.
        $grupo = Grupo::forceCreate([
            'nome' => 'Grupo somente editar',
            'empresa_id' => $this->empresa->id,
            'ativo' => true,
        ]);
        $grupo->habilidades()->attach(
            Habilidade::firstOrCreate(['nome' => 'notificacoes_extrajudiciais.editar'])->id
        );

        $editor = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $editor->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => false,
            'grupo_id' => $grupo->id,
            'ativo' => true,
        ]);

        $this->atribuir($this->ana->id, como: $editor)
            ->assertStatus(403)
            ->assertJsonPath('codigo', 'sem_permissao')
            ->assertJsonPath('habilidade', 'notificacoes_extrajudiciais.gerenciar');

        $this->assertNull($this->notificacao->fresh()->responsavel_id);
    }

    public function test_notificacao_encerrada_recusa_a_troca(): void
    {
        $this->notificacao->update([
            'encerrada_em' => now(),
            'encerrada_por_id' => $this->dono->id,
        ]);

        $this->atribuir($this->ana->id)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Notificação encerrada, não é possível trocar o responsável.');

        $this->assertNull($this->notificacao->fresh()->responsavel_id);
        $this->assertCount(0, $this->eventos());
    }

    public function test_empresa_b_nao_alcanca_a_notificacao_da_empresa_a(): void
    {
        $outra = Empresa::forceCreate([
            'razao_social' => 'Empresa B',
            'cnpj' => '95.222.222/0001-00',
            'email' => 'b@exemplo.test',
            'ativo' => true,
        ]);
        $donoB = $this->criarUsuario($outra, owner: true);

        Sanctum::actingAs($donoB);

        $this->putJson(
            self::BASE . "/{$this->notificacao->id}/responsavel",
            ['responsavel_id' => $this->ana->id],
            $this->cabecalho($outra)
        )->assertStatus(404);

        $this->assertNull($this->notificacao->fresh()->responsavel_id);
    }

    // ------------------------------------------- seletor (GET responsaveis)

    /** @return array<int, int> */
    private function idsDosResponsaveis(User $como, ?Empresa $empresa = null): array
    {
        Sanctum::actingAs($como);

        $resposta = $this->getJson(self::BASE . '/responsaveis', $this->cabecalho($empresa))->assertOk();

        return array_column($resposta->json(), 'user_id');
    }

    /**
     * O defeito que este teste elimina: o seletor lia `GET empresa/usuarios`,
     * que exige `usuarios.visualizar`. Quem tinha `.gerenciar` e nao tinha a
     * permissao do modulo de usuarios via a lista VAZIA -- conseguia remover o
     * responsavel e nao conseguia atribuir. A permissao de um modulo governava
     * outro.
     */
    public function test_quem_gerencia_notificacoes_ve_a_lista_sem_a_permissao_de_usuarios(): void
    {
        $gestor = $this->criarUsuario($this->empresa, habilidades: [
            'notificacoes_extrajudiciais.visualizar',
            'notificacoes_extrajudiciais.gerenciar',
        ]);

        // Sem `usuarios.visualizar` em lugar nenhum -- e ainda assim a lista vem.
        $this->assertContains($gestor->id, $this->idsDosResponsaveis($gestor));
    }

    public function test_lista_quem_cuida_do_modulo_e_ignora_quem_so_visualiza(): void
    {
        $editor = $this->criarUsuario($this->empresa, habilidades: ['notificacoes_extrajudiciais.editar']);
        $gestor = $this->criarUsuario($this->empresa, habilidades: ['notificacoes_extrajudiciais.gerenciar']);
        $espectador = $this->criarUsuario($this->empresa, habilidades: ['notificacoes_extrajudiciais.visualizar']);

        $ids = $this->idsDosResponsaveis($this->dono);

        // Owner entra por cima da habilidade; `ana` e `bruno` so recebem avisos.
        $this->assertEqualsCanonicalizing([$this->dono->id, $editor->id, $gestor->id], $ids);
        $this->assertNotContains($espectador->id, $ids);
        $this->assertNotContains($this->ana->id, $ids);
    }

    public function test_fora_da_lista_quem_perdeu_o_vinculo_e_quem_e_de_outra_empresa(): void
    {
        $desligado = $this->criarUsuario($this->empresa, ativo: false, habilidades: ['notificacoes_extrajudiciais.editar']);

        $outra = Empresa::forceCreate([
            'razao_social' => 'Empresa Seletor B',
            'cnpj' => '96.333.333/0001-00',
            'email' => 'seletor-b@exemplo.test',
            'ativo' => true,
        ]);
        $donoB = $this->criarUsuario($outra, owner: true);

        $ids = $this->idsDosResponsaveis($this->dono);

        $this->assertNotContains($desligado->id, $ids);
        $this->assertNotContains($donoB->id, $ids);

        // E a lista da empresa B nao mistura o pessoal da empresa A.
        $this->assertSame([$donoB->id], $this->idsDosResponsaveis($donoB, $outra));
    }

    public function test_a_lista_vem_ordenada_por_nome_com_nome_e_email(): void
    {
        $zelia = $this->criarUsuario($this->empresa, habilidades: ['notificacoes_extrajudiciais.editar']);
        $zelia->update(['name' => 'Zélia Nunes']);
        $alberto = $this->criarUsuario($this->empresa, habilidades: ['notificacoes_extrajudiciais.editar']);
        $alberto->update(['name' => 'alberto martins']);
        $this->dono->update(['name' => 'Marcos Dono']);

        Sanctum::actingAs($this->dono);
        $resposta = $this->getJson(self::BASE . '/responsaveis', $this->cabecalho())->assertOk();

        $this->assertSame(
            ['alberto martins', 'Marcos Dono', 'Zélia Nunes'],
            array_column($resposta->json(), 'nome')
        );
        $this->assertSame($alberto->email, $resposta->json('0.email'));
    }

    public function test_sem_a_habilidade_visualizar_o_seletor_e_403(): void
    {
        $estranho = $this->criarUsuario($this->empresa);

        Sanctum::actingAs($estranho);

        $this->getJson(self::BASE . '/responsaveis', $this->cabecalho())
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'notificacoes_extrajudiciais.visualizar');
    }
}
