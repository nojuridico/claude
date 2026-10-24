<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documentos', function (Blueprint $table) {
            // Nulo e o estado correto: a maioria dos documentos nao e dinheiro.
            // Por isso nao ha backfill — nao existe valor certo para inventar.
            $table->enum('financeiro_direcao', ['a_receber', 'a_pagar'])
                ->nullable()->after('valor_contrato');
            $table->enum('financeiro_status', ['em_aberto', 'concluido'])
                ->nullable()->after('financeiro_direcao');
            $table->date('financeiro_liquidado_em')->nullable()->after('financeiro_status');

            // O dashboard filtra por direcao e status juntos em toda consulta.
            $table->index(['empresa_id', 'financeiro_direcao', 'financeiro_status'], 'documentos_financeiro_idx');
        });
    }

    public function down(): void
    {
        Schema::table('documentos', function (Blueprint $table) {
            $table->dropIndex('documentos_financeiro_idx');
            $table->dropColumn(['financeiro_direcao', 'financeiro_status', 'financeiro_liquidado_em']);
        });
    }
};
