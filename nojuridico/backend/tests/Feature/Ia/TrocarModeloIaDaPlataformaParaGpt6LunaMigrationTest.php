<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Models\Empresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `2026_09_23_100000_trocar_modelo_ia_da_plataforma_para_gpt6_luna`: so a
 * config da plataforma vai para `gpt-6-luna`; empresa com chave propria
 * mantem o modelo que escolheu.
 */
class TrocarModeloIaDaPlataformaParaGpt6LunaMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_09_23_100000_trocar_modelo_ia_da_plataforma_para_gpt6_luna.php');
    }

    private function config(?int $empresaId, string $modelo, bool $ativo = true): AiConfig
    {
        return AiConfig::forceCreate([
            'empresa_id' => $empresaId, 'provider' => 'openai', 'model' => $modelo,
            'api_key' => 'sk-teste', 'ativo' => $ativo, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
    }

    public function test_troca_so_a_plataforma_e_down_volta_para_o_5_6(): void
    {
        $plataforma = $this->config(null, 'gpt-5.6-luna');
        $inativa = $this->config(null, 'gpt-4o-mini', ativo: false);
        $empresa = Empresa::forceCreate([
            'razao_social' => 'Empresa Gpt6', 'cnpj' => '61.333.444/0001-55', 'email' => 'gpt6-migration@exemplo.test',
        ]);
        // Mesmo modelo da plataforma: prova que o filtro e por empresa_id nulo.
        $daEmpresa = $this->config($empresa->id, 'gpt-5.6-luna');

        $migration = $this->migration();
        $migration->up();

        $this->assertSame('gpt-6-luna', $plataforma->fresh()->model);
        $this->assertSame('gpt-4o-mini', $inativa->fresh()->model);
        $this->assertSame('gpt-5.6-luna', $daEmpresa->fresh()->model);

        $migration->down();

        $this->assertSame('gpt-5.6-luna', $plataforma->fresh()->model);
        $this->assertSame('gpt-5.6-luna', $daEmpresa->fresh()->model);
    }

    public function test_sem_config_de_plataforma_nao_quebra(): void
    {
        $this->migration()->up();

        $this->assertSame(0, AiConfig::count());
    }
}
