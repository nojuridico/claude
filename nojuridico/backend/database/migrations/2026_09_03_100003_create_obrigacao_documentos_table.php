<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * VINCULO, nao upload. O arquivo continua morando onde ja mora -- no ato
     * (`ato_documentos`) ou no modulo Documentos (`documentos`) -- e aqui so se
     * registra "este papel comprova esta obrigacao". Duplicar o binario criaria
     * duas verdades sobre o mesmo documento.
     *
     * As duas FKs sao nullable e mutuamente exclusivas na pratica: o servico da
     * T2 exige exatamente uma das duas.
     */
    public function up(): void
    {
        Schema::create('obrigacao_documentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->foreignId('obrigacao_id')->constrained('obrigacoes_societarias')->cascadeOnDelete();

            $table->foreignId('documento_id')->nullable()->constrained('documentos')->nullOnDelete();
            $table->foreignId('ato_documento_id')->nullable()->constrained('ato_documentos')->nullOnDelete();

            $table->string('titulo', 200)->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('obrigacao_documentos');
    }
};
