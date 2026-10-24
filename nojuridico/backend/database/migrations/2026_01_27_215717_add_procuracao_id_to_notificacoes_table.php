<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('notificacoes', function (Blueprint $table) {
            $table->foreignId('procuracao_id')->nullable()->after('ticket_id')->constrained('procuracoes')->onDelete('cascade');
            $table->integer('dias_antes_vencimento')->nullable()->after('procuracao_id');

            // Índice para evitar duplicatas
            $table->unique(['procuracao_id', 'dias_antes_vencimento'], 'notificacoes_procuracao_dias_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('notificacoes', function (Blueprint $table) {
            $table->dropUnique('notificacoes_procuracao_dias_unique');
            $table->dropForeign(['procuracao_id']);
            $table->dropColumn(['procuracao_id', 'dias_antes_vencimento']);
        });
    }
};
