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
        Schema::table('certidoes', function (Blueprint $table) {
            // Nomes/partes mencionados na certidao (extraido por IA quando possivel)
            // Ex: nome do executado em certidao de processos, nome do socio em certidao da empresa, etc.
            $table->text('nome_envolvidos')->nullable()->after('orgao_emissor');
        });
    }

    public function down(): void
    {
        Schema::table('certidoes', function (Blueprint $table) {
            $table->dropColumn('nome_envolvidos');
        });
    }
};
