<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Revisão pós-staging do módulo de certidões v3 (item C3 da revisão): antes
 * de gravar uma certidão "nova", o front precisa saber se o ARQUIVO enviado
 * já é o de uma certidão existente da mesma empresa (o usuário reenviou por
 * engano o mesmo PDF já cadastrado) -- sem isso, a análise por IA mostrava
 * "substituirá a vigente" mesmo quando a vigente ERA o próprio arquivo
 * enviado (substituir por ela mesma).
 *
 * `hash_arquivo` guarda o SHA-256 do conteúdo do anexo -- calculado no
 * upload (`CertidaoController::uploadAnexo`) e comparado na análise
 * (`analisarArquivoComIa`). Nullable: certidões sem anexo, ou cujo anexo
 * ainda não teve o hash calculado (legado -- ver a migration de dados
 * seguinte), ficam sem valor; a comparação simplesmente nunca acha
 * duplicata para elas.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('certidoes', function (Blueprint $table) {
            $table->string('hash_arquivo', 64)->nullable()->after('anexo');

            $table->index(['empresa_id', 'hash_arquivo']);
        });
    }

    public function down(): void
    {
        Schema::table('certidoes', function (Blueprint $table) {
            $table->dropIndex(['empresa_id', 'hash_arquivo']);
            $table->dropColumn('hash_arquivo');
        });
    }
};
