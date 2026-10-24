<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('notificacao_extrajudicial_equipe', function (Blueprint $table) {
            $table->id();
            // Nomes curtos explicitos: o padrao (tabela+coluna+sufixo) passa de 64
            // caracteres (limite de identificador do MySQL) com essa combinacao.
            $table->foreignId('notificacao_extrajudicial_id')
                ->constrained('notificacoes_extrajudiciais', 'id', 'notif_extra_equipe_notif_foreign')
                ->onDelete('cascade');
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->timestamps();

            $table->unique(['notificacao_extrajudicial_id', 'user_id'], 'notif_extra_equipe_notif_user_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notificacao_extrajudicial_equipe');
    }
};
