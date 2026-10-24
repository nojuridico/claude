<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('documento_vinculos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('documento_id')->constrained('documentos')->onDelete('cascade');
            $table->foreignId('documento_vinculado_id')->constrained('documentos')->onDelete('cascade');
            $table->string('tipo_vinculo')->default('relacionado'); // relacionado, aditivo, anexo, etc
            $table->text('observacao')->nullable();
            $table->timestamps();

            // Evitar duplicatas
            $table->unique(['documento_id', 'documento_vinculado_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documento_vinculos');
    }
};
