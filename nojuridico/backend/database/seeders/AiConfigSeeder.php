<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\AiConfig;

class AiConfigSeeder extends Seeder
{
    public function run(): void
    {
        // 'gpt-6-luna': mesmo modelo que
        // `2026_09_23_100000_trocar_modelo_ia_da_plataforma_para_gpt6_luna`
        // grava num banco ja existente -- um banco novo (sem essa linha
        // ainda) precisa nascer no modelo certo, sem depender de uma
        // migration que so tem o que trocar quando ja existe algo.
        AiConfig::firstOrCreate(
            ['provider' => 'openai', 'model' => 'gpt-6-luna'],
            [
                'api_key' => env('OPENAI_API_KEY', 'SUA_CHAVE_OPENAI_AQUI'),
                'api_url' => 'https://api.openai.com/v1',
                'ativo' => true,
                'max_tokens' => 4096,
                'temperature' => 0.7,
                'config_extra' => null,
            ]
        );

        AiConfig::firstOrCreate(
            ['provider' => 'openai', 'model' => 'gpt-4o-mini'],
            [
                'api_key' => env('OPENAI_API_KEY', 'SUA_CHAVE_OPENAI_AQUI'),
                'api_url' => 'https://api.openai.com/v1',
                'ativo' => false,
                'max_tokens' => 4096,
                'temperature' => 0.5,
                'config_extra' => null,
            ]
        );
    }
}
