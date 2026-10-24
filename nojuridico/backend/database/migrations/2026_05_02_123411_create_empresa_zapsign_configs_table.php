<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('empresa_zapsign_configs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->text('api_token')->nullable(); // Token criptografado
            $table->boolean('ambiente_producao')->default(false); // false = sandbox
            $table->boolean('ativo')->default(false);
            $table->timestamps();

            $table->unique('empresa_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('empresa_zapsign_configs');
    }
};
