<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Adicionar valor_hora ao usuário
        Schema::table('users', function (Blueprint $table) {
            $table->decimal('valor_hora', 10, 2)->nullable()->after('setores_ids');
        });

        // Adicionar campos de lançamento manual às entries
        Schema::table('timesheet_entries', function (Blueprint $table) {
            $table->boolean('manual')->default(false)->after('fechado');
            $table->decimal('valor_hora_usado', 10, 2)->nullable()->after('manual');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('valor_hora');
        });
        Schema::table('timesheet_entries', function (Blueprint $table) {
            $table->dropColumn(['manual', 'valor_hora_usado']);
        });
    }
};
