<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * A conferencia do documento registrado contra a minuta aprovada (fatia
     * C, C3 -- §14). Ela INFORMA, nunca decide: uma linha aqui nunca muda
     * `atos_societarios.status`, nunca cria `versoes_societarias` e nunca
     * escreve participacao, capital ou administracao -- isso continua sendo
     * ato humano, so pela validacao do registro (fatia A).
     *
     * Mesmo desenho de `ato_geracoes_ia` (Tarefa 3) e pelo mesmo motivo: a
     * chamada de IA ja foi paga quando a resposta chega (`IaExecutor` mede
     * sempre), entao a linha nasce mesmo quando a resposta vem fora do
     * formato -- `status` comeca `invalida` e `resposta_crua` guarda o texto
     * como veio, para o credito debitado ter contrapartida no banco.
     *
     * `base_minuta`/`base_registrado` separados (em vez de um `base_documental`
     * so, como em `ato_geracoes_ia`) porque aqui sao DOIS documentos, cada um
     * podendo ter vindo de extracao local ou do arquivo enviado a IA por sua
     * conta -- o caso comum e so o registrado ser PDF escaneado sem texto,
     * mas nada impede o inverso.
     */
    public function up(): void
    {
        Schema::create('ato_conferencias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->foreignId('ato_id')->constrained('atos_societarios')->cascadeOnDelete();

            $table->string('status', 20)->default('invalida');
            $table->string('modelo', 100)->nullable();

            // De onde saiu o texto de cada papel que foi ao modelo.
            $table->string('base_minuta', 30)->nullable();
            $table->string('base_registrado', 30)->nullable();

            $table->longText('resposta_crua')->nullable();
            $table->text('resumo')->nullable();
            $table->json('divergencias_texto')->nullable();
            $table->json('divergencias_estruturadas')->nullable();
            $table->json('erros')->nullable();

            $table->foreignId('ia_consumo_id')->nullable()->constrained('ia_consumos')->nullOnDelete();
            $table->foreignId('conferida_por')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index(['empresa_id', 'ato_id']);
            $table->index(['ato_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ato_conferencias');
    }
};
