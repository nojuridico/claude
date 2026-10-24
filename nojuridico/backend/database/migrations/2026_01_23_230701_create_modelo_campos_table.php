<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('modelo_campos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->onDelete('cascade');
            $table->foreignId('modelo_id')->constrained('modelos')->onDelete('cascade');
            $table->string('variavel', 100); // Nome da variável no DOCX (ex: "nome_contratante")
            $table->string('label'); // Label para exibir no form (ex: "Nome do Contratante")
            $table->enum('tipo', ['texto', 'numero', 'moeda', 'data', 'textarea', 'select'])->default('texto');
            $table->enum('mascara', ['nenhuma', 'cpf', 'cnpj', 'cep', 'telefone', 'celular', 'moeda'])->default('nenhuma');
            $table->integer('tamanho')->default(50); // Porcentagem da largura (25, 33, 50, 66, 75, 100)
            $table->boolean('obrigatorio')->default(true);

            // Origem do valor
            $table->enum('origem', ['avulsa', 'sistema'])->default('avulsa');
            $table->string('tabela_origem', 100)->nullable(); // Ex: "partes", "procuracoes", "certidoes"
            $table->string('campo_origem', 100)->nullable(); // Ex: "nome", "documento"
            $table->string('papel_parte', 50)->nullable(); // Ex: "contratante", "contratado", "fiador"

            // Config adicional
            $table->json('opcoes')->nullable(); // Para tipo 'select': opções disponíveis
            $table->string('valor_padrao')->nullable();
            $table->integer('ordem')->default(0);
            $table->timestamps();

            // Índices
            $table->index(['empresa_id', 'modelo_id']);
            $table->unique(['modelo_id', 'variavel']); // Variável única por modelo
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('modelo_campos');
    }
};
