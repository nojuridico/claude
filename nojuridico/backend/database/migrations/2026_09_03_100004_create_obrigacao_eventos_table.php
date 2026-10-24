<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Sem `updated_at` de proposito: trilha append-only, nunca editada in-place
     * (correcao gera evento novo). O reforco em runtime esta em
     * ObrigacaoEvento::booted(); a unica porta de escrita e
     * ObrigacaoEvento::registrar(). Mesmo desenho de `ato_eventos`.
     *
     * Transicao de status vai em `dados` (`de`/`para`) em vez de colunas
     * proprias: aqui o interessante e o fato completo, e nenhuma consulta filtra
     * por estado anterior de obrigacao.
     */
    public function up(): void
    {
        Schema::create('obrigacao_eventos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('obrigacao_id')->constrained('obrigacoes_societarias')->cascadeOnDelete();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');

            $table->string('tipo_evento', 40);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->text('descricao')->nullable();
            $table->json('dados')->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['obrigacao_id', 'created_at']);
            $table->index(['empresa_id', 'tipo_evento']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('obrigacao_eventos');
    }
};
