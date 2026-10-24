<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Passa para `gpt-6-luna` as configuracoes de IA das EMPRESAS com chave
 * propria (`ai_configs.empresa_id` preenchido), a pedido do dono do produto
 * em 23/09/2026 -- a da plataforma ja foi em
 * `2026_09_23_100000_trocar_modelo_ia_da_plataforma_para_gpt6_luna`.
 *
 * So provedor `openai`: o modelo nao existe em outro provedor.
 *
 * O modelo anterior de CADA linha fica em `ai_config_modelos_anteriores`,
 * para o `down()` devolver exatamente o que cada empresa tinha (nem todas
 * estavam no mesmo modelo).
 */
return new class extends Migration
{
    private const MODELO_NOVO = 'gpt-6-luna';

    public function up(): void
    {
        Schema::create('ai_config_modelos_anteriores', function (Blueprint $table) {
            $table->unsignedBigInteger('ai_config_id')->primary();
            $table->string('modelo');
            $table->timestamp('trocado_em');
        });

        $configs = DB::table('ai_configs')
            ->whereNotNull('empresa_id')
            ->where('provider', 'openai')
            ->where('model', '!=', self::MODELO_NOVO)
            ->get(['id', 'model']);

        foreach ($configs as $config) {
            DB::table('ai_config_modelos_anteriores')->insert([
                'ai_config_id' => $config->id,
                'modelo' => $config->model,
                'trocado_em' => now(),
            ]);
            DB::table('ai_configs')->where('id', $config->id)->update([
                'model' => self::MODELO_NOVO,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('ai_config_modelos_anteriores')->get() as $anterior) {
            DB::table('ai_configs')
                ->where('id', $anterior->ai_config_id)
                ->where('model', self::MODELO_NOVO)
                ->update(['model' => $anterior->modelo, 'updated_at' => now()]);
        }

        Schema::dropIfExists('ai_config_modelos_anteriores');
    }
};
