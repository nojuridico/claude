<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Tabela propria, separada da `obrigacoes` do modulo Documentos: aquela nao
     * tem recorrencia, checklist nem responsavel, e o prazo dela e contratual,
     * nao societario.
     *
     * CRITICIDADE NAO E COLUNA: e derivada de `data_limite` + `status` em
     * ObrigacaoSocietaria::getCriticidadeAttribute(). Persistir criticidade
     * significaria um job diario so para envelhecer linhas -- e uma janela em
     * que o banco mente sobre o proprio prazo.
     *
     * O unique (sociedade_id, tipo, competencia) e a chave de idempotencia do
     * motor: rodar o gerador duas vezes no mesmo dia nao duplica. Como
     * `competencia` e nullable e o MySQL nao compara NULL com NULL, obrigacoes
     * manuais (sem competencia) convivem livremente -- e o motor sempre
     * preenche `competencia`, entao a protecao vale exatamente onde precisa.
     */
    public function up(): void
    {
        Schema::create('obrigacoes_societarias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->foreignId('sociedade_id')->constrained('sociedades')->cascadeOnDelete();

            $table->string('tipo', 40);
            $table->string('titulo', 200);
            $table->text('descricao')->nullable();
            $table->date('data_limite');

            $table->foreignId('responsavel_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('status', 20)->default('pendente');
            $table->string('recorrencia', 20)->default('nenhuma');

            // `AAAA` (aprovacao de contas) ou `AAAA-MM` (conselho, mandato).
            $table->string('competencia', 7)->nullable();

            $table->foreignId('regra_origem_id')->nullable()
                ->constrained('regras_societarias')->nullOnDelete();
            // Renovacao de mandato: a administracao cujo prazo esta acabando.
            $table->foreignId('administracao_id')->nullable()
                ->constrained('administracoes_societarias')->nullOnDelete();
            // O ato que cumpriu a obrigacao (vinculado na conclusao).
            $table->foreignId('ato_id')->nullable()
                ->constrained('atos_societarios')->nullOnDelete();

            $table->timestamp('concluida_em')->nullable();
            $table->foreignId('concluida_por')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamp('cancelada_em')->nullable();
            $table->foreignId('cancelada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->text('motivo_cancelamento')->nullable();

            // Override dos limiares de alerta da regra (nullable = herda).
            $table->json('alertas_dias')->nullable();

            $table->string('origem', 10)->default('manual');

            $table->timestamps();

            $table->unique(['sociedade_id', 'tipo', 'competencia']);
            // Lista e calendario da empresa inteira sao a consulta quente.
            $table->index(['empresa_id', 'status', 'data_limite']);
            $table->index(['sociedade_id', 'status']);
            $table->index(['empresa_id', 'tipo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('obrigacoes_societarias');
    }
};
