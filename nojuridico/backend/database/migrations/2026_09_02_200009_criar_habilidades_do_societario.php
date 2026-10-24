<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    /**
     * O catalogo em config/permissoes.php ganhou o modulo `societario`, mas a
     * migration que sincroniza a tabela `habilidades` (2026_08_27_100001) ja
     * rodou em producao e nao roda de novo. Sem esta aqui, as sete habilidades
     * do modulo existiriam no catalogo e nao no banco -- e a tela de grupos
     * mostraria caixa que nao da para marcar.
     *
     * Estritamente aditiva, como a original: insere o que falta, nao remove nada.
     */
    public function up(): void
    {
        $dados = config('permissoes.modulos.societario');

        if (!$dados) {
            return;
        }

        $agora = now();
        $existentes = DB::table('habilidades')->where('nome', 'LIKE', 'societario.%')->pluck('nome')->all();

        $novas = [];
        foreach ($dados['acoes'] as $acao) {
            $nome = "societario.{$acao}";
            if (!in_array($nome, $existentes, true)) {
                $novas[] = [
                    'nome' => $nome,
                    'descricao' => ($dados['label'] ?? 'Societário') . ' — ' . $acao,
                    'created_at' => $agora,
                    'updated_at' => $agora,
                ];
            }
        }

        if ($novas !== []) {
            DB::table('habilidades')->insert($novas);
        }
    }

    public function down(): void
    {
        // Sem volta: remover habilidade apaga os vinculos em grupo_habilidades.
    }
};
