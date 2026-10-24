<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Minuta, assinado, registrado e anexo sao objetos DISTINTOS do mesmo ato --
     * o principio central do modulo. Reenviar um papel nunca substitui: cria
     * linha nova com `versao + 1` e a anterior fica como historico.
     *
     * `documento_id` existe para a minuta: o Word editavel E um Documento do
     * modulo Documentos (ganha OnlyOffice, PDF e assinatura de graca).
     */
    public function up(): void
    {
        Schema::create('ato_documentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->foreignId('ato_id')->constrained('atos_societarios')->cascadeOnDelete();

            $table->string('papel', 20);

            $table->foreignId('documento_id')->nullable()->constrained('documentos')->nullOnDelete();
            $table->string('arquivo')->nullable();

            $table->string('nome_original')->nullable();
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('tamanho')->nullable();
            $table->string('hash_sha256', 64)->nullable();

            $table->unsignedInteger('versao')->default(1);
            $table->string('origem', 20)->default('upload');

            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index(['ato_id', 'papel', 'versao']);
            $table->index(['empresa_id', 'papel']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ato_documentos');
    }
};
