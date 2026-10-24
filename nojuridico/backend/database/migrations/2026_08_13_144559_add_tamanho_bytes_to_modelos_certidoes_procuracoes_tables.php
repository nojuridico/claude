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
        Schema::table('modelos', function (Blueprint $table) {
            $table->unsignedBigInteger('tamanho_bytes')->nullable()->after('arquivo_docx');
        });
        Schema::table('certidoes', function (Blueprint $table) {
            $table->unsignedBigInteger('tamanho_bytes')->nullable()->after('anexo');
        });
        Schema::table('procuracoes', function (Blueprint $table) {
            $table->unsignedBigInteger('tamanho_bytes')->nullable()->after('anexo');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('modelos', function (Blueprint $table) {
            $table->dropColumn('tamanho_bytes');
        });
        Schema::table('certidoes', function (Blueprint $table) {
            $table->dropColumn('tamanho_bytes');
        });
        Schema::table('procuracoes', function (Blueprint $table) {
            $table->dropColumn('tamanho_bytes');
        });
    }
};
