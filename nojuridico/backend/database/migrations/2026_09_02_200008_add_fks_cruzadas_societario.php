<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * As FKs que fecham o ciclo do modulo, isoladas aqui porque nenhuma ordem de
     * CREATE TABLE as satisfaz: participacoes/administracoes apontam para atos,
     * atos aponta para versoes e versoes aponta de volta para atos.
     *
     * Todas nullOnDelete: apagar um ato (so possivel enquanto ele nao gerou
     * versao) nao pode levar junto a linha historica de quadro societario que
     * ele originou -- o historico e imutavel por design.
     */
    public function up(): void
    {
        Schema::table('participacoes_societarias', function (Blueprint $table) {
            $table->foreign('ato_origem_id', 'participacoes_ato_origem_foreign')
                ->references('id')->on('atos_societarios')->nullOnDelete();
            $table->foreign('ato_encerramento_id', 'participacoes_ato_encerramento_foreign')
                ->references('id')->on('atos_societarios')->nullOnDelete();
        });

        Schema::table('administracoes_societarias', function (Blueprint $table) {
            $table->foreign('ato_nomeacao_id', 'administracoes_ato_nomeacao_foreign')
                ->references('id')->on('atos_societarios')->nullOnDelete();
            $table->foreign('ato_destituicao_id', 'administracoes_ato_destituicao_foreign')
                ->references('id')->on('atos_societarios')->nullOnDelete();
        });

        Schema::table('atos_societarios', function (Blueprint $table) {
            $table->foreign('versao_base_id', 'atos_versao_base_foreign')
                ->references('id')->on('versoes_societarias')->nullOnDelete();
            $table->foreign('versao_resultante_id', 'atos_versao_resultante_foreign')
                ->references('id')->on('versoes_societarias')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('atos_societarios', function (Blueprint $table) {
            $table->dropForeign('atos_versao_base_foreign');
            $table->dropForeign('atos_versao_resultante_foreign');
        });

        Schema::table('administracoes_societarias', function (Blueprint $table) {
            $table->dropForeign('administracoes_ato_nomeacao_foreign');
            $table->dropForeign('administracoes_ato_destituicao_foreign');
        });

        Schema::table('participacoes_societarias', function (Blueprint $table) {
            $table->dropForeign('participacoes_ato_origem_foreign');
            $table->dropForeign('participacoes_ato_encerramento_foreign');
        });
    }
};
