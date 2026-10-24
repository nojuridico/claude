<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('modelo_admin_campos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('modelo_admin_id')->constrained('modelos_admin')->onDelete('cascade');
            $table->string('variavel', 100);
            $table->string('label');
            $table->enum('tipo', ['texto', 'numero', 'moeda', 'data', 'textarea', 'select', 'assinatura'])->default('texto');
            $table->enum('mascara', ['nenhuma', 'cpf', 'cnpj', 'cep', 'telefone', 'celular', 'moeda'])->default('nenhuma');
            $table->integer('tamanho')->default(50);
            $table->boolean('obrigatorio')->default(true);
            $table->enum('origem', ['avulsa', 'sistema'])->default('avulsa');
            $table->string('tabela_origem', 100)->nullable();
            $table->string('campo_origem', 100)->nullable();
            $table->string('papel_parte', 50)->nullable();
            $table->json('opcoes')->nullable();
            $table->string('valor_padrao')->nullable();
            $table->integer('ordem')->default(0);
            $table->timestamps();

            $table->index('modelo_admin_id');
            $table->unique(['modelo_admin_id', 'variavel']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('modelo_admin_campos');
    }
};
