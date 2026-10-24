<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('configuracoes_saas', function (Blueprint $table) {
            $table->decimal('valor_hora', 10, 2)->default(0)->after('cnpj');
        });

        Schema::table('demandas', function (Blueprint $table) {
            $table->decimal('valor_hora', 10, 2)->default(0)->after('tempo_total_segundos');
        });
    }

    public function down(): void
    {
        Schema::table('configuracoes_saas', function (Blueprint $table) {
            $table->dropColumn('valor_hora');
        });

        Schema::table('demandas', function (Blueprint $table) {
            $table->dropColumn('valor_hora');
        });
    }
};
