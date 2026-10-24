<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modelos', function (Blueprint $table) {
            $table->string('origem_versao', 20)->nullable()->after('modelo_admin_id');
        });

        // Backfill dos modelos que ja vieram da biblioteca: no momento da
        // copia, a versao do modelo era a da origem. E a melhor aproximacao
        // disponivel, e melhor que nulo, que diria "nunca veio da biblioteca".
        DB::statement('
            UPDATE modelos m
            JOIN modelos_admin ma ON ma.id = m.modelo_admin_id
            SET m.origem_versao = ma.versao
            WHERE m.modelo_admin_id IS NOT NULL AND m.origem_versao IS NULL
        ');
    }

    public function down(): void
    {
        Schema::table('modelos', function (Blueprint $table) {
            $table->dropColumn('origem_versao');
        });
    }
};
