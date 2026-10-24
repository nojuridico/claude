<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            // Sobrepoe o limite do plano quando preenchido (excecao pontual pra empresa)
            $table->decimal('limite_armazenamento_gb_customizado', 8, 2)->nullable()->after('prompt_risco_personalizado');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn('limite_armazenamento_gb_customizado');
        });
    }
};
