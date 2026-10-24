<?php

namespace Tests\Feature\Ia;

use App\Models\AiConfig;
use App\Models\Empresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ruling 29 (revisao final, I4): `2026_08_29_120002_consolidar_config_ia_da_plataforma`
 * e o unico passo irreversivel da entrega (`down()` deliberadamente vazio),
 * mas rodava sempre sobre `ai_configs` vazio em teste — RefreshDatabase ja
 * executa a migration antes de qualquer fixture existir, entao virava um
 * no-op que nunca provava o criterio 18. Aqui ela e chamada de novo, direto,
 * DEPOIS de fixtures com dados no banco — mesmo padrao de
 * `Tests\Feature\Permissoes\BackfillRiscosTest`.
 *
 * Nota (Fatia C, T0): a desativacao das chaves de empresa SAIU da 120002 — ela
 * nunca rodou em producao, e deixa-la como estava faria o proximo `migrate`
 * apagar as chaves das seis empresas que as tem no ar. Onde ela ja rodou com o
 * codigo antigo, quem repara e
 * `2026_09_08_100001_reverter_desativacao_de_chaves_de_empresa`. O que esta
 * classe cobre e o que sobrou dela: a deduplicacao das configs GLOBAIS.
 */
class ConsolidarConfigIaMigrationTest extends TestCase
{
    use RefreshDatabase;

    /** `cnpj` e unique: sorteio colide, sequencia nao. */
    private int $seqCnpj = 10;

    private function migration(): object
    {
        return require database_path('migrations/2026_08_29_120002_consolidar_config_ia_da_plataforma.php');
    }

    private function empresa(string $sufixo): Empresa
    {
        return Empresa::forceCreate([
            'razao_social' => "Empresa IA $sufixo",
            'cnpj' => sprintf('%02d.222.333/0001-44', $this->seqCnpj++),
            'email' => "ia-migration-$sufixo@exemplo.test",
        ]);
    }

    public function test_so_uma_global_fica_ativa_e_as_chaves_de_empresa_nao_sao_tocadas(): void
    {
        // 2 globais ativas — `daPlataforma()` pega a de menor id entre as
        // ativas, entao e ela quem deve sobrar ativa.
        $global1 = AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-global-1', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);
        $global2 = AiConfig::forceCreate([
            'empresa_id' => null, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-global-2', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        // N (3) configs de empresa ativas, com chave propria.
        $empresas = [];
        $configsDeEmpresa = [];
        foreach (['a', 'b', 'c'] as $sufixo) {
            $empresa = $this->empresa($sufixo);
            $empresas[] = $empresa;
            $configsDeEmpresa[] = AiConfig::forceCreate([
                'empresa_id' => $empresa->id, 'provider' => 'openai', 'model' => 'gpt-4o',
                'api_key' => "sk-cliente-$sufixo", 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
            ]);
        }

        $totalAntes = AiConfig::count();
        $this->assertSame(5, $totalAntes);

        $this->migration()->up();

        // Nenhuma linha apagada — desativar, nunca apagar (a chave e do
        // cliente, e apagar dado dele sem pedir nao e decisao da migration).
        $this->assertSame($totalAntes, AiConfig::count());

        // Uma unica global ativa: a de menor id entre as que estavam ativas.
        $globaisAtivas = AiConfig::whereNull('empresa_id')->where('ativo', true)->get();
        $this->assertCount(1, $globaisAtivas);
        $this->assertSame($global1->id, $globaisAtivas->first()->id);
        $this->assertSame('sk-global-2', AiConfig::find($global2->id)->api_key, 'a global preterida so fica inativa, a chave continua no banco');
        $this->assertFalse((bool) AiConfig::find($global2->id)->ativo);

        // As configs de empresa ficam como estavam: no modelo hibrido a chave
        // do cliente e uma das duas opcoes, nao um regime a eliminar.
        foreach ($configsDeEmpresa as $i => $config) {
            $fresh = AiConfig::find($config->id);
            $this->assertTrue((bool) $fresh->ativo, "config de empresa {$config->id} nao pode ser desativada por esta migration");
            $this->assertSame("sk-cliente-" . ['a', 'b', 'c'][$i], $fresh->api_key, 'a chave da empresa precisa sobreviver — e dado do cliente');
        }
    }

    public function test_sem_nenhuma_global_ativa_a_migration_nao_quebra(): void
    {
        $empresa = $this->empresa('sem-global');
        AiConfig::forceCreate([
            'empresa_id' => $empresa->id, 'provider' => 'openai', 'model' => 'gpt-4o',
            'api_key' => 'sk-cliente-x', 'ativo' => true, 'max_tokens' => 4096, 'temperature' => 0.7,
        ]);

        $this->migration()->up();

        $this->assertSame(0, AiConfig::whereNull('empresa_id')->where('ativo', true)->count());
        $this->assertSame(1, AiConfig::whereNotNull('empresa_id')->where('ativo', true)->count(), 'a chave da empresa continua no ar');
        $this->assertSame(1, AiConfig::count());
    }
}
