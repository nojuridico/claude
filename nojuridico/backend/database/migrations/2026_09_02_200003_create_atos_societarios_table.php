<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * O ato e a unidade de mudanca societaria. A fonte oficial da situacao da
     * sociedade e o ultimo ato REGISTRADO E VALIDADO -- nunca a ultima minuta.
     *
     * `versao_base_id` / `versao_resultante_id` ficam sem FK aqui: a tabela
     * `versoes_societarias` (200004) aponta de volta para esta. As duas FKs
     * cruzadas entram em 200008.
     */
    public function up(): void
    {
        Schema::create('atos_societarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->foreignId('sociedade_id')->constrained('sociedades')->cascadeOnDelete();

            $table->string('tipo_ato', 40);
            // ATO-{ano}-{seq:04d}, sequencial por empresa (AtoSocietario::boot).
            $table->string('numero', 20);
            // Sequencia dentro da sociedade: 1a, 2a alteracao...
            $table->unsignedInteger('ordem');

            $table->string('titulo', 200);
            $table->text('descricao')->nullable();

            $table->date('data_assinatura')->nullable();
            $table->date('data_registro')->nullable();
            $table->string('orgao_registro', 120)->nullable();
            $table->string('protocolo', 80)->nullable();

            $table->string('status', 30)->default('rascunho');

            // Versao vigente no momento da criacao / versao que a validacao gerou.
            $table->unsignedBigInteger('versao_base_id')->nullable();
            $table->unsignedBigInteger('versao_resultante_id')->nullable();

            $table->foreignId('criado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('validado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validado_em')->nullable();

            // Trilha de cancelamento (motivo e obrigatorio na acao, T2).
            $table->timestamp('cancelado_em')->nullable();
            $table->foreignId('cancelado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->text('motivo_cancelamento')->nullable();

            $table->timestamps();

            // Numero duplicado seria colisao de identidade visivel ao cliente:
            // melhor estourar na hora do que conviver com dois ATO-2026-0001.
            $table->unique(['empresa_id', 'numero']);
            $table->unique(['sociedade_id', 'ordem']);
            $table->index(['empresa_id', 'status']);
            $table->index(['sociedade_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('atos_societarios');
    }
};
