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
        Schema::create('certidao_apontamentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->onDelete('cascade');
            $table->foreignId('certidao_id')->constrained('certidoes')->onDelete('cascade');
            $table->string('nome');
            $table->text('descricao_apontamento')->nullable();
            $table->timestamps();

            // Índices
            $table->index(['certidao_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('certidao_apontamentos');
    }
};
