<?php

use App\Models\Certidao;
use App\Services\Certidoes\CatalogoTipos;
use Illuminate\Database\Migrations\Migration;

/**
 * `CatalogoTipos::CATALOGO_PADRAO` ganhou "Distribuição Criminal (TJ)" --
 * necessario porque certidoes criminais do TJSP foram salvas no legado com o
 * MESMO nome generico da certidao civel ("Certidão Estadual de Distribuições
 * Cíveis"), fazendo `certidoes:organizar` classifica-las (erradamente) como
 * civel e a regra C3 marca-las como "substituidas" pela de 2º grau.
 *
 * `CatalogoTipos::garantir()` e idempotente e so ACRESCENTA tipos que ainda
 * nao existem pelo nome (ver a classe) -- rodar de novo para toda empresa que
 * ja tem certidoes (a mesma populacao da migration
 * `2026_09_25_100200_semear_catalogo_tipos_certidoes`) so adiciona o tipo
 * novo, sem duplicar nem tocar em nada que ja existia.
 */
return new class extends Migration {
    public function up(): void
    {
        $catalogo = new CatalogoTipos();

        Certidao::query()
            ->select('empresa_id')
            ->distinct()
            ->pluck('empresa_id')
            ->each(fn (int $empresaId) => $catalogo->garantir($empresaId));
    }

    public function down(): void
    {
        // Intencional: mesmo motivo da migration que semeou o catalogo pela
        // primeira vez -- nao ha como distinguir um tipo semeado por esta
        // migration de um editado a mao depois.
    }
};
