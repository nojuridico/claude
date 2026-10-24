<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('documentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pasta_id')->nullable()->constrained('pastas')->nullOnDelete();
            $table->foreignId('contrato_id')->nullable()->constrained('contratos')->nullOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('documentos')->nullOnDelete(); // Aditivos

            // Dados básicos
            $table->string('titulo');
            $table->text('descricao')->nullable();

            // Status do documento
            $table->enum('status', [
                'rascunho',
                'em_revisao',
                'enviado_assinatura',
                'assinado',
                'em_execucao',
                'finalizado',
                'rescindido'
            ])->default('rascunho');

            // Arquivo
            $table->string('tipo_arquivo', 20)->nullable(); // pdf, docx, etc
            $table->string('arquivo_path', 500)->nullable();
            $table->unsignedInteger('tamanho_arquivo')->nullable(); // bytes
            $table->boolean('is_externo')->default(false); // upload manual vs gerado

            // Dados contratuais
            $table->decimal('valor_contrato', 15, 2)->nullable();
            $table->string('indice_reajuste', 50)->nullable(); // IPCA, IGP-M, etc
            $table->unsignedInteger('prazo_meses')->nullable();
            $table->string('tipo_operacao', 100)->nullable(); // Venda, Aluguel, Serviço
            $table->date('data_vencimento')->nullable();
            $table->text('obrigacoes')->nullable();

            // Gestão de riscos
            $table->boolean('possui_clausula_sensivel')->default(false);
            $table->text('notas_clausula_sensivel')->nullable();
            $table->boolean('risco_ativo')->default(false);

            // Versionamento
            $table->unsignedInteger('versao')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Índices
            $table->index('empresa_id');
            $table->index('pasta_id');
            $table->index('status');
            $table->index('data_vencimento');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documentos');
    }
};
