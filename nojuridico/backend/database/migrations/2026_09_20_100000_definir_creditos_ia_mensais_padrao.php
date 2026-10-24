<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cota inicial de IA dos planos: 15 creditos por mes.
 *
 * Fecha a armadilha registrada em docs/DEPLOY.md. A migration
 * `2026_08_29_120002_consolidar_config_ia_da_plataforma` desativa as chaves de
 * IA proprias de cada empresa na mesma leva em que o `IaExecutor` passa a
 * exigir cota do plano (`2026_08_29_120001`, coluna nullable e sem backfill).
 * Com `creditos_ia_mensais` nulo em producao, toda chamada de IA de toda
 * empresa passaria a responder 402 `plano_sem_ia` no instante do deploy --
 * inclusive das empresas que hoje usam chave propria e funcionam.
 *
 * O valor 15 e decisao do dono do produto ("por enquanto", 20/09). Nao e um
 * numero que o codigo poderia inventar; por isso ele entra aqui explicitamente,
 * e nao como default de coluna.
 *
 * Toca SO as linhas nulas: plano que ja tem cota definida (o staging, por
 * exemplo, ou qualquer ajuste feito a mao no /admin/planos antes deste deploy)
 * fica exatamente como esta. Isso tambem torna a migration segura de rodar
 * duas vezes.
 *
 * Planos sem o modulo `ia` nao sao prejudicados por receber a cota: quem
 * bloqueia esses e a checagem de modulo do plano, antes da cota.
 */
return new class extends Migration
{
    private const COTA_INICIAL = 15;

    public function up(): void
    {
        DB::table('planos')
            ->whereNull('creditos_ia_mensais')
            ->update(['creditos_ia_mensais' => self::COTA_INICIAL]);
    }

    /**
     * Sem volta automatica, de proposito.
     *
     * Depois do `up`, nao ha como distinguir o plano que recebeu 15 aqui do
     * plano que ja tinha 15 por escolha de alguem. Zerar os dois devolveria a
     * plataforma ao estado em que a IA responde 402 para todo mundo -- o
     * defeito que esta migration existe para evitar. Quem quiser mudar a cota
     * muda em /admin/planos, que e onde essa decisao mora.
     */
    public function down(): void
    {
        // Intencionalmente vazio.
    }
};
