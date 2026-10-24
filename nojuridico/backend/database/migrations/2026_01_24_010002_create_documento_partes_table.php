<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('documento_partes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('documento_id')->constrained('documentos')->cascadeOnDelete();
            $table->foreignId('parte_id')->constrained('partes')->cascadeOnDelete();
            $table->string('papel', 100); // Contratante, Contratado, Fiador, Testemunha, etc
            $table->timestamps();

            $table->index('documento_id');
            $table->unique(['documento_id', 'parte_id', 'papel']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documento_partes');
    }
};
