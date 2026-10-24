<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ticket_mensagem_anexos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_mensagem_id')->constrained('ticket_mensagens')->onDelete('cascade');
            $table->string('nome_original');
            $table->string('caminho');
            $table->string('tipo_mime')->nullable();
            $table->unsignedBigInteger('tamanho')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_mensagem_anexos');
    }
};
