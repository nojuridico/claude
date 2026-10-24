<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Sincroniza a tabela `habilidades` com config/permissoes.php.
     *
     * Estritamente ADITIVA: insere o que falta e nao remove nada. Apagar
     * habilidade obsoleta levaria junto as linhas de `grupo_habilidades` que
     * apontam para ela, tirando permissao de grupo de cliente em produção sem
     * ninguem pedir.
     */
    public function up(): void
    {
        $catalogo = config('permissoes.modulos', []);
        $agora = now();
        $existentes = DB::table('habilidades')->pluck('nome')->all();

        $novas = [];
        foreach ($catalogo as $modulo => $dados) {
            foreach ($dados['acoes'] as $acao) {
                $nome = "{$modulo}.{$acao}";
                if (!in_array($nome, $existentes, true)) {
                    $novas[] = [
                        'nome' => $nome,
                        'descricao' => ($dados['label'] ?? $modulo) . ' — ' . $acao,
                        'created_at' => $agora,
                        'updated_at' => $agora,
                    ];
                }
            }
        }

        if ($novas !== []) {
            DB::table('habilidades')->insert($novas);
        }
    }

    public function down(): void
    {
        // Sem volta: nao ha como distinguir o que esta migration inseriu do que
        // ja existia, e remover habilidade apaga vinculo de grupo.
    }
};
