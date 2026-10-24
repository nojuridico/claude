<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * V1, V2... a foto da sociedade depois de cada ato validado. Invariante do
     * dominio: UMA versao `vigente` por sociedade -- garantida no servico de
     * validacao (fatia A, T5) e por teste, nao por unique parcial (o MySQL nao
     * tem indice parcial).
     */
    public function up(): void
    {
        Schema::create('versoes_societarias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->foreignId('sociedade_id')->constrained('sociedades')->cascadeOnDelete();

            $table->unsignedInteger('numero');
            // restrict: a versao existe PORQUE um ato foi validado; sem o ato
            // ela perde o sentido e a rastreabilidade.
            $table->foreignId('ato_id')->constrained('atos_societarios')->restrictOnDelete();

            $table->string('situacao', 20)->default('vigente');
            $table->date('vigente_desde');
            $table->date('vigente_ate')->nullable();

            $table->foreignId('validada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validada_em')->nullable();

            $table->timestamps();

            $table->unique(['sociedade_id', 'numero']);
            $table->index(['sociedade_id', 'situacao']);
            $table->index(['empresa_id', 'situacao']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('versoes_societarias');
    }
};
