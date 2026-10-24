<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ai_configs', function (Blueprint $table) {
            $table->id();
            $table->string('provider')->comment('gemini, openai');
            $table->string('model')->comment('Nome do modelo ex: gemini-2.0-flash, gpt-4o');
            $table->text('api_key');
            $table->string('api_url')->nullable()->comment('URL base da API, se diferente do padrão');
            $table->boolean('ativo')->default(false);
            $table->unsignedInteger('max_tokens')->default(4096);
            $table->decimal('temperature', 3, 2)->default(0.7);
            $table->json('config_extra')->nullable()->comment('Configurações adicionais em JSON');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_configs');
    }
};
