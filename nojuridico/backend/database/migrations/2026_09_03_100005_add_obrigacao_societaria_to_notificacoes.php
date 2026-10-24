<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Alerta de obrigacao societaria usa o sino que ja existe -- nenhum canal
     * novo. O padrao da casa e uma coluna de vinculo por dominio (ticket_id,
     * procuracao_id, certidao_id, obrigacao_id) lida por
     * Notificacao::getDeepLinkAttribute().
     *
     * Cuidado com o nome: `obrigacao_id` ja e a obrigacao CONTRATUAL do modulo
     * Documentos. Esta e outra coisa, por isso `obrigacao_societaria_id`.
     */
    public function up(): void
    {
        Schema::table('notificacoes', function (Blueprint $table) {
            $table->foreignId('obrigacao_societaria_id')->nullable()->after('obrigacao_id')
                ->constrained('obrigacoes_societarias')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('notificacoes', function (Blueprint $table) {
            $table->dropForeign(['obrigacao_societaria_id']);
            $table->dropColumn('obrigacao_societaria_id');
        });
    }
};
