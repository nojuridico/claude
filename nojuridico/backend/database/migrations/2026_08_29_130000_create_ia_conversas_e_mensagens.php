<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ia_conversas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            // cascadeOnDelete de proposito, diferente de ia_consumos: o
            // historico de chat e do titular, e a exclusao de conta (LGPD,
            // 28/08) apaga junto. O extrato de consumo (ia_consumos) e da
            // empresa e fica.
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // Primeiras palavras da 1a mensagem; null ate a conversa ter uma.
            $table->string('titulo')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'empresa_id', 'updated_at']);
        });

        Schema::create('ia_mensagens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversa_id')->constrained('ia_conversas')->cascadeOnDelete();
            $table->enum('papel', ['usuario', 'assistente']);
            $table->text('conteudo');
            // nullOnDelete: se o consumo (linha imutavel do ledger) um dia
            // sumir por alguma razao operacional, a mensagem nao precisa ir
            // junto — so perde o vinculo com o que custou.
            $table->foreignId('ia_consumo_id')->nullable()->constrained('ia_consumos')->nullOnDelete();
            $table->timestamps();

            $table->index(['conversa_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ia_mensagens');
        Schema::dropIfExists('ia_conversas');
    }
};
