<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('planos', function (Blueprint $table) {
            // Nulo = plano sem IA. Sem backfill: definir cota agora seria chute,
            // e as fases 1-2 existem justamente para gerar o dado que embasa.
            $table->unsignedInteger('creditos_ia_mensais')->nullable()->after('limite_envelopes_greensign');
        });
    }

    public function down(): void
    {
        Schema::table('planos', function (Blueprint $table) {
            $table->dropColumn('creditos_ia_mensais');
        });
    }
};
