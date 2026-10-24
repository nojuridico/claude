<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Registro TEMPORAL da administracao, mesma regra do quadro societario:
     * vigente <=> data_fim IS NULL, historico preservado.
     *
     * Excecao proposital: mandato com prazo pode ter `data_fim` prevista
     * convivendo com `status = vigente` ate ser encerrado por ato ou pela data
     * -- e disso que a fatia B tira a "renovacao de mandato".
     *
     * FKs para atos entram em 200008 (atos_societarios ainda nao existe).
     */
    public function up(): void
    {
        Schema::create('administracoes_societarias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->foreignId('sociedade_id')->constrained('sociedades')->cascadeOnDelete();
            $table->foreignId('pessoa_parte_id')->constrained('partes')->restrictOnDelete();

            $table->string('cargo', 30);
            // Obrigatorio quando cargo = outro (validado no Request, fatia A/T2).
            $table->string('cargo_descricao', 120)->nullable();

            $table->date('data_nomeacao')->nullable();
            $table->date('data_inicio');
            $table->date('data_fim')->nullable();
            $table->boolean('mandato_indeterminado')->default(true);

            $table->string('forma_representacao', 30)->nullable();
            $table->text('poderes')->nullable();
            $table->text('restricoes')->nullable();

            $table->unsignedBigInteger('ato_nomeacao_id')->nullable();
            $table->unsignedBigInteger('ato_destituicao_id')->nullable();

            $table->string('status', 20)->default('vigente');

            $table->timestamps();

            $table->index(['sociedade_id', 'status']);
            $table->index(['pessoa_parte_id', 'status']);
            $table->index(['empresa_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('administracoes_societarias');
    }
};
