<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Obrigacao de documento sem prazo.
 *
 * "Incluir a questao dos prazos de obrigacoes indeterminados, em que nao ha
 * obrigatoriedade de colocar data." O mesmo pedido ja foi atendido nas
 * obrigacoes societarias (2026_09_14_110000); a tela de Obrigacoes do
 * documento continuava exigindo data.
 *
 * O motivo de fundo e o mesmo: obrigacao de natureza continua existe e e
 * cobrada, so nao vence. Com a coluna `NOT NULL` o usuario inventava uma data,
 * e data inventada nao fica quieta — vira vencida na tela e e-mail de alerta
 * sobre um prazo que nunca existiu.
 *
 * `DB::statement`, e nao `->nullable()->change()`, porque doctrine/dbal nao
 * esta instalado (mesmo motivo das migrations irmas).
 *
 * O indice `(empresa_id, data_validade)` sobrevive ao MODIFY — ele nao toca no
 * indice, so na nulabilidade da coluna.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE obrigacoes MODIFY COLUMN data_validade DATE NULL');
    }

    /**
     * Voltar a `NOT NULL` so e possivel se ninguem tiver usado o recurso: nao
     * existe default honesto para uma data que nao existe, e qualquer sentinela
     * seria um prazo inventado pelo rollback — aparecendo vencido na tela como
     * se o usuario o tivesse escolhido.
     */
    public function down(): void
    {
        $semPrazo = DB::table('obrigacoes')->whereNull('data_validade')->count();

        if ($semPrazo > 0) {
            throw new RuntimeException(
                "Existem {$semPrazo} obrigação(ões) sem data de validade. "
                . 'Voltar a coluna para NOT NULL exigiria inventar um prazo para elas. '
                . 'Defina uma data (ou exclua essas obrigações) antes de reverter esta migration.'
            );
        }

        DB::statement('ALTER TABLE obrigacoes MODIFY COLUMN data_validade DATE NOT NULL');
    }
};
