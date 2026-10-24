<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * A rastreabilidade da geracao com IA (fatia C, C1 e §22): instrucao ->
     * versao-base -> resposta -> minuta -> registro.
     *
     * Esta tabela guarda o que a IA PROPOS. Ela nao guarda posicao societaria
     * nenhuma -- quadro, capital, administracao e versao continuam nascendo
     * so da validacao humana do ato registrado (fatia A). Uma linha aqui e uma
     * proposta datada, com a chamada de IA que a produziu pendurada nela.
     *
     * Por que a geracao INVALIDA tambem e gravada: modelo de linguagem devolve
     * JSON quebrado com frequencia. Se a linha so nascesse quando a resposta
     * presta, o credito debitado no `IaExecutor` nao teria contrapartida
     * nenhuma no banco -- o cliente pagaria por uma chamada invisivel. Por isso
     * `status` nasce podendo ser `invalida` e `resposta_crua` guarda o texto
     * como veio.
     *
     * `regenerada_de_id` e append-only por desenho: regenerar cria linha nova
     * apontando para a anterior, e a anterior PERMANECE (criterio 6). Nunca ha
     * UPDATE destrutivo de uma geracao anterior.
     */
    public function up(): void
    {
        Schema::create('ato_geracoes_ia', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->foreignId('sociedade_id')->constrained('sociedades')->cascadeOnDelete();

            // Nasce null: a geracao acontece ANTES de existir ato. O ato so
            // aparece na aprovacao -- e e por isso que gerar nao muda nada.
            $table->foreignId('ato_id')->nullable()->constrained('atos_societarios')->nullOnDelete();

            // Obrigatoria: toda geracao declara qual versao usou como base
            // (§22). Sem versao vigente a geracao nem comeca.
            $table->foreignId('versao_base_id')->constrained('versoes_societarias')->cascadeOnDelete();

            // A acao do catalogo de IA (config/ia.php) e a chave do catalogo de
            // documentos (config/societario_documentos.php).
            $table->string('acao', 60);
            $table->string('tipo_documento', 60);

            $table->text('instrucao');
            $table->json('deliberacao')->nullable();

            $table->string('status', 20)->default('invalida');
            $table->string('modelo', 100)->nullable();

            // De onde saiu o texto do contrato vigente que foi ao modelo.
            $table->string('base_documental', 30)->nullable();

            $table->longText('resposta_crua')->nullable();
            $table->json('alteracoes')->nullable();
            $table->longText('minuta_html')->nullable();
            $table->json('pendencias')->nullable();
            $table->json('erros')->nullable();

            $table->foreignId('ia_consumo_id')->nullable()->constrained('ia_consumos')->nullOnDelete();
            $table->foreignId('gerada_por')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamp('aprovada_em')->nullable();
            $table->foreignId('aprovada_por')->nullable()->constrained('users')->nullOnDelete();

            $table->unsignedBigInteger('regenerada_de_id')->nullable();

            $table->timestamps();

            $table->index(['empresa_id', 'sociedade_id']);
            $table->index(['sociedade_id', 'status']);
            $table->index('ato_id');
        });

        // A FK para a propria tabela em passo separado: dentro do CREATE ela
        // depende do dialeto, e aqui nao ha ganho em arriscar.
        Schema::table('ato_geracoes_ia', function (Blueprint $table) {
            $table->foreign('regenerada_de_id', 'geracoes_ia_regenerada_de_foreign')
                ->references('id')->on('ato_geracoes_ia')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ato_geracoes_ia', function (Blueprint $table) {
            $table->dropForeign('geracoes_ia_regenerada_de_foreign');
        });

        Schema::dropIfExists('ato_geracoes_ia');
    }
};
