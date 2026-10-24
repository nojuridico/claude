<?php

namespace App\Models\Concerns;

use App\Models\Scopes\PastaSigilosaScope;
use Illuminate\Database\Eloquent\Builder;

trait RespeitaPastaSigilosa
{
    public static function bootRespeitaPastaSigilosa(): void
    {
        static::addGlobalScope(new PastaSigilosaScope());
    }

    /**
     * Escape hatch. Todo uso precisa de comentario justificando: e o unico jeito
     * de ler dado sigiloso, e um teste conta as ocorrencias para que a lista nao
     * cresca sem alguem decidir.
     */
    public static function semFiltroDePasta(): Builder
    {
        return static::withoutGlobalScope(PastaSigilosaScope::class);
    }
}
