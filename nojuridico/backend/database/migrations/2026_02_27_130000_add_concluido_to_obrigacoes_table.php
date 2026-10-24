<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('obrigacoes', function (Blueprint $table) {
            $table->boolean('concluido')->default(false)->after('notificado');
            $table->timestamp('data_conclusao')->nullable()->after('concluido');
        });
    }

    public function down(): void
    {
        Schema::table('obrigacoes', function (Blueprint $table) {
            $table->dropColumn(['concluido', 'data_conclusao']);
        });
    }
};
