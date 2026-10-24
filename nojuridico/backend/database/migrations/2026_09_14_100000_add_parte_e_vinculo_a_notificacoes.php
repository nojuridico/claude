<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * As duas colunas de vinculo que faltavam para o sino apontar para o registro.
 *
 * `Notificacao::getDeepLinkAttribute` resolve o destino do clique por coluna de
 * dominio (`ticket_id`, `procuracao_id`, `certidao_id`...). Os avisos de parte
 * cadastrada e de acesso concedido/removido nao tinham coluna nenhuma e cairiam
 * no `/dashboard` generico -- aviso que ninguem clica.
 *
 * `user_empresa_id` aponta para o VINCULO, nao para o usuario: e o id que a
 * tela `/usuarios/:id` recebe, e e ele que sobrevive (inativo) a anonimizacao
 * de uma conta, que e justamente quando o aviso ao responsavel e emitido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notificacoes', function (Blueprint $table) {
            if (! Schema::hasColumn('notificacoes', 'parte_id')) {
                $table->foreignId('parte_id')->nullable()->after('obrigacao_societaria_id')
                    ->constrained('partes')->nullOnDelete();
            }
            if (! Schema::hasColumn('notificacoes', 'user_empresa_id')) {
                $table->foreignId('user_empresa_id')->nullable()->after('parte_id')
                    ->constrained('user_empresas')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('notificacoes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_empresa_id');
            $table->dropConstrainedForeignId('parte_id');
        });
    }
};
