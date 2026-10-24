<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    /**
     * `societario.gerenciar` -- a habilidade das REGRAS societarias (fatia B,
     * tarefa 3). Separada de `editar` de proposito: editar uma obrigacao mexe
     * em um compromisso; mexer na regra muda o que o motor vai cobrar de toda
     * a sociedade, ano apos ano.
     *
     * A migration que sincroniza o catalogo (2026_08_27_100001) e a do modulo
     * societario (2026_09_02_200009) ja rodaram em producao e nao rodam de
     * novo. Sem esta aqui, a habilidade existiria em config/permissoes.php e
     * nao na tabela `habilidades` -- e a tela de grupos mostraria uma caixa
     * impossivel de marcar.
     *
     * Estritamente aditiva: insere o que falta, nao remove nem concede nada.
     * Owner ja passa por `PermissaoService::pode()`; os demais precisam receber
     * a habilidade no grupo, o que e decisao de quem administra a empresa.
     */
    public function up(): void
    {
        $nome = 'societario.gerenciar';

        if (DB::table('habilidades')->where('nome', $nome)->exists()) {
            return;
        }

        DB::table('habilidades')->insert([
            'nome' => $nome,
            'descricao' => 'Societário — gerenciar (regras da sociedade)',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Sem volta: remover habilidade apaga os vinculos em grupo_habilidades.
    }
};
