<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tarefa 4 (Ajustes Finais, decisao 2): cadastro previo de categorias de
 * operacao por empresa. E so o catalogo usado pelo combobox do campo
 * `tipo_operacao` do documento — excluir uma categoria aqui NAO apaga o
 * valor ja gravado nos documentos existentes (tipo_operacao e uma coluna de
 * texto solta, sem FK pra essa tabela).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('operacao_categorias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->onDelete('cascade');
            $table->string('nome');
            $table->timestamps();

            $table->index('empresa_id');
            $table->unique(['empresa_id', 'nome']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operacao_categorias');
    }
};
