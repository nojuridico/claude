<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Uma configuracao de plataforma so: as globais redundantes ficam
        // inativas. `daPlataforma()` pega a de menor id entre as ativas.
        $manter = DB::table('ai_configs')
            ->whereNull('empresa_id')->where('ativo', true)
            ->orderBy('id')->value('id');

        if ($manter) {
            DB::table('ai_configs')
                ->whereNull('empresa_id')->where('id', '!=', $manter)
                ->update(['ativo' => false, 'updated_at' => now()]);
        }

        // A desativacao das chaves de empresa SAIU daqui (Fatia C, T0).
        //
        // Ela existia porque a entrega de 29/08 consolidava tudo numa chave
        // unica da NoJuridico. O modelo passou a ser hibrido: a empresa
        // escolhe entre a chave dela e os creditos da plataforma, e desativar
        // a chave do cliente transferiria para nos o custo de OpenAI de quem
        // ja pagava a propria.
        //
        // Editar uma migration ja aplicada normalmente nao adianta nada — mas
        // aqui adianta, e e necessario: esta migration NUNCA rodou em
        // producao (nao consta da tabela `migrations` de la). Se ficasse como
        // estava, o proximo `migrate` a executaria ANTES das migrations de
        // 08/09 (ordem de nome) e apagaria justamente o `ativo` que elas
        // precisam ler — as seis empresas com chave propria perderiam a chave
        // no mesmo deploy que veio devolve-la. Onde ela JA rodou (staging), o
        // estrago esta feito e quem repara e
        // `2026_09_08_100001_reverter_desativacao_de_chaves_de_empresa`.
    }

    public function down(): void
    {
        // Sem volta automatica: as globais preteridas so ficaram inativas, e
        // reativa-las recriaria a ambiguidade de qual e a chave da plataforma.
    }
};
