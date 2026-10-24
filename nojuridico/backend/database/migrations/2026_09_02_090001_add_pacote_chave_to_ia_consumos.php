<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ia_consumos', function (Blueprint $table) {
            // Qual pacote do catalogo foi comprado (chave, ex.: 'p50'). So
            // preenchido em compra ('acao' = 'compra_pacote'); nulo em todo o
            // resto. Existe para o Admin poder recusar a remocao de um pacote
            // do catalogo que teve compra recente (ver IaCatalogo::salvar) —
            // sem isso nao ha como saber, a partir do extrato, qual chave do
            // catalogo gerou cada credito comprado.
            $table->string('pacote_chave', 20)->nullable()->after('origem_credito');
            $table->index(['pacote_chave', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('ia_consumos', function (Blueprint $table) {
            $table->dropIndex(['pacote_chave', 'created_at']);
            $table->dropColumn('pacote_chave');
        });
    }
};
