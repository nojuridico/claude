<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Janela de "vencendo" por tipo de certidão. Null = padrão do sistema
 * (`certidoes.janela_vencendo_dias`, 15). Pedido do cliente: a CRF do FGTS
 * vale 30 dias, então com a janela de 15 ela passava metade da vida
 * "vencendo".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('certidao_categorias', function (Blueprint $table) {
            $table->unsignedSmallInteger('aviso_vencimento_dias')->nullable()->after('validade_padrao_dias');
        });
    }

    public function down(): void
    {
        Schema::table('certidao_categorias', function (Blueprint $table) {
            $table->dropColumn('aviso_vencimento_dias');
        });
    }
};
