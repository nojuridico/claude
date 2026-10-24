<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Alterar ENUM para adicionar 'pendente'
        DB::statement("ALTER TABLE tickets MODIFY COLUMN status ENUM('aberto', 'pendente', 'em_andamento', 'aguardando_resposta', 'resolvido', 'fechado') DEFAULT 'aberto'");
    }

    public function down(): void
    {
        // Reverter para ENUM original
        DB::statement("ALTER TABLE tickets MODIFY COLUMN status ENUM('aberto', 'em_andamento', 'aguardando_resposta', 'resolvido', 'fechado') DEFAULT 'aberto'");
    }
};
