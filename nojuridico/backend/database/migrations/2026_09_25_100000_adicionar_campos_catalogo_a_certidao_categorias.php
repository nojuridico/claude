<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C1 da spec de certidoes v3: `certidao_categorias` vira o CATALOGO DE TIPOS
 * -- mesma tabela, mesmo id, sem quebrar a tela antiga de categorias (que so
 * usa `nome`/`ativa`, colunas que continuam existindo tal e qual).
 *
 * `esfera` e `palavras_chave` ficam nullable/sem default de proposito: uma
 * categoria CRIADA A MAO pela tela antiga (ou por uma empresa que ainda nao
 * passou pelo `CatalogoTipos::garantir`) nao tem esfera nenhuma -- e e
 * exatamente esse "esfera IS NULL" que `CatalogoTipos` usa como sinal de
 * "nunca foi semeada", para nao sobrescrever uma edicao manual do catalogo a
 * cada chamada idempotente.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('certidao_categorias', function (Blueprint $table) {
            $table->integer('validade_padrao_dias')->nullable()->after('nome');
            $table->boolean('exigida')->default(false)->after('validade_padrao_dias');
            $table->string('esfera')->nullable()->after('exigida');
            $table->integer('ordem')->default(0)->after('esfera');
            $table->json('palavras_chave')->nullable()->after('ordem');
            $table->string('descricao', 500)->nullable()->after('palavras_chave');
        });
    }

    public function down(): void
    {
        Schema::table('certidao_categorias', function (Blueprint $table) {
            $table->dropColumn(['validade_padrao_dias', 'exigida', 'esfera', 'ordem', 'palavras_chave', 'descricao']);
        });
    }
};
