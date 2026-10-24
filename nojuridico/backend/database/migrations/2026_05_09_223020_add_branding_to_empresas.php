<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->string('logo', 500)->nullable()->after('uf');
            $table->string('cor_primaria', 7)->nullable()->after('logo');
            $table->string('cor_secundaria', 7)->nullable()->after('cor_primaria');
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn(['logo', 'cor_primaria', 'cor_secundaria']);
        });
    }
};
