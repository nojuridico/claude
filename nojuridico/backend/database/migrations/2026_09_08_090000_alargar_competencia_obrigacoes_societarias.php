<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A competencia da renovacao de mandato passa a incluir o administrador.
 *
 * O unique `(sociedade_id, tipo, competencia)` e a chave de idempotencia do
 * motor. Enquanto a competencia de `renovacao_mandato` era so `AAAA-MM`, DOIS
 * administradores da mesma sociedade com mandato terminando no mesmo mes
 * disputavam a mesma chave: o primeiro gerava a obrigacao e o segundo era
 * tratado para sempre como "ja existe" -- sem alerta no sino, sem digest, fora
 * da lista, do calendario, da Visao Geral e do organograma. Nao e um mandato
 * "duplicado": sao dois mandatos distintos, cada um com a sua deliberacao.
 *
 * A correcao mantem UMA chave so e alarga a competencia:
 * `AAAA-MM/adm{administracao_id}`. Nada muda no motor alem do texto da
 * competencia -- a checagem de existencia continua por competencia e o indice
 * unico continua o mesmo. Os demais tipos seguem em `AAAA` ou `AAAA-MM`.
 *
 * 24 caracteres cobrem `AAAA-MM` (7) + `/adm` (4) + 13 digitos de id.
 *
 * `DB::statement` em vez de `->change()`: e o padrao das outras migrations
 * deste projeto que alteram coluna existente (doctrine/dbal nao esta instalado).
 */
return new class extends Migration
{
    private const TIPO = 'renovacao_mandato';

    public function up(): void
    {
        DB::statement('ALTER TABLE obrigacoes_societarias MODIFY COLUMN competencia VARCHAR(24) NULL');

        // As renovacoes ja geradas continuam validas: sao reescritas para o
        // formato novo em vez de recriadas. Aditivo e idempotente -- o
        // `NOT LIKE` protege quem rodar a migration duas vezes, e como antes so
        // cabia UMA renovacao por (sociedade, AAAA-MM), acrescentar o id da
        // administracao nunca colide com linha existente.
        DB::table('obrigacoes_societarias')
            ->where('tipo', self::TIPO)
            ->whereNotNull('administracao_id')
            ->whereNotNull('competencia')
            ->where('competencia', 'not like', '%/adm%')
            ->update([
                'competencia' => DB::raw("CONCAT(competencia, '/adm', administracao_id)"),
            ]);
    }

    /**
     * Volta ao formato `AAAA-MM`.
     *
     * O caminho de volta e naturalmente lossy: se dois administradores da mesma
     * sociedade tem mandato no mesmo mes, so um cabe na chave antiga. Aqui a
     * linha que colidiria e PRESERVADA no formato novo -- apagar obrigacao de
     * cliente para caber num rollback seria pior do que o rollback incompleto.
     * Como consequencia, a coluna so encolhe de volta para 7 quando todo valor
     * couber; se sobrou alguma competencia longa, ela fica em VARCHAR(24).
     */
    public function down(): void
    {
        $linhas = DB::table('obrigacoes_societarias')
            ->where('tipo', self::TIPO)
            ->where('competencia', 'like', '%/adm%')
            ->orderBy('id')
            ->get(['id', 'sociedade_id', 'competencia']);

        foreach ($linhas as $linha) {
            $antiga = explode('/adm', (string) $linha->competencia, 2)[0];

            $ocupada = DB::table('obrigacoes_societarias')
                ->where('sociedade_id', $linha->sociedade_id)
                ->where('tipo', self::TIPO)
                ->where('competencia', $antiga)
                ->exists();

            if ($ocupada) {
                continue;
            }

            DB::table('obrigacoes_societarias')
                ->where('id', $linha->id)
                ->update(['competencia' => $antiga]);
        }

        $temLonga = DB::table('obrigacoes_societarias')
            ->whereNotNull('competencia')
            ->whereRaw('CHAR_LENGTH(competencia) > 7')
            ->exists();

        if (! $temLonga) {
            DB::statement('ALTER TABLE obrigacoes_societarias MODIFY COLUMN competencia VARCHAR(7) NULL');
        }
    }
};
