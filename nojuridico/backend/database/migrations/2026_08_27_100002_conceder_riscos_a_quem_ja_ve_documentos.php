<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * As habilidades `riscos.*` existiam na tabela mas nunca eram checadas por
     * ninguem — eram caixa de selecao decorativa, e por isso nenhum grupo as
     * recebeu. Agora que RiscoController passa a exigi-las, aplicar a checagem
     * sem conceder tiraria a tela de riscos de TODO usuario nao-owner.
     *
     * Risco e propriedade do documento: quem ja podia ver documento podia ver o
     * risco dele. Este backfill preserva exatamente o acesso atual, concedendo
     * `riscos.X` a todo grupo que ja tenha `arquivos.X`.
     */
    public function up(): void
    {
        // So `visualizar`: risco e dado derivado e nao tem acao de escrita
        // propria (ver config/permissoes.php).
        $mapa = [
            'arquivos.visualizar' => 'riscos.visualizar',
        ];

        $ids = DB::table('habilidades')
            ->whereIn('nome', array_merge(array_keys($mapa), array_values($mapa)))
            ->pluck('id', 'nome');

        $agora = now();
        $novos = [];
        foreach ($mapa as $origem => $destino) {
            if (!isset($ids[$origem], $ids[$destino])) {
                continue;
            }

            $gruposComOrigem = DB::table('grupo_habilidades')
                ->where('habilidade_id', $ids[$origem])
                ->pluck('grupo_id');

            $jaTem = DB::table('grupo_habilidades')
                ->where('habilidade_id', $ids[$destino])
                ->pluck('grupo_id')
                ->all();

            foreach ($gruposComOrigem as $grupoId) {
                if (!in_array($grupoId, $jaTem, true)) {
                    $novos[] = [
                        'grupo_id' => $grupoId,
                        'habilidade_id' => $ids[$destino],
                        'created_at' => $agora,
                        'updated_at' => $agora,
                    ];
                }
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
