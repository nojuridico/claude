<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('notificacoes_extrajudiciais', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->string('referencia', 30);
            $table->unsignedSmallInteger('ano');
            $table->string('tipo', 100);

            $table->foreignId('documento_id')->constrained('documentos')->restrictOnDelete();
            $table->foreignId('ar_digital_envio_id')->nullable()
                ->constrained('documento_ar_digital_envios')->nullOnDelete();

            $table->foreignId('parte_id')->constrained('partes')->restrictOnDelete();
            $table->string('destinatario_nome', 150);
            $table->string('destinatario_email', 150);

            $table->foreignId('responsavel_id')->nullable()->constrained('users')->nullOnDelete();

            $table->text('providencia_exigida');

            // Regra de contagem do prazo
            $table->string('prazo_regra', 20); // contado_envio | contado_entrega | contado_abertura | data_fixa
            $table->unsignedSmallInteger('prazo_dias')->nullable();
            $table->date('prazo_data_fixa')->nullable();
            $table->date('data_limite')->nullable();

            // status_tecnico: espelha/deriva do envio GreenSign vinculado (sincronizado em fase futura)
            $table->string('status_tecnico', 20)->default('gerada');
            $table->timestamp('status_tecnico_atualizado_em')->nullable();

            // status_retorno: SEMPRE registrado manualmente -- a GreenSign nao informa resposta do destinatario
            $table->string('status_retorno', 20)->default('nao_recebido');
            $table->text('retorno_observacao')->nullable();
            $table->timestamp('retorno_registrado_em')->nullable();
            $table->foreignId('retorno_registrado_por_id')->nullable()->constrained('users')->nullOnDelete();

            // status_cumprimento: SEMPRE registrado manualmente, com descricao/evidencia
            $table->string('status_cumprimento', 20)->default('pendente');
            $table->text('cumprimento_descricao')->nullable();
            $table->timestamp('cumprimento_registrado_em')->nullable();
            // Nome curto explicito: o nome padrao (tabela+coluna+"_foreign") passa de 64
            // caracteres (limite de identificador do MySQL) com essa combinacao.
            $table->foreignId('cumprimento_registrado_por_id')->nullable()
                ->constrained('users', 'id', 'notif_extra_cumprimento_reg_por_foreign')->nullOnDelete();

            // Encerramento
            $table->timestamp('encerrada_em')->nullable();
            $table->foreignId('encerrada_por_id')->nullable()->constrained('users')->nullOnDelete();

            $table->text('observacoes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique(['empresa_id', 'referencia']);
            $table->index(['empresa_id', 'ano']);
            $table->index(['empresa_id', 'status_tecnico']);
            $table->index(['empresa_id', 'status_retorno']);
            $table->index(['empresa_id', 'status_cumprimento']);
            $table->index(['empresa_id', 'data_limite']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notificacoes_extrajudiciais');
    }
};
