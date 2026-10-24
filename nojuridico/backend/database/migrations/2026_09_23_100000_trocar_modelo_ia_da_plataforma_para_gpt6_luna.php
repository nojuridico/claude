<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Troca o modelo da configuracao de IA DA PLATAFORMA de `gpt-5.6-luna` para
 * `gpt-6-luna` (OpenAI, lancado em 23/09/2026 pela metade do preco).
 *
 * Mesmas regras de `2026_09_22_110000_trocar_modelo_ia_da_plataforma_para_luna`:
 * SO a linha da plataforma (`empresa_id IS NULL`, `ativo = true`, a de menor
 * id -- o criterio de `AiConfig::daPlataforma()`), NUNCA as configuracoes de
 * empresa com chave propria, que escolheram o proprio modelo.
 *
 * Depende de `AiService::ehModeloDeRaciocinio()` reconhecer `gpt-6`: sem
 * isso o chat com ferramentas iria sem `reasoning_effort = none` e a API
 * recusaria a chamada.
 */
return new class extends Migration
{
    private const MODELO_NOVO = 'gpt-6-luna';

    private const MODELO_ANTERIOR = 'gpt-5.6-luna';

    public function up(): void
    {
        $idDaPlataforma = DB::table('ai_configs')
            ->whereNull('empresa_id')
            ->where('ativo', true)
            ->orderBy('id')
            ->value('id');

        if ($idDaPlataforma !== null) {
            DB::table('ai_configs')
                ->where('id', $idDaPlataforma)
                ->update([
                    'model' => self::MODELO_NOVO,
                    'updated_at' => now(),
                ]);
        }
    }

    /** Volta por valor, como a migration anterior -- ver o `down()` dela. */
    public function down(): void
    {
        DB::table('ai_configs')
            ->whereNull('empresa_id')
            ->where('model', self::MODELO_NOVO)
            ->update([
                'model' => self::MODELO_ANTERIOR,
                'updated_at' => now(),
            ]);
    }
};
