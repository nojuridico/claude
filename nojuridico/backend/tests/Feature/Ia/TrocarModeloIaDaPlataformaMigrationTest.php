<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Models\Empresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `2026_09_22_110000_trocar_modelo_ia_da_plataforma_para_luna`: troca o
 * modelo da config de IA DA PLATAFORMA para `gpt-5.6-luna`, sem tocar em
 * config de EMPRESA (a empresa que cadastrou a propria chave escolheu o
 * proprio modelo -- ver `AiConfig::paraEmpresa`).
 */
class TrocarModeloIaDaPlataformaMigrationTest extends TestCase
{
    use RefreshDatabase;

    /** `cnpj` e unique: sorteio colide, sequencia nao. */
    private int $seqCnpj = 50;

    private function migration(): object
    {
        return require database_path('migrations/2026_09_22_110000_trocar_modelo_ia_da_plataforma_para_luna.php');
    }

    private function empresa(string $sufixo): Empresa
    {
        return Empresa::forceCreate([
            'razao_social' => "Empresa Luna $sufixo",
            'cnpj' => sprintf('%02d.333.444/0001-55', $this->seqCnpj++),
            'email' => "luna-migration-$sufixo@exemplo.test",
        ]);
    }

    public function test_troca_a_global_ativa_e_preserva_configs_de_empresa(): void
    {
        $plataforma = AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-plataforma', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $empresaA = $this->empresa('a');
        $empresaB = $this->empresa('b');
        $configA = AiConfig::forceCreate([
            'empresa_id' => $empresaA->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-cliente-a', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
        $configB = AiConfig::forceCreate([
            'empresa_id' => $empresaB->id, 'provider' => 'openai', 'model' => 'gpt-4o-mini',
            'api_key' => 'sk-cliente-b', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $this->migration()->up();

        $this->assertSame('gpt-5.6-luna', AiConfig::find($plataforma->id)->model);

        // Configs de empresa: modelo intacto, chave intacta -- a escolha e
        // dela.
        $this->assertSame('gpt-4o', AiConfig::find($configA->id)->model);
        $this->assertSame('sk-cliente-a', AiConfig::find($configA->id)->api_key);
        $this->assertSame('gpt-4o-mini', AiConfig::find($configB->id)->model);
        $this->assertSame('sk-cliente-b', AiConfig::find($configB->id)->api_key);
    }

    public function test_nao_toca_globais_inativas(): void
    {
        $ativa = AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-ativa', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
        $inativa = AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o-mini',
            'api_key' => 'sk-inativa', 'ativo' => false, 'max_tokens' => 4096, 'temperature' => 0.5,
        ]);

        $this->migration()->up();

        $this->assertSame('gpt-5.6-luna', AiConfig::find($ativa->id)->model);
        $this->assertSame('gpt-4o-mini', AiConfig::find($inativa->id)->model, 'global inativa nao e "a config da plataforma" em uso');
    }

    public function test_sem_config_de_plataforma_ativa_a_migration_nao_quebra(): void
    {
        $empresa = $this->empresa('sem-plataforma');
        AiConfig::forceCreate([
            'empresa_id' => $empresa->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-cliente-x', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $this->migration()->up();

        $this->assertSame('gpt-4o', AiConfig::find(AiConfig::first()->id)->model);
        $this->assertSame(1, AiConfig::count());
    }

    public function test_down_volta_a_global_para_gpt_4o_sem_tocar_empresa(): void
    {
        $plataforma = AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-plataforma', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
        $empresa = $this->empresa('down');
        $configEmpresa = AiConfig::forceCreate([
            // Mesmo modelo novo, so para provar que o filtro do down() e por
            // empresa_id nulo, nao so por nome de modelo.
            'empresa_id' => $empresa->id, 'provider' => 'openai', 'model' => 'gpt-5.6-luna',
            'api_key' => 'sk-cliente', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $migration = $this->migration();
        $migration->up();
        $this->assertSame('gpt-5.6-luna', AiConfig::find($plataforma->id)->model);

        $migration->down();

        $this->assertSame('gpt-4o', AiConfig::find($plataforma->id)->model);
        $this->assertSame('gpt-5.6-luna', AiConfig::find($configEmpresa->id)->model, 'down() nao pode tocar config de empresa mesmo com o mesmo nome de modelo');
    }
}
