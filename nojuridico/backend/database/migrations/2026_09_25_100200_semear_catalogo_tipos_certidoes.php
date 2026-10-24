<?php

use App\Models\Certidao;
use App\Services\Certidoes\CatalogoTipos;
use Illuminate\Database\Migrations\Migration;

/**
 * (a) da semeadura do catalogo (C1 da spec de certidoes v3): toda empresa
 * que JA TEM certidoes ganha o catalogo padrao agora, sem esperar ela abrir
 * o painel/dossie/tipos pela primeira vez.
 *
 * Roda em produção (staging antes, como o resto do modulo) e e idempotente
 * -- `CatalogoTipos::garantir` nunca duplica (ver a classe).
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
        // Intencional: nao ha como distinguir um tipo semeado por esta
        // migration de um criado/editado a mao depois -- desfazer apagaria
        // trabalho do usuario. `certidao_categorias` continua existindo tal
        // e qual antes desta fatia.
    }
};
