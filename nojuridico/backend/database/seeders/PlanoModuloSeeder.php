<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Plano;

class PlanoModuloSeeder extends Seeder
{
    public function run(): void
    {
        $modulosBase = [
            'contratos',
            'partes',
            'procuracoes',
            'certidoes',
            'riscos',
            'tickets',
            'clicksign',
        ];

        // Atualiza todos os planos que ainda não têm módulos definidos
        // adicionando os módulos base + ia
        Plano::all()->each(function (Plano $plano) use ($modulosBase) {
            $modulos = $plano->modulos ?? [];

            if (empty($modulos)) {
                // Plano sem módulos definidos: aplica todos + ia
                $plano->modulos = array_merge($modulosBase, ['ia']);
            } else {
                // Plano já tem módulos: apenas adiciona 'ia' se não existir
                if (!in_array('ia', $modulos)) {
                    $modulos[] = 'ia';
                    $plano->modulos = $modulos;
                }
            }

            $plano->save();
        });
    }
}
