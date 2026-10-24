<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Devolve `obrigacoes.receber_aviso` aos grupos que ficaram de fora.
     *
     * O backfill anterior usou `notificacoes.receber` como base, o que era o
     * criterio mais proximo da intencao. Na pratica tirou o aviso de gente que
     * o recebia — antes ele ia para todo usuario da empresa, sem filtro.
     *
     * Aqui o criterio passa a ser `arquivos.visualizar`: obrigacao pertence a
     * um documento, entao quem enxerga o documento tem motivo para saber da
     * obrigacao dele. Idempotente e aditiva.
     *
     * ATENCAO: isto NAO alcanca vinculo sem grupo. Usuario nao-owner e sem
     * grupo nao tem habilidade alguma — nao ve documento e, por consequencia,
     * nao recebe aviso. Resolver esse caso e atribuir um grupo a essas
     * pessoas, decisao de quem administra a empresa, nao de migration.
     */
    public function up(): void
    {
        $ids = DB::table('habilidades')
            ->whereIn('nome', ['arquivos.visualizar', 'obrigacoes.receber_aviso'])
            ->pluck('id', 'nome');

        if (!isset($ids['arquivos.visualizar'], $ids['obrigacoes.receber_aviso'])) {
            return;
        }

        $origem = $ids['arquivos.visualizar'];
        $destino = $ids['obrigacoes.receber_aviso'];

        $gruposQueVeemDocumento = DB::table('grupo_habilidades')
            ->where('habilidade_id', $origem)
            ->pluck('grupo_id');

        $jaTem = DB::table('grupo_habilidades')
            ->where('habilidade_id', $destino)
            ->pluck('grupo_id')
            ->all();

        $agora = now();
        $novos = [];

        foreach ($gruposQueVeemDocumento as $grupoId) {
            if (!in_array($grupoId, $jaTem, true)) {
                $novos[] = [
                    'grupo_id' => $grupoId,
                    'habilidade_id' => $destino,
                    'created_at' => $agora,
                    'updated_at' => $agora,
                ];
            }
        }

        if ($novos !== []) {
            DB::table('grupo_habilidades')->insert($novos);
        }
    }

    public function down(): void
    {
        // Sem volta: nao ha como distinguir a concessao feita aqui de uma que o
        // administrador tenha marcado depois pela tela de grupos.
    }
};
