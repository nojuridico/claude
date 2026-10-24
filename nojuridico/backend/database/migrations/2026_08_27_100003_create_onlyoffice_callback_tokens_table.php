<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Token de callback do OnlyOffice.
     *
     * A rota de callback e publica de proposito (quem chama e o Document
     * Server, nao o navegador), mas ate aqui nao autenticava nada: um POST com
     * {"status":2,"url":...} bastava para o backend baixar aquela URL e
     * sobrescrever o documento.
     *
     * A URL de callback ja carregava `?token=` com o token Sanctum DO USUARIO,
     * que o codigo nunca conferia. Trocar por um token proprio, de vida curta e
     * preso ao recurso, evita entregar a credencial de API do usuario ao
     * Document Server e limita o estrago se ela vazar do log dele.
     */
    public function up(): void
    {
        Schema::create('onlyoffice_callback_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('tipo', 20);                 // documento | modelo
            $table->unsignedBigInteger('recurso_id');
            $table->string('token', 64);                // sha256 hex; o valor cru nunca e gravado
            $table->timestamp('expira_em');
            $table->timestamps();

            $table->unique('token');
            $table->index(['tipo', 'recurso_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onlyoffice_callback_tokens');
    }
};
