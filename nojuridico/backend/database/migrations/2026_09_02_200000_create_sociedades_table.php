<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Uma sociedade E uma Parte do tipo PJ (1:1). Identidade e sede -- razao
     * social, CNPJ, endereco, contato, representante legal -- vivem na Parte,
     * fonte unica, sem redigitacao. Aqui fica so o societario.
     *
     * Enums sao `string` com constantes no model, nao `enum` MySQL: as fatias B
     * e C acrescentam valores (tipos de ato, cargos) e alterar um enum MySQL em
     * producao trava a tabela.
     */
    public function up(): void
    {
        Schema::create('sociedades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            // restrictOnDelete: apagar a Parte de uma sociedade apagaria a
            // identidade dela; a Parte so sai depois da sociedade.
            $table->foreignId('parte_id')->unique()->constrained('partes')->restrictOnDelete();

            $table->string('nire', 20)->nullable();
            $table->string('tipo_societario', 20);
            $table->string('natureza_juridica', 120)->nullable();
            $table->date('data_constituicao')->nullable();
            $table->string('orgao_registro', 120)->nullable();
            $table->text('objeto_social')->nullable();

            $table->decimal('capital_social', 15, 2)->nullable();
            $table->decimal('capital_integralizado', 15, 2)->nullable();
            $table->unsignedBigInteger('quantidade_quotas')->nullable();
            $table->decimal('valor_nominal', 15, 4)->nullable();

            // Exercicio social no formato MM-DD (nao e data: repete todo ano).
            $table->string('exercicio_inicio', 5)->default('01-01');
            $table->string('exercicio_fim', 5)->default('12-31');

            $table->string('status', 20)->default('ativa');
            $table->text('observacoes')->nullable();

            $table->timestamps();

            $table->index(['empresa_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sociedades');
    }
};
