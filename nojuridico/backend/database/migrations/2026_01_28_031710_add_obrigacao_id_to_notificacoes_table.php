<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('notificacoes', function (Blueprint $table) {
            $table->foreignId('obrigacao_id')->nullable()->after('procuracao_id')->constrained('obrigacoes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('notificacoes', function (Blueprint $table) {
            $table->dropForeign(['obrigacao_id']);
            $table->dropColumn('obrigacao_id');
        });
    }
};
