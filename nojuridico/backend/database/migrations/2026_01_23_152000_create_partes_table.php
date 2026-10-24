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
        Schema::create('partes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->onDelete('cascade');
            $table->enum('tipo', ['pf', 'pj'])->default('pf');
            $table->string('documento', 20)->nullable(); // CPF ou CNPJ
            $table->string('nome_fantasia')->nullable();
            $table->string('razao_social')->nullable();

            // Representante Legal
            $table->string('representante_legal_nome')->nullable();
            $table->string('documento_representante_legal', 20)->nullable();
            $table->string('email_representante')->nullable();
            $table->string('telefone_representante', 20)->nullable();

            // Endereço
            $table->string('cep', 10)->nullable();
            $table->string('logradouro')->nullable();
            $table->string('numero', 20)->nullable();
            $table->string('bairro')->nullable();
            $table->string('cidade')->nullable();
            $table->string('uf', 2)->nullable();
            $table->string('complemento')->nullable();

            // Contato
            $table->string('email')->nullable();
            $table->string('telefone', 20)->nullable();

            // Documentos (URLs)
            $table->string('documento_rg_cnh')->nullable();
            $table->string('documento_cartao_cnpj')->nullable();
            $table->string('documento_contrato_social')->nullable();
            $table->string('documento_representante')->nullable();

            $table->boolean('ativo')->default(true);
            $table->timestamps();

            $table->index(['empresa_id', 'tipo']);
            $table->index(['empresa_id', 'documento']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('partes');
    }
};
