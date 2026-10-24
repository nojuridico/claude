<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Models\Empresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `2026_09_23_140000_trocar_modelo_ia_das_empresas_para_gpt6_luna`: as
 * configs de empresa (so OpenAI) vao para `gpt-6-luna`, e o `down()` devolve
 * o modelo que CADA uma tinha.
 */
class TrocarModeloIaDasEmpresasParaGpt6LunaMigrationTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 70;

    private function migration(): object
    {
        return require database_path('migrations/2026_09_23_140000_trocar_modelo_ia_das_empresas_para_gpt6_luna.php');
    }

    private function config(?int $empresaId, string $modelo, string $provider = 'openai'): AiConfig
    {
        return AiConfig::forceCreate([
            'empresa_id' => $empresaId, 'provider' => $provider, 'model' => $modelo,
            'api_key' => 'sk-teste', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
    }

    private function empresa(): Empresa
    {
        $this->seq++;

        return Empresa::forceCreate([
            'razao_social' => "Empresa Gpt6 {$this->seq}",
            'cnpj' => sprintf('%02d.444.555/0001-66', $this->seq),
            'email' => "gpt6-empresas-{$this->seq}@exemplo.test",
        ]);
    }

    public function test_troca_empresas_openai_e_down_devolve_o_modelo_de_cada_uma(): void
    {
        // A tabela de apoio nasce na propria migration; o RefreshDatabase ja
        // rodou o up() -- desfaz para testar do zero.
        $this->migration()->down();

        $plataforma = $this->config(null, 'gpt-5.6-luna');
        $a = $this->config($this->empresa()->id, 'gpt-4o');
        $b = $this->config($this->empresa()->id, 'gpt-4o-mini');
        $gemini = $this->config($this->empresa()->id, 'gemini-2.0-flash', 'gemini');

        $migration = $this->migration();
        $migration->up();

        $this->assertSame('gpt-6-luna', $a->fresh()->model);
        $this->assertSame('gpt-6-luna', $b->fresh()->model);
        $this->assertSame('gemini-2.0-flash', $gemini->fresh()->model, 'outro provedor nao tem o modelo');
        $this->assertSame('gpt-5.6-luna', $plataforma->fresh()->model, 'a plataforma tem migration propria');

        $migration->down();

        $this->assertSame('gpt-4o', $a->fresh()->model);
        $this->assertSame('gpt-4o-mini', $b->fresh()->model);
        $this->assertFalse(Schema::hasTable('ai_config_modelos_anteriores'));
    }
}
