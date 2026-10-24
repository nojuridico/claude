<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Alterar ENUM para incluir 'revisado' (depois de em_revisao)
        DB::statement("ALTER TABLE documentos MODIFY COLUMN status ENUM('rascunho', 'em_revisao', 'revisado', 'enviado_assinatura', 'assinado', 'em_execucao', 'finalizado', 'rescindido', 'cancelado', 'expirado') DEFAULT 'rascunho'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE documentos MODIFY COLUMN status ENUM('rascunho', 'em_revisao', 'enviado_assinatura', 'assinado', 'em_execucao', 'finalizado', 'rescindido', 'cancelado', 'expirado') DEFAULT 'rascunho'");
    }
};
