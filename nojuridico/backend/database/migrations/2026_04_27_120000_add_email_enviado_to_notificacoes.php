<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('notificacoes', function (Blueprint $table) {
            // Marca se a notificacao ja foi incluida no digest diario por email
            $table->boolean('email_enviado')->default(false)->after('lida');
            $table->timestamp('email_enviado_em')->nullable()->after('email_enviado');
            $table->index(['email_enviado', 'admin'], 'notificacoes_digest_idx');
        });
    }

    public function down(): void
    {
        Schema::table('notificacoes', function (Blueprint $table) {
            $table->dropIndex('notificacoes_digest_idx');
            $table->dropColumn(['email_enviado', 'email_enviado_em']);
        });
    }
};
