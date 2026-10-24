<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Certidoes v2 (D1/D4): a certidao passa a ter um TITULAR estruturado
 * (`parte_id`, uma Parte de verdade, com CNPJ/CPF) em vez de depender so do
 * texto livre `nome_envolvidos` para filtrar e relatar por empresa/pessoa.
 *
 * `nullOnDelete`: excluir a Parte nao pode arrastar a certidao com ela -- a
 * certidao so perde o titular e volta a aparecer em "sem titular".
 *
 * `vencimento_estimado` marca quando `data_vencimento` foi CALCULADA (emissao
 * + config('certidoes.validade_padrao_dias')) porque o usuario nao informou
 * nenhuma, e nao lida do documento -- a tela precisa distinguir as duas.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('certidoes', function (Blueprint $table) {
            $table->foreignId('parte_id')->nullable()->after('empresa_id')
                ->constrained('partes')->nullOnDelete();
            $table->boolean('vencimento_estimado')->default(false)->after('data_vencimento');

            $table->index(['empresa_id', 'parte_id']);
        });
    }

    public function down(): void
    {
        Schema::table('certidoes', function (Blueprint $table) {
            $table->dropForeign(['parte_id']);
            $table->dropIndex(['empresa_id', 'parte_id']);
            $table->dropColumn(['parte_id', 'vencimento_estimado']);
        });
    }
};
