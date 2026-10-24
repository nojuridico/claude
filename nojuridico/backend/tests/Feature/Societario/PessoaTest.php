<?php

namespace Tests\Feature\Societario;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Habilidade;
use App\Models\Parte;
use App\Models\Procuracao;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\Societario\PapeisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tarefa 6 da fatia A: Pessoas (secao 7).
 *
 * A base unica de pessoas E a tabela `partes` -- nao existe tabela de pessoas
 * do societario. Os papeis (socio, administrador, diretor, conselheiro,
 * representante, procurador) sao DERIVADOS das relacoes vigentes; nenhuma
 * coluna os guarda, entao mudar uma participacao muda o papel na hora.
 *
 * Cobre os criterios 6 (ficha da pessoa com sociedades, percentual vigente,
 * cargos e atos relacionados; papeis derivados corretos) e 4 (a sociedade que
 * participa de outra aparece na lista de pessoas como PJ com papel socio).
 */
class PessoaTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private const BASE = '/api/empresa/societario';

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

    private function owner(Empresa $empresa): User
    {
        $user = User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
        UserEmpresa::forceCreate([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'is_owner' => true,
            'ativo' => true,
        ]);

        return $user;
    }

    private function cabecalho(Empresa $empresa): array
    {
        return ['X-Empresa-Id' => (string) $empresa->id];
    }

    private function criarParte(Empresa $empresa, string $tipo, string $nome, string $documento, array $extra = []): Parte
    {
        return Parte::forceCreate(array_merge([
            'empresa_id' => $empresa->id,
            'tipo' => $tipo,
            'documento' => $documento,
            'razao_social' => $nome,
        ], $extra));
    }

    private function criarSociedade(Empresa $empresa, string $nome, string $documento): Sociedade
    {
        $parte = $this->criarParte($empresa, 'pj', $nome, $documento);

        return Sociedade::create([
            'empresa_id' => $empresa->id,
            'parte_id' => $parte->id,
            'tipo_societario' => Sociedade::TIPO_LTDA,
            'capital_social' => 100000.00,
            'capital_integralizado' => 100000.00,
        ]);
    }

    private function criarAto(Sociedade $sociedade, string $tipo = AtoSocietario::TIPO_ALTERACAO_CONTRATUAL, ?string $dataRegistro = null): AtoSocietario
    {
        return AtoSocietario::create([
            'empresa_id' => $sociedade->empresa_id,
            'sociedade_id' => $sociedade->id,
            'tipo_ato' => $tipo,
            'titulo' => 'Ato de teste',
            'status' => AtoSocietario::STATUS_REGISTRADO,
            'data_registro' => $dataRegistro,
        ]);
    }

    private function criarParticipacao(Sociedade $sociedade, Parte $socio, array $dados = []): ParticipacaoSocietaria
    {
        return ParticipacaoSocietaria::create(array_merge([
            'empresa_id' => $sociedade->empresa_id,
            'sociedade_id' => $sociedade->id,
            'socio_parte_id' => $socio->id,
            'percentual' => 100,
            'data_inicio' => '2020-01-01',
        ], $dados));
    }

    private function criarAdministracao(Sociedade $sociedade, Parte $pessoa, string $cargo, array $dados = []): AdministracaoSocietaria
    {
        return AdministracaoSocietaria::create(array_merge([
            'empresa_id' => $sociedade->empresa_id,
            'sociedade_id' => $sociedade->id,
            'pessoa_parte_id' => $pessoa->id,
            'cargo' => $cargo,
            'data_inicio' => '2020-01-01',
        ], $dados));
    }

    private function comoOwner(Empresa $empresa): void
    {
        Sanctum::actingAs($this->owner($empresa));
    }

    // ------------------------------------------------- papeis derivados (service)

    public function test_papeis_sao_derivados_das_relacoes_vigentes_na_ordem_fixa(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $joao = $this->criarParte($empresa, 'pf', 'Joao Silva', '12345678901');

        $this->assertSame([], PapeisService::papeis($joao));

        $this->criarAdministracao($alfa, $joao, AdministracaoSocietaria::CARGO_DIRETOR);
        $this->criarParticipacao($alfa, $joao, ['percentual' => 60]);

        // Ordem fixa da coordenacao, independente da ordem de criacao.
        $this->assertSame(['socio', 'diretor'], PapeisService::papeis($joao->fresh()));
    }

    public function test_cada_cargo_vira_o_papel_combinado_e_sem_duplicatas(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');

        $mapa = [
            AdministracaoSocietaria::CARGO_ADMINISTRADOR => 'administrador',
            AdministracaoSocietaria::CARGO_OUTRO => 'administrador',
            AdministracaoSocietaria::CARGO_DIRETOR => 'diretor',
            AdministracaoSocietaria::CARGO_DIRETOR_PRESIDENTE => 'diretor',
            AdministracaoSocietaria::CARGO_CONSELHEIRO => 'conselheiro',
            AdministracaoSocietaria::CARGO_PRESIDENTE_CONSELHO => 'conselheiro',
            AdministracaoSocietaria::CARGO_PROCURADOR => 'procurador',
        ];

        $i = 0;
        foreach ($mapa as $cargo => $papel) {
            $i++;
            $pessoa = $this->criarParte($empresa, 'pf', "Pessoa {$i}", "0000000000{$i}");
            $this->criarAdministracao($alfa, $pessoa, $cargo, [
                'cargo_descricao' => $cargo === AdministracaoSocietaria::CARGO_OUTRO ? 'Gerente' : null,
            ]);

            $this->assertSame([$papel], PapeisService::papeis($pessoa), "cargo {$cargo}");
        }

        // Dois cargos que caem no mesmo papel nao duplicam o chip.
        $ana = $this->criarParte($empresa, 'pf', 'Ana', '98765432100');
        $this->criarAdministracao($alfa, $ana, AdministracaoSocietaria::CARGO_DIRETOR);
        $this->criarAdministracao($alfa, $ana, AdministracaoSocietaria::CARGO_DIRETOR_PRESIDENTE);

        $this->assertSame(['diretor'], PapeisService::papeis($ana));
    }

    public function test_registro_encerrado_nao_gera_papel(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $joao = $this->criarParte($empresa, 'pf', 'Joao Silva', '12345678901');

        $this->criarParticipacao($alfa, $joao, [
            'data_fim' => '2022-12-31',
            'status' => ParticipacaoSocietaria::STATUS_ENCERRADA,
        ]);
        $this->criarAdministracao($alfa, $joao, AdministracaoSocietaria::CARGO_DIRETOR, [
            'data_fim' => '2022-12-31',
            'status' => AdministracaoSocietaria::STATUS_ENCERRADA,
        ]);

        $this->assertSame([], PapeisService::papeis($joao));
    }

    public function test_pj_com_representante_legal_tem_papel_representante(): void
    {
        $empresa = $this->criarEmpresa();

        $comRepresentante = $this->criarParte($empresa, 'pj', 'Gama Ltda', '55666777000188', [
            'representante_legal_nome' => 'Carlos Souza',
        ]);
        $semRepresentante = $this->criarParte($empresa, 'pj', 'Delta Ltda', '66777888000199');
        // O papel e DA PJ (ela tem representante); a pessoa fisica citada no
        // campo nao vira uma Parte por conta disso.
        $pfComCampoPreenchido = $this->criarParte($empresa, 'pf', 'Joao Silva', '12345678901', [
            'representante_legal_nome' => 'Alguem',
        ]);

        $this->assertSame(['representante'], PapeisService::papeis($comRepresentante));
        $this->assertSame([], PapeisService::papeis($semRepresentante));
        $this->assertSame([], PapeisService::papeis($pfComCampoPreenchido));
        $this->assertDatabaseMissing('partes', ['razao_social' => 'Carlos Souza']);
    }

    public function test_outorgado_de_procuracao_ativa_tem_papel_procurador(): void
    {
        $empresa = $this->criarEmpresa();

        $outorgante = $this->criarParte($empresa, 'pj', 'Alfa Ltda', '11222333000181');
        $procurador = $this->criarParte($empresa, 'pf', 'Maria Advogada', '11122233344');
        $exProcurador = $this->criarParte($empresa, 'pf', 'Pedro Ex', '55566677788');

        Procuracao::create([
            'empresa_id' => $empresa->id,
            'parte_outorgante_id' => $outorgante->id,
            'parte_outorgado_id' => $procurador->id,
            'ativo' => true,
        ]);
        Procuracao::create([
            'empresa_id' => $empresa->id,
            'parte_outorgante_id' => $outorgante->id,
            'parte_outorgado_id' => $exProcurador->id,
            'ativo' => false,
        ]);

        $this->assertSame(['procurador'], PapeisService::papeis($procurador));
        $this->assertSame([], PapeisService::papeis($exProcurador));
        // Quem outorga nao vira procurador por isso.
        $this->assertSame([], PapeisService::papeis($outorgante));
    }

    // ------------------------------------------------------------- listagem

    public function test_index_lista_partes_da_empresa_com_papeis_e_contagens(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $beta = $this->criarSociedade($empresa, 'Beta Ltda', '44555666000177');
        $joao = $this->criarParte($empresa, 'pf', 'Joao Silva', '12345678901');

        // Duas sociedades distintas: numa e socio, na outra e diretor. Na Alfa
        // acumula os dois papeis -- a contagem nao conta duas vezes.
        $this->criarParticipacao($alfa, $joao, ['percentual' => 60]);
        $this->criarAdministracao($alfa, $joao, AdministracaoSocietaria::CARGO_DIRETOR);
        $this->criarAdministracao($beta, $joao, AdministracaoSocietaria::CARGO_CONSELHEIRO);

        $this->comoOwner($empresa);
        $resposta = $this->getJson(self::BASE . '/pessoas', $this->cabecalho($empresa));
        $resposta->assertOk();

        $linhas = collect($resposta->json('data'))->keyBy('id');
        $this->assertCount(3, $linhas, 'as tres Partes da empresa entram na base de pessoas');

        $linhaJoao = $linhas[$joao->id];
        $this->assertSame('pf', $linhaJoao['tipo']);
        $this->assertSame('Joao Silva', $linhaJoao['nome']);
        $this->assertSame('12345678901', $linhaJoao['documento']);
        $this->assertSame(['socio', 'diretor', 'conselheiro'], $linhaJoao['papeis']);
        $this->assertSame(2, $linhaJoao['qtd_sociedades']);
        $this->assertFalse($linhaJoao['eh_sociedade']);

        // A Parte da sociedade Beta nao participa de nada: 0 sociedades.
        $this->assertSame(0, $linhas[$beta->parte_id]['qtd_sociedades']);
        $this->assertTrue($linhas[$beta->parte_id]['eh_sociedade']);
    }

    /** Criterio 4: sociedade que participa de outra e uma pessoa PJ com papel socio. */
    public function test_criterio_4_sociedade_socia_de_outra_aparece_como_pessoa_pj(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $beta = $this->criarSociedade($empresa, 'Beta Ltda', '44555666000177');

        $this->criarParticipacao($alfa, $beta->parte, ['percentual' => 100]);

        $this->comoOwner($empresa);
        $resposta = $this->getJson(self::BASE . '/pessoas', $this->cabecalho($empresa));
        $resposta->assertOk();

        $linha = collect($resposta->json('data'))->firstWhere('id', $beta->parte_id);
        $this->assertNotNull($linha);
        $this->assertSame('pj', $linha['tipo']);
        $this->assertSame(['socio'], $linha['papeis']);
        $this->assertTrue($linha['eh_sociedade']);
        $this->assertSame($beta->id, $linha['sociedade_id']);
        $this->assertSame(1, $linha['qtd_sociedades']);
    }

    /**
     * Por padrao a lista mostra so quem tem vinculo societario (Ajustes 09/26,
     * slide 6): a parte cadastrada so para um contrato nao aparece;
     * `?vinculo=todos` traz todas.
     */
    public function test_listagem_padrao_so_traz_quem_tem_vinculo_societario(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $socio = $this->criarParte($empresa, 'pf', 'Socio Pessoa', '12345678901');
        $diretor = $this->criarParte($empresa, 'pf', 'Diretor Pessoa', '22345678901');
        $soContrato = $this->criarParte($empresa, 'pf', 'Cliente de Contrato', '32345678901');
        $this->criarParticipacao($alfa, $socio, ['percentual' => 100]);
        $this->criarAdministracao($alfa, $diretor, AdministracaoSocietaria::CARGO_DIRETOR_PRESIDENTE);
        $this->comoOwner($empresa);

        $padrao = collect($this->getJson(self::BASE . '/pessoas', $this->cabecalho($empresa))->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($padrao->contains($socio->id));
        $this->assertTrue($padrao->contains($diretor->id));
        $this->assertTrue($padrao->contains($alfa->parte_id), 'a propria sociedade aparece');
        $this->assertFalse($padrao->contains($soContrato->id));

        $todas = collect($this->getJson(self::BASE . '/pessoas?vinculo=todos', $this->cabecalho($empresa))->json('data'))->pluck('id');
        $this->assertTrue($todas->contains($soContrato->id));
    }

    public function test_filtro_por_papel_e_por_tipo(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');

        $socio = $this->criarParte($empresa, 'pf', 'Socio Pessoa', '12345678901');
        $diretor = $this->criarParte($empresa, 'pf', 'Diretor Pessoa', '22345678901');
        $conselheiro = $this->criarParte($empresa, 'pf', 'Conselheiro Pessoa', '32345678901');
        $pjRepresentada = $this->criarParte($empresa, 'pj', 'Gama Ltda', '55666777000188', [
            'representante_legal_nome' => 'Carlos Souza',
        ]);
        $procurador = $this->criarParte($empresa, 'pf', 'Procurador Pessoa', '42345678901');

        $this->criarParticipacao($alfa, $socio, ['percentual' => 100]);
        $this->criarAdministracao($alfa, $diretor, AdministracaoSocietaria::CARGO_DIRETOR_PRESIDENTE);
        $this->criarAdministracao($alfa, $conselheiro, AdministracaoSocietaria::CARGO_PRESIDENTE_CONSELHO);
        Procuracao::create([
            'empresa_id' => $empresa->id,
            'parte_outorgante_id' => $alfa->parte_id,
            'parte_outorgado_id' => $procurador->id,
            'ativo' => true,
        ]);

        $this->comoOwner($empresa);

        $esperado = [
            'socio' => [$socio->id],
            'diretor' => [$diretor->id],
            'conselheiro' => [$conselheiro->id],
            'representante' => [$pjRepresentada->id],
            'procurador' => [$procurador->id],
            'administrador' => [],
        ];

        foreach ($esperado as $papel => $ids) {
            $resposta = $this->getJson(self::BASE . "/pessoas?papel={$papel}", $this->cabecalho($empresa));
            $resposta->assertOk();
            $this->assertEqualsCanonicalizing(
                $ids,
                collect($resposta->json('data'))->pluck('id')->all(),
                "filtro papel={$papel}"
            );
        }

        $papelInvalido = $this->getJson(self::BASE . '/pessoas?papel=chefe', $this->cabecalho($empresa));
        $papelInvalido->assertStatus(422)->assertJsonPath('codigo', 'papel_invalido');

        $pj = $this->getJson(self::BASE . '/pessoas?tipo=pj&vinculo=todos', $this->cabecalho($empresa));
        $pj->assertOk();
        $this->assertEqualsCanonicalizing(
            [$alfa->parte_id, $pjRepresentada->id],
            collect($pj->json('data'))->pluck('id')->all()
        );

        $pf = $this->getJson(self::BASE . '/pessoas?tipo=pf&vinculo=todos', $this->cabecalho($empresa));
        $pf->assertOk();
        $this->assertCount(4, $pf->json('data'));
    }

    /**
     * `Procuracao` aceita hoje um outorgado de outra empresa
     * (`ProcuracaoController` valida so `exists:partes,id`). O filtro por papel
     * e a listagem tem de concordar: nem chip, nem linha no `?papel=`.
     */
    public function test_procuracao_de_outra_empresa_nao_faz_a_parte_virar_procuradora(): void
    {
        $empresa = $this->criarEmpresa();
        $outra = $this->criarEmpresa();

        $nossa = $this->criarParte($empresa, 'pf', 'Pessoa da Casa', '12345678901');
        $outorganteAlheio = $this->criarParte($outra, 'pj', 'Alheia Ltda', '77888999000155');

        Procuracao::create([
            'empresa_id' => $outra->id,
            'parte_outorgante_id' => $outorganteAlheio->id,
            'parte_outorgado_id' => $nossa->id,
            'ativo' => true,
        ]);

        $this->assertSame([], PapeisService::papeis($nossa));

        $this->comoOwner($empresa);

        $filtrada = $this->getJson(self::BASE . '/pessoas?papel=procurador', $this->cabecalho($empresa));
        $filtrada->assertOk();
        $this->assertSame([], collect($filtrada->json('data'))->pluck('id')->all());

        $listagem = $this->getJson(self::BASE . '/pessoas?vinculo=todos', $this->cabecalho($empresa));
        $listagem->assertOk();
        $this->assertSame([], collect($listagem->json('data'))->firstWhere('id', $nossa->id)['papeis']);
    }

    /**
     * Convencao do cadastro de Partes (`ParteFormPage`): numa PF o "Nome
     * Completo" e `nome_fantasia` e `razao_social` e o "Nome Alternativo".
     * Exibir o apelido no lugar do nome seria mostrar o dado errado -- e o
     * mesmo nome tem de sair igual nas tres telas do modulo.
     */
    public function test_pessoa_fisica_exibe_o_nome_completo_e_nao_o_apelido(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $maria = $this->criarParte($empresa, 'pf', 'Maria', '12345678901', [
            'nome_fantasia' => 'Maria Silva',
        ]);

        $this->criarParticipacao($alfa, $maria, ['percentual' => 100]);
        $this->criarAdministracao($alfa, $maria, AdministracaoSocietaria::CARGO_DIRETOR);

        $this->comoOwner($empresa);

        $lista = $this->getJson(self::BASE . '/pessoas', $this->cabecalho($empresa));
        $lista->assertOk();
        $this->assertSame('Maria Silva', collect($lista->json('data'))->firstWhere('id', $maria->id)['nome']);

        $this->getJson(self::BASE . "/pessoas/{$maria->id}", $this->cabecalho($empresa))
            ->assertOk()
            ->assertJsonPath('parte.nome', 'Maria Silva');

        $ficha = $this->getJson(self::BASE . "/sociedades/{$alfa->id}/ficha", $this->cabecalho($empresa));
        $ficha->assertOk()
            ->assertJsonPath('socios.0.parte.nome', 'Maria Silva')
            ->assertJsonPath('administradores.0.parte.nome', 'Maria Silva');

        // A PJ continua pela razao social, que e o obrigatorio dela.
        $this->assertSame('Alfa Ltda', $alfa->parte->nomeExibicao());
    }

    public function test_busca_alcanca_nome_razao_e_cnpj_nas_duas_formas(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $joao = $this->criarParte($empresa, 'pf', 'Joao da Silva', '12345678901');

        $this->comoOwner($empresa);

        $casos = [
            'Joao' => $joao->id,
            'silva' => $joao->id,
            'Alfa' => $alfa->parte_id,
            // O CNPJ esta gravado so com digitos: quem cola a mascara acha, e
            // quem digita os digitos tambem.
            '11.222.333/0001-81' => $alfa->parte_id,
            '11222333000181' => $alfa->parte_id,
            '123456789' => $joao->id,
        ];

        foreach ($casos as $busca => $idEsperado) {
            $resposta = $this->getJson(
                self::BASE . '/pessoas?vinculo=todos&busca=' . urlencode((string) $busca),
                $this->cabecalho($empresa)
            );
            $resposta->assertOk();
            $this->assertSame(
                [$idEsperado],
                collect($resposta->json('data'))->pluck('id')->all(),
                "busca por {$busca}"
            );
        }
    }

    public function test_a_listagem_nao_cresce_em_consultas_com_mais_pessoas(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');

        $this->comoOwner($empresa);

        $criadas = 0;
        $consultasCom = function (int $quantas) use ($empresa, $alfa, &$criadas): int {
            for ($i = 0; $i < $quantas; $i++) {
                $criadas++;
                $pessoa = $this->criarParte($empresa, 'pf', "Pessoa {$criadas}", sprintf('%011d', $criadas));
                $this->criarParticipacao($alfa, $pessoa, ['percentual' => 1]);
                $this->criarAdministracao($alfa, $pessoa, AdministracaoSocietaria::CARGO_DIRETOR);
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson(self::BASE . '/pessoas', $this->cabecalho($empresa))->assertOk();
            $total = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $total;
        };

        $comPoucas = $consultasCom(2);
        $comMuitas = $consultasCom(10);

        $this->assertSame($comPoucas, $comMuitas, 'a listagem faz consultas em lote, nao uma por pessoa');
        $this->assertLessThanOrEqual(10, $comMuitas, "listagem em {$comMuitas} consultas");
    }

    // ---------------------------------------------------------------- ficha

    /** Criterio 6: a ficha cruzada completa. */
    public function test_criterio_6_ficha_da_pessoa_cruza_sociedades_cargos_historico_e_atos(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $beta = $this->criarSociedade($empresa, 'Beta Ltda', '44555666000177');
        $joao = $this->criarParte($empresa, 'pf', 'Joao Silva', '12345678901');

        $constituicao = $this->criarAto($alfa, AtoSocietario::TIPO_CONSTITUICAO, '2020-01-10');
        $entradaBeta = $this->criarAto($beta, AtoSocietario::TIPO_CONSTITUICAO, '2019-02-01');
        $saidaBeta = $this->criarAto($beta, AtoSocietario::TIPO_CESSAO_QUOTAS, '2021-06-30');
        $nomeacaoBeta = $this->criarAto($beta, AtoSocietario::TIPO_NOMEACAO_DESTITUICAO, '2021-07-01');

        $this->criarParticipacao($alfa, $joao, [
            'percentual' => 60,
            'quantidade_quotas' => 600,
            'data_inicio' => '2020-01-10',
            'ato_origem_id' => $constituicao->id,
        ]);
        $this->criarParticipacao($beta, $joao, [
            'percentual' => 40,
            'data_inicio' => '2019-02-01',
            'data_fim' => '2021-06-30',
            'status' => ParticipacaoSocietaria::STATUS_ENCERRADA,
            'ato_origem_id' => $entradaBeta->id,
            'ato_encerramento_id' => $saidaBeta->id,
        ]);
        $this->criarAdministracao($alfa, $joao, AdministracaoSocietaria::CARGO_DIRETOR, [
            'data_inicio' => '2020-01-10',
            'forma_representacao' => AdministracaoSocietaria::REPRESENTACAO_ISOLADA,
            'ato_nomeacao_id' => $constituicao->id,
        ]);
        $this->criarAdministracao($beta, $joao, AdministracaoSocietaria::CARGO_CONSELHEIRO, [
            'data_inicio' => '2021-07-01',
            'data_fim' => '2026-07-01',
            'mandato_indeterminado' => false,
            'ato_nomeacao_id' => $nomeacaoBeta->id,
        ]);

        $this->comoOwner($empresa);
        $resposta = $this->getJson(self::BASE . "/pessoas/{$joao->id}", $this->cabecalho($empresa));
        $resposta->assertOk();

        // Papeis derivados, na ordem fixa.
        $resposta->assertJsonPath('papeis', ['socio', 'diretor', 'conselheiro']);
        $resposta->assertJsonPath('parte.id', $joao->id);
        $resposta->assertJsonPath('parte.nome', 'Joao Silva');
        $resposta->assertJsonPath('parte.tipo', 'pf');
        $resposta->assertJsonPath('eh_sociedade', false);

        // Sociedades: as duas em que ele esta vigente hoje (numa como socio e
        // diretor, na outra so como conselheiro).
        $sociedades = collect($resposta->json('sociedades'))->keyBy('sociedade.id');
        $this->assertCount(2, $sociedades);

        $naAlfa = $sociedades[$alfa->id];
        $this->assertSame('Alfa Ltda', $naAlfa['sociedade']['razao_social']);
        $this->assertSame('11222333000181', $naAlfa['sociedade']['cnpj']);
        $this->assertSame('60.0000', (string) $naAlfa['participacao_vigente']['percentual']);
        $this->assertSame(600, $naAlfa['participacao_vigente']['quotas']);
        $this->assertCount(1, $naAlfa['cargos_vigentes']);
        $this->assertSame('diretor', $naAlfa['cargos_vigentes'][0]['cargo']);
        $this->assertSame('isolada', $naAlfa['cargos_vigentes'][0]['forma_representacao']);
        $this->assertSame('2020-01-10', $naAlfa['cargos_vigentes'][0]['data_inicio']);
        $this->assertNull($naAlfa['cargos_vigentes'][0]['data_fim']);

        $naBeta = $sociedades[$beta->id];
        $this->assertNull($naBeta['participacao_vigente'], 'saiu do quadro da Beta, mas segue no conselho');
        $this->assertSame('conselheiro', $naBeta['cargos_vigentes'][0]['cargo']);
        $this->assertSame('2026-07-01', $naBeta['cargos_vigentes'][0]['data_fim']);

        // Historico: a participacao encerrada, com o ato que a encerrou.
        $historico = $resposta->json('historico_participacoes');
        $this->assertCount(1, $historico);
        $this->assertSame($beta->id, $historico[0]['sociedade']['id']);
        $this->assertSame('40.0000', (string) $historico[0]['percentual']);
        $this->assertSame('2019-02-01', $historico[0]['data_inicio']);
        $this->assertSame('2021-06-30', $historico[0]['data_fim']);
        $this->assertSame($saidaBeta->numero, $historico[0]['ato_encerramento']['numero']);

        // Atos relacionados: os quatro atos que originaram ou encerraram algo
        // dela, sem repetir a constituicao (origem da participacao E da
        // nomeacao na Alfa).
        $atos = collect($resposta->json('atos_relacionados'));
        $this->assertEqualsCanonicalizing(
            [$constituicao->numero, $entradaBeta->numero, $saidaBeta->numero, $nomeacaoBeta->numero],
            $atos->pluck('numero')->all()
        );
        $this->assertCount(4, $atos, 'atos distintos');
        $daConstituicao = $atos->firstWhere('numero', $constituicao->numero);
        $this->assertSame('constituicao', $daConstituicao['tipo_ato']);
        $this->assertSame('registrado', $daConstituicao['status']);
        $this->assertSame('2020-01-10', $daConstituicao['data']);
    }

    public function test_ficha_de_pj_traz_representante_e_a_sociedade_que_ela_e(): void
    {
        $empresa = $this->criarEmpresa();
        $alfa = $this->criarSociedade($empresa, 'Alfa Ltda', '11222333000181');
        $beta = $this->criarSociedade($empresa, 'Beta Ltda', '44555666000177');
        $beta->parte->update(['representante_legal_nome' => 'Carlos Souza']);

        $this->criarParticipacao($alfa, $beta->parte, ['percentual' => 100]);

        $this->comoOwner($empresa);
        $resposta = $this->getJson(self::BASE . "/pessoas/{$beta->parte_id}", $this->cabecalho($empresa));

        $resposta->assertOk()
            ->assertJsonPath('papeis', ['socio', 'representante'])
            ->assertJsonPath('eh_sociedade', true)
            ->assertJsonPath('sociedade_id', $beta->id)
            ->assertJsonPath('parte.representante_legal_nome', 'Carlos Souza')
            ->assertJsonPath('sociedades.0.sociedade.id', $alfa->id);
    }

    // ------------------------------------------------------- escopo e gates

    public function test_parte_de_outra_empresa_e_404_e_nao_entra_na_listagem(): void
    {
        $empresa = $this->criarEmpresa();
        $outra = $this->criarEmpresa();
        $daOutra = $this->criarParte($outra, 'pf', 'Pessoa Alheia', '99988877766');
        $daCasa = $this->criarParte($empresa, 'pf', 'Pessoa da Casa', '12345678901');

        $this->comoOwner($empresa);

        $this->getJson(self::BASE . "/pessoas/{$daOutra->id}", $this->cabecalho($empresa))
            ->assertStatus(404);

        $resposta = $this->getJson(self::BASE . '/pessoas?vinculo=todos', $this->cabecalho($empresa));
        $this->assertSame([$daCasa->id], collect($resposta->json('data'))->pluck('id')->all());
    }

    public function test_sem_habilidade_de_visualizar_e_403(): void
    {
        $empresa = $this->criarEmpresa();
        $parte = $this->criarParte($empresa, 'pf', 'Joao Silva', '12345678901');

        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.editar']));

        $this->getJson(self::BASE . '/pessoas', $this->cabecalho($empresa))->assertStatus(403);
        $this->getJson(self::BASE . "/pessoas/{$parte->id}", $this->cabecalho($empresa))->assertStatus(403);

        Sanctum::actingAs($this->usuarioCom($empresa, ['societario.visualizar']));

        $this->getJson(self::BASE . '/pessoas', $this->cabecalho($empresa))->assertOk();
        $this->getJson(self::BASE . "/pessoas/{$parte->id}", $this->cabecalho($empresa))->assertOk();
    }
}
