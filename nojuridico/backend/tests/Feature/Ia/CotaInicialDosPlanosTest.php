<?php

namespace Tests\Feature\Ia;

use App\Models\Plano;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A migration `2026_09_20_100000` existe para que nenhum plano chegue em
 * producao com `creditos_ia_mensais` nulo -- estado em que toda chamada de IA
 * responde 402 `plano_sem_ia` para a empresa inteira. Estes testes travam as
 * duas metades do criterio: preenche quem esta nulo, nao encosta em quem ja
 * tem valor.
 */
class CotaInicialDosPlanosTest extends TestCase
{
    use RefreshDatabase;

    public function test_preenche_com_quinze_o_plano_sem_cota(): void
    {
        $plano = $this->plano('Plano sem cota', null);

        $this->rodarMigrationDaCota();

        $this->assertSame(15, (int) $plano->fresh()->creditos_ia_mensais);
    }

    /**
     * Quem ja tem cota definida — por decisao de alguem no /admin/planos, ou
     * porque este deploy ja rodou antes — nao pode ser rebaixado para 15.
     */
    public function test_nao_sobrescreve_cota_ja_definida(): void
    {
        $plano = $this->plano('Plano com cota', 500);

        $this->rodarMigrationDaCota();

        $this->assertSame(500, (int) $plano->fresh()->creditos_ia_mensais);
    }

    public function test_rodar_duas_vezes_nao_muda_nada(): void
    {
        $plano = $this->plano('Plano idempotencia', null);

        $this->rodarMigrationDaCota();
        $this->rodarMigrationDaCota();

        $this->assertSame(15, (int) $plano->fresh()->creditos_ia_mensais);
    }

    private function plano(string $nome, ?int $cota): Plano
    {
        return Plano::forceCreate([
            'nome' => $nome,
            'valor' => 0,
            'gratuito' => false,
            'duracao' => 30,
            'modulos' => ['ia'],
            'creditos_ia_mensais' => $cota,
            'ativo' => true,
        ]);
    }

    /**
     * Roda o arquivo de migration de verdade, e nao uma cópia do UPDATE dele:
     * um teste que repete a consulta passaria intacto com a migration errada.
     */
    private function rodarMigrationDaCota(): void
    {
        $migration = require database_path('migrations/2026_09_20_100000_definir_creditos_ia_mensais_padrao.php');
        $migration->up();
    }
}
