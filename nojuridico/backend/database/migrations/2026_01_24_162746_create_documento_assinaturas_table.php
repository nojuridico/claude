<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('documento_assinaturas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('documento_id')->constrained()->onDelete('cascade');
            $table->string('clicksign_envelope_id')->nullable();
            $table->string('clicksign_document_id')->nullable();
            $table->string('status')->default('pendente'); // pendente, enviado, assinado, cancelado, erro
            $table->timestamp('enviado_em')->nullable();
            $table->timestamp('assinado_em')->nullable();
            $table->json('signatarios')->nullable(); // Lista de signatários com status
            $table->text('erro_mensagem')->nullable();
            $table->timestamps();

            $table->index('clicksign_envelope_id');
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('documento_assinaturas');
    }
};
