<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Os passos concretos de uma obrigacao. Nascem do template por tipo em
     * `config('societario.checklists')` e viram linhas de verdade -- nao ficam
     * no config -- porque o usuario reordena, adiciona e remove itens enquanto
     * a obrigacao esta aberta, e porque `concluido_por/em` e prova de quem fez.
     */
    public function up(): void
    {
        Schema::create('obrigacao_checklist_itens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->foreignId('obrigacao_id')->constrained('obrigacoes_societarias')->cascadeOnDelete();

            $table->unsignedInteger('ordem')->default(1);
            $table->string('descricao', 200);

            $table->boolean('concluido')->default(false);
            $table->foreignId('concluido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('concluido_em')->nullable();

            $table->timestamps();

            $table->index(['obrigacao_id', 'ordem']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('obrigacao_checklist_itens');
    }
};
