<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('documento_historico', function (Blueprint $table) {
            $table->id();
            $table->foreignId('documento_id')->constrained('documentos')->cascadeOnDelete();
            $table->string('acao'); // Descrição da ação
            $table->text('detalhes')->nullable(); // Detalhes adicionais
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_nome')->nullable(); // Snapshot do nome para histórico
            $table->timestamps();

            $table->index('documento_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documento_historico');
    }
};
