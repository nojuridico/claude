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
        Schema::create('configuracoes_saas', function (Blueprint $table) {
            $table->id();
            $table->string('nome_sistema')->default('NoJurídico');
            $table->string('email')->nullable();
            $table->string('telefone')->nullable();
            $table->string('cnpj')->nullable();
            $table->string('logo')->nullable();
            $table->timestamps();
        });

        // Inserir configuração padrão
        \DB::table('configuracoes_saas')->insert([
            'nome_sistema' => 'NoJurídico',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('configuracoes_saas');
    }
};
