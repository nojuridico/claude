<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Troca o modelo da configuracao de IA DA PLATAFORMA de `gpt-4o` para
 * `gpt-5.6-luna` (OpenAI) -- ver
 * docs/superpowers/specs/2026-09-22-ia-busca-em-documentos.md, Parte A.
 *
 * SO a linha da plataforma. NUNCA as configuracoes de EMPRESA
 * (`ai_configs.empresa_id` preenchido): no modelo hibrido a empresa com
 * `ia_origem = propria` cadastrou a propria chave e escolheu o proprio
 * modelo (ver `AiConfig::paraEmpresa`) -- essa escolha e dela, nao nossa
 * para mudar por baixo dela num deploy de plataforma.
 *
 * "A linha da plataforma" e identificada pelo MESMO criterio que
 * `AiConfig::daPlataforma()` usa em produção -- `empresa_id IS NULL`,
 * `ativo = true`, a de MENOR id entre essas. Repetir a regra aqui (em vez de
 * assumir "so existe uma global ativa") e defensivo contra qualquer banco
 * onde `2026_08_29_120002_consolidar_config_ia_da_plataforma` nao tenha
 * rodado ou tenha deixado mais de uma global ativa por algum motivo --
 * atualizar so a de menor id mantem a troca alinhada com qual config o
 * `AiService::paraAdmin()`/`paraEmpresa()` de fato usa.
 *
 * Globais INATIVAS (a duplicata que a 120002 desativou, preservada no banco
 * de proposito) NAO sao tocadas: nao sao "a config da plataforma" em uso, e
 * mudar o `model` delas nao teria efeito nenhum a mais que confundir uma
 * auditoria futura de "qual config tinha qual modelo, quando".
 */
return new class extends Migration
{
    private const MODELO_NOVO = 'gpt-5.6-luna';

    private const MODELO_ANTERIOR = 'gpt-4o';

    public function up(): void
    {
        $idDaPlataforma = DB::table('ai_configs')
            ->whereNull('empresa_id')
            ->where('ativo', true)
            ->orderBy('id')
            ->value('id');

        // Sem config de plataforma ativa (banco vazio, ambiente novo antes
        // do seeder): nada a trocar, e nao e erro -- o seeder/cadastro
        // manual que vier depois grava o modelo certo direto.
        if ($idDaPlataforma !== null) {
            DB::table('ai_configs')
                ->where('id', $idDaPlataforma)
                ->update([
                    'model' => self::MODELO_NOVO,
                    'updated_at' => now(),
                ]);
        }
    }

    /**
     * Volta para `gpt-4o`, filtrando por `model = 'gpt-5.6-luna'` (nao por
     * id memorizado -- o `down()` roda num processo `artisan` novo, sem o
     * estado do `up()`): so pode ter chegado nesse modelo, numa config
     * global, atraves do `up()` acima ou de alguem escolhendo o mesmo nome a
     * mao no /admin depois do deploy -- risco aceito, igual ao de qualquer
     * rollback que reverte por valor em vez de por id.
     */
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
