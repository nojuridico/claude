<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O aviso da notificacao extrajudicial usa o sino que ja existe -- nenhum
 * canal novo. O padrao da casa e uma coluna de vinculo por dominio
 * (ticket_id, procuracao_id, certidao_id, obrigacao_id,
 * obrigacao_societaria_id) lida por Notificacao::getDeepLinkAttribute(); sem
 * ela o aviso cai no fallback e joga o usuario no /dashboard.
 *
 * `after('obrigacao_id')` e nao o vizinho de baixo (`obrigacao_societaria_id`,
 * de 2026_09_03): num banco criado do zero aquela coluna ainda nao existe
 * quando esta migration roda.
 *
 * O guard do `hasColumn` e cicatriz de merge, nao paranoia: esta coluna foi
 * criada duas vezes em paralelo no mesmo branch -- aqui e em
 * `2026_08_30_110000_add_notificacao_extrajudicial_to_notificacoes.php`, que
 * o merge removeu por ser a mais nova no banco (esta ja rodou em staging).
 * Quem rodou a outra antes do merge tem a coluna e nao tem esta linha na
 * tabela `migrations`: sem o guard, o proximo `migrate` quebraria com coluna
 * duplicada.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('notificacoes', 'notificacao_extrajudicial_id')) {
            return;
        }

        Schema::table('notificacoes', function (Blueprint $table) {
            $table->foreignId('notificacao_extrajudicial_id')->nullable()->after('obrigacao_id')
                ->constrained('notificacoes_extrajudiciais')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('notificacoes', function (Blueprint $table) {
            $table->dropForeign(['notificacao_extrajudicial_id']);
            $table->dropColumn('notificacao_extrajudicial_id');
        });
    }
};
