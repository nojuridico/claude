<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * De onde sai a IA de cada empresa: a chave dela (`propria`) ou o plano de
 * creditos da NoJuridico (`plataforma`).
 *
 * O default e `plataforma` porque e o unico default seguro: quem nasce assim
 * consome credito, e credito e coisa nossa. Marcar `propria` por engano faria
 * a NoJuridico deixar de cobrar de quem contratou o plano; nao marcar por
 * engano so faz a empresa consumir credito ate arrumar a origem na tela.
 */
return new class extends Migration
{
    private const CONSOLIDACAO = '2026_08_29_120002_consolidar_config_ia_da_plataforma';

    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->enum('ia_origem', ['propria', 'plataforma'])
                ->default('plataforma')
                ->after('prompt_risco_personalizado');
        });

        $this->marcarOrigens();
    }

    /**
     * Marca `propria` para quem usa chave propria — por um de dois criterios,
     * conforme o banco em que esta rodando.
     *
     * Publico e separado do `up()` de proposito: com `RefreshDatabase` a
     * migration roda sobre um banco vazio, antes de qualquer fixture, entao os
     * criterios so podem ser exercitados por um teste que a chame de novo.
     *
     * @return string o criterio usado — 'ativo' ou 'heuristica'
     */
    public function marcarOrigens(): string
    {
        $perdeuOAtivo = $this->informacaoDoAtivoFoiPerdida();

        $candidatas = DB::table('ai_configs')
            ->whereNotNull('empresa_id')
            // Gemini fica de fora nos DOIS criterios: `AiService` recusa
            // qualquer provider que nao seja OpenAI, entao marcar `propria`
            // uma empresa cujo unico config e Gemini nao devolveria a chave
            // dela — derrubaria a IA dela inteira, porque
            // `AiConfig::paraEmpresa` nao cai na chave da plataforma quando a
            // origem e `propria`.
            ->where('provider', 'openai')
            ->whereNotNull('api_key')
            ->where('api_key', '!=', '');

        if (!$perdeuOAtivo) {
            // Criterio 'ativo': o banco ainda sabe quem estava ligado, entao
            // nao ha o que adivinhar. Chave desligada continua desligada —
            // quem desligou a propria chave de proposito nao pode voltar a
            // pagar a OpenAI por causa de uma migration.
            $candidatas->where('ativo', true);
        }

        $empresas = $candidatas->distinct()->pluck('empresa_id');

        if ($empresas->isNotEmpty()) {
            DB::table('empresas')->whereIn('id', $empresas)->update(['ia_origem' => 'propria']);
        }

        $criterio = $perdeuOAtivo ? 'heuristica' : 'ativo';

        Log::info('IA: origem marcada pelo modelo hibrido', [
            'criterio' => $criterio,
            'empresas_propria' => $empresas->count(),
        ]);

        return $criterio;
    }

    /**
     * A `120002` desativou todas as chaves de empresa de uma vez, sem gravar o
     * estado anterior em lugar nenhum — nem coluna de backup, nem tabela
     * espelho, nem log, e o `UPDATE` foi sem `WHERE ativo = 1`, entao ate o
     * `updated_at` foi sobrescrito para as linhas que ja estavam inativas.
     * Onde ela rodou COM AQUELE codigo, `ativo` deixou de ser informacao e so
     * resta a heuristica (config com `api_key` de verdade). Onde ela nao
     * rodou, `ativo` e a verdade e deve ser respeitado.
     *
     * Tres condicoes, todas necessarias, e a duvida sempre cai no lado
     * conservador (respeitar o `ativo`):
     *
     * 1. Ela consta da tabela `migrations`. Se nao consta, nunca rodou.
     * 2. O `batch` dela e MENOR que o maior `batch` da tabela — ou seja, ela
     *    rodou num deploy ANTERIOR. Se rodou agora, nesta mesma leva, foi com
     *    o codigo atual, que nao desativa mais nada (ver o arquivo dela).
     * 3. O banco ainda esta exatamente como aquele codigo o deixava: nenhuma
     *    chave de empresa ativa. Se alguma esta ativa, alguem religou depois —
     *    ou seja, `ativo` voltou a significar alguma coisa.
     */
    private function informacaoDoAtivoFoiPerdida(): bool
    {
        $batch = DB::table('migrations')->where('migration', self::CONSOLIDACAO)->value('batch');

        if ($batch === null) {
            return false;
        }

        if ((int) $batch >= (int) DB::table('migrations')->max('batch')) {
            return false;
        }

        return !DB::table('ai_configs')
            ->whereNotNull('empresa_id')
            ->where('ativo', true)
            ->exists();
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn('ia_origem');
        });
    }
};
