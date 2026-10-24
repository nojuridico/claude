<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ia_consumos', function (Blueprint $table) {
            $table->id();
            // nullOnDelete e nao cascade: o extrato imutavel que sustenta a
            // fatura nao pode sumir porque a empresa foi excluida — hoje
            // empresa e inativada, nao apagada, mas o contrato do model
            // (nunca atualiza, nunca apaga) vale tambem contra esse caso.
            $table->foreignId('empresa_id')->nullable()->constrained()->nullOnDelete();
            // nullOnDelete e nao cascade: o extrato que sustenta a fatura nao
            // pode sumir porque um usuario foi excluido (ver LGPD, 28/08).
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('acao', 50);
            $table->unsignedInteger('tokens_entrada')->default(0);
            $table->unsignedInteger('tokens_saida')->default(0);
            // Positivo debita, negativo credita (compra de pacote).
            $table->integer('creditos');
            $table->string('modelo', 100)->nullable();
            $table->unsignedInteger('custo_centavos')->default(0);
            $table->enum('medicao', ['provedor', 'estimada'])->default('provedor');
            $table->string('referencia', 191)->nullable();
            $table->date('ciclo_inicio');
            $table->timestamps();

            $table->index(['empresa_id', 'ciclo_inicio']);
            $table->index(['empresa_id', 'user_id', 'ciclo_inicio']);
            // Idempotencia do webhook do Stripe: a mesma cobranca nao credita duas vezes.
            $table->unique('referencia');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ia_consumos');
    }
};
