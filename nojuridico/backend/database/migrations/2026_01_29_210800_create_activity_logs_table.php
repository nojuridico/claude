<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->string('acao'); // created, updated, deleted
            $table->string('entidade'); // nome do model (ex: Documento, Parte, Certidao)
            $table->unsignedBigInteger('entidade_id'); // ID do registro afetado
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('empresa_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->json('dados_antes')->nullable(); // estado anterior (para update/delete)
            $table->json('dados_depois')->nullable(); // estado novo (para create/update)
            $table->json('campos_alterados')->nullable(); // lista de campos que mudaram
            $table->text('descricao')->nullable(); // descrição legível
            $table->timestamps();

            // Índices para consultas
            $table->index(['entidade', 'entidade_id']);
            $table->index('user_id');
            $table->index('empresa_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
    }
};
