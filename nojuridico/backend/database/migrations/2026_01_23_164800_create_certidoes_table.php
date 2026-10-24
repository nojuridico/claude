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
        Schema::create('certidoes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->onDelete('cascade');
            $table->string('nome');
            $table->string('categoria')->nullable();
            $table->string('orgao_emissor')->nullable();
            $table->date('data_emissao')->nullable();
            $table->date('data_vencimento')->nullable();
            $table->boolean('certidao_obrigatoria')->default(false);
            $table->boolean('certidao_ativa_monitoramento')->default(false);
            $table->string('anexo')->nullable();
            $table->boolean('possui_apontamentos_pendencias')->default(false);
            $table->boolean('ativa')->default(true);
            $table->timestamps();

            // Índices
            $table->index(['empresa_id', 'ativa']);
            $table->index('data_vencimento');
            $table->index('categoria');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('certidoes');
    }
};
