<?php

namespace Tests\Feature\Biblioteca;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Modelo;
use App\Models\ModeloAdmin;
use App\Models\ModeloAdminCategoria;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VitrineEmpresaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private ModeloAdmin $locacao;
    private ModeloAdmin $termoSaude;
    private ModeloAdmin $inativa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Vitrine', 'cnpj' => '82.000.000/0001-00',
            'email' => 'vitrine@exemplo.test',
        ]);

        $imob = ModeloAdminCategoria::forceCreate(['nome' => 'Imobiliários', 'ativa' => true]);
        $saude = ModeloAdminCategoria::forceCreate(['nome' => 'Saúde', 'ativa' => true]);

        $this->locacao = ModeloAdmin::forceCreate([
            'nome' => 'Contrato de Locação', 'categoria' => 'Imobiliários', 'categoria_id' => $imob->id,
            'descricao' => 'Para imóvel residencial', 'tipo_template' => 'html',
            'conteudo_html' => '<p>locação</p>', 'versao' => '1.0', 'ativo' => true,
        ]);

        $this->termoSaude = ModeloAdmin::forceCreate([
            'nome' => 'Termo de Consentimento', 'categoria' => 'Saúde', 'categoria_id' => $saude->id,
            'descricao' => 'Procedimento eletivo', 'tipo_template' => 'html',
            'conteudo_html' => '<p>consentimento</p>', 'versao' => '1.0', 'ativo' => true,
        ]);

        $this->inativa = ModeloAdmin::forceCreate([
            'nome' => 'Minuta arquivada', 'categoria' => 'Saúde', 'categoria_id' => $saude->id,
            'tipo_template' => 'html', 'conteudo_html' => '<p>x</p>',
            'versao' => '1.0', 'ativo' => false,
        ]);
    }

    private function usuario(array $habilidades): User
    {
        $grupo = Grupo::forceCreate([
            'nome' => 'G' . uniqid(), 'empresa_id' => $this->empresa->id, 'ativo' => true,
        ]);
        foreach ($habilidades as $h) {
            $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => $h])->id);
        }

        $u = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $u->id, 'empresa_id' => $this->empresa->id,
            'is_owner' => false, 'grupo_id' => $grupo->id, 'ativo' => true,
        ]);
        Sanctum::actingAs($u);

        return $u;
    }

    private function h(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    public function test_criterio_1_lista_as_minutas_ativas(): void
    {
        $this->usuario(['modelos.visualizar']);

        $nomes = collect($this->getJson('/api/empresa/biblioteca', $this->h())->assertOk()->json('data'))
            ->pluck('nome');

        $this->assertContains('Contrato de Locação', $nomes);
        $this->assertContains('Termo de Consentimento', $nomes);
    }

    public function test_criterio_2_minuta_inativa_nao_aparece(): void
    {
        $this->usuario(['modelos.visualizar']);

        $nomes = collect($this->getJson('/api/empresa/biblioteca', $this->h())->json('data'))->pluck('nome');

        $this->assertNotContains('Minuta arquivada', $nomes);
    }

    public function test_criterio_3_busca_por_nome_e_por_descricao(): void
    {
        $this->usuario(['modelos.visualizar']);

        $porNome = collect($this->getJson('/api/empresa/biblioteca?busca=Locação', $this->h())->json('data'));
        $this->assertCount(1, $porNome);
        $this->assertSame('Contrato de Locação', $porNome->first()['nome']);

        $porDescricao = collect($this->getJson('/api/empresa/biblioteca?busca=eletivo', $this->h())->json('data'));
        $this->assertCount(1, $porDescricao);
        $this->assertSame('Termo de Consentimento', $porDescricao->first()['nome']);
    }

    public function test_criterio_4_filtro_por_categoria(): void
    {
        $this->usuario(['modelos.visualizar']);

        $categoriaId = $this->locacao->categoria_id;
        $itens = collect($this->getJson("/api/empresa/biblioteca?categoria_id={$categoriaId}", $this->h())->json('data'));

        $this->assertCount(1, $itens);
        $this->assertSame('Contrato de Locação', $itens->first()['nome']);
    }

    public function test_criterio_5_sem_modelos_visualizar_e_403(): void
    {
        $this->usuario(['arquivos.visualizar']);

        $this->getJson('/api/empresa/biblioteca', $this->h())->assertStatus(403);
    }

    public function test_criterio_6_adotar_cria_o_modelo_da_empresa(): void
    {
        $this->usuario(['modelos.visualizar', 'modelos.cadastrar']);

        $r = $this->postJson("/api/empresa/biblioteca/{$this->locacao->id}/adotar", [], $this->h())->assertOk();

        $this->assertFalse($r->json('ja_existia'));
        $this->assertDatabaseHas('modelos', [
            'empresa_id' => $this->empresa->id,
            'modelo_admin_id' => $this->locacao->id,
            'origem_versao' => '1.0',
        ]);
    }

    public function test_criterio_10_adotar_duas_vezes_avisa_e_nao_duplica(): void
    {
        $this->usuario(['modelos.visualizar', 'modelos.cadastrar']);

        $this->postJson("/api/empresa/biblioteca/{$this->locacao->id}/adotar", [], $this->h())->assertOk();
        $segunda = $this->postJson("/api/empresa/biblioteca/{$this->locacao->id}/adotar", [], $this->h())->assertOk();

        $this->assertTrue($segunda->json('ja_existia'));
        $this->assertSame(1, Modelo::where('empresa_id', $this->empresa->id)
            ->where('modelo_admin_id', $this->locacao->id)->count());
    }

    public function test_criterio_11_sem_modelos_cadastrar_nao_adota(): void
    {
        $this->usuario(['modelos.visualizar']);

        $this->postJson("/api/empresa/biblioteca/{$this->locacao->id}/adotar", [], $this->h())
            ->assertStatus(403);

        $this->assertDatabaseMissing('modelos', ['modelo_admin_id' => $this->locacao->id]);
    }

    public function test_a_vitrine_marca_o_que_ja_foi_adotado(): void
    {
        $this->usuario(['modelos.visualizar', 'modelos.cadastrar']);

        $this->postJson("/api/empresa/biblioteca/{$this->locacao->id}/adotar", [], $this->h())->assertOk();

        $itens = collect($this->getJson('/api/empresa/biblioteca', $this->h())->json('data'))->keyBy('nome');

        $this->assertTrue($itens['Contrato de Locação']['ja_adotado']);
        $this->assertNotNull($itens['Contrato de Locação']['modelo_id']);
        $this->assertFalse($itens['Termo de Consentimento']['ja_adotado']);
    }

    public function test_criterio_12_empresa_nao_alcanca_modelo_adotado_por_outra(): void
    {
        $this->usuario(['modelos.visualizar', 'modelos.cadastrar']);
        $this->postJson("/api/empresa/biblioteca/{$this->locacao->id}/adotar", [], $this->h())->assertOk();

        $outra = Empresa::forceCreate([
            'razao_social' => 'Concorrente', 'cnpj' => '83.000.000/0001-00',
            'email' => 'concorrente@exemplo.test',
        ]);
        $grupo = Grupo::forceCreate(['nome' => 'GO', 'empresa_id' => $outra->id, 'ativo' => true]);
        $grupo->habilidades()->attach(Habilidade::firstOrCreate(['nome' => 'modelos.visualizar'])->id);
        $vizinho = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $vizinho->id, 'empresa_id' => $outra->id,
            'is_owner' => false, 'grupo_id' => $grupo->id, 'ativo' => true,
        ]);
        Sanctum::actingAs($vizinho);

        $itens = collect($this->getJson('/api/empresa/biblioteca', ['X-Empresa-Id' => (string) $outra->id])->json('data'))
            ->keyBy('nome');

        $this->assertFalse($itens['Contrato de Locação']['ja_adotado']);
    }

    public function test_show_traz_detalhe_com_conteudo_html_e_marca_adocao(): void
    {
        $this->usuario(['modelos.visualizar', 'modelos.cadastrar']);

        $antes = $this->getJson("/api/empresa/biblioteca/{$this->locacao->id}", $this->h())->assertOk();
        $this->assertSame('<p>locação</p>', $antes->json('conteudo_html'));
        $this->assertArrayHasKey('partes_labels', $antes->json());
        $this->assertFalse($antes->json('ja_adotado'));
        $this->assertNull($antes->json('modelo_id'));

        $this->postJson("/api/empresa/biblioteca/{$this->locacao->id}/adotar", [], $this->h())->assertOk();

        $depois = $this->getJson("/api/empresa/biblioteca/{$this->locacao->id}", $this->h())->assertOk();
        $this->assertTrue($depois->json('ja_adotado'));
        $this->assertNotNull($depois->json('modelo_id'));
    }

    public function test_show_sem_modelos_visualizar_e_403(): void
    {
        $this->usuario(['arquivos.visualizar']);

        $this->getJson("/api/empresa/biblioteca/{$this->locacao->id}", $this->h())->assertStatus(403);
    }

    public function test_show_de_minuta_inativa_e_404(): void
    {
        $this->usuario(['modelos.visualizar']);

        $this->getJson("/api/empresa/biblioteca/{$this->inativa->id}", $this->h())->assertStatus(404);
    }

    public function test_show_de_id_inexistente_e_404(): void
    {
        $this->usuario(['modelos.visualizar']);

        $this->getJson('/api/empresa/biblioteca/999999', $this->h())->assertStatus(404);
    }

    public function test_adotar_minuta_inativa_e_404_e_nao_cria_modelo(): void
    {
        $this->usuario(['modelos.visualizar', 'modelos.cadastrar']);

        $this->postJson("/api/empresa/biblioteca/{$this->inativa->id}/adotar", [], $this->h())
            ->assertStatus(404);

        $this->assertDatabaseMissing('modelos', ['modelo_admin_id' => $this->inativa->id]);
    }

    public function test_adotar_id_inexistente_e_404(): void
    {
        $this->usuario(['modelos.visualizar', 'modelos.cadastrar']);

        $this->postJson('/api/empresa/biblioteca/999999/adotar', [], $this->h())->assertStatus(404);
    }

    /**
     * As minutas curadas da biblioteca sao .docx, e nesse tipo o `conteudo_html`
     * fica nulo de proposito. Quem so lia a coluna mostrava "pre-visualizacao
     * indisponivel" justamente nelas — que sao todas as que interessam.
     */
    public function test_show_converte_minuta_docx_em_html(): void
    {
        Storage::fake('public');
        $caminho = $this->criarDocx('minuta-curada.docx', 'Cláusula primeira do teste');

        $docx = ModeloAdmin::forceCreate([
            'nome' => 'Minuta em Word', 'categoria' => 'Imobiliários',
            'tipo_template' => 'docx', 'arquivo_docx' => $caminho,
            'conteudo_html' => null, 'versao' => '1.0', 'ativo' => true,
        ]);

        $this->usuario(['modelos.visualizar']);

        $resposta = $this->getJson("/api/empresa/biblioteca/{$docx->id}", $this->h())->assertOk();

        $this->assertStringContainsString('Cláusula primeira do teste', $resposta->json('conteudo_html'));
    }

    /**
     * Arquivo sumido nao pode derrubar a tela: a pre-visualizacao volta vazia e
     * o frontend cai no aviso de indisponivel, como antes.
     */
    public function test_show_de_docx_sem_arquivo_no_disco_devolve_conteudo_vazio(): void
    {
        Storage::fake('public');

        $orfa = ModeloAdmin::forceCreate([
            'nome' => 'Minuta sem arquivo', 'categoria' => 'Imobiliários',
            'tipo_template' => 'docx', 'arquivo_docx' => 'modelos_admin/nao-existe.docx',
            'conteudo_html' => null, 'versao' => '1.0', 'ativo' => true,
        ]);

        $this->usuario(['modelos.visualizar']);

        $this->getJson("/api/empresa/biblioteca/{$orfa->id}", $this->h())
            ->assertOk()
            ->assertJsonPath('conteudo_html', '');
    }

    private function criarDocx(string $nome, string $texto): string
    {
        $caminho = 'modelos_admin/' . $nome;
        $destino = Storage::disk('public')->path($caminho);
        @mkdir(dirname($destino), 0777, true);

        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $phpWord->addSection()->addText($texto);
        \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007')->save($destino);

        return $caminho;
    }
}
