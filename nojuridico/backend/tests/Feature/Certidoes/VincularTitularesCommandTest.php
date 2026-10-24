<?php

namespace Tests\Feature\Certidoes;

use App\Models\Certidao;
use App\Models\Empresa;
use App\Models\Parte;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * D8 da spec de certidoes v2 -- backfill das certidões antigas, sem titular
 * estruturado. Usa os textos REAIS de `nome_envolvidos` vistos em produção
 * (seção "o problema" da spec): a mesma empresa aparece com o CNPJ completo,
 * com o sufixo inventado (DV inválido), só com a razão social, com a raiz e
 * até dentro de uma string com vários envolvidos separados por " | ".
 *
 * O que o comando tem de provar: todas as variações de uma mesma empresa
 * caem na MESMA parte; raízes diferentes caem em partes diferentes; e D4
 * (vencimento padrão) se aplica também aqui.
 */
class VincularTitularesCommandTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::forceCreate([
            'razao_social' => 'Grupo Backfill', 'cnpj' => '11.222.333/0001-44',
            'email' => 'backfill@exemplo.test', 'ativo' => true,
        ]);
    }

    private function certidao(?string $nomeEnvolvidos, array $extra = []): Certidao
    {
        return Certidao::create(array_merge([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Certidão',
            'nome_envolvidos' => $nomeEnvolvidos,
            'ativa' => true,
        ], $extra));
    }

    /** @return array<int, Certidao> as certidões na mesma ordem dos textos reais da spec. */
    private function semearCertidoesReais(): array
    {
        return [
            // Grupo 1 -- raiz 12.081.176 (uma completa válida, uma com sufixo inventado).
            $this->certidao('ESPIRITO SANTO EMPREENDIMENTO IMOBILIARIO SPE LTDA CNPJ 12.081.176/0001-02'),
            $this->certidao('ESPIRITO SANTO EMPREENDIMENTO IMOBILIARIO SPE LTDA CNPJ 12.081.176/0000-00'),

            // Grupo 2 -- raiz 50.166.848 (sufixo inventado, sem CNPJ nenhum, e completa válida com "LT" truncado).
            $this->certidao('ESPIRITO SANTO EMPREENDIMENTO IMOBILIARIO ACURUI SPE LTDA CNPJ 50.166.848/0000-00'),
            $this->certidao('ESPIRITO SANTO EMPREENDIMENTO IMOBILIARIO ACURUI SPE LTDA.'),
            $this->certidao('ESPIRITO SANTO EMPREENDIMENTO IMOBILIARIO ACURUI SPE LT CNPJ 50.166.848/0001-63'),

            // Grupo 3 -- raiz 47.792.810 (só o documento, raiz sem CNPJ completo, e dentro de uma string com vários envolvidos).
            $this->certidao('CNPJ 47.792.810/0001-91'),
            $this->certidao('DOIS CONTINENTES CONSTRUTORA E INCORPORADORA LTDA CNPJ 47.792.810'),
            $this->certidao('DOIS CONTINENTES CONSTRUTORA E INCORPORADORA LTDA CNPJ 47.792.810/0001-91 | NEW AGE PARTICIPACOES LTDA CNPJ null | SIBINELLI PARTICIPACOES LTDA CNPJ null | ANTONIO BARBERO MARTINEZ CPF 233.420.428-50 | RODRIGO LORANDI SIBINELLI CPF 149.229.658-90'),

            // Grupo 4 -- raiz própria, sozinha.
            $this->certidao('WU2 CERRO CORA EMPREENDIMENTOS IMOBILIARIOS LTDA. CNPJ 33.420.512/0001-66'),

            // Sem nenhum envolvido -- fica sem titular.
            $this->certidao(null),
        ];
    }

    public function test_variacoes_da_mesma_empresa_caem_na_mesma_parte_e_raizes_diferentes_em_partes_diferentes(): void
    {
        [$c1, $c2, $c3, $c4, $c5, $c6, $c7, $c8, $c9, $c10] = $this->semearCertidoesReais();

        $this->artisan('certidoes:vincular-titulares', ['--criar-partes' => true])
            ->assertExitCode(0);

        $frescos = fn (Certidao $c) => $c->fresh()->parte_id;

        // Grupo 1: as duas variações da mesma raiz caem na mesma parte.
        $this->assertNotNull($frescos($c1));
        $this->assertSame($frescos($c1), $frescos($c2));

        // Grupo 2: as três variações (sufixo inventado, sem CNPJ, "LT" truncado) caem na mesma parte.
        $this->assertNotNull($frescos($c3));
        $this->assertSame($frescos($c3), $frescos($c4));
        $this->assertSame($frescos($c3), $frescos($c5));

        // Grupo 3: bare CNPJ, raiz com nome, e primeiro segmento de uma string multi-parte -- mesma parte.
        $this->assertNotNull($frescos($c6));
        $this->assertSame($frescos($c6), $frescos($c7));
        $this->assertSame($frescos($c6), $frescos($c8));

        // Grupo 4: raiz própria.
        $this->assertNotNull($frescos($c9));

        // Sem nome_envolvidos: continua sem titular.
        $this->assertNull($frescos($c10));

        // Raízes diferentes -> partes diferentes.
        $ids = [$frescos($c1), $frescos($c3), $frescos($c6), $frescos($c9)];
        $this->assertSame(4, count(array_unique($ids)), 'cada raiz devia ter virado uma parte distinta');

        // Exatamente 4 partes criadas para esta empresa (nenhuma duplicada por variação).
        $this->assertSame(4, Parte::where('empresa_id', $this->empresa->id)->count());

        // O CNPJ completo e válido que aparece depois (item 5, "LT" truncado)
        // atualiza o documento da parte que só tinha a raiz (item 3) -- D8.
        $parteGrupo2 = Parte::findOrFail($frescos($c3));
        $this->assertSame('50.166.848/0001-63', $parteGrupo2->documento);

        // A parte do grupo 3 nasceu de "CNPJ 47.792.810/0001-91" (sem nome);
        // a certidao seguinte da mesma raiz traz o nome e completa a parte.
        $this->assertSame('DOIS CONTINENTES CONSTRUTORA E INCORPORADORA LTDA', Parte::findOrFail($frescos($c6))->razao_social);
    }

    public function test_dry_run_nao_grava_nada(): void
    {
        [$c1, $c2] = $this->semearCertidoesReais();

        $this->artisan('certidoes:vincular-titulares', ['--criar-partes' => true, '--dry-run' => true])
            ->assertExitCode(0);

        $this->assertNull($c1->fresh()->parte_id);
        $this->assertNull($c2->fresh()->parte_id);
        $this->assertSame(0, Parte::where('empresa_id', $this->empresa->id)->count());
    }

    public function test_sem_criar_partes_so_vincula_o_que_ja_existe(): void
    {
        $parteExistente = Parte::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'pj',
            'razao_social' => 'Espirito Santo Empreendimento Imobiliario SPE Ltda',
            'documento' => '12.081.176/0001-02', 'ativo' => true,
        ]);

        [$c1, $c2, $c3] = $this->semearCertidoesReais();

        // Sem --criar-partes: casos que não têm parte pré-existente ficam sem titular.
        $this->artisan('certidoes:vincular-titulares')->assertExitCode(0);

        $this->assertSame($parteExistente->id, $c1->fresh()->parte_id);
        $this->assertSame($parteExistente->id, $c2->fresh()->parte_id); // pela raiz
        $this->assertNull($c3->fresh()->parte_id); // raiz sem parte pré-existente -- sem --criar-partes, fica sem titular.
        $this->assertSame(1, Parte::where('empresa_id', $this->empresa->id)->count());
    }

    public function test_e_idempotente(): void
    {
        $this->semearCertidoesReais();

        $this->artisan('certidoes:vincular-titulares', ['--criar-partes' => true])->assertExitCode(0);
        $totalPartesPrimeiraRodada = Parte::where('empresa_id', $this->empresa->id)->count();

        $this->artisan('certidoes:vincular-titulares', ['--criar-partes' => true])->assertExitCode(0);
        $totalPartesSegundaRodada = Parte::where('empresa_id', $this->empresa->id)->count();

        $this->assertSame($totalPartesPrimeiraRodada, $totalPartesSegundaRodada);
    }

    public function test_respeita_o_filtro_por_empresa(): void
    {
        $outraEmpresa = Empresa::forceCreate([
            'razao_social' => 'Outra Empresa Backfill', 'cnpj' => '99.888.777/0001-11',
            'email' => 'outra-backfill@exemplo.test', 'ativo' => true,
        ]);
        $certidaoAlheia = Certidao::create([
            'empresa_id' => $outraEmpresa->id, 'nome' => 'CND alheia',
            'nome_envolvidos' => 'QUALQUER EMPRESA LTDA CNPJ 11.444.777/0001-61',
            'ativa' => true,
        ]);
        [$c1] = $this->semearCertidoesReais();

        $this->artisan('certidoes:vincular-titulares', [
            '--empresa' => $this->empresa->id,
            '--criar-partes' => true,
        ])->assertExitCode(0);

        $this->assertNotNull($c1->fresh()->parte_id);
        $this->assertNull($certidaoAlheia->fresh()->parte_id);
    }

    public function test_d4_no_backfill_vencimento_nulo_com_emissao_estima_30_dias(): void
    {
        $certidao = $this->certidao(null, [
            'data_emissao' => '2026-08-01',
            'data_vencimento' => null,
            'vencimento_estimado' => false,
        ]);

        $this->artisan('certidoes:vincular-titulares')->assertExitCode(0);

        $fresca = $certidao->fresh();
        $this->assertSame('2026-08-31', $fresca->data_vencimento->toDateString());
        $this->assertTrue($fresca->vencimento_estimado);
    }
}
