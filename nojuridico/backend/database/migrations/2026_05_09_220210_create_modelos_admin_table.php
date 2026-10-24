<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('modelos_admin', function (Blueprint $table) {
            $table->id();
            $table->string('nome');
            $table->string('categoria')->nullable();
            $table->text('descricao')->nullable();
            $table->json('partes_labels')->nullable();
            $table->string('arquivo_docx', 500)->nullable();
            $table->enum('tipo_template', ['docx', 'html'])->default('docx');
            $table->longText('conteudo_html')->nullable();
            $table->string('versao', 20)->default('1.0');
            $table->boolean('ativo')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('ativo');
            $table->index('categoria');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('modelos_admin');
    }
};
