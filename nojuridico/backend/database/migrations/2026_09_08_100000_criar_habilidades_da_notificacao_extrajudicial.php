<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    /**
     * As tres habilidades de `notificacoes_extrajudiciais` no banco que ja
     * existe.
     *
     * O catalogo em config/permissoes.php ganhou o modulo, mas a migration que
     * sincroniza a tabela `habilidades` (2026_08_27_100001) ja rodou em
     * producao e nao roda de novo -- e o deploy executa apenas
     * `php artisan migrate --force`, sem seeder. Sem esta migration, as
     * habilidades existiriam no catalogo e nao no banco: a tela de grupos
     * mostraria caixa que nao da para marcar e o modulo inteiro ficaria
     * acessivel so ao owner, agora que o controller passou a exigi-las.
     *
     * Mesmo padrao da 2026_09_02_200009 (societario): estritamente aditiva,
     * insere o que falta e nao remove nada.
     */
    public function up(): void
    {
        $dados = config('permissoes.modulos.notificacoes_extrajudiciais');

        if (!$dados) {
            return;
        }

        $descricoes = [
            'visualizar' => 'Visualizar Notificações Extrajudiciais',
            'editar' => 'Registrar Retorno e Cumprimento das Notificações Extrajudiciais',
            'gerenciar' => 'Enviar, Reenviar e Encerrar Notificações Extrajudiciais',
        ];

        $agora = now();
        $existentes = DB::table('habilidades')
            ->where('nome', 'LIKE', 'notificacoes_extrajudiciais.%')
            ->pluck('nome')
            ->all();

        $novas = [];
        foreach ($dados['acoes'] as $acao) {
            $nome = "notificacoes_extrajudiciais.{$acao}";
            if (!in_array($nome, $existentes, true)) {
                $novas[] = [
                    'nome' => $nome,
                    'descricao' => $descricoes[$acao] ?? (($dados['label'] ?? 'Notificações Extrajudiciais') . ' — ' . $acao),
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
