<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Cria `obrigacoes.receber_aviso` e a concede a quem ja recebe notificacao.
     *
     * Hoje o aviso de obrigacao vai para TODOS os usuarios da empresa, sem
     * filtro nenhum. Passar a exigir uma habilidade que ninguem tem faria o
     * alerta simplesmente parar de chegar — falha silenciosa, so percebida
     * quando uma obrigacao vencer.
     *
     * O backfill usa `notificacoes.receber` como base: sao as pessoas que a
     * empresa ja escolheu para receber alerta. O owner nao precisa de linha
     * aqui, porque `pode()` o libera antes de olhar habilidade.
     */
    public function up(): void
    {
        $agora = now();

        $id = DB::table('habilidades')->where('nome', 'obrigacoes.receber_aviso')->value('id');

        if (!$id) {
            $id = DB::table('habilidades')->insertGetId([
                'nome' => 'obrigacoes.receber_aviso',
                'descricao' => 'Obrigações — receber aviso de cadastro',
                'created_at' => $agora,
                'updated_at' => $agora,
            ]);
        }

        $idNotificacoes = DB::table('habilidades')->where('nome', 'notificacoes.receber')->value('id');
        if (!$idNotificacoes) {
            return;
        }

        $gruposComNotificacao = DB::table('grupo_habilidades')
            ->where('habilidade_id', $idNotificacoes)
            ->pluck('grupo_id');

        $jaTem = DB::table('grupo_habilidades')->where('habilidade_id', $id)->pluck('grupo_id')->all();

        $novos = [];
        foreach ($gruposComNotificacao as $grupoId) {
            if (!in_array($grupoId, $jaTem, true)) {
                $novos[] = [
                    'grupo_id' => $grupoId,
                    'habilidade_id' => $id,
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
        // Sem volta: remover a habilidade apagaria os vinculos de grupo.
    }
};
