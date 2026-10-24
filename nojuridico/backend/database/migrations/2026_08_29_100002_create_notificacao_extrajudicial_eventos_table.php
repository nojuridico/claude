<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Sem updated_at de proposito -- e uma trilha de auditoria append-only,
        // nunca editada in-place (correcoes geram um evento novo). Ver
        // NotificacaoExtrajudicialEvento::booted() pra reforco em runtime.
        Schema::create('notificacao_extrajudicial_eventos', function (Blueprint $table) {
            $table->id();
            // Nomes curtos explicitos: o padrao (tabela+coluna+sufixo) passa de 64
            // caracteres (limite de identificador do MySQL) com essa combinacao.
            $table->foreignId('notificacao_extrajudicial_id')
                ->constrained('notificacoes_extrajudiciais', 'id', 'notif_extra_eventos_notif_foreign')
                ->onDelete('cascade');
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->string('tipo_evento', 30);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('descricao')->nullable();
            $table->json('dados_antes')->nullable();
            $table->json('dados_depois')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['notificacao_extrajudicial_id', 'created_at'], 'notif_extra_eventos_notif_created_idx');
            $table->index(['empresa_id', 'tipo_evento']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notificacao_extrajudicial_eventos');
    }
};
