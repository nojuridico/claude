<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Obrigações com prazo vinculado.
 *
 * Pedido do cliente: uma obrigação (ex.: "Parcela 2" de uma escritura) tem seu
 * vencimento definido em função do vencimento de OUTRA obrigação da mesma
 * empresa ("Parcela 2 vence 30 dias depois da Parcela 1"), e não numa data
 * fixa digitada a mão.
 *
 * `depende_de_obrigacao_id`: a obrigação base. `nullOnDelete()` porque
 * excluir a base não pode arrastar a dependente — ela so perde o vínculo e
 * mantém a última data calculada como fixa (ver
 * `ObrigacaoController::destroy`, que zera `prazo_relativo_dias` a mão, já
 * que o `nullOnDelete` só cuida da FK).
 *
 * `prazo_relativo_dias`: dias CORRIDOS somados ao vencimento (`data_validade`)
 * da obrigação base. `unsignedSmallInteger` cobre confortavelmente o limite
 * de negocio (1 a 3650 dias, ~10 anos).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('obrigacoes', function (Blueprint $table) {
            $table->foreignId('depende_de_obrigacao_id')
                ->nullable()
                ->after('documento_id')
                ->constrained('obrigacoes')
                ->nullOnDelete();

            $table->unsignedSmallInteger('prazo_relativo_dias')
                ->nullable()
                ->after('depende_de_obrigacao_id');
        });
    }

    public function down(): void
    {
        Schema::table('obrigacoes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('depende_de_obrigacao_id');
            $table->dropColumn('prazo_relativo_dias');
        });
    }
};
