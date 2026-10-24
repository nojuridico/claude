<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pastas', function (Blueprint $table) {
            $table->boolean('sigilosa')->default(false)->after('cor');
        });

        Schema::create('pasta_acessos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pasta_id')->constrained('pastas')->cascadeOnDelete();
            // Exatamente um dos dois preenchido. Grupo cobre "so o juridico";
            // usuario cobre "so fulano e beltrano", sem obrigar a criar um grupo
            // para um recorte de duas pessoas.
            $table->foreignId('grupo_id')->nullable()->constrained('grupos')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['pasta_id', 'grupo_id', 'user_id']);
            $table->index('pasta_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pasta_acessos');
        Schema::table('pastas', function (Blueprint $table) {
            $table->dropColumn('sigilosa');
        });
    }
};
