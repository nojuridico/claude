<?php

namespace Tests\Feature\Certidoes;

use App\Models\Certidao;
use App\Models\CertidaoApontamento;
use App\Models\Empresa;
use App\Models\User;
use App\Models\UserEmpresa;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A tela de Certidões filtrava em JavaScript sobre as 20 linhas da página
 * carregada: da página 2 em diante, filtrar era ilusão. Estes testes fixam o
 * contrário -- todo filtro recorta no SERVIDOR, antes da paginação -- e mais
 * três invariantes que vinham quebradas:
 *
 * 1. O relatório PDF sai do MESMO recorte da tela (fonte única
 *    `consultaDaListagem`), com teto de linhas. Antes ele ignorava os filtros
 *    e levava a empresa inteira.
 * 2. Vencimento nulo vai para o FIM da lista. O `ORDER BY data_vencimento ASC`
 *    do MySQL põe NULL primeiro, e a página 1 virava uma parede de "-"
 *    enquanto as certidões com prazo caíam para a página 2.
 * 3. O selo de apontamento conta filhos reais. A flag
 *    `possui_apontamentos_pendencias` pode ser gravada pela IA ou pelo
 *    formulário sem que exista um apontamento -- e o selo dizia "0 APONTAM.".
 */
class ListagemTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/empresa/certidoes';

    private const RELATORIO = '/api/empresa/certidoes-relatorio-pdf';

    private Empresa $empresa;

    private User $dono;

    private Empresa $outraEmpresa;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-09-18 09:00:00'));

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Grupo Certidões',
            'cnpj' => '11.222.333/0001-44',
            'email' => 'certidoes@exemplo.test',
            'ativo' => true,
        ]);

        $this->outraEmpresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Alheia',
            'cnpj' => '55.666.777/0001-88',
            'email' => 'alheia@exemplo.test',
            'ativo' => true,
        ]);

        $this->dono = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $this->dono->id,
            'empresa_id' => $this->empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);
    }

    private function cabecalho(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    private function certidao(array $atributos = []): Certidao
    {
        return Certidao::create(array_merge([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Certidão Negativa de Débitos',
            'categoria' => 'Federal',
            'orgao_emissor' => 'Receita Federal',
            'nome_envolvidos' => null,
            'data_emissao' => null,
            'data_vencimento' => null,
            'ativa' => true,
        ], $atributos));
    }

    /** Enche a lista para empurrar o que interessa para além da página 1. */
    private function encherPagina(int $quantidade = 25): void
    {
        for ($i = 0; $i < $quantidade; $i++) {
            $this->certidao([
                'nome' => 'Certidão de rotina ' . $i,
                'categoria' => 'Municipal',
                'data_vencimento' => '2026-12-' . str_pad((string) (($i % 28) + 1), 2, '0', STR_PAD_LEFT),
            ]);
        }
    }

    public function test_busca_recorta_no_servidor_e_alcanca_alem_da_primeira_pagina(): void
    {
        Sanctum::actingAs($this->dono);

        $this->encherPagina(25);
        $agulha = $this->certidao(['nome' => 'Certidão Trabalhista do Agulha', 'categoria' => 'Trabalhista']);

        $resposta = $this->getJson(self::BASE . '?search=Agulha', $this->cabecalho())->assertOk();

        $this->assertSame(1, $resposta->json('total'));
        $this->assertSame([$agulha->id], array_column($resposta->json('data'), 'id'));
    }

    public function test_busca_alcanca_o_nome_dos_envolvidos(): void
    {
        Sanctum::actingAs($this->dono);

        $this->encherPagina(25);
        $alvo = $this->certidao([
            'nome' => 'Certidão do grupo',
            'nome_envolvidos' => 'ALFA HOLDING LTDA CNPJ 11.111.111/0001-11 | BETA PARTICIPACOES LTDA CNPJ 22.222.222/0001-22',
        ]);

        $resposta = $this->getJson(self::BASE . '?search=BETA%20PARTICIPACOES', $this->cabecalho())->assertOk();

        $this->assertSame(1, $resposta->json('total'));
        $this->assertSame([$alvo->id], array_column($resposta->json('data'), 'id'));
    }

    public function test_filtro_por_envolvido_faz_correspondencia_parcial(): void
    {
        Sanctum::actingAs($this->dono);

        $alfa = $this->certidao(['nome' => 'CND Alfa', 'nome_envolvidos' => 'ALFA HOLDING LTDA CNPJ 11.111.111/0001-11']);
        $duas = $this->certidao([
            'nome' => 'CND conjunta',
            'nome_envolvidos' => 'GAMA LTDA CNPJ 33.333.333/0001-33 | ALFA HOLDING LTDA CNPJ 11.111.111/0001-11',
        ]);
        $this->certidao(['nome' => 'CND Beta', 'nome_envolvidos' => 'BETA PARTICIPACOES LTDA CNPJ 22.222.222/0001-22']);

        $resposta = $this->getJson(self::BASE . '?envolvido=alfa+holding', $this->cabecalho())->assertOk();

        $this->assertSame(2, $resposta->json('total'));
        $ids = array_column($resposta->json('data'), 'id');
        sort($ids);
        $esperado = [$alfa->id, $duas->id];
        sort($esperado);
        $this->assertSame($esperado, $ids);
    }

    public function test_filtro_por_categoria_recorta_no_servidor(): void
    {
        Sanctum::actingAs($this->dono);

        $this->encherPagina(25);
        $alvo = $this->certidao(['nome' => 'CND Estadual', 'categoria' => 'Estadual']);

        $resposta = $this->getJson(self::BASE . '?categoria=Estadual', $this->cabecalho())->assertOk();

        $this->assertSame(1, $resposta->json('total'));
        $this->assertSame([$alvo->id], array_column($resposta->json('data'), 'id'));
    }

    public function test_chips_de_situacao_recortam_ativas_e_inativas(): void
    {
        Sanctum::actingAs($this->dono);

        $ativa = $this->certidao(['nome' => 'Vigente', 'ativa' => true]);
        $inativa = $this->certidao(['nome' => 'Arquivada', 'ativa' => false]);

        $this->assertSame(2, $this->getJson(self::BASE, $this->cabecalho())->assertOk()->json('total'));

        $so = $this->getJson(self::BASE . '?ativa=1', $this->cabecalho())->assertOk();
        $this->assertSame([$ativa->id], array_column($so->json('data'), 'id'));

        $nao = $this->getJson(self::BASE . '?ativa=0', $this->cabecalho())->assertOk();
        $this->assertSame([$inativa->id], array_column($nao->json('data'), 'id'));
    }

    public function test_faixa_de_vencimento_recorta_no_servidor(): void
    {
        Sanctum::actingAs($this->dono);

        $this->certidao(['nome' => 'Vence em janeiro', 'data_vencimento' => '2027-01-10']);
        $dentro = $this->certidao(['nome' => 'Vence em março', 'data_vencimento' => '2027-03-15']);
        $this->certidao(['nome' => 'Vence em junho', 'data_vencimento' => '2027-06-20']);
        $this->certidao(['nome' => 'Sem prazo', 'data_vencimento' => null]);

        $resposta = $this->getJson(
            self::BASE . '?vencimento_inicio=2027-03-01&vencimento_fim=2027-03-31',
            $this->cabecalho()
        )->assertOk();

        $this->assertSame(1, $resposta->json('total'));
        $this->assertSame([$dentro->id], array_column($resposta->json('data'), 'id'));
    }

    public function test_vencimento_nulo_vai_para_o_fim_da_lista(): void
    {
        Sanctum::actingAs($this->dono);

        $semPrazo = $this->certidao(['nome' => 'Sem prazo', 'data_vencimento' => null]);
        $tarde = $this->certidao(['nome' => 'Vence tarde', 'data_vencimento' => '2027-12-01']);
        $cedo = $this->certidao(['nome' => 'Vence cedo', 'data_vencimento' => '2026-10-01']);

        $resposta = $this->getJson(self::BASE, $this->cabecalho())->assertOk();

        $this->assertSame(
            [$cedo->id, $tarde->id, $semPrazo->id],
            array_column($resposta->json('data'), 'id')
        );
    }

    public function test_lista_traz_data_de_emissao_e_a_contagem_de_apontamentos(): void
    {
        Sanctum::actingAs($this->dono);

        $certidao = $this->certidao([
            'nome' => 'CND com apontamento',
            'data_emissao' => '2026-09-01',
            'data_vencimento' => '2026-12-01',
        ]);
        CertidaoApontamento::create([
            'empresa_id' => $this->empresa->id,
            'certidao_id' => $certidao->id,
            'nome' => 'Débito inscrito',
            'gravidade' => 'grave',
        ]);

        $linha = $this->getJson(self::BASE, $this->cabecalho())->assertOk()->json('data.0');

        $this->assertSame('2026-09-01', substr((string) $linha['data_emissao'], 0, 10));
        $this->assertSame(1, $linha['apontamentos_count']);
    }

    public function test_selo_de_apontamento_conta_filhos_reais_e_nao_a_flag(): void
    {
        Sanctum::actingAs($this->dono);

        // A flag existe (IA ou formulário a gravaram) mas não há apontamento:
        // a contagem tem de ser 0 para o front não desenhar "0 APONTAM.".
        $this->certidao([
            'nome' => 'Flag sem filho',
            'possui_apontamentos_pendencias' => true,
        ]);

        $linha = $this->getJson(self::BASE, $this->cabecalho())->assertOk()->json('data.0');

        $this->assertTrue($linha['possui_apontamentos_pendencias']);
        $this->assertSame(0, $linha['apontamentos_count']);

        // E o card "com apontamentos" conta o mesmo que o selo.
        $stats = $this->getJson(self::BASE . '/stats', $this->cabecalho())->assertOk();
        $this->assertSame(0, $stats->json('com_apontamentos'));
    }

    public function test_filtro_com_apontamentos_usa_a_mesma_contagem(): void
    {
        Sanctum::actingAs($this->dono);

        $this->certidao(['nome' => 'Flag sem filho', 'possui_apontamentos_pendencias' => true]);
        $comFilho = $this->certidao(['nome' => 'Com apontamento de verdade']);
        CertidaoApontamento::create([
            'empresa_id' => $this->empresa->id,
            'certidao_id' => $comFilho->id,
            'nome' => 'Pendência',
            'gravidade' => 'leve',
        ]);

        $resposta = $this->getJson(self::BASE . '?com_apontamentos=1', $this->cabecalho())->assertOk();

        $this->assertSame(1, $resposta->json('total'));
        $this->assertSame([$comFilho->id], array_column($resposta->json('data'), 'id'));
    }

    public function test_lista_de_envolvidos_distintos_faz_o_split_no_pipe(): void
    {
        Sanctum::actingAs($this->dono);

        $this->certidao([
            'nome' => 'CND conjunta',
            'nome_envolvidos' => 'ALFA HOLDING LTDA CNPJ 11.111.111/0001-11 | BETA PARTICIPACOES LTDA CNPJ 22.222.222/0001-22',
        ]);
        $this->certidao([
            'nome' => 'CND repetida',
            'nome_envolvidos' => 'alfa holding ltda cnpj 11.111.111/0001-11',
        ]);
        $this->certidao(['nome' => 'CND sem envolvido', 'nome_envolvidos' => null]);

        $envolvidos = $this->getJson(self::BASE . '/envolvidos', $this->cabecalho())
            ->assertOk()
            ->json();

        $this->assertCount(2, $envolvidos);
        $this->assertSame(
            ['ALFA HOLDING LTDA CNPJ 11.111.111/0001-11', 'BETA PARTICIPACOES LTDA CNPJ 22.222.222/0001-22'],
            $envolvidos
        );
    }

    public function test_relatorio_respeita_os_filtros_da_tela(): void
    {
        Sanctum::actingAs($this->dono);

        $this->encherPagina(25);
        $alvo = $this->certidao([
            'nome' => 'CND do envolvido procurado',
            'nome_envolvidos' => 'ALFA HOLDING LTDA CNPJ 11.111.111/0001-11',
        ]);

        $relatorio = $this->getJson(
            self::RELATORIO . '?formato=json&envolvido=ALFA',
            $this->cabecalho()
        )->assertOk();

        $this->assertSame(1, $relatorio->json('total'));
        $this->assertSame([$alvo->id], array_column($relatorio->json('linhas'), 'id'));
        $this->assertContains('Envolvido: ALFA', $relatorio->json('filtros'));
    }

    public function test_relatorio_sem_filtro_nao_mente_sobre_o_recorte(): void
    {
        Sanctum::actingAs($this->dono);

        $this->encherPagina(3);

        $relatorio = $this->getJson(self::RELATORIO . '?formato=json', $this->cabecalho())->assertOk();

        $this->assertSame(3, $relatorio->json('total'));
        $this->assertSame([], $relatorio->json('filtros'));
        $this->assertFalse($relatorio->json('truncado'));
    }

    public function test_relatorio_tem_teto_de_linhas(): void
    {
        Sanctum::actingAs($this->dono);

        $limite = 500;
        $linhas = [];
        for ($i = 0; $i < $limite + 3; $i++) {
            $linhas[] = [
                'empresa_id' => $this->empresa->id,
                'nome' => 'Certidão em massa ' . $i,
                'ativa' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        Certidao::insert($linhas);

        $relatorio = $this->getJson(self::RELATORIO . '?formato=json', $this->cabecalho())->assertOk();

        $this->assertSame($limite + 3, $relatorio->json('total'));
        $this->assertSame($limite, $relatorio->json('limite'));
        $this->assertCount($limite, $relatorio->json('linhas'));
        $this->assertTrue($relatorio->json('truncado'));
    }

    public function test_tudo_e_recortado_pela_empresa_do_contexto(): void
    {
        Sanctum::actingAs($this->dono);

        $minha = $this->certidao([
            'nome' => 'Minha certidão',
            'nome_envolvidos' => 'ALFA HOLDING LTDA CNPJ 11.111.111/0001-11',
        ]);
        Certidao::create([
            'empresa_id' => $this->outraEmpresa->id,
            'nome' => 'Certidão alheia',
            'categoria' => 'Federal',
            'nome_envolvidos' => 'OMEGA LTDA CNPJ 99.999.999/0001-99',
            'ativa' => true,
        ]);

        $lista = $this->getJson(self::BASE, $this->cabecalho())->assertOk();
        $this->assertSame([$minha->id], array_column($lista->json('data'), 'id'));

        $envolvidos = $this->getJson(self::BASE . '/envolvidos', $this->cabecalho())->assertOk()->json();
        $this->assertSame(['ALFA HOLDING LTDA CNPJ 11.111.111/0001-11'], $envolvidos);

        $relatorio = $this->getJson(self::RELATORIO . '?formato=json', $this->cabecalho())->assertOk();
        $this->assertSame([$minha->id], array_column($relatorio->json('linhas'), 'id'));
    }
}
