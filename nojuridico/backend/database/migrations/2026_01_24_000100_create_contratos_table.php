<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('contratos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->onDelete('cascade');
            $table->foreignId('modelo_id')->constrained('modelos')->onDelete('cascade');
            $table->string('nome'); // Nome do contrato gerado
            $table->foreignId('contratante_id')->nullable()->constrained('partes')->onDelete('set null');
            $table->foreignId('contratado_id')->nullable()->constrained('partes')->onDelete('set null');
            $table->json('dados_preenchidos')->nullable(); // JSON com valores dos campos avulsos
            $table->string('arquivo_gerado')->nullable(); // URL do DOCX gerado
            $table->enum('status', ['rascunho', 'finalizado', 'assinado', 'cancelado'])->default('rascunho');
            $table->text('observacoes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamps();

            $table->index(['empresa_id', 'status']);
            $table->index(['empresa_id', 'modelo_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contratos');
    }
};
