<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Registro TEMPORAL do quadro societario: linha encerrada nunca e apagada
     * nem editada -- ganha `data_fim` + `status = encerrada` e continua no
     * historico (e o que permite reconstruir a posicao numa data passada).
     *
     * `ato_origem_id` / `ato_encerramento_id` ficam sem FK aqui de proposito:
     * `atos_societarios` so nasce em 200003 e ela propria aponta de volta para
     * `versoes_societarias`. As FKs cruzadas entram todas em 200008.
     */
    public function up(): void
    {
        Schema::create('participacoes_societarias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->foreignId('sociedade_id')->constrained('sociedades')->cascadeOnDelete();
            // O socio pode ser PF ou PJ -- inclusive a Parte de outra Sociedade.
            $table->foreignId('socio_parte_id')->constrained('partes')->restrictOnDelete();

            $table->decimal('percentual', 8, 4);
            $table->unsignedBigInteger('quantidade_quotas')->nullable();
            $table->decimal('valor_participacao', 15, 2)->nullable();

            $table->date('data_inicio');
            $table->date('data_fim')->nullable();

            $table->unsignedBigInteger('ato_origem_id')->nullable();
            $table->unsignedBigInteger('ato_encerramento_id')->nullable();

            // Invariante: status = vigente <=> data_fim IS NULL.
            $table->string('status', 20)->default('vigente');
            $table->text('observacoes')->nullable();

            $table->timestamps();

            $table->index(['sociedade_id', 'status']);
            $table->index(['socio_parte_id', 'status']);
            $table->index(['empresa_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('participacoes_societarias');
    }
};
