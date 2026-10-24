<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ia_consumos', function (Blueprint $table) {
            // De onde saiu o debito: cota do plano (renova a cada ciclo) ou
            // pacote comprado (nao expira). Default 'cota' cobre as linhas ja
            // gravadas antes desta tarefa — todas saiam da cota, porque nao
            // havia compra ainda.
            $table->enum('origem_credito', ['cota', 'compra'])->default('cota')->after('creditos');
        });
    }

    public function down(): void
    {
        Schema::table('ia_consumos', function (Blueprint $table) {
            $table->dropColumn('origem_credito');
        });
    }
};
