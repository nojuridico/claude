<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('notificacao_extrajudicial_anexos', function (Blueprint $table) {
            $table->id();
            // Nome curto explicito: o padrao (tabela+coluna+sufixo) passa de 64
            // caracteres (limite de identificador do MySQL) com essa combinacao.
            $table->foreignId('notificacao_extrajudicial_id')
                ->constrained('notificacoes_extrajudiciais', 'id', 'notif_extra_anexos_notif_foreign')
                ->onDelete('cascade');
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->string('tipo', 30); // resposta_recebida|cronograma|evidencia_cumprimento|comprovante|foto|outro
            $table->string('titulo', 150);
            $table->string('nome_original')->nullable();
            $table->string('caminho');
            $table->string('tipo_mime', 100)->nullable();
            $table->unsignedBigInteger('tamanho')->nullable();
            $table->foreignId('uploaded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['notificacao_extrajudicial_id', 'tipo'], 'notif_extra_anexos_notif_tipo_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notificacao_extrajudicial_anexos');
    }
};
