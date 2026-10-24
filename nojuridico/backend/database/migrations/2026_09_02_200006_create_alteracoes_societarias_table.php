<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * O que o ato MUDA, em forma estruturada. `dados_depois` e o contrato lido
     * pelo aplicador na validacao (e, na fatia C, escrito pela IA); o formato
     * por tipo esta na spec (secao "alteracoes_societarias").
     *
     * `dados_antes` e o snapshot tirado no momento da validacao, para a trilha
     * saber de onde se partiu.
     */
    public function up(): void
    {
        Schema::create('alteracoes_societarias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->foreignId('ato_id')->constrained('atos_societarios')->cascadeOnDelete();

            $table->string('tipo', 30);

            $table->json('dados_antes')->nullable();
            $table->json('dados_depois');

            $table->timestamp('aplicada_em')->nullable();
            $table->string('origem', 20)->default('manual');

            $table->timestamps();

            $table->index(['ato_id', 'tipo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alteracoes_societarias');
    }
};
