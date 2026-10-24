<?php

namespace Tests\Feature\Societario;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Parte;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Societario\OrganogramaService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tarefa 5 da fatia B: o organograma societario.
 *
 * Cobre os criterios 14 (participacao indireta pelo produto dos percentuais,
 * somando caminhos distintos, com guarda de ciclo), 15 (data de referencia
 * reconstroi as arestas pela posicao na data e nao mostra sociedade que ainda
 * nao existia) e 16 (o card da sociedade traz capital, socios, administradores,
 * pendencias e proxima obrigacao; `raiz` restringe ao subgrafo que ela
 * controla), alem do gate `societario.visualizar`, do 404 de raiz alheia, do
 * `null` explicito das pendencias em data passada e do custo em consultas.
 */
class OrganogramaTest extends TestCase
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

    private function criarParte(Empresa $empresa, string $tipo, string $nome): Parte
    {
        $this->seq++;

        return Parte::forceCreate([
            'empresa_id' => $empresa->id,
            'tipo' => $tipo,
            'documento' => sprintf('%011d', 10000000000 + $this->seq),
            'razao_social' => $nome,
        ]);
    }

    /**
     * Sociedade ja constituida ha muito tempo: sem `data_constituicao` o
     * organograma cai no `created_at`, que nos testes e agora -- e nenhuma
     * data passada acharia a sociedade.
     */
    private function criarSociedade(Empresa $empresa, string $nome, array $extra = []): Sociedade
    {
        $parte = $this->criarParte($empresa, 'pj', $nome);

        return Sociedade::create([
            'empresa_id' => $empresa->id,
            'parte_id' => $parte->id,
            'tipo_societario' => Sociedade::TIPO_LTDA,
            'data_constituicao' => '2015-01-01',
            'capital_social' => 100000.00,
            'capital_integralizado' => 100000.00,
            ...$extra,
        ]);
    }

    private function participacao(Sociedade $s, Parte $socio, string $percentual, array $extra = []): ParticipacaoSocietaria
    {
        return ParticipacaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'socio_parte_id' => $socio->id,
            'percentual' => $percentual,
            'quantidade_quotas' => 100,
            'data_inicio' => '2016-01-01',
            ...$extra,
        ]);
    }

    private function administracao(Sociedade $s, Parte $pessoa, array $extra = []): AdministracaoSocietaria
    {
        return AdministracaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'pessoa_parte_id' => $pessoa->id,
            'cargo' => AdministracaoSocietaria::CARGO_ADMINISTRADOR,
            'data_inicio' => '2016-01-01',
            ...$extra,
        ]);
    }

    private function obrigacao(Sociedade $s, string $titulo, string $dataLimite, array $extra = []): ObrigacaoSocietaria
    {
        return ObrigacaoSocietaria::create([
            'empresa_id' => $s->empresa_id,
            'sociedade_id' => $s->id,
            'tipo' => ObrigacaoSocietaria::TIPO_ASSEMBLEIA,
            'titulo' => $titulo,
            'data_limite' => $dataLimite,
            ...$extra,
        ]);
    }

    private function organograma(Empresa $empresa, array $query = [])
    {
        $url = self::BASE.'/organograma'.($query ? '?'.http_build_query($query) : '');

        return $this->getJson($url, $this->cabecalho($empresa));
    }

    /** Acha o no pelo id no payload devolvido. */
    private function no(array $corpo, string $id): ?array
    {
        foreach ($corpo['nos'] as $no) {
            if ($no['id'] === $id) {
                return $no;
            }
        }

        return null;
    }

    private function idsDosNos(array $corpo): array
    {
        $ids = array_column($corpo['nos'], 'id');
        sort($ids);

        return $ids;
    }

    /** As arestas como "de>para=percentual", ordenadas -- comparacao legivel. */
    private function arestasSimples(array $corpo): array
    {
        $arestas = array_map(
            fn (array $a) => "{$a['de']}>{$a['para']}={$a['percentual_direto']}",
            $corpo['arestas']
        );
        sort($arestas);

        return $arestas;
    }

    /** As indiretas como "de>para=percentual", ordenadas. */
    private function indiretasSimples(array $corpo): array
    {
        $indiretas = array_map(
            fn (array $i) => "{$i['de']}>{$i['para']}={$i['percentual']}",
            $corpo['indiretas']
        );
        sort($indiretas);

        return $indiretas;
    }

    // ---------------------------------------------------------------- gates

    public function test_organograma_sem_visualizar_recebe_403(): void
    {
        $empresa = $this->criarEmpresa();
        Sanctum::actingAs($this->usuarioCom($empresa, ['partes.visualizar']));

        $this->organograma($empresa)
            ->assertStatus(403)
            ->assertJsonPath('habilidade', 'societario.visualizar');
    }

    public function test_visualizar_basta_para_ver_o_organograma(): void
    {
        $empresa = $this->criarEmpresa();
        $this->criarSociedade($empresa, 'Alfa Ltda');
        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar']));

        $this->organograma($empresa)->assertStatus(200);
    }

    public function test_raiz_de_outra_empresa_devolve_404(): void
    {
        $empresa = $this->criarEmpresa();
        $outra = $this->criarEmpresa();
        $alheia = $this->criarSociedade($outra, 'Alheia Ltda');
        $this->comoOwner($empresa);

        $this->organograma($empresa, ['raiz' => $alheia->id])
            ->assertStatus(404);
    }

    public function test_data_em_formato_invalido_devolve_422(): void
    {
        $empresa = $this->criarEmpresa();
        $this->comoOwner($empresa);

        $this->organograma($empresa, ['data' => '30/04/2027'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('data');
    }

    public function test_raiz_nao_numerica_devolve_422(): void
    {
        $empresa = $this->criarEmpresa();
        $this->comoOwner($empresa);

        $this->organograma($empresa, ['raiz' => 'abc'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('raiz');
    }

    // ------------------------------------------- criterio 14: indiretas

    /** Criterio 14: A 80% de B, B 70% de C => indireta A->C = 56.0000. */
    public function test_participacao_indireta_e_o_produto_dos_percentuais(): void
    {
        $empresa = $this->criarEmpresa();
        $a = $this->criarSociedade($empresa, 'A Holding');
        $b = $this->criarSociedade($empresa, 'B Ltda');
        $c = $this->criarSociedade($empresa, 'C Ltda');
        $this->participacao($b, $a->parte, '80');
        $this->participacao($c, $b->parte, '70');
        $this->comoOwner($empresa);

        $corpo = $this->organograma($empresa)->assertStatus(200)->json();

        $this->assertSame([
            "s:{$a->id}>s:{$b->id}=80.0000",
            "s:{$b->id}>s:{$c->id}=70.0000",
        ], $this->arestasSimples($corpo));

        $this->assertSame(["s:{$a->id}>s:{$c->id}=56.0000"], $this->indiretasSimples($corpo));
    }

    /** Dois caminhos distintos ate o mesmo destino somam. */
    public function test_caminhos_distintos_somam_no_mesmo_destino(): void
    {
        $empresa = $this->criarEmpresa();
        $a = $this->criarSociedade($empresa, 'A Holding');
        $b = $this->criarSociedade($empresa, 'B Ltda');
        $c = $this->criarSociedade($empresa, 'C Ltda');
        $d = $this->criarSociedade($empresa, 'D Ltda');
        // A -> B (50%) -> D (40%)  e  A -> C (50%) -> D (60%)
        $this->participacao($b, $a->parte, '50');
        $this->participacao($c, $a->parte, '50');
        $this->participacao($d, $b->parte, '40');
        $this->participacao($d, $c->parte, '60');
        $this->comoOwner($empresa);

        $corpo = $this->organograma($empresa)->assertStatus(200)->json();

        // 50% x 40% + 50% x 60% = 20% + 30% = 50%
        $this->assertContains("s:{$a->id}>s:{$d->id}=50.0000", $this->indiretasSimples($corpo));
    }

    /** Criterio 14: ciclo A->B->A nao trava a montagem nem infla os numeros. */
    public function test_ciclo_nao_trava_nem_infla_a_indireta(): void
    {
        $empresa = $this->criarEmpresa();
        $a = $this->criarSociedade($empresa, 'A Holding');
        $b = $this->criarSociedade($empresa, 'B Ltda');
        $this->participacao($b, $a->parte, '100');
        $this->participacao($a, $b->parte, '100');
        $this->comoOwner($empresa);

        $corpo = $this->organograma($empresa)->assertStatus(200)->json();

        $this->assertCount(2, $corpo['arestas']);
        // Nenhum caminho de 2+ saltos sobrevive a guarda de ciclo.
        $this->assertSame([], $corpo['indiretas']);
    }

    /** Ciclo mais longo: a volta e cortada, o trecho valido continua valendo. */
    public function test_ciclo_de_tres_mantem_os_trechos_validos(): void
    {
        $empresa = $this->criarEmpresa();
        $a = $this->criarSociedade($empresa, 'A Holding');
        $b = $this->criarSociedade($empresa, 'B Ltda');
        $c = $this->criarSociedade($empresa, 'C Ltda');
        $this->participacao($b, $a->parte, '50');
        $this->participacao($c, $b->parte, '40');
        $this->participacao($a, $c->parte, '100');
        $this->comoOwner($empresa);

        $corpo = $this->organograma($empresa)->assertStatus(200)->json();

        $this->assertSame([
            "s:{$a->id}>s:{$c->id}=20.0000",
            "s:{$b->id}>s:{$a->id}=40.0000",
            "s:{$c->id}>s:{$b->id}=50.0000",
        ], $this->indiretasSimples($corpo));

        foreach ($corpo['indiretas'] as $indireta) {
            $this->assertNotSame($indireta['de'], $indireta['para'], 'ninguem participa de si mesmo');
        }
    }

    /** A unidade do calculo, sem HTTP: profundidade maxima de 10 saltos. */
    public function test_indiretas_param_na_profundidade_maxima(): void
    {
        $arestas = [];
        for ($i = 1; $i <= 12; $i++) {
            $arestas[] = [
                'de' => "s:{$i}",
                'para' => 's:'.($i + 1),
                'percentual_direto' => '100.0000',
                'quotas' => null,
            ];
        }

        $indiretas = OrganogramaService::indiretas($arestas);
        $destinos = [];
        foreach ($indiretas as $i) {
            if ($i['de'] === 's:1') {
                $destinos[] = $i['para'];
            }
        }

        // A partir de s:1 a cadeia vai ate s:11 (10 saltos) e para ali.
        $this->assertContains('s:11', $destinos);
        $this->assertNotContains('s:12', $destinos);
        $this->assertNotContains('s:13', $destinos);
    }

    /**
     * Dizima: tres socios em 33,3333% e o motivo de a conta ser em bcmath.
     *
     * 33,3333% de 33,3333% da 11,1110888889% -- a quarta casa arredonda para
     * 11,1111 e mais nada. Em float o produto encadeado acumularia erro
     * justamente ali, na casa que a tela mostra.
     */
    public function test_dizima_nao_perde_precisao_no_encadeamento(): void
    {
        $aresta = fn (int $de, int $para) => [
            'de' => "s:{$de}",
            'para' => "s:{$para}",
            'percentual_direto' => '33.3333',
            'quotas' => null,
        ];

        $indiretas = OrganogramaService::indiretas([$aresta(1, 2), $aresta(2, 3), $aresta(3, 4)]);
        $por = [];
        foreach ($indiretas as $i) {
            $por["{$i['de']}>{$i['para']}"] = $i['percentual'];
        }

        $this->assertSame('11.1111', $por['s:1>s:3'] ?? null, 'dois saltos');
        $this->assertSame('3.7037', $por['s:1>s:4'] ?? null, 'tres saltos');

        // Tres caminhos identicos de dois saltos somam de volta a dizima
        // inteira: 3 x 11,1110888889% = 33,3332666667% -> 33,3333.
        $tresCaminhos = OrganogramaService::indiretas([
            $aresta(1, 2), $aresta(1, 3), $aresta(1, 4),
            $aresta(2, 9), $aresta(3, 9), $aresta(4, 9),
        ]);
        $ate9 = null;
        foreach ($tresCaminhos as $i) {
            if ($i['de'] === 's:1' && $i['para'] === 's:9') {
                $ate9 = $i['percentual'];
            }
        }

        $this->assertSame('33.3333', $ate9);
    }

    // -------------------------------------- criterio 15: data de referencia

    /** Criterio 15: sociedade constituida depois da data nao aparece. */
    public function test_sociedade_ainda_nao_constituida_nao_aparece_na_data(): void
    {
        $empresa = $this->criarEmpresa();
        $antiga = $this->criarSociedade($empresa, 'Antiga Ltda', ['data_constituicao' => '2015-01-01']);
        $nova = $this->criarSociedade($empresa, 'Nova Ltda', ['data_constituicao' => '2025-06-01']);
        $this->participacao($nova, $antiga->parte, '100', ['data_inicio' => '2025-06-01']);
        $this->comoOwner($empresa);

        $emedois = $this->organograma($empresa, ['data' => '2022-06-01'])->assertStatus(200)->json();
        $this->assertSame(["s:{$antiga->id}"], $this->idsDosNos($emedois));
        $this->assertSame([], $emedois['arestas']);
        $this->assertSame('2022-06-01', $emedois['data_referencia']);

        $hoje = $this->organograma($empresa)->assertStatus(200)->json();
        $this->assertContains("s:{$nova->id}", $this->idsDosNos($hoje));
        $this->assertSame(["s:{$antiga->id}>s:{$nova->id}=100.0000"], $this->arestasSimples($hoje));
    }

    /** Criterio 15: as arestas sao a posicao na data, nao a de hoje. */
    public function test_arestas_reconstroem_a_posicao_na_data_passada(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda');
        $antigo = $this->criarParte($empresa, 'pf', 'Socio Antigo');
        $novo = $this->criarParte($empresa, 'pf', 'Socio Novo');
        $this->participacao($alfa, $antigo, '100', [
            'data_inicio' => '2016-01-01',
            'data_fim' => '2023-01-01',
            'status' => ParticipacaoSocietaria::STATUS_ENCERRADA,
        ]);
        $this->participacao($alfa, $novo, '100', ['data_inicio' => '2023-01-01']);
        $this->comoOwner($empresa);

        $antes = $this->organograma($empresa, ['data' => '2022-06-01'])->assertStatus(200)->json();
        $this->assertSame(["p:{$antigo->id}>s:{$alfa->id}=100.0000"], $this->arestasSimples($antes));
        $this->assertContains("p:{$antigo->id}", $this->idsDosNos($antes));
        $this->assertNotContains("p:{$novo->id}", $this->idsDosNos($antes));

        $agora = $this->organograma($empresa)->assertStatus(200)->json();
        $this->assertSame(["p:{$novo->id}>s:{$alfa->id}=100.0000"], $this->arestasSimples($agora));
    }

    /** Uma sociedade que tambem e socia entra como no de sociedade, nunca duplicada. */
    public function test_sociedade_socia_nao_vira_no_de_pessoa(): void
    {
        $empresa = $this->criarEmpresa();
        $holding = $this->criarSociedade($empresa, 'Holding SA');
        $operacional = $this->criarSociedade($empresa, 'Operacional Ltda');
        $this->participacao($operacional, $holding->parte, '100');
        $this->comoOwner($empresa);

        $corpo = $this->organograma($empresa)->assertStatus(200)->json();

        $this->assertSame(["s:{$holding->id}", "s:{$operacional->id}"], $this->idsDosNos($corpo));
        $this->assertNull($this->no($corpo, "p:{$holding->parte_id}"));
        $this->assertSame('sociedade', $this->no($corpo, "s:{$holding->id}")['tipo']);
    }

    /** Sociedade inativa nao entra no organograma; a aresta dela vira no de pessoa. */
    public function test_sociedade_inativa_fica_fora_dos_nos(): void
    {
        $empresa = $this->criarEmpresa();
        $ativa = $this->criarSociedade($empresa, 'Ativa Ltda');
        $baixada = $this->criarSociedade($empresa, 'Baixada Ltda', ['status' => Sociedade::STATUS_INATIVA]);
        $this->participacao($ativa, $baixada->parte, '100');
        $this->comoOwner($empresa);

        $corpo = $this->organograma($empresa)->assertStatus(200)->json();

        $this->assertNull($this->no($corpo, "s:{$baixada->id}"));
        $this->assertSame(["p:{$baixada->parte_id}>s:{$ativa->id}=100.0000"], $this->arestasSimples($corpo));

        // Marcada: e uma EMPRESA fora da estrutura, nao uma pessoa fisica.
        $no = $this->no($corpo, "p:{$baixada->parte_id}");
        $this->assertTrue($no['eh_sociedade_fora_do_grafo']);
        $this->assertSame($baixada->id, $no['sociedade_id']);
    }

    /**
     * A mesma marca no outro motivo de exclusao: a socia ainda nao existia na
     * data consultada. E a pessoa fisica de verdade continua sem as duas
     * chaves -- e assim que a tela distingue as duas caixas.
     */
    public function test_socia_ainda_nao_constituida_vira_no_marcado_e_pf_nao(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda');
        $recente = $this->criarSociedade($empresa, 'Recente Ltda', ['data_constituicao' => '2025-06-01']);
        $pessoa = $this->criarParte($empresa, 'pf', 'Socia Fisica');
        $this->participacao($alfa, $recente->parte, '70', ['data_inicio' => '2016-01-01']);
        $this->participacao($alfa, $pessoa, '30');
        $this->comoOwner($empresa);

        $corpo = $this->organograma($empresa, ['data' => '2022-06-01'])->assertStatus(200)->json();

        $this->assertNull($this->no($corpo, "s:{$recente->id}"), 'ainda nao constituida em 2022');

        $marcado = $this->no($corpo, "p:{$recente->parte_id}");
        $this->assertSame('pessoa', $marcado['tipo']);
        $this->assertTrue($marcado['eh_sociedade_fora_do_grafo']);
        $this->assertSame($recente->id, $marcado['sociedade_id']);

        $fisica = $this->no($corpo, "p:{$pessoa->id}");
        $this->assertArrayNotHasKey('eh_sociedade_fora_do_grafo', $fisica);
        $this->assertArrayNotHasKey('sociedade_id', $fisica);
    }

    // ------------------------------------------------- criterio 16: o card

    /** Criterio 16: o card da sociedade traz tudo que a tela mostra. */
    public function test_card_da_sociedade_traz_capital_socios_administradores_e_obrigacoes(): void
    {
        Carbon::setTestNow('2026-09-03 10:00:00');
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda');
        $socioUm = $this->criarParte($empresa, 'pf', 'Socio Um');
        $socioDois = $this->criarParte($empresa, 'pf', 'Socio Dois');
        $this->participacao($alfa, $socioUm, '60');
        $this->participacao($alfa, $socioDois, '40');
        $this->administracao($alfa, $socioUm, ['cargo' => AdministracaoSocietaria::CARGO_DIRETOR]);
        // Duas abertas (uma vencida => critica) e uma concluida, que nao conta.
        $atrasada = $this->obrigacao($alfa, 'Assembleia atrasada', '2026-08-01');
        $this->obrigacao($alfa, 'Aprovacao de Contas 2026', '2027-04-30');
        $this->obrigacao($alfa, 'Ja resolvida', '2026-07-01', [
            'status' => ObrigacaoSocietaria::STATUS_CONCLUIDA,
        ]);
        $this->comoOwner($empresa);

        $corpo = $this->organograma($empresa)->assertStatus(200)->json();
        $no = $this->no($corpo, "s:{$alfa->id}");

        $this->assertSame('sociedade', $no['tipo']);
        $this->assertSame('Alfa Ltda', $no['nome']);
        $this->assertSame($alfa->parte->documento, $no['documento']);
        $this->assertSame('100000.00', $no['capital_social']);
        $this->assertSame(2, $no['qtd_socios']);
        $this->assertSame([['nome' => 'Socio Um', 'cargo' => AdministracaoSocietaria::CARGO_DIRETOR]], $no['administradores']);
        $this->assertSame(['total' => 2, 'criticas' => 1], $no['pendencias']);
        // O `id` e o que o card usa para linkar `/societario/obrigacoes/{id}`.
        $this->assertSame([
            'id' => $atrasada->id,
            'titulo' => 'Assembleia atrasada',
            'data_limite' => '2026-08-01',
        ], $no['proxima_obrigacao']);

        // O no de pessoa e enxuto: identidade, nada de card de sociedade.
        $pessoa = $this->no($corpo, "p:{$socioUm->id}");
        $this->assertSame('pessoa', $pessoa['tipo']);
        $this->assertSame('Socio Um', $pessoa['nome']);
        $this->assertArrayNotHasKey('capital_social', $pessoa);
    }

    /** Pendencias em data passada sao `null` -- nao zero: nao se aplicam. */
    public function test_pendencias_sao_null_em_data_passada(): void
    {
        Carbon::setTestNow('2026-09-03 10:00:00');
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda');
        $this->obrigacao($alfa, 'Assembleia atrasada', '2026-08-01');
        $this->comoOwner($empresa);

        $corpo = $this->organograma($empresa, ['data' => '2022-06-01'])->assertStatus(200)->json();
        $no = $this->no($corpo, "s:{$alfa->id}");

        $this->assertArrayHasKey('pendencias', $no);
        $this->assertNull($no['pendencias']);
        $this->assertNull($no['proxima_obrigacao']);
    }

    /** Criterio 16: `raiz` restringe ao subgrafo que a sociedade controla. */
    public function test_raiz_restringe_ao_subgrafo_descendente(): void
    {
        $empresa = $this->criarEmpresa();
        $a = $this->criarSociedade($empresa, 'A Holding');
        $b = $this->criarSociedade($empresa, 'B Ltda');
        $c = $this->criarSociedade($empresa, 'C Ltda');
        $fora = $this->criarSociedade($empresa, 'Fora Ltda');
        $pessoaDeA = $this->criarParte($empresa, 'pf', 'Dono da A');
        $pessoaDeB = $this->criarParte($empresa, 'pf', 'Outro socio da B');
        $this->participacao($a, $pessoaDeA, '100');
        $this->participacao($b, $a->parte, '80');
        $this->participacao($b, $pessoaDeB, '20');
        $this->participacao($c, $b->parte, '70');
        $this->participacao($fora, $pessoaDeA, '100');
        $this->comoOwner($empresa);

        $corpo = $this->organograma($empresa, ['raiz' => $b->id])->assertStatus(200)->json();

        // So o que B controla, descendo: nem a A (que a controla), nem os
        // socios diretos dela, nem a sociedade sem ligacao.
        $this->assertSame(["s:{$b->id}", "s:{$c->id}"], $this->idsDosNos($corpo));
        $this->assertSame(["s:{$b->id}>s:{$c->id}=70.0000"], $this->arestasSimples($corpo));
        $this->assertSame([], $corpo['indiretas']);

        // Sem raiz, o grafo inteiro continua la.
        $inteiro = $this->organograma($empresa)->assertStatus(200)->json();
        $this->assertCount(6, $inteiro['nos']);
        $this->assertContains("s:{$a->id}>s:{$c->id}=56.0000", $this->indiretasSimples($inteiro));
    }

    /** Raiz da propria empresa mas ainda nao constituida na data: grafo vazio, nao 404. */
    public function test_raiz_nao_constituida_na_data_devolve_grafo_vazio(): void
    {
        $empresa = $this->criarEmpresa();
        $nova = $this->criarSociedade($empresa, 'Nova Ltda', ['data_constituicao' => '2025-06-01']);
        $this->comoOwner($empresa);

        $corpo = $this->organograma($empresa, ['data' => '2022-06-01', 'raiz' => $nova->id])
            ->assertStatus(200)->json();

        $this->assertSame([], $corpo['nos']);
        $this->assertSame([], $corpo['arestas']);
        $this->assertSame([], $corpo['indiretas']);
    }

    /** Sociedade de outra empresa nunca entra no organograma. */
    public function test_organograma_nao_vaza_sociedade_de_outra_empresa(): void
    {
        $empresa = $this->criarEmpresa();
        $outra = $this->criarEmpresa();
        $minha = $this->criarSociedade($empresa, 'Minha Ltda');
        $alheia = $this->criarSociedade($outra, 'Alheia Ltda');
        $this->comoOwner($empresa);

        $corpo = $this->organograma($empresa)->assertStatus(200)->json();

        $this->assertSame(["s:{$minha->id}"], $this->idsDosNos($corpo));
        $this->assertNull($this->no($corpo, "s:{$alheia->id}"));
    }

    // ------------------------------------------------------------- custo

    /**
     * O custo cresce com a quantidade de SOCIEDADES (uma posicao na data por
     * sociedade, decisao desta fatia), nunca com a quantidade de ARESTAS: as
     * pessoas do quadro, as pendencias e as proximas obrigacoes saem em lote.
     * Se alguem trocar isso por acesso preguicoso, este teste cai antes do
     * cliente sentir.
     */
    public function test_o_organograma_nao_cresce_em_consultas_por_aresta(): void
    {
        $consultas = function (int $porSociedade): int {
            $empresa = $this->criarEmpresa();
            $anterior = null;

            for ($i = 0; $i < 5; $i++) {
                $sociedade = $this->criarSociedade($empresa, "Sociedade {$this->seq}");

                if ($anterior) {
                    $this->participacao($sociedade, $anterior->parte, '60');
                }

                for ($j = 0; $j < $porSociedade; $j++) {
                    $this->participacao($sociedade, $this->criarParte($empresa, 'pf', "Socio {$this->seq}"), '5');
                    $this->administracao($sociedade, $this->criarParte($empresa, 'pf', "Admin {$this->seq}"));
                    $this->obrigacao($sociedade, "Obrigacao {$this->seq}", '2027-04-30');
                }

                $anterior = $sociedade;
            }

            $this->comoOwner($empresa);

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->organograma($empresa)->assertStatus(200);
            $total = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $total;
        };

        // Os dois cenarios tem a MESMA forma (toda sociedade com socio, admin e
        // obrigacao): so muda a quantidade. Comecar do zero mediria o atalho do
        // Eloquent, que nao dispara eager load de colecao vazia.
        $magro = $consultas(1);
        $gordo = $consultas(6);

        $this->assertSame($magro, $gordo, 'as arestas saem em lote, nao uma consulta por socio');
        $this->assertLessThanOrEqual(30, $gordo, "organograma em {$gordo} consultas");
    }
}
