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
        Schema::create('empresa_clicksign_configs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->onDelete('cascade');
            $table->text('access_token')->nullable(); // Token criptografado
            $table->boolean('ambiente_producao')->default(false); // false = sandbox
            $table->boolean('ativo')->default(false);
            $table->timestamps();

            $table->unique('empresa_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('empresa_clicksign_configs');
    }
};
