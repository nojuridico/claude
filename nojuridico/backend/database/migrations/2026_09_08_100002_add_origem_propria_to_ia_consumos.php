<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Terceira origem no extrato: `propria`.
 *
 * A linha de uma empresa que paga a propria OpenAI e medicao, nao debito —
 * grava `creditos = 0`. Poderia ficar como 'cota' sem alterar saldo nenhum
 * (zero nao soma), mas ai o extrato mentiria: numa conversa sobre a fatura,
 * "saiu da cota" e "nao saiu de conta nenhuma" sao coisas diferentes, e o
 * painel precisa saber separar uso medido de uso cobrado.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE ia_consumos MODIFY COLUMN origem_credito ENUM('cota', 'compra', 'propria') NOT NULL DEFAULT 'cota'");
    }

    public function down(): void
    {
        DB::table('ia_consumos')->where('origem_credito', 'propria')->update(['origem_credito' => 'cota']);
        DB::statement("ALTER TABLE ia_consumos MODIFY COLUMN origem_credito ENUM('cota', 'compra') NOT NULL DEFAULT 'cota'");
    }
};
