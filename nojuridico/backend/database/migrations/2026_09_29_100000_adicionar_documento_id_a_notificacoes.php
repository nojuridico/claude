<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Aviso no sino ligado a um DOCUMENTO -- o primeiro e "documento assinado"
 * (Ajustes 09/26, slide 1: "notificar dentro da plataforma quando assinar
 * contratos"). O clique leva para /arquivos?documento={id}.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('notificacoes', function (Blueprint $table) {
            $table->foreignId('documento_id')->nullable()->after('obrigacao_id')->constrained('documentos')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('notificacoes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('documento_id');
        });
    }
};
