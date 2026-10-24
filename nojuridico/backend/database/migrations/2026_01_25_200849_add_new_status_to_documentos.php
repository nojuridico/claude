<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Alterar ENUM para incluir cancelado e expirado
        DB::statement("ALTER TABLE documentos MODIFY COLUMN status ENUM('rascunho', 'em_revisao', 'enviado_assinatura', 'assinado', 'em_execucao', 'finalizado', 'rescindido', 'cancelado', 'expirado') DEFAULT 'rascunho'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE documentos MODIFY COLUMN status ENUM('rascunho', 'em_revisao', 'enviado_assinatura', 'assinado', 'em_execucao', 'finalizado', 'rescindido') DEFAULT 'rascunho'");
    }
};
