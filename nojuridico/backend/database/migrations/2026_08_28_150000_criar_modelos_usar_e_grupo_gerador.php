<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $agora = now();

        $usarId = DB::table('habilidades')->where('nome', 'modelos.usar')->value('id')
            ?: DB::table('habilidades')->insertGetId([
                'nome' => 'modelos.usar',
                'descricao' => 'Modelos — gerar documento a partir do modelo',
                'created_at' => $agora,
                'updated_at' => $agora,
            ]);

        // Backfill: quem ja podia gerar documento (arquivos.cadastrar) continua
        // podendo. Sem isto, exigir a habilidade nova travaria a geracao para
        // todos os grupos de uma vez.
        $cadastrarId = DB::table('habilidades')->where('nome', 'arquivos.cadastrar')->value('id');

        if ($cadastrarId) {
            $jaTem = DB::table('grupo_habilidades')->where('habilidade_id', $usarId)->pluck('grupo_id')->all();

            $novos = DB::table('grupo_habilidades')
                ->where('habilidade_id', $cadastrarId)
                ->pluck('grupo_id')
                ->reject(fn ($id) => in_array($id, $jaTem, true))
                ->map(fn ($id) => [
                    'grupo_id' => $id,
                    'habilidade_id' => $usarId,
                    'created_at' => $agora,
                    'updated_at' => $agora,
                ])->values()->all();

            if ($novos !== []) {
                DB::table('grupo_habilidades')->insert($novos);
            }
        }

        // Grupo pre-configurado para as empresas que ja existem. Empresa nova
        // recebe pelo EmpresaObserver. A definicao mora no service, uma so.
        foreach (\App\Models\Empresa::pluck('id') as $empresaId) {
            \App\Services\GruposPadraoService::garantirParaEmpresa($empresaId);
        }
    }

    public function down(): void
    {
        // Sem volta: o cliente pode ter editado o grupo ou colocado gente nele.
    }
};
