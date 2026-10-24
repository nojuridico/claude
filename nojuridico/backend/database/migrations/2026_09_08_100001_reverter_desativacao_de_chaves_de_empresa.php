<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Repara o que `2026_08_29_120002_consolidar_config_ia_da_plataforma` fez com
 * as chaves das empresas NOS BANCOS ONDE ELA RODOU com o codigo antigo
 * (staging e afins). Em producao ela nunca rodou, e o codigo dela hoje nao
 * desativa mais nada — la nao ha o que reparar.
 *
 * Nao precisa repetir a deteccao da migration anterior: a condicao "empresa
 * marcada `propria` que nao tem NENHUMA config ativa" so acontece onde o
 * `ativo` foi apagado. Onde o `ativo` e a verdade, toda empresa `propria` tem
 * pelo menos uma config ativa (foi assim que ela virou `propria`), e esta
 * migration nao toca em nada — nem na empresa que desligou a propria chave de
 * proposito, que continua `plataforma` e desligada.
 *
 * Entre as candidatas de uma mesma empresa, reativa so a de maior `id`: o
 * cadastro sempre desativou as outras da mesma empresa ao ativar uma, entao a
 * mais recente e a aposta mais proxima do que estava no ar.
 */
return new class extends Migration
{
    public function up(): void
    {
        $comConfigAtiva = DB::table('ai_configs')
            ->whereNotNull('empresa_id')->where('ativo', true)
            ->distinct()->pluck('empresa_id');

        $ids = DB::table('ai_configs')
            ->join('empresas', 'empresas.id', '=', 'ai_configs.empresa_id')
            ->where('empresas.ia_origem', 'propria')
            ->whereNotIn('ai_configs.empresa_id', $comConfigAtiva)
            ->where('ai_configs.provider', 'openai')
            ->whereNotNull('ai_configs.api_key')
            ->where('ai_configs.api_key', '!=', '')
            ->orderByDesc('ai_configs.id')
            ->get(['ai_configs.id', 'ai_configs.empresa_id'])
            ->unique('empresa_id')
            ->pluck('id');

        if ($ids->isNotEmpty()) {
            DB::table('ai_configs')->whereIn('id', $ids)->update(['ativo' => true, 'updated_at' => now()]);
        }

        // Sem a chave, nem mascarada: o que precisa ser conferido no deploy e
        // quantas empresas voltaram a usar a propria OpenAI, e por qual
        // caminho isso aconteceu.
        Log::info('IA: reparo das chaves de empresa pelo modelo hibrido', [
            'configs_reativadas' => $ids->count(),
            'criterio' => $ids->isEmpty()
                ? 'nenhuma reativacao necessaria — o `ativo` do banco foi respeitado'
                : 'heuristica — a 120002 apagou o `ativo` deste banco',
        ]);
    }

    /**
     * NAO-OP, de proposito.
     *
     * A versao anterior deste metodo desativava TODAS as `ai_configs` de
     * empresa, sem `WHERE` — muito alem do que o `up()` fez. Em producao o
     * `up()` nao reativa nada (a deteccao cai no criterio `ativo` e o log diz
     * "nenhuma reativacao necessaria"), e como as migrations desta leva sobem
     * todas no mesmo batch, um `migrate:rollback` desligaria a chave de todas
     * as empresas que nunca foram tocadas — exatamente o estrago que esta
     * migration veio desfazer, cometido pelo caminho de volta.
     *
     * Simetria de verdade exigiria saber quais ids o `up()` reativou naquele
     * banco, e essa informacao nao sobrevive ao processo (as linhas reativadas
     * ficam indistinguiveis das que ja estavam ativas). Entre nao desfazer e
     * desfazer demais, esta migration escolhe nao desfazer: um `down()` que
     * nao reverte e um incomodo; um que apaga configuracao de cliente e um
     * incidente. Quem precisar mesmo do estado antigo desliga as chaves pela
     * tela, empresa por empresa, sabendo quais.
     */
    public function down(): void
    {
        Log::info('IA: rollback do reparo das chaves de empresa e no-op por desenho', [
            'motivo' => 'desativar todas as ai_configs de empresa iria muito alem do que o up() fez',
        ]);
    }
};
