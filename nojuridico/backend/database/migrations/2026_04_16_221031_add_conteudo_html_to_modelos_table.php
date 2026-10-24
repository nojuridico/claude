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
            $table->enum('tipo_template', ['docx', 'html'])->default('docx')->after('arquivo_docx');
            $table->longText('conteudo_html')->nullable()->after('tipo_template');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('modelos', function (Blueprint $table) {
            $table->dropColumn(['tipo_template', 'conteudo_html']);
        });
    }
};
