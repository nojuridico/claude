<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('documento_ar_digital_envios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('documento_id')->constrained()->onDelete('cascade');
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->uuid('identificador_cliente');
            $table->string('assunto')->nullable();
            $table->string('status')->default('enviado');
            $table->timestamp('enviado_em')->nullable();
            $table->json('destinatarios')->nullable();
            $table->json('resposta_bruta')->nullable();
            $table->text('erro_mensagem')->nullable();
            $table->timestamps();

            $table->index(['documento_id', 'status']);
            $table->index(['empresa_id', 'status']);
            $table->index('identificador_cliente');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documento_ar_digital_envios');
    }
};
