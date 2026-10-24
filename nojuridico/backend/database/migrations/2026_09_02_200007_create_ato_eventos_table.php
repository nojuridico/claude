<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Sem `updated_at` de proposito: trilha append-only, nunca editada in-place
     * (correcao gera evento novo). O reforco em runtime esta em
     * AtoEvento::booted(); a unica porta de escrita e AtoEvento::registrar().
     * Mesmo desenho de `notificacao_extrajudicial_eventos`.
     */
    public function up(): void
    {
        Schema::create('ato_eventos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ato_id')->constrained('atos_societarios')->cascadeOnDelete();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');

            $table->string('tipo_evento', 40);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            // Transicao de status: de -> para.
            $table->string('de', 30)->nullable();
            $table->string('para', 30)->nullable();

            $table->text('descricao')->nullable();
            $table->json('dados')->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['ato_id', 'created_at']);
            $table->index(['empresa_id', 'tipo_evento']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ato_eventos');
    }
};
