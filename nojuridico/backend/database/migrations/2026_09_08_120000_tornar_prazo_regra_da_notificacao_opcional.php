<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `prazo_regra` ficou de fora quando tipo/providencia/parte viraram opcionais
 * (2026_08_30_100000). A validacao do `store` ja aceita o campo vazio ("envio
 * rapido, sem acompanhamento juridico") e o modal manda `undefined` por padrao
 * -- mas a coluna continuava NOT NULL sem default, entao o INSERT estourava e
 * o usuario levava um 500 no envio mais comum do modulo.
 *
 * DB::statement, e nao ->nullable()->change(), pelo mesmo motivo da migration
 * irma: doctrine/dbal nao esta instalado neste projeto.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE notificacoes_extrajudiciais MODIFY COLUMN prazo_regra VARCHAR(20) NULL');
    }

    public function down(): void
    {
        // Volta com DEFAULT '' para nao quebrar em cima das linhas que ja
        // existirem sem regra de prazo.
        DB::statement("ALTER TABLE notificacoes_extrajudiciais MODIFY COLUMN prazo_regra VARCHAR(20) NOT NULL DEFAULT ''");
    }
};
