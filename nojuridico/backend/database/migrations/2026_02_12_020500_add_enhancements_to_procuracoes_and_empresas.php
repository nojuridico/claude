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
        // Procurações: código de controle + status de uso
        Schema::table('procuracoes', function (Blueprint $table) {
            $table->string('codigo_controle', 20)->nullable()->after('empresa_id');
            $table->boolean('em_uso')->default(false)->after('ativo');

            $table->index('codigo_controle');
            $table->index('em_uso');
        });

        // Empresas: configuração de alertas personalizáveis
        Schema::table('empresas', function (Blueprint $table) {
            $table->json('alertas_config')->nullable()->after('ativo');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('procuracoes', function (Blueprint $table) {
            $table->dropIndex(['codigo_controle']);
            $table->dropIndex(['em_uso']);
            $table->dropColumn(['codigo_controle', 'em_uso']);
        });

        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn('alertas_config');
        });
    }
};
