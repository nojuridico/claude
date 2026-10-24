<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('modelos', function (Blueprint $table) {
            $table->foreignId('modelo_admin_id')
                ->nullable()
                ->after('empresa_id')
                ->constrained('modelos_admin')
                ->nullOnDelete();

            $table->index('modelo_admin_id');
        });
    }

    public function down(): void
    {
        Schema::table('modelos', function (Blueprint $table) {
            $table->dropForeign(['modelo_admin_id']);
            $table->dropIndex(['modelo_admin_id']);
            $table->dropColumn('modelo_admin_id');
        });
    }
};
