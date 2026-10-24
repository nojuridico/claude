<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('anonimizado_em')->nullable()->after('ativo');
            $table->index('anonimizado_em');
        });

        // Prova de atendimento ao titular. Guarda o user_id, nao o e-mail: o
        // e-mail some na anonimizacao, e grava-lo aqui recriaria exatamente o
        // dado que se acabou de eliminar.
        Schema::create('exclusoes_conta', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('solicitado_em');
            $table->timestamp('executado_em')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('origem')->default('autoatendimento');
            // O codigo de confirmacao mora na propria linha do pedido: e o
            // pedido que esta pendente de confirmacao, nao um objeto a parte.
            // Guardado como hash — quem ler o banco nao consegue excluir contas.
            $table->string('codigo')->nullable();
            $table->timestamp('codigo_expira_em')->nullable();
            $table->unsignedTinyInteger('tentativas')->default(0);
            $table->timestamps();

            $table->index('executado_em');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exclusoes_conta');

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['anonimizado_em']);
            $table->dropColumn('anonimizado_em');
        });
    }
};
