<?php

namespace App\Services\Certidoes;

use App\Models\Parte;

/**
 * O resultado de `TitularResolver::resolver()` -- ver D2 da spec de
 * certidoes v2. Objeto de valor simples, sem comportamento: so carrega o que
 * o resolvedor concluiu, para o chamador (controller, comando de backfill)
 * decidir o que fazer (vincular, oferecer "criar parte", etc.).
 */
class ResultadoTitular
{
    public function __construct(
        public readonly ?Parte $parte,
        public readonly ?string $documentoNormalizado,
        public readonly ?string $tipo,
        public readonly string $nomeLimpo,
        public readonly ?string $criterio,
    ) {
    }
}
