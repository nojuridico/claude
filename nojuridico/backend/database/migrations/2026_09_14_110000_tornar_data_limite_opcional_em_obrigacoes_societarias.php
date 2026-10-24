<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * NOJUR-1: obrigacao societaria sem prazo.
 *
 * "Ao incluir uma obrigacao, atualmente deve ser determinada uma data, contudo,
 * muitos prazos sao indeterminados." As obrigacoes de natureza continua --
 * manter o livro de atas em dia, guardar o arquivo societario -- existem e sao
 * cobradas, so nao vencem. Com a coluna `NOT NULL` o usuario era obrigado a
 * inventar uma data, e data inventada nao fica quieta: vira criticidade,
 * vermelho na tela e aviso no sino sobre um prazo que nunca existiu.
 *
 * `DB::statement`, e nao `->nullable()->change()`, pelo mesmo motivo das
 * migrations irmas (`2026_09_08_120000`): doctrine/dbal nao esta instalado.
 *
 * O indice `(empresa_id, status, data_limite)` sobrevive ao MODIFY -- ele nao
 * toca no indice, so na nulabilidade da coluna.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE obrigacoes_societarias MODIFY COLUMN data_limite DATE NULL');
    }

    /**
     * Voltar a `NOT NULL` so e possivel se NINGUEM tiver usado o recurso.
     *
     * Nao ha default honesto para uma data que nao existe: qualquer sentinela
     * ('1970-01-01', hoje) seria um prazo inventado pelo rollback, exatamente o
     * que esta migration veio acabar -- e ele apareceria vencido na tela e no
     * sino como se o usuario o tivesse escolhido. Entao, havendo obrigacao sem
     * prazo, o rollback PARA e diz o que fazer, em vez de mentir em silencio.
     */
    public function down(): void
    {
        $semPrazo = DB::table('obrigacoes_societarias')->whereNull('data_limite')->count();

        if ($semPrazo > 0) {
            throw new RuntimeException(
                "Existem {$semPrazo} obrigação(ões) societária(s) sem data limite. "
                . 'Voltar a coluna para NOT NULL exigiria inventar um prazo para elas. '
                . 'Defina uma data limite (ou cancele essas obrigações) antes de reverter esta migration.'
            );
        }

        DB::statement('ALTER TABLE obrigacoes_societarias MODIFY COLUMN data_limite DATE NOT NULL');
    }
};
