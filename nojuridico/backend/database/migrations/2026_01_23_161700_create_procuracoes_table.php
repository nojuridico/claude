<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('procuracoes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->onDelete('cascade');
            $table->foreignId('parte_outorgante_id')->constrained('partes')->onDelete('cascade');
            $table->foreignId('parte_outorgado_id')->constrained('partes')->onDelete('cascade');
            $table->string('anexo')->nullable(); // URL do arquivo anexo
            $table->longText('poderes_outorgados')->nullable();
            $table->date('data_emissao')->nullable();
            $table->date('data_validade')->nullable();
            $table->enum('risco', ['baixo', 'medio', 'alto'])->default('baixo');
            $table->boolean('ativo')->default(true);
            $table->timestamps();

            // Índices
            $table->index(['empresa_id', 'ativo']);
            $table->index('data_validade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('procuracoes');
    }
};
