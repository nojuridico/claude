<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('obrigacoes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contrato_id')->nullable()->constrained('contratos')->cascadeOnDelete();
            $table->foreignId('documento_id')->nullable()->constrained('documentos')->cascadeOnDelete();
            $table->string('descricao');
            $table->date('data_validade');
            $table->json('alerta_dias')->nullable(); // [7, 15, 30] - dias antes do vencimento
            $table->boolean('notificado')->default(false);
            $table->timestamps();

            $table->index(['empresa_id', 'data_validade']);
            $table->index(['contrato_id']);
            $table->index(['documento_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('obrigacoes');
    }
};
