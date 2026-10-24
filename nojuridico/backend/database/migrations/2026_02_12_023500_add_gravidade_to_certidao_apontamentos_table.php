<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('certidao_apontamentos', function (Blueprint $table) {
            $table->enum('gravidade', ['leve', 'medio', 'grave'])->default('leve')->after('descricao_apontamento');
        });
    }

    public function down(): void
    {
        Schema::table('certidao_apontamentos', function (Blueprint $table) {
            $table->dropColumn('gravidade');
        });
    }
};
