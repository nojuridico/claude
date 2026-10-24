<?php

namespace Tests\Feature\Ia;

use App\Models\Empresa;
use App\Models\Parte;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use App\Models\User;
use App\Services\Ia\Ferramentas\ConsultaSocietarioFerramenta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ferramenta 3 do chat de IA: capital social, quadro de socios e
 * administradores VIGENTES. Ela nao escreve query nova -- delega a
 * `ContextoSocietarioService::paraSociedade()` -- entao o foco aqui e o que a
 * ferramenta acrescenta por cima: resolver "qual sociedade" a partir do texto
 * livre que o modelo manda, SEM vazar sociedade de outra empresa.
 */
class FerramentaConsultaSocietarioTest extends TestCase
{
    use RefreshDatabase;

    private function empresa(string $sufixo): Empresa
    {
        return Empresa::forceCreate([
            'razao_social' => "Empresa {$sufixo}",
            'cnpj' => "1{$sufixo}.000.000/0001-00",
            'email' => "empresa{$sufixo}@exemplo.test",
        ]);
    }

    private function usuario(): User
    {
        return User::factory()->create(['tipo' => 'empresa', 'email_verified_at' => now()]);
    }

    /** Sociedade completa: Parte PJ + Sociedade + 1 socio + 1 administrador, tudo VIGENTE. */
    private function sociedadeCompleta(
        Empresa $empresa,
        string $razaoSocial,
        string $nire,
        float $capitalSocial = 100000.0,
    ): Sociedade {
        $parte = Parte::forceCreate([
            'empresa_id' => $empresa->id,
            'tipo' => 'pj',
            'razao_social' => $razaoSocial,
            'nome_fantasia' => $razaoSocial,
            'documento' => '00.000.000/0001-00',
        ]);

        $sociedade = Sociedade::forceCreate([
            'empresa_id' => $empresa->id,
            'parte_id' => $parte->id,
            'nire' => $nire,
            'tipo_societario' => Sociedade::TIPO_LTDA,
            'capital_social' => $capitalSocial,
            'status' => Sociedade::STATUS_ATIVA,
        ]);

        $socio = Parte::forceCreate([
            'empresa_id' => $empresa->id,
            'tipo' => 'pf',
            'razao_social' => 'Sócio Um',
            'documento' => '111.111.111-11',
        ]);

        ParticipacaoSocietaria::forceCreate([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $sociedade->id,
            'socio_parte_id' => $socio->id,
            'percentual' => 100,
            'data_inicio' => now()->subYear()->toDateString(),
            'status' => ParticipacaoSocietaria::STATUS_VIGENTE,
        ]);

        AdministracaoSocietaria::forceCreate([
            'empresa_id' => $empresa->id,
            'sociedade_id' => $sociedade->id,
            'pessoa_parte_id' => $socio->id,
            'cargo' => AdministracaoSocietaria::CARGO_ADMINISTRADOR,
            'data_inicio' => now()->subYear()->toDateString(),
            'mandato_indeterminado' => true,
            'status' => AdministracaoSocietaria::STATUS_VIGENTE,
        ]);

        return $sociedade;
    }

    public function test_retorna_capital_social_quadro_e_administradores_vigentes(): void
    {
        $empresa = $this->empresa('A');
        $this->sociedadeCompleta($empresa, 'Casa8 Ltda', 'NIRE-A-1', 250000.55);

        $resultado = (new ConsultaSocietarioFerramenta())->executar($empresa->id, $this->usuario(), ['sociedade' => 'Casa8']);

        $this->assertTrue($resultado['encontrado']);
        $this->assertSame('Casa8 Ltda', $resultado['sociedade']['razao_social']);
        $this->assertStringContainsString('250.000,55', $resultado['sociedade']['capital_social']);
        $this->assertCount(1, $resultado['quadro_societario']);
        $this->assertSame('Sócio Um', $resultado['quadro_societario'][0]['socio']);
        $this->assertCount(1, $resultado['administradores']);
        $this->assertSame('Sócio Um', $resultado['administradores'][0]['pessoa']);
    }

    /**
     * Regressao do bug encontrado durante a implementacao: o filtro por NIRE
     * usava `->orWhere('nire', ...)` solto no fim da query, fora do grupo do
     * `whereHas('parte', ...)` -- o SQL resultante era
     * "empresa_id = ? AND EXISTS(...) OR nire LIKE ?", que devolveria
     * sociedade de QUALQUER empresa cujo nire batesse, ignorando o
     * `empresa_id` de quem perguntou. Corrigido agrupando tudo num unico
     * `where(function...)`. Este teste tranca o comportamento certo.
     */
    public function test_nao_vaza_sociedade_de_outra_empresa_ao_buscar_por_nire(): void
    {
        $empresaA = $this->empresa('A');
        $empresaB = $this->empresa('B');
        $this->sociedadeCompleta($empresaA, 'Empresa A Ltda', 'NIRE-A-UNICO');
        $this->sociedadeCompleta($empresaB, 'Empresa B Ltda', 'NIRE-B-UNICO');

        // Usuario de A pergunta pela sociedade de B, pelo NIRE de B.
        $resultado = (new ConsultaSocietarioFerramenta())->executar(
            $empresaA->id, $this->usuario(), ['sociedade' => 'NIRE-B-UNICO']
        );

        $this->assertFalse($resultado['encontrado']);
        $this->assertArrayNotHasKey('sociedade', $resultado);
    }

    public function test_ambiguo_quando_mais_de_uma_sociedade_bate_no_filtro(): void
    {
        $empresa = $this->empresa('A');
        $this->sociedadeCompleta($empresa, 'Casa8 Filial Norte', 'NIRE-1');
        $this->sociedadeCompleta($empresa, 'Casa8 Filial Sul', 'NIRE-2');

        $resultado = (new ConsultaSocietarioFerramenta())->executar($empresa->id, $this->usuario(), ['sociedade' => 'Casa8']);

        $this->assertFalse($resultado['encontrado']);
        $this->assertTrue($resultado['ambiguo']);
        $this->assertCount(2, $resultado['opcoes']);
    }

    public function test_sem_filtro_usa_a_unica_sociedade_da_empresa(): void
    {
        $empresa = $this->empresa('A');
        $this->sociedadeCompleta($empresa, 'Única Sociedade Ltda', 'NIRE-UNICA');

        $resultado = (new ConsultaSocietarioFerramenta())->executar($empresa->id, $this->usuario(), []);

        $this->assertTrue($resultado['encontrado']);
        $this->assertSame('Única Sociedade Ltda', $resultado['sociedade']['razao_social']);
    }

    public function test_nao_encontrado_quando_nenhuma_sociedade_bate(): void
    {
        $empresa = $this->empresa('A');
        $this->sociedadeCompleta($empresa, 'Casa8 Ltda', 'NIRE-1');

        $resultado = (new ConsultaSocietarioFerramenta())->executar(
            $empresa->id, $this->usuario(), ['sociedade' => 'Nome Que Não Existe']
        );

        $this->assertFalse($resultado['encontrado']);
        $this->assertArrayNotHasKey('opcoes', $resultado);
    }
}
