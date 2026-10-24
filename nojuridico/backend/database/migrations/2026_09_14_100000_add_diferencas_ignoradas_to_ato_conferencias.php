<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * O que a conferencia VIU e decidiu nao apontar como divergencia -- e por
     * que (achado N3, confirmado com dado real na verificacao em staging).
     *
     * Duas diferencas apareciam como divergencia sem serem erro do orgao de
     * registro:
     *
     * 1. Campo cuja BASE esta vazia (`valor_base: ""`): qualquer coisa que o
     *    documento diga "diverge" de vazio. E ausencia de dado NOSSO, nao
     *    divergencia do cartorio.
     * 2. A diferenca estrutural entre uma minuta completa e um documento de
     *    alteracao, que reproduz so as clausulas alteradas e fecha com "as
     *    demais clausulas permanecem inalteradas". E a forma normal do
     *    documento, nao uma clausula que sumiu.
     *
     * Some-las das listas de divergencia e o ponto (um aviso que grita no caso
     * normal deixa de ser lido no caso que importa), mas descarta-las em
     * silencio esconderia o julgamento. Ficam aqui, com `motivo`, para a tela
     * poder mostrar em separado -- outra lista, outro nome, outro peso.
     */
    public function up(): void
    {
        Schema::table('ato_conferencias', function (Blueprint $table) {
            $table->json('diferencas_ignoradas')->nullable()->after('divergencias_estruturadas');
        });
    }

    public function down(): void
    {
        Schema::table('ato_conferencias', function (Blueprint $table) {
            $table->dropColumn('diferencas_ignoradas');
        });
    }
};
