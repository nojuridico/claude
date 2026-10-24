<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // MySQL: Alterar ENUM para incluir 'assinatura'
        DB::statement("ALTER TABLE modelo_campos MODIFY COLUMN tipo ENUM('texto', 'numero', 'moeda', 'data', 'textarea', 'select', 'assinatura') NOT NULL DEFAULT 'texto'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement("ALTER TABLE modelo_campos MODIFY COLUMN tipo ENUM('texto', 'numero', 'moeda', 'data', 'textarea', 'select') NOT NULL DEFAULT 'texto'");
    }
};
