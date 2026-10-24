<?php

namespace Tests\Feature\Societario;

use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Parte;
use App\Models\Societario\AtoDocumento;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ObrigacaoChecklistItem;
use App\Models\Societario\ObrigacaoDocumento;
use App\Models\Societario\ObrigacaoEvento;
use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\User;
use App\Models\UserEmpresa;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tarefa 2 da fatia B: a obrigacao societaria -- CRUD, checklist, status,
 * conclusao (com e sem ato), cancelamento, responsavel e documentos vinculados.
 *
 * Cobre os criterios 6 (template de checklist por tipo; `personalizada` sem
 * itens), 7 (conclusao barrada por checklist pendente, `forcar` com motivo,
 * ato de outra sociedade), 8 (obrigacao encerrada nao recebe PUT -- exceto o
 * responsavel --, cancelamento com motivo, evento em toda acao), 9
 * (criticidade derivada nos quatro niveis e `nenhuma` na concluida, mais a
 * guarda da projecao parcial) e 10 (calendario agrupado por dia), alem dos
 * gates `societario.visualizar`/`societario.editar`, do 404 de id alheio e do
 * XOR das FKs do vinculo de documento.
 */
class ObrigacaoTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/empresa/societario';

    private int $seq = 0;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ------------------------------------------------------------- cenarios

    private function criarEmpresa(?string $nome = null): Empresa
    {
        $this->seq++;
        $nome ??= "Empresa {$this->seq}";

        return Empresa::forceCreate([
            'razao_social' => $nome,
            'cnpj' => sprintf('%02d.345.678/0001-90', $this->seq),
            'email' => "empresa{$this->seq}@exemplo.test",
        ]);
    }

    /** Usuario nao-owner com exatamente as habilidades pedidas. */
    private function usuarioCom(Empresa $empresa, array $habilidades): User
    {
        $this->seq++;
        $grupo = Grupo::forceCreate([
            'nome' => "Grupo {$this->seq}",
            'empresa_id' => $empresa->id,
            'ativo' => true,
        ]);

        foreach ($habilidades as $nome) {
            $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $nome])->id);
        }

        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => false,
            'grupo_id' => $grupo->id,
            'ativo' => true,
        ]);

        return $user;
    }

    /** O ator padrao dos testes: ve e edita o societario. */
    private function editor(Empresa $empresa): User
    {
        $user = $this->usuarioCom($empresa, ['societario.visualizar', 'societario.editar']);
        Sanctum::actingAs($user);

        return $user;
    }

    /** Owner da empresa (ve tudo sem passar por grupo/habilidade). */
    private function comoOwner(Empresa $empresa): User
    {
        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);

        Sanctum::actingAs($user);

        return $user;
    }

    private function cabecalho(Empresa $empresa): array
    {
        return ['X-Empresa-Id' => (string) $empresa->id];
    }

    private function criarSociedade(Empresa $empresa, string $nome = 'Alfa Ltda'): Sociedade
    {
        $this->seq++;
        $parte = Parte::forceCreate([
            'empresa_id' => $empresa->id,
            'tipo' => 'pj',
            'documento' => sprintf('112223330001%02d', $this->seq),
            'razao_social' => $nome,
        ]);

        return Sociedade::create([
            'empresa_id' => $empresa->id,
            'parte_id' => $parte->id,
            'tipo_societario' => Sociedade::TIPO_LTDA,
            'capital_social' => 100000.00,
            'capital_integralizado' => 100000.00,
        ]);
    }

    private function criarObrigacao(Sociedade $s, array $extra = []): ObrigacaoSocietaria
    {
        return ObrigacaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'tipo' => ObrigacaoSocietaria::TIPO_ASSEMBLEIA,
            'titulo' => 'Assembleia geral',
            'data_limite' => '2027-04-30',
            ...$extra,
        ]);
    }

    private function criarItem(ObrigacaoSocietaria $o, string $descricao, int $ordem = 1, bool $concluido = false): ObrigacaoChecklistItem
    {
        return ObrigacaoChecklistItem::create([
            'empresa_id' => $o->empresa_id,
            'obrigacao_id' => $o->id,
            'ordem' => $ordem,
            'descricao' => $descricao,
            'concluido' => $concluido,
        ]);
    }

    private function criarAto(Sociedade $s): AtoSocietario
    {
        return AtoSocietario::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'tipo_ato' => AtoSocietario::TIPO_ALTERACAO_CONTRATUAL,
            'titulo' => 'Alteracao contratual',
        ]);
    }

    private function criarDocumento(Empresa $empresa): Documento
    {
        $this->seq++;

        return Documento::create([
            'empresa_id' => $empresa->id,
            'titulo' => "Ata registrada {$this->seq}",
            'status' => 'em_execucao',
            'tipo_arquivo' => 'pdf',
            'arquivo_path' => "documentos/{$empresa->id}/ata{$this->seq}.pdf",
        ]);
    }

    private function criarAtoDocumento(AtoSocietario $ato): AtoDocumento
    {
        return AtoDocumento::create([
            'empresa_id' => $ato->empresa_id,
            'ato_id' => $ato->id,
            'papel' => AtoDocumento::PAPEL_REGISTRADO,
            'arquivo' => "societario/{$ato->sociedade_id}/{$ato->id}/registrado_v1.pdf",
            'nome_original' => 'registrado.pdf',
            'mime' => 'application/pdf',
            'tamanho' => 10,
            'versao' => 1,
        ]);
    }

    // ---------------------------------------------------------------- gates

    public function test_listar_obrigacoes_sem_visualizar_recebe_403(): void
    {
        $empresa = $this->criarEmpresa();
        Sanctum::actingAs($this->usuarioCom($empresa, ['partes.visualizar']));

        $this->getJson(self::BASE.'/obrigacoes', $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.visualizar');
    }

    public function test_criar_obrigacao_sem_editar_recebe_403(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar']));

        $this->postJson(self::BASE."/sociedades/{$alfa->id}/obrigacoes", [
            'tipo' => ObrigacaoSocietaria::TIPO_ASSEMBLEIA,
            'titulo' => 'Assembleia',
            'data_limite' => '2027-04-30',
        ], $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.editar');
    }

    /** As acoes de escrita do checklist e dos documentos usam o mesmo gate. */
    public function test_checklist_e_documentos_exigem_editar(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar']));

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/checklist", [
            'descricao' => 'Passo novo',
        ], $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.editar');

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/documentos", [
            'documento_id' => 1,
        ], $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.editar');
    }

    public function test_obrigacao_de_outra_empresa_devolve_404(): void
    {
        $minha = $this->criarEmpresa();
        $outra = $this->criarEmpresa();
        $alheia = $this->criarObrigacao($this->criarSociedade($outra));

        $this->editor($minha);

        $this->getJson(self::BASE."/obrigacoes/{$alheia->id}", $this->cabecalho($minha))
            ->assertStatus(404);

        $this->putJson(self::BASE."/obrigacoes/{$alheia->id}", ['titulo' => 'Invadida'], $this->cabecalho($minha))
            ->assertStatus(404);

        $this->postJson(self::BASE."/obrigacoes/{$alheia->id}/concluir", [], $this->cabecalho($minha))
            ->assertStatus(404);

        $this->assertSame('Assembleia geral', $alheia->refresh()->titulo);
    }

    public function test_sociedade_de_outra_empresa_devolve_404_ao_criar(): void
    {
        $minha = $this->criarEmpresa();
        $outra = $this->criarEmpresa();
        $alheia = $this->criarSociedade($outra);

        $this->editor($minha);

        $this->postJson(self::BASE."/sociedades/{$alheia->id}/obrigacoes", [
            'tipo' => ObrigacaoSocietaria::TIPO_ASSEMBLEIA,
            'titulo' => 'Assembleia',
            'data_limite' => '2027-04-30',
        ], $this->cabecalho($minha))->assertStatus(404);

        $this->assertDatabaseCount('obrigacoes_societarias', 0);
    }

    /** `whereNumber` faz o id nao numerico nem chegar ao controller. */
    public function test_id_nao_numerico_devolve_404(): void
    {
        $empresa = $this->criarEmpresa();
        $this->editor($empresa);

        $this->getJson(self::BASE.'/obrigacoes/abc', $this->cabecalho($empresa))
            ->assertStatus(404);
    }

    // ------------------------------------------------- criterio 6: checklist

    public function test_criar_obrigacao_aplica_o_template_do_tipo_na_ordem(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $this->editor($empresa);

        $resposta = $this->postJson(self::BASE."/sociedades/{$alfa->id}/obrigacoes", [
            'tipo' => ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS,
            'titulo' => 'Aprovacao de Contas 2026',
            'data_limite' => '2027-04-30',
        ], $this->cabecalho($empresa))->assertStatus(201);

        $template = config('societario.checklists.aprovacao_contas');
        $this->assertCount(8, $template);

        $obrigacao = ObrigacaoSocietaria::firstOrFail();
        $itens = $obrigacao->checklist()->get();

        $this->assertSame($template, $itens->pluck('descricao')->all());
        $this->assertSame(range(1, count($template)), $itens->pluck('ordem')->all());
        $this->assertTrue($itens->every(fn ($i) => $i->concluido === false));
        $this->assertTrue($itens->every(fn ($i) => (int) $i->empresa_id === $empresa->id));

        $resposta->assertJsonPath('obrigacao.checklist.total', 8);
        $resposta->assertJsonPath('obrigacao.checklist.concluidos', 0);
        $resposta->assertJsonPath('obrigacao.origem', ObrigacaoSocietaria::ORIGEM_MANUAL);
        $resposta->assertJsonPath('obrigacao.status', ObrigacaoSocietaria::STATUS_PENDENTE);

        // Criterio 8: toda acao grava evento com o usuario.
        $evento = $obrigacao->eventos()->firstOrFail();
        $this->assertSame(ObrigacaoEvento::EVENTO_CRIADA, $evento->tipo_evento);
        $this->assertNotNull($evento->user_id);
    }

    public function test_obrigacao_personalizada_nasce_sem_checklist(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $this->editor($empresa);

        $this->postJson(self::BASE."/sociedades/{$alfa->id}/obrigacoes", [
            'tipo' => ObrigacaoSocietaria::TIPO_PERSONALIZADA,
            'titulo' => 'Levantar certidoes',
            'data_limite' => '2027-01-31',
        ], $this->cabecalho($empresa))
            ->assertStatus(201)
            ->assertJsonPath('obrigacao.checklist.total', 0);

        $this->assertDatabaseCount('obrigacao_checklist_itens', 0);
    }

    public function test_checklist_do_payload_substitui_o_template(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $this->editor($empresa);

        $this->postJson(self::BASE."/sociedades/{$alfa->id}/obrigacoes", [
            'tipo' => ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS,
            'titulo' => 'Aprovacao de Contas 2026',
            'data_limite' => '2027-04-30',
            'checklist' => ['Passo A', 'Passo B'],
        ], $this->cabecalho($empresa))->assertStatus(201);

        $itens = ObrigacaoSocietaria::firstOrFail()->checklist()->get();

        $this->assertSame(['Passo A', 'Passo B'], $itens->pluck('descricao')->all());
        $this->assertSame([1, 2], $itens->pluck('ordem')->all());
    }

    /** O motor da T3 entra pela mesma porta, so mudando `origem`. */
    public function test_service_cria_com_origem_regra_e_aplica_o_template(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $usuario = $this->usuarioCom($empresa, ['societario.editar']);

        $obrigacao = \App\Services\Societario\ObrigacaoService::criar($alfa, [
            'tipo' => ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS,
            'titulo' => 'Aprovacao de Contas 2026',
            'data_limite' => '2027-04-30',
            'competencia' => '2026',
        ], $usuario, ObrigacaoSocietaria::ORIGEM_REGRA);

        $this->assertSame(ObrigacaoSocietaria::ORIGEM_REGRA, $obrigacao->origem);
        $this->assertSame('2026', $obrigacao->competencia);
        $this->assertSame($empresa->id, (int) $obrigacao->empresa_id);
        $this->assertCount(8, $obrigacao->checklist()->get());
    }

    public function test_checklist_add_edit_toggle_reordenar_e_remover(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $usuario = $this->editor($empresa);

        $primeiro = $this->criarItem($obrigacao, 'Primeiro', 1);
        $segundo = $this->criarItem($obrigacao, 'Segundo', 2);

        // Add: entra no fim da fila sem `ordem` no corpo.
        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/checklist", [
            'descricao' => 'Terceiro',
        ], $this->cabecalho($empresa))
            ->assertStatus(201)
            ->assertJsonPath('obrigacao.checklist.total', 3);

        $terceiro = ObrigacaoChecklistItem::where('descricao', 'Terceiro')->firstOrFail();
        $this->assertSame(3, $terceiro->ordem);

        // Edit.
        $this->putJson(self::BASE."/obrigacoes/{$obrigacao->id}/checklist/{$segundo->id}", [
            'descricao' => 'Segundo revisado',
        ], $this->cabecalho($empresa))->assertStatus(200);
        $this->assertSame('Segundo revisado', $segundo->refresh()->descricao);

        // Toggle: marca com autor e data, e desmarca limpando os dois.
        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/checklist/{$primeiro->id}/toggle", [], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('obrigacao.checklist.concluidos', 1);

        $primeiro->refresh();
        $this->assertTrue($primeiro->concluido);
        $this->assertSame($usuario->id, (int) $primeiro->concluido_por);
        $this->assertNotNull($primeiro->concluido_em);

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/checklist/{$primeiro->id}/toggle", [], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('obrigacao.checklist.concluidos', 0);

        $primeiro->refresh();
        $this->assertFalse($primeiro->concluido);
        $this->assertNull($primeiro->concluido_por);
        $this->assertNull($primeiro->concluido_em);

        $tipos = $obrigacao->eventos()->pluck('tipo_evento')->all();
        $this->assertContains(ObrigacaoEvento::EVENTO_CHECKLIST_ITEM_CONCLUIDO, $tipos);
        $this->assertContains(ObrigacaoEvento::EVENTO_CHECKLIST_ITEM_REABERTO, $tipos);

        // Reordenar por array de ids.
        $this->putJson(self::BASE."/obrigacoes/{$obrigacao->id}/checklist/ordem", [
            'itens' => [$terceiro->id, $primeiro->id, $segundo->id],
        ], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('itens.0.id', $terceiro->id)
            ->assertJsonPath('itens.1.id', $primeiro->id)
            ->assertJsonPath('itens.2.id', $segundo->id);

        $this->assertSame(1, $terceiro->refresh()->ordem);
        $this->assertSame(3, $segundo->refresh()->ordem);

        // Remover.
        $this->deleteJson(self::BASE."/obrigacoes/{$obrigacao->id}/checklist/{$segundo->id}", [], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('obrigacao.checklist.total', 2);

        $this->assertDatabaseMissing('obrigacao_checklist_itens', ['id' => $segundo->id]);
    }

    public function test_reordenar_com_item_de_outra_obrigacao_devolve_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $outra = $this->criarObrigacao($alfa, ['tipo' => ObrigacaoSocietaria::TIPO_ARQUIVAMENTO_ATO]);
        $this->editor($empresa);

        $meu = $this->criarItem($obrigacao, 'Meu', 1);
        $alheio = $this->criarItem($outra, 'Alheio', 1);

        $this->putJson(self::BASE."/obrigacoes/{$obrigacao->id}/checklist/ordem", [
            'itens' => [$alheio->id, $meu->id],
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'itens_invalidos');

        $this->assertSame(1, $meu->refresh()->ordem);
    }

    public function test_item_de_outra_obrigacao_devolve_404(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $outra = $this->criarObrigacao($alfa, ['tipo' => ObrigacaoSocietaria::TIPO_ARQUIVAMENTO_ATO]);
        $this->editor($empresa);

        $alheio = $this->criarItem($outra, 'Alheio', 1);

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/checklist/{$alheio->id}/toggle", [], $this->cabecalho($empresa))
            ->assertStatus(404);
    }

    public function test_checklist_nao_muda_em_obrigacao_encerrada(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa, ['status' => ObrigacaoSocietaria::STATUS_CONCLUIDA]);
        $item = $this->criarItem($obrigacao, 'Passo', 1);
        $this->editor($empresa);

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/checklist", [
            'descricao' => 'Novo',
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'obrigacao_encerrada');

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/checklist/{$item->id}/toggle", [], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'obrigacao_encerrada');

        $this->deleteJson(self::BASE."/obrigacoes/{$obrigacao->id}/checklist/{$item->id}", [], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'obrigacao_encerrada');

        $this->assertDatabaseCount('obrigacao_checklist_itens', 1);
    }

    // ------------------------------------------------- criterio 7: conclusao

    public function test_concluir_com_item_pendente_devolve_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $this->criarItem($obrigacao, 'Passo pendente', 1);
        $this->editor($empresa);

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/concluir", [], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'checklist_pendente');

        $this->assertSame(ObrigacaoSocietaria::STATUS_PENDENTE, $obrigacao->refresh()->status);
    }

    public function test_concluir_com_checklist_completo_conclui(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $this->criarItem($obrigacao, 'Passo', 1, true);
        $usuario = $this->editor($empresa);

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/concluir", [], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('obrigacao.status', ObrigacaoSocietaria::STATUS_CONCLUIDA)
            ->assertJsonPath('obrigacao.criticidade', ObrigacaoSocietaria::CRITICIDADE_NENHUMA);

        $obrigacao->refresh();
        $this->assertNotNull($obrigacao->concluida_em);
        $this->assertSame($usuario->id, (int) $obrigacao->concluida_por);
    }

    public function test_concluir_forcado_exige_motivo_e_registra_no_evento(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $this->criarItem($obrigacao, 'Passo pendente', 1);
        $this->editor($empresa);

        // `forcar` sem motivo nao passa; com motivo curto tambem nao.
        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/concluir", [
            'forcar' => true,
        ], $this->cabecalho($empresa))->assertStatus(422);

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/concluir", [
            'forcar' => true,
            'motivo' => 'ok',
        ], $this->cabecalho($empresa))->assertStatus(422);

        $this->assertSame(ObrigacaoSocietaria::STATUS_PENDENTE, $obrigacao->refresh()->status);

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/concluir", [
            'forcar' => true,
            'motivo' => 'Ata assinada fora do sistema pelo contador.',
        ], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('obrigacao.status', ObrigacaoSocietaria::STATUS_CONCLUIDA);

        $evento = $obrigacao->eventos()
            ->where('tipo_evento', ObrigacaoEvento::EVENTO_CONCLUIDA)
            ->firstOrFail();

        $this->assertTrue((bool) ($evento->dados['forcada'] ?? false));
        $this->assertSame('Ata assinada fora do sistema pelo contador.', $evento->dados['motivo'] ?? null);
        $this->assertSame(1, (int) ($evento->dados['itens_pendentes'] ?? 0));
        $this->assertNotNull($evento->user_id);
    }

    /**
     * A decisao e "com `forcar` exige motivo", nao "com checklist pendente
     * exige motivo": mandar `forcar: true` e uma declaracao explicita, e
     * declaracao sem justificativa vira divida invisivel na proxima auditoria.
     */
    public function test_forcar_sem_motivo_falha_ate_com_o_checklist_completo(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $this->criarItem($obrigacao, 'Passo', 1, true);
        $this->editor($empresa);

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/concluir", [
            'forcar' => true,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'motivo_obrigatorio');

        $this->assertSame(ObrigacaoSocietaria::STATUS_PENDENTE, $obrigacao->refresh()->status);

        // Sem `forcar`, o mesmo pedido passa -- nao ha o que forcar.
        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/concluir", [], $this->cabecalho($empresa))
            ->assertStatus(200);
    }

    public function test_concluir_com_ato_de_outra_sociedade_devolve_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda');
        $beta = $this->criarSociedade($empresa, 'Beta Ltda');
        $obrigacao = $this->criarObrigacao($alfa);
        $atoDeBeta = $this->criarAto($beta);
        $this->editor($empresa);

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/concluir", [
            'ato_id' => $atoDeBeta->id,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'ato_de_outra_sociedade');

        $obrigacao->refresh();
        $this->assertSame(ObrigacaoSocietaria::STATUS_PENDENTE, $obrigacao->status);
        $this->assertNull($obrigacao->ato_id);
    }

    public function test_concluir_com_ato_da_mesma_sociedade_vincula_o_ato(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $ato = $this->criarAto($alfa);
        $this->editor($empresa);

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/concluir", [
            'ato_id' => $ato->id,
        ], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('obrigacao.ato_id', $ato->id);

        $this->assertSame($ato->id, (int) $obrigacao->refresh()->ato_id);
        $this->assertTrue($obrigacao->eventos()
            ->where('tipo_evento', ObrigacaoEvento::EVENTO_ATO_VINCULADO)
            ->exists());
    }

    public function test_concluir_com_ato_de_outra_empresa_devolve_404(): void
    {
        $minha = $this->criarEmpresa();
        $outra = $this->criarEmpresa();
        $obrigacao = $this->criarObrigacao($this->criarSociedade($minha));
        $atoAlheio = $this->criarAto($this->criarSociedade($outra));
        $this->editor($minha);

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/concluir", [
            'ato_id' => $atoAlheio->id,
        ], $this->cabecalho($minha))->assertStatus(404);
    }

    public function test_concluir_obrigacao_ja_encerrada_devolve_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa, ['status' => ObrigacaoSocietaria::STATUS_CANCELADA]);
        $this->editor($empresa);

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/concluir", [], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'obrigacao_encerrada');
    }

    // -------------------------------- criterio 8: encerrada, motivo, eventos

    public function test_put_em_obrigacao_encerrada_devolve_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $concluida = $this->criarObrigacao($alfa, ['status' => ObrigacaoSocietaria::STATUS_CONCLUIDA]);
        $cancelada = $this->criarObrigacao($alfa, [
            'tipo' => ObrigacaoSocietaria::TIPO_ARQUIVAMENTO_ATO,
            'status' => ObrigacaoSocietaria::STATUS_CANCELADA,
        ]);
        $this->editor($empresa);

        foreach ([$concluida, $cancelada] as $obrigacao) {
            $this->putJson(self::BASE."/obrigacoes/{$obrigacao->id}", [
                'titulo' => 'Titulo novo',
            ], $this->cabecalho($empresa))
                ->assertStatus(422)
                ->assertJsonPath('codigo', 'obrigacao_encerrada');
        }

        $this->assertSame('Assembleia geral', $concluida->refresh()->titulo);
    }

    /** O responsavel e a UNICA excecao: muda mesmo depois de encerrada. */
    public function test_responsavel_muda_mesmo_em_obrigacao_encerrada(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa, ['status' => ObrigacaoSocietaria::STATUS_CONCLUIDA]);
        $this->editor($empresa);
        $novo = $this->usuarioCom($empresa, ['societario.visualizar']);

        $this->putJson(self::BASE."/obrigacoes/{$obrigacao->id}/responsavel", [
            'responsavel_id' => $novo->id,
        ], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('obrigacao.responsavel.id', $novo->id);

        $this->assertSame($novo->id, (int) $obrigacao->refresh()->responsavel_id);

        // O PUT geral tambem passa quando o corpo so traz o responsavel.
        $this->putJson(self::BASE."/obrigacoes/{$obrigacao->id}", [
            'responsavel_id' => null,
        ], $this->cabecalho($empresa))->assertStatus(200);

        $this->assertNull($obrigacao->refresh()->responsavel_id);

        $this->assertTrue($obrigacao->eventos()
            ->where('tipo_evento', ObrigacaoEvento::EVENTO_RESPONSAVEL_ALTERADO)
            ->exists());
    }

    public function test_responsavel_de_fora_da_empresa_devolve_422(): void
    {
        $empresa = $this->criarEmpresa();
        $outra = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $this->editor($empresa);
        $estranho = $this->usuarioCom($outra, ['societario.visualizar']);

        $this->putJson(self::BASE."/obrigacoes/{$obrigacao->id}/responsavel", [
            'responsavel_id' => $estranho->id,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'responsavel_invalido');

        $this->assertNull($obrigacao->refresh()->responsavel_id);
    }

    public function test_put_edita_e_registra_evento(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $this->editor($empresa);

        $this->putJson(self::BASE."/obrigacoes/{$obrigacao->id}", [
            'titulo' => 'Assembleia geral extraordinaria',
            'descricao' => 'Pauta: aumento de capital.',
            'data_limite' => '2027-05-31',
        ], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('obrigacao.titulo', 'Assembleia geral extraordinaria')
            ->assertJsonPath('obrigacao.data_limite', '2027-05-31');

        $evento = $obrigacao->eventos()
            ->where('tipo_evento', ObrigacaoEvento::EVENTO_ATUALIZADA)
            ->firstOrFail();

        $this->assertNotNull($evento->user_id);
        $this->assertContains('titulo', array_keys($evento->dados['campos'] ?? []));
    }

    /**
     * Trocar o tipo de uma obrigacao do motor quebraria a chave de
     * idempotencia `(sociedade, tipo, competencia)`: a competencia continuaria
     * gerada, mas sob outro tipo -- e o proximo passe recriaria a original.
     */
    public function test_tipo_de_obrigacao_gerada_por_regra_nao_muda(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $daRegra = $this->criarObrigacao($alfa, [
            'tipo' => ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS,
            'competencia' => '2026',
            'origem' => ObrigacaoSocietaria::ORIGEM_REGRA,
        ]);
        $manual = $this->criarObrigacao($alfa, ['tipo' => ObrigacaoSocietaria::TIPO_ASSEMBLEIA]);
        $this->editor($empresa);

        $this->putJson(self::BASE."/obrigacoes/{$daRegra->id}", [
            'tipo' => ObrigacaoSocietaria::TIPO_ASSEMBLEIA,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'tipo_imutavel');

        $this->assertSame(ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS, $daRegra->refresh()->tipo);

        // O mesmo campo continua editavel numa obrigacao criada a mao.
        $this->putJson(self::BASE."/obrigacoes/{$manual->id}", [
            'tipo' => ObrigacaoSocietaria::TIPO_ARQUIVAMENTO_ATO,
        ], $this->cabecalho($empresa))->assertStatus(200);

        $this->assertSame(ObrigacaoSocietaria::TIPO_ARQUIVAMENTO_ATO, $manual->refresh()->tipo);
    }

    /**
     * O corpo do PUT chega junto: ou vale inteiro, ou nao vale. Um responsavel
     * invalido no fim do payload nao pode deixar o titulo novo gravado com a
     * resposta dizendo 422.
     */
    public function test_put_com_responsavel_invalido_nao_grava_nada(): void
    {
        $empresa = $this->criarEmpresa();
        $outra = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $this->editor($empresa);
        $estranho = $this->usuarioCom($outra, ['societario.visualizar']);

        $this->putJson(self::BASE."/obrigacoes/{$obrigacao->id}", [
            'titulo' => 'Titulo que nao pode sobrar',
            'responsavel_id' => $estranho->id,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'responsavel_invalido');

        $obrigacao->refresh();
        $this->assertSame('Assembleia geral', $obrigacao->titulo);
        $this->assertNull($obrigacao->responsavel_id);
        $this->assertFalse($obrigacao->eventos()
            ->where('tipo_evento', ObrigacaoEvento::EVENTO_ATUALIZADA)
            ->exists());
    }

    public function test_criar_com_responsavel_de_fora_da_empresa_devolve_422(): void
    {
        $empresa = $this->criarEmpresa();
        $outra = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $this->editor($empresa);
        $estranho = $this->usuarioCom($outra, ['societario.visualizar']);

        $this->postJson(self::BASE."/sociedades/{$alfa->id}/obrigacoes", [
            'tipo' => ObrigacaoSocietaria::TIPO_ASSEMBLEIA,
            'titulo' => 'Assembleia',
            'data_limite' => '2027-04-30',
            'responsavel_id' => $estranho->id,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'responsavel_invalido');

        $this->assertDatabaseCount('obrigacoes_societarias', 0);
    }

    public function test_cancelar_obrigacao_ja_encerrada_devolve_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $concluida = $this->criarObrigacao($alfa, ['status' => ObrigacaoSocietaria::STATUS_CONCLUIDA]);
        $cancelada = $this->criarObrigacao($alfa, [
            'tipo' => ObrigacaoSocietaria::TIPO_ARQUIVAMENTO_ATO,
            'status' => ObrigacaoSocietaria::STATUS_CANCELADA,
            'motivo_cancelamento' => 'Motivo original preservado.',
        ]);
        $this->editor($empresa);

        foreach ([$concluida, $cancelada] as $obrigacao) {
            $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/cancelar", [
                'motivo' => 'Tentativa de recancelamento.',
            ], $this->cabecalho($empresa))
                ->assertStatus(422)
                ->assertJsonPath('codigo', 'obrigacao_encerrada');
        }

        $this->assertSame(ObrigacaoSocietaria::STATUS_CONCLUIDA, $concluida->refresh()->status);
        $this->assertSame('Motivo original preservado.', $cancelada->refresh()->motivo_cancelamento);
    }

    public function test_cancelar_exige_motivo_e_registra_evento(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $usuario = $this->editor($empresa);

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/cancelar", [], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('motivo');

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/cancelar", [
            'motivo' => 'Sociedade em processo de baixa.',
        ], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('obrigacao.status', ObrigacaoSocietaria::STATUS_CANCELADA);

        $obrigacao->refresh();
        $this->assertSame('Sociedade em processo de baixa.', $obrigacao->motivo_cancelamento);
        $this->assertSame($usuario->id, (int) $obrigacao->cancelada_por);
        $this->assertNotNull($obrigacao->cancelada_em);

        $evento = $obrigacao->eventos()
            ->where('tipo_evento', ObrigacaoEvento::EVENTO_CANCELADA)
            ->firstOrFail();
        $this->assertSame($usuario->id, (int) $evento->user_id);
    }

    public function test_alterar_status_anda_entre_pendente_e_em_andamento(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $this->editor($empresa);

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/status", [
            'para' => ObrigacaoSocietaria::STATUS_EM_ANDAMENTO,
        ], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('obrigacao.status', ObrigacaoSocietaria::STATUS_EM_ANDAMENTO);

        $evento = $obrigacao->eventos()
            ->where('tipo_evento', ObrigacaoEvento::EVENTO_STATUS_ALTERADO)
            ->firstOrFail();
        $this->assertSame(ObrigacaoSocietaria::STATUS_PENDENTE, $evento->dados['de'] ?? null);
        $this->assertSame(ObrigacaoSocietaria::STATUS_EM_ANDAMENTO, $evento->dados['para'] ?? null);

        // `concluida` e `cancelada` tem rotas proprias -- nao entram por aqui.
        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/status", [
            'para' => ObrigacaoSocietaria::STATUS_CONCLUIDA,
        ], $this->cabecalho($empresa))->assertStatus(422);
    }

    public function test_alterar_status_de_obrigacao_encerrada_devolve_422(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa, ['status' => ObrigacaoSocietaria::STATUS_CONCLUIDA]);
        $this->editor($empresa);

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/status", [
            'para' => ObrigacaoSocietaria::STATUS_EM_ANDAMENTO,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'obrigacao_encerrada');
    }

    // ----------------------------------------------- criterio 9: criticidade

    public function test_criticidade_derivada_na_listagem_nos_quatro_niveis(): void
    {
        Carbon::setTestNow('2026-09-03 10:00:00');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $this->editor($empresa);

        $esperado = [
            ObrigacaoSocietaria::TIPO_ASSEMBLEIA => ['2026-09-02', 'vencida'],
            ObrigacaoSocietaria::TIPO_ARQUIVAMENTO_ATO => ['2026-09-08', 'critica'],
            ObrigacaoSocietaria::TIPO_AGO_REUNIAO_SOCIOS => ['2026-10-03', 'atencao'],
            ObrigacaoSocietaria::TIPO_REUNIAO_CONSELHO => ['2026-12-31', 'normal'],
        ];

        foreach ($esperado as $tipo => [$limite, $_]) {
            $this->criarObrigacao($alfa, ['tipo' => $tipo, 'data_limite' => $limite]);
        }

        $concluida = $this->criarObrigacao($alfa, [
            'tipo' => ObrigacaoSocietaria::TIPO_INTEGRALIZACAO_CAPITAL,
            'data_limite' => '2026-09-02',
            'status' => ObrigacaoSocietaria::STATUS_CONCLUIDA,
        ]);

        $resposta = $this->getJson(self::BASE.'/obrigacoes', $this->cabecalho($empresa))->assertStatus(200);

        $porTipo = collect($resposta->json('data'))->keyBy('tipo');

        foreach ($esperado as $tipo => [$_, $criticidade]) {
            $this->assertSame($criticidade, $porTipo[$tipo]['criticidade'], "Criticidade de {$tipo}.");
        }

        $this->assertSame('nenhuma', $porTipo[ObrigacaoSocietaria::TIPO_INTEGRALIZACAO_CAPITAL]['criticidade']);
        $this->assertSame($concluida->id, $porTipo[ObrigacaoSocietaria::TIPO_INTEGRALIZACAO_CAPITAL]['id']);
    }

    /**
     * Guarda da projecao parcial: sem `status` e `data_limite` carregados nao
     * ha criticidade que se possa derivar -- e `normal` seria uma mentira
     * silenciosa (achado da revisao da tarefa 1).
     */
    public function test_criticidade_e_null_em_projecao_parcial(): void
    {
        Carbon::setTestNow('2026-09-03 10:00:00');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa, ['data_limite' => '2026-09-02']);

        $parcial = ObrigacaoSocietaria::select(['id'])->findOrFail($obrigacao->id);

        $this->assertNull($parcial->criticidade);
        $this->assertNull($parcial->toArray()['criticidade']);

        // Trazendo as duas colunas, a derivacao volta a funcionar.
        $completo = ObrigacaoSocietaria::select(['id', 'status', 'data_limite'])
            ->findOrFail($obrigacao->id);
        $this->assertSame('vencida', $completo->criticidade);
    }

    // ------------------------------------------------ criterio 10: calendario

    public function test_calendario_agrupa_as_obrigacoes_por_dia(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda');
        $this->editor($empresa);

        $um = $this->criarObrigacao($alfa, [
            'tipo' => ObrigacaoSocietaria::TIPO_APROVACAO_CONTAS,
            'competencia' => '2026',
            'data_limite' => '2027-04-30',
        ]);
        $dois = $this->criarObrigacao($alfa, [
            'tipo' => ObrigacaoSocietaria::TIPO_DEMONSTRACOES_FINANCEIRAS,
            'data_limite' => '2027-04-30',
        ]);
        $tres = $this->criarObrigacao($alfa, [
            'tipo' => ObrigacaoSocietaria::TIPO_ASSEMBLEIA,
            'data_limite' => '2027-04-10',
        ]);
        // Fora do mes pedido.
        $this->criarObrigacao($alfa, [
            'tipo' => ObrigacaoSocietaria::TIPO_ARQUIVAMENTO_ATO,
            'data_limite' => '2027-05-02',
        ]);

        $resposta = $this->getJson(self::BASE.'/obrigacoes?calendario=2027-04', $this->cabecalho($empresa))
            ->assertStatus(200);

        $dias = $resposta->json('dias');

        $this->assertSame(['2027-04-10', '2027-04-30'], array_keys($dias));
        $this->assertSame([$tres->id], array_column($dias['2027-04-10'], 'id'));
        $this->assertEqualsCanonicalizing([$um->id, $dois->id], array_column($dias['2027-04-30'], 'id'));

        // Cada item do calendario carrega o mesmo resumo da listagem.
        $this->assertSame('Alfa Ltda', $dias['2027-04-10'][0]['sociedade']['razao_social']);
        $this->assertArrayHasKey('criticidade', $dias['2027-04-10'][0]);
        $this->assertArrayHasKey('checklist', $dias['2027-04-10'][0]);

        // Calendario nao pagina.
        $resposta->assertJsonMissingPath('data');
    }

    public function test_calendario_invalido_devolve_422(): void
    {
        $empresa = $this->criarEmpresa();
        $this->editor($empresa);

        $this->getJson(self::BASE.'/obrigacoes?calendario=abril', $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('calendario');
    }

    // ------------------------------------------------------------- listagem

    public function test_listagem_traz_criticidade_checklist_responsavel_e_sociedade(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda');
        $usuario = $this->editor($empresa);

        $obrigacao = $this->criarObrigacao($alfa, ['responsavel_id' => $usuario->id]);
        $this->criarItem($obrigacao, 'Um', 1, true);
        $this->criarItem($obrigacao, 'Dois', 2);

        $resposta = $this->getJson(self::BASE.'/obrigacoes', $this->cabecalho($empresa))->assertStatus(200);

        $resposta->assertJsonPath('data.0.checklist.total', 2)
            ->assertJsonPath('data.0.checklist.concluidos', 1)
            ->assertJsonPath('data.0.responsavel.id', $usuario->id)
            ->assertJsonPath('data.0.responsavel.nome', $usuario->name)
            ->assertJsonPath('data.0.sociedade.id', $alfa->id)
            ->assertJsonPath('data.0.sociedade.razao_social', 'Alfa Ltda')
            ->assertJsonPath('data.0.criticidade', ObrigacaoSocietaria::CRITICIDADE_NORMAL);
    }

    public function test_listagem_por_sociedade_so_traz_a_sociedade_pedida(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda');
        $beta = $this->criarSociedade($empresa, 'Beta Ltda');
        $this->editor($empresa);

        $daAlfa = $this->criarObrigacao($alfa);
        $this->criarObrigacao($beta);

        $this->getJson(self::BASE."/sociedades/{$alfa->id}/obrigacoes", $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $daAlfa->id);
    }

    public function test_filtros_da_listagem(): void
    {
        Carbon::setTestNow('2026-09-03 10:00:00');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda');
        $beta = $this->criarSociedade($empresa, 'Beta Ltda');
        $usuario = $this->editor($empresa);

        $vencida = $this->criarObrigacao($alfa, [
            'tipo' => ObrigacaoSocietaria::TIPO_ASSEMBLEIA,
            'data_limite' => '2026-09-01',
            'responsavel_id' => $usuario->id,
        ]);
        $andamento = $this->criarObrigacao($alfa, [
            'tipo' => ObrigacaoSocietaria::TIPO_ARQUIVAMENTO_ATO,
            'data_limite' => '2026-12-31',
            'status' => ObrigacaoSocietaria::STATUS_EM_ANDAMENTO,
        ]);
        $daBeta = $this->criarObrigacao($beta, [
            'tipo' => ObrigacaoSocietaria::TIPO_ASSEMBLEIA,
            'data_limite' => '2026-10-15',
        ]);

        $ids = fn (string $qs) => array_column(
            $this->getJson(self::BASE."/obrigacoes?{$qs}", $this->cabecalho($empresa))
                ->assertStatus(200)->json('data'),
            'id'
        );

        $this->assertEqualsCanonicalizing([$daBeta->id], $ids("sociedade_id={$beta->id}"));
        $this->assertEqualsCanonicalizing([$vencida->id, $daBeta->id], $ids('tipo=assembleia'));
        $this->assertEqualsCanonicalizing([$andamento->id], $ids('status=em_andamento'));
        $this->assertEqualsCanonicalizing([$vencida->id], $ids('criticidade=vencida'));
        $this->assertEqualsCanonicalizing([$vencida->id], $ids("responsavel_id={$usuario->id}"));
        $this->assertEqualsCanonicalizing(
            [$daBeta->id],
            $ids('periodo_inicio=2026-10-01&periodo_fim=2026-11-30')
        );
    }

    /**
     * O filtro `criticidade` e o unico que nao tem coluna: e a aritmetica do
     * accessor reescrita em SQL. Este teste compara os DOIS lados sobre o mesmo
     * conjunto -- inclusive nas bordas exatas (hoje, +5, +6, +30, +31) --, que e
     * onde uma divergencia de um dia se esconderia.
     */
    public function test_filtro_de_criticidade_bate_com_o_accessor_em_todos_os_niveis(): void
    {
        Carbon::setTestNow('2026-09-03 10:00:00');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $this->editor($empresa);

        foreach (['2026-09-01', '2026-09-03', '2026-09-08', '2026-09-09', '2026-10-03', '2026-10-04'] as $limite) {
            $this->criarObrigacao($alfa, ['data_limite' => $limite]);
        }

        $this->criarObrigacao($alfa, [
            'data_limite' => '2026-09-01',
            'status' => ObrigacaoSocietaria::STATUS_CONCLUIDA,
        ]);
        $this->criarObrigacao($alfa, [
            'data_limite' => '2026-09-01',
            'status' => ObrigacaoSocietaria::STATUS_CANCELADA,
        ]);

        // O degrau sem coluna E sem data: `sem_prazo` entra na mesma conferencia
        // que os outros, senao a unica criticidade cujo SQL e `IS NULL` seria
        // justamente a que ninguem compara com o accessor.
        $this->criarObrigacao($alfa, ['data_limite' => null]);

        $todas = ObrigacaoSocietaria::all();

        foreach (ObrigacaoSocietaria::CRITICIDADES as $criticidade) {
            $peloAccessor = $todas->where('criticidade', $criticidade)->pluck('id')->all();

            $this->assertNotEmpty($peloAccessor, "cenario sem nenhuma obrigacao {$criticidade}");

            $peloFiltro = array_column(
                $this->getJson(self::BASE."/obrigacoes?criticidade={$criticidade}", $this->cabecalho($empresa))
                    ->assertStatus(200)->json('data'),
                'id'
            );

            $this->assertEqualsCanonicalizing(
                $peloAccessor,
                $peloFiltro,
                "o filtro SQL divergiu do accessor em \"{$criticidade}\""
            );
        }
    }

    /**
     * "O que esta no vermelho" e um clique so na tela: `criticidade` aceita
     * varios degraus separados por virgula e devolve a UNIAO exata deles --
     * nem a mais (duplicata) nem a menos (um ramo que o `OR` engoliu).
     */
    public function test_filtro_de_criticidade_aceita_varios_degraus_separados_por_virgula(): void
    {
        Carbon::setTestNow('2026-09-03 10:00:00');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $this->editor($empresa);

        foreach (['2026-09-01', '2026-09-03', '2026-09-08', '2026-09-09', '2026-10-03', '2026-10-04'] as $limite) {
            $this->criarObrigacao($alfa, ['data_limite' => $limite]);
        }

        $this->criarObrigacao($alfa, [
            'data_limite' => '2026-09-01',
            'status' => ObrigacaoSocietaria::STATUS_CONCLUIDA,
        ]);

        $todas = ObrigacaoSocietaria::all();
        $ids = fn (string $filtro) => array_column(
            $this->getJson(self::BASE."/obrigacoes?criticidade={$filtro}", $this->cabecalho($empresa))
                ->assertStatus(200)->json('data'),
            'id'
        );
        $accessor = fn (array $degraus) => $todas
            ->filter(fn (ObrigacaoSocietaria $o) => in_array($o->criticidade, $degraus, true))
            ->pluck('id')->all();

        // O par que a tela chama de "pendencias criticas".
        $vermelho = [ObrigacaoSocietaria::CRITICIDADE_VENCIDA, ObrigacaoSocietaria::CRITICIDADE_CRITICA];
        $this->assertNotEmpty($accessor($vermelho));
        $this->assertEqualsCanonicalizing($accessor($vermelho), $ids('vencida,critica'));

        // Tres degraus, um deles do outro lado da barreira de status: o ramo
        // `nenhuma` (concluida/cancelada) nao pode arrastar as abertas junto.
        $misto = [...$vermelho, ObrigacaoSocietaria::CRITICIDADE_NENHUMA];
        $this->assertEqualsCanonicalizing($accessor($misto), $ids('vencida,critica,nenhuma'));

        // Espacos e repeticoes nao mudam o conjunto.
        $this->assertEqualsCanonicalizing($accessor($vermelho), $ids('vencida,%20critica,vencida'));

        // Um degrau so continua funcionando como antes.
        $this->assertEqualsCanonicalizing(
            $accessor([ObrigacaoSocietaria::CRITICIDADE_VENCIDA]),
            $ids('vencida')
        );
    }

    public function test_criticidade_invalida_na_lista_devolve_422(): void
    {
        $empresa = $this->criarEmpresa();
        $this->editor($empresa);

        $this->getJson(self::BASE.'/obrigacoes?criticidade=vencida,critca', $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('criticidade')
            // A mensagem aponta O QUE errou, nao a lista inteira.
            ->assertJsonPath('errors.criticidade.0', 'Criticidade inválida: critca.');
    }

    // ------------------------------------------- obrigacao sem prazo (NOJUR-1)

    /**
     * Nem toda obrigacao societaria tem data.
     *
     * As de natureza continua -- manter o livro de atas em dia, guardar o
     * arquivo societario, acompanhar o quadro de socios -- sao cobradas sem
     * vencimento. Ate aqui `data_limite` era `required` na validacao e `NOT
     * NULL` na coluna, entao o usuario era obrigado a inventar uma data; e data
     * inventada nao fica quieta: vira criticidade, vermelho na tela e aviso no
     * sino sobre um prazo que nunca existiu.
     */
    public function test_obrigacao_nasce_sem_prazo_e_aparece_na_lista(): void
    {
        Carbon::setTestNow('2026-09-03 10:00:00');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $this->editor($empresa);

        $resposta = $this->postJson(self::BASE."/sociedades/{$alfa->id}/obrigacoes", [
            'tipo' => ObrigacaoSocietaria::TIPO_PERSONALIZADA,
            'titulo' => 'Manter o livro de atas em dia',
        ], $this->cabecalho($empresa))
            ->assertStatus(201)
            ->assertJsonPath('obrigacao.data_limite', null)
            ->assertJsonPath('obrigacao.criticidade', ObrigacaoSocietaria::CRITICIDADE_SEM_PRAZO);

        $id = (int) $resposta->json('obrigacao.id');
        $this->assertNull(ObrigacaoSocietaria::findOrFail($id)->data_limite);

        $ids = array_column(
            $this->getJson(self::BASE.'/obrigacoes', $this->cabecalho($empresa))
                ->assertStatus(200)->json('data'),
            'id'
        );

        $this->assertContains($id, $ids, 'a obrigação sem prazo sumiu da lista geral');
    }

    /**
     * O prazo tambem pode SAIR: a obrigacao que nasceu com data inventada (o
     * unico jeito que havia antes) precisa poder ser corrigida sem ser
     * recriada -- perder a trilha para arrumar um campo seria troca ruim.
     */
    public function test_edicao_pode_tirar_o_prazo_da_obrigacao(): void
    {
        Carbon::setTestNow('2026-09-03 10:00:00');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $this->editor($empresa);

        $obrigacao = $this->criarObrigacao($alfa, ['data_limite' => '2027-04-30']);

        $this->putJson(self::BASE."/obrigacoes/{$obrigacao->id}", [
            'data_limite' => null,
        ], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('obrigacao.data_limite', null)
            ->assertJsonPath('obrigacao.criticidade', ObrigacaoSocietaria::CRITICIDADE_SEM_PRAZO);

        $this->assertNull($obrigacao->fresh()->data_limite);

        // A troca aparece na trilha como qualquer outra edicao. `array_key_exists`
        // e nao `??`: o valor novo E null, e o `??` nao distingue "o campo mudou
        // para nulo" de "o campo nao esta na trilha".
        $this->assertTrue(
            $obrigacao->eventos()
                ->where('tipo_evento', ObrigacaoEvento::EVENTO_ATUALIZADA)
                ->get()
                ->contains(function (ObrigacaoEvento $e) {
                    $campos = $e->dados['campos'] ?? [];

                    return array_key_exists('data_limite', $campos)
                        && $campos['data_limite']['de'] === '2027-04-30'
                        && $campos['data_limite']['para'] === null;
                }),
            'a remoção do prazo não foi registrada na trilha'
        );
    }

    /**
     * Obrigacao sem prazo nao pode aparecer em NENHUM recorte de prazo --
     * vencida, critica, atencao, normal, periodo ou calendario --, e tambem
     * nao pode sumir: ela tem o seu proprio degrau, `sem_prazo`, e e la (e so
     * la) que ela aparece.
     *
     * `normal` e a armadilha deste conserto: era o que o accessor devolvia para
     * `data_limite` nulo, enquanto o SQL do filtro (`data_limite > hoje+30`,
     * que NULL nunca satisfaz) a deixava de fora. Resumo e lista filtrada
     * discordando -- o mesmo mal do commit anterior, em outra esquina.
     */
    public function test_obrigacao_sem_prazo_nao_entra_em_nenhum_filtro_de_prazo(): void
    {
        Carbon::setTestNow('2026-09-03 10:00:00');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $this->editor($empresa);

        foreach (['2026-09-01', '2026-09-08', '2026-09-20', '2026-10-04'] as $limite) {
            $this->criarObrigacao($alfa, ['data_limite' => $limite]);
        }
        $this->criarObrigacao($alfa, [
            'data_limite' => '2026-09-01',
            'status' => ObrigacaoSocietaria::STATUS_CONCLUIDA,
        ]);

        $semPrazo = $this->criarObrigacao($alfa, [
            'titulo' => 'Guarda do arquivo societário',
            'data_limite' => null,
        ]);

        $ids = fn (string $qs) => array_column(
            $this->getJson(self::BASE."/obrigacoes?{$qs}", $this->cabecalho($empresa))
                ->assertStatus(200)->json('data'),
            'id'
        );

        foreach (['vencida', 'critica', 'atencao', 'normal', 'nenhuma'] as $degrau) {
            $this->assertNotContains(
                $semPrazo->id,
                $ids("criticidade={$degrau}"),
                "a obrigação sem prazo apareceu no filtro \"{$degrau}\""
            );
        }

        // Nem numa janela de periodo larga o bastante para pegar tudo o que tem data.
        $emPeriodo = $ids('periodo_inicio=2000-01-01&periodo_fim=2099-12-31');
        $this->assertNotEmpty($emPeriodo);
        $this->assertNotContains($semPrazo->id, $emPeriodo);

        // Nem no calendario: sem data nao ha dia em que ela caiba na grade.
        $dias = $this->getJson(self::BASE.'/obrigacoes?calendario=2026-09', $this->cabecalho($empresa))
            ->assertStatus(200)->json('dias');
        foreach ($dias as $doDia) {
            $this->assertNotContains($semPrazo->id, array_column($doDia, 'id'));
        }

        // E o degrau proprio devolve exatamente ela.
        $this->assertSame([$semPrazo->id], $ids('criticidade=sem_prazo'));
    }

    /**
     * A ordenacao da lista e por `data_limite`, e nulo nao tem lugar natural
     * nela: o MySQL o poe na FRENTE de tudo no ASC, o que empurraria a
     * obrigacao vencida de ontem para depois da que nao tem prazo nenhum.
     * Nulo vai para o FIM -- presente, mas depois de tudo que tem data.
     */
    public function test_ordenacao_por_prazo_poe_a_sem_prazo_no_fim_sem_a_esconder(): void
    {
        Carbon::setTestNow('2026-09-03 10:00:00');

        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $this->editor($empresa);

        $semPrazo = $this->criarObrigacao($alfa, ['data_limite' => null, 'titulo' => 'Contínua']);
        $tarde = $this->criarObrigacao($alfa, ['data_limite' => '2027-01-10']);
        $cedo = $this->criarObrigacao($alfa, ['data_limite' => '2026-12-01']);

        $ids = array_column(
            $this->getJson(self::BASE.'/obrigacoes', $this->cabecalho($empresa))
                ->assertStatus(200)->json('data'),
            'id'
        );

        $this->assertSame([$cedo->id, $tarde->id, $semPrazo->id], $ids);
    }

    // ------------------------------------------------- seletor de responsavel

    /**
     * `GET responsaveis` responde "quem pode cuidar do societario desta
     * empresa" -- a mesma pergunta que o alerta faz quando a obrigacao nao tem
     * dono. Por isso as duas listas saem do mesmo metodo.
     */
    public function test_responsaveis_lista_quem_pode_editar_o_societario(): void
    {
        $empresa = $this->criarEmpresa();
        $outra = $this->criarEmpresa();

        $editor = $this->usuarioCom($empresa, ['societario.visualizar', 'societario.editar']);
        $editor->forceFill(['name' => 'Bruno Editor'])->save();
        $somenteLeitura = $this->usuarioCom($empresa, ['societario.visualizar']);
        $alheio = $this->usuarioCom($outra, ['societario.visualizar', 'societario.editar']);
        $owner = $this->comoOwner($empresa);
        $owner->forceFill(['name' => 'Ana Owner'])->save();

        $lista = $this->getJson(self::BASE.'/responsaveis', $this->cabecalho($empresa))
            ->assertStatus(200)->json();

        $ids = array_column($lista, 'user_id');

        $this->assertContains($editor->id, $ids, 'quem tem societario.editar entra');
        $this->assertContains($owner->id, $ids, 'o owner entra sempre');
        $this->assertNotContains($somenteLeitura->id, $ids, 'so visualizar nao basta');
        $this->assertNotContains($alheio->id, $ids, 'usuario de outra empresa nunca entra');
        $this->assertSame(array_values(array_unique($ids)), $ids, 'sem duplicatas');

        // Ordenada por nome e com o formato que a tela consome.
        $this->assertSame(['Ana Owner', 'Bruno Editor'], array_column($lista, 'nome'));
        $this->assertSame(['user_id', 'nome', 'email'], array_keys($lista[0]));
        $this->assertSame($owner->email, $lista[0]['email']);
    }

    /** Conta anonimizada (LGPD) ou desligada nao pode ser oferecida no seletor. */
    public function test_responsaveis_ignora_conta_anonimizada_ou_inativa(): void
    {
        $empresa = $this->criarEmpresa();

        $anonimizado = $this->usuarioCom($empresa, ['societario.editar']);
        $anonimizado->forceFill(['anonimizado_em' => now()])->save();
        $desligado = $this->usuarioCom($empresa, ['societario.editar']);
        $desligado->forceFill(['ativo' => false])->save();
        $ativo = $this->usuarioCom($empresa, ['societario.editar']);
        $this->comoOwner($empresa);

        $ids = array_column(
            $this->getJson(self::BASE.'/responsaveis', $this->cabecalho($empresa))
                ->assertStatus(200)->json(),
            'user_id'
        );

        $this->assertContains($ativo->id, $ids);
        $this->assertNotContains($anonimizado->id, $ids);
        $this->assertNotContains($desligado->id, $ids);
    }

    public function test_responsaveis_sem_visualizar_recebe_403(): void
    {
        $empresa = $this->criarEmpresa();
        Sanctum::actingAs($this->usuarioCom($empresa, ['partes.visualizar']));

        $this->getJson(self::BASE.'/responsaveis', $this->cabecalho($empresa))
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.visualizar');
    }

    /**
     * A listagem faz consultas em LOTE: eager load das relacoes e `withCount`
     * do checklist. Se alguem trocar isso por acesso preguicoso, a contagem
     * cresce com a pagina e este teste cai antes do cliente perceber.
     */
    public function test_a_listagem_nao_cresce_em_consultas_com_mais_obrigacoes(): void
    {
        $empresa = $this->criarEmpresa();
        $this->comoOwner($empresa);

        $consultasCom = function (int $quantas) use ($empresa): int {
            for ($i = 0; $i < $quantas; $i++) {
                $sociedade = $this->criarSociedade($empresa, "Sociedade {$this->seq}");
                $obrigacao = $this->criarObrigacao($sociedade, [
                    'responsavel_id' => $this->usuarioCom($empresa, ['societario.visualizar'])->id,
                ]);
                $this->criarItem($obrigacao, 'Um', 1, true);
                $this->criarItem($obrigacao, 'Dois', 2);
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson(self::BASE.'/obrigacoes', $this->cabecalho($empresa))->assertOk();
            $total = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $total;
        };

        $comPoucas = $consultasCom(2);
        $comMuitas = $consultasCom(10);

        $this->assertSame($comPoucas, $comMuitas, 'a listagem faz consultas em lote, nao uma por obrigacao');
        $this->assertLessThanOrEqual(10, $comMuitas, "listagem em {$comMuitas} consultas");
    }

    public function test_show_traz_checklist_documentos_e_eventos(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $this->criarItem($obrigacao, 'Passo', 1);
        $obrigacao->registrarEvento(ObrigacaoEvento::EVENTO_CRIADA, null, 'Criada.');
        $this->editor($empresa);

        $documento = $this->criarDocumento($empresa);
        ObrigacaoDocumento::create([
            'empresa_id' => $empresa->id,
            'obrigacao_id' => $obrigacao->id,
            'documento_id' => $documento->id,
        ]);

        $this->getJson(self::BASE."/obrigacoes/{$obrigacao->id}", $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonPath('obrigacao.id', $obrigacao->id)
            ->assertJsonCount(1, 'checklist')
            ->assertJsonPath('checklist.0.descricao', 'Passo')
            ->assertJsonCount(1, 'documentos')
            ->assertJsonPath('documentos.0.documento_id', $documento->id)
            ->assertJsonCount(1, 'eventos')
            ->assertJsonPath('obrigacao.alertas_efetivos', config('societario.alertas_padrao'));
    }

    // ------------------------------------------------------------ documentos

    public function test_vincular_documento_exige_exatamente_uma_fk(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $this->editor($empresa);

        $documento = $this->criarDocumento($empresa);
        $atoDocumento = $this->criarAtoDocumento($this->criarAto($alfa));

        // Nenhuma das duas.
        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/documentos", [
            'titulo' => 'Sem vinculo',
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'vinculo_invalido');

        // As duas ao mesmo tempo.
        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/documentos", [
            'documento_id' => $documento->id,
            'ato_documento_id' => $atoDocumento->id,
        ], $this->cabecalho($empresa))
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'vinculo_invalido');

        $this->assertDatabaseCount('obrigacao_documentos', 0);

        // Exatamente uma: passa.
        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/documentos", [
            'ato_documento_id' => $atoDocumento->id,
            'titulo' => 'Ata registrada',
        ], $this->cabecalho($empresa))
            ->assertStatus(201)
            ->assertJsonPath('documentos.0.ato_documento_id', $atoDocumento->id)
            ->assertJsonPath('documentos.0.titulo', 'Ata registrada');

        $this->assertTrue($obrigacao->eventos()
            ->where('tipo_evento', ObrigacaoEvento::EVENTO_DOCUMENTO_VINCULADO)
            ->exists());
    }

    public function test_documento_de_outra_empresa_devolve_404(): void
    {
        $minha = $this->criarEmpresa();
        $outra = $this->criarEmpresa();
        $obrigacao = $this->criarObrigacao($this->criarSociedade($minha));
        $this->editor($minha);

        $alheio = $this->criarDocumento($outra);

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/documentos", [
            'documento_id' => $alheio->id,
        ], $this->cabecalho($minha))->assertStatus(404);

        $this->assertDatabaseCount('obrigacao_documentos', 0);
    }

    public function test_ato_documento_de_outra_sociedade_devolve_404(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda');
        $beta = $this->criarSociedade($empresa, 'Beta Ltda');
        $obrigacao = $this->criarObrigacao($alfa);
        $this->editor($empresa);

        $doBeta = $this->criarAtoDocumento($this->criarAto($beta));

        $this->postJson(self::BASE."/obrigacoes/{$obrigacao->id}/documentos", [
            'ato_documento_id' => $doBeta->id,
        ], $this->cabecalho($empresa))->assertStatus(404);

        $this->assertDatabaseCount('obrigacao_documentos', 0);
    }

    public function test_desvincular_remove_o_vinculo_e_preserva_o_documento(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $this->editor($empresa);

        $documento = $this->criarDocumento($empresa);
        $vinculo = ObrigacaoDocumento::create([
            'empresa_id' => $empresa->id,
            'obrigacao_id' => $obrigacao->id,
            'documento_id' => $documento->id,
        ]);

        $this->deleteJson(self::BASE."/obrigacoes/{$obrigacao->id}/documentos/{$vinculo->id}", [], $this->cabecalho($empresa))
            ->assertStatus(200)
            ->assertJsonCount(0, 'documentos');

        $this->assertDatabaseMissing('obrigacao_documentos', ['id' => $vinculo->id]);
        $this->assertDatabaseHas('documentos', ['id' => $documento->id]);

        $this->assertTrue($obrigacao->eventos()
            ->where('tipo_evento', ObrigacaoEvento::EVENTO_DOCUMENTO_REMOVIDO)
            ->exists());
    }

    public function test_desvincular_vinculo_de_outra_obrigacao_devolve_404(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa);
        $obrigacao = $this->criarObrigacao($alfa);
        $outra = $this->criarObrigacao($alfa, ['tipo' => ObrigacaoSocietaria::TIPO_ARQUIVAMENTO_ATO]);
        $this->editor($empresa);

        $vinculo = ObrigacaoDocumento::create([
            'empresa_id' => $empresa->id,
            'obrigacao_id' => $outra->id,
            'documento_id' => $this->criarDocumento($empresa)->id,
        ]);

        $this->deleteJson(self::BASE."/obrigacoes/{$obrigacao->id}/documentos/{$vinculo->id}", [], $this->cabecalho($empresa))
            ->assertStatus(404);

        $this->assertDatabaseHas('obrigacao_documentos', ['id' => $vinculo->id]);
    }
}
