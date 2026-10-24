<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('configuracoes_saas', function (Blueprint $table) {
            $table->string('politicas_gerais')->nullable()->after('termos_uso');
            $table->string('politicas_privacidade')->nullable()->after('politicas_gerais');
        });
    }

    public function down(): void
    {
        Schema::table('configuracoes_saas', function (Blueprint $table) {
            $table->dropColumn(['politicas_gerais', 'politicas_privacidade']);
        });
    }
};
